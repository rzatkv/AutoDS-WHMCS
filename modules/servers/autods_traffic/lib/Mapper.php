<?php
/**
 * AutodsMapper: WHMCS $params → AutoDS payload.
 *
 * Rules (brief §3 and docs/05 §7):
 *  - Only the exact keys AutoDS needs; never dumps clientsdetails wholesale.
 *  - Customer sensitive values travel in the JSON body only (TLS), never in a URL.
 *  - Any value missing in WHMCS is simply absent (AutoDS treats it unknown);
 *    no custom fields are auto-created (requires owner approval).
 *  - CREATE IS IDENTIFIER-ONLY (owner rule, 2026-11-29): the "create" payload
 *    carries only whmcs_service_id, whmcs_client_id, the customer
 *    contact block (display name, email, mobile — email/mobile added by
 *    owner order 2026-12-08) and the configured Monthly Quota (GB)
 *    under provisioning.monthly_quota_gb (owner clarification
 *    2026-12-08: the settings-tab quota must be applied at creation —
 *    without it the backend creates the service with a 1-byte
 *    placeholder quota that shows as 0 GB). No per-service details are
 *    sent at create time; the admin enters them later in the addon
 *    Services tab (or maps them from WHMCS custom fields in the
 *    field-mapping settings).
 *  - DATE OF BIRTH IS NEVER SENT (owner order 2026-12-08): no dob key
 *    exists anywhere in this mapper or in the module's hooks — the backend
 *    birth_date is optional (required=False, nullable) and is only ever
 *    set from the AutoDS panel's own customer form.
 *  - Restructure 1.1.4 (G4): the product's ConfigOptions contain ONLY the
 *    default monthly quota. The dead provisioning keys (physical
 *    interface, VLAN, IP range, NfSen source) and the whole hardware
 *    block (server model, CPU, RAM, disk, iLO) were removed — the backend
 *    never read them. The per-service fields live in the service record,
 *    not in the product options.
 */
class AutodsMapper
{
    /** Map a WHMCS billing cycle to the AutoDS canonical value. */
    public static function billingCycle(?string $whmcsCycle): string
    {
        return match (strtolower((string)$whmcsCycle)) {
            "monthly", "1 months" => "monthly",
            "quarterly", "3 months" => "quarterly",
            "semiannually", "6 months" => "semiannual",
            "annually", "12 months" => "annual",
            default => "monthly",
        };
    }

    /** Map a WHMCS domainstatus to AutoDS service status. */
    public static function status(?string $whmcsStatus): string
    {
        return match (strtolower((string)$whmcsStatus)) {
            "active" => "active",
            "suspended" => "suspended",
            "terminated", "cancelled" => "terminated",
            "pending" => "pending",
            default => "pending",
        };
    }

    /** Customer type is decided by the WHMCS data present. */
    public static function customerType(array $clientsdetails): string
    {
        $company = trim((string)($clientsdetails["companyname"] ?? ""));
        if ($company !== "") {
            return "legal_entity";
        }
        $name = trim((string)($clientsdetails["firstname"] ?? "") . " " . (string)($clientsdetails["lastname"] ?? ""));
        return $name !== "" ? "individual" : "unknown";
    }

    /** Grab a custom field value by name (custom fields require owner approval to create). */
    public static function customField(array $params, string $name): ?string
    {
        $value = $params["customfields"][$name] ?? null;
        if ($value === null || $value === "") {
            return null;
        }
        return (string)$value;
    }

    /** Build the payload for one module action. */
    public static function payloadFor(string $action, array $params): array
    {
        $c = $params["clientsdetails"] ?? [];
        $cfg = $params["configoptions"] ?? [];

        // service + customer identity
        $payload = [
            "whmcs_service_id" => (int)($params["serviceid"] ?? 0),
            "whmcs_client_id" => (int)($params["userid"] ?? 0),
            "customer" => [
                "display_name" => trim((string)($c["firstname"] ?? "") . " " . (string)($c["lastname"] ?? "")),
                "email" => (string)($c["email"] ?? ""),
                // phonenumber exists on tblclients; treat as optional mobile proxy
                "mobile" => (string)($c["phonenumber"] ?? ""),
                "customer_type" => self::customerType($c),
            ],
            "service" => [
                "package" => (string)($params["domain"] ?? $params["configoption1"] ?? ""),
                "product_name" => (string)($params["configoption1"] ?? ""),
                "billing_cycle" => self::billingCycle($params["billingcycle"] ?? null),
                "registration_date" => (string)($params["regdate"] ?? $params["clientsdetails"]["datecreated"] ?? ""),
                "next_due_date" => (string)($params["nextduedate"] ?? ""),
                "termination_date" => (string)($params["termination_date"] ?? ""),
                "whmcs_status" => self::status($params["domainstatus"] ?? null),
            ],
            "provisioning" => [
                // Restructure 1.1.4 (G4): ONLY the monthly quota survives
                // here — it is the package-change value (ChangePackage)
                // and the "Sync now" value. The other provisioning keys
                // (physical interface, VLAN, IP range, NfSen source) and
                // the hardware block were removed: the backend never read
                // them, and the per-service fields now live in the service
                // record (addon Services tab / field mapping).
                "monthly_quota_gb" => (int)($cfg["سهمیه ماهانه ترافیک (GB)"] ?? $cfg["Monthly Quota (GB)"] ?? $params["configoption1"] ?? 0),
            ],
            "customer_group" => (string)($c["clientgroup"] ?? ($c["groupid"] ?? "")),
        ];

        // company / legal-entity data — only from custom fields that the owner
        // has approved (docs/05 §11); absent keys stay absent.
        if ($payload["customer"]["customer_type"] === "legal_entity") {
            foreach ([
                "Company National ID" => "national_id",
                "Economic Code" => "economic_code",
                "Registration Number" => "registration_number",
                "Tax ID" => "tax_id",
                "Representative Name" => "representative_name",
                "Representative Mobile" => "representative_mobile",
            ] as $field => $key) {
                $value = self::customField($params, $field);
                if ($value !== null) {
                    $payload["customer"]["legal_entity"][$key] = $value;
                }
            }
            $payload["customer"]["legal_entity"]["organisation_name"] =
                (string)($c["companyname"] ?? "");
        }

        // per-action trims
        switch ($action) {
            case "create":
                // IDENTIFIER-ONLY CREATION (owner rule, 2026-11-29): creation is
                // NOT automatic provisioning. At create time WHMCS sends the
                // service/client identity plus the customer contact block
                // (display name, email, mobile — email/mobile added by owner
                // order 2026-12-08) so AutoDS can create the identifier
                // (public id) and the customer record with contact details.
                // The configured Monthly Quota (GB) IS sent here, under
                // provisioning.monthly_quota_gb — the same key _sync reads
                // (owner clarification 2026-12-08): the backend applies it
                // at creation instead of the 1-byte placeholder quota that
                // displayed as 0 GB. No per-service details are sent here —
                // the admin fills those in later in the addon Services tab
                // (or via field mapping).
                // Date of birth is NEVER sent (owner order 2026-12-08):
                // the backend birth_date is optional and is only ever set
                // from the AutoDS panel's own customer form.
                // See README.md ("Identifier-only creation").
                $payload = [
                    "whmcs_service_id" => $payload["whmcs_service_id"],
                    "whmcs_client_id" => $payload["whmcs_client_id"],
                    "customer" => [
                        "display_name" => $payload["customer"]["display_name"],
                        "email" => $payload["customer"]["email"],
                        "mobile" => $payload["customer"]["mobile"],
                    ],
                    "provisioning" => [
                        "monthly_quota_gb" => $payload["provisioning"]["monthly_quota_gb"],
                    ],
                ];
                break;
            case "sync":
                break; // full payload (explicit admin "Sync now" action)
            case "renew":
                $payload = [
                    "whmcs_service_id" => $payload["whmcs_service_id"],
                    "whmcs_client_id" => $payload["whmcs_client_id"],
                    "next_due_date" => $payload["service"]["next_due_date"],
                    "billing_cycle" => $payload["service"]["billing_cycle"],
                    "whmcs_status" => $payload["service"]["whmcs_status"],
                ];
                break;
            case "change_package":
                $payload = [
                    "whmcs_service_id" => $payload["whmcs_service_id"],
                    "package" => $payload["provisioning"]["monthly_quota_gb"],
                    "billing_cycle" => $payload["service"]["billing_cycle"],
                    "next_due_date" => $payload["service"]["next_due_date"],
                ];
                break;
            case "suspend":
            case "unsuspend":
            case "terminate":
                $payload = [
                    "whmcs_service_id" => $payload["whmcs_service_id"],
                    "whmcs_client_id" => $payload["whmcs_client_id"],
                    "whmcs_status" => $payload["service"]["whmcs_status"],
                ];
                if ($action === "terminate" && !empty($payload["service"]["termination_date"])) {
                    $payload["termination_date"] = $payload["service"]["termination_date"];
                }
                break;
            case "reset_quota":
            case "dry_run":
                $payload = [
                    "whmcs_service_id" => $payload["whmcs_service_id"],
                ];
                break;
        }
        return $payload;
    }
}
