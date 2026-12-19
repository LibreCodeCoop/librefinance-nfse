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
 * Bulk NFS-e from sales invoices (akaunting-nfse BulkEmissionOperations / bulk "Emitir NFS-e" action), run
 * synchronously per request over at most MAX_DOCUMENTS invoices. Each invoice goes through
 * InvoiceNfseService exactly as the single-invoice routes: emit() creates (or replays) the one active NFS-e
 * draft of the invoice; mode "submit" then submits it through FiscalSubmissionService with every gate
 * unchanged (server-owned opt-in per environment, literal authorizeRestrictedSubmission, and for a
 * production profile the literal authorizeProductionSubmission of THIS bulk request, revisions, fenced state
 * machine). The request-level gates are checked once before any invoice is touched; a gate refusal met while
 * running stops the run (the remaining invoices are reported as not attempted). An invoice whose NFS-e is
 * already accepted, in flight, or has a pending substitution is never submitted again by a bulk run.
 *
 * Akaunting dispatches queued jobs per unit; here the run is synchronous and bounded (MAX_DOCUMENTS and
 * TIME_BUDGET_SECONDS), and idempotent per invoice, so a client simply repeats the request for the invoices
 * reported as not attempted. Each run is recorded (lfn_bulk_runs) with its per-invoice results.
 */
final class BulkNfseService {
    public const MAX_DOCUMENTS = 50;
    public const MODES = ['emit', 'submit'];
    /** Submissions stop being started after this many seconds (each may wait for SEFIN). */
    public const TIME_BUDGET_SECONDS = 240;
    public const TABLE = 'lfn_bulk_runs';
    public const RUNS_MAX = 50;
    /** Outcome code of an unexpected failure of one invoice: it stops the run (the run is still recorded). */
    public const INTERNAL_ERROR = 'internal_error';
    /** Codes that refuse the whole request (they would refuse every invoice the same way). */
    private const GATE_CODES = ['explicit_authorization_required', 'production_authorization_required',
        'restricted_submission_disabled', 'production_submission_disabled', 'permission_denied', 'module_disabled',
        'authentication_required', 'library_unavailable', 'runtime_extension_missing', 'stale_profile_revision',
        'issuer_profile_missing', 'environment_profile_mismatch'];

    /**
     * @param object $profiles IssuerProfileService (get()); @param object $gateway FiscalSubmissionGateway
     *        (enabled()). Typed loosely, as InvoiceNfseService's collaborators, so the installed suite can
     *        drive the bulk gates without any wire.
     * @param ?\Closure():float $clock seconds, for the time budget (tests)
     */
    public function __construct(private FinanceApi $finance, private IDBConnection $db,
        private InvoiceNfseService $invoices, private object $profiles, private object $gateway,
        private IUserSession $session, private ?\Closure $clock = null) {}

    /**
     * @param mixed $authorized literal true required in mode "submit" (authorizeRestrictedSubmission)
     * @param mixed $productionAuthorized literal true required in mode "submit" for a production profile
     * @param array<string,mixed> $facts operator facts applied to every emission (as the single route)
     * @return array<string,mixed>
     */
    public function run(int $spaceId, int $companyId, string $issuerCnpj, string $mode, string $documentIds,
        mixed $authorized, mixed $productionAuthorized, int $expectedProfileRevision, array $facts): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $cnpj = (string)preg_replace('/\D+/', '', $issuerCnpj);
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId, $cnpj);
        $uid = $this->uid();
        if (!in_array($mode, self::MODES, true)) {
            throw new DomainException('bulk_mode_invalid');
        }
        $ids = self::parseIds($documentIds);
        $environment = null;
        if ($mode === 'submit') {
            // Request-level gates, before any invoice, draft, credential or wire.
            if ($authorized !== true) {
                throw new DomainException('explicit_authorization_required');
            }
            $profile = $this->profiles->get($spaceId, $companyId, $cnpj)['profile']
                ?? throw new DomainException('issuer_profile_missing');
            $environment = (string)$profile['environment'];
            if ($environment === 'production' && $productionAuthorized !== true) {
                throw new DomainException('production_authorization_required');
            }
            if (!$this->gateway->enabled($environment)) {
                throw new DomainException($environment . '_submission_disabled');
            }
            if ($expectedProfileRevision !== (int)$profile['revision']) {
                throw new DomainException('stale_profile_revision');
            }
        }
        $started = $this->now();
        $results = [];
        $aborted = null;
        foreach ($ids as $documentId) {
            if ($aborted !== null) {
                $results[] = ['documentId' => $documentId, 'outcome' => 'not_attempted', 'code' => $aborted];
                continue;
            }
            if ($mode === 'submit' && $this->now() - $started > self::TIME_BUDGET_SECONDS) {
                $aborted = 'time_budget_exceeded';
                $results[] = ['documentId' => $documentId, 'outcome' => 'not_attempted', 'code' => $aborted];
                continue;
            }
            $result = $this->one($spaceId, $companyId, $cnpj, $mode, $documentId, $authorized,
                $productionAuthorized, $expectedProfileRevision, $facts);
            $results[] = $result;
            if ($result['outcome'] === 'error'
                && ($result['code'] === self::INTERNAL_ERROR || in_array($result['code'], self::GATE_CODES, true))) {
                $aborted = (string)$result['code'];
            }
        }
        $summary = array_count_values(array_column($results, 'outcome'));
        ksort($summary);
        $runId = $this->record($spaceId, $companyId, $cnpj, $mode, $environment, $results, $summary, $aborted, $uid);
        return ['runId' => $runId, 'mode' => $mode, 'environment' => $environment, 'requested' => count($ids),
            'summary' => $summary, 'aborted' => $aborted, 'results' => $results];
    }

    /**
     * Recent bulk runs of the company (newest first), with their per-invoice results.
     * @return array<string,mixed>
     */
    public function runs(int $spaceId, int $companyId, string $issuerCnpj, int $limit = 20): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE);
        // Read-only for viewers: company resolution is an operator capability in the core API, so the rows are
        // bound by the (space, company) scoped query below instead (as FiscalSubmissionService::status()).
        self::readScope($companyId, $issuerCnpj);
        if ($limit < 1 || $limit > self::RUNS_MAX) {
            throw new DomainException('pagination_invalid');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TABLE)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'DESC')->setMaxResults($limit);
        return ['runs' => array_map(static function (array $r): array {
            $data = json_decode((string)$r['results'], true);
            return ['id' => (int)$r['id'], 'mode' => (string)$r['run_mode'], 'environment' => $r['environment'],
                'issuerCnpj' => (string)$r['issuer_cnpj'], 'requested' => (int)$r['requested'],
                'aborted' => $r['aborted'], 'summary' => is_array($data['summary'] ?? null) ? $data['summary'] : [],
                'results' => is_array($data['results'] ?? null) ? $data['results'] : [],
                'createdBy' => (string)$r['created_by'], 'createdAt' => (int)$r['created_at']];
        }, $q->executeQuery()->fetchAll())];
    }

    /** Validates the (company, issuer) pair of a viewer read without resolving the company. */
    public static function readScope(int $companyId, string $issuerCnpj): string {
        $cnpj = (string)preg_replace('/\D+/', '', $issuerCnpj);
        if ($companyId < 1 || preg_match('/^[0-9]{14}$/D', $cnpj) !== 1) {
            throw new DomainException('invalid_company_issuer');
        }
        return $cnpj;
    }

    /** @return list<int> distinct ids in request order */
    public static function parseIds(string $documentIds): array {
        $ids = [];
        foreach (trim($documentIds) === '' ? [] : explode(',', $documentIds) as $raw) {
            if (preg_match('/^[1-9][0-9]{0,17}$/D', trim($raw)) !== 1) {
                throw new DomainException('invalid_document_id');
            }
            $ids[(int)trim($raw)] = true;
        }
        if ($ids === []) {
            throw new DomainException('invalid_document_ids');
        }
        if (count($ids) > self::MAX_DOCUMENTS) {
            throw new DomainException('bulk_too_many_documents');
        }
        return array_keys($ids);
    }

    /**
     * One invoice: emit (or replay), then in mode "submit" submit a draft NFS-e. Never throws: a DomainException is
     * the invoice's error code; any other failure is logged and reported as internal_error (it stops the run).
     * @param array<string,mixed> $facts
     * @return array<string,mixed>
     */
    private function one(int $spaceId, int $companyId, string $cnpj, string $mode, int $documentId,
        mixed $authorized, mixed $productionAuthorized, int $expectedProfileRevision, array $facts): array {
        $out = ['documentId' => $documentId];
        try {
            $created = $this->invoices->create($spaceId, $companyId, $documentId, $cnpj, $facts);
            $nfse = $created['nfse'];
            $out += ['outcome' => ($created['replayed'] ?? false) ? 'replayed' : 'created', 'code' => null];
            if ($mode === 'submit') {
                $state = $this->invoices->status($spaceId, $companyId, $documentId);
                $nfse = $state['nfse'] ?? $nfse;
                if ($state['pendingSubstitution'] !== null) {
                    return array_replace($out, ['outcome' => 'skipped', 'code' => 'substitution_pending'])
                        + self::nfse($nfse);
                }
                $status = (string)($nfse['status'] ?? '');
                if ($status !== 'draft') {
                    // accepted or submitted (in flight / ambiguous): never sent again by a bulk run.
                    return array_replace($out, ['outcome' => 'skipped',
                        'code' => $status === 'accepted' ? 'already_accepted' : 'submission_in_progress'])
                        + self::nfse($nfse);
                }
                $r = $this->invoices->submit($spaceId, $companyId, $documentId, $cnpj, $authorized,
                    $expectedProfileRevision, [], $productionAuthorized);
                $nfse = $r['nfse'] ?? $nfse;
                if (!isset($r['submission'])) {
                    // Preparation refused offline (nothing reserved or sent).
                    return array_replace($out, ['outcome' => 'not_prepared', 'code' => 'preparation_refused',
                        'codes' => array_values(is_array($r['codes'] ?? null) ? $r['codes'] : [])]) + self::nfse($nfse);
                }
                $submission = (string)$r['submission']['status'];
                return array_replace($out, ['outcome' => match ($submission) {
                    'accepted' => 'accepted',
                    'rejected', 'not_sent' => 'rejected',
                    default => 'pending',
                }, 'code' => $submission === 'accepted' ? null : 'submission_' . $submission,
                    'submissionStatus' => $submission]) + self::nfse($nfse);
            }
            return $out + self::nfse($nfse);
        } catch (DomainException $e) {
            return array_replace($out, ['outcome' => 'error', 'code' => $e->getMessage()]);
        } catch (\Throwable $e) {
            try {
                \OCP\Server::get(\Psr\Log\LoggerInterface::class)->error('Bulk NFS-e: unexpected failure of one invoice',
                    ['app' => 'librefinance_nfse', 'exception' => $e, 'documentId' => $documentId]);
            } catch (\Throwable) {
                // Logging must never break the run record.
            }
            return array_replace($out, ['outcome' => 'error', 'code' => self::INTERNAL_ERROR]);
        }
    }

    /** @param array<string,mixed>|null $n @return array<string,mixed> */
    private static function nfse(?array $n): array {
        return ['nfseId' => $n['id'] ?? null, 'draftId' => $n['draftId'] ?? null, 'status' => $n['status'] ?? null,
            'environment' => $n['environment'] ?? null, 'accessKey' => $n['accessKey'] ?? null,
            'nfseNumber' => $n['nfseNumber'] ?? null];
    }

    /**
     * @param list<array<string,mixed>> $results @param array<string,int> $summary
     */
    private function record(int $spaceId, int $companyId, string $cnpj, string $mode, ?string $environment,
        array $results, array $summary, ?string $aborted, string $uid): int {
        $q = $this->db->getQueryBuilder();
        $i = IQueryBuilder::PARAM_INT;
        $q->insert(self::TABLE)->values([
            'space_id' => $q->createNamedParameter($spaceId, $i),
            'company_id' => $q->createNamedParameter($companyId, $i),
            'issuer_cnpj' => $q->createNamedParameter($cnpj),
            'run_mode' => $q->createNamedParameter($mode),
            'environment' => $q->createNamedParameter($environment, $environment === null ? IQueryBuilder::PARAM_NULL
                : IQueryBuilder::PARAM_STR),
            'requested' => $q->createNamedParameter(count($results), $i),
            'aborted' => $q->createNamedParameter($aborted, $aborted === null ? IQueryBuilder::PARAM_NULL
                : IQueryBuilder::PARAM_STR),
            'results' => $q->createNamedParameter(json_encode(['summary' => $summary, 'results' => $results],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
            'created_by' => $q->createNamedParameter($uid),
            'created_at' => $q->createNamedParameter(time(), $i),
        ])->executeStatement();
        return $q->getLastInsertId();
    }

    private function now(): float {
        return $this->clock !== null ? ($this->clock)() : microtime(true);
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if (!$uid) {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }
}
