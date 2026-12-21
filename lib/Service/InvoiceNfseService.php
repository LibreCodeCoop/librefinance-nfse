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
 * primary. A rejected substitution leaves the original untouched. An operator may discard the active
 * draft (primary or substitution) while nothing reached SEFIN (no submission, or reserved / not_sent):
 * it becomes "discarded" and frees its slot.
 *
 * Reads (status(), statuses()) never write: they derive the state in memory from the same records;
 * the write paths persist it (syncAll()) before acting.
 */
final class InvoiceNfseService {
    public const STATUSES = ['draft', 'submitted', 'accepted', 'rejected', 'cancelled', 'substituted', 'discarded'];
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
    /** Stored-facts key listing the facts derived from the invoice (never overridden, never sent to the DPS). */
    private const DERIVED = '_derived';
    /** Submission states in which nothing reached SEFIN: the draft may still be discarded. */
    private const DISCARDABLE_SUBMISSIONS = InvoiceNfseState::DISCARDABLE_SUBMISSIONS;
    private ?InvoiceNfseState $state = null;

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
        if (!AccessKey::isValid((string)$original['access_key'])) {
            throw new DomainException('access_key_invalid_for_substitution');
        }
        // The replacement is submitted in the profile's current environment: it must be the original's.
        $profile = $this->profiles->get($spaceId, $companyId, $cnpj)['profile']
            ?? throw new DomainException('issuer_profile_missing');
        if ((string)$original['environment'] !== (string)$profile['environment']) {
            throw new DomainException('substitution_environment_mismatch');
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
        // The invoice may have been voided or reverted since the emission: re-read it before anything is sent.
        $document = $this->finance->documents($spaceId, DraftService::MODULE, [$documentId], 'invoice')['documents'][0]
            ?? throw new DomainException('document_not_found');
        if (!in_array((string)$document['status'], self::ISSUABLE_DOCUMENT_STATUSES, true)) {
            throw new DomainException('invoice_not_issued');
        }
        $draft = $this->subs->draft($spaceId, $companyId, (int)$link['draft_id'])
            ?? throw new DomainException('draft_not_found');
        $stored = json_decode((string)$link['facts'], true);
        $merged = self::overlay(is_array($stored) ? $stored : [], self::requestFacts($facts));
        if ($merged !== $stored && $link['status'] === 'draft') {
            $this->update($link, ['facts' => self::encodeFacts($merged)]);
        }
        $result = $this->submissions->submit($spaceId, $companyId, (int)$link['draft_id'], $cnpj, '', $authorized,
            (string)$draft['request_hash'], $expectedProfileRevision, (string)$link['competence'],
            self::dpsFacts($merged), $productionAuthorized, null);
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
     * Discard the active draft of the invoice (the pending substitution, else the current emission) while
     * nothing reached SEFIN: no submission yet, or a reserved / not_sent one. The row becomes
     * "discarded" with slot closed:<id> (fenced by its observed status and slot), so a new emission
     * (or substitution) may follow. The ordinary draft itself is kept.
     * @return array<string,mixed> the invoice status (as status())
     */
    public function discard(int $spaceId, int $companyId, int $documentId, string $issuerCnpj): array {
        $cnpj = $this->authorizeOperator($spaceId, $companyId, $issuerCnpj);
        $links = $this->syncAll($spaceId, $documentId);
        $link = self::find($links, 'substitution') ?? self::find($links, 'primary');
        if ($link === null || (int)$link['company_id'] !== $companyId) {
            throw new DomainException('invoice_nfse_not_found');
        }
        if ((string)$link['issuer_cnpj'] !== $cnpj) {
            throw new DomainException('issuer_company_mismatch');
        }
        $sub = $this->subs->find($spaceId, $companyId, (int)$link['draft_id']);
        if ($link['status'] !== 'draft'
            || ($sub !== null && !in_array((string)$sub['status'], self::DISCARDABLE_SUBMISSIONS, true))) {
            throw new DomainException('nfse_not_discardable');
        }
        if (!$this->update($link, ['status' => 'discarded', 'slot' => 'closed:' . (int)$link['id']])) {
            throw new DomainException('invoice_nfse_conflict');
        }
        return $this->status($spaceId, $companyId, $documentId);
    }

    /**
     * (Re)store the Nextcloud files of the invoice's accepted NFS-e (FiscalEvidenceService::storeFiles()).
     * @return array<string,mixed> the backfill results and the invoice status (as status())
     */
    public function storeFiles(int $spaceId, int $companyId, int $documentId, string $issuerCnpj): array {
        $cnpj = $this->authorizeOperator($spaceId, $companyId, $issuerCnpj);
        $links = $this->syncAll($spaceId, $documentId);
        $link = self::find($links, 'primary');
        if ($link === null || (int)$link['company_id'] !== $companyId || $link['status'] !== 'accepted') {
            throw new DomainException('nfse_not_accepted');
        }
        if ((string)$link['issuer_cnpj'] !== $cnpj) {
            throw new DomainException('issuer_company_mismatch');
        }
        $result = $this->evidence->storeFiles($spaceId, $companyId, (int)$link['draft_id']);
        return ['results' => $result['results'] ?? []] + $this->status($spaceId, $companyId, $documentId);
    }

    /**
     * NFS-e state of one invoice: current emission, pending substitution and full history. Read-only.
     * @return array<string,mixed>
     */
    public function status(int $spaceId, int $companyId, int $documentId): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE);
        $links = array_values(array_filter($this->project($this->rows($spaceId, $documentId)),
            static fn(array $l): bool => (int)$l['company_id'] === $companyId));
        $current = self::find($links, 'primary');
        $pending = self::find($links, 'substitution');
        $active = $pending ?? $current;
        return ['documentId' => $documentId,
            'nfse' => $current === null ? null : $this->present($current),
            // Nextcloud files of the current NFS-e (docs/ARTIFACT-PATHS.md); the path is for operators only.
            'files' => $current === null ? [] : $this->files($spaceId, $companyId, (int)$current['draft_id']),
            'pendingSubstitution' => $pending === null ? null : $this->present($pending),
            'history' => array_map(fn(array $l): array => $this->present($l), $links),
            'actions' => [
                'emit' => $current === null,
                'submit' => $pending !== null || ($current !== null && in_array($current['status'], ['draft', 'submitted'], true)),
                'cancel' => $pending === null && $current !== null && $current['status'] === 'accepted',
                'substitute' => $pending === null && $current !== null && $current['status'] === 'accepted',
                // Only while nothing reached SEFIN (draft covers no submission and reserved / not_sent).
                'discard' => $active !== null && $active['status'] === 'draft',
                // The current NFS-e stays accepted (and its files worth saving) while a substitution is pending.
                'storeFiles' => $current !== null && $current['status'] === 'accepted',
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
            $links = array_values(array_filter($this->project($this->rows($spaceId, $documentId)),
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

        // Competence: the invoice date, a business date already in the workspace calendar.
        $competence = (string)$document['issueOn'];
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $competence, new \DateTimeZone('UTC'));
        if ($parsed === false || $parsed->format('Y-m-d') !== $competence) {
            throw new DomainException('invalid_competence');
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
        if (!array_key_exists('address', $derived['recipient'])) {
            // The contact's billing address, only when every DPS part is unambiguous (TakerAddressResolver);
            // an address in the request facts (operator correction) takes precedence.
            $address = TakerAddressResolver::fromContactSnapshot($snapshot);
            if ($address !== null) {
                $derived['recipient']['address'] = $address;
            }
        }

        // Taxes: withheld federal amounts and ISS withholding from the company's tax associations.
        $taxed = false;
        foreach ($document['lines'] as $line) {
            if ($line['taxRuleId'] !== null || (int)$line['taxMinor'] !== 0 || (int)$line['withheldMinor'] !== 0
                || (array_key_exists('taxComponents', $line) && is_array($line['taxComponents'])
                    && $line['taxComponents'] !== [])) {
                $taxed = true;
            }
        }
        unset($derived['federalWithheld'], $derived['pisCofinsOwn'], $derived[self::DERIVED]);
        $inclusive = [];
        if ($taxed) {
            $amounts = $this->taxes->documentFiscalAmounts($spaceId, $companyId, $documentId, $competence);
            $inclusive = is_array($amounts['inclusiveByRuleId'] ?? null) ? $amounts['inclusiveByRuleId']
                : $this->taxes->ruleInclusiveMap($spaceId);
            // Withheld federal taxes (akaunting-nfse FederalTaxPayloadFacts): IRRF -> vRetIRRF, CP -> vRetCP and
            // PIS + COFINS + CSLL -> vRetCSLL with the matching tpRetPisCofins (DpsPreparationService).
            $withheld = [];
            foreach (['irrf', 'csll', 'cp', 'pis', 'cofins'] as $key) {
                if ((int)($amounts['withheldMinor'][$key] ?? 0) > 0) {
                    $withheld[$key] = self::decimal((int)$amounts['withheldMinor'][$key]);
                }
            }
            // The pinned DPS library writes vRetCP after vRetIRRF / vRetCSLL (against the XSD order):
            // refuse before any draft.
            if (isset($withheld['cp']) && array_diff(array_keys($withheld), ['cp']) !== []) {
                throw new DomainException('federal_withheld_cp_combination_unsupported');
            }
            if ($withheld !== []) {
                $derived['federalWithheld'] = $withheld;
            }
            $own = self::ownPisCofins(is_array($amounts['pisCofinsDue'] ?? null) ? $amounts['pisCofinsDue'] : [],
                is_array($amounts['dueMinor'] ?? null) ? $amounts['dueMinor'] : []);
            if ($own !== null) {
                $derived['pisCofinsOwn'] = $own;
            }
            $issWithheld = (bool)($amounts['iss']['withheld'] ?? false);
            $profileRetention = $profile['issRetentionType'] ?? null;
            if ($profileRetention === '1' && $issWithheld) {
                // The company setting (tpRetISSQN) wins in the DPS; an invoice contradicting it is refused.
                throw new DomainException('iss_withholding_profile_conflict');
            }
            if ($profileRetention === null) {
                // Derived from the invoice taxes: recorded so that a later request cannot override it.
                $derived['issWithholding'] = $issWithheld ? 2 : 1;
                $derived[self::DERIVED] = ['issWithholding'];
            }
        }

        // Service value (vServ): the lines' bases (akaunting-nfse serviceAmount: item totals). The core
        // stores base = gross - tax for an inclusive rule or component, so such a line counts it back in.
        $amount = 0;
        foreach ($document['lines'] as $line) {
            $lineAmount = (int)$line['baseMinor'] + TaxAssociationService::lineInclusiveTaxMinor($line, $inclusive);
            $amount += max(0, $lineAmount);
        }
        if ($amount < 1) {
            $amount = (int)$document['subtotalMinor'];
        }
        if ($amount < 1) {
            throw new DomainException('invoice_amount_invalid');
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

    /**
     * Own-assessment PIS/COFINS (provider_due) as the DPS fact pisCofinsOwn, or null when none is due
     * (akaunting-nfse FederalTaxPayloadFacts). A due amount needs its line bases (one common base for PIS and
     * COFINS) and a single rule rate, else the emission is refused: a confirmed amount is never dropped.
     * @param array<string,mixed> $due pisCofinsDue of TaxAssociationService::fiscalAmounts()
     * @param array<string,mixed> $dueMinor
     * @return array<string,string>|null
     */
    private static function ownPisCofins(array $due, array $dueMinor): ?array {
        $out = ['base' => '', 'pisRate' => '', 'pis' => '', 'cofinsRate' => '', 'cofins' => ''];
        $base = null;
        foreach (['pis', 'cofins'] as $key) {
            $minor = (int)($dueMinor[$key] ?? 0);
            if ($minor <= 0) {
                continue;
            }
            $entry = is_array($due[$key] ?? null) ? $due[$key] : [];
            $lineBase = $entry['baseMinor'] ?? null;
            if (!is_int($lineBase) || ($base !== null && $base !== $lineBase)) {
                throw new DomainException('pis_cofins_base_unverifiable');
            }
            $rate = $entry['rateBps'] ?? null;
            if (!is_int($rate) || $rate < 0 || $rate > 9999) {
                throw new DomainException('pis_cofins_rate_unverifiable');
            }
            $base = $lineBase;
            $out[$key] = self::decimal($minor);
            $out[$key . 'Rate'] = self::decimal($rate);
        }
        if ($base === null) {
            return null;
        }
        $out['base'] = self::decimal($base);
        return $out;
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
        $locked = is_array($stored[self::DERIVED] ?? null) ? $stored[self::DERIVED] : [];
        foreach ($request as $key => $value) {
            if ($key === self::DERIVED || in_array($key, $locked, true)) {
                continue; // derived from the invoice: never replaced by a request
            }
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

    /** Facts as the DPS receives them: without the derivation bookkeeping. @param array<string,mixed> $facts */
    private static function dpsFacts(array $facts): array {
        unset($facts[self::DERIVED]);
        return $facts;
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

    /** All links of an invoice, oldest first, each brought up to date (persisted). @return list<array<string,mixed>> */
    private function syncAll(int $spaceId, int $documentId): array {
        foreach ($this->rows($spaceId, $documentId) as $row) {
            $this->sync($row);
        }
        return $this->rows($spaceId, $documentId);
    }

    /** Derive and persist one link; returns the stored row. @param array<string,mixed> $link @return array<string,mixed> */
    private function sync(array $link): array {
        $derived = $this->derive($link);
        if ($derived !== null) {
            $this->persist($link, $derived);
        }
        return $this->row((int)$link['id']) ?? $link;
    }

    /**
     * The links as sync() would leave them, computed in memory only (no write): the read paths use it.
     * @param list<array<string,mixed>> $links @return list<array<string,mixed>>
     */
    private function project(array $links): array {
        return $this->state()->project($links);
    }

    /**
     * Pure derivation of a link (InvoiceNfseState::derive(), shared with NfseMailService).
     * @param array<string,mixed> $link
     * @return array{status:string,fields:array<string,mixed>,slot:string,replacesOriginal:bool}|null
     */
    private function derive(array $link): ?array {
        return $this->state()->derive($link);
    }

    private function state(): InvoiceNfseState {
        return $this->state ??= new InvoiceNfseState($this->db, $this->subs, $this->evidenceRepo);
    }

    /**
     * Writes a derivation (fenced by the observed status and slot) and frees or moves the slots.
     * @param array<string,mixed> $link
     * @param array{status:string,fields:array<string,mixed>,slot:string,replacesOriginal:bool} $d
     */
    private function persist(array $link, array $d): void {
        $values = $d['fields'] + ['status' => $d['status']];
        if ($d['slot'] !== (string)$link['slot']) {
            $values['slot'] = $d['slot'];
        }
        if (!$d['replacesOriginal']) {
            $this->update($link, $values);
            return;
        }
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
            $this->update($link, $values);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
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
        // SEFIN's error codes of the submission and of its cancellation (safe subset, SefinErrors).
        $sefinErrors = [];
        $cancellation = null;
        if ($l['submission_id'] !== null) {
            $sub = $this->subs->find((int)$l['space_id'], (int)$l['company_id'], (int)$l['draft_id']);
            if ($sub !== null) {
                $sefinErrors = SefinErrors::forStatus((string)$sub['status'], $sub['response_body'] ?? null);
                if ((string)$sub['status'] === 'accepted') {
                    $c = $this->evidenceRepo->findCancellation((int)$l['space_id'], (int)$l['company_id'],
                        (int)$l['draft_id']);
                    $cancellation = $c === null ? null : ['status' => (string)$c['status'],
                        'errorCode' => $c['error_code'], 'reasonCode' => (string)$c['reason_code'],
                        'attempts' => (int)$c['attempts'],
                        'retryAllowed' => in_array((string)$c['status'], FiscalEvidenceService::CANCEL_RETRYABLE, true),
                        'sefinErrors' => SefinErrors::forStatus((string)$c['status'], $c['response_body'] ?? null)];
                }
            }
        }
        return ['sefinErrors' => $sefinErrors, 'cancellation' => $cancellation,'id' => (int)$l['id'], 'documentId' => (int)$l['document_id'], 'companyId' => (int)$l['company_id'],
            'draftId' => (int)$l['draft_id'], 'issuerCnpj' => (string)$l['issuer_cnpj'], 'kind' => (string)$l['kind'],
            'status' => (string)$l['status'], 'active' => !str_starts_with((string)$l['slot'], 'closed:'),
            'documentNumber' => $l['document_number'], 'categoryId' => $l['category_id'] === null ? null : (int)$l['category_id'],
            'competence' => (string)$l['competence'], 'amountMinor' => (int)$l['amount_minor'],
            'facts' => is_array($facts) ? self::dpsFacts($facts) : [],
            'derivedFacts' => is_array($facts) && is_array($facts[self::DERIVED] ?? null)
                ? array_values($facts[self::DERIVED]) : [],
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

    /** @return list<array<string,mixed>> */
    private function files(int $spaceId, int $companyId, int $draftId): array {
        try {
            $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
            $operator = true;
        } catch (DomainException) {
            $operator = false;
        }
        return array_map(static fn(array $f): array => ['artifactId' => (int)$f['artifact_id'],
            'kind' => (string)$f['kind'], 'status' => (string)$f['status'], 'path' => $operator ? $f['path'] : null,
            'fileId' => $f['file_id'] === null ? null : (int)$f['file_id'], 'errorCode' => $f['error_code'],
            'updatedAt' => (int)$f['updated_at']],
            $this->evidenceRepo->listArtifactFiles($spaceId, $companyId, $draftId));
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
