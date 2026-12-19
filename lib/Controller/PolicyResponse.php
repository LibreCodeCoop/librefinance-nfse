<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Controller;

use DomainException;
use OCP\AppFramework\Http\JSONResponse;

/** Error mapping shared by the category issuance, tax association and approximate tax endpoints. */
final class PolicyResponse {
    public static function of(callable $work, int $status = 200): JSONResponse {
        try {
            return new JSONResponse($work(), $status);
        } catch (DomainException $e) {
            $code = $e->getMessage();
            return new JSONResponse(['error' => $code], match ($code) {
                'space_not_found', 'module_not_found', 'company_not_found', 'tax_association_not_found' => 404,
                'permission_denied', 'module_disabled' => 403,
                'revision_conflict', 'tax_association_exists', 'approximate_source_duplicate' => 409,
                'authentication_required' => 401,
                default => 422,
            });
        }
    }
}
