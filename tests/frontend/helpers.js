// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Fake LibreFinance + NFS-e HTTP layer for the screen tests: synthetic data only, every call recorded.

export const SPACE_ID = 7

export function syntheticCnpj(base12) {
  let cnpj = base12
  for (const weights of [[5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2], [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]]) {
    const remainder = [...cnpj].reduce((sum, digit, i) => sum + Number(digit) * weights[i], 0) % 11
    cnpj += remainder < 2 ? '0' : String(11 - remainder)
  }
  return cnpj
}

export const companyA = { id: 1, legal_name: 'Synthetic Issuer A', country: 'BR', active: true, tax_id: syntheticCnpj('999999990001') }
export const companyB = { id: 2, legal_name: 'Synthetic Issuer B', country: 'BR', active: true, tax_id: syntheticCnpj('999999990002') }

export function candidateProfile({ companyId, cnpj }, overrides = {}) {
  return {
    companyId, revision: 3, schemaVersion: 5, issuerCnpj: cnpj,
    municipalityCode: '3304557', serviceCode: '01.01', municipalRegistration: null,
    simplesOption: '3', simplesApuration: null, specialRegime: '0', issqnTaxation: '1',
    credentialRef: `nc-secret:${SPACE_ID}:${companyId}:synthetic-ref-0${companyId}`, createdAt: 1767225600,
    environment: 'restricted', dpsSeries: '00001', ...overrides,
  }
}

export function candidateReadiness({ companyId }, overrides = {}) {
  return {
    companyId, revision: 3, profileComplete: false,
    codes: ['simples_apuration_missing', 'future_unknown_code'],
    emissionBlockers: ['credential_binding_unresolved', 'official_schema_unverified',
      'municipality_catalog_unverified', 'service_catalog_unverified'],
    eligibleToEmit: false, officialSchemaVerified: false, authorizationStatus: null,
    emissionAvailable: false, ...overrides,
  }
}

export const compatible = ctx => ctx.kind === 'profile'
  ? { profile: candidateProfile(ctx), emissionAvailable: false }
  : candidateReadiness(ctx)

export class HttpError extends Error {
  constructor(status, error) {
    super('Request failed with status code ' + status)
    this.response = { status, data: { error } }
  }
}

/**
 * Builds the fake transport. `issuer(ctx)` answers the issuer-profile / issuer-readiness reads and may
 * return a promise (to delay) or throw an HttpError. Other module reads get empty, well-formed answers.
 */
export function fakeServer({ role = 'viewer', companies = [companyA, companyB], issuer = compatible, drafts = [] } = {}) {
  const calls = []
  const state = { drafts: [...drafts] }
  async function handle({ url, method = 'GET', data }) {
    const u = new URL(url, 'https://cloud.invalid')
    const path = u.pathname
    calls.push({ method, path, query: Object.fromEntries(u.searchParams), data })
    if (path === '/apps/librefinance/api/spaces') return { spaces: [{ id: SPACE_ID, role, timezone: 'America/Sao_Paulo' }] }
    if (path === `/apps/librefinance/api/spaces/${SPACE_ID}/companies`) return { companies }
    const base = `/apps/librefinance_nfse/api/spaces/${SPACE_ID}`
    if (!path.startsWith(base)) throw new HttpError(404, 'unexpected_route')
    const rest = path.slice(base.length)
    if (rest === '/drafts' && method === 'GET') return { drafts: state.drafts, nextAfterId: null }
    if (rest === '/drafts' && method === 'POST') {
      const draft = { id: state.drafts.length + 1, company_id: data.companyId, competence: data.competence,
        description: data.description, amount_minor: data.amountMinor, status: 'draft' }
      state.drafts.push(draft)
      return { draft }
    }
    if (rest === '/lookups/ufs') return { ufs: [], source: 'local' }
    const m = /^\/companies\/(\d+)\/(.+)$/.exec(rest)
    if (!m) throw new HttpError(404, 'unexpected_route')
    const companyId = Number(m[1]), tail = m[2], cnpj = u.searchParams.get('issuerCnpj')
    if (tail === 'issuer-profile' || tail === 'issuer-readiness') {
      if (method !== 'GET') return { profile: data }
      return issuer({ companyId, cnpj, kind: tail === 'issuer-profile' ? 'profile' : 'readiness' })
    }
    if (tail === 'dps-numbering') return { environment: 'restricted', serie: '00001', nextNumber: 1001, submissionEnabled: false }
    if (tail === 'category-issuance') return { categories: [] }
    if (tail === 'tax-associations') return { associations: [], taxes: [] }
    if (tail === 'tax-associations/catalog') return { identities: [], roles: [] }
    if (tail === 'approximate-taxes') return { sources: [], meta: { currentPage: 1, lastPage: 1, total: 0 } }
    if (tail === 'mail-settings') return { settings: { autoSend: false, cc: [], bcc: [], replyTo: null, subject: null, body: null },
      defaults: { subject: 'NFS-e {numero}', body: 'Segue a NFS-e.' }, placeholders: ['{numero}'] }
    if (tail === 'invoice-nfse/bulk-runs') return { runs: [] }
    throw new HttpError(404, 'unexpected_route')
  }
  const axios = async config => ({ data: await handle(config) })
  axios.get = url => axios({ url, method: 'GET' })
  return { axios, calls, state }
}

export function deferred() {
  let resolve
  const promise = new Promise(r => { resolve = r })
  return { promise, resolve }
}
