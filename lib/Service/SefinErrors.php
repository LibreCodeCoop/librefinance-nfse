<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

/**
 * The SEFIN error codes of a stored upstream answer (lfn_submissions / lfn_fiscal_cancellations
 * response_body), as a safe list for the API and the UI: only codes shaped like E0234 / E1235 and their
 * description, trimmed and stripped of markup and control characters. Nothing else of the body (XML,
 * complements, identifiers) ever leaves through here. A body that is not JSON yields no errors.
 *
 * Accepted shapes: {"erro": {...}}, {"erro": [...]}, {"erros": [...]} (any key case), each entry with
 * codigo/Codigo/code and descricao/Descricao/description/mensagem.
 */
final class SefinErrors {
    public const MAX = 20;
    public const DESCRIPTION_MAX = 300;
    private const BODY_MAX = 1000000;

    /**
     * The errors of the stored answer, unless the row is between attempts (reserved, signing, submitting) or
     * nothing was sent (not_sent), where a stored body can only belong to an earlier attempt.
     * @return list<array{code:string,description:string}>
     */
    public static function forStatus(string $status, mixed $body): array {
        return in_array($status, ['reserved', 'signing', 'submitting', 'not_sent'], true) ? [] : self::parse($body);
    }

    /** @return list<array{code:string,description:string}> */
    public static function parse(mixed $body): array {
        if (!is_string($body) || $body === '' || strlen($body) > self::BODY_MAX) {
            return [];
        }
        $decoded = json_decode($body, true, 16);
        if (!is_array($decoded)) {
            return [];
        }
        $entries = [];
        foreach ($decoded as $k => $v) {
            if (!is_string($k) || !in_array(strtolower($k), ['erro', 'erros'], true) || !is_array($v)) {
                continue;
            }
            // A single object or a list of objects.
            foreach (array_is_list($v) ? $v : [$v] as $e) {
                if (is_array($e)) {
                    $entries[] = $e;
                }
            }
        }
        $out = [];
        $seen = [];
        foreach ($entries as $e) {
            $lower = array_change_key_case($e, CASE_LOWER);
            $code = $lower['codigo'] ?? $lower['code'] ?? $lower['cod'] ?? null;
            if (!is_string($code) || preg_match('/^E[0-9]{3,4}$/D', trim($code)) !== 1) {
                continue;
            }
            $code = trim($code);
            $text = $lower['descricao'] ?? $lower['description'] ?? $lower['mensagem'] ?? $lower['message'] ?? '';
            $description = is_string($text) ? self::clean($text) : '';
            $id = $code . "\0" . $description;
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $out[] = ['code' => $code, 'description' => $description];
            if (count($out) >= self::MAX) {
                break;
            }
        }
        return $out;
    }

    private static function clean(string $text): string {
        if (!mb_check_encoding($text, 'UTF-8')) {
            return '';
        }
        // No markup (an XML fragment is never echoed), no control or invisible format characters.
        $text = strip_tags($text);
        $text = (string)preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $text);
        $text = trim((string)preg_replace('/\s+/u', ' ', $text));
        return mb_strlen($text) > self::DESCRIPTION_MAX ? rtrim(mb_substr($text, 0, self::DESCRIPTION_MAX - 1)) . '…'
            : $text;
    }
}
