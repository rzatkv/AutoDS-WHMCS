<?php
/**
 * Services page — the SEPARATE service-records table (brief §9.1–9.3, §5).
 *
 * Admin-only page: the Shape value (shaped bandwidth + input|output type)
 * is shown and edited HERE, never in any client-area template.
 *
 * Each row: AutoDS service ID (ADS-SRV-YYYY-NNNNNN) mapped to its WHMCS
 * service + client, package, status, interface, router device, بازهٔ IP,
 * interface type, Shape. The edit form fills the subsequent fields; saving
 * a Shape value runs the device check and applies the limit when missing
 * (see autods_addon_handle_post()).
 *
 * The seized reason (round 3, 2026-12-01) is shown and edited HERE ONLY:
 * it is admin-only data from the AutoDS panel and must NEVER appear in a
 * client-area template (overview.tpl / panel.tpl / purchase.tpl) or in any
 * customer-facing payload.
 */
// Self-healing (1.1.2): create the service-records table on first view
// when activation never created it (the 1.1.1 guard bug).
AutodsServiceRecords::ensureTable();

$editId = (int)($_GET["edit"] ?? 0);
$records = AutodsServiceRecords::all();
$editRecord = $editId > 0 ? AutodsServiceRecords::getByWhmcsServiceId($editId) : null;
// Round 3 (2026-12-01): panel-backed option lists — devices +
// interfaces — cached for an hour, with a manual-field fallback when
// the panel is unreachable (see AutodsPanelLists). The service-group
// list is fetched only to know whether the panel answers (the group
// itself is NOT selectable here anymore — restructure 1.1.4, G15: it
// comes from the WHMCS product group and stays in sync with it).
// The remaining-traffic columns below read the same panel numbers
// the panel popup shows (GET /whmcs/services/<id>/usage); the panel
// is the source of truth — no remaining math is done here.
$panelClient = autods_addon_client();
$panelGroups = AutodsPanelLists::serviceGroups($panelClient);
$panelDevices = AutodsPanelLists::devices($panelClient);
$panelListsNote = $panelClient === null
    ? "پنل پیکربندی نشده است — فیلدهای سرویس تا زمان تنظیم سرور پنل، دستی وارد می‌شوند."
    : (($panelGroups === [] && $panelDevices === [])
        ? "پنل در دسترس نیست و لیست ذخیره‌شده‌ای هم نیست — فیلدهای سرویس دستی وارد می‌شوند؛ وقتی پنل پاسخ بدهد خودکار تازه می‌شوند."
        : "");
?>
<div class="autods-services">
    <h3>رکوردهای سرویس <small>— جدول جداگانهٔ mod_autods_service_records</small></h3>
    <p class="text-muted">هر سرویس خریداری‌شده اینجا شناسهٔ AutoDS می‌گیرد و به سرویس/مشتری WHMCS نگاشت می‌شود. فیلدهای زیر را پر کنید؛ ذخیرهٔ مقدار Shape وضعیت محدودیت را روی دستگاه بررسی و در صورت نبود، اعمال می‌کند.</p>

    <form method="post" action="addonmodules.php?module=autods_addon&action=services" class="form-inline" style="margin-bottom: 14px;">
        <input type="hidden" name="autods_create_record" value="1">
        <input type="number" name="whmcs_service_id" class="form-control input-sm" placeholder="شناسهٔ سرویس WHMCS" required>
        <input type="number" name="whmcs_client_id" class="form-control input-sm" placeholder="شناسهٔ مشتری WHMCS" required>
        <input type="text" name="package" class="form-control input-sm" placeholder="پکیج (اختیاری)">
        <button type="submit" class="btn btn-default btn-sm">ثبت رکورد</button>
    </form>
    <?php // Restructure 1.1.4 (G15): no group dropdown here — the group
          // comes from the WHMCS product group and is synced to the panel
          // on creation (WHMCS wins). ?>

    <table class="table table-striped">
        <thead><tr>
            <th>شناسهٔ AutoDS</th><th>سرویس WHMCS</th><th>مشتری</th><th>پکیج</th><th>وضعیت</th>
            <th>اینترفیس</th><th>دستگاه روتر</th><th>بازهٔ IP</th><th>نوع اینترفیس</th><th>Shape (فقط ادمین)</th><th>دلیل توقیف (فقط ادمین)</th>
            <th>گروه سرویس</th><th>خرید (GB)</th><th>مصرف (GB)</th><th>باقیمانده (GB)</th><th>مبنای محاسبه</th><th></th>
        </tr></thead>
        <tbody>
        <?php foreach ($records as $row): ?>
            <?php $usage = AutodsPanelLists::usageForService($panelClient, (int)$row->whmcs_service_id); ?>
            <tr>
                <td><code><?= htmlspecialchars($row->autods_service_id) ?></code></td>
                <td><?= (int)$row->whmcs_service_id ?></td>
                <td><?= (int)$row->whmcs_client_id ?></td>
                <td><?= htmlspecialchars($row->package) ?></td>
                <td><span class="label label-<?= ["active" => "success", "activating" => "warning", "limited" => "danger", "not_renewed" => "warning", "inactive" => "default"][$row->status] ?? "default" ?>"><?= htmlspecialchars(AutodsStatusLabels::label((string)$row->status, "fa")) ?></span></td>
                <td><?= htmlspecialchars($row->interface_name ?: "—") ?></td>
                <td><?= htmlspecialchars($row->router_device ?: "—") ?></td>
                <td><?= htmlspecialchars($row->ip_range ?: "—") ?></td>
                <td><?= htmlspecialchars($row->interface_type ?: "—") ?></td>
                <td><?= $row->shaped_bandwidth_mbps !== null ? htmlspecialchars((string)$row->shaped_bandwidth_mbps) . " Mbps (" . htmlspecialchars((string)$row->shape_type) . ")" : "—" ?></td>
                <td><?= !empty($row->seized_reason) ? htmlspecialchars((string)$row->seized_reason) : "—" ?></td>
                <td><?= !empty($row->service_group_name) ? htmlspecialchars((string)$row->service_group_name) : "—" ?></td>
                <td><?= $usage !== null ? htmlspecialchars((string)($usage["quotaGb"] ?? "—")) : "—" ?></td>
                <td><?= $usage !== null ? htmlspecialchars((string)($usage["usedGb"] ?? "—")) : "—" ?></td>
                <td><?= $usage !== null ? htmlspecialchars((string)($usage["remainingGb"] ?? "—")) : "—" ?></td>
                <td><?= $usage !== null ? htmlspecialchars(AutodsPanelLists::basisLabelFa(is_array($usage["traffic_basis"] ?? null) ? $usage["traffic_basis"] : null)) : "—" ?></td>
                <td><a href="addonmodules.php?module=autods_addon&action=services&edit=<?= (int)$row->whmcs_service_id ?>" class="btn btn-default btn-xs">ویرایش</a></td>
            </tr>
        <?php endforeach; ?>
        <?php if ($records === []): ?>
            <tr><td colspan="17" class="text-muted">هنوز رکوردی نیست — با خرید سرویس توسط مشتری، رکورد خودکار ساخته می‌شود.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>

    <?php if ($editRecord): ?>
    <div class="panel panel-default">
        <div class="panel-heading"><strong>ویرایش رکورد سرویس <?= htmlspecialchars($editRecord->autods_service_id) ?></strong>
            (سرویس WHMCS <?= (int)$editRecord->whmcs_service_id ?>، مشتری <?= (int)$editRecord->whmcs_client_id ?>)</div>
        <div class="panel-body">
            <form method="post" action="addonmodules.php?module=autods_addon&action=services">
                <input type="hidden" name="autods_save_service" value="1">
                <input type="hidden" name="whmcs_service_id" value="<?= (int)$editRecord->whmcs_service_id ?>">
                <input type="hidden" name="whmcs_client_id" value="<?= (int)$editRecord->whmcs_client_id ?>">
                <div class="row">
                    <div class="col-md-4"><label>اینترفیس روی دستگاه</label>
                        <?php if ($panelDevices !== []): ?>
                        <select name="interface_name" class="form-control">
                            <option value="">—</option>
                            <?php foreach ($panelDevices as $device): ?>
                            <optgroup label="<?= htmlspecialchars((string)($device["name"] ?? "")) ?>">
                                <?php foreach (($device["interfaces"] ?? []) as $iface): ?>
                                <option value="<?= htmlspecialchars((string)($iface["ifname"] ?? "")) ?>" <?= $editRecord->interface_name === (string)($iface["ifname"] ?? "") ? "selected" : "" ?>><?= htmlspecialchars((string)($iface["ifname"] ?? "")) ?><?= isset($iface["ifindex"]) ? " (ifIndex " . (int)$iface["ifindex"] . ")" : "" ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                            <?php endforeach; ?>
                            <?php if ($editRecord->interface_name !== "" && !in_array($editRecord->interface_name, array_column(array_merge(...array_map(fn($d) => $d["interfaces"] ?? [], $panelDevices)), "ifname"), true)): ?>
                            <option value="<?= htmlspecialchars($editRecord->interface_name) ?>" selected><?= htmlspecialchars($editRecord->interface_name) ?> (ذخیره‌شده)</option>
                            <?php endif; ?>
                        </select>
                        <?php else: ?>
                        <input type="text" name="interface_name" class="form-control" value="<?= htmlspecialchars($editRecord->interface_name) ?>" placeholder="مثلاً GigabitEthernet0/0/1">
                        <?php endif; ?></div>
                    <div class="col-md-4"><label>دستگاه روتر</label>
                        <?php if ($panelDevices !== []): ?>
                        <select name="router_device" class="form-control">
                            <option value="">—</option>
                            <?php foreach ($panelDevices as $device): ?>
                            <option value="<?= htmlspecialchars((string)($device["name"] ?? "")) ?>" <?= $editRecord->router_device === (string)($device["name"] ?? "") ? "selected" : "" ?>><?= htmlspecialchars((string)($device["name"] ?? "")) ?> (<?= htmlspecialchars((string)($device["mgmt_ip"] ?? "")) ?>)</option>
                            <?php endforeach; ?>
                            <?php if ($editRecord->router_device !== "" && !in_array($editRecord->router_device, array_column($panelDevices, "name"), true)): ?>
                            <option value="<?= htmlspecialchars($editRecord->router_device) ?>" selected><?= htmlspecialchars($editRecord->router_device) ?> (ذخیره‌شده)</option>
                            <?php endif; ?>
                        </select>
                        <?php else: ?>
                        <input type="text" name="router_device" class="form-control" value="<?= htmlspecialchars($editRecord->router_device) ?>" placeholder="مثلاً Cisco 7606">
                        <?php endif; ?></div>
                    <div class="col-md-4"><label>بازهٔ IP</label>
                        <input type="text" name="ip_range" class="form-control" value="<?= htmlspecialchars($editRecord->ip_range) ?>" placeholder="مثلاً 192.0.2.0/28"></div>
                </div>
                <div class="row" style="margin-top: 10px;">
                    <div class="col-md-4"><label>گروه سرویس (از WHMCS)</label>
                        <?php $whmcsGroup = AutodsPanelLists::whmcsProductGroupName((int)$editRecord->whmcs_service_id); ?>
                        <p class="form-control-static"><strong><?= $whmcsGroup !== null ? htmlspecialchars($whmcsGroup) : "—" ?></strong></p>
                        <p class="help-block">گروه از گروه محصول WHMCS می‌آید و در پنل همگام می‌شود؛ اینجا قابل تغییر نیست — برای تغییر گروه، گروه محصول را در WHMCS عوض کنید.<?php if (!empty($editRecord->service_group_name) && $editRecord->service_group_name !== $whmcsGroup): ?> گروه ذخیره‌شده در پنل: <?= htmlspecialchars((string)$editRecord->service_group_name) ?> — با ذخیرهٔ این رکورد همگام می‌شود.<?php endif; ?></p>
                    </div>
                    <?php // Restructure 1.1.4 (G3): the per-service fields. ?>
                    <div class="col-md-4"><label>iLO IP</label>
                        <input type="text" name="ilo_ip" class="form-control" value="<?= htmlspecialchars((string)($editRecord->ilo_ip ?? "")) ?>" placeholder="مثلاً 172.16.100.2"></div>
                    <div class="col-md-4"><label>مدل سرور</label>
                        <input type="text" name="server_model" class="form-control" value="<?= htmlspecialchars((string)($editRecord->server_model ?? "")) ?>" placeholder="مثلاً HP DL360 Gen8"></div>
                </div>
                <div class="row" style="margin-top: 10px;">
                    <div class="col-md-4"><label>RAM سرور (GB)</label>
                        <input type="number" step="0.01" min="0" name="server_ram_gb" class="form-control" value="<?= $editRecord->server_ram_gb !== null ? htmlspecialchars((string)$editRecord->server_ram_gb) : "" ?>" placeholder="مثلاً 128"></div>
                    <div class="col-md-4"><label>هارد سرور (GB)</label>
                        <input type="number" step="0.01" min="0" name="server_disk_gb" class="form-control" value="<?= $editRecord->server_disk_gb !== null ? htmlspecialchars((string)$editRecord->server_disk_gb) : "" ?>" placeholder="مثلاً 1000"></div>
                    <div class="col-md-4"><label>CPU سرور (تعداد هسته)</label>
                        <input type="number" step="1" min="0" name="server_cpu" class="form-control" value="<?= $editRecord->server_cpu !== null ? htmlspecialchars((string)$editRecord->server_cpu) : "" ?>" placeholder="مثلاً 8"></div>
                </div>
                <div class="row" style="margin-top: 10px;">
                    <div class="col-md-4"><label>نوع اینترفیس</label>
                        <select name="interface_type" class="form-control">
                            <option value="">—</option>
                            <?php foreach (AutodsServiceRecords::INTERFACE_TYPES as $t): ?>
                            <option value="<?= $t ?>" <?= $editRecord->interface_type === $t ? "selected" : "" ?>><?= $t ?></option>
                            <?php endforeach; ?>
                        </select></div>
                    <div class="col-md-4"><label>Shape — پهنای‌باند (Mbps)</label>
                        <input type="number" step="0.01" min="0" name="shaped_bandwidth_mbps" class="form-control" value="<?= $editRecord->shaped_bandwidth_mbps !== null ? htmlspecialchars((string)$editRecord->shaped_bandwidth_mbps) : "" ?>" placeholder="مثلاً 100"></div>
                    <div class="col-md-4"><label>Shape — نوع (service-policy)</label>
                        <select name="shape_type" class="form-control">
                            <option value="">—</option>
                            <?php foreach (AutodsServiceRecords::SHAPE_TYPES as $t): ?>
                            <option value="<?= $t ?>" <?= $editRecord->shape_type === $t ? "selected" : "" ?>><?= $t ?></option>
                            <?php endforeach; ?>
                        </select></div>
                </div>
                <div class="row" style="margin-top: 10px;">
                    <div class="col-md-4"><label>وضعیت</label>
                        <select name="status" class="form-control">
                            <?php foreach (AutodsServiceRecords::STATUSES as $st): ?>
                            <option value="<?= $st ?>" <?= $editRecord->status === $st ? "selected" : "" ?>><?= AutodsStatusLabels::label($st, "fa") ?></option>
                            <?php endforeach; ?>
                        </select></div>
                </div>
                <div class="row" style="margin-top: 10px;">
                    <div class="col-md-8"><label>دلیل توقیف (فقط ادمین)</label>
                        <textarea name="seized_reason" class="form-control" rows="2" maxlength="500" placeholder="مثلاً دستور قضایی ۱۲۳ — ترافیک توقیف شده"><?= htmlspecialchars((string)($editRecord->seized_reason ?? "")) ?></textarea>
                        <p class="help-block">فقط در همین صفحهٔ ادمین — هرگز به مشتری نشان داده نمی‌شود. همان دلیلی که در پنل AutoDS هنگام توقیف سرویس ثبت شده است؛ خالی بگذارید تا پاک شود.</p></div>
                </div>
                <p class="text-muted" style="margin-top: 10px;">ذخیرهٔ مقدار Shape بررسی می‌کند آیا محدودیت روی دستگاه (روتر/سوئیچ) پیکربندی شده است و در صورت نبود، آن را اعمال می‌کند (در لاگ‌ها با دستهٔ «shape» ثبت می‌شود).</p>
                <button type="submit" class="btn btn-primary">ذخیرهٔ رکورد سرویس</button>
                <a href="addonmodules.php?module=autods_addon&action=services" class="btn btn-default">انصراف</a>
            </form>
        </div>
    </div>
    <?php endif; ?>
</div>
