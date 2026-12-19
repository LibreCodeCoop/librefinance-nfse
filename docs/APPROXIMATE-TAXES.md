<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Approximate tax sources (Lei 12.741/2012)

Ported from akaunting-nfse (`ApproximateTaxSource`, `ApproximateTaxSourceResolver`,
`SettingsController::approximateTaxSources/storeApproximateTaxes`). The approximate
tax burden shown to the consumer (Lei 12.741/2012, Decreto 8.264/2014; the DPS
`totTrib` group) is an **estimate**. It is not the assessed ISSQN, a retention or
IBS/CBS, and it is never derived from invoice taxes or from the ISS rate.

Sources are operator-supplied provenance. The module does not verify the
institution, the licence of a study or whether an estimate fits a concrete
operation; that is for the person responsible for the company's taxes.

## Records

Append-only, per space and company (`lfn_approx_tax_sources`). Rows are never
updated or deleted; a new estimate is a new row (a new version or a new start).

| Field | Rule |
| --- | --- |
| `nationalServiceCode` | `cTribNac`, exactly 6 digits |
| `simplesOption` | `1` not optant, `2` MEI, `3` ME/EPP (string or integer) |
| `competenceFrom` | `YYYY-MM-DD` |
| `competenceUntil` | optional `YYYY-MM-DD`, not before `competenceFrom`; empty = open-ended |
| `sourceKind` | `independent_estimate`, `taxpayer_declaration` or `documented_zero` |
| `sourceName` | 3..160 characters |
| `sourceVersion` | 1..80 characters |
| `sourceReference` | 5..255 characters (verifiable document reference) |
| `federalPercent`, `statePercent`, `municipalPercent` | `0`..`999.99`, at most two decimals, comma or dot; stored as `NN.NN` (e.g. `11,5` -> `11.50`) |

`documented_zero` requires all three percentages to be zero
(`documented_zero_requires_zero`). A zero should only be recorded when the source
supports it; the absence of a source is not a confirmed zero. A second row with
the same service code, Simples option, start and version in the company is
refused with `409 approximate_source_duplicate`.

## API (operator, manager or owner)

All routes take `issuerCnpj` (query or body), which must be the company's CNPJ.

- `GET /api/spaces/{spaceId}/companies/{companyId}/approximate-taxes?issuerCnpj=&limit=&page=`
  newest first. `limit` 1..100 (default 50) and `page` >= 1 (default 1) are
  validated by the service (`422 limit_invalid` / `page_invalid`). Response:
  `{sources, kinds, meta:{currentPage,lastPage,perPage,total}}`.
- `POST /api/spaces/{spaceId}/companies/{companyId}/approximate-taxes` with the
  fields above; `201` returns the stored (normalized) record and its `id`.

Errors: `404` outsider, unknown space or foreign company; `403` viewer or
disabled module; `422` validation (`<field>_invalid`, `issuer_company_mismatch`);
`409` duplicate.

## Resolution

For a fiscal operation the governing source is the one of the same company,
national service code and Simples option with `competenceFrom <= competence` and
(`competenceUntil` empty or `>= competence`). The latest `competenceFrom` wins;
on the same start, the latest recorded row (highest id) wins, exactly as
akaunting-nfse. No match means **unknown** (`source_not_configured`), never a
numeric zero; a profile without a verifiable Simples option is also unknown.

## DPS preparation

- `facts.approximateTaxes` present (not `null`): used as given and validated as
  before (`approximate_taxes_invalid`); configured sources are not consulted.
- Omitted or `null`: the source governing the request's `nationalTaxCode`, the
  issuer profile's Simples option and the draft competence (= fiscal date) fills
  `pTotTribFed`, `pTotTribEst` and `pTotTribMun`, including declared zeros.
- Neither: the three values stay empty, as before. The library then writes
  `indTotTrib=0` for MEI and refuses ME/EPP and non-optants (official rules
  E0712/E0713) with `dps_build_rejected`; missing values are never fabricated.

A prepared result carries non-secret provenance in `approximateTaxes`:
`origin` (`request_facts`, `configured_source` or `none`), `status`
(`sourced_estimate`, `taxpayer_declaration`, `documented_zero`, `unknown`),
`reason`, `source` (`id`, `kind`, `name`, `version`, `reference`, service code,
Simples option, competence and validity) and the three percentages used.

A later source never changes an already prepared or authorized DPS.
