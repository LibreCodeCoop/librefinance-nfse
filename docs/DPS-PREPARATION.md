<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Offline DPS preparation (API only)

`POST /api/spaces/{spaceId}/companies/{companyId}/drafts/{draftId}/prepare-dps`
(`DpsPreparationController::prepare`) builds an **unsigned** regular DPS from an
authorized draft, the latest issuer profile revision and explicitly supplied
preview facts, then validates it with the pinned `LibreCodeCoop/nfse-php`
`XmlBuilder` and `DpsSchemaValidator`. It is read-only in effect: it writes no
record, reserves no DPS number, reads no credential, never contacts SEFIN/ADN,
never signs and never produces an authorization status or accounting posting.
There is no UI for it.

## Runtime and packaging

- Library: `librecodeoop/nfse-php` pinned to revision
  `8d6ec1262c30a417f4314058d336cb1cf9321ebd` (AGPL-3.0-or-later, same as this
  app) through `composer.json`/`composer.lock`. Do not edit these files.
- PHP >= 8.3 with extensions `dom`, `libxml`, `mbstring`, `openssl`
  (advertised in `appinfo/info.xml`). `soap` is not required: neither this app
  nor the pinned library calls SOAP (the national NFS-e API is REST/JSON), and
  official Nextcloud PHP 8.5 images ship without it.
- Install the packaged runtime with
  `composer install --no-dev --no-plugins --no-scripts`. `vendor/` is not
  committed. The service loads the app's own `vendor/autoload.php` lazily; when
  it or an extension is absent the endpoint answers `503`
  (`library_unavailable` / `runtime_extension_missing`) and the rest of the app
  and core keep working.
- Transitive library licenses are those recorded in `composer.lock`.

## Request (JSON body)

| Field | Meaning |
| --- | --- |
| `issuerCnpj` | Issuer CNPJ; must match the active company in the space. |
| `expectedRequestHash` | `request_hash` of the draft (exposed by `GET .../drafts`; immutable draft revision). |
| `expectedProfileRevision` | Issuer profile revision the caller reviewed. |
| `environment` | `production` or `restricted`. Required, never defaulted; must be the issuer profile's environment (`environment_profile_mismatch` otherwise). |
| `schemaRelease` | `20260209` (production) or `20261208` (restricted, DPS layout 1.02). Required; must match the environment. |
| `fiscalDate` | `YYYY-MM-DD`; must equal the draft competence and not precede the release (`2026-02-09` / `2026-12-01`). |
| `facts` | Explicit preview facts below. Nothing is inferred. |

`facts`: `nationalTaxCode` (6 digits), optional `municipalTaxCode` (omitted from
the DPS when absent and the profile has no default; `""` means none), `nbs` (9 digits, checked against the library catalog),
`issWithholding` (1-3; only when the profile has no retention type), `issRate` (required unless the profile is not a Simples
optant, then ignored). `nationalTaxCode`, `municipalTaxCode`, `nbs` and `issRate` that are
absent (or `null`) take the issuer profile defaults (`defaultNationalTaxCode`,
`defaultMunicipalTaxCode`, `defaultNbs`, `defaultIssRate`, schema 5) and are validated the same
way (`national_tax_code_missing_or_invalid`, `municipal_tax_code_invalid`, `nbs_missing_or_invalid`,
`iss_rate_missing_or_invalid`); a value in the facts always wins. Further facts: optional `approximateTaxes{federal,state,municipal}`
(all three or none; the library rejects omission where the regime requires
them; when omitted or `null`, the company's approximate tax source is used, see
[APPROXIMATE-TAXES.md](APPROXIMATE-TAXES.md)), `ibsCbs{indFinal,operationIndicator,recipientIndicator,cst,classification}`
(`recipientIndicator` = `indDest`: `0` or `1` per `TSRTCIndDest`; `1` needs the `dest` group,
which is not built, and is refused with `ibscbs_ind_dest_unsupported`)
and `recipient{document,name,address{municipalityCode,postalCode,street,number,complement,district}}`,
optional `federalWithheld{irrf,csll,cp,pis,cofins}` (decimal strings such as `"1.50"`,
`federal_withheld_invalid` otherwise) and optional
`pisCofinsOwn{base,pisRate,pis,cofinsRate,cofins}` (own-assessment PIS/COFINS; rates as
`TSDec2V2`, e.g. `"0.65"`; an amount needs the base and its rate: `piscofins_own_invalid`).
The `subst` group
of a substitution DPS is never a request fact: it is built only for a draft registered as a
substitution of an invoice's NFS-e ([EMIT-FROM-INVOICE.md](EMIT-FROM-INVOICE.md)).
Issuer regime, special regime, ISSQN taxation, registration, municipality and
service come only from the profile revision; amount, description and
competence from the draft.

Company settings of the profile (schema 4, see [ISSUER-PROFILES.md](ISSUER-PROFILES.md))
take precedence, as in akaunting-nfse where they have no per-invoice decision:

- `prest/fone` (phone digits) and `prest/email` from the profile; omitted when not set.
- `tpRetISSQN` from the profile's `issRetentionType`. A request `issWithholding` that
  differs is refused with `iss_withholding_profile_conflict`; it is only used when the
  profile has no retention type (revisions before schema 4).
- `cPaisResult` (tribISSQN 3), `tpImunidade` (tribISSQN 2) and `exigSusp{tpSusp,nProcesso}`
  (tribISSQN 1) from the profile.
- `tribFed` (akaunting-nfse `InvoiceFederalPayloadResolver` / `FederalTaxPayloadFacts`, NT 007/2026):
  - `piscofins/CST` when the profile CST is a valid `TSTipoCST` code other than `00`
    (Akaunting omits empty and `0`).
  - `vBCPisCofins`, `pAliqPis`, `vPis`, `pAliqCofins`, `vCofins` from `pisCofinsOwn` (own
    assessment only, as the XSD documents them: "apuração própria").
  - `tpRetPisCofins`: the `TSTipoRetPISCofins` code matching the PIS, COFINS and CSLL actually
    withheld (`federalWithheld`). The enumeration and its meaning are identical in the pinned
    1.01 (`tiposSimples_v1.01.xsd` lines 1231–1260) and 1.02 (`tiposSimples_v1.02.xsd` lines
    1264–1293) bundles: 0 none withheld, 1 PIS/COFINS withheld, 2 PIS/COFINS not withheld,
    3 PIS/COFINS/CSLL withheld, 4 PIS/COFINS withheld and CSLL not, 5 PIS only, 6 COFINS only,
    7 COFINS/CSLL, 8 CSLL only, 9 PIS/CSLL. Withheld set → code: PIS+COFINS+CSLL `3`;
    PIS+COFINS `4` (`1` when the profile's `pisCofinsRetentionType` is `1`); PIS `5`; COFINS `6`;
    COFINS+CSLL `7`; CSLL `8`; PIS+CSLL `9`; nothing withheld: not sent (Akaunting omits `0`/`2`).
    The profile value is the company default; unlike Akaunting (which refuses an invoice whose
    withholding differs from its company setting), the code always follows the invoice, so an
    invoice that also withholds CSLL goes out with `3` on a company set to `4`.
  - `vRetCSLL` = withheld PIS + COFINS + CSLL (NT 007/2026: the total selected by
    `tpRetPisCofins`, as akaunting-nfse `FederalSocialRetentionCalculator`), `vRetIRRF` = IRRF,
    `vRetCP` = CP.
  - A withholding or own assessment without a profile CST is refused with
    `piscofins_cst_required` (the `piscofins` group requires `CST`). CP together with any other
    federal withholding is refused with `federal_withheld_cp_combination_unsupported`: nfse-php up to
    ac71d83 wrote `vRetCP` after `vRetIRRF`/`vRetCSLL`, against the XSD sequence
    (`vRetCP`, `vRetIRRF`, `vRetCSLL`). The pinned revision follows the XSD order; the refusal
    stays until a CP combination is issued in production-restricted.
- IBS/CBS: when the profile enables it, `indFinal`, `cIndOp`, `indDest`, `CST` and
  `cClassTrib` come from the profile (`finNFSe` 0); request `ibsCbs` keys may repeat them
  but a differing one is refused with `ibscbs_profile_conflict`. When it is disabled, the
  request `ibsCbs` facts are required as before.
- Taker address guard (akaunting-nfse `TakerAddressReadiness`): when the effective `cIndOp`
  (profile or facts) is `100301`, the taker address must carry the IBGE municipality, CEP,
  street, number and district; otherwise `recipient_address_required_for_ibscbs` (SEFIN would
  refuse it with E0234).

UF, municipality name, establishment confirmation and emission policy are stored only: the
pinned nfse-php has no DPS field for them (the DPS carries `cLocEmi`, the IBGE code).

## Response

`200`: `prepared:true`, `binding` (space, company, draft, draft request hash,
profile revision, environment, release, fiscal date), `xml`, `xmlSha256`,
`unsigned:true`, `previewIdentifier{reserved:false,serie,numeroDps}`,
`schemaValidation`, `officialSchemaVerified:false`, `eligibleToEmit:false`,
`emissionBlockers`, `authorizationStatus:null`, `emissionAvailable:false`.
The XML only exists in a successful response to an `operator`. `dhEmi` is the
preparation time and the identifier is a non-reserved placeholder, so the
output is a review artifact, never an input to be signed as is.

Failures return `{prepared:false,error,codes[],details[]}` with no XML:
`409` stale (`stale_draft_revision`, `stale_profile_revision`), `422` missing or
inconsistent facts (`*_missing_or_invalid`, `iss_withholding_profile_conflict`,
`ibscbs_profile_conflict`, `issuer_profile_missing`,
`issuer_profile_incomplete`, `draft_profile_mismatch`,
`environment_release_mismatch`, `environment_or_release_missing`,
`environment_profile_mismatch`, `fiscal_date_*`, `dps_build_rejected`, `dps_schema_invalid`), `403/404` for
disabled module, insufficient role, foreign space/company or unknown draft.

## Contract for later signing/emission

A later workflow must: re-run preparation inside its own transaction; reserve
the real series/number; sign with a credential resolved for this
space+company+environment; and persist the authoritative artifacts. It must
bind to `binding.draftRequestHash` and `issuerProfileRevision`.

## Runtime prerequisites: app-wide gate and runtime check

`appinfo/info.xml` declares the required PHP extensions (`dom`, `libxml`,
`mbstring`, `openssl`) for the whole app, because the pinned library's
Composer platform check demands them at install time. The `503` codes are a
second, request-time check for a runtime that no longer matches that gate
(missing or unpacked `vendor/`, or a different PHP binary or ini for the web
process). Draft and issuer-profile features do not call the library and keep
working in that case.

## Recipient address

An absent address is valid. A supplied one needs a 7-digit municipality code
and/or 8-digit postal code (anything else supplied without them is rejected as
`recipient_address_incomplete_or_invalid`, never silently dropped); the library
builder then requires street, number and district. The service escapes the four
address text fields before handing them to the pinned builder, which would
otherwise discard a raw `&`.

## Profile revision consistency

The profile is read twice (data and readiness). If its revision differs between
the two reads the request fails with `409 profile_revision_changed`.

## Schema loading inside Nextcloud

Nextcloud installs a deny-all libxml external entity loader, so the library
cannot read its own XSDs by default. During validation only, the service allows
local `*.xsd` files inside the single selected release directory of the pinned
library's `references/schemas/nfse` (relative imports resolve against it; other
schemes, the sibling release and traversal are refused) and afterwards restores
the previous loader (a deny-all loader when PHP cannot report it).
Diagnostics have that directory replaced by `<schemas>`.

## Normative limits

Validation uses only the pinned library XSDs; no evidence of official
compatibility, municipal rules or catalogs is claimed. Regular NFS-e only
(`finNFSe=0`). Release start dates are conservative local guards, not an
official schedule. Real signing, DPS reservation, emission/recovery, query,
cancellation and artifact storage are separate deliverables.
