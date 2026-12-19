<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Issuer profiles and offline readiness (development contract)

Drafts remain drafts. This feature adds no issuance, signing, cancellation or
production SEFIN/ADN call, and never creates a local authorization status.

## Storage
`lfn_issuer_profiles` is append-only: each change inserts a new revision per
`(space_id, company_id)`; rows are never updated or deleted (schema_version 3 since
0.6.0; 2 before). Identical resubmission replays the latest revision. Facts, all
explicit and never inferred or defaulted: issuer CNPJ, IBGE municipality code, service
code, optional municipal registration, `simples_option` (opSimpNac 1/2/3),
`simples_apuration` (regApTribSN 1/2/3, required only when option is 3),
`special_regime` (regEspTrib 0,1-6,9; absent is NOT the official 0), `issqn_taxation`
(1-4) and `credential_ref`.

Since 0.6.0 two submission facts are part of the revision and of its canonical hash:

- `environment`: `restricted` (produção restrita, tpAmb 2, DPS layout 1.02, release
  20261208) or `production` (produção, tpAmb 1, DPS layout 1.01, release 20260209).
  Absent keeps the environment of the company's latest revision (`restricted` when there
  is none); any other value is refused with `environment_invalid`.
- `dpsSeries`: the DPS series, 1 to 5 digits with a value from 1 to 49999, stored
  zero-padded to five digits (`42` is stored as `00042`). Absent keeps the series of the
  company's latest revision (`00001` when there is none); empty means `00001`; anything else (including a JSON number) is refused with `dps_series_invalid`.

Changing either one creates a new revision. Revisions stored before 0.6.0 (schema 2,
no such columns) read as `restricted` / `00001`, and saving the same facts with those
defaults replays them instead of creating a new revision. The environment decides
where submission, consultation, numbering and cancellation go (see
[SUBMISSION.md](SUBMISSION.md)); production additionally needs the server-owned
`librefinance_nfse_production_submission` opt-in, and production writes (submission,
cancellation) also an explicit per-request authorization. The series is part of the official DPS identity and of the numbering;
the next-number floors are per environment, CNPJ and series.

## Credential reference
Only a reference `nc-secret:<spaceId>:<companyId>:<id>` is stored, and its scope
must equal the request space and company. Keys, passwords and certificate bytes
are never accepted or persisted here. The reference format is this module's own
placeholder: no verified core secret-store contract exists yet, so resolving it is
blocked until DPS signing defines one. Certificate validity is therefore not checked.

## API (module enabled, company resolved through the core public API)
- Reads require the query parameter `issuerCnpj`: the core public API resolves a company
  only together with its CNPJ, so unknown, inactive or cross-space companies return
  `company_not_found` (404) and a different CNPJ returns `issuer_company_mismatch` (422)
  even when no profile exists yet.
- `GET  /api/spaces/{spaceId}/companies/{companyId}/issuer-profile?issuerCnpj=` (viewer)
- `POST /api/spaces/{spaceId}/companies/{companyId}/issuer-profile` (operator); optional
  string fields `environment` and `dpsSeries`. `GET` returns them as `environment` and
  `dpsSeries` (with `schemaVersion`).
- `GET  /api/spaces/{spaceId}/companies/{companyId}/issuer-readiness?issuerCnpj=` (viewer)

Readiness returns `profileComplete`, `codes`, `officialSchemaVerified: false`,
`authorizationStatus: null`, `emissionAvailable: false`. Codes: `issuer_profile_missing`,
`environment_invalid`, `dps_series_invalid`,
`invalid_cnpj`, `invalid_municipality_code`, `invalid_service_code`,
`invalid_municipal_registration`, `simples_option_missing`, `invalid_simples_option`,
`simples_apuration_missing`, `invalid_simples_apuration`, `special_regime_missing`,
`invalid_special_regime`, `issqn_taxation_missing`, `invalid_issqn_taxation`,
`issqn_details_unsupported`, `special_regime_requires_none`,
`credential_reference_missing`, `invalid_credential_reference`,
`credential_scope_mismatch`, `company_not_found`, `issuer_company_mismatch`.
`profileComplete` means only that local facts are present, well formed and
mutually consistent; it is not an authorization to issue.

## Inventory of reviewed contracts (pinned public sources)
- akaunting-nfse 2b3993e `NfseCompanyFiscalReadiness`, `SpecialTaxRegimePolicy`:
  adapted the value domains and the rules "special regime must be 0 unless ISSQN is
  taxable, not MEI, and not Simples apuration 1", and the explicit apuration for ME/EPP.
  Not adapted: certificate validity, UF, retention type, ISSQN conditional details
  (immunity/export/suspension; reported as `issqn_details_unsupported`), item
  profile/cTribNac validation, IBS/CBS, municipal evidence.
- nfse-php 8c221f6 enums (OptanteSimplesNacional, RegimeApuracaoTributariaSN,
  RegimeEspecialTributacao, TributacaoISSQN) match the stored value domains. The
  library is not a dependency yet: it is not installed here and its contract
  is not needed for offline profile checks.
- nfse-php documents two DPS XSD releases (20260209 production, 20261020
  production-restricted). Coordinator-observed official portal packages on
  2026-12-08: production `esquemas-xsd-v1.01-20260209.zip` (sha256 e7935cbd…8072)
  and restricted `esquemas-xsd-producao-restrita-20261124.zip` (sha256 1ca83c1a…02c0).
  The production DPS/type blobs match the nfse-php `1.01` snapshot, while the
  restricted 20261124 complex/simple type blobs differ from the library's 20261020
  snapshot. The portal schedule does not prove live endpoint behavior. This module
  validates no XML, does not change nfse-php schema routing and asserts no schema
  compatibility (`officialSchemaVerified` is always false).

## Readiness semantics
`profileComplete` (with empty `codes`) covers local facts only. It is distinct from
`eligibleToEmit`, which is always `false` in this slice, and `emissionBlockers`
always lists `credential_binding_unresolved`, `official_schema_unverified`,
`municipality_catalog_unverified` and `service_catalog_unverified`.

## Internal fiscal certificate resolver (no route, no signing)
`FiscalCredentialReadinessService::check()` and `FiscalCredentialResolver` are internal
PHP services; there is no HTTP route, migration or UI. The HTTP readiness API and the
`credential_binding_unresolved` blocker are unchanged, and DPS preparation never calls
the resolver (no credential read, no audit write). Flow: operator authorization and
company/CNPJ resolution through the core public API, then the latest immutable profile
revision must equal the expected revision, its `nc-secret:` reference must match the
space and company, and only then the provider is consulted.

Provider (read-only, default **unavailable**): the administrator sets the system config
`librefinance_nfse_credential_root` to an absolute private directory. Nothing in a
request selects a path, URL or vault identifier. Provisioning contract (administrator or
vault agent, never this module):
`<root>/fiscal-certificate/<restricted|production>/space-<S>/company-<C>/<revision>/`
(the environment directory is the issuer profile's environment: a profile switched to
production needs a certificate provisioned under `production/`)
holding `binding.json`, `certificate.pfx` and `password`. `password` holds the exact
PKCS#12 password bytes, nothing trimmed: write it without an added trailing newline (a
password that itself ends in a newline is preserved). The revision uses the same 8-64
character `[A-Za-z0-9_.-]` alphabet as the stored reference and may start with `_`, `.`
or `-`. Directories must not be
symlinks or world-writable; files must not be symlinks or carry any "other" bit
(e.g. 0600/0640). `binding.json`: `schema` 1, `status` (`active`, `revoked`, `disabled`,
`superseded`), `spaceId`, `companyId`, `issuerCnpj`, `environment`, `purpose`
(`dps-signing`), `credentialRevision` (equals the reference identifier). Any mismatch,
or a non-active status, is refused from this non-secret manifest before the PFX or
password is read.

Technical checks: container readable with the password, private key matches the
certificate, validity interval contains now, and the issuer CNPJ appears as a whole
14-digit number in the certificate subject. otherName/SAN OIDs are not decoded. No chain
trust, ICP-Brasil policy, revocation or eligibility is assessed (`trustAssessed` and
`eligibleToEmit` are false). Results contain only a code, validity timestamps and the
public SHA-256 fingerprint. Stable codes: `credential_ready`, `provider_unavailable`,
`credential_not_found`, `invalid_credential_scope`, `invalid_credential_reference`,
`credential_scope_mismatch`, `issuer_profile_missing`, `stale_profile_revision`,
`environment_profile_mismatch` (the checked environment is not the profile's),
`credential_binding_mismatch`, `credential_revoked`, `credential_disabled`,
`credential_stale`, `credential_manifest_invalid`, `credential_permissions_unsafe`,
`credential_path_unsafe`, `credential_unreadable`, `credential_file_invalid`,
`credential_container_or_password_invalid`, `certificate_unreadable`,
`private_key_mismatch`, `certificate_not_yet_valid`, `certificate_expired`,
`certificate_issuer_mismatch`.

Audit: one PSR log entry per check (uid, space, company, environment, purpose, profile
revision, credential revision, outcome); never paths, certificate or password. This is
an application log, not a tamper-evident store.

Rotation/revocation: revisions are immutable. Rotate by provisioning a new revision
directory, then saving a new profile revision with the new reference; the previous profile
revision becomes stale. Revoke by setting `status` to `revoked` (or `disabled`) in the
manifest or removing the directory. Nothing is cached, so changes apply to the next check.

Least privilege and limits: the mount should be readable only by the web-server user and
contain only fiscal certificates; the module never writes to it. Any code in the same PHP
process, or anyone able to read the mount, can read the secrets: this is not isolation.
Future signer handoff: call `FiscalCredentialResolver::withMaterial()` after authorizing
the actor; the validated material is handed to the callback and wiped afterwards. The
callback must not persist or log it. Sign only with an explicitly verified schema release.

## Contract for subsequent work
- DPS signing: consume the latest immutable revision (record `revision` and
  `profile_hash` on every signed artifact), resolve the credential through the new
  resolver, and use a verified schema release.
- Issuance: only real SEFIN/ADN responses may set statuses; reconcile the DPS
  identifier before any retry; no regime is inferred from the profile.
- Historical artifact import: imported artifacts reference a profile revision but
  never rewrite one; statuses come from the artifact, never from local readiness.

## Known gaps
- Current official annex, municipality catalog and cTribNac validation.
- A core/company-scoped secret authority, and certificate validity.
- ISSQN conditional details (immunity, export, suspension), IBS/CBS.
