<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# E-mail of the NFS-e to the taker

An accepted NFS-e can be e-mailed to its taker (tomador) with the **DANFSe (PDF)** and the **NFS-e XML**
attached, as the akaunting-nfse module does after issuance. Sending e-mail to customers is an outward action,
so **everything is off by default**.

Ported from akaunting-nfse: `Notifications/NfseIssued.php` (subject/body placeholders, attachment names and
types), `Application/IssuedNfseEmailSender.php` and `Application/PostEmissionEmailRecipients.php` (To > Cc > Bcc
uniqueness), `Application/EmailAddressListParser.php` (address lists separated by `,` or `;`, validation),
`Jobs/SendIssuedNfseEmail.php` (once per NFS-e, transport errors never stored or logged),
`Listeners/FinishInstallation.php` (default pt-BR template), `Support/CustomerEmailPreferences.php` (allowed body
markup, limits), `Http/Controllers/InvoiceController.php::defaultPostEmitRecipient()` (recipient = customer
contact e-mail) and `Http/Controllers/Modals/InvoiceEmails.php` (manual send / resend).

## When an e-mail is sent

| Case | Production NFS-e | Restricted-environment (homologation) NFS-e |
|---|---|---|
| Automatic | Only if the company enabled `autoSend`; once per accepted NFS-e, when its XML and DANFSe are first preserved by a consultation | Never |
| Manual (operator, `confirmSend: true`) | To the taker (or an override with a justification), with the company Cc/Bcc | Only to an explicit `testAddress`; subject prefixed `[HOMOLOGAÇÃO]`; no company Cc/Bcc |

- **Automatic**: `FiscalEvidenceService` (document consultation) calls `NfseMailService::autoSend()` right after
  new XML/DANFSe evidence is stored (the same place the Nextcloud files are written). It needs both files; if the
  DANFSe is not yet available nothing is sent and nothing is logged, and a later consultation that retrieves it
  triggers the send. The attempt claims a unique key (`auto:issued:<submissionId>`): it happens at most once per
  accepted NFS-e, even if it failed (the operator may resend). A failure never breaks the consultation (the
  outcome is returned as `document.autoMail` and logged). Enabling the setting later does not send older NFS-e.
- **Manual send / resend**: explicit operator action, literal JSON `confirmSend: true` (a string `"true"` is
  refused). The invoice panel first asks a browser confirmation naming the recipient (test address, override, or
  the taker's e-mail) and only then sends `confirmSend: true`. Each attempt adds a log row. At most 10 manual
  sends per NFS-e in 24 hours.
- A cancelled NFS-e (registered cancellation) or a non-accepted one is never sent (`nfse_cancelled`,
  `nfse_not_accepted`), nor one whose cancellation is in progress (signing / submitting / uncertain:
  `nfse_cancellation_pending`). Akaunting has no cancellation notice e-mail, so none is sent here either.
- An NFS-e of a sales invoice is sent only while it is the invoice's **current accepted** NFS-e (as
  `InvoiceNfseService::status()` derives it, through `InvoiceNfseState`): a substitution leaves the original
  submission accepted at SEFIN level, but once the replacement is accepted the original is `substituted` and is
  never e-mailed again, manually (`nfse_substituted`; `nfse_not_current` for any other non-current link) or
  automatically (`autoSend()` answers `substituted`).

## Recipient

1. The core contact e-mail of the invoice's customer (`FinanceApi::contactIdentitySnapshot()` → `email`), as
   akaunting-nfse does;
2. else the DPS taker e-mail (`infDPS/toma/email`) of the preserved NFS-e XML (useful for drafts not created from
   an invoice, or when the invoice's contact no longer exists: `contact_not_found` falls back here).

Addresses are validated (`FILTER_VALIDATE_EMAIL`, no control characters, at most 254 characters) and lowercased.
With no usable address the automatic attempt is logged as `failed` / `taker_email_missing`; the manual send answers
`taker_email_missing`. In a **manual production send** the operator may give `recipientOverride` with an
`overrideReason` (15 to 255 characters), recorded in the log.

## Attachments

The latest preserved `danfse_pdf` and `nfse_xml` artifacts (`lfn_fiscal_artifacts`, integrity-checked: SHA-256 and
size) — nothing is downloaded again from SEFIN. Names as in akaunting-nfse: `nfse-<number>.pdf`
(`application/pdf`) and `nfse-<number>.xml` (`application/xml`). Missing XML: `evidence_not_retrieved`; missing
DANFSe: `danfse_not_retrieved` (retrieve them first with consult-fiscal-evidence).

## Settings (per company)

Table `lfn_mail_settings` (one row per space and company, `revision` incremented on each save).

| Field | Default | Rule |
|---|---|---|
| `autoSend` | `false` | literal JSON boolean only |
| `cc`, `bcc` | `[]` | list or `,`/`;`-separated string; at most 5 each; deduplicated against To (To > Cc > Bcc) |
| `replyTo` | none | one valid address |
| `subject` | `NFS-e {nfse_number} emitida` | empty = default; one line, at most 255 characters |
| `body` | `Prezado(a) {customer_name},<br><br>Segue a NFS-e nº {nfse_number} referente à fatura {invoice_number}.<br><br>Atenciosamente,<br>{company_name}` | empty = default; HTML limited to `p br div strong b em i u ol ul li` (attributes removed), at most 12000 characters |

Placeholders (akaunting-nfse `NfseIssued::getTags()`); unknown `{placeholders}` are refused:
`{cnpj}` `{nfse_issue_year}` `{nfse_issue_month}` `{nfse_issue_day}` `{nfse_issue_month_name}` `{invoice_number}`
`{invoice_due_date}` `{nfse_number}` `{chave_acesso}` `{invoice_amount_due}` `{customer_name}` `{company_name}`
`{company_contact_name}` `{company_contact_email}` `{company_contact_phone}` `{nfse_issue_date}`.
Values come from the preserved XML (issuer CNPJ, name, e-mail and phone; number), the submission (access key, issue
date in Brazil) and the invoice (number, due date `dd/mm/yyyy`, amount due `R$ 1.234,56`); the customer name is the
contact's, else the DPS taker's. In the HTML body the values are escaped; a plain-text part is generated too.

## Log

Table `lfn_mail_log`: one row per attempt — space, company, draft, submission, invoice (if any), environment,
`kind` (`issued`), `send_trigger` (`auto` | `manual`), `auto_key`, the recipients actually used (`recipient`, `cc`,
`bcc` — kept for audit), `recipient_source` (`contact` | `dps` | `override` | `test_address` | `none`),
`override_reason`, subject, attachment names, `status` (`sending` → `sent` | `failed`), `error_code`
(`taker_email_missing`, `mail_transport_failed`, `mail_recipients_refused`), actor and timestamps. Transport
exception messages (which may carry Bcc addresses or credentials) are never stored; the server log records the
outcome without addresses.

## Routes (operator; viewers 403, outsiders 404)

| Method | Path (`/apps/librefinance_nfse/api/spaces/{spaceId}/companies/{companyId}/…`) | Body / query |
|---|---|---|
| GET | `mail-settings?issuerCnpj=` | |
| POST | `mail-settings` | `issuerCnpj`, `autoSend`, `cc`, `bcc`, `replyTo`, `subject`, `body` |
| POST | `invoices/{documentId}/nfse/email` | `issuerCnpj`, `confirmSend: true`, `testAddress` (restricted) or `recipientOverride` + `overrideReason` (production, optional) |
| GET | `invoices/{documentId}/nfse/email-log?issuerCnpj=` | |
| POST | `drafts/{draftId}/email` | as the invoice route |
| GET | `drafts/{draftId}/email-log?issuerCnpj=` | |

A send answers 200 `{mail, sent: true}`, or 502 `{mail, sent: false}` when the mailer failed (the attempt is
logged). Errors: 422 (`explicit_send_confirmation_required`, `test_address_required`, `invalid_test_address`,
`test_address_not_applicable`, `recipient_override_not_applicable`, `invalid_recipient_override`,
`override_reason_required`, `taker_email_missing`, settings validation codes), 409 (`nfse_not_accepted`,
`nfse_cancelled`, `nfse_substituted`, `nfse_not_current`, `nfse_cancellation_pending`, `evidence_not_retrieved`,
`danfse_not_retrieved`), 429 (`mail_send_limit_reached`).

Mail goes through Nextcloud's own mailer (`OCP\Mail\IMailer`), with the sender configured in the Nextcloud
e-mail server settings.

## Not ported

- Attaching the commercial invoice PDF (`attach_invoice_pdf`): the core has no invoice PDF for modules.
- Per-customer templates (`CustomerEmailPreferences` per contact): one template per company.
- Contact persons as Cc suggestions (`ContactEmailCcDefaults`): the core has no contact persons.
- "Copy to myself" (`email_copy_to_self_on_emit`): use the company Bcc.
- The LibreCode promotional footer (`NfseEmailFooter`).
- Local DANFSe generation from the XML when the archived PDF is missing: only preserved evidence is attached.
- Month names are written with their accents (`março`), while akaunting-nfse wrote `marco`.
