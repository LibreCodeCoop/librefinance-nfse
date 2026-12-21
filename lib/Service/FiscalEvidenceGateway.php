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
use LibreCodeCoop\NfsePHP\Exception\CancellationException;
use LibreCodeCoop\NfsePHP\Exception\QueryException;
use LibreCodeCoop\NfsePHP\Http\NfseClient;
use LibreCodeCoop\NfsePHP\Xml\DpsSigner;

/**
 * Adapter over the pinned nfse-php NfseClient for evidence retrieval and
 * cancellation, for the environment of the credential binding (restricted or
 * production), each with its fixed official host and its own server-owned
 * opt-in (no caller-supplied endpoint). Secret material comes solely from
 * FiscalCredentialResolver::withMaterial, lives in memory plus short-lived 0600
 * files in a private 0700 directory (required by the pinned signer and TLS
 * transport) and is removed before returning. Only stable codes leave this
 * class; library and upstream messages are never propagated.
 *
 * It never emits: only existence/read lookups and event registration (cancel).
 * Nothing here asserts official authorization or schema compatibility.
 */
final class FiscalEvidenceGateway {
    public const CANCEL_EVENT_TYPE = 101101;
    private const AMBIGUOUS_CLIENT_STATUSES = [408, 409, 425, 429];
    /** environment => DPS schema release of the official host (see FiscalSubmissionGateway). */
    public const SCHEMA_RELEASES = [
        'restricted' => '20261208', // EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261208 (vendor loads lazily)
        'production' => '20260209', // EnvironmentConfig::SCHEMA_RELEASE_PRODUCTION_20260209
    ];

    public function __construct(private FiscalCredentialResolver $resolver,
        private FiscalEvidenceTransport $transport) {}

    /** Whether the server-owned opt-in of the environment is on (restricted by default). */
    public function enabled(string $environment = 'restricted'): bool {
        return $this->transport->enabledFor($environment);
    }

    /**
     * Read-only recovery by DPS identity (HEAD/GET only; never POSTs), followed by the
     * local printable rendering of the authoritative XML.
     * outcome: accepted | absent | uncertain
     * @return array<string,mixed>
     * @throws FiscalCredentialException
     */
    public function retrieve(FiscalCredentialBinding $binding, string $dpsId): array {
        $session = $this->openSession($binding, false);
        $result = $this->resolver->withMaterial($binding,
            function (FiscalCredentialMaterial $m, array $meta) use ($binding, $dpsId, $session): array {
                $out = $this->withFiles($m, $binding, $session, function (NfseClient $client) use ($dpsId, $session): array {
                    try {
                        if (!$client->existsDps($dpsId)) {
                            return ['outcome' => 'absent', 'code' => null, 'receipt' => null];
                        }
                        $key = $client->queryDps($dpsId);
                        $receipt = $client->query($key);
                        if ($receipt->chaveAcesso !== $key) {
                            return ['outcome' => 'uncertain', 'code' => 'access_key_mismatch', 'receipt' => null];
                        }
                    } catch (QueryException $e) {
                        return ['outcome' => 'uncertain',
                            'code' => (int)($e->httpStatus ?? 0) === 404 ? 'consult_not_found' : 'consult_failed',
                            'receipt' => null];
                    } catch (\Throwable $e) {
                        return ['outcome' => 'uncertain', 'code' => 'consult_failed', 'receipt' => null];
                    }
                    if (!self::isFinalSuccess($session)) {
                        return ['outcome' => 'uncertain', 'code' => 'response_status_unexpected', 'receipt' => null];
                    }
                    $danfse = null;
                    $danfseCode = 'nfse_xml_unavailable';
                    $xml = $receipt->rawXml;
                    if (is_string($xml) && trim($xml) !== '') {
                        try {
                            $pdf = $client->getDanfse($xml);
                            if (is_string($pdf) && $pdf !== '') {
                                $danfse = $pdf;
                                $danfseCode = null;
                            } else {
                                $danfseCode = 'danfse_unavailable';
                            }
                        } catch (\Throwable $e) {
                            $danfseCode = 'danfse_unavailable';
                        }
                    }
                    return ['outcome' => 'accepted', 'code' => null, 'receipt' => $receipt,
                        'danfse' => $danfse, 'danfseCode' => $danfseCode];
                }, null);
                return $out;
            });
        $last = $session->lastResponse();
        return $result + ['httpStatus' => $last['status'], 'responseSha256' => $last['sha256'],
            'responseBody' => $last['body'], 'requests' => $session->started()];
    }

    /**
     * Read-only lookup of the cancellation event of a document (GET only).
     * outcome: registered | absent | uncertain
     * @return array<string,mixed>
     * @throws FiscalCredentialException
     */
    public function lookupCancellation(FiscalCredentialBinding $binding, string $accessKey): array {
        $session = $this->openSession($binding, false);
        $result = $this->resolver->withMaterial($binding,
            function (FiscalCredentialMaterial $m, array $meta) use ($binding, $accessKey, $session): array {
                return $this->withFiles($m, $binding, $session, function (NfseClient $client) use ($accessKey, $session): array {
                    try {
                        $event = $client->queryEvent($accessKey, self::CANCEL_EVENT_TYPE, 1);
                    } catch (QueryException $e) {
                        if ((int)($e->httpStatus ?? 0) === 404) {
                            return ['outcome' => 'absent', 'code' => null, 'xml' => null];
                        }
                        return ['outcome' => 'uncertain', 'code' => 'consult_failed', 'xml' => null];
                    } catch (\Throwable $e) {
                        return ['outcome' => 'uncertain', 'code' => 'consult_failed', 'xml' => null];
                    }
                    if (!self::isFinalSuccess($session)) {
                        return ['outcome' => 'uncertain', 'code' => 'response_status_unexpected', 'xml' => null];
                    }
                    $xml = $event->rawXml;
                    if (!self::eventBelongsTo($xml, $accessKey)) {
                        return ['outcome' => 'uncertain', 'code' => 'event_identity_mismatch', 'xml' => null];
                    }
                    return ['outcome' => 'registered', 'code' => null, 'xml' => $xml];
                }, null);
            });
        $last = $session->lastResponse();
        return $result + ['httpStatus' => $last['status'], 'responseSha256' => $last['sha256'],
            'responseBody' => $last['body'], 'requests' => $session->started()];
    }

    /**
     * Registers the cancellation event (the only POST this class can issue).
     * outcome: registered | rejected | uncertain | not_sent
     * @param callable(string):void $beforeNetwork receives the signed event XML after signing and
     *        before any network I/O; it must persist the evidence and may throw to block the wire.
     * @return array<string,mixed>
     * @throws FiscalCredentialException
     */
    public function cancel(FiscalCredentialBinding $binding, string $accessKey, string $reasonCode,
        string $reason, callable $beforeNetwork): array {
        $session = $this->openSession($binding, true);
        $signedXml = null;
        $fingerprint = null;
        $result = $this->resolver->withMaterial($binding,
            function (FiscalCredentialMaterial $m, array $meta) use ($binding, $accessKey, $reasonCode, $reason, $beforeNetwork, $session, &$signedXml, &$fingerprint): array {
                $fingerprint = is_string($meta['fingerprintSha256'] ?? null) ? $meta['fingerprintSha256'] : null;
                return $this->withFiles($m, $binding, $session, function (NfseClient $client) use ($accessKey, $reasonCode, $reason, $session): array {
                    try {
                        $client->cancelWithReason($accessKey, $reasonCode, $reason);
                    } catch (\Throwable $e) {
                        return $this->classifyCancelFailure($e, $session);
                    }
                    if (!self::isFinalSuccess($session)) {
                        return ['outcome' => 'uncertain', 'code' => 'response_status_unexpected'];
                    }
                    $eventXml = null;
                    if (self::bodyDeclaresFailure($session, $accessKey, $eventXml)) {
                        return ['outcome' => 'uncertain', 'code' => 'response_status_unexpected'];
                    }
                    return ['outcome' => 'registered', 'code' => null, 'eventXml' => $eventXml];
                }, static function (string $signed) use ($beforeNetwork, &$signedXml): void {
                    $signedXml = $signed;
                    $beforeNetwork($signed);
                });
            });
        $last = $session->lastResponse();
        return $result + ['httpStatus' => $last['status'], 'responseSha256' => $last['sha256'],
            'responseBody' => $last['body'], 'signedXml' => $signedXml, 'fingerprint' => $fingerprint,
            'requests' => $session->started()];
    }

    private static function isFinalSuccess(FiscalEvidenceTransport $session): bool {
        $status = $session->lastResponse()['status'];
        return $status !== null && $status >= 200 && $status < 300;
    }

    /** Upper bound of the decompressed event XML of a cancellation answer. */
    private const EVENT_XML_MAX = 1048576;

    /**
     * Whether a 2xx answer to the cancellation POST does NOT prove the registration. SEFIN answers
     * HTTP 201 with {"eventoXmlGZipB64": "..."} (the registered event, gzip + base64) and no `sucesso`:
     * - not JSON, or a non-empty `erro`/`erros` => failure (ambiguous);
     * - `sucesso` === true => registered (legacy / fake shape);
     * - otherwise registered only when eventoXmlGZipB64 decodes (strict base64, bounded gzip) to an XML
     *   event, without DOCTYPE, for exactly this access key (eventBelongsTo()); $eventXml then receives it.
     */
    private static function bodyDeclaresFailure(FiscalEvidenceTransport $session, string $accessKey,
        ?string &$eventXml = null): bool {
        $eventXml = null;
        $decoded = json_decode((string)$session->lastResponse()['body'], true);
        if (!is_array($decoded)) {
            return true;
        }
        foreach (['erro', 'erros', 'Erro', 'Erros'] as $k) {
            if (!empty($decoded[$k])) {
                return true;
            }
        }
        $xml = self::decodeEventXml($decoded['eventoXmlGZipB64'] ?? null);
        if (($decoded['sucesso'] ?? null) === true) {
            if ($xml !== null && self::eventBelongsTo($xml, $accessKey)) {
                $eventXml = $xml;
            }
            return false;
        }
        if ($xml === null || !self::eventBelongsTo($xml, $accessKey)) {
            return true;
        }
        $eventXml = $xml;
        return false;
    }

    /** Strict base64, then gzip decoded with a size bound; null when anything does not fit. */
    private static function decodeEventXml(mixed $b64): ?string {
        if (!is_string($b64) || $b64 === '' || strlen($b64) > 4 * self::EVENT_XML_MAX) {
            return null;
        }
        $gz = base64_decode($b64, true);
        if ($gz === false || $gz === '') {
            return null;
        }
        $xml = @gzdecode($gz, self::EVENT_XML_MAX);
        if (!is_string($xml) || $xml === '' || strlen($xml) >= self::EVENT_XML_MAX) {
            return null;
        }
        return $xml;
    }

    /** The event XML must be well formed, free of DOCTYPE, and carry exactly this access key. */
    private static function eventBelongsTo(string $xml, string $accessKey): bool {
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = new \DOMDocument();
            if (preg_match('/<!DOCTYPE/i', $xml) === 1 || !$doc->loadXML($xml, LIBXML_NONET)
                || $doc->doctype !== null) {
                return false;
            }
            $xp = new \DOMXPath($doc);
            $n = $xp->query('//*[local-name()="chNFSe"]')->item(0);
            $seq = $xp->query('//*[local-name()="nSeqEvento"]')->item(0);
            return $n !== null && trim($n->textContent) === $accessKey
                && $seq !== null && trim($seq->textContent) === '1'
                && $xp->query('//*[local-name()="e' . self::CANCEL_EVENT_TYPE . '"]')->length === 1;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Environment gate: a known environment, the signing purpose and that environment's own
     * opt-in. Returns a fresh transport session bound to exactly that environment.
     */
    private function openSession(FiscalCredentialBinding $b, bool $allowEventPost): FiscalEvidenceTransport {
        if (!isset(self::SCHEMA_RELEASES[$b->environment])) {
            throw new DomainException('environment_invalid');
        }
        if ($b->purpose !== 'dps-signing') {
            throw new DomainException('invalid_credential_scope');
        }
        if (!$this->transport->enabledFor($b->environment)) {
            throw new DomainException($b->environment . '_submission_disabled');
        }
        $session = $this->transport->session($allowEventPost, $b->environment);
        $session->requireRuntime();
        return $session;
    }

    /** @return array<string,mixed> */
    private function classifyCancelFailure(\Throwable $e, FiscalEvidenceTransport $session): array {
        if ($session->started() === 0) {
            $code = $e instanceof DomainException && preg_match('/^[a-z_]{3,48}$/D', $e->getMessage()) === 1
                ? $e->getMessage() : 'signing_failed';
            return ['outcome' => 'not_sent', 'code' => $code];
        }
        if ($e instanceof CancellationException) {
            $status = (int)($e->httpStatus ?? 0);
            if ($status >= 400 && $status < 500 && !in_array($status, self::AMBIGUOUS_CLIENT_STATUSES, true)) {
                return ['outcome' => 'rejected', 'code' => 'gateway_rejected_' . $status];
            }
            return ['outcome' => 'uncertain', 'code' => 'gateway_status_' . ($status > 0 ? $status : 'unknown')];
        }
        return ['outcome' => 'uncertain', 'code' => 'response_ambiguous'];
    }

    /**
     * @param callable(NfseClient):array<string,mixed> $operation
     * @param (callable(string):void)|null $onSigned
     * @return array<string,mixed>
     */
    private function withFiles(FiscalCredentialMaterial $m, FiscalCredentialBinding $b,
        FiscalEvidenceTransport $session, callable $operation, ?callable $onSigned): array {
        $parts = [];
        if (!@openssl_pkcs12_read($m->container(), $parts, $m->password())
            || !isset($parts['cert'], $parts['pkey'])) {
            throw new FiscalCredentialException('credential_container_or_password_invalid');
        }
        $old = umask(0077);
        $dir = sys_get_temp_dir() . '/lfn-evi-' . bin2hex(random_bytes(12));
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
            $signer = new class($inner, $onSigned) implements XmlSignerInterface {
                /** @param (callable(string):void)|null $onSigned */
                public function __construct(private XmlSignerInterface $inner, private $onSigned) {}
                public function sign(string $xml, string $cnpj): string {
                    $signed = $this->inner->sign($xml, $cnpj);
                    if ($this->onSigned !== null) {
                        ($this->onSigned)($signed);
                    }
                    return $signed;
                }
            };
            $env = new EnvironmentConfig($b->environment === 'restricted', null, 30, self::SCHEMA_RELEASES[$b->environment]);
            if ($env->baseUrl !== FiscalEvidenceTransport::BASES[$b->environment]) {
                throw new DomainException('environment_invalid');
            }
            $cert = new CertConfig($b->issuerCnpj, $pfxPath, 'unused', $certPath, $keyPath);
            $client = new NfseClient($env, $cert, $store, $signer, null, $session->asHttpTransport(),
                DpsPreparationService::APPLICATION_VERSION);
            return $operation($client);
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
