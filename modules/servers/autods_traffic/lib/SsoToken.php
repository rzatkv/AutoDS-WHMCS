<?php
/**
 * AutodsSso: single-sign-on token for embedding the AutoDS panel in an
 * iframe (client area + admin area) and for the native WHMCS SSO buttons.
 *
 * SSO TOKEN CONTRACT (agreed with the AutoDS backend, 2026-11-29):
 *   token = base64url(JSON {cid, sid, exp}) "." lowercase-hex HMAC-SHA256(secret, payload_base64url)
 *     cid : WHMCS client id (0 = admin session, no client bound)
 *     sid : WHMCS service id
 *     exp : unix timestamp, now + 300 seconds (5 minutes)
 *   The secret is the module's API secret from the module settings
 *   (autods_api_secret) — the SAME secret used for HMAC API auth
 *   in AutodsClient (restructure 1.1.4, item 1: settings first, the
 *   WHMCS server record only as a legacy fallback). It is used only
 *   as the HMAC key: it is never logged, never embedded in the page,
 *   and never sent except inside the token signature (the signature
 *   is not reversible to the secret).
 *   Iframe URL: {panel_url}/#/services?sso=<token>
 *   The backend verifies the token at POST /api/v1/whmcs/sso and then
 *   opens the panel session for that client/service (admin when cid = 0).
 *
 * The token is minted server-side at page render time, so its 5-minute
 * lifetime only has to cover the redirect/iframe load, not the session.
 */
class AutodsSso
{
    /** Default token lifetime in seconds (5 minutes). */
    public const TOKEN_TTL_SECONDS = 300;

    public static function base64urlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), "+/", "-_"), "=");
    }

    /**
     * Mint an SSO token. $clientId is 0 for admin sessions.
     *
     * @return string token (payload_base64url "." hex HMAC-SHA256)
     */
    public static function mint(int $clientId, int $serviceId, string $secret, int $ttlSeconds = self::TOKEN_TTL_SECONDS): string
    {
        $payload = json_encode(
            ["cid" => $clientId, "sid" => $serviceId, "exp" => time() + $ttlSeconds],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        $encoded = self::base64urlEncode((string)$payload);
        $signature = hash_hmac("sha256", $encoded, $secret);
        return $encoded . "." . $signature;
    }

    /** Full iframe/redirect URL for a minted token. */
    public static function panelUrl(string $panelBaseUrl, string $token): string
    {
        return rtrim($panelBaseUrl, "/") . "/#/services?sso=" . urlencode($token);
    }

    /**
     * Resolve the AutoDS panel base URL for a server module $params array.
     * Restructure 1.1.4 (item 1): the URL comes from the module settings
     * first (ModuleSettings::getPanelUrl() — addon config field, else the
     * API base URL origin). The WHMCS server record (scheme + hostname +
     * non-default port) is only the legacy fallback for installs that
     * never filled the settings. Returns null when no host can be derived.
     */
    public static function resolvePanelUrl(array $params): ?string
    {
        // class_exists guard: SsoToken is also required directly by the
        // addon panel template, where ModuleSettings may not be loaded.
        if (class_exists("AutodsModuleSettings")) {
            $url = AutodsModuleSettings::getPanelUrl();
            if ($url !== "") {
                return rtrim($url, "/");
            }
        }
        $host = trim((string)($params["serverhostname"] ?? ""));
        if ($host === "") {
            return null;
        }
        $scheme = (isset($params["serversecure"]) && $params["serversecure"] === "on") ? "https" : "http";
        $port = (int)($params["serverport"] ?? ($scheme === "https" ? 443 : 80));
        $defaultPort = $scheme === "https" ? 443 : 80;
        return $scheme . "://" . $host . ($port !== $defaultPort ? ":" . $port : "");
    }

    /**
     * Build the SSO redirect/iframe URL for a service, or null when it
     * cannot be built (no panel URL or no API secret configured).
     */
    public static function ssoUrlForService(array $params, int $clientId, int $serviceId): ?string
    {
        $panelUrl = self::resolvePanelUrl($params);
        // Settings first, server record only as a legacy fallback.
        $secret = class_exists("AutodsModuleSettings")
            ? AutodsModuleSettings::getApiSecret() : "";
        if ($secret === "") {
            $secret = (string)($params["serverpassword"] ?? "");
        }
        if ($panelUrl === null || $panelUrl === "" || $secret === "") {
            return null;
        }
        return self::panelUrl($panelUrl, self::mint($clientId, $serviceId, $secret));
    }
}
