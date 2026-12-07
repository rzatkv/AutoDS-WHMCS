<?php
/**
 * Queue viewer — uses WHMCS admin-friendly markup (no custom CSS, theme already loaded).
 */
use WHMCS\Database\Capsule;

// Self-healing (1.1.2): create the outbox table on first view when
// activation never created it (the 1.1.1 guard bug) — without this the
// direct query below fatals with 1146 on a fresh/never-activated install.
AutodsOutbox::ensureTable();

$rows = Capsule::table(AutodsOutbox::tableName())
    ->orderByDesc("id")->limit(50)->get();
?>
<table class="table table-striped mt-3">
    <thead><tr><th>شناسه</th><th>اقدام</th><th>سرویس</th><th>وضعیت</th><th>تلاش‌ها</th><th>تلاش بعدی</th><th>آخرین خطا</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $row): ?>
        <tr>
            <td><?= (int)$row->id ?></td>
            <td><?= htmlspecialchars($row->action) ?></td>
            <td><?= (int)$row->serviceid ?></td>
            <td><span class="label label-<?= ['pending' => 'default', 'failed' => 'warning', 'dead' => 'danger', 'done' => 'success'][$row->status] ?? 'default' ?>"><?= ['pending'=>'در انتظار','failed'=>'ناموفق','dead'=>'ازکارافتاده','done'=>'انجام‌شده'][$row->status] ?? htmlspecialchars($row->status) ?></span></td>
            <td><?= (int)$row->attempts ?></td>
            <td><?= htmlspecialchars($row->next_attempt_at ?? '-') ?></td>
            <td><?= htmlspecialchars(substr((string)$row->last_error, 0, 80)) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
