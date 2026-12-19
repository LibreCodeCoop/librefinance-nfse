<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

/** Upstream failure of the ADN distribution API: a stable code and the HTTP status only (never the body). */
final class AdnSyncException extends \DomainException {
    public function __construct(string $code, public readonly ?int $httpStatus) {
        parent::__construct($code);
    }
}
