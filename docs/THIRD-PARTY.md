<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Bibliotecas JavaScript distribuídas

O bundle de produção do LibreFinance é gerado com Vite a partir do código-fonte do projeto, Vue e bibliotecas públicas Nextcloud. Ele não contém qualquer código copiado de softwares financeiros de terceiros.

Dependências declaradas de produção e suas licenças informadas nos manifests locais:

| Pacote | Licença | Observação |
| --- | --- | --- |
| Vue 3 / bibliotecas @vue | MIT | Interface reativa |
| @nextcloud/axios | GPL-3.0-or-later | Cliente HTTP Nextcloud |
| @nextcloud/router | GPL-3.0-or-later | Geração de rotas no Nextcloud |
| axios | MIT | Dependência transitiva do cliente HTTP |

A preparação offline de DPS usa `librecodeoop/nfse-php` (AGPL-3.0-or-later) fixada na revisão `107b0971122c6d7dc293bf865b275b2607d4c619` em `composer.lock`; suas dependências transitivas PHP devem ser reavaliadas a cada alteração do lock. O `vendor/` não é versionado.

Os textos integrais MIT, GPL e AGPL são mantidos em LICENSES/. Os pacotes transitivos devem ser reavaliados a cada alteração do lock de dependências. A existência deste inventário não substitui uma auditoria independente de todas as licenças e avisos dos artefatos gerados.
