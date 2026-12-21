<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use OCA\LibreFinance\PublicAPI\FiscalDocument;
use OCA\LibreFinance\PublicAPI\FiscalDocumentSourceInterface;
use OCA\LibreFinanceNfse\AppInfo\Application;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * The NFS-e issued by the workspace, published to other apps through the core fiscal document contract (for
 * example the accounting app's CBS/IBS reconciliation). Read-only: it never calls SEFIN, writes or exposes
 * credentials; core checks the caller's access before calling documents().
 *
 * Only NFS-e accepted in the production environment are fiscal documents; restricted-production (test) notes
 * are never listed. Key = access key, competence = the draft's, invoice = the linked core invoice. Status:
 * cancelled when the cancellation is registered, replaced when an accepted substitute replaced it (projected
 * with InvoiceNfseState, so a lagging stored status does not matter), otherwise authorized. Taxes come from
 * the authorized XML kept as evidence (NfseFiscalTaxes); a note without that XML is listed without taxes.
 */
final class NfseFiscalDocumentSource implements FiscalDocumentSourceInterface {
    public const ID = 'nfse.national';
    public const ENVIRONMENT = 'production';

    public function __construct(private IDBConnection $db, private FiscalEvidenceRepository $evidence,
        private FiscalSubmissionRepository $subs, private IL10N $l10n, private LoggerInterface $logger) {}

    public function id(): string {
        return self::ID;
    }

    public function appId(): string {
        return Application::APP_ID;
    }

    public function label(): string {
        return $this->l10n->t('NFS-e Nacional');
    }

    public function documents(int $spaceId, string $from, string $to, string $afterKey, int $limit): array {
        $i = IQueryBuilder::PARAM_INT;
        $q = $this->db->getQueryBuilder();
        $q->select('s.id', 's.company_id', 's.draft_id', 's.issuer_cnpj', 's.access_key', 's.nfse_number',
            's.issued_at', 's.created_at', 'd.competence', 'd.amount_minor')
            ->from(FiscalSubmissionRepository::TABLE, 's')
            ->innerJoin('s', 'lfn_drafts', 'd', $q->expr()->eq('s.draft_id', 'd.id'))
            ->where($q->expr()->eq('s.space_id', $q->createNamedParameter($spaceId, $i)))
            ->andWhere($q->expr()->eq('d.space_id', $q->createNamedParameter($spaceId, $i)))
            ->andWhere($q->expr()->eq('s.environment', $q->createNamedParameter(self::ENVIRONMENT)))
            ->andWhere($q->expr()->eq('s.status', $q->createNamedParameter('accepted')))
            ->andWhere($q->expr()->isNotNull('s.access_key'))
            ->andWhere($q->expr()->gt('s.access_key', $q->createNamedParameter($afterKey)))
            ->andWhere($q->expr()->gte('d.competence', $q->createNamedParameter($from)))
            ->andWhere($q->expr()->lte('d.competence', $q->createNamedParameter($to)))
            ->orderBy('s.access_key', 'ASC')
            ->setMaxResults(max(1, $limit));
        $rows = $q->executeQuery()->fetchAll();
        if ($rows === []) {
            return [];
        }
        $byCompany = [];
        foreach ($rows as $r) {
            $byCompany[(int)$r['company_id']][] = (int)$r['draft_id'];
        }
        $cancelled = [];
        $links = [];
        foreach ($byCompany as $companyId => $drafts) {
            $cancelled += $this->cancelledDrafts($spaceId, $companyId, $drafts);
            $links += $this->invoiceLinks($spaceId, $companyId, $drafts);
        }
        $out = [];
        foreach ($rows as $r) {
            $draftId = (int)$r['draft_id'];
            $link = $links[$draftId] ?? null;
            $status = isset($cancelled[$draftId]) ? 'cancelled'
                : (($link['status'] ?? null) === 'substituted' ? 'replaced' : 'authorized');
            $artifact = $this->evidence->latestArtifact((int)$r['id'], 'nfse_xml');
            $xml = $artifact === null ? null : base64_decode((string)$artifact['content_b64'], true);
            $facts = is_string($xml) ? NfseFiscalTaxes::read($xml) : null;
            try {
                $out[] = new FiscalDocument(
                    (string)$r['access_key'], 'nfse', 'outbound', $status,
                    (string)($r['nfse_number'] ?? '') !== '' ? (string)$r['nfse_number'] : (string)$r['access_key'],
                    self::issuedAt((string)($r['issued_at'] ?? ''), (int)$r['created_at']),
                    substr((string)$r['competence'], 0, 10),
                    (string)$r['issuer_cnpj'], $facts['takerTaxId'] ?? null,
                    $facts['serviceMinor'] ?? (int)$r['amount_minor'], 'BRL', $facts['taxes'] ?? [],
                    $link === null ? null : (int)$link['document_id']);
            } catch (\InvalidArgumentException $e) {
                // A stored row the contract rejects is skipped, never invented; the operator sees it in the log.
                $this->logger->warning('NFS-e not published as fiscal document: ' . $e->getMessage(),
                    ['app' => Application::APP_ID, 'submissionId' => (int)$r['id']]);
            }
        }
        return $out;
    }

    /** UTC epoch seconds of the SEFIN processing time (ISO 8601 with offset); falls back to the record time. */
    public static function issuedAt(string $issued, int $fallback): int {
        if ($issued !== '') {
            try {
                return (new \DateTimeImmutable($issued))->getTimestamp();
            } catch (\Exception) {
            }
        }
        return max(1, $fallback);
    }

    /** @param list<int> $drafts @return array<int,true> drafts whose cancellation is registered */
    private function cancelledDrafts(int $spaceId, int $companyId, array $drafts): array {
        $q = $this->db->getQueryBuilder();
        $q->select('draft_id')->from(FiscalEvidenceRepository::CANCELLATIONS)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('registered')))
            ->andWhere($q->expr()->in('draft_id', $q->createNamedParameter($drafts, IQueryBuilder::PARAM_INT_ARRAY)));
        $out = [];
        foreach ($q->executeQuery()->fetchAll() as $r) {
            $out[(int)$r['draft_id']] = true;
        }
        return $out;
    }

    /**
     * Invoice link per draft, projected with every link of the same invoices (InvoiceNfseState::project).
     * @param list<int> $drafts @return array<int,array<string,mixed>>
     */
    private function invoiceLinks(int $spaceId, int $companyId, array $drafts): array {
        $i = IQueryBuilder::PARAM_INT;
        $q = $this->db->getQueryBuilder();
        $q->selectDistinct('document_id')->from('lfn_invoice_nfse')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, $i)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, $i)))
            ->andWhere($q->expr()->in('draft_id', $q->createNamedParameter($drafts, IQueryBuilder::PARAM_INT_ARRAY)));
        $documents = array_map(static fn(array $r): int => (int)$r['document_id'], $q->executeQuery()->fetchAll());
        if ($documents === []) {
            return [];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfn_invoice_nfse')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, $i)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, $i)))
            ->andWhere($q->expr()->in('document_id', $q->createNamedParameter($documents, IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('id', 'ASC');
        $state = new InvoiceNfseState($this->db, $this->subs, $this->evidence);
        $out = [];
        foreach ($state->project($q->executeQuery()->fetchAllAssociative()) as $l) {
            $out[(int)$l['draft_id']] = $l;
        }
        return $out;
    }
}
