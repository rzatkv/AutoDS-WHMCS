<?php
/**
 * API connection settings — the three keys the module needs to call the
 * AutoDS API (stored in mod_autods_settings, never in the WHMCS server
 * record — working agreement rules 1–6).
 *
 *   autods_api_base_url — AutoDS API base URL, e.g. https://autods.example.com
 *   autods_api_secret   — shared HMAC secret (NEVER displayed back; the
 *                         password field is always empty on load — leaving
 *                         it empty keeps the stored secret)
 *   autods_api_key_id   — API key id (ak_…) sent as the X-API-Key header;
 *                         the backend looks the HMAC secret up by this id
 *
 * Until all three are set the module cannot call the API at all:
 * provisioning throws a clear missing-key message, the DailyCronJob hook
 * logs-and-skips, and autods_addon_client() returns null (the addon
 * panel SSO is unavailable too). The save is all-or-nothing: on any
 * invalid input nothing is written.
 *
 * Reached from the addon navigation ("Settings") or directly:
 * addonmodules.php?module=autods_addon&action=settings
 */
// Self-healing (1.1.2): create the settings table on first view when
// activation never created it (the 1.1.1 guard bug).
AutodsModuleSettings::ensureTable();

$apiBaseUrl = AutodsModuleSettings::getApiBaseUrl();
$apiSecretSet = AutodsModuleSettings::getApiSecret() !== "";
$apiKeyId = AutodsModuleSettings::getApiKeyId();
$allSet = $apiBaseUrl !== "" && $apiSecretSet && $apiKeyId !== "";
?>
<div class="autods-settings">
    <div class="autods-settings-header">
        <h3>تنظیمات اتصال API</h3>
        <p>سه کلیدی که ماژول برای تماس با API پنل AutoDS لازم دارد — یک‌بار اینجا تنظیم کنید؛ همهٔ بخش‌های ماژول (provisioning، کرون، ادان، وب‌هوک‌ها) از همین‌ها استفاده می‌کنند.</p>
    </div>

    <?php if (!$allSet): ?>
    <div class="alert alert-warning"><strong>اتصال API هنوز تنظیم نشده است.</strong>
        تا هر سه مقدار زیر تنظیم نشوند، ماژول نمی‌تواند API پنل را صدا بزند:
        provisioning با پیام واضح «کلید نیست» ناموفق می‌شود، هوک DailyCronJob فقط لاگ می‌کند و رد می‌شود،
        و کلاینت ادان / SSO پنل در دسترس نیستند. هر سه فیلد را پر کنید و ذخیره کنید.</div>
    <?php endif; ?>

    <div class="panel panel-default">
        <div class="panel-heading"><strong>وضعیت فعلی</strong></div>
        <div class="panel-body">
            <table class="table" style="margin-bottom: 0; max-width: 720px;">
                <tbody>
                    <tr>
                        <td style="width: 180px;">آدرس پایهٔ API</td>
                        <td><span class="label label-<?= $apiBaseUrl !== "" ? "success" : "default" ?>"><?= $apiBaseUrl !== "" ? "تنظیم شده" : "تنظیم نشده" ?></span></td>
                        <td><?= $apiBaseUrl !== "" ? htmlspecialchars($apiBaseUrl) : "<span class=\"text-muted\">—</span>" ?></td>
                    </tr>
                    <tr>
                        <td>رمز API (HMAC)</td>
                        <td><span class="label label-<?= $apiSecretSet ? "success" : "default" ?>"><?= $apiSecretSet ? "تنظیم شده" : "تنظیم نشده" ?></span></td>
                        <td><?= $apiSecretSet ? "<span class=\"text-muted\">•••••••• — مقدار هرگز نمایش داده نمی‌شود</span>" : "<span class=\"text-muted\">—</span>" ?></td>
                    </tr>
                    <tr>
                        <td>API key id</td>
                        <td><span class="label label-<?= $apiKeyId !== "" ? "success" : "default" ?>"><?= $apiKeyId !== "" ? "تنظیم شده" : "تنظیم نشده" ?></span></td>
                        <td><?= $apiKeyId !== "" ? htmlspecialchars($apiKeyId) : "<span class=\"text-muted\">—</span>" ?></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading"><strong>مقادیر اتصال</strong></div>
        <div class="panel-body">
            <form method="post" action="addonmodules.php?module=autods_addon&action=settings">
                <input type="hidden" name="autods_save_api_connection" value="1">
                <div style="margin-bottom: 12px;">
                    <label>آدرس پایهٔ API</label>
                    <input type="url" name="api_base_url" class="form-control" style="max-width: 720px;" placeholder="https://autods.example.com" value="<?= htmlspecialchars($apiBaseUrl) ?>" required>
                    <p class="text-muted">آدرس پایهٔ API پنل AutoDS (با http یا https و نام میزبان). پیشوند <code>/api/v1</code> را خود ماژول اضافه می‌کند. اگر در صفحهٔ وب‌هوک‌ها آدرس صریحی نداده باشید، مقصد وب‌هوک خروجی از همین مقدار ساخته می‌شود.</p>
                </div>
                <div style="margin-bottom: 12px;">
                    <label>رمز API (HMAC)</label>
                    <input type="password" name="api_secret" class="form-control" style="max-width: 720px;" placeholder="<?= $apiSecretSet ? "secret is set — leave empty to keep it" : "enter the shared HMAC secret" ?>" value="" autocomplete="new-password">
                    <p class="text-muted">رمز مشترک HMAC برای API پنل AutoDS. هرگز نمایش داده نمی‌شود — خالی بگذارید تا رمز فعلی بماند؛ مقدار جدید وارد کنید تا جایگزین شود.<?= $apiSecretSet ? "" : " هنوز رمزی ذخیره نشده، پس این فیلد الزامی است." ?></p>
                </div>
                <div style="margin-bottom: 12px;">
                    <label>شناسهٔ کلید API</label>
                    <input type="text" name="api_key_id" class="form-control" style="max-width: 720px;" placeholder="ak_…" value="<?= htmlspecialchars($apiKeyId) ?>" required>
                    <p class="text-muted">شناسهٔ کلید API که در پنل AutoDS صادر می‌شود (با <code>ak_</code> شروع می‌شود). در هر تماس به‌عنوان هدر <code>X-API-Key</code> فرستاده می‌شود؛ بک‌اند رمز HMAC را با همین شناسه پیدا می‌کند.</p>
                </div>
                <button type="submit" class="btn btn-primary btn-sm">ذخیرهٔ تنظیمات اتصال</button>
            </form>
        </div>
    </div>

    <p class="text-muted">این مقادیر کجا مصرف می‌شوند: ماژول provisioning (<code>autods_traffic</code>)، هوک کرون روزانه (flush صف خروجی)، کلاینت ادان، SSO پنل ادمین، و فرستنده/گیرندهٔ وب‌هوک. فقط از <code>mod_autods_settings</code> خوانده می‌شوند — هرگز از رکورد سرور WHMCS.</p>
</div>

<style>
.autods-settings-header { background: linear-gradient(135deg, #d946ef 0%, #8b5cf6 100%); color: #fff; border-radius: 18px; padding: 18px 22px; margin-bottom: 16px; box-shadow: 0 8px 32px rgba(139, 92, 246, 0.25); }
.autods-settings-header h3 { margin: 0 0 4px; color: #fff; font-weight: 700; }
.autods-settings-header p { margin: 0; opacity: 0.9; }
</style>
