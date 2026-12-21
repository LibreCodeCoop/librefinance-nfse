<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
// Issued NFS-e published through the core fiscal document contract (core 0.18.68 or later). Synthetic rows
// are written straight into the app tables of a disposable test instance and read back over the core API.
if (!defined('OC_CONSOLE')) {
    define('OC_CONSOLE', 1);
}
require_once dirname(__DIR__, 3) . '/lib/base.php';
require_once dirname(__DIR__, 2) . '/librefinance/tests/integration/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinanceNfse\Service\NfseFiscalTaxes;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = strtoupper(bin2hex(random_bytes(4)));
$space = $t->check('create fiscal document space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic fiscal documents ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$id = (int)$space['id'];
$other = $t->check('create sibling space', $b, 'POST', '/spaces',
    ['name' => 'Synthetic fiscal sibling ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$otherId = (int)$other['id'];
$t->check('NFS-e source is registered', $a, 'GET', '/spaces/' . $id . '/fiscal-document-sources', null, 200,
    static fn(array $r): bool => in_array('nfse.national', array_column($r['sources'] ?? [], 'id'), true));

$cnpj = '11222333000181';
$taker = '11444777000161';
$xml = static fn(string $key, string $serv, bool $ibs = true): string => '<?xml version="1.0" encoding="UTF-8"?>'
    . '<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.01"><infNFSe Id="NFS' . $key . '">'
    . '<valores><vBC>' . $serv . '</vBC><pAliqAplic>2.00</pAliqAplic><vISSQN>20.00</vISSQN><vLiq>' . $serv . '</vLiq></valores>'
    . ($ibs ? '<IBSCBS><valores><vBC>' . $serv . '</vBC><uf><pIBSUF>0.10</pIBSUF><pAliqEfetUF>0.10</pAliqEfetUF></uf>'
        . '<mun><pIBSMun>0.00</pIBSMun><pAliqEfetMun>0.00</pAliqEfetMun></mun><fed><pCBS>0.90</pCBS><pAliqEfetCBS>0.90</pAliqEfetCBS></fed></valores>'
        . '<totCIBS><vTotNF>' . $serv . '</vTotNF><gIBS><vIBSTot>1.00</vIBSTot><gIBSMunTot><vIBSMun>0.00</vIBSMun></gIBSMunTot>'
        . '<gIBSUFTot><vIBSUF>1.00</vIBSUF></gIBSUFTot></gIBS><gCBS><vCBS>9.00</vCBS></gCBS></totCIBS></IBSCBS>' : '')
    . '<DPS versao="1.01"><infDPS Id="DPS' . $key . '"><toma><CNPJ>' . $taker . '</CNPJ><xNome>Synthetic taker</xNome></toma>'
    . '<valores><vServPrest><vServ>' . $serv . '</vServ></vServPrest><trib>'
    . '<tribMun><tribISSQN>1</tribISSQN><tpRetISSQN>2</tpRetISSQN></tribMun>'
    . '<tribFed><piscofins><CST>01</CST><vBCPisCofins>' . $serv . '</vBCPisCofins><pAliqPis>0.65</pAliqPis>'
    . '<pAliqCofins>3.00</pAliqCofins><vPis>6.50</vPis><vCofins>30.00</vCofins><tpRetPisCofins>3</tpRetPisCofins></piscofins>'
    . '<vRetIRRF>15.00</vRetIRRF><vRetCSLL>46.50</vRetCSLL></tribFed></trib></valores>'
    . ($ibs ? '<IBSCBS><cIndOp>100301</cIndOp><valores><trib><gIBSCBS><CST>000</CST><cClassTrib>000001</cClassTrib></gIBSCBS></trib></valores></IBSCBS>' : '')
    . '</infDPS></DPS></infNFSe></NFSe>';

// Pure reading of the authorized XML.
$facts = NfseFiscalTaxes::read($xml('K', '1000.00'));
$byTax = [];
foreach ($facts['taxes'] ?? [] as $tax) {
    $byTax[$tax->tax] = $tax;
}
$t->record('XML taxes are read with base, rate and withholding',
    ($facts['serviceMinor'] ?? null) === 100000 && ($facts['takerTaxId'] ?? null) === $taker
        && array_keys($byTax) === ['ISS', 'PIS', 'COFINS', 'IRRF', 'CSLL', 'CBS', 'IBS_UF', 'IBS_MUN']
        && $byTax['ISS']->amountMinor === 2000 && $byTax['ISS']->withheld && $byTax['ISS']->rate === '2.00'
        && $byTax['PIS']->withheld && $byTax['COFINS']->withheld && $byTax['PIS']->situation === '01'
        && $byTax['IRRF']->amountMinor === 1500 && $byTax['IRRF']->withheld
        && $byTax['CSLL']->amountMinor === 1000 && $byTax['CSLL']->withheld
        && $byTax['CBS']->amountMinor === 900 && $byTax['CBS']->rate === '0.90' && !$byTax['CBS']->withheld
        && $byTax['CBS']->situation === '000' && $byTax['CBS']->classification === '000001'
        && $byTax['IBS_UF']->amountMinor === 100 && $byTax['IBS_MUN']->amountMinor === 0,
    json_encode(array_map(static fn($x) => $x->toArray(), $facts['taxes'] ?? [])));
$t->record('unreadable or entity XML yields nothing', NfseFiscalTaxes::read('<x/>') === null
    && NfseFiscalTaxes::read('<!DOCTYPE a [<!ENTITY e "x">]><a>&e;</a>') === null, 'null');

$db = \OC::$server->get(\OCP\IDBConnection::class);
$now = time();
$insert = static function (string $table, array $values) use ($db): int {
    $q = $db->getQueryBuilder();
    $q->insert($table);
    foreach ($values as $k => $v) {
        $q->setValue($k, $q->createNamedParameter($v));
    }
    $q->executeStatement();
    return (int)$db->lastInsertId('*PREFIX*' . $table);
};
$seq = random_int(100000, 900000);
$note = static function (int $spaceId, string $key, string $competence, string $environment, ?string $body)
    use ($insert, $cnpj, $now, &$seq, $tag): array {
    $seq++;
    $draft = $insert('lfn_drafts', ['space_id' => $spaceId, 'operation_key' => 'fd:' . $tag . ':' . $seq,
        'request_hash' => hash('sha256', (string)$seq), 'issuer_cnpj' => $cnpj, 'municipality_code' => '3303302',
        'competence' => $competence, 'service_code' => '01.01', 'description' => 'Synthetic service',
        'amount_minor' => 100000, 'status' => 'prepared', 'created_by' => 'lfmaintestA', 'created_at' => $now,
        'company_id' => 1]);
    $sub = $insert('lfn_submissions', ['space_id' => $spaceId, 'company_id' => 1, 'draft_id' => $draft,
        'draft_request_hash' => hash('sha256', 'r' . $seq), 'profile_revision' => 1, 'credential_revision' => 'synthetic',
        'issuer_cnpj' => $cnpj, 'environment' => $environment, 'schema_release' => '1.01', 'dps_serie' => '900',
        'dps_number' => $seq, 'dps_id' => 'DPS' . $tag . $seq, 'status' => 'accepted', 'attempts' => 1,
        'access_key' => $key, 'nfse_number' => (string)$seq, 'issued_at' => $competence . 'T10:00:00-03:00',
        'created_by' => 'lfmaintestA', 'created_at' => $now, 'updated_at' => $now]);
    if ($body !== null) {
        $insert('lfn_fiscal_artifacts', ['submission_id' => $sub, 'space_id' => $spaceId, 'company_id' => 1,
            'draft_id' => $draft, 'kind' => 'nfse_xml', 'media_type' => 'application/xml',
            'sha256' => hash('sha256', $body), 'size_bytes' => strlen($body), 'content_b64' => base64_encode($body),
            'identity_verified' => 1, 'source' => 'consult', 'created_by' => 'lfmaintestA', 'created_at' => $now]);
    }
    return ['draft' => $draft, 'submission' => $sub];
};
$k = static fn(string $suffix): string => 'SYN' . $tag . $suffix;
$n1 = $note($id, $k('A1'), '2026-11-05', 'production', $xml($k('A1'), '1000.00'));
$n2 = $note($id, $k('B2'), '2026-11-20', 'production', null);
$n3 = $note($id, $k('C3'), '2026-11-21', 'production', $xml($k('C3'), '1000.00', false));
$n4 = $note($id, $k('D4'), '2026-11-22', 'production', $xml($k('D4'), '1000.00'));
$note($id, $k('E5'), '2026-11-23', 'restricted', $xml($k('E5'), '1000.00'));
$note($id, $k('F6'), '2026-12-02', 'production', $xml($k('F6'), '1000.00'));
$note($otherId, $k('G7'), '2026-11-10', 'production', $xml($k('G7'), '1000.00'));
// n2 cancelled; n3 replaced by n4 for the same invoice (accepted substitution).
$insert('lfn_fiscal_cancellations', ['submission_id' => $n2['submission'], 'space_id' => $id, 'company_id' => 1,
    'draft_id' => $n2['draft'], 'access_key' => $k('B2'), 'idempotency_sha256' => hash('sha256', 'c' . $tag),
    'request_sha256' => hash('sha256', 'q' . $tag), 'reason_code' => '1', 'reason_text' => 'Synthetic',
    'event_sequence' => 1, 'status' => 'registered', 'attempts' => 1, 'created_by' => 'lfmaintestA',
    'created_at' => $now, 'updated_at' => $now]);
$link = static fn(array $n, string $slot, ?int $replaces, string $status) => $insert('lfn_invoice_nfse', [
    'space_id' => $id, 'company_id' => 1, 'document_id' => 424242, 'draft_id' => $n['draft'], 'issuer_cnpj' => $cnpj,
    'kind' => 'invoice', 'slot' => $slot, 'status' => $status, 'competence' => '2026-11-21', 'amount_minor' => 100000,
    'facts' => '{}', 'replaces_id' => $replaces, 'created_by' => 'lfmaintestA', 'created_at' => $now, 'updated_at' => $now]);
$original = $link($n3, 'primary', null, 'accepted');
$link($n4, 'substitution', $original, 'submitted');

$root = '/spaces/' . $id . '/fiscal-documents?source=nfse.national&from=2026-11-01&to=2026-11-30';
$t->check('only production notes of the workspace and range, ordered by key', $a, 'GET', $root, null, 200,
    static function (array $r) use ($k): bool {
        return array_column($r['documents'], 'key') === [$k('A1'), $k('B2'), $k('C3'), $k('D4')];
    });
$t->check('statuses, totals, taker and invoice link', $a, 'GET', $root, null, 200,
    static function (array $r) use ($k, $cnpj, $taker): bool {
        $d = array_column($r['documents'], null, 'key');
        return $d[$k('A1')]['status'] === 'authorized' && $d[$k('B2')]['status'] === 'cancelled'
            && $d[$k('C3')]['status'] === 'replaced' && $d[$k('D4')]['status'] === 'authorized'
            && $d[$k('A1')]['model'] === 'nfse' && $d[$k('A1')]['direction'] === 'outbound'
            && $d[$k('A1')]['issuerTaxId'] === $cnpj && $d[$k('A1')]['counterpartyTaxId'] === $taker
            && $d[$k('A1')]['totalMinor'] === 100000 && $d[$k('A1')]['competence'] === '2026-11-05'
            && $d[$k('A1')]['issuedAt'] === (new \DateTimeImmutable('2026-11-05T13:00:00Z'))->getTimestamp()
            && $d[$k('C3')]['invoiceId'] === 424242 && $d[$k('D4')]['invoiceId'] === 424242
            && $d[$k('A1')]['invoiceId'] === null;
    });
$t->check('taxes travel with the document; no XML means no taxes', $a, 'GET', $root, null, 200,
    static function (array $r) use ($k): bool {
        $d = array_column($r['documents'], null, 'key');
        $taxes = array_column($d[$k('A1')]['taxes'], null, 'tax');
        return count($d[$k('A1')]['taxes']) === 8 && $taxes['CBS']['amountMinor'] === 900
            && $taxes['ISS']['withheld'] === true && $d[$k('B2')]['taxes'] === []
            && !in_array('CBS', array_column($d[$k('C3')]['taxes'], 'tax'), true);
    });
$t->check('cursor continues after the key', $a, 'GET', $root . '&afterKey=' . $k('B2'), null, 200,
    static fn(array $r): bool => array_column($r['documents'], 'key') === [$k('C3'), $k('D4')]);
$t->check('other user cannot read the workspace documents', $b, 'GET', $root, null, 404);
$t->check('sibling workspace sees only its own note', $b, 'GET',
    '/spaces/' . $otherId . '/fiscal-documents?source=nfse.national&from=2026-11-01&to=2026-11-30', null, 200,
    static fn(array $r): bool => array_column($r['documents'], 'key') === [$k('G7')]);
$t->finish();
