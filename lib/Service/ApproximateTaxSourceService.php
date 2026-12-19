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
 * Append-only, company-scoped sources of the approximate consumer tax burden (Lei 12.741/2012,
 * Decreto 8.264/2014; the DPS totTrib group), ported from akaunting-nfse ApproximateTaxSource and
 * ApproximateTaxSourceResolver. A source is operator-supplied provenance for an ESTIMATE: it is not
 * the assessed ISSQN, a retention or IBS/CBS, and it is never derived from invoice taxes. Rows are
 * never updated or deleted; a new version is a new row. No matching source means "not informed",
 * never a numeric zero.
 */
final class ApproximateTaxSourceService {
    public const KINDS = ['independent_estimate', 'taxpayer_declaration', 'documented_zero'];
    public const SIMPLES_OPTIONS = ['1', '2', '3'];
    public const DEFAULT_LIMIT = 50;
    public const MAX_LIMIT = 100;
    /** akaunting-nfse storeApproximateTaxes: 0..999.99, at most two decimals, comma or dot. */
    private const PERCENT = '/^(?:0|[1-9][0-9]{0,2})(?:[.,][0-9]{1,2})?$/D';
    private const COLUMNS = ['id', 'national_service_code', 'simples_option', 'competence_from', 'competence_until',
        'source_kind', 'source_name', 'source_version', 'source_reference', 'federal_percent', 'state_percent',
        'municipal_percent', 'created_by', 'created_at'];

    public function __construct(private FinanceApi $finance, private IDBConnection $db,
        private IUserSession $session) {}

    /**
     * Newest first (akaunting-nfse approximateTaxSources). $limit and $page are raw query strings,
     * validated here ('' = default).
     * @return array<string,mixed>
     */
    public function list(int $spaceId, int $companyId, string $issuerCnpj, string $limit = '', string $page = ''): array {
        $this->authorize($spaceId, $companyId, $issuerCnpj);
        $perPage = $limit === '' ? self::DEFAULT_LIMIT : self::positive($limit, 'limit_invalid');
        if ($perPage > self::MAX_LIMIT) {
            throw new DomainException('limit_invalid');
        }
        $current = $page === '' ? 1 : self::positive($page, 'page_invalid');
        $i = IQueryBuilder::PARAM_INT;
        $c = $this->db->getQueryBuilder();
        $c->select($c->func()->count('id', 'total'))->from('lfn_approx_tax_sources')
            ->where($c->expr()->eq('space_id', $c->createNamedParameter($spaceId, $i)))
            ->andWhere($c->expr()->eq('company_id', $c->createNamedParameter($companyId, $i)));
        $total = (int)$c->executeQuery()->fetchOne();
        $q = $this->db->getQueryBuilder();
        $q->select(...self::COLUMNS)->from('lfn_approx_tax_sources')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, $i)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, $i)))
            ->orderBy('id', 'DESC')->setMaxResults($perPage)->setFirstResult(($current - 1) * $perPage);
        $rows = $q->executeQuery()->fetchAllAssociative();
        return ['sources' => array_map([self::class, 'present'], $rows), 'kinds' => self::KINDS,
            'meta' => ['currentPage' => $current, 'lastPage' => max(1, (int)ceil($total / $perPage)),
                'perPage' => $perPage, 'total' => $total]];
    }

    /**
     * akaunting-nfse storeApproximateTaxes. A duplicate (service, regime, start, version) in the
     * company is refused: a conflicting version identifier must be fixed explicitly.
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function create(int $spaceId, int $companyId, string $issuerCnpj, array $input): array {
        $this->authorize($spaceId, $companyId, $issuerCnpj);
        $uid = $this->uid();
        $v = self::validate($input);
        $i = IQueryBuilder::PARAM_INT;
        if ($this->exists($spaceId, $companyId, $v)) {
            throw new DomainException('approximate_source_duplicate');
        }
        $q = $this->db->getQueryBuilder();
        try {
            $q->insert('lfn_approx_tax_sources')->values([
                'space_id' => $q->createNamedParameter($spaceId, $i),
                'company_id' => $q->createNamedParameter($companyId, $i),
                'national_service_code' => $q->createNamedParameter($v['nationalServiceCode']),
                'simples_option' => $q->createNamedParameter((int)$v['simplesOption'], $i),
                'competence_from' => $q->createNamedParameter($v['competenceFrom']),
                'competence_until' => $q->createNamedParameter($v['competenceUntil'],
                    $v['competenceUntil'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
                'source_kind' => $q->createNamedParameter($v['sourceKind']),
                'source_name' => $q->createNamedParameter($v['sourceName']),
                'source_version' => $q->createNamedParameter($v['sourceVersion']),
                'source_reference' => $q->createNamedParameter($v['sourceReference']),
                'federal_percent' => $q->createNamedParameter($v['federalPercent']),
                'state_percent' => $q->createNamedParameter($v['statePercent']),
                'municipal_percent' => $q->createNamedParameter($v['municipalPercent']),
                'created_by' => $q->createNamedParameter($uid),
                'created_at' => $q->createNamedParameter(time(), $i),
            ])->executeStatement();
        } catch (\OCP\DB\Exception $e) {
            if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('approximate_source_duplicate', previous: $e);
            }
            throw $e;
        }
        return ['id' => $q->getLastInsertId()] + $v;
    }

    /**
     * The source governing a fiscal operation (akaunting-nfse ApproximateTaxSourceResolver): same
     * company, service code and Simples option, competence_from <= date and (no end or end >= date);
     * the latest start wins, ties go to the latest recorded row (highest id). Null when none.
     * @return array<string,mixed>|null
     */
    public function sourceFor(int $spaceId, int $companyId, string $serviceCode, int $simplesOption,
        string $competenceDate): ?array {
        $this->finance->requireModule($spaceId, DraftService::MODULE);
        if (!preg_match('/^[0-9]{6}$/D', $serviceCode) || !in_array((string)$simplesOption, self::SIMPLES_OPTIONS, true)
            || !self::date($competenceDate)) {
            return null;
        }
        $i = IQueryBuilder::PARAM_INT;
        $q = $this->db->getQueryBuilder();
        $q->select(...self::COLUMNS)->from('lfn_approx_tax_sources')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, $i)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, $i)))
            ->andWhere($q->expr()->eq('national_service_code', $q->createNamedParameter($serviceCode)))
            ->andWhere($q->expr()->eq('simples_option', $q->createNamedParameter($simplesOption, $i)))
            ->andWhere($q->expr()->lte('competence_from', $q->createNamedParameter($competenceDate)))
            ->andWhere($q->expr()->orX($q->expr()->isNull('competence_until'),
                $q->expr()->gte('competence_until', $q->createNamedParameter($competenceDate))))
            ->orderBy('competence_from', 'DESC')->addOrderBy('id', 'DESC')->setMaxResults(1);
        $row = $q->executeQuery()->fetchAssociative();
        return $row ? self::present($row) : null;
    }

    /**
     * akaunting-nfse ApproximateTaxSourceResolver::resolve(): the three percentages of the
     * governing source with its provenance, or status "unknown" with a reason and empty values.
     * @return array{status:string,reason:?string,source:?array<string,mixed>,federal:string,state:string,municipal:string}
     */
    public function resolve(int $spaceId, int $companyId, string $serviceCode, ?int $simplesOption,
        string $competenceDate): array {
        if (!preg_match('/^[0-9]{6}$/D', $serviceCode)) {
            return self::unknown('missing_company_or_service');
        }
        if ($simplesOption === null) {
            return self::unknown('simples_option_unverifiable');
        }
        $source = $this->sourceFor($spaceId, $companyId, $serviceCode, $simplesOption, $competenceDate);
        if ($source === null) {
            return self::unknown('source_not_configured');
        }
        return [
            'status' => match ($source['sourceKind']) {
                'documented_zero' => 'documented_zero',
                'independent_estimate' => 'sourced_estimate',
                default => 'taxpayer_declaration',
            },
            'reason' => null,
            'source' => ['id' => $source['id'], 'kind' => $source['sourceKind'], 'name' => $source['sourceName'],
                'version' => $source['sourceVersion'], 'reference' => $source['sourceReference'],
                'nationalServiceCode' => $serviceCode, 'simplesOption' => (string)$simplesOption,
                'competence' => $competenceDate, 'competenceFrom' => $source['competenceFrom'],
                'competenceUntil' => $source['competenceUntil']],
            'federal' => $source['federalPercent'],
            'state' => $source['statePercent'],
            'municipal' => $source['municipalPercent'],
        ];
    }

    /** @return array{status:string,reason:string,source:null,federal:string,state:string,municipal:string} */
    private static function unknown(string $reason): array {
        return ['status' => 'unknown', 'reason' => $reason, 'source' => null, 'federal' => '', 'state' => '',
            'municipal' => ''];
    }

    /**
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    private static function validate(array $in): array {
        $s = static fn(string $key): string => is_string($in[$key] ?? null) ? trim($in[$key]) : '';
        $code = $s('nationalServiceCode');
        if (!preg_match('/^[0-9]{6}$/D', $code)) {
            throw new DomainException('national_service_code_invalid');
        }
        $rawOption = $in['simplesOption'] ?? null;
        $option = is_int($rawOption) ? (string)$rawOption : $s('simplesOption');
        if (!in_array($option, self::SIMPLES_OPTIONS, true)) {
            throw new DomainException('simples_option_invalid');
        }
        $from = $s('competenceFrom');
        if (!self::date($from)) {
            throw new DomainException('competence_from_invalid');
        }
        $until = $s('competenceUntil');
        if ($until !== '' && (!self::date($until) || $until < $from)) {
            throw new DomainException('competence_until_invalid');
        }
        $kind = $s('sourceKind');
        if (!in_array($kind, self::KINDS, true)) {
            throw new DomainException('source_kind_invalid');
        }
        foreach (['sourceName' => [3, 160], 'sourceVersion' => [1, 80], 'sourceReference' => [5, 255]] as $key => [$min, $max]) {
            $length = mb_strlen($s($key));
            if ($length < $min || $length > $max) {
                throw new DomainException(strtolower((string)preg_replace('/[A-Z]/', '_$0', $key)) . '_invalid');
            }
        }
        $percents = [];
        foreach (['federalPercent' => 'federal', 'statePercent' => 'state', 'municipalPercent' => 'municipal'] as $key => $name) {
            $raw = $s($key);
            if (!preg_match(self::PERCENT, $raw)) {
                throw new DomainException($name . '_percent_invalid');
            }
            $parts = explode('.', str_replace(',', '.', $raw), 2);
            $percents[$key] = $parts[0] . '.' . str_pad($parts[1] ?? '', 2, '0');
        }
        if ($kind === 'documented_zero' && array_values($percents) !== ['0.00', '0.00', '0.00']) {
            throw new DomainException('documented_zero_requires_zero');
        }
        return ['nationalServiceCode' => $code, 'simplesOption' => $option, 'competenceFrom' => $from,
            'competenceUntil' => $until === '' ? null : $until, 'sourceKind' => $kind, 'sourceName' => $s('sourceName'),
            'sourceVersion' => $s('sourceVersion'), 'sourceReference' => $s('sourceReference')] + $percents;
    }

    /** @param array<string,mixed> $v */
    private function exists(int $spaceId, int $companyId, array $v): bool {
        $i = IQueryBuilder::PARAM_INT;
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lfn_approx_tax_sources')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, $i)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, $i)))
            ->andWhere($q->expr()->eq('national_service_code', $q->createNamedParameter($v['nationalServiceCode'])))
            ->andWhere($q->expr()->eq('simples_option', $q->createNamedParameter((int)$v['simplesOption'], $i)))
            ->andWhere($q->expr()->eq('competence_from', $q->createNamedParameter($v['competenceFrom'])))
            ->andWhere($q->expr()->eq('source_version', $q->createNamedParameter($v['sourceVersion'])))
            ->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    private static function positive(string $raw, string $error): int {
        if (!preg_match('/^[1-9][0-9]{0,5}$/D', $raw)) {
            throw new DomainException($error);
        }
        return (int)$raw;
    }

    private static function date(string $value): bool {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $parsed !== false && $parsed->format('Y-m-d') === $value;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function present(array $row): array {
        return ['id' => (int)$row['id'], 'nationalServiceCode' => (string)$row['national_service_code'],
            'simplesOption' => (string)$row['simples_option'], 'competenceFrom' => (string)$row['competence_from'],
            'competenceUntil' => $row['competence_until'] === null ? null : (string)$row['competence_until'],
            'sourceKind' => (string)$row['source_kind'], 'sourceName' => (string)$row['source_name'],
            'sourceVersion' => (string)$row['source_version'], 'sourceReference' => (string)$row['source_reference'],
            'federalPercent' => (string)$row['federal_percent'], 'statePercent' => (string)$row['state_percent'],
            'municipalPercent' => (string)$row['municipal_percent'], 'createdBy' => (string)$row['created_by'],
            'createdAt' => (int)$row['created_at']];
    }

    private function authorize(int $spaceId, int $companyId, string $issuerCnpj): void {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId,
            (string)preg_replace('/\D+/', '', $issuerCnpj));
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if (!$uid) {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }
}
