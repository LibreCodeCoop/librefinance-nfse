<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use DomainException;
use Psr\Log\LoggerInterface;

/**
 * Fiscal evidence retrieval and cancellation of a submission, in the SEFIN
 * environment the submission was reserved for (restricted or production).
 * Default OFF per environment (the same trusted, server-owned opt-ins as
 * submission); production cancellation additionally requires an explicit
 * production authorization. Nothing here asserts official schema compatibility:
 * artifacts are preserved exactly as the gateway returned them and are only
 * hashed and linked to the originating submission.
 *
 * Preserves every F1 submission, identity and historical record: this service
 * never rewrites a submission except the same fenced ambiguous -> accepted /
 * absent transitions an authoritative consultation already justifies, never
 * re-issues, never POSTs a DPS. Cancellation is one fenced, idempotent record
 * per document: reserve -> signing -> (evidence persisted) -> submitting ->
 * outcome; ambiguous outcomes require consultation by access key before any
 * further attempt, and a POST is never repeated automatically.
 */
final class FiscalEvidenceService {
    public const ENVIRONMENTS = ['restricted', 'production'];
    /** environment => tpAmb of the signed cancellation event */
    public const TP_AMB = ['restricted' => '2', 'production' => '1'];
    public const LAYOUT_FILES_CONFIG_KEY = 'librefinance_nfse_layout_files';
    /**
     * Core FinanceApi method that renders the workspace's file layout of a kind (here `nfse`, one template for
     * the XML and the PDF) and writes and links the file (docs/ARTIFACT-PATHS.md).
     */
    public const CORE_STORE_METHOD = 'storeModuleFile';
    /** File layout kind of the core used for the NFS-e XML and the DANFSe PDF. */
    public const FILE_KIND = 'nfse';
    /**
     * Error codes the core's file store reports, passed through as they are; anything else becomes
     * file_write_failed (the original code is only logged).
     */
    public const FILE_ERROR_CODES = ['file_root_not_configured', 'file_root_unavailable', 'file_write_failed',
        'file_path_conflict', 'invalid_file_values', 'invalid_file_date', 'file_date_required', 'file_name_empty',
        'invalid_file_template', 'unknown_file_placeholder', 'invalid_file_kind', 'file_empty', 'evidence_too_large',
        'evidence_unavailable', 'evidence_origin_conflict', 'permission_denied', 'module_disabled',
        'authentication_required'];
    /**
     * Failures known to happen before the core writes anything: only these are retaken by a later write.
     * Any other recorded failure (file_write_failed above all) may have left a file and reports
     * `file_write_uncertain` instead of writing a possible duplicate.
     */
    public const PRE_WRITE_FILE_ERRORS = ['file_root_not_configured', 'file_root_unavailable', 'invalid_file_values',
        'invalid_file_date', 'file_date_required', 'file_name_empty', 'unknown_file_placeholder', 'file_empty',
        'evidence_too_large', 'permission_denied', 'module_disabled', 'core_file_store_unsupported'];
    public const REASON_CODES = ['1', '2', '9'];
    public const CANCEL_SUBMITTABLE = ['reserved', 'not_sent', 'absent_after_consult'];
    /**
     * States a cancellation POST may (again) be sent from: the submittable ones plus a definitive rejection
     * by SEFIN (4xx, nothing registered), which the operator may retry or re-key with a corrected reason.
     */
    public const CANCEL_RETRYABLE = ['reserved', 'not_sent', 'absent_after_consult', 'rejected'];
    public const CANCEL_AMBIGUOUS = ['signing', 'submitting', 'uncertain'];
    public const SIGNING_FENCE_AFTER = 300;
    private const DOC_CONSULTABLE = ['submitting', 'uncertain', 'absent_after_consult'];
    private const XML_MAX = 2000000;

    /**
     * Registered explicitly in Application. $finance is the core FinanceApi and $session the
     * IUserSession; both are only used through the public methods named below, which lets the
     * installed test suite drive the real state machine with synthetic scope doubles.
     * @param object $finance requireModule(), requireCompanyCnpj()
     * @param object $session getUser()?->getUID()
     * @param bool $layoutFiles server-owned opt-in (default off): also save each newly retrieved NFS-e XML and
     *        printable PDF in Nextcloud Files through $finance->storeModuleFile(), where the workspace's file
     *        layout of kind `nfse` says (root folder and the single placeholder template configured in LibreFinance;
     *        the XML and the PDF differ only by extension). Documents of both environments use the same layout:
     *        restricted-environment documents have no fiscal validity, so the folder must be one meant for that.
     * @param ?object $mail NfseMailService (autoSend()): e-mail of the accepted NFS-e to its taker once its XML and
     *        DANFSe are preserved, when the company enabled it (default off; docs/TAKER-EMAIL.md). Never breaks a
     *        consultation.
     */
    public function __construct(private object $finance, private FiscalSubmissionRepository $subs,
        private FiscalEvidenceRepository $repo, private FiscalEvidenceGateway $gateway,
        private object $session, private LoggerInterface $logger, private bool $layoutFiles = false,
        private ?object $mail = null, private ?object $clock = null) {}

    /** Workspace calendar (docs/DATES.md in the core): BusinessClock, autowired when not given. */
    private function zone(int $spaceId): \DateTimeZone {
        $this->clock ??= \OCP\Server::get(\OCA\LibreFinance\Service\BusinessClock::class);
        return $this->clock->timeZone($spaceId);
    }

    /** @return array<string,mixed> */
    public function show(int $spaceId, int $companyId, int $draftId): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE);
        $draft = $this->subs->draft($spaceId, $companyId, $draftId);
        if ($draft === null) {
            throw new DomainException('draft_not_found');
        }
        $row = $this->subs->find($spaceId, $companyId, $draftId);
        $cancel = $this->repo->findCancellation($spaceId, $companyId, $draftId);
        return [
            'submission' => $row === null ? null : $this->presentSubmission($row),
            'artifacts' => array_map(fn(array $a): array => $this->presentArtifact($a),
                $this->repo->listArtifacts($spaceId, $companyId, $draftId)),
            'files' => $this->files($spaceId, $companyId, $draftId),
            'cancellation' => $cancel === null ? null
                : $this->presentCancellation($cancel, (string)($row['environment'] ?? 'restricted')),
            'restrictedEvidenceEnabled' => $this->gateway->enabled('restricted'),
            'productionEvidenceEnabled' => $this->gateway->enabled('production'),
        ] + $this->environmentFlags($row);
    }

    /**
     * Environment-derived presentation flags: only an accepted production document has fiscal validity.
     * @param ?array<string,mixed> $row @return array<string,mixed>
     */
    private function environmentFlags(?array $row): array {
        $env = $row === null ? null : (string)$row['environment'];
        // No submission yet: nothing can be in production, so keep the original restrictedOnly: true.
        return ['environment' => $env, 'restrictedOnly' => $env === null || $env === 'restricted',
            'productionFiscalValidity' => $env === 'production' && (string)$row['status'] === 'accepted',
            'officialSchemaVerified' => false, 'authorizationStatus' => null];
    }

    /** @return array<string,mixed> */
    public function artifact(int $spaceId, int $companyId, int $draftId, int $artifactId): array {
        // Fiscal documents carry personal data: operator role, not the viewer projection.
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $draft = $this->subs->draft($spaceId, $companyId, $draftId);
        if ($draft === null) {
            throw new DomainException('draft_not_found');
        }
        // Same identity rule as every other fiscal read: the company must still be the active issuer.
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId, (string)$draft['issuer_cnpj']);
        $a = $artifactId < 1 ? null : $this->repo->artifact($spaceId, $companyId, $draftId, $artifactId);
        if ($a === null) {
            throw new DomainException('artifact_not_found');
        }
        $bytes = base64_decode((string)$a['content_b64'], true);
        if ($bytes === false || hash('sha256', $bytes) !== (string)$a['sha256'] || strlen($bytes) !== (int)$a['size_bytes']) {
            throw new DomainException('artifact_integrity_failed');
        }
        return ['artifact' => $this->presentArtifact($a) + ['contentBase64' => base64_encode($bytes)]];
    }

    /**
     * (Re)store the Nextcloud files of an accepted NFS-e whose XML (and PDF) are already preserved: backfill after
     * the option was enabled, after a failed write or for documents preserved before. Operator only, no wire.
     * Idempotent: an artifact whose file is stored is never written again (`already_stored`). The latest artifact
     * of each kind is used.
     * @return array<string,mixed>
     */
    public function storeFiles(int $spaceId, int $companyId, int $draftId): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $draft = $this->subs->draft($spaceId, $companyId, $draftId);
        if ($draft === null) {
            throw new DomainException('draft_not_found');
        }
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId, (string)$draft['issuer_cnpj']);
        $uid = $this->uid();
        if (!$this->layoutFiles) {
            throw new DomainException('artifact_files_disabled');
        }
        if (!method_exists($this->finance, self::CORE_STORE_METHOD)) {
            throw new DomainException('core_file_store_unsupported');
        }
        $row = $this->subs->find($spaceId, $companyId, $draftId);
        if ($row === null) {
            throw new DomainException('submission_not_found');
        }
        if ((string)$row['status'] !== 'accepted' || $row['access_key'] === null) {
            throw new DomainException('submission_not_accepted');
        }
        $xmlArtifact = $this->repo->latestArtifact((int)$row['id'], 'nfse_xml');
        if ($xmlArtifact === null) {
            // Retrieve the document first (consult-fiscal-evidence): files are only written from preserved evidence.
            throw new DomainException('evidence_not_retrieved');
        }
        $xml = $this->verifiedBytes($xmlArtifact);
        $facts = ['issued' => (string)($row['issued_at'] ?? ''), 'number' => (string)($row['nfse_number'] ?? ''),
            'key' => (string)$row['access_key'], 'xml' => $xml];
        $results = [];
        foreach (['nfse_xml' => $xmlArtifact, 'danfse_pdf' => $this->repo->latestArtifact((int)$row['id'], 'danfse_pdf')]
            as $kind => $artifact) {
            $results[$kind] = $artifact === null ? 'not_retrieved'
                : $this->storeArtifactFile($row, (int)$artifact['id'], $kind,
                    $kind === 'nfse_xml' ? $xml : $this->verifiedBytes($artifact), $facts, $uid);
        }
        $this->logger->info('librefinance_nfse artifact files backfill', ['app' => 'librefinance_nfse',
            'event' => 'fiscal_artifact_files', 'uid' => $uid, 'spaceId' => $spaceId, 'submissionId' => (int)$row['id'],
            'results' => $results]);
        return ['results' => $results, 'files' => $this->files($spaceId, $companyId, $draftId)];
    }

    /** @param array<string,mixed> $a */
    private function verifiedBytes(array $a): string {
        $bytes = base64_decode((string)$a['content_b64'], true);
        if ($bytes === false || hash('sha256', $bytes) !== (string)$a['sha256'] || strlen($bytes) !== (int)$a['size_bytes']) {
            throw new DomainException('artifact_integrity_failed');
        }
        return $bytes;
    }

    /**
     * Read-only recovery by DPS identity (document) and by access key (cancellation event).
     * @return array<string,mixed>
     */
    public function consult(int $spaceId, int $companyId, int $draftId): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $draft = $this->subs->draft($spaceId, $companyId, $draftId);
        if ($draft === null) {
            throw new DomainException('draft_not_found');
        }
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId, (string)$draft['issuer_cnpj']);
        $uid = $this->uid();
        $row = $this->subs->find($spaceId, $companyId, $draftId);
        // Always in the environment the submission was reserved for.
        $env = $row === null ? 'restricted' : (string)$row['environment'];
        if (!$this->gateway->enabled($env)) {
            throw new DomainException($env . '_submission_disabled');
        }
        if ($row === null) {
            throw new DomainException('submission_not_found');
        }
        $status = (string)$row['status'];
        $cancel = $this->repo->findCancellation($spaceId, $companyId, $draftId);
        $docApplicable = $row['dps_id'] !== null
            && ($status === 'accepted' || in_array($status, self::DOC_CONSULTABLE, true));
        $cancelApplicable = $cancel !== null && $row['access_key'] !== null
            && in_array((string)$cancel['status'], ['signing', 'submitting', 'uncertain', 'absent_after_consult', 'registered'], true);
        if (!$docApplicable && !$cancelApplicable) {
            throw new DomainException('consultation_not_applicable');
        }
        $doc = ['consulted' => false];
        if ($docApplicable && !($status === 'accepted' && $this->documentEvidenceComplete($row))) {
            $doc = $this->consultDocument($row, $uid);
            $row = $this->subs->find($spaceId, $companyId, $draftId) ?? $row;
        }
        $can = ['consulted' => false];
        if ($cancel !== null && $cancelApplicable && (string)$row['status'] === 'accepted') {
            $can = $this->consultCancellation($row, $cancel, $uid);
        }
        $fresh = $this->repo->findCancellation($spaceId, $companyId, $draftId);
        return ['submission' => $this->presentSubmission($row), 'document' => $doc, 'cancelConsultation' => $can,
            'cancellation' => $fresh === null ? null : $this->presentCancellation($fresh, $env),
            'artifacts' => array_map(fn(array $a): array => $this->presentArtifact($a),
                $this->repo->listArtifacts($spaceId, $companyId, $draftId)),
        ] + $this->environmentFlags($row);
    }

    /**
     * Cancel an accepted document in the environment it was issued in. Explicit authorization
     * (literal JSON true), plus explicit production authorization (literal JSON true) for a
     * production document, that environment's trusted opt-in, idempotency key, exact document.
     * @return array<string,mixed>
     */
    public function cancel(int $spaceId, int $companyId, int $draftId, string $issuerCnpj, string $environment,
        mixed $authorized, string $expectedAccessKey, string $reasonCode, string $reason,
        string $idempotencyKey, mixed $productionAuthorized = null): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $cnpj = (string)preg_replace('/\D+/', '', $issuerCnpj);
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId, $cnpj);
        $uid = $this->uid();
        if (!in_array($environment, self::ENVIRONMENTS, true)) {
            // Same code as before production existed, for clients of the restricted-only route.
            throw new DomainException('restricted_environment_required');
        }
        if ($authorized !== true) {
            throw new DomainException('explicit_authorization_required');
        }
        if ($environment === 'production' && $productionAuthorized !== true) {
            // A production cancellation (a write) needs BOTH the server opt-in and this explicit request flag.
            throw new DomainException('production_authorization_required');
        }
        if (!$this->gateway->enabled($environment)) {
            throw new DomainException($environment . '_submission_disabled');
        }
        $reason = trim($reason);
        $length = preg_match_all('/./us', $reason);
        if (!in_array($reasonCode, self::REASON_CODES, true) || $length === false || $length < 15 || $length > 255) {
            throw new DomainException('invalid_cancellation_reason');
        }
        if (preg_match('/^[A-Za-z0-9_.:-]{8,64}$/D', $idempotencyKey) !== 1) {
            throw new DomainException('invalid_idempotency_key');
        }
        if (preg_match('/^[A-Za-z0-9]{8,64}$/D', $expectedAccessKey) !== 1) {
            throw new DomainException('invalid_access_key');
        }
        $draft = $this->subs->draft($spaceId, $companyId, $draftId);
        if ($draft === null) {
            throw new DomainException('draft_not_found');
        }
        if ((string)$draft['issuer_cnpj'] !== $cnpj) {
            throw new DomainException('issuer_company_mismatch');
        }
        $row = $this->subs->find($spaceId, $companyId, $draftId);
        if ($row === null) {
            throw new DomainException('submission_not_found');
        }
        if ((string)$row['environment'] !== $environment) {
            // The event goes to the environment that issued the document, as the caller stated it.
            throw new DomainException('submission_environment_mismatch');
        }
        if ((string)$row['status'] !== 'accepted' || $row['access_key'] === null) {
            throw new DomainException('submission_not_accepted');
        }
        $expectedAccessKey = AccessKey::clean($expectedAccessKey);
        if (!hash_equals((string)$row['access_key'], $expectedAccessKey)) {
            throw new DomainException('access_key_mismatch');
        }
        $requestSha = hash('sha256', json_encode([$expectedAccessKey, $reasonCode, $reason], JSON_THROW_ON_ERROR));
        $idemSha = hash('sha256', $idempotencyKey);

        $existing = $this->repo->findCancellation($spaceId, $companyId, $draftId);
        // Immutable credential binding stored with the submission, never the latest profile.
        $binding = new FiscalCredentialBinding($spaceId, $companyId, (string)$row['issuer_cnpj'], $environment,
            'dps-signing', (int)$row['profile_revision'], (string)$row['credential_revision']);

        // The row may come from a concurrent winner of the reservation: identity, idempotency
        // and terminal-replay rules apply to whichever row is actually claimed.
        $can = $existing ?? $this->repo->reserveCancellation($row, $idemSha, $requestSha, $reasonCode, $reason, $uid);
        $id = (int)$can['id'];
        if (!hash_equals((string)$can['idempotency_sha256'], $idemSha)
            || !hash_equals((string)$can['request_sha256'], $requestSha)) {
            if ((string)$can['status'] !== 'rejected') {
                throw new DomainException('cancellation_conflict');
            }
            // SEFIN definitively refused the earlier request (nothing registered): the operator may correct
            // the reason and/or use a new idempotency key. The row is re-keyed, fenced on its observed
            // rejected state and attempt; the earlier attempt stays in the evidence events.
            if (!$this->repo->rekeyCancellation($id, (int)$can['attempts'], $idemSha, $requestSha, $reasonCode, $reason)) {
                throw new DomainException('submission_in_progress');
            }
            $can = $this->repo->findCancellation($spaceId, $companyId, $draftId) ?? $can;
            if (!hash_equals((string)$can['idempotency_sha256'], $idemSha)
                || !hash_equals((string)$can['request_sha256'], $requestSha)) {
                throw new DomainException('cancellation_conflict');
            }
        }
        $st = (string)$can['status'];
        if (in_array($st, self::CANCEL_AMBIGUOUS, true)) {
            throw new DomainException('consultation_required');
        }
        if (!in_array($st, self::CANCEL_RETRYABLE, true)) {
            return ['cancellation' => $this->presentCancellation($can, $environment), 'replayed' => true, 'submitted' => false];
        }
        $observed = (int)$can['attempts'];
        $attempt = $observed + 1;
        $reset = ['error_code' => null];
        if ($st === 'rejected') {
            // The rejected answer belongs to the earlier attempt (its hash and code stay in the evidence events and
            // its SEFIN codes in the log): the row only carries the answer of the attempt it reports.
            $this->logger->info('librefinance_nfse rejected cancellation retried', ['app' => 'librefinance_nfse',
                'cancellationId' => $id, 'attempt' => $attempt, 'previousResponseSha256' => $can['response_sha256'],
                'previousSefinErrors' => array_column(SefinErrors::parse($can['response_body'] ?? null), 'code')]);
            $reset += ['http_status' => null, 'response_sha256' => null, 'response_body' => null];
        }
        if (!$this->repo->transition($id, self::CANCEL_RETRYABLE, $observed, 'signing', $reset, $attempt)) {
            throw new DomainException('submission_in_progress');
        }
        $key = (string)$row['access_key'];
        $before = function (string $signed) use ($id, $attempt, $key, $reasonCode, $reason, $environment): void {
            if (!$this->eventMatches($signed, $key, $reasonCode, $reason, $environment)) {
                throw new DomainException('event_identity_mismatch');
            }
            // Evidence first, wire second, fenced by this attempt.
            if (!$this->repo->transition($id, ['signing'], $attempt, 'submitting', [
                'signed_event_xml' => $signed, 'signed_event_sha256' => hash('sha256', $signed)])) {
                throw new DomainException('submission_in_progress');
            }
        };
        try {
            $out = $this->gateway->cancel($binding, $key, $reasonCode, $reason, $before);
        } catch (FiscalCredentialException $e) {
            $out = ['outcome' => 'not_sent', 'code' => $e->getMessage(), 'httpStatus' => null,
                'responseSha256' => null, 'responseBody' => null, 'signedXml' => null];
        }
        $recorded = $this->recordCancellation($row, $id, 'evi_cancel', $attempt, $out, $uid, ['signing', 'submitting'], null);
        $fresh = $this->repo->findCancellation($spaceId, $companyId, $draftId) ?? $can;
        if ($recorded === 'ok') {
            $this->publishRequestArtifact($row, $fresh, $uid);
            $eventXml = $out['eventXml'] ?? null;
            if ((string)$fresh['status'] === 'registered' && is_string($eventXml) && $eventXml !== ''
                && strlen($eventXml) <= self::XML_MAX) {
                // The registered event SEFIN returned (eventoXmlGZipB64), already checked against this key.
                try {
                    $this->storeArtifact($row, 'cancellation_event_xml', 'application/xml', $eventXml, 1, 'cancel', $uid);
                } catch (\Throwable $e) {
                    $this->logger->warning('librefinance_nfse cancellation event artifact not stored',
                        ['app' => 'librefinance_nfse', 'cancellationId' => $id, 'exception' => $e::class]);
                }
            }
        }
        return ['cancellation' => $this->presentCancellation($fresh, $environment), 'replayed' => false, 'submitted' => true,
            'recorded' => $recorded === 'ok'];
    }

    // ---------------------------------------------------------------- document consultation

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function consultDocument(array $row, string $uid): array {
        $id = (int)$row['id'];
        $observed = (int)$row['attempts'];
        $status = (string)$row['status'];
        try {
            $binding = new FiscalCredentialBinding((int)$row['space_id'], (int)$row['company_id'], (string)$row['issuer_cnpj'],
                (string)$row['environment'], 'dps-signing', (int)$row['profile_revision'], (string)$row['credential_revision']);
            $out = $this->gateway->retrieve($binding, (string)$row['dps_id']);
        } catch (FiscalCredentialException $e) {
            $out = ['outcome' => 'uncertain', 'code' => $e->getMessage(), 'receipt' => null, 'httpStatus' => null,
                'responseSha256' => null, 'responseBody' => null];
        }
        $outcome = (string)$out['outcome'];
        $note = null;
        $changed = false;
        $artifacts = [];
        $mismatch = false;
        /** @var list<array{kind:string,artifactId:int,content:string}> $newFiles */
        $newFiles = [];
        $fileFacts = [];

        if ($outcome === 'accepted' && $out['receipt'] !== null) {
            $receipt = $out['receipt'];
            $key = (string)$receipt->chaveAcesso;
            $number = (string)$receipt->nfseNumber;
            $issued = (string)$receipt->dataEmissao;
            $xml = is_string($receipt->rawXml) ? $receipt->rawXml : '';
            $identity = $xml === '' ? 0 : $this->xmlIdentity($xml, (string)$row['dps_id']);
            if ($key === '' || strlen($key) > 64 || $number === '' || strlen($number) > 32 || strlen($issued) > 64
                || strlen($xml) > self::XML_MAX) {
                $out['outcome'] = 'uncertain';
                $out['code'] = 'receipt_fields_invalid';
            } elseif ($identity < 0) {
                $out['outcome'] = 'uncertain';
                $out['code'] = 'artifact_identity_mismatch';
            } elseif ($status === 'accepted' && (string)$row['access_key'] !== $key) {
                $out['outcome'] = 'uncertain';
                $out['code'] = 'access_key_mismatch';
                $mismatch = true;
            } else {
                if ($xml !== '') {
                    $artifactId = $this->storeArtifact($row, 'nfse_xml', 'application/xml', $xml, $identity, 'consult', $uid,
                        $created);
                    $artifacts[] = $artifactId;
                    if ($created) {
                        $newFiles[] = ['kind' => 'nfse_xml', 'artifactId' => $artifactId, 'content' => $xml];
                    }
                }
                if (is_string($out['danfse'] ?? null) && $out['danfse'] !== '') {
                    $artifactId = $this->storeArtifact($row, 'danfse_pdf', 'application/pdf', $out['danfse'], $identity,
                        'consult', $uid, $created);
                    $artifacts[] = $artifactId;
                    if ($created) {
                        $newFiles[] = ['kind' => 'danfse_pdf', 'artifactId' => $artifactId, 'content' => $out['danfse']];
                    }
                }
                $fileFacts = ['issued' => $issued, 'number' => $number, 'key' => $key, 'xml' => $xml];
                if ($status !== 'accepted') {
                    $r = $this->finalizeSubmission($row, 'accepted', ['access_key' => $key, 'nfse_number' => $number,
                        'issued_at' => $issued, 'error_code' => null], $observed, self::DOC_CONSULTABLE, $out, $uid);
                    if ($r === 'stale') {
                        throw new DomainException('submission_state_changed');
                    }
                    if ($r === 'error') {
                        throw new DomainException('evidence_commit_failed');
                    }
                    $changed = true;
                } else {
                    $this->repo->event($this->eventOf($row, 'evi_consult', $observed, $out, $uid, null));
                }
            }
        } elseif ($outcome === 'accepted') {
            $out['outcome'] = 'uncertain';
            $out['code'] = 'receipt_fields_invalid';
        }
        $outcome = (string)$out['outcome'];
        if (!$changed && $artifacts === [] && $outcome !== 'accepted') {
            if ($outcome === 'absent' && $status === 'accepted') {
                // An accepted document is never reopened or discarded by an "absent" answer.
                $out['outcome'] = 'uncertain';
                $out['code'] = 'accepted_document_not_found';
                $this->repo->event($this->eventOf($row, 'evi_consult', $observed, $out, $uid, null));
            } elseif ($outcome === 'absent') {
                if ($status === 'submitting') {
                    $note = 'wire_outcome_unknown';
                    $this->repo->event($this->eventOf($row, 'evi_consult', $observed, $out, $uid, $note));
                } else {
                    $r = $this->finalizeSubmission($row, 'absent_after_consult', ['error_code' => null], $observed,
                        ['uncertain', 'absent_after_consult'], $out, $uid);
                    $this->assertRecorded($r);
                    $changed = $r === 'ok';
                }
            } elseif ($status === 'absent_after_consult') {
                // A later ambiguous answer voids the earlier absence: no retry for a DPS that may exist.
                $r = $this->finalizeSubmission($row, 'uncertain', ['error_code' => $out['code'] ?? null], $observed,
                    ['absent_after_consult'], $out, $uid);
                $this->assertRecorded($r);
                $changed = $r === 'ok';
            } else {
                $this->repo->event($this->eventOf($row, 'evi_consult', $observed, $out, $uid, null));
            }
        }
        $this->logger->info('librefinance_nfse fiscal evidence consultation', [
            'app' => 'librefinance_nfse', 'event' => 'fiscal_evidence_consult', 'uid' => $uid,
            'spaceId' => (int)$row['space_id'], 'companyId' => (int)$row['company_id'], 'submissionId' => $id,
            'outcome' => (string)$out['outcome'], 'code' => $out['code'] ?? null]);
        if ($mismatch) {
            throw new DomainException('access_key_mismatch');
        }
        $files = [];
        foreach ($newFiles as $file) {
            $files[$file['kind']] = $this->storeArtifactFile($row, $file['artifactId'], $file['kind'], $file['content'],
                $fileFacts, $uid);
        }
        $result = ['consulted' => true, 'outcome' => (string)$out['outcome'], 'code' => $out['code'] ?? null,
            'stateChanged' => $changed, 'note' => $note, 'artifactIds' => $artifacts, 'layoutFiles' => $files,
            'printableAvailable' => is_string($out['danfse'] ?? null) && $out['danfse'] !== '',
            'printableCode' => $out['danfseCode'] ?? null];
        if ($this->mail !== null && $newFiles !== [] && (string)$out['outcome'] === 'accepted') {
            // The evidence of an accepted NFS-e just became available: the optional automatic e-mail to the taker.
            $result['autoMail'] = $this->autoMail($row);
        }
        return $result;
    }

    /**
     * NfseMailService::autoSend() on the fresh submission row; whatever happens, the consultation (already
     * committed) is unaffected.
     * @param array<string,mixed> $row
     */
    private function autoMail(array $row): string {
        try {
            $fresh = $this->subs->find((int)$row['space_id'], (int)$row['company_id'], (int)$row['draft_id']) ?? $row;
            $code = $this->mail->autoSend($fresh);
            return is_string($code) ? $code : 'failed';
        } catch (\Throwable $e) {
            $this->logger->warning('librefinance_nfse automatic NFS-e e-mail failed', ['app' => 'librefinance_nfse',
                'event' => 'nfse_mail_auto', 'submissionId' => (int)$row['id'], 'exception' => $e::class]);
            return 'failed';
        }
    }

    /** @param array<string,mixed> $row */
    private function documentEvidenceComplete(array $row): bool {
        $id = (int)$row['id'];
        return $this->repo->hasArtifact($id, 'nfse_xml') && $this->repo->hasArtifact($id, 'danfse_pdf');
    }

    // ------------------------------------------------------------ cancellation consultation

    /**
     * @param array<string,mixed> $row @param array<string,mixed> $can @return array<string,mixed>
     */
    private function consultCancellation(array $row, array $can, string $uid): array {
        $id = (int)$can['id'];
        $status = (string)$can['status'];
        $observed = (int)$can['attempts'];
        $key = (string)$row['access_key'];
        if ($status === 'registered' && $this->repo->hasArtifact((int)$row['id'], 'cancellation_event_xml')) {
            // Request evidence is published whenever the cancellation is terminal, however it was confirmed.
            $this->publishRequestArtifact($row, $can, $uid);
            return ['consulted' => false];
        }
        if ($status === 'signing') {
            $out = ['outcome' => 'not_sent', 'code' => 'signing_abandoned', 'httpStatus' => null,
                'responseSha256' => null, 'responseBody' => null];
            if (time() - (int)$can['updated_at'] < self::SIGNING_FENCE_AFTER) {
                return ['consulted' => true, 'outcome' => 'uncertain', 'note' => 'submission_in_progress',
                    'stateChanged' => false];
            }
            $r = $this->recordCancellation($row, $id, 'evi_cancel_chk', $observed, $out, $uid, ['signing'], $observed + 1);
            $this->assertRecorded($r);
            return ['consulted' => true, 'outcome' => 'not_sent', 'stateChanged' => $r === 'ok', 'note' => null];
        }
        try {
            $binding = new FiscalCredentialBinding((int)$row['space_id'], (int)$row['company_id'], (string)$row['issuer_cnpj'],
                (string)$row['environment'], 'dps-signing', (int)$row['profile_revision'], (string)$row['credential_revision']);
            $out = $this->gateway->lookupCancellation($binding, $key);
        } catch (FiscalCredentialException $e) {
            $out = ['outcome' => 'uncertain', 'code' => $e->getMessage(), 'xml' => null, 'httpStatus' => null,
                'responseSha256' => null, 'responseBody' => null];
        }
        $outcome = (string)$out['outcome'];
        $note = null;
        $changed = false;
        $artifactId = null;
        if ($outcome === 'registered' && is_string($out['xml'] ?? null)) {
            if (strlen($out['xml']) > self::XML_MAX) {
                $out['outcome'] = 'uncertain';
                $out['code'] = 'receipt_fields_invalid';
                $outcome = 'uncertain';
            } else {
                $artifactId = $this->storeArtifact($row, 'cancellation_event_xml', 'application/xml', $out['xml'], 1, 'consult', $uid);
                if ($status === 'registered') {
                    $this->repo->event($this->cancelEventOf($row, 'evi_cancel_chk', $observed, $out, $uid, null));
                } else {
                    $r = $this->recordCancellation($row, $id, 'evi_cancel_chk', $observed, $out, $uid,
                        ['submitting', 'uncertain', 'absent_after_consult'], null);
                    $this->assertRecorded($r);
                    $changed = $r === 'ok';
                }
                $current = $this->repo->findCancellation((int)$row['space_id'], (int)$row['company_id'], (int)$row['draft_id']);
                if ($current !== null) {
                    $this->publishRequestArtifact($row, $current, $uid);
                }
            }
        }
        if ($outcome === 'absent') {
            if ($status === 'registered') {
                $out['outcome'] = 'uncertain';
                $out['code'] = 'registered_event_not_found';
                $this->repo->event($this->cancelEventOf($row, 'evi_cancel_chk', $observed, $out, $uid, null));
            } elseif ($status === 'submitting') {
                $note = 'wire_outcome_unknown';
                $this->repo->event($this->cancelEventOf($row, 'evi_cancel_chk', $observed, $out, $uid, $note));
            } else {
                $r = $this->recordCancellation($row, $id, 'evi_cancel_chk', $observed, $out, $uid,
                    ['uncertain', 'absent_after_consult'], null);
                $this->assertRecorded($r);
                $changed = $r === 'ok';
            }
        } elseif ($outcome === 'uncertain') {
            if ($status === 'absent_after_consult') {
                $r = $this->recordCancellation($row, $id, 'evi_cancel_chk', $observed, $out, $uid, ['absent_after_consult'], null);
                $this->assertRecorded($r);
                $changed = $r === 'ok';
            } else {
                $this->repo->event($this->cancelEventOf($row, 'evi_cancel_chk', $observed, $out, $uid, null));
            }
        }
        return ['consulted' => true, 'outcome' => (string)$out['outcome'], 'code' => $out['code'] ?? null,
            'stateChanged' => $changed, 'note' => $note, 'artifactId' => $artifactId];
    }

    // ------------------------------------------------------------------------- persistence

    /**
     * Publishes the signed request persisted in the cancellation row as an immutable artifact
     * once the cancellation is registered (idempotent per hash). Only bytes whose hash matches
     * the recorded signed-event digest are published.
     * @param array<string,mixed> $row @param array<string,mixed> $can
     */
    private function publishRequestArtifact(array $row, array $can, string $uid): void {
        $xml = $can['signed_event_xml'] ?? null;
        if ((string)$can['status'] !== 'registered' || !is_string($xml) || $xml === ''
            || hash('sha256', $xml) !== (string)($can['signed_event_sha256'] ?? '')) {
            return;
        }
        try {
            $this->storeArtifact($row, 'cancellation_request_xml', 'application/xml', $xml, 1, 'cancel', $uid);
        } catch (\Throwable $e) {
            $this->logger->warning('librefinance_nfse cancellation request artifact not stored',
                ['app' => 'librefinance_nfse', 'cancellationId' => (int)$can['id'], 'exception' => $e::class]);
        }
    }

    private function assertRecorded(string $r): void {
        if ($r === 'stale') {
            throw new DomainException('submission_state_changed');
        }
        if ($r === 'error') {
            throw new DomainException('evidence_commit_failed');
        }
    }

    /**
     * @param array<string,mixed> $row @param array<string,int|string|null> $fields
     * @param list<string> $from @param array<string,mixed> $out
     */
    private function finalizeSubmission(array $row, string $to, array $fields, int $fence, array $from, array $out,
        string $uid): string {
        try {
            $ok = $this->subs->finalize((int)$row['id'], $from, $fence, $to, $fields, null,
                $this->eventOf($row, 'evi_consult', $fence, $out, $uid, null));
        } catch (\Throwable $e) {
            $this->logger->error('librefinance_nfse evidence commit failed; state unchanged',
                ['app' => 'librefinance_nfse', 'submissionId' => (int)$row['id'], 'exception' => $e::class]);
            return 'error';
        }
        return $ok ? 'ok' : 'stale';
    }

    /**
     * @param array<string,mixed> $row @param array<string,mixed> $out @param list<string> $from
     * @return string 'ok' | 'stale' | 'error'
     */
    private function recordCancellation(array $row, int $id, string $kind, int $fence, array $out, string $uid,
        array $from, ?int $newAttempts): string {
        $outcome = (string)$out['outcome'];
        $status = match ($outcome) {
            'registered' => 'registered', 'rejected' => 'rejected', 'absent' => 'absent_after_consult',
            'not_sent' => 'not_sent', default => 'uncertain',
        };
        $fields = ['error_code' => $out['code'] ?? null];
        // A consultation never overwrites the wire evidence of the POST that was actually sent.
        if ($kind === 'evi_cancel') {
            if (($out['responseSha256'] ?? null) !== null) {
                $fields += ['http_status' => $out['httpStatus'] ?? null, 'response_sha256' => $out['responseSha256'],
                    'response_body' => $out['responseBody'] ?? null];
            }
        }
        try {
            $ok = $this->repo->finalize($id, $from, $fence, $status, $fields, $newAttempts,
                $this->cancelEventOf($row, $kind, $fence, $out, $uid, null));
        } catch (\Throwable $e) {
            $this->logger->error('librefinance_nfse cancellation evidence commit failed; state unchanged',
                ['app' => 'librefinance_nfse', 'cancellationId' => $id, 'kind' => $kind, 'exception' => $e::class]);
            return 'error';
        }
        $this->logger->info('librefinance_nfse fiscal cancellation', [
            'app' => 'librefinance_nfse', 'event' => 'fiscal_' . $kind, 'uid' => $uid,
            'environment' => (string)$row['environment'],
            'spaceId' => (int)$row['space_id'], 'companyId' => (int)$row['company_id'], 'cancellationId' => $id,
            'outcome' => $outcome, 'status' => $status, 'code' => $out['code'] ?? null, 'recorded' => $ok]);
        return $ok ? 'ok' : 'stale';
    }

    /** @param array<string,mixed> $row */
    private function storeArtifact(array $row, string $kind, string $mediaType, string $content, int $identity,
        string $source, string $uid, ?bool &$created = null): int {
        $r = $this->repo->addArtifact(['submission_id' => (int)$row['id'], 'space_id' => (int)$row['space_id'],
            'company_id' => (int)$row['company_id'], 'draft_id' => (int)$row['draft_id'], 'kind' => $kind,
            'media_type' => $mediaType, 'content' => $content, 'identity_verified' => $identity,
            'source' => $source, 'created_by' => $uid]);
        $created = (bool)($r['created'] ?? false);
        return $r['id'];
    }

    /**
     * Save one preserved document (nfse_xml / danfse_pdf artifact) in Nextcloud Files through the core
     * (opt-in, see the constructor): FinanceApi::storeModuleFile($spaceId, 'librefinance_nfse', 'nfse',
     * 'draft:<draftId>', $values, 'xml'|'pdf', $content) renders the workspace's `nfse` file layout with the
     * values (NfseFileValues), writes the file as the signed-in person and links it as evidence of the draft.
     * The outcome is recorded in lfn_artifact_files. The fiscal evidence is already preserved in the database, so
     * a file that cannot be written never fails the caller: the outcome code is returned (`skipped` while the
     * opt-in is off, `already_stored` when this artifact has its file, `file_write_in_progress` while another
     * write holds a fresh claim, `file_root_not_configured` while nobody chose the NFS-e folder, another core code
     * of FILE_ERROR_CODES, else `file_write_failed`; `file_write_uncertain` for a recorded failure that may have
     * written a file). Idempotent per artifact: a stored artifact is never written again. Once the core call
     * returned, the result is `stored` even when recording it fails (logged as `file_stored_unrecorded`).
     *
     * @param array<string,mixed> $row submission
     * @param array{issued:string,number:string,key:string,xml:string} $facts placeholder sources
     */
    private function storeArtifactFile(array $row, int $artifactId, string $kind, string $content, array $facts,
        string $uid): string {
        if (!$this->layoutFiles) {
            return 'skipped';
        }
        $ext = NfseFileValues::KINDS[$kind] ?? null;
        if ($ext === null) {
            return 'invalid_file_kind';
        }
        if (!method_exists($this->finance, self::CORE_STORE_METHOD)) {
            $this->logFile($row, 'core_file_store_unsupported');
            return 'core_file_store_unsupported';
        }
        try {
            $claim = $this->repo->claimArtifactFile(['space_id' => (int)$row['space_id'],
                'company_id' => (int)$row['company_id'], 'draft_id' => (int)$row['draft_id'],
                'submission_id' => (int)$row['id'], 'artifact_id' => $artifactId, 'kind' => $kind], $uid,
                self::PRE_WRITE_FILE_ERRORS);
            if ($claim === null) {
                return match ($this->repo->artifactFile($artifactId)['status'] ?? null) {
                    'stored' => 'already_stored',
                    'failed' => 'file_write_uncertain',
                    default => 'file_write_in_progress',
                };
            }
        } catch (\Throwable) {
            $this->logFile($row, 'file_claim_failed');
            return 'file_claim_failed';
        }
        $attempt = (int)$claim['attempts'];
        $raw = null;
        try {
            $values = NfseFileValues::of($row, $facts['issued'], $facts['number'], $facts['key'], $facts['xml'],
                $this->zone((int)$row['space_id']));
            $stored = $this->finance->{self::CORE_STORE_METHOD}((int)$row['space_id'], DraftService::MODULE,
                self::FILE_KIND, 'draft:' . (int)$row['draft_id'], $values, $ext, $content);
        } catch (DomainException $e) {
            $raw = $e->getMessage();
            $code = in_array($raw, self::FILE_ERROR_CODES, true) ? $raw : 'file_write_failed';
            return $this->failArtifactFile($row, $claim, $attempt, $code, $raw);
        } catch (\Throwable) {
            return $this->failArtifactFile($row, $claim, $attempt, 'file_write_failed', null);
        }
        // The core wrote the file: from here on nothing may record a failure (a retry would write a duplicate).
        try {
            $evidence = is_array($stored['evidence'] ?? null) ? $stored['evidence'] : [];
            $path = is_string($stored['path'] ?? null) ? $stored['path'] : '';
            $evidenceId = is_scalar($evidence['evidenceId'] ?? null) ? (string)$evidence['evidenceId'] : null;
            $recorded = $this->repo->finishArtifactFile((int)$claim['id'], $attempt, 'stored', [
                'path' => $path === '' || strlen($path) > 4000 ? null : $path,
                'file_id' => is_int($evidence['fileId'] ?? null) ? $evidence['fileId'] : null,
                'evidence_id' => $evidenceId !== null && strlen($evidenceId) <= 100 ? $evidenceId : null,
                'error_code' => null]);
        } catch (\Throwable) {
            $recorded = false;
        }
        if (!$recorded) {
            // The claim stays "writing" (or was superseded); never retaken as a failed write. Logged for operators.
            $this->logFile($row, 'file_stored_unrecorded');
        }
        return 'stored';
    }

    /**
     * Records a write that failed before or inside the core call. Only codes of PRE_WRITE_FILE_ERRORS are
     * retried automatically by the backfill; `file_write_failed` may have written a file and is not.
     * @param array<string,mixed> $row @param array<string,mixed> $claim
     */
    private function failArtifactFile(array $row, array $claim, int $attempt, string $code, ?string $raw): string {
        try {
            $this->repo->finishArtifactFile((int)$claim['id'], $attempt, 'failed', ['error_code' => $code]);
        } catch (\Throwable) {
            // The claim goes stale and may be taken over later; the code is still reported.
        }
        $this->logFile($row, $code, $raw !== $code && is_string($raw) && preg_match('/^[a-z_]{1,80}$/D', $raw) === 1
            ? $raw : null);
        return $code;
    }

    /** @param array<string,mixed> $row */
    private function logFile(array $row, string $code, ?string $coreCode = null): void {
        $this->logger->warning('librefinance_nfse artifact file not saved', ['app' => 'librefinance_nfse',
            'event' => 'fiscal_artifact_file', 'spaceId' => (int)$row['space_id'], 'submissionId' => (int)$row['id'],
            'code' => $code, 'coreCode' => $coreCode]);
    }

    /**
     * Files of a draft's artifacts written to Nextcloud. The path is shown to operators only (it may carry the
     * customer name); viewers see the status.
     * @return list<array<string,mixed>>
     */
    private function files(int $spaceId, int $companyId, int $draftId): array {
        try {
            $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
            $operator = true;
        } catch (DomainException) {
            $operator = false;
        }
        return array_map(static fn(array $f): array => ['id' => (int)$f['id'], 'artifactId' => (int)$f['artifact_id'],
            'submissionId' => (int)$f['submission_id'], 'kind' => (string)$f['kind'], 'status' => (string)$f['status'],
            'path' => $operator ? $f['path'] : null,
            'fileId' => $f['file_id'] === null ? null : (int)$f['file_id'],
            'errorCode' => $f['error_code'], 'attempts' => (int)$f['attempts'], 'updatedAt' => (int)$f['updated_at']],
            $this->repo->listArtifactFiles($spaceId, $companyId, $draftId));
    }

    /**
     * @param array<string,mixed> $row @param array<string,mixed> $out
     * @return array<string,int|string|null>
     */
    private function eventOf(array $row, string $kind, int $attempt, array $out, string $uid, ?string $note): array {
        return ['submission_id' => (int)$row['id'], 'space_id' => (int)$row['space_id'],
            'company_id' => (int)$row['company_id'], 'kind' => $kind, 'attempt' => $attempt,
            'outcome' => (string)$out['outcome'],
            'http_status' => isset($out['httpStatus']) ? (int)$out['httpStatus'] : null,
            'payload_sha256' => $out['responseSha256'] ?? null,
            'error_code' => $note ?? ($out['code'] ?? null), 'created_by' => $uid];
    }

    /**
     * @param array<string,mixed> $row @param array<string,mixed> $out
     * @return array<string,int|string|null>
     */
    private function cancelEventOf(array $row, string $kind, int $attempt, array $out, string $uid, ?string $note): array {
        return $this->eventOf($row, $kind, $attempt, $out, $uid, $note);
    }

    // ----------------------------------------------------------------------- XML identity

    /** 1: the embedded DPS id equals the reserved one; 0: not determinable; -1: another document. */
    private function xmlIdentity(string $xml, string $dpsId): int {
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = new \DOMDocument();
            if (preg_match('/<!DOCTYPE/i', $xml) === 1 || !$doc->loadXML($xml, LIBXML_NONET)
                || $doc->doctype !== null) {
                return -1;
            }
            $n = (new \DOMXPath($doc))->query('//*[local-name()="infDPS"]/@Id')->item(0);
            if ($n === null) {
                return 0;
            }
            return trim((string)$n->nodeValue) === $dpsId ? 1 : -1;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * The signed event is for exactly this key, is a cancellation, carries the tpAmb of the environment
     * (2 restricted, 1 production) and a signature.
     */
    private function eventMatches(string $signed, string $key, string $reasonCode, string $reason,
        string $environment = 'restricted'): bool {
        $tpAmb = self::TP_AMB[$environment] ?? null;
        if ($tpAmb === null) {
            return false;
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = new \DOMDocument();
            if (preg_match('/<!DOCTYPE/i', $signed) === 1 || !$doc->loadXML($signed, LIBXML_NONET)) {
                return false;
            }
            $xp = new \DOMXPath($doc);
            $ch = $xp->query('//*[local-name()="chNFSe"]')->item(0);
            $amb = $xp->query('//*[local-name()="tpAmb"]')->item(0);
            $cm = $xp->query('//*[local-name()="cMotivo"]')->item(0);
            $xm = $xp->query('//*[local-name()="xMotivo"]')->item(0);
            return $ch !== null && trim($ch->textContent) === $key
                && $cm !== null && trim($cm->textContent) === $reasonCode
                && $xm !== null && trim($xm->textContent) === $reason
                && $amb !== null && trim($amb->textContent) === $tpAmb
                && $xp->query('//*[local-name()="e101101"]')->length === 1
                && $xp->query('/*/*[local-name()="Signature"]')->length === 1;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    // ---------------------------------------------------------------------- projections

    /**
     * Safe projection: identity, hashes and receipt fields; never secrets, raw bodies or XML.
     * @param array<string,mixed> $r @return array<string,mixed>
     */
    private function presentSubmission(array $r): array {
        return [
            'id' => (int)$r['id'], 'draftId' => (int)$r['draft_id'], 'companyId' => (int)$r['company_id'],
            'status' => (string)$r['status'], 'environment' => (string)$r['environment'],
            'draftRequestHash' => (string)$r['draft_request_hash'],
            'issuerProfileRevision' => (int)$r['profile_revision'], 'credentialRevision' => (string)$r['credential_revision'],
            'dpsId' => $r['dps_id'], 'unsignedXmlSha256' => $r['unsigned_xml_sha256'],
            'signedXmlSha256' => $r['signed_xml_sha256'], 'certificateFingerprint' => $r['certificate_fingerprint'],
            'responseSha256' => $r['response_sha256'], 'accessKey' => $r['access_key'],
            'nfseNumber' => $r['nfse_number'], 'issuedAt' => $r['issued_at'], 'errorCode' => $r['error_code'],
            'sefinErrors' => SefinErrors::forStatus((string)$r['status'], $r['response_body'] ?? null),
            'attempts' => (int)$r['attempts'],
            'consultationRequired' => in_array((string)$r['status'], FiscalSubmissionService::AMBIGUOUS, true),
            'createdAt' => (int)$r['created_at'], 'updatedAt' => (int)$r['updated_at'],
        ];
    }

    /** @param array<string,mixed> $a @return array<string,mixed> */
    private function presentArtifact(array $a): array {
        return ['id' => (int)$a['id'], 'submissionId' => (int)$a['submission_id'], 'kind' => (string)$a['kind'],
            'mediaType' => (string)$a['media_type'], 'sha256' => (string)$a['sha256'],
            'sizeBytes' => (int)$a['size_bytes'], 'identityVerified' => (int)$a['identity_verified'] === 1,
            'source' => (string)$a['source'], 'createdAt' => (int)$a['created_at']];
    }

    /** @param array<string,mixed> $c @return array<string,mixed> */
    private function presentCancellation(array $c, string $environment): array {
        $status = (string)$c['status'];
        return ['id' => (int)$c['id'], 'submissionId' => (int)$c['submission_id'], 'status' => $status,
            'accessKey' => (string)$c['access_key'], 'eventType' => FiscalEvidenceGateway::CANCEL_EVENT_TYPE,
            'eventSequence' => (int)$c['event_sequence'], 'reasonCode' => (string)$c['reason_code'],
            'attempts' => (int)$c['attempts'], 'signedEventSha256' => $c['signed_event_sha256'],
            'httpStatus' => $c['http_status'] === null ? null : (int)$c['http_status'],
            'responseSha256' => $c['response_sha256'], 'errorCode' => $c['error_code'],
            'sefinErrors' => SefinErrors::forStatus($status, $c['response_body'] ?? null),
            'reasonText' => (string)$c['reason_text'],
            'consultationRequired' => in_array($status, self::CANCEL_AMBIGUOUS, true),
            // A definitive rejection can be retried (same request) or re-keyed with a corrected reason.
            'retryAllowed' => in_array($status, self::CANCEL_RETRYABLE, true),
            'environment' => $environment, 'restrictedOnly' => $environment === 'restricted',
            // A cancellation event never confers fiscal validity of its own.
            'productionFiscalValidity' => false, 'authorizationStatus' => null,
            'createdAt' => (int)$c['created_at'], 'updatedAt' => (int)$c['updated_at']];
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if (!$uid) {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }
}
