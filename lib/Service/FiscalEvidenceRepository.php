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
 * Durable fiscal evidence: append-only artifacts and one cancellation record per
 * document. Reads are always scoped by space, company and draft. Artifacts have
 * no update or delete path. Cancellation state changes are compare-and-set
 * fenced by the observed attempt AND status, exactly like submissions, so a
 * stale worker or consultation can never overwrite a newer or terminal state.
 */
final class FiscalEvidenceRepository {
    public const ARTIFACTS = 'lfn_fiscal_artifacts';
    public const CANCELLATIONS = 'lfn_fiscal_cancellations';

    public function __construct(private IDBConnection $db) {}

    /**
     * Stores immutable evidence once per (document, kind, hash).
     * @param array{submission_id:int,space_id:int,company_id:int,draft_id:int,kind:string,media_type:string,
     *        content:string,identity_verified:int,source:string,created_by:string} $a
     * @return array{id:int,created:bool}
     */
    public function addArtifact(array $a): array {
        $sha = hash('sha256', $a['content']);
        $existing = $this->artifactByHash((int)$a['submission_id'], $a['kind'], $sha);
        if ($existing !== null) {
            return ['id' => $existing, 'created' => false];
        }
        $i = IQueryBuilder::PARAM_INT;
        $q = $this->db->getQueryBuilder();
        $q->insert(self::ARTIFACTS)->values([
            'submission_id' => $q->createNamedParameter((int)$a['submission_id'], $i),
            'space_id' => $q->createNamedParameter((int)$a['space_id'], $i),
            'company_id' => $q->createNamedParameter((int)$a['company_id'], $i),
            'draft_id' => $q->createNamedParameter((int)$a['draft_id'], $i),
            'kind' => $q->createNamedParameter($a['kind']),
            'media_type' => $q->createNamedParameter($a['media_type']),
            'sha256' => $q->createNamedParameter($sha),
            'size_bytes' => $q->createNamedParameter(strlen($a['content']), $i),
            'content_b64' => $q->createNamedParameter(base64_encode($a['content'])),
            'identity_verified' => $q->createNamedParameter((int)$a['identity_verified'], $i),
            'source' => $q->createNamedParameter($a['source']),
            'created_by' => $q->createNamedParameter($a['created_by']),
            'created_at' => $q->createNamedParameter(time(), $i),
        ]);
        try {
            $q->executeStatement();
        } catch (\OCP\DB\Exception $e) {
            if ($e->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
            $again = $this->artifactByHash((int)$a['submission_id'], $a['kind'], $sha);
            if ($again === null) {
                throw new \DomainException('evidence_commit_failed');
            }
            return ['id' => $again, 'created' => false];
        }
        $id = $this->artifactByHash((int)$a['submission_id'], $a['kind'], $sha);
        if ($id === null) {
            throw new \DomainException('evidence_commit_failed');
        }
        return ['id' => $id, 'created' => true];
    }

    private function artifactByHash(int $submissionId, string $kind, string $sha): ?int {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from(self::ARTIFACTS)
            ->where($q->expr()->eq('submission_id', $q->createNamedParameter($submissionId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('kind', $q->createNamedParameter($kind)))
            ->andWhere($q->expr()->eq('sha256', $q->createNamedParameter($sha)));
        $id = $q->executeQuery()->fetchOne();
        return $id === false ? null : (int)$id;
    }

    /** @return list<array<string,mixed>> metadata only, never the content */
    public function listArtifacts(int $spaceId, int $companyId, int $draftId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'submission_id', 'kind', 'media_type', 'sha256', 'size_bytes', 'identity_verified',
            'source', 'created_at')->from(self::ARTIFACTS);
        $this->scope($q, $spaceId, $companyId, $draftId);
        $q->orderBy('id', 'ASC');
        return array_values($q->executeQuery()->fetchAll());
    }

    /** @return array<string,mixed>|null */
    public function artifact(int $spaceId, int $companyId, int $draftId, int $artifactId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::ARTIFACTS);
        $this->scope($q, $spaceId, $companyId, $draftId);
        $q->andWhere($q->expr()->eq('id', $q->createNamedParameter($artifactId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    public function hasArtifact(int $submissionId, string $kind): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from(self::ARTIFACTS)
            ->where($q->expr()->eq('submission_id', $q->createNamedParameter($submissionId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('kind', $q->createNamedParameter($kind)))->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    /** @return array<string,mixed>|null */
    public function findCancellation(int $spaceId, int $companyId, int $draftId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::CANCELLATIONS);
        $this->scope($q, $spaceId, $companyId, $draftId);
        $q->orderBy('id', 'DESC')->setMaxResults(1);
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /**
     * Reserves the one cancellation of a document BEFORE any credential or network use.
     * Idempotent: a concurrent or repeated reservation returns the existing row.
     * @return array<string,mixed>
     */
    public function reserveCancellation(array $submission, string $idempotencySha, string $requestSha,
        string $reasonCode, string $reason, string $uid): array {
        $s = (int)$submission['space_id'];
        $c = (int)$submission['company_id'];
        $d = (int)$submission['draft_id'];
        $existing = $this->findCancellation($s, $c, $d);
        if ($existing !== null) {
            return $existing;
        }
        $i = IQueryBuilder::PARAM_INT;
        $now = time();
        $q = $this->db->getQueryBuilder();
        $q->insert(self::CANCELLATIONS)->values([
            'submission_id' => $q->createNamedParameter((int)$submission['id'], $i),
            'space_id' => $q->createNamedParameter($s, $i),
            'company_id' => $q->createNamedParameter($c, $i),
            'draft_id' => $q->createNamedParameter($d, $i),
            'access_key' => $q->createNamedParameter((string)$submission['access_key']),
            'idempotency_sha256' => $q->createNamedParameter($idempotencySha),
            'request_sha256' => $q->createNamedParameter($requestSha),
            'reason_code' => $q->createNamedParameter($reasonCode),
            'reason_text' => $q->createNamedParameter($reason),
            'event_sequence' => $q->createNamedParameter(1, $i),
            'status' => $q->createNamedParameter('reserved'),
            'attempts' => $q->createNamedParameter(0, $i),
            'created_by' => $q->createNamedParameter($uid),
            'created_at' => $q->createNamedParameter($now, $i),
            'updated_at' => $q->createNamedParameter($now, $i),
        ]);
        try {
            $q->executeStatement();
        } catch (\OCP\DB\Exception $e) {
            if ($e->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
        }
        $row = $this->findCancellation($s, $c, $d);
        if ($row === null) {
            // The unique idempotency key belongs to another document in this scope.
            throw new \DomainException('idempotency_key_conflict');
        }
        return $row;
    }

    /**
     * Fenced compare-and-set on the cancellation row.
     * @param list<string> $from
     * @param array<string,int|string|null> $fields
     */
    public function transition(int $id, array $from, int $attempts, string $to, array $fields = [],
        ?int $newAttempts = null): bool {
        $q = $this->db->getQueryBuilder();
        $q->update(self::CANCELLATIONS)->set('status', $q->createNamedParameter($to))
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
     * Cancellation state change and its evidence event commit atomically (short local
     * transaction, never held across network I/O). False, with nothing written, when
     * the fence no longer matches.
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
            $this->event($event);
            $this->db->commit();
            return true;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Append-only audit event on the shared submission event log.
     * @param array<string,int|string|null> $event
     */
    public function event(array $event): void {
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

    private function scope(IQueryBuilder $q, int $spaceId, int $companyId, int $draftId): void {
        $i = IQueryBuilder::PARAM_INT;
        $q->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, $i)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, $i)))
            ->andWhere($q->expr()->eq('draft_id', $q->createNamedParameter($draftId, $i)));
    }

    private static function typeOf(int|string|null $value): int {
        return $value === null ? IQueryBuilder::PARAM_NULL
            : (is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
    }
}
