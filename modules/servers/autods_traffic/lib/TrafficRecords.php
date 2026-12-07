<?php
/**
 * AutodsTrafficRecords: EVERY traffic event is recorded (brief §9.14).
 *
 * Preferred path: the Django API POST /whmcs/traffic/records (HMAC,
 * restructure 1.1.4 G13 — the old "/traffic/records" path 405s: the
 * round-3 view there is GET-only with session auth, so records only ever
 * landed in the local table). Fallback: the local table
 * mod_autods_traffic_records, used when the API is unreachable — the
 * record is never lost, and the addon/client-area log views read the
 * local table in that case.
 *
 * Kinds: "purchase" (a traffic package bought) and "usage" (traffic
 * consumed, as reported by the API / NfSen sync). No Shape values are
 * stored here and nothing here is ever rendered with a Shape value.
 */
class AutodsTrafficRecords
{
    public const TABLE = "mod_autods_traffic_records";

    public static function ensureTable(): void
    {
        if (!class_exists(\WHMCS\Database\Capsule::class)) {
            return;
        }
        $schema = \WHMCS\Database\Capsule::schema();
        if ($schema->hasTable(self::TABLE)) {
            if (!$schema->hasColumn(self::TABLE, "expires_at")) {
                $schema->table(self::TABLE, function ($table) {
                    $table->timestamp("expires_at")->nullable();
                });
            }
            return;
        }
        \WHMCS\Database\Capsule::schema()->create(self::TABLE, function ($table) {
            $table->increments("id");
            $table->unsignedInteger("whmcs_service_id");
            $table->unsignedInteger("whmcs_client_id")->nullable();
            $table->string("kind", 20); // purchase|usage
            $table->decimal("amount_gb", 12, 2)->default(0);
            $table->string("package_name", 120)->default("");
            $table->decimal("amount_charged", 14, 2)->nullable();
            $table->string("currency", 10)->nullable();
            $table->string("source", 20)->default("api"); // api|local
            $table->timestamp("expires_at")->nullable(); // package expiry (policy)
            $table->timestamp("created_at")->useCurrent();
            $table->index(["whmcs_service_id", "kind"]);
            $table->index("created_at");
        });
    }

    /**
     * Record one event. Tries the Django API first; on any failure writes
     * the local fallback table and logs the API failure (category errors).
     *
     * @return array ["stored" => "api"|"local", "record" => array]
     */
    public static function record(?AutodsClient $client, int $whmcsServiceId, ?int $whmcsClientId, string $kind, float $amountGb, string $packageName = "", ?float $amountCharged = null, ?string $expiresAt = null): array
    {
        $record = [
            "whmcs_service_id" => $whmcsServiceId,
            "whmcs_client_id" => $whmcsClientId,
            "kind" => $kind,
            "amount_gb" => $amountGb,
            "package_name" => $packageName,
            "amount_charged" => $amountCharged,
            "currency" => AutodsModuleSettings::getCurrency(),
            "expires_at" => $expiresAt,
        ];
        if ($client !== null) {
            try {
                // Restructure 1.1.4 (G13): POST /whmcs/traffic/records —
                // the HMAC endpoint that stores the record (with
                // expires_at) in the panel. The old "/traffic/records"
                // path 405s (GET-only, session auth).
                $client->call("POST", "/whmcs/traffic/records", $record);
                AutodsModuleLog::log($kind === "purchase" ? "purchases" : "usage",
                    "Traffic record sent to AutoDS ({$kind}, {$amountGb} GB)",
                    $whmcsServiceId, $whmcsClientId,
                    ["package" => $packageName, "source" => "api"]);
                return ["stored" => "api", "record" => $record];
            } catch (\Throwable $e) {
                AutodsModuleLog::log("errors",
                    "AutoDS /whmcs/traffic/records unreachable — record kept locally",
                    $whmcsServiceId, $whmcsClientId,
                    ["error" => Redact::text($e->getMessage())]);
            }
        }
        self::storeLocal($record);
        return ["stored" => "local", "record" => $record];
    }

    public static function storeLocal(array $record): void
    {
        try {
            self::ensureTable();
            \WHMCS\Database\Capsule::table(self::TABLE)->insert([
                "whmcs_service_id" => $record["whmcs_service_id"],
                "whmcs_client_id" => $record["whmcs_client_id"],
                "kind" => $record["kind"],
                "amount_gb" => $record["amount_gb"],
                "package_name" => substr((string)$record["package_name"], 0, 120),
                "amount_charged" => $record["amount_charged"],
                "currency" => $record["currency"],
                "expires_at" => $record["expires_at"],
                "source" => "local",
                "created_at" => date("Y-m-d H:i:s"),
            ]);
        } catch (\Throwable $ignored) {
            // a lost local row is still logged in the module log
            AutodsModuleLog::log("errors", "Local traffic record could not be stored",
                $record["whmcs_service_id"] ?? null, $record["whmcs_client_id"] ?? null);
        }
    }

    /**
     * Events for one service (client-area usage + purchase logs). Tries the
     * API first (GET /whmcs/services/<id>/traffic-records), falls back to
     * the local table. Returns rows shaped like the local table.
     */
    public static function forService(?AutodsClient $client, int $whmcsServiceId, ?string $kind = null, int $limit = 100): array
    {
        if ($client !== null) {
            try {
                $path = "/whmcs/services/{$whmcsServiceId}/traffic-records?limit={$limit}";
                if ($kind !== null) {
                    $path .= "&kind=" . urlencode($kind);
                }
                $response = $client->call("GET", $path, null, null, 30);
                if (isset($response["records"]) && is_array($response["records"])) {
                    return $response["records"];
                }
            } catch (\Throwable $ignored) {
                // fall through to the local table
            }
        }
        try {
            $query = \WHMCS\Database\Capsule::table(self::TABLE)
                ->where("whmcs_service_id", $whmcsServiceId);
            if ($kind !== null) {
                $query->where("kind", $kind);
            }
            return $query->orderByDesc("id")->limit($limit)->get()->all();
        } catch (\Throwable $ignored) {
            return [];
        }
    }
}
