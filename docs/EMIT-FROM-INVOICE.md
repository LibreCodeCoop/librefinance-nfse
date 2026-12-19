<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# NFS-e from a sales invoice

Version 0.10.0 ports the invoice side of akaunting-nfse (`InvoiceController` emit,
reemit, substitute and cancel; `nfse_receipts.invoice_id`): an NFS-e is prepared from a
core **sales invoice** and followed through its lifecycle. The invoice is only **read**
through `FinanceApi` (`documents()`, `contactIdentitySnapshot()`); no document, contact,
tax or amount is ever changed.

Nothing new reaches SEFIN by itself: emission creates an ordinary draft (see
[DPS-PREPARATION.md](DPS-PREPARATION.md)), and submission, consultation and cancellation
reuse the existing services unchanged, with every gate of
[SUBMISSION.md](SUBMISSION.md) and [FISCAL-EVIDENCE.md](FISCAL-EVIDENCE.md): one
server-owned opt-in per environment (default off), the literal JSON `true` request flags,
and for production the additional `authorizeProductionSubmission` /
`authorizeProductionCancellation`.

## Routes

All under `/apps/librefinance_nfse/api/spaces/{spaceId}/companies/{companyId}`.
Writes need the **operator** role and the company's CNPJ (`issuerCnpj`, resolved with
`FinanceApi::requireCompanyCnpj`); a viewer gets 403. Reads need the module (any member)
and are **read-only**: the two `GET` routes derive the status in memory from the
submission and cancellation records and never write (no row, slot or `updated_at`
changes). Every write route first persists that derived state, then acts.

| Verb | Path | Body / query | Effect |
|---|---|---|---|
| POST | `/invoices/{documentId}/nfse` | `issuerCnpj`, `facts` | Emit: draft from the invoice (201); replays the active one (200). Also the re-emission after a rejection or cancellation. |
| GET | `/invoices/{documentId}/nfse` | — | Current NFS-e, pending substitution, history, available actions (`emit`, `submit`, `discard`, `cancel`, `substitute`). Read-only. |
| GET | `/invoice-nfse?ids=1,2,3` | `ids` (comma separated, at most 100) | Compact state of several invoices for lists. Read-only. |
| POST | `/invoices/{documentId}/nfse/submit` | `issuerCnpj`, `expectedProfileRevision`, `authorizeRestrictedSubmission`, `authorizeProductionSubmission`, `facts` | Submits the pending substitution, else the current emission, through `FiscalSubmissionService`. |
| POST | `/invoices/{documentId}/nfse/discard` | `issuerCnpj` | Discards the pending substitution, else the current emission, while it is a `draft` whose submission is absent or `reserved` / `not_sent` (nothing reached SEFIN): status `discarded`, slot freed; answers the invoice status (200). Otherwise `nfse_not_discardable` (409). A new `POST .../nfse` may follow. |
| POST | `/invoices/{documentId}/nfse/cancel` | `issuerCnpj`, `reasonCode` (1, 2, 9), `reason` (15–255), `authorizeRestrictedCancellation`, `authorizeProductionCancellation`, optional `environment`, `idempotencyKey` | Cancellation event e101101 for the current accepted NFS-e, through `FiscalEvidenceService`. |
| POST | `/invoices/{documentId}/nfse/substitute` | `issuerCnpj`, `reasonCode` (01–05, 99), `reason` (15–255), `facts` | Substitution draft referencing the current access key (201). |

`ids` is a string on purpose: Nextcloud refuses some out-of-range integer query values
before the controller. Consultation of an ambiguous submission and evidence retrieval use
the existing draft routes with the `draftId` of the NFS-e (`consult-submission`,
`consult-fiscal-evidence`, `fiscal-evidence`); the invoice status picks up the result.

## What feeds the DPS

| DPS data | Source |
|---|---|
| Taker document (`CNPJ`/`CPF`) and name | Invoice contact, `contactIdentitySnapshot()` (`taxId` digits must be 11 or 14: `taker_document_missing_or_invalid`). A request cannot change them. |
| Taker address | Not derived (the contact has no IBGE municipality code); optional `facts.recipient.address` as in DPS preparation. |
| Competence (`dCompet`) | Invoice date (`issueOn`), a calendar date already in the Brazilian fiscal day. |
| Service value (`vServ`) | Sum of the line bases (akaunting-nfse item totals); a line whose tax rule is **inclusive** adds its tax back (the core stores base = gross − tax), so `vServ` is the gross amount the taker pays for the service. Falls back to the subtotal. |
| Description (`xDescServ`) | Distinct line descriptions joined by `; ` (255 characters), else `Servicos conforme fatura <number>`. |
| Issuer, municipality, LC 116 item, environment, series | Issuer profile of the company. |
| Withheld IRRF / CSLL / CP (`vRetIRRF`, `vRetCSLL`, `vRetCP`) | Tax associations (`TaxAssociationService::documentFiscalAmounts`), new fact `federalWithheld`. CP together with IRRF or CSLL is refused at emission, before any draft (`federal_withheld_cp_combination_unsupported`). |
| Withheld PIS / COFINS | Not carried yet: an invoice with withheld PIS or COFINS is refused at emission (`pis_cofins_withheld_unsupported`) instead of being emitted without them. |
| ISS withholding (`tpRetISSQN`) | Profile setting; without one, ISS withheld lines give 2, else 1. Withheld ISS on a profile set to "not withheld" is refused (`iss_withholding_profile_conflict`). A value derived from the invoice taxes is recorded as derived (`derivedFacts` in the status) and a request `facts.issWithholding` never overrides it (emission, submission or substitution). |
| cTribNac, NBS, ISS rate, IBS/CBS, totTrib | Operator `facts` at emission (stored with the link) as in DPS preparation; company settings and approximate tax sources keep their precedence. |
| `subst` (`chSubstda`, `cMotivo`, `xMotivo`) | Only for a substitution draft registered here; never a request fact. |

Before anything is created the invoice must be a sales invoice in `issued`,
`partially_paid` or `paid` (`invoice_not_issued`), in BRL (`invoice_currency_not_brl`),
and its category must have an explicit **issue** rule
([CATEGORY-AND-TAX-POLICIES.md](CATEGORY-AND-TAX-POLICIES.md)):
`do_not_issue` gives `category_issuance_refused`, no rule or no category
`category_issuance_not_authorized`.

Invoice lines carrying taxes need the core's `FinanceApi::taxRules()` to resolve each
line's tax rule to its code; until the core offers it, such invoices fail closed with
`tax_rules_unavailable` (lines without tax are unaffected). Expected signature:
`taxRules(int $spaceId, string $moduleId, int $afterId = 0): array{rules: list<array{id:int,
code:string, ...}>, nextAfterId: ?int}`.

## Status machine

Stored in `lfn_invoice_nfse` and always derived from the submission
(`lfn_submissions`) and cancellation (`lfn_fiscal_cancellations`) records, never from a
request:

```
draft ──submit──> submitted ──> accepted ──cancel (registered)──> cancelled
  │                   │             └──substitution accepted──> substituted
  └──────────────> rejected <───────┘
```

- `draft`: no submission yet, or reserved / `not_sent` (nothing reached SEFIN).
- `submitted`: signing, submitting, uncertain or absent after consultation; resolve with
  consultation as for any draft.
- `accepted`: receipt stored (access key, NFS-e number, DPS id, environment).
- `rejected`, `cancelled`, `substituted`, `discarded`: final for that row.
- `discarded`: an operator dropped a `draft` that never reached SEFIN (`POST .../discard`).

**One active NFS-e per invoice**: the unique index `(space_id, document_id, slot)` holds
slot `primary` for the current emission (draft, submitted, accepted) and `substitution`
for one pending replacement; a finished row gets the unique slot `closed:<id>`. This is
portable (no partial index). A rejected, cancelled or discarded emission frees `primary`,
so a new `POST .../nfse` re-emits (new draft, new DPS number at submission).

**Submission re-reads the invoice**: if it is no longer `issued`, `partially_paid` or
`paid` (for example commercially cancelled after the emission), `submit` is refused with
`invoice_not_issued` and nothing is sent.

**Environments**: an NFS-e accepted in the restricted environment has no fiscal validity
but still occupies the invoice's slot; before a production emission for the same invoice
it must be cancelled (or discarded while it is still a draft). A substitution is refused
with `substitution_environment_mismatch` (409) when the profile's current environment
differs from the one the original was issued in.

**Substitution**: only for an accepted NFS-e with a 50-digit access key and no pending
substitution. The replacement draft carries `subst`; while it is pending the original
cannot be cancelled (`substitution_pending`). When SEFIN accepts it (SEFIN itself registers
the cancellation by substitution of the original), the original becomes `substituted` and
the replacement the current NFS-e; a rejected substitution closes only itself. A pending
substitution that never reached SEFIN can be discarded (`POST .../discard`).

**Cancellation** goes to the environment the NFS-e was issued in (a differing
`environment` is refused with `submission_environment_mismatch`) with the access key of the
current NFS-e. Production cancellation needs the production opt-in **and**
`authorizeProductionCancellation: true`, exactly like production submission.

## Ported and not ported

Ported: emission from the invoice, idempotent per invoice; category policy; taker from the
contact; service value, competence and description from the invoice; withheld federal
taxes from tax associations; re-emission after rejection or cancellation (akaunting
`reemit`); substitution with the official `subst` group and reason codes; cancellation with
reason codes; per-invoice status and list.

Not ported (deliberately, for now): fiscal groups (several NFS-e per invoice by item
profile), per-item fiscal profiles, taker address resolution by municipality name, DANFSe
e-mail and post-emission jobs, bulk emission, automatic emission on send
(`emissionPolicy = emit_on_send` stays stored only), automatic E1235/E0713 operation-key
walking (a rejected emission is simply re-emitted), deductions (`vDR`), and the policy in
force when the invoice was created (`forInvoice()`): the current rule decides. Withheld
PIS/COFINS are refused rather than carried.
