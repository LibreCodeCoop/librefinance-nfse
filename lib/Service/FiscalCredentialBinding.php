<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

/**
 * Exact, server-derived scope of one fiscal certificate revision. The
 * credential revision is the immutable identifier of the stored reference
 * `nc-secret:<space>:<company>:<revision>`; rotation means a new identifier and
 * a new issuer profile revision. Never built from a request-supplied path.
 */
final class FiscalCredentialBinding {
    public const PURPOSES = ['dps-signing'];
    public const ENVIRONMENTS = ['production', 'restricted'];
    private const REFERENCE = '/^nc-secret:([1-9][0-9]{0,9}):([1-9][0-9]{0,9}):([A-Za-z0-9_.-]{8,64})$/D';

    public function __construct(
        public readonly int $spaceId,
        public readonly int $companyId,
        public readonly string $issuerCnpj,
        public readonly string $environment,
        public readonly string $purpose,
        public readonly int $profileRevision,
        public readonly string $credentialRevision,
    ) {
        if ($spaceId < 1 || $companyId < 1 || $profileRevision < 1
            || !preg_match('/^[0-9]{14}$/D', $issuerCnpj)
            || !in_array($environment, self::ENVIRONMENTS, true)
            || !in_array($purpose, self::PURPOSES, true)
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{7,63}$/D', $credentialRevision)) {
            throw new FiscalCredentialException('invalid_credential_scope');
        }
    }

    /** Parses a stored reference and requires it to match the exact space/company. */
    public static function fromReference(string $reference, int $spaceId, int $companyId,
        string $issuerCnpj, string $environment, string $purpose, int $profileRevision): self {
        if (!preg_match(self::REFERENCE, $reference, $m)) {
            throw new FiscalCredentialException('invalid_credential_reference');
        }
        if ((int)$m[1] !== $spaceId || (int)$m[2] !== $companyId) {
            throw new FiscalCredentialException('credential_scope_mismatch');
        }
        return new self($spaceId, $companyId, $issuerCnpj, $environment, $purpose,
            $profileRevision, $m[3]);
    }
}
