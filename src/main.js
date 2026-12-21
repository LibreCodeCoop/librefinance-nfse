// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { createApp } from 'vue'
import App from './App.vue'
import './style.css'

// This app's own page (templates/index.php).
const root = document.getElementById('librefinance-nfse-app')
if (root) createApp(App, { spaceId: Number(root.dataset.spaceId), embedded: root.dataset.embed === '1' }).mount(root)

// The NFS-e screen inside the LibreFinance page (core docs/MODULE_SCREENS.md). It takes the place of the
// core "nfse" menu entry, which belongs to this module.
export const screen = {
  id: 'nfse',
  module: 'librefinance_nfse',
  label: 'NFS-e Nacional',
  group: 'financeTax',
  icon: 'fiscal',
  keywords: 'nfse nota fiscal servico dps sefin emissao cancelamento substituicao ibs cbs',
  managerOnly: false,
  mount(element, context) {
    const app = createApp(App, { spaceId: Number(context.spaceId), embedded: true })
    app.mount(element)
    return () => app.unmount()
  },
}
const lf = ((window.OCA ??= {}).LibreFinance ??= {})
;(lf.moduleScreens ??= []).push(screen)
