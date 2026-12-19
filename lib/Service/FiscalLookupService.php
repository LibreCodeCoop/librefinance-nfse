<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use DomainException;
use LibreCodeCoop\NfsePHP\Domain\OfficialDomainCatalog;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\ICache;
use OCP\ICacheFactory;

/**
 * Read-only lookups that feed the issuer profile form, ported from akaunting-nfse
 * (SettingsController::ufs/municipalities/lc116Services, NationalServicesController):
 *  - UFs from IBGE, falling back to the static list akaunting-nfse ships (BrazilianStates);
 *  - municipalities of a UF from IBGE, falling back offline to the official municipality table
 *    (ANEXO_A) bundled with the pinned nfse-php; otherwise `lookup_unavailable`;
 *  - LC 116 items (Lc116Catalog) and national services (cTribNac, nfse-php's ANEXO_B table).
 * Only successful IBGE answers are cached (24 h). Operator role, like the profile form.
 */
final class FiscalLookupService {
    public const CACHE_TTL = 86400;
    /** IBGE UF list as akaunting-nfse's Support/BrazilianStates (offline fallback). */
    public const UFS = ['AC' => 'Acre', 'AL' => 'Alagoas', 'AP' => 'Amapá', 'AM' => 'Amazonas', 'BA' => 'Bahia',
        'CE' => 'Ceará', 'DF' => 'Distrito Federal', 'ES' => 'Espírito Santo', 'GO' => 'Goiás',
        'MA' => 'Maranhão', 'MT' => 'Mato Grosso', 'MS' => 'Mato Grosso do Sul', 'MG' => 'Minas Gerais',
        'PA' => 'Pará', 'PB' => 'Paraíba', 'PR' => 'Paraná', 'PE' => 'Pernambuco', 'PI' => 'Piauí',
        'RJ' => 'Rio de Janeiro', 'RN' => 'Rio Grande do Norte', 'RS' => 'Rio Grande do Sul',
        'RO' => 'Rondônia', 'RR' => 'Roraima', 'SC' => 'Santa Catarina', 'SP' => 'São Paulo',
        'SE' => 'Sergipe', 'TO' => 'Tocantins'];

    private ICache $cache;

    /** @param string $cacheNamespace isolates a cache (tests); empty in production */
    public function __construct(private FinanceApi $finance, private IbgeLocalityClient $ibge,
        ICacheFactory $caches, string $cacheNamespace = '') {
        $prefix = 'librefinance_nfse_lookups' . ($cacheNamespace === '' ? '' : '_' . $cacheNamespace);
        $this->cache = $caches->isAvailable() ? $caches->createDistributed($prefix)
            : ($caches->isLocalCacheAvailable() ? $caches->createLocal($prefix) : $caches->createInMemory());
    }

    /** @return array<string,mixed> */
    public function ufs(int $spaceId): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $cached = $this->cache->get('ufs');
        if (is_array($cached) && $cached !== []) {
            return ['ufs' => $cached, 'source' => 'ibge'];
        }
        try {
            $rows = $this->ibge->fetch('/estados');
            $ufs = [];
            foreach (is_array($rows) ? $rows : [] as $row) {
                $uf = is_array($row) ? strtoupper(trim((string)($row['sigla'] ?? ''))) : '';
                $name = is_array($row) ? trim((string)($row['nome'] ?? '')) : '';
                if (preg_match('/^[A-Z]{2}$/D', $uf) === 1 && $name !== '' && mb_strlen($name) <= 100) {
                    $ufs[] = ['uf' => $uf, 'name' => $name];
                }
            }
            if ($ufs === []) {
                throw new \RuntimeException('empty');
            }
            usort($ufs, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));
            $this->cache->set('ufs', $ufs, self::CACHE_TTL);
            return ['ufs' => $ufs, 'source' => 'ibge'];
        } catch (\RuntimeException) {
            $ufs = [];
            foreach (self::UFS as $uf => $name) {
                $ufs[] = ['uf' => $uf, 'name' => $name];
            }
            return ['ufs' => $ufs, 'source' => 'fallback'];
        }
    }

    /** @return array<string,mixed> */
    public function municipalities(int $spaceId, string $uf): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $uf = strtoupper(trim($uf));
        if (preg_match('/^[A-Z]{2}$/D', $uf) !== 1) {
            throw new DomainException('uf_invalid');
        }
        $key = 'municipalities:' . $uf;
        $cached = $this->cache->get($key);
        if (is_array($cached) && $cached !== []) {
            return ['uf' => $uf, 'municipalities' => $cached, 'source' => 'ibge'];
        }
        try {
            $rows = $this->ibge->fetch('/estados/' . $uf . '/municipios');
            $list = [];
            foreach (is_array($rows) ? $rows : [] as $row) {
                $code = is_array($row) ? (string)preg_replace('/\D+/', '', (string)($row['id'] ?? '')) : '';
                $name = is_array($row) ? trim((string)($row['nome'] ?? '')) : '';
                if (preg_match('/^[1-9][0-9]{6}$/D', $code) === 1 && $name !== '' && mb_strlen($name) <= 255) {
                    $list[] = ['code' => $code, 'name' => $name];
                }
            }
            if ($list === []) {
                throw new \RuntimeException('empty');
            }
            usort($list, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));
            $this->cache->set($key, $list, self::CACHE_TTL);
            return ['uf' => $uf, 'municipalities' => $list, 'source' => 'ibge'];
        } catch (\RuntimeException) {
            $list = $this->catalogMunicipalities($uf);
            if ($list === []) {
                throw new DomainException('lookup_unavailable');
            }
            return ['uf' => $uf, 'municipalities' => $list, 'source' => 'nfse_catalog'];
        }
    }

    /**
     * LC 116 items (akaunting-nfse Lc116Catalog semantics: accent-insensitive search, limit >= 1).
     * @return array<string,mixed>
     */
    public function lc116Services(int $spaceId, string $query, int $limit): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        if (mb_strlen($query) > 100) {
            throw new DomainException('lookup_query_invalid');
        }
        return ['services' => Lc116Catalog::search($query, max(1, min($limit, 500)))];
    }

    /**
     * National services (cTribNac) as akaunting-nfse NationalServicesController: optional LC 116
     * prefix filter, text query of 2..100 characters, limit 1..500.
     * @return array<string,mixed>
     */
    public function nationalServices(int $spaceId, string $query, string $lc116, int $limit): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $this->requireLibrary();
        $query = trim($query);
        $lc = $lc116 === '' ? '' : Lc116Catalog::normalize($lc116);
        if ($limit < 1 || $limit > 500 || mb_strlen($query) > 100 || ($lc116 !== '' && $lc === '')) {
            throw new DomainException('lookup_query_invalid');
        }
        if ($lc === '' && $query !== '' && mb_strlen($query) < 2) {
            return ['services' => [], 'catalogVersion' => OfficialDomainCatalog::SERVICE_NBS_VERSION];
        }
        if ($lc === '') {
            $entries = (new OfficialDomainCatalog())->searchNationalServices($query, $limit);
        } else {
            // LC 116 prefix over the whole catalog first, then the text query, then the limit.
            $entries = array_values(array_filter($this->nationalCatalog(),
                static fn(array $e): bool => str_starts_with($e['code'], $lc)));
            if ($query !== '') {
                $term = mb_strtolower($query, 'UTF-8');
                $entries = array_values(array_filter($entries, static fn(array $e): bool =>
                    str_contains(mb_strtolower($e['code'], 'UTF-8'), $term)
                    || str_contains(mb_strtolower($e['description'], 'UTF-8'), $term)));
            }
        }
        return ['services' => array_slice($entries, 0, $limit),
            'catalogVersion' => OfficialDomainCatalog::SERVICE_NBS_VERSION];
    }

    /**
     * Offline fallback: municipalities of the UF in the official ANEXO_A table bundled with the
     * pinned nfse-php (read in place, never copied). Empty when the table is unavailable.
     * @return list<array{code:string,name:string}>
     */
    private function catalogMunicipalities(string $uf): array {
        try {
            $this->requireLibrary();
        } catch (DomainException) {
            return [];
        }
        $file = (new \ReflectionClass(OfficialDomainCatalog::class))->getFileName();
        $path = is_string($file) ? dirname($file, 3) . '/resources/domains/municipios-ibge-v1.00.tsv' : '';
        $lines = $path !== '' && is_file($path) ? @file($path, FILE_IGNORE_NEW_LINES) : false;
        $list = [];
        foreach ($lines === false ? [] : $lines as $line) {
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $row = explode("\t", $line);
            if (count($row) >= 3 && $row[1] === $uf && preg_match('/^[1-9][0-9]{6}$/D', $row[0]) === 1) {
                $list[] = ['code' => $row[0], 'name' => trim($row[2])];
            }
        }
        usort($list, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));
        return $list;
    }

    /**
     * Every national service (cTribNac) of the official ANEXO_B table bundled with the pinned
     * nfse-php, in table order (the library search stops at 500 matches).
     * @return list<array{code:string,description:string}>
     */
    private function nationalCatalog(): array {
        $file = (new \ReflectionClass(OfficialDomainCatalog::class))->getFileName();
        $path = is_string($file) ? dirname($file, 3) . '/resources/domains/servicos-nacionais-v1.01.tsv' : '';
        $lines = $path !== '' && is_file($path) ? @file($path, FILE_IGNORE_NEW_LINES) : false;
        if ($lines === false) {
            throw new DomainException('lookup_unavailable');
        }
        $list = [];
        foreach ($lines as $line) {
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $row = explode("\t", $line);
            if (count($row) >= 2) {
                $list[] = ['code' => $row[0], 'description' => $row[1]];
            }
        }
        return $list;
    }

    private function requireLibrary(): void {
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        if (!class_exists(OfficialDomainCatalog::class) && is_file($autoload)) {
            require_once $autoload;
        }
        if (!class_exists(OfficialDomainCatalog::class)) {
            throw new DomainException('library_unavailable');
        }
    }
}
