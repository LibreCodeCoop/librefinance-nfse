<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { ref, onMounted, watch } from 'vue'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
const props=defineProps({spaceId:{type:Number,required:true},embedded:{type:Boolean,default:false}})
const base='/apps/librefinance_nfse/api/spaces/'+props.spaceId
// Business dates follow the workspace calendar the core sends with each space (core docs/DATES.md).
let spaceZone=''
const zoneToday=()=>new Date().toLocaleDateString('sv-SE',spaceZone?{timeZone:spaceZone}:{})
const today=zoneToday()
const companies=ref([])
const selectedCompanyId=ref(0)
const municipalityCode=ref('')
const competence=ref(today)
const serviceCode=ref('')
const description=ref('')
const amount=ref('')
const drafts=ref([])
const nextAfterId=ref(null)
const busy=ref(false)
const canEdit=ref(false)
const error=ref('')
// The daily work comes first; the fiscal set-up is a tab of its own.
const tabs={notes:'Notas',reports:'Relatórios',settings:'Configuração fiscal'}
const tab=ref('notes')
const statusLabels={draft:'rascunho',prepared:'pronta para enviar',submitting:'em envio',submitted:'enviada',uncertain:'aguardando confirmação da SEFIN',
  accepted:'autorizada',rejected:'rejeitada',cancelled:'cancelada',substituted:'substituída',discarded:'descartada',failed:'falhou',pending:'pendente'}
const statusLabel=status=>statusLabels[status]||status
const day=value=>/^\d{4}-\d{2}-\d{2}$/.test(String(value))?String(value).split('-').reverse().join('/'):value
const success=ref('')
function money(minor){return new Intl.NumberFormat('pt-BR',{style:'currency',currency:'BRL'}).format(Number(minor)/100)}
function minor(value){
  const m=String(value).trim().match(/^(\d{1,10})(?:[.,](\d{1,2}))?$/)
  if (!m) throw new Error('Valor inválido')
  const result=Number(m[1])*100+Number((m[2]||'').padEnd(2,'0'))
  if(!Number.isSafeInteger(result)||result<1||result>9000000000000) throw new Error('Valor fora do limite')
  return result
}
async function api(path,method='GET',data){
  return (await axios({url:generateUrl(base+path),method,data})).data
}
async function load(){
  try {
    const [r, spaces, legalEntities]=await Promise.all([api('/drafts'),axios.get(generateUrl('/apps/librefinance/api/spaces')),
      axios.get(generateUrl('/apps/librefinance/api/spaces/'+props.spaceId+'/companies'))])
    drafts.value=r.drafts;nextAfterId.value=r.nextAfterId
    companies.value=legalEntities.data.companies.filter(c=>c.active && c.country==='BR' && /^[0-9]{14}$/.test(c.tax_id))
    if(!companies.value.some(c=>c.id===Number(selectedCompanyId.value))) selectedCompanyId.value=companies.value.length===1?companies.value[0].id:0
    const space=spaces.data.spaces.find(s=>Number(s.id)===props.spaceId)
    canEdit.value=['owner','manager','operator'].includes(space?.role)
    spaceZone=space?.timezone||''
    const spaceToday=zoneToday()
    if(spaceToday!==today){
      if(competence.value===today)competence.value=spaceToday
      if(paramCompetence.value===today)paramCompetence.value=spaceToday
      if(taxForm.value.effectiveFrom===today)taxForm.value.effectiveFrom=spaceToday
      if(report.value.competence===today.slice(0,7))report.value.competence=spaceToday.slice(0,7)
    }
  } catch(e){error.value=e.response?.data?.error||e.message}
}
async function more(){
  if(!nextAfterId.value)return
  const r=await api('/drafts?afterId='+nextAfterId.value)
  drafts.value.push(...r.drafts);nextAfterId.value=r.nextAfterId
}
async function create(){
  if(busy.value)return
  busy.value=true;error.value='';success.value=''
  try {
    const selected=companies.value.find(c=>c.id===Number(selectedCompanyId.value))
    if(!selected)throw new Error('Selecione uma empresa prestadora cadastrada.')
    await api('/drafts','POST',{
      operationKey:'nfse:draft:'+crypto.randomUUID(),
      issuerCnpj:selected.tax_id,companyId:selected.id,municipalityCode:municipalityCode.value,
      competence:competence.value,serviceCode:serviceCode.value,
      description:description.value,amountMinor:minor(amount.value),
    })
    success.value='Rascunho salvo. Nenhuma nota fiscal foi emitida.'
    await load()
    description.value='';amount.value=''
  }catch(e){error.value=e.response?.data?.error||e.message}
  finally{busy.value=false}
}
// Schema 4 company settings (ported from the akaunting-nfse company profile); '' = not configured.
const fiscalStrings=['uf','municipalityName','providerPhone','providerEmail','issRetentionType','issqnImmunityType',
  'issqnResultCountry','issqnSuspensionType','issqnSuspensionProcess','emissionPolicy','pisCofinsCst',
  'pisCofinsRetentionType','ibsCbsIndFinal','ibsCbsOperationIndicator','ibsCbsIndDest','ibsCbsCst','ibsCbsClassification',
  // Schema 5: default service classification used when a draft's facts omit it.
  'defaultNationalTaxCode','defaultMunicipalTaxCode','defaultNbs','defaultIssRate']
// TSTipoRetPISCofins (identical in the DPS XSDs 1.01 and 1.02).
const pisCofinsRetentionLabels={0:'0 · PIS/COFINS/CSLL não retidos',1:'1 · PIS/COFINS retidos',2:'2 · PIS/COFINS não retidos',
  3:'3 · PIS/COFINS/CSLL retidos',4:'4 · PIS/COFINS retidos, CSLL não retido',5:'5 · PIS retido, COFINS/CSLL não retidos',
  6:'6 · COFINS retido, PIS/CSLL não retidos',7:'7 · PIS não retido, COFINS/CSLL retidos',
  8:'8 · PIS/COFINS não retidos, CSLL retido',9:'9 · COFINS não retido, PIS/CSLL retidos'}
const emptyProfile=()=>({simplesOption:'',simplesApuration:'',specialRegime:'',issqnTaxation:'',
  serviceCode:'',municipalityCode:'',municipalRegistration:'',credentialRef:'',environment:'restricted',dpsSeries:'00001',
  ...Object.fromEntries(fiscalStrings.map(k=>[k,''])),emissionPolicy:'manual',
  providerEstablishmentConfirmed:false,ibsCbsEnabled:false,providerEstablishment:null})
const immunityLabels={1:'1 · Patrimônio, renda ou serviços uns dos outros',2:'2 · Templos de qualquer culto',
  3:'3 · Partidos, entidades sindicais, educação e assistência social',4:'4 · Livros, jornais, periódicos e papel',
  5:'5 · Fonogramas e videofonogramas musicais'}
const retentionLabels={1:'1 · Não retido',2:'2 · Retido pelo tomador',3:'3 · Retido pelo intermediário'}
const ufs=ref([])
const municipalities=ref([])
const lookupMessage=ref('')
const serviceQuery=ref('')
const serviceResults=ref([])
const nationalResults=ref([])
const paramService=ref('')
const paramCompetence=ref(today)
const paramBusy=ref(false)
const paramResult=ref(null)
async function loadUfs(){
  if(ufs.value.length||!canEdit.value)return
  try{const r=await api('/lookups/ufs');ufs.value=r.ufs
    if(r.source!=='ibge')lookupMessage.value='IBGE indisponível: lista local de UFs.'}
  catch(e){lookupMessage.value='Consulta de UFs indisponível: informe os dados manualmente.'}
}
async function loadMunicipalities(){
  municipalities.value=[]
  const uf=String(pf.value.uf||'').toUpperCase()
  if(!/^[A-Z]{2}$/.test(uf)||!canEdit.value)return
  try{const r=await api('/lookups/municipalities/'+uf)
    if(String(pf.value.uf).toUpperCase()!==uf)return
    municipalities.value=r.municipalities
    lookupMessage.value=r.source==='ibge'?'':'IBGE indisponível: municípios da tabela oficial da NFS-e (offline).'}
  catch(e){lookupMessage.value='Consulta de municípios indisponível ('+(e.response?.data?.error||e.message)+'): informe nome e código IBGE manualmente.'}
}
function pickMunicipality(code){
  const m=municipalities.value.find(x=>x.code===code)
  if(m){pf.value.municipalityCode=m.code;pf.value.municipalityName=m.name}
}
async function searchServices(){
  const q=String(serviceQuery.value).trim()
  try{
    serviceResults.value=(await api('/lookups/lc116-services?limit=30&q='+encodeURIComponent(q))).services
    nationalResults.value=q.length>=2?(await api('/lookups/national-services?limit=30&q='+encodeURIComponent(q))).services:[]
  }catch(e){error.value=e.response?.data?.error||e.message}
}
async function consultParameters(){
  if(paramBusy.value)return
  const company=selectedIssuer()
  if(!company)return
  paramBusy.value=true;paramResult.value=null;error.value=''
  const seq=profileSeq
  try{
    const r=await api(companyPath()+'/municipal-parameters','POST',{issuerCnpj:company.tax_id,
      municipalityCode:pf.value.municipalityCode,serviceCode:String(paramService.value).replace(/\D/g,''),competence:paramCompetence.value})
    if(seq===profileSeq)paramResult.value=r
  }catch(e){if(seq===profileSeq)error.value=e.response?.data?.error||e.message}
  finally{paramBusy.value=false}
}
const environmentLabels={restricted:'produção restrita',production:'produção'}
function environmentLabel(env){return environmentLabels[env]||env}
const pf=ref(emptyProfile())
const readiness=ref(null)
const numbering=ref(null)
const syncBusy=ref(false)
const syncMessage=ref('')
const lastIssued=ref('')
const profileBusy=ref(false)
const profileLoading=ref(false)
let profileSeq=0
function companyPath(){return '/companies/'+Number(selectedCompanyId.value)}
function selectedIssuer(){return companies.value.find(c=>c.id===Number(selectedCompanyId.value))}
async function loadProfile(){
  // Reset first: values of a previously selected company must never be saved for another.
  const seq=++profileSeq
  readiness.value=null;pf.value=emptyProfile();numbering.value=null;syncMessage.value=''
  const company=selectedIssuer()
  if(!company){profileLoading.value=false;return}
  profileLoading.value=true // form stays locked so edits cannot be overwritten by the fetched profile
  const path='/companies/'+company.id,query='?issuerCnpj='+encodeURIComponent(company.tax_id)
  try {
    const p=(await api(path+'/issuer-profile'+query)).profile
    const r=await api(path+'/issuer-readiness'+query)
    if(seq!==profileSeq)return // stale response for a company no longer selected
    if(p){pf.value={simplesOption:p.simplesOption,simplesApuration:p.simplesApuration||'',
      specialRegime:p.specialRegime,issqnTaxation:p.issqnTaxation,serviceCode:p.serviceCode,
      municipalityCode:p.municipalityCode,municipalRegistration:p.municipalRegistration||'',
      credentialRef:p.credentialRef,environment:p.environment||'restricted',dpsSeries:p.dpsSeries||'00001',
      ...Object.fromEntries(fiscalStrings.map(k=>[k,p[k]??''])),emissionPolicy:p.emissionPolicy||'manual',
      providerEstablishmentConfirmed:p.providerEstablishmentConfirmed===true,ibsCbsEnabled:p.ibsCbsEnabled===true,
      providerEstablishment:p.providerEstablishment||null}}
    readiness.value=r
    if(canEdit.value){
      loadUfs();loadMunicipalities()
      const n=await api(path+'/dps-numbering'+query)
      if(seq===profileSeq)numbering.value=n
    }
  } catch(e){if(seq===profileSeq)error.value=e.response?.data?.error||e.message}
  finally{if(seq===profileSeq)profileLoading.value=false}
}
async function saveProfile(){
  if(profileBusy.value)return
  profileBusy.value=true;error.value='';success.value=''
  try {
    const selected=companies.value.find(c=>c.id===Number(selectedCompanyId.value))
    if(!selected)throw new Error('Selecione uma empresa prestadora cadastrada.')
    const v=pf.value
    const series=String(v.dpsSeries).trim()
    if(!/^\d{1,5}$/.test(series)||Number(series)<1||Number(series)>49999)throw new Error('Série da DPS inválida: informe um número de 1 a 49999.')
    const startSeq=profileSeq // selection generation that started this save
    // Every setting is sent ('' clears it); details that do not apply are sent empty, as the server clears them.
    const fiscal=Object.fromEntries(fiscalStrings.map(k=>[k,String(v[k]??'').trim()]))
    if(v.issqnTaxation!=='1'){fiscal.issqnSuspensionType='';fiscal.issqnSuspensionProcess=''}
    if(v.issqnTaxation!=='2')fiscal.issqnImmunityType=''
    if(v.issqnTaxation!=='3')fiscal.issqnResultCountry=''
    if(!v.ibsCbsEnabled)for(const k of ['ibsCbsIndFinal','ibsCbsOperationIndicator','ibsCbsIndDest','ibsCbsCst','ibsCbsClassification'])fiscal[k]=''
    await api(companyPath()+'/issuer-profile','POST',{issuerCnpj:selected.tax_id,
      municipalityCode:v.municipalityCode,serviceCode:v.serviceCode,simplesOption:v.simplesOption,
      simplesApuration:v.simplesOption==='3'?(v.simplesApuration||null):null,specialRegime:v.specialRegime,
      issqnTaxation:v.issqnTaxation,credentialRef:v.credentialRef,
      municipalRegistration:v.municipalRegistration||null,environment:v.environment,dpsSeries:series,
      ...fiscal,providerEstablishmentConfirmed:v.providerEstablishmentConfirmed===true,ibsCbsEnabled:v.ibsCbsEnabled===true})
    // Completion only affects the UI if the same company selection is still active.
    if(startSeq===profileSeq&&selected.id===Number(selectedCompanyId.value)){
      success.value='Perfil salvo como nova revisão. Nenhuma nota fiscal foi emitida.'
      await loadProfile()
    }
  }catch(e){error.value=e.response?.data?.error||e.message}
  finally{profileBusy.value=false}
}
async function syncNumbering(){
  if(syncBusy.value)return
  const company=selectedIssuer()
  if(!company)return
  syncBusy.value=true;error.value='';syncMessage.value=''
  const seq=profileSeq
  try {
    const r=await api('/companies/'+company.id+'/dps-numbering/sync','POST',{issuerCnpj:company.tax_id})
    if(seq!==profileSeq)return
    syncMessage.value=(r.highestUsed===null
      ?'Nenhum número usado encontrado na SEFIN a partir do '+r.previousNextNumber+'.'
      :'A SEFIN já tem DPS até o número '+r.highestUsed+'.')
      +' Próximo número: '+r.nextNumber+'.'
      +(r.complete?'':' Verificação parcial ('+r.code+'): sincronize de novo.')
    numbering.value={...numbering.value,nextNumber:r.nextNumber}
  } catch(e){if(seq===profileSeq)error.value=e.response?.data?.error||e.message}
  finally{syncBusy.value=false}
}
async function saveLastIssued(){
  if(syncBusy.value)return
  const company=selectedIssuer()
  if(!company)return
  const value=String(lastIssued.value).trim()
  if(!/^\d{1,10}$/.test(value)){error.value='Informe o número da última DPS emitida (somente dígitos).';return}
  syncBusy.value=true;error.value='';syncMessage.value=''
  const seq=profileSeq
  try {
    const r=await api('/companies/'+company.id+'/dps-numbering','PUT',{issuerCnpj:company.tax_id,lastIssuedNumber:Number(value)})
    if(seq!==profileSeq)return
    numbering.value=r;lastIssued.value=''
    syncMessage.value='Número salvo. Próximo número: '+r.nextNumber+'.'
  } catch(e){if(seq===profileSeq)error.value=e.response?.data?.error||e.message}
  finally{syncBusy.value=false}
}
watch(selectedCompanyId,loadProfile)
// Category issuance policy and tax fiscal associations (akaunting-nfse settings), operator only.
const modeLabels={issue:'Emitir NFS-e',do_not_issue:'Não emitir NFS-e'}
const identityLabels={issqn:'ISSQN',pis:'PIS',cofins:'COFINS',csll:'CSLL',irrf:'IRRF',cp:'CP (INSS)',ibs:'IBS',cbs:'CBS'}
const roleLabels={provider_due:'Devido pelo prestador',withheld_by_payer:'Retido pelo tomador',estimated_disclosure:'Estimativa (transparência)'}
const policyCategories=ref([])
const policyForm=ref({categoryId:0,mode:'issue',justification:''})
const policyHistoryId=ref(0)
const taxAssociations=ref([])
const taxCatalog=ref(null)
const taxRules=ref(null)
const taxForm=ref({associationId:0,taxCode:'',identity:'',role:'',effectiveFrom:today,justification:''})
const policyBusy=ref(false)
let policySeq=0
function issuerQuery(company){return '?issuerCnpj='+encodeURIComponent(company.tax_id)}
async function loadPolicies(){
  const seq=++policySeq
  policyCategories.value=[];taxAssociations.value=[];taxCatalog.value=null;taxRules.value=null
  policyForm.value={categoryId:0,mode:'issue',justification:''};policyHistoryId.value=0;resetTaxForm()
  const company=selectedIssuer()
  if(!company||!canEdit.value)return
  try{
    const path=companyPath(),query=issuerQuery(company)
    const [c,t,k]=await Promise.all([api(path+'/category-issuance'+query),api(path+'/tax-associations'+query),
      api(path+'/tax-associations/catalog'+query)])
    if(seq!==policySeq)return
    policyCategories.value=c.categories;taxAssociations.value=t.associations;taxRules.value=t.taxes;taxCatalog.value=k
  }catch(e){if(seq===policySeq)error.value=e.response?.data?.error||e.message}
}
function justificationOk(text){const n=String(text).trim().length;return n>=12&&n<=4000}
async function savePolicy(){
  if(policyBusy.value)return
  const company=selectedIssuer()
  if(!company)return
  const v=policyForm.value
  if(!justificationOk(v.justification)){error.value='Informe uma justificativa de 12 a 4000 caracteres.';return}
  policyBusy.value=true;error.value='';success.value=''
  const seq=policySeq
  try{
    await api(companyPath()+'/category-issuance','POST',{issuerCnpj:company.tax_id,categoryId:Number(v.categoryId),
      mode:v.mode,justification:v.justification})
    if(seq!==policySeq)return
    success.value='Regra de emissão registrada para a categoria. O histórico anterior foi preservado.'
    await loadPolicies()
  }catch(e){if(seq===policySeq)error.value=e.response?.data?.error||e.message}
  finally{policyBusy.value=false}
}
function resetTaxForm(){taxForm.value={associationId:0,taxCode:'',identity:'',role:'',effectiveFrom:zoneToday(),justification:''}}
// The server refuses a revision starting before today (workspace calendar) or on/before the current start once that has begun.
const brazilToday=zoneToday
function dayAfter(ymd){const d=new Date(ymd+'T00:00:00Z');d.setUTCDate(d.getUTCDate()+1);return d.toISOString().slice(0,10)}
function startRevision(a){const t=brazilToday(),next=dayAfter(a.current.effectiveFrom)
  taxForm.value={associationId:a.current.id,taxCode:a.taxCode,identity:a.current.identity,
  role:a.current.role,effectiveFrom:next>t?next:t,justification:''}}
async function saveTaxAssociation(){
  if(policyBusy.value)return
  const company=selectedIssuer()
  if(!company)return
  const v=taxForm.value
  if(!justificationOk(v.justification)){error.value='Informe uma justificativa de 12 a 4000 caracteres.';return}
  policyBusy.value=true;error.value='';success.value=''
  const seq=policySeq
  const body={issuerCnpj:company.tax_id,identity:v.identity,role:v.role,effectiveFrom:v.effectiveFrom,justification:v.justification}
  try{
    if(v.associationId)await api(companyPath()+'/tax-associations/'+v.associationId,'PATCH',body)
    else await api(companyPath()+'/tax-associations','POST',{...body,taxCode:v.taxCode})
    if(seq!==policySeq)return
    success.value=v.associationId?'Associação retificada. A revisão anterior foi preservada.':'Associação fiscal confirmada. Nenhum imposto ou documento foi alterado.'
    await loadPolicies()
  }catch(e){if(seq===policySeq)error.value=e.response?.data?.error||e.message}
  finally{policyBusy.value=false}
}
function when(ts){return new Date(ts*1000).toLocaleString('pt-BR')}
watch(selectedCompanyId,loadPolicies)
// Approximate tax sources (Lei 12.741/2012, akaunting-nfse "fontes e versões"), operator only, append-only.
const sourceKindLabels={independent_estimate:'Estimativa de instituição independente',taxpayer_declaration:'Declaração fundamentada do contribuinte',documented_zero:'Zero documentado'}
const simplesLabels={1:'1 · Não optante',2:'2 · MEI',3:'3 · ME/EPP (Simples Nacional)'}
const approxSources=ref([])
const approxMeta=ref(null)
const emptyApprox=()=>({nationalServiceCode:'',simplesOption:'',competenceFrom:zoneToday(),competenceUntil:'',sourceKind:'',
  sourceName:'',sourceVersion:'',sourceReference:'',federalPercent:'',statePercent:'',municipalPercent:''})
const approxForm=ref(emptyApprox())
const approxBusy=ref(false)
let approxSeq=0
async function loadApproximate(page=1){
  const seq=++approxSeq
  if(page===1){approxSources.value=[];approxMeta.value=null}
  const company=selectedIssuer()
  if(!company||!canEdit.value)return
  try{
    const r=await api(companyPath()+'/approximate-taxes'+issuerQuery(company)+'&limit=20&page='+page)
    if(seq!==approxSeq)return
    approxSources.value=r.sources;approxMeta.value=r.meta
  }catch(e){if(seq===approxSeq)error.value=e.response?.data?.error||e.message}
}
async function saveApproximate(){
  if(approxBusy.value)return
  const company=selectedIssuer()
  if(!company)return
  const v=approxForm.value
  if(v.sourceKind==='documented_zero'&&[v.federalPercent,v.statePercent,v.municipalPercent].some(p=>Number(String(p).replace(',','.'))!==0)){
    error.value='Zero documentado exige os três percentuais iguais a zero.';return}
  approxBusy.value=true;error.value='';success.value=''
  const seq=approxSeq
  try{
    await api(companyPath()+'/approximate-taxes','POST',{issuerCnpj:company.tax_id,...v})
    if(seq!==approxSeq)return
    success.value='Fonte de tributos aproximados registrada. As versões anteriores foram preservadas.'
    approxForm.value=emptyApprox()
    await loadApproximate()
  }catch(e){if(seq===approxSeq)error.value=e.response?.data?.error||e.message}
  finally{approxBusy.value=false}
}
watch(selectedCompanyId,()=>loadApproximate())
// The apuration regime only applies to ME/EPP; the select is disabled otherwise, so clear it.
watch(()=>pf.value.simplesOption,(option)=>{if(option!=='3')pf.value.simplesApuration=''})
watch(()=>pf.value.uf,(uf,old)=>{if(String(uf).toUpperCase()!==String(old||'').toUpperCase())loadMunicipalities()})
// The server keeps an establishment confirmation only for an unchanged CNPJ and municipality.
watch(()=>pf.value.municipalityCode,(code)=>{if(code!==(pf.value.providerEstablishment?.municipalityCode??code))pf.value.providerEstablishmentConfirmed=false})
// NFS-e from a sales invoice (by invoice id): emit, see status, submit, discard, cancel, substitute.
const invId=ref('')
const invNumber=ref('')
// People know an invoice by its number; the routes take its id.
async function invoiceIdOf(number){
  const wanted=String(number).trim().toLowerCase()
  const r=await axios.get(generateUrl('/apps/librefinance/api/spaces/'+props.spaceId+'/invoices')+'?kind=invoice&search='+encodeURIComponent(String(number).trim()))
  const found=(r.data.invoices||[]).filter(i=>String(i.number).trim().toLowerCase()===wanted)
  if(!found.length)throw new Error('Não há fatura de venda com o número '+number+'.')
  if(found.length>1)throw new Error('Há mais de uma fatura de venda com o número '+number+'. Abra a fatura em Financeiro › Faturas.')
  return Number(found[0].id)
}
const invState=ref(null)
const invFacts=ref('')
const invAuth=ref({restricted:false,production:false})
const invCancel=ref({reasonCode:'1',reason:''})
const invSubst=ref({reasonCode:'01',reason:''})
const invBusy=ref(false)
function invPath(){return companyPath()+'/invoices/'+Number(invId.value)+'/nfse'}
async function invRun(work){
  if(invBusy.value)return
  const company=selectedIssuer()
  if(!company||!/^[1-9][0-9]*$/.test(String(invId.value).trim())){error.value='Escolha a empresa e informe o número da fatura.';return}
  invBusy.value=true;error.value='';success.value=''
  try{await work(company);invState.value=await api(invPath())}
  catch(e){error.value=e.response?.data?.error||e.message;try{invState.value=await api(invPath())}catch(_){}}
  finally{invBusy.value=false}
}
function invFactsValue(){return invFacts.value.trim()===''?{}:JSON.parse(invFacts.value)}
async function invLoad(){
  if(invBusy.value)return
  invBusy.value=true;error.value='';success.value='';invState.value=null;invId.value=''
  try{invId.value=await invoiceIdOf(invNumber.value)}
  catch(e){error.value=e.response?.data?.error||e.message;return}
  finally{invBusy.value=false}
  await invRun(async()=>{})
}
const invEmit=()=>invRun(async c=>{await api(invPath(),'POST',{issuerCnpj:c.tax_id,facts:invFactsValue()});success.value='Rascunho criado a partir da fatura.'})
const invSubmit=()=>invRun(async c=>{
  await api(invPath()+'/submit','POST',{issuerCnpj:c.tax_id,expectedProfileRevision:readiness.value?.revision||0,
    facts:invFactsValue(),authorizeRestrictedSubmission:invAuth.value.restricted===true,
    authorizeProductionSubmission:invAuth.value.production===true})
  success.value='Envio registrado; confira o estado.'})
const invDiscard=()=>invRun(async c=>{
  await api(invPath()+'/discard','POST',{issuerCnpj:c.tax_id})
  success.value='Rascunho descartado; a fatura pode ser emitida novamente.'})
const invDoCancel=()=>invRun(async c=>{
  await api(invPath()+'/cancel','POST',{issuerCnpj:c.tax_id,...invCancel.value,
    authorizeRestrictedCancellation:invAuth.value.restricted===true,authorizeProductionCancellation:invAuth.value.production===true})
  success.value='Cancelamento registrado; confira o estado.'})
const invDoSubstitute=()=>invRun(async c=>{
  await api(invPath()+'/substitute','POST',{issuerCnpj:c.tax_id,...invSubst.value,facts:invFactsValue()})
  success.value='Rascunho de substituição criado; envie-o para concluir.'})
watch(selectedCompanyId,()=>{invState.value=null})
// Saved NFS-e files of the invoice: (re)store them, and download the preserved bytes (integrity-checked).
const fileKindLabels={nfse_xml:'XML da NFS-e',danfse_pdf:'DANFSe (PDF)'}
const invStoreFiles=()=>invRun(async c=>{
  const r=await api(invPath()+'/store-files','POST',{issuerCnpj:c.tax_id})
  const codes=Object.entries(r.results||{}).map(([k,v])=>(fileKindLabels[k]||k)+': '+v)
  success.value='Arquivos processados. '+codes.join(' · ')})
async function invDownload(f){
  if(invBusy.value||!invState.value?.nfse)return
  invBusy.value=true;error.value=''
  try{
    const r=await api(companyPath()+'/drafts/'+Number(invState.value.nfse.draftId)+'/fiscal-evidence/'+Number(f.artifactId))
    const bin=atob(r.artifact.contentBase64)
    const bytes=new Uint8Array(bin.length)
    for(let i=0;i<bin.length;i++)bytes[i]=bin.charCodeAt(i)
    const url=URL.createObjectURL(new Blob([bytes],{type:r.artifact.mediaType}))
    const a=document.createElement('a')
    a.href=url;a.download=(String(f.path||'').split('/').pop())||(f.kind==='danfse_pdf'?'danfse.pdf':'nfse.xml')
    a.click();setTimeout(()=>URL.revokeObjectURL(url),1000)
  }catch(e){error.value=e.response?.data?.error||e.message}
  finally{invBusy.value=false}
}
// E-mail of the accepted NFS-e to the taker (docs/TAKER-EMAIL.md): company settings (automatic sending off by
// default), manual send / resend and log. A restricted-environment NFS-e only goes to an explicit test address.
const mailSettings=ref(null)
const mailForm=ref({autoSend:false,cc:'',bcc:'',replyTo:'',subject:'',body:''})
const mailBusy=ref(false)
const mailLog=ref([])
const mailSend=ref({testAddress:'',recipientOverride:'',overrideReason:''})
async function loadMailSettings(){
  mailSettings.value=null
  const c=selectedIssuer()
  if(!c||!canEdit.value)return
  try{
    const r=await api(companyPath()+'/mail-settings?issuerCnpj='+encodeURIComponent(c.tax_id))
    if(selectedIssuer()?.id!==c.id)return
    mailSettings.value=r
    const s=r.settings
    mailForm.value={autoSend:s.autoSend,cc:s.cc.join(', '),bcc:s.bcc.join(', '),replyTo:s.replyTo||'',
      subject:s.subject||'',body:s.body||''}
  }catch(e){error.value=e.response?.data?.error||e.message}
}
async function saveMailSettings(){
  const c=selectedIssuer()
  if(!c||mailBusy.value)return
  mailBusy.value=true;error.value='';success.value=''
  try{
    mailSettings.value=await api(companyPath()+'/mail-settings','POST',{issuerCnpj:c.tax_id,autoSend:mailForm.value.autoSend===true,
      cc:mailForm.value.cc,bcc:mailForm.value.bcc,replyTo:mailForm.value.replyTo,subject:mailForm.value.subject,body:mailForm.value.body})
    success.value='Configurações de e-mail salvas.'
  }catch(e){error.value=e.response?.data?.error||e.message}
  finally{mailBusy.value=false}
}
watch([selectedCompanyId,canEdit],()=>loadMailSettings())
async function invLoadMailLog(){
  mailLog.value=[]
  if(!canEdit.value||!invState.value?.nfse)return
  const c=selectedIssuer()
  if(!c)return
  try{mailLog.value=(await api(companyPath()+'/invoices/'+Number(invId.value)+'/nfse/email-log'+issuerQuery(c))).mails}catch(_){}
}
watch(invState,()=>invLoadMailLog())
// The recipient the server will use: the test address (restricted), the override, else the taker's (the last
// address the log shows for this NFS-e, if any; the server resolves contact e-mail, else the DPS toma/email).
function invEmailRecipient(){
  const v=mailSend.value
  if(invState.value?.nfse?.environment!=='production')return v.testAddress.trim()
  if(v.recipientOverride.trim()!=='')return v.recipientOverride.trim()
  const last=mailLog.value.find(m=>m.recipientSource==='contact'||m.recipientSource==='dps')
  return last?.recipient?last.recipient+' (e-mail do tomador)':'o e-mail do tomador (cadastro do contato, senão o da DPS)'
}
function invEmail(){
  if(invBusy.value)return
  const nfse=invState.value?.nfse
  const label='NFS-e '+(nfse?.nfseNumber||'')+(nfse?.environment!=='production'?' [HOMOLOGAÇÃO]':'')
  // Sending to a customer is an outward action: the operator confirms the recipient before confirmSend is sent.
  if(!window.confirm('Enviar a '+label.trim()+' (DANFSe e XML) por e-mail para '+invEmailRecipient()+'?'))return
  return invEmailConfirmed()
}
const invEmailConfirmed=()=>invRun(async c=>{
  const restricted=invState.value?.nfse?.environment!=='production'
  const v=mailSend.value
  const body={issuerCnpj:c.tax_id,confirmSend:true}
  if(restricted)body.testAddress=v.testAddress
  else if(v.recipientOverride.trim()!==''){body.recipientOverride=v.recipientOverride;body.overrideReason=v.overrideReason}
  try{
    const r=await api(invPath()+'/email','POST',body)
    success.value='E-mail enviado para '+r.mail.recipient+'.'
  }catch(e){
    const mail=e.response?.data?.mail
    if(mail)throw new Error('Falha no envio ('+mail.errorCode+'); registrado no histórico.')
    throw e
  }})
// Bulk NFS-e from invoices (comma-separated ids, at most 50), the monthly report and the read-only ADN sync.
const bulk=ref({ids:'',mode:'emit',restricted:false,production:false})
const bulkResult=ref(null)
const bulkRuns=ref([])
const bulkBusy=ref(false)
const bulkOutcomeLabels={created:'rascunho criado',replayed:'já existente',accepted:'autorizada',rejected:'rejeitada',
  pending:'aguardando consulta',skipped:'ignorada',not_prepared:'não preparada',not_attempted:'não tentada',error:'erro'}
const bulkNumbers=ref({})
async function bulkIds(){
  const numbers=[...new Set(String(bulk.value.ids).split(/[\n,;]+/).map(x=>x.trim()).filter(x=>x!==''))]
  if(numbers.length>50)throw new Error('Informe até 50 faturas por lote.')
  const ids=await Promise.all(numbers.map(invoiceIdOf))
  bulkNumbers.value=Object.fromEntries(ids.map((id,i)=>[id,numbers[i]]))
  return ids.join(',')
}
async function bulkLoadRuns(){
  const c=selectedIssuer();if(!c)return
  try{bulkRuns.value=(await api(companyPath()+'/invoice-nfse/bulk-runs'+issuerQuery(c)+'&limit=5')).runs}catch(e){bulkRuns.value=[]}
}
async function bulkRun(){
  const c=selectedIssuer()
  if(bulkBusy.value||!c)return
  bulkBusy.value=true;error.value='';success.value='';bulkResult.value=null
  try{
    const body={issuerCnpj:c.tax_id,mode:bulk.value.mode,documentIds:await bulkIds(),facts:invFactsValue()}
    if(bulk.value.mode==='submit')Object.assign(body,{expectedProfileRevision:readiness.value?.revision||0,
      authorizeRestrictedSubmission:bulk.value.restricted===true,authorizeProductionSubmission:bulk.value.production===true})
    bulkResult.value=await api(companyPath()+'/invoice-nfse/bulk','POST',body)
    success.value='Lote processado ('+bulkResult.value.requested+' faturas).'
    await bulkLoadRuns()
  }catch(e){error.value=e.response?.data?.error||e.message}
  finally{bulkBusy.value=false}
}
const report=ref({competence:today.slice(0,7),environment:'production'})
const reportData=ref(null)
async function loadReport(){
  const c=selectedIssuer();if(!c)return
  error.value='';reportData.value=null
  try{reportData.value=await api(companyPath()+'/nfse-report'+issuerQuery(c)+'&competence='+encodeURIComponent(report.value.competence)
    +'&environment='+encodeURIComponent(report.value.environment))}catch(e){error.value=e.response?.data?.error||e.message}
}
// Through axios (Nextcloud request token), then saved from a blob.
async function downloadReportCsv(){
  const c=selectedIssuer();if(!c)return
  error.value=''
  try{
    const r=await axios({url:generateUrl(base+companyPath()+'/nfse-report')+issuerQuery(c)+'&competence='
      +encodeURIComponent(report.value.competence)+'&environment='+encodeURIComponent(report.value.environment)+'&format=csv',
      method:'GET',responseType:'blob'})
    const url=URL.createObjectURL(r.data)
    const a=document.createElement('a')
    a.href=url;a.download='nfse-'+report.value.environment+'-'+report.value.competence+'.csv'
    a.click();setTimeout(()=>URL.revokeObjectURL(url),1000)
  }catch(e){error.value=e.response?.status?('HTTP '+e.response.status):e.message}
}
const adnState=ref(null)
const adnDocs=ref([])
const adnBusy=ref(false)
async function adnLoad(){
  const c=selectedIssuer();if(!c)return
  try{
    adnState.value=await api(companyPath()+'/adn/status'+issuerQuery(c))
    adnDocs.value=(await api(companyPath()+'/adn/documents'+issuerQuery(c)+'&role=emitted&notKnownOnly=1&limit=50')).documents
  }catch(e){error.value=e.response?.data?.error||e.message}
}
async function adnSync(){
  const c=selectedIssuer()
  if(adnBusy.value||!c)return
  adnBusy.value=true;error.value='';success.value=''
  try{
    const r=await api(companyPath()+'/adn/sync','POST',{issuerCnpj:c.tax_id})
    success.value='ADN: '+r.stored+' documento(s) novo(s), NSU '+r.startNsu+' → '+r.lastNsu+(r.finished?' (fim da distribuição).':' (há mais: sincronize de novo).')
    await adnLoad()
  }catch(e){error.value=e.response?.data?.error||e.message}
  finally{adnBusy.value=false}
}
watch(selectedCompanyId,()=>{bulkResult.value=null;bulkRuns.value=[];reportData.value=null;adnState.value=null;adnDocs.value=[]})
// The folder and file name of the saved XML/PDF come from the core's file layout (kind NFS-e), one template for both.
const fileLayoutHref=generateUrl('/apps/librefinance/')+'?view=fileSettings&spaceId='+props.spaceId
onMounted(load)
</script>
<template>
  <main class="lfn-main">
    <header class="lfn-header">
      <div>
        <p class="lfn-eyebrow">Financeiro e fiscal</p>
        <h1>NFS-e Nacional</h1>
        <p class="lfn-hint">Consulte e emita as notas de serviço das faturas de venda.</p>
      </div>
      <a v-if="!embedded" :href="generateUrl('/apps/librefinance/')">Voltar ao LibreFinance</a>
      <label v-if="companies.length" class="lfn-company">Empresa prestadora<select v-model.number="selectedCompanyId" data-test="company-select">
        <option :value="0" disabled>Selecione a empresa cadastrada</option>
        <option v-for="company in companies" :key="company.id" :value="company.id">{{company.legal_name}} · {{company.tax_id}}</option>
      </select></label>
    </header>
    <p v-if="error" role="alert" class="lfn-error">{{error}}</p>
    <p v-if="success" role="status" class="lfn-success">{{success}}</p>
    <nav class="lfn-tabs" role="tablist" aria-label="Seções da NFS-e">
      <button v-for="(label,id) in tabs" :id="'lfn-tab-'+id" :key="id" type="button" role="tab" :aria-selected="tab===id"
        :aria-controls="'lfn-panel-'+id" @click="tab=id">{{label}}</button>
    </nav>
    <div v-show="tab==='notes'" id="lfn-panel-notes" role="tabpanel" aria-labelledby="lfn-tab-notes">
    <p v-if="companies.length && !Number(selectedCompanyId)" class="lfn-hint">Escolha a empresa prestadora para ver as notas.</p>
    <section v-if="Number(selectedCompanyId)" class="lfn-panel" data-test="invoice-nfse">
      <h2>NFS-e de uma fatura de venda</h2>
      <p class="lfn-hint">Você também emite a nota abrindo a fatura em Financeiro › Faturas.</p>
      <form class="lfn-form" @submit.prevent="invLoad">
        <label>Número da fatura<input v-model.trim="invNumber" maxlength="80" required placeholder="Ex.: FAT-0038"></label>
        <button type="submit" :disabled="invBusy">Consultar</button>
      </form>
      <template v-if="invState">
        <p v-if="invState.nfse" data-test="invoice-nfse-status">Estado: <strong>{{statusLabel(invState.nfse.status)}}</strong>
          ({{invState.nfse.environment ? environmentLabel(invState.nfse.environment) : 'ainda não enviada'}}) · rascunho {{invState.nfse.draftId}}
          <span v-if="invState.nfse.nfseNumber"> · NFS-e {{invState.nfse.nfseNumber}}</span>
          <span v-if="invState.nfse.accessKey"> · chave {{invState.nfse.accessKey}}</span>
          <span v-if="invState.nfse.environment==='restricted'"> · produção restrita, sem validade fiscal</span></p>
        <ul v-if="invState.nfse && invState.nfse.sefinErrors && invState.nfse.sefinErrors.length" class="lfn-error" data-test="invoice-nfse-sefin-errors">
          <li v-for="e in invState.nfse.sefinErrors" :key="e.code+e.description"><strong>{{e.code}}</strong> {{e.description}}</li></ul>
        <p v-if="invState.nfse && invState.nfse.cancellation" data-test="invoice-nfse-cancellation">Cancelamento: <strong>{{statusLabel(invState.nfse.cancellation.status)}}</strong>
          <span v-if="invState.nfse.cancellation.errorCode"> ({{invState.nfse.cancellation.errorCode}})</span>
          <span v-if="invState.nfse.cancellation.status==='rejected'"> · corrija a justificativa e envie novamente</span></p>
        <ul v-if="invState.nfse && invState.nfse.cancellation && invState.nfse.cancellation.sefinErrors.length" class="lfn-error" data-test="invoice-nfse-cancel-sefin-errors">
          <li v-for="e in invState.nfse.cancellation.sefinErrors" :key="e.code+e.description"><strong>{{e.code}}</strong> {{e.description}}</li></ul>
        <p v-else>Nenhuma NFS-e ativa para esta fatura.</p>
        <p v-if="invState.pendingSubstitution">Substituição pendente: {{statusLabel(invState.pendingSubstitution.status)}} (rascunho {{invState.pendingSubstitution.draftId}})</p>
        <div v-if="invState.files && invState.files.length" data-test="invoice-nfse-files"><p>Arquivos no Nextcloud:</p><ul>
          <li v-for="f in invState.files" :key="f.artifactId">{{fileKindLabels[f.kind]||f.kind}} · {{f.status==='stored'?'salvo':f.status}}
            <code v-if="f.path">{{f.path}}</code><span v-if="f.errorCode"> ({{f.errorCode}})</span>
            <button v-if="canEdit" type="button" :disabled="invBusy" @click="invDownload(f)">Baixar</button></li></ul></div>
        <details><summary>Histórico ({{invState.history.length}})</summary><ul>
          <li v-for="h in invState.history" :key="h.id">#{{h.id}} {{h.kind}} · {{statusLabel(h.status)}} · {{h.accessKey || '—'}}
            <span v-for="e in (h.sefinErrors||[])" :key="e.code+e.description"> · <strong>{{e.code}}</strong> {{e.description}}</span></li></ul></details>
        <template v-if="canEdit">
          <details class="lfn-advanced"><summary>Dados fiscais só desta nota (avançado)</summary>
            <label class="lfn-form">Fatos fiscais (JSON opcional: nationalTaxCode, nbs, issRate, ibsCbs, recipient.address…)
              <textarea v-model="invFacts" rows="3" spellcheck="false"></textarea></label>
          </details>
          <p class="lfn-form"><label><input type="checkbox" v-model="invAuth.restricted"> Autorizo o envio/cancelamento</label>
            <label><input type="checkbox" v-model="invAuth.production"> Autorizo em produção (validade fiscal)</label></p>
          <button v-if="invState.actions.emit" type="button" :disabled="invBusy" @click="invEmit">Emitir a partir da fatura</button>
          <button v-if="invState.actions.submit" type="button" :disabled="invBusy" @click="invSubmit">Enviar</button>
          <button v-if="invState.actions.discard" type="button" :disabled="invBusy" @click="invDiscard">Descartar rascunho</button>
          <button v-if="invState.actions.storeFiles" type="button" :disabled="invBusy" @click="invStoreFiles" data-test="invoice-nfse-store-files">Salvar XML e PDF no Nextcloud</button>
          <form v-if="invState.nfse && invState.nfse.status==='accepted'" class="lfn-form" @submit.prevent="invEmail" data-test="invoice-nfse-email">
            <template v-if="invState.nfse.environment!=='production'">
              <p class="lfn-hint">Produção restrita: a nota não é enviada ao tomador, só a um endereço de teste (assunto marcado [HOMOLOGAÇÃO]).</p>
              <label>Endereço de teste<input v-model.trim="mailSend.testAddress" type="email" required maxlength="254"></label>
            </template>
            <template v-else>
              <p class="lfn-hint">Envia o DANFSe (PDF) e o XML ao e-mail do tomador (cadastro do contato, senão o da DPS), com as cópias configuradas.</p>
              <label>Outro destinatário (opcional)<input v-model.trim="mailSend.recipientOverride" type="email" maxlength="254"></label>
              <label v-if="mailSend.recipientOverride">Justificativa (15 a 255 caracteres)<input v-model.trim="mailSend.overrideReason" required minlength="15" maxlength="255"></label>
            </template>
            <button type="submit" :disabled="invBusy">{{mailLog.length?'Reenviar NFS-e por e-mail':'Enviar NFS-e por e-mail'}}</button>
          </form>
          <details v-if="mailLog.length" data-test="invoice-nfse-email-log"><summary>E-mails ({{mailLog.length}})</summary><ul>
            <li v-for="m in mailLog" :key="m.id">{{when(m.createdAt)}} · {{m.trigger==='auto'?'automático':'manual'}} ·
              {{m.status==='sent'?'enviado':m.status}} para {{m.recipient||'—'}}<span v-if="m.cc.length"> (cc {{m.cc.join(', ')}})</span>
              <span v-if="m.errorCode"> ({{m.errorCode}})</span><span v-if="m.overrideReason"> · {{m.overrideReason}}</span> · {{m.createdBy}}</li></ul></details>
          <form v-if="invState.actions.cancel" class="lfn-form" @submit.prevent="invDoCancel">
            <label>Motivo do cancelamento<select v-model="invCancel.reasonCode"><option value="1">1 · Erro na emissão</option>
              <option value="2">2 · Serviço não prestado</option><option value="9">9 · Outros</option></select></label>
            <label>Justificativa (15 a 255 caracteres)<input v-model.trim="invCancel.reason" required minlength="15" maxlength="255"></label>
            <button type="submit" :disabled="invBusy">Cancelar NFS-e</button></form>
          <form v-if="invState.actions.substitute" class="lfn-form" @submit.prevent="invDoSubstitute">
            <label>Motivo da substituição<select v-model="invSubst.reasonCode">
              <option v-for="c in ['01','02','03','04','05','99']" :key="c" :value="c">{{c}}</option></select></label>
            <label>Justificativa (15 a 255 caracteres)<input v-model.trim="invSubst.reason" required minlength="15" maxlength="255"></label>
            <button type="submit" :disabled="invBusy">Criar substituição</button></form>
        </template>
      </template>
    </section>
    <details v-if="Number(selectedCompanyId)" class="lfn-panel" data-test="bulk-nfse">
      <summary><h2>NFS-e em lote</h2></summary>
      <form v-if="canEdit" class="lfn-form" @submit.prevent="bulkRun">
        <label>Números das faturas (até 50, separados por vírgula)<textarea v-model="bulk.ids" rows="2" required spellcheck="false"></textarea></label>
        <label>Ação<select v-model="bulk.mode"><option value="emit">Criar rascunhos (não envia)</option><option value="submit">Criar e enviar</option></select></label>
        <p v-if="bulk.mode==='submit'"><label><input type="checkbox" v-model="bulk.restricted"> Autorizo o envio</label>
          <label><input type="checkbox" v-model="bulk.production"> Autorizo em produção (validade fiscal)</label></p>
        <p class="lfn-hint">Notas já autorizadas, em processamento ou com substituição pendente não são reenviadas.</p>
        <button type="submit" :disabled="bulkBusy">Processar lote</button>
        <button type="button" @click="bulkLoadRuns">Lotes recentes</button>
      </form>
      <div v-if="bulkResult" class="lfn-table" data-test="bulk-results"><table>
        <thead><tr><th>Fatura</th><th>Resultado</th><th>Código</th><th>NFS-e</th></tr></thead>
        <tbody><tr v-for="r in bulkResult.results" :key="r.documentId"><td>{{bulkNumbers[r.documentId]||r.documentId}}</td>
          <td>{{bulkOutcomeLabels[r.outcome]||r.outcome}}</td><td>{{r.code||''}}<span v-if="r.codes && r.codes.length"> ({{r.codes.join(', ')}})</span></td>
          <td>{{r.status?statusLabel(r.status):''}}<span v-if="r.nfseNumber"> · nº {{r.nfseNumber}}</span></td></tr></tbody>
      </table><p v-if="bulkResult.aborted">Interrompido: {{bulkResult.aborted}}. Repita para as faturas não tentadas.</p></div>
      <details v-if="bulkRuns.length"><summary>Lotes recentes ({{bulkRuns.length}})</summary><ul>
        <li v-for="r in bulkRuns" :key="r.id">#{{r.id}} · {{when(r.createdAt)}} · {{r.mode==='submit'?'criar e enviar':'criar rascunhos'}} · {{r.requested}} faturas ·
          {{Object.entries(r.summary).map(([k,v])=>(bulkOutcomeLabels[k]||k)+': '+v).join(', ')}}<span v-if="r.aborted"> · {{r.aborted}}</span></li></ul></details>
    </details>
    <section class="lfn-panel">
      <h2>Rascunhos avulsos</h2>
      <div class="lfn-table"><table>
        <thead><tr><th>ID</th><th>Prestador</th><th>Competência</th><th>Serviço</th><th>Valor</th><th>Estado</th></tr></thead>
        <tbody><tr v-for="draft in drafts" :key="draft.id"><td>{{draft.id}}</td>
          <td>{{companies.find(c=>c.id===draft.company_id)?.legal_name || (draft.company_id ? 'Empresa não disponível' : 'Rascunho legado sem vínculo') }}</td>
          <td>{{day(draft.competence)}}</td><td>{{draft.description}}</td><td>{{money(draft.amount_minor)}}</td>
          <td>{{statusLabel(draft.status)}} (sem validade fiscal)</td></tr>
        <tr v-if="!drafts.length"><td colspan="6">Nenhum rascunho.</td></tr>
        </tbody>
      </table></div>
      <button v-if="nextAfterId" type="button" @click="more">Carregar mais</button>
    </section>
    <details class="lfn-panel" data-test="service-draft">
      <summary><h2>Rascunho avulso</h2></summary>
      <p class="lfn-hint">Só para um serviço que não está em nenhuma fatura.</p>
      <form v-if="canEdit && companies.length" @submit.prevent="create" class="lfn-form">
        <label>CNPJ do prestador<input :value="companies.find(c=>c.id===Number(selectedCompanyId))?.tax_id || ''" readonly autocomplete="off" aria-label="CNPJ do prestador"></label>
        <label>Município IBGE<input v-model.trim="municipalityCode" required maxlength="7" placeholder="Código IBGE"></label>
        <label>Competência<input v-model="competence" required type="date"></label>
        <label>Código de serviço<input v-model.trim="serviceCode" required maxlength="15"></label>
        <label>Descrição<input v-model.trim="description" required maxlength="255"></label>
        <label>Valor (BRL)<input v-model.trim="amount" required inputmode="decimal" placeholder="0,00"></label>
        <button :disabled="busy" type="submit">Salvar rascunho</button>
      </form>
      <p v-else-if="!canEdit">Seu perfil permite consulta, mas não preparação de documentos.</p>
      <p v-else>Cadastre primeiro uma empresa com CNPJ no LibreFinance para preparar um rascunho fiscal vinculado.</p>
    </details>
    </div>
    <div v-show="tab==='reports'" id="lfn-panel-reports" role="tabpanel" aria-labelledby="lfn-tab-reports">
    <p v-if="companies.length && !Number(selectedCompanyId)" class="lfn-hint">Escolha a empresa prestadora para ver as notas.</p>
    <section v-if="Number(selectedCompanyId)" class="lfn-panel" data-test="nfse-report">
      <h2>Relatório mensal de NFS-e</h2>
      <form class="lfn-form" @submit.prevent="loadReport">
        <label>Competência<input v-model="report.competence" type="month" required></label>
        <label>Ambiente<select v-model="report.environment"><option value="production">Produção</option><option value="restricted">Produção restrita</option></select></label>
        <button type="submit">Gerar</button> <button type="button" @click="downloadReportCsv">Baixar CSV</button>
      </form>
      <template v-if="reportData">
        <p>Emitidas: {{reportData.summary.issued}} · canceladas: {{reportData.summary.cancelled}} · substituídas: {{reportData.summary.substituted}}</p>
        <p>Serviços: {{money(reportData.summary.serviceMinor)}} · ISS: {{money(reportData.summary.issMinor)}}
          (retido {{money(reportData.summary.issWithheldMinor)}}) · federais retidos: {{money(reportData.summary.federalWithheldMinor)}}</p>
        <p>Retenções: IRRF {{money(reportData.summary.irrfMinor)}} · PIS {{money(reportData.summary.pisMinor)}} · COFINS {{money(reportData.summary.cofinsMinor)}}
          · CSLL {{money(reportData.summary.csllMinor)}} · vRetCSLL (PIS+COFINS+CSLL) {{money(reportData.summary.vRetCSLLMinor)}} · CP {{money(reportData.summary.cpMinor)}}</p>
        <p v-if="reportData.summary.withheldSplitUnknown" class="lfn-hint">{{reportData.summary.withheldSplitUnknown}} nota(s) sem a separação de PIS/COFINS/CSLL registrada: o total retido está só em vRetCSLL.</p>
        <p v-if="reportData.summary.withoutAuthorizedXml" class="lfn-hint">{{reportData.summary.withoutAuthorizedXml}} nota(s) sem XML autorizado preservado: impostos não incluídos (consulte a nota para obtê-lo).</p>
        <p v-if="reportData.adn.emittedNotKnownLocally" class="lfn-hint">ADN: {{reportData.adn.emittedNotKnownLocally}} nota(s) emitida(s) fora do LibreFinance nesta competência ({{money(reportData.adn.serviceMinor)}}).</p>
      </template>
    </section>
    <section v-if="Number(selectedCompanyId)" class="lfn-panel" data-test="adn">
      <h2>Notas conhecidas pelo governo (ADN)</h2>
      <p class="lfn-hint">Compara as notas registradas aqui com as que o Ambiente de Dados Nacional conhece. Só leitura: nada é emitido.</p>
      <button type="button" @click="adnLoad">Consultar estado</button>
      <button v-if="canEdit" type="button" :disabled="adnBusy" @click="adnSync">Sincronizar com o ADN</button>
      <template v-if="adnState">
        <p v-for="c in adnState.cursors" :key="c.environment">{{environmentLabel(c.environment)}}: último NSU {{c.lastNsu}}
          <span v-if="c.lastSuccessAt"> · {{when(c.lastSuccessAt)}}</span><span v-if="c.lastError"> · erro: {{c.lastError}}</span></p>
        <p v-for="(r,env) in adnState.reconciliation" :key="env">{{environmentLabel(env)}}: {{r.documents}} documentos ·
          emitidas conhecidas {{r.emittedKnownLocally}} · emitidas fora do LibreFinance {{r.emittedNotKnownLocally}} ·
          recebidas {{r.byRole.received}} · canceladas fora daqui {{r.cancelledElsewhere}}
          <span v-if="r.substitutionCancellationEvents"> · canceladas por substituição {{r.substitutionCancellationEvents}}</span></p>
        <div v-if="adnDocs.length" class="lfn-table"><table>
          <thead><tr><th>NSU</th><th>Número</th><th>Competência</th><th>Valor</th><th>Tomador</th><th>Chave</th></tr></thead>
          <tbody><tr v-for="d in adnDocs" :key="d.id"><td>{{d.nsu}}</td><td>{{d.nfseNumber}}</td><td>{{d.competence}}</td>
            <td>{{d.serviceMinor===null?'—':money(d.serviceMinor)}}</td><td>{{d.takerDocument}}</td><td><code>{{d.accessKey}}</code></td></tr></tbody>
        </table></div>
      </template>
    </section>
    </div>
    <div v-show="tab==='settings'" id="lfn-panel-settings" role="tabpanel" aria-labelledby="lfn-tab-settings">
    <details class="lfn-panel" data-test="issuer-profile" open>
      <summary><h2>Perfil fiscal do prestador</h2></summary>
      <p class="lfn-hint">Dados fiscais da empresa escolhida acima. Senhas e certificados nunca são digitados aqui: informe só a referência da credencial, no formato nc-secret:gestão:empresa:identificador.</p>
      <form v-if="canEdit && Number(selectedCompanyId)" @submit.prevent="saveProfile" class="lfn-form"><fieldset :disabled="profileLoading||profileBusy" :aria-busy="profileLoading||profileBusy" style="border:0;padding:0;margin:0">
        <fieldset class="lfn-group" data-test="profile-provider"><legend>Prestador</legend>
        <label>UF<select v-if="ufs.length" v-model="pf.uf" data-test="profile-uf">
          <option value="">Selecione</option>
          <option v-for="u in ufs" :key="u.uf" :value="u.uf">{{u.uf}} · {{u.name}}</option></select>
          <input v-else v-model.trim="pf.uf" maxlength="2" pattern="[A-Za-z]{2}" placeholder="RJ" data-test="profile-uf"></label>
        <label v-if="municipalities.length">Município<select :value="pf.municipalityCode" @change="pickMunicipality($event.target.value)" data-test="profile-municipality-select">
          <option value="">Selecione</option>
          <option v-for="m in municipalities" :key="m.code" :value="m.code">{{m.name}} · {{m.code}}</option></select></label>
        <label v-else>Nome do município<input v-model.trim="pf.municipalityName" maxlength="255" data-test="profile-municipality-name"></label>
        <label>Município IBGE<input v-model.trim="pf.municipalityCode" required maxlength="7"></label>
        <p v-if="lookupMessage" class="lfn-notice">{{lookupMessage}}</p>
        <label>Telefone do prestador (opcional)<input v-model.trim="pf.providerPhone" type="tel" maxlength="25" pattern="[+\(\)0-9 .\-]+" placeholder="(21) 3333-4444"></label>
        <label>E-mail do prestador (opcional)<input v-model.trim="pf.providerEmail" type="email" maxlength="80"></label>
        <label>Inscrição municipal (opcional)<input v-model.trim="pf.municipalRegistration" maxlength="15"></label>
        <label class="lfn-check"><input type="checkbox" v-model="pf.providerEstablishmentConfirmed" data-test="profile-establishment">
          Confirmo que o estabelecimento prestador fica no município informado</label>
        <p v-if="pf.providerEstablishment?.confirmed" class="lfn-hint">Confirmado por {{pf.providerEstablishment.confirmedBy}} em {{new Date(pf.providerEstablishment.confirmedAt*1000).toLocaleString('pt-BR')}}. Alterar o município invalida a confirmação.</p>
        </fieldset>
        <fieldset class="lfn-group"><legend>Regimes</legend>
        <label>Opção Simples Nacional<select v-model="pf.simplesOption" required>
          <option value="" disabled>Selecione</option><option value="1">1 · Não optante</option>
          <option value="2">2 · MEI</option><option value="3">3 · ME/EPP</option></select></label>
        <label>Regime de apuração (ME/EPP)<select v-model="pf.simplesApuration" :required="pf.simplesOption==='3'" :disabled="pf.simplesOption!=='3'">
          <option value="">Não se aplica</option><option value="1">1</option><option value="2">2</option><option value="3">3</option></select></label>
        <label>Regime especial de tributação<select v-model="pf.specialRegime" required>
          <option value="" disabled>Selecione</option>
          <option v-for="code in ['0','1','2','3','4','5','6','9']" :key="code" :value="code">{{code}}</option></select></label>
        </fieldset>
        <fieldset class="lfn-group" data-test="profile-issqn"><legend>ISSQN</legend>
        <label>Tributação do ISSQN<select v-model="pf.issqnTaxation" required>
          <option value="" disabled>Selecione</option>
          <option value="1">1 · Operação tributável</option><option value="2">2 · Imunidade</option>
          <option value="3">3 · Exportação de serviço</option><option value="4">4 · Não incidência</option></select></label>
        <label>Tipo de retenção do ISSQN<select v-model="pf.issRetentionType" data-test="profile-iss-retention">
          <option value="">Não configurado (informar por rascunho)</option>
          <option v-for="(label,code) in retentionLabels" :key="code" :value="code">{{label}}</option></select></label>
        <label v-if="pf.issqnTaxation==='2'">Tipo de imunidade<select v-model="pf.issqnImmunityType" required data-test="profile-immunity">
          <option value="" disabled>Selecione</option>
          <option v-for="(label,code) in immunityLabels" :key="code" :value="code">{{label}}</option></select></label>
        <label v-if="pf.issqnTaxation==='3'">País do resultado (ISO, não BR)<input v-model.trim="pf.issqnResultCountry" required maxlength="2" pattern="[A-Za-z]{2}" placeholder="US" data-test="profile-country"></label>
        <template v-if="pf.issqnTaxation==='1'">
          <label>Exigibilidade suspensa (opcional)<select v-model="pf.issqnSuspensionType" data-test="profile-suspension">
            <option value="">Não suspensa</option><option value="1">1 · Decisão judicial</option>
            <option value="2">2 · Processo administrativo</option></select></label>
          <label v-if="pf.issqnSuspensionType">Número do processo (30 dígitos)<input v-model.trim="pf.issqnSuspensionProcess" required inputmode="numeric" maxlength="30" pattern="[0-9]{30}"></label>
        </template>
        <label>Código de serviço (LC 116)<input v-model.trim="pf.serviceCode" required maxlength="15"></label>
        <div class="lfn-search">
          <label>Buscar serviço<input v-model.trim="serviceQuery" maxlength="100" placeholder="Ex.: informática" @keydown.enter.prevent="searchServices" data-test="service-search"></label>
          <button type="button" @click="searchServices">Buscar</button>
          <ul v-if="serviceResults.length"><li v-for="it in serviceResults" :key="it.code">
            <button type="button" @click="pf.serviceCode=it.profileCode">Usar {{it.profileCode}}</button> {{it.description}}</li></ul>
          <p v-if="nationalResults.length">Códigos de tributação nacional (cTribNac):</p>
          <ul v-if="nationalResults.length"><li v-for="it in nationalResults" :key="it.code">
            <button type="button" @click="pf.defaultNationalTaxCode=it.code">Usar como padrão</button> {{it.code}} · {{it.description}}</li></ul>
        </div>
        </fieldset>
        <fieldset class="lfn-group" data-test="profile-service-defaults"><legend>Classificação padrão do serviço</legend>
        <label>Código de tributação nacional padrão (cTribNac, 6 dígitos, opcional)<input v-model.trim="pf.defaultNationalTaxCode" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" placeholder="ex.: 010101" data-test="profile-default-ctribnac"></label>
        <label>Código de tributação municipal padrão (cTribMun, até 3 caracteres, opcional)<input v-model.trim="pf.defaultMunicipalTaxCode" maxlength="3" pattern="[0-9A-Za-z.]{1,3}" placeholder="ex.: 001" data-test="profile-default-ctribmun"></label>
        <label>NBS padrão (9 dígitos, opcional)<input v-model.trim="pf.defaultNbs" inputmode="numeric" maxlength="9" pattern="[0-9]{9}" placeholder="ex.: 115022000" data-test="profile-default-nbs"></label>
        <label>Alíquota do ISS padrão (%, opcional; só para Simples Nacional)<input v-model.trim="pf.defaultIssRate" inputmode="decimal" maxlength="5" pattern="(0|[1-9][0-9]?)(\.[0-9]{2})?" placeholder="ex.: 2.00" data-test="profile-default-iss-rate"></label>
        <p class="lfn-hint">Usados quando os fatos do rascunho ou da fatura não informam o código; um valor informado no rascunho prevalece.</p>
        </fieldset>
        <fieldset class="lfn-group"><legend>Política de emissão</legend>
        <label>Política de emissão fiscal da fatura<select v-model="pf.emissionPolicy" data-test="profile-emission-policy">
          <option value="manual">Manual (padrão seguro)</option>
          <option value="emit_on_send">Emitir NFS-e antes de enviar a fatura</option></select></label>
        <p class="lfn-hint">A política é registrada no perfil; a emissão automática ao enviar ainda não está disponível nesta versão.</p>
        </fieldset>
        <fieldset class="lfn-group"><legend>Federal (PIS/COFINS)</legend>
        <label>Situação tributária PIS/COFINS (CST, opcional)<input v-model.trim="pf.pisCofinsCst" inputmode="numeric" maxlength="2" pattern="[0-9]{1,2}" placeholder="ex.: 01"></label>
        <label>Tipo de retenção PIS/COFINS (padrão, opcional)<select v-model="pf.pisCofinsRetentionType" data-test="profile-piscofins-retention">
          <option value="">Não informado</option>
          <option v-for="(label,code) in pisCofinsRetentionLabels" :key="code" :value="code">{{label}}</option></select></label>
        <p class="lfn-hint">A DPS leva o tipo de retenção (tpRetPisCofins) que corresponde ao PIS, COFINS e CSLL efetivamente retidos na fatura; o valor retido vai em vRetCSLL (NT 007/2026). Retenção de PIS/COFINS exige o CST.</p>
        </fieldset>
        <fieldset class="lfn-group" data-test="profile-ibscbs"><legend>IBS/CBS</legend>
        <label class="lfn-check"><input type="checkbox" v-model="pf.ibsCbsEnabled" data-test="profile-ibscbs-enabled"> Informar IBS/CBS a partir do perfil</label>
        <template v-if="pf.ibsCbsEnabled">
          <label>Consumidor final (indFinal, opcional)<select v-model="pf.ibsCbsIndFinal">
            <option value="">Não informado</option><option value="0">0 · Não</option><option value="1">1 · Sim</option></select></label>
          <label>Indicador da operação (cIndOp, 6 dígitos)<input v-model.trim="pf.ibsCbsOperationIndicator" required inputmode="numeric" maxlength="6" pattern="[0-9]{6}"></label>
          <label>Destinatário (indDest)<select v-model="pf.ibsCbsIndDest" required>
            <option value="" disabled>Selecione</option><option value="0">0 · O próprio tomador</option></select></label>
          <p class="lfn-hint">Destinatário diferente do tomador (indDest 1) ainda não é suportado. Com cIndOp 100301 o endereço completo do tomador é obrigatório.</p>
          <label>CST IBS/CBS (3 dígitos)<input v-model.trim="pf.ibsCbsCst" required inputmode="numeric" maxlength="3" pattern="[0-9]{3}"></label>
          <label>Classificação tributária (cClassTrib, 6 dígitos)<input v-model.trim="pf.ibsCbsClassification" required inputmode="numeric" maxlength="6" pattern="[0-9]{6}"></label>
        </template>
        <p v-else class="lfn-hint">Desativado: a classificação IBS/CBS continua sendo informada por rascunho.</p>
        </fieldset>
        <fieldset class="lfn-group"><legend>Credencial e ambiente</legend>
        <label>Referência de credencial<input v-model.trim="pf.credentialRef" required maxlength="128" autocomplete="off" placeholder="nc-secret:1:2:identificador"></label>
        <label>Ambiente da SEFIN<select v-model="pf.environment" required data-test="profile-environment">
          <option value="restricted">Produção restrita (testes, sem validade fiscal)</option>
          <option value="production">Produção (notas com validade fiscal)</option></select></label>
        <label>Série da DPS<input v-model.trim="pf.dpsSeries" required inputmode="numeric" maxlength="5" pattern="[0-9]{1,5}" placeholder="00001" data-test="profile-dps-series"></label>
        <p v-if="pf.environment==='production'" class="lfn-notice">Produção: as notas enviadas têm validade fiscal. O envio só é possível se o administrador habilitar a produção no servidor e se cada envio for autorizado explicitamente.</p>
        </fieldset>
        <button :disabled="profileBusy||profileLoading" type="submit">Salvar nova revisão do perfil</button>
      </fieldset></form>
      <dl v-else-if="!canEdit && Number(selectedCompanyId)" data-test="issuer-profile-readonly" :aria-busy="profileLoading">
        <dt>Opção Simples Nacional</dt><dd>{{pf.simplesOption||'—'}}</dd>
        <dt>Regime de apuração (ME/EPP)</dt><dd>{{pf.simplesApuration||'—'}}</dd>
        <dt>Regime especial de tributação</dt><dd>{{pf.specialRegime||'—'}}</dd>
        <dt>Tributação do ISSQN</dt><dd>{{pf.issqnTaxation||'—'}}</dd>
        <dt>Município IBGE</dt><dd>{{pf.municipalityCode||'—'}}</dd>
        <dt>Código de serviço</dt><dd>{{pf.serviceCode||'—'}}</dd>
        <dt>Inscrição municipal</dt><dd>{{pf.municipalRegistration||'—'}}</dd>
        <dt>Referência de credencial</dt><dd>{{pf.credentialRef||'—'}}</dd>
        <dt>Ambiente da SEFIN</dt><dd>{{environmentLabel(pf.environment)}}</dd>
        <dt>Série da DPS</dt><dd>{{pf.dpsSeries||'—'}}</dd>
        <dt>UF / município</dt><dd>{{pf.uf||'—'}} · {{pf.municipalityName||'—'}}</dd>
        <dt>Telefone / e-mail do prestador</dt><dd>{{pf.providerPhone||'—'}} · {{pf.providerEmail||'—'}}</dd>
        <dt>Estabelecimento confirmado</dt><dd>{{pf.providerEstablishment?.confirmed?'sim':'não'}}</dd>
        <dt>Retenção do ISSQN</dt><dd>{{pf.issRetentionType||'—'}}</dd>
        <dt>Imunidade / país do resultado / suspensão</dt><dd>{{pf.issqnImmunityType||'—'}} · {{pf.issqnResultCountry||'—'}} · {{pf.issqnSuspensionType||'—'}}</dd>
        <dt>Política de emissão</dt><dd>{{pf.emissionPolicy==='emit_on_send'?'emitir ao enviar':'manual'}}</dd>
        <dt>Classificação padrão (cTribNac / cTribMun / NBS / ISS)</dt><dd>{{pf.defaultNationalTaxCode||'—'}} · {{pf.defaultMunicipalTaxCode||'—'}} · {{pf.defaultNbs||'—'}} · {{pf.defaultIssRate||'—'}}</dd>
        <dt>PIS/COFINS (CST / retenção)</dt><dd>{{pf.pisCofinsCst||'—'}} · {{pf.pisCofinsRetentionType||'—'}}</dd>
        <dt>IBS/CBS</dt><dd>{{pf.ibsCbsEnabled?[pf.ibsCbsOperationIndicator,pf.ibsCbsIndDest,pf.ibsCbsCst,pf.ibsCbsClassification].join(' · '):'desativado'}}</dd>
      </dl>
      <p v-else-if="!canEdit">Seu perfil permite apenas consulta. Selecione uma empresa acima para ver o perfil e a prontidão.</p>
      <p v-else>Selecione uma empresa prestadora acima.</p>
      <div v-if="readiness" role="status" data-test="issuer-readiness">
        <p>Revisão: {{readiness.revision ?? 'nenhuma'}} · Dados locais completos: {{readiness.profileComplete?'sim':'não'}}.
          Verificação local: o esquema oficial e a autorização são conferidos pela SEFIN no envio.</p>
        <ul v-if="readiness.codes.length"><li v-for="code in readiness.codes" :key="code">{{code}}</li></ul>
        <p>Pontos que a verificação local não confirma:</p>
        <ul><li v-for="code in readiness.emissionBlockers" :key="code">{{code}}</li></ul>
      </div>
      <div v-if="numbering" data-test="municipal-parameters">
        <h3>Parâmetros municipais (ADN)</h3>
        <p>Consulta somente leitura de convênio, alíquota, regimes especiais e retenções do município, no ambiente do perfil. Usa o certificado da empresa; nada é emitido nem salvo.</p>
        <form class="lfn-form" @submit.prevent="consultParameters">
          <label>Serviço (cTribNac + subitem, 9 dígitos)<input v-model.trim="paramService" required inputmode="numeric" maxlength="12" placeholder="010101000"></label>
          <label>Competência<input v-model="paramCompetence" required type="date"></label>
          <button type="submit" :disabled="paramBusy||!numbering.submissionEnabled">Consultar parâmetros municipais</button>
        </form>
        <p v-if="!numbering.submissionEnabled">Consulta em {{environmentLabel(numbering.environment)}} desativada pelo administrador.</p>
        <pre v-if="paramResult" class="lfn-pre" role="status">{{JSON.stringify(paramResult.parameters,null,2)}}</pre>
      </div>
      <div v-if="numbering" data-test="dps-numbering">
        <h3>Numeração de DPS</h3>
        <p>Ambiente: {{environmentLabel(numbering.environment)}} · série {{numbering.serie}} · próximo número: <strong>{{numbering.nextNumber}}</strong>.</p>
        <p>Se esta empresa já emitiu notas por outro sistema, sincronize: o LibreFinance consulta na SEFIN quais números já foram usados e passa a usar o seguinte. Nenhuma nota é emitida.</p>
        <button type="button" :disabled="syncBusy||!numbering.submissionEnabled" @click="syncNumbering">Sincronizar numeração com a SEFIN</button>
        <p v-if="!numbering.submissionEnabled">Envio para {{environmentLabel(numbering.environment)}} desativado pelo administrador.</p>
        <form class="lfn-form" @submit.prevent="saveLastIssued">
          <label>Último número de DPS emitido (informar manualmente)<input v-model.trim="lastIssued" inputmode="numeric" maxlength="10" placeholder="Ex.: 14"></label>
          <button type="submit" :disabled="syncBusy">Salvar número</button>
        </form>
        <p v-if="syncMessage" role="status">{{syncMessage}}</p>
      </div>
    </details>
    <details v-if="canEdit && Number(selectedCompanyId)" class="lfn-panel" data-test="category-issuance">
      <summary><h2>Emissão por categoria</h2></summary>
      <p>Defina, para a empresa selecionada, se faturas de cada categoria de receita podem gerar NFS-e. Sem regra explícita "Emitir NFS-e", nenhuma nota nova é emitida. "Não emitir" não é isenção nem enquadramento tributário.</p>
      <div class="lfn-table"><table>
        <thead><tr><th>Categoria</th><th>Situação</th><th>Regra atual</th><th>Registrada por</th><th></th></tr></thead>
        <tbody>
          <template v-for="c in policyCategories" :key="c.id">
            <tr><td>{{c.code}} · {{c.name}}</td>
              <td>{{!c.active?'inativa':(!c.leaf?'agrupadora':'ativa')}}</td>
              <td>{{c.policy?modeLabels[c.policy.mode]:'Sem regra (não emite)'}}</td>
              <td>{{c.policy?c.policy.createdBy+' em '+when(c.policy.createdAt):'—'}}</td>
              <td><button type="button" @click="policyForm={categoryId:c.id,mode:c.policy?.mode==='issue'?'do_not_issue':(c.canIssue?'issue':'do_not_issue'),justification:''}">Alterar</button>
                <button v-if="c.history.length" type="button" @click="policyHistoryId=policyHistoryId===c.id?0:c.id">Histórico</button></td></tr>
            <tr v-if="policyHistoryId===c.id"><td colspan="5"><ul>
              <li v-for="h in c.history" :key="h.revision">#{{h.revision}} · {{modeLabels[h.mode]}} (antes: {{h.previousMode?modeLabels[h.previousMode]:'sem regra'}}) · {{h.createdBy}} em {{when(h.createdAt)}} · {{h.justification}}</li>
            </ul></td></tr>
          </template>
          <tr v-if="!policyCategories.length"><td colspan="5">Nenhuma categoria de receita nesta gestão.</td></tr>
        </tbody>
      </table></div>
      <form v-if="policyForm.categoryId" class="lfn-form" @submit.prevent="savePolicy" data-test="category-issuance-form">
        <p>Categoria: {{policyCategories.find(c=>c.id===policyForm.categoryId)?.name}}</p>
        <label>Regra<select v-model="policyForm.mode" required>
          <option value="issue" :disabled="!policyCategories.find(c=>c.id===policyForm.categoryId)?.canIssue">Emitir NFS-e</option>
          <option value="do_not_issue">Não emitir NFS-e</option></select></label>
        <label>Justificativa (12 a 4000 caracteres)<textarea v-model="policyForm.justification" required minlength="12" maxlength="4000"></textarea></label>
        <button type="submit" :disabled="policyBusy">Registrar regra</button>
        <button type="button" @click="policyForm={categoryId:0,mode:'issue',justification:''}">Cancelar</button>
      </form>
    </details>
    <details v-if="canEdit && Number(selectedCompanyId)" class="lfn-panel" data-test="tax-associations">
      <summary><h2>Associação de impostos</h2></summary>
      <p>Confirme o significado fiscal de cada imposto já cadastrado no LibreFinance (pelo código do imposto). A associação não comprova incidência, alíquota, base ou retenção legal e não altera impostos, faturas nem valores. Para mudar uma associação, retifique: a revisão anterior é preservada e continua valendo antes da nova vigência.</p>
      <div class="lfn-table"><table>
        <thead><tr><th>Imposto</th><th>Identidade</th><th>Papel</th><th>Vigência desde</th><th>Revisão</th><th></th></tr></thead>
        <tbody>
          <template v-for="a in taxAssociations" :key="a.taxCode">
            <tr><td>{{a.taxCode}}</td><td>{{identityLabels[a.current.identity]}}</td><td>{{roleLabels[a.current.role]}}</td>
              <td>{{a.current.effectiveFrom}}</td><td>#{{a.current.revision}} · {{a.current.createdBy}}</td>
              <td><button type="button" @click="startRevision(a)">Retificar</button></td></tr>
            <tr v-for="h in a.history.slice(1)" :key="h.id" class="lfn-hint"><td></td><td>{{identityLabels[h.identity]}}</td><td>{{roleLabels[h.role]}}</td>
              <td>{{h.effectiveFrom}}</td><td>#{{h.revision}} · {{h.createdBy}} (substituída)</td><td></td></tr>
          </template>
          <tr v-if="!taxAssociations.length"><td colspan="6">Nenhuma associação confirmada.</td></tr>
        </tbody>
      </table></div>
      <form v-if="taxCatalog" class="lfn-form" @submit.prevent="saveTaxAssociation" data-test="tax-association-form">
        <h3>{{taxForm.associationId?'Retificar '+taxForm.taxCode:'Nova associação'}}</h3>
        <template v-if="!taxForm.associationId">
          <label v-if="taxRules">Imposto<select v-model="taxForm.taxCode" required>
            <option value="" disabled>Selecione</option>
            <option v-for="code in [...new Set(taxRules.map(r=>r.code))]" :key="code" :value="code">{{code}}</option></select></label>
          <label v-else>Código do imposto no LibreFinance<input v-model.trim="taxForm.taxCode" required maxlength="40" pattern="[A-Za-z0-9_.\-]{2,40}"></label>
        </template>
        <label>Identidade fiscal<select v-model="taxForm.identity" required>
          <option value="" disabled>Selecione</option>
          <option v-for="i in taxCatalog.identities" :key="i" :value="i">{{identityLabels[i]||i}}</option></select></label>
        <label>Papel<select v-model="taxForm.role" required>
          <option value="" disabled>Selecione</option>
          <option v-for="r in taxCatalog.roles" :key="r" :value="r">{{roleLabels[r]||r}}</option></select></label>
        <label>Vigência a partir de<input v-model="taxForm.effectiveFrom" type="date" required></label>
        <label>Justificativa (12 a 4000 caracteres)<textarea v-model="taxForm.justification" required minlength="12" maxlength="4000"></textarea></label>
        <button type="submit" :disabled="policyBusy">{{taxForm.associationId?'Confirmar retificação':'Confirmar associação'}}</button>
        <button v-if="taxForm.associationId" type="button" @click="resetTaxForm">Cancelar</button>
      </form>
    </details>
    <details v-if="canEdit && Number(selectedCompanyId)" class="lfn-panel" data-test="approximate-taxes">
      <summary><h2>Tributos aproximados (Lei 12.741)</h2></summary>
      <p>Fontes dos percentuais aproximados de tributos informados ao consumidor (grupo totTrib da DPS). São estimativas, não a apuração do ISSQN, de retenções ou do IBS/CBS, e não são copiadas dos impostos da fatura. Para cada DPS vale a fonte da empresa com o mesmo código de tributação nacional, a mesma opção pelo Simples Nacional e vigência que inclua a competência (a de início mais recente). Sem fonte, nenhum percentual é preenchido. Novas versões não alteram as anteriores. O módulo não verifica a idoneidade da fonte: isso cabe ao responsável tributário.</p>
      <div class="lfn-table"><table>
        <thead><tr><th>Serviço</th><th>Simples</th><th>Vigência</th><th>Natureza</th><th>Fonte e versão</th><th>Federal</th><th>Estadual</th><th>Municipal</th></tr></thead>
        <tbody>
          <tr v-for="s in approxSources" :key="s.id"><td>{{s.nationalServiceCode}}</td><td>{{simplesLabels[s.simplesOption]||s.simplesOption}}</td>
            <td>{{s.competenceFrom}} a {{s.competenceUntil||'(sem fim)'}}</td><td>{{sourceKindLabels[s.sourceKind]||s.sourceKind}}</td>
            <td>{{s.sourceName}} · {{s.sourceVersion}}<br><small>{{s.sourceReference}} · {{s.createdBy}} em {{when(s.createdAt)}}</small></td>
            <td>{{s.federalPercent}}%</td><td>{{s.statePercent}}%</td><td>{{s.municipalPercent}}%</td></tr>
          <tr v-if="!approxSources.length"><td colspan="8">Nenhuma fonte cadastrada.</td></tr>
        </tbody>
      </table></div>
      <p v-if="approxMeta && approxMeta.lastPage>1">Página {{approxMeta.currentPage}} de {{approxMeta.lastPage}} ({{approxMeta.total}} fontes)
        <button type="button" :disabled="approxMeta.currentPage<=1" @click="loadApproximate(approxMeta.currentPage-1)">Anterior</button>
        <button type="button" :disabled="approxMeta.currentPage>=approxMeta.lastPage" @click="loadApproximate(approxMeta.currentPage+1)">Próxima</button></p>
      <form class="lfn-form" @submit.prevent="saveApproximate" data-test="approximate-tax-form">
        <h3>Nova fonte ou versão</h3>
        <label>Código de tributação nacional (cTribNac)<input v-model.trim="approxForm.nationalServiceCode" required inputmode="numeric" pattern="[0-9]{6}" maxlength="6" placeholder="Ex.: 010101"></label>
        <label>Opção pelo Simples Nacional<select v-model="approxForm.simplesOption" required>
          <option value="" disabled>Selecione</option>
          <option v-for="(label,key) in simplesLabels" :key="key" :value="String(key)">{{label}}</option></select></label>
        <label>Competência inicial<input v-model="approxForm.competenceFrom" type="date" required></label>
        <label>Competência final (opcional)<input v-model="approxForm.competenceUntil" type="date" :min="approxForm.competenceFrom"></label>
        <label>Natureza da fonte<select v-model="approxForm.sourceKind" required>
          <option value="" disabled>Selecione</option>
          <option v-for="(label,key) in sourceKindLabels" :key="key" :value="key">{{label}}</option></select></label>
        <label>Nome da fonte (3 a 160 caracteres)<input v-model.trim="approxForm.sourceName" required minlength="3" maxlength="160"></label>
        <label>Versão (até 80 caracteres)<input v-model.trim="approxForm.sourceVersion" required maxlength="80"></label>
        <label>Referência documental verificável (5 a 255 caracteres)<input v-model.trim="approxForm.sourceReference" required minlength="5" maxlength="255"></label>
        <label>Percentual federal<input v-model.trim="approxForm.federalPercent" required inputmode="decimal" pattern="(0|[1-9][0-9]{0,2})([.,][0-9]{1,2})?" placeholder="Ex.: 13,45"></label>
        <label>Percentual estadual<input v-model.trim="approxForm.statePercent" required inputmode="decimal" pattern="(0|[1-9][0-9]{0,2})([.,][0-9]{1,2})?" placeholder="Ex.: 0,00"></label>
        <label>Percentual municipal<input v-model.trim="approxForm.municipalPercent" required inputmode="decimal" pattern="(0|[1-9][0-9]{0,2})([.,][0-9]{1,2})?" placeholder="Ex.: 2,00"></label>
        <p class="lfn-hint">Informe 0 apenas quando a fonte sustentar o zero. A ausência de fonte não é um zero confirmado.</p>
        <button type="submit" :disabled="approxBusy">Registrar fonte</button>
      </form>
    </details>
    <details v-if="Number(selectedCompanyId)" class="lfn-panel" data-test="artifact-paths">
      <summary><h2>Arquivos da NFS-e no Nextcloud</h2></summary>
      <p>O XML e o DANFSe (PDF) das NFS-e aceitas são salvos pelo LibreFinance, na pasta e com o padrão de nome configurados em
        <a :href="fileLayoutHref" data-test="artifact-paths-core-link">Financeiro e fiscal › Arquivos e número do comprovante</a>,
        em “Onde os arquivos são salvos”, tipo <strong>NFS-e (PDF e XML)</strong>. Um único modelo vale para os dois arquivos; só a extensão muda.
        Placeholders úteis: <code>{nfse_number}</code> <code>{chave_acesso}</code> <code>{rps_number}</code> <code>{cnpj}</code>
        <code>{customer_name}</code> <code>{customer_tax_id}</code> e as datas da emissão (<code>{year}</code> <code>{month}</code> <code>{month_name}</code> <code>{day}</code>…).</p>
    </details>
    <details v-if="canEdit && mailSettings" class="lfn-panel" data-test="mail-settings">
      <summary><h2>E-mail da NFS-e ao tomador</h2></summary>
      <p>O DANFSe (PDF) e o XML da NFS-e aceita são enviados ao e-mail do tomador. O envio automático (após a obtenção dos arquivos) fica desligado até ser ativado aqui e só vale para notas de produção; o envio manual está no painel da fatura. Notas da produção restrita nunca vão ao tomador.</p>
      <form class="lfn-form" @submit.prevent="saveMailSettings">
        <label><input type="checkbox" v-model="mailForm.autoSend"> Enviar automaticamente ao tomador quando a NFS-e de produção for aceita</label>
        <label>Cópia (Cc, até 5, separados por vírgula)<input v-model.trim="mailForm.cc" maxlength="1400"></label>
        <label>Cópia oculta (Cco, até 5)<input v-model.trim="mailForm.bcc" maxlength="1400"></label>
        <label>Responder para (opcional)<input v-model.trim="mailForm.replyTo" type="email" maxlength="254"></label>
        <label>Assunto (vazio = padrão: {{mailSettings.defaults.subject}})<input v-model="mailForm.subject" maxlength="255"></label>
        <label>Corpo (vazio = padrão; HTML simples)<textarea v-model="mailForm.body" rows="4" :placeholder="mailSettings.defaults.body"></textarea></label>
        <p class="lfn-hint">Placeholders: <code v-for="p in mailSettings.placeholders" :key="p">{{p}} </code></p>
        <button type="submit" :disabled="mailBusy">Salvar configurações de e-mail</button>
      </form>
    </details>
    </div>
  </main>
</template>
