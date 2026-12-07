<?php
/**
 * Finance view (مالی) — traffic purchases per customer/server, totals and
 * remaining-traffic estimates. READ-ONLY over the module's own tables
 * (mod_autods_traffic_records + mod_autods_service_records). Local-first:
 * the module always stores purchases locally, so this view never needs
 * the API. No pricing logic here — just reporting what was charged.
 */
use WHMCS\Database\Capsule;

AutodsTrafficRecords::ensureTable();
AutodsServiceRecords::ensureTable();

$purchaseRows = [];
try {
    $purchaseRows = Capsule::table(AutodsTrafficRecords::TABLE)
        ->where("kind", "purchase")->orderByDesc("id")->limit(300)->get()->all();
} catch (\Throwable $ignored) {
}
$services = [];
try {
    foreach (AutodsServiceRecords::all(500) as $rec) {
        $services[(int)$rec->whmcs_service_id] = $rec;
    }
} catch (\Throwable $ignored) {
}

// customer names (read-only from WHMCS clients table)
$clients = [];
try {
    foreach (Capsule::table("tblclients")->get(["id", "firstname", "lastname", "companyname"]) as $c) {
        $name = trim($c->firstname . " " . $c->lastname);
        if ($c->companyname) { $name .= " (" . $c->companyname . ")"; }
        $clients[(int)$c->id] = $name !== "" ? $name : ("#" . $c->id);
    }
} catch (\Throwable $ignored) {
}

$totalCharged = 0.0; $totalGb = 0.0; $currencySeen = "";
$perService = [];
foreach ($purchaseRows as $row) {
    $totalCharged += (float)$row->amount_charged;
    $totalGb += (float)$row->amount_gb;
    $currencySeen = $row->currency ?: $currencySeen;
    $sid = (int)$row->whmcs_service_id;
    if (!isset($perService[$sid])) {
        $perService[$sid] = ["gb" => 0.0, "charged" => 0.0, "currency" => $row->currency, "client" => (int)$row->whmcs_client_id];
    }
    $perService[$sid]["gb"] += (float)$row->amount_gb;
    $perService[$sid]["charged"] += (float)$row->amount_charged;
}
?>
<div class="autods-finance">
    <h3 class="autods-settings-header">مالی خریدهای ترافیک</h3>
    <div class="autods-stats" style="grid-template-columns:repeat(3,minmax(0,1fr));">
        <div class="autods-stat">
            <div><div class="autods-stat-label">مجموع فروش ترافیک</div><div class="autods-stat-value"><?= htmlspecialchars(number_format($totalGb, 2)) ?> GB</div></div>
        </div>
        <div class="autods-stat">
            <div><div class="autods-stat-label">مجموع درآمد</div><div class="autods-stat-value"><?= htmlspecialchars(number_format($totalCharged, 2)) ?> <?= htmlspecialchars($currencySeen ?: AutodsModuleSettings::currencyLabel()) ?></div></div>
        </div>
        <div class="autods-stat">
            <div><div class="autods-stat-label">تعداد سرورهای دارای خرید</div><div class="autods-stat-value"><?= count($perService) ?></div></div>
        </div>
    </div>

    <h4 class="autods-logs-header">به تفکیک سرور (سرویس)</h4>
    <table class="table table-striped">
        <thead><tr><th>سرویس WHMCS</th><th>شناسهٔ AutoDS</th><th>مشتری</th><th>ترافیک خرید (GB)</th><th>مبلغ خرید</th><th>آخرین مصرف (GB)</th><th>مصرف ۳۰روز (GB)</th></tr></thead>
        <tbody>
        <?php foreach ($perService as $sid => $agg): $rec = $services[$sid] ?? null; ?>
            <tr>
                <td>#<?= $sid ?></td>
                <td><?= $rec ? htmlspecialchars($rec->autods_service_id) : "—" ?></td>
                <td><?= htmlspecialchars($clients[(int)$agg["client"]] ?? ("#" . $agg["client"])) ?></td>
                <td><?= htmlspecialchars(number_format($agg["gb"], 2)) ?></td>
                <td><?= htmlspecialchars(number_format($agg["charged"], 2)) ?> <?= htmlspecialchars($agg["currency"] ?: "") ?></td>
                <td><?= $rec && $rec->last_usage_gb !== null ? htmlspecialchars(number_format((float)$rec->last_usage_gb, 2)) : "—" ?></td>
                <td><?= $rec && $rec->last_usage_at ? htmlspecialchars(substr((string)$rec->last_usage_at, 0, 16)) : "—" ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if ($perService === []): ?><tr><td colspan="7" class="text-muted">هنوز خریدی ثبت نشده است.</td></tr><?php endif; ?>
        </tbody>
    </table>

    <h4 class="autods-logs-header">ریز خریدها (۳۰۰ مورد آخر)</h4>
    <table class="table table-condensed">
        <thead><tr><th>تاریخ</th><th>مشتری</th><th>سرویس</th><th>بسته</th><th>GB</th><th>مبلغ</th><th>انقضا</th><th>منبع</th></tr></thead>
        <tbody>
        <?php foreach ($purchaseRows as $row): ?>
            <tr>
                <td><?= htmlspecialchars((string)$row->created_at) ?></td>
                <td><?= htmlspecialchars($clients[(int)$row->whmcs_client_id] ?? ("#" . $row->whmcs_client_id)) ?></td>
                <td>#<?= (int)$row->whmcs_service_id ?><?= isset($services[(int)$row->whmcs_service_id]) ? " (" . htmlspecialchars($services[(int)$row->whmcs_service_id]->autods_service_id) . ")" : "" ?></td>
                <td><?= htmlspecialchars((string)$row->package_name) ?></td>
                <td><?= htmlspecialchars(number_format((float)$row->amount_gb, 2)) ?></td>
                <td><?= htmlspecialchars(number_format((float)$row->amount_charged, 2)) ?> <?= htmlspecialchars((string)$row->currency) ?></td>
                <td><?= $row->expires_at ? htmlspecialchars((string)$row->expires_at) : "تا پایان دورهٔ سرویس" ?></td>
                <td><?= $row->source === "api" ? "API" : "محلی" ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if ($purchaseRows === []): ?><tr><td colspan="8" class="text-muted">هنوز خریدی ثبت نشده است.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>
