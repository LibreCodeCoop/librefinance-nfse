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
 * Optional fact federalWithheld {irrf, csll, cp} fills vRetIRRF/vRetCSLL/vRetCP. A substitute DPS
 * (subst group) is only built for a draft registered as a substitution in lfn_invoice_nfse.
 */
final class DpsPreparationService {
    /** environment => [tpAmb, schema release, earliest fiscal date for that release] */
    public const ENVIRONMENTS = [
        'production' => [1, '20260209', '2026-02-09'],
        'restricted' => [2, '20261208', '2026-12-01'],
    ];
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

    /**
     * @param array<string,mixed> $draft @param array<string,mixed> $profile
     * @param array<string,mixed> $facts @param array{0:int,1:string,2:string}|null $env
     * @return array{0:list<string>,1:?DpsData,2:?array<string,mixed>}
     */
    private function buildData(int $spaceId, int $companyId, array $draft, array $profile, array $facts, ?array $env,
        string $dpsNumber = ''): array {
        $codes = [];
        $nationalCode = self::str($facts['nationalTaxCode'] ?? null);
        if (!preg_match('/^[0-9]{6}$/D', $nationalCode)) {
            $codes[] = 'national_tax_code_missing_or_invalid';
        }
        $municipalCode = self::str($facts['municipalTaxCode'] ?? null);
        if ($municipalCode !== '' && !preg_match('/^[0-9A-Za-z.]{1,3}$/D', $municipalCode)) {
            $codes[] = 'municipal_tax_code_invalid';
        }
        $nbs = self::str($facts['nbs'] ?? null);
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
        $rate = self::str($facts['issRate'] ?? null);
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
        $indDest = is_int($indDest) && in_array($indDest, [0, 1, 2], true) ? $indDest : null;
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

        // Withheld federal amounts (vRetIRRF, vRetCSLL, vRetCP), as the invoice emission derives them from
        // the company's tax associations (akaunting-nfse FederalTaxFactAggregator); decimal strings, optional.
        $withheldFed = ['irrf' => '', 'csll' => '', 'cp' => ''];
        if (($facts['federalWithheld'] ?? null) !== null) {
            $given = $facts['federalWithheld'];
            if (!is_array($given) || array_diff(array_keys($given), array_keys($withheldFed)) !== []) {
                $codes[] = 'federal_withheld_invalid';
            } else {
                foreach ($withheldFed as $key => $_) {
                    $withheldFed[$key] = self::str($given[$key] ?? null);
                    if ($withheldFed[$key] !== '' && !preg_match('/^(?:0|[1-9][0-9]{0,12})\.[0-9]{2}$/D', $withheldFed[$key])) {
                        $codes[] = 'federal_withheld_invalid';
                    }
                }
                $nonZero = static fn(string $v): bool => $v !== '' && preg_match('/^0\.00$/D', $v) !== 1;
                if ($nonZero($withheldFed['cp']) && ($nonZero($withheldFed['irrf']) || $nonZero($withheldFed['csll']))) {
                    // The pinned XmlBuilder writes vRetCP after vRetIRRF/vRetCSLL, against the XSD order
                    // (vRetCP, vRetIRRF, vRetCSLL): refuse clearly instead of failing schema validation.
                    $codes[] = 'federal_withheld_cp_combination_unsupported';
                }
            }
        }

        // Substitution (subst: chSubstda, cMotivo, xMotivo) is never a request fact: only a replacement
        // registered by InvoiceNfseService for this exact draft makes the DPS a substitute.
        $substitution = null;
        $subst = $this->substitutionFor($spaceId, $companyId, (int)$draft['id']);
        if ($subst !== null) {
            try {
                $substitution = new SubstitutionData((string)$subst['replaces_access_key'],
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
        // PIS/COFINS: only a valid TSTipoCST other than 00 is sent (alone: base, rates and amounts
        // are not modelled). tpRetPisCofins is never sent; the profile accepts only 0 and 2, which
        // InvoiceFederalPayloadResolver omits too, and the group never goes out without a CST.
        $cstPisCofins = str_pad((string)($profile['pisCofinsCst'] ?? ''), 2, '0', STR_PAD_LEFT);
        if ($cstPisCofins === '00' || !in_array($cstPisCofins, IssuerProfileService::PISCOFINS_CSTS, true)) {
            $cstPisCofins = '';
        }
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
            versaoAplicativo: 'librefinance-nfse',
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
            federalPiscofinsTipoRetencao: '',
            federalValorIrrf: $withheldFed['irrf'],
            federalValorCsll: $withheldFed['csll'],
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
