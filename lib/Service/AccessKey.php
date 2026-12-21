<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

/**
 * The 50-character NFS-e access key (chave de acesso). Since SEFIN 1.8.0 (XSD 1.02, TSChaveNFSe) it is
 * alphanumeric: 9 digits (municipality + environment), 14 [0-9A-Z] (the issuer's CNPJ, alphanumeric CNPJ
 * ready), 22 digits, 4 [0-9A-Z] and 1 check digit. The pinned 1.01-20261020 schemas publish another
 * alphanumeric layout ([0-9]{6}[0-9A-Z]{14}[0-9]{30}) and the original 1.01 a numeric one ([0-9]{50}, a subset
 * of both); a key matching any published layout is valid. Every place that validates, matches or extracts a key
 * uses this class, so no code assumes a purely numeric key again.
 */
final class AccessKey {
    /** TSChaveNFSe (XSD 1.02), for a normalized key. */
    public const PATTERN = '[0-9]{9}[0-9A-Z]{14}[0-9]{22}[0-9A-Z]{4}[0-9]';
    /** TSChaveNFSe of the 1.01-20261020 schemas. */
    public const PATTERN_101 = '[0-9]{6}[0-9A-Z]{14}[0-9]{30}';
    /** A lenient shape for routing/matching (path allow-lists, Id attributes): 50 upper-case alphanumerics. */
    public const SHAPE = '[0-9A-Z]{50}';
    public const LENGTH = 50;

    /**
     * Upper-cases, strips separators (spaces, dots, dashes, slashes...) and validates against TSChaveNFSe.
     * Returns null when the result is not a valid key.
     */
    public static function normalize(?string $value): ?string {
        if ($value === null) {
            return null;
        }
        $key = self::clean($value);
        return self::isValid($key) ? $key : null;
    }

    /**
     * Upper-cases and strips everything that is not [0-9A-Z], without validating the pattern. For data coming
     * from the national environment (ADN metadata) where a non-conforming value must still be kept for display.
     */
    public static function clean(string $value): string {
        return strtoupper((string)preg_replace('/[^0-9A-Za-z]/', '', $value));
    }

    /** True when $key is already a normalized, valid access key. */
    public static function isValid(string $key): bool {
        return preg_match('/^(?:' . self::PATTERN . '|' . self::PATTERN_101 . ')$/D', $key) === 1;
    }
}
