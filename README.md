<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# LibreFinance NFS-e Nacional

Nextcloud-native optional extension for Brazilian NFS-e draft preparation.

**0.2 is NOT an issuer.** The new optional `companyId` on a fiscal draft verifies an active legal company and matching issuer CNPJ in the same finance space, retaining compatibility with historic unlinked drafts. A linked draft is still not a fiscal authorization.

 It never contacts SEFIN/ADN, sends DPS, generates signed XML or fiscal credentials, nor creates an authorized NFS-e. This avoids fictitious fiscal documents and accidental production side effects. It stores *draft facts* with Nextcloud native authorization.

Company-scoped issuer profiles (immutable revisions, scoped credential reference only) and an offline readiness report are described in `docs/ISSUER-PROFILES.md`; readiness never asserts schema compatibility or authorization.

An API-only, offline DPS preparation (`docs/DPS-PREPARATION.md`) builds and validates an unsigned DPS with the pinned `nfse-php` revision; install the runtime with `composer install --no-dev --no-plugins --no-scripts` (PHP 8.3+, ext dom/libxml/mbstring/openssl). It never signs, reserves a number or contacts a fiscal service.

Accepted NFS-e XML and DANFSe PDF can be saved in Nextcloud Files through LibreFinance itself, at the workspace's single NFS-e file layout template (configured in LibreFinance's file layout settings, kind NFS-e; default `{year}_Comprovantes de Pagamento/{month} - {month_name}/NFSe/{nfse_number}`): see `docs/ARTIFACT-PATHS.md`.
Accepted NFS-e can be e-mailed to the taker (DANFSe and XML attached) through Nextcloud's mailer: off by default, automatic sending per company for production NFS-e only, manual send / resend with a log; see `docs/TAKER-EMAIL.md`.

Bulk NFS-e from up to 50 sales invoices per request (emit, or emit and submit with the literal authorization flags), a read-only ADN DF-e synchronization by NSU (sees NFS-e issued elsewhere, received ones and events; off by default) and a monthly NFS-e report (JSON/CSV) are described in `docs/BULK-AND-ADN.md`.

Per-category issuance policies (issue / do not issue, with justification and history) and fiscal associations of existing core taxes (ISSQN, PIS, COFINS, CSLL, IRRF, CP, IBS, CBS; due or withheld) are described in `docs/CATEGORY-AND-TAX-POLICIES.md`.

With LibreFinance core 0.18.68 or later, issued production NFS-e (status, taker, invoice link and ISS, PIS, COFINS, withheld federal taxes, CBS and IBS from the authorized XML) are published to other apps through the core fiscal document contract: see `docs/FISCAL-DOCUMENTS.md`.

With LibreFinance core 0.18.80 or later, the NFS-e screen is shown inside the LibreFinance page (Manage > Finance and tax), taking the place of core's NFS-e entry: see `docs/SCREENS.md`.

The next emission implementation must adapt the separately maintained AGPL PHP package `librecodeoop/nfse-php`, without copying code from Akaunting. Only actual SEFIN and ADN responses can transition fiscal statuses into authorized or cancelled; the signed XML must be authoritative and retained with audited versions in Nextcloud Files. Credentials must be provisioned through a dedicated vault with explicit operator authorization, scoped to taxpayer identity and environment. The module's domain must validate against the effective current official XSD, municipality-specific rules and legislated competence dates. No success can be claimed before production-restricted normative tests and a fiscal review.

Official NFS-e documentation: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual/documentacao-atual and homologation: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/producao-restrita
