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

/**
 * API-only. Each SEFIN environment (restricted, production) has its own server-owned opt-in,
 * default off; a production submission also requires an explicit production authorization per
 * request (read-only consultation and numbering sync need only the opt-in).
 */
final class FiscalSubmissionController extends Controller {
    public function __construct(string $appName, IRequest $request, private FiscalSubmissionService $submissions) {
        parent::__construct($appName, $request);
    }

    /**
     * Restricted environment only (kept for existing clients): refuses a production profile.
     * @param array<string,mixed> $facts
     */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/drafts/{draftId}/submit-restricted')]
    public function submit(int $spaceId, int $companyId, int $draftId, string $issuerCnpj = '',
        string $environment = '', string $expectedRequestHash = '',
        int $expectedProfileRevision = 0, string $fiscalDate = '', array $facts = []): JSONResponse {
        return $this->doSubmit($spaceId, $companyId, $draftId, $issuerCnpj, $environment, $expectedRequestHash,
            $expectedProfileRevision, $fiscalDate, $facts, 'restricted');
    }

    /**
     * Submission to the environment of the issuer profile (restricted or production).
     * @param array<string,mixed> $facts
     */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/drafts/{draftId}/submit')]
    public function submitToProfileEnvironment(int $spaceId, int $companyId, int $draftId, string $issuerCnpj = '',
        string $environment = '', string $expectedRequestHash = '',
        int $expectedProfileRevision = 0, string $fiscalDate = '', array $facts = []): JSONResponse {
        return $this->doSubmit($spaceId, $companyId, $draftId, $issuerCnpj, $environment, $expectedRequestHash,
            $expectedProfileRevision, $fiscalDate, $facts, null);
    }

    /** @param array<string,mixed> $facts */
    private function doSubmit(int $spaceId, int $companyId, int $draftId, string $issuerCnpj, string $environment,
        string $expectedRequestHash, int $expectedProfileRevision, string $fiscalDate, array $facts,
        ?string $requiredEnvironment): JSONResponse {
        try {
            // Raw request values, deliberately NOT typed bool parameters: the framework would
            // coerce strings such as "true"/"1"/"off". Only a literal JSON boolean true passes.
            $authorized = $this->request->getParam('authorizeRestrictedSubmission');
            $productionAuthorized = $this->request->getParam('authorizeProductionSubmission');
            $result = $this->submissions->submit($spaceId, $companyId, $draftId, $issuerCnpj, $environment,
                $authorized, $expectedRequestHash, $expectedProfileRevision, $fiscalDate, $facts,
                $productionAuthorized, $requiredEnvironment);
            if (isset($result['submission'])) {
                if (($result['recorded'] ?? true) === false) {
                    // The wire outcome could not be committed: never report it as final.
                    return new JSONResponse($result, 202);
                }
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

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/dps-numbering')]
    public function numbering(int $spaceId, int $companyId, string $issuerCnpj = ''): JSONResponse {
        try {
            return new JSONResponse($this->submissions->numbering($spaceId, $companyId, $issuerCnpj), 200);
        } catch (DomainException $e) {
            return new JSONResponse(['error' => $e->getMessage()], $this->mapStatus($e->getMessage(), []));
        }
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/companies/{companyId}/dps-numbering')]
    public function setLastIssuedNumber(int $spaceId, int $companyId, string $issuerCnpj = ''): JSONResponse {
        try {
            // Raw value: only a JSON integer is accepted (no numeric strings).
            return new JSONResponse($this->submissions->setLastIssuedNumber($spaceId, $companyId, $issuerCnpj,
                $this->request->getParam('lastIssuedNumber')), 200);
        } catch (DomainException $e) {
            return new JSONResponse(['error' => $e->getMessage()], $this->mapStatus($e->getMessage(), []));
        }
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/dps-numbering/sync')]
    public function syncNumbering(int $spaceId, int $companyId, string $issuerCnpj = ''): JSONResponse {
        try {
            return new JSONResponse($this->submissions->syncNumbering($spaceId, $companyId, $issuerCnpj), 200);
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
            'permission_denied', 'module_disabled', 'restricted_submission_disabled',
                'production_submission_disabled' => 403,
            'authentication_required' => 401,
            'consultation_required', 'submission_in_progress', 'consultation_not_applicable',
                'stale_profile_revision', 'stale_draft_revision', 'revision_conflict',
                'reservation_conflict', 'dps_identity_mismatch', 'submission_state_changed',
                'submission_environment_mismatch' => 409,
            'library_unavailable', 'runtime_extension_missing', 'evidence_commit_failed' => 503,
            default => 422,
        };
    }
}
