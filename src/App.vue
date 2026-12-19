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
const today=new Date().toLocaleDateString('sv-SE')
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
    if(!companies.value.some(c=>c.id===Number(selectedCompanyId.value))) selectedCompanyId.value=0
    const space=spaces.data.spaces.find(s=>Number(s.id)===props.spaceId)
    canEdit.value=['owner','manager','operator'].includes(space?.role)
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
  'pisCofinsRetentionType','ibsCbsIndFinal','ibsCbsOperationIndicator','ibsCbsIndDest','ibsCbsCst','ibsCbsClassification']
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
// The apuration regime only applies to ME/EPP; the select is disabled otherwise, so clear it.
watch(()=>pf.value.simplesOption,(option)=>{if(option!=='3')pf.value.simplesApuration=''})
watch(()=>pf.value.uf,(uf,old)=>{if(String(uf).toUpperCase()!==String(old||'').toUpperCase())loadMunicipalities()})
// The server keeps an establishment confirmation only for an unchanged CNPJ and municipality.
watch(()=>pf.value.municipalityCode,(code)=>{if(code!==(pf.value.providerEstablishment?.municipalityCode??code))pf.value.providerEstablishmentConfirmed=false})
onMounted(load)
</script>
<template>
  <main class="lfn-main">
    <header v-if="!embedded"><h1>NFS-e Nacional</h1><a :href="generateUrl('/apps/librefinance/')">Voltar ao LibreFinance</a></header>
    <p class="lfn-notice">Módulo em desenvolvimento: permite preparar dados de serviços, mas NÃO envia DPS, NÃO assina XML e NÃO emite notas fiscais.</p>
    <p v-if="error" role="alert" class="lfn-error">{{error}}</p>
    <p v-if="success" role="status">{{success}}</p>
    <section class="lfn-panel">
      <h2>Rascunho de serviço</h2>
      <label v-if="companies.length" class="lfn-form">Empresa prestadora<select v-model.number="selectedCompanyId" data-test="company-select">
        <option :value="0" disabled>Selecione a empresa cadastrada</option>
        <option v-for="company in companies" :key="company.id" :value="company.id">{{company.legal_name}} · {{company.tax_id}}</option>
      </select></label>
      <form v-if="canEdit && companies.length" @submit.prevent="create" class="lfn-form">
        <label>CNPJ do prestador<input :value="companies.find(c=>c.id===Number(selectedCompanyId))?.tax_id || ''" readonly autocomplete="off" aria-label="CNPJ do prestador"></label>
        <label>Município IBGE<input v-model.trim="municipalityCode" required maxlength="7" placeholder="Código IBGE"></label>
        <label>Competência<input v-model="competence" required type="date"></label>
        <label>Código de serviço<input v-model.trim="serviceCode" required maxlength="15"></label>
        <label>Descrição<input v-model.trim="description" required maxlength="255"></label>
        <label>Valor (BRL)<input v-model.trim="amount" required inputmode="decimal" placeholder="0,00"></label>
        <button :disabled="busy" type="submit">Salvar rascunho (não emitir)</button>
      </form>
      <p v-else-if="!canEdit">Seu perfil permite consulta, mas não preparação de documentos.</p>
      <p v-else>Cadastre primeiro uma empresa com CNPJ no LibreFinance para preparar um rascunho fiscal vinculado.</p>
    </section>
    <section class="lfn-panel" data-test="issuer-profile">
      <h2>Perfil fiscal do prestador (sem emissão)</h2>
      <p>Informe explicitamente os dados fiscais da empresa selecionada acima. Nada é inferido ou preenchido automaticamente. Chaves, senhas e certificados nunca são digitados aqui: informe apenas uma referência de credencial no formato nc-secret:espaço:empresa:identificador.</p>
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
          <p v-if="nationalResults.length">Códigos de tributação nacional (cTribNac, informados por rascunho):</p>
          <ul v-if="nationalResults.length"><li v-for="it in nationalResults" :key="it.code">{{it.code}} · {{it.description}}</li></ul>
        </div>
        </fieldset>
        <fieldset class="lfn-group"><legend>Política de emissão</legend>
        <label>Política de emissão fiscal da fatura<select v-model="pf.emissionPolicy" data-test="profile-emission-policy">
          <option value="manual">Manual (padrão seguro)</option>
          <option value="emit_on_send">Emitir NFS-e antes de enviar a fatura</option></select></label>
        <p class="lfn-hint">A política é registrada no perfil; a emissão automática ao enviar ainda não está disponível nesta versão.</p>
        </fieldset>
        <fieldset class="lfn-group"><legend>Federal (PIS/COFINS)</legend>
        <label>Situação tributária PIS/COFINS (CST, opcional)<input v-model.trim="pf.pisCofinsCst" inputmode="numeric" maxlength="2" pattern="[0-9]{1,2}" placeholder="ex.: 01"></label>
        <label>Tipo de retenção PIS/COFINS (opcional)<select v-model="pf.pisCofinsRetentionType">
          <option value="">Não informado</option>
          <option value="0">0 · PIS/COFINS/CSLL não retidos</option><option value="2">2 · PIS/COFINS não retidos</option></select></label>
        <p class="lfn-hint">PIS/COFINS retido ainda não é suportado: a retenção não é enviada na DPS.</p>
        </fieldset>
        <fieldset class="lfn-group" data-test="profile-ibscbs"><legend>IBS/CBS</legend>
        <label class="lfn-check"><input type="checkbox" v-model="pf.ibsCbsEnabled" data-test="profile-ibscbs-enabled"> Informar IBS/CBS a partir do perfil</label>
        <template v-if="pf.ibsCbsEnabled">
          <label>Consumidor final (indFinal, opcional)<select v-model="pf.ibsCbsIndFinal">
            <option value="">Não informado</option><option value="0">0 · Não</option><option value="1">1 · Sim</option></select></label>
          <label>Indicador da operação (cIndOp, 6 dígitos)<input v-model.trim="pf.ibsCbsOperationIndicator" required inputmode="numeric" maxlength="6" pattern="[0-9]{6}"></label>
          <label>Destinatário (indDest)<select v-model="pf.ibsCbsIndDest" required>
            <option value="" disabled>Selecione</option><option value="0">0 · O próprio tomador</option><option value="1">1 · Outro destinatário</option></select></label>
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
        <dt>PIS/COFINS (CST / retenção)</dt><dd>{{pf.pisCofinsCst||'—'}} · {{pf.pisCofinsRetentionType||'—'}}</dd>
        <dt>IBS/CBS</dt><dd>{{pf.ibsCbsEnabled?[pf.ibsCbsOperationIndicator,pf.ibsCbsIndDest,pf.ibsCbsCst,pf.ibsCbsClassification].join(' · '):'desativado'}}</dd>
      </dl>
      <p v-else-if="!canEdit">Seu perfil permite apenas consulta. Selecione uma empresa acima para ver o perfil e a prontidão.</p>
      <p v-else>Selecione uma empresa prestadora acima.</p>
      <div v-if="readiness" role="status" data-test="issuer-readiness">
        <p>Revisão: {{readiness.revision ?? 'nenhuma'}} · Dados locais completos: {{readiness.profileComplete?'sim':'não'}}.
          Compatibilidade com o esquema oficial NÃO verificada; sem status de autorização; emissão indisponível.</p>
        <ul v-if="readiness.codes.length"><li v-for="code in readiness.codes" :key="code">{{code}}</li></ul>
        <p>Bloqueios de emissão (sempre ativos nesta versão):</p>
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
    </section>
    <section class="lfn-panel">
      <h2>Rascunhos pendentes</h2>
      <div class="lfn-table"><table>
        <thead><tr><th>ID</th><th>Prestador</th><th>Competência</th><th>Serviço</th><th>Valor</th><th>Estado</th></tr></thead>
        <tbody><tr v-for="draft in drafts" :key="draft.id"><td>{{draft.id}}</td>
          <td>{{companies.find(c=>c.id===draft.company_id)?.legal_name || (draft.company_id ? 'Empresa não disponível' : 'Rascunho legado sem vínculo') }}</td>
          <td>{{draft.competence}}</td><td>{{draft.description}}</td><td>{{money(draft.amount_minor)}}</td>
          <td>{{draft.status}} (sem validade fiscal)</td></tr>
        <tr v-if="!drafts.length"><td colspan="6">Nenhum rascunho.</td></tr>
        </tbody>
      </table></div>
      <button v-if="nextAfterId" type="button" @click="more">Carregar mais</button>
    </section>
  </main>
</template>
