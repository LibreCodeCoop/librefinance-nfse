<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use LogicException;

/**
 * Secret container confined to the internal resolver/consumer boundary. It is
 * never serialized, dumped, cached or returned over HTTP.
 */
final class FiscalCredentialMaterial {
    private ?string $container;
    private ?string $password;

    public function __construct(string $container, string $password) {
        $this->container = $container;
        $this->password = $password;
    }

    public function container(): string {
        return $this->container ?? throw new FiscalCredentialException('credential_material_released');
    }

    public function password(): string {
        return $this->password ?? throw new FiscalCredentialException('credential_material_released');
    }

    public function wipe(): void {
        if (function_exists('sodium_memzero')) {
            if ($this->container !== null) {
                sodium_memzero($this->container);
            }
            if ($this->password !== null) {
                sodium_memzero($this->password);
            }
        }
        $this->container = null;
        $this->password = null;
    }

    public function __debugInfo(): array {
        return ['released' => $this->container === null];
    }

    public function __serialize(): array {
        throw new LogicException('credential_material_not_serializable');
    }

    public function __clone() {
        throw new LogicException('credential_material_not_cloneable');
    }
}
