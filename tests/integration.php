<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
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
    'municipalityCode'=>'3304557','competence'=>'2026-11-20',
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
$t->checkModule('save issuer profile revision',$a,$app,'POST',$ip,$profile,201,
    static fn(array $v):bool=>($v['revision']??null)===1);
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
    'recipient'=>['document'=>'11222333000181','name'=>'Synthetic Recipient']];
$req=['issuerCnpj'=>$cnpj,'expectedRequestHash'=>$hash,'expectedProfileRevision'=>4,
    'environment'=>'restricted','schemaRelease'=>'20261020','fiscalDate'=>'2026-11-20','facts'=>$facts];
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
$t->checkModule('production DPS prepared with explicit release',$a,$app,'POST',$prep,
    array_replace($req,['environment'=>'production','schemaRelease'=>'20260209']),200,
    static fn(array $v):bool=>($v['prepared']??null)===true
        && str_contains((string)($v['xml']??''),'<tpAmb>1</tpAmb>')
        && ($v['binding']['schemaRelease']??null)==='20260209');
$t->checkModule('environment and release mismatch refused',$a,$app,'POST',$prep,
    array_replace($req,['environment'=>'production']),422,
    static fn(array $v):bool=>($v['error']??null)==='environment_release_mismatch' && !isset($v['xml']));
$t->checkModule('missing environment never falls back',$a,$app,'POST',$prep,
    array_replace($req,['environment'=>'','schemaRelease'=>'']),422,
    static fn(array $v):bool=>($v['error']??null)==='environment_or_release_missing');
$t->checkModule('fiscal date must match draft competence',$a,$app,'POST',$prep,
    array_replace($req,['fiscalDate'=>'2026-11-21']),422,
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
$partialAddress=array_replace_recursive($facts,['recipient'=>['address'=>['municipalityCode'=>'3304557']]]);
$t->checkModule('partial recipient address rejected by the library builder',$a,$app,'POST',$prep,
    array_replace($req,['facts'=>$partialAddress]),422,
    static fn(array $v):bool=>($v['error']??null)==='dps_build_rejected' && ($v['prepared']??true)===false
        && !isset($v['xml']) && ($v['details']??[])!==[]);
$streetOnly=array_replace_recursive($facts,['recipient'=>['address'=>['street'=>'Rua A']]]);
$t->checkModule('street-only recipient address is not silently dropped',$a,$app,'POST',$prep,
    array_replace($req,['facts'=>$streetOnly]),422,
    static fn(array $v):bool=>in_array('recipient_address_incomplete_or_invalid',$v['codes']??[],true)
        && !isset($v['xml']));
foreach(['numeric postal code'=>['postalCode'=>12345678],
    'numeric municipality with street'=>['municipalityCode'=>3550308,'street'=>'Rua A'],
    'unknown address key'=>['cep'=>'20040020']] as $label=>$badAddress){
    $t->checkModule('non-string or unknown recipient address value rejected: '.$label,$a,$app,'POST',$prep,
        array_replace($req,['facts'=>array_replace($facts,['recipient'=>array_replace($facts['recipient'],['address'=>$badAddress])])]),422,
        static fn(array $v):bool=>in_array('recipient_address_incomplete_or_invalid',$v['codes']??[],true)
            && ($v['prepared']??true)===false && !isset($v['xml']));
}
$t->checkModule('empty recipient address object is treated as absent',$a,$app,'POST',$prep,
    array_replace($req,['facts'=>array_replace($facts,['recipient'=>array_replace($facts['recipient'],['address'=>[]])])]),200,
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
$t->finish();
