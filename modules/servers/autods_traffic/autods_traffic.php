<?php
/**
 * AutoDS traffic provisioning module for WHMCS 8.13.1.
 *
 * Function names, signatures and return contracts follow the official WHMCS
 * provisioning module documentation and are verified against the sources listed
 * in vendor/whmcs-reference/SOURCES.md (see docs/05-whmcs-integration.md §3).
 *
 * Rules enforced here:
 *  - "success" is returned only after AutoDS confirms the action.
 *  - On failure an error message string is returned (shown to staff); the
 *    message never contains secrets or customer personal data (lib/Redact.php).
 *  - Every request carries an Idempotency-Key so no action can run twice.
 *  - If AutoDS is unreachable the action fails AND the event is queued in the
 *    local outbox (lib/Outbox.php) for later flush by the daily cron hook.
 *  - Service records (lib/ServiceRecords.php): every bought service gets an
 *    ADS-SRV-YYYY-NNNNNN id in mod_autods_service_records; the admin fills
 *    Shape / IP address / interface / interface mode / iLO IP / server
 *    model / RAM / hard / CPU there (or maps them from WHMCS custom fields
 *    in the field-mapping settings). Shape is checked on the device and
 *    applied when missing (lib/ShapeCheck.php) and is NEVER shown to
 *    clients. Traffic purchases are wallet-only with an explicit
 *    confirmation (lib/WalletPurchase.php); packages and 10% VAT live in
 *    lib/Packages.php, priced in the WHMCS system currency.
 *  - CREATE IS IDENTIFIER-ONLY (owner rule, 2026-11-29): CreateAccount sends
 *    only whmcs_service_id, whmcs_client_id and the customer contact block
 *    (display name, email, mobile — email/mobile added by owner order
 *    2026-12-08). No quota and no per-service details at create time — the
 *    backend creates the service with a 1-byte placeholder quota and the
 *    admin sets the real quota in the panel (or it arrives via
 *    ChangePackage / "Sync now", which send the product's Monthly Quota).
 *    The per-service fields are filled later on the admin service page,
 *    in the addon Services tab or via field mapping (see lib/Mapper.php).
 *    Date of birth is never sent (owner order 2026-12-08). The product
 *    group is WHMCS's own native product group; the panel's service group
 *    is kept in sync with it (WHMCS wins) — see lib/PanelLists.php.
 *  - SSO / IFRAME UI: the client area embeds the AutoDS panel in an iframe
 *    (templates/panel.tpl) with a signed 5-minute token (lib/SsoToken.php);
 *    the native WHMCS SSO buttons redirect to the same signed panel URL.
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

require_once __DIR__ . "/lib/AutodsClient.php";
require_once __DIR__ . "/lib/Outbox.php";
require_once __DIR__ . "/lib/Mapper.php";
require_once __DIR__ . "/lib/Redact.php";
require_once __DIR__ . "/lib/ServiceRecords.php";
require_once __DIR__ . "/lib/PanelLists.php";
require_once __DIR__ . "/lib/ModuleLog.php";
require_once __DIR__ . "/lib/ModuleSettings.php";
require_once __DIR__ . "/lib/Packages.php";
require_once __DIR__ . "/lib/TrafficRecords.php";
require_once __DIR__ . "/lib/ShapeCheck.php";
require_once __DIR__ . "/lib/WalletPurchase.php";
require_once __DIR__ . "/lib/StatusLabels.php";
require_once __DIR__ . "/lib/SsoToken.php";

/**
 * Module meta data (verified contract, docs/05 §3.1).
 */
function autods_traffic_MetaData()
{
    return [
        "DisplayName" => "AutoDS Traffic",
        "APIVersion" => "1.1",
        "RequiresServer" => true,
        "DefaultNonSSLPort" => 80,
        "DefaultSSLPort" => 443,
        // Owner order 2026-12-08: NO customer single sign-on. The panel is
        // iframe-only inside the WHMCS client area — the customer must
        // never see the panel address, so WHMCS must not render the
        // "login to AutoDS" button. (Admin SSO stays: admins may open
        // the panel directly.)
        "AdminSingleSignOnLabel" => "ورود به AutoDS به‌عنوان ادمین",
    ];
}

/**
 * Product configuration options.
 *
 * Restructure 1.1.4 (user decision, 2026-12-07): the module settings of a
 * product contain ONLY the default monthly traffic quota. The product
 * GROUP is WHMCS's own native product group (the dropdown on the product
 * edit page, tblproducts.gid) — the module adds no group field, and the
 * panel's service group is kept in sync with it (WHMCS wins). The
 * per-service fields (Shape, IP Address, Interface, Interface Mode, iLO
 * IP, Server Model, Server Ram, Server Hard, Server CPU) are NOT product
 * options: they are separate for every purchased service, filled by the
 * admin in the addon Services tab (or mapped from WHMCS custom fields
 * in the field-mapping settings).
 *
 * Removed in 1.1.4 (were product options in <= 1.1.3, all dead — the
 * backend never read them): Panel URL, NfSen Source, IP Range, Physical
 * Interface, VLAN ID, Server Model, CPU Cores, RAM (GB), Disk (GB),
 * iLO IP. Monthly Quota stays FIRST so configoption1 references
 * (Mapper change_package, CreateAccount package fallback) are unchanged.
 */
function autods_traffic_ConfigOptions()
{
    return [
        "سهمیه ماهانه ترافیک (GB)" => [
            "Type" => "text",
            "Size" => "10",
            "Default" => "100",
            "Description" => "سهمیه ترافیک ماهانه محصول به گیگابایت — پیش‌فرض هر سرویس؛ برای هر سرویس خریداری‌شده در تب سرویس‌های ادان جداگانه مدیریت می‌شود",
        ],
    ];
}

/**
 * Build the AutoDS client from $params (server credentials come from the
 * WHMCS server record; the API secret is stored server-side only).
 * The API key id (X-API-Key) comes from module settings
 * (autods_api_key_id), not from $params — the server username is not
 * the key id.
 */
function autods_traffic_client(array $params): \AutodsClient
{
    // API info comes from the MODULE SETTINGS (restructure 1.1.4,
    // ModuleSettings::apiConnection() — base URL, secret, key id,
    // timeout), centrally: the admin enters them once in the addon
    // settings tab and the whole module uses them. The WHMCS server
    // record ($params) is only a per-field FALLBACK for legacy
    // installs that only ever filled the server record: if the
    // settings base URL is empty, scheme/host/port/secret come from
    // the server record instead; if the settings secret is empty, the
    // server password is used. The key id has no server-record
    // equivalent — when it is empty the client fails closed with a
    // clear "not configured" message on first call.
    //
    // Live defect 2026-12-07: the key id used to be passed as the 7th
    // positional argument (the INT $timeoutSeconds slot) and fataled
    // service creation with "Argument #7 ($timeoutSeconds) must be of
    // type int, string given". Timeout is now the settings timeout
    // (7th arg, int) and the key id goes in its own 8th slot.
    $conn = AutodsModuleSettings::apiConnection();
    $secret = $conn["secret"] !== ""
        ? $conn["secret"] : ($params["serverpassword"] ?? "");
    if ($conn["base_url"] !== "") {
        $parts = parse_url($conn["base_url"]);
        $scheme = strtolower((string)($parts["scheme"] ?? "https"));
        if ($scheme !== "http" && $scheme !== "https") {
            $scheme = "https";
        }
        $host = (string)($parts["host"] ?? "");
        $port = (int)($parts["port"] ?? ($scheme === "https" ? 443 : 80));
        $pathPrefix = trim((string)($parts["path"] ?? ""), "/");
    } else {
        $scheme = isset($params["serversecure"]) && $params["serversecure"] === "on" ? "https" : "http";
        $host = $params["serverhostname"] ?? "";
        $port = (int)($params["serverport"] ?? 443);
        $pathPrefix = $params["serveraccesshash"] ?? "";
    }
    return new AutodsClient(
        $scheme,
        $host,
        $port,
        $params["serverusername"] ?? "",  // legacy positional arg, unused by the client
        $secret,  // API secret (WHMCS field), never logged
        $pathPrefix,  // optional path prefix
        $conn["timeout"],  // timeout, seconds, from module settings
        $conn["key_id"]  // API key id (ak_…) from module settings
    );
}

/**
 * Shared runner: build payload from $params, call AutoDS with an idempotency
 * key derived from the WHMCS action + serviceid + nextduedate, and on failure
 * enqueue the event for the cron flush.
 *
 * @return string "success" or an error message
 */
function autods_traffic_run_action(string $action, array $params): string
{
    $serviceId = (int)($params["serviceid"] ?? 0);
    try {
        $payload = AutodsMapper::payloadFor($action, $params);
        $client = autods_traffic_client($params);
        // The idempotency key is computed from the ORIGINAL underscore
        // action name (retry semantics unchanged); only the URL segment
        // is mapped to the backend's hyphenated route.
        $idempotencyKey = AutodsClient::idempotencyKey($action, $serviceId, $payload);
        $client->call("POST", "/whmcs/" . AutodsClient::apiActionPath($action), $payload, $idempotencyKey);
        return "success";
    } catch (\Throwable $e) {
        // AutoDS unreachable or refused: queue for the cron flush and surface error
        try {
            AutodsOutbox::enqueue($action, $serviceId, AutodsMapper::payloadFor($action, $params));
        } catch (\Throwable $ignored) {
            // even the queue failed; still return the original error
        }
        logModuleCall("autods_traffic", $action, Redact::array($params), Redact::text($e->getMessage()));
        return "AutoDS action failed: " . Redact::text($e->getMessage());
    }
}

/**
 * CreateAccount is IDENTIFIER-ONLY (owner rule, 2026-11-29): only
 * whmcs_service_id, whmcs_client_id and the customer contact block
 * (display name, email, mobile — email/mobile added by owner order
 * 2026-12-08) are sent (see AutodsMapper::payloadFor "create"). No quota
 * and no per-service details are sent at create time — the admin
 * completes the service later in the addon Services tab (or the AutoDS
 * panel), and the quota arrives via ChangePackage / "Sync now".
 */
function autods_traffic_CreateAccount(array $params): string
{
    $result = autods_traffic_run_action("create", $params);
    if ($result === "success") {
        // Brief §9.1: the service record (ADS-SRV-YYYY-NNNNNN) is created
        // in the SEPARATE mod_autods_service_records table as soon as the
        // customer buys the service; the admin fills the rest in later.
        try {
            $record = AutodsServiceRecords::createForService(
                (int)($params["serviceid"] ?? 0),
                (int)($params["userid"] ?? 0),
                (string)($params["domain"] ?? $params["configoption1"] ?? "")
            );
            AutodsModuleLog::log("actions",
                "Service record created: " . ($record ? $record->autods_service_id : "?"),
                (int)($params["serviceid"] ?? 0), (int)($params["userid"] ?? 0));
            // Restructure 1.1.4 (G15): keep the panel's service group in
            // sync with the WHMCS product group (WHMCS wins). Best-effort
            // — a group-sync failure must never fail the creation.
            $groupNotice = AutodsPanelLists::syncGroupFromWhmcs((int)($params["serviceid"] ?? 0));
            if ($groupNotice !== "") {
                AutodsModuleLog::log("errors", "Service-group sync notice: " . $groupNotice,
                    (int)($params["serviceid"] ?? 0), (int)($params["userid"] ?? 0));
            }
        } catch (\Throwable $e) {
            AutodsModuleLog::log("errors", "Service record creation failed",
                (int)($params["serviceid"] ?? 0), (int)($params["userid"] ?? 0),
                ["error" => Redact::text($e->getMessage())]);
        }
    }
    return $result;
}

function autods_traffic_SuspendAccount(array $params): string
{
    return autods_traffic_run_action("suspend", $params);
}

function autods_traffic_UnsuspendAccount(array $params): string
{
    return autods_traffic_run_action("unsuspend", $params);
}

function autods_traffic_TerminateAccount(array $params): string
{
    // Terminate closes the public id and archives the service on AutoDS;
    // interface clean-up happens ONLY via an approved Command Template there.
    return autods_traffic_run_action("terminate", $params);
}

function autods_traffic_ChangePackage(array $params): string
{
    return autods_traffic_run_action("change_package", $params);
}

function autods_traffic_Renew(array $params): string
{
    return autods_traffic_run_action("renew", $params);
}

/**
 * Connection test for the WHMCS server page.
 */
function autods_traffic_TestConnection(array $params): array
{
    try {
        $client = autods_traffic_client($params);
        $client->call("GET", "/whmcs/ping");
        return ["success" => true, "error" => ""];
    } catch (\Throwable $e) {
        logModuleCall("autods_traffic", "TestConnection", Redact::array($params), Redact::text($e->getMessage()));
        return ["success" => false, "error" => Redact::text($e->getMessage())];
    }
}

/**
 * Admin custom buttons (verified contract). SyncService / ResetMonthlyQuota are
 * AutoDS-side operations surfaced as buttons; they call AutoDS endpoints that
 * perform the work and return module-contract strings.
 */
function autods_traffic_AdminCustomButtonArray(): array
{
    return [
        "همگام‌سازی" => "syncNow",
        "بازنشانی سهمیهٔ ماهانه" => "resetMonthlyQuota",
        "پیش‌نمایش آزمایشی" => "dryRunPreview",
        "تلاش دوبارهٔ صف" => "retryQueue",
        "بررسی و اعمال Shape" => "shapeCheckApply",
        "راه اندازی سرویس" => "provisionService",
    ];
}

function autods_traffic_syncNow(array $params): string
{
    $result = autods_traffic_run_action("sync", $params);
    if ($result === "success") {
        // Restructure 1.1.4 (G15): a manual sync re-syncs the group too —
        // if the product's WHMCS group changed, the panel follows.
        $groupNotice = AutodsPanelLists::syncGroupFromWhmcs((int)($params["serviceid"] ?? 0));
        if ($groupNotice !== "") {
            return "success (همگام‌سازی گروه: " . $groupNotice . ")";
        }
    }
    return $result;
}

function autods_traffic_resetMonthlyQuota(array $params): string
{
    return autods_traffic_run_action("reset_quota", $params);
}

function autods_traffic_dryRunPreview(array $params): string
{
    // dry run is executed at AutoDS with an approved template version; it only
    // enqueues the request here
    return autods_traffic_run_action("dry_run", $params);
}

function autods_traffic_retryQueue(array $params): string
{
    try {
        AutodsOutbox::retry((int)($params["serviceid"] ?? 0));
        AutodsOutbox::flushDue(autods_traffic_client($params));
        return "success";
    } catch (\Throwable $e) {
        return Redact::text($e->getMessage());
    }
}

/**
 * Admin button "Check & apply Shape" (brief §9.3): reads the Shape box
 * (shaped bandwidth + type input|output) from the service record, checks
 * whether the limit is configured on the device and applies it when not.
 */
function autods_traffic_shapeCheckApply(array $params): string
{
    $serviceId = (int)($params["serviceid"] ?? 0);
    $record = AutodsServiceRecords::getByWhmcsServiceId($serviceId);
    if (!$record || $record->shaped_bandwidth_mbps === null || (float)$record->shaped_bandwidth_mbps <= 0) {
        return "برای این سرویس محدودیت Shape ثبت نشده است — ابتدا در تب سرویس‌های ادان، فیلد Shape (پهنای باند + نوع ورودی|خروجی) را پر کنید.";
    }
    try {
        $client = autods_traffic_client($params);
    } catch (\Throwable $e) {
        $client = null;
    }
    // Restructure 1.1.4 (G2): checkAndApply THROWS AutodsApiException on
    // non-501 HTTP errors (404/401/429) — this caller previously had no
    // try/catch, so a transient API error fataled the admin button page.
    // A thrown error must surface as a plain message, never a fatal.
    try {
        $result = AutodsShape::checkAndApply(
            $client, $serviceId, (int)($params["userid"] ?? 0),
            (float)$record->shaped_bandwidth_mbps, (string)($record->shape_type ?? "")
        );
    } catch (\Throwable $e) {
        return "بررسی Shape ناموفق بود: " . Redact::text($e->getMessage());
    }
    // "unavailable" (backend HTTP 501 — no real device check) must
    // surface its message like "failed": returning "success" here
    // would tell WHMCS the Shape limit was applied when it was not.
    return $result["status"] === "failed" || $result["status"] === "invalid"
        || $result["status"] === "unavailable"
        ? $result["message"]
        : "success";
}

/**
 * Admin button «راه اندازی سرویس» (core spec, user 2026-12-01):
 * provision the service on its router. The admin fills the service
 * record (IP range, interface, router device, Shape) and saves, then
 * presses this button. The filled-in data is sent to the panel's
 * HMAC provision endpoint (POST /whmcs/services/<id>/provision),
 * which applies it to the panel service record and runs the Shape
 * shell on the router when a Shape is set (no shell when Shape is
 * 0/unset). Returns "success" or the AutoDS error message.
 */
function autods_traffic_provisionService(array $params): string
{
    $serviceId = (int)($params["serviceid"] ?? 0);
    $record = AutodsServiceRecords::getByWhmcsServiceId($serviceId);
    if (!$record) {
        return "برای این سرویس رکورد AutoDS وجود ندارد — اول رکورد سرویس را ذخیره کنید.";
    }
    try {
        $client = autods_traffic_client($params);
        $result = $client->call(
            "POST",
            "/whmcs/services/{$serviceId}/provision",
            [
                "interface_on_device" => (string)($record->interface_name ?? ""),
                "router_device" => (string)($record->router_device ?? ""),
                "shaped_bandwidth_mbps" => $record->shaped_bandwidth_mbps === null
                    ? null
                    : (float)$record->shaped_bandwidth_mbps,
                "ip_range" => (string)($record->ip_range ?? ""),
                "interface_type" => (string)($record->interface_type ?? ""),
            ],
            "provision-{$serviceId}"
        );
    } catch (\Throwable $e) {
        logModuleCall("autods_traffic", "provisionService", Redact::array($params), Redact::text($e->getMessage()));
        return Redact::text($e->getMessage());
    }
    if (!($result["provisioned"] ?? false)) {
        return "راه‌اندازی ناموفق بود — AutoDS سرویس را به‌عنوان راه‌اندازی‌شده علامت نزد.";
    }
    // The panel flips a pending service to active when it provisions it;
    // mirror that locally so the tab/addon stop showing "activating".
    // Best-effort only — the provision itself already succeeded.
    try {
        AutodsServiceRecords::setStatus($serviceId, "active");
    } catch (\Throwable $ignored) {
        // display status only
    }
    return ($result["shell_executed"] ?? false)
        ? "success"
        : "success (راه‌اندازی شد بدون اجرای شل — محدودیت Shape تنظیم نشده است)";
}

/**
 * Client area custom buttons (verified contract). Read-only reassurance actions.
 */
function autods_traffic_ClientAreaCustomButtonArray(): array
{
    return [
        "به‌روزرسانی مصرف" => "clientRefreshUsage",
    ];
}

function autods_traffic_clientRefreshUsage(array $params): string
{
    // usage is always read live by the template; nothing to mutate
    return "success";
}

/**
 * Client area overview replacement (verified contract, docs/05 §5.1).
 *
 * PRIMARY view: the AutoDS panel embedded in an iframe (templates/panel.tpl)
 * with a signed SSO token — the client never logs in separately; the
 * beautiful UI inside the iframe IS the AutoDS glass UI. The token is
 * minted server-side at render time (5-minute lifetime covers the load).
 *
 * FALLBACK: when no panel URL can be resolved (or no API secret is set),
 * the legacy native usage table (templates/overview.tpl) is used instead,
 * exactly as before. Customer-visible fields only; no internal identifiers
 * ever reach the template.
 */
function autods_traffic_ClientArea(array $params): array
{
    $serviceId = (int)($params["serviceid"] ?? 0);
    $userId = (int)($params["userid"] ?? 0);

    $ssoUrl = AutodsSso::ssoUrlForService($params, $userId, $serviceId);
    if ($ssoUrl !== null) {
        // Public id for the frame header; failure to read it must not break
        // the iframe — the panel itself is the source of truth.
        $publicId = "";
        try {
            $client = autods_traffic_client($params);
            $usage = $client->call("GET", "/whmcs/services/{$serviceId}/usage", null, null, 10);
            // Reference §10.3: the usage summary has publicId but NO
            // userId field — the old userId comparison never matched,
            // so the header public id stayed empty on every render.
            // The backend resolved the service under HMAC auth; accept
            // the publicId when present.
            if (isset($usage["publicId"])) {
                $publicId = (string)$usage["publicId"];
            }
        } catch (\Throwable $ignored) {
            // iframe still renders; the panel shows live data itself
        }
        return [
            "tabOverviewReplacementTemplate" => "templates/panel.tpl",
            "templateVariables" => [
                "ssoUrl" => $ssoUrl,
                "publicId" => $publicId,
            ],
        ];
    }

    // No SSO/panel URL: the native WHMCS client area (brief §9.4–9.9) —
    // usage graph with 5 ranges, usage + purchase logs, service status,
    // wallet-only traffic purchase with confirmation. The Shape value is
    // NEVER passed to any client template (grep-verified).
    return autods_traffic_native_client_area($params);
}

/**
 * Native client-area view (brief §9.4–9.9). Used as the fallback in this
 * distributable (when no panel URL/SSO is available) and as the primary
 * view in the import-source copy. Customer-visible fields only.
 */
/**
 * Customer-visibility flags (brief §9.18): show_usage_graph,
 * show_usage_log, show_purchase_log (defaults ON). Read from the backend
 * GET /whmcs/module/settings first; when the API is unreachable the
 * locally stored module settings are the fallback.
 */
function autods_traffic_visibility_flags(): array
{
    $flags = [
        "show_usage_graph" => AutodsModuleSettings::isShowUsageGraph(),
        "show_usage_log" => AutodsModuleSettings::isShowUsageLog(),
        "show_purchase_log" => AutodsModuleSettings::isShowPurchaseLog(),
    ];
    // Reference §10.2: GET /whmcs/module/settings is a panel-session
    // endpoint (settings.manage) — the backend intentionally does NOT
    // accept HMAC there, so a module call can only ever 401 and was
    // silently swallowed. The module no longer calls it: the locally
    // stored settings (addon → packages page) are authoritative for
    // the native client area. The remote source stays available via
    // the panel itself (PUT /whmcs/module/settings with an admin
    // session), and autods_traffic_flag_bool() is kept because the
    // admin can still hand-edit the same keys in mod_autods_settings.
    return $flags;
}

/** Normalise an API flag value (bool | 0/1 | "true"/"false"/"on"/"off"). */
function autods_traffic_flag_bool($value, bool $default): bool
{
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value) || is_float($value)) {
        return $value !== 0;
    }
    if (is_string($value)) {
        $v = strtolower(trim($value));
        if (in_array($v, ["1", "true", "on", "yes"], true)) {
            return true;
        }
        if (in_array($v, ["0", "false", "off", "no"], true)) {
            return false;
        }
    }
    return $default;
}

function autods_traffic_native_client_area(array $params): array
{
    $serviceId = (int)($params["serviceid"] ?? 0);
    $userId = (int)($params["userid"] ?? 0);
    try {
        $client = autods_traffic_client($params);
        $range = AutodsStatusLabels::validRange($_GET["range"] ?? null);
        $usage = $client->call("GET", "/whmcs/services/{$serviceId}/usage?range={$range}", null, null, 60);
        // Reference §10.3: neither the ranged usage response ({"points"})
        // nor the usage summary carries a userId field, so the old
        // userId check failed on every render ("service not found").
        // The service id IS the ownership anchor (the backend resolved
        // it under HMAC auth); only require the summary fields the
        // template actually needs.
        if (!isset($usage["publicId"])) {
            throw new \RuntimeException("service not found");
        }
        // Visibility flags (brief §9.18): read once, honoured everywhere
        // below — a hidden section is never rendered AND never fetched.
        $visibility = autods_traffic_visibility_flags();

        // Chart points: the ranged usage response ("points") when the
        // backend returns it, else the legacy daily series. Skipped
        // entirely when the usage-graph toggle is OFF.
        $points = [];
        if ($visibility["show_usage_graph"] && isset($usage["points"]) && is_array($usage["points"])) {
            foreach ($usage["points"] as $point) {
                $points[] = [
                    "label" => (string)($point["label"] ?? $point["date"] ?? ""),
                    "usedGb" => (float)($point["usedGb"] ?? 0),
                ];
            }
        } elseif ($visibility["show_usage_graph"]) {
            $daily = $client->call("GET", "/whmcs/services/{$serviceId}/usage/daily", null, null, 60);
            foreach (array_reverse($daily["daily"] ?? []) as $row) {
                $points[] = ["label" => (string)($row["date"] ?? ""), "usedGb" => (float)($row["usedGb"] ?? 0)];
            }
        }
        $chartMax = 0.0;
        foreach ($points as $point) {
            $chartMax = max($chartMax, $point["usedGb"]);
        }
        // Bar heights are computed here (Smarty {math} is not guaranteed
        // in WHMCS themes); the template only renders the numbers.
        foreach ($points as &$point) {
            $point["heightPct"] = $chartMax > 0 ? (int)round($point["usedGb"] / $chartMax * 100) : 0;
        }
        unset($point);

        // Base URL for the range switcher / purchase links: the current
        // client-area URL with any previous range/autods_view/package
        // parameters stripped, so links only ever add one fresh parameter.
        $baseUrl = (string)($_SERVER["REQUEST_URI"] ?? "");
        $baseUrl = (string)preg_replace("/([?&])(range|autods_view|package)=[^&]*/", "$1", $baseUrl);
        $baseUrl = rtrim($baseUrl, "?&");
        $baseUrl .= (strpos($baseUrl, "?") === false ? "?" : "&");

        $record = AutodsServiceRecords::getByWhmcsServiceId($serviceId);
        $status = AutodsServiceRecords::statusFromWhmcs(
            $params["domainstatus"] ?? null,
            isset($usage["usedPercent"]) ? (float)$usage["usedPercent"] : null,
            $params["nextduedate"] ?? null
        );
        if ($record && $record->status !== $status) {
            AutodsServiceRecords::setStatus($serviceId, $status);
        }
        $usageLog = $visibility["show_usage_log"]
            ? AutodsTrafficRecords::forService($client, $serviceId, "usage", 50) : [];
        $purchaseLog = $visibility["show_purchase_log"]
            ? AutodsTrafficRecords::forService($client, $serviceId, "purchase", 50) : [];

        // Traffic purchase flow (wallet only, explicit confirmation).
        $view = $_GET["autods_view"] ?? "overview";
        if ($view === "purchase") {
            return autods_traffic_purchase_view($client, $serviceId, $userId, $usage);
        }

        return [
            "tabOverviewReplacementTemplate" => "templates/overview.tpl",
            "templateVariables" => [
                "publicId" => $usage["publicId"],
                "autodsServiceId" => $record ? $record->autods_service_id : "",
                "status" => $status,
                "statusLabelFa" => AutodsStatusLabels::label($status, "fa"),
                "periodStart" => $usage["periodStart"] ?? null,
                "periodEnd" => $usage["periodEnd"] ?? null,
                "quotaGb" => $usage["quotaGb"] ?? 0,
                "usedGb" => $usage["usedGb"] ?? 0,
                "remainingGb" => $usage["remainingGb"] ?? 0,
                // Round 3 (2026-12-01): which basis the numbers above
                // were calculated on — the same basis the panel popup
                // shows (resolved cascade). Persian-only (1.1.4, G1).
                "trafficBasisLabel" => AutodsPanelLists::basisLabelFa(
                    is_array($usage["traffic_basis"] ?? null) ? $usage["traffic_basis"] : null),
                "usedPercent" => $usage["usedPercent"] ?? 0,
                "lastUpdated" => $usage["lastUpdated"] ?? null,
                "stale" => (bool)($usage["stale"] ?? false),
                "clientAreaUrlBase" => $baseUrl,
                "ranges" => AutodsStatusLabels::RANGES,
                "activeRange" => $range,
                "showUsageGraph" => $visibility["show_usage_graph"],
                "showUsageLog" => $visibility["show_usage_log"],
                "showPurchaseLog" => $visibility["show_purchase_log"],
                "chartPoints" => $points,
                "chartMax" => $chartMax > 0 ? $chartMax : 1,
                "usageLog" => $usageLog,
                "purchaseLog" => $purchaseLog,
                "walletBalance" => AutodsWalletPurchase::walletBalance($userId),
                "walletBalanceFormatted" => AutodsModuleSettings::formatAmount(AutodsWalletPurchase::walletBalance($userId)),
                "currencyLabel" => AutodsModuleSettings::currencyLabel(),
            ],
        ];
    } catch (\Throwable $e) {
        logModuleCall("autods_traffic", "ClientArea", ["serviceid" => $serviceId], Redact::text($e->getMessage()));
        return [
            "tabOverviewReplacementTemplate" => "error.tpl",
            "templateVariables" => [
                "usefulErrorHelper" => "اطلاعات مصرف فعلاً در دسترس نیست. لطفاً بعداً دوباره تلاش کنید.",
            ],
        ];
    }
}

/**
 * Traffic-purchase view (brief §9.7–9.12): package list -> summary with
 * VAT breakdown -> explicit confirmation -> wallet-only charge. GET
 * ?autods_view=purchase&package=N shows the summary; the confirm POST
 * (autods_confirm=1) charges the wallet. Insufficient wallet returns the
 * exact top-up amount (brief §9.9).
 */
function autods_traffic_purchase_view(AutodsClient $client, int $serviceId, int $userId, array $usage): array
{
    $packages = AutodsPackages::all(true);
    // VAT line + total per package, computed here (no Smarty arithmetic).
    foreach ($packages as $pkg) {
        $bd = AutodsPackages::breakdown($pkg);
        $pkg->vatAmount = $bd["vat"];
        $pkg->totalAmount = $bd["total"];
    }
    $balance = AutodsWalletPurchase::walletBalance($userId);
    $baseUrl = (string)($_SERVER["REQUEST_URI"] ?? "");
    $baseUrl = (string)preg_replace("/([?&])(range|autods_view|package)=[^&]*/", "$1", $baseUrl);
    $baseUrl = rtrim($baseUrl, "?&");
    $baseUrl .= (strpos($baseUrl, "?") === false ? "?" : "&");
    $vars = [
        "publicId" => $usage["publicId"] ?? "",
        "clientAreaUrlBase" => $baseUrl,
        "packages" => $packages,
        "walletBalance" => $balance,
        "walletBalanceFormatted" => AutodsModuleSettings::formatAmount($balance),
        "currencyLabel" => AutodsModuleSettings::currencyLabel(),
        "vatEnabled" => AutodsModuleSettings::isVatEnabled(),
        "purchaseResult" => null,
        "purchaseSummary" => null,
        "shortfall" => 0,
    ];
    $packageId = (int)($_GET["package"] ?? $_POST["autods_package"] ?? 0);
    if ($packageId > 0) {
        $confirmed = ($_SERVER["REQUEST_METHOD"] ?? "GET") === "POST"
            && isset($_POST["autods_confirm"]) && $_POST["autods_confirm"] === "1";
        $result = AutodsWalletPurchase::purchase($client, $serviceId, $userId, $packageId, $confirmed);
        if ($result["status"] === "needs_confirmation") {
            $vars["purchaseSummary"] = $result;
            $vars["shortfall"] = max(0.0, (float)$result["breakdown"]["total"] - (float)$result["balance"]);
        } else {
            $vars["purchaseResult"] = $result;
        }
    }
    return [
        "tabOverviewReplacementTemplate" => "templates/purchase.tpl",
        "templateVariables" => $vars,
    ];
}

/**
 * Native WHMCS single sign-on (label declared in MetaData).
 * Returns ["redirectTo" => $signedPanelUrl] per the WHMCS SSO contract.
 *
 * Admin SSO only: token with cid = 0 (no client bound — admin session);
 * the backend treats cid 0 as an admin SSO at POST /api/v1/whmcs/sso.
 * There is deliberately NO client ServiceSingleSignOn (owner order
 * 2026-12-08): the panel is iframe-only inside the client area and
 * the customer must never see the panel address, so WHMCS must not
 * render a "login to AutoDS" button for clients. The client iframe
 * still gets its signed token server-side at page render (ClientArea).
 *
 * Degradation: when no signed URL can be built (panel URL / secret missing),
 * the admin is sent to the panel base URL (plain login page) instead of
 * failing outright, and the reason is logged.
 */
function autods_traffic_AdminSingleSignOn(array $params): array
{
    $serviceId = (int)($params["serviceid"] ?? 0);
    $url = AutodsSso::ssoUrlForService($params, 0, $serviceId);
    if ($url !== null) {
        return ["redirectTo" => $url];
    }
    logModuleCall("autods_traffic", "AdminSingleSignOn", ["serviceid" => $serviceId], "panel URL or API secret not configured");
    $panelUrl = AutodsSso::resolvePanelUrl($params);
    return ["redirectTo" => $panelUrl ?? "clientsservices.php"];
}

/**
 * Admin services tab fields (WHMCS contract, developers.whmcs.com
 * /provisioning-modules/admin-services-tab): a plain-string value renders
 * as INFO-ONLY text, while a raw HTML input renders editable and is
 * posted back as $_POST['modulefields'][N] on save.
 *
 * Bug 2026-12-08: every per-service field was returned as a plain string
 * ("-"), so the admin service page showed the fields as read-only rows
 * with nowhere to type — the admin could only fill them in the addon
 * Services tab. The 10 per-service fields below are now HTML inputs
 * (indices 0–10 are the contract with AdminServicesTabFieldsSave).
 * Owner order 2026-12-08: Router device and Service interface are
 * DROPDOWNS from the live panel device list (GET /whmcs/devices via
 * AutodsPanelLists::devices, cached 1h), never typed freehand — the
 * same source and the same option values as the addon Services tab
 * edit form. The saved value is kept as an extra option when it is no
 * longer in the list, so saving the page never wipes it. Only when
 * the panel has never returned a device list do the two fields fall
 * back to text inputs (addon pattern — there is nothing to pick from).
 * The usage/stat rows stay info-only on purpose.
 */
function autods_traffic_AdminServicesTabFields(array $params): array
{
    $serviceId = (int)($params["serviceid"] ?? 0);
    $record = AutodsServiceRecords::getByWhmcsServiceId($serviceId);
    // Live device list for the two dropdowns below (cached copy when
    // the panel does not answer; [] when it never answered).
    $panelDevices = [];
    try {
        $panelDevices = AutodsPanelLists::devices(autods_traffic_client($params));
    } catch (\Throwable $ignored) {
        $panelDevices = AutodsPanelLists::devices(null);
    }
    $v = static function ($value): string {
        return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
    };
    $text = static function (int $index, $value, string $placeholder = "") use ($v): string {
        return '<input type="text" name="modulefields[' . $index . ']" value="' . $v($value)
            . '" placeholder="' . $v($placeholder) . '" style="width:100%" />';
    };
    $number = static function (int $index, $value, string $step = "any") use ($v): string {
        return '<input type="number" name="modulefields[' . $index . ']" value="' . $v($value)
            . '" step="' . $step . '" min="0" style="width:100%" />';
    };
    $select = static function (int $index, $value, array $options) use ($v): string {
        $html = '<select name="modulefields[' . $index . ']" style="width:100%">';
        foreach ($options as $optValue => $optLabel) {
            $selected = ((string)$value === (string)$optValue) ? ' selected' : '';
            $html .= '<option value="' . $v($optValue) . '"' . $selected . '>'
                . $v($optLabel) . '</option>';
        }
        return $html . '</select>';
    };
    // Router dropdown: option VALUES are device names — that is what
    // the backend provision endpoint stores in router_device (the
    // router is identified by NAME). Labels add mgmt_ip for clarity.
    $deviceSelect = static function (int $index, $value, array $devices) use ($v): string {
        $html = '<select name="modulefields[' . $index . ']" style="width:100%">';
        $html .= '<option value="">—</option>';
        $names = [];
        foreach ($devices as $device) {
            $name = (string)($device["name"] ?? "");
            if ($name === "") {
                continue;
            }
            $names[] = $name;
            $label = $name;
            $mgmtIp = (string)($device["mgmt_ip"] ?? "");
            if ($mgmtIp !== "") {
                $label .= " (" . $mgmtIp . ")";
            }
            $selected = ((string)$value === $name) ? ' selected' : '';
            $html .= '<option value="' . $v($name) . '"' . $selected . '>'
                . $v($label) . '</option>';
        }
        if ((string)$value !== "" && !in_array((string)$value, $names, true)) {
            $html .= '<option value="' . $v($value) . '" selected>'
                . $v($value) . ' (ذخیره‌شده)</option>';
        }
        return $html . '</select>';
    };
    // Interface dropdown: one optgroup per device, options are the
    // device's recorded interfaces (ifname, ifIndex shown). Same
    // saved-value fallback as the router dropdown.
    $interfaceSelect = static function (int $index, $value, array $devices) use ($v): string {
        $html = '<select name="modulefields[' . $index . ']" style="width:100%">';
        $html .= '<option value="">—</option>';
        $ifnames = [];
        foreach ($devices as $device) {
            $dname = (string)($device["name"] ?? "");
            $ifaces = $device["interfaces"] ?? [];
            if (!is_array($ifaces) || $ifaces === []) {
                continue;
            }
            $html .= '<optgroup label="' . $v($dname) . '">';
            foreach ($ifaces as $iface) {
                $ifname = (string)($iface["ifname"] ?? "");
                if ($ifname === "") {
                    continue;
                }
                $ifnames[] = $ifname;
                $label = $ifname;
                if (isset($iface["ifindex"])) {
                    $label .= " (ifIndex " . (int)$iface["ifindex"] . ")";
                }
                $selected = ((string)$value === $ifname) ? ' selected' : '';
                $html .= '<option value="' . $v($ifname) . '"' . $selected . '>'
                    . $v($label) . '</option>';
            }
            $html .= '</optgroup>';
        }
        if ((string)$value !== "" && !in_array((string)$value, $ifnames, true)) {
            $html .= '<option value="' . $v($value) . '" selected>'
                . $v($value) . ' (ذخیره‌شده)</option>';
        }
        return $html . '</select>';
    };
    $fields = [
        "AutoDS service ID" => $record ? $record->autods_service_id : "-",
        // Editable per-service fields (modulefields[0]–[10]).
        "Service interface" => $panelDevices !== []
            ? $interfaceSelect(0, $record ? $record->interface_name : "", $panelDevices)
            : $text(0, $record ? $record->interface_name : "", "مثلاً GigabitEthernet0/0/1"),
        "Router device" => $panelDevices !== []
            ? $deviceSelect(1, $record ? $record->router_device : "", $panelDevices)
            : $text(1, $record ? $record->router_device : "", "مثلاً Cisco 7606"),
        // Shape was one combined display string ("12 Mbps (input)") — it is
        // two inputs now: bandwidth + type, matching the save handler.
        "Shaped bandwidth (Mbps)" => $number(2, ($record && $record->shaped_bandwidth_mbps !== null)
            ? (float)$record->shaped_bandwidth_mbps : ""),
        "Shape type" => $select(3, $record ? ($record->shape_type ?? "") : "",
            ["" => "—", "input" => "input", "output" => "output"]),
        "IP range" => $text(4, $record ? $record->ip_range : "", "مثلاً 192.0.2.0/28"),
        "Interface type" => $select(5, $record ? ($record->interface_type ?? "") : "",
            ["" => "—", "port-channel" => "port-channel", "vlan" => "vlan", "ethernet" => "ethernet"]),
        // Restructure 1.1.4 (G3): the per-service fields, filled by the
        // admin here (or in the addon Services tab, or mapped from WHMCS
        // custom fields). iLO IP is admin-only, never shown to clients.
        "iLO IP" => $text(6, $record ? ($record->ilo_ip ?? "") : "", "مثلاً 172.16.100.2"),
        "Server model" => $text(7, $record ? ($record->server_model ?? "") : "", "مثلاً HP DL360 Gen8"),
        "Server RAM (GB)" => $number(8, ($record && $record->server_ram_gb !== null)
            ? (float)$record->server_ram_gb : ""),
        "Server disk (GB)" => $number(9, ($record && $record->server_disk_gb !== null)
            ? (float)$record->server_disk_gb : ""),
        "Server CPU" => $number(10, ($record && $record->server_cpu !== null)
            ? (int)$record->server_cpu : "", "1"),
        "Service status" => $record ? $record->status : "-",
    ];
    try {
        $client = autods_traffic_client($params);
        $u = $client->call("GET", "/whmcs/services/{$serviceId}/usage", null, null, 30);
        $fields += [
            "AutoDS public ID" => $u["publicId"] ?? "-",
            "AutoDS status" => $u["restrictionLabel"] ?? "-",
            "Monthly quota (GB)" => $u["quotaGb"] ?? "-",
            "Used (GB)" => $u["usedGb"] ?? "-",
            "Remaining (GB)" => $u["remainingGb"] ?? "-",
            // Round 3 (2026-12-01): which basis the numbers above were
            // calculated on — the same basis the panel popup shows.
            // Persian-only (restructure 1.1.4, G1).
            "Usage basis" => AutodsPanelLists::basisLabelFa(
                is_array($u["traffic_basis"] ?? null) ? $u["traffic_basis"] : null),
            "Used percent" => isset($u["usedPercent"]) ? $u["usedPercent"] . "%" : "-",
            "Period" => (($u["periodStart"] ?? "?") . " → " . ($u["periodEnd"] ?? "?")),
            "Last updated" => $u["lastUpdated"] ?? "-",
            "Stale" => !empty($u["stale"]) ? "yes" : "no",
            "Queue depth" => AutodsOutbox::depth($serviceId),
        ];
    } catch (\Throwable $e) {
        logModuleCall("autods_traffic", "AdminServicesTabFields", ["serviceid" => $serviceId], Redact::text($e->getMessage()));
        $fields["AutoDS"] = "unreachable: " . Redact::text($e->getMessage());
    }
    return $fields;
}

/**
 * Admin services tab save (verified contract: void, errors only logged).
 *
 * WHMCS posts the tab inputs as $_POST['modulefields'][N] — the indices
 * are the contract with AdminServicesTabFields above. Bug 2026-12-08:
 * the old handler read autods_* request keys, which no form ever posted,
 * so saving the admin service page silently saved nothing. Empty strings
 * are passed through (not skipped): updateFields() clears the field for
 * them where it supports clearing, so the admin can also erase a value.
 * When a Shape value + type are saved, the Shape check runs immediately
 * (brief §9.3): check the device, apply the limit when missing.
 */
function autods_traffic_AdminServicesTabFieldsSave(array $params): void
{
    $serviceId = (int)($params["serviceid"] ?? 0);
    if ($serviceId <= 0) {
        return;
    }
    try {
        $input = array_merge($params, $_REQUEST);
        $record = AutodsServiceRecords::getByWhmcsServiceId($serviceId);
        if (!$record) {
            $record = AutodsServiceRecords::createForService($serviceId, (int)($params["userid"] ?? 0));
        }
        $updates = [];
        // Primary source: the tab inputs, by the index contract above.
        $posted = $input["modulefields"] ?? [];
        if (is_array($posted)) {
            foreach ([
                0 => "interface_name",
                1 => "router_device",
                2 => "shaped_bandwidth_mbps",
                3 => "shape_type",
                4 => "ip_range",
                5 => "interface_type",
                6 => "ilo_ip",
                7 => "server_model",
                8 => "server_ram_gb",
                9 => "server_disk_gb",
                10 => "server_cpu",
            ] as $index => $field) {
                if (array_key_exists($index, $posted)) {
                    $updates[$field] = $posted[$index];
                }
            }
        }
        // Backwards-compatible fallback: the pre-1.1.5 handler read autods_*
        // request keys. Nothing in the module ever posted them, but honour
        // them if present so an external poster keeps working.
        foreach ([
            "autods_interface_name" => "interface_name",
            "autods_router_device" => "router_device",
            "autods_ip_range" => "ip_range",
            "autods_interface_type" => "interface_type",
            "autods_shaped_bandwidth_mbps" => "shaped_bandwidth_mbps",
            "autods_shape_type" => "shape_type",
            "autods_status" => "status",
            // Restructure 1.1.4 (G3): the per-service fields.
            "autods_ilo_ip" => "ilo_ip",
            "autods_server_model" => "server_model",
            "autods_server_ram_gb" => "server_ram_gb",
            "autods_server_disk_gb" => "server_disk_gb",
            "autods_server_cpu" => "server_cpu",
            // Admin-only (round 3): the seized reason, persisted when the
            // tab posts it; rendered on the addon Services page only.
            "autods_seized_reason" => "seized_reason",
        ] as $requestKey => $field) {
            if (isset($input[$requestKey]) && $input[$requestKey] !== "" && !isset($updates[$field])) {
                $updates[$field] = $input[$requestKey];
            }
        }
        if ($updates === []) {
            return;
        }
        $shapeChanged = isset($updates["shaped_bandwidth_mbps"]) || isset($updates["shape_type"]);
        $updated = AutodsServiceRecords::updateFields($serviceId, $updates);
        AutodsModuleLog::log("actions", "Service record updated by admin",
            $serviceId, (int)($params["userid"] ?? 0),
            ["fields" => array_keys($updates)]);
        if ($shapeChanged && $updated && $updated->shaped_bandwidth_mbps !== null
            && (float)$updated->shaped_bandwidth_mbps > 0 && !empty($updated->shape_type)) {
            try {
                $client = autods_traffic_client($params);
            } catch (\Throwable $e) {
                $client = null;
            }
            AutodsShape::checkAndApply($client, $serviceId, (int)($params["userid"] ?? 0),
                (float)$updated->shaped_bandwidth_mbps, (string)$updated->shape_type);
        }
    } catch (\Throwable $e) {
        logModuleCall("autods_traffic", "AdminServicesTabFieldsSave", ["serviceid" => $serviceId], Redact::text($e->getMessage()));
    }
}
