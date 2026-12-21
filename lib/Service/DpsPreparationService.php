<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use DomainException;
use LibreCodeCoop\NfsePHP\Config\EnvironmentConfig;
use LibreCodeCoop\NfsePHP\Dto\DpsData;
use LibreCodeCoop\NfsePHP\Dto\SubstitutionData;
use LibreCodeCoop\NfsePHP\Xml\DpsSchemaValidator;
use LibreCodeCoop\NfsePHP\Xml\XmlBuilder;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * OFFLINE, read-only DPS preparation. It never writes a record, reserves a DPS
 * number, signs, reads credentials, contacts SEFIN/ADN or yields an
 * authorization status. The XML is built and validated by nfse-php against its
 * pinned XSDs; that is NOT evidence of official schema compatibility.
 * No tax or recipient fact is inferred: every one must be supplied explicitly.
 * Company settings of the issuer profile (provider contact, ISSQN details, tpRetISSQN,
 * PIS/COFINS, IBS/CBS when enabled) take precedence over request facts.
 * Approximate taxes (totTrib): explicit request facts are used as given; when the request omits
 * them, the company's approximate tax source governing the national service code, Simples option
 * and competence is used (ApproximateTaxSourceService); with neither, nothing is filled in.
 * Service classification: nationalTaxCode, municipalTaxCode, nbs and issRate come from the request
 * facts; a fact that is absent (or null) takes the issuer profile default (schema 5), validated alike.
 * Optional fact federalWithheld {irrf, csll, cp, pis, cofins} fills vRetIRRF, vRetCP and vRetCSLL, which
 * carries the withheld PIS + COFINS + CSLL total (NT 007/2026, akaunting-nfse FederalSocialRetentionCalculator);
 * any PIS/COFINS/CSLL withholding sends the piscofins group with the profile CST and the tpRetPisCofins
 * code matching the withheld set. Optional fact pisCofinsOwn {base, pisRate, pis, cofinsRate, cofins}
 * fills the own-assessment values (vBCPisCofins, pAliqPis, vPis, pAliqCofins, vCofins).
 * With cIndOp 100301 the taker address must be complete (SEFIN E0234, akaunting-nfse TakerAddressReadiness).
 * A substitute DPS (subst group) is only built for a draft registered as a substitution in lfn_invoice_nfse.
 */
final class DpsPreparationService {
    /** environment => [tpAmb, schema release, earliest fiscal date for that release] */
    public const ENVIRONMENTS = [
        'production' => [1, '20260209', '2026-02-09'],
        'restricted' => [2, '20261208', '2026-12-01'],
    ];
    /** verAplic of the DPS and of events (TSVerAplic, 1-20 characters). */
    public const APPLICATION_VERSION = 'LibreFinance';
    public const REQUIRED_EXTENSIONS = ['dom', 'libxml', 'mbstring', 'openssl'];
    public const EMISSION_BLOCKERS = ['signing_not_implemented', 'dps_number_not_reserved',
        'credential_binding_unresolved', 'official_schema_unverified',
        'municipality_catalog_unverified', 'service_catalog_unverified'];

    private ?DpsData $lastDps = null;

    public function __construct(private FinanceApi $finance, private IDBConnection $db,
        private IssuerProfileService $profiles, private ApproximateTaxSourceService $approximateSources) {}

    /**
     * Same validation as prepare(), additionally handing the validated DpsData
     * to the in-process submission service (never serialized or returned by HTTP).
     * @param array<string,mixed> $facts
     * @return array{0:array<string,mixed>,1:?DpsData}
     */
    public function prepareForSubmission(int $spaceId, int $companyId, int $draftId, string $issuerCnpj,
        string $expectedRequestHash, int $expectedProfileRevision, string $environment,
        string $schemaRelease, string $fiscalDate, array $facts, string $reservedDpsNumber = ''): array {
        $result = $this->prepare($spaceId, $companyId, $draftId, $issuerCnpj, $expectedRequestHash,
            $expectedProfileRevision, $environment, $schemaRelease, $fiscalDate, $facts, $reservedDpsNumber);
        $dps = ($result['prepared'] ?? false) === true ? $this->lastDps : null;
        $this->lastDps = null;
        return [$result, $dps];
    }

    /**
     * @param array<string,mixed> $facts
     * @return array<string,mixed>
     */
    public function prepare(int $spaceId, int $companyId, int $draftId, string $issuerCnpj,
        string $expectedRequestHash, int $expectedProfileRevision, string $environment,
        string $schemaRelease, string $fiscalDate, array $facts, string $reservedDpsNumber = ''): array {
        $this->lastDps = null;
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId,
            (string)preg_replace('/\D+/', '', $issuerCnpj));
        $this->requireRuntime();

        $draft = $this->draft($spaceId, $companyId, $draftId);
        if ($draft === null) {
            throw new DomainException('draft_not_found');
        }
        $profile = $this->profiles->get($spaceId, $companyId, $issuerCnpj)['profile'];

        $codes = [];
        if ($expectedRequestHash === '' || $expectedProfileRevision < 1) {
            $codes[] = 'expected_revision_missing';
        } else {
            if (!hash_equals((string)$draft['request_hash'], $expectedRequestHash)) {
                $codes[] = 'stale_draft_revision';
            }
            if ($profile === null) {
                $codes[] = 'issuer_profile_missing';
            } elseif ($profile['revision'] !== $expectedProfileRevision) {
                $codes[] = 'stale_profile_revision';
            }
        }
        if ($profile === null) {
            $codes[] = 'issuer_profile_missing';
        } else {
            $readiness = $this->profiles->readiness($spaceId, $companyId, $issuerCnpj);
            // get() and readiness() are independent reads: refuse a profile that
            // changed between them rather than mixing two revisions.
            if ($readiness['revision'] !== $profile['revision']) {
                $codes[] = 'profile_revision_changed';
            }
            if ($readiness['profileComplete'] !== true) {
                $codes[] = 'issuer_profile_incomplete';
            }
            if ($profile['issuerCnpj'] !== $draft['issuer_cnpj']
                || $profile['municipalityCode'] !== $draft['municipality_code']
                || $profile['serviceCode'] !== $draft['service_code']) {
                $codes[] = 'draft_profile_mismatch';
            }
        }

        // Explicit environment, release and fiscal date; no fallback.
        $env = self::ENVIRONMENTS[$environment] ?? null;
        if ($environment === '' || $schemaRelease === '') {
            $codes[] = 'environment_or_release_missing';
        } elseif ($env === null) {
            $codes[] = 'unknown_environment';
        } elseif ($env[1] !== $schemaRelease) {
            $codes[] = 'environment_release_mismatch';
        }
        if ($env !== null && $profile !== null
            && (string)($profile['environment'] ?? IssuerProfileService::DEFAULT_ENVIRONMENT) !== $environment) {
            // The issuer profile decides the SEFIN environment; a request never overrides it.
            $codes[] = 'environment_profile_mismatch';
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $fiscalDate);
        if (!$date || $date->format('Y-m-d') !== $fiscalDate) {
            $codes[] = 'invalid_fiscal_date';
        } else {
            if ($fiscalDate !== $draft['competence']) {
                $codes[] = 'fiscal_date_competence_mismatch';
            }
            if ($env !== null && $env[1] === $schemaRelease && $fiscalDate < $env[2]) {
                $codes[] = 'fiscal_date_before_release';
            }
        }

        $dps = null;
        $approximate = null;
        if ($profile !== null) {
            [$factCodes, $dps, $approximate] = $this->buildData($spaceId, $companyId, $draft, $profile, $facts, $env,
                $reservedDpsNumber);
            $codes = array_merge($codes, $factCodes);
        }
        $codes = array_values(array_unique($codes));
        if ($codes !== [] || $dps === null || $env === null) {
            return $this->blocked($codes);
        }

        try {
            $xml = (new XmlBuilder())->buildDps($dps, $schemaRelease);
        } catch (\InvalidArgumentException $e) {
            return $this->blocked(['dps_build_rejected'], [mb_substr($e->getMessage(), 0, 300)]);
        }
        $errors = $this->validateWithPinnedSchemas($xml, $schemaRelease);
        if ($errors !== []) {
            return $this->blocked(['dps_schema_invalid'],
                array_map(static fn(string $m): string => mb_substr($m, 0, 300), array_slice($errors, 0, 10)));
        }
        $this->lastDps = $dps;
        return [
            'prepared' => true,
            'binding' => ['spaceId' => $spaceId, 'companyId' => $companyId, 'draftId' => $draftId,
                'draftRequestHash' => (string)$draft['request_hash'],
                'issuerProfileRevision' => $profile['revision'] ?? null,
                'environment' => $environment, 'schemaRelease' => $schemaRelease, 'fiscalDate' => $fiscalDate],
            'xml' => $xml,
            'xmlSha256' => hash('sha256', $xml),
            // Non-secret provenance of the totTrib percentages (request facts, a configured source or none).
            'approximateTaxes' => $approximate,
            'unsigned' => true,
            // Placeholder only: nothing was reserved; emission must reserve the real number.
            'previewIdentifier' => ['reserved' => false, 'serie' => $dps->serie, 'numeroDps' => $dps->numeroDps],
            'schemaValidation' => ['performed' => true, 'scope' => 'pinned_library_xsd_only', 'errors' => 0],
            'officialSchemaVerified' => false,
            'eligibleToEmit' => false,
            'emissionBlockers' => self::EMISSION_BLOCKERS,
            'authorizationStatus' => null,
            'emissionAvailable' => false,
        ];
    }

    /**
     * @param list<string> $codes @param list<string> $details
     * @return array<string,mixed>
     */
    private function blocked(array $codes, array $details = []): array {
        return ['prepared' => false, 'error' => $codes[0] ?? 'dps_preparation_blocked', 'codes' => $codes,
            'details' => $details, 'authorizationStatus' => null, 'emissionAvailable' => false];
    }

    /**
     * Nextcloud installs a deny-all libxml external entity loader, so the
     * library cannot read its own XSDs. For the duration of the validation
     * only, allow local *.xsd files inside the single selected release
     * directory of the pinned library. Relative imports (e.g. the xmldsig
     * schema) are resolved against that directory; other schemes, siblings
     * and traversal are refused. A canonical local filename (not a stream) is
     * returned so libxml keeps a correct base URI.
     * @return list<string>
     */
    private function validateWithPinnedSchemas(string $xml, string $schemaRelease): array {
        $file = (new \ReflectionClass(DpsSchemaValidator::class))->getFileName();
        $dirName = match ($schemaRelease) {
            EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261208 => DpsSchemaValidator::SCHEMA_VERSION_1_02 . '-20261208',
            default => DpsSchemaValidator::SCHEMA_VERSION,
        };
        $dir = is_string($file)
            ? realpath(dirname($file, 3) . '/references/schemas/nfse/' . $dirName) : false;
        if ($dir === false) {
            return ['pinned library schemas are not installed'];
        }
        $prefix = $dir . DIRECTORY_SEPARATOR;
        $loader = static function ($public, $system, $context) use ($dir, $prefix) {
            if (!is_string($system) || $system === '') {
                return null;
            }
            if (str_starts_with($system, 'file://')) {
                $system = substr($system, 7);
            } elseif (preg_match('#^[A-Za-z][A-Za-z0-9+.-]*:#', $system) === 1) {
                return null;
            }
            $candidate = str_starts_with($system, '/') ? $system : $dir . '/' . $system;
            $real = realpath($candidate);
            if ($real === false || !is_file($real) || !str_starts_with($real, $prefix)
                || strtolower(pathinfo($real, PATHINFO_EXTENSION)) !== 'xsd') {
                return null;
            }
            return $real;
        };
        $previous = function_exists('libxml_get_external_entity_loader')
            ? \call_user_func('libxml_get_external_entity_loader') : null;
        libxml_set_external_entity_loader($loader);
        try {
            $errors = (new DpsSchemaValidator(null, DpsSchemaValidator::SCHEMA_VERSION, $schemaRelease))->validate($xml);
        } finally {
            // Restore the exact previous loader when PHP can report it;
            // otherwise reinstate a deny-all loader (Nextcloud's default).
            libxml_set_external_entity_loader($previous ?? static fn($public, $system, $context) => null);
        }
        // Never disclose installation paths in diagnostics.
        return array_map(static fn(string $m): string => str_replace($dir, '<schemas>', $m), $errors);
    }

    private function requireRuntime(): void {
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        if (!class_exists(XmlBuilder::class)) {
            if (!is_file($autoload)) {
                throw new DomainException('library_unavailable');
            }
            require_once $autoload;
        }
        if (!class_exists(XmlBuilder::class) || !class_exists(DpsSchemaValidator::class)
            || !class_exists(EnvironmentConfig::class)) {
            throw new DomainException('library_unavailable');
        }
        foreach (self::REQUIRED_EXTENSIONS as $extension) {
            if (!extension_loaded($extension)) {
                throw new DomainException('runtime_extension_missing');
            }
        }
    }

    /** @return array<string,mixed>|null */
    private function draft(int $spaceId, int $companyId, int $draftId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'request_hash', 'issuer_cnpj', 'municipality_code', 'competence',
            'service_code', 'description', 'amount_minor', 'company_id')->from('lfn_drafts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($draftId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /**
     * The substitution registered for this draft by the invoice emission (lfn_invoice_nfse), if any.
     * @return array<string,mixed>|null
     */
    private function substitutionFor(int $spaceId, int $companyId, int $draftId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('replaces_access_key', 'subst_reason_code', 'subst_reason')->from('lfn_invoice_nfse')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('draft_id', $q->createNamedParameter($draftId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('kind', $q->createNamedParameter('substitution')));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false || $row['replaces_access_key'] === null ? null : $row;
    }

    private static function str(mixed $v): string {
        return is_string($v) ? trim($v) : '';
    }

    /** TSDec15V2 amount written with two decimals (as the facts carry it). */
    private const MONEY = '/^(?:0|[1-9][0-9]{0,12})\.[0-9]{2}$/D';
    /** TSDec2V2 percentage (pAliqPis / pAliqCofins). */
    private const RATE = '/^(?:0|0\.[0-9]{2}|[1-9][0-9]?(?:\.[0-9]{2})?)$/D';

    private static function decimal(int $minor): string {
        return intdiv($minor, 100) . '.' . str_pad((string)($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * tpRetPisCofins for the taxes actually withheld (TSTipoRetPISCofins, identical in the DPS XSDs 1.01 and
     * 1.02): 3 PIS/COFINS/CSLL; 4 PIS/COFINS without CSLL (1 when the company default is 1); 5 PIS only;
     * 6 COFINS only; 7 COFINS/CSLL; 8 CSLL only; 9 PIS/CSLL. Nothing withheld: null (not sent, as
     * akaunting-nfse omits 0 and 2). The company setting is a default, never a contradiction of the
     * withheld amounts (akaunting-nfse refuses such a mismatch: NFSE-TAX-RETENTION-TYPE-CONFLICT).
     */
    public static function pisCofinsRetentionCode(bool $pis, bool $cofins, bool $csll, ?string $default): ?string {
        return match ([$pis, $cofins, $csll]) {
            [true, true, true] => '3',
            [true, true, false] => $default === '1' ? '1' : '4',
            [true, false, false] => '5',
            [false, true, false] => '6',
            [false, true, true] => '7',
            [false, false, true] => '8',
            [true, false, true] => '9',
            default => null,
        };
    }

    /**
     * @param array<string,mixed> $draft @param array<string,mixed> $profile
     * @param array<string,mixed> $facts @param array{0:int,1:string,2:string}|null $env
     * @return array{0:list<string>,1:?DpsData,2:?array<string,mixed>}
     */
    private function buildData(int $spaceId, int $companyId, array $draft, array $profile, array $facts, ?array $env,
        string $dpsNumber = ''): array {
        $codes = [];
        // A fact that is absent or null takes the profile's default (akaunting-nfse item fiscal profile).
        $classification = static fn(string $fact, string $default): string
            => array_key_exists($fact, $facts) && $facts[$fact] !== null
                ? self::str($facts[$fact]) : self::str($profile[$default] ?? null);
        $nationalCode = $classification('nationalTaxCode', 'defaultNationalTaxCode');
        if (!preg_match('/^[0-9]{6}$/D', $nationalCode)) {
            $codes[] = 'national_tax_code_missing_or_invalid';
        }
        $municipalCode = $classification('municipalTaxCode', 'defaultMunicipalTaxCode');
        if ($municipalCode !== '' && !preg_match('/^[0-9A-Za-z.]{1,3}$/D', $municipalCode)) {
            $codes[] = 'municipal_tax_code_invalid';
        }
        $nbs = $classification('nbs', 'defaultNbs');
        if (!preg_match('/^[0-9]{9}$/D', $nbs)) {
            $codes[] = 'nbs_missing_or_invalid';
        }
        // tpRetISSQN is a company setting in akaunting-nfse (no per-invoice decision): the profile
        // value wins and a differing request value is refused. Only a profile without it (a revision
        // older than schema 4, or not configured) still takes the request's issWithholding.
        $rawWithholding = $facts['issWithholding'] ?? null;
        $requested = is_int($rawWithholding) ? $rawWithholding
            : (is_string($rawWithholding) && ctype_digit($rawWithholding) ? (int)$rawWithholding : null);
        $profileWithholding = isset($profile['issRetentionType']) ? (int)$profile['issRetentionType'] : null;
        $withholding = $profileWithholding ?? $requested ?? 0;
        if ($profileWithholding !== null && $rawWithholding !== null && $requested !== $profileWithholding) {
            $codes[] = 'iss_withholding_profile_conflict';
        }
        if (!in_array($withholding, [1, 2, 3], true)) {
            $codes[] = 'iss_withholding_missing_or_invalid';
        }
        $rate = $classification('issRate', 'defaultIssRate');
        if ($profile['simplesOption'] !== '1') {
            if (!preg_match('/^(?:0|[1-9][0-9]?)(?:\.[0-9]{2})?$/D', $rate)) {
                $codes[] = 'iss_rate_missing_or_invalid';
            }
        } else {
            $rate = '';
        }

        $ibs = is_array($facts['ibsCbs'] ?? null) ? $facts['ibsCbs'] : [];
        $indFinal = $ibs['indFinal'] ?? null;
        $indFinal = is_int($indFinal) && in_array($indFinal, [0, 1], true) ? $indFinal : null;
        $indDest = $ibs['recipientIndicator'] ?? null;
        // TSRTCIndDest of both XSDs: 0 or 1 (1 is refused below).
        $indDest = is_int($indDest) && in_array($indDest, [0, 1], true) ? $indDest : null;
        $opCode = self::str($ibs['operationIndicator'] ?? null);
        $cst = self::str($ibs['cst'] ?? null);
        $class = self::str($ibs['classification'] ?? null);
        if (($profile['ibsCbsEnabled'] ?? false) === true) {
            // Company IBS/CBS classification (akaunting-nfse updateFederal): the profile wins; a
            // request may repeat it but never change it.
            $fromProfile = [
                'indFinal' => $profile['ibsCbsIndFinal'] === null ? null : (int)$profile['ibsCbsIndFinal'],
                'recipientIndicator' => (int)$profile['ibsCbsIndDest'],
                'operationIndicator' => (string)$profile['ibsCbsOperationIndicator'],
                'cst' => (string)$profile['ibsCbsCst'], 'classification' => (string)$profile['ibsCbsClassification'],
            ];
            $given = ['indFinal' => $indFinal, 'recipientIndicator' => $indDest, 'operationIndicator' => $opCode,
                'cst' => $cst, 'classification' => $class];
            foreach ($fromProfile as $key => $value) {
                if (array_key_exists($key, $ibs) && $ibs[$key] !== null && $given[$key] !== $value) {
                    $codes[] = 'ibscbs_profile_conflict';
                    break;
                }
            }
            ['indFinal' => $indFinal, 'recipientIndicator' => $indDest, 'operationIndicator' => $opCode,
                'cst' => $cst, 'classification' => $class] = $fromProfile;
        } elseif ($indFinal === null || $indDest === null || !preg_match('/^[0-9]{6}$/D', $opCode)
            || !preg_match('/^[0-9]{3}$/D', $cst) || !preg_match('/^[0-9]{6}$/D', $class)) {
            // IBS/CBS not enabled in the profile: per-draft facts, as before schema 4.
            $codes[] = 'ibscbs_classification_missing_or_invalid';
        }
        if ($indDest === 1) {
            // indDest 1 requires the dest group (a recipient other than the taker), which is not built.
            $codes[] = 'ibscbs_ind_dest_unsupported';
        }

        $rec = is_array($facts['recipient'] ?? null) ? $facts['recipient'] : [];
        $doc = preg_replace('/\D+/', '', self::str($rec['document'] ?? null));
        $name = self::str($rec['name'] ?? null);
        if (!in_array(strlen((string)$doc), [11, 14], true)) {
            $codes[] = 'recipient_document_missing_or_invalid';
        }
        if ($name === '' || mb_strlen($name) > 150) {
            $codes[] = 'recipient_name_missing_or_invalid';
        }
        $rawAddr = $rec['address'] ?? null;
        $addr = is_array($rawAddr) ? $rawAddr : [];
        // An absent address (missing, null, '' or []) is valid. A supplied one must
        // not be silently dropped: judge the RAW values, so a non-string (e.g. a JSON
        // number) or an unknown key counts as supplied and is rejected, never read
        // as empty. The builder omits an address unless municipality/postal is set.
        $addrKeys = ['municipalityCode', 'postalCode', 'street', 'number', 'complement', 'district'];
        $addrSupplied = false;
        $addrInvalid = false;
        $addrParts = array_fill_keys($addrKeys, '');
        if ($rawAddr !== null && $rawAddr !== '' && $rawAddr !== []) {
            if (!is_array($rawAddr)) {
                $addrSupplied = true;
                $addrInvalid = true;
            } else {
                foreach ($rawAddr as $key => $raw) {
                    if ($raw === null || $raw === '' || $raw === []) {
                        continue;
                    }
                    $addrSupplied = true;
                    if (!in_array($key, $addrKeys, true) || !is_string($raw)) {
                        $addrInvalid = true;
                    } else {
                        $addrParts[$key] = trim($raw);
                    }
                }
            }
        }
        if ($addrSupplied) {
            if ($addrInvalid
                || ($addrParts['municipalityCode'] === '' && $addrParts['postalCode'] === '')
                || ($addrParts['municipalityCode'] !== '' && !preg_match('/^[1-9][0-9]{6}$/D', $addrParts['municipalityCode']))
                || ($addrParts['postalCode'] !== '' && !preg_match('/^[0-9]{8}$/D', $addrParts['postalCode']))
                || max(array_map('mb_strlen', $addrParts)) > 255) {
                $codes[] = 'recipient_address_incomplete_or_invalid';
            }
        }
        if ($opCode === '100301') {
            // akaunting-nfse TakerAddressReadiness: SEFIN refuses this operation (E0234) without the
            // domestic taker address: IBGE municipality, CEP, street, number and district.
            foreach (['municipalityCode', 'postalCode', 'street', 'number', 'district'] as $key) {
                if ($addrInvalid || $addrParts[$key] === '') {
                    $codes[] = 'recipient_address_required_for_ibscbs';
                    break;
                }
            }
        }

        $totals = [];
        if (($facts['approximateTaxes'] ?? null) !== null) {
            // Explicit request facts keep precedence, validated as before.
            $tot = is_array($facts['approximateTaxes']) ? $facts['approximateTaxes'] : [];
            foreach (['federal', 'state', 'municipal'] as $key) {
                $totals[$key] = self::str($tot[$key] ?? null);
                if ($totals[$key] !== '' && !preg_match('/^(?:0|[1-9][0-9]?)(?:\.[0-9]{2})?$/D', $totals[$key])) {
                    $codes[] = 'approximate_taxes_invalid';
                }
            }
            $approximate = ['origin' => 'request_facts', 'status' => null, 'reason' => null, 'source' => null];
        } else {
            // akaunting-nfse InvoiceFederalPayloadResolver: the source of the fiscal operation (company,
            // cTribNac, Simples option, competence). No source leaves the three values empty, as before.
            $option = in_array((string)($profile['simplesOption'] ?? ''), ApproximateTaxSourceService::SIMPLES_OPTIONS, true)
                ? (int)$profile['simplesOption'] : null;
            $resolved = $this->approximateSources->resolve($spaceId, $companyId, $nationalCode, $option,
                (string)$draft['competence']);
            $totals = ['federal' => $resolved['federal'], 'state' => $resolved['state'],
                'municipal' => $resolved['municipal']];
            $approximate = ['origin' => $resolved['source'] === null ? 'none' : 'configured_source',
                'status' => $resolved['status'], 'reason' => $resolved['reason'], 'source' => $resolved['source']];
        }
        $approximate += $totals;

        // Withheld federal amounts, as the invoice emission derives them from the company's tax associations
        // (akaunting-nfse FederalTaxFactAggregator); decimal strings, optional. vRetCSLL carries the withheld
        // PIS + COFINS + CSLL total (NT 007/2026; akaunting-nfse FederalSocialRetentionCalculator).
        $withheldFed = ['irrf' => '', 'csll' => '', 'cp' => '', 'pis' => '', 'cofins' => ''];
        if (($facts['federalWithheld'] ?? null) !== null) {
            $given = $facts['federalWithheld'];
            if (!is_array($given) || array_diff(array_keys($given), array_keys($withheldFed)) !== []) {
                $codes[] = 'federal_withheld_invalid';
            } else {
                foreach ($withheldFed as $key => $_) {
                    $withheldFed[$key] = self::str($given[$key] ?? null);
                    if ($withheldFed[$key] !== '' && !preg_match(self::MONEY, $withheldFed[$key])) {
                        $codes[] = 'federal_withheld_invalid';
                    }
                }
            }
        }
        $cents = static fn(string $v): int => preg_match(self::MONEY, $v) === 1
            ? (int)str_replace('.', '', $v) : 0;
        $social = $cents($withheldFed['pis']) + $cents($withheldFed['cofins']) + $cents($withheldFed['csll']);
        $socialTotal = $social > 0 ? self::decimal($social) : '';
        $retentionCode = self::pisCofinsRetentionCode($cents($withheldFed['pis']) > 0,
            $cents($withheldFed['cofins']) > 0, $cents($withheldFed['csll']) > 0,
            isset($profile['pisCofinsRetentionType']) ? (string)$profile['pisCofinsRetentionType'] : null);
        if ($cents($withheldFed['cp']) > 0 && ($cents($withheldFed['irrf']) > 0 || $social > 0)) {
            // The pinned XmlBuilder writes vRetCP after vRetIRRF/vRetCSLL, against the XSD order
            // (vRetCP, vRetIRRF, vRetCSLL): refuse clearly instead of failing schema validation.
            $codes[] = 'federal_withheld_cp_combination_unsupported';
        }

        // PIS/COFINS of the provider's own assessment (akaunting-nfse FederalTaxPayloadFacts: due amounts with
        // a proven common base and one observed rate each); decimal strings, optional.
        $own = ['base' => '', 'pisRate' => '', 'pis' => '', 'cofinsRate' => '', 'cofins' => ''];
        if (($facts['pisCofinsOwn'] ?? null) !== null) {
            $given = $facts['pisCofinsOwn'];
            if (!is_array($given) || array_diff(array_keys($given), array_keys($own)) !== []) {
                $codes[] = 'piscofins_own_invalid';
            } else {
                foreach ($own as $key => $_) {
                    $own[$key] = self::str($given[$key] ?? null);
                    $pattern = str_ends_with($key, 'Rate') ? self::RATE : self::MONEY;
                    if ($own[$key] !== '' && !preg_match($pattern, $own[$key])) {
                        $codes[] = 'piscofins_own_invalid';
                    }
                }
                if ((($own['pis'] !== '' || $own['cofins'] !== '') && $own['base'] === '')
                    || ($own['pis'] !== '') !== ($own['pisRate'] !== '')
                    || ($own['cofins'] !== '') !== ($own['cofinsRate'] !== '')) {
                    // akaunting-nfse NFSE-TAX-BASE-UNVERIFIABLE / NFSE-TAX-RATE-UNVERIFIABLE
                    $codes[] = 'piscofins_own_invalid';
                }
            }
        }
        $hasOwn = $own['pis'] !== '' || $own['cofins'] !== '';
        // PIS/COFINS CST of the profile: only a valid TSTipoCST other than 00 is sent. The piscofins group
        // requires it, so a withholding or an own assessment without it is refused (never sent partially).
        $cstPisCofins = str_pad((string)($profile['pisCofinsCst'] ?? ''), 2, '0', STR_PAD_LEFT);
        if ($cstPisCofins === '00' || !in_array($cstPisCofins, IssuerProfileService::PISCOFINS_CSTS, true)) {
            $cstPisCofins = '';
        }
        if ($cstPisCofins === '' && ($retentionCode !== null || $hasOwn)) {
            $codes[] = 'piscofins_cst_required';
        }

        // Substitution (subst: chSubstda, cMotivo, xMotivo) is never a request fact: only a replacement
        // registered by InvoiceNfseService for this exact draft makes the DPS a substitute.
        $substitution = null;
        $subst = $this->substitutionFor($spaceId, $companyId, (int)$draft['id']);
        if ($subst !== null) {
            // nfse-php validates chSubstda against every supported layout (numeric and alphanumeric keys).
            $replaced = (string)$subst['replaces_access_key'];
            try {
                $substitution = new SubstitutionData($replaced,
                    (string)$subst['subst_reason_code'], (string)($subst['subst_reason'] ?? ''));
            } catch (\InvalidArgumentException $e) {
                $codes[] = 'substitution_invalid';
            }
        }

        if ($codes !== [] || $env === null) {
            return [$codes, null, null];
        }
        $amount = (int)$draft['amount_minor'];
        $value = intdiv($amount, 100) . '.' . str_pad((string)($amount % 100), 2, '0', STR_PAD_LEFT);
        $apuration = $profile['simplesApuration'];
        $dps = new DpsData(
            cnpjPrestador: (string)$profile['issuerCnpj'],
            municipioIbge: (string)$profile['municipalityCode'],
            itemListaServico: (string)$draft['service_code'],
            valorServico: $value,
            aliquota: $rate,
            discriminacao: (string)$draft['description'],
            // Provider contact as akaunting-nfse sends it: phone digits only, e-mail as stored.
            prestadorTelefone: (string)preg_replace('/\D+/', '', (string)($profile['providerPhone'] ?? '')),
            prestadorEmail: (string)($profile['providerEmail'] ?? ''),
            prestadorInscricaoMunicipal: (string)($profile['municipalRegistration'] ?? ''),
            tipoAmbiente: $env[0],
            versaoAplicativo: self::APPLICATION_VERSION,
            // Series of the issuer profile (five digits, 00001..49999); part of the DPS identity.
            serie: (string)($profile['dpsSeries'] ?? FiscalSubmissionRepository::DEFAULT_SERIE),
            // Only a number reserved by the submission service replaces the library default.
            numeroDps: preg_match('/^[1-9][0-9]{0,14}$/D', $dpsNumber) === 1 ? $dpsNumber : '1',
            dataCompetencia: (string)$draft['competence'],
            codigoTributacaoNacional: $nationalCode,
            documentoTomador: (string)$doc,
            nomeTomador: $name,
            tomadorCodigoMunicipio: self::str($addr['municipalityCode'] ?? null),
            tomadorCep: self::str($addr['postalCode'] ?? null),
            // The pinned XmlBuilder passes these four to DOMDocument::createElement()
            // unescaped, which drops raw '&' text; pre-escape them (and only them:
            // xNome/xDescServ are already escaped by the builder).
            tomadorLogradouro: htmlspecialchars(self::str($addr['street'] ?? null), ENT_XML1),
            tomadorNumero: htmlspecialchars(self::str($addr['number'] ?? null), ENT_XML1),
            tomadorComplemento: htmlspecialchars(self::str($addr['complement'] ?? null), ENT_XML1),
            tomadorBairro: htmlspecialchars(self::str($addr['district'] ?? null), ENT_XML1),
            opcaoSimplesNacional: (int)$profile['simplesOption'],
            regimeEspecialTributacao: (int)$profile['specialRegime'],
            tributacaoIssqn: (int)$profile['issqnTaxation'],
            // ISSQN details of the profile; already cleared there unless they apply (IssqnPayloadResolver).
            issqnPaisResultado: $profile['issqnTaxation'] === '3' ? (string)($profile['issqnResultCountry'] ?? '') : '',
            issqnTipoImunidade: $profile['issqnTaxation'] === '2' && ($profile['issqnImmunityType'] ?? null) !== null
                ? (int)$profile['issqnImmunityType'] : null,
            issqnTipoSuspensao: $profile['issqnTaxation'] === '1' && ($profile['issqnSuspensionType'] ?? null) !== null
                ? (int)$profile['issqnSuspensionType'] : null,
            issqnNumeroProcessoSuspensao: $profile['issqnTaxation'] === '1'
                ? (string)($profile['issqnSuspensionProcess'] ?? '') : '',
            tipoRetencaoIss: $withholding,
            totalTributosPercentualFederal: $totals['federal'],
            totalTributosPercentualEstadual: $totals['state'],
            totalTributosPercentualMunicipal: $totals['municipal'],
            federalPiscofinsSituacaoTributaria: $cstPisCofins,
            federalPiscofinsTipoRetencao: $retentionCode ?? '',
            federalPiscofinsBaseCalculo: $hasOwn ? $own['base'] : '',
            federalPiscofinsAliquotaPis: $own['pis'] !== '' ? $own['pisRate'] : '',
            federalPiscofinsValorPis: $own['pis'],
            federalPiscofinsAliquotaCofins: $own['cofins'] !== '' ? $own['cofinsRate'] : '',
            federalPiscofinsValorCofins: $own['cofins'],
            federalValorIrrf: $withheldFed['irrf'],
            federalValorCsll: $socialTotal,
            federalValorCp: $withheldFed['cp'],
            ibsCbsFinalidade: 0,
            ibsCbsIndFinal: $indFinal,
            ibsCbsCodigoIndicadorOperacao: $opCode,
            ibsCbsIndDest: $indDest,
            ibsCbsCst: $cst,
            ibsCbsClassificacaoTributaria: $class,
            codigoTributacaoMunicipal: $municipalCode,
            codigoNbs: $nbs,
            substituicao: $substitution,
            regimeApuracaoSimplesNacional: $apuration === null ? null : (int)$apuration,
        );
        return [[], $dps, $approximate];
    }
}
