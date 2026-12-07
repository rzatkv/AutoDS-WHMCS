<?php
/**
 * Field mapping page (نگاشت فیلدها) — per-attribute source selection.
 * $sources / $map are provided by autods_addon_output() before include.
 */
$sources = AutodsFieldMap::sources();
$map = AutodsFieldMap::get();
?>
<div class="autods-fieldmap">
    <h3 class="autods-settings-header">نگاشت فیلدها — هر ویژگی سرویس از کدام فیلد خوانده شود؟</h3>
    <p class="text-muted">
        برای هر ویژگی زیر انتخاب می‌کنید ماژول مقدار را از کجا بخواند:
        از «گزینه‌های محصول» (تنظیمات ماژول محصول)، از «فیلد سفارشی محصول»،
        از «خاصیت سرویس WHMCS»، یا «دستی» (ادمین بعد از خرید در تب سرویس‌ها وارد می‌کند).
        انتخاب شما ذخیره می‌شود و ماژول در ساخت رکورد سرویس، خودش از همان‌جا می‌خواند؛
        ویژگی‌های «دستی» هرگز از روی مقدار ادمین بازنویسی نمی‌شوند.
    </p>
    <form method="post" action="addonmodules.php?module=autods_addon&action=fieldmap">
        <input type="hidden" name="autods_save_fieldmap" value="1">
        <table class="table table-striped mt-3">
            <thead><tr><th style="width:40%">ویژگی</th><th>منبع مقدار</th></tr></thead>
            <tbody>
            <?php foreach (AutodsFieldMap::ATTRS as $attr => $label): ?>
                <tr>
                    <td><?= htmlspecialchars($label) ?></td>
                    <td>
                        <select name="<?= htmlspecialchars($attr) ?>" class="form-control input-sm" style="max-width:420px;">
                            <?php foreach ($sources as $value => $text): ?>
                                <option value="<?= htmlspecialchars($value) ?>"<?= ($map[$attr] ?? "manual") === $value ? " selected" : "" ?>>
                                    <?= htmlspecialchars($text) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <button type="submit" class="btn btn-primary btn-sm">ذخیرهٔ نگاشت</button>
    </form>
    <p class="text-muted mt-3">
        راهنما: برای «Shape» فقط ویژگی‌های Shape (پهنای‌باند و نوع) را نگاشت کنید؛
        بقیهٔ ویژگی‌ها (IP، اینترفیس، iLO، مدل سرور، RAM، هارد، CPU) را می‌توانید
        به فیلدهای سفارشی محصول یا خاصیت‌های سرویس نگاشت کنید، یا «دستی» بگذارید
        تا ادمین در تب سرویس‌ها وارد کند.
    </p>
</div>
