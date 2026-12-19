<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Read-only derivation of the NFS-e state of an invoice (lfn_invoice_nfse links) from the authoritative
 * submission / cancellation records, shared by InvoiceNfseService (status, sync) and NfseMailService (only the
 * invoice's current accepted NFS-e may be e-mailed). Has no service dependencies, so the mail service can use it
 * without a cycle (InvoiceNfseService -> FiscalEvidenceService -> NfseMailService).
 */
final class InvoiceNfseState {
    /** Submission states in which nothing reached SEFIN: the draft may still be discarded. */
    public const DISCARDABLE_SUBMISSIONS = ['reserved', 'not_sent'];
    private const TABLE = 'lfn_invoice_nfse';

    public function __construct(private IDBConnection $db, private FiscalSubmissionRepository $subs,
        private FiscalEvidenceRepository $evidence) {}

    /**
     * The invoice link of a draft, projected with every link of its invoice: null when the draft has no invoice
     * link; else whether it is the invoice's current accepted NFS-e (current primary, accepted, same draft) and
     * its own projected status (e.g. substituted).
     * @return array{documentId:int,current:bool,status:string}|null
     */
    public function ofDraft(int $spaceId, int $companyId, int $draftId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('document_id')->from(self::TABLE)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('draft_id', $q->createNamedParameter($draftId, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        $documentId = $q->executeQuery()->fetchOne();
        if ($documentId === false) {
            return null;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TABLE)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('document_id', $q->createNamedParameter((int)$documentId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC');
        $links = array_values(array_filter($this->project($q->executeQuery()->fetchAllAssociative()),
            static fn(array $l): bool => (int)$l['company_id'] === $companyId));
        $current = null;
        $own = null;
        foreach ($links as $l) {
            if ($l['slot'] === 'primary') {
                $current = $l;
            }
            if ((int)$l['draft_id'] === $draftId) {
                $own = $l;
            }
        }
        return ['documentId' => (int)$documentId,
            'current' => $current !== null && (string)$current['status'] === 'accepted'
                && (int)$current['draft_id'] === $draftId,
            'status' => (string)($own['status'] ?? '')];
    }

    /**
     * The links as sync() would leave them, computed in memory only (no write): the read paths use it.
     * @param list<array<string,mixed>> $links @return list<array<string,mixed>>
     */
    public function project(array $links): array {
        $closeOriginal = [];
        foreach ($links as $i => $link) {
            $d = $this->derive($link);
            if ($d === null) {
                continue;
            }
            $links[$i] = $d['fields'] + ['status' => $d['status'], 'slot' => $d['slot']] + $link;
            if ($d['replacesOriginal']) {
                $closeOriginal[(int)$link['replaces_id']] = true;
            }
        }
        foreach ($links as $i => $link) {
            if (isset($closeOriginal[(int)$link['id']]) && $link['slot'] === 'primary') {
                $links[$i] = ['status' => 'substituted', 'slot' => 'closed:' . (int)$link['id']] + $link;
            }
        }
        return $links;
    }

    /**
     * Pure derivation of a link from the authoritative submission / cancellation records: its status,
     * mirrored fields and slot, and whether an accepted substitution replaces its original. Null when
     * nothing changes (a final row, or an active row already up to date).
     * @param array<string,mixed> $link
     * @return array{status:string,fields:array<string,mixed>,slot:string,replacesOriginal:bool}|null
     */
    public function derive(array $link): ?array {
        if (!in_array((string)$link['status'], InvoiceNfseService::ACTIVE, true)) {
            return null;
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
                in_array($s, self::DISCARDABLE_SUBMISSIONS, true) => 'draft',
                default => 'submitted',
            };
            $fields = ['submission_id' => (int)$sub['id'], 'environment' => (string)$sub['environment'],
                'dps_id' => $sub['dps_id'], 'access_key' => $sub['access_key'], 'nfse_number' => $sub['nfse_number']];
        }
        if ($status === 'accepted') {
            $can = $this->evidence->findCancellation($spaceId, $companyId, (int)$link['draft_id']);
            if ($can !== null && (string)$can['status'] === 'registered') {
                $status = 'cancelled';
            }
        }
        if ($status === 'accepted' && $link['slot'] === 'substitution') {
            // SEFIN accepted the replacement: the original is substituted, the replacement is current.
            return ['status' => 'accepted', 'fields' => $fields, 'slot' => 'primary', 'replacesOriginal' => true];
        }
        if (in_array($status, ['rejected', 'cancelled'], true)) {
            return ['status' => $status, 'fields' => $fields, 'slot' => 'closed:' . (int)$link['id'],
                'replacesOriginal' => false];
        }
        if ($status !== $link['status'] || self::changed($link, $fields)) {
            return ['status' => $status, 'fields' => $fields, 'slot' => (string)$link['slot'],
                'replacesOriginal' => false];
        }
        return null;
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
}
