<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use DomainException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * E-mail of an accepted NFS-e (DANFSe PDF + XML attached) to its taker (docs/TAKER-EMAIL.md), ported from
 * akaunting-nfse (Notifications/NfseIssued, Application/IssuedNfseEmailSender, PostEmissionEmailRecipients,
 * EmailAddressListParser, Jobs/SendIssuedNfseEmail, Listeners/FinishInstallation default template).
 *
 * Sending e-mail to customers is an outward action, so everything is OFF by default:
 *  - automatic sending only when the company setting `autoSend` is on, only for a PRODUCTION NFS-e, once per
 *    accepted NFS-e (unique `auto_key`), when the preserved XML and DANFSe first become available
 *    (FiscalEvidenceService consultation); a failure is logged and never breaks the consultation;
 *  - manual send / resend is an explicit operator action (literal JSON `confirmSend: true`), one log row each;
 *  - a restricted-environment (homologation) NFS-e is never sent to the taker: only to an explicit test address
 *    given by the operator, with `[HOMOLOGAÇÃO]` in the subject and without the company Cc/Bcc;
 *  - a production NFS-e goes only to the resolved taker address (core contact e-mail, else the DPS `toma/email`),
 *    or, in a manual send, to an operator-given override with a required justification recorded in the log.
 * Attachments are the preserved evidence (lfn_fiscal_artifacts, integrity-checked); nothing is downloaded again.
 * Uses Nextcloud's native mailer (OCP\Mail\IMailer: createMessage, createAttachment, send).
 */
final class NfseMailService {
    public const SETTINGS = 'lfn_mail_settings';
    public const LOG = 'lfn_mail_log';
    /** akaunting-nfse Listeners/FinishInstallation::defaultEmailTemplateContent() (pt-BR). */
    public const DEFAULT_SUBJECT = 'NFS-e {nfse_number} emitida';
    public const DEFAULT_BODY = 'Prezado(a) {customer_name},<br><br>Segue a NFS-e nº {nfse_number} referente à fatura '
        . '{invoice_number}.<br><br>Atenciosamente,<br>{company_name}';
    /** akaunting-nfse Notifications/NfseIssued::getTags(). */
    public const PLACEHOLDERS = ['{cnpj}', '{nfse_issue_year}', '{nfse_issue_month}', '{nfse_issue_day}',
        '{nfse_issue_month_name}', '{invoice_number}', '{invoice_due_date}', '{nfse_number}', '{chave_acesso}',
        '{invoice_amount_due}', '{customer_name}', '{company_name}', '{company_contact_name}',
        '{company_contact_email}', '{company_contact_phone}', '{nfse_issue_date}'];
    /** akaunting-nfse Support/CustomerEmailPreferences::save(): body markup kept, attributes dropped. */
    public const BODY_TAGS = '<p><br><div><strong><b><em><i><u><ol><ul><li>';
    public const BODY_MAX = 12000;
    public const SUBJECT_MAX = 255;
    /** Company Cc and Bcc: a few addresses each. */
    public const COPIES_MAX = 5;
    public const HOMOLOGATION_PREFIX = '[HOMOLOGAÇÃO] ';
    /** Manual sends per NFS-e in 24 hours. */
    public const MANUAL_LIMIT = 10;
    public const MONTHS = [1 => 'janeiro', 2 => 'fevereiro', 3 => 'março', 4 => 'abril', 5 => 'maio', 6 => 'junho',
        7 => 'julho', 8 => 'agosto', 9 => 'setembro', 10 => 'outubro', 11 => 'novembro', 12 => 'dezembro'];
    private const INVOICE_LINKS = 'lfn_invoice_nfse';

    /**
     * Registered explicitly in Application; typed loosely, like FiscalEvidenceService's scope doubles, so the
     * installed suite can drive the real logic with synthetic doubles.
     * @param object $finance FinanceApi: requireModule(), requireCompanyCnpj(), documents(), contactIdentitySnapshot()
     * @param object $mailer OCP\Mail\IMailer: createMessage(), createAttachment(), send()
     * @param object $session IUserSession: getUser()?->getUID()
     */
    public function __construct(private object $finance, private IDBConnection $db,
        private FiscalSubmissionRepository $subs, private FiscalEvidenceRepository $evidence,
        private object $mailer, private object $session, private LoggerInterface $logger,
        private ?object $clock = null) {}

    /** Workspace calendar (docs/DATES.md in the core): BusinessClock, autowired when not given. */
    private function zone(int $spaceId): \DateTimeZone {
        $this->clock ??= \OCP\Server::get(\OCA\LibreFinance\Service\BusinessClock::class);
        return $this->clock->timeZone($spaceId);
    }

    // ------------------------------------------------------------------------------- settings

    /** Operator of the space and the company's CNPJ (e-mail addresses are personal data). */
    public function authorize(int $spaceId, int $companyId, string $issuerCnpj): string {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $cnpj = (string)preg_replace('/\D+/', '', $issuerCnpj);
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId, $cnpj);
        return $cnpj;
    }

    /** @return array<string,mixed> */
    public function settings(int $spaceId, int $companyId, string $issuerCnpj): array {
        $this->authorize($spaceId, $companyId, $issuerCnpj);
        return ['settings' => $this->presentSettings($this->settingsRow($spaceId, $companyId)),
            'defaults' => ['subject' => self::DEFAULT_SUBJECT, 'body' => self::DEFAULT_BODY],
            'placeholders' => self::PLACEHOLDERS];
    }

    /**
     * Saves the company settings (one row per company, revision + 1). autoSend must be a literal JSON boolean;
     * an empty subject or body means the default template.
     * @return array<string,mixed>
     */
    public function saveSettings(int $spaceId, int $companyId, string $issuerCnpj, mixed $autoSend, mixed $cc,
        mixed $bcc, string $replyTo, string $subject, string $body): array {
        $this->authorize($spaceId, $companyId, $issuerCnpj);
        $uid = $this->uid();
        if (!is_bool($autoSend)) {
            throw new DomainException('invalid_auto_send');
        }
        $ccList = self::addressList($cc, 'invalid_mail_cc');
        $bccList = self::addressList($bcc, 'invalid_mail_bcc');
        $reply = trim($replyTo);
        if ($reply !== '' && !self::validAddress($reply)) {
            throw new DomainException('invalid_mail_reply_to');
        }
        $subject = self::cleanSubject($subject);
        $body = self::cleanBody($body);
        foreach ([$subject, $body] as $template) {
            if (preg_match_all('/\{[a-z_]+\}/', $template, $m) && array_diff($m[0], self::PLACEHOLDERS) !== []) {
                throw new DomainException('unknown_mail_placeholder');
            }
        }
        $values = ['auto_send' => $autoSend ? 1 : 0,
            'cc' => $ccList === [] ? null : json_encode($ccList, JSON_THROW_ON_ERROR),
            'bcc' => $bccList === [] ? null : json_encode($bccList, JSON_THROW_ON_ERROR),
            'reply_to' => $reply === '' ? null : strtolower($reply),
            'subject' => $subject === '' || $subject === self::DEFAULT_SUBJECT ? null : $subject,
            'body' => $body === '' || $body === self::DEFAULT_BODY ? null : $body,
            'updated_by' => $uid, 'updated_at' => time()];
        $existing = $this->settingsRow($spaceId, $companyId);
        if ($existing === null) {
            try {
                $this->insert(self::SETTINGS, $values + ['space_id' => $spaceId, 'company_id' => $companyId,
                    'revision' => 1, 'created_at' => time()]);
            } catch (\OCP\DB\Exception $e) {
                if ($e->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                    throw $e;
                }
                throw new DomainException('mail_settings_conflict');
            }
        } else {
            $q = $this->db->getQueryBuilder();
            $q->update(self::SETTINGS);
            foreach ($values + ['revision' => (int)$existing['revision'] + 1] as $k => $v) {
                $q->set($k, $q->createNamedParameter($v, self::typeOf($v)));
            }
            $q->where($q->expr()->eq('id', $q->createNamedParameter((int)$existing['id'], IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('revision', $q->createNamedParameter((int)$existing['revision'], IQueryBuilder::PARAM_INT)));
            if ($q->executeStatement() !== 1) {
                throw new DomainException('mail_settings_conflict');
            }
        }
        $this->logger->info('librefinance_nfse mail settings saved', ['app' => 'librefinance_nfse',
            'event' => 'nfse_mail_settings', 'uid' => $uid, 'spaceId' => $spaceId, 'companyId' => $companyId,
            'autoSend' => $autoSend]);
        return $this->settings($spaceId, $companyId, $issuerCnpj);
    }

    // ---------------------------------------------------------------------------------- sending

    /**
     * Manual send / resend of the accepted NFS-e of a draft (explicit operator action). Production: to the taker
     * (or to $recipientOverride with $overrideReason, 15 to 255 characters, recorded), with the company Cc/Bcc.
     * Restricted environment: only to $testAddress, subject marked [HOMOLOGAÇÃO], no Cc/Bcc.
     * @return array{mail:array<string,mixed>,sent:bool}
     */
    public function send(int $spaceId, int $companyId, int $draftId, string $issuerCnpj, mixed $confirm,
        string $testAddress = '', string $recipientOverride = '', string $overrideReason = '',
        ?int $documentId = null): array {
        $cnpj = $this->authorize($spaceId, $companyId, $issuerCnpj);
        $uid = $this->uid();
        if ($confirm !== true) {
            throw new DomainException('explicit_send_confirmation_required');
        }
        $draft = $this->subs->draft($spaceId, $companyId, $draftId) ?? throw new DomainException('draft_not_found');
        if ((string)$draft['issuer_cnpj'] !== $cnpj) {
            throw new DomainException('issuer_company_mismatch');
        }
        $row = $this->acceptedSubmission($spaceId, $companyId, $draftId);
        $env = (string)$row['environment'];
        $testAddress = trim($testAddress);
        $recipientOverride = trim($recipientOverride);
        $overrideReason = trim($overrideReason);
        if ($env !== 'production') {
            // Homologation documents have no fiscal validity: never to the taker, only to an explicit test address.
            if ($recipientOverride !== '' || $overrideReason !== '') {
                throw new DomainException('recipient_override_not_applicable');
            }
            if ($testAddress === '') {
                throw new DomainException('test_address_required');
            }
            if (!self::validAddress($testAddress)) {
                throw new DomainException('invalid_test_address');
            }
        } elseif ($testAddress !== '') {
            throw new DomainException('test_address_not_applicable');
        } elseif ($recipientOverride !== '' || $overrideReason !== '') {
            if (!self::validAddress($recipientOverride)) {
                throw new DomainException('invalid_recipient_override');
            }
            $length = preg_match_all('/./us', $overrideReason);
            if ($length === false || $length < 15 || $length > 255) {
                throw new DomainException('override_reason_required');
            }
        }
        if ($this->recentManualSends((int)$row['id']) >= self::MANUAL_LIMIT) {
            throw new DomainException('mail_send_limit_reached');
        }
        $documentId ??= $this->documentOf($spaceId, $companyId, $draftId);
        $attachments = $this->attachments($row);
        $xml = $attachments[1]['content'];
        $context = $this->context($spaceId, $documentId);
        if ($env !== 'production') {
            $to = strtolower($testAddress);
            $source = 'test_address';
            $cc = $bcc = [];
        } else {
            if ($recipientOverride !== '') {
                $to = strtolower($recipientOverride);
                $source = 'override';
            } else {
                [$to, $source] = $this->takerAddress($context['contact'], $xml);
                if ($to === null) {
                    throw new DomainException('taker_email_missing');
                }
            }
            [$cc, $bcc] = $this->copies($spaceId, $companyId, $to);
        }
        $log = $this->deliver($row, $documentId, 'manual', null, $to, $cc, $bcc, $source,
            $source === 'override' ? $overrideReason : null, $attachments, $context, $xml, $uid);
        return ['mail' => $log, 'sent' => $log['status'] === 'sent'];
    }

    /**
     * Automatic sending, called by FiscalEvidenceService once the XML and DANFSe of an accepted NFS-e are
     * preserved. Never throws: returns a code (disabled, not_accepted, substituted, not_current, cancellation_pending,
     * restricted_environment, evidence_incomplete, already_sent, sent, failed). At most once per accepted NFS-e (unique auto_key); a failure is logged and is
     * not retried (the operator may resend).
     * @param array<string,mixed> $row lfn_submissions row
     */
    public function autoSend(array $row): string {
        try {
            $spaceId = (int)$row['space_id'];
            $companyId = (int)$row['company_id'];
            $draftId = (int)$row['draft_id'];
            $settings = $this->settingsRow($spaceId, $companyId);
            if ($settings === null || (int)$settings['auto_send'] !== 1) {
                return 'disabled';
            }
            try {
                $row = $this->acceptedSubmission($spaceId, $companyId, $draftId);
            } catch (DomainException $e) {
                return match ($e->getMessage()) {
                    'nfse_substituted' => 'substituted',
                    'nfse_not_current' => 'not_current',
                    'nfse_cancellation_pending' => 'cancellation_pending',
                    default => 'not_accepted',
                };
            }
            if ((string)$row['environment'] !== 'production') {
                // Never to a real taker from a homologation document.
                return 'restricted_environment';
            }
            $id = (int)$row['id'];
            if (!$this->evidence->hasArtifact($id, 'nfse_xml') || !$this->evidence->hasArtifact($id, 'danfse_pdf')) {
                return 'evidence_incomplete';
            }
            $autoKey = 'auto:issued:' . $id;
            if ($this->logByAutoKey($autoKey) !== null) {
                return 'already_sent';
            }
            $uid = $this->uid();
            $documentId = $this->documentOf($spaceId, $companyId, $draftId);
            $attachments = $this->attachments($row);
            $xml = $attachments[1]['content'];
            $context = $this->context($spaceId, $documentId);
            [$to, $source] = $this->takerAddress($context['contact'], $xml);
            [$cc, $bcc] = $to === null ? [[], []] : $this->copies($spaceId, $companyId, $to);
            $log = $this->deliver($row, $documentId, 'auto', $autoKey, $to, $cc, $bcc, $source ?? 'none', null,
                $attachments, $context, $xml, $uid);
            return $log['status'] === 'sent' ? 'sent' : ($log['errorCode'] === 'already_sent' ? 'already_sent' : 'failed');
        } catch (\Throwable $e) {
            $this->logger->warning('librefinance_nfse automatic NFS-e e-mail not sent', ['app' => 'librefinance_nfse',
                'event' => 'nfse_mail_auto', 'submissionId' => (int)($row['id'] ?? 0), 'exception' => $e::class,
                'code' => $e instanceof DomainException ? $e->getMessage() : null]);
            return 'failed';
        }
    }

    // -------------------------------------------------------------------------------------- log

    /** @return array{mails:list<array<string,mixed>>} */
    public function logForDraft(int $spaceId, int $companyId, int $draftId, string $issuerCnpj): array {
        $this->authorize($spaceId, $companyId, $issuerCnpj);
        if ($this->subs->draft($spaceId, $companyId, $draftId) === null) {
            throw new DomainException('draft_not_found');
        }
        return ['mails' => $this->logRows($spaceId, $companyId, 'draft_id', $draftId)];
    }

    /** @return array{mails:list<array<string,mixed>>} */
    public function logForInvoice(int $spaceId, int $companyId, int $documentId, string $issuerCnpj): array {
        $this->authorize($spaceId, $companyId, $issuerCnpj);
        return ['mails' => $this->logRows($spaceId, $companyId, 'document_id', $documentId)];
    }

    // --------------------------------------------------------------------------------- internals

    /**
     * Accepted, not cancelled, no cancellation in progress and, when the draft belongs to a sales invoice, the
     * invoice's current accepted NFS-e: a substitution leaves the original submission accepted, its replaced state
     * lives only in lfn_invoice_nfse (derived as InvoiceNfseService::status() does, via InvoiceNfseState).
     * @return array<string,mixed>
     */
    private function acceptedSubmission(int $spaceId, int $companyId, int $draftId): array {
        $row = $this->subs->find($spaceId, $companyId, $draftId);
        if ($row === null || (string)$row['status'] !== 'accepted' || $row['access_key'] === null) {
            throw new DomainException('nfse_not_accepted');
        }
        $can = $this->evidence->findCancellation($spaceId, $companyId, $draftId);
        if ($can !== null && (string)$can['status'] === 'registered') {
            throw new DomainException('nfse_cancelled');
        }
        if ($can !== null && in_array((string)$can['status'], FiscalEvidenceService::CANCEL_AMBIGUOUS, true)) {
            throw new DomainException('nfse_cancellation_pending');
        }
        $link = (new InvoiceNfseState($this->db, $this->subs, $this->evidence))->ofDraft($spaceId, $companyId, $draftId);
        if ($link !== null && !$link['current']) {
            throw new DomainException($link['status'] === 'substituted' ? 'nfse_substituted' : 'nfse_not_current');
        }
        return $row;
    }

    /**
     * Preserved DANFSe and XML (latest of each kind), integrity-checked; named as akaunting-nfse does
     * (nfse-<number>.pdf / .xml).
     * @param array<string,mixed> $row
     * @return array{0:array{name:string,type:string,content:string},1:array{name:string,type:string,content:string}}
     */
    private function attachments(array $row): array {
        $id = (int)$row['id'];
        $xml = $this->evidence->latestArtifact($id, 'nfse_xml');
        $pdf = $this->evidence->latestArtifact($id, 'danfse_pdf');
        if ($xml === null) {
            throw new DomainException('evidence_not_retrieved');
        }
        if ($pdf === null) {
            throw new DomainException('danfse_not_retrieved');
        }
        $number = (string)preg_replace('/[^A-Za-z0-9_-]+/', '', (string)($row['nfse_number'] ?? ''));
        $name = 'nfse' . ($number !== '' ? '-' . substr($number, 0, 32) : '');
        $pdfBytes = self::verified($pdf);
        if (!str_starts_with($pdfBytes, '%PDF-')) {
            throw new DomainException('danfse_invalid');
        }
        return [['name' => $name . '.pdf', 'type' => 'application/pdf', 'content' => $pdfBytes],
            ['name' => $name . '.xml', 'type' => 'application/xml', 'content' => self::verified($xml)]];
    }

    /** @param array<string,mixed> $a */
    private static function verified(array $a): string {
        $bytes = base64_decode((string)$a['content_b64'], true);
        if ($bytes === false || hash('sha256', $bytes) !== (string)$a['sha256'] || strlen($bytes) !== (int)$a['size_bytes']) {
            throw new DomainException('artifact_integrity_failed');
        }
        return $bytes;
    }

    /** Invoice of the draft (NFS-e from a sales invoice), if any. */
    private function documentOf(int $spaceId, int $companyId, int $draftId): ?int {
        $q = $this->db->getQueryBuilder();
        $q->select('document_id')->from(self::INVOICE_LINKS)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('draft_id', $q->createNamedParameter($draftId, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        $id = $q->executeQuery()->fetchOne();
        return $id === false ? null : (int)$id;
    }

    /**
     * The invoice (number, due date, amount due) and its contact snapshot (name, e-mail), read through FinanceApi.
     * @return array{document:?array<string,mixed>,contact:?array<string,mixed>}
     */
    private function context(int $spaceId, ?int $documentId): array {
        if ($documentId === null) {
            return ['document' => null, 'contact' => null];
        }
        $document = $this->finance->documents($spaceId, DraftService::MODULE, [$documentId], 'invoice')['documents'][0]
            ?? null;
        $contact = null;
        if (is_array($document) && ($document['contactId'] ?? null) !== null) {
            // The core reads the snapshot inside a transaction (as the emission does).
            $this->db->beginTransaction();
            try {
                $contact = $this->finance->contactIdentitySnapshot($spaceId, DraftService::MODULE, (int)$document['contactId']);
                $this->db->commit();
            } catch (DomainException $e) {
                $this->db->rollBack();
                if ($e->getMessage() !== 'contact_not_found') {
                    throw $e;
                }
                // The contact is gone: the recipient falls back to the DPS taker e-mail (toma/email).
                $contact = null;
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        }
        return ['document' => is_array($document) ? $document : null, 'contact' => is_array($contact) ? $contact : null];
    }

    /**
     * akaunting-nfse InvoiceController::defaultPostEmitRecipient(): the customer contact e-mail; here, else the
     * DPS taker e-mail (toma/email) of the preserved NFS-e. Validated; null when none is usable.
     * @param ?array<string,mixed> $contact
     * @return array{0:?string,1:?string} address, source (contact | dps)
     */
    private function takerAddress(?array $contact, string $xml): array {
        $email = trim((string)($contact['email'] ?? ''));
        if ($email !== '' && self::validAddress($email)) {
            return [strtolower($email), 'contact'];
        }
        $email = self::fromXml($xml, "(//*[local-name()='infDPS']/*[local-name()='toma']/*[local-name()='email'])[1]");
        if ($email !== '' && self::validAddress($email)) {
            return [strtolower($email), 'dps'];
        }
        return [null, null];
    }

    /**
     * Company Cc and Bcc, unique across To > Cc > Bcc (akaunting-nfse PostEmissionEmailRecipients).
     * @return array{0:list<string>,1:list<string>}
     */
    private function copies(int $spaceId, int $companyId, string $to): array {
        $s = $this->settingsRow($spaceId, $companyId);
        $seen = [$to => true];
        $out = [[], []];
        foreach ([0 => $s['cc'] ?? null, 1 => $s['bcc'] ?? null] as $i => $json) {
            $list = is_string($json) ? json_decode($json, true) : [];
            foreach (is_array($list) ? $list : [] as $address) {
                if (is_string($address) && self::validAddress($address) && !isset($seen[$address])) {
                    $seen[$address] = true;
                    $out[$i][] = $address;
                }
            }
        }
        return $out;
    }

    /**
     * Records the attempt, sends it with the native mailer and records the outcome. The automatic attempt claims
     * its unique key first: a concurrent or later automatic attempt finds it and sends nothing.
     * @param list<string> $cc @param list<string> $bcc
     * @param array{0:array{name:string,type:string,content:string},1:array{name:string,type:string,content:string}} $attachments
     * @param array{document:?array<string,mixed>,contact:?array<string,mixed>} $context
     * @return array<string,mixed> the log entry
     */
    private function deliver(array $row, ?int $documentId, string $trigger, ?string $autoKey, ?string $to, array $cc,
        array $bcc, string $source, ?string $overrideReason, array $attachments, array $context, string $xml,
        string $uid): array {
        $spaceId = (int)$row['space_id'];
        $companyId = (int)$row['company_id'];
        $restricted = (string)$row['environment'] !== 'production';
        $settings = $this->settingsRow($spaceId, $companyId);
        $values = $this->values($row, $xml, $context);
        $subject = self::render((string)($settings['subject'] ?? self::DEFAULT_SUBJECT), $values, false);
        $subject = mb_substr(($restricted ? self::HOMOLOGATION_PREFIX : '') . $subject, 0, 300);
        $html = self::render((string)($settings['body'] ?? self::DEFAULT_BODY), $values, true);
        $now = time();
        $logValues = ['space_id' => $spaceId, 'company_id' => $companyId, 'draft_id' => (int)$row['draft_id'],
            'submission_id' => (int)$row['id'], 'document_id' => $documentId, 'environment' => (string)$row['environment'],
            'kind' => 'issued', 'send_trigger' => $trigger, 'auto_key' => $autoKey, 'recipient' => $to,
            'cc' => $cc === [] ? null : json_encode($cc, JSON_THROW_ON_ERROR),
            'bcc' => $bcc === [] ? null : json_encode($bcc, JSON_THROW_ON_ERROR),
            'recipient_source' => $source, 'override_reason' => $overrideReason, 'subject' => $subject,
            'attachments' => json_encode([$attachments[0]['name'], $attachments[1]['name']], JSON_THROW_ON_ERROR),
            'status' => $to === null ? 'failed' : 'sending', 'error_code' => $to === null ? 'taker_email_missing' : null,
            'created_by' => $uid, 'created_at' => $now, 'updated_at' => $now];
        try {
            $logId = $this->insert(self::LOG, $logValues);
        } catch (\OCP\DB\Exception $e) {
            if ($autoKey === null || $e->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
            return ['status' => 'skipped', 'errorCode' => 'already_sent'];
        }
        if ($to === null) {
            $this->logOutcome($row, $trigger, 'failed', 'taker_email_missing', $uid);
            return $this->presentLog($this->logRow($logId));
        }
        $status = 'sent';
        $error = null;
        try {
            $message = $this->mailer->createMessage();
            $message->setTo([$to]);
            if ($cc !== []) {
                $message->setCc($cc);
            }
            if ($bcc !== []) {
                $message->setBcc($bcc);
            }
            $reply = $settings['reply_to'] ?? null;
            if (is_string($reply) && $reply !== '') {
                $message->setReplyTo([$reply]);
            }
            $message->setSubject($subject);
            $message->setHtmlBody($html);
            $message->setPlainBody(self::plain($html));
            foreach ($attachments as $a) {
                $message->attach($this->mailer->createAttachment($a['content'], $a['name'], $a['type']));
            }
            $failed = $this->mailer->send($message);
            if (is_array($failed) && $failed !== []) {
                $status = 'failed';
                $error = 'mail_recipients_refused';
            }
        } catch (\Throwable) {
            // Transport exceptions may carry Bcc recipients or credentials: never stored nor logged
            // (akaunting-nfse Jobs/SendIssuedNfseEmail).
            $status = 'failed';
            $error = 'mail_transport_failed';
        }
        $q = $this->db->getQueryBuilder();
        $q->update(self::LOG)->set('status', $q->createNamedParameter($status))
            ->set('error_code', $q->createNamedParameter($error, $error === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
            ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($logId, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        $this->logOutcome($row, $trigger, $status, $error, $uid);
        return $this->presentLog($this->logRow($logId));
    }

    /** @param array<string,mixed> $row */
    private function logOutcome(array $row, string $trigger, string $status, ?string $error, string $uid): void {
        // Recipients are recorded in lfn_mail_log (audit), not in the server log.
        $this->logger->info('librefinance_nfse NFS-e e-mail', ['app' => 'librefinance_nfse', 'event' => 'nfse_mail',
            'uid' => $uid, 'spaceId' => (int)$row['space_id'], 'companyId' => (int)$row['company_id'],
            'submissionId' => (int)$row['id'], 'environment' => (string)$row['environment'], 'trigger' => $trigger,
            'status' => $status, 'code' => $error]);
    }

    /**
     * Placeholder values (akaunting-nfse NfseIssued::getTagsReplacement()) from the preserved XML, the submission
     * and the invoice.
     * @param array<string,mixed> $row @param array{document:?array<string,mixed>,contact:?array<string,mixed>} $context
     * @return array<string,string>
     */
    private function values(array $row, string $xml, array $context): array {
        $emit = "//*[local-name()='infNFSe']/*[local-name()='emit']";
        $toma = "//*[local-name()='infDPS']/*[local-name()='toma']";
        $issued = '';
        try {
            $issued = NfseFileValues::issueDate((string)($row['issued_at'] ?? ''), $this->zone((int)$row['space_id']));
        } catch (DomainException) {
            // Unknown issue date: the date placeholders stay empty.
        }
        $date = $issued === '' ? null : \DateTimeImmutable::createFromFormat('!Y-m-d', $issued);
        $document = $context['document'];
        $due = '';
        if (is_string($document['dueOn'] ?? null)) {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $document['dueOn']);
            $due = $d === false ? '' : $d->format('d/m/Y');
        }
        $amountDue = $document === null ? ''
            : self::money(max(0, (int)($document['totalMinor'] ?? 0) - (int)($document['paidMinor'] ?? 0)));
        $company = self::fromXml($xml, "($emit/*[local-name()='xNome'])[1]");
        $cnpj = self::fromXml($xml, "($emit/*[local-name()='CNPJ'])[1]");
        $customer = trim((string)($context['contact']['name'] ?? ''));
        if ($customer === '') {
            $customer = self::fromXml($xml, "($toma/*[local-name()='xNome'])[1]");
        }
        $number = (string)($row['nfse_number'] ?? '');
        if ($number === '') {
            $number = self::fromXml($xml, "(//*[local-name()='infNFSe']/*[local-name()='nNFSe'])[1]");
        }
        return [
            '{cnpj}' => preg_match('/^\d{14}$/D', $cnpj) === 1 ? $cnpj : (string)($row['issuer_cnpj'] ?? ''),
            '{nfse_issue_year}' => $date ? $date->format('Y') : '',
            '{nfse_issue_month}' => $date ? $date->format('m') : '',
            '{nfse_issue_day}' => $date ? $date->format('d') : '',
            '{nfse_issue_month_name}' => $date ? self::MONTHS[(int)$date->format('n')] : '',
            '{invoice_number}' => (string)($document['number'] ?? ''),
            '{invoice_due_date}' => $due,
            '{nfse_number}' => $number,
            '{chave_acesso}' => (string)($row['access_key'] ?? ''),
            '{invoice_amount_due}' => $amountDue,
            '{customer_name}' => $customer,
            '{company_name}' => $company,
            '{company_contact_name}' => $company,
            '{company_contact_email}' => self::fromXml($xml, "($emit/*[local-name()='email'])[1]"),
            '{company_contact_phone}' => self::fromXml($xml, "($emit/*[local-name()='fone'])[1]"),
            '{nfse_issue_date}' => $date ? $date->format('d/m/Y') : '',
        ];
    }

    /** @param array<string,string> $values */
    private static function render(string $template, array $values, bool $html): string {
        $map = [];
        foreach ($values as $tag => $value) {
            $value = (string)preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $value);
            $map[$tag] = $html ? htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : $value;
        }
        $out = strtr($template, $map);
        return $html ? $out : trim((string)preg_replace('/\s+/u', ' ', $out));
    }

    private static function plain(string $html): string {
        $text = (string)preg_replace('#<br\s*/?>|</p>|</div>|</li>#i', "\n", $html);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string)preg_replace("/\n{3,}/", "\n\n", $text));
    }

    private static function money(int $minor): string {
        return 'R$ ' . number_format($minor / 100, 2, ',', '.');
    }

    private static function cleanSubject(string $subject): string {
        $subject = trim((string)preg_replace('/[\r\n\t]+/', ' ', strip_tags($subject)));
        if (!mb_check_encoding($subject, 'UTF-8') || mb_strlen($subject) > self::SUBJECT_MAX
            || preg_match('/[\x00-\x1f\x7f]/', $subject) === 1) {
            throw new DomainException('invalid_mail_subject');
        }
        return $subject;
    }

    private static function cleanBody(string $body): string {
        if (!mb_check_encoding($body, 'UTF-8') || mb_strlen($body) > self::BODY_MAX) {
            throw new DomainException('invalid_mail_body');
        }
        $body = strip_tags($body, self::BODY_TAGS);
        $body = (string)preg_replace('/<(\/?)([a-z][a-z0-9]*)(?:\s[^>]*)?>/i', '<$1$2>', $body);
        $body = trim($body);
        if ($body !== '' && trim(strip_tags($body)) === '') {
            throw new DomainException('invalid_mail_body');
        }
        return $body;
    }

    /**
     * akaunting-nfse EmailAddressListParser: a list of strings or one string separated by "," or ";".
     * @return list<string>
     */
    private static function addressList(mixed $input, string $code): array {
        if ($input === null || $input === '' || $input === []) {
            return [];
        }
        $items = is_string($input) ? (preg_split('/[,;]/', $input) ?: []) : $input;
        if (!is_array($items) || !array_is_list($items)) {
            throw new DomainException($code);
        }
        $out = [];
        foreach ($items as $item) {
            if (!is_string($item)) {
                throw new DomainException($code);
            }
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            if (!self::validAddress($item)) {
                throw new DomainException($code);
            }
            $out[strtolower($item)] = true;
        }
        if (count($out) > self::COPIES_MAX) {
            throw new DomainException($code);
        }
        return array_keys($out);
    }

    public static function validAddress(string $address): bool {
        return strlen($address) <= 254 && preg_match('/[\x00-\x20\x7f,;<>"]/', $address) !== 1
            && filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
    }

    private static function fromXml(string $xml, string $path): string {
        if ($xml === '' || preg_match('/<!DOCTYPE/i', $xml) === 1) {
            return '';
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = new \DOMDocument();
            if (!$doc->loadXML($xml, LIBXML_NONET) || $doc->doctype !== null) {
                return '';
            }
            return trim((string)(new \DOMXPath($doc))->evaluate('string(' . $path . ')'));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    // ------------------------------------------------------------------------------- storage

    /** @return array<string,mixed>|null */
    private function settingsRow(int $spaceId, int $companyId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::SETTINGS)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /** @param ?array<string,mixed> $s @return array<string,mixed> */
    private function presentSettings(?array $s): array {
        $list = static function (mixed $json): array {
            $v = is_string($json) ? json_decode($json, true) : null;
            return is_array($v) ? array_values($v) : [];
        };
        return ['autoSend' => (int)($s['auto_send'] ?? 0) === 1, 'cc' => $list($s['cc'] ?? null),
            'bcc' => $list($s['bcc'] ?? null), 'replyTo' => $s['reply_to'] ?? null,
            'subject' => $s['subject'] ?? null, 'body' => $s['body'] ?? null,
            'effectiveSubject' => $s['subject'] ?? self::DEFAULT_SUBJECT, 'effectiveBody' => $s['body'] ?? self::DEFAULT_BODY,
            'revision' => $s === null ? 0 : (int)$s['revision'], 'updatedBy' => $s['updated_by'] ?? null,
            'updatedAt' => $s === null ? null : (int)$s['updated_at']];
    }

    private function recentManualSends(int $submissionId): int {
        $q = $this->db->getQueryBuilder();
        $q->select($q->func()->count('*', 'n'))->from(self::LOG)
            ->where($q->expr()->eq('submission_id', $q->createNamedParameter($submissionId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('send_trigger', $q->createNamedParameter('manual')))
            ->andWhere($q->expr()->gt('created_at', $q->createNamedParameter(time() - 86400, IQueryBuilder::PARAM_INT)));
        return (int)$q->executeQuery()->fetchOne();
    }

    /** @return array<string,mixed>|null */
    private function logByAutoKey(string $autoKey): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::LOG)->where($q->expr()->eq('auto_key', $q->createNamedParameter($autoKey)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /** @return array<string,mixed> */
    private function logRow(int $id): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::LOG)->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: throw new DomainException('mail_log_unavailable');
    }

    /** @return list<array<string,mixed>> newest first */
    private function logRows(int $spaceId, int $companyId, string $column, int $value): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::LOG)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq($column, $q->createNamedParameter($value, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'DESC')->setMaxResults(200);
        return array_map(fn(array $r): array => $this->presentLog($r), $q->executeQuery()->fetchAllAssociative());
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    private function presentLog(array $r): array {
        $list = static function (mixed $json): array {
            $v = is_string($json) ? json_decode($json, true) : null;
            return is_array($v) ? array_values($v) : [];
        };
        return ['id' => (int)$r['id'], 'draftId' => (int)$r['draft_id'], 'submissionId' => (int)$r['submission_id'],
            'documentId' => $r['document_id'] === null ? null : (int)$r['document_id'],
            'environment' => (string)$r['environment'], 'kind' => (string)$r['kind'],
            'trigger' => (string)$r['send_trigger'], 'recipient' => $r['recipient'], 'cc' => $list($r['cc']),
            'bcc' => $list($r['bcc']), 'recipientSource' => (string)$r['recipient_source'],
            'overrideReason' => $r['override_reason'], 'subject' => $r['subject'],
            'attachments' => $list($r['attachments']), 'status' => (string)$r['status'],
            'errorCode' => $r['error_code'], 'createdBy' => (string)$r['created_by'],
            'createdAt' => (int)$r['created_at'], 'updatedAt' => (int)$r['updated_at']];
    }

    /** @param array<string,mixed> $values @return int the new row id */
    private function insert(string $table, array $values): int {
        $q = $this->db->getQueryBuilder();
        $params = [];
        foreach ($values as $field => $value) {
            $params[$field] = $q->createNamedParameter($value, self::typeOf($value));
        }
        $q->insert($table)->values($params)->executeStatement();
        return $q->getLastInsertId();
    }

    private static function typeOf(mixed $value): int {
        return match (true) {
            $value === null => IQueryBuilder::PARAM_NULL,
            is_int($value) => IQueryBuilder::PARAM_INT,
            default => IQueryBuilder::PARAM_STR,
        };
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if (!$uid) {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }
}
