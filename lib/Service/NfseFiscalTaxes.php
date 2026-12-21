<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use OCA\LibreFinance\PublicAPI\FiscalDocumentTax;

/**
 * Taxes of an authorized NFS-e XML as fiscal document tax lines (core contract), read with the same safe
 * parsing as the monthly report (NfseReportService::values: no network, no entities, local names):
 *
 * - ISS: base vBC (else the service value), rate pAliqAplic, withheld by tpRetISSQN 2/3, situation tribISSQN.
 * - PIS and COFINS (tribFed/piscofins): base vBCPisCofins, rates pAliqPis/pAliqCofins, situation CST, withheld
 *   by tpRetPisCofins (PIS in 1,3,4,5,9; COFINS in 1,3,4,6,7, as the layout's table).
 * - IRRF and INSS (vRetCP): withheld federal taxes on the service value. CSLL: with tpRetPisCofins (NT 007)
 *   vRetCSLL totals the withheld PIS + COFINS + CSLL, so CSLL is the remainder when the code withholds CSLL
 *   (3, 7, 8, 9); without tpRetPisCofins it is vRetCSLL.
 * - CBS, IBS_UF and IBS_MUN (infNFSe/IBSCBS): base vBC, effective rates, amounts from totCIBS; situation CST
 *   and classification cClassTrib from the DPS.
 *
 * A tax line is emitted only when its amount is present in the XML. Rates are percentages as written.
 */
final class NfseFiscalTaxes {
    private const PIS_WITHHELD = ['1', '3', '4', '5', '9'];
    private const COFINS_WITHHELD = ['1', '3', '4', '6', '7'];
    private const CSLL_WITHHELD = ['3', '7', '8', '9'];

    /** @return array{serviceMinor:int,takerTaxId:?string,taxes:list<FiscalDocumentTax>}|null null when unreadable */
    public static function read(string $xml): ?array {
        $values = NfseReportService::values($xml);
        if ($values === null) {
            return null;
        }
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            if (!$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $dom->doctype !== null) {
                return null;
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $x = new \DOMXPath($dom);
        $p = static fn(string ...$names): string => implode('/', array_map(
            static fn(string $n): string => $n === '' ? '' : '*[local-name()="' . $n . '"]', $names));
        $text = static function (string $path) use ($x): ?string {
            $nodes = $x->query($path);
            $value = ($nodes !== false && $nodes->length > 0) ? trim((string)$nodes->item(0)?->textContent) : '';
            return $value === '' ? null : $value;
        };
        $money = static fn(string $path): ?int => AdnSyncService::minor($text($path));
        $nfse = '//' . $p('infNFSe') . '/';
        $dps = '//' . $p('infDPS') . '/';
        $trib = $dps . $p('valores', 'trib') . '/';
        $service = (int)$values['serviceMinor'];
        $taxes = [];
        $add = static function (string $tax, ?int $base, ?int $amount, ?string $rate, bool $withheld = false,
            ?string $situation = null, ?string $classification = null) use (&$taxes): void {
            if ($amount === null || $base === null) {
                return;
            }
            $taxes[] = new FiscalDocumentTax($tax, $base, $amount, self::rate($rate), $withheld,
                self::code($situation), self::code($classification));
        };
        $add('ISS', $money($nfse . $p('valores', 'vBC')) ?? $service, $values['issMinor'],
            $text($nfse . $p('valores', 'pAliqAplic')), $values['issWithheld'] === true,
            $text($trib . $p('tribMun', 'tribISSQN')));
        $pc = $trib . $p('tribFed', 'piscofins') . '/';
        $pcBase = $money($pc . $p('vBCPisCofins')) ?? $service;
        $pcRet = $text($pc . $p('tpRetPisCofins'));
        $cst = $text($pc . $p('CST'));
        $pis = $money($pc . $p('vPis'));
        $cofins = $money($pc . $p('vCofins'));
        $pisWithheld = in_array($pcRet, self::PIS_WITHHELD, true);
        $cofinsWithheld = in_array($pcRet, self::COFINS_WITHHELD, true);
        $add('PIS', $pcBase, $pis, $text($pc . $p('pAliqPis')), $pisWithheld, $cst);
        $add('COFINS', $pcBase, $cofins, $text($pc . $p('pAliqCofins')), $cofinsWithheld, $cst);
        $add('IRRF', $service, $values['irrfMinor'], null, true);
        // NT 007: with tpRetPisCofins, vRetCSLL is the total withheld of PIS + COFINS + CSLL, so CSLL is what
        // remains after the withheld PIS and COFINS, and only when the code says CSLL is withheld. Without
        // tpRetPisCofins (earlier notes) vRetCSLL is the CSLL alone.
        $retained = $money($trib . $p('tribFed', 'vRetCSLL'));
        $csll = $retained;
        if ($pcRet !== null) {
            $csll = in_array($pcRet, self::CSLL_WITHHELD, true) && $retained !== null
                ? $retained - ($pisWithheld ? (int)$pis : 0) - ($cofinsWithheld ? (int)$cofins : 0) : null;
        }
        $add('CSLL', $service, $csll !== null && $csll >= 0 ? $csll : null, null, true);
        $add('INSS', $service, $values['cpMinor'], null, true);
        $ib = $nfse . $p('IBSCBS') . '/';
        $ibBase = $money($ib . $p('valores', 'vBC'));
        $ibCst = $text($dps . $p('IBSCBS') . '//' . $p('CST'));
        $ibClass = $text($dps . $p('IBSCBS') . '//' . $p('cClassTrib'));
        $tot = $ib . $p('totCIBS') . '/';
        $add('CBS', $ibBase, $money($tot . $p('gCBS', 'vCBS')),
            $text($ib . $p('valores', 'fed', 'pAliqEfetCBS')) ?? $text($ib . $p('valores', 'fed', 'pCBS')),
            false, $ibCst, $ibClass);
        $add('IBS_UF', $ibBase, $money($tot . $p('gIBS', 'gIBSUFTot', 'vIBSUF')),
            $text($ib . $p('valores', 'uf', 'pAliqEfetUF')) ?? $text($ib . $p('valores', 'uf', 'pIBSUF')),
            false, $ibCst, $ibClass);
        $add('IBS_MUN', $ibBase, $money($tot . $p('gIBS', 'gIBSMunTot', 'vIBSMun')),
            $text($ib . $p('valores', 'mun', 'pAliqEfetMun')) ?? $text($ib . $p('valores', 'mun', 'pIBSMun')),
            false, $ibCst, $ibClass);
        $taker = $text($dps . $p('toma', 'CNPJ')) ?? $text($dps . $p('toma', 'CPF'));
        return ['serviceMinor' => $service,
            'takerTaxId' => $taker !== null && preg_match('/^(\d{11}|\d{14})$/D', $taker) === 1 ? $taker : null,
            'taxes' => $taxes];
    }

    private static function rate(?string $rate): ?string {
        return $rate !== null && preg_match('/^\d{1,3}(\.\d{1,6})?$/D', $rate) === 1 ? $rate : null;
    }

    private static function code(?string $code): ?string {
        return $code !== null && preg_match('/^[A-Za-z0-9._-]{1,32}$/D', $code) === 1 ? $code : null;
    }
}
