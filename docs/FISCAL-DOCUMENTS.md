<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Issued NFS-e as fiscal documents

With LibreFinance core 0.18.68 or later, the app registers the fiscal document source `nfse.national`
(`RegisterFiscalDocumentSourcesEvent`). Other apps, for example the accounting app that reconciles the CBS/IBS
assisted assessment, read the workspace's issued NFS-e through the core API instead of the NFS-e tables:

- `GET /api/spaces/{spaceId}/fiscal-document-sources` lists `nfse.national`.
- `GET /api/spaces/{spaceId}/fiscal-documents?source=nfse.national&from=YYYY-MM-DD&to=YYYY-MM-DD&afterKey=`
  returns the documents ordered by access key (core checks `reports.read`, paginates and validates each page).

The source is read-only: it never calls SEFIN, writes, or exposes credentials.

## What is listed

Only NFS-e **accepted in the production environment** are fiscal documents. Restricted-production (test)
NFS-e are never listed. Each NFS-e appears once:

| Field | Value |
| --- | --- |
| `key` | access key (`chNFSe`) |
| `model` / `direction` | `nfse` / `outbound` |
| `status` | `cancelled` when the cancellation is registered; `replaced` when an accepted substitution replaced it (projected from the invoice links, so it does not wait for a sync); otherwise `authorized` |
| `number` | NFS-e number |
| `issuedAt` | SEFIN processing time, UTC epoch seconds |
| `competence` | the draft's competence |
| `issuerTaxId` / `counterpartyTaxId` | issuer CNPJ / taker CNPJ or CPF from the authorized XML |
| `totalMinor` | service value (`vServ`) of the authorized XML, else the draft amount |
| `invoiceId` | linked LibreFinance sales invoice, when the NFS-e was emitted from one |

## Taxes

Read from the authorized NFS-e XML kept as evidence (`nfse_xml`), with the same safe parsing as the monthly
report. A line appears only when its amount is in the XML; an NFS-e without stored XML is listed without taxes.

| `tax` | Amount | Base | Rate | Withheld | Situation / classification |
| --- | --- | --- | --- | --- | --- |
| `ISS` | `vISSQN` | `vBC` (else service value) | `pAliqAplic` | `tpRetISSQN` 2 or 3 | `tribISSQN` |
| `PIS` / `COFINS` | `vPis` / `vCofins` | `vBCPisCofins` | `pAliqPis` / `pAliqCofins` | by `tpRetPisCofins` (PIS: 1, 3, 4, 5, 9; COFINS: 1, 3, 4, 6, 7) | `CST` |
| `IRRF`, `INSS` | `vRetIRRF`, `vRetCP` | service value | — | yes | — |
| `CSLL` | with `tpRetPisCofins` (NT 007) `vRetCSLL` is PIS + COFINS + CSLL withheld, so CSLL = `vRetCSLL` minus the withheld PIS and COFINS, listed only when the code withholds CSLL (3, 7, 8, 9); without it, `vRetCSLL` | service value | — | yes | — |
| `CBS`, `IBS_UF`, `IBS_MUN` | `totCIBS` `vCBS`, `vIBSUF`, `vIBSMun` | `IBSCBS/valores/vBC` | effective rate (`pAliqEfet…`, else `pCBS`/`pIBSUF`/`pIBSMun`) | no | DPS `CST` / `cClassTrib` |

Rates are percentages as written in the XML. Tests: `tests/fiscal-documents.php` (synthetic data only).
