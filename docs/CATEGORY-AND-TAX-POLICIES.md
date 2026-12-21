<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Category issuance policies and tax fiscal associations

Ported from akaunting-nfse (`CategoryIssuancePolicy`, `TaxFiscalAssociation`,
`InvoiceTaxFactsResolver`, `FederalTaxFactAggregator`). Both are company settings
consulted by the (future) emission from an invoice and by bulk emission. Neither
issues anything, nor changes a category, a tax, a document or an amount.

All routes need the NFS-e module enabled in the space, the **operator** role (or
higher) for reading and writing, and the selected company's CNPJ (`issuerCnpj`, query
string on GET, body on POST/PATCH), resolved through `FinanceApi::requireCompanyCnpj`.
An outsider gets 404, a viewer 403, an unknown or foreign company 404.

## Category issuance policy

`GET  /api/spaces/{spaceId}/companies/{companyId}/category-issuance?issuerCnpj=`
lists the space's **income** categories (from `FinanceApi::categoryTree`, parents and
inactive ones included) with `leaf`, `active`, `canIssue` (active leaf), the current
`policy` and its full `history` (newest first).

`POST /api/spaces/{spaceId}/companies/{companyId}/category-issuance`
`{issuerCnpj, categoryId, mode, justification}` appends a revision (201):

- `mode`: `issue` or `do_not_issue` (`mode_invalid`).
- `justification`: 12 to 4000 characters after trimming (`justification_invalid`).
- `categoryId` (JSON integer): `issue` requires a category that classifies new
  invoices — active income leaf, checked with `FinanceApi::requireDocumentCategory`
  (`category_not_found`, `category_kind_mismatch`, `category_not_leaf`);
  `do_not_issue` accepts any income category of the space.

Storage `lfn_category_policies` is append-only: `(space_id, company_id, category_id,
revision)` is unique; each row keeps the actor (`created_by`), time, `mode`,
`previous_mode` and justification. A concurrent writer losing the race gets 409
`revision_conflict`.

`CategoryIssuancePolicyService::decisionForCategory($spaceId, $companyId, $categoryId)`
returns `issue`, `do_not_issue` or `none`. Only `issue` permits a NEW NFS-e: no rule, or an
`issue` rule on a category that no longer is an active income leaf, is `none` (as in
Akaunting, where a missing rule or a disabled category blocks issuance). The emission
from a sales invoice calls it before creating a draft (see
[EMIT-FROM-INVOICE.md](EMIT-FROM-INVOICE.md)); bulk emission must do the same.
Akaunting's `forInvoice()` (the policy in force when the invoice was created) is not
ported: the current rule decides.

"Do not issue" is not a legal exemption or tax determination.

## Tax fiscal associations

An association states the fiscal meaning that an operator confirmed for an existing
core tax rule: identity and role, Akaunting codes unchanged.

- identities: `issqn`, `pis`, `cofins`, `csll`, `irrf`, `cp`, `ibs`, `cbs`
- roles: `provider_due`, `withheld_by_payer`, `estimated_disclosure`

The core tax is referenced by its rule **code** (`[A-Z0-9_.-]{2,40}`, upper-cased), the
stable identifier that survives the core's dated rate revisions (each revision has its
own id, which is what invoice lines carry as `taxRuleId`).

Routes (`/api/spaces/{spaceId}/companies/{companyId}/tax-associations`):

| Verb | Path | Body | Result |
| --- | --- | --- | --- |
| GET | `/catalog` | — | identities, roles, federal identities, DPS fields |
| GET | `` | — | `associations[{taxCode,current,history}]`, `taxCatalogAvailable`, `taxes` |
| POST | `` | `taxCode, identity, role, effectiveFrom, justification` | 201 revision 1; 409 `tax_association_exists` |
| PATCH | `/{associationId}` | `identity, role, effectiveFrom, justification` | 201 new revision superseding it |

Validation: `tax_code_invalid`, `fiscal_identity_invalid`, `fiscal_role_invalid`,
`effective_from_invalid` (real `YYYY-MM-DD`), `justification_invalid` (12..4000).
A revision must target the current revision of its tax code (otherwise 409
`revision_conflict`; unknown or another company's id: 404 `tax_association_not_found`) and
its `effectiveFrom` may not precede today (the Brazil date, `America/Sao_Paulo`, whatever
the server time zone) and must come after the superseded revision's start; it may equal
that start only while it is still in the future (the superseded revision never governed a
day). An elapsed period is never reclassified (Akaunting rule). The revision form
prefills the later of today and the day after the current start. Storage `lfn_tax_associations` is
append-only, `(space_id, company_id, tax_code, revision)` unique, `supersedes_id` links
the chain. On a date, the governing revision is the one with the latest
`effectiveFrom` on or before it.

### Amounts for emission

`TaxAssociationService::fiscalAmounts($spaceId, $companyId, $date, $lines)` takes a
document's tax lines `{taxCode, taxMinor, withheldMinor}` and returns, in minor units:
`dueMinor` and `withheldMinor` per federal identity (pis, cofins, csll, irrf, cp),
`iss{withheld, withheldMinor, dueMinor}`, `pisCofinsWithheldMinor`, `dps{vRetIRRF,
vRetCSLL, vRetCP}`. As in Akaunting: `withheld_by_payer`
uses the line's withheld amount, `provider_due` its tax amount; a line contradicting
its role (`tax_role_mismatch`) or classified `estimated_disclosure`
(`tax_role_not_line_tax`) is refused; IBS/CBS are never promoted from invoice lines.
A tax code without an association on the date fails the whole aggregation with
`tax_unclassified` (FederalTaxFactAggregator), so an emission cannot proceed on it; a
negative amount is `tax_line_invalid` and a sum beyond `PHP_INT_MAX` is
`amount_out_of_range`.

`documentFiscalAmounts($spaceId, $companyId, $documentId, $date)` reads the invoice with
`FinanceApi::documents()` and resolves each line's `taxRuleId` to its code. A
multi-component line (core `taxRuleIds`, stored with a null `taxRuleId`) is classified
per component when the core exposes `taxComponents` on the line (`{taxRuleId, code, kind,
rateBps, inclusive, taxMinor, withheldMinor, baseMinor, recorded}`): each component's
rule id is resolved to its code and contributes its own tax or withheld amount, base and
rate, and the components must add up to the line's stored amounts. A component without a
core rule (historical recorded withholdings imported from Akaunting are source evidence,
`recorded: true`) or that does not add up fails with `tax_line_unresolvable`, as does a
taxed line without a rule on a core that does not expose `taxComponents`. A line without
tax and withholding is skipped. It fails closed with `tax_rules_unavailable` until the
core exposes tax rules (below).

DPS preparation (`docs/DPS-PREPARATION.md`) does not take withheld federal amounts
yet and is unchanged. The emission slice will pass `dps.vRetIRRF`, `dps.vRetCSLL`,
`dps.vRetCP` to the builder's `tribFed` and set `tpRetISSQN` consistency from
`iss.withheld`; until then the profile's `tpRetISSQN` stays authoritative.

## Core gap (FinanceApi)

`FinanceApi` offers categories (`categoryTree`, `requireDocumentCategory`) and documents
with per-line `taxRuleId`, `taxMinor`, `withheldMinor` (`documents`), but **no tax rule
reader**. The module therefore cannot list the space's taxes nor validate a tax code, and
cannot resolve a line's `taxRuleId` to a code. Needed core method:

```php
/** Read-only tax rules of ONE space, all revisions, by afterId keyset. Authorized by invoice.read. */
public function taxRules(int $spaceId, string $moduleId, int $afterId = 0): array;
// array{rules:list<array{id:int,code:string,label:string,kind:string,rateBps:int,
//   inclusive:bool,validFrom:string,validThrough:?string}>,nextAfterId:?int}
```

The module calls it only when it exists (`method_exists`): the list then returns the
rules (`taxCatalogAvailable: true`), creation refuses an unknown code (`tax_not_found`)
and `documentFiscalAmounts` works. Until then the code is typed by the operator and only
its format is checked. Documents expose `taxRuleId` per line and, on a core that offers
it, the per-component breakdown `taxComponents` of multi-component lines.
