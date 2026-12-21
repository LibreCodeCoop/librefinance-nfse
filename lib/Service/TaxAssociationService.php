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
 * Operator-confirmed fiscal meaning (identity + role) of an existing core tax rule, per space and
 * company, ported from akaunting-nfse TaxFiscalAssociation. The core tax is referenced by its stable
 * rule code (a code keeps its identity across dated rate revisions, like Akaunting's tax_id).
 * Associations are append-only: a revision is a new row superseding the current one and dated by
 * its effective start. An association is not evidence of incidence, rate, base or legal retention,
 * and never changes taxes, documents or amounts.
 */
final class TaxAssociationService {
    /** akaunting-nfse FiscalTaxIdentity values. */
    public const IDENTITIES = ['issqn', 'pis', 'cofins', 'csll', 'irrf', 'cp', 'ibs', 'cbs'];
    /** akaunting-nfse FiscalTaxRole values. */
    public const ROLES = ['provider_due', 'withheld_by_payer', 'estimated_disclosure'];
    /** Federal identities aggregated as ordinary invoice-line taxes (akaunting FederalTaxFactAggregator). */
    public const FEDERAL = ['pis', 'cofins', 'csll', 'irrf', 'cp'];
    /** DPS (tribFed) field fed by each withheld federal identity. */
    public const DPS_WITHHELD_FIELDS = ['irrf' => 'vRetIRRF', 'csll' => 'vRetCSLL', 'cp' => 'vRetCP'];
    /** Core tax rule code format (core TaxService). */
    private const TAX_CODE = '/^[A-Z0-9_.-]{2,40}$/D';

    public function __construct(private FinanceApi $finance, private IDBConnection $db,
        private IUserSession $session) {}

    /** @return array<string,mixed> */
    public function catalog(int $spaceId, int $companyId, string $issuerCnpj): array {
        $this->authorize($spaceId, $companyId, $issuerCnpj);
        return ['identities' => self::IDENTITIES, 'roles' => self::ROLES, 'federal' => self::FEDERAL,
            'dpsWithheldFields' => self::DPS_WITHHELD_FIELDS,
            'justificationMin' => CategoryIssuancePolicyService::JUSTIFICATION_MIN,
            'justificationMax' => CategoryIssuancePolicyService::JUSTIFICATION_MAX];
    }

    /**
     * Current association per tax code with its revisions (newest first), and the core tax rules
     * when the core exposes them (FinanceApi::taxRules, not yet available: taxes is then null).
     * @return array<string,mixed>
     */
    public function list(int $spaceId, int $companyId, string $issuerCnpj): array {
        $this->authorize($spaceId, $companyId, $issuerCnpj);
        $byCode = [];
        foreach ($this->rows($spaceId, $companyId, null) as $row) {
            $byCode[(string)$row['tax_code']][] = self::present($row);
        }
        $associations = [];
        foreach ($byCode as $code => $revisions) {
            $associations[] = ['taxCode' => (string)$code, 'current' => $revisions[0], 'history' => $revisions];
        }
        $taxes = $this->taxRules($spaceId);
        return ['associations' => $associations, 'taxCatalogAvailable' => $taxes !== null, 'taxes' => $taxes];
    }

    /** First association of a tax code; a later change is a revision. @return array<string,mixed> */
    public function create(int $spaceId, int $companyId, string $issuerCnpj, string $taxCode, string $identity,
        string $role, string $effectiveFrom, string $justification): array {
        $this->authorize($spaceId, $companyId, $issuerCnpj);
        $uid = $this->uid();
        $taxCode = strtoupper(trim($taxCode));
        if (!preg_match(self::TAX_CODE, $taxCode)) {
            throw new DomainException('tax_code_invalid');
        }
        [$identity, $role, $effectiveFrom, $justification] = self::validate($identity, $role, $effectiveFrom,
            $justification);
        $rules = $this->taxRules($spaceId);
        if ($rules !== null && !in_array($taxCode, array_column($rules, 'code'), true)) {
            throw new DomainException('tax_not_found');
        }
        $id = $this->insert($spaceId, $companyId, $taxCode, 1, $identity, $role, $effectiveFrom, $justification,
            null, $uid, 'tax_association_exists');
        return ['id' => $id, 'taxCode' => $taxCode, 'revision' => 1, 'supersedesId' => null];
    }

    /**
     * Supersede the CURRENT association of a tax code. The new start may not precede today
     * (Brazil date: no retroactive change of an elapsed period) and must follow the superseded
     * one's start; it may equal it only while that start is still in the future (the superseded
     * revision never governed a day). The earlier revision keeps governing the dates before it.
     * @return array<string,mixed>
     */
    public function revise(int $spaceId, int $companyId, string $issuerCnpj, int $associationId, string $identity,
        string $role, string $effectiveFrom, string $justification): array {
        $this->authorize($spaceId, $companyId, $issuerCnpj);
        $uid = $this->uid();
        [$identity, $role, $effectiveFrom, $justification] = self::validate($identity, $role, $effectiveFrom,
            $justification);
        $previous = $associationId < 1 ? null : $this->row($spaceId, $companyId, $associationId);
        if ($previous === null) {
            throw new DomainException('tax_association_not_found');
        }
        $head = $this->rows($spaceId, $companyId, (string)$previous['tax_code'])[0];
        if ((int)$head['id'] !== (int)$previous['id']) {
            throw new DomainException('revision_conflict');
        }
        $previousFrom = (string)$previous['effective_from'];
        $today = self::today();
        if ($effectiveFrom < $today || $effectiveFrom < $previousFrom
            || ($effectiveFrom === $previousFrom && $previousFrom <= $today)) {
            throw new DomainException('effective_from_invalid');
        }
        $revision = (int)$previous['revision'] + 1;
        $id = $this->insert($spaceId, $companyId, (string)$previous['tax_code'], $revision, $identity, $role,
            $effectiveFrom, $justification, (int)$previous['id'], $uid, 'revision_conflict');
        return ['id' => $id, 'taxCode' => (string)$previous['tax_code'], 'revision' => $revision,
            'supersedesId' => (int)$previous['id']];
    }

    /**
     * The association governing a tax code on a date: the revision with the latest effective start
     * on or before it (ties: the latest revision). Null when none.
     * @return array<string,mixed>|null
     */
    private function associationFor(int $spaceId, int $companyId, string $taxCode, string $date): ?array {
        foreach ($this->rows($spaceId, $companyId, strtoupper(trim($taxCode))) as $row) {
            // rows are newest revision first and effective starts never decrease along revisions
            if ((string)$row['effective_from'] <= $date) {
                return self::present($row);
            }
        }
        return null;
    }

    /**
     * Fiscal amounts of a document's taxes for a later emission slice (akaunting-nfse
     * InvoiceTaxFactsResolver + FederalTaxFactAggregator). Each line is
     * {taxCode:string, taxMinor:int, withheldMinor:int} (a FinanceApi::documents() line once its
     * taxRuleId is resolved to the rule code). withheld_by_payer takes the line's withheldMinor,
     * provider_due its taxMinor; a line whose amounts contradict the role is refused. IBS/CBS and
     * ISSQN due are not federal line taxes and are only reported, never promoted. A line whose code
     * has no association on the date fails the whole aggregation with tax_unclassified, and a sum
     * beyond PHP_INT_MAX with amount_out_of_range (akaunting-nfse FederalTaxFactAggregator).
     * Optional per line: baseMinor (the line's tax base) and rateBps (its rule's rate); for provider_due
     * PIS/COFINS they give pisCofinsDue (amount, summed base or null when a line lacks it, and the single
     * observed rate or null when none or several: akaunting-nfse commonObservedBase/selectedRates).
     *
     * @param list<array{taxCode:string,taxMinor:int,withheldMinor:int,baseMinor?:int,rateBps?:int}> $lines
     * @return array<string,mixed>
     */
    public function fiscalAmounts(int $spaceId, int $companyId, string $date, array $lines): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE);
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new DomainException('competence_invalid');
        }
        $due = array_fill_keys(self::FEDERAL, 0);
        $withheld = $due;
        $issWithheld = 0;
        $issDue = 0;
        $associations = [];
        $ownBase = ['pis' => 0, 'cofins' => 0];
        $ownBaseKnown = ['pis' => true, 'cofins' => true];
        $ownRates = ['pis' => [], 'cofins' => []];
        foreach ($lines as $line) {
            $code = is_array($line) && is_string($line['taxCode'] ?? null) ? strtoupper(trim($line['taxCode'])) : '';
            $tax = $line['taxMinor'] ?? null;
            $held = $line['withheldMinor'] ?? null;
            if ($code === '' || !is_int($tax) || !is_int($held) || $tax < 0 || $held < 0) {
                throw new DomainException('tax_line_invalid');
            }
            $association = $associations[$code] ??= $this->associationFor($spaceId, $companyId, $code, $date) ?? false;
            if ($association === false) {
                throw new DomainException('tax_unclassified');
            }
            $identity = $association['identity'];
            $role = $association['role'];
            if ($role === 'estimated_disclosure') {
                throw new DomainException('tax_role_not_line_tax');
            }
            if ($role === 'withheld_by_payer' ? $tax !== 0 : $held !== 0) {
                throw new DomainException('tax_role_mismatch');
            }
            $isWithheld = $role === 'withheld_by_payer';
            if ($identity === 'issqn' && $isWithheld) {
                $issWithheld = self::add($issWithheld, $held);
            } elseif ($identity === 'issqn') {
                $issDue = self::add($issDue, $tax);
            } elseif (isset($due[$identity]) && $isWithheld) {
                $withheld[$identity] = self::add($withheld[$identity], $held);
            } elseif (isset($due[$identity])) {
                $due[$identity] = self::add($due[$identity], $tax);
                if (isset($ownBase[$identity])) {
                    $base = $line['baseMinor'] ?? null;
                    $rate = $line['rateBps'] ?? null;
                    if (is_int($base) && $base >= 0) {
                        $ownBase[$identity] = self::add($ownBase[$identity], $base);
                    } else {
                        $ownBaseKnown[$identity] = false;
                    }
                    if (is_int($rate) && $rate >= 0) {
                        $ownRates[$identity][$rate] = true;
                    } else {
                        $ownRates[$identity]['unknown'] = true;
                    }
                }
            }
            // IBS and CBS are never promoted from invoice-line taxes (independent legal assessment).
        }
        $dps = [];
        foreach (self::DPS_WITHHELD_FIELDS as $identity => $field) {
            $dps[$field] = $withheld[$identity];
        }
        $own = [];
        foreach ($ownBase as $identity => $base) {
            $rates = array_keys($ownRates[$identity]);
            $own[$identity] = ['minor' => $due[$identity],
                'baseMinor' => $due[$identity] > 0 && $ownBaseKnown[$identity] ? $base : null,
                'rateBps' => $due[$identity] > 0 && count($rates) === 1 && is_int($rates[0]) ? $rates[0] : null];
        }
        return ['date' => $date, 'dueMinor' => $due, 'withheldMinor' => $withheld, 'pisCofinsDue' => $own,
            'iss' => ['withheld' => $issWithheld > 0, 'withheldMinor' => $issWithheld, 'dueMinor' => $issDue],
            'pisCofinsWithheldMinor' => ['pis' => $withheld['pis'], 'cofins' => $withheld['cofins']],
            'dps' => $dps];
    }

    /** Sum of two non-negative minor-unit amounts; amount_out_of_range instead of a float overflow. */
    private static function add(int $sum, int $amount): int {
        if ($sum < 0 || $amount < 0 || $amount > PHP_INT_MAX - $sum) {
            throw new DomainException('amount_out_of_range');
        }
        return $sum + $amount;
    }

    /** Today's date in Brazil (the fiscal calendar), whatever the server time zone. */
    private static function today(): string {
        return (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
    }

    /**
     * fiscalAmounts() of a core sales invoice. Needs FinanceApi::taxRules() to resolve each line's
     * taxRuleId to its code; until the core offers it this fails closed with tax_rules_unavailable.
     * A line without a tax rule carries no tax and is skipped; a multi-component line (null taxRuleId)
     * is classified per component when the core exposes taxComponents (componentTaxLines()); one with
     * tax or withheld amounts but neither a single rule nor resolvable components (an older core, or
     * recorded historical withholdings) fails with tax_line_unresolvable.
     * @return array<string,mixed>
     */
    public function documentFiscalAmounts(int $spaceId, int $companyId, int $documentId, string $date): array {
        $rules = $this->taxRules($spaceId);
        if ($rules === null) {
            throw new DomainException('tax_rules_unavailable');
        }
        $codes = array_column($rules, 'code', 'id');
        $rates = array_column($rules, 'rateBps', 'id');
        $document = $this->finance->documents($spaceId, DraftService::MODULE, [$documentId], 'invoice')['documents'][0]
            ?? throw new DomainException('document_not_found');
        return $this->fiscalAmounts($spaceId, $companyId, $date, self::documentTaxLines($document['lines'], $codes, $rates))
            + ['inclusiveByRuleId' => self::inclusiveMap($rules)];
    }

    /**
     * Whether each core tax rule is included in the unit price (id => inclusive), from the same
     * FinanceApi::taxRules() pages; fails closed with tax_rules_unavailable like documentFiscalAmounts().
     * The core computes base = gross - tax for an inclusive rule (TaxCalculator), so the service value
     * of such a line is its base plus its tax.
     * @return array<int,bool>
     */
    public function ruleInclusiveMap(int $spaceId): array {
        $rules = $this->taxRules($spaceId);
        if ($rules === null) {
            throw new DomainException('tax_rules_unavailable');
        }
        return self::inclusiveMap($rules);
    }

    /** @param list<array<string,mixed>> $rules @return array<int,bool> */
    private static function inclusiveMap(array $rules): array {
        $map = [];
        foreach ($rules as $rule) {
            $map[(int)$rule['id']] = ($rule['inclusive'] ?? false) === true;
        }
        return $map;
    }

    /**
     * Core document lines to fiscalAmounts() lines, each taxRuleId resolved through $codes (id => code).
     * @param list<array<string,mixed>> $documentLines
     * @param array<int,string> $codes @param array<int,int> $rates id => rateBps
     * @return list<array{taxCode:string,taxMinor:int,withheldMinor:int,baseMinor:int,rateBps?:int}>
     */
    private static function documentTaxLines(array $documentLines, array $codes, array $rates = []): array {
        $lines = [];
        foreach ($documentLines as $line) {
            if ($line['taxRuleId'] === null) {
                $components = array_key_exists('taxComponents', $line) && is_array($line['taxComponents'])
                    ? $line['taxComponents'] : [];
                if ($components !== []) {
                    array_push($lines, ...self::componentTaxLines($line, $components, $codes));
                    continue;
                }
                if ((int)$line['taxMinor'] !== 0 || (int)$line['withheldMinor'] !== 0) {
                    throw new DomainException('tax_line_unresolvable');
                }
                continue;
            }
            $code = $codes[$line['taxRuleId']] ?? throw new DomainException('tax_not_found');
            $lines[] = ['taxCode' => (string)$code, 'taxMinor' => (int)$line['taxMinor'],
                'withheldMinor' => (int)$line['withheldMinor'], 'baseMinor' => (int)$line['baseMinor']]
                + (isset($rates[$line['taxRuleId']]) ? ['rateBps' => (int)$rates[$line['taxRuleId']]] : []);
        }
        return $lines;
    }

    /**
     * fiscalAmounts() lines of ONE multi-component core line (FinanceApi::documents() taxComponents, core
     * multi-component contract v1): one line per component, its core rule id resolved through $codes and
     * its own tax/withheld amount, taxable base and snapshot rate. Fails closed with tax_line_unresolvable
     * when a component names no core rule (recorded historical withholdings are source evidence, never a
     * core rule) or is malformed, or when the components do not add up to the line's stored amounts.
     * @param array<string,mixed> $line @param list<mixed> $components @param array<int,string> $codes
     * @return list<array{taxCode:string,taxMinor:int,withheldMinor:int,baseMinor:int,rateBps:int}>
     */
    private static function componentTaxLines(array $line, array $components, array $codes): array {
        $lines = [];
        $tax = 0;
        $held = 0;
        foreach ($components as $component) {
            if (!is_array($component) || !is_int($component['taxRuleId'] ?? null)
                || (array_key_exists('recorded', $component) && $component['recorded'] !== false)
                || !is_int($component['taxMinor'] ?? null) || !is_int($component['withheldMinor'] ?? null)
                || !is_int($component['baseMinor'] ?? null) || !is_int($component['rateBps'] ?? null)
                || $component['taxMinor'] < 0 || $component['withheldMinor'] < 0) {
                throw new DomainException('tax_line_unresolvable');
            }
            $code = $codes[$component['taxRuleId']] ?? throw new DomainException('tax_not_found');
            $tax = self::add($tax, $component['taxMinor']);
            $held = self::add($held, $component['withheldMinor']);
            $lines[] = ['taxCode' => (string)$code, 'taxMinor' => $component['taxMinor'],
                'withheldMinor' => $component['withheldMinor'], 'baseMinor' => $component['baseMinor'],
                'rateBps' => $component['rateBps']];
        }
        if ($tax !== (int)$line['taxMinor'] || $held !== (int)$line['withheldMinor']) {
            throw new DomainException('tax_line_unresolvable');
        }
        return $lines;
    }

    /**
     * Inclusive tax of a core line counted back into the service value: the line tax of a single
     * inclusive rule, or the inclusive non-withholding components of a multi-component line.
     * @param array<string,mixed> $line @param array<int,bool> $inclusive rule id => inclusive
     */
    public static function lineInclusiveTaxMinor(array $line, array $inclusive): int {
        if ($line['taxRuleId'] !== null) {
            return ($inclusive[(int)$line['taxRuleId']] ?? false) === true ? (int)$line['taxMinor'] : 0;
        }
        $sum = 0;
        $components = array_key_exists('taxComponents', $line) && is_array($line['taxComponents'])
            ? $line['taxComponents'] : [];
        foreach ($components as $component) {
            if (is_array($component) && ($component['inclusive'] ?? false) === true
                && ($component['kind'] ?? null) !== 'withholding' && is_int($component['taxMinor'] ?? null)) {
                $sum = self::add($sum, $component['taxMinor']);
            }
        }
        return $sum;
    }

    /**
     * Core tax rules (all pages) when FinanceApi exposes them, else null. Expected core contract:
     * taxRules(int $spaceId, string $moduleId, int $afterId = 0): array{rules:list<array{id:int,
     * code:string,label:string,kind:string,rateBps:int,inclusive:bool,validFrom:string,
     * validThrough:?string}>,nextAfterId:?int}.
     * @return list<array<string,mixed>>|null
     */
    private function taxRules(int $spaceId): ?array {
        if (!method_exists($this->finance, 'taxRules')) {
            return null;
        }
        $all = [];
        $after = 0;
        do {
            $page = $this->finance->taxRules($spaceId, DraftService::MODULE, $after);
            array_push($all, ...$page['rules']);
            $after = $page['nextAfterId'];
        } while ($after !== null);
        return $all;
    }

    /** @return array{0:string,1:string,2:string,3:string} */
    private static function validate(string $identity, string $role, string $effectiveFrom,
        string $justification): array {
        if (!in_array($identity, self::IDENTITIES, true)) {
            throw new DomainException('fiscal_identity_invalid');
        }
        if (!in_array($role, self::ROLES, true)) {
            throw new DomainException('fiscal_role_invalid');
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $effectiveFrom);
        if ($parsed === false || $parsed->format('Y-m-d') !== $effectiveFrom) {
            throw new DomainException('effective_from_invalid');
        }
        $justification = trim($justification);
        $length = mb_strlen($justification);
        if ($length < CategoryIssuancePolicyService::JUSTIFICATION_MIN
            || $length > CategoryIssuancePolicyService::JUSTIFICATION_MAX) {
            throw new DomainException('justification_invalid');
        }
        return [$identity, $role, $effectiveFrom, $justification];
    }

    private function insert(int $spaceId, int $companyId, string $taxCode, int $revision, string $identity,
        string $role, string $effectiveFrom, string $justification, ?int $supersedesId, string $uid,
        string $conflict): int {
        $q = $this->db->getQueryBuilder();
        $i = IQueryBuilder::PARAM_INT;
        try {
            $q->insert('lfn_tax_associations')->values([
                'space_id' => $q->createNamedParameter($spaceId, $i),
                'company_id' => $q->createNamedParameter($companyId, $i),
                'tax_code' => $q->createNamedParameter($taxCode),
                'revision' => $q->createNamedParameter($revision, $i),
                'fiscal_identity' => $q->createNamedParameter($identity),
                'fiscal_role' => $q->createNamedParameter($role),
                'effective_from' => $q->createNamedParameter($effectiveFrom),
                'justification' => $q->createNamedParameter($justification),
                'supersedes_id' => $q->createNamedParameter($supersedesId,
                    $supersedesId === null ? IQueryBuilder::PARAM_NULL : $i),
                'created_by' => $q->createNamedParameter($uid),
                'created_at' => $q->createNamedParameter(time(), $i),
            ])->executeStatement();
        } catch (\OCP\DB\Exception $e) {
            // (space, company, code, revision) is unique: a concurrent create or revision lost the race.
            if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException($conflict, previous: $e);
            }
            throw $e;
        }
        return $q->getLastInsertId();
    }

    private function authorize(int $spaceId, int $companyId, string $issuerCnpj): void {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId,
            (string)preg_replace('/\D+/', '', $issuerCnpj));
    }

    /** Newest revision first. @return list<array<string,mixed>> */
    private function rows(int $spaceId, int $companyId, ?string $taxCode): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'tax_code', 'revision', 'fiscal_identity', 'fiscal_role', 'effective_from', 'justification',
            'supersedes_id', 'created_by', 'created_at')
            ->from('lfn_tax_associations')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
        if ($taxCode !== null) {
            $q->andWhere($q->expr()->eq('tax_code', $q->createNamedParameter($taxCode)));
        }
        $q->orderBy('tax_code', 'ASC')->addOrderBy('revision', 'DESC');
        return $q->executeQuery()->fetchAllAssociative();
    }

    /** @return array<string,mixed>|null */
    private function row(int $spaceId, int $companyId, int $id): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'tax_code', 'revision', 'effective_from')->from('lfn_tax_associations')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function present(array $row): array {
        return ['id' => (int)$row['id'], 'taxCode' => (string)$row['tax_code'], 'revision' => (int)$row['revision'],
            'identity' => (string)$row['fiscal_identity'], 'role' => (string)$row['fiscal_role'],
            'effectiveFrom' => (string)$row['effective_from'], 'justification' => (string)$row['justification'],
            'supersedesId' => $row['supersedes_id'] === null ? null : (int)$row['supersedes_id'],
            'createdBy' => (string)$row['created_by'], 'createdAt' => (int)$row['created_at']];
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if (!$uid) {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }
}
