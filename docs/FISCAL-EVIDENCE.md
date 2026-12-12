<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Fiscal evidence and cancellation (restricted environment, API only)

Version 0.5.0 adds retrieval and preservation of fiscal evidence and a cancellation
operation on top of the restricted-environment submission of 0.4.0. Nothing here
asserts official authorization, production fiscal validity or official schema
compatibility: every response carries `restrictedOnly: true`,
`productionFiscalValidity: false`, `officialSchemaVerified: false` and
`authorizationStatus: null`. There is no UI in this release.

## Routes

| Route | Role | Purpose |
| --- | --- | --- |
| `GET /api/spaces/{spaceId}/companies/{companyId}/drafts/{draftId}/fiscal-evidence` | viewer | Submission identity, artifact metadata (id, kind, SHA-256, size), cancellation state. Never content, secrets or raw upstream bodies. |
| `GET .../fiscal-evidence/{artifactId}` | operator | One artifact with `contentBase64`; size and SHA-256 are re-verified on every read (`artifact_integrity_failed` otherwise). |
| `POST .../consult-fiscal-evidence` | operator | Read-only consultation by DPS identity (document) and by access key (cancellation event). |
| `POST .../cancel-fiscal-document` | operator | Cancellation event 101101, sequence 1, of an accepted restricted document. |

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

## Cancellation

Requires, in this order: operator role, company/CNPJ binding, restricted environment,
`authorizeRestrictedCancellation` as a literal JSON `true`, the trusted server-owned opt-in
(`librefinance_nfse_restricted_submission`, default off), a reason code (`1`, `2`, `9`) and
15–255 character reason, an `idempotencyKey` (8–64 of `[A-Za-z0-9_.:-]`) and the exact
`expectedAccessKey` of an `accepted` submission.

* One cancellation per document (`lfn_fiscal_cancellations`, unique submission and unique
  workspace/company/idempotency key). Another key or reason is `cancellation_conflict`.
* Reserve → fenced `signing` → signed event persisted → fenced `submitting` → outcome. Credentials
  come from the immutable binding stored with the submission, never the latest profile.
* Outcomes: `registered`, `rejected` (definitive 4xx other than 408/409/425/429), `not_sent`,
  `uncertain` (timeouts, 5xx, 3xx, incomplete or `sucesso != true` answers).
* `uncertain`/`submitting`/`signing` require consultation: replay returns `consultation_required`
  and a POST is never repeated automatically. A consultation that finds the event absent
  (`absent_after_consult`) permits an explicit, fenced retry with the same key; a `submitting` row
  is never reopened by absence alone.
* A 2xx answer is `registered` only with an explicit `sucesso: true`; any other 2xx body is `uncertain`.
* The signed event must carry the authorized reason code and text (`cMotivo`/`xMotivo`) or it is
  refused (`event_identity_mismatch`) before the wire. An event read back is accepted only for type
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
  transmission happens. Restricted-environment behavior must be qualified separately by the
  coordinator.
