<?php
/* BLOOMINOUS - Sales Anomalies Detection Dashboard */
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (!isset($_SESSION['user_id']) && !isset($_SESSION['admin_id'])) {
    header("Location: index.php");
    exit();
}
$user_role = $_SESSION['role'] ?? $_SESSION['admin_role'] ?? '';
$isAdminUser = in_array($user_role, ['admin', 'super-admin'], true);
include 'templates/header.php';
?>
<style>
    /* The anomaly log scrolls inside its own box so the admin does not have to scroll the whole page
       to reach the Detection Settings underneath. */
    #anomaliesGrid { max-height: 640px; overflow-y: auto; padding-right: 8px; margin-bottom: 2rem; scrollbar-width: thin; scrollbar-color: rgba(245, 158, 11, 0.55) transparent; }
    #anomaliesGrid::-webkit-scrollbar { width: 8px; }
    #anomaliesGrid::-webkit-scrollbar-track { background: transparent; }
    #anomaliesGrid::-webkit-scrollbar-thumb { background: rgba(245, 158, 11, 0.55); border-radius: 8px; }
    @media (max-width: 768px) { #anomaliesGrid { max-height: 70vh; padding-right: 4px; } }
    .risk-badge { font-size: 0.65rem; font-weight: 900; padding: 6px 14px; border-radius: 20px; text-transform: uppercase; letter-spacing: 1px; display: inline-flex; align-items: center; gap: 6px; }
    .risk-low { background: #e8f8f0; color: #14532d; border: 1px solid #bbf7d0; }
    .risk-medium { background: #fffbeb; color: #78350f; border: 1px solid #fef3c7; }
    .risk-critical { background: #fef2f2; color: #7f1d1d; border: 1px solid #fee2e2; }
    .anomaly-card { background: var(--surface); border: 1px solid var(--border-color); padding: 1.75rem 2rem; border-radius: 24px; box-shadow: 0 10px 30px rgba(0,0,0,0.01); margin-bottom: 16px; }
    .type-pill { font-size: 0.65rem; font-weight: 800; color: #6b7280; background: #f3f4f6; padding: 4px 10px; border-radius: 10px; text-transform: uppercase; letter-spacing: 0.5px; }
    .filter-btn { padding: 8px 18px; border-radius: 20px; font-size: 0.72rem; font-weight: 800; text-transform: uppercase; border: 1px solid var(--border-color); background: var(--surface); color: #999; cursor: pointer; transition: 0.2s; }
    .filter-btn.active { background: #111827; color: #fff; border-color: #111827; }
    .config-input { width: 100%; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--border-color); background: var(--surface-alt); color: var(--text-main); font-weight: 700; font-size: 0.85rem; outline: none; }
    .peak-list { display: flex; flex-direction: column; gap: 8px; margin-bottom: 8px; }
    .peak-row { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .peak-row .peak-field { display: flex; align-items: center; gap: 6px; flex: 1; min-width: 150px; }
    .peak-row .peak-field span { font-size: 0.62rem; font-weight: 800; color: #999; text-transform: uppercase; letter-spacing: 1px; }
    .peak-row .config-input { cursor: pointer; }
    .peak-remove { background: transparent; border: 1px solid #fca5a5; color: #dc2626; border-radius: 10px; width: 36px; height: 36px; cursor: pointer; flex-shrink: 0; }
    .peak-remove:hover { background: rgba(220, 38, 38, 0.1); }
    .peak-add { background: transparent; border: 1px dashed #f59e0b; color: #d97706; border-radius: 10px; padding: 8px 14px; font-size: 0.7rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.5px; cursor: pointer; }
    .peak-add:hover { background: rgba(245, 158, 11, 0.1); }
    .peak-empty { font-size: 0.72rem; color: #999; font-style: italic; }
    .config-input:focus { border-color: #7380ec; background: var(--surface); }
    .config-label { display: flex; align-items: center; gap: 6px; font-size: 0.62rem; font-weight: 800; color: #999; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 6px; }
    /* Detection Settings panel (was an inline style="" on the div) */
    .config-panel { background: var(--surface); padding: 2.5rem; border-radius: 30px; margin-top: 3rem; border: 1px dashed #ddd; }

    /* --- Plain-language tooltip ("?" circle) --- */
    .info-tip {
        display: inline-flex; align-items: center; justify-content: center;
        width: 15px; height: 15px; border-radius: 50%;
        background: #e5e7eb; color: #6b7280;
        font-size: 9px; font-weight: 900; line-height: 1;
        cursor: help; position: relative; flex-shrink: 0;
        text-transform: none; letter-spacing: normal;
    }
    .info-tip:hover, .info-tip:focus { background: #7380ec; color: #fff; outline: none; }
    .info-tip .info-tip-bubble {
        display: none; position: absolute; bottom: 140%; left: 50%; transform: translateX(-50%);
        width: 230px; background: #111827; color: #fff;
        font-size: 0.68rem; font-weight: 600; line-height: 1.45;
        text-transform: none; letter-spacing: normal;
        padding: 10px 12px; border-radius: 10px; z-index: 30;
        box-shadow: 0 10px 25px rgba(0,0,0,0.25);
    }
    .info-tip:hover .info-tip-bubble, .info-tip:focus .info-tip-bubble { display: block; }
    .config-section-title { grid-column: 1 / -1; font-size: 0.7rem; font-weight: 900; color: #7380ec; text-transform: uppercase; letter-spacing: 1px; margin: 18px 0 4px; }
    .config-section-title:first-child { margin-top: 0; }

    /* ============ DARK MODE ============
       Only active when header.php sets data-theme="dark" on <html>. */

    /* 1) Page-specific colors with no matching theme variable */
    html[data-theme="dark"] .type-pill { background: var(--surface-alt); color: var(--text-light); }
    html[data-theme="dark"] .filter-btn { color: var(--text-light); }
    /* The near-black "active" pill would vanish on a dark page, so it
       inverts instead: light pill, dark text. */
    html[data-theme="dark"] .filter-btn.active { background: var(--text-main); color: var(--background); border-color: var(--text-main); }
    html[data-theme="dark"] .config-panel { border-color: var(--border-color); }
    html[data-theme="dark"] .config-label { color: var(--text-light); }
    html[data-theme="dark"] .config-input { color-scheme: dark; }
    html[data-theme="dark"] .info-tip { background: var(--border-color); color: var(--text-light); }
    html[data-theme="dark"] .info-tip .info-tip-bubble { border: 1px solid var(--border-color); }
    html[data-theme="dark"] .anomaly-card { box-shadow: none; }

    /* 2) Severity badges: translucent tints instead of pale stickers */
    html[data-theme="dark"] .risk-low { background: rgba(16, 185, 129, 0.15); color: #6ee7b7; border-color: rgba(16, 185, 129, 0.3); }
    html[data-theme="dark"] .risk-medium { background: rgba(245, 158, 11, 0.15); color: #fcd34d; border-color: rgba(245, 158, 11, 0.3); }
    html[data-theme="dark"] .risk-critical { background: rgba(239, 68, 68, 0.15); color: #fca5a5; border-color: rgba(239, 68, 68, 0.3); }

    /* 3) Tailwind class remap, scoped to this page's content */
    html[data-theme="dark"] .anomaly-content :is(.text-gray-800, .text-gray-700) { color: var(--text-main); }
    html[data-theme="dark"] .anomaly-content :is(.text-gray-500, .text-gray-400, .text-gray-300) { color: var(--text-light); }
    html[data-theme="dark"] .anomaly-content .bg-white { background-color: var(--surface); }
    html[data-theme="dark"] .anomaly-content :is(.border-gray-50, .border-gray-100, .border-gray-200) { border-color: var(--border-color); }
    html[data-theme="dark"] .anomaly-content .text-amber-700 { color: #fbbf24; }
    html[data-theme="dark"] .anomaly-content .text-red-700 { color: #f87171; }
</style>
<main class="anomaly-content" style="padding: 1.5rem; max-width: 1200px; margin: 0 auto;">
    <div class="flex flex-col md:flex-row justify-between items-start md:items-center mb-10 gap-6">
        <div>
            <h1 class="brand-font text-5xl font-black text-gray-800">Sales Anomalies Detection</h1>
            <p class="text-gray-400 text-sm font-medium mt-1">Internal transactional irregularity monitoring — value spikes, void frequency, excessive discounts, off-hours activity.</p>
        </div>
    </div>

    <!-- Overview Counters -->
    <div class="grid grid-cols-1 md:grid-cols-4 gap-6 mb-10">
        <div class="bg-white p-6 border border-gray-100 rounded-3xl">
            <p class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-1">Total Flagged</p>
            <h3 class="brand-font text-3xl font-black text-gray-800" id="count-total">0</h3>
        </div>
        <div class="bg-white p-6 border border-gray-100 rounded-3xl">
            <p class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-1">Critical</p>
            <h3 class="brand-font text-3xl font-black text-red-600" id="count-critical">0</h3>
        </div>
        <div class="bg-white p-6 border border-gray-100 rounded-3xl">
            <p class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-1">Medium</p>
            <h3 class="brand-font text-3xl font-black text-amber-600" id="count-medium">0</h3>
        </div>
        <div class="bg-white p-6 border border-gray-100 rounded-3xl">
            <p class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-1">Low</p>
            <h3 class="brand-font text-3xl font-black text-emerald-600" id="count-low">0</h3>
        </div>
    </div>

    <!-- Cancellation approvals (Stage 3): employees who reached the Severe Void Count ask here.
         Any admin / super admin can answer from their own device. Filled by void_guard.js. -->
    <?php if ($isAdminUser): ?>
    <div id="approvalPanel" class="mb-8" style="display:none;"></div>
    <?php endif; ?>

    <div class="flex flex-wrap items-center gap-3 mb-8">
        <button class="filter-btn active" data-filter="all" onclick="setSeverityFilter('all')">All</button>
        <button class="filter-btn" data-filter="critical" onclick="setSeverityFilter('critical')">Critical</button>
        <button class="filter-btn" data-filter="medium" onclick="setSeverityFilter('medium')">Medium</button>
        <button class="filter-btn" data-filter="low" onclick="setSeverityFilter('low')">Low</button>
    </div>

    <div id="anomaliesGrid">
        <div class="text-center p-12 text-gray-300 italic">Loading anomaly log...</div>
    </div>

    <?php if ($isAdminUser): ?>
    <!-- Threshold Configuration (admin/super-admin only) -->
    <div class="config-panel">
        <h4 class="brand-font text-2xl font-black mb-2 text-gray-800">Detection Settings</h4>
        <p class="text-xs text-gray-400 font-medium mb-8">Changes apply immediately to every branch — no redeploy needed. Hover the <span class="info-tip">?</span> next to any setting for its definition.</p>
        <form id="anomalyConfigForm" style="display:grid; grid-template-columns:repeat(3, 1fr); gap:20px;">

            <div class="config-section-title">Sale Value</div>
            <div>
                <label class="config-label">Elevated Sale Threshold
                    <span class="info-tip" tabindex="0">?<span class="info-tip-bubble">The size of a transaction, expressed as a multiple of this branch's typical sale, at which a sale is considered elevated.</span></span>
                </label>
                <input type="number" step="0.1" id="cfg-avgMultiplier" class="config-input" required>
            </div>
            <div>
                <label class="config-label">Severe Sale Threshold
                    <span class="info-tip" tabindex="0">?<span class="info-tip-bubble">The size of a transaction, expressed as a multiple of this branch's typical sale, at which a sale is considered severely elevated.</span></span>
                </label>
                <input type="number" step="0.1" id="cfg-criticalMultiplier" class="config-input" required>
            </div>
            <div>
                <label class="config-label">Minimum Sales for Baseline
                    <span class="info-tip" tabindex="0">?<span class="info-tip-bubble">The number of prior walk-in sales at a branch required to establish a reliable typical-sale amount.</span></span>
                </label>
                <input type="number" id="cfg-minBaselineTransactions" class="config-input" required>
            </div>
            <div>
                <label class="config-label">Fallback Value Threshold (₱)
                    <span class="info-tip" tabindex="0">?<span class="info-tip-bubble">A fixed peso amount used to judge whether a sale is elevated when a branch does not yet have enough sales history to establish a baseline.</span></span>
                </label>
                <input type="number" id="cfg-fallbackHighValueThreshold" class="config-input" required>
            </div>
            <div>
                <label class="config-label">Peak Season Elevated Threshold
                    <span class="info-tip" tabindex="0">?<span class="info-tip-bubble">The Elevated Sale Threshold used specifically during the Peak Season Dates configured below.</span></span>
                </label>
                <input type="number" step="0.1" id="cfg-peakAvgMultiplier" class="config-input" required>
            </div>
            <div>
                <label class="config-label">Peak Season Severe Threshold
                    <span class="info-tip" tabindex="0">?<span class="info-tip-bubble">The Severe Sale Threshold used specifically during the Peak Season Dates configured below.</span></span>
                </label>
                <input type="number" step="0.1" id="cfg-peakCriticalMultiplier" class="config-input" required>
            </div>
            <div style="grid-column: 1 / -1;">
                <label class="config-label">Peak Season Dates (one range per line, e.g. 2026-02-10 to 2026-02-15)
                    <span class="info-tip" tabindex="0">?<span class="info-tip-bubble">Date ranges during which higher sales volume is expected and normal, such as known holidays or seasonal events.</span></span>
                </label>
                <!-- Date pickers only (no typing), so a wrong format is impossible. -->
                <div id="peakDatesList" class="peak-list"></div>
                <button type="button" class="peak-add" onclick="addPeakRow()"><i class="fa-solid fa-plus"></i> Add peak period</button>
            </div>

            <div class="config-section-title">Voids &amp; Refunds</div>
            <div>
                <label class="config-label">Void Review Window (hours)
                    <span class="info-tip" tabindex="0">?<span class="info-tip-bubble">The rolling time period over which a staff member's voids and refunds are counted.</span></span>
                </label>
                <input type="number" id="cfg-voidWindowHours" class="config-input" required>
            </div>
            <div>
                <label class="config-label">Elevated Void Count
                    <span class="info-tip" tabindex="0">?<span class="info-tip-bubble">The number of voids or refunds by one staff member within the Void Review Window considered elevated.</span></span>
                </label>
                <input type="number" id="cfg-voidCountMedium" class="config-input" required>
            </div>
            <div>
                <label class="config-label">Severe Void Count
                    <span class="info-tip" tabindex="0">?<span class="info-tip-bubble">The number of voids or refunds by one staff member within the Void Review Window considered severe.</span></span>
                </label>
                <input type="number" id="cfg-voidCountCritical" class="config-input" required>
            </div>

            <div class="config-section-title">Discounts</div>
            <div>
                <label class="config-label">Elevated Discount Percentage
                    <span class="info-tip" tabindex="0">?<span class="info-tip-bubble">The manual discount percentage on a single transaction considered elevated.</span></span>
                </label>
                <input type="number" id="cfg-discountMediumPercent" class="config-input" required>
            </div>
            <div>
                <label class="config-label">Severe Discount Percentage
                    <span class="info-tip" tabindex="0">?<span class="info-tip-bubble">The manual discount percentage on a single transaction considered severe.</span></span>
                </label>
                <input type="number" id="cfg-discountCriticalPercent" class="config-input" required>
            </div>

            <div class="config-section-title">Store Hours</div>
            <div>
                <label class="config-label">Store Opening Time
                    <span class="info-tip" tabindex="0">?<span class="info-tip-bubble">The time of day this branch normally opens for business.</span></span>
                </label>
                <input type="time" id="cfg-storeOpenTime" class="config-input" required>
            </div>
            <div>
                <label class="config-label">Store Closing Time
                    <span class="info-tip" tabindex="0">?<span class="info-tip-bubble">The time of day this branch normally closes for business.</span></span>
                </label>
                <input type="time" id="cfg-storeCloseTime" class="config-input" required>
            </div>

            <div style="display:flex; align-items:flex-end; gap:12px;">
                <button type="submit" id="saveConfigBtn" class="btn-primary" style="width:100%; padding:14px; text-transform:uppercase; letter-spacing:1px; font-size:0.75rem;">Save Settings</button>
                <span id="saveStatus" style="font-size:0.7rem; font-weight:800; color:#16a34a; white-space:nowrap; opacity:0; transition:opacity 0.3s;">
                    <i class="fa-solid fa-circle-check"></i> Saved
                </span>
            </div>
        </form>
    </div>
    <?php endif; ?>
</main>
<script>
    let severityFilter = 'all';
    let allAnomalies = [];

    function setSeverityFilter(f) {
        severityFilter = f;
        document.querySelectorAll('.filter-btn').forEach(b => b.classList.toggle('active', b.dataset.filter === f));
        renderAnomalies();
    }

    function timeAgo(ts) {
        if (!ts || !ts.toDate) return '...';
        const d = ts.toDate();
        return d.toLocaleString();
    }

    // ---- Repeated Void Review (stage 4): the super admin decides here ----
    function escapeText(v) {
        return String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    function voidReviewControls(a) {
        if (a.type !== 'void_review') return '';
        const isSuper = window.currentUserRole === 'super-admin';
        const btn = (label, decision, color) =>
            `<button type="button" onclick="decideVoidReview('${a.id}', '${decision}', this)" class="mt-2 ml-1 px-3 py-1.5 rounded-full text-[11px] font-extrabold text-white" style="background:${color}">${label}</button>`;
        if (a.status === 'pending_review') {
            return `<p class="text-[11px] font-bold text-amber-700 mt-2">Waiting for the super admin</p>` +
                (isSuper ? btn('Pause cancelling (7 days)', 'pause', '#dc2626') + btn('Dismiss', 'dismiss', '#6b7280') : '');
        }
        if (a.status === 'paused') {
            const until = a.pausedUntil && a.pausedUntil.toDate ? a.pausedUntil.toDate().toLocaleString() : '';
            return `<p class="text-[11px] font-bold text-red-700 mt-2">Cancelling paused until ${escapeText(until)}</p>` +
                (isSuper ? btn('Lift pause', 'lift', '#16a34a') : '');
        }
        return `<p class="text-[11px] font-bold text-gray-500 mt-2">${escapeText(a.status || '')}${a.decidedBy ? ' by ' + escapeText(a.decidedBy) : ''}</p>`;
    }

    async function decideVoidReview(id, decision, button) {
        const a = allAnomalies.find(x => x.id === id);
        if (!a || !window.VoidGuard) return;
        const sure = {
            pause: 'Pause order cancelling for ' + (a.cashierEmail || 'this employee') + ' for 7 days?',
            dismiss: 'Dismiss this review? Only new critical days will open another one.',
            lift: 'Lift the cancel pause for ' + (a.cashierEmail || 'this employee') + '?'
        }[decision];
        if (!confirm(sure)) return;
        button.disabled = true;
        try {
            await window.VoidGuard.decide(a, decision);
        } catch (e) {
            alert('Could not save the decision: ' + e.message);
            button.disabled = false;
        }
    }

    // ---- Cancellation approvals (Stage 3): Approve / Deny from any device ----
    function renderApprovals(rows) {
        const panel = document.getElementById('approvalPanel');
        if (!panel) return;
        if (!rows.length) { panel.style.display = 'none'; panel.innerHTML = ''; return; }
        panel.style.display = 'block';
        panel.innerHTML =
            `<div class="p-5 rounded-3xl" style="background:#fffbeb;border:2px solid #f59e0b;">
                <h4 class="brand-font text-xl font-black mb-1" style="color:#92400e;">Cancellation approvals needed (${rows.length})</h4>
                <p class="text-xs font-bold mb-3" style="color:#92400e;">These employees reached the Severe Void Count. The order stays open until you decide.</p>` +
            rows.map(r => `
                <div class="flex flex-wrap items-center justify-between gap-3 p-3 mb-2 rounded-2xl" style="background:#ffffff;color:#1e293b;border:1px solid #fde68a;">
                    <div class="text-sm">
                        <b>${escapeText(r.requestedByName || r.requestedByEmail)}</b> wants to cancel
                        order <b>#${escapeText(String(r.orderId || r.id).slice(-6).toUpperCase())}</b>
                        ${r.customerName ? 'for ' + escapeText(r.customerName) : ''} (&#8369;${Number(r.amount || 0).toFixed(2)})<br>
                        <span class="text-xs" style="color:#6b7280;">Reason: ${escapeText(r.reason || '-')} &middot; ${escapeText(timeAgo(r.requestedAt))} &middot; ${escapeText(r.platform || '')}</span>
                    </div>
                    <div>
                        <button type="button" onclick="decideApproval('${escapeText(r.id)}', 'approved', this)" class="px-4 py-2 rounded-full text-[12px] font-extrabold text-white" style="background:#16a34a">Approve</button>
                        <button type="button" onclick="decideApproval('${escapeText(r.id)}', 'denied', this)" class="px-4 py-2 rounded-full text-[12px] font-extrabold text-white" style="background:#dc2626">Deny</button>
                    </div>
                </div>`).join('') +
            `</div>`;
    }

    async function decideApproval(orderId, decision, button) {
        if (!window.VoidGuard) return;
        button.disabled = true;
        try {
            await window.VoidGuard.decideApproval(orderId, decision);
        } catch (e) {
            alert('Could not save the decision: ' + e.message);
            button.disabled = false;
        }
    }

    // ---- Friendly names (the log stores an email and a branch id; admins want names) ----
    let staffNamesByEmail = {};   // 'someone@mail.com' -> 'Joseph Alvarado'
    let branchNamesById = {};     // 'kkgEvH3t...' -> 'Marilao'

    function staffDisplayName(email) {
        const key = String(email || '').toLowerCase();
        return staffNamesByEmail[key] || email;   // falls back to the email if no name is saved yet
    }
    function branchDisplayName(id) {
        if (!id) return 'n/a';
        return branchNamesById[id] || id;          // falls back to the id if the branch is not found
    }

    function renderAnomalies() {
        const grid = document.getElementById('anomaliesGrid');
        const filtered = severityFilter === 'all' ?
            allAnomalies : allAnomalies.filter(a => a.severity === severityFilter);

        if (filtered.length === 0) {
            grid.innerHTML = '<div class="text-center p-12 text-gray-300 italic">No anomalies in this view.</div>';
            return;
        }

        const typeLabels = {
            value_spike: 'Statistical Threshold Spike',
            void_spike: 'Void/Cancellation Spike',
            void_review: 'Repeated Void Review',
            excessive_discount: 'Excessive Discount',
            off_hours: 'Off-Hours Activity'
        };

        grid.innerHTML = filtered.map(a => `
            <div class="anomaly-card">
                <div class="flex flex-col md:flex-row justify-between items-start md:items-center gap-4">
                    <div>
                        <div class="flex items-center gap-3 mb-2">
                            <span class="risk-badge risk-${a.severity}">${a.severity}</span>
                            <span class="type-pill">${typeLabels[a.type] || a.type}</span>
                        </div>
                        <p class="text-sm font-semibold text-gray-700 mb-1">${a.detail || ''}</p>
                        <p class="text-xs text-gray-400">
                            ${a.cashierEmail ? 'Staff: ' + escapeText(staffDisplayName(a.cashierEmail)) + ' &bull; ' : ''}
                            Branch: ${escapeText(branchDisplayName(a.branchId))}
                            ${a.invoiceId ? ' &bull; Invoice: ' + a.invoiceId : ''}
                        </p>
                    </div>
                    <div class="text-right">
                        <p class="text-xs text-gray-400 font-mono">${timeAgo(a.timestamp)}</p>
                        ${a.justificationNote ? `<p class="text-[11px] text-amber-700 mt-1 max-w-xs">Note: ${a.justificationNote}</p>` : ''}
                        ${a.overriddenBy ? `<p class="text-[11px] text-red-700 mt-1">Overridden by: ${a.overriddenBy}</p>` : ''}
                        ${voidReviewControls(a)}
                    </div>
                </div>
            </div>
        `).join('');
    }

    // ---- Peak season dates: date pickers (no typing) ----
    // Each row is a start date + an end date. The stored shape is still the
    // {start: 'YYYY-MM-DD', end: 'YYYY-MM-DD'} array checkValueSpike() expects.
    function addPeakRow(start, end) {
        const list = document.getElementById('peakDatesList');
        if (!list) return;
        const empty = list.querySelector('.peak-empty');
        if (empty) empty.remove();
        const row = document.createElement('div');
        row.className = 'peak-row';
        row.innerHTML =
            `<label class="peak-field"><span>From</span><input type="date" class="config-input peak-start" value="${start || ''}"></label>
             <label class="peak-field"><span>To</span><input type="date" class="config-input peak-end" value="${end || ''}" min="${start || ''}"></label>
             <button type="button" class="peak-remove" title="Remove this period" aria-label="Remove this period"><i class="fa-solid fa-trash-can"></i></button>`;
        const startEl = row.querySelector('.peak-start');
        const endEl = row.querySelector('.peak-end');
        // The end date can never be earlier than the start date.
        startEl.addEventListener('change', () => {
            endEl.min = startEl.value;
            if (endEl.value && startEl.value && endEl.value < startEl.value) endEl.value = startEl.value;
        });
        row.querySelector('.peak-remove').addEventListener('click', () => {
            row.remove();
            if (!list.querySelector('.peak-row')) list.innerHTML = '<div class="peak-empty">No peak periods set.</div>';
        });
        list.appendChild(row);
    }

    // Draws the saved ranges as rows.
    function renderPeakRows(ranges) {
        const list = document.getElementById('peakDatesList');
        if (!list) return;
        list.innerHTML = '';
        const rows = (ranges || []).filter(r => r && r.start);
        if (!rows.length) { list.innerHTML = '<div class="peak-empty">No peak periods set.</div>'; return; }
        rows.forEach(r => addPeakRow(r.start, r.end || r.start));
    }

    // Reads the rows back into [{start, end}]. Returns null (and tells the admin) if a row is incomplete.
    function collectPeakRanges() {
        const ranges = [];
        for (const row of document.querySelectorAll('#peakDatesList .peak-row')) {
            const start = row.querySelector('.peak-start').value;
            const end = row.querySelector('.peak-end').value;
            if (!start && !end) continue;               // a blank row is ignored
            if (!start || !end) { alert('Please pick BOTH a "From" and a "To" date for every peak period (or remove the row).'); return null; }
            if (end < start) { alert('A peak period cannot end before it starts.'); return null; }
            ranges.push({ start, end });
        }
        return ranges;
    }

    document.addEventListener('DOMContentLoaded', () => {
        // Opens any Repeated Void Review that is due (reads the mandatory void records).
        if (window.VoidGuard && (window.currentUserRole === 'admin' || window.currentUserRole === 'super-admin')) {
            let approvalsStarted = false;
            firebase.auth().onAuthStateChanged(u => {
                if (!u) return;
                window.VoidGuard.sweep().catch(e => console.warn('Void sweep failed', e));
                if (!approvalsStarted) { approvalsStarted = true; window.VoidGuard.listenPendingApprovals(renderApprovals); }
            });
        }

        // Staff names come from the users collection (First + Last name set on the account).
        db.collection('users').where('role', 'in', ['admin', 'super-admin', 'staff', 'employee', 'delivery']).get().then(snap => {
            snap.forEach(doc => {
                const u = doc.data();
                const full = [u.firstName, u.lastName].map(x => String(x || '').trim()).filter(Boolean).join(' ') || u.username || '';
                if (u.email && full) staffNamesByEmail[String(u.email).toLowerCase()] = full;
            });
            renderAnomalies();
        }).catch(e => console.warn('Could not load staff names', e));

        // Older employee accounts keep the name the super admin typed only in the employees collection.
        db.collection('employees').get().then(snap => {
            snap.forEach(doc => {
                const e = doc.data();
                const full = [e.firstName, e.lastName].map(x => String(x || '').trim()).filter(Boolean).join(' ');
                if (e.email && full && !staffNamesByEmail[String(e.email).toLowerCase()]) staffNamesByEmail[String(e.email).toLowerCase()] = full;
            });
            renderAnomalies();
        }).catch(e => console.warn('Could not load employee names', e));

        // Branch names come from the branches collection.
        db.collection('branches').onSnapshot(snap => {
            branchNamesById = {};
            snap.forEach(doc => { branchNamesById[doc.id] = (doc.data().name || doc.id); });
            renderAnomalies();
        });

        db.collection('salesAnomalies').orderBy('timestamp', 'desc').limit(300).onSnapshot(snap => {
            allAnomalies = [];
            let critical = 0, medium = 0, low = 0;
            snap.forEach(doc => {
                const data = { id: doc.id, ...doc.data() };
                allAnomalies.push(data);
                if (data.severity === 'critical') critical++;
                else if (data.severity === 'medium') medium++;
                else if (data.severity === 'low') low++;
            });
            document.getElementById('count-total').innerText = allAnomalies.length;
            document.getElementById('count-critical').innerText = critical;
            document.getElementById('count-medium').innerText = medium;
            document.getElementById('count-low').innerText = low;
            renderAnomalies();
        });

        <?php if ($isAdminUser): ?>
        const AnomalyEngine = window.SalesAnomalies;

        // Pulls the latest saved values from Firestore and fills the form.
        // Used both on page load AND right after a save, so "what you see
        // in the boxes" always reflects what's actually stored.
        async function loadConfigIntoForm() {
            if (!AnomalyEngine) {
                console.error('SalesAnomalies engine did not load — check the <script src> path in footer.php.');
                return;
            }
            const cfg = await AnomalyEngine.getConfig();
            Object.keys(cfg).forEach(key => {
                if (key === 'peakDates') return; // handled separately below (array, not a plain input)
                const el = document.getElementById('cfg-' + key);
                if (el) el.value = cfg[key];
            });
            renderPeakRows(cfg.peakDates);
        }

        // Publishes ONLY the open/close time to settings/store_hours. The anomaly
        // config is admin-only data, but the customer checkout (web + app) needs
        // the shop hours to show the right delivery times, so they get their own
        // small public copy.
        function publishStoreHours(open, close) {
            if (!/^\d{2}:\d{2}$/.test(open || '') || !/^\d{2}:\d{2}$/.test(close || '')) return Promise.resolve();
            return db.collection('settings').doc('store_hours')
                .set({ storeOpenTime: open, storeCloseTime: close }, { merge: true })
                .catch(err => console.warn('Could not publish store hours:', err));
        }

        // On page load: fill the form, then make sure the public copy exists
        // (so an admin who already set hours does not have to re-save).
        loadConfigIntoForm().then(async () => {
            if (AnomalyEngine) {
                const cfg = await AnomalyEngine.getConfig();
                publishStoreHours(cfg.storeOpenTime, cfg.storeCloseTime);
            }
        });

        document.getElementById('anomalyConfigForm').onsubmit = async (e) => {
            e.preventDefault();
            const btn = document.getElementById('saveConfigBtn');
            const statusBadge = document.getElementById('saveStatus');
            const peakRanges = collectPeakRanges();
            if (peakRanges === null) return;   // an incomplete peak period: nothing is saved
            btn.disabled = true;
            btn.innerText = 'Saving...';
            statusBadge.style.opacity = 0;
            try {
                const newConfig = {
                    avgMultiplier: parseFloat(document.getElementById('cfg-avgMultiplier').value),
                    criticalMultiplier: parseFloat(document.getElementById('cfg-criticalMultiplier').value),
                    minBaselineTransactions: parseInt(document.getElementById('cfg-minBaselineTransactions').value),
                    fallbackHighValueThreshold: parseFloat(document.getElementById('cfg-fallbackHighValueThreshold').value),
                    peakAvgMultiplier: parseFloat(document.getElementById('cfg-peakAvgMultiplier').value),
                    peakCriticalMultiplier: parseFloat(document.getElementById('cfg-peakCriticalMultiplier').value),
                    peakDates: peakRanges,
                    voidWindowHours: parseFloat(document.getElementById('cfg-voidWindowHours').value),
                    voidCountMedium: parseInt(document.getElementById('cfg-voidCountMedium').value),
                    voidCountCritical: parseInt(document.getElementById('cfg-voidCountCritical').value),
                    discountMediumPercent: parseFloat(document.getElementById('cfg-discountMediumPercent').value),
                    discountCriticalPercent: parseFloat(document.getElementById('cfg-discountCriticalPercent').value),
                    storeOpenTime: document.getElementById('cfg-storeOpenTime').value,
                    storeCloseTime: document.getElementById('cfg-storeCloseTime').value
                };

                await db.collection('settings').doc('anomaly_config').set(newConfig, { merge: true });
                await publishStoreHours(newConfig.storeOpenTime, newConfig.storeCloseTime);

                if (AnomalyEngine) AnomalyEngine.invalidateConfigCache();

                // Re-pull from Firestore and refill the boxes with what's
                // ACTUALLY stored, not what we just typed.
                await loadConfigIntoForm();

                // Show the badge, then fade it out after 3 seconds.
                statusBadge.style.opacity = 1;
                setTimeout(() => { statusBadge.style.opacity = 0; }, 3000);
            } catch (err) {
                alert('Error saving thresholds: ' + err.message);
            } finally {
                btn.disabled = false;
                btn.innerText = 'Save Settings';
            }
        };
        <?php endif; ?>
    });
</script>
<?php include 'templates/footer.php'; ?>