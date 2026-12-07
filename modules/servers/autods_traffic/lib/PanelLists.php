<?php
/**
 * AutodsPanelLists: panel-backed option lists for the WHMCS module's
 * service settings (round 3, 2026-12-01, traffic-basis cascade).
 *
 * The panel is the source of truth wherever a list exists:
 *  - service groups: GET /whmcs/service-groups (HMAC)
 *    -> [{id, name, description, traffic_basis}]
 *  - devices + interfaces: GET /whmcs/devices (HMAC)
 *    -> [{name, mgmt_ip, mgmt_port, interfaces: [{ifname, ifindex}]}]
 *  - remaining traffic per service: GET /whmcs/services/<id>/usage
 *    -> {quotaGb, usedGb, remainingGb, usedPercent, traffic_basis}
 *    (the panel computes it — no local remaining math is ever done
 *    in PHP; the panel is the source of truth).
 *
 * Lists are cached in the module settings KV (ModuleSettings::get/set)
 * for one hour; on API failure the last cached copy is used, and when
 * there is no cached copy the caller falls back to a manual field.
 * No price/VAT/currency code lives here.
 */
class AutodsPanelLists
{
    /** How long a cached list is considered fresh (seconds). */
    public const CACHE_TTL_SECONDS = 3600;

    private const SERVICE_GROUPS_KEY = "autods.panel.service_groups";
    private const DEVICES_KEY = "autods.panel.devices";

    /**
     * Build the addon API client from the module settings (base URL,
     * secret, key id) — the same construction as autods_addon_client().
     * Returns null when the connection values are not set yet.
     */
    public static function addonClient(): ?AutodsClient
    {
        try {
            // Central API connection (restructure 1.1.4): base URL,
            // secret, key id and timeout all come from the module
            // settings (ModuleSettings::apiConnection()) — never
            // hardcoded, never from product config options.
            $conn = AutodsModuleSettings::apiConnection();
            $baseUrl = trim($conn["base_url"]);
            $secret = $conn["secret"];
            $keyId = $conn["key_id"];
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
                // Live defect 2026-12-07: the key id used to be passed
                // here (7th arg = int $timeoutSeconds) and fataled
                // with a TypeError. Timeout is the settings timeout;
                // the key id goes in its own 8th slot.
                $conn["timeout"],
                $keyId
            );
        } catch (\Throwable $ignored) {
            return null;
        }
    }

    /**
     * The WHMCS product group NAME for a purchased service — WHMCS is
     * the source of truth for the group (user decision, 2026-12-07).
     * Preferred route: localAPI GetClientsProducts (its product array
     * carries "groupname"). Fallback: read-only Capsule
     * (tblhosting → tblproducts → tblproductgroups). Returns null when
     * the group cannot be resolved.
     */
    public static function whmcsProductGroupName(int $serviceId): ?string
    {
        if ($serviceId <= 0) {
            return null;
        }
        try {
            $r = localAPI("GetClientsProducts", ["serviceid" => $serviceId]);
            $product = $r["products"]["product"][0] ?? null;
            if (is_array($product)) {
                $name = trim((string)($product["groupname"] ?? ""));
                if ($name !== "") {
                    return $name;
                }
            }
        } catch (\Throwable $ignored) {
            // fall through to the Capsule fallback
        }
        try {
            if (!class_exists(\WHMCS\Database\Capsule::class)) {
                return null;
            }
            $packageId = (int)\WHMCS\Database\Capsule::table("tblhosting")
                ->where("id", $serviceId)->value("packageid");
            if ($packageId <= 0) {
                return null;
            }
            $gid = (int)\WHMCS\Database\Capsule::table("tblproducts")
                ->where("id", $packageId)->value("gid");
            if ($gid <= 0) {
                return null;
            }
            $name = (string)\WHMCS\Database\Capsule::table("tblproductgroups")
                ->where("id", $gid)->value("name");
            return $name !== "" ? $name : null;
        } catch (\Throwable $ignored) {
            return null;
        }
    }

    /**
     * Restructure 1.1.4 (G15): keep the panel's service group IN SYNC
     * with the WHMCS product group — WHMCS wins. Derives the group from
     * WHMCS, stores it on the local service record, and pushes it to the
     * panel (POST /whmcs/services/<id>/service-group with
     * service_group_name — the backend finds the group by name or
     * creates it). Idempotent: calling it twice with the same WHMCS
     * group is a no-op. Returns "" on success, otherwise a Persian
     * notice explaining what did not happen. Never throws — callers use
     * it best-effort (creation/sync must never fail over the group).
     */
    public static function syncGroupFromWhmcs(int $serviceId): string
    {
        $groupName = self::whmcsProductGroupName($serviceId);
        if ($groupName === null || $groupName === "") {
            return "گروه محصول WHMCS برای این سرویس پیدا نشد — همگام‌سازی گروه انجام نشد.";
        }
        try {
            $record = AutodsServiceRecords::getByWhmcsServiceId($serviceId);
            if ($record) {
                AutodsServiceRecords::updateFields($serviceId, ["service_group_name" => $groupName]);
            }
        } catch (\Throwable $ignored) {
            // local store failure must not block the panel push
        }
        $client = self::addonClient();
        if ($client === null) {
            return "تنظیمات اتصال API کامل نیست — گروه «{$groupName}» به‌صورت محلی ذخیره شد و پس از تکمیل تنظیمات API به پنل همگام می‌شود.";
        }
        try {
            $client->call(
                "POST",
                "/whmcs/services/{$serviceId}/service-group",
                ["service_group_name" => $groupName],
                "group-sync-{$serviceId}-" . time()
            );
        } catch (\Throwable $e) {
            return "گروه «{$groupName}» به‌صورت محلی ذخیره شد اما به پنل نرسید: " . Redact::text($e->getMessage());
        }
        return "";
    }

    /** Set to true after the first usage fetch fails on a page render:
     * further rows then show "—" instead of each waiting on a dead
     * panel (the addon Services list fetches one usage per row). */
    public static bool $usageUnavailable = false;

    /** Service groups from the panel, or [] when unreachable + uncached. */
    public static function serviceGroups(?AutodsClient $client): array
    {
        return self::fetchList($client, "/whmcs/service-groups", self::SERVICE_GROUPS_KEY, "service_groups");
    }

    /** Devices (+ their interfaces) from the panel, or [] when unreachable + uncached. */
    public static function devices(?AutodsClient $client): array
    {
        return self::fetchList($client, "/whmcs/devices", self::DEVICES_KEY, "devices");
    }

    /**
     * Remaining traffic for one WHMCS service, from the panel usage
     * endpoint. Returns the panel's numbers verbatim (quotaGb, usedGb,
     * remainingGb, usedPercent, traffic_basis) or null when the panel
     * is unreachable / the service is unknown there. Never computes
     * remaining locally.
     */
    public static function usageForService(?AutodsClient $client, int $whmcsServiceId): ?array
    {
        if ($client === null || self::$usageUnavailable || $whmcsServiceId <= 0) {
            return null;
        }
        try {
            $usage = $client->call("GET", "/whmcs/services/{$whmcsServiceId}/usage", null, null, 5);
            if (!isset($usage["publicId"])) {
                return null;
            }
            return $usage;
        } catch (\Throwable $ignored) {
            // One dead panel must not stall every row of the list.
            self::$usageUnavailable = true;
            return null;
        }
    }

    /**
     * Persian-only label for a resolved traffic basis — the UI must be
     * fully Persian (restructure 1.1.4, G1). No English words anywhere.
     */
    public static function basisLabelFa(?array $trafficBasis): string
    {
        $basis = is_array($trafficBasis) ? (string)($trafficBasis["basis"] ?? "both") : "both";
        $labels = [
            "download" => "دانلود",
            "upload" => "آپلود",
            "both" => "دانلود + آپلود",
        ];
        $label = $labels[$basis] ?? $labels["both"];
        $from = is_array($trafficBasis) ? (string)($trafficBasis["resolved_from"] ?? "") : "";
        $fromLabels = [
            "service" => "تنظیم سرویس",
            "customer" => "تنظیم مشتری",
            "customer_group" => "تنظیم گروه مشتری",
            "service_group" => "تنظیم گروه سرویس",
            "system_default" => "پیش‌فرض سیستم",
            "default" => "پیش‌فرض",
        ];
        if ($from !== "" && isset($fromLabels[$from])) {
            $label .= " — " . $fromLabels[$from];
        }
        return $label;
    }

    /**
     * Load a list from the panel (HMAC), cache it, and fall back to the
     * last cached copy when the panel does not answer. The cached copy
     * has no expiry on read — a stale list beats no list — and the live
     * fetch refreshes it whenever the panel answers.
     */
    private static function fetchList(?AutodsClient $client, string $path, string $cacheKey, string $listKey): array
    {
        if ($client !== null) {
            try {
                $data = $client->call("GET", $path, null, null, 10);
                $list = $data[$listKey] ?? null;
                if (is_array($list)) {
                    AutodsModuleSettings::set($cacheKey, json_encode(
                        ["at" => time(), "list" => $list],
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                    ));
                    return $list;
                }
            } catch (\Throwable $ignored) {
                // fall through to the cached copy
            }
        }
        $cached = AutodsModuleSettings::get($cacheKey);
        if ($cached !== null && $cached !== "") {
            $decoded = json_decode($cached, true);
            if (is_array($decoded) && is_array($decoded["list"] ?? null)) {
                return $decoded["list"];
            }
        }
        return [];
    }
}
