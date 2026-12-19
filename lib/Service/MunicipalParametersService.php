<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use DomainException;
use LibreCodeCoop\NfsePHP\Config\CertConfig;
use LibreCodeCoop\NfsePHP\Config\MunicipalParametersConfig;
use LibreCodeCoop\NfsePHP\Exception\QueryException;
use LibreCodeCoop\NfsePHP\Http\MunicipalParametersClient;
use OCA\LibreFinance\PublicAPI\FinanceApi;

/**
 * Read-only consultation of the ADN municipal parameters (convênio, alíquota, regimes especiais,
 * retenções) for the issuer profile, as akaunting-nfse SettingsController::municipalParameters,
 * through the pinned nfse-php MunicipalParametersClient. The API requires the issuer's client
 * certificate, so it is gated like the DPS numbering synchronization: the profile's environment
 * and credential reference, and that environment's server-owned opt-in (default off). Nothing is
 * stored and no upstream body other than a decoded success is returned: a municipal 404 is
 * inconclusive (akaunting-nfse), reported as a null payload with outcome `http_404` and
 * `inconclusive.<name> = true`; any other failure only as `municipal_parameters_query_failed`
 * with the HTTP status.
 */
final class MunicipalParametersService {
    public const TIMEOUT_SECONDS = 15.0;

    public function __construct(private FinanceApi $finance, private IssuerProfileService $profiles,
        private FiscalCredentialResolver $resolver, private MunicipalParametersTransport $transport) {}

    /** @return array<string,mixed> */
    public function consult(int $spaceId, int $companyId, string $issuerCnpj, string $municipalityCode,
        string $serviceCode, string $competence): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $cnpj = (string)preg_replace('/\D+/', '', $issuerCnpj);
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId, $cnpj);
        $profile = $this->profiles->get($spaceId, $companyId, $cnpj)['profile'];
        $env = $profile === null ? IssuerProfileService::DEFAULT_ENVIRONMENT : (string)$profile['environment'];
        if (!$this->transport->enabledFor($env)) {
            throw new DomainException($env . '_submission_disabled');
        }
        if ($profile === null) {
            throw new DomainException('issuer_profile_missing');
        }
        $municipality = trim($municipalityCode) === '' ? (string)$profile['municipalityCode'] : trim($municipalityCode);
        $service = (string)preg_replace('/[^0-9]/', '', $serviceCode);
        $competence = trim($competence);
        if (preg_match('/^[1-9][0-9]{6}$/D', $municipality) !== 1) {
            throw new DomainException('invalid_municipality_code');
        }
        if (preg_match('/^[0-9]{9}$/D', $service) !== 1) {
            throw new DomainException('municipal_service_code_invalid');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $competence);
        if (!$date || $date->format('Y-m-d') !== $competence) {
            throw new DomainException('competence_invalid');
        }
        $this->requireLibrary();
        $binding = FiscalCredentialBinding::fromReference((string)$profile['credentialRef'], $spaceId, $companyId,
            $cnpj, $env, 'dps-signing', (int)$profile['revision']);
        $session = $this->transport->session($env);
        $statuses = [];
        $inconclusive = [];
        try {
            // A plain closure (not an arrow function): the inner closure fills $statuses and
            // $inconclusive by reference, which an arrow function would only capture by value.
            $data = $this->resolver->withMaterial($binding,
                function (FiscalCredentialMaterial $m, array $meta) use ($cnpj, $env, $session, $municipality,
                    $service, $competence, &$statuses, &$inconclusive): array { return $this->withFiles($m, $cnpj,
                    function (CertConfig $cert) use ($env, $session, $municipality, $service, $competence, &$statuses,
                        &$inconclusive): array {
                        $client = new MunicipalParametersClient(new MunicipalParametersConfig(
                            sandboxMode: $env === 'restricted', timeoutSeconds: self::TIMEOUT_SECONDS),
                            $cert, $session->asHttpTransport());
                        $out = [];
                        foreach ([
                            'convenio' => static fn(): array => $client->convenio($municipality),
                            'aliquota' => static fn(): array => $client->aliquota($municipality, $service, $competence),
                            'regimesEspeciais' => static fn(): array => $client->regimesEspeciais($municipality, $service, $competence),
                            'retencoes' => static fn(): array => $client->retencoes($municipality, $competence),
                        ] as $name => $query) {
                            try {
                                $out[$name] = $query();
                                $statuses[$name] = 'decoded_response';
                                $inconclusive[$name] = false;
                            } catch (QueryException $e) {
                                if ($e->httpStatus !== 404) {
                                    throw $e;
                                }
                                // A municipal 404 is inconclusive, not a refusal (akaunting-nfse); its
                                // upstream body is never returned.
                                $out[$name] = null;
                                $statuses[$name] = 'http_404';
                                $inconclusive[$name] = true;
                            }
                        }
                        return $out;
                    }); });
        } catch (FiscalCredentialException $e) {
            throw new DomainException($e->getMessage());
        } catch (QueryException $e) {
            throw new MunicipalParametersException('municipal_parameters_query_failed', $e->httpStatus);
        } catch (\Throwable $e) {
            if ($e instanceof DomainException) {
                throw $e;
            }
            throw new MunicipalParametersException('municipal_parameters_query_failed', null);
        }
        $base = MunicipalParametersTransport::BASES[$env];
        return ['environment' => $env, 'municipalityCode' => $municipality, 'serviceCode' => $service,
            'competence' => $competence, 'parameters' => $data, 'outcomes' => $statuses,
            'inconclusive' => $inconclusive,
            'source' => $base, 'requests' => $session->started(), 'advisory' => true];
    }

    /**
     * Short-lived 0600 PEM files of the client certificate in a private 0700 directory, removed
     * before returning (the pinned client takes file paths).
     * @param callable(CertConfig):array<string,mixed> $operation
     * @return array<string,mixed>
     */
    private function withFiles(FiscalCredentialMaterial $m, string $cnpj, callable $operation): array {
        $parts = [];
        if (!@openssl_pkcs12_read($m->container(), $parts, $m->password()) || !isset($parts['cert'], $parts['pkey'])) {
            throw new FiscalCredentialException('credential_container_or_password_invalid');
        }
        $old = umask(0077);
        $dir = sys_get_temp_dir() . '/lfn-par-' . bin2hex(random_bytes(12));
        $files = [];
        try {
            if (!@mkdir($dir, 0700)) {
                throw new FiscalCredentialException('credential_workspace_unavailable');
            }
            foreach (['transport-cert.pem' => (string)$parts['cert'], 'transport-key.pem' => (string)$parts['pkey']] as $name => $data) {
                $files[$name] = $dir . '/' . $name;
                if (file_put_contents($files[$name], $data) === false) {
                    throw new FiscalCredentialException('credential_workspace_unavailable');
                }
                chmod($files[$name], 0600);
            }
            return $operation(new CertConfig($cnpj, '', 'unused', $files['transport-cert.pem'], $files['transport-key.pem']));
        } finally {
            foreach ($files as $file) {
                if (is_file($file)) {
                    @file_put_contents($file, str_repeat("\0", (int)@filesize($file)));
                    @unlink($file);
                }
            }
            if (is_dir($dir)) {
                @rmdir($dir);
            }
            umask($old);
            unset($parts);
        }
    }

    private function requireLibrary(): void {
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        if (!class_exists(MunicipalParametersClient::class) && is_file($autoload)) {
            require_once $autoload;
        }
        if (!class_exists(MunicipalParametersClient::class)) {
            throw new DomainException('library_unavailable');
        }
    }
}
