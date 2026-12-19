<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Controller;

use DomainException;
use OCA\LibreFinanceNfse\Service\InvoiceNfseService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * API-only NFS-e from a core sales invoice. Submission and cancellation go through the existing
 * services: each SEFIN environment keeps its server-owned opt-in (default off) and the literal
 * authorization flags (authorizeRestrictedSubmission / authorizeProductionSubmission,
 * authorizeRestrictedCancellation / authorizeProductionCancellation), read raw from the request.
 */
final class InvoiceNfseController extends Controller {
    private const DOC = ['documentId' => '[0-9]+'];

    public function __construct(string $appName, IRequest $request, private InvoiceNfseService $nfse) {
        parent::__construct($appName, $request);
    }

    /** Emit (draft from the invoice) or re-emit after a rejection/cancellation; replays the active one. */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/invoices/{documentId}/nfse',
        requirements: self::DOC)]
    public function create(int $spaceId, int $companyId, int $documentId, string $issuerCnpj = ''): JSONResponse {
        return $this->respond(function () use ($spaceId, $companyId, $documentId, $issuerCnpj): JSONResponse {
            $r = $this->nfse->create($spaceId, $companyId, $documentId, $issuerCnpj, $this->facts());
            return new JSONResponse($r, ($r['replayed'] ?? false) ? 200 : 201);
        });
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/invoices/{documentId}/nfse',
        requirements: self::DOC)]
    public function show(int $spaceId, int $companyId, int $documentId): JSONResponse {
        return $this->respond(fn(): JSONResponse => new JSONResponse(
            $this->nfse->status($spaceId, $companyId, $documentId), 200));
    }

    /** ?ids=1,2,3 (string, not an int array: Nextcloud rejects some out-of-range ints before the controller). */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/invoice-nfse')]
    public function index(int $spaceId, int $companyId, string $ids = ''): JSONResponse {
        return $this->respond(fn(): JSONResponse => new JSONResponse(
            $this->nfse->statuses($spaceId, $companyId, $ids), 200));
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/invoices/{documentId}/nfse/submit',
        requirements: self::DOC)]
    public function submit(int $spaceId, int $companyId, int $documentId, string $issuerCnpj = '',
        int $expectedProfileRevision = 0): JSONResponse {
        return $this->respond(function () use ($spaceId, $companyId, $documentId, $issuerCnpj,
            $expectedProfileRevision): JSONResponse {
            // Raw values, deliberately NOT typed bool parameters: only a literal JSON true passes.
            $r = $this->nfse->submit($spaceId, $companyId, $documentId, $issuerCnpj,
                $this->request->getParam('authorizeRestrictedSubmission'), $expectedProfileRevision, $this->facts(),
                $this->request->getParam('authorizeProductionSubmission'));
            if (!isset($r['submission'])) {
                // Preparation refused (offline, nothing reserved or sent): as the draft submit route.
                $stale = array_intersect(['stale_draft_revision', 'stale_profile_revision', 'profile_revision_changed'],
                    is_array($r['codes'] ?? null) ? $r['codes'] : []);
                return new JSONResponse($r, $stale !== [] ? 409 : 422);
            }
            if (($r['recorded'] ?? true) === false) {
                return new JSONResponse($r, 202);
            }
            return new JSONResponse($r, ($r['replayed'] ?? false) ? 200 : match ((string)$r['submission']['status']) {
                'uncertain', 'signing', 'submitting' => 202,
                'rejected', 'not_sent' => 422,
                default => 200,
            });
        });
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/invoices/{documentId}/nfse/cancel',
        requirements: self::DOC)]
    public function cancel(int $spaceId, int $companyId, int $documentId, string $issuerCnpj = '',
        string $environment = '', string $reasonCode = '', string $reason = '',
        string $idempotencyKey = ''): JSONResponse {
        return $this->respond(function () use ($spaceId, $companyId, $documentId, $issuerCnpj, $environment,
            $reasonCode, $reason, $idempotencyKey): JSONResponse {
            $r = $this->nfse->cancel($spaceId, $companyId, $documentId, $issuerCnpj, $environment,
                $this->request->getParam('authorizeRestrictedCancellation'), $reasonCode, $reason, $idempotencyKey,
                $this->request->getParam('authorizeProductionCancellation'));
            if (($r['recorded'] ?? true) === false) {
                return new JSONResponse($r, 202);
            }
            return new JSONResponse($r, ($r['replayed'] ?? false) ? 200 : match ((string)$r['cancellation']['status']) {
                'uncertain', 'signing', 'submitting' => 202,
                'rejected', 'not_sent' => 422,
                default => 200,
            });
        });
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/invoices/{documentId}/nfse/substitute',
        requirements: self::DOC)]
    public function substitute(int $spaceId, int $companyId, int $documentId, string $issuerCnpj = '',
        string $reasonCode = '', string $reason = ''): JSONResponse {
        return $this->respond(fn(): JSONResponse => new JSONResponse($this->nfse->substitute($spaceId, $companyId,
            $documentId, $issuerCnpj, $reasonCode, $reason, $this->facts()), 201));
    }

    /**
     * Discard the active draft (pending substitution, else current emission) while nothing reached SEFIN
     * (no submission, or reserved / not_sent); a new emission may follow. Operator only.
     */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/invoices/{documentId}/nfse/discard',
        requirements: self::DOC)]
    public function discard(int $spaceId, int $companyId, int $documentId, string $issuerCnpj = ''): JSONResponse {
        return $this->respond(fn(): JSONResponse => new JSONResponse($this->nfse->discard($spaceId, $companyId,
            $documentId, $issuerCnpj), 200));
    }

    /**
     * Backfill: (re)store the Nextcloud files (NFS-e XML, DANFSe PDF) of the invoice's accepted NFS-e from its
     * preserved evidence, where the workspace's `nfse` file layout (LibreFinance) says. Operator only; idempotent.
     */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/invoices/{documentId}/nfse/store-files',
        requirements: self::DOC)]
    public function storeFiles(int $spaceId, int $companyId, int $documentId, string $issuerCnpj = ''): JSONResponse {
        return $this->respond(fn(): JSONResponse => new JSONResponse($this->nfse->storeFiles($spaceId, $companyId,
            $documentId, $issuerCnpj), 200));
    }

    /** @return array<string,mixed> */
    private function facts(): array {
        $facts = $this->request->getParam('facts');
        return is_array($facts) ? $facts : [];
    }

    private function respond(callable $work): JSONResponse {
        try {
            return $work();
        } catch (DomainException $e) {
            $code = $e->getMessage();
            return new JSONResponse(['error' => $code], match ($code) {
                'space_not_found', 'module_not_found', 'company_not_found', 'document_not_found', 'draft_not_found',
                    'submission_not_found', 'invoice_nfse_not_found', 'contact_not_found' => 404,
                'permission_denied', 'module_disabled', 'restricted_submission_disabled',
                    'production_submission_disabled', 'artifact_files_disabled' => 403,
                'authentication_required' => 401,
                'consultation_required', 'submission_in_progress', 'submission_state_changed',
                    'submission_environment_mismatch', 'stale_profile_revision', 'stale_draft_revision',
                    'reservation_conflict', 'dps_identity_mismatch', 'idempotency_conflict', 'cancellation_conflict',
                    'access_key_mismatch', 'idempotency_key_conflict', 'submission_not_accepted', 'nfse_not_accepted',
                    'substitution_pending', 'invoice_nfse_conflict', 'invoice_nfse_other_company',
                    'nfse_not_discardable', 'substitution_environment_mismatch', 'evidence_not_retrieved' => 409,
                'library_unavailable', 'runtime_extension_missing', 'evidence_commit_failed',
                    'core_file_store_unsupported' => 503,
                default => 422,
            });
        }
    }
}
