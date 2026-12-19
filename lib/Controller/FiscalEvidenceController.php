<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Controller;

use DomainException;
use OCA\LibreFinanceNfse\Service\FiscalEvidenceService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * API-only. Works in the environment the submission was issued in; each environment has its own
 * server-owned opt-in (default off); production cancellation also needs an explicit production
 * authorization per request, read-only consultation and retrieval only the opt-in.
 */
final class FiscalEvidenceController extends Controller {
    public function __construct(string $appName, IRequest $request, private FiscalEvidenceService $evidence) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/drafts/{draftId}/fiscal-evidence')]
    public function show(int $spaceId, int $companyId, int $draftId): JSONResponse {
        try {
            return new JSONResponse($this->evidence->show($spaceId, $companyId, $draftId), 200);
        } catch (DomainException $e) {
            return $this->error($e);
        }
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/drafts/{draftId}/fiscal-evidence/{artifactId}',
        requirements: ['artifactId' => '[0-9]+'])]
    public function artifact(int $spaceId, int $companyId, int $draftId, int $artifactId): JSONResponse {
        try {
            return new JSONResponse($this->evidence->artifact($spaceId, $companyId, $draftId, $artifactId), 200);
        } catch (DomainException $e) {
            return $this->error($e);
        }
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/drafts/{draftId}/consult-fiscal-evidence')]
    public function consult(int $spaceId, int $companyId, int $draftId): JSONResponse {
        try {
            return new JSONResponse($this->evidence->consult($spaceId, $companyId, $draftId), 200);
        } catch (DomainException $e) {
            return $this->error($e);
        }
    }

    /** Backfill: (re)store the Nextcloud files of an accepted NFS-e from its preserved evidence. Operator only. */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/drafts/{draftId}/store-fiscal-files')]
    public function storeFiles(int $spaceId, int $companyId, int $draftId): JSONResponse {
        try {
            return new JSONResponse($this->evidence->storeFiles($spaceId, $companyId, $draftId), 200);
        } catch (DomainException $e) {
            return $this->error($e);
        }
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/drafts/{draftId}/cancel-fiscal-document')]
    public function cancel(int $spaceId, int $companyId, int $draftId, string $issuerCnpj = '',
        string $environment = '', string $expectedAccessKey = '', string $reasonCode = '',
        string $reason = '', string $idempotencyKey = ''): JSONResponse {
        try {
            // Raw request value, deliberately NOT a typed bool parameter: the framework would
            // coerce strings such as "true"/"1"/"off". Only a literal JSON boolean true passes.
            $authorized = $this->request->getParam('authorizeRestrictedCancellation');
            $productionAuthorized = $this->request->getParam('authorizeProductionCancellation');
            $result = $this->evidence->cancel($spaceId, $companyId, $draftId, $issuerCnpj, $environment,
                $authorized, $expectedAccessKey, $reasonCode, $reason, $idempotencyKey, $productionAuthorized);
            if (($result['recorded'] ?? true) === false) {
                // The wire outcome could not be committed: never report it as final.
                return new JSONResponse($result, 202);
            }
            return new JSONResponse($result, $this->cancellationStatus(
                (string)$result['cancellation']['status'], (bool)($result['replayed'] ?? false)));
        } catch (DomainException $e) {
            return $this->error($e);
        }
    }

    private function error(DomainException $e): JSONResponse {
        return new JSONResponse(['error' => $e->getMessage()], $this->mapStatus($e->getMessage()));
    }

    private function cancellationStatus(string $status, bool $replayed): int {
        if ($replayed) {
            return 200;
        }
        return match ($status) {
            'registered' => 200,
            'uncertain', 'signing', 'submitting' => 202,
            'rejected', 'not_sent' => 422,
            default => 200,
        };
    }

    private function mapStatus(string $code): int {
        return match ($code) {
            'space_not_found', 'module_not_found', 'company_not_found', 'draft_not_found',
                'submission_not_found', 'artifact_not_found' => 404,
            'permission_denied', 'module_disabled', 'restricted_submission_disabled',
                'production_submission_disabled', 'artifact_files_disabled' => 403,
            'authentication_required' => 401,
            'consultation_required', 'submission_in_progress', 'consultation_not_applicable',
                'submission_not_accepted', 'access_key_mismatch', 'cancellation_conflict',
                'idempotency_key_conflict', 'submission_state_changed', 'submission_environment_mismatch',
                'evidence_not_retrieved' => 409,
            'library_unavailable', 'runtime_extension_missing', 'evidence_commit_failed',
                'core_file_store_unsupported' => 503,
            'artifact_integrity_failed' => 500,
            default => 422,
        };
    }
}
