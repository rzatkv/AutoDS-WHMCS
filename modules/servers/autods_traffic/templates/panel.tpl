{*
 * Client Area AutoDS panel (iframe + SSO).
 *
 * The beautiful UI lives INSIDE the iframe — it is the AutoDS glass UI
 * itself. This wrapper only frames it to match: magenta -> violet
 * gradient bar, rounded glass card, full-width iframe. The client is
 * already signed in via the SSO token in {$ssoUrl}; no second login.
 *
 * Owner order 2026-12-08: iframe ONLY. There is deliberately no
 * "open in new tab" button or link anywhere in this view — the
 * customer must never see the panel's address. The SSO URL lives only
 * in the iframe src attribute, never as visible text or a link.
 *}
<div class="autods-panel-wrap">
    <div class="autods-panel-bar">
        <span class="autods-panel-title">AutoDS &mdash; پنل مدیریت ترافیک</span>
        <span class="autods-panel-id">{$publicId}</span>
    </div>
    <iframe src="{$ssoUrl}" class="autods-panel-frame" title="AutoDS panel" allow="fullscreen"></iframe>
</div>
{literal}
<style>
.autods-panel-wrap {
    border-radius: 18px;
    overflow: hidden;
    background: rgba(255, 255, 255, 0.6);
    border: 1px solid rgba(168, 85, 247, 0.25);
    box-shadow: 0 8px 32px rgba(139, 92, 246, 0.15);
}
.autods-panel-bar {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 16px;
    background: linear-gradient(135deg, #d946ef 0%, #8b5cf6 100%);
    color: #fff;
}
.autods-panel-title {
    font-weight: 700;
    font-size: 15px;
}
.autods-panel-id {
    opacity: 0.85;
    font-size: 13px;
    direction: ltr;
}
.autods-panel-frame {
    display: block;
    width: 100%;
    height: 78vh;
    min-height: 560px;
    border: 0;
    background: #fff;
}
</style>
{/literal}
