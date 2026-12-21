<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use LibreCodeCoop\NfsePHP\Domain\OfficialDomainCatalog;

/**
 * DPS taker address (recipient.address facts) from the core contact snapshot, ported from akaunting-nfse
 * InvoiceTakerResolver, NationalTakerAddressParser and MunicipalityNameResolver.
 *
 * The core contact (FinanceApi::contactIdentitySnapshot, ContactProfile) holds a free-text billing address:
 * line1, line2, city, region, postalCode, country. It has no IBGE code, no separate number and no district.
 * So the address is used only when every part is unambiguous: country BR (or unset), an 8-digit CEP, the IBGE
 * municipality from city + UF (city given as a 7-digit IBGE code, or an exact, accent-insensitive single match
 * in the official ANEXO_A table bundled with the pinned nfse-php, read offline), and line1 written as
 * "street, number[, complement...], district". line2 is the complement when line1 has none. Anything else
 * yields null (nothing is guessed); the operator then supplies facts.recipient.address.
 */
final class TakerAddressResolver {
    private const STATE_NAMES = ['acre' => 'AC', 'alagoas' => 'AL', 'amapa' => 'AP', 'amazonas' => 'AM',
        'bahia' => 'BA', 'ceara' => 'CE', 'distrito federal' => 'DF', 'espirito santo' => 'ES', 'goias' => 'GO',
        'maranhao' => 'MA', 'mato grosso' => 'MT', 'mato grosso do sul' => 'MS', 'minas gerais' => 'MG',
        'para' => 'PA', 'paraiba' => 'PB', 'parana' => 'PR', 'pernambuco' => 'PE', 'piaui' => 'PI',
        'rio de janeiro' => 'RJ', 'rio grande do norte' => 'RN', 'rio grande do sul' => 'RS', 'rondonia' => 'RO',
        'roraima' => 'RR', 'santa catarina' => 'SC', 'sao paulo' => 'SP', 'sergipe' => 'SE', 'tocantins' => 'TO'];

    /** @var array<string,array<string,list<string>>>|null UF => normalized name => IBGE codes (per process) */
    private static ?array $table = null;

    /**
     * @param array<string,mixed> $snapshot FinanceApi::contactIdentitySnapshot()
     * @return array<string,string>|null recipient.address facts, or null when not unambiguous
     */
    public static function fromContactSnapshot(array $snapshot): ?array {
        $profile = is_array($snapshot['profile'] ?? null) ? $snapshot['profile'] : [];
        $address = is_array($profile['billingAddress'] ?? null) ? $profile['billingAddress'] : [];
        $text = static fn(string $key): string => is_string($address[$key] ?? null) ? trim($address[$key]) : '';
        $country = strtoupper($text('country'));
        if ($country !== '' && $country !== 'BR') {
            return null;
        }
        $cep = (string)preg_replace('/\D+/', '', $text('postalCode'));
        if (strlen($cep) !== 8) {
            return null;
        }
        $municipality = self::municipalityCode($text('city'), $text('region'));
        if ($municipality === '') {
            return null;
        }
        $parsed = self::parseStreet($text('line1'));
        if ($parsed === null) {
            return null;
        }
        $complement = $parsed['complement'] !== '' ? $parsed['complement'] : $text('line2');
        $out = ['municipalityCode' => $municipality, 'postalCode' => $cep, 'street' => $parsed['street'],
            'number' => $parsed['number'], 'district' => $parsed['district']];
        if ($complement !== '') {
            $out['complement'] = $complement;
        }
        foreach ($out as $value) {
            if (mb_strlen($value) > 255) {
                return null;
            }
        }
        return $out;
    }

    /**
     * akaunting-nfse NationalTakerAddressParser: only clearly delimited parts, never fabricated.
     * @return array{street:string,number:string,complement:string,district:string}|null
     */
    public static function parseStreet(string $line): ?array {
        $parts = array_map('trim', explode(',', $line));
        if (count($parts) < 3 || count($parts) > 8 || in_array('', $parts, true)) {
            return null;
        }
        $street = array_shift($parts);
        $number = array_shift($parts);
        $district = array_pop($parts);
        if (preg_match('/^\d{1,8}[A-Za-z]?$/D', $number) !== 1
            || preg_match('/^(sala|conj|conjunto|apt|apto|andar|bloco|loja|casa|cj)\b/iu', $district) === 1) {
            return null;
        }
        return ['street' => $street, 'number' => $number, 'complement' => implode(', ', $parts),
            'district' => $district];
    }

    /** IBGE code of city + UF (code or state name); '' when unknown or ambiguous. */
    public static function municipalityCode(string $city, string $region): string {
        if (preg_match('/^[1-9][0-9]{6}$/D', $city) === 1) {
            return $city;
        }
        $uf = strtoupper(trim($region));
        if (strlen($uf) !== 2) {
            $uf = self::STATE_NAMES[self::normalized($region)] ?? '';
        }
        $name = self::normalized($city);
        if ($name === '' || !in_array($uf, self::STATE_NAMES, true)) {
            return '';
        }
        $matches = self::table()[$uf][$name] ?? [];
        return count($matches) === 1 ? $matches[0] : '';
    }

    private static function normalized(string $value): string {
        $value = mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $value)), 'UTF-8');
        $value = strtr($value, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'ê' => 'e',
            'è' => 'e', 'ë' => 'e', 'í' => 'i', 'î' => 'i', 'ì' => 'i', 'ï' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o',
            'ò' => 'o', 'ö' => 'o', 'ú' => 'u', 'û' => 'u', 'ù' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n']);
        return str_replace(["'", '’', '`'], '', $value);
    }

    /** @return array<string,array<string,list<string>>> */
    private static function table(): array {
        if (self::$table !== null) {
            return self::$table;
        }
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        if (!class_exists(OfficialDomainCatalog::class) && is_file($autoload)) {
            require_once $autoload;
        }
        $table = [];
        if (class_exists(OfficialDomainCatalog::class)) {
            $file = (new \ReflectionClass(OfficialDomainCatalog::class))->getFileName();
            $path = is_string($file) ? dirname($file, 3) . '/resources/domains/municipios-ibge-v1.00.tsv' : '';
            $lines = $path !== '' && is_file($path) ? @file($path, FILE_IGNORE_NEW_LINES) : false;
            foreach ($lines === false ? [] : $lines as $line) {
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }
                $row = explode("\t", $line);
                if (count($row) >= 3 && preg_match('/^[1-9][0-9]{6}$/D', $row[0]) === 1 && $row[1] !== '') {
                    $table[$row[1]][self::normalized($row[2])][] = $row[0];
                }
            }
        }
        return self::$table = $table;
    }
}
