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

/**
 * Monthly NFS-e report per competence (akaunting-nfse CompetenceClosingReport, the "fechamento"): every NFS-e
 * accepted by SEFIN for the company in one environment whose competence falls in the month, with its status
 * (issued, cancelled, substituted) and its amounts. Read-only; nothing is posted to the ledger.
 *
 * Amounts come from the authorized NFS-e XML preserved as evidence (nfse_xml artifact) when there is one:
 * service value (vServ), ISS (vISSQN) and its withholding (tpRetISSQN 2/3), withheld federal taxes (vRetIRRF,
 * vRetCSLL, vRetCP) and net value (vLiq). Since NT 007/2026 vRetCSLL carries the withheld PIS + COFINS + CSLL
 * total: the row keeps it as `vRetCSLLMinor` (reconciliation) and splits it into `pisMinor`, `cofinsMinor` and
 * `csllMinor` from the emission's stored facts (lfn_invoice_nfse.facts federalWithheld) when they add up to
 * exactly that total; otherwise the three are null (unknown split) and the summary counts the row in
 * `withheldSplitUnknown`. Without it the service value is the draft's and the taxes are
 * unknown (the row says `source: draft`, and the summary counts it in `withoutAuthorizedXml`). As in
 * akaunting-nfse, cancelled and substituted NFS-e stay listed but never add to the totals. The `adn` section
 * counts NFS-e of the same competence found in the ADN distribution (AdnSyncService) as emitted by the
 * company but not known locally (for instance issued by another system in parallel).
 */
final class NfseReportService {
    public const COLUMNS = ['competence', 'status', 'environment', 'source', 'draftId', 'documentId', 'documentNumber',
        'nfseNumber', 'accessKey', 'issuedAt', 'serviceMinor', 'issMinor', 'issWithheld', 'irrfMinor', 'pisMinor',
        'cofinsMinor', 'csllMinor', 'vRetCSLLMinor', 'cpMinor', 'federalWithheldMinor', 'liquidMinor'];
    private const MONEY = ['serviceMinor', 'issMinor', 'irrfMinor', 'pisMinor', 'cofinsMinor', 'csllMinor',
        'vRetCSLLMinor', 'cpMinor', 'federalWithheldMinor', 'liquidMinor'];

    public function __construct(private FinanceApi $finance, private IDBConnection $db,
        private FiscalEvidenceRepository $evidence, private FiscalSubmissionRepository $subs) {}

    /** @return array<string,mixed> */
    public function monthly(int $spaceId, int $companyId, string $issuerCnpj, string $competence,
        string $environment): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE);
        // Read-only for viewers: no company resolution (an operator capability in the core API); every query
        // below is scoped by space, company and issuer CNPJ.
        $cnpj = BulkNfseService::readScope($companyId, $issuerCnpj);
        if (preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $competence) !== 1) {
            throw new DomainException('competence_invalid');
        }
        if (!isset(AdnDistributionTransport::BASES[$environment])) {
            throw new DomainException('environment_invalid');
        }
        $i = IQueryBuilder::PARAM_INT;
        $q = $this->db->getQueryBuilder();
        $q->select('s.id', 's.draft_id', 's.environment', 's.access_key', 's.nfse_number', 's.issued_at',
            'd.competence', 'd.amount_minor')
            ->from(FiscalSubmissionRepository::TABLE, 's')
            ->innerJoin('s', 'lfn_drafts', 'd', $q->expr()->eq('s.draft_id', 'd.id'))
            ->where($q->expr()->eq('s.space_id', $q->createNamedParameter($spaceId, $i)))
            ->andWhere($q->expr()->eq('s.company_id', $q->createNamedParameter($companyId, $i)))
            ->andWhere($q->expr()->eq('d.space_id', $q->createNamedParameter($spaceId, $i)))
            ->andWhere($q->expr()->eq('s.issuer_cnpj', $q->createNamedParameter($cnpj)))
            ->andWhere($q->expr()->eq('s.environment', $q->createNamedParameter($environment)))
            ->andWhere($q->expr()->eq('s.status', $q->createNamedParameter('accepted')))
            ->andWhere($q->expr()->like('d.competence',
                $q->createNamedParameter($this->db->escapeLikeParameter($competence) . '-%')))
            ->orderBy('d.competence', 'ASC')->addOrderBy('s.id', 'ASC');
        $submissions = $q->executeQuery()->fetchAll();
        $drafts = array_map(static fn(array $r): int => (int)$r['draft_id'], $submissions);
        $cancelled = $this->cancelledDrafts($spaceId, $companyId, $drafts);
        $links = $this->invoiceLinks($spaceId, $companyId, $drafts);
        $rows = [];
        $summary = ['issued' => 0, 'cancelled' => 0, 'substituted' => 0, 'withoutAuthorizedXml' => 0,
            'serviceMinor' => 0, 'issMinor' => 0, 'issWithheldMinor' => 0, 'issDueMinor' => 0, 'irrfMinor' => 0,
            'pisMinor' => 0, 'cofinsMinor' => 0, 'csllMinor' => 0, 'vRetCSLLMinor' => 0, 'withheldSplitUnknown' => 0,
            'cpMinor' => 0, 'federalWithheldMinor' => 0, 'liquidMinor' => 0];
        foreach ($submissions as $s) {
            $draftId = (int)$s['draft_id'];
            $link = $links[$draftId] ?? null;
            $status = isset($cancelled[$draftId]) ? 'cancelled'
                : (($link['status'] ?? null) === 'substituted' ? 'substituted' : 'issued');
            $artifact = $this->evidence->latestArtifact((int)$s['id'], 'nfse_xml');
            $xml = $artifact === null ? null : base64_decode((string)$artifact['content_b64'], true);
            $values = is_string($xml) ? self::values($xml) : null;
            $split = $values === null ? null
                : self::socialSplit($link['facts'] ?? null, $values['vRetCSLLMinor'] ?? null);
            $row = ['competence' => (string)$s['competence'], 'status' => $status,
                'environment' => (string)$s['environment'], 'source' => $values === null ? 'draft' : 'authorized_xml',
                'draftId' => $draftId, 'documentId' => $link === null ? null : (int)$link['document_id'],
                'documentNumber' => $link['document_number'] ?? null, 'nfseNumber' => $s['nfse_number'],
                'accessKey' => $s['access_key'], 'issuedAt' => $s['issued_at'],
                'serviceMinor' => $values['serviceMinor'] ?? (int)$s['amount_minor'],
                'issMinor' => $values['issMinor'] ?? null, 'issWithheld' => $values['issWithheld'] ?? null,
                'irrfMinor' => $values['irrfMinor'] ?? null, 'pisMinor' => $split['pis'] ?? null,
                'cofinsMinor' => $split['cofins'] ?? null, 'csllMinor' => $split['csll'] ?? null,
                'vRetCSLLMinor' => $values['vRetCSLLMinor'] ?? null,
                'cpMinor' => $values['cpMinor'] ?? null, 'federalWithheldMinor' => $values['federalWithheldMinor'] ?? null,
                'liquidMinor' => $values['liquidMinor'] ?? null];
            $rows[] = $row;
            $summary[$status]++;
            if ($status !== 'issued') {
                continue; // listed for audit, never in the totals
            }
            $summary['serviceMinor'] += $row['serviceMinor'];
            if ($values === null) {
                $summary['withoutAuthorizedXml']++;
                continue;
            }
            foreach (['issMinor', 'irrfMinor', 'pisMinor', 'cofinsMinor', 'csllMinor', 'vRetCSLLMinor', 'cpMinor',
                'federalWithheldMinor', 'liquidMinor'] as $k) {
                $summary[$k] += (int)($row[$k] ?? 0);
            }
            if ($split === null) {
                $summary['withheldSplitUnknown']++;
            }
            $summary[$row['issWithheld'] === true ? 'issWithheldMinor' : 'issDueMinor'] += (int)($row['issMinor'] ?? 0);
        }
        return ['competence' => $competence, 'environment' => $environment, 'issuerCnpj' => $cnpj,
            'productionFiscalValidity' => $environment === 'production', 'summary' => $summary,
            'adn' => $this->adnNotKnown($spaceId, $companyId, $cnpj, $environment, $competence), 'rows' => $rows];
    }

    /** CSV of the report rows (decimal amounts, stable machine-facing column names). @param array<string,mixed> $report */
    public static function csv(array $report): string {
        $h = fopen('php://temp', 'w+b');
        fputcsv($h, self::COLUMNS, ',', '"', '');
        foreach ($report['rows'] as $row) {
            $line = [];
            foreach (self::COLUMNS as $c) {
                $v = $row[$c] ?? null;
                $v = match (true) {
                    $v === null => '',
                    in_array($c, self::MONEY, true) => self::decimal((int)$v),
                    is_bool($v) => $v ? '1' : '0',
                    default => (string)$v,
                };
                // Spreadsheet formula injection: a cell never starts with = + - @ (amounts are never negative).
                $line[] = preg_match('/^[=+\-@\t\r]/', $v) === 1 ? "'" . $v : $v;
            }
            fputcsv($h, $line, ',', '"', '');
        }
        rewind($h);
        $out = (string)stream_get_contents($h);
        fclose($h);
        return $out;
    }

    /**
     * Amounts of an authorized NFS-e XML (local-name XPath, no network, no entities); null when unreadable.
     * vRetCSLLMinor is vRetCSLL as written: the PIS + COFINS + CSLL withheld total (NT 007/2026).
     * @return array{serviceMinor:?int,issMinor:?int,issWithheld:?bool,irrfMinor:?int,vRetCSLLMinor:?int,cpMinor:?int,federalWithheldMinor:int,liquidMinor:?int}|null
     */
    public static function values(string $xml): ?array {
        if (strlen($xml) > AdnSyncService::XML_MAX || trim($xml) === '' || stripos($xml, '<!DOCTYPE') !== false) {
            return null;
        }
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            if (!$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $dom->doctype !== null) {
                return null;
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $x = new \DOMXPath($dom);
        $n = static fn(string $name): string => '*[local-name()="' . $name . '"]';
        $first = static function (array $paths) use ($x): ?string {
            foreach ($paths as $path) {
                $nodes = $x->query($path);
                if ($nodes !== false && $nodes->length > 0 && trim((string)$nodes->item(0)?->textContent) !== '') {
                    return trim((string)$nodes->item(0)?->textContent);
                }
            }
            return null;
        };
        $root = $x->query('//' . $n('infNFSe'));
        if ($root === false || $root->length !== 1) {
            return null;
        }
        $vals = '//' . $n('infDPS') . '/' . $n('valores') . '/';
        $fed = $vals . $n('trib') . '/' . $n('tribFed') . '/';
        $retention = $first([$vals . $n('trib') . '/' . $n('tribMun') . '/' . $n('tpRetISSQN')]);
        $out = [
            'serviceMinor' => AdnSyncService::minor($first([$vals . $n('vServPrest') . '/' . $n('vServ')])),
            'issMinor' => AdnSyncService::minor($first(['//' . $n('infNFSe') . '/' . $n('valores') . '/' . $n('vISSQN'),
                $vals . $n('trib') . '/' . $n('tribMun') . '/' . $n('vISSQN')])),
            'issWithheld' => $retention === null ? null : in_array($retention, ['2', '3'], true),
            'irrfMinor' => AdnSyncService::minor($first([$fed . $n('vRetIRRF')])),
            'vRetCSLLMinor' => AdnSyncService::minor($first([$fed . $n('vRetCSLL')])),
            'cpMinor' => AdnSyncService::minor($first([$fed . $n('vRetCP')])),
            'liquidMinor' => AdnSyncService::minor($first(['//' . $n('infNFSe') . '/' . $n('valores') . '/' . $n('vLiq')])),
        ];
        if ($out['serviceMinor'] === null) {
            return null;
        }
        $out['federalWithheldMinor'] = (int)$out['irrfMinor'] + (int)$out['vRetCSLLMinor'] + (int)$out['cpMinor'];
        return $out;
    }

    /**
     * PIS / COFINS / CSLL withheld, from the emission's stored facts (federalWithheld decimal strings), when
     * they add up to exactly the vRetCSLL of the authorized XML. No vRetCSLL (or zero) with no social
     * withholding in the facts: all zero. Anything else (no facts, a different total): null, unknown.
     * @return array{pis:int,cofins:int,csll:int}|null
     */
    public static function socialSplit(mixed $factsJson, ?int $vRetCsll): ?array {
        $facts = is_string($factsJson) ? json_decode($factsJson, true) : null;
        $given = is_array($facts) && is_array($facts['federalWithheld'] ?? null) ? $facts['federalWithheld'] : null;
        $cents = static function (mixed $v): ?int {
            if ($v === null || $v === '') {
                return 0;
            }
            return is_string($v) && preg_match('/^(0|[1-9][0-9]{0,12})\.([0-9]{2})$/D', $v, $m) === 1
                ? (int)$m[1] * 100 + (int)$m[2] : null;
        };
        $split = ['pis' => 0, 'cofins' => 0, 'csll' => 0];
        if ($given !== null) {
            foreach ($split as $k => $_) {
                $c = $cents($given[$k] ?? null);
                if ($c === null) {
                    return null;
                }
                $split[$k] = $c;
            }
        }
        $total = $split['pis'] + $split['cofins'] + $split['csll'];
        if ($given === null) {
            return (int)$vRetCsll === 0 ? $split : null;
        }
        return $total === (int)$vRetCsll ? $split : null;
    }

    private static function decimal(int $minor): string {
        return intdiv($minor, 100) . '.' . str_pad((string)($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @param list<int> $drafts @return array<int,true> drafts whose cancellation is registered */
    private function cancelledDrafts(int $spaceId, int $companyId, array $drafts): array {
        $out = [];
        foreach (array_chunk($drafts, 500) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('draft_id')->from(FiscalEvidenceRepository::CANCELLATIONS)
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('registered')))
                ->andWhere($q->expr()->in('draft_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($q->executeQuery()->fetchAll() as $r) {
                $out[(int)$r['draft_id']] = true;
            }
        }
        return $out;
    }

    /**
     * Invoice NFS-e link per draft, projected (InvoiceNfseState::project) with every link of the same invoices:
     * the stored status can lag (no sync since SEFIN accepted a substitution), so an original replaced by an
     * accepted substitute reads as substituted here even before any sync.
     * @param list<int> $drafts @return array<int,array<string,mixed>>
     */
    private function invoiceLinks(int $spaceId, int $companyId, array $drafts): array {
        $i = IQueryBuilder::PARAM_INT;
        $documents = [];
        foreach (array_chunk($drafts, 500) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->selectDistinct('document_id')->from('lfn_invoice_nfse')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, $i)))
                ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, $i)))
                ->andWhere($q->expr()->in('draft_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($q->executeQuery()->fetchAll() as $r) {
                $documents[(int)$r['document_id']] = true;
            }
        }
        $links = [];
        foreach (array_chunk(array_keys($documents), 500) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('*')->from('lfn_invoice_nfse')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, $i)))
                ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, $i)))
                ->andWhere($q->expr()->in('document_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->orderBy('id', 'ASC');
            foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
                $links[] = $r;
            }
        }
        $state = new InvoiceNfseState($this->db, $this->subs, $this->evidence);
        $out = [];
        foreach ($state->project($links) as $l) {
            $out[(int)$l['draft_id']] = $l;
        }
        return $out;
    }

    /** @return array{emittedNotKnownLocally:int,serviceMinor:int} ADN-distributed NFS-e of the month unknown here */
    private function adnNotKnown(int $spaceId, int $companyId, string $cnpj, string $environment, string $competence): array {
        $i = IQueryBuilder::PARAM_INT;
        $q = $this->db->getQueryBuilder();
        $q->select('access_key', 'service_minor')->from(AdnSyncService::DOCUMENTS)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, $i)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, $i)))
            ->andWhere($q->expr()->eq('issuer_cnpj', $q->createNamedParameter($cnpj)))
            ->andWhere($q->expr()->eq('environment', $q->createNamedParameter($environment)))
            ->andWhere($q->expr()->eq('fiscal_role', $q->createNamedParameter('emitted')))
            ->andWhere($q->expr()->like('competence',
                $q->createNamedParameter($this->db->escapeLikeParameter($competence) . '-%')));
        $docs = $q->executeQuery()->fetchAll();
        $known = [];
        foreach (array_chunk(array_values(array_filter(array_map(static fn(array $d): string => (string)$d['access_key'],
            $docs), static fn(string $k): bool => $k !== '')), 500) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('access_key')->from(FiscalSubmissionRepository::TABLE)
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, $i)))
                ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, $i)))
                ->andWhere($q->expr()->in('access_key', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
            foreach ($q->executeQuery()->fetchAll() as $r) {
                $known[(string)$r['access_key']] = true;
            }
        }
        $out = ['emittedNotKnownLocally' => 0, 'serviceMinor' => 0];
        $seen = [];
        foreach ($docs as $d) {
            $key = (string)$d['access_key'];
            if (($key !== '' && isset($known[$key])) || ($key !== '' && isset($seen[$key]))) {
                continue;
            }
            $seen[$key] = true;
            $out['emittedNotKnownLocally']++;
            $out['serviceMinor'] += (int)$d['service_minor'];
        }
        return $out;
    }
}
