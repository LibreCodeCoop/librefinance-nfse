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
// ---- Internal fiscal certificate resolver (synthetic files, no route, no fiscal call) ----
$failures=[];
$expect=static function(string $label,bool $cond) use (&$failures):void{
    echo ($cond?'ok - ':'not ok - ').$label.PHP_EOL;
    if(!$cond){$failures[]=$label;}
};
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
    $receiptJson='{"chaveAcesso":"SYNTHETICKEY0001","nNFSe":"1","dataHoraProcessamento":"2026-11-20T10:00:00-03:00"}';
    $fake=new class implements \LibreCodeCoop\NfsePHP\Contracts\HttpTransportInterface{
        /** @var list<string> */ public array $log=[];
        /** @var list<mixed> */ public array $script=[];
        public ?\Closure $onWire=null;
        public function request(\LibreCodeCoop\NfsePHP\Dto\HttpRequestData $r):\LibreCodeCoop\NfsePHP\Dto\HttpResponseData{
            $this->log[]=strtoupper($r->method).' '.parse_url($r->url,PHP_URL_PATH);
            if($this->onWire!==null){($this->onWire)();}
            $next=array_shift($this->script)??[500,'{}'];
            if($next instanceof \Throwable){throw $next;}
            return new \LibreCodeCoop\NfsePHP\Dto\HttpResponseData($next[0],$next[1]);
        }
    };
    $dps=new \LibreCodeCoop\NfsePHP\Dto\DpsData(cnpjPrestador:$cnpj,municipioIbge:'3304557',itemListaServico:'01.01',
        valorServico:'100.00',aliquota:'2.00',discriminacao:'Synthetic development-only work',
        tipoAmbiente:2,versaoAplicativo:'librefinance-nfse',numeroDps:'7',dataCompetencia:'2026-11-20',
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
    $sexpect('production environment refused even when enabled',
        $scode(static fn()=>$mk(true,$fake)->submit($sbind('production'),$dps,$persist))==='restricted_environment_required'&&$fake->log===[]);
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
        [200,'{"chaveAcesso":"OTHERKEY0002","nNFSe":"1","dataHoraProcessamento":"2026-11-20T10:00:00-03:00"}']];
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
    $preparedXml=(new \LibreCodeCoop\NfsePHP\Xml\XmlBuilder())->buildDps($dps,'20261020');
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
            hash('sha256','synthetic-draft-'.$draft.'-'.$tag),4,'synthetic-ref-1',$cnpj,'restricted','20261020','lfdbtest');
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
    $t->checkModule('outsider cannot submit',$b,$app,'POST',$sub,$subReq,404);
    $t->checkModule('outsider cannot read status',$b,$app,'GET',$stat,null,404);
    $t->checkModule('outsider cannot consult',$b,$app,'POST',$cons,null,404);
    $t->check('grant viewer for submission check',$a,'POST',$base.'/members',['uid'=>$b,'role'=>'viewer'],200);
    $t->checkModule('viewer cannot submit',$b,$app,'POST',$sub,$subReq,403);
    $t->checkModule('viewer cannot consult',$b,$app,'POST',$cons,null,403);
    $t->checkModule('viewer can read submission status',$b,$app,'GET',$stat,null,200);
    $t->check('revoke viewer after submission check',$a,'DELETE',$base.'/members/'.$b,null,200);
    $t->check('disable NFS-e before submission check',$a,'PUT',$base.'/modules/librefinance_nfse',['enabled'=>false],200);
    $t->checkModule('disabled module refuses submission',$a,$app,'POST',$sub,$subReq,403);
    $t->check('reactivate NFS-e after submission check',$a,'PUT',$base.'/modules/librefinance_nfse',['enabled'=>true],200);
    $t->checkModule('submission checks left drafts unchanged',$a,$app,'GET',$base.'/drafts',null,200,
        static fn(array $v):bool=>json_encode($v)===json_encode($list));
    $sexpect('all issue-specific submission assertions executed',$submissionChecks>=30);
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
if($failures!==[]){throw new \RuntimeException('credential resolver failures: '.implode('; ',$failures));}
if(($submissionChecks??0)>=30){echo 'LF_NFSE_SUBMISSION_PASS'.PHP_EOL;}
$t->finish();
