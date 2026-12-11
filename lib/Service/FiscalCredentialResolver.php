<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

/**
 * Internal resolver for fiscal certificate revisions. NOT an authorization
 * boundary: callers must first authorize the actor through the core public API
 * (see FiscalCredentialReadinessService). Anything running in the same PHP
 * process can call it, so it is only trusted code, never an HTTP surface.
 *
 * Order: non-secret manifest binding/status checks first; secret material is
 * read only for an active, exactly matching binding, used for one operation and
 * wiped. Nothing is cached. Technical validation only: no claim of ICP-Brasil
 * chain trust, revocation status or issuance eligibility.
 */
final class FiscalCredentialResolver {
    public function __construct(private FiscalCredentialProvider $provider) {}

    /**
     * Validates one revision and returns safe, non-secret readiness metadata.
     * @return array<string,mixed>
     * @throws FiscalCredentialException
     */
    public function inspect(FiscalCredentialBinding $binding, ?int $now = null): array {
        return $this->withMaterial($binding,
            static fn(FiscalCredentialMaterial $m, array $meta): array => $meta, $now);
    }

    /**
     * Handoff for a future signer: the consumer receives validated material and
     * the safe metadata; the material is wiped when the consumer returns.
     * @template T
     * @param callable(FiscalCredentialMaterial,array<string,mixed>):T $consumer
     * @return T
     * @throws FiscalCredentialException
     */
    public function withMaterial(FiscalCredentialBinding $binding, callable $consumer, ?int $now = null): mixed {
        $this->checkManifest($this->provider->manifest($binding), $binding);
        $material = $this->provider->material($binding);
        try {
            $meta = self::validate($material->container(), $material->password(),
                $binding->issuerCnpj, $now ?? time());
            return $consumer($material, $meta);
        } finally {
            $material->wipe();
        }
    }

    /** @param array<string,mixed> $m */
    private function checkManifest(array $m, FiscalCredentialBinding $b): void {
        if (($m['schema'] ?? null) !== 1
            || ($m['spaceId'] ?? null) !== $b->spaceId
            || ($m['companyId'] ?? null) !== $b->companyId
            || ($m['issuerCnpj'] ?? null) !== $b->issuerCnpj
            || ($m['environment'] ?? null) !== $b->environment
            || ($m['purpose'] ?? null) !== $b->purpose
            || ($m['credentialRevision'] ?? null) !== $b->credentialRevision) {
            throw new FiscalCredentialException('credential_binding_mismatch');
        }
        $status = $m['status'] ?? null;
        if ($status === 'revoked') {
            throw new FiscalCredentialException('credential_revoked');
        }
        if ($status === 'disabled') {
            throw new FiscalCredentialException('credential_disabled');
        }
        if ($status === 'superseded') {
            throw new FiscalCredentialException('credential_stale');
        }
        if ($status !== 'active') {
            throw new FiscalCredentialException('credential_manifest_invalid');
        }
    }

    /**
     * @return array<string,mixed> safe metadata only
     * @throws FiscalCredentialException
     */
    public static function validate(string $pfx, string $password, string $issuerCnpj, int $now): array {
        $parts = [];
        self::drain();
        if (!function_exists('openssl_pkcs12_read') || !@openssl_pkcs12_read($pfx, $parts, $password)
            || !isset($parts['cert'], $parts['pkey'])) {
            self::drain();
            throw new FiscalCredentialException('credential_container_or_password_invalid');
        }
        return self::validateParts((string)$parts['cert'], (string)$parts['pkey'], $issuerCnpj, $now);
    }

    /**
     * @return array<string,mixed>
     * @throws FiscalCredentialException
     */
    public static function validateParts(string $certPem, string $keyPem, string $issuerCnpj, int $now): array {
        self::drain();
        $cert = @openssl_x509_read($certPem);
        $key = @openssl_pkey_get_private($keyPem);
        $info = $cert === false ? false : @openssl_x509_parse($cert);
        if ($cert === false || $key === false || !is_array($info)) {
            self::drain();
            throw new FiscalCredentialException('certificate_unreadable');
        }
        if (!@openssl_x509_check_private_key($cert, $key)) {
            self::drain();
            throw new FiscalCredentialException('private_key_mismatch');
        }
        $from = (int)($info['validFrom_time_t'] ?? 0);
        $to = (int)($info['validTo_time_t'] ?? 0);
        if ($from < 1 || $to < 1) {
            throw new FiscalCredentialException('certificate_unreadable');
        }
        if ($now < $from) {
            throw new FiscalCredentialException('certificate_not_yet_valid');
        }
        if ($now > $to) {
            throw new FiscalCredentialException('certificate_expired');
        }
        // Identity: the issuer CNPJ must appear as a whole 14-digit number in
        // the subject (ICP-Brasil style "NAME:<CNPJ>" common name). otherName
        // OIDs in the SAN are not decoded here.
        $subject = '';
        foreach ((array)($info['subject'] ?? []) as $value) {
            $subject .= ' ' . implode(' ', (array)$value);
        }
        if (!preg_match('/(?<![0-9])' . preg_quote($issuerCnpj, '/') . '(?![0-9])/D', $subject)) {
            throw new FiscalCredentialException('certificate_issuer_mismatch');
        }
        $fingerprint = @openssl_x509_fingerprint($cert, 'sha256');
        return [
            'credentialReady' => true,
            'validFrom' => $from,
            'validTo' => $to,
            'fingerprintSha256' => is_string($fingerprint) ? $fingerprint : null,
            'technicalChecksOnly' => true,
            'trustAssessed' => false,
            'eligibleToEmit' => false,
        ];
    }

    private static function drain(): void {
        while (openssl_error_string() !== false) {
        }
    }
}
