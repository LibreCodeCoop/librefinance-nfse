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
 * Company-scoped, append-only issuer profile revisions and an OFFLINE
 * readiness evaluation. Readiness never contacts any fiscal service, never
 * asserts official schema compatibility and never yields an authorization
 * status. Fiscal regime facts must be supplied explicitly; none is inferred
 * or defaulted (a missing special regime is NOT the official code 0).
 *
 * Value domains mirror the enumerations observed in the pinned public
 * nfse-php (8c221f6) and akaunting-nfse (2b3993e) sources; they are not
 * independently verified against the current official XSD/annexes.
 */
final class IssuerProfileService {
    /** 3: adds the fiscal environment and the DPS series to the revisioned facts. */
    public const SCHEMA_VERSION = 3;
    /** SEFIN environments: produção restrita (tpAmb 2) and produção (tpAmb 1). */
    public const ENVIRONMENTS = ['restricted', 'production'];
    public const DEFAULT_ENVIRONMENT = 'restricted';
    public const DEFAULT_DPS_SERIES = '00001';
    /** opSimpNac: 1 not optant, 2 MEI, 3 ME/EPP */
    public const SIMPLES_OPTIONS = ['1', '2', '3'];
    /** regApTribSN, required only when opSimpNac = 3 */
    public const SIMPLES_APURATIONS = ['1', '2', '3'];
    /** regEspTrib */
    public const SPECIAL_REGIMES = ['0', '1', '2', '3', '4', '5', '6', '9'];
    /** tribISSQN: 1 taxable, 2 immunity, 3 export, 4 non-incidence */
    public const ISSQN_TAXATIONS = ['1', '2', '3', '4'];
    /**
     * Unresolved by design: the reference is a non-secret binding label only.
     * Nextcloud's ICredentialsManager is keyed by user id and identifier, so it
     * defines no space/company authority; no resolver is claimed or called.
     */
    public const EMISSION_BLOCKERS = ['credential_binding_unresolved', 'official_schema_unverified',
        'municipality_catalog_unverified', 'service_catalog_unverified'];
    private const CREDENTIAL_REF = '/^nc-secret:([1-9][0-9]{0,9}):([1-9][0-9]{0,9}):([A-Za-z0-9_.-]{8,64})$/D';

    public function __construct(private FinanceApi $finance, private IDBConnection $db,
        private IUserSession $session) {}

    /**
     * The core public API can only resolve a company together with its CNPJ, so
     * reads require the caller-selected CNPJ and fail closed (company_not_found /
     * issuer_company_mismatch) for unknown, inactive or cross-space companies.
     */
    private function resolveCompany(int $spaceId, int $companyId, string $issuerCnpj): void {
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId,
            (string)preg_replace('/\D+/', '', $issuerCnpj));
    }

    /** @return array<string,mixed> */
    public function get(int $spaceId, int $companyId, string $issuerCnpj): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE);
        $this->resolveCompany($spaceId, $companyId, $issuerCnpj);
        $row = $this->latest($spaceId, $companyId);
        return ['profile' => $row === null ? null : $this->present($row), 'emissionAvailable' => false];
    }

    /** @return array<string,mixed> */
    public function readiness(int $spaceId, int $companyId, string $issuerCnpj): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE);
        $this->resolveCompany($spaceId, $companyId, $issuerCnpj);
        $row = $this->latest($spaceId, $companyId);
        $codes = [];
        if ($row === null) {
            $codes[] = 'issuer_profile_missing';
        } else {
            $facts = [
                'cnpj' => (string)$row['issuer_cnpj'], 'municipality' => (string)$row['municipality_code'],
                'service' => (string)$row['service_code'], 'registration' => $row['municipal_registration'],
                'simples' => (string)$row['simples_option'],
                'apuration' => $row['simples_apuration'] === null ? null : (string)$row['simples_apuration'],
                'special' => (string)$row['special_regime'], 'issqn' => (string)$row['issqn_taxation'],
                'credential' => (string)$row['credential_ref'],
                'environment' => self::rowEnvironment($row), 'series' => self::rowSeries($row),
            ];
            $codes = array_merge($this->formatProblems($spaceId, $companyId, $facts),
                $this->semanticProblems($facts));
            try {
                $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId, $facts['cnpj']);
            } catch (DomainException $e) {
                if (in_array($e->getMessage(), ['company_not_found', 'issuer_company_mismatch', 'invalid_company_issuer'], true)) {
                    $codes[] = $e->getMessage();
                } else {
                    throw $e;
                }
            }
        }
        $codes = array_values(array_unique($codes));
        return [
            'companyId' => $companyId,
            'revision' => $row === null ? null : (int)$row['revision'],
            // Local facts only: present, well formed and mutually consistent.
            'profileComplete' => $codes === [],
            'codes' => $codes,
            // Permanent blockers in this slice, independent of the facts above.
            'emissionBlockers' => self::EMISSION_BLOCKERS,
            'eligibleToEmit' => false,
            'officialSchemaVerified' => false,
            'authorizationStatus' => null,
            'emissionAvailable' => false,
        ];
    }

    /**
     * @param ?string $environment 'restricted' | 'production'; null keeps the latest revision's
     *   environment (restricted when the company has no revision yet)
     * @param ?string $dpsSeries 1..5 digits, 1..49999, stored zero-padded; null keeps the latest
     *   revision's series (00001 when the company has no revision yet); '' means 00001
     * @return array<string,mixed>
     */
    public function save(int $spaceId, int $companyId, string $issuerCnpj, string $municipalityCode,
        string $serviceCode, string $simplesOption, ?string $simplesApuration, string $specialRegime,
        string $issqnTaxation, string $credentialRef, ?string $municipalRegistration = null,
        ?string $environment = null, ?string $dpsSeries = null): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $norm = static function (?string $v): ?string {
            $v = $v === null ? null : trim($v);
            return $v === '' ? null : $v;
        };
        if ($environment === null || $dpsSeries === null) {
            // Absent fields keep what the company's latest revision has, so a client that does
            // not send them never moves a production profile back to the defaults.
            $previous = $this->latest($spaceId, $companyId);
            if ($previous !== null) {
                $environment ??= self::rowEnvironment($previous);
                $dpsSeries ??= self::rowSeries($previous);
            }
        }
        $facts = [
            'cnpj' => (string)preg_replace('/\D+/', '', $issuerCnpj),
            'municipality' => $municipalityCode,
            'service' => trim($serviceCode),
            'registration' => $norm($municipalRegistration),
            'simples' => trim($simplesOption),
            'apuration' => $norm($simplesApuration),
            'special' => trim($specialRegime),
            'issqn' => trim($issqnTaxation),
            'credential' => trim($credentialRef),
            'environment' => $environment ?? self::DEFAULT_ENVIRONMENT,
            'series' => self::normalizeSeries($dpsSeries),
        ];
        $problems = $this->formatProblems($spaceId, $companyId, $facts);
        if ($problems !== []) {
            throw new DomainException($problems[0]);
        }
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId, $facts['cnpj']);

        $hash = self::hashOf(self::SCHEMA_VERSION, $facts);
        $this->db->beginTransaction();
        try {
            $latest = $this->latest($spaceId, $companyId);
            if ($latest !== null && ($latest['profile_hash'] === $hash
                || ((int)$latest['schema_version'] < self::SCHEMA_VERSION
                    && $facts['environment'] === self::DEFAULT_ENVIRONMENT && $facts['series'] === self::DEFAULT_DPS_SERIES
                    && $latest['profile_hash'] === self::hashOf((int)$latest['schema_version'], $facts)))) {
                // Also an unchanged revision stored before environment/series existed (they read as the defaults).
                $this->db->commit();
                return ['revision' => (int)$latest['revision'], 'replayed' => true, 'emissionAvailable' => false];
            }
            $revision = $latest === null ? 1 : (int)$latest['revision'] + 1;
            $q = $this->db->getQueryBuilder();
            $s = IQueryBuilder::PARAM_STR;
            $i = IQueryBuilder::PARAM_INT;
            $values = [
                'space_id' => [$spaceId, $i], 'company_id' => [$companyId, $i],
                'revision' => [$revision, $i], 'schema_version' => [self::SCHEMA_VERSION, $i],
                'profile_hash' => [$hash, $s], 'issuer_cnpj' => [$facts['cnpj'], $s],
                'municipality_code' => [$facts['municipality'], $s], 'service_code' => [$facts['service'], $s],
                'municipal_registration' => [$facts['registration'], $facts['registration'] === null ? IQueryBuilder::PARAM_NULL : $s],
                'simples_option' => [$facts['simples'], $s],
                'simples_apuration' => [$facts['apuration'], $facts['apuration'] === null ? IQueryBuilder::PARAM_NULL : $s],
                'special_regime' => [$facts['special'], $s], 'issqn_taxation' => [$facts['issqn'], $s],
                'credential_ref' => [$facts['credential'], $s],
                'environment' => [$facts['environment'], $s], 'dps_series' => [$facts['series'], $s],
                'created_by' => [$this->uid(), $s], 'created_at' => [time(), $i],
            ];
            $params = [];
            foreach ($values as $field => [$value, $type]) {
                $params[$field] = $q->createNamedParameter($value, $type);
            }
            $q->insert('lfn_issuer_profiles')->values($params)->executeStatement();
            $this->db->commit();
            return ['revision' => $revision, 'replayed' => false, 'emissionAvailable' => false];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof \OCP\DB\Exception
                && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('revision_conflict', previous: $e);
            }
            throw $e;
        }
    }

    /**
     * Canonical revision hash. Schema 2 revisions predate environment and series, so their
     * hash is reproduced without them (replay of an unchanged legacy revision).
     * @param array<string,mixed> $f
     */
    private static function hashOf(int $schemaVersion, array $f): string {
        $values = [$schemaVersion, $f['cnpj'], $f['municipality'], $f['service'], $f['registration'], $f['simples'],
            $f['apuration'], $f['special'], $f['issqn'], $f['credential']];
        if ($schemaVersion >= 3) {
            $values[] = $f['environment'];
            $values[] = $f['series'];
        }
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    /** '' / null -> default; 1..5 digits -> zero-padded; anything else is kept as is (and refused). */
    private static function normalizeSeries(?string $series): string {
        $series = $series === null ? '' : trim($series);
        if ($series === '') {
            return self::DEFAULT_DPS_SERIES;
        }
        return preg_match('/^[0-9]{1,5}$/D', $series) === 1 ? str_pad($series, 5, '0', STR_PAD_LEFT) : $series;
    }

    /** @param array<string,mixed> $row */
    private static function rowEnvironment(array $row): string {
        $v = $row['environment'] ?? null;
        return is_string($v) && $v !== '' ? $v : self::DEFAULT_ENVIRONMENT;
    }

    /** @param array<string,mixed> $row */
    private static function rowSeries(array $row): string {
        $v = $row['dps_series'] ?? null;
        return is_string($v) && $v !== '' ? $v : self::DEFAULT_DPS_SERIES;
    }

    /** @param array<string,mixed> $f @return list<string> */
    private function formatProblems(int $spaceId, int $companyId, array $f): array {
        $codes = [];
        if (!in_array($f['environment'], self::ENVIRONMENTS, true)) {
            $codes[] = 'environment_invalid';
        }
        if (!FiscalSubmissionRepository::validSerie((string)$f['series'])) {
            $codes[] = 'dps_series_invalid';
        }
        if (!DraftService::validCnpj((string)$f['cnpj'])) {
            $codes[] = 'invalid_cnpj';
        }
        if (!preg_match('/^[1-9][0-9]{6}$/D', (string)$f['municipality'])) {
            $codes[] = 'invalid_municipality_code';
        }
        if (!preg_match('/^[0-9.]{1,15}$/D', (string)$f['service'])) {
            $codes[] = 'invalid_service_code';
        }
        if ($f['registration'] !== null && !preg_match('/^[A-Za-z0-9.\/-]{1,15}$/D', (string)$f['registration'])) {
            $codes[] = 'invalid_municipal_registration';
        }
        if ($f['simples'] === '') {
            $codes[] = 'simples_option_missing';
        } elseif (!in_array($f['simples'], self::SIMPLES_OPTIONS, true)) {
            $codes[] = 'invalid_simples_option';
        } elseif ($f['simples'] === '3' && $f['apuration'] === null) {
            $codes[] = 'simples_apuration_missing';
        }
        if ($f['apuration'] !== null && (!in_array($f['apuration'], self::SIMPLES_APURATIONS, true)
            || $f['simples'] !== '3')) {
            $codes[] = 'invalid_simples_apuration';
        }
        if ($f['special'] === '') {
            $codes[] = 'special_regime_missing';
        } elseif (!in_array($f['special'], self::SPECIAL_REGIMES, true)) {
            $codes[] = 'invalid_special_regime';
        }
        if ($f['issqn'] === '') {
            $codes[] = 'issqn_taxation_missing';
        } elseif (!in_array($f['issqn'], self::ISSQN_TAXATIONS, true)) {
            $codes[] = 'invalid_issqn_taxation';
        }
        $ref = (string)$f['credential'];
        if ($ref === '') {
            $codes[] = 'credential_reference_missing';
        } elseif (!preg_match(self::CREDENTIAL_REF, $ref, $m)) {
            $codes[] = 'invalid_credential_reference';
        } elseif ((int)$m[1] !== $spaceId || (int)$m[2] !== $companyId) {
            $codes[] = 'credential_scope_mismatch';
        }
        return $codes;
    }

    /**
     * Blocking combination rules adapted from the pinned akaunting-nfse
     * SpecialTaxRegimePolicy; municipal eligibility stays unverified.
     * @param array<string,mixed> $f @return list<string>
     */
    private function semanticProblems(array $f): array {
        $codes = [];
        if (in_array($f['issqn'], ['2', '3', '4'], true)) {
            // Conditional immunity/export/non-incidence details are not modelled yet.
            $codes[] = 'issqn_details_unsupported';
        }
        if ($f['special'] !== '0' && in_array($f['special'], self::SPECIAL_REGIMES, true)) {
            if ($f['issqn'] !== '1' || $f['simples'] === '2'
                || ($f['simples'] === '3' && $f['apuration'] === '1')) {
                $codes[] = 'special_regime_requires_none';
            }
        }
        return $codes;
    }

    /** @return array<string,mixed>|null */
    private function latest(int $spaceId, int $companyId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfn_issuer_profiles')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
            ->orderBy('revision', 'DESC')->setMaxResults(1);
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function present(array $row): array {
        return [
            'companyId' => (int)$row['company_id'],
            'revision' => (int)$row['revision'],
            'schemaVersion' => (int)$row['schema_version'],
            'issuerCnpj' => $row['issuer_cnpj'],
            'municipalityCode' => $row['municipality_code'],
            'serviceCode' => $row['service_code'],
            'municipalRegistration' => $row['municipal_registration'],
            'simplesOption' => $row['simples_option'],
            'simplesApuration' => $row['simples_apuration'],
            'specialRegime' => $row['special_regime'],
            'issqnTaxation' => $row['issqn_taxation'],
            'credentialRef' => $row['credential_ref'],
            'environment' => self::rowEnvironment($row),
            'dpsSeries' => self::rowSeries($row),
            'createdAt' => (int)$row['created_at'],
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
