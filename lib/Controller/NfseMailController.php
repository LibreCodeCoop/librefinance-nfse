<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Controller;

use DomainException;
use OCA\LibreFinanceNfse\Service\InvoiceNfseService;
use OCA\LibreFinanceNfse\Service\NfseMailService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * API-only. E-mail of an accepted NFS-e to its taker (docs/TAKER-EMAIL.md): company settings (automatic sending,
 * default off), manual send / resend (literal JSON `confirmSend: true`) and the send log. Operator only: the
 * settings and the log hold e-mail addresses.
 */
final class NfseMailController extends Controller {
    private const DOC = ['documentId' => '[0-9]+'];
    private const DRAFT = ['draftId' => '[0-9]+'];

    public function __construct(string $appName, IRequest $request, private NfseMailService $mail,
        private InvoiceNfseService $invoices) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/mail-settings')]
    public function settings(int $spaceId, int $companyId, string $issuerCnpj = ''): JSONResponse {
        return $this->respond(fn(): array => $this->mail->settings($spaceId, $companyId, $issuerCnpj));
    }

    /** autoSend is read raw: only a literal JSON boolean is accepted. */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/mail-settings')]
    public function saveSettings(int $spaceId, int $companyId, string $issuerCnpj = '', string $replyTo = '',
        string $subject = '', string $body = ''): JSONResponse {
        return $this->respond(fn(): array => $this->mail->saveSettings($spaceId, $companyId, $issuerCnpj,
            $this->request->getParam('autoSend'), $this->request->getParam('cc'), $this->request->getParam('bcc'),
            $replyTo, $subject, $body));
    }

    /** Send / resend the current accepted NFS-e of a sales invoice. */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/invoices/{documentId}/nfse/email',
        requirements: self::DOC)]
    public function sendInvoice(int $spaceId, int $companyId, int $documentId, string $issuerCnpj = '',
        string $testAddress = '', string $recipientOverride = '', string $overrideReason = ''): JSONResponse {
        return $this->respond(function () use ($spaceId, $companyId, $documentId, $issuerCnpj, $testAddress,
            $recipientOverride, $overrideReason): array {
            $this->mail->authorize($spaceId, $companyId, $issuerCnpj);
            $current = $this->invoices->status($spaceId, $companyId, $documentId)['nfse'] ?? null;
            if (!is_array($current) || ($current['status'] ?? null) !== 'accepted') {
                throw new DomainException('nfse_not_accepted');
            }
            return $this->mail->send($spaceId, $companyId, (int)$current['draftId'], $issuerCnpj,
                $this->request->getParam('confirmSend'), $testAddress, $recipientOverride, $overrideReason, $documentId);
        }, true);
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/invoices/{documentId}/nfse/email-log',
        requirements: self::DOC)]
    public function invoiceLog(int $spaceId, int $companyId, int $documentId, string $issuerCnpj = ''): JSONResponse {
        return $this->respond(fn(): array => $this->mail->logForInvoice($spaceId, $companyId, $documentId, $issuerCnpj));
    }

    /** Send / resend the accepted NFS-e of a draft. */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/drafts/{draftId}/email',
        requirements: self::DRAFT)]
    public function sendDraft(int $spaceId, int $companyId, int $draftId, string $issuerCnpj = '',
        string $testAddress = '', string $recipientOverride = '', string $overrideReason = ''): JSONResponse {
        return $this->respond(fn(): array => $this->mail->send($spaceId, $companyId, $draftId, $issuerCnpj,
            $this->request->getParam('confirmSend'), $testAddress, $recipientOverride, $overrideReason), true);
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/drafts/{draftId}/email-log',
        requirements: self::DRAFT)]
    public function draftLog(int $spaceId, int $companyId, int $draftId, string $issuerCnpj = ''): JSONResponse {
        return $this->respond(fn(): array => $this->mail->logForDraft($spaceId, $companyId, $draftId, $issuerCnpj));
    }

    /** A send that reached the mailer and failed answers 502 with its log entry. */
    private function respond(callable $work, bool $send = false): JSONResponse {
        try {
            $r = $work();
            return new JSONResponse($r, $send && ($r['sent'] ?? true) === false ? 502 : 200);
        } catch (DomainException $e) {
            $code = $e->getMessage();
            return new JSONResponse(['error' => $code], match ($code) {
                'space_not_found', 'module_not_found', 'company_not_found', 'document_not_found', 'draft_not_found',
                    'contact_not_found' => 404,
                'permission_denied', 'module_disabled' => 403,
                'authentication_required' => 401,
                'nfse_not_accepted', 'nfse_cancelled', 'nfse_substituted', 'nfse_not_current',
                    'nfse_cancellation_pending', 'evidence_not_retrieved', 'danfse_not_retrieved',
                    'mail_settings_conflict' => 409,
                'mail_send_limit_reached' => 429,
                'artifact_integrity_failed' => 500,
                default => 422,
            });
        }
    }
}
