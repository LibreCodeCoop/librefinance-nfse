<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;

/**
 * Durable submission identity and evidence. Reads are scoped by space and
 * company. Every state change is a compare-and-set fenced by the observed
 * attempt AND status, so concurrent requests, stale workers and stale
 * consultations cannot overwrite a newer or terminal state. No lock, lease or
 * time-based ownership is used to decide whether a request may be on the wire:
 * only the durable status/attempt fence is (see FiscalSubmissionService).
 */
final class FiscalSubmissionRepository {
    /** Series used when an issuer profile does not configure one. */
    public const DEFAULT_SERIE = '00001';
    public const TABLE = 'lfn_submissions';
    /**
     * Administrator-owned system value: the first DPS number LibreFinance may use, per
     * environment and issuer CNPJ, e.g. ['production' => ['29842527000145' => 80]]. A plain
     * number applies to series 00001 only; other series take a map by series, e.g.
     * ['production' => ['29842527000145' => ['00002' => 15]]]. Needed when the issuer
     * already sent DPS with that series outside this installation (a previous system,
     * another installation): SEFIN refuses a reused series+number with E0014.
     */
    public const NEXT_NUMBER_CONFIG_KEY = 'librefinance_nfse_dps_next_number';
    /** Largest DPS number the `dps_number` column (4-byte integer) can store. */
    public const MAX_NUMBER = 2147483647;

    /** @var array<string,array<string,array<string,int>>> environment => CNPJ => series => number */
    private array $nextNumbers = [];

    /**
     * App config key prefix of the floor learned by synchronizing with SEFIN:
     * `dps_next_number.<env>.<cnpj>.<serie>`. The older key without the series
     * (`dps_next_number.<env>.<cnpj>`) is still honoured for series 00001.
     */
    public const SYNCED_KEY_PREFIX = 'dps_next_number.';

    /** @param mixed $nextNumbers system value; anything malformed is ignored */
    public function __construct(private IDBConnection $db, mixed $nextNumbers = [],
        private ?IAppConfig $appConfig = null) {
        if (!is_array($nextNumbers)) {
            return;
        }
        foreach ($nextNumbers as $environment => $byIssuer) {
            if (!in_array($environment, ['restricted', 'production'], true) || !is_array($byIssuer)) {
                continue;
            }
            foreach ($byIssuer as $cnpj => $number) {
                if (preg_match('/^\d{14}$/D', (string)$cnpj) !== 1) {
                    continue;
                }
                // A plain number keeps the original shape: series 00001 only.
                $bySerie = is_array($number) ? $number : [self::DEFAULT_SERIE => $number];
                foreach ($bySerie as $serie => $n) {
                    // PHP turns keys such as '12345' into integers; only the exact five-digit form counts.
                    if (is_int($n) && $n >= 1 && $n <= self::MAX_NUMBER && self::validSerie((string)$serie)) {
                        $this->nextNumbers[$environment][(string)$cnpj][(string)$serie] = $n;
                    }
                }
            }
        }
    }

    /** First number this installation may use for the issuer in the environment and series. */
    public function nextNumberFloor(string $environment, string $issuerCnpj, string $serie = self::DEFAULT_SERIE): int {
        return max($this->nextNumbers[$environment][$issuerCnpj][$serie] ?? 1,
            $this->syncedFloor($environment, $issuerCnpj, $serie));
    }

    /** Floor learned from SEFIN (see raiseSyncedFloor) for the series; 1 when none. */
    public function syncedFloor(string $environment, string $issuerCnpj, string $serie = self::DEFAULT_SERIE): int {
        if ($this->appConfig === null || !self::validScope($environment, $issuerCnpj) || !self::validSerie($serie)) {
            return 1;
        }
        $v = $this->appConfig->getValueInt('librefinance_nfse', self::syncedKey($environment, $issuerCnpj, $serie), 0);
        if ($serie === self::DEFAULT_SERIE) {
            // Floors learned before numbering was per series belong to series 00001.
            $v = max($v, $this->appConfig->getValueInt('librefinance_nfse', self::legacySyncedKey($environment, $issuerCnpj), 0));
        }
        return $v >= 1 && $v <= self::MAX_NUMBER ? $v : 1;
    }

    /**
     * Records that SEFIN already holds DPS numbers below $number for the issuer in the
     * series. Only ever raises the floor: a lower or equal value changes nothing.
     */
    public function raiseSyncedFloor(string $environment, string $issuerCnpj, int $number,
        string $serie = self::DEFAULT_SERIE): void {
        if ($this->appConfig === null || !self::validScope($environment, $issuerCnpj) || !self::validSerie($serie)
            || $number < 1 || $number > self::MAX_NUMBER || $number <= $this->syncedFloor($environment, $issuerCnpj, $serie)) {
            return;
        }
        $this->appConfig->setValueInt('librefinance_nfse', self::syncedKey($environment, $issuerCnpj, $serie), $number);
    }

    /**
     * Operator-declared last DPS number already issued outside this installation in the
     * series: the learned floor becomes $lastIssued + 1 (it may go down to correct a typo;
     * numbers this installation reserved are never reused, see nextNumber). 0 clears it.
     */
    public function setLastIssued(string $environment, string $issuerCnpj, int $lastIssued,
        string $serie = self::DEFAULT_SERIE): void {
        if ($this->appConfig === null || !self::validScope($environment, $issuerCnpj)) {
            throw new \DomainException('numbering_unavailable');
        }
        if (!self::validSerie($serie)) {
            throw new \DomainException('dps_series_invalid');
        }
        if ($lastIssued < 0 || $lastIssued >= self::MAX_NUMBER) {
            throw new \DomainException('last_issued_number_invalid');
        }
        if ($serie === self::DEFAULT_SERIE) {
            // The declared value replaces the legacy floor too (otherwise it could not go down).
            $this->appConfig->deleteKey('librefinance_nfse', self::legacySyncedKey($environment, $issuerCnpj));
        }
        $key = self::syncedKey($environment, $issuerCnpj, $serie);
        if ($lastIssued === 0) {
            $this->appConfig->deleteKey('librefinance_nfse', $key);
            return;
        }
        $this->appConfig->setValueInt('librefinance_nfse', $key, $lastIssued + 1);
    }

    private static function syncedKey(string $environment, string $issuerCnpj, string $serie): string {
        return self::SYNCED_KEY_PREFIX . $environment . '.' . $issuerCnpj . '.' . $serie;
    }

    /** Key used before numbering was per series; read (and cleared) for series 00001 only. */
    private static function legacySyncedKey(string $environment, string $issuerCnpj): string {
        return self::SYNCED_KEY_PREFIX . $environment . '.' . $issuerCnpj;
    }

    /**
     * The number the next reservation for the issuer would take in the environment and series
     * (no write). Each environment is a separate SEFIN database, so numbering is per
     * environment + CNPJ + series.
     */
    public function nextNumber(string $environment, string $issuerCnpj, string $serie = self::DEFAULT_SERIE): int {
        if (!self::validSerie($serie)) {
            throw new \DomainException('dps_series_invalid');
        }
        $m = $this->db->getQueryBuilder();
        $m->select($m->func()->max('dps_number'))->from(self::TABLE)
            ->where($m->expr()->eq('issuer_cnpj', $m->createNamedParameter($issuerCnpj)))
            ->andWhere($m->expr()->eq('environment', $m->createNamedParameter($environment)))
            ->andWhere($m->expr()->eq('dps_serie', $m->createNamedParameter($serie)));
        return max((int)$m->executeQuery()->fetchOne() + 1, $this->nextNumberFloor($environment, $issuerCnpj, $serie));
    }

    /** Official DPS series: five digits, 00001..49999. */
    public static function validSerie(string $serie): bool {
        return preg_match('/^[0-9]{5}$/D', $serie) === 1 && (int)$serie >= 1 && (int)$serie <= 49999;
    }

    private static function validScope(string $environment, string $issuerCnpj): bool {
        return in_array($environment, ['restricted', 'production'], true) && preg_match('/^\d{14}$/D', $issuerCnpj) === 1;
    }

    /** @return array<string,mixed>|null */
    public function draft(int $spaceId, int $companyId, int $draftId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'issuer_cnpj', 'request_hash')->from('lfn_drafts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($draftId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /** @return array<string,mixed>|null latest submission of the draft (optionally one exact revision) */
    public function find(int $spaceId, int $companyId, int $draftId, ?string $requestHash = null): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TABLE)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('draft_id', $q->createNamedParameter($draftId, IQueryBuilder::PARAM_INT)));
        if ($requestHash !== null) {
            $q->andWhere($q->expr()->eq('draft_request_hash', $q->createNamedParameter($requestHash)));
        }
        $q->orderBy('id', 'DESC')->setMaxResults(1);
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /**
     * Reserves the DPS number and the submission identity BEFORE any network or
     * credential use. Idempotent per immutable draft revision.
     * @return array<string,mixed>
     */
    public function reserve(int $spaceId, int $companyId, int $draftId, string $requestHash,
        int $profileRevision, string $credentialRevision, string $issuerCnpj, string $environment,
        string $schemaRelease, string $uid, string $serie = self::DEFAULT_SERIE): array {
        // The DPS identity (issuer CNPJ + series + number) is global to the issuer within one
        // environment (each environment is a separate SEFIN database), not to a workspace:
        // number across ALL spaces/companies sharing the issuer. Only the aggregate maximum
        // is read; no other tenant's row is returned. Bounded retries apply only to the
        // exact uniqueness conflict.
        if (!self::validScope($environment, $issuerCnpj)) {
            throw new \DomainException('environment_invalid');
        }
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $existing = $this->find($spaceId, $companyId, $draftId, $requestHash);
            if ($existing !== null) {
                return $existing;
            }
            $next = $this->nextNumber($environment, $issuerCnpj, $serie);
            if ($next > self::MAX_NUMBER) {
                // Never store a number that cannot be stored or submitted as reserved.
                throw new \DomainException('dps_number_exhausted');
            }
            $now = time();
            $i = IQueryBuilder::PARAM_INT;
            $q = $this->db->getQueryBuilder();
            $q->insert(self::TABLE)->values([
                'space_id' => $q->createNamedParameter($spaceId, $i),
                'company_id' => $q->createNamedParameter($companyId, $i),
                'draft_id' => $q->createNamedParameter($draftId, $i),
                'draft_request_hash' => $q->createNamedParameter($requestHash),
                'profile_revision' => $q->createNamedParameter($profileRevision, $i),
                'credential_revision' => $q->createNamedParameter($credentialRevision),
                'issuer_cnpj' => $q->createNamedParameter($issuerCnpj),
                'environment' => $q->createNamedParameter($environment),
                'schema_release' => $q->createNamedParameter($schemaRelease),
                'dps_serie' => $q->createNamedParameter($serie),
                'dps_number' => $q->createNamedParameter($next, $i),
                'status' => $q->createNamedParameter('reserved'),
                'attempts' => $q->createNamedParameter(0, $i),
                'created_by' => $q->createNamedParameter($uid),
                'created_at' => $q->createNamedParameter($now, $i),
                'updated_at' => $q->createNamedParameter($now, $i),
            ]);
            try {
                $q->executeStatement();
            } catch (\OCP\DB\Exception $e) {
                if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                    continue; // concurrent reservation: re-read or take the next number
                }
                throw $e;
            }
        }
        $final = $this->find($spaceId, $companyId, $draftId, $requestHash);
        if ($final === null) {
            throw new \DomainException('reservation_conflict');
        }
        return $final;
    }

    /**
     * Fenced compare-and-set. $attempts is the attempt (fencing token) the caller
     * observed; the row changes only if it still carries exactly that attempt AND
     * one of the $from statuses. A stale worker or consultation therefore wins
     * nothing. $newAttempts (optional) moves the fence forward.
     * @param list<string> $from
     * @param array<string,int|string|null> $fields
     */
    public function transition(int $id, array $from, int $attempts, string $to, array $fields = [],
        ?int $newAttempts = null): bool {
        $q = $this->db->getQueryBuilder();
        $q->update(self::TABLE)->set('status', $q->createNamedParameter($to))
            ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT));
        if ($newAttempts !== null) {
            $q->set('attempts', $q->createNamedParameter($newAttempts, IQueryBuilder::PARAM_INT));
        }
        foreach ($fields as $column => $value) {
            $q->set($column, $q->createNamedParameter($value, self::typeOf($value)));
        }
        $q->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('attempts', $q->createNamedParameter($attempts, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('status', $q->createNamedParameter($from, IQueryBuilder::PARAM_STR_ARRAY)));
        return $q->executeStatement() === 1;
    }

    /**
     * State change and its append-only evidence event commit atomically (short
     * local transaction, never held across network I/O). Returns false, with
     * nothing written, when the fence no longer matches. If the event insert
     * fails the state change is rolled back and the exception is rethrown, so the
     * row stays recoverable by consultation without another POST.
     * @param list<string> $from
     * @param array<string,int|string|null> $fields
     * @param array<string,int|string|null> $event
     */
    public function finalize(int $id, array $from, int $attempts, string $to, array $fields,
        ?int $newAttempts, array $event): bool {
        $this->db->beginTransaction();
        try {
            if (!$this->transition($id, $from, $attempts, $to, $fields, $newAttempts)) {
                $this->db->rollBack();
                return false;
            }
            $this->insertEvent($event + ['submission_id' => $id]);
            $this->db->commit();
            return true;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Sets the DPS identity once; it can never change afterwards. */
    public function bindDpsIdentity(int $id, string $dpsId, string $unsignedSha256): bool {
        $q = $this->db->getQueryBuilder();
        $q->update(self::TABLE)->set('dps_id', $q->createNamedParameter($dpsId))
            ->set('unsigned_xml_sha256', $q->createNamedParameter($unsignedSha256))
            ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNull('dps_id'));
        return $q->executeStatement() === 1;
    }

    /**
     * Standalone evidence (no state change), e.g. a failed consultation.
     * @param array<string,int|string|null> $event
     */
    public function event(array $event): void {
        $this->insertEvent($event);
    }

    /** @param array<string,int|string|null> $event */
    private function insertEvent(array $event): void {
        $q = $this->db->getQueryBuilder();
        $values = [];
        foreach (['submission_id', 'space_id', 'company_id', 'kind', 'attempt', 'outcome', 'http_status',
            'payload_sha256', 'error_code', 'created_by'] as $column) {
            $value = $event[$column] ?? null;
            $values[$column] = $q->createNamedParameter($value, self::typeOf($value));
        }
        $values['created_at'] = $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT);
        $q->insert('lfn_submission_events')->values($values)->executeStatement();
    }

    private static function typeOf(int|string|null $value): int {
        return $value === null ? IQueryBuilder::PARAM_NULL
            : (is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
    }
}
