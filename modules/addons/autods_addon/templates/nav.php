<?php
/**
 * Addon navigation (shared by all addon pages).
 * $action is set by autods_addon_output(); the Panel link only appears
 * when the admin iframe template exists in this copy.
 */
$autods_nav = [
    "queue" => "صف خروجی",
    "services" => "سرویس‌ها",
    "packages" => "پکیج‌ها",
    "logs" => "لاگ‌ها",
    "webhooks" => "وب‌هوک‌ها",
    // Restructure 1.1.4 (item 2): the settings tab is now "settings +
    // connection test" — opening it runs a real GET /whmcs/ping.
    "settings" => "تنظیمات و تست اتصال",
];
if (file_exists(__DIR__ . "/panel.php")) {
    $autods_nav["panel"] = "پنل";
}
$autods_nav["help"] = "راهنما";
$autods_nav["about"] = "درباره";
?>
<?php if (!empty($autods_notice)): ?>
<div class="alert alert-info autods-notice"><?= htmlspecialchars($autods_notice) ?></div>
<?php endif; ?>
<div class="autods-nav btn-group" style="margin-bottom: 14px;">
<?php foreach ($autods_nav as $key => $label): ?>
    <a href="addonmodules.php?module=autods_addon&action=<?= $key ?>"
       class="btn btn-sm <?= ($action === $key || ($action === "" && $key === "queue")) ? "btn-primary" : "btn-default" ?>"><?= htmlspecialchars($label) ?></a>
<?php endforeach; ?>
</div>
