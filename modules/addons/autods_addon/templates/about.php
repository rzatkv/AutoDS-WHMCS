<div class="autods-about">
    <h3>درباره AutoDS Traffic</h3>
    <p>
        یک پلتفرم مدیریت و فروش ترافیک سرور اختصاصی؛ اتصال WHMCS به AutoDS برای
        provision، همگام‌سازی مصرف، مدیریت سهمیه و وضعیت سرویس.
    </p>
    <table class="table">
        <tr><th>نسخه ماژول</th><td><?php
            // Reference §10.4: the displayed version was hardcoded ("1.1.0")
            // and drifted from modules/whmcs/version.json. Read the shipped
            // version.json (packaged next to the addon for a ZIP install;
            // the repo copy lives at modules/whmcs/version.json), with a
            // hardcoded fallback so the page never breaks.
            $__autods_version = "1.1.8";
            foreach ([__DIR__ . "/version.json", __DIR__ . "/../../version.json"] as $__vf) {
                if (is_file($__vf)) {
                    $__vd = json_decode((string)file_get_contents($__vf), true);
                    if (is_array($__vd) && isset($__vd["version"]) && $__vd["version"] !== "") {
                        $__autods_version = (string)$__vd["version"];
                        break;
                    }
                }
            }
            echo htmlspecialchars($__autods_version, ENT_QUOTES, "UTF-8");
        ?></td></tr>
        <tr><th>سازگاری WHMCS</th><td>8.13.1</td></tr>
        <tr><th>سازنده</th><td>داده پرداز فرهنگ ایلیا — واحد شبکه و دیتاسنتر</td></tr>
        <tr><th>ارتباط با AutoDS</th><td>HTTPS + امضای HMAC-SHA256 + کلید Idempotency + فهرست مجاز IP</td></tr>
        <tr><th>دوره‌ها</th><td>ماهانه، سه‌ماهه، شش‌ماهه، سالانه — تقویمی، بر اساس nextduedate</td></tr>
    </table>
</div>
