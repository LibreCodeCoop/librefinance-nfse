<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Fiscal evidence and cancellation (API only)

Version 0.5.0 added retrieval and preservation of fiscal evidence and a cancellation
operation on top of the restricted-environment submission of 0.4.0. Version 0.6.0
extends both to the production environment (see [SUBMISSION.md](SUBMISSION.md)).
Every operation runs in the environment stored with the submission, through that
environment's fixed official host and its own server-owned opt-in
(`librefinance_nfse_restricted_submission` or `librefinance_nfse_production_submission`,
default off). Read-only operations (evidence consultation and artifact retrieval) need only
that system value, also in production: they have no fiscal effect. Cancellation is a write: in
production it needs both `librefinance_nfse_production_submission` and the explicit per-request
`authorizeProductionCancellation: true`. Nothing here asserts official schema compatibility.
Responses carry `environment` (`null` while the draft has no submission), `restrictedOnly`
(`true` for a restricted submission, and also while there is no submission yet),
`productionFiscalValidity` (`true` only for an accepted production document),
`officialSchemaVerified: false` and `authorizationStatus: null`; `fiscal-evidence` also
reports `restrictedEvidenceEnabled` and `productionEvidenceEnabled`. There is no UI in
this release.

## Routes

| Route | Role | Purpose |
| --- | --- | --- |
| `GET /api/spaces/{spaceId}/companies/{companyId}/drafts/{draftId}/fiscal-evidence` | viewer | Submission identity, artifact metadata (id, kind, SHA-256, size), cancellation state. Never content, secrets or raw upstream bodies. |
| `GET .../fiscal-evidence/{artifactId}` | operator | One artifact with `contentBase64`; size and SHA-256 are re-verified on every read (`artifact_integrity_failed` otherwise). |
| `POST .../consult-fiscal-evidence` | operator | Read-only consultation by DPS identity (document) and by access key (cancellation event). |
| `POST .../cancel-fiscal-document` | operator | Cancellation event 101101, sequence 1, of an accepted document, in the environment it was issued in. |

Every read is scoped by workspace, company and draft; a foreign scope yields
`draft_not_found`/`company_not_found`, never data. Company identity is verified through the
core public API (`requireModule`, `requireCompanyCnpj`).

## Artifacts

Stored in `lfn_fiscal_artifacts`, append-only, unique per (document, kind, SHA-256):

* `nfse_xml` – the authoritative NFS-e XML exactly as returned. It is stored only if its
  embedded `infDPS/@Id` equals the reserved DPS identity (`identityVerified: true`); a
  different DPS identity is refused (`artifact_identity_mismatch`) and nothing is stored.
  An XML without an `infDPS` identity is stored with `identityVerified: false`.
* `danfse_pdf` – local rendering by the pinned `NfseClient::getDanfse`. If the renderer
  fails, the consultation reports `printableCode: danfse_unavailable` and no PDF is invented.
* `cancellation_request_xml` – the signed event that was sent (also kept in the cancellation row
  before the wire is reached).
* `cancellation_event_xml` – the event returned by the event query, accepted only if its `chNFSe`
  equals the document access key.

A changed answer on a later consultation adds a new artifact; earlier ones are never altered.
The signed submission XML and its hash remain in `lfn_submissions`.

## Saving the documents in Nextcloud Files (opt-in)

With the trusted system value `librefinance_nfse_layout_files` set to boolean `true` (default off; no request
can enable it), every **newly** preserved `nfse_xml` and `danfse_pdf` of a consultation is also saved in
Nextcloud Files through the core `FinanceApi::storeModuleFile()`: as the person consulting, in the workspace's
NFS-e file layout (root folder and the single placeholder template of kind `nfse`, configured in LibreFinance's
file layout settings; the XML and the PDF differ only by extension), and linked as evidence of
`librefinance_nfse` / `draft:<draftId>`. Placeholder values: `date` (the Brazilian calendar date of the issue),
`nfse_number`, `chave_acesso`, `rps_number` (DPS number), `cnpj` (the issuer), `customer_name` and
`customer_tax_id` (see [ARTIFACT-PATHS.md](ARTIFACT-PATHS.md)). Each write is recorded per artifact
(`lfn_artifact_files`), so a repeated consultation never writes the same artifact again.

The database artifact stays the authoritative evidence: a file that cannot be written never fails the
consultation. The result reports one code per document in `document.layoutFiles` (`stored`,
`file_root_not_configured`, `file_root_unavailable`, `invalid_file_date`, `file_write_failed` or another core
error code) and the failure is logged without content. A document whose save failed (or that was preserved
while the option was off) is written by the backfill route `store-fiscal-files`; consultations are
interactive (the signed-in operator), so the file is always written as that person.

Documents of both environments use the same layout. Restricted-environment documents have no fiscal
validity: only enable the option for a workspace whose NFS-e folder is meant for the environment its
issuer profiles use.

## Cancellation

Requires, in this order: operator role, company/CNPJ binding, `environment` (`restricted` or
`production`, otherwise `restricted_environment_required`, the code of the restricted-only
release), `authorizeRestrictedCancellation` as a literal JSON
`true`, for production also `authorizeProductionCancellation` as a literal JSON `true`
(`production_authorization_required`, 422), the trusted server-owned opt-in of that environment
(default off; `restricted_submission_disabled` / `production_submission_disabled`, 403), a reason
code (`1`, `2`, `9`) and 15–255 character reason, an `idempotencyKey` (8–64 of `[A-Za-z0-9_.:-]`),
a submission issued in that same environment (`submission_environment_mismatch`, 409) and the exact
`expectedAccessKey` of an `accepted` submission.

* One cancellation per document (`lfn_fiscal_cancellations`, unique submission and unique
  workspace/company/idempotency key). Another key or reason is `cancellation_conflict`, except
  after a definitive rejection (below).
* Reserve → fenced `signing` → signed event persisted → fenced `submitting` → outcome. Credentials
  come from the immutable binding stored with the submission, never the latest profile.
* Outcomes: `registered`, `rejected` (definitive 4xx other than 408/409/425/429), `not_sent`,
  `uncertain` (timeouts, 5xx, 3xx, incomplete or unproven 2xx answers).
* Access keys: 50 characters, alphanumeric since SEFIN 1.8.0 (XSD 1.02 `TSChaveNFSe`
  `[0-9]{9}[0-9A-Z]{14}[0-9]{22}[0-9A-Z]{4}[0-9]`; the 1.01-20261020 layout and the numeric 1.01 one are
  also accepted). `expectedAccessKey` is upper-cased and stripped of separators before the comparison
  (`AccessKey`).
* `uncertain`/`submitting`/`signing` require consultation: replay returns `consultation_required`
  and a POST is never repeated automatically. A consultation that finds the event absent
  (`absent_after_consult`) permits an explicit, fenced retry with the same key; a `submitting` row
  is never reopened by absence alone.
* `rejected` (SEFIN refused the event, nothing registered) is **retryable** (0.15.2,
  `CANCEL_RETRYABLE` = `reserved`, `not_sent`, `absent_after_consult`, `rejected`; `retryAllowed: true`):
  the same request sends a new POST under a new, fenced attempt (never a replay), and a request with
  a corrected reason and/or a new idempotency key **re-keys** the same row (idempotency hash, request
  hash, reason code and text updated, fenced on status `rejected` and the observed attempt count;
  `idempotency_key_conflict` when the new key belongs to another document) and is then sent. The earlier
  attempts stay in `lfn_submission_events`. All production gates apply to every retry.
* A 2xx answer is `registered` when it proves the registration. The real SEFIN answer is HTTP 201
  `{"eventoXmlGZipB64": "..."}` without `sucesso`: it is `registered` only if the value is strict
  base64 of gzip (inflated at most 1 MiB) of a well-formed event XML without DOCTYPE, of type 101101,
  sequence 1 and for exactly this access key; that XML is then preserved at once as the
  `cancellation_event_xml` artifact (source `cancel`), so no consultation is needed afterwards. An
  explicit `sucesso: true` also registers. A non-JSON body, a non-empty `erro`/`erros`, or any other
  2xx body is `uncertain`.
* SEFIN error codes: `sefinErrors` (cancellation and submission projections, invoice status) lists
  `{code, description}` parsed from the stored answer's JSON `erro`/`erros` (codes `E` + 3–4 digits,
  descriptions without markup or control characters, at most 300 characters, at most 20 entries;
  complements, XML and identifiers never leave). Empty while a row is between attempts
  (`reserved`/`signing`/`submitting`) or `not_sent`. `errorCode` keeps the stable code
  (`gateway_rejected_400`). Retrying a rejected row clears its stored answer (status, hash, body) when the new
  attempt is claimed; the earlier answer's hash and code stay in the evidence events and its SEFIN codes are
  logged (`rejected cancellation retried`).
* The signed event must carry the authorized reason code and text (`cMotivo`/`xMotivo`) and the
  environment's `tpAmb` (2 restricted, 1 production) or it is refused (`event_identity_mismatch`)
  before the wire. An event read back is accepted only for type
  101101, sequence 1 and the exact access key.
* The signed request is published as `cancellation_request_xml` whenever the cancellation is
  registered, whether the POST answered or a later consultation confirmed it (once per hash).
* Artifact download also requires the active issuer company identity.
* The original submission, DPS identity and signed evidence are never changed or reissued.

## Gaps and qualification

* Official acceptance of the pinned library's cancellation event is not verified. The pinned
  `NfseClient` builds the event XML itself; its `dhEvento` format string contains an escaped
  backslash (`'Y-m-d\\\\TH:i:sP'`) that appears to emit a literal backslash. No event schema release
  is verified in this repository, so the restricted gateway may reject it.
* The certificate purpose `dps-signing` is reused to sign the event; no separate verified
  event-signing credential purpose exists, and none is invented.
* The restricted-environment answer formats for the event query (flat `eventoXmlGZipB64` and the
  nested `eventos` list) are those of the pinned client; real restricted behavior is unqualified.
* Automated tests use a synthetic certificate and a controlled fake transport only; no real
  transmission happens in either environment. Real restricted and production behavior must be
  qualified separately by the coordinator.
