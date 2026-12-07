<?php
/**
 * Packages page — traffic packages + VAT (brief §9.10–13).
 *
 * The admin defines packages (name, traffic amount, price, active,
 * expiry policy: until end of service period, or no expiry). The 10%
 * VAT toggle lives here too. Prices follow the WHMCS SYSTEM currency
 * (restructure 1.1.4, G12) — there is no module-side currency picker
 * anymore; the current system currency is shown below for reference.
 */
// Self-healing (1.1.2): create the settings + packages tables on first
// view when activation never created them (the 1.1.1 guard bug).
AutodsModuleSettings::ensureTable();
AutodsPackages::ensureTable();

$currency = AutodsModuleSettings::getCurrency();
$vatEnabled = AutodsModuleSettings::isVatEnabled();
$editId = (int)($_GET["edit"] ?? 0);
$editPackage = $editId > 0 ? AutodsPackages::get($editId) : null;
$packages = AutodsPackages::all();
?>
<div class="autods-packages">
    <h3>پکیج‌های ترافیک و مالیات</h3>

    <div class="panel panel-default">
        <div class="panel-heading"><strong>مالیات و ارز</strong></div>
        <div class="panel-body">
            <form method="post" action="addonmodules.php?module=autods_addon&action=packages" class="form-inline">
                <input type="hidden" name="autods_save_settings" value="1">
                <label style="margin-inline-start: 16px;">
                    <input type="checkbox" name="vat_enabled" value="1" <?= $vatEnabled ? "checked" : "" ?>>
                    افزودن ۱۰٪ مالیات بر ارزش افزوده به مبالغ پکیج‌ها
                </label>
                <button type="submit" class="btn btn-primary btn-sm">ذخیرهٔ تنظیمات</button>
            </form>
            <p class="text-muted">وقتی مالیات روشن است، مبالغ نمایش و کسر شامل ۱۰٪ مالیات است و تفکیک، ردیف مالیات را نشان می‌دهد. قیمت پکیج‌ها به ارز پیش‌فرض WHMCS است: <strong><?= $currency !== null ? htmlspecialchars(AutodsModuleSettings::currencyLabel($currency)) . " (" . htmlspecialchars($currency) . ")" : "تنظیم نشده است — در WHMCS یک ارز پیش‌فرض انتخاب کنید (Setup → Payments → Currencies)" ?></strong></p>
        </div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading"><strong>نمایش به مشتری — چه چیزهایی دیده شود</strong></div>
        <div class="panel-body">
            <p class="text-muted">سه کلید جداگانه (پیش‌فرض: روشن). وقتی کلیدی خاموش است، آن بخش اصلاً برای مشتری رندر نمی‌شود — نه بخش، نه پوستهٔ خالی — و داده‌اش به ناحیهٔ کاربری نمی‌رود. توجه: این کلیدها فقط رندر سمت ماژول را کنترل می‌کنند؛ پنل AutoDS هم گیت خودش را دارد (show_usage_graph) — اگر ادمین پنل نمودار مصرف را پنهان کرده باشد، مشتری آن را نمی‌بیند حتی اگر کلید اینجا روشن باشد.</p>
            <form method="post" action="addonmodules.php?module=autods_addon&action=packages">
                <input type="hidden" name="autods_save_visibility" value="1">
                <label style="display: block;"><input type="checkbox" name="show_usage_graph" value="1" <?= AutodsModuleSettings::isShowUsageGraph() ? "checked" : "" ?>> نمودار مصرف برای مشتری نشان داده شود</label>
                <label style="display: block;"><input type="checkbox" name="show_usage_log" value="1" <?= AutodsModuleSettings::isShowUsageLog() ? "checked" : "" ?>> لاگ مصرف برای مشتری نشان داده شود</label>
                <label style="display: block;"><input type="checkbox" name="show_purchase_log" value="1" <?= AutodsModuleSettings::isShowPurchaseLog() ? "checked" : "" ?>> لاگ خریدها برای مشتری نشان داده شود</label>
                <button type="submit" class="btn btn-primary btn-sm" style="margin-top: 8px;">ذخیرهٔ نمایش</button>
            </form>
        </div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading"><strong><?= $editPackage ? "ویرایش پکیج" : "افزودن پکیج" ?></strong></div>
        <div class="panel-body">
            <form method="post" action="addonmodules.php?module=autods_addon&action=packages" class="form-inline">
                <input type="hidden" name="autods_save_package" value="1">
                <input type="hidden" name="package_id" value="<?= $editPackage ? (int)$editPackage->id : 0 ?>">
                <input type="text" name="name" class="form-control input-sm" placeholder="نام پکیج" value="<?= $editPackage ? htmlspecialchars($editPackage->name) : "" ?>" required>
                <input type="number" step="0.01" min="0.01" name="traffic_gb" class="form-control input-sm" placeholder="ترافیک (GB)" value="<?= $editPackage ? htmlspecialchars((string)$editPackage->traffic_gb) : "" ?>" required>
                <input type="number" step="0.01" min="0" name="price" class="form-control input-sm" placeholder="قیمت پایه" value="<?= $editPackage ? htmlspecialchars((string)$editPackage->price) : "" ?>" required>
                <?php // Restructure 1.1.4 (G5): the expiry-policy control —
                      // the save handler already read $_POST["expiry_policy"]
                      // but the form never sent it, so every package got the
                      // default "period". Current value selected in edit mode. ?>
                <label>انقضا
                    <select name="expiry_policy" class="form-control input-sm">
                        <option value="period" <?= !$editPackage || ($editPackage->expiry_policy ?? "period") === "period" ? "selected" : "" ?>>تا پایان دورهٔ سرویس</option>
                        <option value="none" <?= $editPackage && ($editPackage->expiry_policy ?? "period") === "none" ? "selected" : "" ?>>بدون انقضا</option>
                    </select>
                </label>
                <label><input type="checkbox" name="active" value="1" <?= !$editPackage || $editPackage->active ? "checked" : "" ?>> فعال</label>
                <button type="submit" class="btn btn-primary btn-sm"><?= $editPackage ? "ذخیرهٔ تغییرات" : "افزودن پکیج" ?></button>
                <?php if ($editPackage): ?><a href="addonmodules.php?module=autods_addon&action=packages" class="btn btn-default btn-sm">انصراف</a><?php endif; ?>
            </form>
        </div>
    </div>

    <table class="table table-striped">
        <thead><tr><th>شناسه</th><th>نام</th><th>ترافیک (GB)</th><th>قیمت پایه</th><th>مالیات (۱۰٪)</th><th>جمع</th><th>انقضا</th><th>وضعیت</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($packages as $pkg): ?>
            <?php $bd = AutodsPackages::breakdown($pkg); ?>
            <tr>
                <td><?= (int)$pkg->id ?></td>
                <td><?= htmlspecialchars($pkg->name) ?></td>
                <td><?= htmlspecialchars((string)$pkg->traffic_gb) ?></td>
                <td><?= htmlspecialchars((string)$bd["base"]) ?> <?= htmlspecialchars(AutodsModuleSettings::currencyLabel()) ?></td>
                <td><?= $bd["vat_rate"] > 0 ? htmlspecialchars((string)$bd["vat"]) . " " . htmlspecialchars(AutodsModuleSettings::currencyLabel()) : "—" ?></td>
                <td><strong><?= htmlspecialchars((string)$bd["total"]) ?> <?= htmlspecialchars(AutodsModuleSettings::currencyLabel()) ?></strong></td>
                <td><?= ($pkg->expiry_policy ?? "period") === "none" ? "بدون انقضا" : "تا پایان دورهٔ سرویس" ?></td>
                <td><span class="label label-<?= $pkg->active ? "success" : "default" ?>"><?= $pkg->active ? "فعال" : "غیرفعال" ?></span></td>
                <td>
                    <a href="addonmodules.php?module=autods_addon&action=packages&edit=<?= (int)$pkg->id ?>" class="btn btn-default btn-xs">ویرایش</a>
                    <form method="post" action="addonmodules.php?module=autods_addon&action=packages" style="display: inline;" onsubmit="return confirm('این پکیج حذف شود؟');">
                        <input type="hidden" name="autods_delete_package" value="1">
                        <input type="hidden" name="package_id" value="<?= (int)$pkg->id ?>">
                        <button type="submit" class="btn btn-danger btn-xs">حذف</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if ($packages === []): ?>
            <tr><td colspan="9" class="text-muted">هنوز پکیجی نیست — اولین پکیج را از فرم بالا اضافه کنید.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</div>
