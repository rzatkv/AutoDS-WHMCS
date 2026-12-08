# AutoDS Traffic — WHMCS Module

Version 1.1.8 — for WHMCS 8.13.1 and AutoDS.

Connects WHMCS to AutoDS for dedicated-server traffic provisioning: when a
customer orders (and pays for) a product that uses this module, WHMCS
registers the service in AutoDS; suspension, unsuspension, termination,
renewal and package changes are all mapped to the AutoDS API. The client
area and the admin area embed the AutoDS panel itself in an iframe with
single sign-on — the customer and the admin never log in a second time.

## Installation

1. Copy the `modules/` folder from this package into your WHMCS
   installation root, so these files end up at:
   - `modules/servers/autods_traffic/autods_traffic.php`
   - `modules/servers/autods_traffic/hooks.php`
   - `modules/servers/autods_traffic/lib/*.php`
   - `modules/servers/autods_traffic/templates/*.tpl`
   - `modules/addons/autods_addon/autods_addon.php`
   - `modules/addons/autods_addon/templates/*.php`
2. In WHMCS, create a server (Setup → Products/Services → Servers):
   - **Type:** AutoDS Traffic
   - **Hostname:** your AutoDS API host
   - **Port:** 443 (or your API port), tick **Secure** for HTTPS
   - **Username:** API user (as configured on the AutoDS side)
   - **Password:** the API secret — used as the HMAC-SHA256 key for every
     API call and for signing the SSO tokens. It is stored by WHMCS
     (encrypted) and never logged, never put in a URL, and never shown to
     clients.
   - **Access Hash:** optional path prefix for the API base path. Leave EMPTY
   for a standard install — the client then uses the default `/api/v1`
   prefix automatically (all AutoDS API routes live under `/api/v1/`).
   Only set a custom prefix when the API is mounted under a different
   path (e.g. `myprefix` → the client calls `myprefix/api/v1/...`); a
   prefix that already ends with `/api/v1` is kept verbatim.
3. Create or edit a product and select **AutoDS Traffic** as the module
   (Setup → Products/Services → Products/Services → Module Settings),
   attached to the server above.
4. Fill in the product's module settings (see Settings reference below).
   The **Panel URL** is required for the iframe/SSO to work — see
   "Panel domain — keep the two settings in sync" below.
5. Activate the addon (Setup → Addon Modules → **AutoDS Traffic Addon**)
   for the admin queue viewer, help/about pages and the admin panel page.
   Activation creates the module's 9 `mod_autods_*` tables; if they are
   ever missing, opening any addon page recreates them automatically — or
   run `install.sql` (in this package) against the WHMCS database by hand.
   Activation/page-open also writes `includes/hooks/autods_traffic_hooks.php`,
   the loader WHMCS needs to run the module's hooks (outbox enqueue,
   InvoicePaid, daily cron flush) — WHMCS only auto-loads hook files from
   `includes/hooks/`.
6. Use **Test Connection** on the product's Module Settings page: it calls
   `GET /whmcs/ping` and reports success, or a clear error.

**Fail closed:** a failed API call returns an error string (shown to staff)
and the action is queued in the local outbox for the daily cron flush —
nothing is ever reported as done while AutoDS has not confirmed it.

## Settings reference

### Server module — product ConfigOptions

Since 1.1.4 the product's module settings contain **only** the default
monthly traffic quota — the 9 other options from 1.1.3 and earlier
(Physical Interface, VLAN ID, IP Range, NfSen Source, Server Model, CPU
Cores, RAM, Disk, iLO IP, Panel URL) were removed: the backend never read
them, and the panel URL now lives only in the addon config (below). The
product group is WHMCS's own native product group — the module adds no
group field; the panel's service group is derived from it and kept in
sync (WHMCS is the source of truth).

| Option | What it is |
|---|---|
| Monthly Quota (GB) | Default monthly traffic quota in GB (default 100). Applied via ChangePackage / "Sync now" — NOT at create time (see "Identifier-only creation"). |

> **The ConfigOption above is product metadata only.** It describes the
> product in WHMCS; it is **NOT applied at create time** — see
> "Identifier-only creation" below. The per-service fields (Shape, IP
> address, interface, interface mode, iLO IP, server model, RAM, storage,
> CPU) are filled in later, per purchased service, in the addon **Services**
> tab (or mapped from WHMCS custom fields in the addon **Field mapping** tab).

### Addon settings

| Field | What it is |
|---|---|
| Panel URL | Same panel base URL as above, for the admin panel page (`action=panel`). Leave empty to derive it from the AutoDS API base URL in module settings. |
| API base URL (`autods_api_base_url`) | AutoDS API base URL, e.g. `https://autods.example.com` — set on the addon **Settings** page (`addonmodules.php?module=autods_addon&action=settings`). The `/api/v1` prefix is added by the module. |
| API secret (`autods_api_secret`) | Shared HMAC secret for the AutoDS API — set on the addon **Settings** page. Never displayed back (password field; leaving it empty keeps the stored secret). |
| API key id (`autods_api_key_id`) | API key id (`ak_…`) issued in the AutoDS panel, sent as the `X-API-Key` header on every API call; the backend looks the HMAC secret up by this id — set on the addon **Settings** page. |
| API timeout (`autods_api_timeout`) | API call timeout in seconds (5–120, default 30) — set on the addon **Settings** page. Every `AutodsClient` in the module uses it; the constructor also normalizes a non-numeric value to 30s. |

#### API connection — the Settings page (required before first use)

The four connection values above are the **only** way the module talks
to the AutoDS API (provisioning module, DailyCronJob outbox flush,
addon client, admin panel SSO, webhook sender/receiver). They live in
the module-owned table `mod_autods_settings` — never in the WHMCS
server record — and until the first three are set on the addon
**Settings** page the module cannot call the API at all. **Central
source (1.1.4):** every part of the module reads them through
`ModuleSettings::apiConnection()`; the provisioning module falls back
per-field to the WHMCS server record only when a settings value is
empty (legacy installs). The settings tab is named «تنظیمات و تست
اتصال» and runs a real connection test (`GET /whmcs/ping` with the
configured key) on every entry, showing connected / not connected +
the actual reason, with a «تست دوباره» button to re-run it.

- provisioning (`autods_traffic`) throws a clear "missing key" message
  (fail closed, the event is queued in the outbox for the cron flush);
- the DailyCronJob hook logs-and-skips;
- `autods_addon_client()` returns null, so the addon panel SSO is
  unavailable and service-group pushes are saved locally only.

The Settings page shows a set/unset status for each value (base URL and
key id are shown; the secret is shown only as set/not set, never its
value). Saving is all-or-nothing: the base URL must be a valid http(s)
URL with a host, the key id must start with `ak_`, and a secret is
required when none is stored yet — on any invalid input nothing is
saved and a clear error is shown.

## Panel domain — keep the two settings in sync

The AutoDS panel domain is configurable in **both** places, and the two
values **must match**:

1. **In AutoDS itself:** Settings → Site (SiteSettings singleton,
   admin-only) — the panel domain / base URL, e.g.
   `https://panel.example.com` (or the demo `https://rzatkv.github.io/AutoDS/`).
   AutoDS builds the password-reset links it sends from this value.
2. **In this WHMCS module:** the **Panel URL** setting in the ADDON config
   (Setup → Addon Modules → AutoDS Traffic → `panel_url`; the product
   ConfigOption "Panel URL" was removed in 1.1.4). The iframe `src` and
   the SSO redirect are built from this value:
   `{panel_url}/#/services?sso=<token>`

If the two differ, SSO/iframe links break (the iframe loads the wrong
origin, or the token is verified against a different panel URL than the
one the user landed on). Set both to the same value whenever the panel
domain changes — the panel domain is changeable from Settings on the
AutoDS side, and the module side follows it via its own Panel URL setting.

## Identifier-only creation — creation is NOT automatic

> **ساخت اتوماتیک نیست — فقط شناسه ساخته می‌شود.** At creation time
> (`CreateAccount`) WHMCS sends **only** these three identity fields to
> AutoDS, so AutoDS can create the identifier (public id) for the service:
>
> - `whmcs_service_id`
> - `whmcs_client_id`
> - `customer.display_name`
>
> It does **NOT** send quota, physical interface, VLAN, IP range, NfSen
> source, hardware (server model / CPU / RAM / disk / iLO), customer group
> or any legal-entity data at create time. **The admin enters the rest
> later in the addon Services tab** (or via field mapping) — interface,
> router, quota, actions and group. The product's only ConfigOption
> (Monthly Quota) remains product metadata and is NOT applied at create
> time; the quota is applied later via ChangePackage / "Sync now".
>
> The admin "Sync now" button is the explicit exception: it pushes the
> current WHMCS ConfigOptions to AutoDS as a full sync payload — use it
> only after the service has been completed in the panel.

## What it does

| WHMCS event | AutoDS action |
|---|---|
| Order paid / service created (`CreateAccount`) | Registers the service identity only (see above) |
| Invoice overdue (`SuspendAccount`) | Suspends the service |
| Overdue invoice paid (`UnsuspendAccount`) | Unsuspends the service |
| Service cancelled (`TerminateAccount`) | Closes the public id, archives the service (interface clean-up only via an approved Command Template in AutoDS) |
| Invoice paid for a renewal (`Renew`) | Advances the period, clears restrictions |
| Package change (`ChangePackage`) | Updates quota / policy / command parameters |
| Admin → "Sync now" button | Full sync of the current WHMCS ConfigOptions |
| Admin → "Reset monthly quota" button | Resets the monthly quota |
| Admin → "پیش‌نمایش آزمایشی" button | Dry-run with an approved template version (enqueued) |
| Admin → "تلاش دوبارهٔ صف" button | Retries failed outbox rows + flushes due rows |
| Invoice paid (`InvoicePaid` hook) | Enqueues a `renew` event for the service |
| Service edited (`ServiceEdit` hook) | Enqueues a `change_package` event |
| Daily cron (`DailyCronJob` hook) | Flushes due outbox rows (exponential backoff, max 6 attempts) |

If AutoDS is unreachable, the action fails **and** the event is queued in
the local outbox table (`mod_autods_outbox`, created on addon activation;
kept on deactivation). Every request carries a deterministic
Idempotency-Key (action + service id + payload hash), so no action can
run twice — a retried event is deduplicated by AutoDS.

## Service records + Shape (new in 1.1.0)

- **Service records (brief §9.1–9.2, §5):** as soon as a customer buys a service, a record is created in the SEPARATE table `mod_autods_service_records` (never a WHMCS core table), mapped to its WHMCS service (`whmcs_service_id`) and client (`whmcs_client_id`). The AutoDS service ID is auto-generated as `ADS-SRV-YYYY-NNNNNN` (one sequence per year). The admin then fills in the rest on the addon **Services** page (or the admin services tab): interface on device, router device, shaped bandwidth + Shape type, IP range, interface type (`port-channel` | `vlan` | `ethernet`), iLO IP, server model, server RAM, server storage (hard disk) and server CPU. Last-received usage (`last_usage_gb`, `last_usage_at`) is updated by incoming usage webhooks. The service group is derived from the WHMCS product group and kept in sync — WHMCS is the source of truth (1.1.4).
- **Shape (brief §9.3):** the admin enters a Shape value (bandwidth, Mbps) in the Shape box and sets its type to `input` or `output`. On save (addon Services page, admin services tab save, or the **«بررسی و اعمال Shape»** admin button) the module CHECKS whether the limit is configured on the Cisco router/switch via `POST /whmcs/services/<id>/shape-check`; if it is NOT configured, it APPLIES the limit via `POST /whmcs/services/<id>/shape-apply` and logs it (category `shape`). If the shape-check endpoint is unreachable in the test environment, a clearly-marked mockable device check runs instead (`AutodsShape::mockDeviceCheck()` / `setDeviceCheckCallback()`), logs the outcome as mock, and touches no real device. A non-501 HTTP error during the check no longer crashes the admin button page (1.1.4: the check call is try/catch-guarded); a 501 from the panel means "shape is not available — no real device check is configured" and is shown as such, never as a false success.

## Traffic packages, VAT, currency (new in 1.1.0, currency changed in 1.1.4)

- **Packages (brief §9.10–11):** traffic purchases are based on traffic packages. The admin defines them on the addon **Packages** page: name, traffic amount (GB), price, active, and **expiry policy** — "until end of service period" (default) or "no expiry" (1.1.4). Only active packages are offered to customers.
- **VAT (brief §9.12):** a toggle “add 10% VAT to package amounts”. When on, displayed and charged amounts include 10% VAT and the breakdown shows the VAT line (base + 10% + total).
- **Currency (1.1.4 — changed):** prices follow the **WHMCS system currency** (the default currency in Setup → Payments → Currencies). The module's own تومان/ریال picker was removed in 1.1.4; every amount in the module — packages, purchase flows, logs, wallet messages — displays in the WHMCS default currency consistently. If no default currency is configured, purchases are blocked with a clear message telling the admin to set one.

## Client area: usage graph, logs, status, wallet-only purchase (new in 1.1.0)

The native client-area view (`templates/overview.tpl`, used whenever the panel iframe/SSO is unavailable) shows:

- **Usage graph for SEVEN ranges (brief §9.4):** hourly, 6 hours, daily, 2 days, 1 month, 3 months, 6 months, 1 year — a range switcher fetches `GET /whmcs/services/<id>/usage?range=hourly|6h|daily|2d|1m|3m|6m|1y`.
- **Usage log + purchase log (brief §9.5)** for the customer, from `GET /whmcs/services/<id>/traffic-records` (local `mod_autods_traffic_records` fallback).
- **Service status (brief §9.6):** غیرفعال (inactive) / در حال فعال‌سازی (activating) / اتمام ترافیک (محدود شده) (limited — traffic exhausted) / تمدید نشده (not renewed) / فعال (active), Persian only.
- **Traffic purchase ONLY with explicit confirmation AND ONLY via wallet (brief §9.7):** the customer picks a package, sees the summary with the VAT breakdown and wallet balance, and only the confirm POST charges the wallet (WHMCS client credit). No other payment path exists in this flow. The purchase expiry is shown honestly: "until end of service period" when the period end is known, "no expiry" for no-expiry packages, and "نامشخص" (unknown) when the period end was not recorded.
- **Shape is NEVER shown to the customer (brief §9.8):** no Shape value is passed to any client template (grep-verified — no `shape` string in `templates/overview.tpl` / `templates/purchase.tpl`); only admin views show it.
- **Insufficient wallet (brief §9.9):** the customer is told the EXACT amount to top up, e.g. «برای خرید این بسته باید X تومان شارژ کنید», so they can charge the wallet and come back to buy.

## Customer-visibility toggles (new in 1.1.0, brief §9.18)

Three separate on/off switches in the addon admin area (Packages page → “Customer visibility”): **show usage graph**, **show usage log**, **show purchase log** — defaults ON. The admin approves whether customers can see each item.

- When a toggle is OFF, that item is **not rendered for the customer at all** — the template skips the block entirely (no hidden-with-CSS, no empty shell), and the client-area builder does not even fetch or pass that item's data to the template.
- The flags are read from the backend first — `GET /whmcs/module/settings` (`show_usage_graph` / `show_usage_log` / `show_purchase_log`) — and fall back to the locally stored module settings when the API is unreachable. The backend also enforces the flags in its own responses.

## All traffic recorded (brief §9.14)

Every purchase and every usage event is recorded — preferred path: the Django API `POST /whmcs/traffic/records` (HMAC, stores `expires_at` on the panel too, 1.1.4); fallback: the local table `mod_autods_traffic_records` (used automatically when the API is unreachable, so the record is never lost).

## Categorized logs (brief §9.15 / rule 15)

All module logs are viewable by the admin on the addon **Logs** page, CATEGORIZED — `purchases`, `usage`, `shape`, `wallet`, `actions`, `errors`, `webhook` — each category filterable via chips (with counts), plus free-text search, per-row detail and timestamps. The viewer is built in the AutoDS panel's design language (glass cards, magenta → violet gradient header, status pills).

## Webhooks — both directions (new in 1.1.0, brief §9.16–17)

Direction naming: the brief labels the directions from the **AutoDS** side (AutoDS → WHMCS is its “outbound”, WHMCS → AutoDS its “inbound”); this module labels them from the **WHMCS** side, so the same flows are “incoming” and “outgoing” here. Both namings are given below so nothing is misconfigured.

### Incoming — AutoDS → WHMCS usage push (brief §9.16a, §9.17a)

- AutoDS POSTs per-service/per-customer usage every N minutes (default **5**, changeable in Settings, 1–60 — the interval is set on the addon **Webhooks** page and must match the AutoDS-side setting) to the receiver URL — copy it from the Webhooks page:
  `{whmcs_url}/modules/addons/autods_addon/webhook.php`
- **Signing — exactly like the existing WHMCS API** (`whmcs_verify.py`, `lib/AutodsClient.php`): headers `X-AutoDS-Timestamp`, `X-AutoDS-Nonce`, `X-AutoDS-Signature` (lowercase hex HMAC-SHA256); signature = `HMAC-SHA256(secret, "POST|<path>|<timestamp>|<nonce>|<sha256(body)>")` where `<path>` is the request path (e.g. `/modules/addons/autods_addon/webhook.php`, no query string). Timestamp within ±300 s, nonce ≥ 16 chars and never seen in the last 10 minutes (replay rejected), optional `Idempotency-Key` (same key + same body returns the original 200; same key + different body is a 409). The secret is the module API secret from module settings (autods_api_secret).
- **Fail closed:** any verification failure rejects the payload (401/403/409) and stores nothing; the failure is logged under category `webhook` as an error. Incoming pushes can be disabled altogether on the Webhooks page (then the endpoint answers 503).
- **Accepted payload (JSON body):**
  ```
  {
    "service_public_id": "ADS-SRV-2026-000001",   // or whmcs_service_id
    "whmcs_service_id": 123,                       // at least one id is required
    "whmcs_client_id": 45,
    "bytes_total": 123456789,      // REQUIRED, bytes used in this window
    "bytes_in": 60000000,          // optional
    "bytes_out": 63456789,         // optional
    "window_start": "2026-11-30T15:55:00Z",
    "window_end": "2026-11-30T16:00:00Z",
    "period_start": "2026-11-01",  // optional, billing period
    "period_end": "2026-12-01"
  }
  ```
  Accepted usage is stored as a usage record (`mod_autods_traffic_records`, kind `usage`, GB = bytes / 1024³) and the service record's `last_usage_gb` / `last_usage_at` are updated. Success responses are `200 {"ok": true, "service_public_id", "whmcs_service_id", "usage_gb", "window_end"}`.

### Outgoing — WHMCS → AutoDS event push (brief §9.17b)

- On these WHMCS events the module POSTs to the AutoDS inbound endpoint `POST /api/v1/webhooks/inbound` (full URL configured on the addon **Webhooks** page; empty = derived from the AutoDS API base URL in module settings as `{base_url}/api/v1/webhooks/inbound`):
  `service_purchased` (AfterModuleCreate), `service_cancelled` (AfterModuleTerminate), `service_suspended` (AfterModuleSuspend), `client_updated` (ClientEdit).
- **Signing — same scheme as the existing WHMCS API signing:** `X-AutoDS-Timestamp` / `X-AutoDS-Nonce` / `X-AutoDS-Signature` over `POST|<path>|<timestamp>|<nonce>|<sha256(body)>`, plus an `Idempotency-Key`. The secret is the module API secret from module settings (autods_api_secret), unless the admin sets an override on the Webhooks page (empty = use the module API secret).
- **Settings (addon Webhooks page):** overall enable/disable (default off), endpoint URL, secret override, per-event enable toggles, and a **test-send** button (sends `webhook.test`).
- **Delivery:** up to 3 attempts with 1 s / 2 s backoff. A failed send never breaks the hook that triggered it.
- **Event payload (JSON body):**
  ```
  {
    "event": "service_purchased",
    "sent_at": "2026-11-30T16:10:00+00:00",
    "whmcs_service_id": 123,
    "whmcs_client_id": 45,
    "service_public_id": "ADS-SRV-2026-000001",
    "data": { ...event-specific fields... }
  }
  ```

### Delivery log (both directions)

Every delivery — incoming and outgoing — is recorded in `mod_autods_webhook_deliveries` (direction, event, target/source, status, attempts, timestamp) and as a categorized log row (category `webhook`). The Webhooks page shows the delivery log with a direction filter; the Logs page shows the same events under the `webhook` category chip.

## SSO / iframe UI

The beautiful UI is the AutoDS panel itself, embedded in an iframe. The
WHMCS-side wrapper is styled to match it (magenta → violet gradient bar,
rounded glass card).

- **Client area:** the service overview tab is replaced by
  `templates/panel.tpl` — an iframe of `{panel_url}/#/services?sso=<token>`
  with an "open in a new tab" link using the same signed URL. If no panel
  URL can be resolved, the legacy native usage table
  (`templates/overview.tpl`) is used instead.
- **Admin area:** the addon page `action=panel` (with `&serviceid=N`)
  embeds the same panel for staff; without a service id it shows a small
  service-ID picker.
- **Native SSO button (admin only):** the module implements
  `autods_traffic_AdminSingleSignOn` («ورود به AutoDS به‌عنوان ادمین»).
  It redirects to the signed panel URL. If no signed URL can be built
  (panel URL / secret missing), it falls back to the plain panel URL
  (login page) and logs the reason. There is deliberately NO client
  `ServiceSingleSignOn` (owner order 2026-12-08, 1.1.6): the customer
  panel is iframe-only and the customer must never see the panel
  address, so WHMCS renders no "login to AutoDS" button for clients.

### SSO token contract

Agreed with the AutoDS backend (verify endpoint
`POST /api/v1/whmcs/sso`):

```
token = base64url(JSON {cid, sid, exp}) "." lowercase-hex HMAC-SHA256(secret, payload_base64url)
```

| Field | Meaning |
|---|---|
| `cid` | WHMCS client id (`0` = admin session, no client bound) |
| `sid` | WHMCS service id |
| `exp` | Unix timestamp, now + 300 seconds (5 minutes) |

- The secret is the module's API secret from module settings (autods_api_secret) —
  the **same secret** as the HMAC API auth (`AutodsClient`). It is used
  only as the HMAC key; it is never logged, never embedded in the page,
  and never sent except inside the token signature (which cannot be
  reversed to recover the secret).
- Iframe / redirect URL: `{panel_url}/#/services?sso=<token>` where
  `{panel_url}` is the addon config's Panel URL setting (see above).
- The token is minted server-side at page-render time, so its 5-minute
  lifetime only has to cover the redirect/iframe load, not the session —
  the backend opens the panel session after verifying the token.
- The admin SSO token uses `cid = 0`; the backend treats `cid = 0` as an
  admin SSO at `POST /api/v1/whmcs/sso`.

### API authentication (HMAC)

Every API request carries:

- `X-API-Key` — the API key id (`ak_…`), set in module settings (`autods_api_key_id`); the backend looks the HMAC secret up by this id. The server username is NOT the key id.
- `X-AutoDS-Timestamp` — seconds since epoch
- `X-AutoDS-Nonce` — 32 hex chars, unique per request
- `X-AutoDS-Signature` — `HMAC-SHA256(secret, METHOD|path|timestamp|nonce|sha256(body))`
- `Idempotency-Key` — deterministic per action + service (+ payload hash)

Body is always JSON over TLS (certificate verified). Secrets are never
part of the body or the URL. All log output goes through `lib/Redact.php`
(emails, long digit runs, passwords, tokens and national IDs are masked).

## Layout

| Layer | Files | Responsibility |
|---|---|---|
| Controller | `autods_traffic.php` | WHMCS entry points: lifecycle handlers, `ConfigOptions`, `TestConnection`, `ClientArea` (iframe), SSO functions, admin/client buttons |
| Model | `lib/AutodsClient.php` | HTTP only: HMAC signing, TLS verified, idempotency keys |
| Model | `lib/Mapper.php` | WHMCS `$params` → AutoDS payload (create is identity-only) |
| Model | `lib/Outbox.php` | Durable local queue (`mod_autods_outbox`) + flush with backoff |
| Model | `lib/Redact.php` | Masking for logs / errors / UI |
| Model | `lib/SsoToken.php` | SSO token minting + panel-URL resolution |
| Model | `lib/ServiceRecords.php` | Service records (`mod_autods_service_records`, ADS-SRV-YYYY-NNNNNN) |
| Model | `lib/ModuleLog.php` | Categorized module logs (`mod_autods_logs`) |
| Model | `lib/ModuleSettings.php` | WHMCS system currency (read-only), VAT, webhook settings (`mod_autods_settings`) |
| Model | `lib/Packages.php` | Traffic packages (`mod_autods_packages`) |
| Model | `lib/TrafficRecords.php` | Traffic records — API preferred, local fallback table |
| Model | `lib/ShapeCheck.php` | Shape check + apply (device check, mockable) |
| Model | `lib/WalletPurchase.php` | Wallet-only purchase with explicit confirmation |
| Model | `lib/StatusLabels.php` | Customer-facing statuses (fa-only) + usage ranges |
| Model | `lib/WebhookReceiver.php` | Incoming AutoDS → WHMCS usage webhooks (HMAC verify, fail closed) |
| Model | `lib/WebhookSender.php` | Outgoing WHMCS → AutoDS event webhooks (HMAC sign, retry) |
| Model | `lib/WebhookDeliveries.php` | Webhook delivery log, both directions |
| Hooks | `hooks.php` | React-only hooks: enqueue outbox events, daily cron flush |
| View | `templates/panel.tpl` | Client-area iframe wrapper (Smarty) |
| View | `templates/overview.tpl` | Native usage view: status pill, 7-range graph, usage + purchase logs |
| View | `templates/purchase.tpl` | Wallet-only traffic purchase (confirm step, VAT breakdown) |
| View | `templates/error.tpl` | Client-area error fallback |
| Addon | `modules/addons/autods_addon/` | Admin addon: queue viewer, service records, packages, categorized logs, webhooks, admin iframe panel page, help, about |
| Endpoint | `modules/addons/autods_addon/webhook.php` | Incoming usage webhook receiver (AutoDS → WHMCS) |

## Requirements

- WHMCS 8.x (server module API v1.1).
- PHP with the cURL extension.
- A reachable AutoDS instance (API + panel) and the module API secret + API key id (`autods_api_secret` / `autods_api_key_id`).
- The AutoDS backend must accept the identity-only create payload and
  must implement `POST /api/v1/whmcs/sso` per the token contract above.

## Files

- `modules/servers/autods_traffic/autods_traffic.php` — the module.
- `modules/servers/autods_traffic/hooks.php` — hooks (outbox enqueue + cron flush).
- `modules/servers/autods_traffic/lib/AutodsClient.php` — API client.
- `modules/servers/autods_traffic/lib/Mapper.php` — payload mapping.
- `modules/servers/autods_traffic/lib/Outbox.php` — local queue.
- `modules/servers/autods_traffic/lib/Redact.php` — log masking.
- `modules/servers/autods_traffic/lib/SsoToken.php` — SSO tokens.
- `modules/servers/autods_traffic/templates/panel.tpl` — client iframe.
- `modules/servers/autods_traffic/templates/overview.tpl` — native usage view (status, 7-range graph, usage + purchase logs).
- `modules/servers/autods_traffic/templates/purchase.tpl` — wallet-only purchase flow.
- `modules/servers/autods_traffic/lib/ServiceRecords.php` — service records.
- `modules/servers/autods_traffic/lib/ModuleLog.php` — categorized logs.
- `modules/servers/autods_traffic/lib/ModuleSettings.php` — WHMCS system currency (read-only) / VAT / webhook settings.
- `modules/servers/autods_traffic/lib/Packages.php` — traffic packages.
- `modules/servers/autods_traffic/lib/TrafficRecords.php` — traffic records.
- `modules/servers/autods_traffic/lib/ShapeCheck.php` — Shape check + apply.
- `modules/servers/autods_traffic/lib/WalletPurchase.php` — wallet-only purchase.
- `modules/servers/autods_traffic/lib/StatusLabels.php` — statuses + ranges.
- `modules/servers/autods_traffic/lib/WebhookReceiver.php` — incoming webhooks.
- `modules/servers/autods_traffic/lib/WebhookSender.php` — outgoing webhooks.
- `modules/servers/autods_traffic/lib/WebhookDeliveries.php` — webhook delivery log.
- `modules/addons/autods_addon/webhook.php` — incoming webhook endpoint.
- `modules/addons/autods_addon/templates/services.php` — service records admin page.
- `modules/addons/autods_addon/templates/packages.php` — packages / VAT / expiry-policy admin page.
- `modules/addons/autods_addon/templates/logs.php` — categorized log viewer.
- `modules/addons/autods_addon/templates/webhooks.php` — webhook settings, both directions + delivery log.
- `modules/addons/autods_addon/templates/nav.php` — addon navigation.
- `modules/servers/autods_traffic/templates/error.tpl` — error fallback.
- `modules/addons/autods_addon/autods_addon.php` — admin addon.
- `modules/addons/autods_addon/templates/queue.php` — outbox viewer.
- `modules/addons/autods_addon/templates/panel.php` — admin iframe.
- `modules/addons/autods_addon/templates/help.php` — admin help.
- `modules/addons/autods_addon/templates/about.php` — about.

## Changes vs the former backend import source

This copy was originally built from `whmcs-module/` (the backend's
import source) with these deliberate changes. Since the 2026-12-01
dedup (GAP 3), the stale PHP tree under `whmcs-module/modules/` was
removed and this directory is the single source of truth for the WHMCS
module — `whmcs-module/` now holds only the Python `api_security/`
package Django imports, plus its tests:

1. **Identity-only create** — `lib/Mapper.php`: the `create` payload now
   carries only `whmcs_service_id`, `whmcs_client_id` and
   `customer.display_name` (owner rule, 2026-11-29). `sync` still sends
   the full payload (explicit admin action).
2. **SSO / iframe UI (new)** — `lib/SsoToken.php`,
   `templates/panel.tpl`, `templates/panel.php` (addon), the
   `AdminSingleSignOn` function and the
   iframe-first `ClientArea` in `autods_traffic.php`, plus the
   Panel URL addon field (the product ConfigOption was removed in 1.1.4).
3. **Bug fix** — `lib/AutodsClient.php`: the import source calls
   `AutodsClient::idempotencyKey()` but never defines it (fatal error on
   every module action). The method is defined here with the same
   algorithm as `AutodsOutbox::keyFor()`; keep the two in sync.
4. **Help text** — `templates/help.php`: documents the identifier-only
   rule and SSO; one garbled bullet in the source (" wpływ امنیتی") was
   corrected to "نکته امنیتی".
6. **Round 1.1.0 (2026-11-30)** — service records, Shape check/apply, packages + VAT + currency, wallet-only purchase with confirmation, native 5-range usage view, categorized logs incl. `webhook`, and webhooks in both directions (incoming receiver + outgoing event pushes). These were implemented in the import source (`whmcs-module/`) first and mirrored into this distributable, so the two trees now agree on all of the above (the pre-existing SSO/panel differences in items 2–5 still apply: the import source has no iframe/SSO UI).
5. **Bug fix** — `autods_addon.php`: the import source's `activate()`
   required `__DIR__ . "/../servers/..."`, which resolves to the
   nonexistent `modules/addons/servers/` (activation would fatal). Fixed
   to `"/../../servers/..."` (`modules/servers/`).

## Troubleshooting

| Symptom | Likely cause / fix |
|---|---|
| `Test Connection` fails | Wrong hostname/port/secret, or AutoDS unreachable from the WHMCS server. Check the server record; `GET /whmcs/ping` must answer. |
| Client area shows the old usage table instead of the panel | No Panel URL resolved: set the addon's **Panel URL** (or make sure the server record has a hostname). |
| Iframe is blank / refuses to load | Panel URL wrong or unreachable from the client's browser; or the AutoDS panel sends `X-Frame-Options: DENY` / a CSP `frame-ancestors` that excludes the WHMCS origin — the panel must allow framing from WHMCS. Check the "open in a new tab" link: if that works, it is a framing policy issue. |
| SSO redirect lands on the panel login page | Token expired (>5 min between render and load — reload the page) or the backend rejected it (wrong secret, or `POST /api/v1/whmcs/sso` not implemented / mismatched contract). Check the module log (`Utilities → Logs → Module Log`, redacted). |
| Panel loads but shows the wrong service / no service | The panel URL in the module does not match the panel domain in AutoDS Settings → Site — set both to the same value (see "Panel domain" above). |
| Actions fail with "AutoDS action failed" | See the outbox in the addon (Queue tab): the event is queued and retried by the daily cron; use «تلاش دوبارهٔ صف» on the service to retry now. |
| Queue rows stuck in `dead` | 6 attempts exhausted (exponential backoff 1–30 min). Fix the underlying cause, then use «تلاش دوبارهٔ صف» to revive them. |
| `Call to undefined method AutodsClient::idempotencyKey()` | You are running the old import-source copy, not this distributable — copy `modules/` from this package. |

## Honest caveat — not tested against a real WHMCS

This module was **not** tested against a real WHMCS installation: there
is no WHMCS in the VM. Function names, signatures and return contracts
follow the official WHMCS provisioning-module documentation (including
`AdminSingleSignOn` returning
`["redirectTo" => $url]`), and every PHP file was balance-checked, but the install flow, the iframe rendering inside a real
WHMCS theme, and the SSO handshake against the live AutoDS backend still
need a first run on a real WHMCS before production use. The PHP lint
status: `php -l` was unavailable in the VM (no PHP binary), so every PHP
file was verified with a manual brace/paren/bracket balance check instead

## Updates

### 2026-12-08 Real Shape check/apply over SSH, shell output visible to the admin (1.1.8)
- **Backend now runs a real Shape check/apply on the router (AutoDS repo):** `POST /whmcs/services/<id>/shape-check` SSHes to the service's router device and runs the read-only check shell (`show run interface …`), then looks for the policy line in the running-config; `POST /whmcs/services/<id>/shape-apply` SSHes the apply shell (the same command set as the provision shell — show run / conf t / interface / service-policy `<direction>` `<n>`m / end / copy run st / show run). Both return the full shell output (`output` + `execution_id`) and write an ActionLog row. HTTP 501 now means only that no router device is assigned to the service or no SSH credentials are stored for it — the message names the missing piece. An SSH failure is a 503 with the error attached, never a fake success.
- **The admin sees the shell (module):** `AutodsShape::checkAndApply` logs the full shell output in the module log (`shape` category, `detail_json`) and appends a summary of the output to the returned message — so the save notice («رکورد سرویس ذخیره شد. — Shape: …») and the «بررسی و اعمال Shape» button (now `success (…message…)`, so the output is shown instead of a bare `success`) both show what ran on the device.

### 2026-12-08 Service interface back to free text (1.1.7)
- **Service interface is a text input again, in both places:** owner correction (2026-12-08 ~12:50) — the admin types the interface on the device, it is not a dropdown. The 1.1.6 interface `<select>` (optgroups per device, ifname + ifIndex) is removed from the admin service page (`AdminServicesTabFields`, `modulefields[0]` — index unchanged, so the save handler and provision keep working) and from the addon Services tab edit form (`name="interface_name"` is now a plain text input). Router device stays a dropdown from the live device list in both places; Interface type stays a select (port-channel/vlan/ethernet) — a separate field. The panel already had the interface as a text input in both its forms, so no panel change was needed.

### 2026-12-08 Router/interface dropdowns, iframe-only customer panel, create quota (1.1.6)
- **Admin service page — Router device and Service interface are dropdowns now:** `AdminServicesTabFields` renders both from the live panel device list (`GET /whmcs/devices` via `AutodsPanelLists::devices`, cached 1h) — the same source and option values as the addon Services tab edit form. Router option values are device names (what the backend provision endpoint stores in `router_device`); labels add `mgmt_ip`. Interface options are grouped per device (optgroups, ifname + ifIndex). A stored value no longer in the list is kept as a `(ذخیره‌شده)` option so saving never wipes it. Only when the panel has never returned a device list do the two fields fall back to text inputs. The save handler is unchanged (same `modulefields[0]`/`[1]` indices) and provision keeps working with the picked values.
- **Customer panel is iframe-only — no "open in new tab", no customer SSO button:** the «باز کردن در تب جدید» button and its note are removed from `templates/panel.tpl`, and the customer `ServiceSingleSignOn` function + its `ServiceSingleSignOnLabel` are removed — WHMCS no longer renders a «ورود به AutoDS» button for clients, so the customer never sees the panel address. The iframe still gets its signed SSO token server-side at render. Admin SSO (`AdminSingleSignOn`) is unchanged.
- **Create payload now carries the Monthly Quota (GB):** `create` sends `provisioning: {monthly_quota_gb}` — the configured product quota, the same key `_sync` reads. Without it the backend created the service with a 1-byte placeholder quota (0 GB); the backend change to apply the create payload's quota is separate (AutoDS repo).
- **Panel framing (AutoDS repo, same day):** the panel's nginx `X-Frame-Options: DENY` blocked the WHMCS client-area iframe entirely (blank panel). It is replaced by CSP `frame-ancestors 'self' + the WHMCS origin`, configured via the installer's new `--frame-ancestors` flag (persisted in `.env` as `AUTODS_FRAME_ANCESTORS`).

### 2026-12-08 Service-page fields, customer contact, no date of birth (1.1.5)
- **Admin service page — per-service fields are editable now:** `AdminServicesTabFields` returned plain strings, which WHMCS renders as info-only rows, so the admin service page (`admin/clientsservices.php`) showed Service interface, Router device, Shape, IP range, Interface type, iLO IP, Server model, RAM, Disk and CPU as read-only "-" rows with nowhere to type. The 10 fields are now HTML inputs (`modulefields[0]`–`[10]`, WHMCS documented contract) and `AdminServicesTabFieldsSave` reads them back and stores them in `mod_autods_service_records`. The «راه اندازی سرویس» button then sends the entered values to `POST /whmcs/services/<id>/provision` and, on success, the local record status flips from `activating` to `active`. Hardware fields (server model, CPU, RAM, disk, iLO IP) are stored in WHMCS only — the panel provision endpoint does not accept them (backend change needed to store them in the panel).
- **Customer contact in the create payload:** `create` now sends `customer: {display_name, email, mobile}` (was display name only). Note: the backend `_customer_for` currently ignores email/mobile — a backend change is needed before they show in the panel.
- **Date of birth is never sent:** verified — no `dob`/`birth` key exists anywhere in the module (Mapper picks exact keys only; hooks send firstname/lastname/email only). The backend `birth_date` is optional and only set from the panel's own customer form.
- **Monthly quota 0 — cause found (not fixed here, needs a backend change):** `create` is identifier-only by design, so the backend creates the service with a 1-byte quota placeholder (`monthly_quota_bytes=1`, `package="unassigned"`), which displays as 0 GB. The product's default quota only arrives via `change_package` (fires only when the admin changes the package) — and «همگام‌سازی» cannot deliver it either: the backend `_sync` reads top-level `next_due_date`/`whmcs_status`/`billing_cycle` while the module nests them under `service`, and it never touches `provisioning.monthly_quota_gb` at all. Fix belongs in the AutoDS backend (`_sync` should apply `provisioning.monthly_quota_gb` and read the `service` block).

### 2026-12-07 Restructure (1.1.4)
- **Product settings — only Monthly Quota (GB):** the 9 dead product options (Physical Interface, VLAN ID, IP Range, NfSen Source, Server Model, CPU Cores, RAM, Disk, iLO IP) and the Panel URL option were removed from `ConfigOptions()`; the backend never read them. The product group is WHMCS's own native product group — the module adds no group field. The Panel URL lives only in the addon config (`panel_url`).
- **Service-group sync (WHMCS is the source of truth):** when a service is created/provisioned or synced, the panel's `service_group` is derived from the WHMCS product's group (`tblproducts.gid` → `tblproductgroups.name`) and kept in sync; the Services tab shows the WHMCS group read-only. Backend change: `POST /whmcs/services/<id>/service-group` accepts `service_group_name` (get-or-create by name).
- **Per-service fields (10 attributes):** iLO IP, server model, server RAM, server storage and server CPU join the existing Shape/IP/interface fields — new columns in `mod_autods_service_records` (self-healing ALTER), allowlist + admin services-tab save + Services-tab edit form + WHMCS custom-field mapping (`FieldMap`). `vlan_id` and `nfsen_source` dropped from field mapping.
- **Currency — WHMCS system currency:** the module's تومان/ریال picker is gone; package prices follow the WHMCS default currency. The shape-check crash is fixed (non-501 errors no longer fatal the admin button page); `GET /whmcs/module/settings` is no longer called; the outbox flush limit is 50; the hook loader is also called on activation.
- **Packages:** expiry policy per package — "until end of service period" or "no expiry" (form control added; previously the form never sent it, so every package got "period"). The admin **Finance** tab shows purchased traffic per service and per customer, with expired purchases excluded and marked; the 30-day column now honestly shows the last usage update time. Purchase records are also stored on the panel (`POST /whmcs/traffic/records`, `expires_at` included); NULL expiry displays as «نامشخص» everywhere.
- **Usage ranges — SEVEN:** hourly (true 1-hour window), 6h, daily, 2d, 1m, 3m, 6m, 1y — the backend `service_usage_points()` gained `hourly`/`6m`/`1y`; the module no longer aliases "hourly" to 6h.
- **Appearance (1.1.4):** full Persian UI (status pill, basis label, button labels, SSO labels, all addon templates); no theme flash (synchronous theme-init before first paint; dead cookie read removed); tabs are full-page navigation — only the active tab is rendered, so About/Help content no longer sits in the DOM on every tab; the stray Queue button under the tab bar is gone; the sync-interval dropdown (unrequested, second source of truth) is removed — the Webhooks-page input is the single source of truth. Version 1.1.4 in both `version.json` files, `about.php` fallback and addon config.
- **API info from module settings (1.1.4):** all API info (base URL, HMAC secret, key id, timeout) is read centrally from the module settings (`ModuleSettings::apiConnection()`) — never hardcoded, never from product config options. The provisioning module reads settings first and only falls back per-field to the WHMCS server record for legacy installs that never filled the settings; the SSO panel URL/secret are settings-first the same way. **Live defect fixed:** the API key id was passed as the 7th positional argument (the `int $timeoutSeconds` slot) at all three `new AutodsClient` sites and fataled service creation with "Argument #7 ($timeoutSeconds) must be of type int, string given" — the timeout is now the settings timeout (5–120s, default 30) and the key id goes in its own 8th slot; the constructor also accepts a numeric string defensively and falls back to 30s.
- **Connection test in the settings tab (1.1.4):** the tab is renamed «تنظیمات و تست اتصال»; opening it runs a real `GET /whmcs/ping` with the configured API key (10s cap) and shows «متصل شد» with service/version/latency or «متصل نشد» with the actual error — never a fake success; a «تست دوباره» button re-runs it.

### 2026-12-01 WHMCS module ↔ backend endpoint-mismatch fixes
- Lifecycle actions now call the backend's hyphenated routes (`change-package`, `reset-quota`, `dry-run`): `AutodsClient::apiActionPath()` maps the WHMCS underscore action names to the route segments in one shared place, used by both `autods_traffic_run_action()` and the outbox flush. The idempotency key is still computed from the original underscore action name, so retry semantics are unchanged. Single-word actions (`create`, `suspend`, `unsuspend`, `terminate`, `renew`, `sync`) are identical on both sides.
- New backend endpoints the module already called: `GET /whmcs/ping` (Test Connection, HMAC-verified, returns `{"status": "ok", "service": "autods", "version": "3.0.0"}`), `POST /whmcs/services/<id>/shape-apply` (same result shape as shape-check, mock-safe), `GET /whmcs/services/<id>/traffic-records` (`?limit=`, optional `?kind=`, returns `{"records": [...]}`).
- `POST /whmcs/services/<id>/shape-check` now accepts the module's HMAC auth and its `{bandwidth_mbps, type}` fields (plus the panel's `{policy, direction}` for the admin session) and resolves the service by WHMCS service id for module callers — before, the module's check failed auth + fields and silently fell back to its mock, so shape-apply was never reached.
- HMAC GETs with a query string are now verified against the full path+query (the module signs path+query): this fixes `GET /whmcs/services/<id>/traffic-records?limit=…` and the client-area `…/usage?range=…` call. The usage view also resolves a numeric id that matches nothing by WHMCS service id as a fallback, so the module's usage calls (which send the WHMCS id) no longer 404.

### 2026-11-30 WHMCS module round (1.1.0)
- Service records (`mod_autods_service_records`, `ADS-SRV-YYYY-NNNNNN`), admin-fillable fields, Shape check + apply (`POST /whmcs/services/<id>/shape-check` / `shape-apply`; the mockable device check is now only the fallback when the backend is unreachable), packages + 10% VAT + admin-chosen currency (تومان/ریال, no default), wallet-only purchase with explicit confirmation and exact top-up message, native client view with 5-range usage graph + usage/purchase logs + fa/en status, Shape never rendered client-side (grep-verified).
- Categorized logs (purchases, usage, shape, wallet, actions, errors, webhook) in the addon Logs page, AutoDS glass design.
- Customer-visibility toggles (show usage graph / usage log / purchase log, defaults ON) in the addon settings; when OFF the section is absent from the client page and its data is not sent (flags read from `GET /whmcs/module/settings`, local settings fallback).
- Webhooks both directions: incoming AutoDS → WHMCS usage push receiver (`modules/addons/autods_addon/webhook.php`, HMAC verified exactly like the WHMCS API, fail closed, 5-min default interval changeable 1–60) and outgoing WHMCS → AutoDS event pushes (`POST /api/v1/webhooks/inbound`: service_purchased / service_cancelled / service_suspended / client_updated, HMAC-signed, 3 attempts, per-event toggles, test send), with a delivery log for both directions.
- Still not tested against a real WHMCS (none in the VM); PHP files balance-checked only (no PHP binary in the VM, so `php -l` was not run).

### 2026-11-30 combined round (backend)
- No WHMCS-facing endpoint contract changed: the module only calls
  `/whmcs/*` (create/suspend/unsuspend/terminate/change-package/renew/
  sync/reset-quota/dry-run/sso/usage), and none of those routes, fields
  or HMAC signing changed in this round.
- New service field `origin` (`whmcs` | `manual`): services created
  through WHMCS keep `origin: "whmcs"` (the field defaults to `whmcs`;
  `manual` is only set by the panel's admin service-create endpoint).
  The module does not need to send or read it.
- New backend systems in this round (roles, stored languages, Telegram/
  SMS/webhook/social-login/captcha settings, per-admin theme preferences,
  connected accounts, sent-notification log, activity history, shell
  templates per device model/action, policy scopes) are panel-only and do
  not affect the WHMCS module.
- Still not tested against a real WHMCS (none in the VM); PHP files
  balance-checked only (no PHP binary in the VM, so `php -l` was not run).

New versions of this module are published with AutoDS releases.
