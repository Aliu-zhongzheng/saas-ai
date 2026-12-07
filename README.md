# Invoice intake and risk pre-screening for bookkeeping firms

A Laravel 12 + Vue 3 back office for accounting practices that process invoices in volume.
It turns invoice files into structured rows, flags the ones that look wrong, and exports
the result to Excel.

**Every output is a draft for a human to review. Nothing here files a tax return, posts a
voucher, or replaces an accountant's judgement.**

## Write-up

Why the missing-field check was pulled out of the risk engine, and what it cost to find out:
[When a "required field" check flagged 25% of valid invoices](https://juejin.cn/post/7716008835849879578) (Chinese).

## Screenshots

Invoice list. The `风险` column has three states: a coloured tag for a rule hit, a grey
`待补录` tag for a row whose fields could not be read, and `无` for everything else.

![Invoice list](.screenshots/02-documents.png)

Detail drawer. OCR output, a balance check, and the risk flags for one invoice. The
disclaimer sits in the drawer header, not buried in a footer.

![Invoice detail](.screenshots/05-document-detail.png)

Usage panel. Token consumption and its cost are metered per tenant, so a customer's bill
and the platform's own AI spend are never conflated.

![Usage panel](.screenshots/03-usage.png)

Client ledger. Each client belongs to one tenant; row-level isolation is enforced in the
query layer, not in the UI.

![Client ledger](.screenshots/04-clients.png)

## What it does

- **Invoice intake** — upload JPEG/PNG/PDF, or OFD/XML e-invoices. OFD and XML are parsed
  structurally; images go through OCR.
- **Field extraction** — invoice number, date, amount, tax, tax rate, counterparty, item
  name, with a confidence score.
- **Risk pre-screening** — eight deterministic rules run over the extracted fields. See the
  table below. Rules run before any model does.
- **Voucher summaries** — optional AI-generated one-line summaries, produced as drafts.
- **Excel export** — 18 columns including rule name and risk source, so a reviewer can sort
  by why something was flagged.
- **Multi-tenant** — tenant isolation, member invitations, role-based permissions, per-tenant
  document and client quotas, plan expiry enforcement.
- **Usage metering** — per-tenant token accounting with cache-hit and reasoning-token
  pricing tiers; internal cost is tracked separately from what the customer is billed.
- **Knowledge base** — chunked document upload, retrieval, and Q&A with its own token quota.

## Design decisions

These are the choices that shaped the code, and the reasons behind them.

**Rules first, model second.** Risk screening is deterministic PHP. The model never decides
whether an invoice is risky; it only writes summary text. This keeps false positives
debuggable and keeps a hallucination from becoming a compliance event.

**A missing field is not a risk.** "We could not read the amount" and "the amount looks
wrong" are different problems, so they no longer share a table. Unread fields land in
`documents.missing_fields`, a JSON column, and render as a grey `待补录` tag; they never
produce a `risk_flag` and never enter `risk_level`. An early version fed tax rate into the
missing-field check and produced a 25% false-positive rate on tax-exempt invoices, whose
tax-rate box is literally printed as `免税`. The rule is disabled, not deleted:
`INV_FIELD_MISSING` keeps its row so historical `risk_flags` do not lose their `rule_id`.

**Cost and price are separate ledgers.** Every AI call records both the internal cost and the
billable amount, with cache hits and reasoning tokens priced differently. Without this split
the per-customer margin is unknowable.

**The disclaimer is in the product, not the contract.** It appears in the drawer header, on
the knowledge-base answer card, and in the export footer.

## Stack

Laravel 12 · PHP 8.2 · MySQL 8 · Sanctum (multi-device tokens) · queue workers
Vue 3 · TypeScript · Vite · Element Plus

## Architecture

```
app/Services/
  Actions/{Ai,Auth,Client,Document,Kb,Tenant,Usage}/   one class, one job, testable in isolation
  Orchestration/{Ai,Auth,Client,Document,Kb,Tenant}/   multi-step flows, transaction boundaries
  Ai/                                                  provider abstraction, DTOs, dispatcher
  Common/                                              quota service, usage queries
```

Controllers do validation and response shaping only. Business logic lives in services so it
can be exercised without HTTP.

The AI layer is behind `AiProviderInterface` with a `FakeProvider` for tests and a
`DeepSeekProvider` for production; nothing outside the provider layer knows which model
answered.

## Risk rules

| Code | Severity | What it catches |
| --- | --- | --- |
| `INV_AMOUNT_NEGATIVE` | 3 | Negative amount |
| `INV_TAX_MISMATCH` | 3 | `amount × rate ÷ 100` does not match the printed tax |
| `INV_DUP_INVOICE` | 3 | Invoice number already seen in this tenant |
| `INV_DATE_FUTURE` | 3 | Invoice date later than today |
| `INV_NO_FORMAT` | 2 | No recognisable invoice number format |
| `INV_DATE_OUT_OF_PERIOD` | 2 | Date outside the accounting period being processed |
| `INV_TAXRATE_INVALID` | 2 | Tax rate outside the valid set |
| `PARTY_KEYWORD_SUSPECT` | 1 | Counterparty name contains a flagged keyword |

`INV_FIELD_MISSING` used to sit in this table at severity 2 and is now disabled rather than
deleted: its row stays so historical `risk_flags` keep their `rule_id`. Unread fields are
reported through `missing_fields`, which is not a risk flag and does not count toward
`risk_level`.

## Running locally

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan serve
```

The frontend lives in a separate repository and talks to `/api/v1`.

## Known limitations

- Reviewer assignment and ownership transfer have no UI yet; the API contracts exist.
- `total_with_tax` is parsed for OFD/XML but is not persisted, so the balance check does not
  run for image-only invoices.
- The remarks column on invoices is not parsed at all.
- Multi-line detail and discount rows are not yet verified against real OCR output; the
  extracted amounts may misreport `INV_TAX_MISMATCH` on those invoices.
- Single maintainer. No CI pipeline, no staging environment.

## Disclaimer

This software produces drafts for human review. It does not constitute accounting, tax, or
audit advice. The operator is responsible for verifying every field before it reaches a
ledger or a filing.

## License

MIT
