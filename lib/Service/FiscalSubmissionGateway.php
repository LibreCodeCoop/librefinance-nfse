<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use DomainException;
use LibreCodeCoop\NfsePHP\Config\CertConfig;
use LibreCodeCoop\NfsePHP\Config\EnvironmentConfig;
use LibreCodeCoop\NfsePHP\Contracts\SecretStoreInterface;
use LibreCodeCoop\NfsePHP\Contracts\XmlSignerInterface;
use LibreCodeCoop\NfsePHP\Dto\DpsData;
use LibreCodeCoop\NfsePHP\Exception\IssuanceException;
use LibreCodeCoop\NfsePHP\Exception\QueryException;
use LibreCodeCoop\NfsePHP\Http\NfseClient;
use LibreCodeCoop\NfsePHP\Xml\DpsSigner;

/**
 * Adapter over the pinned nfse-php NfseClient / DpsSigner, for the environment
 * of the credential binding (restricted or production), each with its fixed
 * official host and DPS schema release and its own server-owned opt-in (no
 * caller-supplied endpoint). Secret
 * material is obtained solely through FiscalCredentialResolver::withMaterial,
 * lives in memory plus short-lived 0600 files in a private 0700 directory
 * (required by the pinned signer and TLS transport) and is removed before this
 * class returns. It never returns or logs secrets and error messages from the
 * library or upstream are never propagated: only stable codes.
 *
 * Outcomes: accepted | rejected | uncertain | not_sent (submit);
 * accepted | absent | uncertain (consult).
 */
final class FiscalSubmissionGateway {
    /** 4xx statuses that do NOT prove the DPS was not processed. */
    private const AMBIGUOUS_CLIENT_STATUSES = [408, 409, 425, 429];
    /** environment => DPS schema release the client builds and the official host expects. */
    public const SCHEMA_RELEASES = [
        'restricted' => '20261208', // EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261208 (vendor loads lazily)
        'production' => '20260209', // EnvironmentConfig::SCHEMA_RELEASE_PRODUCTION_20260209
    ];

    public function __construct(private FiscalCredentialResolver $resolver,
        private FiscalSubmissionTransport $transport) {}

    /** Whether the server-owned opt-in of the environment is on (restricted by default). */
    public function enabled(string $environment = 'restricted'): bool {
        return $this->transport->enabledFor($environment);
    }

    /**
     * @param callable(string):void $beforeNetwork receives the signed XML; it runs
     *        after signing and before any network I/O and must persist evidence.
     * @return array<string,mixed>
     * @throws FiscalCredentialException credential problems (nothing was sent)
     */
    public function submit(FiscalCredentialBinding $binding, DpsData $dps, callable $beforeNetwork,
        ?string $preparedXml = null): array {
        $session = $this->openSession($binding);
        $signedXml = null;
        $fingerprint = null;
        $result = $this->resolver->withMaterial($binding,
            function (FiscalCredentialMaterial $m, array $meta) use ($binding, $dps, $beforeNetwork, $session, $preparedXml, &$signedXml, &$fingerprint): array {
                $fingerprint = is_string($meta['fingerprintSha256'] ?? null) ? $meta['fingerprintSha256'] : null;
                return $this->withFiles($m, $binding, $session, function (NfseClient $client, XmlSignerInterface $inner)
                    use ($dps, $beforeNetwork, $session, &$signedXml): array {
                    try {
                        $receipt = $client->emit($dps);
                    } catch (\Throwable $e) {
                        return $this->classifySubmitFailure($e, $session);
                    }
                    if (!self::isFinalSuccess($session)) {
                        return ['outcome' => 'uncertain', 'code' => 'response_status_unexpected', 'receipt' => null];
                    }
                    return ['outcome' => 'accepted', 'code' => null, 'receipt' => $receipt];
                }, static function (string $signed) use ($beforeNetwork, &$signedXml): void {
                    $signedXml = $signed;
                    $beforeNetwork($signed);
                }, $preparedXml);
            });
        $last = $session->lastResponse();
        return $result + ['httpStatus' => $last['status'], 'responseSha256' => $last['sha256'],
            'responseBody' => $last['body'], 'signedXml' => $signedXml, 'fingerprint' => $fingerprint,
            'requests' => $session->started()];
    }

    /**
     * Read-only recovery by DPS identity (HEAD/GET only). Never POSTs.
     * @return array<string,mixed>
     * @throws FiscalCredentialException
     */
    public function consult(FiscalCredentialBinding $binding, string $dpsId): array {
        $session = $this->openSession($binding);
        $result = $this->resolver->withMaterial($binding,
            function (FiscalCredentialMaterial $m, array $meta) use ($binding, $dpsId, $session): array {
                return $this->withFiles($m, $binding, $session, function (NfseClient $client) use ($dpsId, $session): array {
                    try {
                        if (!$client->existsDps($dpsId)) {
                            return ['outcome' => 'absent', 'code' => null, 'receipt' => null];
                        }
                        $key = $client->queryDps($dpsId);
                        $receipt = $client->query($key);
                        if ($receipt->chaveAcesso !== $key) {
                            // Two answers about different documents: authoritative for neither.
                            return ['outcome' => 'uncertain', 'code' => 'access_key_mismatch', 'receipt' => null];
                        }
                    } catch (QueryException $e) {
                        $status = (int)($e->httpStatus ?? 0);
                        return ['outcome' => 'uncertain', 'code' => $status === 404 ? 'consult_not_found' : 'consult_failed',
                            'receipt' => null];
                    } catch (\Throwable $e) {
                        return ['outcome' => 'uncertain', 'code' => 'consult_failed', 'receipt' => null];
                    }
                    if (!self::isFinalSuccess($session)) {
                        return ['outcome' => 'uncertain', 'code' => 'response_status_unexpected', 'receipt' => null];
                    }
                    return ['outcome' => 'accepted', 'code' => null, 'receipt' => $receipt];
                }, null);
            });
        $last = $session->lastResponse();
        return $result + ['httpStatus' => $last['status'], 'responseSha256' => $last['sha256'],
            'responseBody' => $last['body'], 'requests' => $session->started()];
    }

    /**
     * Read-only scan of the DPS numbers the issuer already used (HEAD /dps/{id} only, never
     * POSTs), with one credential read for the whole scan. Probes $start, $start + 1, ...
     * and stops after $window consecutive absent numbers or $max probes.
     * @param callable(int):string $idFor DPS identity of a number
     * @return array<string,mixed> outcome ok | uncertain, code, highestUsed (int|null), checked
     * @throws FiscalCredentialException
     */
    public function probeUsedNumbers(FiscalCredentialBinding $binding, callable $idFor, int $start,
        int $window, int $max): array {
        $session = $this->openSession($binding);
        $result = $this->resolver->withMaterial($binding,
            function (FiscalCredentialMaterial $m, array $meta) use ($binding, $session, $idFor, $start, $window, $max): array {
                return $this->withFiles($m, $binding, $session, static function (NfseClient $client)
                    use ($idFor, $start, $window, $max): array {
                    $highest = null;
                    $absentRun = 0;
                    $checked = 0;
                    for ($n = $start; $checked < $max && $absentRun < $window; $n++) {
                        $checked++;
                        try {
                            $used = $client->existsDps($idFor($n));
                        } catch (\Throwable $e) {
                            return ['outcome' => 'uncertain', 'code' => 'consult_failed', 'highestUsed' => $highest,
                                'checked' => $checked];
                        }
                        if ($used) {
                            $highest = $n;
                            $absentRun = 0;
                        } else {
                            $absentRun++;
                        }
                    }
                    $complete = $absentRun >= $window;
                    return ['outcome' => $complete ? 'ok' : 'uncertain', 'code' => $complete ? null : 'probe_limit_reached',
                        'highestUsed' => $highest, 'checked' => $checked];
                }, null);
            });
        return $result + ['requests' => $session->started()];
    }

    /** The last wire answer behind a "receipt" must be a final 2xx, whatever the library parsed. */
    private static function isFinalSuccess(FiscalSubmissionTransport $session): bool {
        $status = $session->lastResponse()['status'];
        return $status !== null && $status >= 200 && $status < 300;
    }

    /**
     * Environment gate: a known environment, the signing purpose and that environment's own
     * opt-in. Returns a fresh transport session bound to exactly that environment.
     */
    private function openSession(FiscalCredentialBinding $b): FiscalSubmissionTransport {
        if (!isset(self::SCHEMA_RELEASES[$b->environment])) {
            throw new DomainException('environment_invalid');
        }
        if ($b->purpose !== 'dps-signing') {
            throw new DomainException('invalid_credential_scope');
        }
        if (!$this->transport->enabledFor($b->environment)) {
            throw new DomainException($b->environment . '_submission_disabled');
        }
        $session = $this->transport->session($b->environment);
        $session->requireRuntime();
        return $session;
    }

    /** Official client configuration of the environment; never a caller-supplied endpoint. */
    public static function environmentConfig(string $environment): EnvironmentConfig {
        $release = self::SCHEMA_RELEASES[$environment] ?? null;
        if ($release === null) {
            throw new DomainException('environment_invalid');
        }
        $env = new EnvironmentConfig($environment === 'restricted', null, 30, $release);
        if ($env->baseUrl !== FiscalSubmissionTransport::BASES[$environment]) {
            throw new DomainException('environment_invalid');
        }
        return $env;
    }

    /** @return array<string,mixed> */
    private function classifySubmitFailure(\Throwable $e, FiscalSubmissionTransport $session): array {
        if ($session->started() === 0) {
            // Nothing reached the wire (signing, guard or evidence persistence failed).
            $code = $e instanceof DomainException && preg_match('/^[a-z_]{3,48}$/D', $e->getMessage()) === 1
                ? $e->getMessage() : 'signing_failed';
            return ['outcome' => 'not_sent', 'code' => $code, 'receipt' => null];
        }
        if ($e instanceof IssuanceException) {
            $status = (int)($e->httpStatus ?? 0);
            if ($status >= 400 && $status < 500 && !in_array($status, self::AMBIGUOUS_CLIENT_STATUSES, true)) {
                return ['outcome' => 'rejected', 'code' => 'gateway_rejected_' . $status, 'receipt' => null];
            }
            return ['outcome' => 'uncertain', 'code' => 'gateway_status_' . ($status > 0 ? $status : 'unknown'),
                'receipt' => null];
        }
        // Timeouts, transport failures, unreadable or incomplete 2xx responses.
        return ['outcome' => 'uncertain', 'code' => 'response_ambiguous', 'receipt' => null];
    }

    /**
     * @param callable(NfseClient, XmlSignerInterface):array<string,mixed> $operation
     * @param (callable(string):void)|null $onSigned
     * @return array<string,mixed>
     */
    private function withFiles(FiscalCredentialMaterial $m, FiscalCredentialBinding $b,
        FiscalSubmissionTransport $session, callable $operation, ?callable $onSigned,
        ?string $preparedXml = null): array {
        $parts = [];
        if (!@openssl_pkcs12_read($m->container(), $parts, $m->password())
            || !isset($parts['cert'], $parts['pkey'])) {
            throw new FiscalCredentialException('credential_container_or_password_invalid');
        }
        $old = umask(0077);
        $dir = sys_get_temp_dir() . '/lfn-sub-' . bin2hex(random_bytes(12));
        $files = [];
        try {
            if (!@mkdir($dir, 0700)) {
                throw new FiscalCredentialException('credential_workspace_unavailable');
            }
            $write = static function (string $name, string $data) use ($dir, &$files): string {
                $path = $dir . '/' . $name;
                $files[] = $path;
                if (file_put_contents($path, $data) === false) {
                    throw new FiscalCredentialException('credential_workspace_unavailable');
                }
                chmod($path, 0600);
                return $path;
            };
            $pfxPath = $write('certificate.pfx', $m->container());
            $certPath = $write('transport-cert.pem', (string)$parts['cert']);
            $keyPath = $write('transport-key.pem', (string)$parts['pkey']);
            $password = $m->password();
            $store = new class($b->issuerCnpj, $pfxPath, $password) implements SecretStoreInterface {
                public function __construct(private string $cnpj, private string $pfx, private string $password) {}
                public function get(string $path): array {
                    if ($path !== 'pfx/' . $this->cnpj) {
                        throw new DomainException('secret_scope_denied');
                    }
                    return ['pfx_path' => $this->pfx, 'password' => $this->password];
                }
                public function put(string $path, array $data): void {
                    throw new DomainException('secret_store_read_only');
                }
                public function delete(string $path): void {
                    throw new DomainException('secret_store_read_only');
                }
            };
            $inner = new DpsSigner($store);
            $signer = new class($inner, $onSigned, $preparedXml) implements XmlSignerInterface {
                /** @param (callable(string):void)|null $onSigned */
                public function __construct(private XmlSignerInterface $inner, private $onSigned,
                    private ?string $preparedXml) {}
                public function sign(string $xml, string $cnpj): string {
                    // Sign exactly the document that was validated and hashed during preparation,
                    // never whatever the client rebuilt (it could differ in any non-identity field).
                    $signed = $this->inner->sign($this->preparedXml ?? $xml, $cnpj);
                    if ($this->onSigned !== null) {
                        ($this->onSigned)($signed);
                    }
                    return $signed;
                }
            };
            $env = self::environmentConfig($b->environment);
            $cert = new CertConfig($b->issuerCnpj, $pfxPath, 'unused', $certPath, $keyPath);
            $client = new NfseClient($env, $cert, $store, $signer, null, $session->asHttpTransport(),
                DpsPreparationService::APPLICATION_VERSION);
            return $operation($client, $signer);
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
            unset($parts, $password);
        }
    }
}
