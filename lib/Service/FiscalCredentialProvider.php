<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

/**
 * Read-only provider contract. Internal only: never exposed through HTTP and
 * never given a caller-supplied path, URL or vault identifier.
 */
interface FiscalCredentialProvider {
    /**
     * Non-secret binding manifest. Must not read secret material.
     * @return array<string,mixed>
     * @throws FiscalCredentialException
     */
    public function manifest(FiscalCredentialBinding $binding): array;

    /** @throws FiscalCredentialException */
    public function material(FiscalCredentialBinding $binding): FiscalCredentialMaterial;
}
