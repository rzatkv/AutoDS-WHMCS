<?php
/**
 * AutodsFieldMap: admin-configured source mapping for the service attributes.
 *
 * Reza's request (2026-12-07): the addon settings must let the admin CHOOSE,
 * per attribute, which WHMCS service field the module reads the value from —
 * and the choice must be SAVED so the module reads it without asking again.
 *
 * Sources (per attribute):
 *   manual              → the admin fills it in the addon Services tab
 *   configoption:N      → the product's Module-Settings option N
 *   customfield:NAME    → a product custom field (tblcustomfields, type=product)
 *   servicefield:KEY    → a WHMCS service property (domain, dedicatedip)
 *
 * The mapping is stored as JSON in mod_autods_settings (key "field_mapping").
 * resolve() reads the value from $params exactly like a provisioning module
 * receives them (configoptionN / customfields array / service properties).
 *
 * Nothing here writes to WHMCS internal tables (read-only Capsule only).
 */
class AutodsFieldMap
{
    public const SETTING_KEY = "field_mapping";

    /** attribute (mod_autods_service_records column) => Persian label.
     * Restructure 1.1.4 (G3/G4): VLAN ID and NfSen Source were removed —
     * they have no column and no meaning in the panel (the backend
     * identifies NfSen sources by UUID, and VLAN is not a service
     * attribute). The 10 attributes below are exactly the per-service
     * fields the user listed: Shape (2) + IP Address + Interface +
     * Interface Mode + iLO IP + Server Model + Server Ram + Server Hard
     * + Server CPU.
     */
    public const ATTRS = [
        "shaped_bandwidth_mbps" => "Shape — پهنای‌باند (Mbps)",
        "shape_type"            => "Shape — نوع (input / output)",
        "ip_range"              => "IP Address / بازهٔ IP",
        "interface_name"        => "Interface (نام اینترفیس)",
        "interface_type"        => "Interface Mode (port-channel / vlan / ethernet)",
        "ilo_ip"                => "iLO IP",
        "server_model"          => "Server Model (مدل سرور)",
        "server_ram_gb"         => "Server RAM (GB)",
        "server_disk_gb"        => "Server Disk / Storage (GB)",
        "server_cpu"            => "Server CPU (تعداد هسته)",
    ];

    /** WHMCS service properties offered as sources (read-only from $params). */
    public const SERVICE_FIELDS = [
        "domain"      => "دامنه/نام سرویس",
        "dedicatedip" => "IP اختصاصی سرویس",
        "dedicatedip2" => "IP دوم سرویس",
        "ipaddress"   => "IP سرویس",
        "subscriptionid" => "شناسه اشتراک",
    ];

    public static function get(): array
    {
        $raw = AutodsModuleSettings::get(self::SETTING_KEY, "");
        $map = json_decode((string)$raw, true);
        $out = [];
        if (is_array($map)) {
            foreach (self::ATTRS as $attr => $label) {
                $src = isset($map[$attr]) ? trim((string)$map[$attr]) : "";
                $out[$attr] = self::isValidSource($src) ? $src : "manual";
            }
        } else {
            foreach (self::ATTRS as $attr => $label) {
                $out[$attr] = "manual";
            }
        }
        return $out;
    }

    /** Save the mapping. Returns false when any source is invalid. */
    public static function set(array $posted): bool
    {
        $clean = [];
        foreach (self::ATTRS as $attr => $label) {
            $src = isset($posted[$attr]) ? trim((string)$posted[$attr]) : "manual";
            if (!self::isValidSource($src)) {
                return false;
            }
            $clean[$attr] = $src;
        }
        AutodsModuleSettings::set(self::SETTING_KEY, json_encode($clean, JSON_UNESCAPED_UNICODE));
        return true;
    }

    public static function isValidSource(string $src): bool
    {
        if ($src === "" || $src === "manual") {
            return true;
        }
        // Restructure 1.1.4 (G4): the product has ONLY configoption1
        // (Monthly Quota). A saved mapping to configoption 2–11 is
        // invalid now and falls back to "manual" (get() above).
        if ($src === "configoption:1") {
            return true;
        }
        if (strpos($src, "customfield:") === 0 && strlen($src) > 12) {
            return true;
        }
        if (strpos($src, "servicefield:") === 0) {
            $key = substr($src, 13);
            return isset(self::SERVICE_FIELDS[$key]);
        }
        return false;
    }

    /** Available source options for the settings UI (value => label). */
    public static function sources(): array
    {
        $out = ["manual" => "دستی — ادمین در تب سرویس‌ها پر می‌کند"];
        foreach (self::configOptions() as $n => $label) {
            $out["configoption:{$n}"] = "گزینهٔ محصول {$n}: {$label}";
        }
        foreach (self::customFields() as $id => $name) {
            $out["customfield:{$name}"] = "فیلد سفارشی: {$name}";
        }
        foreach (self::SERVICE_FIELDS as $key => $label) {
            $out["servicefield:{$key}"] = "خاصیت سرویس: {$label}";
        }
        return $out;
    }

    /** The module's own ConfigOptions FriendlyNames, in configoptionN order.
     * Restructure 1.1.4 (G4): the product has ONLY Monthly Quota — the
     * 10 other options were removed. configoption:1 is the only valid
     * product-option source for a field mapping.
     */
    public static function configOptions(): array
    {
        return [
            1 => "سهمیه ماهانه (GB)",
        ];
    }

    /** Product custom fields (tblcustomfields, type=product) — read-only. */
    public static function customFields(): array
    {
        if (!class_exists(\WHMCS\Database\Capsule::class)) {
            return [];
        }
        try {
            $rows = \WHMCS\Database\Capsule::table("tblcustomfields")
                ->where("type", "product")->orderBy("id")->get(["id", "fieldname", "relid"]);
            $out = [];
            foreach ($rows as $row) {
                $name = trim((string)$row->fieldname);
                if ($name !== "") {
                    $out[(int)$row->id] = $name . " (محصول #" . (int)$row->relid . ")";
                    // value key uses the FIELD NAME because the module params
                    // expose custom fields by name ($params["customfields"]).
                }
            }
            return $out;
        } catch (\Throwable $ignored) {
            return [];
        }
    }

    /**
     * Resolve one attribute for a service from $params (module params shape).
     * Returns the raw value or null (missing / empty / manual / unknown).
     */
    public static function resolve(array $params, string $attr): ?string
    {
        if (!isset(self::ATTRS[$attr])) {
            return null;
        }
        $map = self::get();
        $src = $map[$attr] ?? "manual";
        if ($src === "manual" || $src === "") {
            return null;
        }
        $value = null;
        if (preg_match("/^configoption:(\d+)$/", $src, $m)) {
            $value = $params["configoption" . (int)$m[1]] ?? null;
        } elseif (strpos($src, "customfield:") === 0) {
            $name = substr($src, 12);
            $value = $params["customfields"][$name] ?? null;
        } elseif (strpos($src, "servicefield:") === 0) {
            $key = substr($src, 13);
            $value = $params[$key] ?? null;
        }
        if ($value === null) {
            return null;
        }
        $value = trim((string)$value);
        return $value !== "" ? $value : null;
    }

    /**
     * All mapped, non-empty attribute values for a service — an updateFields()
     * payload for mod_autods_service_records. Manual attributes are NEVER
     * touched here (the admin's own entries win).
     */
    public static function applyToRecord(array $params): array
    {
        $out = [];
        foreach (array_keys(self::ATTRS) as $attr) {
            $value = self::resolve($params, $attr);
            if ($value !== null) {
                $out[$attr] = $value;
            }
        }
        return $out;
    }
}
