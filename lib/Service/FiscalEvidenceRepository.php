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
    public const ARTIFACT_FILES = 'lfn_artifact_files';
    /**
     * A "writing" claim older than this may be taken over (the writer died mid-way). Above Nextcloud's 3600 s
     * request limit, so a live writer is never superseded.
     */
    public const FILE_CLAIM_STALE_AFTER = 3900;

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

    /** Latest artifact of a kind of the submission, with its content. @return array<string,mixed>|null */
    public function latestArtifact(int $submissionId, string $kind): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::ARTIFACTS)
            ->where($q->expr()->eq('submission_id', $q->createNamedParameter($submissionId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('kind', $q->createNamedParameter($kind)))
            ->orderBy('id', 'DESC')->setMaxResults(1);
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    // ------------------------------------------------------------ files in Nextcloud (core nfse file layout)

    /** @return array<string,mixed>|null */
    public function artifactFile(int $artifactId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::ARTIFACT_FILES)
            ->where($q->expr()->eq('artifact_id', $q->createNamedParameter($artifactId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /** @return list<array<string,mixed>> */
    public function listArtifactFiles(int $spaceId, int $companyId, int $draftId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::ARTIFACT_FILES);
        $this->scope($q, $spaceId, $companyId, $draftId);
        $q->orderBy('id', 'ASC');
        return array_values($q->executeQuery()->fetchAll());
    }

    /**
     * Claim the write of one artifact's file: a new row, a failed row whose error_code is in $retryable, or a
     * stale "writing" row becomes "writing" (compare-and-set on status, attempts and updated_at). Null when the
     * file is already stored, another writer holds a fresh claim, or the failure may have written a file.
     * @param array{space_id:int,company_id:int,draft_id:int,submission_id:int,artifact_id:int,kind:string} $a
     * @param list<string> $retryable failure codes known to happen before anything is written
     * @return array<string,mixed>|null the claimed row
     */
    public function claimArtifactFile(array $a, string $uid, array $retryable = []): ?array {
        $i = IQueryBuilder::PARAM_INT;
        $now = time();
        $row = $this->artifactFile((int)$a['artifact_id']);
        if ($row === null) {
            $q = $this->db->getQueryBuilder();
            $q->insert(self::ARTIFACT_FILES)->values([
                'space_id' => $q->createNamedParameter((int)$a['space_id'], $i),
                'company_id' => $q->createNamedParameter((int)$a['company_id'], $i),
                'draft_id' => $q->createNamedParameter((int)$a['draft_id'], $i),
                'submission_id' => $q->createNamedParameter((int)$a['submission_id'], $i),
                'artifact_id' => $q->createNamedParameter((int)$a['artifact_id'], $i),
                'kind' => $q->createNamedParameter($a['kind']), 'status' => $q->createNamedParameter('writing'),
                'attempts' => $q->createNamedParameter(1, $i),
                'created_by' => $q->createNamedParameter($uid), 'created_at' => $q->createNamedParameter($now, $i),
                'updated_at' => $q->createNamedParameter($now, $i)]);
            try {
                $q->executeStatement();
            } catch (\OCP\DB\Exception $e) {
                if ($e->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                    throw $e;
                }
                return null; // a concurrent writer claimed it first
            }
            return $this->artifactFile((int)$a['artifact_id']);
        }
        $status = (string)$row['status'];
        if ($status === 'stored'
            || ($status === 'failed' && !in_array((string)($row['error_code'] ?? ''), $retryable, true))
            || ($status === 'writing' && $now - (int)$row['updated_at'] < self::FILE_CLAIM_STALE_AFTER)) {
            return null;
        }
        $q = $this->db->getQueryBuilder();
        $q->update(self::ARTIFACT_FILES)->set('status', $q->createNamedParameter('writing'))
            ->set('error_code', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
            ->set('attempts', $q->createNamedParameter((int)$row['attempts'] + 1, $i))
            ->set('created_by', $q->createNamedParameter($uid))->set('updated_at', $q->createNamedParameter($now, $i))
            ->where($q->expr()->eq('id', $q->createNamedParameter((int)$row['id'], $i)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter($status)))
            ->andWhere($q->expr()->eq('attempts', $q->createNamedParameter((int)$row['attempts'], $i)))
            ->andWhere($q->expr()->eq('updated_at', $q->createNamedParameter((int)$row['updated_at'], $i)));
        return $q->executeStatement() === 1 ? $this->artifactFile((int)$a['artifact_id']) : null;
    }

    /**
     * Outcome of a claimed write (fenced by the claim's attempt): stored with path/file/evidence, or failed with
     * a code. @param array<string,int|string|null> $fields
     */
    public function finishArtifactFile(int $id, int $attempts, string $status, array $fields): bool {
        $q = $this->db->getQueryBuilder();
        $q->update(self::ARTIFACT_FILES)->set('status', $q->createNamedParameter($status))
            ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT));
        foreach ($fields as $column => $value) {
            $q->set($column, $q->createNamedParameter($value, self::typeOf($value)));
        }
        $q->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('attempts', $q->createNamedParameter($attempts, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('writing')));
        return $q->executeStatement() === 1;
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
     * Re-keys a definitively rejected cancellation (new idempotency key and/or corrected reason), fenced on
     * status 'rejected' and the observed attempt count. The status stays 'rejected' (retryable); the caller
     * then claims it like any other attempt. False when the fence no longer matches.
     * @throws \DomainException idempotency_key_conflict when the new key belongs to another cancellation
     */
    public function rekeyCancellation(int $id, int $attempts, string $idempotencySha, string $requestSha,
        string $reasonCode, string $reason): bool {
        $i = IQueryBuilder::PARAM_INT;
        $q = $this->db->getQueryBuilder();
        $q->update(self::CANCELLATIONS)
            ->set('idempotency_sha256', $q->createNamedParameter($idempotencySha))
            ->set('request_sha256', $q->createNamedParameter($requestSha))
            ->set('reason_code', $q->createNamedParameter($reasonCode))
            ->set('reason_text', $q->createNamedParameter($reason))
            ->set('updated_at', $q->createNamedParameter(time(), $i))
            ->where($q->expr()->eq('id', $q->createNamedParameter($id, $i)))
            ->andWhere($q->expr()->eq('attempts', $q->createNamedParameter($attempts, $i)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('rejected')));
        try {
            return $q->executeStatement() === 1;
        } catch (\OCP\DB\Exception $e) {
            if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new \DomainException('idempotency_key_conflict');
            }
            throw $e;
        }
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
