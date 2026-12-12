<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Controller;

use DomainException;
use OCA\LibreFinanceNfse\Service\FiscalSubmissionService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/** API-only. Restricted environment only; default off (server-owned opt-in). */
final class FiscalSubmissionController extends Controller {
    public function __construct(string $appName, IRequest $request, private FiscalSubmissionService $submissions) {
        parent::__construct($appName, $request);
    }

    /** @param array<string,mixed> $facts */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/drafts/{draftId}/submit-restricted')]
    public function submit(int $spaceId, int $companyId, int $draftId, string $issuerCnpj = '',
        string $environment = '', bool $authorizeRestrictedSubmission = false, string $expectedRequestHash = '',
        int $expectedProfileRevision = 0, string $fiscalDate = '', array $facts = []): JSONResponse {
        try {
            $result = $this->submissions->submit($spaceId, $companyId, $draftId, $issuerCnpj, $environment,
                $authorizeRestrictedSubmission, $expectedRequestHash, $expectedProfileRevision, $fiscalDate, $facts);
            if (isset($result['submission'])) {
                return new JSONResponse($result, $this->submissionStatus((string)$result['submission']['status'],
                    (bool)($result['replayed'] ?? false)));
            }
            return new JSONResponse($result, $this->mapStatus((string)($result['error'] ?? ''), $result['codes'] ?? []));
        } catch (DomainException $e) {
            return new JSONResponse(['error' => $e->getMessage()], $this->mapStatus($e->getMessage(), []));
        }
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/drafts/{draftId}/submission-status')]
    public function status(int $spaceId, int $companyId, int $draftId): JSONResponse {
        try {
            return new JSONResponse($this->submissions->status($spaceId, $companyId, $draftId), 200);
        } catch (DomainException $e) {
            return new JSONResponse(['error' => $e->getMessage()], $this->mapStatus($e->getMessage(), []));
        }
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/drafts/{draftId}/consult-submission')]
    public function consult(int $spaceId, int $companyId, int $draftId): JSONResponse {
        try {
            return new JSONResponse($this->submissions->consult($spaceId, $companyId, $draftId), 200);
        } catch (DomainException $e) {
            return new JSONResponse(['error' => $e->getMessage()], $this->mapStatus($e->getMessage(), []));
        }
    }

    private function submissionStatus(string $status, bool $replayed): int {
        if ($replayed) {
            return 200;
        }
        return match ($status) {
            'accepted' => 200,
            'uncertain', 'signing', 'submitting' => 202,
            'rejected', 'not_sent' => 422,
            default => 200,
        };
    }

    /** @param list<string> $codes */
    private function mapStatus(string $code, array $codes): int {
        if (array_intersect(['stale_draft_revision', 'stale_profile_revision', 'profile_revision_changed'], $codes) !== []) {
            return 409;
        }
        return match ($code) {
            'space_not_found', 'module_not_found', 'company_not_found', 'draft_not_found',
                'submission_not_found' => 404,
            'permission_denied', 'module_disabled', 'restricted_submission_disabled' => 403,
            'authentication_required' => 401,
            'consultation_required', 'submission_in_progress', 'consultation_not_applicable',
                'stale_profile_revision', 'stale_draft_revision', 'revision_conflict',
                'reservation_conflict', 'dps_identity_mismatch' => 409,
            'library_unavailable', 'runtime_extension_missing' => 503,
            default => 422,
        };
    }
}
