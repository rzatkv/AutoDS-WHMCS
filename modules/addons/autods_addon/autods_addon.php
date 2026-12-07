<?php
/**
 * AutoDS Admin Area addon module: configuration, queue viewer, service
 * records, traffic packages (+ VAT + currency), categorized logs, help,
 * about, and the API connection settings (base URL / secret / key id).
 * Uses the standard WHMCS addon-module contract (WHMCS 8.x).
 *
 * New in 1.1.0 (round: dashboard/widgets/menus/WHMCS, brief §9):
 *  - Services page: the SEPARATE service-records table
 *    (mod_autods_service_records, ADS-SRV-YYYY-NNNNNN) with the admin
 *    fields interface / router device / shaped bandwidth + Shape type
 *    (input|output) / IP range / interface type — saving a Shape value
 *    runs the device check and applies the limit when missing.
 *  - Packages page: admin-defined traffic packages, the 10% VAT toggle,
 *    and the admin-selectable currency (تومان | ریال — no default; the
 *    page forces a choice before packages can be used).
 *  - Logs page: ALL module logs, categorized (purchases, usage, shape,
 *    wallet, actions, errors, webhook), each category filterable, in the
 *    AutoDS panel's design language (glass cards, gradient header, status pills).
 *  - Webhooks page: both directions (brief §9.16–17) — incoming AutoDS ->
 *    WHMCS usage pushes (receiver URL, signing, sync interval) and
 *    outgoing WHMCS -> AutoDS event pushes (endpoint, secret, per-event
 *    toggles, test send), plus the delivery log for both directions.
 *  - Settings page: the API connection settings (base URL, HMAC secret,
 *    API key id) in mod_autods_settings — the module cannot call the
 *    AutoDS API until all three are set here; the secret is never
 *    displayed back (password field, empty keeps the stored value).
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

function autods_addon_config()
{
    return [
        "name" => "AutoDS Traffic Addon",
        "description" => "AutoDS operational panel: queue viewer, service records, traffic packages, categorized logs, help and about",
        "version" => "1.1.0",
        "author" => "Data Pardaz Farhang Ilia",
        "language" => "english",
        "fields" => [
            // Panel base URL for the admin iframe page (action=panel) and the
            // admin SSO redirect. MUST match the panel domain configured in
            // the AutoDS panel itself (Settings → Site, SiteSettings) — the
            // iframe src and SSO links are built from this value, while the
            // password-reset links AutoDS sends are built from the
            // SiteSettings value; if the two differ, SSO/iframe links break.
            // Leave empty to derive it from the AutoDS API base URL in
            // module settings.
            "panel_url" => [
                "FriendlyName" => "Panel URL",
                "Type" => "text",
                "Size" => "60",
                "Default" => "",
                "Description" => "AutoDS panel base URL, e.g. https://panel.example.com — must match Settings → Site in the AutoDS panel. Leave empty to derive it from the AutoDS API base URL in module settings.",
            ],
            // Reza's request (2026-12-07): the sync time must be selectable
            // directly on the addon's config page in WHMCS. This dropdown is
            // stored by WHMCS in tbladdonmodules (standard addon storage) and
            // AutodsModuleSettings::getSyncIntervalMinutes() prefers it over
            // the mod_autods_settings value, so this page is the single UI.
            "sync_interval" => [
                "FriendlyName" => "زمان همگام‌سازی مصرف (دقیقه)",
                "Type" => "dropdown",
                "Options" => "1,2,5,10,15,30,60",
                "Default" => "5",
                "Description" => "فاصلهٔ پوش مصرف از AutoDS به WHMCS — این مقدار را باید با تنظیم همگام‌سازی در پنل AutoDS یکی کنید (پیش‌فرض: ۵ دقیقه).",
            ],
        ],
    ];
}

function autods_addon_activate()
{
    // NOTE: the import source used "/../servers/..." here, which resolves
    // to modules/addons/servers/ and does not exist — activation would
    // fatal. The server module lives at modules/servers/, i.e. two levels
    // up from modules/addons/autods_addon/.
    $lib = __DIR__ . "/../../servers/autods_traffic/lib/";
    require_once $lib . "Outbox.php";
    require_once $lib . "ServiceRecords.php";
    require_once $lib . "ModuleLog.php";
    require_once $lib . "ModuleSettings.php";
    require_once $lib . "Packages.php";
    require_once $lib . "TrafficRecords.php";
    require_once $lib . "WebhookDeliveries.php";
    require_once $lib . "WebhookReceiver.php";
    AutodsOutbox::ensureTable();
    AutodsWebhookDeliveries::ensureTable();
    AutodsWebhookReceiver::ensureTables();
    AutodsServiceRecords::ensureTable();
    AutodsModuleLog::ensureTable();
    AutodsModuleSettings::ensureTable();
    AutodsPackages::ensureTable();
    AutodsTrafficRecords::ensureTable();
    return ["status" => "success", "description" => "AutoDS addon activated"];
}

function autods_addon_deactivate()
{
    // the outbox table is kept: queued events must survive deactivation
    return ["status" => "success", "description" => "AutoDS addon deactivated; outbox preserved"];
}

/**
 * Write (or repair) includes/hooks/autods_traffic_hooks.php so the module's
 * hooks.php is loaded by WHMCS. Idempotent: writes only when the file is
 * missing or its content differs from the expected shim (e.g. after a
 * manual deletion). Never touches WHMCS database tables.
 */
function autods_addon_ensure_hook_loader(): void
{
    $whmcsRoot = defined("ROOTDIR") ? ROOTDIR : dirname(__DIR__, 3);
    $dir = $whmcsRoot . "/includes/hooks";
    $target = $dir . "/autods_traffic_hooks.php";
    $shim = "<?php
/**
 * AutoDS Traffic module hooks loader (written by the AutoDS addon).
 * WHMCS only auto-loads hook files from includes/hooks/, so this shim
 * is required for modules/servers/autods_traffic/hooks.php to run
 * (outbox enqueue, InvoicePaid, ServiceEdit/ClientEdit sync and the
 * DailyCronJob outbox flush).
 */

if (!defined(\"WHMCS\")) {
    die(\"This file cannot be accessed directly\");
}

\$autodsHooksFile = ROOTDIR . \"/modules/servers/autods_traffic/hooks.php\";
if (is_file(\$autodsHooksFile)) {
    require_once \$autodsHooksFile;
}
";
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    if (!is_file($target) || sha1_file($target) !== sha1($shim)) {
        @file_put_contents($target, $shim);
    }
}


/**
 * Build an API client from module-owned settings (autods_api_base_url /
 * autods_api_secret / autods_api_key_id) — same pattern as the DailyCronJob
 * hook (working agreement rule 5). Returns null when not configured —
 * callers then run in mock/local mode and say so in the log.
 */
function autods_addon_client(): ?AutodsClient
{
    try {
        $baseUrl = trim((string)(AutodsModuleSettings::get("autods_api_base_url", "") ?? ""));
        $secret = (string)(AutodsModuleSettings::get("autods_api_secret", "") ?? "");
        $keyId = AutodsModuleSettings::getApiKeyId();
        if ($baseUrl === "" || $secret === "" || $keyId === "") {
            return null;
        }
        $parts = parse_url($baseUrl);
        if (!is_array($parts) || empty($parts["host"])) {
            return null;
        }
        $scheme = strtolower((string)($parts["scheme"] ?? "https"));
        if ($scheme !== "http" && $scheme !== "https") {
            $scheme = "https";
        }
        $port = (int)($parts["port"] ?? ($scheme === "https" ? 443 : 80));
        $pathPrefix = trim((string)($parts["path"] ?? ""), "/");
        return new AutodsClient(
            $scheme,
            (string)$parts["host"],
            $port,
            "",
            $secret,
            $pathPrefix,
            $keyId
        );
    } catch (\Throwable $ignored) {
        return null;
    }
}

/**
 * Resolve a posted service-group id to its panel name, from the
 * cached/live panel list (round 3, 2026-12-01). The name is never
 * trusted from the posted form. Returns "" when the id is blank or
 * the panel list is unavailable — the panel push below refreshes the
 * stored name from the panel's own answer.
 */
function autods_addon_group_name_for_id(?AutodsClient $client, string $groupId): string
{
    $groupId = trim($groupId);
    if ($groupId === "" || (int)$groupId <= 0) {
        return "";
    }
    foreach (AutodsPanelLists::serviceGroups($client) as $group) {
        if ((int)($group["id"] ?? 0) === (int)$groupId) {
            return (string)($group["name"] ?? "");
        }
    }
    return "";
}

/**
 * Best-effort push of the chosen service group to the panel
 * (POST /whmcs/services/<id>/service-group) so the traffic-basis
 * cascade sees it (round 3, 2026-12-01). The local record always
 * holds the choice; a panel failure only appends a notice — the save
 * itself never fails for it. On success the stored group name is
 * refreshed from the panel's answer. Returns "" on success/skipped,
 * else a short notice suffix (leading space included).
 */
function autods_addon_push_service_group(int $serviceId, string $postedGroupId): string
{
    $postedGroupId = trim($postedGroupId);
    $client = autods_addon_client();
    if ($client === null) {
        return " (Panel not configured — the service group is saved locally only; re-save when the panel is back.)";
    }
    try {
        $response = $client->call("POST", "/whmcs/services/{$serviceId}/service-group",
            ["service_group_id" => $postedGroupId === "" ? null : (int)$postedGroupId], null, 10);
        $name = (string)($response["service_group_name"] ?? "");
        if ($name !== "") {
            AutodsServiceRecords::updateFields($serviceId, ["service_group_name" => $name]);
        }
        return "";
    } catch (\Throwable $e) {
        AutodsModuleLog::log("errors", "Service-group push to the panel failed",
            $serviceId, null, ["error" => Redact::text($e->getMessage())]);
        return " (Panel could not be reached — the service group is saved locally; re-save when the panel is back.)";
    }
}

/**
 * Dashboard stats for the header gauges (BotNotifier-style): outbox queue
 * health, service records, and log outcomes. Every query is read-only and
 * wrapped — a missing table or empty database only means zero.
 */
function autods_addon_stats(): array
{
    $stats = [
        "outboxTotal" => 0, "outboxDone" => 0, "outboxPending" => 0,
        "outboxFailed" => 0, "outboxDead" => 0,
        "servicesTotal" => 0, "servicesActive" => 0,
        "logsTotal" => 0, "logsErrors" => 0,
    ];
    if (!class_exists(\WHMCS\Database\Capsule::class)) {
        return $stats;
    }
    try {
        foreach (\WHMCS\Database\Capsule::table(AutodsOutbox::tableName())
                     ->selectRaw("status, COUNT(*) AS n")->groupBy("status")->get() as $r) {
            $n = (int)$r->n;
            $stats["outboxTotal"] += $n;
            if ($r->status === "done") { $stats["outboxDone"] = $n; }
            elseif ($r->status === "pending" || $r->status === "running") { $stats["outboxPending"] += $n; }
            elseif ($r->status === "failed") { $stats["outboxFailed"] = $n; }
            elseif ($r->status === "dead") { $stats["outboxDead"] = $n; }
        }
    } catch (\Throwable $ignored) {
    }
    try {
        $stats["servicesTotal"] = (int)\WHMCS\Database\Capsule::table(AutodsServiceRecords::TABLE)->count();
        $stats["servicesActive"] = (int)\WHMCS\Database\Capsule::table(AutodsServiceRecords::TABLE)
            ->where("status", "active")->count();
    } catch (\Throwable $ignored) {
    }
    try {
        $stats["logsTotal"] = (int)\WHMCS\Database\Capsule::table(AutodsModuleLog::TABLE)
            ->where("created_at", ">=", date("Y-m-d H:i:s", time() - 30 * 86400))->count();
        $stats["logsErrors"] = (int)\WHMCS\Database\Capsule::table(AutodsModuleLog::TABLE)
            ->where("category", "errors")
            ->where("created_at", ">=", date("Y-m-d H:i:s", time() - 30 * 86400))->count();
    } catch (\Throwable $ignored) {
    }
    return $stats;
}

/** Logs per day for the trend chart (last N days, oldest → newest). */
function autods_addon_log_trend(int $days = 14): array
{
    $out = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $day = date("Y-m-d", time() - $i * 86400);
        $out[$day] = ["total" => 0, "errors" => 0];
    }
    if (class_exists(\WHMCS\Database\Capsule::class)) {
        try {
            $since = date("Y-m-d 00:00:00", time() - ($days - 1) * 86400);
            $rows = \WHMCS\Database\Capsule::table(AutodsModuleLog::TABLE)
                ->selectRaw("DATE(created_at) AS d, COUNT(*) AS n")
                ->where("created_at", ">=", $since)->groupBy("d")->get();
            foreach ($rows as $r) {
                if (isset($out[(string)$r->d])) { $out[(string)$r->d]["total"] = (int)$r->n; }
            }
            $rows = \WHMCS\Database\Capsule::table(AutodsModuleLog::TABLE)
                ->selectRaw("DATE(created_at) AS d, COUNT(*) AS n")
                ->where("category", "errors")->where("created_at", ">=", $since)
                ->groupBy("d")->get();
            foreach ($rows as $r) {
                if (isset($out[(string)$r->d])) { $out[(string)$r->d]["errors"] = (int)$r->n; }
            }
        } catch (\Throwable $ignored) {
        }
    }
    return $out;
}

/** Handle addon POSTs (service save, package CRUD, currency/VAT settings). */
function autods_addon_handle_post(string $action): string
{
    // Field mapping save (نگاشت فیلدها): per-attribute source selection,
    // validated and stored in mod_autods_settings (field_mapping).
    if ($action === "fieldmap" && ($_POST["autods_save_fieldmap"] ?? "") === "1") {
        if (AutodsFieldMap::set($_POST)) {
            return "نگاشت فیلدها ذخیره شد.";
        }
        return "خطا: نگاشت فیلدها ذخیره نشد — مقادیر نامعتبر بود.";
    }

    $notice = "";
    try {
        if ($action === "services" && ($_POST["autods_save_service"] ?? "") !== "") {
            $serviceId = (int)($_POST["whmcs_service_id"] ?? 0);
            $clientId = (int)($_POST["whmcs_client_id"] ?? 0);
            if (isset($_POST["autods_create_record"]) && $serviceId > 0) {
                AutodsServiceRecords::createForService($serviceId, $clientId,
                    (string)($_POST["package"] ?? ""));
                $notice = "Service record created.";
                // Round 3: a group chosen at creation is stored + pushed
                // like an edit (the panel cascade needs it from day one).
                if (array_key_exists("service_group_id", $_POST) && (string)$_POST["service_group_id"] !== "") {
                    AutodsServiceRecords::updateFields($serviceId, [
                        "service_group_id" => (string)$_POST["service_group_id"],
                        "service_group_name" => autods_addon_group_name_for_id(
                            autods_addon_client(), (string)$_POST["service_group_id"]),
                    ]);
                    $notice .= autods_addon_push_service_group($serviceId, (string)$_POST["service_group_id"]);
                }
            } elseif ($serviceId > 0) {
                $updated = AutodsServiceRecords::updateFields($serviceId, [
                    "interface_name" => $_POST["interface_name"] ?? "",
                    "router_device" => $_POST["router_device"] ?? "",
                    "ip_range" => $_POST["ip_range"] ?? "",
                    "interface_type" => $_POST["interface_type"] ?? "",
                    "status" => $_POST["status"] ?? "",
                    // Admin-only (round 3): the seized reason, shown on the
                    // addon Services page only, never to the customer.
                    "seized_reason" => $_POST["seized_reason"] ?? "",
                    "shaped_bandwidth_mbps" => $_POST["shaped_bandwidth_mbps"] ?? "",
                    "shape_type" => $_POST["shape_type"] ?? "",
                    // Round 3: the service group (panel dropdown). The
                    // group name is resolved from the panel list at save
                    // (never trusted from the posted form); the panel
                    // push below refreshes it from the panel's answer.
                    "service_group_id" => $_POST["service_group_id"] ?? "",
                    "service_group_name" => autods_addon_group_name_for_id(
                        autods_addon_client(), (string)($_POST["service_group_id"] ?? "")),
                ]);
                AutodsModuleLog::log("actions", "Service record updated by admin",
                    $serviceId, $clientId > 0 ? $clientId : null);
                $notice = "Service record saved.";
                // Service group: feed the panel basis cascade (round 3) —
                // best effort only; a panel failure never fails the save.
                $notice .= autods_addon_push_service_group($serviceId, (string)($_POST["service_group_id"] ?? ""));
                // Shape box filled? Check the device and apply when missing.
                if ($updated && $updated->shaped_bandwidth_mbps !== null
                    && (float)$updated->shaped_bandwidth_mbps > 0 && !empty($updated->shape_type)) {
                    $result = AutodsShape::checkAndApply(
                        autods_addon_client(), $serviceId,
                        $clientId > 0 ? $clientId : null,
                        (float)$updated->shaped_bandwidth_mbps, (string)$updated->shape_type
                    );
                    $notice .= " Shape: " . $result["message"];
                }
            }
        } elseif ($action === "packages") {
            if (isset($_POST["autods_save_settings"])) {
                $currency = (string)($_POST["currency"] ?? "");
                if (!AutodsModuleSettings::setCurrency($currency)) {
                    $notice = "Please choose a currency (تومان or ریال).";
                } else {
                    AutodsModuleSettings::setVatEnabled(isset($_POST["vat_enabled"]));
                    AutodsModuleLog::log("actions",
                        "Currency/VAT settings saved: {$currency}, VAT " . (AutodsModuleSettings::isVatEnabled() ? "on" : "off"));
                    $notice = "Currency and VAT settings saved.";
                }
            } elseif (isset($_POST["autods_save_package"])) {
                if (AutodsModuleSettings::getCurrency() === null) {
                    $notice = "اول ارز را انتخاب کنید — تا ارز تنظیم نشود پکیج ذخیره نمی‌شود.";
                } else {
                    $packageId = (int)($_POST["package_id"] ?? 0);
                    $policy = AutodsPackages::expiryPolicy((string)($_POST["expiry_policy"] ?? "period"));
                    $ok = $packageId > 0
                        ? AutodsPackages::update($packageId, (string)$_POST["name"], (float)$_POST["traffic_gb"], (float)$_POST["price"], isset($_POST["active"]), $policy)
                        : AutodsPackages::create((string)$_POST["name"], (float)$_POST["traffic_gb"], (float)$_POST["price"], isset($_POST["active"]), $policy) > 0;
                    $notice = $ok ? "پکیج ذخیره شد." : "پکیج ذخیره نشد — نام، حجم ترافیک (> 0) و قیمت (>= 0) را بررسی کنید.";
                    if ($ok) {
                        AutodsModuleLog::log("actions", "Traffic package saved: " . (string)$_POST["name"]);
                    }
                }
            } elseif (isset($_POST["autods_delete_package"])) {
                $deleted = AutodsPackages::delete((int)($_POST["package_id"] ?? 0));
                $notice = $deleted ? "پکیج حذف شد." : "پکیج یافت نشد.";
            } elseif (isset($_POST["autods_save_visibility"])) {
                foreach (["show_usage_graph", "show_usage_log", "show_purchase_log"] as $key) {
                    AutodsModuleSettings::setVisibility($key, isset($_POST[$key]));
                }
                AutodsModuleLog::log("actions", "Customer visibility settings saved",
                    null, null, [
                        "show_usage_graph" => AutodsModuleSettings::isShowUsageGraph(),
                        "show_usage_log" => AutodsModuleSettings::isShowUsageLog(),
                        "show_purchase_log" => AutodsModuleSettings::isShowPurchaseLog(),
                    ]);
                $notice = "Customer visibility settings saved.";
            }
        } elseif ($action === "webhooks") {
            if (isset($_POST["autods_save_webhooks_incoming"])) {
                AutodsModuleSettings::setInboundWebhookEnabled(isset($_POST["inbound_enabled"]));
                $interval = (int)($_POST["sync_interval_minutes"] ?? AutodsModuleSettings::SYNC_INTERVAL_DEFAULT);
                if (!AutodsModuleSettings::setSyncIntervalMinutes($interval)) {
                    $notice = "Sync interval must be between 1 and 60 minutes.";
                } else {
                    $notice = "Incoming webhook settings saved.";
                }
                AutodsModuleLog::log("actions", "Incoming webhook settings saved",
                    null, null, ["enabled" => AutodsModuleSettings::isInboundWebhookEnabled(), "interval" => AutodsModuleSettings::getSyncIntervalMinutes()]);
            } elseif (isset($_POST["autods_save_webhooks_outgoing"])) {
                AutodsModuleSettings::setOutboundWebhookEnabled(isset($_POST["outbound_enabled"]));
                AutodsModuleSettings::setOutboundUrl((string)($_POST["outbound_url"] ?? ""));
                if (isset($_POST["clear_secret_override"])) {
                    AutodsModuleSettings::setOutboundSecretOverride("");
                } elseif (trim((string)($_POST["outbound_secret"] ?? "")) !== "") {
                    AutodsModuleSettings::setOutboundSecretOverride((string)$_POST["outbound_secret"]);
                }
                foreach (AutodsModuleSettings::OUTBOUND_EVENTS as $ev) {
                    AutodsModuleSettings::setOutboundEventEnabled($ev, isset($_POST["event_" . $ev]));
                }
                AutodsModuleLog::log("actions", "Outgoing webhook settings saved");
                $notice = "Outgoing webhook settings saved.";
            } elseif (isset($_POST["autods_test_webhook"])) {
                $result = AutodsWebhookSender::testSend();
                $notice = $result["sent"]
                    ? "Test send succeeded."
                    : "Test send failed: " . $result["error"];
            }
        } elseif ($action === "settings") {
            // API connection settings (mod_autods_settings: autods_api_base_url
            // / autods_api_secret / autods_api_key_id). All-or-nothing: on
            // any invalid input nothing is written. The secret field is
            // blank on load by design — empty keeps the stored secret (same
            // pattern as the webhook secret override); a secret is required
            // only when none is stored yet.
            if (isset($_POST["autods_save_api_connection"])) {
                $baseUrl = trim((string)($_POST["api_base_url"] ?? ""));
                $secretPosted = trim((string)($_POST["api_secret"] ?? ""));
                $keyId = trim((string)($_POST["api_key_id"] ?? ""));
                $secretStored = AutodsModuleSettings::getApiSecret() !== "";
                $errors = [];
                if ($baseUrl === "") {
                    $errors[] = "API base URL is required.";
                } else {
                    $parts = parse_url($baseUrl);
                    $scheme = strtolower((string)($parts["scheme"] ?? ""));
                    if (!is_array($parts) || empty($parts["host"])
                        || ($scheme !== "http" && $scheme !== "https")) {
                        $errors[] = "API base URL must be a valid http(s) URL with a host, e.g. https://autods.example.com.";
                    }
                }
                if ($secretPosted === "" && !$secretStored) {
                    $errors[] = "API secret is required — no secret is stored yet.";
                }
                if ($keyId === "") {
                    $errors[] = "API key id is required.";
                } elseif (strpos($keyId, "ak_") !== 0 || strlen($keyId) < 4 || strlen($keyId) > 40) {
                    // The backend issues key ids as "ak_" + 24 hex chars
                    // (services_round3.py); the column holds at most 40.
                    $errors[] = "API key id must start with ak_ (as issued in the AutoDS panel, e.g. ak_…).";
                }
                if ($errors !== []) {
                    $notice = "Error: " . implode(" ", $errors) . " Nothing was saved.";
                } else {
                    AutodsModuleSettings::setApiBaseUrl($baseUrl);
                    if ($secretPosted !== "") {
                        AutodsModuleSettings::setApiSecret($secretPosted);
                    }
                    AutodsModuleSettings::setApiKeyId($keyId);
                    // The secret value is never logged — only whether it changed.
                    AutodsModuleLog::log("actions", "API connection settings saved",
                        null, null, [
                            "api_base_url" => $baseUrl,
                            "api_key_id" => $keyId,
                            "api_secret_changed" => $secretPosted !== "",
                        ]);
                    $notice = "API connection settings saved.";
                }
            }
        }
    } catch (\Throwable $e) {
        $notice = "Error: " . Redact::text($e->getMessage());
        AutodsModuleLog::log("errors", "Addon admin action failed", null, null,
            ["error" => Redact::text($e->getMessage())]);
    }
    return $notice;
}

function autods_addon_output($vars)
{
    $lib = __DIR__ . "/../../servers/autods_traffic/lib/";
    require_once $lib . "Outbox.php";
    require_once $lib . "ServiceRecords.php";
    require_once $lib . "ModuleLog.php";
    require_once $lib . "ModuleSettings.php";
    require_once $lib . "Packages.php";
    require_once $lib . "TrafficRecords.php";
    require_once $lib . "ShapeCheck.php";
    require_once $lib . "StatusLabels.php";
    require_once $lib . "PanelLists.php";
    require_once $lib . "WebhookDeliveries.php";
    require_once $lib . "WebhookReceiver.php";
    require_once $lib . "WebhookSender.php";
    require_once $lib . "Redact.php";
    if (!class_exists("AutodsClient")) {
        require_once $lib . "AutodsClient.php";
    }
    require_once $lib . "FieldMap.php";

    // Reference §1 install contract: activation creates the nine
    // mod_autods_* tables and, from 1.1.2 on, opening ANY addon page
    // re-creates a missing table (self-heal). The autods_addon_output()
    // require block above loads every table-owning class; call their
    // ensureTable() here so a page open heals the schema before any
    // template or query touches the tables.
    AutodsOutbox::ensureTable();
    AutodsWebhookDeliveries::ensureTable();
    AutodsWebhookReceiver::ensureTables();
    AutodsServiceRecords::ensureTable();
    AutodsModuleLog::ensureTable();
    AutodsModuleSettings::ensureTable();
    AutodsPackages::ensureTable();
    AutodsTrafficRecords::ensureTable();

    // Reference §1: the WHMCS hook system only auto-loads files from
    // includes/hooks/, so the module's hooks.php (outbox enqueue,
    // InvoicePaid, ServiceEdit/ClientEdit sync, DailyCronJob flush) needs
    // a loader file there. Install contract = upload ZIP + activate the
    // addon + open any addon page, so the addon writes/repairs the loader
    // itself on every page open (no WHMCS internal tables are touched).
    autods_addon_ensure_hook_loader();

    $action = $_GET["action"] ?? "queue";
    $notice = "";
    if (($_SERVER["REQUEST_METHOD"] ?? "GET") === "POST") {
        $notice = autods_addon_handle_post($action);
    }
    // $autods_notice is read by the templates.
    $autods_notice = $notice;

    // Chrome (1.1.2 visual round): full BotNotifier-equivalent design —
    // gradient header + theme switch (light/dark/auto), ring-gauge stats,
    // a 14-day log trend chart, and the tab bar. All scoped under
    // .autods-addon so the rest of the admin area is untouched.
    $autodsStats = autods_addon_stats();
    $autodsTrend = autods_addon_log_trend(14);
    $autodsGauge = static function (float $percent, string $cls) {
        // r=30 -> circumference ~188.5; offset = C * (1 - p)
        $offset = round(188.5 * (1 - max(0.0, min(1.0, $percent))), 1);
        return '<circle class="autods-gauge-value ' . $cls . '" cx="37" cy="37" r="30" stroke-dasharray="188.5" stroke-dashoffset="' . $offset . '"></circle>';
    };
    $autodsTrendMax = 1;
    foreach ($autodsTrend as $day) { $autodsTrendMax = max($autodsTrendMax, $day["total"]); }
    $autodsTheme = $_COOKIE["autods_admin_theme"] ?? "auto";
    if (!in_array($autodsTheme, ["light", "dark", "auto"], true)) { $autodsTheme = "auto"; }
?>
<style>
.autods-addon{direction:rtl;text-align:right;color:#1e293b;font-family:Vazirmatn,"Segoe UI",Tahoma,Arial,sans-serif;}
.autods-addon a{text-decoration:none;}
.autods-addon .autods-header{display:flex;align-items:center;justify-content:space-between;gap:20px;margin-bottom:20px;padding:24px 26px;color:#fff;border-radius:18px;background:linear-gradient(135deg,#d936c7 0%,#8b2fd6 55%,#4c1d95 100%);box-shadow:0 14px 35px rgba(139,47,214,.25);}
.autods-addon .autods-header h2{margin:0 0 6px;color:#fff;font-size:23px;font-weight:800;}
.autods-addon .autods-header p{margin:0;color:rgba(255,255,255,.78);font-size:13px;}
.autods-addon .autods-header-actions{display:flex;align-items:center;gap:14px;}
.autods-addon .autods-header-icon{display:flex;align-items:center;justify-content:center;width:58px;height:58px;border-radius:16px;background:rgba(255,255,255,.92);}
.autods-addon .autods-theme-switch{display:flex;gap:4px;padding:5px;border-radius:999px;background:rgba(255,255,255,.15);}
.autods-addon .autods-theme-btn{padding:5px 13px;border:0;border-radius:999px;background:transparent;color:rgba(255,255,255,.85);cursor:pointer;font-size:12px;font-weight:700;font-family:inherit;}
.autods-addon .autods-theme-btn.on{background:#fff;color:#6d28d9;}
.autods-addon .autods-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:20px;}
.autods-addon .autods-stat{display:flex;align-items:center;gap:14px;padding:16px 18px;border:1px solid #e2e8f0;border-radius:18px;background:#fff;box-shadow:0 5px 18px rgba(15,23,42,.05);}
.autods-addon .autods-gauge{position:relative;flex:0 0 74px;width:74px;height:74px;}
.autods-addon .autods-gauge svg{transform:rotate(-90deg);}
.autods-addon .autods-gauge-bg{fill:none;stroke:#e2e8f0;stroke-width:7;}
.autods-addon .autods-gauge-value{fill:none;stroke:#8b2fd6;stroke-width:7;stroke-linecap:round;transition:stroke-dashoffset 1s ease;}
.autods-addon .autods-gauge-value.ok{stroke:#16a34a;}
.autods-addon .autods-gauge-value.bad{stroke:#dc2626;}
.autods-addon .autods-gauge-text{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:800;color:#0f172a;}
.autods-addon .autods-stat-label{color:#64748b;font-size:12px;font-weight:700;}
.autods-addon .autods-stat-value{margin-top:5px;color:#0f172a;font-size:20px;font-weight:800;}
.autods-addon .autods-stat-sub{margin-top:2px;font-size:11px;color:#94a3b8;}
.autods-addon .autods-legend{display:flex;gap:12px;font-size:11px;color:#64748b;}
.autods-addon .autods-legend i{display:inline-block;width:9px;height:9px;border-radius:3px;margin-inline-end:4px;background:#8b2fd6;}
.autods-addon .autods-legend i.bad{background:#dc2626;}
.autods-addon .autods-card{overflow:hidden;margin-bottom:20px;border:1px solid #e2e8f0;border-radius:18px;background:#fff;box-shadow:0 5px 18px rgba(15,23,42,.05);}
.autods-addon .autods-card-header{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:15px 20px;border-bottom:1px solid #e2e8f0;background:#faf7ff;}
.autods-addon .autods-card-header h3{margin:0;color:#4c1d95;font-size:15px;font-weight:800;}
.autods-addon .autods-card-body{padding:18px 20px;}
.autods-addon .autods-trend-chart{display:flex;align-items:flex-end;gap:6px;height:150px;padding-top:10px;}
.autods-addon .autods-trend-col{flex:1 1 0;display:flex;flex-direction:column;justify-content:flex-end;align-items:center;gap:3px;height:100%;}
.autods-addon .autods-trend-bar{width:100%;max-width:34px;border-radius:6px 6px 2px 2px;background:linear-gradient(180deg,#a855f7,#7b2ff7);min-height:2px;}
.autods-addon .autods-trend-bar.bad{background:linear-gradient(180deg,#f87171,#dc2626);}
.autods-addon .autods-trend-day{font-size:10px;color:#94a3b8;}
.autods-addon .autods-tabs{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:18px;padding:6px;border:1px solid #e2e8f0;border-radius:16px;background:#faf7ff;}
.autods-addon .autods-tab{position:relative;padding:9px 16px;border:0;border-radius:11px;background:transparent;color:#64748b;cursor:pointer;font-family:inherit;font-size:13px;font-weight:700;transition:background-color .2s,color .2s,box-shadow .2s;}
.autods-addon .autods-tab:hover{color:#6d28d9;background:#f3eefc;}
.autods-addon .autods-tab.active{color:#fff;background:linear-gradient(135deg,#d936c7,#7b2ff7);box-shadow:0 8px 18px rgba(123,47,247,.28);}
.autods-addon .autods-tab-panel{display:none;}
.autods-addon .autods-tab-panel.active{display:block;animation:autodsFade .18s ease;}
@keyframes autodsFade{from{opacity:0;transform:translateY(4px);}to{opacity:1;transform:none;}}
.autods-addon .autods-notice{border-radius:12px;text-align:right;}
.autods-addon table.table{border-radius:10px;overflow:hidden;box-shadow:0 1px 4px rgba(0,0,0,.06);}
.autods-addon table.table thead th{background:#faf7ff;color:#4c1d95;}
.autods-addon .autods-pill,.autods-addon .autods-chip{display:inline-block;padding:2px 12px;border-radius:12px;font-size:12px;}
.autods-addon .autods-pill{color:#fff;background:#8b2fd6;}
.autods-addon .autods-pill.status-done,.autods-addon .autods-pill.status-success{background:#16a34a;}
.autods-addon .autods-pill.status-failed,.autods-addon .autods-pill.status-dead,.autods-addon .autods-pill.status-danger{background:#dc2626;}
.autods-addon .autods-pill.status-pending,.autods-addon .autods-pill.status-warning{background:#d97706;}
.autods-addon .autods-chips{display:flex;flex-wrap:wrap;gap:6px;margin:10px 0;}
.autods-addon .autods-chip{background:#faf7ff;color:#4c1d95;border:1px solid #e3d7f7;}
.autods-addon .autods-chip.active{background:linear-gradient(135deg,#d936c7,#7b2ff7);color:#fff;}
.autods-addon .autods-chip-count{opacity:.75;margin-inline-start:4px;}
.autods-addon .autods-log-card{background:rgba(255,255,255,.8);border:1px solid #eee;border-radius:12px;padding:12px 14px;margin-bottom:10px;box-shadow:0 1px 6px rgba(123,47,247,.06);}
.autods-addon .autods-log-top{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;}
.autods-addon .autods-log-time{color:#94a3b8;font-size:12px;}
.autods-addon .autods-log-detail{background:#faf7ff;border-radius:8px;padding:8px;margin-top:8px;font-family:monospace;font-size:12px;direction:ltr;text-align:left;overflow-x:auto;white-space:pre-wrap;}
.autods-addon .autods-empty{background:#faf7ff;border:1px dashed #d9c8f7;border-radius:12px;padding:26px;text-align:center;color:#777;margin-top:14px;}
.autods-addon .autods-settings-header,.autods-addon .autods-logs-header{font-weight:800;font-size:15px;margin:0 0 12px;color:#4c1d95;}
.autods-addon .autods-admin-panel-frame{width:100%;min-height:640px;border:1px solid #e3d7f7;border-radius:12px;background:#fff;}
.autods-addon .form-control,.autods-addon .btn{border-radius:9px;}
.autods-addon .input-group{direction:ltr;text-align:left;}
.autods-addon .input-group .form-control{text-align:left;}
.autods-addon label{margin-bottom:4px;font-weight:700;color:#334155;}
.autods-addon .panel{border-radius:14px;box-shadow:0 5px 18px rgba(15,23,42,.05);}
.autods-addon .panel-heading{border-radius:13px 13px 0 0;background:#faf7ff;color:#4c1d95;}
/* ---------- dark theme (data-theme on .autods-addon, like BotNotifier) ---------- */
.autods-addon[data-theme="dark"]{color:#e2e8f0;}
.autods-addon[data-theme="dark"] .autods-stat,.autods-addon[data-theme="dark"] .autods-card,.autods-addon[data-theme="dark"] .autods-log-card{background:#1e293b;border-color:#24324d;box-shadow:none;}
.autods-addon[data-theme="dark"] .autods-card-header,.autods-addon[data-theme="dark"] table.table thead th,.autods-addon[data-theme="dark"] .autods-chip{background:#1e293b;border-color:#24324d;}
.autods-addon[data-theme="dark"] .autods-card-header h3,.autods-addon[data-theme="dark"] .autods-stat-value,.autods-addon[data-theme="dark"] .autods-gauge-text,.autods-addon[data-theme="dark"] .autods-settings-header,.autods-addon[data-theme="dark"] .autods-logs-header,.autods-addon[data-theme="dark"] .autods-card-header p{color:#e2e8f0;}
.autods-addon[data-theme="dark"] .autods-stat-label,.autods-addon[data-theme="dark"] .autods-trend-day,.autods-addon[data-theme="dark"] .autods-log-time,.autods-addon[data-theme="dark"] .autods-legend{color:#94a3b8;}
.autods-addon[data-theme="dark"] .autods-tabs{background:rgba(17,26,46,.94);border-color:#24324d;}
.autods-addon[data-theme="dark"] .autods-tab{color:#94a3b8;}
.autods-addon[data-theme="dark"] .autods-tab:hover{color:#c4b5fd;background:#1e293b;}
.autods-addon[data-theme="dark"] .autods-tab.active{color:#fff;}
.autods-addon[data-theme="dark"] .autods-chip{color:#cbd5e1;}
.autods-addon[data-theme="dark"] .autods-empty{background:#1e293b;border-color:#24324d;color:#94a3b8;}
.autods-addon[data-theme="dark"] .autods-log-detail{background:#111a2e;color:#cbd5e1;}
.autods-addon[data-theme="dark"] .panel,.autods-addon[data-theme="dark"] .panel-body,.autods-addon[data-theme="dark"] .panel-heading{background:#1e293b;color:#e2e8f0;border-color:#24324d;}
.autods-addon[data-theme="dark"] table.table{color:#e2e8f0;}
.autods-addon[data-theme="dark"] table.table td,.autods-addon[data-theme="dark"] table.table th{border-color:#24324d;}
.autods-addon[data-theme="dark"] .form-control,.autods-addon[data-theme="dark"] select,.autods-addon[data-theme="dark"] textarea{background:#111a2e;border-color:#24324d;color:#e2e8f0;}
.autods-addon[data-theme="dark"] .btn-default{background:#1e293b;border-color:#24324d;color:#e2e8f0;}
.autods-addon[data-theme="dark"] label,.autods-addon[data-theme="dark"] .help-block,.autods-addon[data-theme="dark"] .text-muted{color:#cbd5e1;}
.autods-addon[data-theme="dark"] table.table-striped>tbody>tr:nth-of-type(odd){background-color:#111a2e;}
.autods-addon[data-theme="dark"] table.table-striped>tbody>tr:nth-of-type(even),.autods-addon[data-theme="dark"] table.table>tbody>tr{background-color:#1e293b;}
.autods-addon[data-theme="dark"] .alert-info{background:#111a2e;border-color:#24324d;color:#93c5fd;}
.autods-addon[data-theme="dark"] .alert-success{background:#0d3320;border-color:#14532d;color:#86efac;}
.autods-addon[data-theme="dark"] .alert-warning{background:#332511;border-color:#533b14;color:#fcd34d;}
.autods-addon[data-theme="dark"] .alert-danger{background:#331414;border-color:#531a1a;color:#fca5a5;}
.autods-addon[data-theme="dark"] .autods-logs-header,.autods-addon[data-theme="dark"] .autods-settings-header{color:#e2e8f0;}
.autods-addon[data-theme="dark"] a{color:#c4b5fd;}
.autods-addon[data-theme="dark"] .btn-primary{background:#7b2ff7;border-color:#7b2ff7;color:#fff;}
.autods-addon[data-theme="dark"] code,.autods-addon[data-theme="dark"] pre{background:#111a2e;color:#e2e8f0;}
</style>
<?php
    // Root wrapper: every style rule is scoped under .autods-addon, so the
    // wrapper must come FIRST — without it nothing is styled (the broken
    // render after the chrome rebuild was exactly this: missing root div).
    echo '<div class="autods-addon" data-theme-init="' . htmlspecialchars($autodsTheme) . '">';
    // Header + theme switch (BotNotifier-equivalent geometry, AutoDS palette).
    echo '<div class="autods-header" data-theme-init="' . htmlspecialchars($autodsTheme) . '">
        <div>
            <h2>مدیریت ترافیک AutoDS</h2>
            <p>صف خروجی، سرویس‌ها، پکیج‌ها، لاگ‌ها و وب‌هوک‌ها — اتصال WHMCS به AutoDS</p>
        </div>
        <div class="autods-header-actions">
            <div class="autods-theme-switch" role="group" aria-label="حالت نمایش">
                <button type="button" class="autods-theme-btn" data-mode="light">روشن</button>
                <button type="button" class="autods-theme-btn" data-mode="dark">تیره</button>
                <button type="button" class="autods-theme-btn" data-mode="auto">خودکار</button>
            </div>
            <div class="autods-header-icon" title="AutoDS">
                <img src="../modules/addons/autods_addon/logo.svg" alt="AutoDS logo" style="width:34px;height:34px;display:block;">
            </div>
        </div>
    </div>';
    // Notice (from the POST handlers) — nav.php used to render it; the tab
    // UI replaced the nav, so the addon renders it itself.
    if ($autods_notice !== "") {
        $isError = stripos($autods_notice, "error") === 0 || stripos($autods_notice, "خطا") === 0;
        echo '<div class="alert ' . ($isError ? "alert-danger" : "alert-success") . ' autods-notice">'
            . htmlspecialchars($autods_notice) . '</div>';
    }
    // Stats row (ring gauges with server-computed offsets — no chart lib).
    $qDone = $autodsStats["outboxTotal"] > 0 ? $autodsStats["outboxDone"] / $autodsStats["outboxTotal"] : 0.0;
    $qBad = $autodsStats["outboxFailed"] + $autodsStats["outboxDead"];
    $qBadPct = $autodsStats["outboxTotal"] > 0 ? $qBad / $autodsStats["outboxTotal"] : 0.0;
    $svcPct = $autodsStats["servicesTotal"] > 0 ? $autodsStats["servicesActive"] / $autodsStats["servicesTotal"] : 0.0;
    $logOk = max(0, $autodsStats["logsTotal"] - $autodsStats["logsErrors"]);
    $logOkPct = $autodsStats["logsTotal"] > 0 ? $logOk / $autodsStats["logsTotal"] : 0.0;
    echo '<div class="autods-stats">
        <div class="autods-stat">
            <div class="autods-gauge"><svg width="74" height="74" viewBox="0 0 74 74"><circle class="autods-gauge-bg" cx="37" cy="37" r="30"></circle>' . $autodsGauge($qDone, "ok") . '</svg><div class="autods-gauge-text">' . (int)$autodsStats["outboxTotal"] . '</div></div>
            <div><div class="autods-stat-label">صف خروجی</div><div class="autods-stat-value">' . (int)$autodsStats["outboxDone"] . ' انجام‌شده</div><div class="autods-stat-sub">' . (int)$autodsStats["outboxPending"] . ' در انتظار</div></div>
        </div>
        <div class="autods-stat">
            <div class="autods-gauge"><svg width="74" height="74" viewBox="0 0 74 74"><circle class="autods-gauge-bg" cx="37" cy="37" r="30"></circle>' . $autodsGauge($qBadPct, "bad") . '</svg><div class="autods-gauge-text">' . (int)$qBad . '</div></div>
            <div><div class="autods-stat-label">ناموفق در صف</div><div class="autods-stat-value">' . (int)$autodsStats["outboxFailed"] . ' failed</div><div class="autods-stat-sub">' . (int)$autodsStats["outboxDead"] . ' dead</div></div>
        </div>
        <div class="autods-stat">
            <div class="autods-gauge"><svg width="74" height="74" viewBox="0 0 74 74"><circle class="autods-gauge-bg" cx="37" cy="37" r="30"></circle>' . $autodsGauge($svcPct, "") . '</svg><div class="autods-gauge-text">' . (int)$autodsStats["servicesTotal"] . '</div></div>
            <div><div class="autods-stat-label">سرویس‌ها</div><div class="autods-stat-value">' . (int)$autodsStats["servicesActive"] . ' فعال</div><div class="autods-stat-sub">از ' . (int)$autodsStats["servicesTotal"] . ' رکورد</div></div>
        </div>
        <div class="autods-stat">
            <div class="autods-gauge"><svg width="74" height="74" viewBox="0 0 74 74"><circle class="autods-gauge-bg" cx="37" cy="37" r="30"></circle>' . $autodsGauge($logOkPct, "ok") . '</svg><div class="autods-gauge-text">' . (int)$autodsStats["logsTotal"] . '</div></div>
            <div><div class="autods-stat-label">لاگ ۳۰ روز</div><div class="autods-stat-value">' . (int)$logOk . ' سالم</div><div class="autods-stat-sub">' . (int)$autodsStats["logsErrors"] . ' خطا</div></div>
        </div>
    </div>';
    // Trend card: logs per day (14 days) — pure CSS bars, no external lib.
    echo '<div class="autods-card">
        <div class="autods-card-header"><h3>روند لاگ ۱۴ روز اخیر</h3>
            <div class="autods-legend" aria-hidden="true"><span><i></i>کل</span><span><i class="bad"></i>خطا</span></div>
        </div>
        <div class="autods-card-body"><div class="autods-trend-chart">';
    foreach ($autodsTrend as $day => $v) {
        $h = (int)round($v["total"] / $autodsTrendMax * 100);
        $hb = $v["total"] > 0 ? (int)round($v["errors"] / $autodsTrendMax * 100) : 0;
        echo '<div class="autods-trend-col" title="' . htmlspecialchars($day) . ': ' . (int)$v["total"] . ' لاگ، ' . (int)$v["errors"] . ' خطا">'
            . '<div class="autods-trend-bar" style="height:' . max(2, $h) . '%"></div>'
            . ($hb > 0 ? '<div class="autods-trend-bar bad" style="height:' . max(2, $hb) . '%"></div>' : '')
            . '<div class="autods-trend-day">' . htmlspecialchars(substr($day, 5)) . '</div></div>';
    }
    echo '</div></div></div>';

    // Tab set: every page renders once, hidden; ?action= picks the open tab.
    $pages = [
        "queue"     => "صف خروجی",
        "services"  => "سرویس‌ها",
        "packages"  => "پکیج‌ها",
        "logs"      => "لاگ‌ها",
        "webhooks"  => "وب‌هوک‌ها",
        "settings"  => "تنظیمات API",
        "fieldmap"  => "نگاشت فیلدها",
        "finance"   => "مالی خریدها",
        "panel"     => "پنل",
        "help"      => "راهنما",
        "about"     => "درباره",
    ];
    if (!isset($pages[$action])) {
        $action = "queue";
    }

    echo '<div class="autods-tabs" role="tablist">';

    foreach ($pages as $key => $label) {
        $active = ($key === $action) ? " active" : "";
        echo '<button type="button" class="autods-tab' . $active . '" role="tab"'
            . ' aria-selected="' . ($key === $action ? "true" : "false") . '"'
            . ' data-tab="' . htmlspecialchars($key) . '"'
            . ' onclick="autodsSwitchTab(\'' . htmlspecialchars($key) . '\')">'
            . htmlspecialchars($label) . '</button>';
    }
    echo '</div>';

    foreach ($pages as $key => $label) {
        $file = __DIR__ . "/templates/" . $key . ".php";
        if (!is_file($file)) {
            continue;
        }
        $display = ($key === $action) ? "block" : "none";
        // $autodsTabActive: templates with live content (panel iframe) use
        // it to defer loading until the tab is first opened — the SSO token
        // is 5-minute-lived and must not burn on a hidden tab.
        $autodsTabActive = ($key === $action);
        echo '<div class="autods-tab-panel" id="autods-tab-' . htmlspecialchars($key) . '"'
            . ' role="tabpanel" style="display: ' . $display . ';">';
        include $file;
        echo '</div>';
    }

    // Tab switcher + theme switch (BotNotifier-equivalent): tabs toggle
    // panels and keep the ?action= deep link in sync; the theme switch sets
    // data-theme on .autods-addon, persists in localStorage (light/dark/auto),
    // and "auto" follows prefers-color-scheme.
    echo '<script>
function autodsSetTheme(mode) {
    var root = document.querySelector(".autods-addon");
    if (!root) { return; }
    var theme = mode;
    if (mode === "auto") {
        theme = window.matchMedia && window.matchMedia("(prefers-color-scheme: dark)").matches ? "dark" : "light";
    }
    root.setAttribute("data-theme", theme);
    try { localStorage.setItem("autods_admin_theme", mode); } catch (e) {}
    root.querySelectorAll(".autods-theme-btn").forEach(function (btn) {
        btn.classList.toggle("on", btn.getAttribute("data-mode") === mode);
    });
}
document.querySelectorAll(".autods-addon .autods-theme-btn").forEach(function (btn) {
    btn.addEventListener("click", function () { autodsSetTheme(btn.getAttribute("data-mode")); });
});
(function () {
    var mode = "auto";
    try { mode = localStorage.getItem("autods_admin_theme") || "auto"; } catch (e) {}
    autodsSetTheme(mode);
})();
function autodsSwitchTab(key) {
    var root = document.querySelector(".autods-addon");
    if (!root) { return; }
    root.querySelectorAll(".autods-tab").forEach(function (btn) {
        var on = btn.getAttribute("data-tab") === key;
        btn.classList.toggle("active", on);
        btn.setAttribute("aria-selected", on ? "true" : "false");
    });
    root.querySelectorAll(".autods-tab-panel").forEach(function (panel) {
        panel.style.display = (panel.id === "autods-tab-" + key) ? "block" : "none";
    });
    // Deferred iframes (panel tab): first open swaps data-src into src.
    root.querySelectorAll("iframe[data-src]").forEach(function (frame) {
        var owner = frame.closest(".autods-tab-panel");
        if (owner && owner.id === "autods-tab-" + key && frame.getAttribute("src") === "") {
            frame.setAttribute("src", frame.getAttribute("data-src"));
        }
    });
    if (history.replaceState) {
        history.replaceState(null, "", "addonmodules.php?module=autods_addon&action=" + encodeURIComponent(key));
    }
}
</script>';

    echo "</div>";
}
