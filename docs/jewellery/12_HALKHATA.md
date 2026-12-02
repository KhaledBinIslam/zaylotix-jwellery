# 12 — Halkhata / CRM (due reminders, greetings, WhatsApp Business page)

## What it does

`app.halkhata.index` (`GET /app/halkhata`, permission `ledger.collect`) has three tabs:

1. **Dues**: customers who owe the shop money (ledger account *Accounts receivable*) and/or gold (*Customer gold due*,
   fine grams). Read from `App\Support\Reports\DuesReport` (FIFO aged, exact strings). Columns: money due, gold due
   (fine), age of the oldest open due (days), when the customer last got a message. Filters: minimum **money** due
   (`min_due`, a gold-only debtor has money due 0), sort `amount` (money, then gold, largest first) or `age` (oldest
   first), branch.
2. **Occasions**: active customers whose `birthday` / `anniversary` (Party fields) falls today or within the next 30
   days. A 29 February date is greeted on 28 February in a non-leap year.
3. **Message log**: the last 30 rows of `customer_messages` for the business.

Branch rules are the reports' rules (`ReportScope`): the owner may choose a branch or all; anyone else is fenced to
the branch they act for (another branch = 403, a branch of another business = 404). The money/gold columns are the
chosen scope's figures; the **`{due}` in a message is always what the customer owes the whole business** (a customer
must never be told a partial balance). For one customer that figure comes from `LedgerService::partyBalances()`.

## Messages — nothing is ever sent automatically

Select customers (or click "Greeting" on an occasion) to open the composer: pick the default text or one of the
shop's saved **text** templates, choose Bangla/English, edit freely. Placeholders `{name}` `{due}` `{shop}` are
replaced in one pass (PHP `strtr`; the browser uses the identical one-pass replace in
`resources/js/support/halkhataMessage.js`). `{shop}` is the business (root shop) name, `name_en` in English.

Per customer the user can:

| action | what happens | recorded as |
|---|---|---|
| **Open in WhatsApp** | `https://wa.me/8801XXXXXXXXX?text=<rawurlencoded text>` opens the user's own WhatsApp with the text typed in; the user presses send. Works with no API at all. | `channel=wa_link`, `status=opened` |
| **Copy text** | text to the clipboard | `channel=copied`, `status=copied` |
| **Send via API** | only if the shop has *active* WhatsApp Business credentials AND the user holds `messages.send`; needs an explicit confirmation tick (`confirm` must be accepted); max 50 customers per request; route throttled to 10 requests/minute per user | `channel=whatsapp_api`, `status=sent` (Meta message id kept) or `failed` (error kept) |

The click/copy is recorded by `POST /app/halkhata/messages` (`app.halkhata.message`), which re-renders the text on
the server from the same template and returns it with the link. Phone numbers: any accepted BD spelling
(01…, +880…, 880…, Bangla digits, spaces/dashes) becomes `8801XXXXXXXXX`; an invalid number gets no link (copy still
works, an API send to it is logged as `failed`).

A saved template of type "Meta template" is used only by the API path (`sendTemplate` with body parameters
`[name, due, shop]`); its text snapshot is `[template:<name>] name | due | shop`.

**Honest limits.** The API path is tested only against a faked HTTP client; it has never been run against Meta.
Meta rejects free text outside the 24-hour customer-service window (error 131047) — the UI says so; an approved Meta
template is then needed. Opening the page never contacts any external service.

## `customer_messages` (append-only)

`shop_id` (acting branch), `business_id`, `party_id`, `purpose` (reminder | birthday | anniversary), `channel`
(wa_link | whatsapp_api | copied), `template_key` (`default` | `edited` | `custom:<id>`), `text` (exact snapshot),
`phone`, `status` (opened | copied | sent | failed), `provider_message_id`, `error`, `sent_by`, `created_at`.
BEFORE UPDATE / BEFORE DELETE triggers (MySQL/MariaDB and SQLite) reject every change; the model refuses too.
No credential is ever written here. Shop / party / user FKs are RESTRICT.

## WhatsApp Business settings page (rebuilt)

`app.whatsappCredential.index` (`GET /app/whatsapp-business`, owner only) now renders `App/Settings/Whatsapp`:
connect (Phone Number ID + access token + optional WABA id), test (`hello_world` template), switch on/off,
disconnect, and manage saved templates (`whatsappTemplates.store|update|destroy`). The token is **write-only**: the
page gets only `maskedSummary()` (first 4 digits of the Phone Number ID); the token field always starts empty. A JSON
request (`Accept: application/json`, not Inertia) still gets the original `{configured: …}` JSON, so the existing
`WhatsappCredentialTest` runs unchanged. The sidebar now lists it (owner only).

Credentials used for an API send: the acting branch's own active row first, else the business root's.

## Tests

`tests/Feature/Halkhata/*`: figures equal the ledger digit for digit (money and gold), sort/filter, opening the page
sends nothing, wa.me encoding of Bangla text and `& ? ! ( ) *`, phone normalisation, template-key validation,
append-only log (raw SQL and model), occasions window, permissions (ledger.collect / messages.send / owner),
branch fencing, business isolation both ways (dues, log, party ids, credentials), API send with a faked HTTP client
(explicit confirm, payload, bearer token, logging of sent and failed), token never in logs / props / log rows,
rate limit. Render tool: `tests/Feature/Tools/DumpHalkhataPropsTest.php` +
`resources/js/__tests__/appHalkhataFromControllerProps.test.js` (also checks the browser builds exactly the server's
text and link). Mutations checked to fail the suite: `urlencode` instead of `rawurlencode`; no `confirm`; branch fence
removed; API send not logged.
