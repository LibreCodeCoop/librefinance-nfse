<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# NFS-e files in Nextcloud

Version 0.11.0 saves the authoritative NFS-e XML and the DANFSe PDF of an accepted NFS-e in Nextcloud
Files, through LibreFinance itself (the core `FinanceApi`), with an idempotent record per file and a
backfill for documents preserved earlier.

## Where the files go: the core `nfse` file layout (single template)

There is **one placeholder template per file type, configured in the core**, not in this app. The
folder and the file name come from the workspace's file layout of kind **`nfse`** in LibreFinance:
**Finance and tax › Files and receipt numbers** (pt-BR: *Financeiro e fiscal › Arquivos e número do
comprovante*; app URL `/apps/librefinance/?view=fileSettings&spaceId=<id>`, workspace managers), section
*Where files are saved*, kind *NFS-e (PDF and XML)*. The same page chooses the **root folder** of the kind.

The XML and the PDF share that template and the same values; they differ only by the extension the core
appends (`.xml`, `.pdf`). A template change applies to files written afterwards only: nothing already
written moves. This app has no template setting, route or table of its own; its settings screen links to
the core page.

### Default

The core default for `nfse` (owner-approved, lowest impact: next to the month's payment receipts):

```
{year}_Comprovantes de Pagamento/{month} - {month_name}/NFSe/{nfse_number}
```

e.g. `2026_Comprovantes de Pagamento/12 - Dezembro/NFSe/77.xml` and `…/NFSe/77.pdf`.

### Placeholders available for `nfse`

Values this app passes (`NfseFileValues`), all strings or null (unknown):

| Placeholder | Value |
|---|---|
| `{nfse_number}` | NFS-e number (`nNFSe`; from the XML when the receipt lacks it) |
| `{chave_acesso}` | NFS-e access key, as returned |
| `{rps_number}` | DPS number of the submission (`nDPS`, as reserved) |
| `{cnpj}` | issuer CNPJ, **14 digits** (a formatted CNPJ carries `/`, which the core would turn into a space) |
| `{customer_name}` | taker name (`infDPS/toma/xNome` of the NFS-e XML) |
| `{customer_tax_id}` | taker CNPJ / CPF / NIF, as in the XML (digits) |
| `{year}` `{yy}` `{month}` `{month_name}` `{month_short}` `{day}` `{yyyymm}` `{yyyymmdd}` | from `date` |

`date` is the **Brazilian calendar date** (America/Sao_Paulo) of the NFS-e issue, `YYYY-MM-DD` (the format
the core requires): the receipt issue time stored as `issued_at`; an issue at 23:30 -03:00 stays on its
own day; a time without offset is taken as Brazilian local time. An unusable date reports
`invalid_file_date` and writes nothing.

The core's other placeholders (`{space}`, `{kind}`, …) are filled by the core itself; the core refuses any
value key the `nfse` kind does not declare. Core template syntax: `{x:N}` pads digits / cuts text to N,
`{x?text}` is used when the value is empty (e.g. `{customer_name?sem tomador}`); without a fallback an
empty value vanishes and the separators left over are cleaned.

### Values are not pre-sanitized here

The core (`PathTemplate`) cleans every value: `/` becomes a space, `\ : * ? " < > |`, control and
invisible format characters are removed, spaces collapse, each segment is cut to 200 bytes, a value can
never create a folder or leave the root. So values are passed as they are (case, accents and punctuation
kept: `Cliente / Árvore: Ltda.`). Only what the core would **refuse** instead of cleaning is normalized here,
so one odd taker name never blocks the file: control/format characters (tabs, line breaks, bidi overrides)
become a space or are dropped, and a value is cut to 255 characters.

## Routes

All under `/apps/librefinance_nfse/api/spaces/{spaceId}/companies/{companyId}`.

| Verb | Path | Role | Body / query | Effect |
|---|---|---|---|---|
| POST | `/drafts/{draftId}/store-fiscal-files` | operator | – | backfill (below); `results` per kind and `files` |
| POST | `/invoices/{documentId}/nfse/store-files` | operator | `issuerCnpj` | backfill of the invoice's current accepted NFS-e; returns `results` and the invoice status |

`GET /drafts/{draftId}/fiscal-evidence` and `GET /invoices/{documentId}/nfse` list the written files
(`files`: kind, status, path, fileId, errorCode, …). The path (which may carry a customer name) is shown to
**operators only**; viewers see the status. The invoice status has `actions.storeFiles` (true while the
current NFS-e is accepted, also while a substitution is pending). The bytes are downloaded from the
preserved artifact (`GET /drafts/{draftId}/fiscal-evidence/{artifactId}`, operator, integrity-checked).

## When files are written

Behind the trusted server-owned opt-in `librefinance_nfse_layout_files` (system value, boolean `true`
only; default off), as documented in [FISCAL-EVIDENCE.md](FISCAL-EVIDENCE.md).

* **On acceptance**: the XML and PDF of an NFS-e exist in this app once its evidence is preserved by the
  consultation (`consult-fiscal-evidence`). Every newly preserved `nfse_xml` / `danfse_pdf` is written after
  the evidence is committed; the consultation reports one code per document in `document.layoutFiles`.
* **Backfill**: `store-fiscal-files` (or the invoice `store-files`) writes the latest preserved XML and PDF
  of an accepted NFS-e: documents preserved before the option was on or whose write failed. No wire is used.
  `evidence_not_retrieved` (409) when no XML was preserved yet (consult first), `submission_not_accepted`
  (409), `artifact_files_disabled` (403) while the opt-in is off, `core_file_store_unsupported` (503) with a
  core lacking `storeModuleFile`.
* **Cancellation**: the cancellation event XML stays preserved as fiscal evidence only.

Result codes per file: `stored`, `already_stored`, `not_retrieved`, `skipped` (opt-in off),
`file_write_in_progress`, `file_claim_failed`, `core_file_store_unsupported`, or the core's code:
`file_root_not_configured` (no NFS-e root folder chosen in LibreFinance), `file_root_unavailable` (the
folder is gone or not writable by the person), `invalid_file_date`, `invalid_file_values`,
`file_name_empty` (the template's file name rendered empty: add a `{x?fallback}`), `file_date_required`,
`file_path_conflict`, `evidence_too_large`, `permission_denied`, … Any other failure is
`file_write_failed` (the original core code is only logged). A file that cannot be written never fails the
consultation; the failure is recorded and logged without content. `file_write_uncertain`: an earlier write
failed in a way that may have left a file (`file_write_failed`, `file_path_conflict`, …); it is not retried
automatically, so no duplicate is written; check the NFS-e folder and, if the file is missing, remove the
`lfn_artifact_files` row before a new backfill. When the core wrote the file but recording it failed, the
result is still `stored` and the log carries `file_stored_unrecorded`.

## Idempotency and collisions

`lfn_artifact_files` has one row per preserved artifact (unique `artifact_id`): `writing` (a claim,
compare-and-set), `stored` (path, Nextcloud file id, core evidence id) or `failed` (code). A stored artifact
is never written again, by a consultation or a backfill; a failed one is retried by the backfill only when
its code is known to happen before anything is written (`file_root_not_configured`, `file_root_unavailable`,
`invalid_file_values`, `invalid_file_date`, `file_date_required`, `file_name_empty`,
`unknown_file_placeholder`, `file_empty`, `evidence_too_large`, `permission_denied`, `module_disabled`,
`core_file_store_unsupported`); any other failure reports `file_write_uncertain`. A `writing` claim older
than 65 minutes (above Nextcloud's 60-minute request limit) can be taken over. The core never overwrites a
file: a name already taken in the folder gets ` (2)`, ` (3)`… The recorded path is the one actually written. Include
`{nfse_number}` or `{chave_acesso}` in the template's file name so two NFS-e never compete for one name.

## Core contract

```php
FinanceApi::storeModuleFile(int $spaceId, string $moduleId, string $kind, string $subjectId,
    array $values, string $extension, string $content): array // {path, evidence}
```

Called as `storeModuleFile($spaceId, 'librefinance_nfse', 'nfse', 'draft:<draftId>', $values, 'xml'|'pdf',
$content)`: capability `evidence.link`; the `nfse` layout's root folder and template
(`file_root_not_configured` when no root folder is set); written as the current user; never overwrites;
linked as evidence of `librefinance_nfse` / `draft:<draftId>`.

## Schema (0.11.0)

* `lfn_artifact_files` (`space_id`, `company_id`, `draft_id`, `submission_id`, `artifact_id` unique
  `lfn_artf_art`, `kind`, `status`, `path` varchar 4000, `file_id`, `evidence_id`, `error_code`,
  `attempts`, `created_by`, `created_at`, `updated_at`; index `lfn_artf_draft`).

Portable types only; nothing is backfilled by the migration.
