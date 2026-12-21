<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use DomainException;

/**
 * Placeholder values of one accepted NFS-e for the core's file layout of kind `nfse` (docs/ARTIFACT-PATHS.md).
 * The folder and file name pattern is NOT configured here: it is the workspace's single `nfse` template in
 * LibreFinance's file layout settings, shared by the XML and the DANFSe PDF (only the extension differs). The core
 * (FinanceApi::storeModuleFile() -> FileStoreService::storeGenerated() -> PathTemplate) renders and cleans the
 * values itself (separators and reserved characters removed, spaces collapsed, length cut per segment), so they
 * are passed as they are; only what the core would refuse outright (control or invisible format characters,
 * more than 255 characters) is normalized here, so one odd customer name never blocks the file.
 * Nothing here touches files.
 */
final class NfseFileValues {
    /** Preserved artifact kind => file extension in Nextcloud. */
    public const KINDS = ['nfse_xml' => 'xml', 'danfse_pdf' => 'pdf'];
    /** The dates are the Brazilian calendar date of the NFS-e issue. */
    /** Core FileStoreService::storeGenerated() limit per value. */
    public const MAX_VALUE = 255;

    /**
     * @param array<string,mixed> $submission lfn_submissions row (issuer_cnpj, dps_number)
     * @param string $issuedAt the NFS-e issue time (dhProc / dataEmissao) or a YYYY-MM-DD date
     * @param string $xml the preserved NFS-e XML ('' when absent): customer and, as a fallback, the number
     * @return array{date:string,cnpj:?string,nfse_number:?string,chave_acesso:?string,rps_number:?string,
     *     customer_name:?string,customer_tax_id:?string}
     *     null means unknown (the core leaves the placeholder empty, or uses its {x?fallback})
     * @throws DomainException invalid_file_date when the issue date is unusable
     */
    public static function of(array $submission, string $issuedAt, string $number, string $accessKey,
        string $xml, \DateTimeZone $zone): array {
        $toma = "//*[local-name()='infDPS']/*[local-name()='toma']";
        if ($number === '' && $xml !== '') {
            $number = self::fromXml($xml, "(//*[local-name()='infNFSe']/*[local-name()='nNFSe'])[1]");
        }
        $customerTaxId = $xml === '' ? '' : self::fromXml($xml,
            "($toma/*[local-name()='CNPJ' or local-name()='CPF' or local-name()='NIF'])[1]");
        $dps = $submission['dps_number'] ?? null;
        return [
            'date' => self::issueDate($issuedAt, $zone),
            // Digits: a formatted CNPJ carries "/", which the core turns into a space inside a segment.
            'cnpj' => self::text((string)preg_replace('/\D+/', '', (string)($submission['issuer_cnpj'] ?? ''))),
            'nfse_number' => self::text($number),
            'chave_acesso' => self::text($accessKey),
            'rps_number' => is_numeric($dps) && (int)$dps > 0 ? (string)(int)$dps : null,
            'customer_name' => $xml === '' ? null : self::text(self::fromXml($xml, "($toma/*[local-name()='xNome'])[1]")),
            'customer_tax_id' => self::text($customerTaxId),
        ];
    }

    /** Calendar date of the issue in Brazil (an offset-less time is taken as Brazilian local time). */
    /**
     * Calendar date (Y-m-d) of the NFS-e issue time in the workspace calendar ($zone, BusinessClock);
     * a time without offset is read in that calendar, a bare date is kept.
     */
    public static function issueDate(string $issuedAt, \DateTimeZone $zone): string {
        $issuedAt = trim($issuedAt);
        if ($issuedAt === '' || strlen($issuedAt) > 64) {
            throw new DomainException('invalid_file_date');
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $issuedAt, $m) === 1) {
            if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                throw new DomainException('invalid_file_date');
            }
            return $issuedAt;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $issuedAt) !== 1) {
            throw new DomainException('invalid_file_date');
        }
        try {
            $date = (new \DateTimeImmutable($issuedAt, $zone))->setTimezone($zone);
        } catch (\Exception) {
            throw new DomainException('invalid_file_date');
        }
        return $date->format('Y-m-d');
    }

    /** One line of valid UTF-8 within the core's limit; null when empty. */
    private static function text(string $value): ?string {
        if (!mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        $value = (string)preg_replace('/[\p{Cf}]+/u', '', $value);
        $value = trim((string)preg_replace('/[\p{Cc}\s]+/u', ' ', $value));
        $value = rtrim(mb_substr($value, 0, self::MAX_VALUE));
        return $value === '' ? null : $value;
    }

    private static function fromXml(string $xml, string $path): string {
        if (preg_match('/<!DOCTYPE/i', $xml) === 1) {
            return '';
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = new \DOMDocument();
            if (!$doc->loadXML($xml, LIBXML_NONET) || $doc->doctype !== null) {
                return '';
            }
            return trim((string)(new \DOMXPath($doc))->evaluate('string(' . $path . ')'));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
