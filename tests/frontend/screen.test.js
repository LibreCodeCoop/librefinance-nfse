// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// The NFS-e screen (src/App.vue) as LibreFinance shows it: issuer profile and readiness, company
// switching, fail-closed errors, secret-bearing answers and the draft workflow. These checks were
// end-to-end tests of the core's own NFS-e view before the screen moved into this app.
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import App from '../../src/App.vue'
import {
  SPACE_ID, companyA, companyB, compatible, candidateReadiness, candidateProfile,
  fakeServer, HttpError, deferred,
} from './helpers.js'

let server
vi.mock('@nextcloud/axios', () => {
  const axios = config => server.axios(config)
  axios.get = url => server.axios.get(url)
  return { default: axios }
})
vi.mock('@nextcloud/router', () => ({ generateUrl: path => path }))

const mounted = []
async function open(options = {}) {
  server = fakeServer(options)
  const wrapper = mount(App, { props: { spaceId: SPACE_ID, embedded: true }, attachTo: document.body })
  mounted.push(wrapper)
  await flushPromises()
  return wrapper
}
async function selectCompany(wrapper, company) {
  await wrapper.find('[data-test="company-select"]').setValue(company.id)
  await flushPromises()
}
const issuerCalls = () => server.calls.filter(c => /\/issuer-(profile|readiness)$/.test(c.path))
const readonlyValue = (wrapper, label) => {
  const dts = wrapper.findAll('[data-test="issuer-profile-readonly"] dt')
  const dt = dts.find(d => d.text() === label)
  return dt ? dt.element.nextElementSibling.textContent.trim() : undefined
}

beforeEach(() => { document.body.innerHTML = '' })
afterEach(() => { while (mounted.length) mounted.pop().unmount() })

describe('NFS-e screen registration', () => {
  it('registers one screen for the LibreFinance page and mounts it without its own page header', async () => {
    server = fakeServer()
    window.OCA = undefined
    const { screen } = await import('../../src/main.js')
    expect(window.OCA.LibreFinance.moduleScreens).toContain(screen)
    expect(screen).toMatchObject({ id: 'nfse', module: 'librefinance_nfse', group: 'financeTax', managerOnly: false })
    const element = document.createElement('div')
    document.body.appendChild(element)
    const unmount = screen.mount(element, { spaceId: String(SPACE_ID) })
    await flushPromises()
    expect(element.textContent).toContain('Perfil fiscal do prestador')
    // Inside LibreFinance the screen has no way back of its own.
    expect(element.querySelector('header a')).toBeNull()
    expect(server.calls.some(c => c.path === `/apps/librefinance/api/spaces/${SPACE_ID}/companies`)).toBe(true)
    unmount()
    expect(element.textContent).toBe('')
  })
})

describe('issuer profile and readiness', () => {
  it('shows the stored profile and the local readiness without implying authorization', async () => {
    const wrapper = await open()
    await selectCompany(wrapper, companyA)
    expect(readonlyValue(wrapper, 'Município IBGE')).toBe('3304557')
    expect(readonlyValue(wrapper, 'Código de serviço')).toBe('01.01')
    expect(readonlyValue(wrapper, 'Opção Simples Nacional')).toBe('3')
    // Absent facts are shown as absent, never filled with a default.
    expect(readonlyValue(wrapper, 'Regime de apuração (ME/EPP)')).toBe('—')
    expect(readonlyValue(wrapper, 'Inscrição municipal')).toBe('—')
    expect(readonlyValue(wrapper, 'Referência de credencial')).toContain('nc-secret:')
    expect(readonlyValue(wrapper, 'Ambiente da SEFIN')).toBe('produção restrita')
    const readiness = wrapper.find('[data-test="issuer-readiness"]')
    expect(readiness.text()).toContain('Revisão: 3')
    expect(readiness.text()).toContain('Dados locais completos: não')
    expect(readiness.text()).toContain('simples_apuration_missing')
    expect(readiness.text()).toContain('future_unknown_code')
    expect(readiness.findAll('ul')[1].findAll('li')).toHaveLength(4)
    expect(readiness.text()).toContain('o esquema oficial e a autorização são conferidos pela SEFIN no envio')
    // A read-only member gets no form, and opening the screen only reads.
    expect(wrapper.find('[data-test="issuer-profile"] form').exists()).toBe(false)
    expect(issuerCalls()).toHaveLength(2)
    expect(server.calls.every(c => c.method === 'GET')).toBe(true)
  })

  it('follows the selected company and shows a missing profile', async () => {
    const wrapper = await open({
      issuer: ctx => ctx.cnpj === companyB.tax_id
        ? (ctx.kind === 'profile' ? { profile: null, emissionAvailable: false }
          : candidateReadiness(ctx, { revision: null, codes: ['issuer_profile_missing'] }))
        : compatible(ctx),
    })
    await selectCompany(wrapper, companyA)
    expect(readonlyValue(wrapper, 'Município IBGE')).toBe('3304557')
    await selectCompany(wrapper, companyB)
    const readiness = wrapper.find('[data-test="issuer-readiness"]')
    expect(readiness.text()).toContain('Revisão: nenhuma')
    expect(readiness.text()).toContain('issuer_profile_missing')
    // Nothing of company A is left on screen for company B.
    expect(readonlyValue(wrapper, 'Município IBGE')).toBe('—')
    expect(wrapper.text()).not.toContain('synthetic-ref-01')
    // Each read carried one company and its own CNPJ.
    const calls = issuerCalls()
    expect(new Set(calls.map(c => c.path.match(/companies\/(\d+)/)[1]))).toEqual(new Set(['1', '2']))
    for (const call of calls) {
      const id = Number(call.path.match(/companies\/(\d+)/)[1])
      expect(call.method).toBe('GET')
      expect(call.query.issuerCnpj).toMatch(/^\d{14}$/)
      expect(call.query.issuerCnpj).toBe([companyA, companyB].find(c => c.id === id).tax_id)
    }
  })

  it('drops a delayed answer for a company that is no longer selected', async () => {
    const gate = deferred()
    const wrapper = await open({
      issuer: async ctx => {
        if (ctx.cnpj === companyA.tax_id) await gate.promise
        return compatible(ctx)
      },
    })
    await selectCompany(wrapper, companyA)
    await selectCompany(wrapper, companyB)
    expect(readonlyValue(wrapper, 'Referência de credencial')).toContain('synthetic-ref-02')
    gate.resolve()
    await flushPromises()
    expect(readonlyValue(wrapper, 'Referência de credencial')).toContain('synthetic-ref-02')
    expect(wrapper.text()).not.toContain('synthetic-ref-01')
  })

  it('leaves nothing behind when the screen closes before a delayed answer arrives', async () => {
    const gate = deferred()
    const wrapper = await open({ issuer: async ctx => { await gate.promise; return compatible(ctx) } })
    await selectCompany(wrapper, companyA)
    wrapper.unmount()
    mounted.pop()
    gate.resolve()
    await flushPromises()
    expect(document.body.textContent).not.toContain('synthetic-ref-01')
  })

  it.each([
    ['access is denied', 403, 'permission_denied'],
    ['the module is disabled', 403, 'module_disabled'],
    ['the CNPJ does not match the company', 422, 'issuer_company_mismatch'],
    ['the input is invalid', 422, 'invalid_cnpj'],
    ['the endpoint is not implemented', 501, 'not_implemented'],
    ['an older module has no profile routes', 404, 'module_not_found'],
  ])('fails closed when %s', async (_label, status, code) => {
    const wrapper = await open({ issuer: () => { throw new HttpError(status, code) } })
    await selectCompany(wrapper, companyA)
    expect(wrapper.find('[role="alert"]').text()).toBe(code)
    expect(wrapper.find('[data-test="issuer-readiness"]').exists()).toBe(false)
    expect(readonlyValue(wrapper, 'Referência de credencial')).toBe('—')
    expect(readonlyValue(wrapper, 'Município IBGE')).toBe('—')
  })

  it('shows no profile when the readiness read fails after the profile read', async () => {
    const wrapper = await open({
      issuer: ctx => { if (ctx.kind === 'readiness') throw new HttpError(403, 'permission_denied'); return compatible(ctx) },
    })
    await selectCompany(wrapper, companyA)
    expect(wrapper.find('[role="alert"]').text()).toBe('permission_denied')
    expect(readonlyValue(wrapper, 'Referência de credencial')).toBe('—')
    expect(wrapper.find('[data-test="issuer-readiness"]').exists()).toBe(false)
  })

  it('never shows or sends back unknown or secret-bearing fields of an answer', async () => {
    const secret = 'synthetic-private-key-material'
    const wrapper = await open({
      role: 'operator',
      issuer: ctx => ctx.kind === 'profile'
        ? { profile: { ...candidateProfile(ctx), privateKey: secret, certificatePassword: secret }, emissionAvailable: false }
        : candidateReadiness(ctx),
    })
    await selectCompany(wrapper, companyA)
    expect(document.body.innerHTML).not.toContain(secret)
    const inputs = wrapper.findAll('[data-test="issuer-profile"] input')
    expect(inputs.some(i => i.element.value === secret)).toBe(false)
    // Saving sends the known settings only.
    await wrapper.find('[data-test="issuer-profile"] form').trigger('submit')
    await flushPromises()
    const save = server.calls.find(c => c.method === 'POST' && c.path.endsWith('/issuer-profile'))
    expect(save).toBeTruthy()
    expect(JSON.stringify(save.data)).not.toContain(secret)
    expect(save.data).not.toHaveProperty('privateKey')
    expect(save.data.issuerCnpj).toBe(companyA.tax_id)
  })
})

describe('service drafts', () => {
  it('saves a draft that stays a draft, also when the profile routes are missing', async () => {
    const wrapper = await open({ role: 'operator', issuer: () => { throw new HttpError(404, 'module_not_found') } })
    await selectCompany(wrapper, companyA)
    const form = wrapper.find('[data-test="service-draft"] form')
    const fields = form.findAll('input')
    await fields[1].setValue('3304557')
    await fields[3].setValue('01.01')
    await fields[4].setValue('Synthetic fiscal service')
    await fields[5].setValue('80,00')
    await form.trigger('submit')
    await flushPromises()
    const post = server.calls.find(c => c.method === 'POST' && c.path.endsWith('/drafts'))
    expect(post.data).toMatchObject({ issuerCnpj: companyA.tax_id, companyId: companyA.id,
      municipalityCode: '3304557', serviceCode: '01.01', amountMinor: 8000 })
    expect(post.data.operationKey).toMatch(/^nfse:draft:/)
    // Saving a draft submits nothing to the SEFIN.
    expect(server.calls.some(c => /\/(submit|cancel|substitute)$/.test(c.path))).toBe(false)
    expect(wrapper.find('[role="status"]').text()).toBe('Rascunho salvo. Nenhuma nota fiscal foi emitida.')
    const row = wrapper.findAll('tr').find(r => r.text().includes('Synthetic fiscal service'))
    expect(row.text()).toContain('Synthetic Issuer A')
    expect(row.text()).toContain('(sem validade fiscal)')
    expect(row.text()).toMatch(/R\$\s*80,00/)
  })

  it('lets a read-only member see drafts but not prepare them', async () => {
    const wrapper = await open({ drafts: [{ id: 9, company_id: 1, competence: '2026-12-01',
      description: 'Synthetic stored draft', amount_minor: 1234, status: 'draft' }] })
    expect(wrapper.text()).toContain('Seu perfil permite consulta, mas não preparação de documentos.')
    expect(wrapper.find('form').exists()).toBe(false)
    const row = wrapper.findAll('tr').find(r => r.text().includes('Synthetic stored draft'))
    expect(row.text()).toMatch(/R\$\s*12,34/)
    expect(server.calls.every(c => c.method === 'GET')).toBe(true)
  })
})
