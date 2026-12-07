<?php
/**
 * Webhooks settings — BOTH directions (brief §9.17).
 *
 * INCOMING (AutoDS -> WHMCS usage push; the brief calls this direction
 * "outbound" from the AutoDS side — same flow, opposite naming): the
 * receiver URL below is what the admin copies into the AutoDS outbound
 * webhook settings, with the expected event, the signing scheme and the
 * sync interval (default 5 min, 1–60). The receiver itself is
 * modules/addons/autods_addon/webhook.php.
 *
 * OUTGOING (WHMCS -> AutoDS event push; the brief calls this "inbound"
 * from the AutoDS side): service purchased / cancelled / suspended and
 * client updated are POSTed to the AutoDS inbound endpoint
 * (POST /api/v1/webhooks/inbound), HMAC-signed with the shared secret.
 *
 * At the bottom: the DELIVERY LOG for both directions (direction, event,
 * target/source, status, attempts, timestamp). Every delivery is also a
 * categorized log row (category "webhook", see the Logs page).
 */
use WHMCS\Config\Setting;

// Self-healing (1.1.2): create the settings + delivery-log tables on
// first view when activation never created them (the 1.1.1 guard bug).
AutodsModuleSettings::ensureTable();
AutodsWebhookDeliveries::ensureTable();

$systemUrl = "";
try {
    // Documented WHMCS class API for a system setting (replaces the
    // direct tblconfiguration read).
    $value = Setting::getValue("SystemURL");
    $systemUrl = $value !== null ? rtrim((string)$value, "/") : "";
} catch (\Throwable $ignored) {
    // fall through to the host-based fallback
}
if ($systemUrl === "") {
    $scheme = (!empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off") ? "https" : "http";
    $systemUrl = $scheme . "://" . (string)($_SERVER["HTTP_HOST"] ?? "your-whmcs-host");
}
$receiverUrl = $systemUrl . "/modules/addons/autods_addon/webhook.php";
$inboundEnabled = AutodsModuleSettings::isInboundWebhookEnabled();
$syncInterval = AutodsModuleSettings::getSyncIntervalMinutes();
$outboundEnabled = AutodsModuleSettings::isOutboundWebhookEnabled();
$outboundUrl = AutodsModuleSettings::getOutboundUrl();
$outboundUrlConfigured = trim((string)(AutodsModuleSettings::get("webhook_outbound_url", "") ?? "")) !== "";
$secretOverrideSet = AutodsModuleSettings::getOutboundSecretOverride() !== "";
$dirFilter = $_GET["dir"] ?? "";
if (!in_array($dirFilter, ["inbound", "outbound"], true)) {
    $dirFilter = "";
}
$deliveries = AutodsWebhookDeliveries::list($dirFilter === "" ? null : $dirFilter, 50);
?>
<div class="autods-webhooks">
    <div class="autods-logs-header">
        <h3>وب‌هوک‌ها — هر دو جهت</h3>
        <p>پوش مصرف و رویدادها میان AutoDS و WHMCS، با همان امضای HMAC که در API موجود است.</p>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading"><strong>ورودی — AutoDS → WHMCS (پوش مصرف، هر <?= (int)$syncInterval ?> min)</strong></div>
        <div class="panel-body">
            <form method="post" action="addonmodules.php?module=autods_addon&action=webhooks">
                <input type="hidden" name="autods_save_webhooks_incoming" value="1">
                <p>این آدرس را در <strong>تنظیمات وب‌هوک خروجی پنل AutoDS</strong> (آدرس مقصد):</p>
                <div class="input-group" style="max-width: 720px;">
                    <input type="text" class="form-control" readonly value="<?= htmlspecialchars($receiverUrl) ?>" onclick="this.select();">
                    <span class="input-group-btn"><button type="button" class="btn btn-default" onclick="navigator.clipboard && navigator.clipboard.writeText('<?= htmlspecialchars(addslashes($receiverUrl), ENT_QUOTES) ?>');">کپی</button></span>
                </div>
                <p class="text-muted" style="margin-top: 8px;">
                    رویداد مورد انتظار: <code>usage.push</code> (یک تحویل به‌ازای هر سرویس/مشتری، بدنهٔ JSON شامل
                    <code>service_public_id</code> / <code>whmcs_service_id</code>, <code>whmcs_client_id</code>,
                    <code>bytes_total</code> برای پنجرهٔ مصرف، <code>window_start</code>/<code>window_end</code>).<br>
                    امضا: <code>HMAC-SHA256(secret, "POST|&lt;path&gt;|&lt;timestamp&gt;|&lt;nonce&gt;|&lt;sha256(body)&gt;")</code>
                    in headers <code>X-AutoDS-Timestamp</code> / <code>X-AutoDS-Nonce</code> / <code>X-AutoDS-Signature</code>;
                    timestamp ‎±۳۰۰ ثانیه، نانس تکراری رد می‌شود. رمز، module API secret from the module settings.
                    Signature failures are rejected (fail closed) and logged under category “webhook”.
                </p>
                <label><input type="checkbox" name="inbound_enabled" value="1" <?= $inboundEnabled ? "checked" : "" ?>> پذیرش پوش‌های مصرف ورودی</label><br>
                <label style="margin-top: 8px;">فاصلهٔ پوش مصرف (دقیقه، ۱ تا ۶۰، پیش‌فرض ۵)
                    <input type="number" name="sync_interval_minutes" class="form-control input-sm" style="display: inline-block; width: 90px;" min="1" max="60" value="<?= (int)$syncInterval ?>">
                </label>
                <p class="text-muted">این فاصله سمت AutoDS تنظیم می‌شود — همین مقدار را در تنظیمات AutoDS هم بگذارید تا دو طرف یکی باشند.</p>
                <button type="submit" class="btn btn-primary btn-sm">ذخیرهٔ تنظیمات ورودی</button>
            </form>
        </div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading"><strong>خروجی — WHMCS → AutoDS (پوش رویداد به POST /api/v1/webhooks/inbound)</strong></div>
        <div class="panel-body">
            <form method="post" action="addonmodules.php?module=autods_addon&action=webhooks">
                <input type="hidden" name="autods_save_webhooks_outgoing" value="1">
                <label><input type="checkbox" name="outbound_enabled" value="1" <?= $outboundEnabled ? "checked" : "" ?>> فعال‌سازی پوش رویدادهای خروجی</label>
                <div style="margin-top: 10px;">
                    <label>آدرس اندپوینت ورودی AutoDS</label>
                    <input type="url" name="outbound_url" class="form-control" style="max-width: 720px;" placeholder="<?= htmlspecialchars($outboundUrl) ?>" value="<?= $outboundUrlConfigured ? htmlspecialchars($outboundUrl) : "" ?>">
                    <p class="text-muted">خالی بگذارید تا از آدرس پایهٔ API در تنظیمات ماژول ساخته شود (<?= htmlspecialchars($outboundUrl) ?>).</p>
                </div>
                <div>
                    <label>رمز امضا (بازنویسی)</label>
                    <input type="password" name="outbound_secret" class="form-control" style="max-width: 720px;" placeholder="<?= $secretOverrideSet ? "override is set — leave empty to keep it" : "leave empty to use the module API secret" ?>" value="">
                    <p class="text-muted">خالی = نگه داشتن مقدار فعلی (<?= $secretOverrideSet ? "an override is set" : "the module API secret from module settings" ?>). فقط وقتی AutoDS رمز وب‌هوک دیگری می‌خواهد تنظیمش کنید.</p>
                    <?php if ($secretOverrideSet): ?><label><input type="checkbox" name="clear_secret_override" value="1"> حذف بازنویسی (بازگشت به رمز API ماژول)</label><?php endif; ?>
                </div>
                <label>رویدادهای ارسالی</label>
                <div>
                    <?php foreach (AutodsModuleSettings::OUTBOUND_EVENTS as $ev): ?>
                    <label style="margin-inline-end: 16px;"><input type="checkbox" name="event_<?= $ev ?>" value="1" <?= AutodsModuleSettings::isOutboundEventEnabled($ev) ? "checked" : "" ?>>
                        <?= htmlspecialchars(AutodsModuleSettings::OUTBOUND_EVENT_LABELS[$ev]["fa"]) ?> / <?= htmlspecialchars(AutodsModuleSettings::OUTBOUND_EVENT_LABELS[$ev]["en"]) ?> (<code><?= $ev ?></code>)</label><br>
                    <?php endforeach; ?>
                </div>
                <p class="text-muted">امضا: same scheme as the WHMCS API (<code>X-AutoDS-Timestamp</code> / <code>X-AutoDS-Nonce</code> / <code>X-AutoDS-Signature</code> over <code>POST|path|timestamp|nonce|sha256(body)</code>)، حداکثر ۳ تلاش با فاصلهٔ تدریجی. هر ارسال با دستهٔ «webhook» لاگ می‌شود.</p>
                <button type="submit" class="btn btn-primary btn-sm">ذخیرهٔ تنظیمات خروجی</button>
            </form>
            <form method="post" action="addonmodules.php?module=autods_addon&action=webhooks" style="margin-top: 10px;">
                <input type="hidden" name="autods_test_webhook" value="1">
                <button type="submit" class="btn btn-default btn-sm" <?= $outboundEnabled ? "" : "disabled" ?>>Test send (webhook.test)</button>
                <?php if (!$outboundEnabled): ?><span class="text-muted">Enable outgoing pushes first.</span><?php endif; ?>
            </form>
        </div>
    </div>

    <h4>لاگ تحویل — هر دو جهت</h4>
    <div class="btn-group" style="margin-bottom: 10px;">
        <a href="addonmodules.php?module=autods_addon&action=webhooks" class="btn btn-sm <?= $dirFilter === "" ? "btn-primary" : "btn-default" ?>">Both</a>
        <a href="addonmodules.php?module=autods_addon&action=webhooks&dir=inbound" class="btn btn-sm <?= $dirFilter === "inbound" ? "btn-primary" : "btn-default" ?>">Incoming (AutoDS → WHMCS)</a>
        <a href="addonmodules.php?module=autods_addon&action=webhooks&dir=outbound" class="btn btn-sm <?= $dirFilter === "outbound" ? "btn-primary" : "btn-default" ?>">Outgoing (WHMCS → AutoDS)</a>
    </div>
    <?php if ($deliveries === []): ?>
        <p class="text-muted">No webhook deliveries yet.</p>
    <?php else: ?>
    <table class="table table-striped">
        <thead><tr><th>Time</th><th>Direction</th><th>Event</th><th>Target / source</th><th>Status</th><th>Attempts</th><th>Detail</th></tr></thead>
        <tbody>
        <?php foreach ($deliveries as $d): ?>
            <tr>
                <td><?= htmlspecialchars($d->created_at) ?></td>
                <td><?= $d->direction === "inbound" ? "Incoming (AutoDS → WHMCS)" : "Outgoing (WHMCS → AutoDS)" ?></td>
                <td><code><?= htmlspecialchars($d->event) ?></code></td>
                <td style="word-break: break-all;"><?= htmlspecialchars($d->target) ?></td>
                <td><span class="label label-<?= $d->status === "success" ? "success" : "danger" ?>"><?= htmlspecialchars($d->status) ?></span></td>
                <td><?= (int)$d->attempts ?></td>
                <td><?= htmlspecialchars($d->detail ?? "") ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</div>
