<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Issuer profiles and offline readiness (development contract)

Drafts remain drafts. This feature adds no issuance, signing, cancellation or
production SEFIN/ADN call, and never creates a local authorization status.

## Storage
`lfn_issuer_profiles` is append-only: each change inserts a new revision per
`(space_id, company_id)`; rows are never updated or deleted (schema_version 4 since
0.7.0, 3 since 0.6.0; 2 before). Identical resubmission replays the latest revision. Facts, all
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

## Company fiscal settings (schema 4, since 0.7.0)

Schema 4 ports every per-company fiscal setting of the akaunting-nfse company profile
(`CompanyProfileController::rules`, `SettingsController::updateFiscal` / `updateFederal`)
except vault/certificate material and environment/series (above). All are part of the
revision and of its canonical hash, stored in nullable columns added by
`Version000600Date20261219150000`. In a save request an **absent or `null`** key keeps the
value of the company's latest revision, `""` clears it; revisions stored before 0.7.0 read
as neutral values (nothing configured, policy `manual`, IBS/CBS disabled, establishment not
confirmed) and an unchanged re-save of such a revision replays it. A malformed value is
refused with `<stem>_invalid` (422); non-string values (or non-boolean flags) are malformed.

| Request key | Column | Rule | DPS |
| --- | --- | --- | --- |
| `uf` | `uf` | one of the 27 UFs, stored upper case; must match the first two digits of the IBGE municipality code (`uf_municipality_mismatch`) | stored only |
| `municipalityName` | `municipality_name` | up to 255 characters | stored only |
| `providerPhone` | `provider_phone` | Akaunting rule `[+()0-9 .-]`, max 25, plus 6-20 digits (XSD `TSTelefone`) | `prest/fone`, digits only |
| `providerEmail` | `provider_email` | e-mail, max 80 (XSD `TSEmail`; Akaunting allows 255) | `prest/email` |
| `providerEstablishmentConfirmed` | `est_confirmed` (+ `est_confirmed_cnpj`, `_municipality`, `_by`, `_at`) | boolean, see below | stored only |
| `issRetentionType` | `iss_retention_type` | `1`,`2`,`3` | `tpRetISSQN` |
| `issqnImmunityType` | `issqn_immunity_type` | `1`-`5`; required when tribISSQN is 2, cleared otherwise | `tpImunidade` |
| `issqnResultCountry` | `issqn_result_country` | 2 letters, not `BR`, stored upper case; required when tribISSQN is 3, cleared otherwise | `cPaisResult` |
| `issqnSuspensionType` | `issqn_suspension_type` | `1`,`2`; only for tribISSQN 1 | `exigSusp/tpSusp` |
| `issqnSuspensionProcess` | `issqn_suspension_process` | 30 digits; required with a suspension type (and a type is required with it); only for tribISSQN 1 | `exigSusp/nProcesso` |
| `emissionPolicy` | `emission_policy` | `manual` (default) or `emit_on_send` | stored only (emit-on-send behaviour is a later slice) |
| `pisCofinsCst` | `piscofins_cst` | a code of the XSD `TSTipoCST` list after left-padding to 2 digits (00-09, 49-56, 60-67, 70-75, 98, 99), stored padded (Akaunting: any digits) | `piscofins/CST` unless empty or `00`; required for any PIS/COFINS/CSLL withholding or own assessment (`piscofins_cst_required` at preparation) |
| `pisCofinsRetentionType` | `piscofins_retention` | a `TSTipoRetPISCofins` code `0`-`9` (identical in the DPS XSDs 1.01 and 1.02) | company default: the DPS carries the code matching the withheld PIS/COFINS/CSLL; `1` vs `4` is taken from it for PIS+COFINS without CSLL ([DPS-PREPARATION.md](DPS-PREPARATION.md)) |
| `ibsCbsEnabled` | `ibscbs_enabled` | boolean | selects the source of IBS/CBS |
| `ibsCbsIndFinal` | `ibscbs_ind_final` | `0`,`1`, optional (as in Akaunting) | `IBSCBS/indFinal` |
| `ibsCbsOperationIndicator` | `ibscbs_op_indicator` | 6 digits, required when enabled | `IBSCBS/cIndOp` |
| `ibsCbsIndDest` | `ibscbs_ind_dest` | `0`,`1` (`TSRTCIndDest`), required when enabled; `1` (another recipient: `dest` group, not built) is refused with `ibscbs_ind_dest_unsupported` (save and readiness) | `indDest` |
| `ibsCbsCst` | `ibscbs_cst` | 3 digits, required when enabled | IBS/CBS `CST` |
| `ibsCbsClassification` | `ibscbs_class_trib` | 6 digits, required when enabled | `cClassTrib` |

Cross-field rules, as Akaunting: a supplied value is format-checked even when it does not
apply; a suspension supplied for tribISSQN other than 1 is refused
(`issqn_suspension_not_allowed`, Laravel `prohibited_unless`); then the result country is
cleared unless tribISSQN is 3, the immunity unless 2 and the suspension unless 1 (also
values inherited from the latest revision), and every IBS/CBS detail is nulled while
IBS/CBS is disabled. Missing required values: `issqn_immunity_type_missing`,
`issqn_result_country_missing`, `issqn_suspension_process_missing`,
`issqn_suspension_type_missing`, `ibscbs_operation_indicator_missing`,
`ibscbs_ind_dest_missing`, `ibscbs_cst_missing`, `ibscbs_classification_missing`.

Provider establishment confirmation (operator attestation that the establishment providing
the service is in the profile's municipality): it is bound to the revision's CNPJ and IBGE
municipality. A save whose CNPJ or municipality differs from the latest revision stores it
as **not confirmed**, even if the request still asks for it, so reverting the identity
never resurrects an old confirmation; confirm again in a later save. A still-valid
confirmation keeps its original author (`confirmedBy`, the Nextcloud uid) and time
(`confirmedAt`); a new one records the authenticated operator and now. `GET` returns
`providerEstablishment{confirmed,issuerCnpj,municipalityCode,confirmedBy,confirmedAt}`.

The special-regime combination rule (`special_regime_requires_none`) is still reported by
readiness instead of being refused at save (Akaunting refuses it at save).

## Default service classification (schema 5, since 0.14.0)

Like the akaunting-nfse item fiscal profile defaults, the company may store the service
classification used when a draft's (or an invoice emission's) facts omit it. Same save rules
as the schema 4 settings (absent/`null` inherits, `""` clears, `<stem>_invalid`), nullable
columns added by `Version001400Date20261224120000`; schema 4 revisions read them as not set
and keep their hash (an unchanged re-save replays them).

| Request key | Column | Rule (same as the facts) | DPS |
| --- | --- | --- | --- |
| `defaultNationalTaxCode` | `default_ctrib_nac` | 6 digits | `cTribNac` when `facts.nationalTaxCode` is absent |
| `defaultMunicipalTaxCode` | `default_ctrib_mun` | 1-3 of `[0-9A-Za-z.]` | `cTribMun` when `facts.municipalTaxCode` is absent |
| `defaultNbs` | `default_nbs` | 9 digits | `cNBS` when `facts.nbs` is absent |
| `defaultIssRate` | `default_iss_rate` | `0`-`99.99` (two decimals) | `pAliq` when `facts.issRate` is absent (only used for Simples optants) |

Stem of each error: `default_national_tax_code`, `default_municipal_tax_code`, `default_nbs`,
`default_iss_rate`.

## Lookups for the profile form (operator)
- `GET /api/spaces/{spaceId}/lookups/ufs` → `{ufs:[{uf,name}],source}`: IBGE localities
  API (`servicodados.ibge.gov.br`, 5 s timeout, Nextcloud HTTP client); when it fails, the
  static UF list akaunting-nfse ships (`source: fallback`).
- `GET /api/spaces/{spaceId}/lookups/municipalities/{uf}` → `{uf,municipalities:[{code,name}],source}`:
  IBGE; when it fails, offline from the official municipality table (ANEXO_A) bundled with
  the pinned nfse-php (`source: nfse_catalog`); otherwise `503 lookup_unavailable`.
  Malformed UF: `422 uf_invalid`. Successful IBGE answers are cached for 24 h.
- `GET /api/spaces/{spaceId}/lookups/lc116-services?q=&limit=` → LC 116 items
  (`code`, `displayCode`, `profileCode` NN.NN, `description`): the list akaunting-nfse
  ships, ported to `Lc116Catalog` (AGPL-3.0-or-later; partial, not the whole annex).
- `GET /api/spaces/{spaceId}/lookups/national-services?q=&lc116=&limit=` → national
  services (cTribNac) from nfse-php's ANEXO_B table, as akaunting-nfse
  `NationalServicesController` (limit 1-500, query up to 100; `422 lookup_query_invalid`).
  With `lc116` the prefix is applied over the whole catalog first, then `q`, then the limit.
- `POST /api/spaces/{spaceId}/companies/{companyId}/municipal-parameters` with
  `issuerCnpj`, `serviceCode` (9 digits: cTribNac + subitem), `competence` (YYYY-MM-DD),
  optional `municipalityCode` (default: the profile's): read-only consultation of the ADN
  parametrização API (convênio, alíquota, regimes especiais, retenções) through nfse-php's
  `MunicipalParametersClient`. The API requires the client certificate, so it uses the
  profile's environment and credential reference and is gated like the numbering
  synchronization: `403 restricted_submission_disabled` / `production_submission_disabled`
  unless that environment's opt-in is on. A municipal `404` is kept as an inconclusive
  answer (`parameters.<name> = null`, `outcomes.<name> = http_404`,
  `inconclusive.<name> = true`; its body is never returned); other upstream failures return
  `502 municipal_parameters_query_failed` with `upstream.httpStatus` only. The four queries
  share a 20 s budget (connect included); past it the consultation stops with
  `municipal_parameters_query_failed`. Nothing is stored.
  Other codes: `issuer_profile_missing`, `invalid_municipality_code`,
  `municipal_service_code_invalid`, `competence_invalid`, credential codes.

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
  string fields `environment` and `dpsSeries` and the schema 4 settings above. `GET` returns
  them under the same names (with `schemaVersion` and `providerEstablishment`).
- `GET  /api/spaces/{spaceId}/companies/{companyId}/issuer-readiness?issuerCnpj=` (viewer)

Readiness returns `profileComplete`, `codes`, `officialSchemaVerified: false`,
`authorizationStatus: null`, `emissionAvailable: false`. Codes: `issuer_profile_missing`,
`environment_invalid`, `dps_series_invalid`,
`invalid_cnpj`, `invalid_municipality_code`, `invalid_service_code`,
`invalid_municipal_registration`, `simples_option_missing`, `invalid_simples_option`,
`simples_apuration_missing`, `invalid_simples_apuration`, `special_regime_missing`,
`invalid_special_regime`, `issqn_taxation_missing`, `invalid_issqn_taxation`,
`special_regime_requires_none`, `issqn_immunity_type_missing`,
`issqn_result_country_missing`, `issqn_suspension_process_missing`,
`issqn_suspension_type_missing`, `ibscbs_*_missing`,
`credential_reference_missing`, `invalid_credential_reference`,
`credential_scope_mismatch`, `company_not_found`, `issuer_company_mismatch`.
`profileComplete` means only that local facts are present, well formed and
mutually consistent; it is not an authorization to issue.

## Inventory of reviewed contracts (pinned public sources)
- akaunting-nfse 2b3993e `NfseCompanyFiscalReadiness`, `SpecialTaxRegimePolicy`:
  adapted the value domains and the rules "special regime must be 0 unless ISSQN is
  taxable, not MEI, and not Simples apuration 1", and the explicit apuration for ME/EPP.
  Since 0.7.0 also the ISSQN conditional details (immunity/export/suspension) and the
  IBS/CBS completeness. Not adapted: certificate validity, UF and retention type as
  readiness requirements (a profile without a retention type takes it per draft), item
  profile/cTribNac validation, municipal evidence.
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
- The emit-on-send policy is stored only; the establishment confirmation is not yet used by
  any municipal incidence rule. PIS/COFINS base, rates and amounts are not modelled.
