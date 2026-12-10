<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Controller;

use DomainException;
use OCA\LibreFinanceNfse\Service\DpsPreparationService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/** API-only, offline and read-only in effect: POST carries a body, not a mutation. */
final class DpsPreparationController extends Controller {
    public function __construct(string $appName, IRequest $request, private DpsPreparationService $preparation) {
        parent::__construct($appName, $request);
    }

    /** @param array<string,mixed> $facts */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/drafts/{draftId}/prepare-dps')]
    public function prepare(int $spaceId, int $companyId, int $draftId, string $issuerCnpj = '',
        string $expectedRequestHash = '', int $expectedProfileRevision = 0, string $environment = '',
        string $schemaRelease = '', string $fiscalDate = '', array $facts = []): JSONResponse {
        try {
            $result = $this->preparation->prepare($spaceId, $companyId, $draftId, $issuerCnpj,
                $expectedRequestHash, $expectedProfileRevision, $environment, $schemaRelease,
                $fiscalDate, $facts);
            if (($result['prepared'] ?? false) === true) {
                return new JSONResponse($result, 200);
            }
            return new JSONResponse($result, $this->status((string)$result['error'], $result['codes'] ?? []));
        } catch (DomainException $e) {
            return new JSONResponse(['error' => $e->getMessage()], $this->status($e->getMessage(), []));
        }
    }

    /** @param list<string> $codes */
    private function status(string $code, array $codes): int {
        if (array_intersect(['stale_draft_revision', 'stale_profile_revision', 'profile_revision_changed'], $codes) !== []) {
            return 409;
        }
        return match ($code) {
            'space_not_found', 'module_not_found', 'company_not_found', 'draft_not_found' => 404,
            'permission_denied', 'module_disabled' => 403,
            'authentication_required' => 401,
            'library_unavailable', 'runtime_extension_missing' => 503,
            default => 422,
        };
    }
}
