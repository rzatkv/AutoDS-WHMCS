<?php
/**
 * AutodsStatusLabels: customer-facing service statuses (brief §9.6),
 * fa + en. The status pill in the client area uses these labels; the
 * internal WHMCS domainstatus / AutoDS restriction strings are never
 * shown to the customer raw.
 *
 *   inactive    غیرفعال / Inactive
 *   activating  در حال فعال‌سازی / Activating
 *   limited     اتمام ترافیک (محدود شده) / Traffic exhausted (limited)
 *   not_renewed تمدید نشده / Not renewed
 *   active      فعال / Active
 */
class AutodsStatusLabels
{
    public const LABELS = [
        "inactive" => ["fa" => "غیرفعال", "en" => "Inactive"],
        "activating" => ["fa" => "در حال فعال‌سازی", "en" => "Activating"],
        "limited" => ["fa" => "اتمام ترافیک (محدود شده)", "en" => "Traffic exhausted (limited)"],
        "not_renewed" => ["fa" => "تمدید نشده", "en" => "Not renewed"],
        "active" => ["fa" => "فعال", "en" => "Active"],
    ];

    public static function label(string $status, string $lang = "fa"): string
    {
        $lang = $lang === "en" ? "en" : "fa";
        return self::LABELS[$status][$lang] ?? self::LABELS["inactive"][$lang];
    }

    /**
     * Usage-graph ranges (brief §9.4 + user spec 2026-12-07): hourly,
     * daily, 1-month, 3-month, 6-month, 1-year. Restructure 1.1.4 (G7):
     * "hourly" is now a REAL 1-hour window (the backend supports it);
     * the old "hourly" → 6h alias is gone, and 6h is honestly labelled
     * "۶ ساعت اخیر". 6m/1y are real backend ranges too (180d/365d).
     */
    public const RANGES = [
        "hourly" => ["fa" => "ساعتی", "en" => "Hourly", "api" => "hourly"],
        "6h" => ["fa" => "۶ ساعت اخیر", "en" => "Last 6 hours", "api" => "6h"],
        "daily" => ["fa" => "روزانه", "en" => "Daily", "api" => "daily"],
        "2d" => ["fa" => "۲ روز", "en" => "2 days", "api" => "2d"],
        "1m" => ["fa" => "۱ ماه", "en" => "1 month", "api" => "1m"],
        "3m" => ["fa" => "۳ ماه", "en" => "3 months", "api" => "3m"],
        "6m" => ["fa" => "۶ ماه", "en" => "6 months", "api" => "6m"],
        "1y" => ["fa" => "۱ سال", "en" => "1 year", "api" => "1y"],
    ];

    public static function validRange(?string $range): string
    {
        if ($range === null) {
            return "daily";
        }
        $range = strtolower(trim($range));
        if ($range === "ساعتی") {
            $range = "hourly";
        }
        return isset(self::RANGES[$range]) ? $range : "daily";
    }
}
