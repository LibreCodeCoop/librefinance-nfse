<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Submission of a prepared DPS to the SEFIN environment of the issuer profile:
 * produção restrita (tpAmb 2, no fiscal validity) or produção (tpAmb 1). Each
 * environment has its own trusted, server-owned opt-in, default OFF; production
 * additionally requires an explicit production authorization in every request.
 * Nothing here asserts official schema compatibility: an "accepted" status
 * records that the environment's gateway returned a complete receipt.
 *
 * Order of effects: core authorization and company/CNPJ binding -> explicit
 * request authorization, environment of the profile and its opt-in -> offline
 * validation (no writes) -> durable
 * reservation of the DPS identity -> credential lookup -> signing (evidence
 * persisted) -> network. Unknown outcomes stay "uncertain"; a POST is never
 * repeated automatically and any further attempt requires a prior consultation
 * by DPS identity that found the DPS absent.
 */
final class FiscalSubmissionService {
    public const ENVIRONMENTS = ['restricted', 'production'];
    /** environment => tpAmb of the DPS and of its events */
    public const TP_AMB = ['restricted' => '2', 'production' => '1'];
    /** Statuses from which an explicit operator submit may proceed. */
    public const SUBMITTABLE = ['reserved', 'not_sent', 'absent_after_consult'];
    /** Statuses whose real outcome is unknown: only consultation may resolve them. */
    public const AMBIGUOUS = ['signing', 'submitting', 'uncertain'];
    public const CONSULTABLE = ['signing', 'submitting', 'uncertain', 'absent_after_consult'];
    /** Age after which a signing row (no possible wire activity yet) may be fenced away. */
    public const SIGNING_FENCE_AFTER = 300;
    /** Numbering synchronization stops after this many consecutive free numbers... */
    public const NUMBERING_WINDOW = 20;
    /** ...or after this many lookups. */
    public const NUMBERING_MAX_PROBES = 200;

    public function __construct(private FinanceApi $finance, private IssuerProfileService $profiles,
        private DpsPreparationService $preparation, private FiscalSubmissionRepository $repo,
        private FiscalSubmissionGateway $gateway, private IUserSession $session,
        private LoggerInterface $logger) {}

    /**
     * @param string $environment environment the caller expects ('' = the profile's); it must
     *        match the issuer profile, which is the only source of the environment
     * @param mixed $productionAuthorized literal true required (in addition to $authorized) when
     *        the environment is production
     * @param ?string $requiredEnvironment set by an environment-specific route (submit-restricted)
     * @param array<string,mixed> $facts
     * @return array<string,mixed>
     */
    public function submit(int $spaceId, int $companyId, int $draftId, string $issuerCnpj, string $environment,
        mixed $authorized, string $expectedRequestHash, int $expectedProfileRevision, string $fiscalDate,
        array $facts, mixed $productionAuthorized = null, ?string $requiredEnvironment = null): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $cnpj = (string)preg_replace('/\D+/', '', $issuerCnpj);
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId, $cnpj);
        $uid = $this->uid();
        // Request-shape gates first (they reveal nothing and precede any credential or wire use).
        if ($requiredEnvironment !== null && $environment !== $requiredEnvironment) {
            throw new DomainException($requiredEnvironment . '_environment_required');
        }
        if ($environment !== '' && !in_array($environment, self::ENVIRONMENTS, true)) {
            throw new DomainException('environment_invalid');
        }
        // Literal JSON boolean true only: no truthy strings, numbers, null or absence.
        if ($authorized !== true) {
            throw new DomainException('explicit_authorization_required');
        }
        // The environment is a fact of the issuer profile (revisioned), never of the request.
        $current = $this->profiles->get($spaceId, $companyId, $cnpj)['profile'];
        $env = $current === null ? ($environment !== '' ? $environment : IssuerProfileService::DEFAULT_ENVIRONMENT)
            : (string)$current['environment'];
        if ($requiredEnvironment !== null && $env !== $requiredEnvironment) {
            throw new DomainException($requiredEnvironment . '_environment_required');
        }
        if ($environment !== '' && $environment !== $env) {
            throw new DomainException('environment_profile_mismatch');
        }
        if ($env === 'production' && $productionAuthorized !== true) {
            // A production submission (a write) needs BOTH the server opt-in and this explicit request flag.
            throw new DomainException('production_authorization_required');
        }
        if (!$this->gateway->enabled($env)) {
            throw new DomainException($env . '_submission_disabled');
        }
        $release = DpsPreparationService::ENVIRONMENTS[$env][1];
        $serie = $current === null ? FiscalSubmissionRepository::DEFAULT_SERIE : (string)$current['dpsSeries'];

        $existing = $expectedRequestHash === '' ? null
            : $this->repo->find($spaceId, $companyId, $draftId, $expectedRequestHash);
        if ($existing !== null) {
            if ((string)$existing['environment'] !== $env) {
                // One submission per immutable draft revision: never reuse it in another environment.
                throw new DomainException('submission_environment_mismatch');
            }
            $status = (string)$existing['status'];
            if (in_array($status, self::AMBIGUOUS, true)) {
                throw new DomainException('consultation_required');
            }
            if (!in_array($status, self::SUBMITTABLE, true)) {
                // accepted / rejected: terminal for this immutable draft revision.
                return ['submission' => $this->present($existing), 'replayed' => true, 'submitted' => false];
            }
        }

        // Offline validation first: no reservation, credential or network on failure.
        [$pre] = $this->preparation->prepareForSubmission($spaceId, $companyId, $draftId, $cnpj,
            $expectedRequestHash, $expectedProfileRevision, $env, $release, $fiscalDate, $facts);
        if (($pre['prepared'] ?? false) !== true) {
            return $pre + ['submitted' => false];
        }
        $profile = $this->profiles->get($spaceId, $companyId, $cnpj)['profile'];
        if ($profile === null || (int)$profile['revision'] !== $expectedProfileRevision
            || (string)$profile['environment'] !== $env || (string)$profile['dpsSeries'] !== $serie) {
            throw new DomainException('stale_profile_revision');
        }
        try {
            // The credential is bound to the profile's environment (the resolver compares it).
            $binding = FiscalCredentialBinding::fromReference((string)$profile['credentialRef'], $spaceId,
                $companyId, $cnpj, $env, 'dps-signing', (int)$profile['revision']);
        } catch (FiscalCredentialException $e) {
            return ['prepared' => false, 'submitted' => false, 'error' => $e->getMessage(),
                'codes' => [$e->getMessage()], 'authorizationStatus' => null, 'emissionAvailable' => false];
        }

        $row = $existing ?? $this->repo->reserve($spaceId, $companyId, $draftId, $expectedRequestHash,
            (int)$profile['revision'], $binding->credentialRevision, $cnpj, $env, $release, $uid, $serie);
        $id = (int)$row['id'];
        if ((int)$row['profile_revision'] !== (int)$profile['revision']
            || (string)$row['credential_revision'] !== $binding->credentialRevision
            || (string)$row['environment'] !== $env || (string)$row['dps_serie'] !== $serie) {
            throw new DomainException('stale_profile_revision');
        }
        if (!in_array((string)$row['status'], self::SUBMITTABLE, true)) {
            throw new DomainException('submission_in_progress');
        }

        [$final, $dps] = $this->preparation->prepareForSubmission($spaceId, $companyId, $draftId, $cnpj,
            $expectedRequestHash, $expectedProfileRevision, $env, $release, $fiscalDate, $facts,
            (string)$row['dps_number']);
        if (($final['prepared'] ?? false) !== true || $dps === null) {
            return $final + ['submitted' => false];
        }
        $dpsId = $this->dpsId((string)$final['xml']);
        if ($dpsId === null) {
            throw new DomainException('dps_identity_unavailable');
        }
        if ($row['dps_id'] === null) {
            $this->repo->bindDpsIdentity($id, $dpsId, (string)$final['xmlSha256']);
        } elseif ((string)$row['dps_id'] !== $dpsId) {
            throw new DomainException('dps_identity_mismatch');
        }
        $prepared = (string)$final['xml'];

        // Fenced claim: only the observer of exactly this status/attempt proceeds, and the
        // wire can only be reached through the fenced signing -> submitting transition below.
        // The unsigned hash always describes the payload of THIS attempt (a retry with changed
        // facts replaces it atomically with the claim), so it is never paired with another payload.
        $observed = (int)$row['attempts'];
        $attempt = $observed + 1;
        if (!$this->repo->transition($id, self::SUBMITTABLE, $observed, 'signing',
            ['error_code' => null, 'unsigned_xml_sha256' => (string)$final['xmlSha256']], $attempt)) {
            throw new DomainException('submission_in_progress');
        }

        $tpAmb = '<tpAmb>' . self::TP_AMB[$env] . '</tpAmb>';
        $before = function (string $signed) use ($id, $dpsId, $attempt, $prepared, $tpAmb): void {
            if ($this->dpsId($signed) !== $dpsId || !str_contains($signed, $tpAmb)
                || !$this->sameDocumentWithoutSignature($signed, $prepared)) {
                // Not the validated, hashed document: nothing is persisted as sent, no wire.
                throw new DomainException('dps_identity_mismatch');
            }
            // Evidence first, wire second, fenced by this attempt: a superseded claimant
            // (its signing row was fenced away) fails here and never reaches the wire.
            if (!$this->repo->transition($id, ['signing'], $attempt, 'submitting', [
                'signed_xml' => $signed, 'signed_xml_sha256' => hash('sha256', $signed)])) {
                throw new DomainException('submission_in_progress');
            }
        };
        try {
            $out = $this->gateway->submit($binding, $dps, $before, $prepared);
        } catch (FiscalCredentialException $e) {
            $out = ['outcome' => 'not_sent', 'code' => $e->getMessage(), 'receipt' => null, 'httpStatus' => null,
                'responseSha256' => null, 'responseBody' => null, 'signedXml' => null, 'fingerprint' => null];
        }
        $recorded = $this->record($row, $id, 'submit', $attempt, $out, $uid, ['signing', 'submitting'], null);
        $numbering = null;
        if ((string)$out['outcome'] === 'rejected' && str_contains((string)($out['responseBody'] ?? ''), '"E0014"')) {
            // SEFIN already holds this series and number (sent from elsewhere): learn the used
            // numbers now so the next draft does not collide again. Read-only, best effort.
            try {
                $numbering = $this->syncWith($binding, $cnpj, (string)$profile['municipalityCode'], $uid, $serie);
            } catch (\Throwable $e) {
                $this->logger->warning('librefinance_nfse numbering sync after E0014 failed',
                    ['app' => 'librefinance_nfse', 'submissionId' => $id, 'exception' => $e::class]);
            }
        }
        $row = $this->repo->find($spaceId, $companyId, $draftId, $expectedRequestHash) ?? $row;
        return ['submission' => $this->present($row), 'replayed' => false, 'submitted' => true,
            'recorded' => $recorded === 'ok', 'numbering' => $numbering];
    }

    /**
     * Next DPS number of the issuer in the environment and series of its profile (defaults:
     * restricted, 00001, while no profile exists).
     * @return array<string,mixed>
     */
    public function numbering(int $spaceId, int $companyId, string $issuerCnpj): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $cnpj = (string)preg_replace('/\D+/', '', $issuerCnpj);
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId, $cnpj);
        [$env, $serie] = $this->numberingScope($spaceId, $companyId, $cnpj);
        return ['environment' => $env, 'serie' => $serie,
            'nextNumber' => $this->repo->nextNumber($env, $cnpj, $serie),
            'restrictedSubmissionEnabled' => $this->gateway->enabled('restricted'),
            'productionSubmissionEnabled' => $this->gateway->enabled('production'),
            'submissionEnabled' => $this->gateway->enabled($env)];
    }

    /** @return array{0:string,1:string} environment and series of the issuer profile */
    private function numberingScope(int $spaceId, int $companyId, string $cnpj): array {
        $profile = $this->profiles->get($spaceId, $companyId, $cnpj)['profile'];
        return $profile === null
            ? [IssuerProfileService::DEFAULT_ENVIRONMENT, FiscalSubmissionRepository::DEFAULT_SERIE]
            : [(string)$profile['environment'], (string)$profile['dpsSeries']];
    }

    /**
     * Records the last DPS number the issuer already issued elsewhere (e.g. a previous
     * system); the next number becomes the following one unless this installation already
     * reserved higher numbers. No wire.
     * @return array<string,mixed>
     */
    public function setLastIssuedNumber(int $spaceId, int $companyId, string $issuerCnpj, mixed $lastIssued): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $cnpj = (string)preg_replace('/\D+/', '', $issuerCnpj);
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId, $cnpj);
        $uid = $this->uid();
        if (!is_int($lastIssued)) {
            throw new DomainException('last_issued_number_invalid');
        }
        [$env, $serie] = $this->numberingScope($spaceId, $companyId, $cnpj);
        $this->repo->setLastIssued($env, $cnpj, $lastIssued, $serie);
        $this->logger->info('librefinance_nfse last issued DPS number set', [
            'app' => 'librefinance_nfse', 'event' => 'fiscal_numbering_manual', 'uid' => $uid,
            'spaceId' => $spaceId, 'companyId' => $companyId, 'environment' => $env, 'serie' => $serie,
            'lastIssued' => $lastIssued]);
        return $this->numbering($spaceId, $companyId, $cnpj);
    }

    /**
     * Synchronizes the issuer's DPS numbering with SEFIN: looks up, by DPS identity and
     * read-only, the numbers from the next local one on, and moves the next number past
     * the highest one SEFIN already holds. Never sends a DPS.
     * @return array<string,mixed>
     */
    public function syncNumbering(int $spaceId, int $companyId, string $issuerCnpj): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $cnpj = (string)preg_replace('/\D+/', '', $issuerCnpj);
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId, $cnpj);
        $uid = $this->uid();
        $profile = $this->profiles->get($spaceId, $companyId, $cnpj)['profile'];
        $env = $profile === null ? IssuerProfileService::DEFAULT_ENVIRONMENT : (string)$profile['environment'];
        if (!$this->gateway->enabled($env)) {
            throw new DomainException($env . '_submission_disabled');
        }
        if ($profile === null) {
            throw new DomainException('issuer_profile_missing');
        }
        $binding = FiscalCredentialBinding::fromReference((string)$profile['credentialRef'], $spaceId,
            $companyId, $cnpj, $env, 'dps-signing', (int)$profile['revision']);
        return $this->syncWith($binding, $cnpj, (string)$profile['municipalityCode'], $uid, (string)$profile['dpsSeries']);
    }

    /** Read-only lookups in the binding's environment, for the profile's series. @return array<string,mixed> */
    private function syncWith(FiscalCredentialBinding $binding, string $cnpj, string $municipality, string $uid,
        string $serie): array {
        if (preg_match('/^\d{7}$/D', $municipality) !== 1) {
            throw new DomainException('issuer_profile_missing');
        }
        if (!FiscalSubmissionRepository::validSerie($serie)) {
            throw new DomainException('dps_series_invalid');
        }
        $env = $binding->environment;
        $start = $this->repo->nextNumber($env, $cnpj, $serie);
        $idFor = static fn(int $n): string => 'DPS' . $municipality . '2' . $cnpj . $serie
            . str_pad((string)$n, 15, '0', STR_PAD_LEFT);
        try {
            $out = $this->gateway->probeUsedNumbers($binding, $idFor, $start, self::NUMBERING_WINDOW,
                self::NUMBERING_MAX_PROBES);
        } catch (FiscalCredentialException $e) {
            $out = ['outcome' => 'uncertain', 'code' => $e->getMessage(), 'highestUsed' => null, 'checked' => 0];
        }
        $highest = is_int($out['highestUsed'] ?? null) ? $out['highestUsed'] : null;
        if ($highest !== null) {
            // Only numbers SEFIN confirmed as used move the floor, even after a partial scan.
            $this->repo->raiseSyncedFloor($env, $cnpj, $highest + 1, $serie);
        }
        $next = $this->repo->nextNumber($env, $cnpj, $serie);
        $this->logger->info('librefinance_nfse DPS numbering synchronized', [
            'app' => 'librefinance_nfse', 'event' => 'fiscal_numbering_sync', 'uid' => $uid,
            'spaceId' => $binding->spaceId, 'companyId' => $binding->companyId, 'environment' => $env, 'serie' => $serie,
            'start' => $start,
            'highestUsed' => $highest, 'next' => $next, 'checked' => (int)($out['checked'] ?? 0),
            'code' => $out['code'] ?? null,
        ]);
        return ['environment' => $env, 'serie' => $serie,
            'previousNextNumber' => $start, 'nextNumber' => $next, 'highestUsed' => $highest,
            'checked' => (int)($out['checked'] ?? 0), 'complete' => ($out['outcome'] ?? null) === 'ok',
            'code' => $out['code'] ?? null];
    }

    /** @return array<string,mixed> */
    public function status(int $spaceId, int $companyId, int $draftId): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE);
        $draft = $this->repo->draft($spaceId, $companyId, $draftId);
        if ($draft === null) {
            throw new DomainException('draft_not_found');
        }
        // Read-only projection for viewers: company resolution is an operator capability
        // in the core API, so identity is bound by the (space, company, draft) scoped
        // lookups above and below instead; a foreign company or draft yields draft_not_found.
        $row = $this->repo->find($spaceId, $companyId, $draftId);
        return ['submission' => $row === null ? null : $this->present($row),
            'restrictedSubmissionEnabled' => $this->gateway->enabled('restricted'),
            'productionSubmissionEnabled' => $this->gateway->enabled('production')];
    }

    /**
     * Recovery by DPS identity, bounded by what the durable state can prove.
     *  - signing: no byte can have reached the wire (the only path to the wire is the
     *    fenced signing -> submitting transition). A row older than SIGNING_FENCE_AFTER
     *    seconds is fenced to not_sent with the attempt moved forward, so the old worker
     *    fails its own transition and never sends. This does not rely on the clock for
     *    safety, only to avoid aborting a healthy attempt.
     *  - submitting: the request may be on the wire, may be paused or may have completed.
     *    Absence is NEVER enough to reopen it; only an authoritative receipt resolves it.
     *    Otherwise it stays unresolved (note wire_outcome_unknown) for out-of-band review.
     *  - uncertain / absent_after_consult: the owner finished; a definitive "absent" for the
     *    same DPS identity allows an explicit, fenced retry.
     * Every write is fenced by the attempt and status observed.
     * @return array<string,mixed>
     */
    public function consult(int $spaceId, int $companyId, int $draftId): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $draft = $this->repo->draft($spaceId, $companyId, $draftId);
        if ($draft === null) {
            throw new DomainException('draft_not_found');
        }
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId, (string)$draft['issuer_cnpj']);
        $uid = $this->uid();
        $row = $this->repo->find($spaceId, $companyId, $draftId);
        // Consultation happens in the environment the submission was reserved for.
        $env = $row === null ? IssuerProfileService::DEFAULT_ENVIRONMENT : (string)$row['environment'];
        if (!$this->gateway->enabled($env)) {
            throw new DomainException($env . '_submission_disabled');
        }
        if ($row === null) {
            throw new DomainException('submission_not_found');
        }
        $status = (string)$row['status'];
        if (!in_array($status, self::CONSULTABLE, true) || $row['dps_id'] === null) {
            throw new DomainException('consultation_not_applicable');
        }
        $id = (int)$row['id'];
        $observed = (int)$row['attempts'];
        $note = null;
        $result = null;
        if ($status === 'signing') {
            $out = ['outcome' => 'not_sent', 'code' => 'signing_abandoned', 'receipt' => null, 'httpStatus' => null,
                'responseSha256' => null, 'responseBody' => null];
            if (time() - (int)$row['updated_at'] < self::SIGNING_FENCE_AFTER) {
                $note = 'submission_in_progress';
            } else {
                $result = $this->record($row, $id, 'consult', $observed, $out, $uid, ['signing'], $observed + 1);
            }
        } else {
            // The immutable binding stored at reservation, never the latest profile.
            try {
                $binding = new FiscalCredentialBinding($spaceId, $companyId, (string)$row['issuer_cnpj'],
                    $env, 'dps-signing', (int)$row['profile_revision'], (string)$row['credential_revision']);
                $out = $this->gateway->consult($binding, (string)$row['dps_id']);
            } catch (FiscalCredentialException $e) {
                $out = ['outcome' => 'uncertain', 'code' => $e->getMessage(), 'receipt' => null, 'httpStatus' => null,
                    'responseSha256' => null, 'responseBody' => null];
            }
            if ((string)$out['outcome'] === 'accepted') {
                // Positive authoritative receipt resolves any in-flight or ambiguous state.
                $result = $this->record($row, $id, 'consult', $observed, $out, $uid, self::CONSULTABLE, null);
            } elseif ((string)$out['outcome'] === 'uncertain' && $status === 'absent_after_consult') {
                // A later consultation hit something ambiguous (e.g. the DPS exists but its receipt
                // does not match): the earlier absence is void. Leave the retryable statuses so no
                // POST can follow for a DPS that may exist; a new definitive absence is required.
                $result = $this->record($row, $id, 'consult', $observed, $out, $uid, ['absent_after_consult'], null);
            } elseif ((string)$out['outcome'] === 'absent') {
                if ($status === 'submitting') {
                    $note = 'wire_outcome_unknown';
                } else {
                    $result = $this->record($row, $id, 'consult', $observed, $out, $uid,
                        ['uncertain', 'absent_after_consult'], null);
                }
            }
        }
        if ($result === null) {
            // No state change: keep only the evidence of what was observed.
            try {
                $this->repo->event($this->eventOf($row, 'consult', $observed, $out, $uid, $note));
            } catch (\Throwable $e) {
                $this->logger->warning('librefinance_nfse consult evidence not stored',
                    ['app' => 'librefinance_nfse', 'submissionId' => $id, 'exception' => $e::class]);
            }
        } elseif ($result === 'stale') {
            throw new DomainException('submission_state_changed');
        } elseif ($result === 'error') {
            throw new DomainException('evidence_commit_failed');
        }
        return ['submission' => $this->present($this->repo->find($spaceId, $companyId, $draftId) ?? $row),
            'consulted' => true, 'stateChanged' => $result === 'ok', 'note' => $note,
            'unresolved' => $status === 'submitting' && $result !== 'ok'];
    }

    /**
     * Fenced state change plus its evidence event in one short local transaction.
     * @param array<string,mixed> $row @param array<string,mixed> $out @param list<string> $from
     * @return string 'ok' | 'stale' (fence lost, nothing written) | 'error' (rolled back)
     */
    private function record(array $row, int $id, string $kind, int $fence, array $out, string $uid, array $from,
        ?int $newAttempts): string {
        $outcome = (string)$out['outcome'];
        $status = match ($outcome) {
            'accepted' => 'accepted', 'rejected' => 'rejected', 'absent' => 'absent_after_consult',
            'not_sent' => 'not_sent', default => 'uncertain',
        };
        $fields = ['error_code' => $out['code'] ?? null];
        // A consultation only overwrites the wire evidence of the submit when it is authoritative.
        if ($kind === 'submit' || $outcome === 'accepted') {
            $fields += ['http_status' => $out['httpStatus'] ?? null, 'response_sha256' => $out['responseSha256'] ?? null,
                'response_body' => $out['responseBody'] ?? null];
            if (($fields['response_sha256'] ?? null) === null) {
                unset($fields['http_status'], $fields['response_sha256'], $fields['response_body']);
            }
        }
        if (is_string($out['fingerprint'] ?? null)) {
            $fields['certificate_fingerprint'] = $out['fingerprint'];
        }
        $receipt = $out['receipt'] ?? null;
        if ($outcome === 'accepted') {
            if ($receipt === null) {
                return 'error';
            }
            $key = (string)$receipt->chaveAcesso;
            $number = (string)$receipt->nfseNumber;
            $issued = (string)$receipt->dataEmissao;
            if ($key === '' || strlen($key) > 64 || $number === '' || strlen($number) > 32 || strlen($issued) > 64) {
                // A receipt that does not fit the stored evidence is ambiguous, not a failure to
                // persist: keep the wire evidence, store none of the invalid fields, stay recoverable.
                $outcome = 'uncertain';
                $status = 'uncertain';
                $out['outcome'] = 'uncertain';
                $out['code'] = 'receipt_fields_invalid';
                $fields['error_code'] = 'receipt_fields_invalid';
            } else {
                $fields['access_key'] = $key;
                $fields['nfse_number'] = $number;
                $fields['issued_at'] = $issued;
                $fields['error_code'] = null;
            }
        }
        try {
            $ok = $this->repo->finalize($id, $from, $fence, $status, $fields, $newAttempts,
                $this->eventOf($row, $kind, $fence, $out, $uid, null));
        } catch (\Throwable $e) {
            $this->logger->error('librefinance_nfse submission evidence commit failed; state unchanged',
                ['app' => 'librefinance_nfse', 'submissionId' => $id, 'kind' => $kind, 'exception' => $e::class]);
            return 'error';
        }
        $this->logger->info('librefinance_nfse fiscal submission', [
            'app' => 'librefinance_nfse', 'event' => 'fiscal_submission_' . $kind, 'uid' => $uid,
            'environment' => (string)$row['environment'],
            'spaceId' => (int)$row['space_id'], 'companyId' => (int)$row['company_id'], 'submissionId' => $id,
            'outcome' => $outcome, 'status' => $status, 'code' => $out['code'] ?? null, 'recorded' => $ok,
        ]);
        return $ok ? 'ok' : 'stale';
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
     * True when the signed document equals the prepared one once the enveloped Signature is
     * removed (canonical form), i.e. what is about to be sent is what was validated and hashed.
     */
    private function sameDocumentWithoutSignature(string $signed, string $prepared): bool {
        $previous = libxml_use_internal_errors(true);
        try {
            $a = new \DOMDocument();
            $b = new \DOMDocument();
            $a->preserveWhiteSpace = false;
            $b->preserveWhiteSpace = false;
            if (preg_match('/<!DOCTYPE/i', $signed . $prepared) === 1
                || !$a->loadXML($signed, LIBXML_NONET) || !$b->loadXML($prepared, LIBXML_NONET)) {
                return false;
            }
            $xp = new \DOMXPath($a);
            foreach (iterator_to_array($xp->query('/*/*[local-name()="Signature"]')) as $sig) {
                $sig->parentNode?->removeChild($sig);
            }
            return $a->C14N() === $b->C14N();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function dpsId(string $xml): ?string {
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = new \DOMDocument();
            if (preg_match('/<!DOCTYPE/i', $xml) === 1 || !$doc->loadXML($xml, LIBXML_NONET)) {
                return null;
            }
            $n = (new \DOMXPath($doc))->query('//*[local-name()="infDPS"]/@Id')->item(0);
            $id = $n === null ? '' : trim($n->nodeValue ?? '');
            return preg_match('/^DPS[0-9A-Za-z]{1,57}$/D', $id) === 1 ? $id : null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Safe projection: hashes, identity and receipt fields; never secrets, never
     * the raw upstream body or signed XML (kept as durable evidence server-side).
     * @param array<string,mixed> $r @return array<string,mixed>
     */
    private function present(array $r): array {
        $status = (string)$r['status'];
        return [
            'id' => (int)$r['id'], 'draftId' => (int)$r['draft_id'], 'companyId' => (int)$r['company_id'],
            'status' => $status, 'environment' => (string)$r['environment'],
            'schemaRelease' => (string)$r['schema_release'], 'attempts' => (int)$r['attempts'],
            'draftRequestHash' => (string)$r['draft_request_hash'],
            'issuerProfileRevision' => (int)$r['profile_revision'],
            'credentialRevision' => (string)$r['credential_revision'],
            'dpsSerie' => (string)$r['dps_serie'], 'dpsNumber' => (int)$r['dps_number'],
            'dpsId' => $r['dps_id'], 'unsignedXmlSha256' => $r['unsigned_xml_sha256'],
            'signedXmlSha256' => $r['signed_xml_sha256'], 'certificateFingerprint' => $r['certificate_fingerprint'],
            'httpStatus' => $r['http_status'] === null ? null : (int)$r['http_status'],
            'responseSha256' => $r['response_sha256'], 'accessKey' => $r['access_key'],
            'nfseNumber' => $r['nfse_number'], 'issuedAt' => $r['issued_at'], 'errorCode' => $r['error_code'],
            // SEFIN's own error codes (E0234...) of the stored answer, safe subset (SefinErrors).
            'sefinErrors' => SefinErrors::forStatus($status, $r['response_body'] ?? null),
            'consultationRequired' => in_array($status, self::AMBIGUOUS, true),
            'retryAllowed' => in_array($status, self::SUBMITTABLE, true),
            // Derived from the environment: only an accepted production document has fiscal validity.
            'restrictedOnly' => (string)$r['environment'] === 'restricted',
            'productionFiscalValidity' => (string)$r['environment'] === 'production' && $status === 'accepted',
            'officialSchemaVerified' => false, 'authorizationStatus' => null,
            'createdAt' => (int)$r['created_at'], 'updatedAt' => (int)$r['updated_at'],
        ];
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if (!$uid) {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }
}
