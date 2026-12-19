<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;

/**
 * NFS-e from a core sales invoice (akaunting-nfse InvoiceController emit / reemit / substitute /
 * cancel, nfse_receipts.invoice_id). The invoice is only READ through FinanceApi (documents(),
 * contactIdentitySnapshot()); nothing here changes a document, a contact or an amount.
 *
 * Emission creates an ordinary draft (DraftService) plus a link row with the facts derived from
 * the invoice; submission, consultation and cancellation reuse FiscalSubmissionService and
 * FiscalEvidenceService unchanged, so every gate (opt-ins per environment, literal authorization
 * flags, production authorization, revisions, fenced state machine) applies as for any draft.
 *
 * Link status (derived from the submission and cancellation records, never from a request):
 *   draft -> submitted -> accepted -> cancelled | substituted
 *                      \-> rejected
 * draft also covers a reserved / not_sent submission (nothing reached SEFIN); submitted covers
 * the in-flight and ambiguous ones (signing, submitting, uncertain, absent_after_consult).
 * One active NFS-e per invoice: slot "primary" (draft, submitted, accepted) is unique per invoice;
 * a rejected or cancelled emission frees it, so a new emission (re-emission) may follow. A
 * substitution is a pending second row (slot "substitution") referencing the accepted primary's
 * access key; once SEFIN accepts it, the original becomes "substituted" and the replacement the
 * primary. A rejected substitution leaves the original untouched.
 */
final class InvoiceNfseService {
    public const STATUSES = ['draft', 'submitted', 'accepted', 'rejected', 'cancelled', 'substituted'];
    public const ACTIVE = ['draft', 'submitted', 'accepted'];
    /** cMotivo of the DPS subst group (nfse-php SubstitutionData). */
    public const SUBSTITUTION_REASONS = ['01', '02', '03', '04', '05', '99'];
    /** Core document statuses from which an NFS-e may be emitted. */
    public const ISSUABLE_DOCUMENT_STATUSES = ['issued', 'partially_paid', 'paid'];
    public const LIST_MAX = 100;
    private const TABLE = 'lfn_invoice_nfse';
    /** Request facts the operator may supply; the taker and the withheld taxes come from the invoice. */
    private const REQUEST_FACTS = ['nationalTaxCode', 'municipalTaxCode', 'nbs', 'issWithholding', 'issRate',
        'ibsCbs', 'approximateTaxes', 'recipient'];
    private const FACTS_MAX_BYTES = 16384;

    /**
     * @param object $submissions FiscalSubmissionService (submit()); @param object $evidence
     *        FiscalEvidenceService (cancel()). Typed loosely, as FiscalEvidenceService's scope
     *        doubles, so the installed suite can drive this state machine without any wire.
     */
    public function __construct(private FinanceApi $finance, private IDBConnection $db,
        private IssuerProfileService $profiles, private CategoryIssuancePolicyService $policies,
        private TaxAssociationService $taxes, private DraftService $drafts,
        private FiscalSubmissionRepository $subs, private FiscalEvidenceRepository $evidenceRepo,
        private object $submissions, private object $evidence, private IUserSession $session) {}

    /**
     * Emit (or re-emit after a rejection or cancellation): a new draft from the invoice. Replays the
     * active emission when there is one.
     * @param array<string,mixed> $facts
     * @return array<string,mixed>
     */
    public function create(int $spaceId, int $companyId, int $documentId, string $issuerCnpj, array $facts): array {
        $cnpj = $this->authorizeOperator($spaceId, $companyId, $issuerCnpj);
        $links = $this->syncAll($spaceId, $documentId);
        $active = self::find($links, 'primary');
        if ($active !== null) {
            if ((int)$active['company_id'] !== $companyId) {
                throw new DomainException('invoice_nfse_other_company');
            }
            return ['nfse' => $this->present($active), 'replayed' => true];
        }
        $link = $this->newLink($spaceId, $companyId, $documentId, $cnpj, $facts, null, '', '', $links);
        return ['nfse' => $this->present($link), 'replayed' => false];
    }

    /**
     * Substitution of the accepted NFS-e of the invoice: a new draft whose DPS carries
     * subst {chSubstda, cMotivo, xMotivo}. Submitted like any other with submit().
     * @param array<string,mixed> $facts
     * @return array<string,mixed>
     */
    public function substitute(int $spaceId, int $companyId, int $documentId, string $issuerCnpj,
        string $reasonCode, string $reason, array $facts): array {
        $cnpj = $this->authorizeOperator($spaceId, $companyId, $issuerCnpj);
        $reason = trim($reason);
        $length = preg_match_all('/./us', $reason);
        if (!in_array($reasonCode, self::SUBSTITUTION_REASONS, true) || $length === false || $length < 15
            || $length > 255) {
            throw new DomainException('invalid_substitution_reason');
        }
        $links = $this->syncAll($spaceId, $documentId);
        if (self::find($links, 'substitution') !== null) {
            throw new DomainException('substitution_pending');
        }
        $original = self::find($links, 'primary');
        if ($original === null || (int)$original['company_id'] !== $companyId || $original['status'] !== 'accepted') {
            throw new DomainException('nfse_not_accepted');
        }
        if (preg_match('/^\d{50}$/D', (string)$original['access_key']) !== 1) {
            throw new DomainException('access_key_invalid_for_substitution');
        }
        // The original's facts (operator classification) are kept unless the request corrects them.
        $base = json_decode((string)$original['facts'], true);
        $merged = self::overlay(is_array($base) ? $base : [], self::requestFacts($facts));
        $link = $this->newLink($spaceId, $companyId, $documentId, $cnpj, $merged, $original, $reasonCode, $reason, $links);
        return ['nfse' => $this->present($link), 'replayed' => false];
    }

    /**
     * Submit the pending substitution, else the current emission, through FiscalSubmissionService.
     * @param array<string,mixed> $facts corrections merged into the stored facts (e.g. recipient.address)
     * @return array<string,mixed>
     */
    public function submit(int $spaceId, int $companyId, int $documentId, string $issuerCnpj,
        mixed $authorized, int $expectedProfileRevision, array $facts, mixed $productionAuthorized): array {
        $cnpj = $this->authorizeOperator($spaceId, $companyId, $issuerCnpj);
        $links = $this->syncAll($spaceId, $documentId);
        $link = self::find($links, 'substitution') ?? self::find($links, 'primary');
        if ($link === null || (int)$link['company_id'] !== $companyId) {
            throw new DomainException('invoice_nfse_not_found');
        }
        if ((string)$link['issuer_cnpj'] !== $cnpj) {
            throw new DomainException('issuer_company_mismatch');
        }
        $draft = $this->subs->draft($spaceId, $companyId, (int)$link['draft_id'])
            ?? throw new DomainException('draft_not_found');
        $stored = json_decode((string)$link['facts'], true);
        $merged = self::overlay(is_array($stored) ? $stored : [], self::requestFacts($facts));
        if ($merged !== $stored && $link['status'] === 'draft') {
            $this->update($link, ['facts' => self::encodeFacts($merged)]);
        }
        $result = $this->submissions->submit($spaceId, $companyId, (int)$link['draft_id'], $cnpj, '', $authorized,
            (string)$draft['request_hash'], $expectedProfileRevision, (string)$link['competence'], $merged,
            $productionAuthorized, null);
        $fresh = $this->sync($this->row((int)$link['id']) ?? $link);
        return $result + ['nfse' => $this->present($fresh)];
    }

    /**
     * Cancel the accepted NFS-e of the invoice (event e101101) through FiscalEvidenceService, in the
     * environment it was issued in; production needs the opt-in and authorizeProductionCancellation.
     * @return array<string,mixed>
     */
    public function cancel(int $spaceId, int $companyId, int $documentId, string $issuerCnpj, string $environment,
        mixed $authorized, string $reasonCode, string $reason, string $idempotencyKey,
        mixed $productionAuthorized): array {
        $cnpj = $this->authorizeOperator($spaceId, $companyId, $issuerCnpj);
        $links = $this->syncAll($spaceId, $documentId);
        $link = self::find($links, 'primary');
        if ($link === null || (int)$link['company_id'] !== $companyId || $link['status'] !== 'accepted') {
            throw new DomainException('nfse_not_accepted');
        }
        if (self::find($links, 'substitution') !== null) {
            // A pending replacement references this access key: resolve it first.
            throw new DomainException('substitution_pending');
        }
        $env = (string)$link['environment'];
        if ($environment !== '' && $environment !== $env) {
            throw new DomainException('submission_environment_mismatch');
        }
        $key = $idempotencyKey !== '' ? $idempotencyKey : 'invoice-nfse-cancel:' . (int)$link['id'];
        $result = $this->evidence->cancel($spaceId, $companyId, (int)$link['draft_id'], $cnpj, $env, $authorized,
            (string)$link['access_key'], $reasonCode, $reason, $key, $productionAuthorized);
        $fresh = $this->sync($this->row((int)$link['id']) ?? $link);
        return $result + ['nfse' => $this->present($fresh)];
    }

    /**
     * NFS-e state of one invoice: current emission, pending substitution and full history.
     * @return array<string,mixed>
     */
    public function status(int $spaceId, int $companyId, int $documentId): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE);
        $links = array_values(array_filter($this->syncAll($spaceId, $documentId),
            static fn(array $l): bool => (int)$l['company_id'] === $companyId));
        $current = self::find($links, 'primary');
        $pending = self::find($links, 'substitution');
        return ['documentId' => $documentId,
            'nfse' => $current === null ? null : $this->present($current),
            'pendingSubstitution' => $pending === null ? null : $this->present($pending),
            'history' => array_map(fn(array $l): array => $this->present($l), $links),
            'actions' => [
                'emit' => $current === null,
                'submit' => $pending !== null || ($current !== null && in_array($current['status'], ['draft', 'submitted'], true)),
                'cancel' => $pending === null && $current !== null && $current['status'] === 'accepted',
                'substitute' => $pending === null && $current !== null && $current['status'] === 'accepted',
            ]];
    }

    /**
     * Compact state of a set of invoices for lists (comma-separated ids, at most LIST_MAX).
     * @return array<string,mixed>
     */
    public function statuses(int $spaceId, int $companyId, string $ids): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE);
        $list = [];
        foreach ($ids === '' ? [] : explode(',', $ids) as $raw) {
            if (preg_match('/^[1-9][0-9]{0,17}$/D', trim($raw)) !== 1) {
                throw new DomainException('invalid_document_id');
            }
            $list[(int)trim($raw)] = true;
        }
        if ($list === [] || count($list) > self::LIST_MAX) {
            throw new DomainException('invalid_document_ids');
        }
        $out = [];
        foreach (array_keys($list) as $documentId) {
            $links = array_values(array_filter($this->syncAll($spaceId, $documentId),
                static fn(array $l): bool => (int)$l['company_id'] === $companyId));
            $current = self::find($links, 'primary') ?? ($links === [] ? null : $links[array_key_last($links)]);
            $pending = self::find($links, 'substitution');
            $out[] = ['documentId' => $documentId, 'status' => $current['status'] ?? null,
                'nfseId' => $current === null ? null : (int)$current['id'],
                'accessKey' => $current['access_key'] ?? null, 'nfseNumber' => $current['nfse_number'] ?? null,
                'environment' => $current['environment'] ?? null,
                'pendingSubstitution' => $pending === null ? null : (string)$pending['status']];
        }
        return ['invoices' => $out];
    }

    // ------------------------------------------------------------------------------ emission

    /**
     * @param array<string,mixed> $facts @param array<string,mixed>|null $original
     * @param list<array<string,mixed>> $links
     * @return array<string,mixed>
     */
    private function newLink(int $spaceId, int $companyId, int $documentId, string $cnpj, array $facts,
        ?array $original, string $reasonCode, string $reason, array $links): array {
        $uid = $this->uid();
        $document = $this->finance->documents($spaceId, DraftService::MODULE, [$documentId], 'invoice')['documents'][0]
            ?? throw new DomainException('document_not_found');
        if (!in_array((string)$document['status'], self::ISSUABLE_DOCUMENT_STATUSES, true)) {
            throw new DomainException('invoice_not_issued');
        }
        if ((string)$document['currency'] !== 'BRL') {
            throw new DomainException('invoice_currency_not_brl');
        }
        // akaunting-nfse CategoryIssuancePolicy: only an explicit "issue" rule permits a new NFS-e.
        $decision = $document['categoryId'] === null ? CategoryIssuancePolicyService::DECISION_NONE
            : $this->policies->decisionForCategory($spaceId, $companyId, (int)$document['categoryId']);
        if ($decision === 'do_not_issue') {
            throw new DomainException('category_issuance_refused');
        }
        if ($decision !== 'issue') {
            throw new DomainException('category_issuance_not_authorized');
        }
        $profile = $this->profiles->get($spaceId, $companyId, $cnpj)['profile']
            ?? throw new DomainException('issuer_profile_missing');

        // Competence: the invoice date (a calendar date, already the Brazilian fiscal day).
        $competence = (string)$document['issueOn'];
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $competence, new \DateTimeZone('America/Sao_Paulo'));
        if ($parsed === false || $parsed->format('Y-m-d') !== $competence) {
            throw new DomainException('invalid_competence');
        }
        // Service value: the lines' bases before taxes (akaunting-nfse serviceAmount: item totals).
        $amount = 0;
        foreach ($document['lines'] as $line) {
            $amount += max(0, (int)$line['baseMinor']);
        }
        if ($amount < 1) {
            $amount = (int)$document['subtotalMinor'];
        }
        if ($amount < 1) {
            throw new DomainException('invoice_amount_invalid');
        }
        $description = self::description($document);

        $derived = self::requestFacts($facts);
        $derived['recipient'] = ['document' => '', 'name' => ''] + (is_array($derived['recipient'] ?? null)
            ? array_intersect_key($derived['recipient'], ['address' => true]) : []);
        // Taker: the invoice contact's identity snapshot (akaunting-nfse InvoiceTakerResolver).
        if ($document['contactId'] === null) {
            throw new DomainException('invoice_contact_missing');
        }
        $this->db->beginTransaction();
        try {
            $snapshot = $this->finance->contactIdentitySnapshot($spaceId, DraftService::MODULE, (int)$document['contactId']);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $takerDocument = (string)preg_replace('/\D+/', '', (string)($snapshot['taxId'] ?? ''));
        $takerName = trim((string)($snapshot['name'] ?? ''));
        if (!in_array(strlen($takerDocument), [11, 14], true)) {
            throw new DomainException('taker_document_missing_or_invalid');
        }
        if ($takerName === '') {
            throw new DomainException('taker_name_missing');
        }
        $derived['recipient']['document'] = $takerDocument;
        $derived['recipient']['name'] = mb_substr($takerName, 0, 150);

        // Taxes: withheld federal amounts and ISS withholding from the company's tax associations.
        $taxed = false;
        foreach ($document['lines'] as $line) {
            if ($line['taxRuleId'] !== null || (int)$line['taxMinor'] !== 0 || (int)$line['withheldMinor'] !== 0) {
                $taxed = true;
            }
        }
        unset($derived['federalWithheld']);
        if ($taxed) {
            $amounts = $this->taxes->documentFiscalAmounts($spaceId, $companyId, $documentId, $competence);
            $withheld = [];
            foreach (['irrf' => 'vRetIRRF', 'csll' => 'vRetCSLL', 'cp' => 'vRetCP'] as $key => $field) {
                if ((int)($amounts['dps'][$field] ?? 0) > 0) {
                    $withheld[$key] = self::decimal((int)$amounts['dps'][$field]);
                }
            }
            if ($withheld !== []) {
                $derived['federalWithheld'] = $withheld;
            }
            $issWithheld = (bool)($amounts['iss']['withheld'] ?? false);
            $profileRetention = $profile['issRetentionType'] ?? null;
            if ($profileRetention === '1' && $issWithheld) {
                // The company setting (tpRetISSQN) wins in the DPS; an invoice contradicting it is refused.
                throw new DomainException('iss_withholding_profile_conflict');
            }
            if ($profileRetention === null) {
                $derived['issWithholding'] = $issWithheld ? 2 : 1;
            }
        }

        $encodedFacts = self::encodeFacts($derived);
        // Operation key per attempt and draft identity: a concurrent duplicate replays the same draft,
        // an invoice corrected in between gets a new one instead of an idempotency conflict.
        $identity = substr(hash('sha256', json_encode([$cnpj, $competence, $description, $amount,
            $profile['municipalityCode'], $profile['serviceCode']], JSON_THROW_ON_ERROR)), 0, 12);
        $draft = $this->drafts->create($spaceId, sprintf('nfse-invoice:%d:%d:%s', $documentId, count($links) + 1,
            $identity), $cnpj,
            (string)$profile['municipalityCode'], $competence, (string)$profile['serviceCode'], $description,
            $amount, $companyId);
        $now = time();
        $slot = $original === null ? 'primary' : 'substitution';
        try {
            $this->insert([
                'space_id' => $spaceId, 'company_id' => $companyId, 'document_id' => $documentId,
                'draft_id' => (int)$draft['id'], 'issuer_cnpj' => $cnpj,
                'kind' => $original === null ? 'emission' : 'substitution', 'slot' => $slot, 'status' => 'draft',
                'document_number' => mb_substr((string)$document['number'], 0, 120),
                'category_id' => (int)$document['categoryId'], 'competence' => $competence, 'amount_minor' => $amount,
                'facts' => $encodedFacts,
                'replaces_id' => $original === null ? null : (int)$original['id'],
                'replaces_access_key' => $original === null ? null : (string)$original['access_key'],
                'subst_reason_code' => $original === null ? null : $reasonCode,
                'subst_reason' => $original === null ? null : $reason,
                'created_by' => $uid, 'created_at' => $now, 'updated_at' => $now,
            ]);
        } catch (\OCP\DB\Exception $e) {
            if ($e->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
            // A concurrent request won the slot: answer with its row (same invoice, same intent).
            $winner = self::find($this->rows($spaceId, $documentId), $slot);
            if ($winner === null || $original !== null) {
                throw new DomainException($original === null ? 'invoice_nfse_conflict' : 'substitution_pending',
                    previous: $e);
            }
            return $winner;
        }
        return self::find($this->rows($spaceId, $documentId), $slot)
            ?? throw new DomainException('invoice_nfse_conflict');
    }

    /** Service description (xDescServ): distinct line descriptions, else the invoice number. */
    private static function description(array $document): string {
        $parts = [];
        foreach ($document['lines'] as $line) {
            $text = trim((string)preg_replace('/\s+/u', ' ', (string)$line['description']));
            if ($text !== '' && !in_array($text, $parts, true)) {
                $parts[] = $text;
            }
        }
        $text = $parts === [] ? 'Servicos conforme fatura ' . (string)$document['number'] : implode('; ', $parts);
        return mb_strlen($text) > 255 ? rtrim(mb_substr($text, 0, 252)) . '...' : $text;
    }

    private static function decimal(int $minor): string {
        return intdiv($minor, 100) . '.' . str_pad((string)($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @param array<string,mixed> $facts @return array<string,mixed> */
    private static function requestFacts(array $facts): array {
        $out = array_intersect_key($facts, array_flip(self::REQUEST_FACTS));
        if (array_key_exists('recipient', $out)) {
            // Only the address may be supplied: the taker's document and name are the invoice's.
            $out['recipient'] = is_array($out['recipient']) && array_key_exists('address', $out['recipient'])
                ? ['address' => $out['recipient']['address']] : [];
            if ($out['recipient'] === []) {
                unset($out['recipient']);
            }
        }
        return $out;
    }

    /**
     * Stored facts with request corrections on top; the taker identity and withheld taxes never change.
     * @param array<string,mixed> $stored @param array<string,mixed> $request @return array<string,mixed>
     */
    private static function overlay(array $stored, array $request): array {
        $merged = $stored;
        foreach ($request as $key => $value) {
            if ($key === 'recipient') {
                $merged['recipient'] = (is_array($stored['recipient'] ?? null) ? $stored['recipient'] : [])
                    + ['document' => '', 'name' => ''];
                $merged['recipient']['address'] = $value['address'];
            } else {
                $merged[$key] = $value;
            }
        }
        return $merged;
    }

    /** @param array<string,mixed> $facts */
    private static function encodeFacts(array $facts): string {
        $json = json_encode($facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($json) > self::FACTS_MAX_BYTES) {
            throw new DomainException('facts_too_large');
        }
        return $json;
    }

    // -------------------------------------------------------------------------- state sync

    /** All links of an invoice, oldest first, each brought up to date. @return list<array<string,mixed>> */
    private function syncAll(int $spaceId, int $documentId): array {
        foreach ($this->rows($spaceId, $documentId) as $row) {
            $this->sync($row);
        }
        return $this->rows($spaceId, $documentId);
    }

    /**
     * Mirrors the authoritative submission / cancellation records into the link (fenced by the
     * observed status and slot) and frees or moves the slot. Idempotent.
     * @param array<string,mixed> $link @return array<string,mixed>
     */
    private function sync(array $link): array {
        if (!in_array((string)$link['status'], self::ACTIVE, true)) {
            return $link;
        }
        $spaceId = (int)$link['space_id'];
        $companyId = (int)$link['company_id'];
        $sub = $this->subs->find($spaceId, $companyId, (int)$link['draft_id']);
        $status = 'draft';
        $fields = [];
        if ($sub !== null) {
            $s = (string)$sub['status'];
            $status = match (true) {
                $s === 'accepted' => 'accepted',
                $s === 'rejected' => 'rejected',
                in_array($s, ['reserved', 'not_sent'], true) => 'draft',
                default => 'submitted',
            };
            $fields = ['submission_id' => (int)$sub['id'], 'environment' => (string)$sub['environment'],
                'dps_id' => $sub['dps_id'], 'access_key' => $sub['access_key'], 'nfse_number' => $sub['nfse_number']];
        }
        if ($status === 'accepted') {
            $can = $this->evidenceRepo->findCancellation($spaceId, $companyId, (int)$link['draft_id']);
            if ($can !== null && (string)$can['status'] === 'registered') {
                $status = 'cancelled';
            }
        }
        $closed = 'closed:' . (int)$link['id'];
        if ($status === 'accepted' && $link['slot'] === 'substitution') {
            // SEFIN accepted the replacement: the original is substituted, the replacement is current.
            $this->db->beginTransaction();
            try {
                $q = $this->db->getQueryBuilder();
                $q->update(self::TABLE)
                    ->set('status', $q->createNamedParameter('substituted'))
                    ->set('slot', $q->createNamedParameter('closed:' . (int)$link['replaces_id']))
                    ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
                    ->where($q->expr()->eq('id', $q->createNamedParameter((int)$link['replaces_id'], IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('slot', $q->createNamedParameter('primary')))
                    ->executeStatement();
                $this->update($link, $fields + ['status' => 'accepted', 'slot' => 'primary']);
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        } elseif (in_array($status, ['rejected', 'cancelled'], true)) {
            $this->update($link, $fields + ['status' => $status, 'slot' => $closed]);
        } elseif ($status !== $link['status'] || self::changed($link, $fields)) {
            $this->update($link, $fields + ['status' => $status]);
        }
        return $this->row((int)$link['id']) ?? $link;
    }

    /** @param array<string,mixed> $link @param array<string,mixed> $fields */
    private static function changed(array $link, array $fields): bool {
        foreach ($fields as $key => $value) {
            if ((string)($link[$key] ?? '') !== (string)($value ?? '')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Fenced by the observed status and slot: a concurrent writer that changed either wins.
     * @param array<string,mixed> $link @param array<string,mixed> $fields
     */
    private function update(array $link, array $fields): bool {
        $q = $this->db->getQueryBuilder();
        $q->update(self::TABLE);
        foreach ($fields + ['updated_at' => time()] as $key => $value) {
            $q->set($key, $q->createNamedParameter($value, self::typeOf($value)));
        }
        $q->where($q->expr()->eq('id', $q->createNamedParameter((int)$link['id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter((string)$link['status'])))
            ->andWhere($q->expr()->eq('slot', $q->createNamedParameter((string)$link['slot'])));
        return $q->executeStatement() === 1;
    }

    // ---------------------------------------------------------------------------- storage

    /** @return list<array<string,mixed>> */
    private function rows(int $spaceId, int $documentId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TABLE)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('document_id', $q->createNamedParameter($documentId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC');
        return $q->executeQuery()->fetchAllAssociative();
    }

    /** @return array<string,mixed>|null */
    private function row(int $id): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TABLE)
            ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /** @param list<array<string,mixed>> $links @return array<string,mixed>|null */
    private static function find(array $links, string $slot): ?array {
        foreach ($links as $l) {
            if ($l['slot'] === $slot) {
                return $l;
            }
        }
        return null;
    }

    /** @param array<string,mixed> $values */
    private function insert(array $values): void {
        $q = $this->db->getQueryBuilder();
        $params = [];
        foreach ($values as $field => $value) {
            $params[$field] = $q->createNamedParameter($value, self::typeOf($value));
        }
        $q->insert(self::TABLE)->values($params)->executeStatement();
    }

    private static function typeOf(mixed $value): int {
        return match (true) {
            $value === null => IQueryBuilder::PARAM_NULL,
            is_int($value) => IQueryBuilder::PARAM_INT,
            default => IQueryBuilder::PARAM_STR,
        };
    }

    /** @param array<string,mixed> $l @return array<string,mixed> */
    private function present(array $l): array {
        $facts = json_decode((string)$l['facts'], true);
        return ['id' => (int)$l['id'], 'documentId' => (int)$l['document_id'], 'companyId' => (int)$l['company_id'],
            'draftId' => (int)$l['draft_id'], 'issuerCnpj' => (string)$l['issuer_cnpj'], 'kind' => (string)$l['kind'],
            'status' => (string)$l['status'], 'active' => !str_starts_with((string)$l['slot'], 'closed:'),
            'documentNumber' => $l['document_number'], 'categoryId' => $l['category_id'] === null ? null : (int)$l['category_id'],
            'competence' => (string)$l['competence'], 'amountMinor' => (int)$l['amount_minor'],
            'facts' => is_array($facts) ? $facts : [],
            'replacesId' => $l['replaces_id'] === null ? null : (int)$l['replaces_id'],
            'replacesAccessKey' => $l['replaces_access_key'], 'substitutionReasonCode' => $l['subst_reason_code'],
            'submissionId' => $l['submission_id'] === null ? null : (int)$l['submission_id'],
            'environment' => $l['environment'], 'dpsId' => $l['dps_id'], 'accessKey' => $l['access_key'],
            'nfseNumber' => $l['nfse_number'],
            // Only an accepted production document has fiscal validity (restricted never does).
            'productionFiscalValidity' => $l['environment'] === 'production'
                && in_array((string)$l['status'], ['accepted'], true),
            'createdBy' => (string)$l['created_by'], 'createdAt' => (int)$l['created_at'],
            'updatedAt' => (int)$l['updated_at']];
    }

    private function authorizeOperator(int $spaceId, int $companyId, string $issuerCnpj): string {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $cnpj = (string)preg_replace('/\D+/', '', $issuerCnpj);
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId, $cnpj);
        return $cnpj;
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if (!$uid) {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }
}
