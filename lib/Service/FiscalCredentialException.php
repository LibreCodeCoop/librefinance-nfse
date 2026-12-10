<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use DomainException;

/** Carries only a stable, non-secret diagnostic code as its message. */
final class FiscalCredentialException extends DomainException {
    public function __construct(string $code) {
        parent::__construct($code);
    }
}
