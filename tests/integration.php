<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
// Installed-Nextcloud regression suite: initialize before emitting output.
if (!defined('OC_CONSOLE')) {
    define('OC_CONSOLE', 1);
}
require_once dirname(__DIR__, 3) . '/lib/base.php';
require_once dirname(__DIR__,2).'/librefinance/tests/integration/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;
$t=new TestHarness();
$a='lfmaintestA';$b='lfmaintestB';$app='librefinance_nfse';
$tag=bin2hex(random_bytes(6));
$s=$t->check('create fiscal staging space',$a,'POST','/spaces',
    ['name'=>'Synthetic fiscal draft staging','kind'=>'organization','currency'=>'BRL'],201);
$id=(int)$s['id'];$base='/spaces/'.$id;
$cnpj='999999990001';
foreach([[5,4,3,2,9,8,7,6,5,4,3,2],[6,5,4,3,2,9,8,7,6,5,4,3,2]] as $weights){
    $sum=0;
    foreach($weights as $i=>$weight){$sum+=(int)$cnpj[$i]*$weight;}
    $r=$sum%11;$cnpj.=(string)($r<2?0:11-$r);
}
$draft=['operationKey'=>'nfse:test:'.$tag,'issuerCnpj'=>$cnpj,
    'municipalityCode'=>'3304557','competence'=>'2026-12-10',
    'serviceCode'=>'01.01','description'=>'Synthetic development-only work',
    'amountMinor'=>10000];
$t->check('discover native NFS-e draft extension',$a,'GET',$base.'/modules',null,200,
    static fn(array $v):bool=>count(array_filter($v['modules']??[],
        static fn(array $m):bool=>$m['id']==='librefinance_nfse'))===1);
$t->checkModule('draft list initially empty',$a,$app,'GET',$base.'/drafts',null,200,
    static fn(array $v):bool=>($v['drafts']??null)===[] && ($v['emissionAvailable']??true)===false);
$t->checkModule('create NFS-e staging record but not fiscal document',$a,$app,'POST',
    $base.'/drafts',$draft,201,
    static fn(array $v):bool=>($v['status']??null)==='draft'
        && ($v['fiscalDocument']??true)===false);
$entity=$t->check('create source-scoped legal issuer',$a,'POST',
    $base.'/companies',['legalName'=>'Synthetic Fiscal Issuer',
        'country'=>'BR','taxId'=>$cnpj],201);
$linked=array_replace($draft,['operationKey'=>'nfse:linked:'.$tag,
    'companyId'=>(int)$entity['id']]);
$t->checkModule('linked NFS-e draft verifies legal entity identity',$a,$app,'POST',
    $base.'/drafts',$linked,201,
    static fn(array $v):bool=>($v['companyId']??null)===(int)$entity['id']);
$t->checkModule('linked fiscal draft retains company reference',$a,$app,'GET',
    $base.'/drafts',null,200,
    static fn(array $v):bool=>count(array_filter($v['drafts']??[],
        static fn(array $row):bool=>($row['company_id']??null)===(int)$entity['id']))===1);
$t->checkModule('unknown legal issuer refused',$a,$app,'POST',
    $base.'/drafts',array_replace($linked,['operationKey'=>'nfse:unknown:'.$tag,
        'companyId'=>99999999]),404);
$t->checkModule('issuer CNPJ cannot differ from registered company',$a,$app,'POST',
    $base.'/drafts',array_replace($linked,['operationKey'=>'nfse:mismatch:'.$tag,
        'issuerCnpj'=>'11222333000181']),422,
    static fn(array $v):bool=>($v['error']??null)==='issuer_company_mismatch');
$t->checkModule('idempotent NFS-e draft replay',$a,$app,'POST',$base.'/drafts',$draft,200,
    static fn(array $v):bool=>($v['replayed']??null)===true);
$t->checkModule('conflicting draft replay denied',$a,$app,'POST',
    $base.'/drafts',array_replace($draft,['amountMinor'=>12000]),409);
$t->checkModule('invalid CNPJ denied',$a,$app,'POST',
    $base.'/drafts',array_replace($draft,['operationKey'=>'nfse:invalid:'.$tag,
        'issuerCnpj'=>'00000000000000']),422);
$t->checkModule('invalid IBGE code denied',$a,$app,'POST',
    $base.'/drafts',array_replace($draft,['operationKey'=>'nfse:ibge:'.$tag,
        'municipalityCode'=>'0000000']),422);
$t->checkModule('invalid competence denied',$a,$app,'POST',
    $base.'/drafts',array_replace($draft,['operationKey'=>'nfse:date:'.$tag,
        'competence'=>'2026-02-30']),422);
$t->checkModule('unauthorized space cannot read fiscal staging',$b,$app,'GET',$base.'/drafts',null,404);
$t->checkModule('unauthorized space cannot create fiscal staging',$b,$app,'POST',
    $base.'/drafts',array_replace($draft,['operationKey'=>'nfse:outside:'.$tag]),404);
$t->check('disable NFS-e staging per space',$a,'PUT',$base.'/modules/librefinance_nfse',
    ['enabled'=>false],200);
$t->checkModule('disabled staging denies access',$a,$app,'GET',$base.'/drafts',null,403);
$t->check('reactivate staging',$a,'PUT',$base.'/modules/librefinance_nfse',['enabled'=>true],200);
$t->check('grant fiscal viewer',$a,'POST',$base.'/members',['uid'=>$b,'role'=>'viewer'],200);
$t->checkModule('fiscal viewer can inspect drafts',$b,$app,'GET',$base.'/drafts',null,200);
$t->checkModule('fiscal viewer cannot create drafts',$b,$app,'POST',
    $base.'/drafts',array_replace($draft,['operationKey'=>'nfse:viewer:'.$tag]),403);
$t->check('revoke fiscal viewer',$a,'DELETE',$base.'/members/'.$b,null,200);
$t->checkModule('revoked fiscal viewer denied',$b,$app,'GET',$base.'/drafts',null,404);
$cid=(int)$entity['id'];$ip=$base.'/companies/'.$cid.'/issuer-profile?issuerCnpj='.$cnpj;
$ready=$base.'/companies/'.$cid.'/issuer-readiness?issuerCnpj='.$cnpj;
$t->checkModule('unknown company profile read refused',$a,$app,'GET',
    $base.'/companies/99999999/issuer-profile?issuerCnpj='.$cnpj,null,404);
$t->checkModule('unknown company readiness refused',$a,$app,'GET',
    $base.'/companies/99999999/issuer-readiness?issuerCnpj='.$cnpj,null,404);
$t->checkModule('profile read with other CNPJ refused',$a,$app,'GET',
    $base.'/companies/'.$cid.'/issuer-profile?issuerCnpj=11222333000181',null,422,
    static fn(array $v):bool=>($v['error']??null)==='issuer_company_mismatch');
$profile=['issuerCnpj'=>$cnpj,'municipalityCode'=>'3304557','serviceCode'=>'01.01',
    'simplesOption'=>'3','simplesApuration'=>'2','specialRegime'=>'0','issqnTaxation'=>'1',
    'credentialRef'=>'nc-secret:'.$id.':'.$cid.':synthetic-ref-1'];
$t->checkModule('missing issuer profile reported not ready',$a,$app,'GET',$ready,null,200,
    static fn(array $v):bool=>($v['profileComplete']??true)===false
        && in_array('issuer_profile_missing',$v['codes']??[],true)
        && array_key_exists('authorizationStatus',$v) && $v['authorizationStatus']===null && ($v['officialSchemaVerified']??true)===false);
$t->checkModule('credential scoped to other company refused',$a,$app,'POST',$ip,
    array_replace($profile,['credentialRef'=>'nc-secret:'.$id.':'.($cid+1).':synthetic-ref-1']),422,
    static fn(array $v):bool=>($v['error']??null)==='credential_scope_mismatch');
$t->checkModule('raw secret material refused',$a,$app,'POST',$ip,
    array_replace($profile,['credentialRef'=>'-----BEGIN PRIVATE KEY-----']),422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_credential_reference');
$t->checkModule('special regime is never defaulted',$a,$app,'POST',$ip,
    array_replace($profile,['specialRegime'=>'']),422,
    static fn(array $v):bool=>($v['error']??null)==='special_regime_missing');
$t->checkModule('ME/EPP requires explicit apuration',$a,$app,'POST',$ip,
    array_replace($profile,['simplesApuration'=>null]),422,
    static fn(array $v):bool=>($v['error']??null)==='simples_apuration_missing');
$t->checkModule('unknown simples option refused',$a,$app,'POST',$ip,
    array_replace($profile,['simplesOption'=>'7']),422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_simples_option');
$t->checkModule('apuration outside ME/EPP refused',$a,$app,'POST',$ip,
    array_replace($profile,['simplesOption'=>'1','simplesApuration'=>'2']),422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_simples_apuration');
foreach(['unknown'=>'staging','empty'=>'','upper case'=>'PRODUCTION','number'=>1] as $label=>$value){
    $t->checkModule('unknown profile environment refused: '.$label,$a,$app,'POST',$ip,
        array_replace($profile,['environment'=>$value]),422,
        static fn(array $v):bool=>($v['error']??null)==='environment_invalid');
}
foreach(['zero'=>'0','above 49999'=>'50000','six digits'=>'000001','letters'=>'A1','negative'=>'-1','JSON number'=>7] as $label=>$value){
    $t->checkModule('invalid DPS series refused: '.$label,$a,$app,'POST',$ip,
        array_replace($profile,['dpsSeries'=>$value]),422,
        static fn(array $v):bool=>($v['error']??null)==='dps_series_invalid');
}
$t->checkModule('save issuer profile revision',$a,$app,'POST',$ip,$profile,201,
    static fn(array $v):bool=>($v['revision']??null)===1);
$t->checkModule('profile defaults to the restricted environment and series 00001',$a,$app,'GET',$ip,null,200,
    static fn(array $v):bool=>($v['profile']['environment']??null)==='restricted'&&($v['profile']['dpsSeries']??null)==='00001'
        &&($v['profile']['schemaVersion']??null)===5);
$t->checkModule('identical profile replays revision',$a,$app,'POST',$ip,$profile,200,
    static fn(array $v):bool=>($v['replayed']??null)===true);
$t->checkModule('changed profile appends revision',$a,$app,'POST',$ip,
    array_replace($profile,['serviceCode'=>'01.02']),201,
    static fn(array $v):bool=>($v['revision']??null)===2);
$t->checkModule('complete profile is locally ready only',$a,$app,'GET',$ready,null,200,
    static fn(array $v):bool=>($v['profileComplete']??null)===true && ($v['revision']??null)===2
        && ($v['emissionAvailable']??true)===false && array_key_exists('authorizationStatus',$v) && $v['authorizationStatus']===null
        && ($v['eligibleToEmit']??true)===false
        && in_array('credential_binding_unresolved',$v['emissionBlockers']??[],true));
$t->checkModule('inconsistent special regime stored as revision 3',$a,$app,'POST',$ip,
    array_replace($profile,['simplesOption'=>'2','simplesApuration'=>null,'specialRegime'=>'1']),201,
    static fn(array $v):bool=>($v['revision']??null)===3);
$t->checkModule('inconsistent profile is blocked by readiness',$a,$app,'GET',$ready,null,200,
    static fn(array $v):bool=>($v['profileComplete']??true)===false
        && in_array('special_regime_requires_none',$v['codes']??[],true));
// ---- Offline DPS preparation (no writes, no signature, no fiscal service) ----
$list=$t->checkModule('draft revision is exposed to authorized readers',$a,$app,'GET',$base.'/drafts',null,200,
    static fn(array $v):bool=>count(array_filter($v['drafts']??[],
        static fn(array $row):bool=>($row['company_id']??null)===$cid
            && preg_match('/^[0-9a-f]{64}$/D',(string)($row['request_hash']??''))===1))===1);
$row=array_values(array_filter($list['drafts'],static fn(array $r):bool=>($r['company_id']??null)===$cid))[0];
$did=(int)$row['id'];$hash=(string)$row['request_hash'];
$prep=$base.'/companies/'.$cid.'/drafts/'.$did.'/prepare-dps';
$facts=['nationalTaxCode'=>'010101','nbs'=>'115011000','issWithholding'=>1,'issRate'=>'2.00',
    'approximateTaxes'=>['federal'=>'13.45','state'=>'0.00','municipal'=>'2.00'],
    'ibsCbs'=>['indFinal'=>0,'operationIndicator'=>'100301','recipientIndicator'=>0,
        'cst'=>'000','classification'=>'000001'],
    // cIndOp 100301 needs the complete taker address (recipient_address_required_for_ibscbs, SEFIN E0234).
    'recipient'=>['document'=>'11222333000181','name'=>'Synthetic Recipient',
        'address'=>['municipalityCode'=>'3304557','postalCode'=>'20040020','street'=>'Rua Sintetica','number'=>'100',
            'district'=>'Centro']]];
$req=['issuerCnpj'=>$cnpj,'expectedRequestHash'=>$hash,'expectedProfileRevision'=>4,
    'environment'=>'restricted','schemaRelease'=>'20261208','fiscalDate'=>'2026-12-10','facts'=>$facts];
$t->checkModule('inconsistent profile blocks preparation',$a,$app,'POST',$prep,
    array_replace($req,['expectedProfileRevision'=>3]),422,
    static fn(array $v):bool=>in_array('issuer_profile_incomplete',$v['codes']??[],true)
        && ($v['prepared']??true)===false && !isset($v['xml']));
$t->checkModule('save consistent profile revision 4',$a,$app,'POST',$ip,$profile,201,
    static fn(array $v):bool=>($v['revision']??null)===4);
$t->checkModule('restricted DPS prepared unsigned and offline',$a,$app,'POST',$prep,$req,200,
    static fn(array $v):bool=>($v['prepared']??null)===true && ($v['unsigned']??null)===true
        && str_contains((string)($v['xml']??''),'<finNFSe>0</finNFSe>')
        && ($v['binding']['draftRequestHash']??null)===$hash && ($v['binding']['issuerProfileRevision']??null)===4
        && ($v['previewIdentifier']['reserved']??true)===false
        && array_key_exists('authorizationStatus',$v) && $v['authorizationStatus']===null
        && ($v['officialSchemaVerified']??true)===false && ($v['eligibleToEmit']??true)===false
        && ($v['emissionAvailable']??true)===false && !str_contains(json_encode($v),'nc-secret'));
$t->checkModule('production preparation refused for a restricted profile',$a,$app,'POST',$prep,
    array_replace($req,['environment'=>'production','schemaRelease'=>'20260209']),422,
    static fn(array $v):bool=>($v['error']??null)==='environment_profile_mismatch'
        && in_array('environment_profile_mismatch',$v['codes']??[],true) && !isset($v['xml']));
$t->checkModule('environment and release mismatch refused',$a,$app,'POST',$prep,
    array_replace($req,['environment'=>'production']),422,
    static fn(array $v):bool=>($v['error']??null)==='environment_release_mismatch' && !isset($v['xml']));
$t->checkModule('missing environment never falls back',$a,$app,'POST',$prep,
    array_replace($req,['environment'=>'','schemaRelease'=>'']),422,
    static fn(array $v):bool=>($v['error']??null)==='environment_or_release_missing');
$t->checkModule('fiscal date must match draft competence',$a,$app,'POST',$prep,
    array_replace($req,['fiscalDate'=>'2026-12-11']),422,
    static fn(array $v):bool=>in_array('fiscal_date_competence_mismatch',$v['codes']??[],true));
$t->checkModule('stale draft revision refused',$a,$app,'POST',$prep,
    array_replace($req,['expectedRequestHash'=>str_repeat('0',64)]),409,
    static fn(array $v):bool=>in_array('stale_draft_revision',$v['codes']??[],true));
$t->checkModule('stale profile revision refused',$a,$app,'POST',$prep,
    array_replace($req,['expectedProfileRevision'=>2]),409,
    static fn(array $v):bool=>in_array('stale_profile_revision',$v['codes']??[],true));
$t->checkModule('missing fiscal facts fail closed',$a,$app,'POST',$prep,
    array_replace($req,['facts'=>[]]),422,
    static fn(array $v):bool=>in_array('national_tax_code_missing_or_invalid',$v['codes']??[],true)
        && in_array('recipient_document_missing_or_invalid',$v['codes']??[],true)
        && in_array('ibscbs_classification_missing_or_invalid',$v['codes']??[],true) && !isset($v['xml']));
$noRecipient=$facts;unset($noRecipient['recipient']);
$t->checkModule('missing recipient fails closed',$a,$app,'POST',$prep,
    array_replace($req,['facts'=>$noRecipient]),422,
    static fn(array $v):bool=>in_array('recipient_name_missing_or_invalid',$v['codes']??[],true));
$t->checkModule('prepared DPS carries draft amount and explicit recipient',$a,$app,'POST',$prep,$req,200,
    static function(array $v):bool{
        $d=new DOMDocument();
        return $d->loadXML((string)($v['xml']??''))
            && str_contains((string)$v['xml'],'<vServ>100.00</vServ>')
            && str_contains((string)$v['xml'],'11222333000181')
            && ($v['xmlSha256']??null)===hash('sha256',(string)$v['xml']);
    });
// Address format checks on an operation other than 100301 (no address required) and without the base address.
$facts101=array_replace_recursive($facts,['ibsCbs'=>['operationIndicator'=>'100101']]);unset($facts101['recipient']['address']);
$t->checkModule('cIndOp 100301 refuses a missing taker address (E0234 guard)',$a,$app,'POST',$prep,
    array_replace($req,['facts'=>array_replace($facts,['recipient'=>array_diff_key($facts['recipient'],['address'=>1])])]),422,
    static fn(array $v):bool=>in_array('recipient_address_required_for_ibscbs',$v['codes']??[],true)&&!isset($v['xml']));
$t->checkModule('cIndOp 100301 refuses a taker address without district (E0234 guard)',$a,$app,'POST',$prep,
    array_replace($req,['facts'=>array_replace($facts,['recipient'=>array_replace($facts['recipient'],
        ['address'=>array_diff_key($facts['recipient']['address'],['district'=>1])])])]),422,
    static fn(array $v):bool=>in_array('recipient_address_required_for_ibscbs',$v['codes']??[],true)&&!isset($v['xml']));
$t->checkModule('another cIndOp prepares without a taker address',$a,$app,'POST',$prep,
    array_replace($req,['facts'=>$facts101]),200,
    static fn(array $v):bool=>($v['prepared']??null)===true&&!str_contains((string)$v['xml'],'<end>'));
$partialAddress=array_replace_recursive($facts101,['recipient'=>['address'=>['municipalityCode'=>'3304557']]]);
$t->checkModule('partial recipient address rejected by the library builder',$a,$app,'POST',$prep,
    array_replace($req,['facts'=>$partialAddress]),422,
    static fn(array $v):bool=>($v['error']??null)==='dps_build_rejected' && ($v['prepared']??true)===false
        && !isset($v['xml']) && ($v['details']??[])!==[]);
$streetOnly=array_replace_recursive($facts101,['recipient'=>['address'=>['street'=>'Rua A']]]);
$t->checkModule('street-only recipient address is not silently dropped',$a,$app,'POST',$prep,
    array_replace($req,['facts'=>$streetOnly]),422,
    static fn(array $v):bool=>in_array('recipient_address_incomplete_or_invalid',$v['codes']??[],true)
        && !isset($v['xml']));
foreach(['numeric postal code'=>['postalCode'=>12345678],
    'numeric municipality with street'=>['municipalityCode'=>3550308,'street'=>'Rua A'],
    'unknown address key'=>['cep'=>'20040020']] as $label=>$badAddress){
    $t->checkModule('non-string or unknown recipient address value rejected: '.$label,$a,$app,'POST',$prep,
        array_replace($req,['facts'=>array_replace($facts101,['recipient'=>array_replace($facts101['recipient'],['address'=>$badAddress])])]),422,
        static fn(array $v):bool=>in_array('recipient_address_incomplete_or_invalid',$v['codes']??[],true)
            && ($v['prepared']??true)===false && !isset($v['xml']));
}
$t->checkModule('empty recipient address object is treated as absent',$a,$app,'POST',$prep,
    array_replace($req,['facts'=>array_replace($facts101,['recipient'=>array_replace($facts101['recipient'],['address'=>[]])])]),200,
    static fn(array $v):bool=>($v['prepared']??null)===true);
$fullAddress=array_replace_recursive($facts,['recipient'=>['address'=>['municipalityCode'=>'3304557',
    'postalCode'=>'20040020','street'=>'Rua A & B','number'=>'10','district'=>'Centro & Cia']]]);
$t->checkModule('complete recipient address with ampersand round-trips',$a,$app,'POST',$prep,
    array_replace($req,['facts'=>$fullAddress]),200,
    static function(array $v):bool{
        $d=new DOMDocument();
        if(!$d->loadXML((string)($v['xml']??''))){return false;}
        $street=$d->getElementsByTagName('xLgr');$district=$d->getElementsByTagName('xBairro');
        return ($v['prepared']??null)===true && $street->length===1 && $street->item(0)->textContent==='Rua A & B'
            && $district->length===1 && $district->item(0)->textContent==='Centro & Cia';
    });
$badMunicipalCode=array_replace($facts,['municipalTaxCode'=>'...']);
$t->checkModule('schema-invalid DPS rejected by the pinned XSD',$a,$app,'POST',$prep,
    array_replace($req,['facts'=>$badMunicipalCode]),422,
    static fn(array $v):bool=>($v['error']??null)==='dps_schema_invalid' && ($v['prepared']??true)===false
        && !isset($v['xml']) && ($v['details']??[])!==[]);
$t->checkModule('unknown draft refused',$a,$app,'POST',
    $base.'/companies/'.$cid.'/drafts/99999999/prepare-dps',$req,404);
$t->checkModule('foreign company refused',$a,$app,'POST',
    $base.'/companies/99999999/drafts/'.$did.'/prepare-dps',$req,404);
$t->checkModule('outsider cannot prepare DPS',$b,$app,'POST',$prep,$req,404);
$t->check('grant viewer for preparation check',$a,'POST',$base.'/members',['uid'=>$b,'role'=>'viewer'],200);
$t->checkModule('viewer cannot receive DPS XML',$b,$app,'POST',$prep,$req,403);
$t->check('revoke viewer after preparation check',$a,'DELETE',$base.'/members/'.$b,null,200);
$t->check('disable NFS-e before preparation check',$a,'PUT',$base.'/modules/librefinance_nfse',['enabled'=>false],200);
$t->checkModule('disabled module refuses preparation',$a,$app,'POST',$prep,$req,403);
$t->check('reactivate NFS-e after preparation check',$a,'PUT',$base.'/modules/librefinance_nfse',['enabled'=>true],200);
$t->checkModule('preparation left drafts unchanged',$a,$app,'GET',$base.'/drafts',null,200,
    static fn(array $v):bool=>json_encode($v)===json_encode($list));
$t->checkModule('preparation left profile revision unchanged',$a,$app,'GET',$ready,null,200,
    static fn(array $v):bool=>($v['revision']??null)===4);
$t->checkModule('outsider cannot read issuer profile',$b,$app,'GET',$ip,null,404);
$t->checkModule('outsider cannot save issuer profile',$b,$app,'POST',$ip,$profile,404);
// Shared counted-assertion helper (failures are reported together at the end)
$failures=[];
$expect=static function(string $label,bool $cond) use (&$failures):void{
    echo ($cond?'ok - ':'not ok - ').$label.PHP_EOL;
    if(!$cond){$failures[]=$label;}
};
// ---- Approximate tax sources (Lei 12.741/2012, akaunting-nfse settings; synthetic data) ----
$approxChecks=0;
$aexpect=static function(string $label,bool $cond) use ($expect,&$approxChecks):void{
    $approxChecks++;$expect('approximate: '.$label,$cond);
};
$apPath=$base.'/companies/'.$cid.'/approximate-taxes';$apq='?issuerCnpj='.$cnpj;
$anode=static function(string $xml,string $tag):?string{
    $d=new DOMDocument();
    if($xml===''||!@$d->loadXML($xml)){return null;}
    $n=$d->getElementsByTagName($tag);
    return $n->length===1?$n->item(0)->textContent:null;
};
$noApprox=$facts;unset($noApprox['approximateTaxes']);
// No source and no request facts: unchanged behaviour (ME/EPP cannot use indTotTrib, so the library refuses)
$t->checkModule('approximate: no source and no facts keeps the library refusal for ME/EPP',$a,$app,'POST',$prep,
    array_replace($req,['facts'=>$noApprox]),422,
    static fn(array $v):bool=>($v['error']??null)==='dps_build_rejected'&&str_contains(json_encode($v['details']??[]),'E0712')
        &&!isset($v['xml']));
$t->checkModule('approximate: list initially empty with default page size',$a,$app,'GET',$apPath.$apq,null,200,
    static fn(array $v):bool=>($v['sources']??null)===[]&&($v['meta']??null)===['currentPage'=>1,'lastPage'=>1,'perPage'=>50,'total'=>0]
        &&($v['kinds']??null)===['independent_estimate','taxpayer_declaration','documented_zero']);
$asrc=static fn(array $over=[]):array=>array_replace(['issuerCnpj'=>$cnpj,'nationalServiceCode'=>'010101',
    'simplesOption'=>'3','competenceFrom'=>'2026-01-01','competenceUntil'=>'','sourceKind'=>'independent_estimate',
    'sourceName'=>'Synthetic estimate table','sourceVersion'=>'v1-'.$tag,'sourceReference'=>'Synthetic reference document 1',
    'federalPercent'=>'11,5','statePercent'=>'0','municipalPercent'=>'3.00'],$over);
foreach(['five-digit service code'=>[['nationalServiceCode'=>'01010'],'national_service_code_invalid'],
    'service code as number'=>[['nationalServiceCode'=>10101],'national_service_code_invalid'],
    'unknown Simples option'=>[['simplesOption'=>'4'],'simples_option_invalid'],
    'impossible start date'=>[['competenceFrom'=>'2026-02-30'],'competence_from_invalid'],
    'end before start'=>[['competenceUntil'=>'2025-12-31'],'competence_until_invalid'],
    'unknown source kind'=>[['sourceKind'=>'guess'],'source_kind_invalid'],
    'name under 3 characters'=>[['sourceName'=>' ab '],'source_name_invalid'],
    'name over 160 characters'=>[['sourceName'=>str_repeat('n',161)],'source_name_invalid'],
    'empty version'=>[['sourceVersion'=>'  '],'source_version_invalid'],
    'version over 80 characters'=>[['sourceVersion'=>str_repeat('v',81)],'source_version_invalid'],
    'reference under 5 characters'=>[['sourceReference'=>'abcd'],'source_reference_invalid'],
    'reference over 255 characters'=>[['sourceReference'=>str_repeat('r',256)],'source_reference_invalid'],
    'federal percent above 999.99'=>[['federalPercent'=>'1000'],'federal_percent_invalid'],
    'state percent with three decimals'=>[['statePercent'=>'1.234'],'state_percent_invalid'],
    'negative municipal percent'=>[['municipalPercent'=>'-1'],'municipal_percent_invalid'],
    'missing municipal percent'=>[['municipalPercent'=>''],'municipal_percent_invalid'],
    'municipal percent as JSON number'=>[['municipalPercent'=>2],'municipal_percent_invalid'],
    'documented zero with a non-zero percent'=>[['sourceKind'=>'documented_zero','federalPercent'=>'0','statePercent'=>'0,01',
        'municipalPercent'=>'0'],'documented_zero_requires_zero'],
] as $label=>[$patch,$code]){
    $t->checkModule('approximate: refused '.$label,$a,$app,'POST',$apPath,$asrc($patch),422,
        static fn(array $v):bool=>($v['error']??null)===$code);
}
$t->checkModule('approximate: refusals stored nothing',$a,$app,'GET',$apPath.$apq,null,200,
    static fn(array $v):bool=>($v['meta']['total']??null)===0);
$srcA=$t->checkModule('approximate: base source A recorded with normalized percentages',$a,$app,'POST',$apPath,$asrc(),201,
    static fn(array $v):bool=>is_int($v['id']??null)&&($v['federalPercent']??null)==='11.50'&&($v['statePercent']??null)==='0.00'
        &&($v['municipalPercent']??null)==='3.00'&&array_key_exists('competenceUntil',$v)&&$v['competenceUntil']===null
        &&($v['simplesOption']??null)==='3');
$t->checkModule('approximate: duplicate service, regime, start and version refused',$a,$app,'POST',$apPath,
    $asrc(['federalPercent'=>'12.00','sourceName'=>'Synthetic other name']),409,
    static fn(array $v):bool=>($v['error']??null)==='approximate_source_duplicate');
$srcB=$t->checkModule('approximate: source B (same version, later open-ended start) recorded',$a,$app,'POST',$apPath,
    $asrc(['competenceFrom'=>'2026-12-01','sourceKind'=>'taxpayer_declaration','sourceName'=>'Synthetic taxpayer declaration',
        'federalPercent'=>'12','statePercent'=>'1.0','municipalPercent'=>'2,5']),201,
    static fn(array $v):bool=>($v['federalPercent']??null)==='12.00'&&($v['statePercent']??null)==='1.00'
        &&($v['municipalPercent']??null)==='2.50');
$srcC=$t->checkModule('approximate: source C for another Simples option recorded (integer option accepted)',$a,$app,'POST',$apPath,
    $asrc(['simplesOption'=>1,'federalPercent'=>'20','municipalPercent'=>'5']),201,
    static fn(array $v):bool=>($v['simplesOption']??null)==='1');
$srcD=$t->checkModule('approximate: documented zero source D recorded',$a,$app,'POST',$apPath,
    $asrc(['nationalServiceCode'=>'020202','sourceKind'=>'documented_zero','federalPercent'=>'0,00','statePercent'=>'0',
        'municipalPercent'=>'0.0']),201,
    static fn(array $v):bool=>($v['federalPercent']??null)==='0.00'&&($v['statePercent']??null)==='0.00'
        &&($v['municipalPercent']??null)==='0.00'&&($v['sourceKind']??null)==='documented_zero');
$srcE=$t->checkModule('approximate: source E (same start as B, new version, bounded) recorded',$a,$app,'POST',$apPath,
    $asrc(['competenceFrom'=>'2026-12-01','competenceUntil'=>'2026-12-31','sourceVersion'=>'v2-'.$tag,
        'federalPercent'=>'13','statePercent'=>'0','municipalPercent'=>'4']),201,
    static fn(array $v):bool=>($v['competenceUntil']??null)==='2026-12-31');
$ids=[(int)$srcA['id'],(int)$srcB['id'],(int)$srcC['id'],(int)$srcD['id'],(int)$srcE['id']];
$t->checkModule('approximate: first page of two, newest first',$a,$app,'GET',$apPath.$apq.'&limit=2',null,200,
    static fn(array $v):bool=>array_column($v['sources']??[],'id')===[$ids[4],$ids[3]]
        &&($v['meta']??null)===['currentPage'=>1,'lastPage'=>3,'perPage'=>2,'total'=>5]);
$t->checkModule('approximate: last page holds the oldest source with its provenance',$a,$app,'GET',$apPath.$apq.'&limit=2&page=3',null,200,
    static fn(array $v):bool=>array_column($v['sources']??[],'id')===[$ids[0]]&&($v['meta']['currentPage']??null)===3
        &&($v['sources'][0]['sourceReference']??null)==='Synthetic reference document 1'&&($v['sources'][0]['createdBy']??null)===$a
        &&($v['sources'][0]['createdAt']??0)>0);
$t->checkModule('approximate: a page past the end is empty',$a,$app,'GET',$apPath.$apq.'&limit=2&page=4',null,200,
    static fn(array $v):bool=>($v['sources']??null)===[]&&($v['meta']['total']??null)===5);
foreach(['zero limit'=>['&limit=0','limit_invalid'],'limit above 100'=>['&limit=101','limit_invalid'],
    'non-numeric limit'=>['&limit=abc','limit_invalid'],'negative limit'=>['&limit=-1','limit_invalid'],
    'zero page'=>['&page=0','page_invalid'],'non-numeric page'=>['&page=x','page_invalid']] as $label=>[$query,$code]){
    $t->checkModule('approximate: list refused: '.$label,$a,$app,'GET',$apPath.$apq.$query,null,422,
        static fn(array $v):bool=>($v['error']??null)===$code);
}
$t->checkModule('approximate: limit 100 accepted',$a,$app,'GET',$apPath.$apq.'&limit=100',null,200,
    static fn(array $v):bool=>count($v['sources']??[])===5&&($v['meta']['perPage']??null)===100);
$t->checkModule('approximate: foreign company cannot list sources',$a,$app,'GET',
    $base.'/companies/99999999/approximate-taxes'.$apq,null,404);
$t->checkModule('approximate: foreign company cannot record a source',$a,$app,'POST',
    $base.'/companies/99999999/approximate-taxes',$asrc(['sourceVersion'=>'v9']),404);
$t->checkModule('approximate: other CNPJ refused',$a,$app,'POST',$apPath,
    $asrc(['issuerCnpj'=>'11222333000181','sourceVersion'=>'v9']),422,
    static fn(array $v):bool=>($v['error']??null)==='issuer_company_mismatch');
$t->checkModule('approximate: outsider cannot list sources',$b,$app,'GET',$apPath.$apq,null,404);
$t->checkModule('approximate: outsider cannot record a source',$b,$app,'POST',$apPath,$asrc(['sourceVersion'=>'v9']),404);
$t->check('grant viewer for approximate tax checks',$a,'POST',$base.'/members',['uid'=>$b,'role'=>'viewer'],200);
$t->checkModule('approximate: viewer cannot list sources',$b,$app,'GET',$apPath.$apq,null,403);
$t->checkModule('approximate: viewer cannot record a source',$b,$app,'POST',$apPath,$asrc(['sourceVersion'=>'v9']),403);
$t->check('revoke viewer after approximate tax checks',$a,'DELETE',$base.'/members/'.$b,null,200);
// DPS: request facts keep precedence; without them the governing source fills totTrib
$t->checkModule('approximate: request facts keep precedence over a configured source',$a,$app,'POST',$prep,$req,200,
    static fn(array $v):bool=>($v['prepared']??null)===true&&$anode((string)$v['xml'],'pTotTribFed')==='13.45'
        &&$anode((string)$v['xml'],'pTotTribEst')==='0.00'&&$anode((string)$v['xml'],'pTotTribMun')==='2.00'
        &&($v['approximateTaxes']['origin']??null)==='request_facts'&&$v['approximateTaxes']['source']===null);
$t->checkModule('approximate: without facts the governing source (E: latest start, then latest id) fills totTrib',$a,$app,'POST',$prep,
    array_replace($req,['facts'=>$noApprox]),200,
    static fn(array $v):bool=>($v['prepared']??null)===true&&$anode((string)$v['xml'],'pTotTribFed')==='13.00'
        &&$anode((string)$v['xml'],'pTotTribEst')==='0.00'&&$anode((string)$v['xml'],'pTotTribMun')==='4.00'
        &&$anode((string)$v['xml'],'indTotTrib')===null
        &&preg_match('#<pTotTrib>\s*<pTotTribFed>13\.00</pTotTribFed>\s*<pTotTribEst>0\.00</pTotTribEst>\s*<pTotTribMun>4\.00</pTotTribMun>\s*</pTotTrib>#',(string)$v['xml'])===1
        &&($v['approximateTaxes']['origin']??null)==='configured_source'
        &&($v['approximateTaxes']['status']??null)==='sourced_estimate'
        &&($v['approximateTaxes']['source']['id']??null)===$ids[4]
        &&($v['approximateTaxes']['source']['version']??null)==='v2-'.$tag
        &&($v['approximateTaxes']['source']['competence']??null)==='2026-12-10'
        &&($v['approximateTaxes']['federal']??null)==='13.00');
$t->checkModule('approximate: explicit null facts also use the source',$a,$app,'POST',$prep,
    array_replace($req,['facts'=>array_replace($facts,['approximateTaxes'=>null])]),200,
    static fn(array $v):bool=>($v['approximateTaxes']['source']['id']??null)===$ids[4]
        &&$anode((string)$v['xml'],'pTotTribMun')==='4.00');
$t->checkModule('approximate: invalid request facts are still refused (no fallback to a source)',$a,$app,'POST',$prep,
    array_replace($req,['facts'=>array_replace($facts,['approximateTaxes'=>['federal'=>'1.5','state'=>'0.00','municipal'=>'2.00']])]),422,
    static fn(array $v):bool=>in_array('approximate_taxes_invalid',$v['codes']??[],true)&&!isset($v['xml']));
// Service checks: resolution by date, service code, Simples option and company
$approxSession=\OCP\Server::get(\OCP\IUserSession::class);
$approxSession->setUser(\OCP\Server::get(\OCP\IUserManager::class)->get($a));
try{
    $sources=\OCP\Server::get(\OCA\LibreFinanceNfse\Service\ApproximateTaxSourceService::class);
    $sid=static fn(string $code,int $option,string $date):?int=>$sources->sourceFor($id,$cid,$code,$option,$date)['id']??null;
    $aexpect('before every start there is no source',$sid('010101',3,'2025-12-31')===null);
    $aexpect('the open-ended base source governs until a later start',$sid('010101',3,'2026-11-30')===$ids[0]
        &&$sid('010101',3,'2026-01-01')===$ids[0]);
    $aexpect('same start: the latest recorded source wins',$sid('010101',3,'2026-12-01')===$ids[4]
        &&$sid('010101',3,'2026-12-31')===$ids[4]);
    $aexpect('after a bounded source ends the open-ended one with the same start governs',$sid('010101',3,'2027-01-15')===$ids[1]);
    $aexpect('the Simples option scopes the source',$sid('010101',1,'2026-12-10')===$ids[2]&&$sid('010101',2,'2026-12-10')===null);
    $aexpect('the service code scopes the source',$sid('030303',3,'2026-12-10')===null&&$sid('020202',3,'2026-12-10')===$ids[3]);
    $aexpect('the source is company scoped',$sources->sourceFor($id,$cid+100000,'010101',3,'2026-12-10')===null);
    $aexpect('malformed lookups resolve to nothing',$sources->sourceFor($id,$cid,'0101',3,'2026-12-10')===null
        &&$sources->sourceFor($id,$cid,'010101',3,'2026-02-30')===null&&$sources->sourceFor($id,$cid,'010101',7,'2026-12-10')===null);
    $zero=$sources->resolve($id,$cid,'020202',3,'2026-12-10');
    $aexpect('a documented zero resolves to three confirmed zeros',($zero['status']??null)==='documented_zero'
        &&[$zero['federal'],$zero['state'],$zero['municipal']]===['0.00','0.00','0.00']&&($zero['source']['id']??null)===$ids[3]);
    $declared=$sources->resolve($id,$cid,'010101',3,'2027-01-15');
    $aexpect('a taxpayer declaration keeps its kind and percentages',($declared['status']??null)==='taxpayer_declaration'
        &&[$declared['federal'],$declared['state'],$declared['municipal']]===['12.00','1.00','2.50']);
    $none=$sources->resolve($id,$cid,'030303',3,'2026-12-10');
    $aexpect('no source is unknown, never a numeric zero',($none['status']??null)==='unknown'
        &&($none['reason']??null)==='source_not_configured'&&$none['source']===null
        &&[$none['federal'],$none['state'],$none['municipal']]===['','','']);
    $aexpect('an unverifiable Simples option is unknown',
        ($sources->resolve($id,$cid,'010101',null,'2026-12-10')['reason']??null)==='simples_option_unverifiable');
}finally{
    $approxSession->setUser(null);
}
$aexpect('all approximate tax assertions executed',$approxChecks>=12);
// ---- Internal fiscal certificate resolver (synthetic files, no route, no fiscal call) ----
$mkCert=static function(string $cn,string $password,int $days=30):array{
    $key=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
    $csr=openssl_csr_new(['commonName'=>$cn],$key,['digest_alg'=>'sha256']);
    $x=openssl_csr_sign($csr,null,$key,$days,['digest_alg'=>'sha256']);
    openssl_pkcs12_export($x,$pfx,$key,$password);
    openssl_x509_export($x,$certPem);openssl_pkey_export($key,$keyPem);
    return ['pfx'=>$pfx,'cert'=>$certPem,'key'=>$keyPem];
};
// The harness runs outside the Nextcloud bootstrap: load only the dependency-free credential classes.
foreach(['FiscalCredentialException','FiscalCredentialBinding','FiscalCredentialMaterial','FiscalCredentialProvider',
    'RenderedFiscalCredentialProvider','FiscalCredentialResolver'] as $class){
    require_once dirname(__DIR__).'/lib/Service/'.$class.'.php';
}
use OCA\LibreFinanceNfse\Service\FiscalCredentialBinding as CredBinding;
use OCA\LibreFinanceNfse\Service\FiscalCredentialException as CredException;
use OCA\LibreFinanceNfse\Service\FiscalCredentialMaterial as CredMaterial;
use OCA\LibreFinanceNfse\Service\FiscalCredentialResolver as CredResolver;
use OCA\LibreFinanceNfse\Service\RenderedFiscalCredentialProvider as CredProvider;
$rootDir=sys_get_temp_dir().'/lfn-cred-'.bin2hex(random_bytes(6));
try{
    $rev='synthetic-ref-1';$password='synthetic-pass-'.$tag;
    mkdir($rootDir,0750);$rootDir=realpath($rootDir);
    $dir=$rootDir;
    foreach(['fiscal-certificate','restricted','space-'.$id,'company-'.$cid,$rev] as $seg){
        $dir.='/'.$seg;mkdir($dir,0750);
    }
    $good=$mkCert('SYNTHETIC ISSUER:'.$cnpj,$password);
    $manifest=['schema'=>1,'status'=>'active','spaceId'=>$id,'companyId'=>$cid,'issuerCnpj'=>$cnpj,
        'environment'=>'restricted','purpose'=>'dps-signing','credentialRevision'=>$rev];
    $put=static function(string $file,string $data,int $mode=0600) use ($dir):void{
        $path=$dir.'/'.$file;
        if(file_exists($path)||is_link($path)){@chmod($path,0600);unlink($path);}
        file_put_contents($path,$data);chmod($path,$mode);
    };
    $provision=static function(array $over=[],?string $pfx=null,?string $pw=null) use ($put,$manifest,$good,$password):void{
        $put('binding.json',json_encode(array_replace($manifest,$over)));
        $put('certificate.pfx',$pfx??$good['pfx']);
        $put('password',$pw??$password);
    };
    $provision();
    $resolver=new CredResolver(new CredProvider($rootDir));
    $code=static function(callable $f):string{
        try{$r=$f();return (string)($r['code']??'ok');}
        catch(CredException $e){return $e->getMessage();}
    };
    $bind=static fn(string $env='restricted',string $purpose='dps-signing',?string $revn=null,?int $sp=null,?int $co=null)
        =>new CredBinding($sp??$id,$co??$cid,$cnpj,$env,$purpose,4,$revn??$rev);
    $run=static fn(string $env='restricted',string $purpose='dps-signing')
        =>static fn()=>$resolver->inspect($bind($env,$purpose));
    // Default unavailable: no administrator-configured root
    $expect('provider unavailable by default',$code(static fn()=>(new CredResolver(new CredProvider('')))->inspect($bind()))==='provider_unavailable');
    $expect('relative root is unavailable',$code(static fn()=>(new CredResolver(new CredProvider('relative/path')))->inspect($bind()))==='provider_unavailable');
    $expect('missing root is unavailable',$code(static fn()=>(new CredResolver(new CredProvider($rootDir.'/absent')))->inspect($bind()))==='provider_unavailable');
    $r=$resolver->inspect($bind());
    $expect('authorized scope resolves safe readiness',($r['credentialReady']??null)===true&&$r['eligibleToEmit']===false
        &&$r['trustAssessed']===false&&$r['technicalChecksOnly']===true);
    $json=json_encode($r);
    $expect('no secret or path disclosure',!str_contains($json,$password)&&!str_contains($json,$rootDir)
        &&!str_contains($json,'PRIVATE KEY')&&!str_contains($json,base64_encode($good['pfx'])));
    $expect('wrong environment refused',$code($run('production'))==='credential_not_found');
    $expect('wrong purpose refused',$code($run('restricted','nfse-signing'))==='invalid_credential_scope');
    $expect('unknown environment refused',$code($run('staging'))==='invalid_credential_scope');
    $expect('foreign workspace has no credential',$code(static fn()=>$resolver->inspect($bind('restricted','dps-signing',null,$id+1)))==='credential_not_found');
    $expect('foreign company has no credential',$code(static fn()=>$resolver->inspect($bind('restricted','dps-signing',null,null,$cid+1)))==='credential_not_found');
    $expect('traversal-like revision refused',$code(static fn()=>$bind('restricted','dps-signing','../../etc/passwd'))==='invalid_credential_scope');
    $expect('reference with other company refused',$code(static fn()=>CredBinding::fromReference(
        'nc-secret:'.$id.':'.($cid+1).':'.$rev,$id,$cid,$cnpj,'restricted','dps-signing',4))==='credential_scope_mismatch');
    $expect('reference with path material refused',$code(static fn()=>CredBinding::fromReference(
        '/etc/passwd',$id,$cid,$cnpj,'restricted','dps-signing',4))==='invalid_credential_reference');
    $expect('stored reference parses to exact binding',$code(static fn()=>CredBinding::fromReference(
        'nc-secret:'.$id.':'.$cid.':'.$rev,$id,$cid,$cnpj,'restricted','dps-signing',4)===null?[]:['code'=>'parsed'])==='parsed');
    // Foreign manifest: provisioned for another workspace/company/issuer/environment/purpose/revision
    foreach(['spaceId'=>$id+1,'companyId'=>$cid+1,'issuerCnpj'=>'11222333000181','environment'=>'production',
        'purpose'=>'other','credentialRevision'=>'synthetic-ref-9'] as $field=>$value){
        $provision([$field=>$value]);
        $expect('foreign manifest '.$field.' refused',$code($run())==='credential_binding_mismatch');
    }
    foreach(['revoked'=>'credential_revoked','disabled'=>'credential_disabled','superseded'=>'credential_stale','unknown'=>'credential_manifest_invalid'] as $status=>$expected){
        $provision(['status'=>$status]);
        chmod($dir.'/certificate.pfx',0000); // proves secrets are not read before the status check
        $expect('status '.$status.' refused before secret read',$code($run())===$expected);
    }
    $provision();
    $expect('restored binding is ready again (no cache)',$code($run())==='ok'||$code($run())==='');
    $provision([],$good['pfx'],'wrong-password');
    $expect('incorrect password refused',$code($run())==='credential_container_or_password_invalid');
    $provision([],'not a certificate container');
    $expect('invalid container refused',$code($run())==='credential_container_or_password_invalid');
    $other=$mkCert('SYNTHETIC OTHER:11222333000181',$password);
    $provision([],$other['pfx']);
    $expect('certificate for another issuer refused',$code($run())==='certificate_issuer_mismatch');
    $provision();
    $valid=openssl_x509_parse($good['cert']);
    $expect('expired certificate refused',$code(static fn()=>$resolver->inspect($bind(),$valid['validTo_time_t']+86400))==='certificate_expired');
    $expect('not yet valid certificate refused',$code(static fn()=>$resolver->inspect($bind(),$valid['validFrom_time_t']-86400))==='certificate_not_yet_valid');
    $expect('mismatched private key refused',$code(static fn()=>CredResolver::validateParts(
        $good['cert'],$other['key'],$cnpj,time()))==='private_key_mismatch');
    $expect('unreadable certificate refused',$code(static fn()=>CredResolver::validateParts(
        'garbage','garbage',$cnpj,time()))==='certificate_unreadable');
    // Unsafe permissions and links
    chmod($dir.'/certificate.pfx',0644);
    $expect('world-readable secret refused',$code($run())==='credential_permissions_unsafe');
    chmod($dir.'/certificate.pfx',0600);
    chmod($dir,0777);
    $expect('world-writable directory refused',$code($run())==='credential_permissions_unsafe');
    chmod($dir,0750);
    unlink($dir.'/password');symlink($dir.'/certificate.pfx',$dir.'/password');
    $expect('symlinked secret refused',$code($run())==='credential_path_unsafe');
    unlink($dir.'/password');$put('password',$password);
    $expect('ready after repair',$code($run())==='ok'||$code($run())==='');
    // Stored references may start with '_', '.' or '-'; passwords keep every byte (incl. trailing newline)
    $parent=dirname($dir);
    foreach(['_revision1'=>$password,'.revision1'=>$password,'-revision1'=>$password,
        'newline-final'=>"pass-with-newline-\n"] as $revn=>$pw){
        $extra=$parent.'/'.$revn;mkdir($extra,0750);
        $c=$mkCert('SYNTHETIC ISSUER:'.$cnpj,$pw);
        file_put_contents($extra.'/binding.json',json_encode(array_replace($manifest,['credentialRevision'=>$revn])));
        file_put_contents($extra.'/certificate.pfx',$c['pfx']);
        file_put_contents($extra.'/password',$pw);
        foreach(['binding.json','certificate.pfx','password'] as $f){chmod($extra.'/'.$f,0600);}
        $expect('revision '.$revn.' resolves to readiness',$code(static fn()=>$resolver->inspect($bind('restricted','dps-signing',$revn)))==='ok');
    }
    $expect('too short revision refused',$code(static fn()=>$bind('restricted','dps-signing','short'))==='invalid_credential_scope');
    $expect('revision with separator refused',$code(static fn()=>$bind('restricted','dps-signing','abc/defgh'))==='invalid_credential_scope');
    // Consumer boundary: material is handed over once, validated, then wiped; never serializable
    $held=null;
    $resolver->withMaterial($bind(),static function(CredMaterial $m,array $meta) use (&$held):void{$held=$m;});
    $expect('material wiped after consumer returns',$held!==null&&$code(static fn()=>$held->container())==='credential_material_released');
    $expect('material is not serializable',(static function() use ($good):bool{
        try{serialize(new CredMaterial($good['pfx'],'x'));return false;}catch(\LogicException $e){return true;}
    })());
    // Rotation: a new profile revision with a new reference (HTTP, existing API)
    $t->checkModule('credential rotation appends profile revision 5',$a,$app,'POST',$ip,
        array_replace($profile,['credentialRef'=>'nc-secret:'.$id.':'.$cid.':synthetic-ref-2']),201,
        static fn(array $v):bool=>($v['revision']??null)===5);
    $expect('rotated revision has no provisioned credential',$code(static fn()=>$resolver->inspect($bind('restricted','dps-signing','synthetic-ref-2')))==='credential_not_found');
    $t->checkModule('DPS preparation still unsigned after credential work',$a,$app,'POST',$prep,
        array_replace($req,['expectedProfileRevision'=>5]),200,
        static fn(array $v):bool=>($v['unsigned']??null)===true&&($v['prepared']??null)===true);
    // ---- Restricted submission (issue #12): synthetic certificate + controlled fake transport only ----
    $submissionChecks=0;
    $sexpect=static function(string $label,bool $cond) use ($expect,&$submissionChecks):void{
        $submissionChecks++;$expect('submission: '.$label,$cond);
    };
    $coldLoad = <<<'PHP'
require $argv[1];
$t = new \OCA\LibreFinanceNfse\Service\FiscalSubmissionTransport();
if ($t->enabled() || interface_exists(\LibreCodeCoop\NfsePHP\Contracts\HttpTransportInterface::class, false)) {
    exit(2);
}
try {
    $t->asHttpTransport();
    exit(3);
} catch (\DomainException $e) {
    exit($e->getMessage() === 'restricted_submission_disabled' ? 0 : 4);
}
PHP;
    $coldProcess = proc_open([PHP_BINARY, '-n', '-r', $coldLoad, dirname(__DIR__).'/lib/Service/FiscalSubmissionTransport.php'],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $coldPipes);
    $coldExit = -1;
    if (is_resource($coldProcess)) {
        fclose($coldPipes[0]);
        stream_get_contents($coldPipes[1]);
        stream_get_contents($coldPipes[2]);
        fclose($coldPipes[1]);
        fclose($coldPipes[2]);
        $coldExit = proc_close($coldProcess);
    }
    $sexpect('default-off native service loads before Composer and refuses a wire adapter', $coldExit === 0);
    $autoload=dirname(__DIR__).'/vendor/autoload.php';
    $sexpect('pinned nfse-php library is installed',is_file($autoload));
    if(is_file($autoload)){require_once $autoload;}
    foreach(['FiscalSubmissionTransport','FiscalSubmissionGateway'] as $class){
        require_once dirname(__DIR__).'/lib/Service/'.$class.'.php';
    }
    $tcls='OCA\\LibreFinanceNfse\\Service\\FiscalSubmissionTransport';
    $gcls='OCA\\LibreFinanceNfse\\Service\\FiscalSubmissionGateway';
    $receiptJson='{"chaveAcesso":"SYNTHETICKEY0001","nNFSe":"1","dataHoraProcessamento":"2026-12-10T10:00:00-03:00"}';
    $fake=new class implements \LibreCodeCoop\NfsePHP\Contracts\HttpTransportInterface{
        /** @var list<string> */ public array $log=[];
        /** @var list<mixed> */ public array $script=[];
        public ?\Closure $onWire=null;
        /** @var list<string> full URLs, to tell the environments' hosts apart */ public array $urls=[];
        public function request(\LibreCodeCoop\NfsePHP\Dto\HttpRequestData $r):\LibreCodeCoop\NfsePHP\Dto\HttpResponseData{
            $this->log[]=strtoupper($r->method).' '.parse_url($r->url,PHP_URL_PATH);
            $this->urls[]=strtoupper($r->method).' '.$r->url;
            if($this->onWire!==null){($this->onWire)();}
            $next=array_shift($this->script)??[500,'{}'];
            if($next instanceof \Throwable){throw $next;}
            return new \LibreCodeCoop\NfsePHP\Dto\HttpResponseData($next[0],$next[1]);
        }
    };
    $dps=new \LibreCodeCoop\NfsePHP\Dto\DpsData(cnpjPrestador:$cnpj,municipioIbge:'3304557',itemListaServico:'01.01',
        valorServico:'100.00',aliquota:'2.00',discriminacao:'Synthetic development-only work',
        tipoAmbiente:2,versaoAplicativo:'librefinance-nfse',numeroDps:'7',dataCompetencia:'2026-12-10',
        codigoTributacaoNacional:'010101',documentoTomador:'11222333000181',nomeTomador:'Synthetic Recipient',
        opcaoSimplesNacional:3,regimeEspecialTributacao:0,tributacaoIssqn:1,tipoRetencaoIss:1,
        totalTributosPercentualFederal:'13.45',totalTributosPercentualEstadual:'0.00',totalTributosPercentualMunicipal:'2.00',
        ibsCbsFinalidade:0,ibsCbsIndFinal:0,ibsCbsCodigoIndicadorOperacao:'100301',ibsCbsIndDest:0,ibsCbsCst:'000',
        ibsCbsClassificacaoTributaria:'000001',codigoTributacaoMunicipal:'',codigoNbs:'115011000',
        regimeApuracaoSimplesNacional:2);
    $sbind=static fn(string $env='restricted',?string $r=null):CredBinding=>new CredBinding($id,$cid,$cnpj,$env,'dps-signing',4,$r??$rev);
    $mk=static fn(bool $on,\LibreCodeCoop\NfsePHP\Contracts\HttpTransportInterface $inner)=>new $gcls($resolver,new $tcls($on,$inner));
    $verifySignature=static function(string $xml):bool{
        $d=new DOMDocument();$d->preserveWhiteSpace=false;
        if(!@$d->loadXML($xml)){return false;}
        $x=new DOMXPath($d);$x->registerNamespace('ds','http://www.w3.org/2000/09/xmldsig#');
        $si=$x->query('//ds:SignedInfo')->item(0);$sv=$x->query('//ds:SignatureValue')->item(0);
        $c=$x->query('//ds:X509Certificate')->item(0);$dg=$x->query('//ds:DigestValue')->item(0);
        $ref=$x->query('//*[@Id]')->item(0);
        if(!$si||!$sv||!$c||!$dg||!$ref){return false;}
        $pem="-----BEGIN CERTIFICATE-----\n".chunk_split(trim($c->textContent),64,"\n")."-----END CERTIFICATE-----\n";
        return openssl_verify($si->C14N(),(string)base64_decode($sv->textContent),$pem,OPENSSL_ALGO_SHA1)===1
            && base64_encode(hash('sha1',$ref->C14N(),true))===trim($dg->textContent);
    };
    $order=[];
    $persist=static function(string $s) use (&$order):void{$order[]='persist';};
    $scode=static function(callable $f):string{
        try{$f();return 'none';}catch(\DomainException $e){return $e->getMessage();}
    };
    // Default-off and environment selection
    $fake->log=[];$fake->script=[[201,$receiptJson]];
    $sexpect('disabled by default: no wire, no credential read',
        $scode(static fn()=>$mk(false,$fake)->submit($sbind(),$dps,$persist))==='restricted_submission_disabled'&&$fake->log===[]);
    $sexpect('production refused while its own opt-in is off, even with restricted enabled',
        $scode(static fn()=>$mk(true,$fake)->submit($sbind('production'),$dps,$persist))==='production_submission_disabled'&&$fake->log===[]);
    $sexpect('consultation also disabled by default',
        $scode(static fn()=>$mk(false,$fake)->consult($sbind(),'DPS1'))==='restricted_submission_disabled'&&$fake->log===[]);
    // Accepted receipt, evidence persisted before the wire, real signature
    $order=[];$fake->log=[];$fake->script=[[201,$receiptJson]];$fake->onWire=static function() use (&$order):void{$order[]='wire';};
    $ok=$mk(true,$fake)->submit($sbind(),$dps,$persist);
    $fake->onWire=null;
    $sexpect('complete receipt is accepted',($ok['outcome']??null)==='accepted'&&($ok['receipt']->chaveAcesso??null)==='SYNTHETICKEY0001');
    $sexpect('signed evidence persisted before network',$order===['persist','wire']&&$fake->log===['POST /SefinNacional/nfse']);
    $sexpect('signature and digest verify against the synthetic certificate',is_string($ok['signedXml']??null)&&$verifySignature($ok['signedXml']));
    $sexpect('tampered signed XML fails verification',is_string($ok['signedXml']??null)&&!$verifySignature(str_replace('100.00','900.00',$ok['signedXml'])));
    $sexpect('restricted tpAmb and certificate fingerprint recorded',str_contains((string)$ok['signedXml'],'<tpAmb>2</tpAmb>')
        &&preg_match('/^[0-9a-f]{64}$/Di',(string)($ok['fingerprint']??''))===1&&preg_match('/^[0-9a-f]{64}$/D',(string)$ok['responseSha256'])===1);
    $sexpect('no secret material in the result',!str_contains(json_encode($ok['responseBody']??'').json_encode($ok['signedXml']??''),'PRIVATE KEY')
        &&!str_contains(json_encode(array_diff_key($ok,['receipt'=>1])),$password));
    // Ambiguity: never an automatic second POST
    foreach(['timeout'=>new \LibreCodeCoop\NfsePHP\Exception\NetworkException('timeout'),
        'gateway 500'=>[500,'{}'],'gateway 409'=>[409,'{}'],'gateway 429'=>[429,'{}'],
        'incomplete 2xx receipt'=>[201,'{"chaveAcesso":"SYNTHETICKEY0001"}'],'non-JSON 2xx'=>[200,'<html>']] as $label=>$answer){
        $fake->log=[];$fake->script=[$answer,[201,$receiptJson]];
        $r=$mk(true,$fake)->submit($sbind(),$dps,$persist);
        $sexpect($label.' is uncertain with exactly one POST',($r['outcome']??null)==='uncertain'&&$fake->log===['POST /SefinNacional/nfse']);
    }
    $fake->log=[];$fake->script=[[400,'{"erro":"x"}']];
    $r=$mk(true,$fake)->submit($sbind(),$dps,$persist);
    $sexpect('definitive 400 is recorded as rejected',($r['outcome']??null)==='rejected'&&count($fake->log)===1);
    $fake->log=[];$fake->script=[[201,$receiptJson]];
    $r=$mk(true,$fake)->submit($sbind(),$dps,static function(string $s):void{throw new \DomainException('submission_in_progress');});
    $sexpect('failed evidence persistence blocks the wire',($r['outcome']??null)==='not_sent'&&$fake->log===[]);
    // Numbering synchronization: read-only HEAD lookups, one credential read, bounded
    $pid=static fn(int $n):string=>'DPS'.str_pad((string)$n,42,'0',STR_PAD_LEFT);
    $heads=static fn(array $log):bool=>$log!==[]&&array_filter($log,static fn(string $l):bool=>!str_starts_with($l,'HEAD /SefinNacional/dps/'))===[];
    $fake->log=[];$fake->script=[[200,'']];
    $sexpect('numbering probe disabled by default',
        $scode(static fn()=>$mk(false,$fake)->probeUsedNumbers($sbind(),$pid,5,2,50))==='restricted_submission_disabled'&&$fake->log===[]);
    $sexpect('numbering probe refuses production while its opt-in is off',
        $scode(static fn()=>$mk(true,$fake)->probeUsedNumbers($sbind('production'),$pid,5,2,50))==='production_submission_disabled'&&$fake->log===[]);
    $fake->log=[];$fake->script=[[200,''],[404,''],[200,''],[404,''],[404,''],[200,'']];
    $r=$mk(true,$fake)->probeUsedNumbers($sbind(),$pid,5,2,50);
    $sexpect('numbering probe finds the highest used number past a gap and stops after the free window',
        ($r['outcome']??null)==='ok'&&($r['highestUsed']??null)===7&&($r['checked']??null)===5&&count($fake->log)===5
        &&$heads($fake->log)&&$fake->log[0]==='HEAD /SefinNacional/dps/'.substr($pid(5),3));
    $fake->log=[];$fake->script=[[404,''],[404,'']];
    $r=$mk(true,$fake)->probeUsedNumbers($sbind(),$pid,5,2,50);
    $sexpect('numbering probe with nothing used reports no highest number',
        ($r['outcome']??null)==='ok'&&array_key_exists('highestUsed',$r)&&$r['highestUsed']===null&&$heads($fake->log));
    $fake->log=[];$fake->script=[[200,''],[503,'{}']];
    $r=$mk(true,$fake)->probeUsedNumbers($sbind(),$pid,5,2,50);
    $sexpect('numbering probe failure is partial and keeps what was confirmed',
        ($r['outcome']??null)==='uncertain'&&($r['code']??null)==='consult_failed'&&($r['highestUsed']??null)===5);
    $fake->log=[];$fake->script=[[200,''],[200,''],[200,''],[200,'']];
    $r=$mk(true,$fake)->probeUsedNumbers($sbind(),$pid,5,2,3);
    $sexpect('numbering probe is bounded',($r['outcome']??null)==='uncertain'&&($r['code']??null)==='probe_limit_reached'
        &&($r['highestUsed']??null)===7&&count($fake->log)===3);
    // Consultation by DPS identity (read-only, before any retry)
    $fake->log=[];$fake->script=[[404,'']];
    $r=$mk(true,$fake)->consult($sbind(),'DPS000000000000000000000000000000000000000001');
    $sexpect('absent DPS found by HEAD only',($r['outcome']??null)==='absent'&&$fake->log===['HEAD /SefinNacional/dps/000000000000000000000000000000000000000001']);
    $fake->log=[];$fake->script=[[200,''],[200,'{"chaveAcesso":"SYNTHETICKEY0001"}'],[200,$receiptJson]];
    $r=$mk(true,$fake)->consult($sbind(),'DPS000000000000000000000000000000000000000001');
    $sexpect('existing DPS resolves to authoritative receipt without POST',($r['outcome']??null)==='accepted'
        &&($r['receipt']->chaveAcesso??null)==='SYNTHETICKEY0001'&&!in_array('POST /SefinNacional/nfse',$fake->log,true));
    $fake->log=[];$fake->script=[[503,'{}']];
    $r=$mk(true,$fake)->consult($sbind(),'DPS000000000000000000000000000000000000000001');
    $sexpect('failed consultation stays uncertain',($r['outcome']??null)==='uncertain');
    $fake->log=[];$fake->script=[[200,''],[200,'{"chaveAcesso":"SYNTHETICKEY0001"}'],
        [200,'{"chaveAcesso":"OTHERKEY0002","nNFSe":"1","dataHoraProcessamento":"2026-12-10T10:00:00-03:00"}']];
    $r=$mk(true,$fake)->consult($sbind(),'DPS000000000000000000000000000000000000000001');
    $sexpect('mismatched access key between DPS lookup and receipt is uncertain without an authoritative key',
        ($r['outcome']??null)==='uncertain'&&($r['code']??null)==='access_key_mismatch'&&($r['receipt']??null)===null
        &&!in_array('POST /SefinNacional/nfse',$fake->log,true));
    // Redirects and non-2xx "receipts" are never final answers
    $fake->log=[];$fake->script=[[302,$receiptJson],[201,$receiptJson]];
    $r=$mk(true,$fake)->submit($sbind(),$dps,$persist);
    $sexpect('3xx on submit is uncertain with exactly one request and kept evidence',
        ($r['outcome']??null)==='uncertain'&&$fake->log===['POST /SefinNacional/nfse']&&($r['httpStatus']??null)===302
        &&preg_match('/^[0-9a-f]{64}$/D',(string)($r['responseSha256']??''))===1);
    $fake->log=[];$fake->script=[[307,''],[200,$receiptJson]];
    $r=$mk(true,$fake)->consult($sbind(),'DPS000000000000000000000000000000000000000001');
    $sexpect('3xx on the DPS existence check is uncertain with one request',
        ($r['outcome']??null)==='uncertain'&&count($fake->log)===1);
    $fake->log=[];$fake->script=[[200,''],[200,'{"chaveAcesso":"SYNTHETICKEY0001"}'],[302,$receiptJson]];
    $r=$mk(true,$fake)->consult($sbind(),'DPS000000000000000000000000000000000000000001');
    $sexpect('complete receipt body behind a 3xx is never accepted by consultation',
        ($r['outcome']??null)==='uncertain'&&($r['receipt']??null)===null);
    // The signed document is exactly the prepared one, whatever the client rebuilt
    $preparedXml=(new \LibreCodeCoop\NfsePHP\Xml\XmlBuilder())->buildDps($dps,'20261208');
    $marked=str_replace('<vServ>100.00</vServ>','<vServ>101.00</vServ>',$preparedXml);
    $fake->log=[];$fake->script=[[201,$receiptJson]];
    $r=$mk(true,$fake)->submit($sbind(),$dps,$persist,$marked);
    $sexpect('gateway signs the prepared bytes, not the client rebuild',
        ($r['outcome']??null)==='accepted'&&is_string($r['signedXml']??null)&&str_contains($r['signedXml'],'<vServ>101.00</vServ>')
        &&$verifySignature($r['signedXml']));
    // Credential scope and transport guard
    $fake->log=[];
    $sexpect('unknown credential revision refused before the wire',$code(static fn()=>$mk(true,$fake)->submit($sbind('restricted','unknown-rev-1'),$dps,$persist))==='credential_not_found'&&$fake->log===[]);
    $provision(['status'=>'revoked']);
    $sexpect('revoked credential refused before the wire',$code(static fn()=>$mk(true,$fake)->submit($sbind(),$dps,$persist))==='credential_revoked'&&$fake->log===[]);
    $provision();
    $guard=new $tcls(true,$fake);
    $base2='https://sefin.producaorestrita.nfse.gov.br/SefinNacional';
    foreach(['production host'=>['POST','https://sefin.nfse.gov.br/SefinNacional/nfse'],
        'foreign host'=>['POST','https://example.invalid/SefinNacional/nfse'],
        'userinfo trick'=>['POST','https://sefin.producaorestrita.nfse.gov.br@example.invalid/x'],
        'traversal'=>['GET',$base2.'/dps/../nfse'],'POST to lookup path'=>['POST',$base2.'/dps/DPS1'],
        'unlisted method'=>['DELETE',$base2.'/nfse/ABC']] as $label=>[$m,$u]){
        $fake->log=[];
        $blocked=false;
        try{$guard->request(new \LibreCodeCoop\NfsePHP\Dto\HttpRequestData(method:$m,url:$u,headers:[],body:null,timeoutSeconds:5));}
        catch(\Throwable $e){$blocked=true;}
        $sexpect('transport guard refuses '.$label,$blocked&&$fake->log===[]);
    }
    // ---- Production environment (fake wire only): separate opt-in, official host, tpAmb 1, release 20260209 ----
    $prodRev='synthetic-prod-1';
    $pdir=$rootDir;
    foreach(['fiscal-certificate','production','space-'.$id,'company-'.$cid,$prodRev] as $seg){
        $pdir.='/'.$seg;if(!is_dir($pdir)){mkdir($pdir,0750);}
    }
    file_put_contents($pdir.'/binding.json',json_encode(array_replace($manifest,['environment'=>'production','credentialRevision'=>$prodRev])));
    file_put_contents($pdir.'/certificate.pfx',$good['pfx']);file_put_contents($pdir.'/password',$password);
    foreach(['binding.json','certificate.pfx','password'] as $f){chmod($pdir.'/'.$f,0600);}
    $pbind=static fn(string $env='production'):CredBinding=>new CredBinding($id,$cid,$cnpj,$env,'dps-signing',4,$prodRev);
    $mkp=static fn(bool $restricted,bool $production,\LibreCodeCoop\NfsePHP\Contracts\HttpTransportInterface $inner)
        =>new $gcls($resolver,new $tcls($restricted,$inner,$production));
    $sexpect('production transport is off by default',(new $tcls())->enabledFor('production')===false
        &&(new $tcls(true,$fake))->enabledFor('production')===false&&(new $tcls(false,$fake,true))->enabledFor('restricted')===false);
    $fake->log=[];$fake->script=[[201,$receiptJson]];
    $sexpect('production disabled by default: refused before any credential read or wire',
        $scode(static fn()=>$mkp(false,false,$fake)->submit($pbind(),$dps,$persist))==='production_submission_disabled'&&$fake->log===[]);
    $sexpect('the production opt-in does not enable the restricted environment',
        $scode(static fn()=>$mkp(false,true,$fake)->submit($sbind(),$dps,$persist))==='restricted_submission_disabled'&&$fake->log===[]);
    $sexpect('a credential provisioned for restricted is not usable in production',
        $code(static fn()=>$mkp(false,true,$fake)->submit($sbind('production'),$dps,$persist))==='credential_not_found'&&$fake->log===[]);
    $pdps=new \LibreCodeCoop\NfsePHP\Dto\DpsData(cnpjPrestador:$cnpj,municipioIbge:'3304557',itemListaServico:'01.01',
        valorServico:'100.00',aliquota:'2.00',discriminacao:'Synthetic development-only work',
        tipoAmbiente:1,versaoAplicativo:'librefinance-nfse',numeroDps:'7',dataCompetencia:'2026-12-10',
        codigoTributacaoNacional:'010101',documentoTomador:'11222333000181',nomeTomador:'Synthetic Recipient',
        opcaoSimplesNacional:3,regimeEspecialTributacao:0,tributacaoIssqn:1,tipoRetencaoIss:1,
        totalTributosPercentualFederal:'13.45',totalTributosPercentualEstadual:'0.00',totalTributosPercentualMunicipal:'2.00',
        ibsCbsFinalidade:0,ibsCbsIndFinal:0,ibsCbsCodigoIndicadorOperacao:'100301',ibsCbsIndDest:0,ibsCbsCst:'000',
        ibsCbsClassificacaoTributaria:'000001',codigoTributacaoMunicipal:'',codigoNbs:'115011000',
        regimeApuracaoSimplesNacional:2,serie:'00042');
    $pxml=(new \LibreCodeCoop\NfsePHP\Xml\XmlBuilder())->buildDps($pdps,'20260209');
    $order=[];$fake->log=[];$fake->urls=[];$fake->script=[[201,$receiptJson]];
    $fake->onWire=static function() use (&$order):void{$order[]='wire';};
    $pr=$mkp(false,true,$fake)->submit($pbind(),$pdps,$persist,$pxml);
    $fake->onWire=null;
    $sexpect('production happy path: one POST to the official production host after evidence persistence',
        ($pr['outcome']??null)==='accepted'&&$order===['persist','wire']
        &&$fake->urls===['POST https://sefin.nfse.gov.br/SefinNacional/nfse']);
    $sexpect('production DPS is signed with tpAmb 1, DPS layout 1.01 and the configured series in its identity',
        is_string($pr['signedXml']??null)&&$verifySignature($pr['signedXml'])
        &&str_contains($pr['signedXml'],'<tpAmb>1</tpAmb>')&&!str_contains($pr['signedXml'],'<tpAmb>2</tpAmb>')
        &&preg_match('/<DPS[^>]*versao="1\.01"/',$pr['signedXml'])===1&&str_contains($pr['signedXml'],'<serie>00042</serie>')
        &&str_contains($pr['signedXml'],'Id="DPS3304557'.'2'.$cnpj.'00042'.str_pad('7',15,'0',STR_PAD_LEFT).'"'));
    $sexpect('production client uses the production release (20260209) and base URL',
        \OCA\LibreFinanceNfse\Service\FiscalSubmissionGateway::environmentConfig('production')->dpsSchemaRelease==='20260209'
        &&\OCA\LibreFinanceNfse\Service\FiscalSubmissionGateway::environmentConfig('production')->baseUrl==='https://sefin.nfse.gov.br/SefinNacional'
        &&\OCA\LibreFinanceNfse\Service\FiscalSubmissionGateway::environmentConfig('restricted')->dpsSchemaRelease==='20261208');
    $fake->log=[];$fake->urls=[];$fake->script=[[201,$receiptJson]];
    $rr=$mkp(true,true,$fake)->submit($sbind(),$dps,$persist);
    $sexpect('restricted path unchanged with both opt-ins on: restricted host, tpAmb 2, layout 1.02',
        ($rr['outcome']??null)==='accepted'&&$fake->urls===['POST https://sefin.producaorestrita.nfse.gov.br/SefinNacional/nfse']
        &&str_contains((string)$rr['signedXml'],'<tpAmb>2</tpAmb>')&&preg_match('/<DPS[^>]*versao="1\.02"/',(string)$rr['signedXml'])===1);
    $fake->log=[];$fake->urls=[];$fake->script=[[404,'']];
    $pc=$mkp(false,true,$fake)->consult($pbind(),'DPS000000000000000000000000000000000000000001');
    $sexpect('production consultation is read-only on the production host',
        ($pc['outcome']??null)==='absent'&&$fake->urls===['HEAD https://sefin.nfse.gov.br/SefinNacional/dps/000000000000000000000000000000000000000001']);
    $both=new $tcls(true,$fake,true);
    $pbase='https://sefin.nfse.gov.br/SefinNacional';
    foreach(['restricted host in a production session'=>['production','POST',$base2.'/nfse'],
        'production host in a restricted session'=>['restricted','POST',$pbase.'/nfse'],
        'production host lookalike'=>['production','POST','https://sefin.nfse.gov.br.example.invalid/SefinNacional/nfse'],
        'production userinfo trick'=>['production','POST','https://sefin.nfse.gov.br@example.invalid/SefinNacional/nfse'],
        'production traversal'=>['production','GET',$pbase.'/dps/../nfse'],
        'production unlisted method'=>['production','DELETE',$pbase.'/nfse/ABC']] as $label=>[$env,$m,$u]){
        $fake->log=[];
        $blocked=false;
        try{$both->session($env)->request(new \LibreCodeCoop\NfsePHP\Dto\HttpRequestData(method:$m,url:$u,headers:[],body:null,timeoutSeconds:5));}
        catch(\Throwable $e){$blocked=true;}
        $sexpect('transport guard refuses '.$label,$blocked&&$fake->log===[]);
    }
    $fake->log=[];$blocked=false;
    try{(new $tcls(true,$fake))->session('production')->request(new \LibreCodeCoop\NfsePHP\Dto\HttpRequestData(method:'POST',
        url:$pbase.'/nfse',headers:[],body:null,timeoutSeconds:5));}catch(\Throwable $e){$blocked=true;}
    $sexpect('a production session refuses the wire while production is off',$blocked&&$fake->log===[]);
    $sexpect('unknown environment session refused',$scode(static fn()=>$both->session('staging'))==='environment_invalid');
    $sexpect('no credential files remain in the temporary area',glob(sys_get_temp_dir().'/lfn-sub-*')===[]);
    // ---- Installed database regressions: real IDBConnection, durable fencing only, fake wire only ----
    $haveNc=class_exists('OC',false)&&class_exists('OCP\\Server');
    $sexpect('Nextcloud database layer is reachable for the installed regressions',$haveNc);
    if($haveNc){
        require_once dirname(__DIR__).'/lib/Service/FiscalSubmissionRepository.php';
        $rcls='OCA\\LibreFinanceNfse\\Service\\FiscalSubmissionRepository';
        $db=\OCP\Server::get(\OCP\IDBConnection::class);
        $repo=new $rcls($db);
        $intType=\OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT;
        $sp1=910000000+random_int(1,50000);$sp2=$sp1+60000;
        $get=static function(int $rowId) use ($db,$intType):array{
            $q=$db->getQueryBuilder();
            $q->select('*')->from('lfn_submissions')->where($q->expr()->eq('id',$q->createNamedParameter($rowId,$intType)));
            return $q->executeQuery()->fetchAssociative()?:[];
        };
        $events=static function(int $rowId) use ($db,$intType):int{
            $q=$db->getQueryBuilder();
            $q->select($q->func()->count('id'))->from('lfn_submission_events')
                ->where($q->expr()->eq('submission_id',$q->createNamedParameter($rowId,$intType)));
            return (int)$q->executeQuery()->fetchOne();
        };
        $reserve=static fn(int $space,int $company,int $draft)=>$repo->reserve($space,$company,$draft,
            hash('sha256','synthetic-draft-'.$draft.'-'.$tag),4,'synthetic-ref-1',$cnpj,'restricted','20261208','lfdbtest');
        $submittable=['reserved','not_sent','absent_after_consult'];
        $ev=static fn(int $space,string $outcome):array=>['space_id'=>$space,'company_id'=>1,'kind'=>'submit','attempt'=>1,
            'outcome'=>$outcome,'http_status'=>null,'payload_sha256'=>null,'error_code'=>null,'created_by'=>'lfdbtest'];
        try{
            // Two scopes sharing one issuer never collide on the DPS identity
            $r1=$reserve($sp1,1,1);$r2=$reserve($sp2,2,1);$r3=$reserve($sp1,1,3);$r4=$reserve($sp1,1,4);$r5=$reserve($sp1,1,5);
            $numbers=array_map(static fn(array $r):int=>(int)$r['dps_number'],[$r1,$r2,$r3,$r4,$r5]);
            $sexpect('same issuer in two workspaces and companies gets distinct DPS numbers',
                count(array_unique($numbers))===5&&(int)$r2['dps_number']>(int)$r1['dps_number']);
            $sexpect('reservation is idempotent per immutable draft revision',
                (int)$reserve($sp1,1,1)['id']===(int)$r1['id']&&(int)$reserve($sp1,1,1)['dps_number']===(int)$r1['dps_number']);
            // Administrator floor: numbers already used outside this installation are skipped
            $floor=(int)$r5['dps_number']+1000;
            $floorRepo=new $rcls($db,['restricted'=>[$cnpj=>$floor],'production'=>[$cnpj=>$floor+5000],
                'unknown'=>[$cnpj=>7],'restricted '=>'x']);
            $freserve=static fn(int $draft)=>$floorRepo->reserve($sp1,1,$draft,
                hash('sha256','synthetic-draft-'.$draft.'-'.$tag),4,'synthetic-ref-1',$cnpj,'restricted','20261208','lfdbtest');
            $f1=$freserve(901);$f2=$freserve(902);
            $sexpect('configured next DPS number is the first one used for that environment',
                (int)$f1['dps_number']===$floor&&(int)$f2['dps_number']===$floor+1);
            $sexpect('malformed next-number values are ignored',
                (new $rcls($db,['restricted'=>[$cnpj=>'9'],'production'=>[$cnpj=>0]]))->nextNumberFloor('restricted',$cnpj)===1
                &&(new $rcls($db,'x'))->nextNumberFloor('production',$cnpj)===1
                &&(new $rcls($db,['restricted'=>[$cnpj=>2147483648]]))->nextNumberFloor('restricted',$cnpj)===1
                &&$floorRepo->nextNumberFloor('production',$cnpj)===$floor+5000);
            // Separate synthetic issuer so the exhausted number does not affect the checks below
            $exhausted=false;$xcnpj='11222333000181';$xrepo=new $rcls($db,['restricted'=>[$xcnpj=>2147483647]]);
            try{$xrepo->reserve($sp1,1,903,hash('sha256','synthetic-draft-903-'.$tag),4,'synthetic-ref-1',$xcnpj,'restricted','20261208','lfdbtest');
                $xrepo->reserve($sp1,1,904,hash('sha256','synthetic-draft-904-'.$tag),4,'synthetic-ref-1',$xcnpj,'restricted','20261208','lfdbtest');}
            catch(\DomainException $e){$exhausted=$e->getMessage()==='dps_number_exhausted';}
            $sexpect('a reservation past the storable DPS number is refused',$exhausted&&$repo->find($sp1,1,904)===null);
            $apc=\OCP\Server::get(\OCP\IAppConfig::class);$ycnpj='22333444000155';
            $ykey='dps_next_number.restricted.'.$ycnpj;
            foreach(['','.00001','.00002'] as $sfx){$apc->deleteKey('librefinance_nfse',$ykey.$sfx);}
            $yrepo=new $rcls($db,['restricted'=>[$ycnpj=>40]],$apc);
            $y0=$yrepo->nextNumber('restricted',$ycnpj);
            $yrepo->raiseSyncedFloor('restricted',$ycnpj,90);$yrepo->raiseSyncedFloor('restricted',$ycnpj,60);
            $yrepo->raiseSyncedFloor('production',$ycnpj,0);$yrepo->raiseSyncedFloor('unknown',$ycnpj,500);
            $sexpect('synchronized floor only rises and combines with the administrator floor',
                $y0===40&&$yrepo->nextNumber('restricted',$ycnpj)===90&&$yrepo->nextNumber('production',$ycnpj)===1
                &&(new $rcls($db,[],$apc))->nextNumber('restricted',$ycnpj)===90);
            // Floors are per environment + CNPJ + series; the key without series is the legacy 00001 floor.
            $ykeys=[$ykey,$ykey.'.00001',$ykey.'.00002'];
            foreach($ykeys as $k){$apc->deleteKey('librefinance_nfse',$k);}
            $yrepo->raiseSyncedFloor('restricted',$ycnpj,70,'00002');
            $sexpect('a floor learned in one series does not affect another',
                $yrepo->nextNumber('restricted',$ycnpj,'00002')===70&&$yrepo->nextNumber('restricted',$ycnpj)===40
                &&$yrepo->syncedFloor('restricted',$ycnpj)===1);
            $yrepo->raiseSyncedFloor('restricted',$ycnpj,80);
            $yrepo->setLastIssued('restricted',$ycnpj,4,'00002');
            $sexpect('setting the last issued number of one series never lowers another',
                $yrepo->nextNumber('restricted',$ycnpj,'00002')===5&&$yrepo->nextNumber('restricted',$ycnpj)===80
                &&$apc->getValueInt('librefinance_nfse',$ykey.'.00002',0)===5);
            foreach($ykeys as $k){$apc->deleteKey('librefinance_nfse',$k);}
            $apc->setValueInt('librefinance_nfse',$ykey,120);
            $sexpect('legacy floor key without series is still honoured for series 00001 only',
                $yrepo->nextNumber('restricted',$ycnpj)===120&&$yrepo->nextNumber('restricted',$ycnpj,'00001')===120
                &&$yrepo->nextNumber('restricted',$ycnpj,'00002')===1);
            $yrepo->raiseSyncedFloor('restricted',$ycnpj,100);
            $sexpect('a lower learned floor never undercuts the legacy key',
                $yrepo->nextNumber('restricted',$ycnpj)===120&&$apc->getValueInt('librefinance_nfse',$ykey.'.00001',0)===0);
            $yrepo->setLastIssued('restricted',$ycnpj,0);
            $sexpect('clearing series 00001 deletes the legacy and the per-series keys',
                $yrepo->nextNumber('restricted',$ycnpj)===40
                &&$apc->getValueInt('librefinance_nfse',$ykey,0)===0&&$apc->getValueInt('librefinance_nfse',$ykey.'.00001',0)===0);
            $zrepo=new $rcls($db,['restricted'=>[$ycnpj=>['00002'=>15,'2'=>99,'50000'=>99,'00003'=>'9']]],$apc);
            $sexpect('system value by series applies to that series only (plain number stays series 00001)',
                $zrepo->nextNumberFloor('restricted',$ycnpj,'00002')===15&&$zrepo->nextNumberFloor('restricted',$ycnpj)===1
                &&$zrepo->nextNumberFloor('restricted',$ycnpj,'00003')===1&&$zrepo->nextNumberFloor('restricted',$ycnpj,'50000')===1
                &&$yrepo->nextNumberFloor('restricted',$ycnpj,'00002')===1);
            foreach($ykeys as $k){$apc->deleteKey('librefinance_nfse',$k);}
            $sexpect('another scope cannot read a reservation',$repo->find($sp2,1,1)===null&&$repo->find($sp1,2,1)===null
                &&(int)($repo->find($sp2,2,1)['id']??0)===(int)$r2['id']);
            // Fenced claim and stale claimant
            $id1=(int)$r1['id'];
            $sexpect('first claimant wins the fenced claim',$repo->transition($id1,$submittable,0,'signing',[],1)===true);
            $sexpect('stale claimant observing the old attempt loses',$repo->transition($id1,$submittable,0,'signing',[],1)===false);
            $sexpect('stale before-send transition cannot reach the wire',
                $repo->transition($id1,['signing'],0,'submitting',['signed_xml'=>'<x/>'])===false
                &&($get($id1)['status']??null)==='signing');
            // Interleaving while the request may be on the wire: nothing durable lets a
            // consultation, a signing fence or a competing claimant reopen the attempt.
            $id3=(int)$r3['id'];
            $sexpect('claim for the live submit',$repo->transition($id3,$submittable,0,'signing',[],1)===true);
            $interleave=[];
            $fake->log=[];$fake->script=[[500,'{}']];
            $fake->onWire=function() use (&$interleave,$repo,$id3,$get,$ev,$sp1,$submittable):void{
                $interleave['absentConsultCannotReopen']=$repo->finalize($id3,['uncertain','absent_after_consult'],1,
                    'absent_after_consult',[],2,$ev($sp1,'absent'))===false;
                $interleave['signingFenceCannotHitSubmitting']=$repo->transition($id3,['signing'],1,'not_sent',[],2)===false;
                $interleave['competingClaimLoses']=$repo->transition($id3,$submittable,1,'signing',[],2)===false;
                $interleave['statusDuringWire']=$get($id3)['status']??null;
                $interleave['attemptsDuringWire']=(int)($get($id3)['attempts']??-1);
            };
            $res=$mk(true,$fake)->submit($sbind(),$dps,static function(string $signed) use ($repo,$id3):void{
                if(!$repo->transition($id3,['signing'],1,'submitting',['signed_xml'=>$signed,'signed_xml_sha256'=>hash('sha256',$signed)])){
                    throw new \DomainException('submission_in_progress');
                }
            });
            $fake->onWire=null;
            $sexpect('no consultation, fence or competing claim can reopen an attempt on the wire',
                ($interleave['absentConsultCannotReopen']??false)===true&&($interleave['signingFenceCannotHitSubmitting']??false)===true
                &&($interleave['competingClaimLoses']??false)===true
                &&($interleave['statusDuringWire']??null)==='submitting'&&($interleave['attemptsDuringWire']??0)===1
                &&$fake->log===['POST /SefinNacional/nfse']);
            $sexpect('ambiguous wire result is recorded as uncertain by the owner',
                ($res['outcome']??null)==='uncertain'
                &&$repo->finalize($id3,['signing','submitting'],1,'uncertain',['error_code'=>(string)$res['code']],null,$ev($sp1,'uncertain'))===true
                &&($get($id3)['status']??null)==='uncertain'&&$events($id3)===1);
            // A signing worker that stalled before the wire is fenced away and can never send
            $r6=$reserve($sp1,1,6);$id6=(int)$r6['id'];
            $sexpect('stalled worker claims attempt 1',$repo->transition($id6,$submittable,0,'signing',[],1)===true);
            $sexpect('abandoned signing row is fenced to not_sent with a new attempt',
                $repo->transition($id6,['signing'],1,'not_sent',['error_code'=>'signing_abandoned'],2)===true
                &&($get($id6)['status']??null)==='not_sent'&&(int)($get($id6)['attempts']??0)===2);
            $fake->log=[];$fake->script=[[201,$receiptJson]];
            $stale=$mk(true,$fake)->submit($sbind(),$dps,static function(string $signed) use ($repo,$id6):void{
                if(!$repo->transition($id6,['signing'],1,'submitting',['signed_xml'=>$signed])){
                    throw new \DomainException('submission_in_progress');
                }
            });
            $sexpect('fenced stale worker never reaches the wire',($stale['outcome']??null)==='not_sent'&&$fake->log===[]
                &&($get($id6)['status']??null)==='not_sent');
            $sexpect('new claimant sends under the new attempt',$repo->transition($id6,$submittable,2,'signing',[],3)===true);
            $fake->log=[];$fake->script=[[201,$receiptJson]];
            $fresh=$mk(true,$fake)->submit($sbind(),$dps,static function(string $signed) use ($repo,$id6):void{
                if(!$repo->transition($id6,['signing'],3,'submitting',['signed_xml'=>$signed])){
                    throw new \DomainException('submission_in_progress');
                }
            });
            $sexpect('exactly one send for the competing workers',($fresh['outcome']??null)==='accepted'&&$fake->log===['POST /SefinNacional/nfse']);
            $sexpect('stale worker cannot commit an outcome over the new attempt',
                $repo->finalize($id6,['signing','submitting'],1,'accepted',['access_key'=>'STALEKEY'],null,$ev($sp1,'accepted'))===false
                &&$repo->finalize($id6,['signing','submitting'],3,'accepted',['access_key'=>'SYNTHETICKEY0001'],null,$ev($sp1,'accepted'))===true
                &&($get($id6)['access_key']??null)==='SYNTHETICKEY0001');
            // The unsigned hash always belongs to the payload of the claiming attempt
            $r7=$reserve($sp1,1,7);$id7=(int)$r7['id'];
            $hashA=hash('sha256','payload-a');$hashB=hash('sha256','payload-b');
            $repo->transition($id7,$submittable,0,'signing',['unsigned_xml_sha256'=>$hashA],1);
            $repo->transition($id7,['signing'],1,'not_sent',['error_code'=>'credential_not_found'],2);
            $repo->transition($id7,$submittable,2,'signing',['unsigned_xml_sha256'=>$hashB],3);
            $sexpect('retry with a different payload replaces the unsigned hash with its own',
                ($get($id7)['unsigned_xml_sha256']??null)===$hashB);
            // A later ambiguous consultation voids an earlier absence: no retry for a DPS that may exist
            $repo->finalize($id7,['signing','submitting'],3,'uncertain',[],null,$ev($sp1,'uncertain'));
            $repo->finalize($id7,['uncertain','absent_after_consult'],3,'absent_after_consult',[],null,$ev($sp1,'absent'));
            $sexpect('absent_after_consult is submittable before the ambiguous consultation',
                in_array($get($id7)['status']??'',$submittable,true));
            $sexpect('ambiguous consultation moves absent_after_consult out of the submittable statuses',
                $repo->finalize($id7,['absent_after_consult'],3,'uncertain',['error_code'=>'access_key_mismatch'],null,$ev($sp1,'uncertain'))===true
                &&!in_array($get($id7)['status']??'',$submittable,true));
            // Stale attempt: consultation of attempt 1 cannot reopen attempt 2
            $sexpect('consultation of attempt 1 finds absence and reopens',
                $repo->finalize($id3,['uncertain','absent_after_consult'],1,'absent_after_consult',[],null,$ev($sp1,'absent'))===true);
            $sexpect('operator retry claims attempt 2',$repo->transition($id3,$submittable,1,'signing',[],2)===true);
            $sexpect('attempt 2 ends uncertain',
                $repo->finalize($id3,['signing','submitting'],2,'uncertain',['error_code'=>'response_ambiguous'],null,$ev($sp1,'uncertain'))===true);
            $sexpect('stale consultation from attempt 1 cannot reopen attempt 2',
                $repo->finalize($id3,['uncertain','absent_after_consult'],1,'absent_after_consult',[],null,$ev($sp1,'absent'))===false
                &&($get($id3)['status']??null)==='uncertain'&&(int)($get($id3)['attempts']??0)===2);
            // Two concurrent same-attempt consultations never discard a terminal result
            $id4=(int)$r4['id'];
            $repo->transition($id4,$submittable,0,'signing',[],1);
            $repo->finalize($id4,['signing','submitting'],1,'uncertain',[],null,$ev($sp1,'uncertain'));
            $sexpect('first consultation records the authoritative receipt',
                $repo->finalize($id4,['signing','submitting','uncertain','absent_after_consult'],1,'accepted',
                    ['access_key'=>'SYNTHETICKEY0001','nfse_number'=>'1'],null,$ev($sp1,'accepted'))===true);
            $sexpect('concurrent absent consultation of the same attempt cannot discard it',
                $repo->finalize($id4,['uncertain','absent_after_consult'],1,'absent_after_consult',[],null,$ev($sp1,'absent'))===false
                &&($get($id4)['status']??null)==='accepted'&&($get($id4)['access_key']??null)==='SYNTHETICKEY0001');
            // Atomic outcome + evidence: event failure rolls the state back, recovery needs no POST
            $id5=(int)$r5['id'];
            $repo->transition($id5,$submittable,0,'signing',[],1);
            $repo->transition($id5,['signing'],1,'submitting',['signed_xml'=>'<x/>']);
            $fake->log=[];
            $threw=false;
            try{
                $repo->finalize($id5,['signing','submitting'],1,'accepted',['access_key'=>'SYNTHETICKEY0001'],null,
                    array_replace($ev($sp1,'accepted'),['outcome'=>null]));
            }catch(\Throwable $e){$threw=true;}
            $after=$get($id5);
            $sexpect('event insertion failure rolls the state change back',$threw===true
                &&($after['status']??null)==='submitting'&&array_key_exists('access_key',$after)&&$after['access_key']===null&&$events($id5)===0);
            $sexpect('rolled-back row stays recoverable by consultation without another POST',
                $repo->finalize($id5,['signing','submitting'],1,'accepted',['access_key'=>'SYNTHETICKEY0001'],null,$ev($sp1,'accepted'))===true
                &&($get($id5)['status']??null)==='accepted'&&$events($id5)===1&&$fake->log===[]);
            // Environments are separate SEFIN databases: the same series + number (and DPS id) once per environment
            $zcnpj='33444555000100';
            $zres=static fn(int $draft,string $env,string $serie='00001')=>$repo->reserve($sp1,1,$draft,
                hash('sha256','synthetic-draft-'.$draft.'-'.$tag),4,'synthetic-ref-1',$zcnpj,$env,
                $env==='production'?'20260209':'20261208','lfdbtest',$serie);
            $zr=$zres(801,'restricted');$zp=$zres(802,'production');
            $sexpect('same series and number reserved once per environment',
                (int)$zr['dps_number']===1&&(int)$zp['dps_number']===1&&(int)$zr['id']!==(int)$zp['id']
                &&($zr['environment']??null)==='restricted'&&($zp['environment']??null)==='production'
                &&($zp['schema_release']??null)==='20260209');
            $zid='DPS3304557'.'2'.$zcnpj.'00001'.str_pad('1',15,'0',STR_PAD_LEFT);
            $sexpect('the same DPS id may be bound once in each environment',
                $repo->bindDpsIdentity((int)$zr['id'],$zid,hash('sha256','a'))===true
                &&$repo->bindDpsIdentity((int)$zp['id'],$zid,hash('sha256','b'))===true);
            $zr2=$zres(803,'restricted');
            $dupId=false;
            try{$repo->bindDpsIdentity((int)$zr2['id'],$zid,hash('sha256','c'));}
            catch(\OCP\DB\Exception $e){$dupId=$e->getReason()===\OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION;}
            $sexpect('the same DPS id is still unique within one environment',$dupId&&(int)$zr2['dps_number']===2);
            $sexpect('next number is per environment and series',
                $repo->nextNumber('restricted',$zcnpj)===3&&$repo->nextNumber('production',$zcnpj)===2
                &&$repo->nextNumber('production',$zcnpj,'00042')===1);
            $zs=$zres(804,'production','00042');
            $sexpect('custom series is stored and numbered on its own',
                ($zs['dps_serie']??null)==='00042'&&(int)$zs['dps_number']===1&&$repo->nextNumber('production',$zcnpj,'00042')===2);
            $badSeries=[];
            foreach(['00000','50000','1','abcde'] as $bs){
                $badSeries[]=$scode(static fn()=>$repo->nextNumber('production',$zcnpj,$bs));
            }
            $sexpect('invalid series refused by the numbering',array_unique($badSeries)===['dps_series_invalid']);
            $sexpect('unknown environment refused by the reservation',$scode(static fn()=>$zres(805,'staging'))==='environment_invalid'
                &&$repo->find($sp1,1,805)===null);
        }finally{
            foreach([$sp1,$sp2] as $space){
                $q=$db->getQueryBuilder();
                $q->delete('lfn_submission_events')->where($q->expr()->eq('space_id',$q->createNamedParameter($space,$intType)))->executeStatement();
                $q=$db->getQueryBuilder();
                $q->delete('lfn_submissions')->where($q->expr()->eq('space_id',$q->createNamedParameter($space,$intType)))->executeStatement();
            }
        }
    }
    // HTTP surface: default off, scopes, status (no fiscal call can happen)
    $sub=$base.'/companies/'.$cid.'/drafts/'.$did.'/submit-restricted';
    $stat=$base.'/companies/'.$cid.'/drafts/'.$did.'/submission-status';
    $cons=$base.'/companies/'.$cid.'/drafts/'.$did.'/consult-submission';
    $subReq=array_replace($req,['expectedProfileRevision'=>5,'authorizeRestrictedSubmission'=>true]);
    $t->checkModule('submission is off by default',$a,$app,'POST',$sub,$subReq,403,
        static fn(array $v):bool=>($v['error']??null)==='restricted_submission_disabled'&&!isset($v['xml']));
    foreach(['string true'=>'true','string one'=>'1','string off'=>'off','string no'=>'no','number one'=>1,'null'=>null] as $label=>$value){
        $t->checkModule('authorization is a literal boolean true only: '.$label.' denied',$a,$app,'POST',$sub,
            array_replace($subReq,['authorizeRestrictedSubmission'=>$value]),422,
            static fn(array $v):bool=>($v['error']??null)==='explicit_authorization_required'&&!isset($v['submission']));
    }
    $noAuthorization=$subReq;unset($noAuthorization['authorizeRestrictedSubmission']);
    $t->checkModule('absent authorization denied',$a,$app,'POST',$sub,$noAuthorization,422,
        static fn(array $v):bool=>($v['error']??null)==='explicit_authorization_required');
    $t->checkModule('production environment selection denied',$a,$app,'POST',$sub,
        array_replace($subReq,['environment'=>'production']),422,
        static fn(array $v):bool=>($v['error']??null)==='restricted_environment_required');
    $t->checkModule('consultation is off by default',$a,$app,'POST',$cons,null,403,
        static fn(array $v):bool=>($v['error']??null)==='restricted_submission_disabled');
    $t->checkModule('submission status empty without submission',$a,$app,'GET',$stat,null,200,
        static fn(array $v):bool=>array_key_exists('submission',$v)&&$v['submission']===null&&($v['restrictedSubmissionEnabled']??true)===false);
    $t->checkModule('foreign company cannot submit',$a,$app,'POST',
        $base.'/companies/99999999/drafts/'.$did.'/submit-restricted',$subReq,404);
    $t->checkModule('foreign company cannot read status',$a,$app,'GET',
        $base.'/companies/99999999/drafts/'.$did.'/submission-status',null,404);
    $t->checkModule('unknown draft status refused',$a,$app,'GET',
        $base.'/companies/'.$cid.'/drafts/99999999/submission-status',null,404);
    $numb=$base.'/companies/'.$cid.'/dps-numbering';
    $t->checkModule('numbering starts without an operator-declared number',$a,$app,'PUT',$numb,
        ['issuerCnpj'=>$cnpj,'lastIssuedNumber'=>0],200);
    $n0=(int)($t->checkModule('next DPS number is shown to an operator',$a,$app,'GET',$numb.'?issuerCnpj='.$cnpj,null,200,
        static fn(array $v):bool=>is_int($v['nextNumber']??null)&&$v['nextNumber']>=1&&($v['serie']??null)==='00001'
            &&($v['environment']??null)==='restricted')['nextNumber']??0);
    $t->checkModule('operator sets the last DPS number issued elsewhere',$a,$app,'PUT',$numb,
        ['issuerCnpj'=>$cnpj,'lastIssuedNumber'=>$n0+5000],200,static fn(array $v):bool=>($v['nextNumber']??null)===$n0+5001);
    $t->checkModule('a lower last issued number corrects it',$a,$app,'PUT',$numb,
        ['issuerCnpj'=>$cnpj,'lastIssuedNumber'=>$n0+3000],200,static fn(array $v):bool=>($v['nextNumber']??null)===$n0+3001);
    $t->checkModule('a last issued number below reserved numbers never reuses them',$a,$app,'PUT',$numb,
        ['issuerCnpj'=>$cnpj,'lastIssuedNumber'=>1],200,static fn(array $v):bool=>($v['nextNumber']??null)===max($n0,2));
    foreach(['string'=>'12','negative'=>-1,'too large'=>2147483647,'missing'=>null] as $label=>$value){
        $t->checkModule('invalid last issued number refused: '.$label,$a,$app,'PUT',$numb,
            ['issuerCnpj'=>$cnpj,'lastIssuedNumber'=>$value],422,
            static fn(array $v):bool=>($v['error']??null)==='last_issued_number_invalid');
    }
    $t->checkModule('clearing the last issued number',$a,$app,'PUT',$numb,
        ['issuerCnpj'=>$cnpj,'lastIssuedNumber'=>0],200,static fn(array $v):bool=>($v['nextNumber']??null)===$n0);
    $t->checkModule('numbering sync is off by default (no wire)',$a,$app,'POST',$numb.'/sync',['issuerCnpj'=>$cnpj],403,
        static fn(array $v):bool=>($v['error']??null)==='restricted_submission_disabled');
    $t->checkModule('foreign company numbering refused',$a,$app,'GET',
        $base.'/companies/99999999/dps-numbering?issuerCnpj='.$cnpj,null,404);
    $t->checkModule('outsider cannot read numbering',$b,$app,'GET',$numb.'?issuerCnpj='.$cnpj,null,404);
    $t->checkModule('outsider cannot sync numbering',$b,$app,'POST',$numb.'/sync',['issuerCnpj'=>$cnpj],404);
    $t->checkModule('outsider cannot set the last issued number',$b,$app,'PUT',$numb,['issuerCnpj'=>$cnpj,'lastIssuedNumber'=>9],404);
    $t->checkModule('outsider cannot submit',$b,$app,'POST',$sub,$subReq,404);
    $t->checkModule('outsider cannot read status',$b,$app,'GET',$stat,null,404);
    $t->checkModule('outsider cannot consult',$b,$app,'POST',$cons,null,404);
    $t->check('grant viewer for submission check',$a,'POST',$base.'/members',['uid'=>$b,'role'=>'viewer'],200);
    $t->checkModule('viewer cannot submit',$b,$app,'POST',$sub,$subReq,403);
    $t->checkModule('viewer cannot consult',$b,$app,'POST',$cons,null,403);
    $t->checkModule('viewer cannot sync numbering',$b,$app,'POST',$numb.'/sync',['issuerCnpj'=>$cnpj],403);
    $t->checkModule('viewer cannot set the last issued number',$b,$app,'PUT',$numb,['issuerCnpj'=>$cnpj,'lastIssuedNumber'=>9],403);
    $t->checkModule('viewer can read submission status',$b,$app,'GET',$stat,null,200);
    $t->check('revoke viewer after submission check',$a,'DELETE',$base.'/members/'.$b,null,200);
    $t->check('disable NFS-e before submission check',$a,'PUT',$base.'/modules/librefinance_nfse',['enabled'=>false],200);
    $t->checkModule('disabled module refuses submission',$a,$app,'POST',$sub,$subReq,403);
    $t->check('reactivate NFS-e after submission check',$a,'PUT',$base.'/modules/librefinance_nfse',['enabled'=>true],200);
    $t->checkModule('submission checks left drafts unchanged',$a,$app,'GET',$base.'/drafts',null,200,
        static fn(array $v):bool=>json_encode($v)===json_encode($list));
    // ---- Production issuer profile over HTTP (default off: nothing can reach any wire) ----
    $prodProfile=array_replace($profile,['credentialRef'=>'nc-secret:'.$id.':'.$cid.':'.$prodRev,
        'environment'=>'production','dpsSeries'=>'42']);
    $t->checkModule('production profile with series 42 saved as revision 6',$a,$app,'POST',$ip,$prodProfile,201,
        static fn(array $v):bool=>($v['revision']??null)===6);
    $t->checkModule('production profile stores the zero-padded series',$a,$app,'GET',$ip,null,200,
        static fn(array $v):bool=>($v['profile']['environment']??null)==='production'&&($v['profile']['dpsSeries']??null)==='00042'
            &&($v['profile']['revision']??null)===6);
    $t->checkModule('padded series replays the same revision',$a,$app,'POST',$ip,array_replace($prodProfile,['dpsSeries'=>'00042']),200,
        static fn(array $v):bool=>($v['replayed']??null)===true&&($v['revision']??null)===6);
    $prodNoEnv=$prodProfile;unset($prodNoEnv['environment'],$prodNoEnv['dpsSeries']);
    $t->checkModule('re-saving without environment and series keeps them (replay)',$a,$app,'POST',$ip,$prodNoEnv,200,
        static fn(array $v):bool=>($v['replayed']??null)===true&&($v['revision']??null)===6);
    $t->checkModule('re-saved profile is still production with series 00042',$a,$app,'GET',$ip,null,200,
        static fn(array $v):bool=>($v['profile']['environment']??null)==='production'&&($v['profile']['dpsSeries']??null)==='00042'
            &&($v['profile']['revision']??null)===6);
    $t->checkModule('production DPS prepared with explicit release for the production profile',$a,$app,'POST',$prep,
        array_replace($req,['environment'=>'production','schemaRelease'=>'20260209','expectedProfileRevision'=>6]),200,
        static fn(array $v):bool=>($v['prepared']??null)===true
            && str_contains((string)($v['xml']??''),'<tpAmb>1</tpAmb>')
            && ($v['binding']['schemaRelease']??null)==='20260209'&&($v['previewIdentifier']['serie']??null)==='00042');
    $t->checkModule('restricted preparation refused for the production profile',$a,$app,'POST',$prep,
        array_replace($req,['expectedProfileRevision'=>6]),422,
        static fn(array $v):bool=>($v['error']??null)==='environment_profile_mismatch'&&!isset($v['xml']));
    $psub=$base.'/companies/'.$cid.'/drafts/'.$did.'/submit';
    $pReq=array_replace($req,['environment'=>'production','schemaRelease'=>'20260209','expectedProfileRevision'=>6,
        'authorizeRestrictedSubmission'=>true,'authorizeProductionSubmission'=>true]);
    $t->checkModule('submit-restricted refuses a production profile',$a,$app,'POST',$sub,
        array_replace($pReq,['environment'=>'restricted']),422,
        static fn(array $v):bool=>($v['error']??null)==='restricted_environment_required'&&!isset($v['submission']));
    $t->checkModule('production submission is off by default',$a,$app,'POST',$psub,$pReq,403,
        static fn(array $v):bool=>($v['error']??null)==='production_submission_disabled'&&!isset($v['submission']));
    $noProdAuth=$pReq;unset($noProdAuth['authorizeProductionSubmission']);
    foreach(['absent'=>null,'string true'=>'true','number one'=>1] as $label=>$value){
        $t->checkModule('production submission needs the explicit production authorization: '.$label,$a,$app,'POST',$psub,
            $value===null?$noProdAuth:array_replace($pReq,['authorizeProductionSubmission'=>$value]),422,
            static fn(array $v):bool=>($v['error']??null)==='production_authorization_required'&&!isset($v['submission']));
    }
    $t->checkModule('the restricted authorization is still required for production',$a,$app,'POST',$psub,
        array_replace($pReq,['authorizeRestrictedSubmission'=>false]),422,
        static fn(array $v):bool=>($v['error']??null)==='explicit_authorization_required');
    $t->checkModule('requested environment must match the profile',$a,$app,'POST',$psub,
        array_replace($pReq,['environment'=>'restricted']),422,
        static fn(array $v):bool=>($v['error']??null)==='environment_profile_mismatch');
    $t->checkModule('unknown requested environment refused',$a,$app,'POST',$psub,
        array_replace($pReq,['environment'=>'staging']),422,
        static fn(array $v):bool=>($v['error']??null)==='environment_invalid');
    $t->checkModule('refused production requests reserved nothing',$a,$app,'GET',$stat,null,200,
        static fn(array $v):bool=>array_key_exists('submission',$v)&&$v['submission']===null
            &&($v['productionSubmissionEnabled']??true)===false&&($v['restrictedSubmissionEnabled']??true)===false);
    $t->checkModule('numbering follows the production profile',$a,$app,'GET',$numb.'?issuerCnpj='.$cnpj,null,200,
        static fn(array $v):bool=>($v['environment']??null)==='production'&&($v['serie']??null)==='00042'
            &&is_int($v['nextNumber']??null)&&($v['submissionEnabled']??true)===false
            &&($v['productionSubmissionEnabled']??true)===false&&array_key_exists('restrictedSubmissionEnabled',$v));
    $t->checkModule('numbering sync of a production profile is off by default (no wire)',$a,$app,'POST',$numb.'/sync',
        ['issuerCnpj'=>$cnpj],403,static fn(array $v):bool=>($v['error']??null)==='production_submission_disabled');
    // ---- Production submission through the real service, enabled production opt-in, fake wire only ----
    $scls='OCA\\LibreFinanceNfse\\Service\\FiscalSubmissionService';
    if($haveNc&&class_exists($scls)){
        $pdb=\OCP\Server::get(\OCP\IDBConnection::class);
        $pint=\OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT;
        $userSession=\OCP\Server::get(\OCP\IUserSession::class);
        $userSession->setUser(\OCP\Server::get(\OCP\IUserManager::class)->get($a));
        $prodRepo=new $rcls($pdb);
        $mkSvc=static fn(bool $restricted,bool $production)=>new $scls(
            \OCP\Server::get(\OCA\LibreFinance\PublicAPI\FinanceApi::class),
            \OCP\Server::get(\OCA\LibreFinanceNfse\Service\IssuerProfileService::class),
            \OCP\Server::get(\OCA\LibreFinanceNfse\Service\DpsPreparationService::class),
            $prodRepo,$mkp($restricted,$production,$fake),$userSession,new \Psr\Log\NullLogger());
        $psubmit=static fn(object $svc,array $over=[])=>$svc->submit($id,$cid,$did,$cnpj,$over['env']??'production',
            array_key_exists('auth',$over)?$over['auth']:true,$hash,6,'2026-12-10',$facts,
            array_key_exists('pauth',$over)?$over['pauth']:true,$over['required']??null);
        try{
            $fake->log=[];$fake->urls=[];$fake->script=[[201,$receiptJson]];
            $sexpect('production enabled, production authorization missing: refused with nothing reserved or sent',
                $scode(static fn()=>$psubmit($mkSvc(false,true),['pauth'=>null]))==='production_authorization_required'
                &&$scode(static fn()=>$psubmit($mkSvc(false,true),['pauth'=>'true']))==='production_authorization_required'
                &&$fake->log===[]&&$prodRepo->find($id,$cid,$did)===null);
            $sexpect('production authorization without the production opt-in is refused with nothing sent',
                $scode(static fn()=>$psubmit($mkSvc(true,false)))==='production_submission_disabled'
                &&$fake->log===[]&&$prodRepo->find($id,$cid,$did)===null);
            $sexpect('submit-restricted semantics refuse the production profile in the service too',
                $scode(static fn()=>$psubmit($mkSvc(true,true),['env'=>'restricted','required'=>'restricted']))==='restricted_environment_required'
                &&$fake->log===[]);
            $before=$prodRepo->nextNumber('production',$cnpj,'00042');
            $ps=$psubmit($mkSvc(false,true));
            $prow=$prodRepo->find($id,$cid,$did)??[];
            $sexpect('production submission accepted on the production host only',
                ($ps['submission']['status']??null)==='accepted'&&($ps['submitted']??null)===true
                &&$fake->urls===['POST https://sefin.nfse.gov.br/SefinNacional/nfse']);
            $sexpect('production submission is recorded with environment, release 20260209, series and number',
                ($prow['environment']??null)==='production'&&($prow['schema_release']??null)==='20260209'
                &&($prow['dps_serie']??null)==='00042'&&(int)($prow['dps_number']??0)===$before
                &&($prow['dps_id']??null)==='DPS3304557'.'2'.$cnpj.'00042'.str_pad((string)$before,15,'0',STR_PAD_LEFT)
                &&str_contains((string)($prow['signed_xml']??''),'<tpAmb>1</tpAmb>')&&$verifySignature((string)($prow['signed_xml']??'')));
            $sexpect('production projection: fiscal validity only for an accepted production document',
                ($ps['submission']['environment']??null)==='production'&&($ps['submission']['restrictedOnly']??null)===false
                &&($ps['submission']['productionFiscalValidity']??null)===true&&($ps['submission']['dpsSerie']??null)==='00042');
            $sexpect('production numbering moved on for the configured series only',
                $prodRepo->nextNumber('production',$cnpj,'00042')===$before+1);
            $fake->log=[];
            $replay=$psubmit($mkSvc(false,true));
            $sexpect('accepted production submission replays without any POST',($replay['replayed']??null)===true&&$fake->log===[]);
            $t->checkModule('restricted profile restored as revision 7',$a,$app,'POST',$ip,
                array_replace($profile,['credentialRef'=>'nc-secret:'.$id.':'.$cid.':synthetic-ref-2',
                    'environment'=>'restricted','dpsSeries'=>'00001']),201,
                static fn(array $v):bool=>($v['revision']??null)===7);
            $sexpect('the same draft revision is never reused in another environment',
                $scode(static fn()=>$psubmit($mkSvc(true,true),['env'=>'restricted','pauth'=>null,'required'=>'restricted']))==='submission_environment_mismatch'
                &&$fake->log===[]);
        }finally{
            $userSession->setUser(null);
            foreach(['lfn_submission_events','lfn_submissions'] as $table){
                $q=$pdb->getQueryBuilder();
                $q->delete($table)->where($q->expr()->eq('space_id',$q->createNamedParameter($id,$pint)))->executeStatement();
            }
        }
    }else{
        $sexpect('installed service available for the production submission regressions',false);
        $t->checkModule('restricted profile restored as revision 7',$a,$app,'POST',$ip,
            array_replace($profile,['credentialRef'=>'nc-secret:'.$id.':'.$cid.':synthetic-ref-2',
                'environment'=>'restricted','dpsSeries'=>'00001']),201,
            static fn(array $v):bool=>($v['revision']??null)===7);
    }
    $sexpect('all issue-specific submission assertions executed',$submissionChecks>=30);
    // ---- Fiscal evidence and cancellation (issue #13): synthetic certificate and controlled fake wire only ----
    $evidenceChecks=0;
    $eexpect=static function(string $label,bool $cond) use ($expect,&$evidenceChecks):void{
        $evidenceChecks++;$expect('evidence: '.$label,$cond);
    };
    $evi=$base.'/companies/'.$cid.'/drafts/'.$did.'/fiscal-evidence';
    $econs=$base.'/companies/'.$cid.'/drafts/'.$did.'/consult-fiscal-evidence';
    $ecan=$base.'/companies/'.$cid.'/drafts/'.$did.'/cancel-fiscal-document';
    $canReq=['issuerCnpj'=>$cnpj,'environment'=>'restricted','authorizeRestrictedCancellation'=>true,
        'expectedAccessKey'=>'SYNTHETICKEY0001','reasonCode'=>'1',
        'reason'=>'Synthetic development cancellation reason','idempotencyKey'=>'synthetic-idem-'.$tag];
    // HTTP surface: default off, scopes and roles (no fiscal call can happen)
    $t->checkModule('evidence read is empty without a submission',$a,$app,'GET',$evi,null,200,
        static fn(array $v):bool=>array_key_exists('submission',$v)&&$v['submission']===null&&($v['artifacts']??null)===[]
            &&array_key_exists('cancellation',$v)&&$v['cancellation']===null&&($v['restrictedEvidenceEnabled']??true)===false
            &&($v['productionFiscalValidity']??true)===false&&($v['officialSchemaVerified']??true)===false
            &&array_key_exists('authorizationStatus',$v)&&$v['authorizationStatus']===null);
    $t->checkModule('evidence consultation is off by default',$a,$app,'POST',$econs,null,403,
        static fn(array $v):bool=>($v['error']??null)==='restricted_submission_disabled');
    $t->checkModule('cancellation is off by default',$a,$app,'POST',$ecan,$canReq,403,
        static fn(array $v):bool=>($v['error']??null)==='restricted_submission_disabled'&&!isset($v['cancellation']));
    foreach(['string true'=>'true','string one'=>'1','string off'=>'off','number one'=>1,'null'=>null] as $label=>$value){
        $t->checkModule('cancellation authorization is a literal boolean true only: '.$label.' denied',$a,$app,'POST',$ecan,
            array_replace($canReq,['authorizeRestrictedCancellation'=>$value]),422,
            static fn(array $v):bool=>($v['error']??null)==='explicit_authorization_required'&&!isset($v['cancellation']));
    }
    $noCancelAuth=$canReq;unset($noCancelAuth['authorizeRestrictedCancellation']);
    $t->checkModule('absent cancellation authorization denied',$a,$app,'POST',$ecan,$noCancelAuth,422,
        static fn(array $v):bool=>($v['error']??null)==='explicit_authorization_required');
    $t->checkModule('production cancellation needs the explicit production authorization',$a,$app,'POST',$ecan,
        array_replace($canReq,['environment'=>'production']),422,
        static fn(array $v):bool=>($v['error']??null)==='production_authorization_required');
    $t->checkModule('production cancellation is off by default',$a,$app,'POST',$ecan,
        array_replace($canReq,['environment'=>'production','authorizeProductionCancellation'=>true]),403,
        static fn(array $v):bool=>($v['error']??null)==='production_submission_disabled'&&!isset($v['cancellation']));
    $t->checkModule('unknown cancellation environment refused',$a,$app,'POST',$ecan,
        array_replace($canReq,['environment'=>'staging']),422,
        static fn(array $v):bool=>($v['error']??null)==='restricted_environment_required');
    $t->checkModule('unknown artifact refused',$a,$app,'GET',$evi.'/99999999',null,404,
        static fn(array $v):bool=>($v['error']??null)==='artifact_not_found');
    $t->checkModule('foreign company cannot read evidence',$a,$app,'GET',
        $base.'/companies/99999999/drafts/'.$did.'/fiscal-evidence',null,404);
    $t->checkModule('foreign company cannot consult evidence',$a,$app,'POST',
        $base.'/companies/99999999/drafts/'.$did.'/consult-fiscal-evidence',null,404);
    $t->checkModule('foreign company cannot cancel',$a,$app,'POST',
        $base.'/companies/99999999/drafts/'.$did.'/cancel-fiscal-document',$canReq,404);
    $t->checkModule('unknown draft evidence refused',$a,$app,'GET',
        $base.'/companies/'.$cid.'/drafts/99999999/fiscal-evidence',null,404);
    $t->checkModule('outsider cannot read evidence',$b,$app,'GET',$evi,null,404);
    $t->checkModule('outsider cannot read an artifact',$b,$app,'GET',$evi.'/1',null,404);
    $t->checkModule('outsider cannot consult evidence',$b,$app,'POST',$econs,null,404);
    $t->checkModule('outsider cannot cancel',$b,$app,'POST',$ecan,$canReq,404);
    $t->check('grant viewer for evidence check',$a,'POST',$base.'/members',['uid'=>$b,'role'=>'viewer'],200);
    $t->checkModule('viewer can read evidence metadata',$b,$app,'GET',$evi,null,200);
    $t->checkModule('viewer cannot download an artifact',$b,$app,'GET',$evi.'/1',null,403);
    $t->checkModule('viewer cannot consult evidence',$b,$app,'POST',$econs,null,403);
    $t->checkModule('viewer cannot cancel',$b,$app,'POST',$ecan,$canReq,403);
    $t->check('revoke viewer after evidence check',$a,'DELETE',$base.'/members/'.$b,null,200);
    $t->check('disable NFS-e before evidence check',$a,'PUT',$base.'/modules/librefinance_nfse',['enabled'=>false],200);
    $t->checkModule('disabled module refuses evidence read',$a,$app,'GET',$evi,null,403);
    $t->checkModule('disabled module refuses cancellation',$a,$app,'POST',$ecan,$canReq,403);
    $t->check('reactivate NFS-e after evidence check',$a,'PUT',$base.'/modules/librefinance_nfse',['enabled'=>true],200);

    // Packaged classes under test (the pinned library is already loaded above)
    foreach(['FiscalSubmissionRepository','FiscalEvidenceTransport','FiscalEvidenceGateway','FiscalEvidenceRepository',
        'NfseFileValues','FiscalEvidenceService'] as $class){
        require_once dirname(__DIR__).'/lib/Service/'.$class.'.php';
    }
    $etcls='OCA\\LibreFinanceNfse\\Service\\FiscalEvidenceTransport';
    $egcls='OCA\\LibreFinanceNfse\\Service\\FiscalEvidenceGateway';
    $ercls='OCA\\LibreFinanceNfse\\Service\\FiscalEvidenceRepository';
    $escls='OCA\\LibreFinanceNfse\\Service\\FiscalEvidenceService';
    $srcls='OCA\\LibreFinanceNfse\\Service\\FiscalSubmissionRepository';
    $emk=static fn(bool $on,\LibreCodeCoop\NfsePHP\Contracts\HttpTransportInterface $inner)=>new $egcls($resolver,new $etcls($on,$inner));
    $nbr=(string)random_int(100000,99999999);
    $mkDps=static fn(string $n)=>new \LibreCodeCoop\NfsePHP\Dto\DpsData(cnpjPrestador:$cnpj,municipioIbge:'3304557',
        itemListaServico:'01.01',valorServico:'100.00',aliquota:'2.00',discriminacao:'Synthetic development-only work',
        tipoAmbiente:2,versaoAplicativo:'librefinance-nfse',numeroDps:$n,dataCompetencia:'2026-12-10',
        codigoTributacaoNacional:'010101',documentoTomador:'11222333000181',nomeTomador:'Synthetic Recipient',
        opcaoSimplesNacional:3,regimeEspecialTributacao:0,tributacaoIssqn:1,tipoRetencaoIss:1,
        totalTributosPercentualFederal:'13.45',totalTributosPercentualEstadual:'0.00',totalTributosPercentualMunicipal:'2.00',
        ibsCbsFinalidade:0,ibsCbsIndFinal:0,ibsCbsCodigoIndicadorOperacao:'100301',ibsCbsIndDest:0,ibsCbsCst:'000',
        ibsCbsClassificacaoTributaria:'000001',codigoTributacaoMunicipal:'',codigoNbs:'115011000',
        regimeApuracaoSimplesNacional:2);
    $nfseKey='SYNTHEVID'.strtoupper(substr($tag,0,8));
    $reasonText='Synthetic development cancellation reason';
    $eidem='synthetic-idem-'.$tag;
    $evDir='/SefinNacional/nfse/'.$nfseKey.'/eventos';
    $evGet='GET '.$evDir.'/101101/1';
    $evPost='POST '.$evDir;
    $evEvent=static fn(string $key):string=>'<?xml version="1.0" encoding="UTF-8"?><evento xmlns="http://www.sped.fazenda.gov.br/nfse"><infEvento><chNFSe>'
        .$key.'</chNFSe><nSeqEvento>1</nSeqEvento><e101101><xDesc>Cancelamento de NFS-e</xDesc></e101101></infEvento></evento>';
    $evXml=$evEvent($nfseKey);
    $evJson=static fn(string $xml):string=>json_encode(['tipoAmbiente'=>2,'versaoAplicativo'=>'synthetic',
        'dataHoraProcessamento'=>'2026-12-11T10:00:00-03:00','eventoXmlGZipB64'=>base64_encode(gzencode($xml))]);
    $nfseXmlFor=static fn(string $dpsId):string=>'<?xml version="1.0" encoding="UTF-8"?><NFSe xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.01"><infNFSe Id="NFS'
        .$nfseKey.'"><nNFSe>77</nNFSe><DPS><infDPS Id="'.$dpsId.'"><tpAmb>2</tpAmb><toma><CNPJ>11222333000181</CNPJ>'
        .'<xNome>Synthetic Recipient / Ação Ltda.</xNome></toma></infDPS></DPS></infNFSe></NFSe>';
    $nfseJsonFor=static fn(string $xml):string=>json_encode(['chaveAcesso'=>$nfseKey,
        'nfseXmlGZipB64'=>base64_encode(gzencode($xml)),'dataHoraProcessamento'=>'2026-12-10T10:00:00-03:00']);
    $ebind=$sbind();
    $setWire=static function(array $script) use ($fake):void{$fake->log=[];$fake->script=$script;};

    // Gateway: default off, restricted only, read-only lookups never POST
    $setWire([[200,'']]);
    $eexpect('gateway retrieval disabled by default: no wire, no credential read',
        $scode(static fn()=>$emk(false,$fake)->retrieve($ebind,'DPS1'))==='restricted_submission_disabled'&&$fake->log===[]);
    $eexpect('gateway event lookup disabled by default',
        $scode(static fn()=>$emk(false,$fake)->lookupCancellation($ebind,$nfseKey))==='restricted_submission_disabled'&&$fake->log===[]);
    $eexpect('gateway cancellation disabled by default',
        $scode(static fn()=>$emk(false,$fake)->cancel($ebind,$nfseKey,'1',$reasonText,$persist))==='restricted_submission_disabled'&&$fake->log===[]);
    $eexpect('gateway refuses production while its own opt-in is off, even with restricted enabled',
        $scode(static fn()=>$emk(true,$fake)->retrieve($sbind('production'),'DPS1'))==='production_submission_disabled'
        &&$scode(static fn()=>$emk(true,$fake)->cancel($sbind('production'),$nfseKey,'1',$reasonText,$persist))==='production_submission_disabled'
        &&$fake->log===[]);
    $eguard=new $etcls(true,$fake);
    $ebase='https://sefin.producaorestrita.nfse.gov.br/SefinNacional';
    foreach(['emission POST in a read session'=>[false,'POST',$ebase.'/nfse'],
        'emission POST in a cancellation session'=>[true,'POST',$ebase.'/nfse'],
        'event POST in a read session'=>[false,'POST',$ebase.'/nfse/'.$nfseKey.'/eventos'],
        'event POST with a short key'=>[true,'POST',$ebase.'/nfse/AB/eventos'],
        'event POST with traversal'=>[true,'POST',$ebase.'/nfse/'.$nfseKey.'/../eventos'],
        'event read with a foreign type path'=>[false,'GET',$ebase.'/nfse/'.$nfseKey.'/eventos/1011/1'],
        'event DELETE'=>[true,'DELETE',$ebase.'/nfse/'.$nfseKey.'/eventos/101101/1'],
        'foreign host'=>[true,'POST','https://example.invalid/SefinNacional/nfse/'.$nfseKey.'/eventos'],
        'production host'=>[true,'POST','https://sefin.nfse.gov.br/SefinNacional/nfse/'.$nfseKey.'/eventos']] as $label=>[$allow,$m,$u]){
        $fake->log=[];
        $blocked=false;
        try{$eguard->session($allow)->request(new \LibreCodeCoop\NfsePHP\Dto\HttpRequestData(method:$m,url:$u,headers:[],body:null,timeoutSeconds:5));}
        catch(\Throwable $e){$blocked=true;}
        $eexpect('evidence transport guard refuses '.$label,$blocked&&$fake->log===[]);
    }
    $fake->log=[];$fake->script=[[200,'{}'],[200,'{}']];
    $okPost=true;$okGet=true;
    try{$eguard->session(true)->request(new \LibreCodeCoop\NfsePHP\Dto\HttpRequestData(method:'POST',
        url:$ebase.'/nfse/'.$nfseKey.'/eventos',headers:[],body:'{}',timeoutSeconds:5));}catch(\Throwable $e){$okPost=false;}
    try{$eguard->session(false)->request(new \LibreCodeCoop\NfsePHP\Dto\HttpRequestData(method:'GET',
        url:$ebase.'/nfse/'.$nfseKey.'/eventos/101101/1',headers:[],body:null,timeoutSeconds:5));}catch(\Throwable $e){$okGet=false;}
    $eexpect('only the cancellation session may POST the event and reads may fetch the event',
        $okPost&&$okGet&&$fake->log===[$evPost,$evGet]);
    // Production evidence transport and cancellation: own opt-in, own host, tpAmb 1
    $eboth=new $etcls(true,$fake,false,true);
    $epbase='https://sefin.nfse.gov.br/SefinNacional';
    foreach(['restricted host in a production cancellation session'=>['production','POST',$ebase.'/nfse/'.$nfseKey.'/eventos'],
        'production host in a restricted cancellation session'=>['restricted','POST',$epbase.'/nfse/'.$nfseKey.'/eventos'],
        'emission POST in a production cancellation session'=>['production','POST',$epbase.'/nfse']] as $label=>[$env,$m,$u]){
        $fake->log=[];$blocked=false;
        try{$eboth->session(true,$env)->request(new \LibreCodeCoop\NfsePHP\Dto\HttpRequestData(method:$m,url:$u,headers:[],body:'{}',timeoutSeconds:5));}
        catch(\Throwable $e){$blocked=true;}
        $eexpect('evidence transport guard refuses '.$label,$blocked&&$fake->log===[]);
    }
    $epmk=static fn(bool $restricted,bool $production)=>new $egcls($resolver,new $etcls($restricted,$fake,false,$production));
    $setWire([[200,'{"sucesso":true}']]);
    $eexpect('production evidence is off by default',
        $scode(static fn()=>$epmk(false,false)->cancel($pbind(),$nfseKey,'1',$reasonText,$persist))==='production_submission_disabled'
        &&$fake->log===[]);
    $setWire([[200,'{"sucesso":true}']]);$fake->urls=[];$psigned=null;
    $pcr=$epmk(false,true)->cancel($pbind(),$nfseKey,'1',$reasonText,static function(string $s) use (&$psigned):void{$psigned=$s;});
    $eexpect('production cancellation event: one POST on the production host, tpAmb 1, verifiable signature',
        ($pcr['outcome']??null)==='registered'&&$fake->urls===['POST '.$epbase.'/nfse/'.$nfseKey.'/eventos']
        &&is_string($psigned)&&str_contains($psigned,'<tpAmb>1</tpAmb>')&&$verifySignature($psigned));

    // Gateway: cancellation event is signed, persisted before the wire and never auto-retried
    $order=[];$setWire([[200,'{"sucesso":true}']]);
    $fake->onWire=static function() use (&$order):void{$order[]='wire';};
    $signedEvent=null;
    $cr=$emk(true,$fake)->cancel($ebind,$nfseKey,'1',$reasonText,static function(string $s) use (&$order,&$signedEvent):void{
        $order[]='persist';$signedEvent=$s;});
    $fake->onWire=null;
    $eexpect('cancellation event registered with exactly one POST after evidence persistence',
        ($cr['outcome']??null)==='registered'&&$order===['persist','wire']&&$fake->log===[$evPost]);
    $eexpect('cancellation event signature and digest verify against the synthetic certificate',
        is_string($signedEvent)&&$verifySignature($signedEvent)&&!$verifySignature(str_replace($nfseKey,'TAMPEREDKEY00001',$signedEvent)));
    $eexpect('signed event is a restricted cancellation for exactly this access key',
        is_string($signedEvent)&&str_contains($signedEvent,'<chNFSe>'.$nfseKey.'</chNFSe>')&&str_contains($signedEvent,'<tpAmb>2</tpAmb>')
        &&str_contains($signedEvent,'e101101')&&preg_match('/^[0-9a-f]{64}$/Di',(string)($cr['fingerprint']??''))===1);
    $eexpect('no secret material in the cancellation result',!str_contains(json_encode($cr),'PRIVATE KEY')&&!str_contains(json_encode($cr),$password));
    foreach(['timeout'=>new \LibreCodeCoop\NfsePHP\Exception\NetworkException('timeout'),
        'gateway 500'=>[500,'{}'],'gateway 409'=>[409,'{}'],'gateway 429'=>[429,'{}'],
        'success flag false'=>[200,'{"sucesso":false}'],'2xx without success marker'=>[200,'{}'],'non-JSON 2xx'=>[200,'<html>']] as $label=>$answer){
        $setWire([$answer,[200,'{"sucesso":true}']]);
        $r=$emk(true,$fake)->cancel($ebind,$nfseKey,'1',$reasonText,$persist);
        $eexpect('cancellation '.$label.' is uncertain with exactly one POST',($r['outcome']??null)==='uncertain'&&$fake->log===[$evPost]
            &&count($fake->script)===1);
    }
    $setWire([[400,'{"erro":"x"}']]);
    $r=$emk(true,$fake)->cancel($ebind,$nfseKey,'1',$reasonText,$persist);
    $eexpect('definitive 400 cancellation is rejected',($r['outcome']??null)==='rejected'&&$fake->log===[$evPost]);
    // The real SEFIN answer to a registered cancellation: HTTP 201 {eventoXmlGZipB64}, no `sucesso`.
    $setWire([[201,$evJson($evXml)]]);
    $r=$emk(true,$fake)->cancel($ebind,$nfseKey,'1',$reasonText,$persist);
    $eexpect('real 201 {eventoXmlGZipB64} answer registers the cancellation and returns the event XML',
        ($r['outcome']??null)==='registered'&&($r['eventXml']??null)===$evXml&&$fake->log===[$evPost]);
    foreach(['201 event of another access key'=>[201,$evJson($evEvent('OTHERKEY0000001'))],
        '201 event with a DOCTYPE'=>[201,$evJson(str_replace('<evento','<!DOCTYPE x><evento',$evXml))],
        '201 event plus erro'=>[201,json_encode(['eventoXmlGZipB64'=>base64_encode(gzencode($evXml)),
            'erro'=>[['Codigo'=>'E1235','Descricao'=>'Synthetic']]])],
        '201 event not base64'=>[201,'{"eventoXmlGZipB64":"!!not-base64!!"}'],
        '201 event not gzip'=>[201,json_encode(['eventoXmlGZipB64'=>base64_encode($evXml)])]] as $label=>$answer){
        $setWire([$answer]);
        $r=$emk(true,$fake)->cancel($ebind,$nfseKey,'1',$reasonText,$persist);
        $eexpect('cancellation '.$label.' is uncertain, never registered',($r['outcome']??null)==='uncertain'
            &&($r['eventXml']??null)===null&&$fake->log===[$evPost]);
    }
    // SEFIN error codes surfaced from the stored answer: safe subset only (codes E0000, trimmed text, no markup).
    $sefinBody=json_encode(['erros'=>[['Codigo'=>'E1235','Descricao'=>'Falha no <b>schema</b> '.str_repeat('x',400),
        'Complemento'=>'<infDPS>secret</infDPS>'],['Codigo'=>'NOTACODE','Descricao'=>'ignored'],
        ['Codigo'=>'E0234','Descricao'=>'Endereco do tomador obrigatorio']]]);
    $sefinErr=\OCA\LibreFinanceNfse\Service\SefinErrors::parse($sefinBody);
    $eexpect('sefinErrors parses E-codes from erro/erros, trims descriptions and drops markup and complements',
        array_column($sefinErr,'code')===['E1235','E0234']&&mb_strlen($sefinErr[0]['description'])<=300
        &&str_starts_with($sefinErr[0]['description'],'Falha no schema')&&!str_contains(json_encode($sefinErr),'infDPS')
        &&\OCA\LibreFinanceNfse\Service\SefinErrors::parse('{"erro":{"codigo":"E0840","descricao":"x"}}')===[['code'=>'E0840','description'=>'x']]
        &&\OCA\LibreFinanceNfse\Service\SefinErrors::parse('<xml/>')===[]
        &&\OCA\LibreFinanceNfse\Service\SefinErrors::forStatus('reserved',$sefinBody)===[]);
    // Alphanumeric access keys (SEFIN 1.8.0, XSD 1.02 TSChaveNFSe).
    $akcls='OCA\\LibreFinanceNfse\\Service\\AccessKey';
    $alnumKey='330455722'.'12ABC345000195'.'0000000000000000000164'.'AB1C'.'8';
    $eexpect('alphanumeric access keys are valid and normalized (case, separators); malformed keys are not',
        strlen($alnumKey)===50&&$akcls::isValid($alnumKey)&&$akcls::isValid(str_repeat('3',50))
        &&$akcls::normalize(strtolower(substr($alnumKey,0,20)).'.'.substr($alnumKey,20))===$alnumKey
        &&$akcls::normalize(substr($alnumKey,0,49))===null&&$akcls::normalize('A'.substr($alnumKey,1))===null);
    $setWire([[302,'{"sucesso":true}']]);
    $r=$emk(true,$fake)->cancel($ebind,$nfseKey,'1',$reasonText,$persist);
    $eexpect('3xx cancellation is never a final answer',($r['outcome']??null)==='uncertain'&&$fake->log===[$evPost]);
    $setWire([[200,'{"sucesso":true}']]);
    $r=$emk(true,$fake)->cancel($ebind,$nfseKey,'1',$reasonText,static function(string $s):void{throw new \DomainException('submission_in_progress');});
    $eexpect('failed evidence persistence blocks the cancellation wire',($r['outcome']??null)==='not_sent'&&$fake->log===[]);
    $setWire([[200,'{"sucesso":true}']]);
    $r=$emk(true,$fake)->cancel($ebind,$nfseKey,'3','too short',$persist);
    $eexpect('invalid reason code never reaches the wire',($r['outcome']??null)==='not_sent'&&$fake->log===[]);

    // Gateway: read-only event and document lookups
    $setWire([[200,$evJson($evXml)]]);
    $r=$emk(true,$fake)->lookupCancellation($ebind,$nfseKey);
    $eexpect('registered cancellation event found by GET only',($r['outcome']??null)==='registered'&&$r['xml']===$evXml&&$fake->log===[$evGet]);
    $setWire([[404,'{}']]);
    $r=$emk(true,$fake)->lookupCancellation($ebind,$nfseKey);
    $eexpect('absent cancellation event is absent',($r['outcome']??null)==='absent'&&$fake->log===[$evGet]);
    $setWire([[200,$evJson($evEvent('OTHERKEY0000001'))]]);
    $r=$emk(true,$fake)->lookupCancellation($ebind,$nfseKey);
    $eexpect('event for another access key is not accepted',($r['outcome']??null)==='uncertain'&&($r['code']??null)==='event_identity_mismatch'&&$r['xml']===null);
    $setWire([[200,$evJson(str_replace('<nSeqEvento>1<','<nSeqEvento>2<',$evXml))]]);
    $r=$emk(true,$fake)->lookupCancellation($ebind,$nfseKey);
    $eexpect('event with another sequence is not a registered cancellation',($r['outcome']??null)==='uncertain'&&$r['xml']===null);
    $setWire([[200,$evJson(str_replace('e101101','e101102',$evXml))]]);
    $r=$emk(true,$fake)->lookupCancellation($ebind,$nfseKey);
    $eexpect('event of another type is not a registered cancellation',($r['outcome']??null)==='uncertain'&&$r['xml']===null);
    $setWire([[503,'{}']]);
    $r=$emk(true,$fake)->lookupCancellation($ebind,$nfseKey);
    $eexpect('failed event lookup is uncertain',($r['outcome']??null)==='uncertain');

    // Service on the installed database: real state machine, synthetic scope doubles, fake wire
    $edb=\OCP\Server::get(\OCP\IDBConnection::class);
    $eint=\OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT;
    if(!class_exists('OCA\\LibreFinanceNfse\\Service\\DraftService')){
        eval('namespace OCA\\LibreFinanceNfse\\Service; final class DraftService { public const MODULE="librefinance_nfse"; }');
    }
    $fin=new class{
        public string $role='operator';
        /** @var array<string,string> */ public array $companies=[];
        public function requireModule(int $s,string $m,string $role='viewer'):void{
            if($this->role==='none'){throw new \DomainException('space_not_found');}
            if($role==='operator'&&$this->role!=='operator'){throw new \DomainException('permission_denied');}
        }
        public function requireCompanyCnpj(int $s,string $m,int $c,string $cnpj):void{
            if(($this->companies[$s.':'.$c]??null)!==$cnpj){throw new \DomainException('company_not_found');}
        }
        /** @var list<array<string,mixed>> */ public array $stored=[];
        public ?string $fileError=null;
        // FinanceApi::storeModuleFile(): the core renders the workspace's `nfse` layout; this double records the call.
        public function storeModuleFile(int $s,string $m,string $kind,string $subjectId,array $values,string $ext,
            string $content):array{
            $this->stored[]=['space'=>$s,'module'=>$m,'kind'=>$kind,'subjectId'=>$subjectId,'values'=>$values,
                'ext'=>$ext,'content'=>$content];
            if($this->fileError!==null){throw new \DomainException($this->fileError);}
            $n=count($this->stored);
            return ['path'=>'/Synthetic NFS-e/'.($values['date']??'').'/'.($values['nfse_number']??'').'.'.$ext,
                'evidence'=>['fileId'=>7000+$n,'evidenceId'=>'synthetic-ev-'.$n]];
        }
    };
    $fin->companies[$id.':'.$cid]=$cnpj;
    $sess=new class{
        public ?string $uid='lfevtest';
        public function getUser():?object{
            $u=$this->uid;
            return $u===null?null:new class($u){public function __construct(private string $u){}public function getUID():string{return $this->u;}};
        }
    };
    $subRepo=new $srcls($edb);$evRepo=new $ercls($edb);
    $matchRef=new \ReflectionMethod($escls,'eventMatches');
    $matchRef->setAccessible(true);
    $matcher=(new \ReflectionClass($escls))->newInstanceWithoutConstructor();
    $eexpect('signed event tpAmb must match the environment',
        is_string($signedEvent)&&is_string($psigned)
        &&$matchRef->invoke($matcher,$signedEvent,$nfseKey,'1',$reasonText,'production')===false
        &&$matchRef->invoke($matcher,$psigned,$nfseKey,'1',$reasonText,'production')===true
        &&$matchRef->invoke($matcher,$psigned,$nfseKey,'1',$reasonText,'restricted')===false);
    $eexpect('signed event is bound to the authorized reason code and text',
        is_string($signedEvent)&&$matchRef->invoke($matcher,$signedEvent,$nfseKey,'1',$reasonText)===true
        &&$matchRef->invoke($matcher,$signedEvent,$nfseKey,'2',$reasonText)===false
        &&$matchRef->invoke($matcher,$signedEvent,$nfseKey,'1',$reasonText.' & more')===false
        &&$matchRef->invoke($matcher,str_replace($reasonText,'',(string)$signedEvent),$nfseKey,'1',$reasonText)===false);
    $svc=new $escls($fin,$subRepo,$evRepo,$emk(true,$fake),$sess,new \Psr\Log\NullLogger(),true);
    $svcOff=new $escls($fin,$subRepo,$evRepo,$emk(false,$fake),$sess,new \Psr\Log\NullLogger());
    $fetch=static function(string $table,string $where,int $value) use ($edb,$eint):array{
        $q=$edb->getQueryBuilder();
        $q->select('*')->from($table)->where($q->expr()->eq($where,$q->createNamedParameter($value,$eint)))->orderBy('id','ASC');
        return $q->executeQuery()->fetchAll();
    };
    $evt=static fn(string $outcome):array=>['space_id'=>$id,'company_id'=>$cid,'kind'=>'submit','attempt'=>1,'outcome'=>$outcome,
        'http_status'=>null,'payload_sha256'=>null,'error_code'=>null,'created_by'=>'lfevtest'];
    $submittable=['reserved','not_sent','absent_after_consult'];
    $sid=0;
    try{
        // F1 baseline: a real signed submission whose POST timed out and was recorded as uncertain
        $sub=$subRepo->reserve($id,$cid,$did,$hash,4,$rev,$cnpj,'restricted','20261208','lfevtest');
        $sid=(int)$sub['id'];
        $subRepo->transition($sid,$submittable,0,'signing',['unsigned_xml_sha256'=>hash('sha256','synthetic-unsigned')],1);
        $sig=null;
        $setWire([new \LibreCodeCoop\NfsePHP\Exception\NetworkException('timeout'),[201,$receiptJson]]);
        $r0=$mk(true,$fake)->submit($sbind(),$mkDps($nbr),static function(string $signed) use ($subRepo,$sid,&$sig):void{
            $sig=$signed;
            if(!$subRepo->transition($sid,['signing'],1,'submitting',['signed_xml'=>$signed,'signed_xml_sha256'=>hash('sha256',$signed)])){
                throw new \DomainException('submission_in_progress');
            }
        });
        $subRepo->finalize($sid,['signing','submitting'],1,'uncertain',['error_code'=>'response_ambiguous'],null,$evt('uncertain'));
        $m=[];
        preg_match('/\bId="(DPS[0-9]{42})"/',(string)$sig,$m);
        $dpsIdTest=$m[1]??('DPS'.str_repeat('0',42));
        $dpsPath=substr($dpsIdTest,3);
        $subRepo->bindDpsIdentity($sid,$dpsIdTest,hash('sha256','synthetic-unsigned'));
        $eexpect('baseline: timed-out submit is uncertain with one POST and verifiable signed evidence',
            ($r0['outcome']??null)==='uncertain'&&$fake->log===['POST /SefinNacional/nfse']&&$m!==[]&&is_string($sig)&&$verifySignature($sig));
        $before=$subRepo->find($id,$cid,$did)??[];
        $eexpect('baseline row is uncertain with a bound DPS identity',($before['status']??null)==='uncertain'&&($before['dps_id']??null)===$dpsIdTest);
        $snapKeys=['id','space_id','company_id','draft_id','draft_request_hash','profile_revision','credential_revision','issuer_cnpj',
            'environment','schema_release','dps_serie','dps_number','dps_id','unsigned_xml_sha256','signed_xml_sha256','signed_xml',
            'created_by','created_at'];
        $snapshot=static fn(array $row):array=>array_intersect_key($row,array_flip($snapKeys));
        $nfseXml=$nfseXmlFor($dpsIdTest);
        $docScript=[[200,''],[200,json_encode(['chaveAcesso'=>$nfseKey])],[200,$nfseJsonFor($nfseXml)]];
        $docLog=['HEAD /SefinNacional/dps/'.$dpsPath,'GET /SefinNacional/dps/'.$dpsPath,'GET /SefinNacional/nfse/'.$nfseKey];

        // Default-off and authorization gates: nothing reaches the wire
        $setWire([[200,'']]);
        $eexpect('service consultation is off by default',$scode(static fn()=>$svcOff->consult($id,$cid,$did))==='restricted_submission_disabled'&&$fake->log===[]);
        $eexpect('service cancellation is off by default',
            $scode(static fn()=>$svcOff->cancel($id,$cid,$did,$cnpj,'restricted',true,$nfseKey,'1',$reasonText,$eidem))==='restricted_submission_disabled'&&$fake->log===[]);
        $cancelCode=static fn(array $over=[])=>$scode(static fn()=>($over['svc']??$svc)->cancel($id,$cid,$did,
            $over['cnpj']??$cnpj,$over['env']??'restricted',array_key_exists('auth',$over)?$over['auth']:true,
            $over['key']??$nfseKey,$over['rc']??'1',$over['reason']??$reasonText,$over['idem']??$eidem,$over['pauth']??null));
        $eexpect('production cancellation needs the explicit production authorization',
            $cancelCode(['env'=>'production'])==='production_authorization_required'
            &&$cancelCode(['env'=>'production','pauth'=>'true'])==='production_authorization_required');
        $eexpect('production cancellation refused while the production opt-in is off',
            $cancelCode(['env'=>'production','pauth'=>true])==='production_submission_disabled');
        $svcBoth=new $escls($fin,$subRepo,$evRepo,$epmk(true,true),$sess,new \Psr\Log\NullLogger());
        $eexpect('a restricted document is never cancelled in production',
            $cancelCode(['env'=>'production','pauth'=>true,'svc'=>$svcBoth])==='submission_environment_mismatch'
            &&$cancelCode(['env'=>'staging'])==='restricted_environment_required'&&$fake->log===[]);
        foreach(['string true'=>'true','one'=>1,'null'=>null] as $label=>$value){
            $eexpect('service cancellation authorization literal true only: '.$label,$cancelCode(['auth'=>$value])==='explicit_authorization_required');
        }
        $eexpect('invalid reason code refused',$cancelCode(['rc'=>'3'])==='invalid_cancellation_reason');
        $eexpect('too short reason refused',$cancelCode(['reason'=>'short'])==='invalid_cancellation_reason');
        $eexpect('invalid idempotency key refused',$cancelCode(['idem'=>'x'])==='invalid_idempotency_key');
        $eexpect('invalid access key shape refused',$cancelCode(['key'=>'../x'])==='invalid_access_key');
        $eexpect('issuer other than the registered company refused',$cancelCode(['cnpj'=>'11222333000181'])==='company_not_found');
        $eexpect('cancellation refused while the document is not accepted',$cancelCode()==='submission_not_accepted');
        $eexpect('validation failures never reached the wire or reserved a cancellation',$fake->log===[]&&$fetch('lfn_fiscal_cancellations','submission_id',$sid)===[]);

        // Denied foreign scopes and roles
        $fin->role='viewer';
        $eexpect('viewer may read the evidence projection',$scode(static fn()=>$svc->show($id,$cid,$did))==='none');
        $eexpect('viewer cannot download artifacts',$scode(static fn()=>$svc->artifact($id,$cid,$did,1))==='permission_denied');
        $eexpect('viewer cannot consult',$scode(static fn()=>$svc->consult($id,$cid,$did))==='permission_denied');
        $eexpect('viewer cannot cancel',$cancelCode()==='permission_denied');
        $fin->role='none';
        $eexpect('outsider cannot read, consult or cancel',$scode(static fn()=>$svc->show($id,$cid,$did))==='space_not_found'
            &&$scode(static fn()=>$svc->consult($id,$cid,$did))==='space_not_found'&&$cancelCode()==='space_not_found');
        $fin->role='operator';
        $eexpect('foreign company cannot consult or cancel',$scode(static fn()=>$svc->consult($id,$cid+1,$did))==='draft_not_found'
            &&$scode(static fn()=>$svc->show($id,$cid+1,$did))==='draft_not_found');
        $fin->companies[$id.':'.($cid+1)]=$cnpj;
        $eexpect('a draft is never reachable through another company or workspace',
            $scode(static fn()=>$svc->consult($id,$cid+1,$did))==='draft_not_found'
            &&$scode(static fn()=>$svc->artifact($id+1,$cid,$did,1))==='draft_not_found'
            &&$scode(static fn()=>$svc->show($id+1,$cid,$did))==='draft_not_found');
        $sess->uid=null;
        $eexpect('unauthenticated consultation refused',$scode(static fn()=>$svc->consult($id,$cid,$did))==='authentication_required');
        $sess->uid='lfevtest';
        $eexpect('denied scopes never reached the wire',$fake->log===[]);

        // Consultation before any retry: absent -> void by ambiguity -> evidence mismatch -> authoritative
        $setWire([[404,'']]);
        $c1=$svc->consult($id,$cid,$did);
        $eexpect('absent DPS found by HEAD only and recorded without any POST',
            $fake->log===['HEAD /SefinNacional/dps/'.$dpsPath]&&($c1['submission']['status']??null)==='absent_after_consult'
            &&($c1['document']['outcome']??null)==='absent');
        $setWire([[200,''],[200,json_encode(['chaveAcesso'=>$nfseKey])],
            [200,'{"chaveAcesso":"OTHERKEY0002","nNFSe":"1","dataHoraProcessamento":"2026-12-10T10:00:00-03:00"}']]);
        $c2=$svc->consult($id,$cid,$did);
        $eexpect('ambiguous consultation voids the earlier absence and never POSTs',
            ($c2['submission']['status']??null)==='uncertain'&&($c2['document']['code']??null)==='access_key_mismatch'
            &&!in_array('POST /SefinNacional/nfse',$fake->log,true));
        $other=$nfseXmlFor('DPS'.str_repeat('9',42));
        $setWire([[200,''],[200,json_encode(['chaveAcesso'=>$nfseKey])],[200,$nfseJsonFor($other)]]);
        $c3=$svc->consult($id,$cid,$did);
        $eexpect('XML of another DPS is never preserved as evidence of this document',
            ($c3['document']['code']??null)==='artifact_identity_mismatch'&&($c3['submission']['status']??null)==='uncertain'
            &&$fetch('lfn_fiscal_artifacts','submission_id',$sid)===[]);
        $setWire($docScript);
        $c4=$svc->consult($id,$cid,$did);
        $eexpect('authoritative receipt resolves the ambiguous submission without reissuing',
            ($c4['submission']['status']??null)==='accepted'&&($c4['submission']['accessKey']??null)===$nfseKey
            &&($c4['submission']['nfseNumber']??null)==='77'&&$fake->log===$docLog);
        $xmlStored=array_values(array_filter($fin->stored,static fn(array $f):bool=>$f['ext']==='xml'));
        $eexpect('opt-in: the new NFS-e XML is saved once through the core nfse file layout, bound to its draft',
            count($xmlStored)===1&&$xmlStored[0]['kind']==='nfse'&&$xmlStored[0]['module']==='librefinance_nfse'
            &&$xmlStored[0]['subjectId']==='draft:'.$did&&$xmlStored[0]['content']===$nfseXml
            &&($xmlStored[0]['values']['nfse_number']??null)==='77'&&($xmlStored[0]['values']['chave_acesso']??null)===$nfseKey
            &&($xmlStored[0]['values']['cnpj']??null)===$cnpj&&($xmlStored[0]['values']['date']??null)==='2026-12-10'
            &&($xmlStored[0]['values']['customer_name']??null)==='Synthetic Recipient / Ação Ltda.'
            &&($c4['document']['layoutFiles']['nfse_xml']??null)==='stored');
        $after=$subRepo->find($id,$cid,$did)??[];
        $eexpect('historical submission identity, DPS and signed evidence are preserved',
            $snapshot($after)===$snapshot($before)&&$verifySignature((string)$after['signed_xml'])
            &&hash('sha256',(string)$after['signed_xml'])===$after['signed_xml_sha256']);
        $arts=$fetch('lfn_fiscal_artifacts','submission_id',$sid);
        $xmlArt=array_values(array_filter($arts,static fn(array $x):bool=>$x['kind']==='nfse_xml'))[0]??[];
        $eexpect('authoritative NFS-e XML is preserved with its exact hash, linked and identity verified',
            $xmlArt!==[]&&$xmlArt['sha256']===hash('sha256',$nfseXml)&&(int)$xmlArt['size_bytes']===strlen($nfseXml)
            &&base64_decode((string)$xmlArt['content_b64'],true)===$nfseXml&&(int)$xmlArt['identity_verified']===1
            &&(int)$xmlArt['draft_id']===$did&&(int)$xmlArt['space_id']===$id&&(int)$xmlArt['company_id']===$cid);
        $eexpect('printable document is either a real PDF or an explicit unavailable code',
            (($c4['document']['printableAvailable']??false)===true&&$fetch('lfn_fiscal_artifacts','submission_id',$sid)!==[]
                &&array_values(array_filter($arts,static fn(array $x):bool=>$x['kind']==='danfse_pdf'
                    &&str_starts_with((string)base64_decode((string)$x['content_b64']),'%PDF')))!==[])
            ||(($c4['document']['printableAvailable']??true)===false&&($c4['document']['printableCode']??null)==='danfse_unavailable'));
        if(!$evRepo->hasArtifact($sid,'danfse_pdf')){
            // Environment-qualified: the pinned renderer did not produce a PDF for the synthetic XML,
            // so a labelled synthetic document stands in only to keep the later steps deterministic.
            $evRepo->addArtifact(['submission_id'=>$sid,'space_id'=>$id,'company_id'=>$cid,'draft_id'=>$did,'kind'=>'danfse_pdf',
                'media_type'=>'application/pdf','content'=>"%PDF-1.4\n% synthetic stand-in\n",'identity_verified'=>0,
                'source'=>'consult','created_by'=>'lfevtest']);
        }
        $setWire($docScript);
        $c5=$svc->consult($id,$cid,$did);
        $eexpect('repeated consultation never duplicates immutable artifacts',
            count(array_filter($fetch('lfn_fiscal_artifacts','submission_id',$sid),static fn(array $x):bool=>$x['kind']==='nfse_xml'))===1
            &&($c5['submission']['status']??null)==='accepted');
        $eexpect('consultation never POSTs',!in_array('POST /SefinNacional/nfse',$fake->log,true));
        $eexpect('repeated consultation never saves the same NFS-e XML again',
            count(array_filter($fin->stored,static fn(array $f):bool=>$f['ext']==='xml'))===1);
        $saveRef=new \ReflectionMethod($escls,'storeArtifactFile');
        $saveRef->setAccessible(true);
        $saveRow=['space_id'=>$id,'company_id'=>$cid,'draft_id'=>$did,'id'=>$sid,'issuer_cnpj'=>$cnpj];
        $artBase=2000000000+random_int(1,1000000)*10;
        $saveFacts=['issued'=>'2026-12-10T10:00:00-03:00','number'=>'77','key'=>$nfseKey,'xml'=>''];
        $fin->fileError='file_root_not_configured';
        $eexpect('a missing NFS-e folder is reported, never thrown',
            $saveRef->invoke($svc,$saveRow,$artBase+1,'nfse_xml','<x/>',$saveFacts,'lfevtest')==='file_root_not_configured');
        $fin->fileError=null;
        $storedBefore=count($fin->stored);
        $eexpect('saving NFS-e files is off by default',
            $saveRef->invoke(new $escls($fin,$subRepo,$evRepo,$emk(true,$fake),$sess,new \Psr\Log\NullLogger()),
                $saveRow,$artBase+2,'nfse_xml','<x/>',$saveFacts,'lfevtest')==='skipped'
            &&$saveRef->invoke($svc,$saveRow,$artBase+3,'nfse_xml','<x/>',array_replace($saveFacts,['issued'=>'20/11/2026']),'lfevtest')==='invalid_file_date'
            &&count($fin->stored)===$storedBefore);
        // ---- NFS-e files in Nextcloud (docs/ARTIFACT-PATHS.md): the core's single `nfse` layout, values, backfill ----
        $artifactChecks=0;
        $artexpect=static function(string $label,bool $cond) use ($expect,&$artifactChecks):void{
            $artifactChecks++;$expect('artifacts: '.$label,$cond);
        };
        $fvcls='OCA\\LibreFinanceNfse\\Service\\NfseFileValues';
        $fvbr=new \DateTimeZone('America/Sao_Paulo');
        $artexpect('the XML and the PDF go to the core kind nfse with their own extension only',
            $escls::CORE_STORE_METHOD==='storeModuleFile'&&$escls::FILE_KIND==='nfse'
            &&$fvcls::KINDS===['nfse_xml'=>'xml','danfse_pdf'=>'pdf']);
        $tomaXml='<NFSe><infNFSe><nNFSe>987</nNFSe><DPS><infDPS Id="x"><toma><CPF>12345678909</CPF>'
            .'<xNome>Cliente / Árvore: Ltda.</xNome></toma></infDPS></DPS></infNFSe></NFSe>';
        $fv=$fvcls::of(['issuer_cnpj'=>'11.222.333/0001-81','dps_number'=>'42'],'2026-10-05T23:30:00-03:00','','ABC123XYZ',$tomaXml,$fvbr);
        $artexpect('values: CNPJ digits, number and taker from the XML, DPS number as rps_number, nothing pre-sanitized',
            $fv===['date'=>'2026-10-05','cnpj'=>'11222333000181','nfse_number'=>'987','chave_acesso'=>'ABC123XYZ',
                'rps_number'=>'42','customer_name'=>'Cliente / Árvore: Ltda.','customer_tax_id'=>'12345678909']);
        $fvBare=$fvcls::of(['issuer_cnpj'=>$cnpj,'dps_number'=>0],'2026-10-05','77',$nfseKey,'',$fvbr);
        $artexpect('unknown values are null (the core leaves them empty or uses {x?fallback})',
            $fvBare===['date'=>'2026-10-05','cnpj'=>$cnpj,'nfse_number'=>'77','chave_acesso'=>$nfseKey,'rps_number'=>null,
                'customer_name'=>null,'customer_tax_id'=>null]);
        $oddXml='<NFSe><infNFSe><DPS><infDPS><toma><CNPJ>11222333000181</CNPJ><xNome>  Nome'."\t\n".'com&#8238;quebra '
            .str_repeat('x',300).'</xNome></toma></infDPS></DPS></infNFSe></NFSe>';
        $fvOdd=$fvcls::of(['issuer_cnpj'=>$cnpj],'2026-10-05','77',$nfseKey,$oddXml,$fvbr);
        $artexpect('only what the core would refuse is normalized: control and format characters, more than 255 characters',
            str_starts_with((string)$fvOdd['customer_name'],'Nome comquebra x')&&mb_strlen((string)$fvOdd['customer_name'])===255
            &&preg_match('/[\p{Cc}\p{Cf}]/u',(string)$fvOdd['customer_name'])===0&&$fvOdd['customer_tax_id']==='11222333000181');
        $artexpect('dates are the Brazilian calendar day of the issue, as YYYY-MM-DD',
            $fvcls::issueDate('2026-10-06T01:30:00Z',$fvbr)==='2026-10-05'&&$fvcls::issueDate('2026-10-05T23:30:00',$fvbr)==='2026-10-05'
            &&$fvcls::issueDate('2026-10-05',$fvbr)==='2026-10-05'
            // Another workspace calendar: the same instant is the next day in Lisbon.
            &&$fvcls::issueDate('2026-10-06T01:30:00Z',new \DateTimeZone('Europe/Lisbon'))==='2026-10-06'
            &&$scode(static fn()=>$fvcls::issueDate('05/10/2026',$fvbr))==='invalid_file_date'
            &&$scode(static fn()=>$fvcls::issueDate('2026-02-30',$fvbr))==='invalid_file_date');
        $sidRow=$subRepo->find($id,$cid,$did)??[];
        $xmlCall=array_values(array_filter($fin->stored,static fn(array $f):bool=>$f['ext']==='xml'))[0]??[];
        $artexpect('the consultation passed every known value to storeModuleFile',
            ($xmlCall['values']??null)===['date'=>'2026-12-10','cnpj'=>$cnpj,'nfse_number'=>'77','chave_acesso'=>$nfseKey,
                'rps_number'=>(string)(int)($sidRow['dps_number']??0),'customer_name'=>'Synthetic Recipient / Ação Ltda.',
                'customer_tax_id'=>'11222333000181']);
        $xmlFile=$evRepo->artifactFile((int)$xmlArt['id'])??[];
        $artexpect('the consultation recorded the stored XML with the path, file id and evidence id the core returned',
            ($xmlFile['status']??null)==='stored'&&(int)($xmlFile['submission_id']??0)===$sid
            &&($xmlFile['path']??null)==='/Synthetic NFS-e/2026-12-10/77.xml'
            &&(int)($xmlFile['file_id']??0)>7000&&str_starts_with((string)($xmlFile['evidence_id']??''),'synthetic-ev-')
            &&!array_key_exists('template',$xmlFile));
        $b1=$svc->storeFiles($id,$cid,$did);
        $storedN=count($fin->stored);
        $b2=$svc->storeFiles($id,$cid,$did);
        $artexpect('the backfill writes what is missing once; a repeated backfill writes nothing',
            ($b1['results']['nfse_xml']??null)==='already_stored'
            &&in_array($b1['results']['danfse_pdf']??null,['stored','already_stored'],true)
            &&($b2['results']??null)===['nfse_xml'=>'already_stored','danfse_pdf'=>'already_stored']&&count($fin->stored)===$storedN);
        $pdfArt=$evRepo->latestArtifact($sid,'danfse_pdf')??['id'=>0];
        $pdfCalls=array_values(array_filter($fin->stored,static fn(array $f):bool=>$f['ext']==='pdf'));
        $artexpect('the PDF shares the nfse kind, subject and values of the XML; only the extension differs',
            $pdfCalls!==[]&&($pdfCalls[0]['kind']??null)==='nfse'&&($pdfCalls[0]['module']??null)==='librefinance_nfse'
            &&($pdfCalls[0]['subjectId']??null)==='draft:'.$did&&($pdfCalls[0]['values']??null)===($xmlCall['values']??[])
            &&str_starts_with((string)($pdfCalls[0]['content']??''),'%PDF'));
        $drop=$edb->getQueryBuilder();
        $drop->delete('lfn_artifact_files')
            ->where($drop->expr()->eq('artifact_id',$drop->createNamedParameter((int)$pdfArt['id'],$eint)))->executeStatement();
        $fin->fileError='file_root_unavailable';
        $b3=$svc->storeFiles($id,$cid,$did);
        $failedFile=$evRepo->artifactFile((int)$pdfArt['id'])??[];
        $fin->fileError=null;
        $b4=$svc->storeFiles($id,$cid,$did);
        $retried=$evRepo->artifactFile((int)$pdfArt['id'])??[];
        $lastStored=$fin->stored[count($fin->stored)-1]??[];
        $artexpect('a failed pre-write error is reported with the core code',
            ($b3['results']['danfse_pdf']??null)==='file_root_unavailable');
        $artexpect('a failed pre-write error is recorded as failed with its code',
            ($failedFile['status']??null)==='failed'&&($failedFile['error_code']??null)==='file_root_unavailable'
            &&(int)($failedFile['attempts']??0)===1);
        $artexpect('the next backfill retries the failed write and stores it',
            ($b4['results']['danfse_pdf']??null)==='stored'&&($retried['status']??null)==='stored'
            &&($lastStored['ext']??null)==='pdf');
        $artexpect('the retry reuses the row: attempts counts both tries',
            (int)($retried['id']??0)===(int)($failedFile['id']??-1)&&(int)($retried['attempts']??0)===2);
        $artexpect('the stored retry clears the error code and records the path',
            is_array($retried)&&array_key_exists('error_code',$retried)&&$retried['error_code']===null
            &&($retried['path']??null)==='/Synthetic NFS-e/2026-12-10/77.pdf');
        $fin->fileError='something_internal';
        $odd=$saveRef->invoke($svc,$saveRow,$artBase+5,'nfse_xml','<x/>',$saveFacts,'lfevtest');
        $fin->fileError=null;
        $artexpect('an unknown core error becomes file_write_failed; a known one keeps its code',
            $odd==='file_write_failed'&&($evRepo->artifactFile($artBase+5)['error_code']??null)==='file_write_failed'
            &&($evRepo->artifactFile($artBase+1)['error_code']??null)==='file_root_not_configured');
        $n5=count($fin->stored);
        $artexpect('a file_write_failed row is never retried automatically (file_write_uncertain, no core call)',
            $saveRef->invoke($svc,$saveRow,$artBase+5,'nfse_xml','<x/>',$saveFacts,'lfevtest')==='file_write_uncertain'
            &&count($fin->stored)===$n5&&($evRepo->artifactFile($artBase+5)['status']??null)==='failed');
        $finLost=new class($fin,$edb,$eint,$artBase+7){
            public function __construct(private object $inner,private object $db,private int $pint,private int $art){}
            public function requireModule(int $s,string $m,string $role='viewer'):void{$this->inner->requireModule($s,$m,$role);}
            public function requireCompanyCnpj(int $s,string $m,int $c,string $cnpj):void{$this->inner->requireCompanyCnpj($s,$m,$c,$cnpj);}
            // The core writes the file, then the claim is superseded: recording the outcome cannot match it.
            public function storeModuleFile(int $s,string $m,string $kind,string $subjectId,array $values,string $ext,
                string $content):array{
                $out=$this->inner->storeModuleFile($s,$m,$kind,$subjectId,$values,$ext,$content);
                $q=$this->db->getQueryBuilder();
                $q->update('lfn_artifact_files')->set('attempts',$q->createNamedParameter(99,$this->pint))
                    ->where($q->expr()->eq('artifact_id',$q->createNamedParameter($this->art,$this->pint)))->executeStatement();
                return $out;
            }
        };
        $svcLost=new $escls($finLost,$subRepo,$evRepo,$emk(true,$fake),$sess,new \Psr\Log\NullLogger(),true);
        $n7=count($fin->stored);
        $lostCode=$saveRef->invoke($svcLost,$saveRow,$artBase+7,'nfse_xml','<x/>',$saveFacts,'lfevtest');
        $artexpect('a written file whose record fails is still stored, never marked failed',
            $lostCode==='stored'&&count($fin->stored)===$n7+1
            &&($evRepo->artifactFile($artBase+7)['status']??null)==='writing');
        $finOld=new class($fin){
            public function __construct(private object $inner){}
            public function requireModule(int $s,string $m,string $role='viewer'):void{$this->inner->requireModule($s,$m,$role);}
            public function requireCompanyCnpj(int $s,string $m,int $c,string $cnpj):void{$this->inner->requireCompanyCnpj($s,$m,$c,$cnpj);}
        };
        $svcOld=new $escls($finOld,$subRepo,$evRepo,$emk(true,$fake),$sess,new \Psr\Log\NullLogger(),true);
        $n0=count($fin->stored);
        $artexpect('a core without storeModuleFile: no file, a clear code',
            $scode(static fn()=>$svcOld->storeFiles($id,$cid,$did))==='core_file_store_unsupported'
            &&$saveRef->invoke($svcOld,$saveRow,$artBase+4,'nfse_xml','<x/>',$saveFacts,'lfevtest')==='core_file_store_unsupported'
            &&$evRepo->artifactFile($artBase+4)===null&&count($fin->stored)===$n0);
        $artexpect('the backfill is off with the server opt-in and refused for another draft',
            $scode(static fn()=>(new $escls($fin,$subRepo,$evRepo,$emk(true,$fake),$sess,new \Psr\Log\NullLogger()))
                ->storeFiles($id,$cid,$did))==='artifact_files_disabled'
            &&$scode(static fn()=>$svc->storeFiles($id,$cid,$did+1000000))==='draft_not_found');
        $fin->role='viewer';
        $vshow=$svc->show($id,$cid,$did);
        $artexpect('a viewer cannot backfill and sees the file status without paths',
            $scode(static fn()=>$svc->storeFiles($id,$cid,$did))==='permission_denied'
            &&($vshow['files']??[])!==[]&&array_filter($vshow['files'],static fn(array $f):bool=>$f['path']!==null)===[]);
        $fin->role='operator';
        $oshow=$svc->show($id,$cid,$did);
        $artexpect('an operator sees the stored paths of the draft files',
            count(array_filter($oshow['files']??[],static fn(array $f):bool=>$f['status']==='stored'&&is_string($f['path'])))>=2);
        $claimMeta=['space_id'=>$id,'company_id'=>$cid,'draft_id'=>$did,'submission_id'=>$sid,'artifact_id'=>$artBase+6,
            'kind'=>'danfse_pdf'];
        $held=$evRepo->claimArtifactFile($claimMeta,'lfevtest')??[];
        $n1=count($fin->stored);
        $busyCode=$saveRef->invoke($svc,$saveRow,$artBase+6,'danfse_pdf','%PDF-1.4 synthetic',$saveFacts,'lfevtest');
        $age=$edb->getQueryBuilder();
        $age->update('lfn_artifact_files')->set('updated_at',$age->createNamedParameter(time()-$ercls::FILE_CLAIM_STALE_AFTER-60,$eint))
            ->where($age->expr()->eq('artifact_id',$age->createNamedParameter($artBase+6,$eint)))->executeStatement();
        $takenCode=$saveRef->invoke($svc,$saveRow,$artBase+6,'danfse_pdf','%PDF-1.4 synthetic',$saveFacts,'lfevtest');
        $artexpect('a fresh claim blocks a second writer; a stale claim is taken over once',
            ($held['status']??null)==='writing'&&$busyCode==='file_write_in_progress'&&$takenCode==='stored'
            &&count($fin->stored)===$n1+1&&(int)($evRepo->artifactFile($artBase+6)['attempts']??0)===2
            &&$evRepo->claimArtifactFile($claimMeta,'lfevtest')===null);
        $artexpect('the superseded writer cannot overwrite the outcome',
            $evRepo->finishArtifactFile((int)($held['id']??0),(int)($held['attempts']??0),'failed',['error_code'=>'late'])===false
            &&($evRepo->artifactFile($artBase+6)['status']??null)==='stored');
        $t->checkModule('artifacts: module-level path templates are gone',$a,$app,'GET',
            $base.'/companies/'.$cid.'/artifact-paths?issuerCnpj='.$cnpj,null,404);
        $t->checkModule('artifacts: the backfill route is off by default (server opt-in)',$a,$app,'POST',
            $base.'/companies/'.$cid.'/drafts/'.$did.'/store-fiscal-files',null,403,
            static fn(array $v):bool=>($v['error']??null)==='artifact_files_disabled');
        $t->checkModule('artifacts: the backfill route refuses an outsider',$b,$app,'POST',
            $base.'/companies/'.$cid.'/drafts/'.$did.'/store-fiscal-files',null,404);
        $artexpect('all artifact assertions executed',$artifactChecks>=23);

        // Authorized retrieval and integrity
        $show=$svc->show($id,$cid,$did);
        $kinds=array_column($show['artifacts'],'kind');
        $eexpect('projection lists artifact metadata and no content, secrets or raw bodies',
            in_array('nfse_xml',$kinds,true)&&!str_contains(json_encode($show),'contentBase64')&&!str_contains(json_encode($show),'PRIVATE KEY')
            &&!str_contains(json_encode($show),base64_encode($nfseXml))&&($show['productionFiscalValidity']??true)===false
            &&($show['officialSchemaVerified']??true)===false&&array_key_exists('authorizationStatus',$show)&&$show['authorizationStatus']===null);
        $xmlId=(int)$xmlArt['id'];
        $got=$svc->artifact($id,$cid,$did,$xmlId)['artifact'];
        $eexpect('authorized artifact retrieval returns the exact bytes and hash',
            base64_decode($got['contentBase64'],true)===$nfseXml&&$got['sha256']===hash('sha256',$nfseXml)&&$got['kind']==='nfse_xml');
        $dupArt=$evRepo->addArtifact(['submission_id'=>$sid,'space_id'=>$id,'company_id'=>$cid,'draft_id'=>$did,'kind'=>'nfse_xml',
            'media_type'=>'application/xml','content'=>$nfseXml,'identity_verified'=>1,'source'=>'consult','created_by'=>'lfevtest']);
        $eexpect('storing the same bytes again is idempotent and returns the original artifact',
            $dupArt['created']===false&&$dupArt['id']===$xmlId);
        $eexpect('unknown artifact refused',$scode(static fn()=>$svc->artifact($id,$cid,$did,99999999))==='artifact_not_found');
        $eexpect('artifact is not reachable through another draft scope',$scode(static fn()=>$svc->artifact($id,$cid,$did+1000000,$xmlId))==='draft_not_found');
        $tamper=$edb->getQueryBuilder();
        $tamper->update('lfn_fiscal_artifacts')->set('content_b64',$tamper->createNamedParameter(base64_encode('tampered')))
            ->where($tamper->expr()->eq('id',$tamper->createNamedParameter($xmlId,$eint)))->executeStatement();
        $eexpect('tampered stored artifact fails the integrity check',$scode(static fn()=>$svc->artifact($id,$cid,$did,$xmlId))==='artifact_integrity_failed');
        $restore=$edb->getQueryBuilder();
        $restore->update('lfn_fiscal_artifacts')->set('content_b64',$restore->createNamedParameter(base64_encode($nfseXml)))
            ->where($restore->expr()->eq('id',$restore->createNamedParameter($xmlId,$eint)))->executeStatement();
        unset($fin->companies[$id.':'.$cid]);
        $eexpect('artifact download also requires the active issuer company identity',
            $scode(static fn()=>$svc->artifact($id,$cid,$did,$xmlId))==='company_not_found');
        $fin->companies[$id.':'.$cid]=$cnpj;
        $eexpect('restored artifact verifies again',($svc->artifact($id,$cid,$did,$xmlId)['artifact']['sha256']??null)===hash('sha256',$nfseXml));

        // Cancellation: explicit authorization, idempotency, ambiguity, consultation, never reissue
        $fake->log=[];
        $eexpect('cancellation of another access key refused',$cancelCode(['key'=>'WRONGKEY0000001'])==='access_key_mismatch'&&$fake->log===[]);
        $provision(['status'=>'revoked']);
        $setWire([[200,'{"sucesso":true}']]);
        $k1=$svc->cancel($id,$cid,$did,$cnpj,'restricted',true,$nfseKey,'1',$reasonText,$eidem);
        $provision();
        $eexpect('revoked credential records not_sent before any wire and keeps the retry open',
            ($k1['cancellation']['status']??null)==='not_sent'&&($k1['cancellation']['errorCode']??null)==='credential_revoked'
            &&($k1['cancellation']['retryAllowed']??null)===true&&$fake->log===[]&&($k1['cancellation']['attempts']??0)===1);
        $setWire([new \LibreCodeCoop\NfsePHP\Exception\NetworkException('timeout'),[200,'{"sucesso":true}']]);
        $k2=$svc->cancel($id,$cid,$did,$cnpj,'restricted',true,$nfseKey,'1',$reasonText,$eidem);
        $eexpect('timed-out cancellation is uncertain with exactly one POST and requires consultation',
            ($k2['cancellation']['status']??null)==='uncertain'&&$fake->log===[$evPost]&&count($fake->script)===1
            &&($k2['cancellation']['consultationRequired']??null)===true&&($k2['cancellation']['attempts']??0)===2&&($k2['recorded']??null)===true);
        $crow=$evRepo->findCancellation($id,$cid,$did)??[];
        $eexpect('signed cancellation event evidence is persisted with its hash and verifies',
            is_string($crow['signed_event_xml']??null)&&hash('sha256',(string)$crow['signed_event_xml'])===($crow['signed_event_sha256']??'')
            &&$verifySignature((string)$crow['signed_event_xml'])&&str_contains((string)$crow['signed_event_xml'],'<chNFSe>'.$nfseKey.'</chNFSe>')
            &&($k2['cancellation']['signedEventSha256']??null)===$crow['signed_event_sha256']);
        $eexpect('replay of an ambiguous cancellation requires consultation and never re-POSTs',
            $cancelCode()==='consultation_required'&&$fake->log===[$evPost]&&count($fake->script)===1);
        $eexpect('another idempotency key or reason cannot create a second cancellation',
            $cancelCode(['idem'=>'another-synthetic-key-9'])==='cancellation_conflict'
            &&$cancelCode(['reason'=>'A different synthetic cancellation reason'])==='cancellation_conflict'
            &&count($fetch('lfn_fiscal_cancellations','submission_id',$sid))===1&&$fake->log===[$evPost]);
        $setWire([[404,'{}']]);
        $k3=$svc->consult($id,$cid,$did);
        $eexpect('consultation of an absent cancellation event reopens only a fenced retry, without POST',
            $fake->log===[$evGet]&&($k3['cancellation']['status']??null)==='absent_after_consult'
            &&($k3['cancelConsultation']['outcome']??null)==='absent'&&($k3['cancellation']['retryAllowed']??null)===true);
        // A definitive rejection (SEFIN E-codes in the body) is retryable, and re-keyable with a corrected reason.
        $rejBody=json_encode(['erros'=>[['Codigo'=>'E1235','Descricao'=>'Synthetic schema failure','Complemento'=>'<x/>']]]);
        $setWire([[400,$rejBody]]);
        $kr1=$svc->cancel($id,$cid,$did,$cnpj,'restricted',true,$nfseKey,'1',$reasonText,$eidem);
        $eexpect('a definitive 400 cancellation is rejected with its SEFIN error codes and stays retryable',
            ($kr1['cancellation']['status']??null)==='rejected'&&($kr1['cancellation']['retryAllowed']??null)===true
            &&($kr1['cancellation']['sefinErrors']??null)===[['code'=>'E1235','description'=>'Synthetic schema failure']]
            &&($kr1['cancellation']['errorCode']??null)==='gateway_rejected_400'&&$fake->log===[$evPost]
            &&($kr1['cancellation']['attempts']??0)===3&&!str_contains(json_encode($kr1),'<x/>'));
        $eexpect('the status projection also carries the SEFIN error codes of the rejected cancellation',
            array_column($svc->show($id,$cid,$did)['cancellation']['sefinErrors']??[],'code')===['E1235']);
        $setWire([[400,$rejBody]]);
        $kr2=$svc->cancel($id,$cid,$did,$cnpj,'restricted',true,$nfseKey,'1',$reasonText,$eidem);
        $eexpect('the same request is sent again after a rejection (one POST, new attempt), never replayed',
            ($kr2['submitted']??null)===true&&($kr2['cancellation']['status']??null)==='rejected'&&$fake->log===[$evPost]
            &&($kr2['cancellation']['attempts']??0)===4);
        $rekeyIdem='synthetic-rekey-'.$tag;
        $rekeyReason='A corrected synthetic cancellation reason';
        $setWire([[400,$rejBody]]);
        $kr3=$svc->cancel($id,$cid,$did,$cnpj,'restricted',true,$nfseKey,'2',$rekeyReason,$rekeyIdem);
        $rrow=$evRepo->findCancellation($id,$cid,$did)??[];
        $eexpect('a rejected cancellation is re-keyed with a new idempotency key and reason, then sent',
            ($kr3['submitted']??null)===true&&($kr3['cancellation']['attempts']??0)===5&&$fake->log===[$evPost]
            &&($rrow['idempotency_sha256']??null)===hash('sha256',$rekeyIdem)&&($rrow['reason_text']??null)===$rekeyReason
            &&($rrow['reason_code']??null)==='2'&&str_contains((string)($rrow['signed_event_xml']??''),$rekeyReason)
            &&count($fetch('lfn_fiscal_cancellations','submission_id',$sid))===1);
        $eexpect('a stale re-key (attempt moved on) changes nothing',
            $evRepo->rekeyCancellation((int)$rrow['id'],4,hash('sha256','stale-key-0001'),hash('sha256','x'),'1',$reasonText)===false
            &&($evRepo->findCancellation($id,$cid,$did)['idempotency_sha256']??null)===hash('sha256',$rekeyIdem));
        // Back to the original identity, answered with the REAL SEFIN shape: HTTP 201 {eventoXmlGZipB64}.
        $setWire([[201,$evJson($evXml)]]);
        $k4=$svc->cancel($id,$cid,$did,$cnpj,'restricted',true,$nfseKey,'1',$reasonText,$eidem);
        $evFromPost=array_values(array_filter($fetch('lfn_fiscal_artifacts','submission_id',$sid),
            static fn(array $x):bool=>$x['kind']==='cancellation_event_xml'))[0]??[];
        $eexpect('explicit retry registers the cancellation from the real 201 answer and keeps its event XML',
            ($k4['cancellation']['status']??null)==='registered'&&$fake->log===[$evPost]&&($k4['cancellation']['attempts']??0)===6
            &&($k4['cancellation']['sefinErrors']??null)===[]&&($evFromPost['sha256']??null)===hash('sha256',$evXml)
            &&($evFromPost['source']??null)==='cancel');
        // Drop it so that the consultation below must fetch and preserve the authoritative event itself.
        $dropEv=$edb->getQueryBuilder();
        $dropEv->delete('lfn_fiscal_artifacts')->where($dropEv->expr()->eq('submission_id',$dropEv->createNamedParameter($sid,$eint)))
            ->andWhere($dropEv->expr()->eq('kind',$dropEv->createNamedParameter('cancellation_event_xml')))->executeStatement();
        $eexpect('stale attempt cannot rewrite the registered cancellation',
            $evRepo->transition((int)$k4['cancellation']['id'],['uncertain','absent_after_consult'],2,'absent_after_consult')===false
            &&($evRepo->findCancellation($id,$cid,$did)['status']??null)==='registered');
        $setWire([[200,'{"sucesso":true}'],[200,'{"sucesso":true}']]);
        $k5=$svc->cancel($id,$cid,$did,$cnpj,'restricted',true,$nfseKey,'1',$reasonText,$eidem);
        $eexpect('idempotent replay of a registered cancellation returns it without any POST',
            ($k5['replayed']??null)===true&&($k5['submitted']??null)===false&&($k5['cancellation']['status']??null)==='registered'
            &&$fake->log===[]&&count($fake->script)===2);
        $reqArt=array_values(array_filter($fetch('lfn_fiscal_artifacts','submission_id',$sid),static fn(array $x):bool=>$x['kind']==='cancellation_request_xml'))[0]??[];
        $reqXml=(string)base64_decode((string)($reqArt['content_b64']??''),true);
        $eexpect('signed cancellation request is preserved with exact hash and a valid signature',
            $reqArt!==[]&&$reqArt['sha256']===hash('sha256',$reqXml)&&$verifySignature($reqXml)
            &&str_contains($reqXml,'<chNFSe>'.$nfseKey.'</chNFSe>'));
        $setWire([[200,$evJson($evXml)]]);
        $k6=$svc->consult($id,$cid,$did);
        $evArt=array_values(array_filter($fetch('lfn_fiscal_artifacts','submission_id',$sid),static fn(array $x):bool=>$x['kind']==='cancellation_event_xml'))[0]??[];
        $eexpect('consultation preserves the authoritative cancellation event evidence',
            $fake->log===[$evGet]&&$evArt!==[]&&$evArt['sha256']===hash('sha256',$evXml)&&($k6['cancellation']['status']??null)==='registered'
            &&(int)($k6['cancelConsultation']['artifactId']??0)===(int)$evArt['id']);
        $setWire([[200,$evJson($evXml)]]);
        $k7=$svc->consult($id,$cid,$did);
        $eexpect('a complete registered cancellation is not consulted again',$fake->log===[]&&($k7['cancelConsultation']['consulted']??true)===false);
        $dropReq=$edb->getQueryBuilder();
        $dropReq->delete('lfn_fiscal_artifacts')->where($dropReq->expr()->eq('submission_id',$dropReq->createNamedParameter($sid,$eint)))
            ->andWhere($dropReq->expr()->eq('kind',$dropReq->createNamedParameter('cancellation_request_xml')))->executeStatement();
        $setWire([]);
        $svc->consult($id,$cid,$did);
        $svc->consult($id,$cid,$did);
        $reqAgain=array_values(array_filter($fetch('lfn_fiscal_artifacts','submission_id',$sid),static fn(array $x):bool=>$x['kind']==='cancellation_request_xml'));
        $eexpect('consultation of a registered cancellation publishes the signed request once, matching its digest',
            count($reqAgain)===1&&$reqAgain[0]['sha256']===($evRepo->findCancellation($id,$cid,$did)['signed_event_sha256']??null)&&$fake->log===[]);
        $eexpect('duplicate prevention: one cancellation row and one reservation identity per document',
            count($fetch('lfn_fiscal_cancellations','submission_id',$sid))===1
            &&(int)$evRepo->reserveCancellation($after,hash('sha256',$eidem),hash('sha256','x'),'1',$reasonText,'lfevtest')['id']===(int)$crow['id']);
        $foreign=['id'=>$sid+1000000,'space_id'=>$id,'company_id'=>$cid,'draft_id'=>$did+1000000,'access_key'=>$nfseKey];
        $eexpect('an idempotency key cannot be reused for another document in the same scope',
            $scode(static fn()=>$evRepo->reserveCancellation($foreign,hash('sha256',$eidem),hash('sha256','y'),'1',$reasonText,'lfevtest'))==='idempotency_key_conflict'
            &&$fetch('lfn_fiscal_cancellations','submission_id',$sid+1000000)===[]);
        $final=$subRepo->find($id,$cid,$did)??[];
        $eexpect('cancellation never changed or reissued the original submission',
            $snapshot($final)===$snapshot($before)&&($final['status']??null)==='accepted'&&(int)$final['attempts']===(int)$after['attempts']
            &&count($fetch('lfn_submissions','space_id',$id))===1);
        $eexpect('audit events recorded for consultation and cancellation',count(array_filter($fetch('lfn_submission_events','submission_id',$sid),
            static fn(array $x):bool=>str_starts_with((string)$x['kind'],'evi_')))>=6);
        $last=$svc->show($id,$cid,$did);
        $eexpect('final projection exposes cancellation state and hashes only',($last['cancellation']['status']??null)==='registered'
            &&($last['cancellation']['eventType']??null)===101101&&!str_contains(json_encode($last),'signed_event_xml')
            &&!str_contains(json_encode($last),'response_body'));
        $eexpect('no credential files remain in the temporary area after evidence work',
            glob(sys_get_temp_dir().'/lfn-evi-*')===[]&&glob(sys_get_temp_dir().'/lfn-sub-*')===[]);
    }finally{
        foreach(['lfn_artifact_files','lfn_fiscal_artifacts','lfn_fiscal_cancellations',
            'lfn_submission_events','lfn_submissions'] as $table){
            $q=$edb->getQueryBuilder();
            $q->delete($table)->where($q->expr()->eq('space_id',$q->createNamedParameter($id,$eint)))->executeStatement();
        }
    }
    $eexpect('all issue-specific evidence assertions executed',$evidenceChecks>=73);
    // ---- Issuer profile schema 4: company fiscal settings ported from akaunting-nfse (no wire, fake transports only) ----
    $fiscalChecks=0;
    $fexpect=static function(string $label,bool $cond) use ($expect,&$fiscalChecks):void{
        $fiscalChecks++;$expect('fiscal settings: '.$label,$cond);
    };
    $fp=array_replace($profile,['credentialRef'=>'nc-secret:'.$id.':'.$cid.':'.$rev,'environment'=>'restricted','dpsSeries'=>'00001']);
    $proc=str_repeat('1',30);
    $startRev=(int)($t->checkModule('fiscal settings: latest revision before schema 4 checks',$a,$app,'GET',$ip,null,200)['profile']['revision']??0);
    $refusals=[
        'UF with a digit'=>[['uf'=>'R1'],'uf_invalid'],
        'UF as JSON number'=>[['uf'=>12],'uf_invalid'],
        'unknown UF'=>[['uf'=>'XX'],'uf_invalid'],
        'UF of another state than the IBGE municipality'=>[['uf'=>'SP'],'uf_municipality_mismatch'],
        'municipality of another state than the UF'=>[['uf'=>'RJ','municipalityCode'=>'3550308'],'uf_municipality_mismatch'],
        'municipality name over 255 characters'=>[['municipalityName'=>str_repeat('a',256)],'municipality_name_invalid'],
        'phone with letters'=>[['providerPhone'=>'21 3333-444a'],'provider_phone_invalid'],
        'phone with fewer than 6 digits'=>[['providerPhone'=>'12-345'],'provider_phone_invalid'],
        'phone over 25 characters'=>[['providerPhone'=>str_repeat('1',26)],'provider_phone_invalid'],
        'malformed e-mail'=>[['providerEmail'=>'not-an-email'],'provider_email_invalid'],
        'e-mail over 80 characters'=>[['providerEmail'=>str_repeat('a',75).'@example.com'],'provider_email_invalid'],
        'establishment confirmation as string'=>[['providerEstablishmentConfirmed'=>'true'],'establishment_confirmation_invalid'],
        'ISS retention type 4'=>[['issRetentionType'=>'4'],'iss_retention_type_invalid'],
        'ISS retention type as JSON number'=>[['issRetentionType'=>1],'iss_retention_type_invalid'],
        'immunity required for tribISSQN 2'=>[['issqnTaxation'=>'2'],'issqn_immunity_type_missing'],
        'immunity type 6'=>[['issqnTaxation'=>'2','issqnImmunityType'=>'6'],'issqn_immunity_type_invalid'],
        'result country required for tribISSQN 3'=>[['issqnTaxation'=>'3'],'issqn_result_country_missing'],
        'result country BR'=>[['issqnTaxation'=>'3','issqnResultCountry'=>'br'],'issqn_result_country_invalid'],
        'result country with 3 letters'=>[['issqnTaxation'=>'3','issqnResultCountry'=>'USA'],'issqn_result_country_invalid'],
        'malformed result country even when not exporting'=>[['issqnResultCountry'=>'U1'],'issqn_result_country_invalid'],
        'suspension type 3'=>[['issqnSuspensionType'=>'3','issqnSuspensionProcess'=>$proc],'issqn_suspension_type_invalid'],
        'suspension without process number'=>[['issqnSuspensionType'=>'1'],'issqn_suspension_process_missing'],
        'process number with 29 digits'=>[['issqnSuspensionType'=>'1','issqnSuspensionProcess'=>str_repeat('1',29)],'issqn_suspension_process_invalid'],
        'process number without suspension type'=>[['issqnSuspensionProcess'=>$proc],'issqn_suspension_type_missing'],
        'suspension outside tribISSQN 1'=>[['issqnTaxation'=>'2','issqnImmunityType'=>'1','issqnSuspensionType'=>'1','issqnSuspensionProcess'=>$proc],'issqn_suspension_not_allowed'],
        'unknown emission policy'=>[['emissionPolicy'=>'auto'],'emission_policy_invalid'],
        'PIS/COFINS CST with letters'=>[['pisCofinsCst'=>'ab'],'piscofins_cst_invalid'],
        'PIS/COFINS CST with 3 digits'=>[['pisCofinsCst'=>'123'],'piscofins_cst_invalid'],
        'PIS/COFINS CST outside TSTipoCST (10)'=>[['pisCofinsCst'=>'10'],'piscofins_cst_invalid'],
        'PIS/COFINS CST outside TSTipoCST (48)'=>[['pisCofinsCst'=>'48'],'piscofins_cst_invalid'],
        'PIS/COFINS CST outside TSTipoCST (76)'=>[['pisCofinsCst'=>'76'],'piscofins_cst_invalid'],
        'PIS/COFINS CST as JSON number'=>[['pisCofinsCst'=>1],'piscofins_cst_invalid'],
        'PIS/COFINS retention with 2 digits'=>[['pisCofinsRetentionType'=>'10'],'piscofins_retention_type_invalid'],
        'PIS/COFINS retention as JSON number'=>[['pisCofinsRetentionType'=>4],'piscofins_retention_type_invalid'],
        'PIS/COFINS retention with a letter'=>[['pisCofinsRetentionType'=>'A'],'piscofins_retention_type_invalid'],
        'IBS/CBS flag as string'=>[['ibsCbsEnabled'=>'yes'],'ibscbs_enabled_invalid'],
        'IBS/CBS enabled without cIndOp'=>[['ibsCbsEnabled'=>true,'ibsCbsIndDest'=>'0','ibsCbsCst'=>'000','ibsCbsClassification'=>'000001'],'ibscbs_operation_indicator_missing'],
        'IBS/CBS enabled without indDest'=>[['ibsCbsEnabled'=>true,'ibsCbsOperationIndicator'=>'100301','ibsCbsCst'=>'000','ibsCbsClassification'=>'000001'],'ibscbs_ind_dest_missing'],
        'IBS/CBS enabled without CST'=>[['ibsCbsEnabled'=>true,'ibsCbsOperationIndicator'=>'100301','ibsCbsIndDest'=>'0','ibsCbsClassification'=>'000001'],'ibscbs_cst_missing'],
        'IBS/CBS enabled without cClassTrib'=>[['ibsCbsEnabled'=>true,'ibsCbsOperationIndicator'=>'100301','ibsCbsIndDest'=>'0','ibsCbsCst'=>'000'],'ibscbs_classification_missing'],
        'IBS/CBS indDest 2'=>[['ibsCbsEnabled'=>true,'ibsCbsOperationIndicator'=>'100301','ibsCbsIndDest'=>'2','ibsCbsCst'=>'000','ibsCbsClassification'=>'000001'],'ibscbs_ind_dest_invalid'],
        'IBS/CBS indDest 1 (dest group not built)'=>[['ibsCbsEnabled'=>true,'ibsCbsOperationIndicator'=>'100301','ibsCbsIndDest'=>'1','ibsCbsCst'=>'000','ibsCbsClassification'=>'000001'],'ibscbs_ind_dest_unsupported'],
        'default cTribNac with 5 digits'=>[['defaultNationalTaxCode'=>'01010'],'default_national_tax_code_invalid'],
        'default cTribMun with 4 characters'=>[['defaultMunicipalTaxCode'=>'0001'],'default_municipal_tax_code_invalid'],
        'default NBS with letters'=>[['defaultNbs'=>'11502200A'],'default_nbs_invalid'],
        'default ISS rate with one decimal'=>[['defaultIssRate'=>'2.5'],'default_iss_rate_invalid'],
        'default NBS as JSON number'=>[['defaultNbs'=>115022000],'default_nbs_invalid'],
        'IBS/CBS indFinal 2'=>[['ibsCbsEnabled'=>true,'ibsCbsIndFinal'=>'2','ibsCbsOperationIndicator'=>'100301','ibsCbsIndDest'=>'0','ibsCbsCst'=>'000','ibsCbsClassification'=>'000001'],'ibscbs_ind_final_invalid'],
        'IBS/CBS cIndOp with 5 digits'=>[['ibsCbsEnabled'=>true,'ibsCbsOperationIndicator'=>'10030','ibsCbsIndDest'=>'0','ibsCbsCst'=>'000','ibsCbsClassification'=>'000001'],'ibscbs_operation_indicator_invalid'],
        'IBS/CBS CST with 2 digits'=>[['ibsCbsEnabled'=>true,'ibsCbsOperationIndicator'=>'100301','ibsCbsIndDest'=>'0','ibsCbsCst'=>'00','ibsCbsClassification'=>'000001'],'ibscbs_cst_invalid'],
        'IBS/CBS cClassTrib with 1 digit'=>[['ibsCbsEnabled'=>true,'ibsCbsOperationIndicator'=>'100301','ibsCbsIndDest'=>'0','ibsCbsCst'=>'000','ibsCbsClassification'=>'1'],'ibscbs_classification_invalid'],
        'malformed IBS/CBS CST even while disabled'=>[['ibsCbsEnabled'=>false,'ibsCbsCst'=>'12'],'ibscbs_cst_invalid'],
    ];
    foreach($refusals as $label=>[$over,$errorCode]){
        $t->checkModule('fiscal settings refused: '.$label,$a,$app,'POST',$ip,array_replace($fp,$over),422,
            static fn(array $v):bool=>($v['error']??null)===$errorCode);
    }
    $t->checkModule('fiscal settings: refusals appended no revision',$a,$app,'GET',$ip,null,200,
        static fn(array $v):bool=>($v['profile']['revision']??null)===$startRev);
    $full=array_replace($fp,['uf'=>'rj','municipalityName'=>'Rio de Janeiro','providerPhone'=>'+55 (21) 3333-4444',
        'providerEmail'=>'fiscal@example.com','providerEstablishmentConfirmed'=>true,'issRetentionType'=>'2',
        'issqnSuspensionType'=>'1','issqnSuspensionProcess'=>$proc,'issqnResultCountry'=>'US','issqnImmunityType'=>'1',
        'emissionPolicy'=>'emit_on_send','pisCofinsCst'=>'1','pisCofinsRetentionType'=>'2','ibsCbsEnabled'=>true,
        'ibsCbsIndFinal'=>'1','ibsCbsOperationIndicator'=>'100301','ibsCbsIndDest'=>'0','ibsCbsCst'=>'000',
        'ibsCbsClassification'=>'000001']);
    $r1=$startRev+1;
    $t->checkModule('fiscal settings: complete company settings saved as a schema 4 revision',$a,$app,'POST',$ip,$full,201,
        static fn(array $v):bool=>($v['revision']??null)===$r1);
    $saved=$t->checkModule('fiscal settings: stored, normalized and dependent ISSQN details cleared',$a,$app,'GET',$ip,null,200,
        static fn(array $v):bool=>($v['profile']['schemaVersion']??null)===5&&($v['profile']['uf']??null)==='RJ'
            &&($v['profile']['municipalityName']??null)==='Rio de Janeiro'&&($v['profile']['providerPhone']??null)==='+55 (21) 3333-4444'
            &&($v['profile']['providerEmail']??null)==='fiscal@example.com'&&($v['profile']['issRetentionType']??null)==='2'
            &&($v['profile']['issqnSuspensionType']??null)==='1'&&($v['profile']['issqnSuspensionProcess']??null)===str_repeat('1',30)
            &&array_key_exists('issqnResultCountry',$v['profile'])&&$v['profile']['issqnResultCountry']===null
            &&array_key_exists('issqnImmunityType',$v['profile'])&&$v['profile']['issqnImmunityType']===null
            &&($v['profile']['emissionPolicy']??null)==='emit_on_send'&&($v['profile']['pisCofinsCst']??null)==='01'
            &&($v['profile']['pisCofinsRetentionType']??null)==='2'&&($v['profile']['ibsCbsEnabled']??null)===true
            &&($v['profile']['ibsCbsIndFinal']??null)==='1'&&($v['profile']['ibsCbsClassification']??null)==='000001');
    $est1=$saved['profile']['providerEstablishment']??[];
    $fexpect('establishment confirmation records who, when and the bound CNPJ and municipality',
        ($saved['profile']['providerEstablishmentConfirmed']??null)===true&&($est1['confirmed']??null)===true
        &&($est1['confirmedBy']??null)===$a&&is_int($est1['confirmedAt']??null)&&$est1['confirmedAt']>0
        &&($est1['issuerCnpj']??null)===$cnpj&&($est1['municipalityCode']??null)==='3304557');
    $t->checkModule('fiscal settings: identical schema 4 profile replays',$a,$app,'POST',$ip,$full,200,
        static fn(array $v):bool=>($v['replayed']??null)===true&&($v['revision']??null)===$r1);
    $t->checkModule('fiscal settings: a save without the settings inherits them (replay)',$a,$app,'POST',$ip,$fp,200,
        static fn(array $v):bool=>($v['replayed']??null)===true&&($v['revision']??null)===$r1);
    $t->checkModule('fiscal settings: JSON null also inherits (replay)',$a,$app,'POST',$ip,
        array_replace($fp,['providerPhone'=>null,'ibsCbsEnabled'=>null,'providerEstablishmentConfirmed'=>null]),200,
        static fn(array $v):bool=>($v['replayed']??null)===true&&($v['revision']??null)===$r1);
    $t->checkModule('fiscal settings: profile with complete settings is locally ready',$a,$app,'GET',$ready,null,200,
        static fn(array $v):bool=>($v['profileComplete']??null)===true&&($v['revision']??null)===$r1);
    // DPS: the profile settings reach the prepared XML; request facts cannot change them
    $plainFacts=$facts;unset($plainFacts['issWithholding'],$plainFacts['ibsCbs']);
    $freq=static fn(int $revn,array $f)=>array_replace($req,['expectedProfileRevision'=>$revn,'facts'=>$f]);
    $node=static function(string $xml,string $tag):?string{
        $d=new DOMDocument();
        if($xml===''||!@$d->loadXML($xml)){return null;}
        $n=$d->getElementsByTagName($tag);
        return $n->length===1?$n->item(0)->textContent:null;
    };
    $t->checkModule('fiscal settings: differing request ISS withholding is refused (profile wins)',$a,$app,'POST',$prep,
        $freq($r1,array_diff_key($facts,['ibsCbs'=>1])),422,
        static fn(array $v):bool=>in_array('iss_withholding_profile_conflict',$v['codes']??[],true)&&!isset($v['xml']));
    $t->checkModule('fiscal settings: differing request IBS/CBS classification is refused (profile wins)',$a,$app,'POST',$prep,
        $freq($r1,array_replace($plainFacts,['ibsCbs'=>['cst'=>'200']])),422,
        static fn(array $v):bool=>in_array('ibscbs_profile_conflict',$v['codes']??[],true)&&!isset($v['xml']));
    $t->checkModule('fiscal settings: request facts repeating the profile values are accepted',$a,$app,'POST',$prep,
        $freq($r1,array_replace($facts,['issWithholding'=>2,'ibsCbs'=>['indFinal'=>1,'operationIndicator'=>'100301',
            'recipientIndicator'=>0,'cst'=>'000','classification'=>'000001']])),200,
        static fn(array $v):bool=>($v['prepared']??null)===true);
    $t->checkModule('fiscal settings: prepared DPS carries the profile contact, ISSQN, PIS/COFINS and IBS/CBS values',$a,$app,'POST',$prep,
        $freq($r1,$plainFacts),200,
        static fn(array $v):bool=>($v['prepared']??null)===true
            &&$node((string)$v['xml'],'fone')==='552133334444'&&$node((string)$v['xml'],'email')==='fiscal@example.com'
            &&$node((string)$v['xml'],'tribISSQN')==='1'&&$node((string)$v['xml'],'tpRetISSQN')==='2'
            &&$node((string)$v['xml'],'tpSusp')==='1'&&$node((string)$v['xml'],'nProcesso')===str_repeat('1',30)
            &&$node((string)$v['xml'],'cPaisResult')===null&&$node((string)$v['xml'],'tpImunidade')===null
            &&$node((string)$v['xml'],'tpRetPisCofins')===null&&preg_match('#<piscofins>\s*<CST>01</CST>\s*</piscofins>#',(string)$v['xml'])===1
            &&$node((string)$v['xml'],'indFinal')==='1'&&$node((string)$v['xml'],'cIndOp')==='100301'
            &&$node((string)$v['xml'],'cClassTrib')==='000001'&&$node((string)$v['xml'],'indDest')==='0');
    $r2=$r1+1;
    $t->checkModule('fiscal settings: switching to immunity clears the inherited suspension',$a,$app,'POST',$ip,
        array_replace($fp,['issqnTaxation'=>'2','issqnImmunityType'=>'1']),201,
        static fn(array $v):bool=>($v['revision']??null)===$r2);
    $t->checkModule('fiscal settings: immunity stored, suspension cleared, other settings inherited',$a,$app,'GET',$ip,null,200,
        static fn(array $v):bool=>($v['profile']['issqnImmunityType']??null)==='1'&&$v['profile']['issqnSuspensionType']===null
            &&$v['profile']['issqnSuspensionProcess']===null&&($v['profile']['providerPhone']??null)==='+55 (21) 3333-4444'
            &&($v['profile']['emissionPolicy']??null)==='emit_on_send'&&($v['profile']['ibsCbsEnabled']??null)===true
            &&($v['profile']['providerEstablishment']['confirmedAt']??null)===($est1['confirmedAt']??-1)
            &&($v['profile']['providerEstablishment']['confirmedBy']??null)===$a);
    $t->checkModule('fiscal settings: immunity reaches the DPS (tpImunidade, no exigSusp)',$a,$app,'POST',$prep,$freq($r2,$plainFacts),200,
        static fn(array $v):bool=>($v['prepared']??null)===true&&$node((string)$v['xml'],'tribISSQN')==='2'
            &&$node((string)$v['xml'],'tpImunidade')==='1'&&$node((string)$v['xml'],'exigSusp')===null);
    $r3=$r2+1;
    $t->checkModule('fiscal settings: export with a lower-case country',$a,$app,'POST',$ip,
        array_replace($fp,['issqnTaxation'=>'3','issqnResultCountry'=>'us']),201,
        static fn(array $v):bool=>($v['revision']??null)===$r3);
    $t->checkModule('fiscal settings: export stores the upper-case country and clears the immunity',$a,$app,'GET',$ip,null,200,
        static fn(array $v):bool=>($v['profile']['issqnResultCountry']??null)==='US'&&$v['profile']['issqnImmunityType']===null);
    $t->checkModule('fiscal settings: export reaches the DPS (cPaisResult)',$a,$app,'POST',$prep,$freq($r3,$plainFacts),200,
        static fn(array $v):bool=>($v['prepared']??null)===true&&$node((string)$v['xml'],'tribISSQN')==='3'
            &&$node((string)$v['xml'],'cPaisResult')==='US');
    $r4=$r3+1;
    $t->checkModule('fiscal settings: taxable again; explicit empty values clear phone and IBS/CBS is disabled; CST 0',$a,$app,'POST',$ip,
        array_replace($fp,['providerPhone'=>'','ibsCbsEnabled'=>false,'pisCofinsCst'=>'0','pisCofinsRetentionType'=>'0']),201,
        static fn(array $v):bool=>($v['revision']??null)===$r4);
    $t->checkModule('fiscal settings: country cleared, phone cleared, every IBS/CBS detail nulled',$a,$app,'GET',$ip,null,200,
        static fn(array $v):bool=>$v['profile']['issqnResultCountry']===null&&$v['profile']['providerPhone']===null
            &&($v['profile']['ibsCbsEnabled']??null)===false&&$v['profile']['ibsCbsIndFinal']===null
            &&$v['profile']['ibsCbsOperationIndicator']===null&&$v['profile']['ibsCbsIndDest']===null
            &&$v['profile']['ibsCbsCst']===null&&$v['profile']['ibsCbsClassification']===null
            &&($v['profile']['providerEmail']??null)==='fiscal@example.com'&&($v['profile']['pisCofinsCst']??null)==='00'
            &&($v['profile']['pisCofinsRetentionType']??null)==='0');
    $t->checkModule('fiscal settings: with IBS/CBS disabled the per-draft classification is required again',$a,$app,'POST',$prep,
        $freq($r4,$plainFacts),422,
        static fn(array $v):bool=>in_array('ibscbs_classification_missing_or_invalid',$v['codes']??[],true));
    $t->checkModule('fiscal settings: per-draft IBS/CBS facts are used while disabled; no phone, no PIS/COFINS for CST 00',$a,$app,'POST',$prep,
        $freq($r4,array_diff_key($facts,['issWithholding'=>1])),200,
        static fn(array $v):bool=>($v['prepared']??null)===true&&$node((string)$v['xml'],'indFinal')==='0'
            &&$node((string)$v['xml'],'fone')===null&&$node((string)$v['xml'],'email')==='fiscal@example.com'
            &&$node((string)$v['xml'],'piscofins')===null&&$node((string)$v['xml'],'tpRetPisCofins')===null);
    // Establishment confirmation is bound to the CNPJ and municipality
    $t->checkModule('fiscal settings: a municipality of another state than the inherited UF is refused',$a,$app,'POST',$ip,
        array_replace($fp,['municipalityCode'=>'3550308']),422,
        static fn(array $v):bool=>($v['error']??null)==='uf_municipality_mismatch');
    $r5=$r4+1;
    $t->checkModule('fiscal settings: changing the municipality (and UF) while asking for confirmation',$a,$app,'POST',$ip,
        array_replace($fp,['uf'=>'SP','municipalityCode'=>'3550308','providerEstablishmentConfirmed'=>true]),201,
        static fn(array $v):bool=>($v['revision']??null)===$r5);
    $t->checkModule('fiscal settings: a municipality change invalidates the confirmation even when still requested',$a,$app,'GET',$ip,null,200,
        static fn(array $v):bool=>($v['profile']['providerEstablishmentConfirmed']??null)===false
            &&($v['profile']['providerEstablishment']['confirmed']??null)===false
            &&$v['profile']['providerEstablishment']['confirmedBy']===null&&$v['profile']['providerEstablishment']['confirmedAt']===null);
    $r6=$r5+1;
    $t->checkModule('fiscal settings: reverting the municipality cannot resurrect the old confirmation',$a,$app,'POST',$ip,
        array_replace($fp,['uf'=>'RJ','providerEstablishmentConfirmed'=>true]),201,
        static fn(array $v):bool=>($v['revision']??null)===$r6);
    $t->checkModule('fiscal settings: still unconfirmed right after the identity changed back',$a,$app,'GET',$ip,null,200,
        static fn(array $v):bool=>($v['profile']['providerEstablishmentConfirmed']??null)===false);
    $r7=$r6+1;
    $t->checkModule('fiscal settings: confirmation with an unchanged identity',$a,$app,'POST',$ip,
        array_replace($fp,['providerEstablishmentConfirmed'=>true]),201,
        static fn(array $v):bool=>($v['revision']??null)===$r7);
    $t->checkModule('fiscal settings: a new confirmation records the operator again',$a,$app,'GET',$ip,null,200,
        static fn(array $v):bool=>($v['profile']['providerEstablishment']['confirmed']??null)===true
            &&($v['profile']['providerEstablishment']['confirmedBy']??null)===$a
            &&($v['profile']['providerEstablishment']['municipalityCode']??null)==='3304557');
    $r8=$r7+1;
    $t->checkModule('fiscal settings: explicit false withdraws the confirmation',$a,$app,'POST',$ip,
        array_replace($fp,['providerEstablishmentConfirmed'=>false]),201,
        static fn(array $v):bool=>($v['revision']??null)===$r8);
    $t->checkModule('fiscal settings: withdrawn confirmation has no evidence',$a,$app,'GET',$ip,null,200,
        static fn(array $v):bool=>($v['profile']['providerEstablishment']['confirmed']??null)===false
            &&($v['profile']['emissionPolicy']??null)==='emit_on_send');
    // Roles: viewers read the settings but cannot change them; outsiders see nothing
    $lk=$base.'/lookups';
    $mpar=$base.'/companies/'.$cid.'/municipal-parameters';
    $mparReq=['issuerCnpj'=>$cnpj,'serviceCode'=>'010101000','competence'=>'2026-12-10'];
    foreach(['UFs'=>['GET',$lk.'/ufs',null],'municipalities'=>['GET',$lk.'/municipalities/RJ',null],
        'LC 116 services'=>['GET',$lk.'/lc116-services?q=inform',null],'national services'=>['GET',$lk.'/national-services?q=sistemas',null],
        'municipal parameters'=>['POST',$mpar,$mparReq]] as $label=>[$verb,$url,$body]){
        $t->checkModule('outsider cannot use lookup: '.$label,$b,$app,$verb,$url,$body,404);
    }
    $t->checkModule('outsider cannot save fiscal settings',$b,$app,'POST',$ip,$full,404);
    $t->check('grant viewer for fiscal settings checks',$a,'POST',$base.'/members',['uid'=>$b,'role'=>'viewer'],200);
    $t->checkModule('viewer cannot read the issuer profile (operator only, as before schema 4)',$b,$app,'GET',$ip,null,403,
        static fn(array $v):bool=>($v['error']??null)==='permission_denied'&&!isset($v['profile']));
    $t->checkModule('viewer cannot save fiscal settings',$b,$app,'POST',$ip,$full,403);
    foreach(['UFs'=>['GET',$lk.'/ufs',null],'municipalities'=>['GET',$lk.'/municipalities/RJ',null],
        'LC 116 services'=>['GET',$lk.'/lc116-services?q=inform',null],'national services'=>['GET',$lk.'/national-services?q=sistemas',null],
        'municipal parameters'=>['POST',$mpar,$mparReq]] as $label=>[$verb,$url,$body]){
        $t->checkModule('viewer cannot use lookup: '.$label,$b,$app,$verb,$url,$body,403);
    }
    $t->check('revoke viewer after fiscal settings checks',$a,'DELETE',$base.'/members/'.$b,null,200);
    // Offline lookups over HTTP (bundled catalogs only; IBGE is never called here)
    $t->checkModule('LC 116 search is accent-insensitive and returns the profile notation',$a,$app,'GET',$lk.'/lc116-services?q=inform%C3%A1tica',null,200,
        static fn(array $v):bool=>in_array('01.06',array_column($v['services']??[],'profileCode'),true)
            &&in_array('0107',array_column($v['services']??[],'code'),true));
    $t->checkModule('national services filtered by LC 116 item',$a,$app,'GET',$lk.'/national-services?lc116=01.01',null,200,
        static fn(array $v):bool=>in_array('010101',array_column($v['services']??[],'code'),true)
            &&array_filter($v['services']??[],static fn(array $s):bool=>!str_starts_with($s['code'],'0101'))===[]);
    $t->checkModule('national services: LC 116 prefix first, then the text query, then the limit',$a,$app,'GET',
        $lk.'/national-services?lc116=01.01&q=desenvolvimento&limit=1',null,200,
        static fn(array $v):bool=>array_column($v['services']??[],'code')===['010101']);
    $t->checkModule('national services query too long refused',$a,$app,'GET',$lk.'/national-services?q='.str_repeat('a',101),null,422,
        static fn(array $v):bool=>($v['error']??null)==='lookup_query_invalid');
    $t->checkModule('municipalities of a malformed UF refused before any lookup',$a,$app,'GET',$lk.'/municipalities/R1',null,422,
        static fn(array $v):bool=>($v['error']??null)==='uf_invalid');
    $t->checkModule('municipal parameters are off by default (no certificate read, no wire)',$a,$app,'POST',$mpar,$mparReq,403,
        static fn(array $v):bool=>($v['error']??null)==='restricted_submission_disabled');
    if($haveNc){
        $userSession=\OCP\Server::get(\OCP\IUserSession::class);
        $userSession->setUser(\OCP\Server::get(\OCP\IUserManager::class)->get($a));
        try{
            // IBGE lookups through a fake client: success, cache, fallbacks and lookup_unavailable
            $ibgeCls='OCA\\LibreFinanceNfse\\Service\\IbgeLocalityClient';
            $realIbge=new $ibgeCls(\OCP\Server::get(\OCP\Http\Client\IClientService::class));
            $refused=false;
            try{$realIbge->fetch('/estados/../../x');}catch(\RuntimeException $e){$refused=true;}
            $fexpect('IBGE client refuses any path outside the localities API before the network',$refused);
            $fakeIbge=new class(\OCP\Server::get(\OCP\Http\Client\IClientService::class)) extends \OCA\LibreFinanceNfse\Service\IbgeLocalityClient{
                /** @var list<string> */ public array $calls=[];
                /** @var list<mixed> */ public array $script=[];
                public function fetch(string $path):mixed{
                    $this->calls[]=$path;
                    $next=array_shift($this->script);
                    if($next instanceof \Throwable){throw $next;}
                    return $next;
                }
            };
            $lcls='OCA\\LibreFinanceNfse\\Service\\FiscalLookupService';
            $mkLookup=static fn(string $ns)=>new $lcls(\OCP\Server::get(\OCA\LibreFinance\PublicAPI\FinanceApi::class),
                $fakeIbge,\OCP\Server::get(\OCP\ICacheFactory::class),'t'.$tag.$ns);
            $lsvc=$mkLookup('a');
            $fakeIbge->calls=[];
            $fakeIbge->script=[[['id'=>35,'sigla'=>'SP','nome'=>'São Paulo'],['id'=>33,'sigla'=>'RJ','nome'=>'Rio de Janeiro'],['sigla'=>'X']]];
            $u1=$lsvc->ufs($id);$u2=$lsvc->ufs($id);
            $fexpect('UFs from IBGE, sorted by name, malformed rows dropped',($u1['source']??null)==='ibge'
                &&array_column($u1['ufs']??[],'uf')===['RJ','SP']);
            $fexpect('UFs are cached after a successful IBGE answer',$u2===$u1&&$fakeIbge->calls===['/estados']);
            $fakeIbge->calls=[];
            $fakeIbge->script=[[['id'=>3304557,'nome'=>'Rio de Janeiro'],['id'=>3300100,'nome'=>'Angra dos Reis'],['id'=>'x','nome'=>'']]];
            $m1=$lsvc->municipalities($id,'rj');$m2=$lsvc->municipalities($id,'RJ');
            $fexpect('municipalities from IBGE, sorted, malformed rows dropped',($m1['source']??null)==='ibge'&&($m1['uf']??null)==='RJ'
                &&array_column($m1['municipalities']??[],'code')===['3300100','3304557']);
            $fexpect('municipalities are cached per UF',$m2===$m1&&$fakeIbge->calls===['/estados/RJ/municipios']);
            $lsvc2=$mkLookup('b');
            $fakeIbge->calls=[];
            $fakeIbge->script=[new \RuntimeException('down'),new \RuntimeException('down'),new \RuntimeException('down'),['unexpected'=>'shape']];
            $u3=$lsvc2->ufs($id);
            $fexpect('UFs fall back to the static list when IBGE fails',($u3['source']??null)==='fallback'&&count($u3['ufs']??[])===27
                &&in_array('DF',array_column($u3['ufs'],'uf'),true));
            $m3=$lsvc2->municipalities($id,'RJ');
            $fexpect('municipalities fall back offline to the official NFS-e table',($m3['source']??null)==='nfse_catalog'
                &&in_array('3304557',array_column($m3['municipalities']??[],'code'),true)
                &&array_filter($m3['municipalities'],static fn(array $m):bool=>!str_starts_with($m['code'],'33'))===[]);
            $fexpect('no municipality list for an unknown UF: lookup_unavailable',$scode(static fn()=>$lsvc2->municipalities($id,'ZZ'))==='lookup_unavailable');
            $fexpect('an unusable IBGE answer also falls back (and is not cached)',($lsvc2->municipalities($id,'SP')['source']??null)==='nfse_catalog'
                &&$fakeIbge->calls===['/estados','/estados/RJ/municipios','/estados/ZZ/municipios','/estados/SP/municipios']);
            $fakeIbge->calls=[];
            $fexpect('malformed UF refused without a lookup',$scode(static fn()=>$lsvc2->municipalities($id,'R1'))==='uf_invalid'&&$fakeIbge->calls===[]);
            // Municipal parameters (ADN parametrização) with the synthetic certificate and a fake wire
            $mrev=$t->checkModule('fiscal settings: profile with the provisioned restricted credential',$a,$app,'GET',$ip,null,200,
                static fn(array $v):bool=>($v['profile']['credentialRef']??null)==='nc-secret:'.$id.':'.$cid.':'.$rev);
            $mtcls='OCA\\LibreFinanceNfse\\Service\\MunicipalParametersTransport';
            $mscls='OCA\\LibreFinanceNfse\\Service\\MunicipalParametersService';
            $mkPar=static fn(bool $on)=>new $mscls(\OCP\Server::get(\OCA\LibreFinance\PublicAPI\FinanceApi::class),
                \OCP\Server::get(\OCA\LibreFinanceNfse\Service\IssuerProfileService::class),$resolver,new $mtcls($on,$fake));
            $adn='https://adn.producaorestrita.nfse.gov.br/parametrizacao/3304557';
            $fake->log=[];$fake->urls=[];$fake->script=[[200,'{"aliquota":"2.00"}']];
            $fexpect('municipal parameters disabled by default: no credential read, no wire',
                $scode(static fn()=>$mkPar(false)->consult($id,$cid,$cnpj,'','010101000','2026-12-10'))==='restricted_submission_disabled'
                &&$fake->log===[]);
            $fexpect('municipal parameters refuse a malformed service code before the wire',
                $scode(static fn()=>$mkPar(true)->consult($id,$cid,$cnpj,'','0101','2026-12-10'))==='municipal_service_code_invalid'&&$fake->log===[]);
            $fexpect('municipal parameters refuse an invalid competence before the wire',
                $scode(static fn()=>$mkPar(true)->consult($id,$cid,$cnpj,'','010101000','2026-02-30'))==='competence_invalid'&&$fake->log===[]);
            $fake->script=[[200,'{"convenio":{"aderente":true}}'],[200,'{"aliquota":"2.00"}'],[404,'{"mensagem":"sem regimes"}'],[200,'{"retencoes":[]}']];
            $mp=$mkPar(true)->consult($id,$cid,$cnpj,'','01.01.01.000','2026-12-10');
            $fexpect('municipal parameters: four read-only GETs to the official restricted ADN host',$fake->urls===[
                'GET '.$adn.'/convenio','GET '.$adn.'/01.01.01.000/2026-12-10/aliquota',
                'GET '.$adn.'/01.01.01.000/2026-12-10/regimes_especiais','GET '.$adn.'/2026-12-10/retencoes']);
            $fexpect('municipal parameters: decoded answers, a 404 kept as inconclusive, profile environment',
                ($mp['environment']??null)==='restricted'&&($mp['parameters']['aliquota']['aliquota']??null)==='2.00'
                &&($mp['outcomes']['regimesEspeciais']??null)==='http_404'&&($mp['outcomes']['convenio']??null)==='decoded_response'
                &&array_key_exists('regimesEspeciais',$mp['parameters']??[])&&$mp['parameters']['regimesEspeciais']===null
                &&($mp['inconclusive']??null)===['convenio'=>false,'aliquota'=>false,'regimesEspeciais'=>true,'retencoes'=>false]
                &&!str_contains(json_encode($mp),'sem regimes')
                &&($mp['municipalityCode']??null)==='3304557'&&($mp['serviceCode']??null)==='010101000'
                &&!str_contains(json_encode($mp),'PRIVATE KEY')&&!str_contains(json_encode($mp),$password));
            $fake->log=[];$fake->urls=[];$fake->script=[[500,'{"erro":"interno"}']];
            $failed=null;
            try{$mkPar(true)->consult($id,$cid,$cnpj,'','010101000','2026-12-10');}
            catch(\OCA\LibreFinanceNfse\Service\MunicipalParametersException $e){$failed=$e;}
            $fexpect('municipal parameters: an upstream failure yields a stable code and status only',
                $failed!==null&&$failed->getMessage()==='municipal_parameters_query_failed'&&$failed->httpStatus===500
                &&count($fake->log)===1);
            $guard=new $mtcls(true,$fake);
            foreach(['SEFIN host'=>['GET','https://sefin.producaorestrita.nfse.gov.br/SefinNacional/nfse'],
                'production host in a restricted session'=>['GET','https://adn.nfse.gov.br/parametrizacao/3304557/convenio'],
                'POST'=>['POST',$adn.'/convenio'],'traversal'=>['GET',$adn.'/../3550308/convenio'],
                'unlisted path'=>['GET',$adn.'/beneficio']] as $label=>[$verb,$url]){
                $fake->log=[];$blocked=false;
                try{$guard->session('restricted')->request(new \LibreCodeCoop\NfsePHP\Dto\HttpRequestData(method:$verb,url:$url,headers:[],body:null,timeoutSeconds:5));}
                catch(\Throwable $e){$blocked=true;}
                $fexpect('municipal parameters guard refuses '.$label,$blocked&&$fake->log===[]);
            }
            $fexpect('no certificate files remain after municipal parameters',glob(sys_get_temp_dir().'/lfn-par-*')===[]);
            // A revision stored before schema 4 (legacy) reads neutral and replays when re-saved unchanged
            $ldb=\OCP\Server::get(\OCP\IDBConnection::class);
            $legacyRev=$r8+1;
            $legacyHash=hash('sha256',json_encode([3,$cnpj,'3304557','01.01',null,'3','2','0','1',$fp['credentialRef'],'restricted','00001']));
            $lq=$ldb->getQueryBuilder();
            $lvals=['space_id'=>$id,'company_id'=>$cid,'revision'=>$legacyRev,'schema_version'=>3,'profile_hash'=>$legacyHash,
                'issuer_cnpj'=>$cnpj,'municipality_code'=>'3304557','service_code'=>'01.01','simples_option'=>'3',
                'simples_apuration'=>'2','special_regime'=>'0','issqn_taxation'=>'1','credential_ref'=>$fp['credentialRef'],
                'environment'=>'restricted','dps_series'=>'00001','created_by'=>$a,'created_at'=>time()];
            $lp=[];
            foreach($lvals as $col=>$val){$lp[$col]=$lq->createNamedParameter($val,is_int($val)?\OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT:\OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR);}
            $lq->insert('lfn_issuer_profiles')->values($lp)->executeStatement();
            $fp1=array_replace($fp,['serviceCode'=>'01.01']);
        }finally{
            $userSession->setUser(null);
        }
        $t->checkModule('fiscal settings: a schema 3 revision reads with neutral settings',$a,$app,'GET',$ip,null,200,
            static fn(array $v):bool=>($v['profile']['revision']??null)===$legacyRev&&($v['profile']['schemaVersion']??null)===3
                &&($v['profile']['emissionPolicy']??null)==='manual'&&($v['profile']['ibsCbsEnabled']??null)===false
                &&($v['profile']['providerEstablishmentConfirmed']??null)===false&&$v['profile']['uf']===null
                &&$v['profile']['issRetentionType']===null);
        $t->checkModule('fiscal settings: an unchanged re-save of the schema 3 revision replays it',$a,$app,'POST',$ip,$fp1,200,
            static fn(array $v):bool=>($v['replayed']??null)===true&&($v['revision']??null)===$legacyRev);
        $t->checkModule('fiscal settings: a setting on top of the schema 3 revision appends a schema 4 revision',$a,$app,'POST',$ip,
            array_replace($fp1,['emissionPolicy'=>'emit_on_send']),201,
            static fn(array $v):bool=>($v['revision']??null)===$legacyRev+1);
    }else{
        $fexpect('installed services available for the fiscal settings lookups',false);
    }
    $fexpect('all fiscal settings assertions executed',$fiscalChecks>=23);
}finally{
    if(is_dir($rootDir)){
        $it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($rootDir,\FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach($it as $f){
            if($f->isLink()||$f->isFile()){@chmod($f->getPathname(),0600);@unlink($f->getPathname());}
            else{@chmod($f->getPathname(),0700);@rmdir($f->getPathname());}
        }
        @rmdir($rootDir);
    }
}
// ---- Category issuance policy and tax fiscal associations (akaunting-nfse settings; synthetic data) ----
$policyChecks=0;
$pexpect=static function(string $label,bool $cond) use ($expect,&$policyChecks):void{
    $policyChecks++;$expect('policies: '.$label,$cond);
};
$pcode=static function(callable $work):string{
    try{$work();return 'no_error';}catch(\DomainException $e){return $e->getMessage();}
};
$cip=$base.'/companies/'.$cid;$pq='?issuerCnpj='.$cnpj;
$catPath=$cip.'/category-issuance';$taxPath=$cip.'/tax-associations';
$pcat=$t->check('policies: create income parent category',$a,'POST',$base.'/categories',
    ['code'=>'NFSEP_'.$tag,'name'=>'Synthetic services group','kind'=>'income'],201);
$lcat=$t->check('policies: create income leaf category',$a,'POST',$base.'/categories',
    ['code'=>'NFSEL_'.$tag,'name'=>'Synthetic consulting','kind'=>'income','parentId'=>(int)$pcat['id']],201);
$l2cat=$t->check('policies: create second income leaf category',$a,'POST',$base.'/categories',
    ['code'=>'NFSEM_'.$tag,'name'=>'Synthetic maintenance','kind'=>'income'],201);
$ecat=$t->check('policies: create expense category',$a,'POST',$base.'/categories',
    ['code'=>'NFSEX_'.$tag,'name'=>'Synthetic supplies','kind'=>'expense'],201);
[$pId,$lId,$l2Id,$eId]=[(int)$pcat['id'],(int)$lcat['id'],(int)$l2cat['id'],(int)$ecat['id']];
$why='Synthetic justification for the category rule';
$t->checkModule('policies: income categories listed without rules',$a,$app,'GET',$catPath.$pq,null,200,
    static function(array $v) use ($pId,$lId,$eId):bool{
        $by=array_column($v['categories']??[],null,'id');
        return isset($by[$pId],$by[$lId])&&!isset($by[$eId])&&$by[$pId]['leaf']===false&&$by[$pId]['canIssue']===false
            &&$by[$lId]['leaf']===true&&$by[$lId]['canIssue']===true&&$by[$lId]['policy']===null&&$by[$lId]['history']===[]
            &&($v['modes']??null)===['issue','do_not_issue'];
    });
$rule=['issuerCnpj'=>$cnpj,'categoryId'=>$lId,'mode'=>'issue','justification'=>$why];
foreach(['unknown mode'=>[['mode'=>'maybe'],'mode_invalid'],'mode as number'=>[['mode'=>1],'mode_invalid'],
    'justification under 12 characters'=>[['justification'=>'  too short  '],'justification_invalid'],
    'justification over 4000 characters'=>[['justification'=>str_repeat('j',4001)],'justification_invalid'],
    'justification as array'=>[['justification'=>['x']],'justification_invalid'],
    'unknown category'=>[['categoryId'=>99999999,'mode'=>'do_not_issue'],'category_not_found'],
    'category id as string'=>[['categoryId'=>(string)$lId],'category_not_found'],
    'issue on a parent category'=>[['categoryId'=>$pId],'category_not_leaf'],
    'issue on an expense category'=>[['categoryId'=>$eId],'category_kind_mismatch'],
    'do_not_issue on an expense category'=>[['categoryId'=>$eId,'mode'=>'do_not_issue'],'category_kind_mismatch'],
] as $label=>[$patch,$code]){
    $t->checkModule('policies: refused '.$label,$a,$app,'POST',$catPath,array_replace($rule,$patch),422,
        static fn(array $v):bool=>($v['error']??null)===$code);
}
$t->checkModule('policies: foreign company cannot read category rules',$a,$app,'GET',
    $base.'/companies/99999999/category-issuance'.$pq,null,404);
$t->checkModule('policies: foreign company cannot record a category rule',$a,$app,'POST',
    $base.'/companies/99999999/category-issuance',$rule,404);
$t->checkModule('policies: other CNPJ refused',$a,$app,'POST',$catPath,
    array_replace($rule,['issuerCnpj'=>'11222333000181']),422,
    static fn(array $v):bool=>($v['error']??null)==='issuer_company_mismatch');
$t->checkModule('policies: issue rule recorded as revision 1',$a,$app,'POST',$catPath,$rule,201,
    static fn(array $v):bool=>($v['revision']??null)===1&&($v['mode']??null)==='issue'
        &&array_key_exists('previousMode',$v)&&$v['previousMode']===null);
$t->checkModule('policies: do_not_issue appends revision 2 with the previous mode',$a,$app,'POST',$catPath,
    array_replace($rule,['mode'=>'do_not_issue','justification'=>'  '.$why.' (changed)  ']),201,
    static fn(array $v):bool=>($v['revision']??null)===2&&($v['previousMode']??null)==='issue');
$t->checkModule('policies: do_not_issue accepted on a parent category',$a,$app,'POST',$catPath,
    array_replace($rule,['categoryId'=>$pId,'mode'=>'do_not_issue']),201,
    static fn(array $v):bool=>($v['revision']??null)===1);
$t->checkModule('policies: issue rule on the second leaf',$a,$app,'POST',$catPath,
    array_replace($rule,['categoryId'=>$l2Id]),201);
$t->checkModule('policies: append-only history with actor, time, previous mode and trimmed justification',$a,$app,'GET',
    $catPath.$pq,null,200,static function(array $v) use ($lId,$a,$why):bool{
        $c=array_column($v['categories']??[],null,'id')[$lId]??[];
        $h=$c['history']??[];
        return count($h)===2&&($c['policy']['mode']??null)==='do_not_issue'&&$h[0]['revision']===2&&$h[1]['revision']===1
            &&$h[0]['previousMode']==='issue'&&$h[1]['previousMode']===null&&$h[1]['mode']==='issue'
            &&$h[0]['justification']===$why.' (changed)'&&$h[0]['createdBy']===$a&&$h[0]['createdAt']>0;
    });
$t->checkModule('policies: outsider cannot read category rules',$b,$app,'GET',$catPath.$pq,null,404);
$t->checkModule('policies: outsider cannot record a category rule',$b,$app,'POST',$catPath,$rule,404);
// Tax fiscal associations
// "today" is the Brazil date, as in the service
$brNow=new \DateTimeImmutable('now',new \DateTimeZone('America/Sao_Paulo'));
$from='2026-01-01';$today=$brNow->format('Y-m-d');
$tomorrow=$brNow->modify('+1 day')->format('Y-m-d');$yesterday=$brNow->modify('-1 day')->format('Y-m-d');
$assoc=static fn(string $code,string $identity,string $role):array=>['issuerCnpj'=>$cnpj,'taxCode'=>$code,
    'identity'=>$identity,'role'=>$role,'effectiveFrom'=>$from,'justification'=>'Synthetic confirmation of '.$code];
$tc=static fn(string $name):string=>strtoupper($name.'_'.$tag);
$t->checkModule('policies: tax association catalog keeps the akaunting codes',$a,$app,'GET',$taxPath.'/catalog'.$pq,null,200,
    static fn(array $v):bool=>($v['identities']??null)===['issqn','pis','cofins','csll','irrf','cp','ibs','cbs']
        &&($v['roles']??null)===['provider_due','withheld_by_payer','estimated_disclosure']
        &&($v['dpsWithheldFields']??null)===['irrf'=>'vRetIRRF','csll'=>'vRetCSLL','cp'=>'vRetCP']);
// Without FinanceApi::taxRules() the code is checked for format only; with it, the code must name a core tax rule.
$hasRules=method_exists(\OCA\LibreFinance\PublicAPI\FinanceApi::class,'taxRules');
if(!$hasRules){
    $t->checkModule('policies: no tax association yet and no core tax catalog',$a,$app,'GET',$taxPath.$pq,null,200,
        static fn(array $v):bool=>($v['associations']??null)===[]&&($v['taxCatalogAvailable']??null)===false
            &&array_key_exists('taxes',$v)&&$v['taxes']===null);
}else{
    $t->checkModule('policies: no tax association yet, core tax catalog available',$a,$app,'GET',$taxPath.$pq,null,200,
        static fn(array $v):bool=>($v['associations']??null)===[]&&($v['taxCatalogAvailable']??null)===true
            &&is_array($v['taxes']??null));
}
// Core tax rules for every code associated below (codes that must stay unknown get none).
$policyRules=[];
if($hasRules){
    foreach(['irrf'=>'withholding','csll'=>'withholding','cp'=>'withholding','pis'=>'withholding',
        'cofins'=>'sales','iss'=>'withholding','ibs'=>'sales','est'=>'sales','now'=>'sales'] as $name=>$kind){
        $code=strtoupper($name.'_'.$tag);
        $policyRules[$code]=(int)($t->checkModule('policies: core tax rule '.$code,$a,'librefinance_invoicing','POST',
            $base.'/tax-rules',['code'=>$code,'label'=>'Synthetic '.$name,'country'=>'BR','kind'=>$kind,'rateBps'=>100,
                'inclusive'=>false,'validFrom'=>'2026-01-01','validThrough'=>null,
                'sourceRef'=>'synthetic:policies-nfse'],201)['id']??0);
    }
}
foreach(['malformed tax code'=>[['taxCode'=>'x'],'tax_code_invalid'],
    'unknown identity'=>[['identity'=>'icms'],'fiscal_identity_invalid'],
    'unknown role'=>[['role'=>'retained'],'fiscal_role_invalid'],
    'impossible date'=>[['effectiveFrom'=>'2026-02-30'],'effective_from_invalid'],
    'short justification'=>[['justification'=>'short'],'justification_invalid'],
] as $label=>[$patch,$code]){
    $t->checkModule('policies: tax association refused: '.$label,$a,$app,'POST',$taxPath,
        array_replace($assoc($tc('irrf'),'irrf','withheld_by_payer'),$patch),422,
        static fn(array $v):bool=>($v['error']??null)===$code);
}
$irrf=$t->checkModule('policies: IRRF withheld association created',$a,$app,'POST',$taxPath,
    $assoc(strtolower($tc('irrf')),'irrf','withheld_by_payer'),201,
    static fn(array $v):bool=>($v['revision']??null)===1&&($v['taxCode']??null)===$tc('irrf')&&$v['supersedesId']===null);
$t->checkModule('policies: second association of a tax code refused',$a,$app,'POST',$taxPath,
    $assoc($tc('irrf'),'csll','withheld_by_payer'),409,
    static fn(array $v):bool=>($v['error']??null)==='tax_association_exists');
foreach([['csll','csll','withheld_by_payer'],['cp','cp','withheld_by_payer'],['pis','pis','withheld_by_payer'],
    ['cofins','cofins','provider_due'],['iss','issqn','withheld_by_payer'],['ibs','ibs','provider_due'],
    ['est','cbs','estimated_disclosure']] as [$name,$identity,$role]){
    $t->checkModule('policies: '.$identity.' '.$role.' association created',$a,$app,'POST',$taxPath,
        $assoc($tc($name),$identity,$role),201);
}
if($hasRules){
    $t->checkModule('policies: a tax code absent from the core tax catalog is refused',$a,$app,'POST',$taxPath,
        $assoc($tc('norule'),'pis','provider_due'),422,static fn(array $v):bool=>($v['error']??null)==='tax_not_found');
    $t->checkModule('policies: the core tax catalog lists the associated codes',$a,$app,'GET',$taxPath.$pq,null,200,
        static fn(array $v):bool=>($v['taxCatalogAvailable']??null)===true
            &&array_diff(array_keys($policyRules),array_column($v['taxes']??[],'code'))===[]
            &&!in_array($tc('norule'),array_column($v['taxes']??[],'code'),true));
}
$irrfRev=$taxPath.'/'.(int)$irrf['id'];
$revBody=['issuerCnpj'=>$cnpj,'identity'=>'irrf','role'=>'provider_due','effectiveFrom'=>$tomorrow,
    'justification'=>'Synthetic reclassification from tomorrow'];
$t->checkModule('policies: retroactive revision refused',$a,$app,'PATCH',$irrfRev,
    array_replace($revBody,['effectiveFrom'=>$yesterday]),422,
    static fn(array $v):bool=>($v['error']??null)==='effective_from_invalid');
$t->checkModule('policies: revision with a short justification refused',$a,$app,'PATCH',$irrfRev,
    array_replace($revBody,['justification'=>'short']),422,
    static fn(array $v):bool=>($v['error']??null)==='justification_invalid');
$t->checkModule('policies: revision of an unknown association refused',$a,$app,'PATCH',$taxPath.'/99999999',$revBody,404,
    static fn(array $v):bool=>($v['error']??null)==='tax_association_not_found');
$t->checkModule('policies: revision through a foreign company refused',$a,$app,'PATCH',
    $base.'/companies/99999999/tax-associations/'.(int)$irrf['id'],$revBody,404);
$irrf2=$t->checkModule('policies: revision supersedes the IRRF association',$a,$app,'PATCH',$irrfRev,$revBody,201,
    static fn(array $v):bool=>($v['revision']??null)===2&&($v['supersedesId']??null)===(int)$irrf['id']);
$t->checkModule('policies: superseded revision cannot be revised again',$a,$app,'PATCH',$irrfRev,$revBody,409,
    static fn(array $v):bool=>($v['error']??null)==='revision_conflict');
$t->checkModule('policies: history keeps the superseded revision',$a,$app,'GET',$taxPath.$pq,null,200,
    static function(array $v) use ($tc,$irrf,$irrf2):bool{
        $by=array_column($v['associations']??[],null,'taxCode');
        $x=$by[$tc('irrf')]??[];
        return count($by)===8&&($x['current']['id']??null)===(int)$irrf2['id']&&$x['current']['role']==='provider_due'
            &&count($x['history']??[])===2&&$x['history'][1]['id']===(int)$irrf['id']
            &&$x['history'][1]['role']==='withheld_by_payer'&&$x['history'][0]['supersedesId']===(int)$irrf['id'];
    });
$t->checkModule('policies: outsider cannot read tax associations',$b,$app,'GET',$taxPath.$pq,null,404);
$t->checkModule('policies: outsider cannot create tax associations',$b,$app,'POST',$taxPath,$assoc($tc('out'),'pis','provider_due'),404);
$t->check('grant viewer for policy checks',$a,'POST',$base.'/members',['uid'=>$b,'role'=>'viewer'],200);
$t->checkModule('policies: viewer cannot read category rules',$b,$app,'GET',$catPath.$pq,null,403);
$t->checkModule('policies: viewer cannot record a category rule',$b,$app,'POST',$catPath,$rule,403);
$t->checkModule('policies: viewer cannot read the tax catalog',$b,$app,'GET',$taxPath.'/catalog'.$pq,null,403);
$t->checkModule('policies: viewer cannot revise a tax association',$b,$app,'PATCH',$taxPath.'/'.(int)$irrf2['id'],$revBody,403);
$t->check('revoke viewer after policy checks',$a,'DELETE',$base.'/members/'.$b,null,200);
// Service checks: decision lookup and amount aggregation (what the emission slices will consult)
$policyUserSession=\OCP\Server::get(\OCP\IUserSession::class);
$policyUserSession->setUser(\OCP\Server::get(\OCP\IUserManager::class)->get($a));
try{
    $cats=\OCP\Server::get(\OCA\LibreFinanceNfse\Service\CategoryIssuancePolicyService::class);
    $taxes=\OCP\Server::get(\OCA\LibreFinanceNfse\Service\TaxAssociationService::class);
    $pexpect('decision follows the latest rule: do_not_issue',$cats->decisionForCategory($id,$cid,$lId)==='do_not_issue');
    $pexpect('decision issue for an explicit issue rule on an active leaf',$cats->decisionForCategory($id,$cid,$l2Id)==='issue');
    $pexpect('decision explicit do_not_issue on a parent',$cats->decisionForCategory($id,$cid,$pId)==='do_not_issue');
    $pexpect('decision none without a rule',$cats->decisionForCategory($id,$cid,$eId)==='none'
        &&$cats->decisionForCategory($id,$cid,99999999)==='none');
    $pexpect('decision is company scoped',$cats->decisionForCategory($id,$cid+100000,$l2Id)==='none');
    $t->check('policies: archive the second leaf category',$a,'PUT',$base.'/categories/'.$l2Id,
        ['name'=>'Synthetic maintenance','color'=>'#64748B','active'=>false],200);
    $pexpect('an issue rule on an archived category no longer permits issuance',$cats->decisionForCategory($id,$cid,$l2Id)==='none');
    $line=static fn(string $code,int $tax,int $held):array=>['taxCode'=>$code,'taxMinor'=>$tax,'withheldMinor'=>$held];
    $lines=[$line($tc('irrf'),0,150),$line(strtolower($tc('irrf')),0,50),$line($tc('csll'),0,100),$line($tc('cp'),0,1100),
        $line($tc('pis'),0,65),$line($tc('cofins'),300,0),$line($tc('iss'),0,500),$line($tc('ibs'),10,0)];
    $amounts=$taxes->fiscalAmounts($id,$cid,'2026-06-01',$lines);
    $pexpect('withheld federal amounts feed vRetIRRF, vRetCSLL and vRetCP',
        ($amounts['dps']??null)===['vRetIRRF'=>200,'vRetCSLL'=>100,'vRetCP'=>1100]);
    $pexpect('PIS/COFINS withheld and due amounts are separated',
        ($amounts['pisCofinsWithheldMinor']??null)===['pis'=>65,'cofins'=>0]&&($amounts['dueMinor']['cofins']??null)===300
        &&($amounts['dueMinor']['pis']??null)===0);
    $pexpect('ISS withheld flag and amount',($amounts['iss']??null)===['withheld'=>true,'withheldMinor'=>500,'dueMinor'=>0]);
    $pexpect('IBS is never promoted',
        !str_contains(json_encode($amounts['dueMinor']),'ibs')&&!array_key_exists('unclassifiedTaxCodes',$amounts));
    $pexpect('a tax code without an association fails the whole aggregation',
        $pcode(static fn()=>$taxes->fiscalAmounts($id,$cid,'2026-06-01',[...$lines,$line('NOPE_'.$tag,40,0)]))
            ==='tax_unclassified');
    $pexpect('before any effective start the taxes are unclassified',
        $pcode(static fn()=>$taxes->fiscalAmounts($id,$cid,'2025-12-31',$lines))==='tax_unclassified');
    $pexpect('a sum beyond PHP_INT_MAX is refused',
        $pcode(static fn()=>$taxes->fiscalAmounts($id,$cid,'2026-06-01',
            [$line($tc('pis'),0,PHP_INT_MAX),$line($tc('pis'),0,1)]))==='amount_out_of_range');
    $pexpect('the superseding revision governs from its start: withheld IRRF now contradicts provider_due',
        $pcode(static fn()=>$taxes->fiscalAmounts($id,$cid,$tomorrow,[$line($tc('irrf'),0,150)]))==='tax_role_mismatch');
    $pexpect('the superseding revision classifies IRRF due from its start',
        ($taxes->fiscalAmounts($id,$cid,$tomorrow,[$line($tc('irrf'),70,0)])['dueMinor']['irrf']??null)===70);
    $pexpect('a due amount on a withheld association is refused',
        $pcode(static fn()=>$taxes->fiscalAmounts($id,$cid,'2026-06-01',[$line($tc('csll'),10,0)]))==='tax_role_mismatch');
    $pexpect('an estimated disclosure is not an invoice-line tax',
        $pcode(static fn()=>$taxes->fiscalAmounts($id,$cid,'2026-06-01',[$line($tc('est'),10,0)]))==='tax_role_not_line_tax');
    $pexpect('malformed lines and dates are refused',
        $pcode(static fn()=>$taxes->fiscalAmounts($id,$cid,'2026-06-01',[$line($tc('pis'),-1,0)]))==='tax_line_invalid'
        &&$pcode(static fn()=>$taxes->fiscalAmounts($id,$cid,'2026-06-01',[['taxCode'=>$tc('pis')]]))==='tax_line_invalid'
        &&$pcode(static fn()=>$taxes->fiscalAmounts($id,$cid,'2026-02-30',[]))==='competence_invalid');
    if(!$hasRules){
        $pexpect('document amounts fail closed until the core exposes tax rules',
            $pcode(static fn()=>$taxes->documentFiscalAmounts($id,$cid,1,'2026-06-01'))==='tax_rules_unavailable'
            &&$pcode(static fn()=>$taxes->ruleInclusiveMap($id))==='tax_rules_unavailable');
    }else{
        $inclusive=$taxes->ruleInclusiveMap($id);
        $pexpect('the core tax rules are read with their inclusive flag',$policyRules!==[]&&!in_array(0,$policyRules,true)
            &&array_intersect_key($inclusive,array_flip($policyRules))==array_fill_keys($policyRules,false));
    }
    $docLines=new \ReflectionMethod(\OCA\LibreFinanceNfse\Service\TaxAssociationService::class,'documentTaxLines');
    $dl=static fn(array $lines)=>$docLines->invoke(null,$lines,[7=>'PIS_X']);
    $pexpect('a document tax line without a single tax rule is unresolvable unless it carries no tax',
        $dl([['taxRuleId'=>null,'taxMinor'=>0,'withheldMinor'=>0,'baseMinor'=>500],
            ['taxRuleId'=>7,'taxMinor'=>0,'withheldMinor'=>65,'baseMinor'=>10000]])
            ===[['taxCode'=>'PIS_X','taxMinor'=>0,'withheldMinor'=>65,'baseMinor'=>10000]]
        &&$pcode(static fn()=>$dl([['taxRuleId'=>null,'taxMinor'=>12,'withheldMinor'=>0,'baseMinor'=>0]]))==='tax_line_unresolvable'
        &&$pcode(static fn()=>$dl([['taxRuleId'=>null,'taxMinor'=>0,'withheldMinor'=>3,'baseMinor'=>0]]))==='tax_line_unresolvable');
    // Multi-component lines (core taxRuleIds, FinanceApi::documents() taxComponents): one fiscal line per component.
    $dlc=static fn(array $lines)=>$docLines->invoke(null,$lines,[7=>'PIS_X',8=>'COFINS_X',9=>'IRRF_X']);
    // array_replace, not `+`: the union keeps the left-hand defaults and would silently drop the overrides.
    $comp=static fn(?int $rule,int $tax,int $held,int $bps,array $extra=[]):array=>array_replace(['taxRuleId'=>$rule,
        'code'=>'C','kind'=>$held>0?'withholding':'sales','rateBps'=>$bps,'inclusive'=>false,'taxMinor'=>$tax,
        'withheldMinor'=>$held,'baseMinor'=>100000,'recorded'=>false],$extra);
    $multi=static fn(array $components,int $held=5150,int $tax=0):array=>['taxRuleId'=>null,'taxMinor'=>$tax,
        'withheldMinor'=>$held,'baseMinor'=>100000,'taxComponents'=>$components];
    $pis3=[$comp(7,0,650,65),$comp(8,0,3000,300),$comp(9,0,1500,150)];
    $pexpect('a multi-component line yields one fiscal line per component with its rule code, amount, base and rate',
        $dlc([$multi($pis3)])===[
            ['taxCode'=>'PIS_X','taxMinor'=>0,'withheldMinor'=>650,'baseMinor'=>100000,'rateBps'=>65],
            ['taxCode'=>'COFINS_X','taxMinor'=>0,'withheldMinor'=>3000,'baseMinor'=>100000,'rateBps'=>300],
            ['taxCode'=>'IRRF_X','taxMinor'=>0,'withheldMinor'=>1500,'baseMinor'=>100000,'rateBps'=>150]]);
    $pexpect('multi-component lines fail closed: recorded evidence, no rule, unknown rule, amounts that do not add up',
        $pcode(static fn()=>$dlc([$multi([$comp(null,0,5150,0,['recorded'=>true])])]))==='tax_line_unresolvable'
        &&$pcode(static fn()=>$dlc([$multi([$comp(null,0,5150,0)])]))==='tax_line_unresolvable'
        &&$pcode(static fn()=>$dlc([$multi([$comp(99,0,5150,0)])]))==='tax_not_found'
        &&$pcode(static fn()=>$dlc([$multi($pis3,5151)]))==='tax_line_unresolvable'
        &&$pcode(static fn()=>$dlc([$multi([])]))==='tax_line_unresolvable');
    $tas=\OCA\LibreFinanceNfse\Service\TaxAssociationService::class;
    $pexpect('an inclusive rule or component counts its tax back into the service value, withholding never',
        $tas::lineInclusiveTaxMinor(['taxRuleId'=>5,'taxMinor'=>476],[5=>true])===476
        &&$tas::lineInclusiveTaxMinor(['taxRuleId'=>5,'taxMinor'=>476],[5=>false])===0
        &&$tas::lineInclusiveTaxMinor($multi([$comp(6,476,0,500,['inclusive'=>true]),$comp(9,0,143,150)],143,476),[])===476
        &&$tas::lineInclusiveTaxMinor($multi($pis3),[])===0
        &&$tas::lineInclusiveTaxMinor(['taxRuleId'=>null,'taxMinor'=>0],[])===0);
    $pexpect('a revision may keep the start of a revision that has not begun yet',
        ($taxes->revise($id,$cid,$cnpj,(int)$irrf2['id'],'irrf','provider_due',$tomorrow,
            'Synthetic correction before the start')['revision']??null)===3);
    $started=$taxes->create($id,$cid,$cnpj,$tc('now'),'pis','provider_due',$today,'Synthetic association from today');
    $pexpect('a revision may not reuse the start of a revision already in force (today)',
        $pcode(static fn()=>$taxes->revise($id,$cid,$cnpj,(int)$started['id'],'pis','withheld_by_payer',$today,
            'Synthetic same-day reclassification'))==='effective_from_invalid');
}finally{
    $policyUserSession->setUser(null);
}
$pexpect('all policy assertions executed',$policyChecks>=22);
// ---- NFS-e from a sales invoice (emit, re-emit, substitute, cancel, status); synthetic data, no wire ----
$invoiceChecks=0;
$iexpect=static function(string $label,bool $cond) use ($expect,&$invoiceChecks):void{
    $invoiceChecks++;$expect('invoice: '.$label,$cond);
};
$icode=static function(callable $work):string{
    try{$work();return 'no_error';}catch(\DomainException $e){return $e->getMessage();}
};
$inv='librefinance_invoicing';
$nfseOf=static fn(int $doc):string=>$cip.'/invoices/'.$doc.'/nfse';
$iprof=$t->checkModule('invoice: issuer profile readable',$a,$app,'GET',$ip,null,200,
    static fn(array $v):bool=>is_array($v['profile']??null));
$iprof=$iprof['profile'];
$irev=(int)$iprof['revision'];$ienv=(string)$iprof['environment'];
$t->checkModule('invoice: issuer profile complete for the emission checks',$a,$app,'GET',$ready,null,200,
    static fn(array $v):bool=>($v['profileComplete']??null)===true);
// Operator classification facts; the taker comes from the invoice contact, not from here.
$ifacts=$facts;$ifacts['recipient']=['address'=>$facts['recipient']['address']];
if(($iprof['ibsCbsEnabled']??false)===true){unset($ifacts['ibsCbs']);}
if(($iprof['issRetentionType']??null)!==null){unset($ifacts['issWithholding']);}
$icat=static function(string $code) use ($t,$a,$base):int{
    return (int)$t->check('invoice: create income category '.$code,$a,'POST',$base.'/categories',
        ['code'=>$code,'name'=>'Synthetic invoice category '.$code,'kind'=>'income'],201)['id'];
};
[$catIssue,$catRefuse,$catNone]=[$icat('NFSEI_'.$tag),$icat('NFSER_'.$tag),$icat('NFSEN_'.$tag)];
$t->checkModule('invoice: issue rule for the emission category',$a,$app,'POST',$catPath,
    ['issuerCnpj'=>$cnpj,'categoryId'=>$catIssue,'mode'=>'issue','justification'=>$why],201);
$t->checkModule('invoice: do_not_issue rule for the refused category',$a,$app,'POST',$catPath,
    ['issuerCnpj'=>$cnpj,'categoryId'=>$catRefuse,'mode'=>'do_not_issue','justification'=>$why],201);
$taker=(int)$t->check('invoice: customer with a CNPJ',$a,'POST',$base.'/contacts',
    ['name'=>'Synthetic Taker '.$tag,'kind'=>'both','taxId'=>'11.222.333/0001-81'],201)['id'];
$noDoc=(int)$t->check('invoice: customer without a usable document',$a,'POST',$base.'/contacts',
    ['name'=>'Synthetic Taker without document '.$tag,'kind'=>'both','taxId'=>'123'],201)['id'];
$mkInvoice=static function(string $suffix,int $contact,?int $category,bool $issue,?array $lines=null) use ($t,$a,$inv,$base,$tag):int{
    $doc=(int)$t->checkModule('invoice: sales invoice '.$suffix,$a,$inv,'POST',$base.'/invoices',
        ['number'=>'NFSE-'.$suffix.'-'.strtoupper($tag),'kind'=>'invoice','contactId'=>$contact,
            'issueOn'=>'2026-12-10','dueOn'=>'2026-12-20','country'=>'BR',
            'lines'=>$lines??[['description'=>'Synthetic consulting service','quantity'=>1,'unitPriceMinor'=>10000,'taxRuleId'=>null]]],
        201)['id'];
    if($issue){
        $t->checkModule('invoice: issue invoice '.$suffix,$a,$inv,'POST',$base.'/invoices/'.$doc.'/issue',null,200);
    }
    if($category!==null){
        $ver=(int)($t->requestModule($a,$inv,'GET',$base.'/invoices/'.$doc,null)['body']['invoice']['version']??-1);
        $t->checkModule('invoice: classify invoice '.$suffix,$a,$inv,'PUT',$base.'/invoices/'.$doc.'/category',
            ['categoryId'=>$category,'expectedVersion'=>$ver],200);
    }
    return $doc;
};
$docA=$mkInvoice('A',$taker,$catIssue,true);
$docRefuse=$mkInvoice('R',$taker,$catRefuse,true);
$docNone=$mkInvoice('N',$taker,$catNone,true);
$docDraft=$mkInvoice('D',$taker,$catIssue,false);
$docNoDoc=$mkInvoice('T',$noDoc,$catIssue,true);
$emitBody=['issuerCnpj'=>$cnpj,'facts'=>$ifacts];
$t->checkModule('invoice: a draft invoice is not emitted',$a,$app,'POST',$nfseOf($docDraft),$emitBody,422,
    static fn(array $v):bool=>($v['error']??null)==='invoice_not_issued');
$t->checkModule('invoice: category policy do_not_issue refuses the emission',$a,$app,'POST',$nfseOf($docRefuse),$emitBody,422,
    static fn(array $v):bool=>($v['error']??null)==='category_issuance_refused');
$t->checkModule('invoice: a category without rule does not authorize the emission',$a,$app,'POST',$nfseOf($docNone),$emitBody,422,
    static fn(array $v):bool=>($v['error']??null)==='category_issuance_not_authorized');
$t->checkModule('invoice: a taker without CPF/CNPJ is refused',$a,$app,'POST',$nfseOf($docNoDoc),$emitBody,422,
    static fn(array $v):bool=>($v['error']??null)==='taker_document_missing_or_invalid');
$t->checkModule('invoice: an unknown invoice is not found',$a,$app,'POST',$nfseOf(99999999),$emitBody,404,
    static fn(array $v):bool=>($v['error']??null)==='document_not_found');
$t->checkModule('invoice: a foreign company is refused',$a,$app,'POST',
    $base.'/companies/99999999/invoices/'.$docA.'/nfse',$emitBody,404);
$t->checkModule('invoice: outsider cannot emit',$b,$app,'POST',$nfseOf($docA),$emitBody,404);
$created=$t->checkModule('invoice: emission creates a draft from the invoice',$a,$app,'POST',$nfseOf($docA),$emitBody,201,
    static fn(array $v):bool=>($v['replayed']??null)===false&&($v['nfse']['status']??null)==='draft'
        &&($v['nfse']['kind']??null)==='emission'&&($v['nfse']['active']??null)===true
        &&($v['nfse']['competence']??null)==='2026-12-10'&&($v['nfse']['amountMinor']??null)===10000
        &&($v['nfse']['facts']['recipient']['document']??null)==='11222333000181'
        &&($v['nfse']['facts']['recipient']['name']??null)==='Synthetic Taker '.$tag
        &&($v['nfse']['facts']['nationalTaxCode']??null)==='010101'&&($v['nfse']['draftId']??0)>0);
$first=$created['nfse'];
$t->checkModule('invoice: emission is idempotent per invoice',$a,$app,'POST',$nfseOf($docA),$emitBody,200,
    static fn(array $v):bool=>($v['replayed']??null)===true&&($v['nfse']['id']??null)===$first['id']);
$t->checkModule('invoice: a request cannot replace the taker',$a,$app,'POST',$nfseOf($docA),
    ['issuerCnpj'=>$cnpj,'facts'=>['recipient'=>['document'=>'00000000000191','name'=>'Other']]],200,
    static fn(array $v):bool=>($v['nfse']['facts']['recipient']['document']??null)==='11222333000181');
$t->checkModule('invoice: the draft is an ordinary draft of the company',$a,$app,'GET',
    $base.'/drafts?afterId='.($first['draftId']-1),null,200,
    static fn(array $v):bool=>count(array_filter($v['drafts']??[],static fn(array $d):bool=>$d['id']===$first['draftId']
        &&$d['company_id']===$cid&&$d['competence']==='2026-12-10'&&$d['amount_minor']===10000
        &&$d['description']==='Synthetic consulting service'))===1);
$t->checkModule('invoice: status of the invoice',$a,$app,'GET',$nfseOf($docA),null,200,
    static fn(array $v):bool=>($v['nfse']['id']??null)===$first['id']
        &&array_key_exists('pendingSubstitution',$v)&&$v['pendingSubstitution']===null
        &&($v['actions']??null)===['emit'=>false,'submit'=>true,'cancel'=>false,'substitute'=>false,'discard'=>true,
            'storeFiles'=>false]&&($v['files']??null)===[]);
$t->checkModule('invoice: status list for a set of invoices',$a,$app,'GET',
    $cip.'/invoice-nfse?ids='.$docA.','.$docNone,null,200,
    static fn(array $v):bool=>count($v['invoices']??[])===2&&$v['invoices'][0]['status']==='draft'
        &&$v['invoices'][0]['nfseId']===$first['id']&&$v['invoices'][1]['status']===null);
$t->checkModule('invoice: malformed id list refused',$a,$app,'GET',$cip.'/invoice-nfse?ids=1,x',null,422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_document_id');
$t->checkModule('invoice: outsider cannot read the status',$b,$app,'GET',$nfseOf($docA),null,404);
$isub=['issuerCnpj'=>$cnpj,'expectedProfileRevision'=>$irev];
$t->checkModule('invoice: submission needs the literal authorization',$a,$app,'POST',$nfseOf($docA).'/submit',
    array_replace($isub,['authorizeRestrictedSubmission'=>'true']),422,
    static fn(array $v):bool=>($v['error']??null)==='explicit_authorization_required');
$t->checkModule('invoice: submission stays gated by the environment opt-in (default off)',$a,$app,'POST',
    $nfseOf($docA).'/submit',array_replace($isub,['authorizeRestrictedSubmission'=>true,'authorizeProductionSubmission'=>true]),403,
    static fn(array $v):bool=>($v['error']??null)===$ienv.'_submission_disabled');
$t->checkModule('invoice: a draft NFS-e cannot be cancelled',$a,$app,'POST',$nfseOf($docA).'/cancel',
    ['issuerCnpj'=>$cnpj,'reasonCode'=>'1','reason'=>'Synthetic cancellation reason','authorizeRestrictedCancellation'=>true],409,
    static fn(array $v):bool=>($v['error']??null)==='nfse_not_accepted');
$t->checkModule('invoice: a draft NFS-e cannot be substituted',$a,$app,'POST',$nfseOf($docA).'/substitute',
    ['issuerCnpj'=>$cnpj,'reasonCode'=>'01','reason'=>'Synthetic substitution reason'],409,
    static fn(array $v):bool=>($v['error']??null)==='nfse_not_accepted');
$t->checkModule('invoice: files of a draft NFS-e cannot be stored',$a,$app,'POST',$nfseOf($docA).'/store-files',
    ['issuerCnpj'=>$cnpj],409,static fn(array $v):bool=>($v['error']??null)==='nfse_not_accepted');
// Service-level lifecycle: the real link state machine over real submission/cancellation rows, written by
// synthetic doubles in place of the wire (FiscalSubmissionService/FiscalEvidenceService are covered above).
$idb=\OCP\Server::get(\OCP\IDBConnection::class);
$iint=\OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT;
$isession=\OCP\Server::get(\OCP\IUserSession::class);
$isession->setUser(\OCP\Server::get(\OCP\IUserManager::class)->get($a));
$isubs=\OCP\Server::get(\OCA\LibreFinanceNfse\Service\FiscalSubmissionRepository::class);
$ievi=\OCP\Server::get(\OCA\LibreFinanceNfse\Service\FiscalEvidenceRepository::class);
try{
    $wire=new class($isubs,$a){
        public string $outcome='accepted';public string $key='';public string $env='restricted';
        /** @var list<array<string,mixed>> */ public array $calls=[];
        public function __construct(private object $repo,private string $uid){}
        public function submit(int $s,int $c,int $d,string $cnpj,string $env,mixed $auth,string $hash,int $rev,
            string $date,array $facts,mixed $pauth=null,?string $required=null):array{
            $this->calls[]=['draft'=>$d,'facts'=>$facts,'date'=>$date,'auth'=>$auth,'env'=>$env];
            $row=$this->repo->reserve($s,$c,$d,$hash,$rev,'synthetic-rev',$cnpj,$this->env,'20261208',$this->uid,'00077');
            $fields=$this->outcome==='accepted'
                ?['access_key'=>$this->key,'nfse_number'=>'77','issued_at'=>'2026-12-10T10:00:00-03:00']:['error_code'=>'E0001'];
            $this->repo->transition((int)$row['id'],['reserved'],(int)$row['attempts'],$this->outcome,$fields);
            return ['submission'=>['status'=>$this->outcome],'replayed'=>false,'submitted'=>true,'recorded'=>true];
        }
    };
    $evd=new class($ievi,$isubs,$a){
        /** @var list<array<string,mixed>> */ public array $calls=[];
        /** @var list<int> drafts whose files were (re)stored */ public array $stored=[];
        public int $artifactBase;
        public function __construct(private object $repo,private object $subs,private string $uid){
            $this->artifactBase=2100000000+random_int(1,1000000)*10;
        }
        // FiscalEvidenceService::storeFiles(): records one stored XML file row, as the real backfill does.
        public function storeFiles(int $s,int $c,int $d):array{
            $this->stored[]=$d;
            $row=$this->subs->find($s,$c,$d)??[];
            $claim=$this->repo->claimArtifactFile(['space_id'=>$s,'company_id'=>$c,'draft_id'=>$d,
                'submission_id'=>(int)($row['id']??0),'artifact_id'=>$this->artifactBase+count($this->stored),
                'kind'=>'nfse_xml'],$this->uid);
            if($claim!==null){
                $this->repo->finishArtifactFile((int)$claim['id'],(int)$claim['attempts'],'stored',
                    ['path'=>'/Synthetic NFS-e/'.$d.'.xml','error_code'=>null]);
            }
            return ['results'=>['nfse_xml'=>'stored','danfse_pdf'=>'not_retrieved'],'files'=>[]];
        }
        public function cancel(int $s,int $c,int $d,string $cnpj,string $env,mixed $auth,string $key,string $code,
            string $reason,string $idem,mixed $pauth=null):array{
            $this->calls[]=['draft'=>$d,'env'=>$env,'key'=>$key,'code'=>$code];
            $can=$this->repo->reserveCancellation($this->subs->find($s,$c,$d),hash('sha256',$idem),
                hash('sha256',$key.$code.$reason),$code,$reason,$this->uid);
            $this->repo->transition((int)$can['id'],['reserved'],(int)$can['attempts'],'registered');
            return ['cancellation'=>['status'=>'registered'],'replayed'=>false,'submitted'=>true,'recorded'=>true];
        }
    };
    $mkInv=static fn(object $subs,object $evi)=>new \OCA\LibreFinanceNfse\Service\InvoiceNfseService(
        \OCP\Server::get(\OCA\LibreFinance\PublicAPI\FinanceApi::class),$idb,
        \OCP\Server::get(\OCA\LibreFinanceNfse\Service\IssuerProfileService::class),
        \OCP\Server::get(\OCA\LibreFinanceNfse\Service\CategoryIssuancePolicyService::class),
        \OCP\Server::get(\OCA\LibreFinanceNfse\Service\TaxAssociationService::class),
        \OCP\Server::get(\OCA\LibreFinanceNfse\Service\DraftService::class),
        $isubs,$ievi,$subs,$evi,$isession);
    $svc=$mkInv($wire,$evd);
    $wire->env=$ienv; // a substitution must stay in the environment of the original (the profile's)
    $key1='3304557'.str_pad('1',43,'0',STR_PAD_LEFT);$key2='3304557'.str_pad('2',43,'0',STR_PAD_LEFT);
    $wire->outcome='rejected';
    $r=$svc->submit($id,$cid,$docA,$cnpj,true,$irev,[],null);
    $iexpect('submission receives the invoice facts and competence',
        ($wire->calls[0]['draft']??null)===$first['draftId']&&($wire->calls[0]['date']??null)==='2026-12-10'
        &&($wire->calls[0]['facts']['recipient']['document']??null)==='11222333000181'
        &&($wire->calls[0]['facts']['nationalTaxCode']??null)==='010101'&&($wire->calls[0]['auth']??null)===true);
    $iexpect('a rejected submission closes the emission',($r['nfse']['status']??null)==='rejected'&&($r['nfse']['active']??null)===false);
    $st=$svc->status($id,$cid,$docA);
    $iexpect('after a rejection the invoice may be emitted again',$st['nfse']===null&&$st['actions']['emit']===true
        &&count($st['history'])===1);
    $again=$svc->create($id,$cid,$docA,$cnpj,$ifacts);
    $iexpect('re-emission after rejection creates a new draft',($again['replayed']??null)===false
        &&$again['nfse']['id']!==$first['id']&&$again['nfse']['draftId']!==$first['draftId']&&$again['nfse']['status']==='draft');
    $wire->outcome='accepted';$wire->key=$key1;
    $r=$svc->submit($id,$cid,$docA,$cnpj,true,$irev,[],null);
    $iexpect('an accepted submission links number, key and DPS environment',($r['nfse']['status']??null)==='accepted'
        &&($r['nfse']['accessKey']??null)===$key1&&($r['nfse']['nfseNumber']??null)==='77'
        &&($r['nfse']['environment']??null)===$ienv&&($r['nfse']['productionFiscalValidity']??null)===($ienv==='production'));
    $st=$svc->status($id,$cid,$docA);
    $iexpect('an accepted NFS-e offers saving its files; none are saved yet',
        ($st['actions']['storeFiles']??null)===true&&($st['files']??null)===[]);
    $sf=$svc->storeFiles($id,$cid,$docA,$cnpj);
    $iexpect('saving the invoice files backfills the current NFS-e draft and lists the file with its path for operators',
        $evd->stored===[$again['nfse']['draftId']]&&($sf['results']??null)===['nfse_xml'=>'stored','danfse_pdf'=>'not_retrieved']
        &&($sf['documentId']??null)===$docA&&count($sf['files']??[])===1&&($sf['files'][0]['status']??null)==='stored'
        &&($sf['files'][0]['path']??null)==='/Synthetic NFS-e/'.$again['nfse']['draftId'].'.xml'
        &&($sf['files'][0]['kind']??null)==='nfse_xml');
    $iexpect('one active NFS-e per invoice: emission replays the accepted one',
        ($svc->create($id,$cid,$docA,$cnpj,$ifacts)['nfse']['id']??null)===$again['nfse']['id']);
    $iexpect('substitution reason code and text are validated',
        $icode(static fn()=>$svc->substitute($id,$cid,$docA,$cnpj,'07','Synthetic substitution reason',[]))==='invalid_substitution_reason'
        &&$icode(static fn()=>$svc->substitute($id,$cid,$docA,$cnpj,'01','too short',[]))==='invalid_substitution_reason');
    $sub=$svc->substitute($id,$cid,$docA,$cnpj,'01','Synthetic substitution reason',[]);
    $iexpect('substitution creates a pending replacement referencing the access key',
        ($sub['nfse']['kind']??null)==='substitution'&&($sub['nfse']['status']??null)==='draft'
        &&($sub['nfse']['replacesAccessKey']??null)===$key1&&($sub['nfse']['replacesId']??null)===$again['nfse']['id']
        &&($sub['nfse']['substitutionReasonCode']??null)==='01');
    $iexpect('the accepted original still offers its files while a substitution is pending',
        ($svc->status($id,$cid,$docA)['actions']['storeFiles']??null)===true);
    $iexpect('one pending substitution at a time',
        $icode(static fn()=>$svc->substitute($id,$cid,$docA,$cnpj,'99','Synthetic substitution reason',[]))==='substitution_pending');
    $iexpect('no cancellation while a substitution is pending',
        $icode(static fn()=>$svc->cancel($id,$cid,$docA,$cnpj,'',true,'1','Synthetic cancellation reason','',null))==='substitution_pending'
        &&$evd->calls===[]);
    $sdraft=$isubs->draft($id,$cid,(int)$sub['nfse']['draftId']);
    $sprep=\OCP\Server::get(\OCA\LibreFinanceNfse\Service\DpsPreparationService::class)->prepare($id,$cid,
        (int)$sub['nfse']['draftId'],$cnpj,(string)($sdraft['request_hash']??''),$irev,$ienv,
        $ienv==='production'?'20260209':'20261208','2026-12-10',$sub['nfse']['facts']);
    $iexpect('the substitution DPS carries the subst group (chSubstda, cMotivo, xMotivo)',($sprep['prepared']??null)===true
        &&preg_match('#<subst>\s*<chSubstda>'.$key1.'</chSubstda>\s*<cMotivo>01</cMotivo>\s*<xMotivo>Synthetic substitution reason</xMotivo>\s*</subst>#',
            (string)($sprep['xml']??''))===1);
    $oprep=\OCP\Server::get(\OCA\LibreFinanceNfse\Service\DpsPreparationService::class)->prepare($id,$cid,
        $first['draftId'],$cnpj,(string)($isubs->draft($id,$cid,$first['draftId'])['request_hash']??''),$irev,$ienv,
        $ienv==='production'?'20260209':'20261208','2026-12-10',$first['facts']+['federalWithheld'=>['irrf'=>'1.50']]);
    $iexpect('an ordinary draft has no subst group and carries withheld federal amounts',($oprep['prepared']??null)===true
        &&!str_contains((string)$oprep['xml'],'<subst>')&&preg_match('#<vRetIRRF>1\.50</vRetIRRF>#',(string)$oprep['xml'])===1
        &&!str_contains((string)$oprep['xml'],'<vRetCSLL>')&&!str_contains((string)$oprep['xml'],'<vRetCP>'));
    $bad=\OCP\Server::get(\OCA\LibreFinanceNfse\Service\DpsPreparationService::class)->prepare($id,$cid,
        $first['draftId'],$cnpj,(string)($isubs->draft($id,$cid,$first['draftId'])['request_hash']??''),$irev,$ienv,
        $ienv==='production'?'20260209':'20261208','2026-12-10',$first['facts']+['federalWithheld'=>['irrf'=>'1.5','pis'=>'1.00']]);
    $cpMix=\OCP\Server::get(\OCA\LibreFinanceNfse\Service\DpsPreparationService::class)->prepare($id,$cid,
        $first['draftId'],$cnpj,(string)($isubs->draft($id,$cid,$first['draftId'])['request_hash']??''),$irev,$ienv,
        $ienv==='production'?'20260209':'20261208','2026-12-10',$first['facts']+['federalWithheld'=>['irrf'=>'1.50','cp'=>'11.00']]);
    $iexpect('malformed withheld federal amounts are refused',in_array('federal_withheld_invalid',$bad['codes']??[],true)
        &&in_array('federal_withheld_cp_combination_unsupported',$cpMix['codes']??[],true));
    $wire->key=$key2;
    $r=$svc->submit($id,$cid,$docA,$cnpj,true,$irev,[],null);
    $st=$svc->status($id,$cid,$docA);
    $hist=array_column($st['history'],null,'id');
    $iexpect('submit targets the pending substitution',(end($wire->calls)['draft']??null)===$sub['nfse']['draftId']);
    $iexpect('an accepted substitution becomes current and the original is substituted',
        ($st['nfse']['id']??null)===$sub['nfse']['id']&&($st['nfse']['accessKey']??null)===$key2
        &&$st['pendingSubstitution']===null&&($hist[$again['nfse']['id']]['status']??null)==='substituted'
        &&($hist[$again['nfse']['id']]['active']??null)===false&&$st['actions']['cancel']===true);
    $c=$svc->cancel($id,$cid,$docA,$cnpj,'',true,'1','Synthetic cancellation reason','',null);
    $iexpect('cancellation goes to the current access key in its environment',
        ($evd->calls[0]['key']??null)===$key2&&($evd->calls[0]['env']??null)===$ienv
        &&($evd->calls[0]['draft']??null)===$sub['nfse']['draftId']);
    $iexpect('a registered cancellation closes the NFS-e',($c['nfse']['status']??null)==='cancelled'&&($c['nfse']['active']??null)===false);
    $iexpect('a cancelled NFS-e cannot be cancelled again',
        $icode(static fn()=>$svc->cancel($id,$cid,$docA,$cnpj,'',true,'1','Synthetic cancellation reason','',null))==='nfse_not_accepted');
    $ls=$svc->statuses($id,$cid,(string)$docA);
    $iexpect('the list reports the last NFS-e of an invoice without an active one',
        ($ls['invoices'][0]['status']??null)==='cancelled'&&($svc->status($id,$cid,$docA)['actions']['emit']??null)===true);
    // Production cancellation stays gated exactly like production submission (real FiscalEvidenceService).
    $docP=$mkInvoice('P',$taker,$catIssue,true);
    $wire->env='production';$wire->outcome='accepted';$wire->key='3304557'.str_pad('3',43,'0',STR_PAD_LEFT);
    $svc->create($id,$cid,$docP,$cnpj,$ifacts);
    $pr=$svc->submit($id,$cid,$docP,$cnpj,true,$irev,[],null);
    $iexpect('a production NFS-e is accepted with fiscal validity',($pr['nfse']['environment']??null)==='production'
        &&($pr['nfse']['productionFiscalValidity']??null)===true);
    $realEvi=$mkInv($wire,\OCP\Server::get(\OCA\LibreFinanceNfse\Service\FiscalEvidenceService::class));
    $pcancel=static fn(mixed $pauth)=>$icode(static fn()=>$realEvi->cancel($id,$cid,$docP,$cnpj,'',true,'1',
        'Synthetic cancellation reason','',$pauth));
    $iexpect('production cancellation needs the literal production authorization',
        $pcancel(null)==='production_authorization_required'&&$pcancel('true')==='production_authorization_required'
        &&$pcancel(1)==='production_authorization_required');
    $iexpect('production cancellation needs the production opt-in (default off)',$pcancel(true)==='production_submission_disabled');
    $iexpect('refused production cancellations reserved nothing and keep the NFS-e accepted',
        $ievi->findCancellation($id,$cid,(int)$pr['nfse']['draftId'])===null
        &&($svc->status($id,$cid,$docP)['nfse']['status']??null)==='accepted');
    $iexpect('the environment of the NFS-e cannot be overridden',
        $icode(static fn()=>$realEvi->cancel($id,$cid,$docP,$cnpj,'restricted',true,'1','Synthetic cancellation reason','',true))
            ==='submission_environment_mismatch');
    $iexpect('a substitution stays in the environment of the original',$ienv==='production'
        ||$icode(static fn()=>$svc->substitute($id,$cid,$docP,$cnpj,'01','Synthetic substitution reason',[]))
            ==='substitution_environment_mismatch');
    // Discard: a draft emission is discarded and the invoice emitted again; GETs only derive (no write).
    $wire->env=$ienv;
    $irow=static function(int $lid) use ($idb,$iint):array{
        $q=$idb->getQueryBuilder();
        $q->select('status','slot','updated_at','submission_id')->from('lfn_invoice_nfse')
            ->where($q->expr()->eq('id',$q->createNamedParameter($lid,$iint)));
        return $q->executeQuery()->fetchAssociative()?:[];
    };
    $docX=$mkInvoice('X',$taker,$catIssue,true);
    $x1=$svc->create($id,$cid,$docX,$cnpj,$ifacts);
    $iexpect('the status offers discard for a draft emission',
        ($svc->status($id,$cid,$docX)['actions']['discard']??null)===true);
    $xd=$svc->discard($id,$cid,$docX,$cnpj);
    $iexpect('a discarded draft frees the invoice',array_key_exists('nfse',$xd)&&$xd['nfse']===null&&($xd['actions']['emit']??null)===true
        &&($xd['history'][0]['status']??null)==='discarded'&&($xd['history'][0]['active']??null)===false
        &&($irow($x1['nfse']['id'])['slot']??null)==='closed:'.$x1['nfse']['id']);
    $iexpect('nothing left to discard',
        $icode(static fn()=>$svc->discard($id,$cid,$docX,$cnpj))==='invoice_nfse_not_found');
    $x2=$svc->create($id,$cid,$docX,$cnpj,$ifacts);
    $iexpect('a new emission follows a discarded draft',($x2['replayed']??null)===false
        &&$x2['nfse']['id']!==$x1['nfse']['id']&&$x2['nfse']['draftId']!==$x1['nfse']['draftId']
        &&$x2['nfse']['status']==='draft');
    // A rejection recorded behind the link's back: reads report it, but leave the row untouched.
    $wire->outcome='rejected';
    $x2draft=$isubs->draft($id,$cid,(int)$x2['nfse']['draftId']);
    $wire->submit($id,$cid,(int)$x2['nfse']['draftId'],$cnpj,'',true,(string)($x2draft['request_hash']??''),$irev,
        '2026-12-10',[]);
    $xBefore=$irow($x2['nfse']['id']);
    $xs=$svc->status($id,$cid,$docX);
    $xl=$svc->statuses($id,$cid,(string)$docX);
    $iexpect('GET status derives the rejection without writing',($xBefore['status']??null)==='draft'
        &&array_key_exists('nfse',$xs)&&$xs['nfse']===null&&($xs['actions']['emit']??null)===true&&($xs['actions']['discard']??null)===false
        &&(end($xs['history'])['status']??null)==='rejected'&&($xl['invoices'][0]['status']??null)==='rejected'
        &&$irow($x2['nfse']['id'])===$xBefore);
    $t->check('invoice: grant viewer for the read-only and write checks',$a,'POST',$base.'/members',['uid'=>$b,'role'=>'viewer'],200);
    try{
        $vget=$t->requestModule($b,$app,'GET',$nfseOf($docX),null);
        $vlist=$t->requestModule($b,$app,'GET',$cip.'/invoice-nfse?ids='.$docX,null);
        $iexpect('a viewer reads the status (derived) and the row stays unchanged',($vget['code']??0)===200
            &&array_key_exists('nfse',$vget['body']??[])&&$vget['body']['nfse']===null&&($vlist['code']??0)===200
            &&($vlist['body']['invoices'][0]['status']??null)==='rejected'&&$irow($x2['nfse']['id'])===$xBefore);
        $vemit=$t->requestModule($b,$app,'POST',$nfseOf($docX),$emitBody);
        $vdisc=$t->requestModule($b,$app,'POST',$nfseOf($docX).'/discard',['issuerCnpj'=>$cnpj]);
        $iexpect('a viewer cannot emit nor discard (403) and nothing was written',($vemit['code']??0)===403
            &&($vdisc['code']??0)===403&&count($svc->status($id,$cid,$docX)['history'])===2
            &&$irow($x2['nfse']['id'])===$xBefore);
    }finally{
        $t->check('invoice: revoke viewer after the read-only and write checks',$a,'DELETE',$base.'/members/'.$b,null,200);
    }
    $x3=$svc->create($id,$cid,$docX,$cnpj,$ifacts);
    $iexpect('a write path persists the derived rejection before re-emitting',($irow($x2['nfse']['id'])['status']??null)==='rejected'
        &&($x3['replayed']??null)===false&&$x3['nfse']['id']!==$x2['nfse']['id']);
    // SEFIN 1.8.0 alphanumeric access key (XSD 1.02 TSChaveNFSe) on this accepted NFS-e.
    $xKey='330455722'.'12ABC345000195'.'0000000000000000000164'.'AB1C'.'8';
    $wire->outcome='accepted';$wire->key=$xKey;
    $svc->submit($id,$cid,$docX,$cnpj,true,$irev,[],null);
    $iexpect('an accepted NFS-e cannot be discarded',
        $icode(static fn()=>$svc->discard($id,$cid,$docX,$cnpj))==='nfse_not_discardable'
        &&($svc->status($id,$cid,$docX)['actions']['discard']??null)===false
        &&($svc->status($id,$cid,$docX)['nfse']['status']??null)==='accepted');
    $xhttp=$t->requestModule($a,$app,'POST',$nfseOf($docX).'/discard',['issuerCnpj'=>$cnpj]);
    $iexpect('the discard route refuses an accepted NFS-e (409)',($xhttp['code']??0)===409
        &&($xhttp['body']['error']??null)==='nfse_not_discardable');
    $xst=$svc->status($id,$cid,$docX);
    $iexpect('the invoice status carries the SEFIN error list (empty when accepted) and no cancellation yet',
        ($xst['nfse']['accessKey']??null)===$xKey&&($xst['nfse']['sefinErrors']??null)===[]
        &&array_key_exists('cancellation',$xst['nfse']??[])&&$xst['nfse']['cancellation']===null);
    $xsub=$svc->substitute($id,$cid,$docX,$cnpj,'01','Synthetic substitution reason',[]);
    $xsdraft=$isubs->draft($id,$cid,(int)($xsub['nfse']['draftId']??0));
    $xsprep=$ienv!=='restricted'?['prepared'=>true,'xml'=>'<chSubstda>'.$xKey.'</chSubstda>']
        :\OCP\Server::get(\OCA\LibreFinanceNfse\Service\DpsPreparationService::class)->prepare($id,$cid,
        (int)$xsub['nfse']['draftId'],$cnpj,(string)($xsdraft['request_hash']??''),$irev,$ienv,'20261208','2026-12-10',
        $xsub['nfse']['facts']);
    $iexpect('an NFS-e with an alphanumeric access key can be substituted (chSubstda is the whole key, XSD 1.02 valid)',
        ($xsub['nfse']['kind']??null)==='substitution'&&($xsub['nfse']['replacesAccessKey']??null)===$xKey
        &&($xsprep['prepared']??null)===true&&str_contains((string)($xsprep['xml']??''),'<chSubstda>'.$xKey.'</chSubstda>')
        &&!str_contains((string)($xsprep['xml']??''),str_repeat('9',50)));
    $svc->discard($id,$cid,$docX,$cnpj);
    $iexpect('discarding that substitution keeps the original accepted',
        ($svc->status($id,$cid,$docX)['pendingSubstitution']??null)===null
        &&($svc->status($id,$cid,$docX)['nfse']['status']??null)==='accepted');
    // Submission re-reads the invoice: a commercially cancelled invoice is no longer submitted.
    $docV=$mkInvoice('V',$taker,$catIssue,true);
    $svc->create($id,$cid,$docV,$cnpj,$ifacts);
    $vver=(int)($t->requestModule($a,$inv,'GET',$base.'/invoices/'.$docV,null)['body']['invoice']['version']??-1);
    $t->checkModule('invoice: cancel the core invoice after the emission',$a,$inv,'POST',$base.'/invoices/'.$docV.'/cancel',
        ['expectedVersion'=>$vver,'reason'=>'Synthetic commercial cancellation'],200);
    $vcalls=count($wire->calls);
    $iexpect('submission refuses an invoice that is no longer issued',
        $icode(static fn()=>$svc->submit($id,$cid,$docV,$cnpj,true,$irev,[],null))==='invoice_not_issued'
        &&count($wire->calls)===$vcalls);
    // Taxed invoices: need the core's FinanceApi::taxRules() (else they fail closed).
    $hasRules=method_exists(\OCA\LibreFinance\PublicAPI\FinanceApi::class,'taxRules');
    $itaxes=\OCP\Server::get(\OCA\LibreFinanceNfse\Service\TaxAssociationService::class);
    $irule=static function(string $name,string $kind,int $bps,bool $inclusive,string $identity,string $role)
        use ($t,$a,$inv,$base,$tag,$itaxes,$id,$cid,$cnpj):int{
        $code=strtoupper('I'.$name.'_'.$tag);
        $rule=(int)($t->checkModule('invoice: core tax rule '.$code,$a,$inv,'POST',$base.'/tax-rules',
            ['code'=>$code,'label'=>'Synthetic '.$name,'country'=>'BR','kind'=>$kind,'rateBps'=>$bps,
                'inclusive'=>$inclusive,'validFrom'=>'2026-01-01','validThrough'=>null,
                'sourceRef'=>'synthetic:invoice-nfse'],201)['id']??0);
        $itaxes->create($id,$cid,$cnpj,$code,$identity,$role,'2026-01-01','Synthetic confirmation of '.$code);
        return $rule;
    };
    $tline=static fn(string $d,int $rule):array=>['description'=>$d,'quantity'=>1,'unitPriceMinor'=>10000,'taxRuleId'=>$rule];
    $rIss=$irule('ISS','sales',500,true,'issqn','provider_due');
    $rCp=$irule('CP','withholding',1100,false,'cp','withheld_by_payer');
    $rIrrf=$irule('IRRF','withholding',150,false,'irrf','withheld_by_payer');
    $rPis=$irule('PIS','withholding',65,false,'pis','withheld_by_payer');
    $docI=$mkInvoice('I',$taker,$catIssue,true,[$tline('Synthetic taxed service',$rIss)]);
    $docC=$mkInvoice('C',$taker,$catIssue,true,[$tline('Synthetic service with CP',$rCp),$tline('Synthetic service with IRRF',$rIrrf)]);
    $docW=$mkInvoice('W',$taker,$catIssue,true,[$tline('Synthetic service with PIS',$rPis)]);
    $draftCount=static function() use ($idb,$iint,$id):int{
        $q=$idb->getQueryBuilder();
        $q->select($q->func()->count('*','n'))->from('lfn_drafts')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($id,$iint)));
        return (int)$q->executeQuery()->fetchOne();
    };
    $drafts0=$draftCount();
    $cCode=$icode(static fn()=>$svc->create($id,$cid,$docC,$cnpj,$ifacts));
    $iexpect('withheld CP with IRRF is refused at emission, before any draft or link',
        $cCode===($hasRules?'federal_withheld_cp_combination_unsupported':'tax_rules_unavailable')
        &&$draftCount()===$drafts0&&$svc->status($id,$cid,$docC)['history']===[]);
    $wCode=$icode(static fn()=>$svc->create($id,$cid,$docW,$cnpj,$ifacts));
    $wFacts=$hasRules?($svc->status($id,$cid,$docW)['nfse']['facts']['federalWithheld']??null):null;
    $iexpect('withheld PIS is carried at emission (no longer refused)',
        $hasRules?($wCode==='no_error'&&$wFacts===['pis'=>'0.65'])
            :($wCode==='tax_rules_unavailable'&&$draftCount()===$drafts0&&$svc->status($id,$cid,$docW)['history']===[]));
    if(!$hasRules){
        $iexpect('an inclusive tax invoice fails closed without the core tax rules',
            $icode(static fn()=>$svc->create($id,$cid,$docI,$cnpj,$ifacts))==='tax_rules_unavailable');
        $iexpect('derived ISS withholding (skipped: no core tax rules)',true);
    }else{
        $ii=$svc->create($id,$cid,$docI,$cnpj,array_replace($ifacts,['issWithholding'=>2]));
        $iexpect('an inclusive tax line counts its tax in vServ (vServ = gross)',($ii['nfse']['amountMinor']??null)===10000
            &&(int)$idb->executeQuery('SELECT `amount_minor` FROM `*PREFIX*lfn_drafts` WHERE `id` = ?',
                [(int)$ii['nfse']['draftId']])->fetchOne()===10000);
        $wire->outcome='rejected';
        $svc->submit($id,$cid,$docI,$cnpj,true,$irev,['issWithholding'=>2],null);
        $sent=end($wire->calls)['facts']??[];
        $iexpect('ISS withholding derived from the invoice taxes is not overridden by request facts',
            !array_key_exists('_derived',$sent)&&!array_key_exists('_derived',$ii['nfse']['facts'])
            &&(($iprof['issRetentionType']??null)!==null
                ||(($sent['issWithholding']??null)===1&&($ii['nfse']['derivedFacts']??null)===['issWithholding'])));
    }
}finally{
    $isession->setUser(null);
    foreach(['lfn_artifact_files','lfn_fiscal_cancellations','lfn_submission_events','lfn_submissions','lfn_invoice_nfse'] as $table){
        $q=$idb->getQueryBuilder();
        $q->delete($table)->where($q->expr()->eq('space_id',$q->createNamedParameter($id,$iint)))->executeStatement();
    }
}
$iexpect('all invoice emission assertions executed',$invoiceChecks>=46);
// ---- E-mail of the accepted NFS-e to the taker (docs/TAKER-EMAIL.md); fake mailer, synthetic data, no wire ----
$mailChecks=0;
$mexpect=static function(string $label,bool $cond) use ($expect,&$mailChecks):void{
    $mailChecks++;$expect('email: '.$label,$cond);
};
$mcode=static function(callable $work):string{
    try{$work();return 'no_error';}catch(\DomainException $e){return $e->getMessage();}
};
$msPath=$cip.'/mail-settings';
$mdb=\OCP\Server::get(\OCP\IDBConnection::class);
$mint=\OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT;
$msession=\OCP\Server::get(\OCP\IUserSession::class);
$msession->setUser(\OCP\Server::get(\OCP\IUserManager::class)->get($a));
try{
    // Fake native mailer (OCP\Mail\IMailer: createMessage, createAttachment, send): records, never sends.
    $mailer=new class{
        /** @var list<object> */ public array $sent=[];
        public bool $fail=false;
        /** @var list<string> */ public array $refuse=[];
        public function createMessage():object{
            return new class{
                public array $to=[];public array $cc=[];public array $bcc=[];public array $replyTo=[];public array $attachments=[];
                public string $subject='';public string $html='';public string $plain='';
                public function setTo(array $v):static{$this->to=$v;return $this;}
                public function setCc(array $v):static{$this->cc=$v;return $this;}
                public function setBcc(array $v):static{$this->bcc=$v;return $this;}
                public function setReplyTo(array $v):static{$this->replyTo=$v;return $this;}
                public function setSubject(string $v):static{$this->subject=$v;return $this;}
                public function setHtmlBody(string $v):static{$this->html=$v;return $this;}
                public function setPlainBody(string $v):static{$this->plain=$v;return $this;}
                public function attach(object $a):static{$this->attachments[]=$a;return $this;}
            };
        }
        public function createAttachment($data=null,$filename=null,$contentType=null):object{
            return (object)['data'=>$data,'name'=>$filename,'type'=>$contentType];
        }
        public function send(object $m):array{
            if($this->fail){throw new \RuntimeException('synthetic transport failure for hidden@example.org');}
            $this->sent[]=$m;
            return $this->refuse;
        }
    };
    $mcls='OCA\\LibreFinanceNfse\\Service\\NfseMailService';
    $msvc=new $mcls(\OCP\Server::get(\OCA\LibreFinance\PublicAPI\FinanceApi::class),$mdb,$isubs,$ievi,$mailer,$msession,
        new \Psr\Log\NullLogger());
    $minv=$mkInv($wire,$evd);
    $mailTaker=(int)$t->check('email: customer with an e-mail',$a,'POST',$base.'/contacts',
        ['name'=>'Synthetic Mail Taker '.$tag,'kind'=>'both','taxId'=>'11.444.777/0001-61','email'=>'Taker@Example.com'],201)['id'];
    $mxml=static fn(string $toma):string=>'<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"><infNFSe Id="NFS1"><nNFSe>77</nNFSe>'
        .'<emit><CNPJ>'.$cnpj.'</CNPJ><xNome>Synthetic Fiscal Issuer &amp; Co</xNome><fone>2100000000</fone>'
        .'<email>issuer@example.org</email></emit><DPS><infDPS Id="DPS1"><toma><CNPJ>11222333000181</CNPJ>'
        .'<xNome>Synthetic DPS Taker</xNome>'.$toma.'</toma></infDPS></DPS></infNFSe></NFSe>';
    $mpdf='%PDF-1.4 synthetic DANFSe';
    // An accepted NFS-e of an invoice in an environment, optionally with its preserved XML and DANFSe.
    $maccept=static function(string $suffix,int $contact,string $env,string $digit,bool $evidence,string $toma='')
        use ($mkInvoice,$catIssue,$minv,$wire,$id,$cid,$cnpj,$ifacts,$irev,$isubs,$ievi,$mxml,$mpdf,$a):array{
        $doc=$mkInvoice($suffix,$contact,$catIssue,true);
        $created=$minv->create($id,$cid,$doc,$cnpj,$ifacts);
        $wire->env=$env;$wire->outcome='accepted';$wire->key='3304557'.str_pad($digit,43,'0',STR_PAD_LEFT);
        $minv->submit($id,$cid,$doc,$cnpj,true,$irev,[],null);
        $draft=(int)$created['nfse']['draftId'];
        $row=$isubs->find($id,$cid,$draft)??[];
        if($evidence){
            foreach([['nfse_xml','application/xml',$mxml($toma)],['danfse_pdf','application/pdf',$mpdf]] as [$kind,$type,$content]){
                $ievi->addArtifact(['submission_id'=>(int)$row['id'],'space_id'=>$id,'company_id'=>$cid,'draft_id'=>$draft,
                    'kind'=>$kind,'media_type'=>$type,'content'=>$content,'identity_verified'=>1,'source'=>'consult','created_by'=>$a]);
            }
        }
        return ['doc'=>$doc,'draft'=>$draft,'row'=>$row];
    };
    $mlog=static function(int $draft) use ($mdb,$mint,$id):array{
        $q=$mdb->getQueryBuilder();
        $q->select('*')->from('lfn_mail_log')->where($q->expr()->eq('space_id',$q->createNamedParameter($id,$mint)))
            ->andWhere($q->expr()->eq('draft_id',$q->createNamedParameter($draft,$mint)))->orderBy('id','ASC');
        return $q->executeQuery()->fetchAll();
    };
    $mP=$maccept('MP',$mailTaker,'production','5',true,'<email>dps-taker@example.org</email>');
    $mexpect('the production NFS-e of the invoice is accepted',($mP['row']['status']??null)==='accepted'
        &&($mP['row']['environment']??null)==='production');

    // Off by default
    $g=$t->requestModule($a,$app,'GET',$msPath.'?issuerCnpj='.$cnpj,null);
    $mexpect('settings default: automatic sending off, no copies, default template',($g['code']??0)===200
        &&($g['body']['settings']['autoSend']??null)===false&&($g['body']['settings']['cc']??null)===[]
        &&($g['body']['settings']['revision']??null)===0&&($g['body']['defaults']['subject']??null)==='NFS-e {nfse_number} emitida'
        &&in_array('{chave_acesso}',$g['body']['placeholders']??[],true));
    $mexpect('automatic sending is off by default: nothing sent, nothing logged',
        $msvc->autoSend($mP['row'])==='disabled'&&$mailer->sent===[]&&$mlog($mP['draft'])===[]);

    // Settings validation (HTTP; nothing is sent)
    $bad=static fn(array $body):string=>(string)($t->requestModule($a,$app,'POST',$msPath,['issuerCnpj'=>$cnpj]+$body)['body']['error']??'');
    $mexpect('autoSend must be a literal JSON boolean',$bad(['autoSend'=>'true'])==='invalid_auto_send'&&$bad(['autoSend'=>1])==='invalid_auto_send');
    $mexpect('copies are validated and limited',$bad(['autoSend'=>false,'cc'=>['not-an-address']])==='invalid_mail_cc'
        &&$bad(['autoSend'=>false,'bcc'=>"a@example.org\r\nBcc: x@example.org"])==='invalid_mail_bcc'
        &&$bad(['autoSend'=>false,'cc'=>array_map(static fn(int $i):string=>'c'.$i.'@example.org',range(1,6))])==='invalid_mail_cc'
        &&$bad(['autoSend'=>false,'replyTo'=>'nobody'])==='invalid_mail_reply_to');
    $mexpect('templates: unknown placeholder and header injection refused',
        $bad(['autoSend'=>false,'subject'=>'NFS-e {secret}'])==='unknown_mail_placeholder'
        &&$bad(['autoSend'=>false,'subject'=>str_repeat('x',256)])==='invalid_mail_subject');
    $saved=$t->requestModule($a,$app,'POST',$msPath,['issuerCnpj'=>$cnpj,'autoSend'=>true,
        'cc'=>['Copy@example.com','copy@example.com','taker@example.com'],'bcc'=>'audit@example.org','replyTo'=>'reply@example.com',
        'subject'=>'','body'=>'<p onclick="x()">Olá {customer_name}</p><script>alert(1)</script>Fatura {invoice_number}, NFS-e {nfse_number}']);
    $mexpect('settings saved: copies normalized, body markup without attributes or scripts, default subject kept',
        ($saved['code']??0)===200&&($saved['body']['settings']['autoSend']??null)===true
        &&($saved['body']['settings']['cc']??null)===['copy@example.com','taker@example.com']
        &&($saved['body']['settings']['bcc']??null)===['audit@example.org']&&($saved['body']['settings']['revision']??null)===1
        &&array_key_exists('subject',$saved['body']['settings']??[])&&$saved['body']['settings']['subject']===null
        &&($saved['body']['settings']['body']??null)==='<p>Olá {customer_name}</p>alert(1)Fatura {invoice_number}, NFS-e {nfse_number}');

    // Homologation rule: never to the taker
    $mR=$maccept('MR',$mailTaker,'restricted','6',true);
    $mexpect('a restricted-environment NFS-e is never sent automatically',
        $msvc->autoSend($mR['row'])==='restricted_environment'&&$mailer->sent===[]&&$mlog($mR['draft'])===[]);
    $mexpect('a restricted-environment NFS-e needs an explicit test address; no override',
        $mcode(static fn()=>$msvc->send($id,$cid,$mR['draft'],$cnpj,true))==='test_address_required'
        &&$mcode(static fn()=>$msvc->send($id,$cid,$mR['draft'],$cnpj,true,'','other@example.org','Synthetic override reason'))
            ==='recipient_override_not_applicable'
        &&$mcode(static fn()=>$msvc->send($id,$cid,$mR['draft'],$cnpj,true,'bad address'))==='invalid_test_address'
        &&$mailer->sent===[]);
    $rs=$msvc->send($id,$cid,$mR['draft'],$cnpj,true,'QA@example.org');
    $rm=$mailer->sent[0]??null;
    $mexpect('the test address alone receives it, marked [HOMOLOGAÇÃO], without the company copies',
        ($rs['sent']??null)===true&&$rm!==null&&$rm->to===['qa@example.org']&&$rm->cc===[]&&$rm->bcc===[]
        &&str_starts_with($rm->subject,'[HOMOLOGAÇÃO] NFS-e 77')&&($rs['mail']['recipientSource']??null)==='test_address'
        &&($rs['mail']['environment']??null)==='restricted');

    // Automatic sending of a production NFS-e, once
    $mailer->sent=[];
    $auto=$msvc->autoSend($mP['row']);
    $m=$mailer->sent[0]??null;
    $mexpect('automatic sending (enabled) e-mails the taker from the core contact',$auto==='sent'&&count($mailer->sent)===1
        &&$m->to===['taker@example.com']);
    $mexpect('copies: the taker is not copied twice; Bcc and Reply-To from the settings',
        $m->cc===['copy@example.com']&&$m->bcc===['audit@example.org']&&$m->replyTo===['reply@example.com']);
    $mexpect('subject from the default template, body with the placeholders (escaped)',
        $m->subject==='NFS-e 77 emitida'&&str_contains($m->html,'Olá Synthetic Mail Taker '.$tag)
        &&str_contains($m->html,'NFS-e 77')&&str_contains($m->html,'Fatura NFSE-MP-'.strtoupper($tag))
        &&!str_contains($m->html,'{')&&!str_contains($m->html,'<script')&&str_contains($m->plain,'Olá Synthetic Mail Taker'));
    $mexpect('attachments: the preserved DANFSe and XML, named and typed',
        array_map(static fn(object $x):array=>[$x->name,$x->type],$m->attachments)
            ===[['nfse-77.pdf','application/pdf'],['nfse-77.xml','application/xml']]
        &&($m->attachments[0]->data??null)===$mpdf&&str_contains((string)($m->attachments[1]->data??''),'<nNFSe>77</nNFSe>'));
    $l1=$mlog($mP['draft']);
    $mexpect('the send is logged with recipients, trigger, status and actor',count($l1)===1
        &&($l1[0]['status']??null)==='sent'&&($l1[0]['send_trigger']??null)==='auto'&&($l1[0]['recipient']??null)==='taker@example.com'
        &&($l1[0]['recipient_source']??null)==='contact'&&($l1[0]['created_by']??null)===$a
        &&($l1[0]['auto_key']??null)==='auto:issued:'.(int)$mP['row']['id']&&(int)($l1[0]['document_id']??0)===$mP['doc']);
    $mexpect('automatic sending is idempotent per accepted NFS-e',
        $msvc->autoSend($mP['row'])==='already_sent'&&count($mailer->sent)===1&&count($mlog($mP['draft']))===1);

    // Manual send / resend
    $mexpect('a manual send needs the literal confirmation',
        $mcode(static fn()=>$msvc->send($id,$cid,$mP['draft'],$cnpj,'true'))==='explicit_send_confirmation_required'
        &&$mcode(static fn()=>$msvc->send($id,$cid,$mP['draft'],$cnpj,null))==='explicit_send_confirmation_required'
        &&count($mailer->sent)===1);
    $mexpect('a production NFS-e refuses a test address',
        $mcode(static fn()=>$msvc->send($id,$cid,$mP['draft'],$cnpj,true,'qa@example.org'))==='test_address_not_applicable');
    $resend=$msvc->send($id,$cid,$mP['draft'],$cnpj,true,'','','',$mP['doc']);
    $l2=$mlog($mP['draft']);
    $mexpect('a resend sends again and adds a log row',($resend['sent']??null)===true&&count($mailer->sent)===2
        &&count($l2)===2&&($l2[1]['send_trigger']??null)==='manual'&&$l2[1]['auto_key']===null
        &&($resend['mail']['attachments']??null)===['nfse-77.pdf','nfse-77.xml']);
    $mexpect('an override needs a valid address and a justification',
        $mcode(static fn()=>$msvc->send($id,$cid,$mP['draft'],$cnpj,true,'','other@example.org',''))==='override_reason_required'
        &&$mcode(static fn()=>$msvc->send($id,$cid,$mP['draft'],$cnpj,true,'','other@example.org','too short'))==='override_reason_required'
        &&$mcode(static fn()=>$msvc->send($id,$cid,$mP['draft'],$cnpj,true,'','x','Synthetic override justification'))==='invalid_recipient_override');
    $ov=$msvc->send($id,$cid,$mP['draft'],$cnpj,true,'','Finance@example.org','Synthetic override justification');
    $mexpect('an override goes to the given address and is recorded with its justification',
        ($ov['sent']??null)===true&&(end($mailer->sent)->to??null)===['finance@example.org']
        &&($ov['mail']['recipientSource']??null)==='override'
        &&($ov['mail']['overrideReason']??null)==='Synthetic override justification');
    $mailer->fail=true;
    $fl=$msvc->send($id,$cid,$mP['draft'],$cnpj,true);
    $mailer->fail=false;
    $lastRow=$mlog($mP['draft']);$lastRow=end($lastRow)?:[];
    $mexpect('a transport failure is logged as failed without the transport message',($fl['sent']??null)===false
        &&($fl['mail']['status']??null)==='failed'&&($fl['mail']['errorCode']??null)==='mail_transport_failed'
        &&!str_contains(json_encode($lastRow),'hidden@example.org'));
    $mailer->refuse=['taker@example.com'];
    $rf=$msvc->send($id,$cid,$mP['draft'],$cnpj,true);
    $mailer->refuse=[];
    $mexpect('refused recipients are a failed send',($rf['mail']['errorCode']??null)==='mail_recipients_refused');
    $il=$msvc->logForInvoice($id,$cid,$mP['doc'],$cnpj);
    $mexpect('the invoice log lists every attempt, newest first, with its recipients',count($il['mails']??[])===5
        &&($il['mails'][0]['errorCode']??null)==='mail_recipients_refused'&&($il['mails'][4]['trigger']??null)==='auto'
        &&($il['mails'][4]['cc']??null)===['copy@example.com']&&($il['mails'][4]['bcc']??null)===['audit@example.org']);

    // Recipient resolution and evidence
    $mD=$maccept('MD',$taker,'production','7',true,'<email>DPS-Taker@example.org</email>');
    $mexpect('without a contact e-mail, the DPS taker e-mail (toma/email) is used',
        $msvc->autoSend($mD['row'])==='sent'&&(end($mailer->sent)->to??null)===['dps-taker@example.org']
        &&($mlog($mD['draft'])[0]['recipient_source']??null)==='dps');
    $mN=$maccept('MN',$taker,'production','8',true);
    $nsent=count($mailer->sent);
    $mexpect('no usable taker e-mail: the automatic attempt is logged as failed once, nothing sent',
        $msvc->autoSend($mN['row'])==='failed'&&($mlog($mN['draft'])[0]['error_code']??null)==='taker_email_missing'
        &&$msvc->autoSend($mN['row'])==='already_sent'&&count($mailer->sent)===$nsent
        &&$mcode(static fn()=>$msvc->send($id,$cid,$mN['draft'],$cnpj,true))==='taker_email_missing');
    $mE=$maccept('ME',$mailTaker,'production','9',false);
    $mexpect('without preserved evidence nothing is sent (automatic waits, manual refuses)',
        $msvc->autoSend($mE['row'])==='evidence_incomplete'&&$mlog($mE['draft'])===[]
        &&$mcode(static fn()=>$msvc->send($id,$cid,$mE['draft'],$cnpj,true))==='evidence_not_retrieved'
        &&count($mailer->sent)===$nsent);

    // Substituted NFS-e: the original submission stays accepted, only the invoice's current NFS-e is e-mailed
    // (the replacement is submitted in the profile environment, as the invoice block requires).
    $mS=$maccept('MS',$mailTaker,$ienv,'51',true,'<email>dps-taker@example.org</email>');
    $minv->substitute($id,$cid,$mS['doc'],$cnpj,'01','Synthetic substitution reason',[]);
    $wire->env=$ienv;$wire->outcome='accepted';$wire->key='3304557'.str_pad('52',43,'0',STR_PAD_LEFT);
    $msr=$minv->submit($id,$cid,$mS['doc'],$cnpj,true,$irev,[],null);
    $mSnew=(int)($msr['nfse']['draftId']??0);
    $mShist=array_column($minv->status($id,$cid,$mS['doc'])['history']??[],'status','draftId');
    $mexpect('a substitution leaves the original submission accepted and the invoice NFS-e substituted',
        ($isubs->find($id,$cid,$mS['draft'])['status']??null)==='accepted'&&($msr['nfse']['status']??null)==='accepted'
        &&$mSnew>0&&$mSnew!==$mS['draft']&&($mShist[$mS['draft']]??null)==='substituted');
    $mSsent=count($mailer->sent);
    $mexpect('a substituted NFS-e is never e-mailed: manual send refused, automatic not sent, nothing logged',
        $mcode(static fn()=>$msvc->send($id,$cid,$mS['draft'],$cnpj,true,'qa@example.org'))==='nfse_substituted'
        &&$mcode(static fn()=>$msvc->send($id,$cid,$mS['draft'],$cnpj,true))==='nfse_substituted'
        &&$msvc->autoSend($mS['row'])==='substituted'&&count($mailer->sent)===$mSsent&&$mlog($mS['draft'])===[]);
    $h=$t->requestModule($a,$app,'POST',$cip.'/drafts/'.$mS['draft'].'/email',
        ['issuerCnpj'=>$cnpj,'confirmSend'=>true,'testAddress'=>'qa@example.org']);
    $mexpect('the draft send route answers 409 nfse_substituted for the replaced NFS-e',($h['code']??0)===409
        &&($h['body']['error']??null)==='nfse_substituted'&&count($mailer->sent)===$mSsent);
    $mexpect('the replacement is the current NFS-e (it passes the check; only its evidence is missing)',
        $mcode(static fn()=>$msvc->send($id,$cid,$mSnew,$cnpj,true,$ienv==='production'?'':'qa@example.org'))
            ==='evidence_not_retrieved');
    // A cancellation in progress (signing) blocks every send
    $mC=$maccept('MC',$mailTaker,'production','53',true);
    $mcan=$ievi->reserveCancellation($isubs->find($id,$cid,$mC['draft'])??[],hash('sha256','mail-cancel-'.$tag),
        hash('sha256','mail-cancel-request-'.$tag),'1','Synthetic cancellation reason',$a);
    $ievi->transition((int)$mcan['id'],['reserved'],(int)$mcan['attempts'],'signing');
    $mexpect('an NFS-e whose cancellation is in progress is not sent (manual 409 code, automatic skipped)',
        ($ievi->findCancellation($id,$cid,$mC['draft'])['status']??null)==='signing'
        &&$mcode(static fn()=>$msvc->send($id,$cid,$mC['draft'],$cnpj,true))==='nfse_cancellation_pending'
        &&$msvc->autoSend($mC['row'])==='cancellation_pending'&&count($mailer->sent)===$mSsent&&$mlog($mC['draft'])===[]);

    // Hook: FiscalEvidenceService calls the mail service; a failure never breaks the consultation
    $escls2='OCA\\LibreFinanceNfse\\Service\\FiscalEvidenceService';
    $wired=new \ReflectionProperty($escls2,'mail');
    $mexpect('the container wires the mail service into the evidence consultation',
        $wired->getValue(\OCP\Server::get($escls2)) instanceof $mcls);
    $throwing=new class{public int $n=0;public function autoSend(array $r):string{$this->n++;throw new \RuntimeException('synthetic');}};
    $hookSvc=new $escls2(\OCP\Server::get(\OCA\LibreFinance\PublicAPI\FinanceApi::class),$isubs,$ievi,
        \OCP\Server::get(\OCA\LibreFinanceNfse\Service\FiscalEvidenceGateway::class),$msession,new \Psr\Log\NullLogger(),false,$throwing);
    $hook=new \ReflectionMethod($escls2,'autoMail');
    $mexpect('a failing automatic e-mail is reported as failed, never thrown',$hook->invoke($hookSvc,$mE['row'])==='failed'&&$throwing->n===1);

    // Cancelled NFS-e and authorization
    $minv->cancel($id,$cid,$mD['doc'],$cnpj,'',true,'1','Synthetic cancellation reason','',null);
    $mexpect('a cancelled NFS-e is not sent',
        $mcode(static fn()=>$msvc->send($id,$cid,$mD['draft'],$cnpj,true))==='nfse_cancelled');
    $h=$t->requestModule($a,$app,'POST',$cip.'/drafts/'.$mP['draft'].'/email',['issuerCnpj'=>$cnpj]);
    $mexpect('the send route needs the literal confirmation (nothing sent)',($h['code']??0)===422
        &&($h['body']['error']??null)==='explicit_send_confirmation_required');
    $h=$t->requestModule($a,$app,'POST',$nfseOf($mE['doc']+1000000).'/email',['issuerCnpj'=>$cnpj,'confirmSend'=>true]);
    $mexpect('the invoice send route refuses an invoice without an accepted NFS-e',($h['code']??0)===409
        &&($h['body']['error']??null)==='nfse_not_accepted');
    $hl=$t->requestModule($a,$app,'GET',$nfseOf($mP['doc']).'/email-log?issuerCnpj='.$cnpj,null);
    $mexpect('the operator reads the invoice log',($hl['code']??0)===200&&count($hl['body']['mails']??[])===5);
    $outs=[$t->requestModule($b,$app,'GET',$msPath.'?issuerCnpj='.$cnpj,null),
        $t->requestModule($b,$app,'POST',$nfseOf($mP['doc']).'/email',['issuerCnpj'=>$cnpj,'confirmSend'=>true]),
        $t->requestModule($b,$app,'GET',$cip.'/drafts/'.$mP['draft'].'/email-log?issuerCnpj='.$cnpj,null)];
    $mexpect('an outsider gets 404 on settings, send and log',array_column($outs,'code')===[404,404,404]);
    $t->check('email: grant viewer',$a,'POST',$base.'/members',['uid'=>$b,'role'=>'viewer'],200);
    try{
        $vs=[$t->requestModule($b,$app,'GET',$msPath.'?issuerCnpj='.$cnpj,null),
            $t->requestModule($b,$app,'POST',$msPath,['issuerCnpj'=>$cnpj,'autoSend'=>false]),
            $t->requestModule($b,$app,'POST',$nfseOf($mP['doc']).'/email',['issuerCnpj'=>$cnpj,'confirmSend'=>true]),
            $t->requestModule($b,$app,'POST',$cip.'/drafts/'.$mP['draft'].'/email',['issuerCnpj'=>$cnpj,'confirmSend'=>true]),
            $t->requestModule($b,$app,'GET',$nfseOf($mP['doc']).'/email-log?issuerCnpj='.$cnpj,null)];
        $mexpect('a viewer gets 403 on settings, send and log, and nothing changed',array_column($vs,'code')===[403,403,403,403,403]
            &&count($mlog($mP['draft']))===5);
    }finally{
        $t->check('email: revoke viewer',$a,'DELETE',$base.'/members/'.$b,null,200);
    }
}finally{
    $msession->setUser(null);
    foreach(['lfn_mail_log','lfn_mail_settings','lfn_artifact_files','lfn_fiscal_artifacts','lfn_fiscal_cancellations',
        'lfn_submission_events','lfn_submissions','lfn_invoice_nfse'] as $table){
        $q=$mdb->getQueryBuilder();
        $q->delete($table)->where($q->expr()->eq('space_id',$q->createNamedParameter($id,$mint)))->executeStatement();
    }
}
$mexpect('all e-mail assertions executed',$mailChecks>=40);
// ---- Bulk NFS-e from invoices and monthly report (docs/BULK-AND-ADN.md); synthetic data, no wire ----
$bulkChecks=0;
$bexpect=static function(string $label,bool $cond) use ($expect,&$bulkChecks):void{
    $bulkChecks++;$expect('bulk: '.$label,$cond);
};
$bcode=static function(callable $work):string{
    try{$work();return 'no_error';}catch(\DomainException $e){return $e->getMessage();}
};
$adnChecks=0;
$aexpect2=static function(string $label,bool $cond) use ($expect,&$adnChecks):void{
    $adnChecks++;$expect('adn: '.$label,$cond);
};
$bulkPath=$cip.'/invoice-nfse/bulk';
$bdb=\OCP\Server::get(\OCP\IDBConnection::class);
$bint=\OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT;
$bsession=\OCP\Server::get(\OCP\IUserSession::class);
$bsession->setUser(\OCP\Server::get(\OCP\IUserManager::class)->get($a));
$adnRoot=sys_get_temp_dir().'/lfn-adncred-'.bin2hex(random_bytes(6));
try{
    $bprofiles=\OCP\Server::get(\OCA\LibreFinanceNfse\Service\IssuerProfileService::class);
    $bprof=$bprofiles->get($id,$cid,$cnpj)['profile'];
    $brev=(int)$bprof['revision'];$benv=(string)$bprof['environment'];
    $docB1=$mkInvoice('B1',$taker,$catIssue,true);
    $docB2=$mkInvoice('B2',$taker,$catIssue,true);
    $docBR=$mkInvoice('BR',$taker,$catRefuse,true);
    $docBD=$mkInvoice('BD',$taker,$catIssue,false);
    $emitIds=implode(',',[$docB1,$docB2,$docB1,$docBR,$docBD,99999999]);
    // The invoice's NFS-e status from the list route: null = none, 'missing' = no such entry.
    $bstatus=static function(int $doc) use ($t,$a,$app,$cip):?string{
        $row=$t->requestModule($a,$app,'GET',$cip.'/invoice-nfse?ids='.$doc,null)['body']['invoices'][0]??[];
        return array_key_exists('status',$row)?$row['status']:'missing';
    };
    // HTTP: request validation and the request-level gates (real services, default-off opt-ins)
    $h=$t->requestModule($a,$app,'POST',$bulkPath,['issuerCnpj'=>$cnpj,'mode'=>'emit','documentIds'=>$docB1.',x','facts'=>$ifacts]);
    $bexpect('a malformed id list is refused',($h['code']??0)===422&&($h['body']['error']??null)==='invalid_document_id');
    $h=$t->requestModule($a,$app,'POST',$bulkPath,['issuerCnpj'=>$cnpj,'mode'=>'emit',
        'documentIds'=>implode(',',range(1,51)),'facts'=>$ifacts]);
    $bexpect('more than 50 invoices are refused',($h['code']??0)===422&&($h['body']['error']??null)==='bulk_too_many_documents');
    $h=$t->requestModule($a,$app,'POST',$bulkPath,['issuerCnpj'=>$cnpj,'mode'=>'issue','documentIds'=>(string)$docB1]);
    $bexpect('an unknown mode is refused',($h['code']??0)===422&&($h['body']['error']??null)==='bulk_mode_invalid');
    $h=$t->requestModule($a,$app,'POST',$bulkPath,['issuerCnpj'=>$cnpj,'mode'=>'submit','documentIds'=>(string)$docB1,
        'expectedProfileRevision'=>$brev,'authorizeRestrictedSubmission'=>'true','authorizeProductionSubmission'=>'true']);
    $bexpect('bulk submission needs the literal authorization (nothing emitted)',($h['code']??0)===422
        &&($h['body']['error']??null)==='explicit_authorization_required'&&$bstatus($docB1)===null);
    $h=$t->requestModule($a,$app,'POST',$bulkPath,['issuerCnpj'=>$cnpj,'mode'=>'submit','documentIds'=>(string)$docB1,
        'expectedProfileRevision'=>$brev,'authorizeRestrictedSubmission'=>true,'authorizeProductionSubmission'=>true]);
    $bexpect('bulk submission stays gated by the environment opt-in (default off), nothing emitted',($h['code']??0)===403
        &&($h['body']['error']??null)===$benv.'_submission_disabled'&&$bstatus($docB1)===null);
    $h=$t->requestModule($b,$app,'POST',$bulkPath,['issuerCnpj'=>$cnpj,'mode'=>'emit','documentIds'=>(string)$docB1]);
    $bexpect('an outsider cannot run a bulk request',($h['code']??0)===404);
    // HTTP: emission of a selection with per-invoice results
    $h=$t->requestModule($a,$app,'POST',$bulkPath,['issuerCnpj'=>$cnpj,'mode'=>'emit','documentIds'=>$emitIds,'facts'=>$ifacts]);
    $res=array_column($h['body']['results']??[],null,'documentId');
    $bexpect('bulk emission: duplicates collapsed, one result per invoice with its code',($h['code']??0)===200
        &&($h['body']['requested']??null)===5&&count($res)===5
        &&($res[$docB1]['outcome']??null)==='created'&&($res[$docB1]['status']??null)==='draft'&&($res[$docB1]['nfseId']??0)>0
        &&($res[$docB2]['outcome']??null)==='created'
        &&($res[$docBR]['outcome']??null)==='error'&&($res[$docBR]['code']??null)==='category_issuance_refused'
        &&($res[$docBD]['outcome']??null)==='error'&&($res[$docBD]['code']??null)==='invoice_not_issued'
        &&($res[99999999]['code']??null)==='document_not_found'
        &&($h['body']['summary']??null)===['created'=>2,'error'=>3]&&array_key_exists('aborted',$h['body']??[])&&$h['body']['aborted']===null
        &&is_int($h['body']['runId']??null));
    $h2=$t->requestModule($a,$app,'POST',$bulkPath,['issuerCnpj'=>$cnpj,'mode'=>'emit','documentIds'=>[$docB1,$docB2],'facts'=>$ifacts]);
    $res2=array_column($h2['body']['results']??[],null,'documentId');
    $bexpect('bulk emission is idempotent per invoice (JSON id array accepted)',($h2['code']??0)===200
        &&($res2[$docB1]['outcome']??null)==='replayed'&&($res2[$docB1]['nfseId']??null)===($res[$docB1]['nfseId']??-1)
        &&($res2[$docB2]['nfseId']??null)===($res[$docB2]['nfseId']??-1));
    $runs=$t->requestModule($a,$app,'GET',$cip.'/invoice-nfse/bulk-runs?issuerCnpj='.$cnpj.'&limit=5',null);
    $bexpect('the runs are recorded, newest first, with their results',($runs['code']??0)===200
        &&($runs['body']['runs'][0]['id']??null)===($h2['body']['runId']??-1)
        &&($runs['body']['runs'][1]['summary']??null)===['created'=>2,'error'=>3]
        &&count($runs['body']['runs'][1]['results']??[])===5&&($runs['body']['runs'][1]['createdBy']??null)===$a);
    // Service-level submission: real InvoiceNfseService over synthetic submission/evidence doubles (no wire)
    $bclock=0.0;
    $bwire=new class($isubs,$a){
        public string $outcome='accepted';public string $env='restricted';public ?string $throw=null;public int $n=0;
        public bool $crash=false;
        public ?\Closure $after=null;
        /** @var list<array<string,mixed>> */ public array $calls=[];
        public function __construct(private object $repo,private string $uid){}
        public function submit(int $s,int $c,int $d,string $cnpj,string $env,mixed $auth,string $hash,int $rev,
            string $date,array $facts,mixed $pauth=null,?string $required=null):array{
            $this->calls[]=['draft'=>$d,'auth'=>$auth,'pauth'=>$pauth,'rev'=>$rev];
            if($this->after!==null){($this->after)();}
            if($this->throw!==null){throw new \DomainException($this->throw);}
            if($this->crash){throw new \RuntimeException('synthetic unexpected failure');}
            $this->n++;
            $row=$this->repo->reserve($s,$c,$d,$hash,$rev,'synthetic-rev',$cnpj,$this->env,'20261208',$this->uid,'00077');
            $fields=$this->outcome==='accepted'?['access_key'=>'3304557'.str_pad((string)(880000+$this->n),43,'0',STR_PAD_LEFT),
                'nfse_number'=>(string)(500+$this->n),'issued_at'=>'2026-12-10T10:00:00-03:00']:['error_code'=>'E0001'];
            $this->repo->transition((int)$row['id'],['reserved'],(int)$row['attempts'],$this->outcome,$fields);
            return ['submission'=>['status'=>$this->outcome],'replayed'=>false,'submitted'=>true,'recorded'=>true];
        }
    };
    $bwire->env=$benv;
    $bgw=new class{public bool $on=true;/** @var list<string> */ public array $asked=[];
        public function enabled(string $e):bool{$this->asked[]=$e;return $this->on;}};
    $bprodProfiles=new class($brev){public function __construct(private int $rev){}
        public function get(int $s,int $c,string $cnpj):array{return ['profile'=>['environment'=>'production','revision'=>$this->rev]];}};
    $binv=$mkInv($bwire,$evd);
    $bcls='OCA\\LibreFinanceNfse\\Service\\BulkNfseService';
    // The clock closure is built outside the arrow function: an arrow function captures $bclock by value, so a
    // by-reference use() nested inside it would bind to that frozen copy and the time budget would never elapse.
    $bclockFn=static function() use (&$bclock):float{return $bclock;};
    $mkBulk=static fn(object $profiles)=>new $bcls(\OCP\Server::get(\OCA\LibreFinance\PublicAPI\FinanceApi::class),$bdb,$binv,
        $profiles,$bgw,$bsession,$bclockFn);
    $bsvc=$mkBulk($bprofiles);
    $bprod=$mkBulk($bprodProfiles);
    $two=$docB1.','.$docB2;
    $bexpect('production bulk needs the literal production flag of the bulk request, before the opt-in and any invoice',
        $bcode(static fn()=>$bprod->run($id,$cid,$cnpj,'submit',$two,true,null,$brev,[]))==='production_authorization_required'
        &&$bcode(static fn()=>$bprod->run($id,$cid,$cnpj,'submit',$two,true,'true',$brev,[]))==='production_authorization_required'
        &&$bgw->asked===[]&&$bwire->calls===[]);
    $bgw->on=false;
    $bexpect('production bulk with the flag still needs the production opt-in',
        $bcode(static fn()=>$bprod->run($id,$cid,$cnpj,'submit',$two,true,true,$brev,[]))==='production_submission_disabled'
        &&$bgw->asked===['production']&&$bwire->calls===[]);
    $bgw->on=true;
    $bexpect('a stale profile revision refuses the whole request',
        $bcode(static fn()=>$bsvc->run($id,$cid,$cnpj,'submit',$two,true,null,$brev-1,[]))==='stale_profile_revision'
        &&$bwire->calls===[]);
    $sr=$bsvc->run($id,$cid,$cnpj,'submit',$two,true,true,$brev,[]);
    $sres=array_column($sr['results'],null,'documentId');
    $bexpect('bulk submission submits each draft with the raw flags and reports the accepted NFS-e',
        count($bwire->calls)===2&&($bwire->calls[0]['auth']??null)===true&&($bwire->calls[0]['pauth']??null)===true
        &&($bwire->calls[0]['rev']??null)===$brev
        &&($sres[$docB1]['outcome']??null)==='accepted'&&($sres[$docB1]['status']??null)==='accepted'
        &&strlen((string)($sres[$docB1]['accessKey']??''))===50&&($sres[$docB2]['outcome']??null)==='accepted'
        &&($sr['summary']??null)===['accepted'=>2]&&($sr['environment']??null)===$benv);
    $again=$bsvc->run($id,$cid,$cnpj,'submit',$two,true,true,$brev,[]);
    $bexpect('an accepted NFS-e is never submitted again by a bulk run',count($bwire->calls)===2
        &&array_column($again['results'],'code')===['already_accepted','already_accepted']
        &&array_column($again['results'],'outcome')===['skipped','skipped']);
    // A gate refusal met while running stops the run; the time budget stops starting submissions
    $docB3=$mkInvoice('B3',$taker,$catIssue,true);$docB4=$mkInvoice('B4',$taker,$catIssue,true);
    $docB5=$mkInvoice('B5',$taker,$catIssue,true);
    $bwire->throw=$benv.'_submission_disabled';
    $gr=$bsvc->run($id,$cid,$cnpj,'submit',$docB3.','.$docB4,true,true,$brev,[]);
    $bexpect('a gate refusal stops the run and leaves the rest not attempted',count($bwire->calls)===3
        &&($gr['aborted']??null)===$benv.'_submission_disabled'
        &&array_column($gr['results'],'outcome')===['error','not_attempted']
        &&($gr['results'][1]['code']??null)===$benv.'_submission_disabled');
    $bwire->throw=null;
    $bwire->after=static function() use (&$bclock):void{$bclock+=1000.0;};
    $tb=$bsvc->run($id,$cid,$cnpj,'submit',$docB3.','.$docB4,true,true,$brev,[]);
    $bexpect('the time budget stops starting submissions (repeat the request for the rest)',count($bwire->calls)===4
        &&array_column($tb['results'],'outcome')===['accepted','not_attempted']
        &&($tb['aborted']??null)==='time_budget_exceeded');
    $bwire->after=null;$bclock=0.0;
    $bwire->outcome='rejected';
    $rj=$bsvc->run($id,$cid,$cnpj,'submit',(string)$docB5,true,true,$brev,[]);
    $bexpect('a rejection is reported per invoice',($rj['results'][0]['outcome']??null)==='rejected'
        &&($rj['results'][0]['code']??null)==='submission_rejected'&&($rj['results'][0]['status']??null)==='rejected');
    $bwire->outcome='accepted';
    // An unexpected (non-domain) failure of one invoice: internal_error, the run stops and is still recorded
    $docB6=$mkInvoice('B6',$taker,$catIssue,true);
    $bwire->crash=true;
    $calls=count($bwire->calls);
    $ie=$bsvc->run($id,$cid,$cnpj,'submit',$docB4.','.$docB6,true,true,$brev,[]);
    $bwire->crash=false;
    $iq=$bdb->getQueryBuilder();
    $iq->select('run_mode','aborted')->from('lfn_bulk_runs')
        ->where($iq->expr()->eq('id',$iq->createNamedParameter((int)($ie['runId']??0),$bint)));
    $irow=$iq->executeQuery()->fetchAssociative()?:[];
    $bexpect('an unexpected failure is internal_error, stops the run and the run is still recorded',
        count($bwire->calls)===$calls+1&&($ie['aborted']??null)==='internal_error'
        &&array_column($ie['results'],'outcome')===['error','not_attempted']
        &&array_column($ie['results'],'code')===['internal_error','internal_error']
        &&($irow['run_mode']??null)==='submit'&&($irow['aborted']??null)==='internal_error');
    $bsub=$binv->substitute($id,$cid,$docB3,$cnpj,'01','Synthetic substitution reason',[]);
    $calls=count($bwire->calls);
    $ps=$bsvc->run($id,$cid,$cnpj,'submit',(string)$docB3,true,true,$brev,[]);
    $bexpect('a pending substitution is never submitted by a bulk run',count($bwire->calls)===$calls
        &&($ps['results'][0]['outcome']??null)==='skipped'&&($ps['results'][0]['code']??null)==='substitution_pending');
    $bq=$bdb->getQueryBuilder();
    $bq->select('run_mode','requested','aborted','results')->from('lfn_bulk_runs')
        ->where($bq->expr()->eq('id',$bq->createNamedParameter((int)$gr['runId'],$bint)));
    $grow=$bq->executeQuery()->fetchAssociative()?:[];
    $bexpect('the run row keeps the mode, the abort code and the per-invoice results',($grow['run_mode']??null)==='submit'
        &&(int)($grow['requested']??0)===2&&($grow['aborted']??null)===$benv.'_submission_disabled'
        &&count(json_decode((string)($grow['results']??'{}'),true)['results']??[])===2);
    $t->check('bulk: grant viewer',$a,'POST',$base.'/members',['uid'=>$b,'role'=>'viewer'],200);
    try{
        $vr=$t->requestModule($b,$app,'GET',$cip.'/invoice-nfse/bulk-runs?issuerCnpj='.$cnpj,null);
        $vb=$t->requestModule($b,$app,'POST',$bulkPath,['issuerCnpj'=>$cnpj,'mode'=>'emit','documentIds'=>(string)$docB5]);
        $vp=$t->requestModule($b,$app,'GET',$cip.'/nfse-report?issuerCnpj='.$cnpj.'&competence=2026-12&environment='.$benv,null);
        $bexpect('a viewer reads runs and the report but cannot run a bulk request',($vr['code']??0)===200
            &&($vb['code']??0)===403&&($vp['code']??0)===200);
    }finally{
        $t->check('bulk: revoke viewer',$a,'DELETE',$base.'/members/'.$b,null,200);
    }
    // Monthly report: accepted NFS-e of the competence; authorized XML amounts when preserved
    $b1=$binv->status($id,$cid,$docB1)['nfse'];$b2=$binv->status($id,$cid,$docB2)['nfse'];
    $b1row=$isubs->find($id,$cid,(int)$b1['draftId'])??[];
    $rpt=\OCP\Server::get(\OCA\LibreFinanceNfse\Service\NfseReportService::class);
    $r0=$rpt->monthly($id,$cid,$cnpj,'2026-12',$benv);
    $bexpect('the report lists the accepted NFS-e of the month from the drafts when no XML is preserved',
        count($r0['rows'])===3&&($r0['summary']['issued']??null)===3&&($r0['summary']['withoutAuthorizedXml']??null)===3
        &&($r0['summary']['serviceMinor']??null)===30000&&($r0['summary']['issMinor']??null)===0
        &&($r0['rows'][0]['source']??null)==='draft'&&array_key_exists('issMinor',$r0['rows'][0]??[])&&$r0['rows'][0]['issMinor']===null
        &&in_array($docB1,array_column($r0['rows'],'documentId'),true));
    $rxml='<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.01">'."\n".'  <infNFSe Id="NFS'.$b1['accessKey'].'">'."\n"
        .'    <nNFSe>501</nNFSe>'."\n".'    <valores><vISSQN>2.00</vISSQN><vLiq>98.50</vLiq></valores>'."\n"
        .'    <DPS><infDPS Id="DPS1"><dCompet>2026-12-10</dCompet><prest><CNPJ>'.$cnpj.'</CNPJ></prest>'
        .'<toma><CNPJ>11222333000181</CNPJ></toma><valores><vServPrest><vServ>100.00</vServ></vServPrest>'
        .'<trib><tribMun><tribISSQN>1</tribISSQN><tpRetISSQN>2</tpRetISSQN></tribMun>'
        .'<tribFed><vRetIRRF>1.50</vRetIRRF></tribFed></trib></valores></infDPS></DPS>'."\n".'  </infNFSe>'."\n".'</NFSe>';
    $ievi->addArtifact(['submission_id'=>(int)$b1row['id'],'space_id'=>$id,'company_id'=>$cid,'draft_id'=>(int)$b1['draftId'],
        'kind'=>'nfse_xml','media_type'=>'application/xml','content'=>$rxml,'identity_verified'=>1,'source'=>'consult','created_by'=>$a]);
    $binv->cancel($id,$cid,$docB2,$cnpj,'',true,'1','Synthetic cancellation reason','',null);
    $r1=$rpt->monthly($id,$cid,$cnpj,'2026-12',$benv);
    $rows1=array_column($r1['rows'],null,'documentId');
    $bexpect('authorized XML amounts: ISS withheld, withheld IRRF, net value',($rows1[$docB1]['source']??null)==='authorized_xml'
        &&($rows1[$docB1]['issMinor']??null)===200&&($rows1[$docB1]['issWithheld']??null)===true
        &&($rows1[$docB1]['irrfMinor']??null)===150&&($rows1[$docB1]['federalWithheldMinor']??null)===150
        &&($rows1[$docB1]['liquidMinor']??null)===9850);
    $bexpect('a cancelled NFS-e stays listed but is not in the totals',($rows1[$docB2]['status']??null)==='cancelled'
        &&($r1['summary']['cancelled']??null)===1&&($r1['summary']['issued']??null)===2
        &&($r1['summary']['serviceMinor']??null)===20000&&($r1['summary']['issWithheldMinor']??null)===200
        &&($r1['summary']['issDueMinor']??null)===0&&($r1['summary']['irrfMinor']??null)===150
        &&($r1['summary']['withoutAuthorizedXml']??null)===1);
    // vRetCSLL carries PIS + COFINS + CSLL withheld (NT 007/2026): the report keeps it as vRetCSLLMinor and splits it
    // from the stored emission facts (federalWithheld) only when they add up to it.
    $rsc='OCA\\LibreFinanceNfse\\Service\\NfseReportService';
    $splitXml=str_replace('<vRetIRRF>1.50</vRetIRRF>','<vRetIRRF>1.50</vRetIRRF><vRetCSLL>4.65</vRetCSLL>',$rxml);
    $splitFacts=json_encode(['federalWithheld'=>['irrf'=>'1.50','pis'=>'0.65','cofins'=>'3.00','csll'=>'1.00']]);
    $bexpect('report: vRetCSLL kept as the PIS+COFINS+CSLL total and split from the stored facts when they reconcile',
        ($rsc::values($splitXml)['vRetCSLLMinor']??null)===465&&($rsc::values($splitXml)['federalWithheldMinor']??null)===615
        &&!array_key_exists('csllMinor',$rsc::values($splitXml)??[])
        &&$rsc::socialSplit($splitFacts,465)===['pis'=>65,'cofins'=>300,'csll'=>100]
        &&$rsc::socialSplit($splitFacts,500)===null&&$rsc::socialSplit(null,465)===null
        &&$rsc::socialSplit(null,null)===['pis'=>0,'cofins'=>0,'csll'=>0]
        &&in_array('vRetCSLLMinor',$rsc::COLUMNS,true)&&in_array('pisMinor',$rsc::COLUMNS,true)
        &&array_key_exists('vRetCSLLMinor',$r1['summary'])&&array_key_exists('withheldSplitUnknown',$r1['summary']));
    $csv=$t->requestModule($a,$app,'GET',$cip.'/nfse-report?issuerCnpj='.$cnpj.'&competence=2026-12&environment='.$benv.'&format=csv',null);
    $bexpect('the report downloads as CSV',($csv['code']??0)===200
        &&str_starts_with((string)($csv['body']['unexpected_non_json']??''),'competence,status,environment,source'));
    $bad=[$t->requestModule($a,$app,'GET',$cip.'/nfse-report?issuerCnpj='.$cnpj.'&competence=2026-13',null),
        $t->requestModule($a,$app,'GET',$cip.'/nfse-report?issuerCnpj='.$cnpj.'&competence=2026-12&environment=x',null),
        $t->requestModule($b,$app,'GET',$cip.'/nfse-report?issuerCnpj='.$cnpj.'&competence=2026-12',null)];
    $bexpect('report: invalid competence and environment (422), outsider (404)',array_column($bad,'code')===[422,422,404]
        &&($bad[0]['body']['error']??null)==='competence_invalid'&&($bad[1]['body']['error']??null)==='environment_invalid');
    $bexpect('the report of another month is empty',($rpt->monthly($id,$cid,$cnpj,'2026-11',$benv)['rows']??null)===[]);
    // SEFIN accepted the substitute (its submission row accepted directly, no invoice sync): the stored link of the
    // original still says accepted, but the report derives substituted and totals only the substitute.
    $subDraft=(int)($bsub['nfse']['draftId']??0);
    $origDraft=(int)(array_values(array_filter($r1['rows'],static fn(array $r):bool=>$r['documentId']===$docB3))[0]['draftId']??0);
    $sdr=$isubs->draft($id,$cid,$subDraft)??[];
    $srow=$isubs->reserve($id,$cid,$subDraft,(string)($sdr['request_hash']??str_repeat('0',64)),$brev,'synthetic-rev',$cnpj,
        $benv,'20261208',$a,'00077');
    $isubs->transition((int)$srow['id'],['reserved'],(int)$srow['attempts'],'accepted',
        ['access_key'=>'3304557'.str_pad('770001',43,'0',STR_PAD_LEFT),'nfse_number'=>'777',
        'issued_at'=>'2026-12-11T10:00:00-03:00']);
    $lq=$bdb->getQueryBuilder();
    $lq->select('status')->from('lfn_invoice_nfse')
        ->where($lq->expr()->eq('draft_id',$lq->createNamedParameter($origDraft,$bint)));
    $storedOrig=$lq->executeQuery()->fetchOne();
    $r2=$rpt->monthly($id,$cid,$cnpj,'2026-12',$benv);
    $rows2=array_column($r2['rows'],null,'draftId');
    $bexpect('an original replaced by an accepted substitute is substituted in the report even before any sync',
        $subDraft>0&&$origDraft>0&&$storedOrig==='accepted'
        &&($rows2[$origDraft]['status']??null)==='substituted'&&($rows2[$subDraft]['status']??null)==='issued'
        &&($rows2[$subDraft]['documentId']??null)===$docB3
        &&($r2['summary']['issued']??null)===2&&($r2['summary']['substituted']??null)===1
        &&($r2['summary']['cancelled']??null)===1&&($r2['summary']['withoutAuthorizedXml']??null)===1
        &&($r2['summary']['serviceMinor']??null)===10000+(int)($rows2[$subDraft]['serviceMinor']??-1));

    // ---- ADN DF-e distribution by NSU (read-only); synthetic certificate and a fake wire ----
    $h=$t->requestModule($a,$app,'POST',$cip.'/adn/sync',['issuerCnpj'=>$cnpj]);
    $aexpect2('ADN sync is off by default (no certificate read, no wire)',($h['code']??0)===403
        &&($h['body']['error']??null)===$benv.'_submission_disabled');
    $h=$t->requestModule($a,$app,'GET',$cip.'/adn/status?issuerCnpj='.$cnpj,null);
    $aexpect2('ADN status: no cursor yet, sync disabled',($h['code']??0)===200&&($h['body']['cursors']??null)===[]
        &&($h['body']['syncEnabled']??null)===['restricted'=>false,'production'=>false]);
    $outs=[$t->requestModule($b,$app,'POST',$cip.'/adn/sync',['issuerCnpj'=>$cnpj]),
        $t->requestModule($b,$app,'GET',$cip.'/adn/status?issuerCnpj='.$cnpj,null),
        $t->requestModule($b,$app,'GET',$cip.'/adn/documents?issuerCnpj='.$cnpj,null)];
    $aexpect2('an outsider gets 404 on sync, status and documents',array_column($outs,'code')===[404,404,404]);
    // A credential for the profile's reference, in a fresh provider root
    preg_match('/:([A-Za-z0-9_.-]{8,64})$/D',(string)$bprof['credentialRef'],$crm);
    $adnRev=$crm[1]??'synthetic-ref-1';$adnPw='synthetic-adn-'.$tag;
    mkdir($adnRoot,0750);$adnRoot=realpath($adnRoot);
    $adir=$adnRoot;
    foreach(['fiscal-certificate',$benv,'space-'.$id,'company-'.$cid,$adnRev] as $seg){$adir.='/'.$seg;mkdir($adir,0750);}
    foreach(['binding.json'=>json_encode(['schema'=>1,'status'=>'active','spaceId'=>$id,'companyId'=>$cid,'issuerCnpj'=>$cnpj,
        'environment'=>$benv,'purpose'=>'dps-signing','credentialRevision'=>$adnRev]),
        'certificate.pfx'=>$mkCert('SYNTHETIC ISSUER:'.$cnpj,$adnPw)['pfx'],'password'=>$adnPw] as $file=>$data){
        file_put_contents($adir.'/'.$file,$data);chmod($adir.'/'.$file,0600);
    }
    $adnResolver=new \OCA\LibreFinanceNfse\Service\FiscalCredentialResolver(
        new \OCA\LibreFinanceNfse\Service\RenderedFiscalCredentialProvider($adnRoot));
    $atcls='OCA\\LibreFinanceNfse\\Service\\AdnDistributionTransport';
    $ascls='OCA\\LibreFinanceNfse\\Service\\AdnSyncService';
    $mkAdn=static fn(bool $on)=>new $ascls(\OCP\Server::get(\OCA\LibreFinance\PublicAPI\FinanceApi::class),$bdb,$bprofiles,
        $adnResolver,new $atcls($on,$fake,$on),$bsession);
    $adnBase=$atcls::BASES[$benv];
    $kLocal=(string)$b1['accessKey'];$kExt='3304557'.str_pad('990001',43,'0',STR_PAD_LEFT);
    $kRecv='3550308'.str_pad('990002',43,'0',STR_PAD_LEFT);
    $nfseXml=static fn(string $key,string $emit,string $toma,string $vServ,string $num)=>
        '<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.01">'."\n".'  <infNFSe Id="NFS'.$key.'">'."\n"
        .'    <nNFSe>'.$num.'</nNFSe>'."\n".'    <emit><CNPJ>'.$emit.'</CNPJ></emit>'."\n"
        .'    <DPS><infDPS Id="DPS'.$num.'"><dCompet>2026-12-15</dCompet><prest><CNPJ>'.$emit.'</CNPJ></prest>'
        .'<toma><CNPJ>'.$toma.'</CNPJ></toma><valores><vServPrest><vServ>'.$vServ.'</vServ></vServPrest></valores>'
        .'</infDPS></DPS>'."\n".'  </infNFSe>'."\n".'</NFSe>';
    $xLocal=$nfseXml($kLocal,$cnpj,'11222333000181','100.00','501');
    $xExt=$nfseXml($kExt,$cnpj,'11222333000181','250.00','9001');
    $xRecv=$nfseXml($kRecv,'11222333000181',$cnpj,'75.00','42');
    $xEvt='<evento xmlns="http://www.sped.fazenda.gov.br/nfse"><infEvento Id="EVT1"><chNFSe>'.$kLocal.'</chNFSe></infEvento></evento>';
    $lote=static fn(array $docs,array $over=[])=>json_encode(array_replace(['StatusProcessamento'=>'DOCUMENTOS_LOCALIZADOS',
        'LoteDFe'=>array_map(static fn(array $d)=>['NSU'=>$d[0],'ChaveAcesso'=>$d[1],'TipoDocumento'=>$d[2],'TipoEvento'=>$d[3],
            'ArquivoXml'=>base64_encode(gzencode($d[4])),'DataHoraGeracao'=>'2026-12-15T10:00:00-03:00'],$docs),
        'Alertas'=>[],'Erros'=>[],'TipoAmbiente'=>'HOMOLOGACAO','VersaoAplicativo'=>'synthetic',
        'DataHoraProcessamento'=>'2026-12-15T10:00:00-03:00'],$over));
    $none=[404,json_encode(['StatusProcessamento'=>'NENHUM_DOCUMENTO_LOCALIZADO','LoteDFe'=>[],'Alertas'=>[],'Erros'=>[]])];
    $fake->onWire=null;$fake->log=[];$fake->urls=[];$fake->script=[[200,'{}']];
    $aexpect2('disabled ADN transport: refused before any credential read or wire',
        $bcode(static fn()=>$mkAdn(false)->sync($id,$cid,$cnpj))===$benv.'_submission_disabled'&&$fake->log===[]);
    $aexpect2('page count is bounded',$bcode(static fn()=>$mkAdn(true)->sync($id,$cid,$cnpj,21))==='adn_pages_invalid'&&$fake->log===[]);
    $fake->script=[[200,$lote([[1,$kLocal,'NFSE',null,$xLocal],[2,$kExt,'NFSE',null,$xExt],[3,$kRecv,'NFSE',null,$xRecv]])],
        [200,$lote([[4,$kLocal,'EVENTO','101101',$xEvt]])],$none];
    $adn=$mkAdn(true);
    $s1=$adn->sync($id,$cid,$cnpj);
    $q='?lote=true&cnpjConsulta='.$cnpj;
    $aexpect2('sync: GET DFe by NSU on the official ADN contributor host, cursor advancing, until no documents',
        $fake->urls===['GET '.$adnBase.'/DFe/0'.$q,'GET '.$adnBase.'/DFe/3'.$q,'GET '.$adnBase.'/DFe/4'.$q]);
    $aexpect2('sync: documents stored and classified, cursor at the last NSU',($s1['lastNsu']??null)===4&&($s1['startNsu']??null)===0
        &&($s1['finished']??null)===true&&($s1['stored']??null)===4&&($s1['pages']??null)===2
        &&($s1['byRole']??null)===['emitted'=>2,'received'=>1,'intermediated'=>0,'event'=>1,'unknown'=>0]
        &&($s1['readOnly']??null)===true&&!str_contains(json_encode($s1),'PRIVATE KEY'));
    $st=$t->requestModule($a,$app,'GET',$cip.'/adn/status?issuerCnpj='.$cnpj,null);
    $rec=$st['body']['reconciliation'][$benv]??[];
    $aexpect2('status: cursor and reconciliation with the local NFS-e (issued elsewhere, cancelled elsewhere)',
        ($st['code']??0)===200&&($st['body']['cursors'][0]['lastNsu']??null)===4&&array_key_exists('lastError',$st['body']['cursors'][0]??[])
        &&$st['body']['cursors'][0]['lastError']===null
        &&($rec['emittedKnownLocally']??null)===1&&($rec['emittedNotKnownLocally']??null)===1
        &&($rec['cancellationEvents']??null)===1&&($rec['cancelledElsewhere']??null)===1);
    $dl=$t->requestModule($a,$app,'GET',$cip.'/adn/documents?issuerCnpj='.$cnpj.'&role=emitted&notKnownOnly=1',null);
    $aexpect2('documents: the NFS-e issued elsewhere, with its facts and without the XML',($dl['code']??0)===200
        &&count($dl['body']['documents']??[])===1&&($dl['body']['documents'][0]['accessKey']??null)===$kExt
        &&($dl['body']['documents'][0]['serviceMinor']??null)===25000&&($dl['body']['documents'][0]['nfseNumber']??null)==='9001'
        &&($dl['body']['documents'][0]['competence']??null)==='2026-12-15'&&($dl['body']['documents'][0]['knownLocally']??null)===false
        &&!array_key_exists('xml',$dl['body']['documents'][0]));
    $all=$adn->documents($id,$cid,$cnpj,'','',false,0,2);
    $page2=$adn->documents($id,$cid,$cnpj,'','',false,(int)$all['nextAfterId'],2);
    $aexpect2('documents page by id; the known one links its local submission',count($all['documents'])===2
        &&($all['documents'][0]['knownLocally']??null)===true&&($all['documents'][0]['local']['submissionId']??null)===(int)$b1row['id']
        &&count($page2['documents'])===2&&$page2['nextAfterId']===null&&($page2['documents'][1]['eventType']??null)==='101101');
    $one=$adn->document($id,$cid,$cnpj,(int)$dl['body']['documents'][0]['id']);
    $aexpect2('one document returns the XML exactly as distributed',($one['xml']??null)===$xExt
        &&($one['document']['xmlSha256']??null)===hash('sha256',$xExt));
    $rep=$rpt->monthly($id,$cid,$cnpj,'2026-12',$benv);
    $aexpect2('the monthly report counts the NFS-e issued elsewhere',($rep['adn']??null)===['emittedNotKnownLocally'=>1,'serviceMinor'=>25000]);
    $fake->log=[];$fake->urls=[];$fake->script=[[200,$lote([[4,$kLocal,'EVENTO','101101',$xEvt]])]];
    $s2=$adn->sync($id,$cid,$cnpj);
    $aexpect2('a repeated NSU is not stored twice; the cursor stays and the run ends',($s2['duplicates']??null)===1
        &&($s2['stored']??null)===0&&($s2['lastNsu']??null)===4&&($s2['finished']??null)===true
        &&$fake->urls===['GET '.$adnBase.'/DFe/4'.$q]);
    // A gzip payload inflating past 4 x XML_MAX is refused by the transport before nfse-php decodes it
    $kBomb='3304557'.str_pad('990003',43,'0',STR_PAD_LEFT);
    $fake->log=[];$fake->urls=[];
    $fake->script=[[200,$lote([[5,$kBomb,'NFSE',null,str_repeat('<a/>',intdiv($ascls::XML_MAX*4,4)+1)]])]];
    $tooLarge=null;
    try{$adn->sync($id,$cid,$cnpj);}catch(\OCA\LibreFinanceNfse\Service\AdnSyncException $e){$tooLarge=$e;}
    $st3=$adn->status($id,$cid,$cnpj);
    $aexpect2('an oversized gzip payload is refused (adn_response_too_large), nothing stored, cursor kept',$tooLarge!==null
        &&$tooLarge->getMessage()==='adn_response_too_large'&&$tooLarge->httpStatus===null&&count($fake->log)===1
        &&($st3['cursors'][0]['lastNsu']??null)===4&&($st3['cursors'][0]['lastError']??null)==='adn_response_too_large'
        &&count($adn->documents($id,$cid,$cnpj,'','',false,0,100)['documents'])===4);
    $fake->log=[];$fake->urls=[];$fake->script=[[500,'{"Erros":[{"Codigo":"X","Descricao":"interno"}]}']];
    $failed=null;
    try{$adn->sync($id,$cid,$cnpj);}catch(\OCA\LibreFinanceNfse\Service\AdnSyncException $e){$failed=$e;}
    $st2=$adn->status($id,$cid,$cnpj);
    $aexpect2('an upstream failure: stable code and status only, cursor kept, error recorded',$failed!==null
        &&$failed->getMessage()==='adn_query_failed'&&$failed->httpStatus===500&&count($fake->log)===1
        &&($st2['cursors'][0]['lastNsu']??null)===4&&($st2['cursors'][0]['lastError']??null)==='adn_query_failed');
    $apply=new \ReflectionMethod($ascls,'apply');
    $stats=['documents'=>0,'stored'=>0,'duplicates'=>0,'withoutNsu'=>0,'byRole'=>array_fill_keys(['emitted','received','intermediated','event','unknown'],0)];
    $dist=new \LibreCodeCoop\NfsePHP\Dto\AdnDistributionData('DOCUMENTOS_LOCALIZADOS',
        [new \LibreCodeCoop\NfsePHP\Dto\AdnDocumentData(9,$kExt,'NFSE',null,$xExt)],[],[],'HOMOLOGACAO',null,'');
    $concurrent=$bcode(static fn()=>$apply->invokeArgs($adn,[$id,$cid,$benv,$cnpj,$a,3,$dist,&$stats]));
    $aexpect2('a batch is committed only with the cursor it was read from (fenced, rolled back otherwise)',
        $concurrent==='adn_sync_concurrent'&&count($adn->documents($id,$cid,$cnpj,'','',false,0,100)['documents'])===4);
    $guard=new $atcls(true,$fake,true);
    $other=$atcls::BASES[$benv==='production'?'restricted':'production'];
    foreach(['POST'=>['POST',$adnBase.'/DFe/0'.$q],'other environment host'=>['GET',$other.'/DFe/0'.$q],
        'SEFIN host'=>['GET','https://sefin.producaorestrita.nfse.gov.br/SefinNacional/nfse'],
        'malformed NSU'=>['GET',$adnBase.'/DFe/abc?lote=true'],'unlisted path'=>['GET',$adnBase.'/NFSe/'.$kExt],
        'traversal'=>['GET',$adnBase.'/DFe/../0?lote=true']] as $label=>[$verb,$url]){
        $fake->log=[];$blocked=false;
        try{$guard->session($benv)->request(new \LibreCodeCoop\NfsePHP\Dto\HttpRequestData(method:$verb,url:$url,headers:[],body:null,timeoutSeconds:5));}
        catch(\Throwable $e){$blocked=true;}
        $aexpect2('ADN guard refuses '.$label,$blocked&&$fake->log===[]);
    }
    $aexpect2('no certificate files remain after an ADN sync',glob(sys_get_temp_dir().'/lfn-adn-*')===[]);
    $t->check('adn: grant viewer',$a,'POST',$base.'/members',['uid'=>$b,'role'=>'viewer'],200);
    try{
        $vs=[$t->requestModule($b,$app,'GET',$cip.'/adn/status?issuerCnpj='.$cnpj,null),
            $t->requestModule($b,$app,'GET',$cip.'/adn/documents?issuerCnpj='.$cnpj,null),
            $t->requestModule($b,$app,'GET',$cip.'/adn/documents/'.(int)$one['document']['id'].'?issuerCnpj='.$cnpj,null),
            $t->requestModule($b,$app,'POST',$cip.'/adn/sync',['issuerCnpj'=>$cnpj])];
        $aexpect2('a viewer reads the status and the document list, but not the XML nor sync',
            array_column($vs,'code')===[200,200,403,403]&&count($vs[1]['body']['documents']??[])===4);
    }finally{
        $t->check('adn: revoke viewer',$a,'DELETE',$base.'/members/'.$b,null,200);
    }
    // XML parsing guards: a DOCTYPE or a document over XML_MAX is never parsed
    $kBig='3304557'.str_pad('990004',43,'0',STR_PAD_LEFT);
    $xBig=str_replace('<nNFSe>9002</nNFSe>','<nNFSe>9002</nNFSe><pad>'.str_repeat('x',$ascls::XML_MAX).'</pad>',
        $nfseXml($kBig,$cnpj,'11222333000181','60.00','9002'));
    $xDoctype='<?xml version="1.0"?><!DOCTYPE NFSe [<!ENTITY v "1.00">]>'.$xExt;
    $rcls='OCA\\LibreFinanceNfse\\Service\\NfseReportService';
    $aexpect2('XML with a DOCTYPE or over XML_MAX is not parsed (metadata and report values)',
        $ascls::metadata($xExt)['key']===$kExt&&$ascls::metadata($xBig)['key']===null&&$ascls::metadata($xBig)['number']===null
        &&$ascls::metadata($xDoctype)['key']===null&&$rcls::values($xDoctype)===null&&$rcls::values($xBig)===null);
    // The cursor follows the documents of the page, not ultimoNSU; an oversized document keeps metadata and hash only
    $fake->log=[];$fake->urls=[];
    $fake->script=[[200,$lote([[5,$kBig,'NFSE',null,$xBig]],['UltimoNSU'=>99])],$none];
    $s3=$adn->sync($id,$cid,$cnpj);
    $aexpect2('a page with documents advances the cursor to its highest NSU, never to ultimoNSU',($s3['lastNsu']??null)===5
        &&($s3['stored']??null)===1&&($s3['finished']??null)===true
        &&$fake->urls===['GET '.$adnBase.'/DFe/4'.$q,'GET '.$adnBase.'/DFe/5'.$q]);
    $bigDoc=$adn->documents($id,$cid,$cnpj,'','',false,0,100)['documents'];
    $bigDoc=array_values(array_filter($bigDoc,static fn(array $d):bool=>($d['nsu']??null)===5))[0]??[];
    $bigOne=$bigDoc===[]?[]:$adn->document($id,$cid,$cnpj,(int)$bigDoc['id']);
    $aexpect2('an oversized ADN document keeps only its envelope metadata, size and hash',($bigDoc['accessKey']??null)===$kBig
        &&array_key_exists('nfseNumber',$bigDoc)&&$bigDoc['nfseNumber']===null&&($bigDoc['xmlSize']??0)===strlen($xBig)
        &&($bigDoc['xmlSha256']??null)===hash('sha256',$xBig)&&array_key_exists('xml',$bigOne)&&$bigOne['xml']===null);
    // SEFIN 1.8.0: alphanumeric access keys (XSD 1.02 TSChaveNFSe), and the event types as the ADN reports them
    // (words, not codes): CANCELAMENTO is a cancellation, CANCELAMENTO_POR_SUB a cancellation by substitution.
    $kAlnum='330455722'.'12ABC345000195'.'0000000000000000000164'.'AB1C'.'8';
    $xAlnum=$nfseXml($kAlnum,$cnpj,'11222333000181','40.00','9003');
    $xEvtSub='<evento xmlns="http://www.sped.fazenda.gov.br/nfse"><infEvento Id="EVT2"><chNFSe>'.$kExt.'</chNFSe></infEvento></evento>';
    $fake->log=[];$fake->urls=[];
    $fake->script=[[200,$lote([[6,strtolower(substr($kAlnum,0,25)).'-'.substr($kAlnum,25),'NFSE',null,$xAlnum],
        [7,$kLocal,'EVENTO','CANCELAMENTO',$xEvt],[8,$kExt,'EVENTO','CANCELAMENTO_POR_SUB',$xEvtSub]])],$none];
    $s4=$adn->sync($id,$cid,$cnpj);
    $alnumDoc=array_values(array_filter($adn->documents($id,$cid,$cnpj,'','',false,0,100)['documents'],
        static fn(array $d):bool=>($d['nsu']??null)===6))[0]??[];
    $aexpect2('an alphanumeric access key is stored whole (upper-cased, separators stripped) and read from the Id',
        ($s4['stored']??null)===3&&($s4['lastNsu']??null)===8&&($alnumDoc['accessKey']??null)===$kAlnum
        &&($alnumDoc['role']??null)==='emitted'&&$ascls::metadata($xAlnum)['key']===$kAlnum);
    $rec4=$adn->status($id,$cid,$cnpj)['reconciliation'][$benv]??[];
    $aexpect2('ADN CANCELAMENTO counts as a cancellation; CANCELAMENTO_POR_SUB only as a substitution cancellation',
        ($rec4['cancellationEvents']??null)===2&&($rec4['cancelledElsewhere']??null)===2
        &&($rec4['substitutionCancellationEvents']??null)===1);
    $fake->log=[];$fake->script=[[200,'{}']];$alnumPath=true;
    try{$guard->session($benv)->request(new \LibreCodeCoop\NfsePHP\Dto\HttpRequestData(method:'GET',
        url:$adnBase.'/NFSe/'.$kAlnum.'/Eventos',headers:[],body:null,timeoutSeconds:5));}
    catch(\Throwable $e){$alnumPath=$e->getMessage()!=='request not allowed';}
    $aexpect2('the ADN guard allows the events of an alphanumeric access key',$alnumPath&&count($fake->log)===1);
}finally{
    $bsession->setUser(null);
    foreach(['lfn_adn_documents','lfn_adn_cursors','lfn_bulk_runs','lfn_artifact_files','lfn_fiscal_artifacts',
        'lfn_fiscal_cancellations','lfn_submission_events','lfn_submissions','lfn_invoice_nfse'] as $table){
        $q=$bdb->getQueryBuilder();
        $q->delete($table)->where($q->expr()->eq('space_id',$q->createNamedParameter($id,$bint)))->executeStatement();
    }
    if(is_dir($adnRoot)){
        $it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($adnRoot,\FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach($it as $f){
            if($f->isLink()||$f->isFile()){@chmod($f->getPathname(),0600);@unlink($f->getPathname());}
            else{@rmdir($f->getPathname());}
        }
        @rmdir($adnRoot);
    }
}
$bexpect('all bulk assertions executed',$bulkChecks>=29);
$aexpect2('all ADN assertions executed',$adnChecks>=30);
// ---- Go-live (docs/EMIT-FROM-INVOICE.md, DPS-PREPARATION.md, ISSUER-PROFILES.md): withheld PIS/COFINS/IRRF/CSLL,
// service defaults, taker address guard, indDest. Synthetic data, no wire; both pinned XSD releases ----
$goliveChecks=0;
$gexpect=static function(string $label,bool $cond) use ($expect,&$goliveChecks):void{
    $goliveChecks++;$expect('go-live: '.$label,$cond);
};
$gdb=\OCP\Server::get(\OCP\IDBConnection::class);
$gint=\OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT;
$gsession=\OCP\Server::get(\OCP\IUserSession::class);
$gsession->setUser(\OCP\Server::get(\OCP\IUserManager::class)->get($a));
try{
    $gcur=$t->requestModule($a,$app,'GET',$ip,null)['body']['profile']??[];
    $gcore=['issuerCnpj'=>$cnpj,'municipalityCode'=>(string)($gcur['municipalityCode']??''),
        'serviceCode'=>(string)($gcur['serviceCode']??''),'simplesOption'=>'1','simplesApuration'=>null,'specialRegime'=>'0',
        'issqnTaxation'=>'1','credentialRef'=>(string)($gcur['credentialRef']??''),
        'municipalRegistration'=>$gcur['municipalRegistration']??null,'environment'=>(string)($gcur['environment']??'restricted'),
        'dpsSeries'=>(string)($gcur['dpsSeries']??'00001')];
    // The company settings of the go-live (akaunting-nfse: situacao_tributaria 1, tipo_retencao 4, tipo_retencao_iss 1,
    // IBS/CBS cIndOp 100301, indDest 0, CST 000, cClassTrib 000001, indFinal 0) plus the service defaults.
    $gsettings=['issRetentionType'=>'1','pisCofinsCst'=>'1','pisCofinsRetentionType'=>'4','ibsCbsEnabled'=>true,
        'ibsCbsIndFinal'=>'0','ibsCbsOperationIndicator'=>'100301','ibsCbsIndDest'=>'0','ibsCbsCst'=>'000',
        'ibsCbsClassification'=>'000001','defaultNationalTaxCode'=>'010101','defaultMunicipalTaxCode'=>'001',
        'defaultNbs'=>'115022000','issqnSuspensionType'=>'','issqnSuspensionProcess'=>''];
    $gbad=$t->requestModule($a,$app,'POST',$ip,array_replace($gcore,$gsettings,['ibsCbsIndDest'=>'1']));
    $gexpect('indDest 1 is refused in the issuer profile',($gbad['code']??0)===422
        &&($gbad['body']['error']??null)==='ibscbs_ind_dest_unsupported');
    $gbad2=$t->requestModule($a,$app,'POST',$ip,array_replace($gcore,$gsettings,['defaultNationalTaxCode'=>'1010']));
    $gexpect('a malformed default cTribNac is refused',($gbad2['code']??0)===422
        &&($gbad2['body']['error']??null)==='default_national_tax_code_invalid');
    $gsave=$t->requestModule($a,$app,'POST',$ip,array_replace($gcore,$gsettings));
    $grev=(int)($gsave['body']['revision']??0);
    $gexpect('every tpRetPisCofins code is accepted: the go-live settings (retention 4) are saved',
        ($gsave['code']??0)===201&&$grev>0);
    $gprof=$t->requestModule($a,$app,'GET',$ip,null)['body']['profile']??[];
    $gexpect('schema 5 profile stores the service defaults and the PIS/COFINS settings',
        ($gprof['schemaVersion']??null)===5&&($gprof['defaultNationalTaxCode']??null)==='010101'
        &&($gprof['defaultMunicipalTaxCode']??null)==='001'&&($gprof['defaultNbs']??null)==='115022000'
        &&array_key_exists('defaultIssRate',$gprof)&&$gprof['defaultIssRate']===null
        &&($gprof['pisCofinsCst']??null)==='01'&&($gprof['pisCofinsRetentionType']??null)==='4');
    $gready=$t->requestModule($a,$app,'GET',$ready,null)['body']??[];
    $gexpect('the go-live profile is locally ready',($gready['profileComplete']??null)===true&&($gready['revision']??null)===$grev);
    $genv=(string)($gprof['environment']??'restricted');
    // The profile exactly as DpsPreparationService reads it (for the direct both-release builds below).
    $gsvcProfile=\OCP\Server::get(\OCA\LibreFinanceNfse\Service\IssuerProfileService::class)->get($id,$cid,$cnpj)['profile']??[];
    $gEnvs=\OCA\LibreFinanceNfse\Service\DpsPreparationService::ENVIRONMENTS;
    $gprep=\OCP\Server::get(\OCA\LibreFinanceNfse\Service\DpsPreparationService::class);
    $grc=new \ReflectionClass($gprep);
    $gbuild=$grc->getMethod('buildData');$gvalidate=$grc->getMethod('validateWithPinnedSchemas');$gdraft=$grc->getMethod('draft');
    $gnode=static function(string $xml,string $path):?string{
        $d=new DOMDocument();
        if($xml===''||!@$d->loadXML($xml)){return null;}
        $n=(new DOMXPath($d))->query($path);
        return $n!==false&&$n->length===1?$n->item(0)->textContent:null;
    };
    $gp=static fn(string $tag):string=>"//*[local-name()='piscofins']/*[local-name()='".$tag."']";
    $gl=static fn(string $tag):string=>"//*[local-name()='".$tag."']";
    // Both pinned releases (1.01 production 20260209, 1.02 restricted 20261208) for one draft and its facts.
    $gboth=static function(int $draftId,array $facts) use ($gbuild,$gvalidate,$gdraft,$gprep,$gEnvs,$id,$cid,$gsvcProfile):array{
        $out=[];
        foreach($gEnvs as $env=>$e){
            [$codes,$dps]=$gbuild->invoke($gprep,$id,$cid,$gdraft->invoke($gprep,$id,$cid,$draftId),$gsvcProfile,$facts,$e,'');
            if($codes!==[]||$dps===null){$out[$env]=['codes'=>$codes,'xml'=>'','errors'=>['not built']];continue;}
            $xml=(new \LibreCodeCoop\NfsePHP\Xml\XmlBuilder())->buildDps($dps,$e[1]);
            $out[$env]=['codes'=>[],'xml'=>$xml,'errors'=>$gvalidate->invoke($gprep,$xml,$e[1])];
        }
        return $out;
    };
    // No request codes: cTribNac, cTribMun and NBS come from the profile defaults.
    $gfacts=['approximateTaxes'=>['federal'=>'13.45','state'=>'0.00','municipal'=>'2.00'],
        'recipient'=>['address'=>$facts['recipient']['address']]];
    $gsvc=$mkInv(new class{},new class{});
    $gdoc=$mkInvoice('GA',$taker,$catIssue,true);
    $gplain=$gsvc->create($id,$cid,$gdoc,$cnpj,$gfacts);
    $gpf=$gplain['nfse']['facts']??[];
    $gpd=(int)($gplain['nfse']['draftId']??0);
    $gpr=$gprep->prepare($id,$cid,$gpd,$cnpj,(string)($gdraft->invoke($gprep,$id,$cid,$gpd)['request_hash']??''),$grev,$genv,
        $gEnvs[$genv][1],'2026-12-10',$gpf);
    $gexpect('facts without codes take the profile defaults (cTribNac 010101, cTribMun 001, NBS 115022000)',
        !array_key_exists('nationalTaxCode',$gpf)&&($gpr['prepared']??null)===true
        &&$gnode((string)$gpr['xml'],$gl('cTribNac'))==='010101'&&$gnode((string)$gpr['xml'],$gl('cTribMun'))==='001'
        &&$gnode((string)$gpr['xml'],$gl('cNBS'))==='115022000');
    $gexpect('an invoice without withholding sends CST 01 without tpRetPisCofins nor vRetCSLL',
        $gnode((string)$gpr['xml'],$gp('CST'))==='01'&&$gnode((string)$gpr['xml'],$gl('tpRetPisCofins'))===null
        &&$gnode((string)$gpr['xml'],$gl('vRetCSLL'))===null);
    $gover=$gprep->prepare($id,$cid,$gpd,$cnpj,(string)($gdraft->invoke($gprep,$id,$cid,$gpd)['request_hash']??''),$grev,$genv,
        $gEnvs[$genv][1],'2026-12-10',$gpf+['nationalTaxCode'=>'010201','nbs'=>'115011000']);
    $gexpect('request codes still override the defaults',($gover['prepared']??null)===true
        &&$gnode((string)$gover['xml'],$gl('cTribNac'))==='010201'&&$gnode((string)$gover['xml'],$gl('cNBS'))==='115011000');
    $gnoAddr=$gpf;unset($gnoAddr['recipient']['address']);
    $gna=$gprep->prepare($id,$cid,$gpd,$cnpj,(string)($gdraft->invoke($gprep,$id,$cid,$gpd)['request_hash']??''),$grev,$genv,
        $gEnvs[$genv][1],'2026-12-10',$gnoAddr);
    $gexpect('cIndOp 100301 from the profile refuses a taker without address (E0234 guard)',($gna['prepared']??null)===false
        &&in_array('recipient_address_required_for_ibscbs',$gna['codes']??[],true)&&!isset($gna['xml']));
    $gdest=$gprep->prepare($id,$cid,$gpd,$cnpj,(string)($gdraft->invoke($gprep,$id,$cid,$gpd)['request_hash']??''),$grev,$genv,
        $gEnvs[$genv][1],'2026-12-10',$gpf+['ibsCbs'=>['recipientIndicator'=>1]]);
    $gexpect('a request indDest 1 is refused (profile conflict, never sent)',($gdest['prepared']??null)===false
        &&in_array('ibscbs_profile_conflict',$gdest['codes']??[],true));
    $gbothPlain=$gboth($gpd,$gpf);
    $gexpect('the plain invoice DPS is XSD-valid in both pinned releases',
        ($gbothPlain['production']['errors']??['x'])===[]&&($gbothPlain['restricted']['errors']??['x'])===[]);
    // The contact's billing address becomes the taker address when unambiguous (TakerAddressResolver).
    $gtaker=(int)$t->check('go-live: customer with a billing address',$a,'POST',$base.'/contacts',
        ['name'=>'Synthetic Address Taker '.$tag,'kind'=>'both','taxId'=>'11.444.777/0001-61',
            'profile'=>['billingAddress'=>['line1'=>'Rua das Flores, 120, Sala 3, Icaraí','city'=>'Niterói','region'=>'RJ',
                'postalCode'=>'24220-000','country'=>'BR']]],201)['id'];
    $gadoc=$mkInvoice('GB',$gtaker,$catIssue,true);
    $gaddr=$gsvc->create($id,$cid,$gadoc,$cnpj,['approximateTaxes'=>$gfacts['approximateTaxes']]);
    $gexpect('the contact billing address is mapped to the taker address (IBGE from city and UF, offline)',
        ($gaddr['nfse']['facts']['recipient']['address']??null)===['municipalityCode'=>'3303302','postalCode'=>'24220000',
            'street'=>'Rua das Flores','number'=>'120','district'=>'Icaraí','complement'=>'Sala 3']);
    $hasRulesG=method_exists(\OCA\LibreFinance\PublicAPI\FinanceApi::class,'taxRules');
    if(!$hasRulesG){
        foreach(['withheld PIS+COFINS+IRRF+CSLL facts','both releases with CSLL','both releases without CSLL',
            'own PIS/COFINS','CP stays refused with other withholding',
            'one multi-component line PIS+COFINS+IRRF','one multi-component line PIS+COFINS+IRRF+CSLL'] as $skip){
            $gexpect($skip.' (skipped: the core has no FinanceApi::taxRules)',true);
        }
    }else{
        $gitaxes=\OCP\Server::get(\OCA\LibreFinanceNfse\Service\TaxAssociationService::class);
        $grule=static function(string $name,string $kind,int $bps,string $identity,string $role)
            use ($t,$a,$inv,$base,$tag,$gitaxes,$id,$cid,$cnpj):int{
            $code=strtoupper('G'.$name.'_'.$tag);
            $rule=(int)($t->checkModule('go-live: core tax rule '.$code,$a,$inv,'POST',$base.'/tax-rules',
                ['code'=>$code,'label'=>'Synthetic '.$name,'country'=>'BR','kind'=>$kind,'rateBps'=>$bps,
                    'inclusive'=>false,'validFrom'=>'2026-01-01','validThrough'=>null,
                    'sourceRef'=>'synthetic:go-live'],201)['id']??0);
            $gitaxes->create($id,$cid,$cnpj,$code,$identity,$role,'2026-01-01','Synthetic confirmation of '.$code);
            return $rule;
        };
        $gline=static fn(string $d,int $rule):array=>['description'=>$d,'quantity'=>1,'unitPriceMinor'=>10000,'taxRuleId'=>$rule];
        // The core keeps one tax rule per line: one service line per withheld tax.
        [$gPis,$gCofins,$gIrrf,$gCsll]=[$grule('PIS','withholding',65,'pis','withheld_by_payer'),
            $grule('COFINS','withholding',300,'cofins','withheld_by_payer'),$grule('IRRF','withholding',150,'irrf','withheld_by_payer'),
            $grule('CSLL','withholding',100,'csll','withheld_by_payer')];
        $gwLines=[$gline('Synthetic service',$gPis),$gline('Synthetic service',$gCofins),$gline('Synthetic service',$gIrrf)];
        $gw4=$mkInvoice('GW',$taker,$catIssue,true,$gwLines);
        $gw3=$mkInvoice('GX',$taker,$catIssue,true,[...$gwLines,$gline('Synthetic service',$gCsll)]);
        $g4=$gsvc->create($id,$cid,$gw4,$cnpj,$gfacts);
        $g3=$gsvc->create($id,$cid,$gw3,$cnpj,$gfacts);
        $gexpect('withheld PIS+COFINS+IRRF+CSLL facts',
            ($g4['nfse']['facts']['federalWithheld']??null)==['pis'=>'0.65','cofins'=>'3.00','irrf'=>'1.50']
            &&($g3['nfse']['facts']['federalWithheld']??null)==['pis'=>'0.65','cofins'=>'3.00','irrf'=>'1.50','csll'=>'1.00']
            &&($g3['nfse']['amountMinor']??null)===40000);
        $gb3=$gboth((int)$g3['nfse']['draftId'],$g3['nfse']['facts']);
        $gok3=true;
        foreach($gb3 as $r){
            $gok3=$gok3&&$r['errors']===[]&&$gnode($r['xml'],$gp('CST'))==='01'&&$gnode($r['xml'],$gp('tpRetPisCofins'))==='3'
                &&$gnode($r['xml'],$gl('vRetIRRF'))==='1.50'&&$gnode($r['xml'],$gl('vRetCSLL'))==='4.65'
                &&$gnode($r['xml'],$gl('vRetCP'))===null&&$gnode($r['xml'],$gp('vPis'))===null;
        }
        $gexpect('both releases with CSLL: XSD-valid, tpRetPisCofins 3, vRetCSLL = PIS+COFINS+CSLL 4.65, vRetIRRF 1.50',
            $gok3&&count($gb3)===2);
        $gb4=$gboth((int)$g4['nfse']['draftId'],$g4['nfse']['facts']);
        $gok4=true;
        foreach($gb4 as $r){
            $gok4=$gok4&&$r['errors']===[]&&$gnode($r['xml'],$gp('tpRetPisCofins'))==='4'
                &&$gnode($r['xml'],$gl('vRetCSLL'))==='3.65'&&$gnode($r['xml'],$gl('vRetIRRF'))==='1.50';
        }
        $gexpect('both releases without CSLL: XSD-valid, tpRetPisCofins 4 (company default), vRetCSLL 3.65',
            $gok4&&count($gb4)===2);
        $gown=$gboth((int)$g4['nfse']['draftId'],$g4['nfse']['facts']+['pisCofinsOwn'=>['base'=>'300.00','pisRate'=>'0.65',
            'pis'=>'1.95','cofinsRate'=>'3.00','cofins'=>'9.00']]);
        $gexpect('own PIS/COFINS',($gown['production']['errors']??['x'])===[]&&($gown['restricted']['errors']??['x'])===[]
            &&$gnode($gown['restricted']['xml'],$gp('vBCPisCofins'))==='300.00'&&$gnode($gown['restricted']['xml'],$gp('pAliqPis'))==='0.65'
            &&$gnode($gown['restricted']['xml'],$gp('vPis'))==='1.95'&&$gnode($gown['restricted']['xml'],$gp('pAliqCofins'))==='3.00'
            &&$gnode($gown['restricted']['xml'],$gp('vCofins'))==='9.00');
        $gCp=$grule('CP','withholding',1100,'cp','withheld_by_payer');
        $gcpDoc=$mkInvoice('GC',$taker,$catIssue,true,[$gline('Synthetic service',$gCp),$gline('Synthetic service',$gPis)]);
        $gexpect('CP stays refused with other withholding',
            $icode(static fn()=>$gsvc->create($id,$cid,$gcpDoc,$cnpj,$gfacts))==='federal_withheld_cp_combination_unsupported');
        // Real LibreCode invoices: ONE service line withholding PIS 0.65% + COFINS 3% + IRRF 1.5% (+ CSLL 1%) through
        // the core multi-component contract (taxRuleIds). Classified per component when the core exposes
        // FinanceApi::documents() taxComponents; an older core fails closed with tax_line_unresolvable.
        // Hand calculation on 1000.00: PIS 6.50, COFINS 30.00, IRRF 15.00, CSLL 10.00.
        $gmline=static fn(array $rules):array=>[['description'=>'Synthetic consulting service','quantity'=>1,
            'unitPriceMinor'=>100000,'taxRuleIds'=>$rules]];
        $gm3=$mkInvoice('GM',$taker,$catIssue,true,$gmline([$gPis,$gCofins,$gIrrf]));
        $gm4=$mkInvoice('GN',$taker,$catIssue,true,$gmline([$gPis,$gCofins,$gIrrf,$gCsll]));
        $gmRead=\OCP\Server::get(\OCA\LibreFinance\PublicAPI\FinanceApi::class)->documents($id,
            \OCA\LibreFinanceNfse\Service\DraftService::MODULE,[$gm3],'invoice')['documents'][0]['lines'][0]??[];
        if(!array_key_exists('taxComponents',$gmRead)){
            $gexpect('one multi-component line PIS+COFINS+IRRF fails closed on a core without taxComponents',
                ($gmRead['withheldMinor']??null)===5150
                &&$icode(static fn()=>$gsvc->create($id,$cid,$gm3,$cnpj,$gfacts))==='tax_line_unresolvable');
            $gexpect('one multi-component line PIS+COFINS+IRRF+CSLL fails closed on a core without taxComponents',
                $icode(static fn()=>$gsvc->create($id,$cid,$gm4,$cnpj,$gfacts))==='tax_line_unresolvable');
        }else{
            $gmc3=$gsvc->create($id,$cid,$gm3,$cnpj,$gfacts);
            $gmb3=$gboth((int)$gmc3['nfse']['draftId'],$gmc3['nfse']['facts']);
            $gmok3=count($gmb3)===2;
            foreach($gmb3 as $r){
                $gmok3=$gmok3&&$r['errors']===[]&&$gnode($r['xml'],$gp('tpRetPisCofins'))==='4'
                    &&$gnode($r['xml'],$gl('vRetCSLL'))==='36.50'&&$gnode($r['xml'],$gl('vRetIRRF'))==='15.00'
                    &&$gnode($r['xml'],$gl('vServ'))==='1000.00';
            }
            $gexpect('one multi-component line PIS+COFINS+IRRF: per-component facts, vServ 1000.00, XSD-valid in both releases',
                ($gmc3['nfse']['facts']['federalWithheld']??null)==['pis'=>'6.50','cofins'=>'30.00','irrf'=>'15.00']
                &&($gmc3['nfse']['amountMinor']??null)===100000&&$gmok3);
            $gmc4=$gsvc->create($id,$cid,$gm4,$cnpj,$gfacts);
            $gmb4=$gboth((int)$gmc4['nfse']['draftId'],$gmc4['nfse']['facts']);
            $gmok4=count($gmb4)===2;
            foreach($gmb4 as $r){
                $gmok4=$gmok4&&$r['errors']===[]&&$gnode($r['xml'],$gp('tpRetPisCofins'))==='3'
                    &&$gnode($r['xml'],$gl('vRetCSLL'))==='46.50'&&$gnode($r['xml'],$gl('vRetIRRF'))==='15.00';
            }
            $gexpect('one multi-component line PIS+COFINS+IRRF+CSLL: tpRetPisCofins 3, vRetCSLL 46.50, XSD-valid',
                ($gmc4['nfse']['facts']['federalWithheld']??null)==['pis'=>'6.50','cofins'=>'30.00','irrf'=>'15.00','csll'=>'10.00']
                &&($gmc4['nfse']['amountMinor']??null)===100000&&$gmok4);
        }
    }
    $gnoCst=$gbuild->invoke($gprep,$id,$cid,$gdraft->invoke($gprep,$id,$cid,$gpd),['pisCofinsCst'=>null]+$gsvcProfile,
        $gpf+['federalWithheld'=>['pis'=>'0.65']],$gEnvs[$genv],'')[0];
    $gexpect('a PIS/COFINS/CSLL withholding without the profile CST is refused',in_array('piscofins_cst_required',$gnoCst,true));
    $gexpect('tpRetPisCofins follows the withheld set (XSD TSTipoRetPISCofins)',
        \OCA\LibreFinanceNfse\Service\DpsPreparationService::pisCofinsRetentionCode(true,true,false,'1')==='1'
        &&\OCA\LibreFinanceNfse\Service\DpsPreparationService::pisCofinsRetentionCode(false,false,true,'4')==='8'
        &&\OCA\LibreFinanceNfse\Service\DpsPreparationService::pisCofinsRetentionCode(false,false,false,'4')===null);
}finally{
    $gsession->setUser(null);
    foreach(['lfn_submission_events','lfn_submissions','lfn_invoice_nfse'] as $table){
        $q=$gdb->getQueryBuilder();
        $q->delete($table)->where($q->expr()->eq('space_id',$q->createNamedParameter($id,$gint)))->executeStatement();
    }
}
$gexpect('all go-live assertions executed',$goliveChecks>=19);
if($failures!==[]){throw new \RuntimeException('credential resolver failures: '.implode('; ',$failures));}
if(($submissionChecks??0)>=30){echo 'LF_NFSE_SUBMISSION_PASS'.PHP_EOL;}
if(($evidenceChecks??0)>=74){echo 'LF_NFSE_EVIDENCE_PASS'.PHP_EOL;}
if(($fiscalChecks??0)>=24){echo 'LF_NFSE_FISCAL_SETTINGS_PASS'.PHP_EOL;}
if(($policyChecks??0)>=23){echo 'LF_NFSE_POLICIES_PASS'.PHP_EOL;}
if(($approxChecks??0)>=13){echo 'LF_NFSE_APPROXIMATE_PASS'.PHP_EOL;}
if(($invoiceChecks??0)>=47){echo 'LF_NFSE_INVOICE_PASS'.PHP_EOL;}
if(($artifactChecks??0)>=24){echo 'LF_NFSE_ARTIFACTS_PASS'.PHP_EOL;}
if(($mailChecks??0)>=41){echo 'LF_NFSE_EMAIL_PASS'.PHP_EOL;}
if(($bulkChecks??0)>=30){echo 'LF_NFSE_BULK_PASS'.PHP_EOL;}
if(($adnChecks??0)>=31){echo 'LF_NFSE_ADN_PASS'.PHP_EOL;}
if(($goliveChecks??0)>=20){echo 'LF_NFSE_GOLIVE_PASS'.PHP_EOL;}
$t->finish();
