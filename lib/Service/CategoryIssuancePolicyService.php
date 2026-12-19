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
 * Space + company scoped, append-only NFS-e issuance policy per invoice (income) category,
 * ported from akaunting-nfse CategoryIssuancePolicy. Only an explicit latest "issue" rule on
 * a category that still classifies invoices (active income leaf) allows a NEW NFS-e; a missing
 * rule means "not authorized". "do_not_issue" is not a legal exemption or tax determination.
 * Categories are read only through FinanceApi; finances and documents are never changed.
 */
final class CategoryIssuancePolicyService {
    public const MODES = ['issue', 'do_not_issue'];
    /** decisionForCategory() answers: an explicit mode, or none (no rule / category not eligible). */
    public const DECISION_NONE = 'none';
    public const JUSTIFICATION_MIN = 12;
    public const JUSTIFICATION_MAX = 4000;

    public function __construct(private FinanceApi $finance, private IDBConnection $db,
        private IUserSession $session) {}

    /**
     * Income categories of the space with the company's current policy and its history.
     * @return array<string,mixed>
     */
    public function list(int $spaceId, int $companyId, string $issuerCnpj): array {
        $this->authorize($spaceId, $companyId, $issuerCnpj);
        $categories = array_values(array_filter($this->categories($spaceId),
            static fn(array $c): bool => $c['kind'] === 'income'));
        $parents = [];
        foreach ($categories as $c) {
            if ($c['parentId'] !== null) {
                $parents[$c['parentId']] = true;
            }
        }
        $history = [];
        foreach ($this->rows($spaceId, $companyId, null) as $row) {
            $history[(int)$row['category_id']][] = self::present($row);
        }
        $result = [];
        foreach ($categories as $c) {
            $leaf = !isset($parents[$c['id']]);
            $rows = $history[$c['id']] ?? [];
            $result[] = ['id' => $c['id'], 'code' => $c['code'], 'name' => $c['name'], 'parentId' => $c['parentId'],
                'active' => $c['active'], 'leaf' => $leaf, 'canIssue' => $c['active'] && $leaf,
                'policy' => $rows[0] ?? null, 'history' => $rows];
        }
        return ['categories' => $result, 'modes' => self::MODES];
    }

    /** @return array<string,mixed> */
    public function record(int $spaceId, int $companyId, string $issuerCnpj, int $categoryId, string $mode,
        string $justification): array {
        $this->authorize($spaceId, $companyId, $issuerCnpj);
        $uid = $this->uid();
        if (!in_array($mode, self::MODES, true)) {
            throw new DomainException('mode_invalid');
        }
        $justification = trim($justification);
        $length = mb_strlen($justification);
        if ($length < self::JUSTIFICATION_MIN || $length > self::JUSTIFICATION_MAX) {
            throw new DomainException('justification_invalid');
        }
        if ($categoryId < 1) {
            throw new DomainException('category_not_found');
        }
        $this->db->beginTransaction();
        try {
            if ($mode === 'issue') {
                // Only an active income leaf classifies new invoices (core contract); locks the category row.
                $this->finance->requireDocumentCategory($spaceId, DraftService::MODULE, $categoryId, 'invoice');
            } else {
                $category = $this->category($spaceId, $categoryId);
                if ($category === null) {
                    throw new DomainException('category_not_found');
                }
                if ($category['kind'] !== 'income') {
                    throw new DomainException('category_kind_mismatch');
                }
            }
            $latest = $this->rows($spaceId, $companyId, $categoryId)[0] ?? null;
            $revision = $latest === null ? 1 : (int)$latest['revision'] + 1;
            $q = $this->db->getQueryBuilder();
            $i = IQueryBuilder::PARAM_INT;
            $q->insert('lfn_category_policies')->values([
                'space_id' => $q->createNamedParameter($spaceId, $i),
                'company_id' => $q->createNamedParameter($companyId, $i),
                'category_id' => $q->createNamedParameter($categoryId, $i),
                'revision' => $q->createNamedParameter($revision, $i),
                'mode' => $q->createNamedParameter($mode),
                'previous_mode' => $q->createNamedParameter($latest === null ? null : (string)$latest['mode'],
                    $latest === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
                'justification' => $q->createNamedParameter($justification),
                'created_by' => $q->createNamedParameter($uid),
                'created_at' => $q->createNamedParameter(time(), $i),
            ])->executeStatement();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof \OCP\DB\Exception
                && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('revision_conflict', previous: $e);
            }
            throw $e;
        }
        return ['categoryId' => $categoryId, 'revision' => $revision, 'mode' => $mode,
            'previousMode' => $latest === null ? null : (string)$latest['mode']];
    }

    /**
     * What a later emission slice (from an invoice, bulk) must consult: 'issue' only for an explicit
     * latest "issue" rule on a category that still classifies invoices; 'do_not_issue' for an explicit
     * refusal; 'none' when there is no rule or the category is no longer eligible. Only 'issue'
     * permits a new NFS-e. The caller resolves the company first (requireCompanyCnpj).
     */
    public function decisionForCategory(int $spaceId, int $companyId, int $categoryId): string {
        $this->finance->requireModule($spaceId, DraftService::MODULE);
        if ($companyId < 1 || $categoryId < 1) {
            return self::DECISION_NONE;
        }
        $latest = $this->rows($spaceId, $companyId, $categoryId)[0] ?? null;
        if ($latest === null) {
            return self::DECISION_NONE;
        }
        if ($latest['mode'] !== 'issue') {
            return 'do_not_issue';
        }
        try {
            $this->finance->requireDocumentCategory($spaceId, DraftService::MODULE, $categoryId, 'invoice');
        } catch (DomainException $e) {
            if (in_array($e->getMessage(), ['category_not_found', 'category_kind_mismatch', 'category_not_leaf'], true)) {
                return self::DECISION_NONE;
            }
            throw $e;
        }
        return 'issue';
    }

    private function authorize(int $spaceId, int $companyId, string $issuerCnpj): void {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId,
            (string)preg_replace('/\D+/', '', $issuerCnpj));
    }

    /** @return list<array{id:int,code:string,name:string,kind:string,parentId:?int,active:bool}> */
    private function categories(int $spaceId): array {
        $all = [];
        $after = 0;
        do {
            $page = $this->finance->categoryTree($spaceId, DraftService::MODULE, $after);
            array_push($all, ...$page['categories']);
            $after = $page['nextAfterId'];
        } while ($after !== null);
        return $all;
    }

    /** @return array{id:int,code:string,name:string,kind:string,parentId:?int,active:bool}|null */
    private function category(int $spaceId, int $categoryId): ?array {
        foreach ($this->categories($spaceId) as $c) {
            if ($c['id'] === $categoryId) {
                return $c;
            }
        }
        return null;
    }

    /** Newest first. @return list<array<string,mixed>> */
    private function rows(int $spaceId, int $companyId, ?int $categoryId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('category_id', 'revision', 'mode', 'previous_mode', 'justification', 'created_by', 'created_at')
            ->from('lfn_category_policies')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
        if ($categoryId !== null) {
            $q->andWhere($q->expr()->eq('category_id', $q->createNamedParameter($categoryId, IQueryBuilder::PARAM_INT)));
        }
        $q->orderBy('category_id', 'ASC')->addOrderBy('revision', 'DESC');
        return $q->executeQuery()->fetchAllAssociative();
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function present(array $row): array {
        return ['revision' => (int)$row['revision'], 'mode' => (string)$row['mode'],
            'previousMode' => $row['previous_mode'] === null ? null : (string)$row['previous_mode'],
            'justification' => (string)$row['justification'], 'createdBy' => (string)$row['created_by'],
            'createdAt' => (int)$row['created_at']];
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if (!$uid) {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }
}
