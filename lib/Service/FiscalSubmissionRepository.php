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
 * Durable submission identity and evidence. Every query is scoped by space and
 * company. State changes are conditional (compare-and-set on the current
 * status) so concurrent requests cannot both claim the same submission.
 */
final class FiscalSubmissionRepository {
    public const SERIE = '00001';
    public const TABLE = 'lfn_submissions';

    public function __construct(private IDBConnection $db) {}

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
        string $schemaRelease, string $uid): array {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $existing = $this->find($spaceId, $companyId, $draftId, $requestHash);
            if ($existing !== null) {
                return $existing;
            }
            $m = $this->db->getQueryBuilder();
            $m->select($m->func()->max('dps_number'))->from(self::TABLE)
                ->where($m->expr()->eq('space_id', $m->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($m->expr()->eq('company_id', $m->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
                ->andWhere($m->expr()->eq('dps_serie', $m->createNamedParameter(self::SERIE)));
            $next = (int)$m->executeQuery()->fetchOne() + 1;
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
                'dps_serie' => $q->createNamedParameter(self::SERIE),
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
     * Compare-and-set: applies $fields only if the row is currently in one of
     * $from. Returns whether this caller won the transition.
     * @param list<string> $from
     * @param array<string,int|string|null> $fields
     */
    public function transition(int $id, array $from, string $to, array $fields = [], bool $countAttempt = false): bool {
        $q = $this->db->getQueryBuilder();
        $q->update(self::TABLE)->set('status', $q->createNamedParameter($to))
            ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT));
        if ($countAttempt) {
            $q->set('attempts', $q->createFunction('attempts + 1'));
        }
        foreach ($fields as $column => $value) {
            $type = $value === null ? IQueryBuilder::PARAM_NULL
                : (is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
            $q->set($column, $q->createNamedParameter($value, $type));
        }
        $q->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('status', $q->createNamedParameter($from, IQueryBuilder::PARAM_STR_ARRAY)));
        return $q->executeStatement() === 1;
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

    public function event(int $submissionId, int $spaceId, int $companyId, string $kind, int $attempt,
        string $outcome, ?int $httpStatus, ?string $payloadSha256, ?string $errorCode, string $uid): void {
        $i = IQueryBuilder::PARAM_INT;
        $n = IQueryBuilder::PARAM_NULL;
        $q = $this->db->getQueryBuilder();
        $q->insert('lfn_submission_events')->values([
            'submission_id' => $q->createNamedParameter($submissionId, $i),
            'space_id' => $q->createNamedParameter($spaceId, $i),
            'company_id' => $q->createNamedParameter($companyId, $i),
            'kind' => $q->createNamedParameter($kind),
            'attempt' => $q->createNamedParameter($attempt, $i),
            'outcome' => $q->createNamedParameter($outcome),
            'http_status' => $q->createNamedParameter($httpStatus, $httpStatus === null ? $n : $i),
            'payload_sha256' => $q->createNamedParameter($payloadSha256, $payloadSha256 === null ? $n : IQueryBuilder::PARAM_STR),
            'error_code' => $q->createNamedParameter($errorCode, $errorCode === null ? $n : IQueryBuilder::PARAM_STR),
            'created_by' => $q->createNamedParameter($uid),
            'created_at' => $q->createNamedParameter(time(), $i),
        ])->executeStatement();
    }
}
