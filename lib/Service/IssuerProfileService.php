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
    /**
     * 3: adds the fiscal environment and the DPS series to the revisioned facts.
     * 4: adds the per-company fiscal settings of the akaunting-nfse company profile (provider
     *    contact and establishment, ISSQN details, emission policy, PIS/COFINS, IBS/CBS).
     * 5: adds the default service classification of the company (cTribNac, cTribMun, NBS, ISS rate),
     *    used when a draft's facts omit them (akaunting-nfse item fiscal profile defaults).
     */
    public const SCHEMA_VERSION = 5;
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
    /** tpRetISSQN: 1 not withheld, 2 withheld by the taker, 3 withheld by the intermediary */
    public const ISS_RETENTION_TYPES = ['1', '2', '3'];
    /** tpImunidade, required when tribISSQN = 2 */
    public const ISSQN_IMMUNITY_TYPES = ['1', '2', '3', '4', '5'];
    /** tpSusp (exigibilidade suspensa), only when tribISSQN = 1 */
    public const ISSQN_SUSPENSION_TYPES = ['1', '2'];
    /** akaunting-nfse emission policy; emit_on_send is stored only (no behaviour in this slice). */
    public const EMISSION_POLICIES = ['manual', 'emit_on_send'];
    public const DEFAULT_EMISSION_POLICY = 'manual';
    /** TSTipoCST of the pinned DPS XSDs (1.01 and 1.02): the PIS/COFINS CST codes, two digits. */
    public const PISCOFINS_CSTS = ['00', '01', '02', '03', '04', '05', '06', '07', '08', '09',
        '49', '50', '51', '52', '53', '54', '55', '56', '60', '61', '62', '63', '64', '65', '66', '67',
        '70', '71', '72', '73', '74', '75', '98', '99'];
    /**
     * TSTipoRetPISCofins of the pinned DPS XSDs; the enumeration and its meaning are identical in
     * 1.01 (tiposSimples_v1.01.xsd, TSTipoRetPISCofins) and 1.02 (tiposSimples_v1.02.xsd):
     * 0 PIS/COFINS/CSLL not withheld; 1 PIS/COFINS withheld; 2 PIS/COFINS not withheld;
     * 3 PIS/COFINS/CSLL withheld; 4 PIS/COFINS withheld, CSLL not; 5 PIS withheld, COFINS/CSLL not;
     * 6 COFINS withheld, PIS/CSLL not; 7 PIS not withheld, COFINS/CSLL withheld;
     * 8 PIS/COFINS not withheld, CSLL withheld; 9 COFINS not withheld, PIS/CSLL withheld.
     * The company value is the default: the DPS carries the code matching the draft's actual
     * withholding (DpsPreparationService::pisCofinsRetentionCode()).
     */
    public const PISCOFINS_RETENTION_TYPES = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
    /** Schema 5 settings (default service classification); a schema 4 revision reads them as null. */
    public const FISCAL_FIELDS_V5 = ['defaultNationalTaxCode', 'defaultMunicipalTaxCode', 'defaultNbs',
        'defaultIssRate'];
    /** Akaunting's provider phone rule (SettingsController::updateFiscal). */
    private const PHONE = '/^[+()0-9 .-]{1,25}$/D';
    /**
     * Schema 4 string settings: request key => column. In a save, an absent (or null) key keeps
     * the latest revision's value and '' clears it; older revisions read them as null.
     */
    public const FISCAL_FIELDS = [
        'uf' => 'uf', 'municipalityName' => 'municipality_name',
        'providerPhone' => 'provider_phone', 'providerEmail' => 'provider_email',
        'issRetentionType' => 'iss_retention_type', 'issqnImmunityType' => 'issqn_immunity_type',
        'issqnResultCountry' => 'issqn_result_country', 'issqnSuspensionType' => 'issqn_suspension_type',
        'issqnSuspensionProcess' => 'issqn_suspension_process', 'emissionPolicy' => 'emission_policy',
        'pisCofinsCst' => 'piscofins_cst', 'pisCofinsRetentionType' => 'piscofins_retention',
        'ibsCbsIndFinal' => 'ibscbs_ind_final', 'ibsCbsOperationIndicator' => 'ibscbs_op_indicator',
        'ibsCbsIndDest' => 'ibscbs_ind_dest', 'ibsCbsCst' => 'ibscbs_cst',
        'ibsCbsClassification' => 'ibscbs_class_trib',
        'defaultNationalTaxCode' => 'default_ctrib_nac', 'defaultMunicipalTaxCode' => 'default_ctrib_mun',
        'defaultNbs' => 'default_nbs', 'defaultIssRate' => 'default_iss_rate',
    ];
    /** Schema 4 boolean settings (JSON true/false only): request key => column. */
    public const FISCAL_FLAGS = ['ibsCbsEnabled' => 'ibscbs_enabled',
        'providerEstablishmentConfirmed' => 'est_confirmed'];
    /** Error code stem of each setting (a malformed value is refused with "<stem>_invalid"). */
    private const STEMS = [
        'uf' => 'uf', 'municipalityName' => 'municipality_name', 'providerPhone' => 'provider_phone',
        'providerEmail' => 'provider_email', 'issRetentionType' => 'iss_retention_type',
        'issqnImmunityType' => 'issqn_immunity_type', 'issqnResultCountry' => 'issqn_result_country',
        'issqnSuspensionType' => 'issqn_suspension_type', 'issqnSuspensionProcess' => 'issqn_suspension_process',
        'emissionPolicy' => 'emission_policy', 'pisCofinsCst' => 'piscofins_cst',
        'pisCofinsRetentionType' => 'piscofins_retention_type', 'ibsCbsIndFinal' => 'ibscbs_ind_final',
        'ibsCbsOperationIndicator' => 'ibscbs_operation_indicator', 'ibsCbsIndDest' => 'ibscbs_ind_dest',
        'ibsCbsCst' => 'ibscbs_cst', 'ibsCbsClassification' => 'ibscbs_classification',
        'ibsCbsEnabled' => 'ibscbs_enabled', 'providerEstablishmentConfirmed' => 'establishment_confirmation',
        'defaultNationalTaxCode' => 'default_national_tax_code', 'defaultMunicipalTaxCode' => 'default_municipal_tax_code',
        'defaultNbs' => 'default_nbs', 'defaultIssRate' => 'default_iss_rate',
    ];
    /** IBGE code of each UF: the first two digits of the codes of its municipalities. */
    public const UF_IBGE_PREFIXES = ['RO' => '11', 'AC' => '12', 'AM' => '13', 'RR' => '14', 'PA' => '15',
        'AP' => '16', 'TO' => '17', 'MA' => '21', 'PI' => '22', 'CE' => '23', 'RN' => '24', 'PB' => '25',
        'PE' => '26', 'AL' => '27', 'SE' => '28', 'BA' => '29', 'MG' => '31', 'ES' => '32', 'RJ' => '33',
        'SP' => '35', 'PR' => '41', 'SC' => '42', 'RS' => '43', 'MS' => '50', 'MT' => '51', 'GO' => '52',
        'DF' => '53'];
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
                'fiscal' => self::rowFiscal($row),
            ];
            $codes = array_merge($this->formatProblems($spaceId, $companyId, $facts),
                $this->semanticProblems($facts), self::fiscalProblems($facts['fiscal'], $facts['issqn']));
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
     * @param array<string,mixed> $fiscal raw schema 4 settings keyed as FISCAL_FIELDS / FISCAL_FLAGS;
     *   an absent or null key keeps the latest revision's value, '' clears a string setting
     * @return array<string,mixed>
     */
    public function save(int $spaceId, int $companyId, string $issuerCnpj, string $municipalityCode,
        string $serviceCode, string $simplesOption, ?string $simplesApuration, string $specialRegime,
        string $issqnTaxation, string $credentialRef, ?string $municipalRegistration = null,
        ?string $environment = null, ?string $dpsSeries = null, array $fiscal = []): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $uid = $this->uid();
        $norm = static function (?string $v): ?string {
            $v = $v === null ? null : trim($v);
            return $v === '' ? null : $v;
        };
        // Absent fields keep what the company's latest revision has, so a client that does
        // not send them never moves a production profile back to the defaults.
        $previous = $this->latest($spaceId, $companyId);
        if ($previous !== null) {
            $environment ??= self::rowEnvironment($previous);
            $dpsSeries ??= self::rowSeries($previous);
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
        [$facts['fiscal'], $problems] = self::resolveFiscal($fiscal, $previous, $facts['issqn'], $facts['cnpj'],
            $facts['municipality']);
        if ($problems !== []) {
            throw new DomainException($problems[0]);
        }
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId, $facts['cnpj']);
        $establishment = self::establishment($facts['fiscal'], $previous, $facts['cnpj'], $facts['municipality'],
            $uid);

        $hash = self::hashOf(self::SCHEMA_VERSION, $facts);
        $this->db->beginTransaction();
        try {
            $latest = $this->latest($spaceId, $companyId);
            if ($latest !== null && ($latest['profile_hash'] === $hash
                || ((int)$latest['schema_version'] < self::SCHEMA_VERSION
                    && self::neutralAfter((int)$latest['schema_version'], $facts)
                    && $latest['profile_hash'] === self::hashOf((int)$latest['schema_version'], $facts)))) {
                // Also an unchanged revision stored before newer facts existed (they read as neutral).
                $this->db->commit();
                return ['revision' => (int)$latest['revision'], 'replayed' => true, 'emissionAvailable' => false];
            }
            if ($latest !== null && ($previous === null || (int)$latest['revision'] !== (int)$previous['revision'])) {
                // Inherited values and the establishment binding were derived from another revision.
                throw new DomainException('revision_conflict');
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
                'created_by' => [$uid, $s], 'created_at' => [time(), $i],
            ];
            foreach (self::FISCAL_FIELDS as $key => $column) {
                $value = $facts['fiscal'][$key];
                $values[$column] = [$value, $value === null ? IQueryBuilder::PARAM_NULL : $s];
            }
            $values['ibscbs_enabled'] = [$facts['fiscal']['ibsCbsEnabled'] ? 1 : 0, $i];
            foreach ($establishment as $column => $value) {
                $values[$column] = [$value, $value === null ? IQueryBuilder::PARAM_NULL
                    : (is_int($value) ? $i : $s)];
            }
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
     * Canonical revision hash. Schema 2 revisions predate environment and series, schema 3
     * revisions the fiscal settings, so their hash is reproduced without them (replay of an
     * unchanged legacy revision). The establishment confirmation enters as its flag only: its
     * CNPJ and municipality are those of the revision, its author and time are evidence.
     * @param array<string,mixed> $f
     */
    private static function hashOf(int $schemaVersion, array $f): string {
        $values = [$schemaVersion, $f['cnpj'], $f['municipality'], $f['service'], $f['registration'], $f['simples'],
            $f['apuration'], $f['special'], $f['issqn'], $f['credential']];
        if ($schemaVersion >= 3) {
            $values[] = $f['environment'];
            $values[] = $f['series'];
        }
        if ($schemaVersion >= 4) {
            foreach (array_keys(self::FISCAL_FIELDS) as $key) {
                if (!in_array($key, self::FISCAL_FIELDS_V5, true)) {
                    $values[] = $f['fiscal'][$key];
                }
            }
            foreach (array_keys(self::FISCAL_FLAGS) as $key) {
                $values[] = (bool)$f['fiscal'][$key];
            }
        }
        if ($schemaVersion >= 5) {
            foreach (self::FISCAL_FIELDS_V5 as $key) {
                $values[] = $f['fiscal'][$key];
            }
        }
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    /**
     * Whether the facts a revision of $schemaVersion could not hold are at the values such a
     * revision reads as today (so an unchanged re-save replays it).
     * @param array<string,mixed> $f
     */
    private static function neutralAfter(int $schemaVersion, array $f): bool {
        if ($schemaVersion < 3 && ($f['environment'] !== self::DEFAULT_ENVIRONMENT
            || $f['series'] !== self::DEFAULT_DPS_SERIES)) {
            return false;
        }
        if ($schemaVersion < 5) {
            foreach (self::FISCAL_FIELDS_V5 as $key) {
                if ($f['fiscal'][$key] !== null) {
                    return false;
                }
            }
        }
        return $schemaVersion >= 4 || $f['fiscal'] === self::rowFiscal([]);
    }

    /**
     * Schema 4 settings of a stored revision; older revisions read as neutral values.
     * @param array<string,mixed> $row @return array<string,mixed>
     */
    private static function rowFiscal(array $row): array {
        $out = [];
        foreach (self::FISCAL_FIELDS as $key => $column) {
            $v = $row[$column] ?? null;
            $out[$key] = is_string($v) && $v !== '' ? $v : null;
        }
        $out['emissionPolicy'] ??= self::DEFAULT_EMISSION_POLICY;
        foreach (self::FISCAL_FLAGS as $key => $column) {
            $out[$key] = (int)($row[$column] ?? 0) === 1;
        }
        return $out;
    }

    /**
     * Merges the request's schema 4 settings over the latest revision's and applies the
     * akaunting-nfse rules (SettingsController::updateFiscal/updateFederal, CompanyProfileController):
     * a SUPPLIED value is always format-checked and the suspension may only be supplied for
     * tribISSQN 1 (prohibited_unless); then the dependent ISSQN details are cleared exactly as
     * Akaunting does (country unless 3, immunity unless 2, suspension unless 1) and every IBS/CBS
     * detail is nulled while IBS/CBS is disabled. Required: immunity for 2, country for 3, the
     * process number with a suspension type (and, stricter than Akaunting's form, a type with a
     * process number), and cIndOp/indDest/CST/cClassTrib when IBS/CBS is enabled.
     * @param array<string,mixed> $input @param array<string,mixed>|null $previous
     * @return array{0:array<string,mixed>,1:list<string>}
     */
    private static function resolveFiscal(array $input, ?array $previous, string $issqn, string $cnpj,
        string $municipality): array {
        $base = self::rowFiscal($previous ?? []);
        $f = $base;
        $codes = [];
        $supplied = [];
        foreach (array_keys(self::FISCAL_FIELDS) as $key) {
            if (!array_key_exists($key, $input) || $input[$key] === null) {
                continue;
            }
            $supplied[$key] = true;
            if (!is_string($input[$key])) {
                $codes[] = self::STEMS[$key] . '_invalid';
                continue;
            }
            $v = trim($input[$key]);
            $f[$key] = $v === '' ? ($key === 'emissionPolicy' ? self::DEFAULT_EMISSION_POLICY : null) : $v;
        }
        foreach (array_keys(self::FISCAL_FLAGS) as $key) {
            if (!array_key_exists($key, $input) || $input[$key] === null) {
                continue;
            }
            $supplied[$key] = true;
            if (!is_bool($input[$key])) {
                $codes[] = self::STEMS[$key] . '_invalid';
                continue;
            }
            $f[$key] = $input[$key];
        }
        if ($codes !== []) {
            return [$f, $codes];
        }
        foreach (['uf', 'issqnResultCountry'] as $key) {
            $f[$key] = $f[$key] === null ? null : strtoupper($f[$key]);
        }
        // The CST is stored left-padded to the two digits of TSTipoCST ('1' -> '01').
        if ($f['pisCofinsCst'] !== null && preg_match('/^[0-9]$/D', $f['pisCofinsCst']) === 1) {
            $f['pisCofinsCst'] = '0' . $f['pisCofinsCst'];
        }
        $checks = [
            'uf' => static fn(string $v): bool => isset(self::UF_IBGE_PREFIXES[$v]),
            'municipalityName' => static fn(string $v): bool => mb_strlen($v) <= 255,
            'providerPhone' => static fn(string $v): bool => preg_match(self::PHONE, $v) === 1
                // TSTelefone of the pinned XSD: 6 to 20 digits once the punctuation is removed.
                && preg_match('/^[0-9]{6,20}$/D', (string)preg_replace('/\D+/', '', $v)) === 1,
            // TSEmail of the pinned XSD allows 80 characters (Akaunting: 255).
            'providerEmail' => static fn(string $v): bool => mb_strlen($v) <= 80
                && filter_var($v, FILTER_VALIDATE_EMAIL) !== false,
            'issRetentionType' => static fn(string $v): bool => in_array($v, self::ISS_RETENTION_TYPES, true),
            'issqnImmunityType' => static fn(string $v): bool => in_array($v, self::ISSQN_IMMUNITY_TYPES, true),
            'issqnResultCountry' => static fn(string $v): bool => preg_match('/^[A-Z]{2}$/D', $v) === 1 && $v !== 'BR',
            'issqnSuspensionType' => static fn(string $v): bool => in_array($v, self::ISSQN_SUSPENSION_TYPES, true),
            'issqnSuspensionProcess' => static fn(string $v): bool => preg_match('/^[0-9]{30}$/D', $v) === 1,
            'emissionPolicy' => static fn(string $v): bool => in_array($v, self::EMISSION_POLICIES, true),
            // Akaunting accepts any digits; here the CST must be a TSTipoCST code and the retention
            // type a TSTipoRetPISCofins code of the pinned XSDs.
            'pisCofinsCst' => static fn(string $v): bool => in_array($v, self::PISCOFINS_CSTS, true),
            'pisCofinsRetentionType' => static fn(string $v): bool
                => in_array($v, self::PISCOFINS_RETENTION_TYPES, true),
            'ibsCbsIndFinal' => static fn(string $v): bool => in_array($v, ['0', '1'], true),
            'ibsCbsOperationIndicator' => static fn(string $v): bool => preg_match('/^[0-9]{6}$/D', $v) === 1,
            // TSRTCIndDest of both XSDs: 0 or 1 (1 is refused below: the dest group is not built).
            'ibsCbsIndDest' => static fn(string $v): bool => in_array($v, ['0', '1'], true),
            'ibsCbsCst' => static fn(string $v): bool => preg_match('/^[0-9]{3}$/D', $v) === 1,
            'ibsCbsClassification' => static fn(string $v): bool => preg_match('/^[0-9]{6}$/D', $v) === 1,
            // Default service classification, validated like the draft facts (DpsPreparationService).
            'defaultNationalTaxCode' => static fn(string $v): bool => preg_match('/^[0-9]{6}$/D', $v) === 1,
            'defaultMunicipalTaxCode' => static fn(string $v): bool => preg_match('/^[0-9A-Za-z.]{1,3}$/D', $v) === 1,
            'defaultNbs' => static fn(string $v): bool => preg_match('/^[0-9]{9}$/D', $v) === 1,
            'defaultIssRate' => static fn(string $v): bool
                => preg_match('/^(?:0|[1-9][0-9]?)(?:\.[0-9]{2})?$/D', $v) === 1,
        ];
        foreach ($checks as $key => $valid) {
            if ($f[$key] !== null && !$valid($f[$key])) {
                $codes[] = self::STEMS[$key] . '_invalid';
            }
        }
        if ($codes !== []) {
            return [$f, $codes];
        }
        // The UF must be the one of the municipality: its IBGE code starts with the UF's code.
        if ($f['uf'] !== null && preg_match('/^[0-9]{7}$/D', $municipality) === 1
            && substr($municipality, 0, 2) !== self::UF_IBGE_PREFIXES[$f['uf']]) {
            return [$f, ['uf_municipality_mismatch']];
        }
        if ($issqn !== '1' && ((isset($supplied['issqnSuspensionType']) && $f['issqnSuspensionType'] !== null)
            || (isset($supplied['issqnSuspensionProcess']) && $f['issqnSuspensionProcess'] !== null))) {
            return [$f, ['issqn_suspension_not_allowed']];
        }
        // Clearing of the dependent ISSQN details (also of values inherited from the latest revision).
        if ($issqn !== '3') {
            $f['issqnResultCountry'] = null;
        }
        if ($issqn !== '2') {
            $f['issqnImmunityType'] = null;
        }
        if ($issqn !== '1') {
            $f['issqnSuspensionType'] = null;
            $f['issqnSuspensionProcess'] = null;
        }
        if (!$f['ibsCbsEnabled']) {
            foreach (['ibsCbsIndFinal', 'ibsCbsOperationIndicator', 'ibsCbsIndDest', 'ibsCbsCst',
                'ibsCbsClassification'] as $key) {
                $f[$key] = null;
            }
        }
        $codes = self::fiscalProblems($f, $issqn);
        // The confirmation is bound to the CNPJ and municipality: changing either one invalidates
        // it, even when the request still asks for it (akaunting-nfse updateFiscal).
        $identityChanged = $previous !== null && ((string)$previous['issuer_cnpj'] !== $cnpj
            || (string)$previous['municipality_code'] !== $municipality);
        if ($identityChanged || preg_match('/^[0-9]{7}$/D', $municipality) !== 1) {
            $f['providerEstablishmentConfirmed'] = false;
        }
        return [$f, $codes];
    }

    /**
     * Cross-field rules on resolved (or stored) schema 4 settings; also used by readiness.
     * @param array<string,mixed> $f @return list<string>
     */
    private static function fiscalProblems(array $f, string $issqn): array {
        $codes = [];
        if ($issqn === '2' && $f['issqnImmunityType'] === null) {
            $codes[] = 'issqn_immunity_type_missing';
        }
        if ($issqn === '3' && $f['issqnResultCountry'] === null) {
            $codes[] = 'issqn_result_country_missing';
        }
        if ($issqn === '1') {
            if ($f['issqnSuspensionType'] !== null && $f['issqnSuspensionProcess'] === null) {
                $codes[] = 'issqn_suspension_process_missing';
            }
            if ($f['issqnSuspensionProcess'] !== null && $f['issqnSuspensionType'] === null) {
                $codes[] = 'issqn_suspension_type_missing';
            }
        }
        if ($f['ibsCbsEnabled']) {
            foreach (['ibsCbsOperationIndicator' => 'ibscbs_operation_indicator', 'ibsCbsIndDest' => 'ibscbs_ind_dest',
                'ibsCbsCst' => 'ibscbs_cst', 'ibsCbsClassification' => 'ibscbs_classification'] as $key => $stem) {
                if ($f[$key] === null) {
                    $codes[] = $stem . '_missing';
                }
            }
            if ($f['ibsCbsIndDest'] === '1') {
                // indDest 1 needs the dest group (another recipient), which is not built.
                $codes[] = 'ibscbs_ind_dest_unsupported';
            }
        }
        return $codes;
    }

    /**
     * Establishment evidence columns of the new revision: who confirmed and when. A confirmation
     * that is still valid (same CNPJ and municipality) keeps its original author and time; a new
     * one records the authenticated operator now; an unconfirmed revision stores none.
     * @param array<string,mixed> $f @param array<string,mixed>|null $previous
     * @return array<string,int|string|null>
     */
    private static function establishment(array $f, ?array $previous, string $cnpj, string $municipality,
        string $uid): array {
        if (!$f['providerEstablishmentConfirmed']) {
            return ['est_confirmed' => 0, 'est_confirmed_cnpj' => null, 'est_confirmed_municipality' => null,
                'est_confirmed_by' => null, 'est_confirmed_at' => null];
        }
        $kept = $previous !== null && (int)($previous['est_confirmed'] ?? 0) === 1
            && (string)($previous['est_confirmed_cnpj'] ?? '') === $cnpj
            && (string)($previous['est_confirmed_municipality'] ?? '') === $municipality
            && (string)($previous['est_confirmed_by'] ?? '') !== '' && (int)($previous['est_confirmed_at'] ?? 0) > 0;
        return ['est_confirmed' => 1, 'est_confirmed_cnpj' => $cnpj, 'est_confirmed_municipality' => $municipality,
            'est_confirmed_by' => $kept ? (string)$previous['est_confirmed_by'] : $uid,
            'est_confirmed_at' => $kept ? (int)$previous['est_confirmed_at'] : time()];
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
        ] + self::rowFiscal($row) + [
            'providerEstablishment' => (int)($row['est_confirmed'] ?? 0) === 1 ? [
                'confirmed' => true, 'issuerCnpj' => $row['est_confirmed_cnpj'],
                'municipalityCode' => $row['est_confirmed_municipality'],
                'confirmedBy' => $row['est_confirmed_by'], 'confirmedAt' => (int)$row['est_confirmed_at'],
            ] : ['confirmed' => false, 'issuerCnpj' => null, 'municipalityCode' => null,
                'confirmedBy' => null, 'confirmedAt' => null],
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
