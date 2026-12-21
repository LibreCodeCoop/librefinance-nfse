<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# DPS submission (API only, off by default)

Version 0.4.0 added a durable, auditable submission of an already prepared DPS to
the **restricted production environment** (`producao restrita`) of the national
NFS-e gateway. Version 0.6.0 adds the **production environment** (`producao`),
selected per issuer profile and disabled by default behind its own server-owned
opt-in plus an explicit per-request production authorization. Nothing here makes a
claim of official schema compatibility, and there is no submission UI.

## Environments

| Environment | `environment` | Official base URL | `tpAmb` | DPS layout / schema release | Opt-in system value |
|---|---|---|---|---|---|
| Produção restrita | `restricted` | `https://sefin.producaorestrita.nfse.gov.br/SefinNacional` | 2 | 1.02 / `20261208` | `librefinance_nfse_restricted_submission` |
| Produção | `production` | `https://sefin.nfse.gov.br/SefinNacional` | 1 | 1.01 / `20260209` | `librefinance_nfse_production_submission` |

The environment and the DPS series come from the issuer profile revision
(see [ISSUER-PROFILES.md](ISSUER-PROFILES.md)), never from the request. Production
stays on schema release `20260209` (layout 1.01) until SEFIN moves production to
layout 1.02. Both base URLs are a fixed allowlist: a transport session is bound to
one environment and refuses any URL that is not under that environment's base,
including the other environment's host. Each system value must be the literal
boolean `true`; anything else keeps the environment off:

```php
'librefinance_nfse_restricted_submission' => true,  // produção restrita
'librefinance_nfse_production_submission' => true,  // produção (fiscal validity!)
```

Production **writes** (DPS submission and cancellation) need **both**
`librefinance_nfse_production_submission` set to `true` **and** the explicit
per-request production authorization (`authorizeProductionSubmission: true`;
cancellation: `authorizeProductionCancellation: true`). Production **read-only
lookups** (submission consultation, fiscal evidence consultation and retrieval,
numbering synchronization) need only the system value: they have no fiscal effect
and take no per-request production authorization.

## Routes (all under `/api/spaces/{spaceId}/companies/{companyId}/drafts/{draftId}`)

| Route | Role | Purpose |
|---|---|---|
| `POST /submit` | operator | same, in the environment of the issuer profile (restricted or production) |
| `POST /submit-restricted` | operator | validate, reserve the DPS identity, sign, submit once; restricted profiles only |
| `GET /submission-status` | viewer | safe projection of the latest submission |
| `POST /consult-submission` | operator | read-only recovery by DPS identity |

`submit-restricted` takes the same inputs as `prepare-dps` (`issuerCnpj`,
`expectedRequestHash`, `expectedProfileRevision`, `fiscalDate`, `facts`) plus
`environment` (must be exactly `restricted`) and
`authorizeRestrictedSubmission` (must be `true`). It is unchanged for restricted
profiles and refuses a production profile with `restricted_environment_required`.

`submit` takes the same inputs. `environment` may be empty (follow the profile) or
must equal the profile's environment (`environment_profile_mismatch` otherwise).
`authorizeRestrictedSubmission: true` is always required; for a production profile
`authorizeProductionSubmission: true` is required as well
(`production_authorization_required`, HTTP 422). There is no endpoint, host,
credential path or schema release parameter: the host is the fixed official host of
the profile's environment and the schema release is the one pinned for it.

Error codes added in 0.6.0: `production_submission_disabled` (403),
`production_authorization_required` (422), `environment_invalid` (422),
`environment_profile_mismatch` (422), `submission_environment_mismatch` (409: this
draft revision was already submitted in the other environment; create a new draft).

## Gates, in order

1. Core authorization (`requireModule` operator) and company/CNPJ binding
   (`requireCompanyCnpj`); foreign or inactive scopes fail closed.
2. Explicit request authorization (`authorizeRestrictedSubmission`), the
   environment of the issuer profile, and for production the explicit
   `authorizeProductionSubmission`.
3. Trusted server-owned opt-in of that environment: system value
   `librefinance_nfse_restricted_submission` or
   `librefinance_nfse_production_submission` must be boolean `true`. Default off
   (`restricted_submission_disabled` / `production_submission_disabled`, HTTP 403).
   A request cannot enable it.
4. Offline validation by `DpsPreparationService` (no writes, no credentials).
5. Durable reservation in `lfn_submissions` (unique per space/company/draft
   revision, unique DPS number per issuer, environment and series, unique DPS id
   per environment) **before** any credential lookup or network use.
6. Credential access only through the existing `FiscalCredentialResolver`, bound
   to the immutable issuer profile revision and credential revision stored at
   reservation, and to the environment (a certificate provisioned for one
   environment is not found in the other). Secrets are never stored, returned or logged; the pinned signer
   and TLS transport need short-lived `0600` files in a private `0700`
   directory, which are overwritten and removed before returning.
7. Signing with the pinned `nfse-php` `DpsSigner`; the signed XML and its SHA-256
   are persisted and the row moves to `submitting` **before** the request.
8. One `POST /nfse` through the guarded transport (the environment's official host
   and fixed paths only). The signed XML must carry the environment's `tpAmb`
   (2 restricted, 1 production). The raw response hash, status and bounded body are
   persisted.

## Status model

`reserved` -> `signing` -> `submitting` -> `accepted` | `rejected` | `uncertain`;
`not_sent` (nothing reached the wire, safe to retry); `absent_after_consult`
(consultation found no DPS).

* Timeouts, transport failures, unreadable or incomplete 2xx bodies, 5xx and
  408/409/425/429 are `uncertain`. Other 4xx are `rejected` (terminal for that
  draft revision).
* `sefinErrors` (0.15.2) in the submission projection lists SEFIN's own error codes of the
  stored answer as `{code, description}` (JSON `erro`/`erros`, codes `E` + 3–4 digits such as
  `E0234`/`E1235`, descriptions trimmed to 300 characters without markup; nothing else of the body).
  `errorCode` stays the stable app code. The UI shows them next to the status.
* The access key of the receipt is kept as returned (50 characters, alphanumeric since SEFIN 1.8.0;
  see `lib/Service/AccessKey.php`).
* A POST is **never** repeated automatically. From `signing`, `submitting` or
  `uncertain` another submit returns `consultation_required` (409).
* `consult-submission` uses only `HEAD /dps/{id}` then `GET /dps/{id}` and
  `GET /nfse/{key}`. If the DPS exists the authoritative receipt is recorded
  (`accepted`); if absent the row becomes `absent_after_consult`, and only then
  may an operator explicitly submit again with the **same** DPS identity.
  Absence is a point-in-time observation, not proof the first POST failed.
* Each submit and consult appends a row to `lfn_submission_events`.

`accepted` only means a complete receipt was returned by the environment's
gateway. The projection carries `environment`, `restrictedOnly` (`true` for
restricted) and `productionFiscalValidity` (`true` only for an accepted production
submission); `authorizationStatus` is always `null`. Consultation always uses the
environment stored with the submission. `submission-status` also reports
`restrictedSubmissionEnabled` and `productionSubmissionEnabled`.

## Concurrency, fencing and evidence

* **Fencing token.** `attempts` is the fence. Every transition (claim, before-send
  `submitting`, final outcome, consultation) is a compare-and-set on the exact
  `attempts` and status observed. A stale worker or a consultation of an older
  attempt changes nothing; a lost fence on a submit is reported with
  `recorded: false` (HTTP 202), on a consult as `submission_state_changed` (409).
* **No lock or lease decides whether a request may be on the wire.** Locks and TTLs
  cannot prove a paused process will not resume and send, so none is used. The only
  path to the wire is the fenced `signing -> submitting` transition, which is made
  durable *before* the request. Recovery boundary, per observed status:
  * `signing`: provably before the wire. After `SIGNING_FENCE_AFTER` (300 s, only to
    avoid aborting a healthy attempt) a consultation fences the row to `not_sent` and
    moves the attempt forward; the stalled worker then fails its own
    `signing -> submitting` transition and never sends. No network call is needed.
  * `submitting`: the request may be on the wire, paused, or complete. **Absence is
    never enough to reopen it.** Only an authoritative receipt found by consultation
    resolves it (`accepted`); otherwise the row stays `submitting` and the response
    reports `unresolved: true`, `note: wire_outcome_unknown`. There is deliberately no
    automatic or API path that reopens it: a process interrupted during the wire call
    needs out-of-band review in the restricted environment, after which the receipt
    can still be recorded by a later consultation.
  * `uncertain` / `absent_after_consult`: the owning worker has finished. A definitive
    "absent" for the same DPS identity moves `uncertain` to `absent_after_consult`
    through a fenced transition, and only then may an operator explicitly submit again.
  Absence remains a point-in-time observation, not proof that a POST never arrived.
* **Atomic outcome and evidence.** The status change and its append-only event are
  committed in one short local database transaction, never held across network
  I/O. If the event cannot be written the state change is rolled back, the row
  stays `submitting`/`uncertain`, and consultation (never another POST) recovers.
  A failed compare-and-set is never reported as accepted.
* **Consultation integrity.** The access key returned by `GET /dps/{id}` must equal
  the key on the `GET /nfse/{key}` receipt; otherwise the result is `uncertain`
  (`access_key_mismatch`) and no access key is stored. A non-authoritative
  consultation never overwrites the wire evidence of the submit.
* **DPS numbering is global to the issuer within an environment.** The unique index
  is (issuer CNPJ, environment, series, number) across all workspaces and companies,
  because the official DPS identity carries no tenant. It carries no environment
  either, but produção and produção restrita are separate SEFIN databases, so the
  same series and number (and the same DPS id, unique per environment) may exist
  once in each. Only an aggregate maximum is read; reservation retries are bounded
  and only on the exact uniqueness conflict.
* **Authorization is a literal JSON boolean `true`.** The controller reads the raw
  request values (no framework coercion); strings such as `"true"`, `"1"`, `"off"`,
  numbers, `null` and absence are refused with `explicit_authorization_required`
  (or `production_authorization_required`) before any credential or wire use.

## Restricted-environment qualification (2026-12-18)

A real submission with LibreCode's ICP-Brasil A1 certificate was accepted by the
restricted gateway (SefinNacional_1.8.0) and consulted back (XML + DANFSe). Findings
that shaped this release:

* The restricted gateway requires DPS layout **1.02** (official bundle 2026-12-08);
  `versao="1.01"` is refused with E1235. Live production stays on 1.01.
* `dhEmi` must carry the Brasilia offset; a correct UTC stamp is refused with E0008.
  The draft competence must be a Brazilian calendar date.
* The taker is checked against the real CNPJ/CPF registry and, with IBS/CBS, its
  national address (E0239/E0244/E0207); issuer and taker cannot be equal (E0202).

## DPS numbering and the next-number floor

The DPS identity is `DPS` + municipality (7) + `2` + issuer CNPJ (14) + series (5) +
number (15). The series is the one configured in the issuer profile (`dpsSeries`,
default `00001`). The number is reserved before any network use as the highest
number this installation already reserved for the issuer in the profile's
environment and series plus one, shared by every workspace and company with that
issuer.

SEFIN refuses a series and number the issuer already used (E0014), including numbers
sent by another system (the previous ERP) or another installation (a homologation
copy). The administrator sets the first number LibreFinance may use, per environment
and issuer, as a system value; the reservation takes the larger of that floor and the
next local number. The floors (this system value and the learned ones below) are per
environment, CNPJ **and series**: a floor of one series never affects another. A plain
number under the CNPJ applies to series `00001` only; other series take a map keyed by
the five-digit series:

```php
'librefinance_nfse_dps_next_number' => [
    'production' => [
        '29842527000145' => 80,                 // series 00001
        '11222333000181' => ['00002' => 15],    // series 00002 of another issuer
    ],
    'restricted' => ['29842527000145' => 1000],
],
```

Values must be integers from 1 through 2147483647 (the largest number the
submission table stores) keyed by a 14-digit CNPJ under `production` or
`restricted`, and series keys must be five digits from `00001` through `49999`;
anything else is ignored. A reservation that would pass 2147483647
is refused with `dps_number_exhausted`.

### Synchronizing with SEFIN

An operator can also let LibreFinance learn the numbers from SEFIN (issuer profile
screen, "Sincronizar numeração com a SEFIN", or
`POST /api/spaces/{spaceId}/companies/{companyId}/dps-numbering/sync` with
`issuerCnpj`), in the environment and series of the issuer profile. Starting at the
next local number, it looks up each DPS identity with
`HEAD /dps/{id}` (read-only, never a POST), stops after 20 consecutive free numbers or
200 lookups, and moves the next number past the highest one SEFIN already holds. The
learned floor is stored in the app config (`dps_next_number.<environment>.<cnpj>.<serie>`)
and only ever rises; the system value above still applies as a minimum. A floor learned
before numbering was per series (`dps_next_number.<environment>.<cnpj>`) still counts
for series `00001` (the larger of both keys applies). A submission
rejected with E0014 triggers the same synchronization automatically, so the next draft
does not collide again. `GET .../dps-numbering?issuerCnpj=` shows `environment`,
`serie`, `nextNumber`, `restrictedSubmissionEnabled`, `productionSubmissionEnabled`
and `submissionEnabled` (the opt-in of the profile's environment).
An operator can also type the last number already issued (`PUT .../dps-numbering`
with `issuerCnpj` and a JSON integer `lastIssuedNumber`; `0` clears it), for the
series of the issuer profile only: the next number becomes the following one, unless
this installation already reserved higher numbers, which are never reused. For series
`00001` it also replaces (and `0` also clears) the legacy key without series.
Synchronization needs the opt-in of the profile's environment, like submission, but no
per-request production authorization (it is a read-only lookup). A DPS
rejected with E0014 is terminal: create a new draft after raising the floor. Gaps in
the numbering are allowed.

## Known gaps and non-claims

* The pinned library signs with RSA-SHA1 enveloped XML-DSig. Whether this matches
  the current official requirement is **unverified**; `officialSchemaVerified`
  stays `false` and offline XSD validation is not official compatibility.
* Cancellation and artifact retrieval are described in
  [FISCAL-EVIDENCE.md](FISCAL-EVIDENCE.md).
* Production was qualified only against the fake transport; no real production
  submission is part of the automated checks.
* The default wire is a small PHP-streams client inside `FiscalSubmissionTransport`:
  redirects are disabled, TLS peer and host verification are on, there are no
  automatic retries, and any 1xx/3xx answer is recorded as evidence and treated as
  ambiguous. Its behaviour against the real production gateway (TLS chain,
  mutual-TLS acceptance) is **unverified**; only the fake-transport paths are
  exercised automatically.
* Payload binding: the unsigned hash is replaced with each claiming attempt, and the
  signer signs exactly the prepared XML (the client's own rebuild is ignored). The
  pre-send check refuses anything whose canonical form, minus the Signature, differs
  from the prepared document. Whether the pinned builder is deterministic is not relied on.
* A receipt whose fields do not fit the stored evidence (key above 64 characters,
  number above 32) is recorded as `uncertain` (`receipt_fields_invalid`) with the
  wire evidence kept and none of the invalid fields stored.
* A consultation that is ambiguous after an earlier absence voids that absence:
  the row returns to `uncertain` and is no longer retryable until a new definitive
  absence is observed.
* Temporary key files are removed in `finally`; a worker killed mid-operation can
  leave them in the system temporary directory (deployment concern, `0600`/`0700`).
* The ISSQN/regime facts come only from the explicit profile; none is invented.

## Testing and qualification

Automated tests use a synthetic certificate and a controlled fake transport and
never contact a gateway, in either environment. Qualification against the real
restricted environment requires separate written authorization, an
administrator-provisioned certificate and the opt-in above, and must be run
manually with synthetic fiscal data only. Production issues documents with fiscal
validity: enable it only for a real issuer, with real fiscal data, after the
restricted qualification. Neither is part of this repository's automated checks.
