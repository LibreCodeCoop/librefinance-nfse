<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Bulk NFS-e, ADN distribution and monthly report (0.13.0)

Three additions ported from akaunting-nfse, all API-first with a small panel in the app:

| Feature | akaunting-nfse | Here |
|---|---|---|
| Bulk emission | `BulkActions/Invoices.php`, `Http/Controllers/BulkEmission*Controller.php`, `Application/BulkEmission*.php`, `Jobs/ProcessBulkEmissionUnit.php` (queued unit per invoice, max 100) | `BulkNfseService`, synchronous, max 50 invoices per request |
| ADN sync | `Console/Commands/SyncAdn.php`, `Application/AdnSynchronizationService.php`, `Application/AdnImportCandidateClassifier.php`, `Http/Controllers/AdnController.php` | `AdnSyncService` (read-only) + `AdnDistributionTransport` |
| Closing | `Http/Controllers/ClosingController.php`, `Application/CompetenceClosingReport.php` | `NfseReportService` (JSON / CSV) |

Nothing here posts to the ledger: akaunting-nfse's "ledger" (`FiscalLedgerApiController`) is a read-only list
of fiscal receipts and its closing is a report, so no journal is created (the core's `postModuleJournals()` is
not used).

## Bulk NFS-e from sales invoices

`POST /api/spaces/{spaceId}/companies/{companyId}/invoice-nfse/bulk` (operator)

```json
{"issuerCnpj": "…", "mode": "emit", "documentIds": "12,13,14", "facts": {"nationalTaxCode": "010101"}}
{"issuerCnpj": "…", "mode": "submit", "documentIds": "12,13", "expectedProfileRevision": 7,
 "authorizeRestrictedSubmission": true, "authorizeProductionSubmission": true}
```

- `documentIds`: comma-separated ids (a JSON array of ids is also accepted), duplicates collapsed, at most
  **50** (`bulk_too_many_documents`), malformed `invalid_document_id`.
- `mode: emit` runs `InvoiceNfseService::create()` per invoice: a draft from the invoice, or a replay of its
  active NFS-e (one active NFS-e per invoice, slice 5). Nothing is sent.
- `mode: submit` emits (or replays) and then submits each **draft** through `InvoiceNfseService::submit()` and
  `FiscalSubmissionService`, so every per-document gate applies. In addition the request is refused **before any
  invoice is touched** when: `authorizeRestrictedSubmission` is not the literal JSON `true`
  (`explicit_authorization_required`); the issuer profile is in production and `authorizeProductionSubmission`
  of this bulk request is not the literal `true` (`production_authorization_required`); the environment's
  server-owned opt-in is off (`restricted_submission_disabled` / `production_submission_disabled`, 403);
  `expectedProfileRevision` is not the current profile revision (`stale_profile_revision`, 409).
- An invoice whose NFS-e is accepted (`already_accepted`), in flight or ambiguous (`submission_in_progress`) or
  has a pending substitution (`substitution_pending`) is reported as `skipped` and never sent again.
- An invoice whose last NFS-e was **cancelled or rejected** has no active NFS-e: as with the single
  `POST …/invoice-nfse` + submit routes, the bulk run emits a new draft for it and, in `submit` mode, submits it
  (a new NFS-e). Leave such invoices out of the request when no new NFS-e is wanted.
- A gate refusal met while running (opt-in, authorization, permission, stale revision…) stops the run; the rest
  are `not_attempted` with that code and `aborted` is set. Submissions also stop being started after 240 s
  (`time_budget_exceeded`). Every step is idempotent per invoice: repeat the request for what was not attempted.
- An unexpected failure of one invoice (anything but a domain error code) is logged, reported as `error` with
  code `internal_error`, and stops the run like a gate refusal (the rest are `not_attempted`); the run is still
  recorded.

Response (200): `runId`, `mode`, `environment` (submit only), `requested`, `summary` (count per outcome),
`aborted`, and `results[]` with `documentId`, `outcome`, `code`, and when an NFS-e exists `nfseId`, `draftId`,
`status`, `environment`, `accessKey`, `nfseNumber` (`submissionStatus`, or `codes` for a preparation refusal).

| outcome | meaning |
|---|---|
| `created` / `replayed` | emit mode: draft created / active NFS-e replayed |
| `accepted` / `rejected` / `pending` | submit mode: SEFIN accepted / rejected (`submission_rejected`, `submission_not_sent`) / unconfirmed, consult it (`submission_uncertain`…) |
| `not_prepared` | offline DPS preparation refused (`codes`), nothing reserved or sent |
| `skipped` | see above |
| `error` | the invoice's error code (`invoice_not_issued`, `category_issuance_refused`, `document_not_found`, …), or `internal_error` |
| `not_attempted` | after `aborted` |

Runs are recorded in `lfn_bulk_runs` (the mode in column `run_mode`); `GET …/invoice-nfse/bulk-runs?issuerCnpj=…&limit=20` (viewer) lists the
newest with their results. Akaunting queues one job per unit because its HTTP workers must not wait for SEFIN;
here a run is bounded (50 invoices, time budget) and synchronous, so no background job is needed.

## ADN distribution (read-only)

The ADN contributor API distributes every DF-e (NFS-e, events) that concerns a CNPJ, by NSU
(`GET https://adn[.producaorestrita].nfse.gov.br/contribuintes/DFe/{NSU}?lote=true&cnpjConsulta={CNPJ}`,
mTLS with the issuer certificate), through nfse-php's `AdnClient::getDfe()`. This lets LibreFinance see NFS-e
issued elsewhere for the company, for instance by Akaunting running in parallel, NFS-e received by the company,
and events registered outside (a cancellation `101101` made on the portal).

| Route | Role | |
|---|---|---|
| `POST …/companies/{companyId}/adn/sync` `{issuerCnpj, pages?}` | operator | fetch up to `pages` batches (default 5, max 20) after the cursor |
| `GET …/adn/status?issuerCnpj=` | viewer | cursors and reconciliation counts per environment |
| `GET …/adn/documents?issuerCnpj=&environment=&role=&notKnownOnly=1&afterId=&limit=` | viewer | metadata only, never the XML |
| `GET …/adn/documents/{id}?issuerCnpj=` | operator | one document with its XML as distributed |

- The environment is the issuer profile's. The transport (`AdnDistributionTransport`) is **off by default** and
  uses the same server-owned system values as the municipal parameters (`librefinance_nfse_restricted_submission`,
  `librefinance_nfse_production_submission`). A production ADN read needs only the production opt-in (no
  per-request flag), like every other read-only lookup. GET only, fixed official base, the two AdnClient paths,
  no redirects, 120 s per synchronization.
- The cursor (`lfn_adn_cursors`: last NSU per space, company, environment and CNPJ) advances in the same
  transaction that stores the batch, fenced by the NSU it was read from (`adn_sync_concurrent`, 409, when another
  run moved it). A failure keeps the previous cursor and records `lastError`; the next run repeats the batch.
  Documents are unique per NSU (a repeated one is counted in `duplicates`). An HTTP 404 with
  `NENHUM_DOCUMENTO_LOCALIZADO`, or an empty batch, ends the run (`finished: true`). The cursor moves to the
  highest document NSU of the batch; the response's `ultimoNSU` (the distribution's last NSU overall) is used
  only for a batch without documents, so no document between the two is ever skipped.
- Each document (`lfn_adn_documents`) keeps NSU, access key, type, event type, generation time, the company's
  role (`emitted` / `received` / `intermediated` / `event` / `unknown`, as Akaunting's classifier), NFS-e number,
  competence, service value, emitter and taker documents, the decoded XML (up to 2 MB) and its SHA-256.
  **Oversized documents** (decoded XML over 2 MB, `AdnSyncService::XML_MAX`) are neither parsed nor stored: they
  keep only the envelope metadata (NSU, access key, type, event type, generation time), their size and SHA-256.
  XML with a DOCTYPE is never parsed (no entities, no network).
- Before nfse-php decodes a batch, the transport checks every `LoteDFe[*].ArquivoXml` (strict base64, then gzip
  inflated with a bound of 4 × 2 MB) and refuses the whole response otherwise, as it does a body over 10 MB:
  `adn_response_too_large` (502), cursor kept, `lastError` recorded.
- Reconciliation is computed when read, against the local records: `knownLocally` (an accepted submission with
  the same access key), `emittedNotKnownLocally` (issued elsewhere), `cancelledElsewhere` (a cancellation event
  for a key still accepted here). The ADN reports `tipoEvento` as words: `CANCELAMENTO` (or the code `101101`) is a
  cancellation (`cancellationEvents`); `CANCELAMENTO_POR_SUB` (the stored value is cut at 20 characters; also
  `105102`) is a cancellation by substitution, counted only in `substitutionCancellationEvents`, never as a plain
  cancellation. Access keys are kept whole (upper-cased, separators stripped): they are alphanumeric since
  SEFIN 1.8.0 (`AccessKey`), also when read from the `infNFSe/@Id` (`NFS` + 50 `[0-9A-Z]`). **Nothing local is changed**: unlike Akaunting, which marks a local receipt cancelled
  from the event, here an operator decides (the cancellation stays the existing, audited flow).
- Upstream failures return `adn_query_failed` (502) with the HTTP status only (`adn_response_too_large`, 502,
  for a refused batch).

Not ported: Akaunting's review queue that imports received NFS-e as draft bills (`AdnController::importDraft`,
`AdnAccountingPreview`) and the per-invoice event list (`NFSe/{chave}/Eventos`; the transport already allows
that path).

## Monthly NFS-e report

`GET …/companies/{companyId}/nfse-report?issuerCnpj=…&competence=YYYY-MM&environment=production|restricted&format=json|csv`
(viewer). Every NFS-e accepted for the company in that environment whose draft competence is in the month:

- `status`: `issued`, `cancelled` (registered cancellation) or `substituted` (replaced by an accepted
  substitution). The status is derived from the submission and cancellation records of every NFS-e of the
  invoice (`InvoiceNfseState::project()`), not from the stored link, so an original whose substitute SEFIN
  accepted reads as `substituted` even before the invoice is synchronized. As in Akaunting, cancelled and substituted NFS-e are listed but **never added to the totals**.
- Amounts from the preserved authorized NFS-e XML (`source: authorized_xml`): `serviceMinor` (vServ),
  `issMinor` (vISSQN) and `issWithheld` (tpRetISSQN 2/3), `irrfMinor` (vRetIRRF), `vRetCSLLMinor` (vRetCSLL as
  written: since NT 007/2026 the **PIS + COFINS + CSLL** withheld total, kept for reconciliation), `cpMinor`
  (vRetCP), `federalWithheldMinor` (IRRF + vRetCSLL + CP), `liquidMinor` (vLiq). `pisMinor`, `cofinsMinor` and
  `csllMinor` split vRetCSLL from the emission's stored facts (`lfn_invoice_nfse.facts` `federalWithheld`) when
  they add up to exactly vRetCSLL (all zero when there is neither vRetCSLL nor a social withholding); otherwise
  they are null and the summary counts the row in `withheldSplitUnknown` (NFS-e not emitted from an invoice, or
  facts that do not reconcile). Until 0.14.0 `csllMinor` carried the whole vRetCSLL. When `tpRetISSQN` is missing, `issWithheld` is null
  and the ISS counts as **due** (`issDueMinor`), not withheld. An XML over 2 MB or with a DOCTYPE is not parsed
  (the row falls back to `source: draft`). Without a preserved XML (`source: draft`) the service
  value is the draft's and the taxes are unknown; the summary counts these in `withoutAuthorizedXml` (consult
  the NFS-e to preserve its XML).
- `summary`: counts per status and totals of the issued NFS-e (service, ISS, ISS withheld / due, federal withheld,
  net). `adn`: NFS-e of the competence distributed by the ADN as emitted by the company but unknown locally.
- CSV: one row per NFS-e, decimal amounts, stable column names (`NfseReportService::COLUMNS`); a cell never
  starts with `=`, `+`, `-` or `@`.

## Schema (migration 001300)

`lfn_bulk_runs`, `lfn_adn_cursors` (unique `lfn_adnc_scope`), `lfn_adn_documents` (unique `lfn_adnd_nsu`, indexes
`lfn_adnd_key`, `lfn_adnd_role`). Portable types only.

## Tests

`tests/integration.php` blocks `bulk:` (29 checks, `LF_NFSE_BULK_PASS`) and `adn:` (28 checks,
`LF_NFSE_ADN_PASS`): request validation and default-off gates over HTTP, the real `InvoiceNfseService` over
synthetic submission doubles, a fake bulk gateway and profile (production literal flag), the report from drafts
and from a synthetic authorized XML, and the ADN sync with a synthetic certificate and a fake wire (never the
network).
