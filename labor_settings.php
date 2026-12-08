<?php
/* BLOOMINOUS - Labor & Delivery Fee Settings (admin / super-admin only)
 *
 * The owner sets two things here, both saved in ONE document, settings/labor_config:
 *   1. AR bouquet LABOR cost (only custom AR bouquet orders pay it)
 *   2. DELIVERY FEE rule for ALL orders: price per km + minimum + maximum
 * It is read by:
 *   - BloominousApp  (lib/ar_labor.dart)  -> shows the labor line in the builder
 *   - submit_order.php (includes/ar_labor.php) -> charges it on the real order
 * Regular shop orders never pay labor. The delivery fee rule applies to every
 * delivery order (checkout on the website and in the app).
 */
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (!isset($_SESSION['user_id']) && !isset($_SESSION['admin_id'])) {
    header("Location: index.php");
    exit();
}
$user_role = $_SESSION['role'] ?? $_SESSION['admin_role'] ?? '';
if (!in_array($user_role, ['admin', 'super-admin'], true)) {
    header("Location: admin.php");
    exit();
}
include 'templates/header.php';
?>
<style>
    .labor-panel { background: var(--surface); padding: 2.5rem; border-radius: 30px; border: 1px dashed #ddd; margin-bottom: 2rem; }
    .labor-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 20px; }
    @media (max-width: 768px) { .labor-grid { grid-template-columns: 1fr; } .labor-panel { padding: 1.5rem; } }
    .labor-input { width: 100%; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--border-color); background: var(--surface-alt); color: var(--text-main); font-weight: 700; font-size: 0.85rem; outline: none; }
    .labor-input:focus { border-color: var(--primary, #f59e0b); background: var(--surface); }
    .labor-label { display: block; font-size: 0.62rem; font-weight: 800; color: #999; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 6px; }
    .labor-title { font-size: 0.7rem; font-weight: 900; color: var(--primary, #f59e0b); text-transform: uppercase; letter-spacing: 1px; margin: 22px 0 10px; }
    .labor-title:first-child { margin-top: 0; }
    .labor-help { font-size: 0.75rem; color: #999; font-weight: 500; margin-bottom: 14px; line-height: 1.5; }
    .season-row { display: grid; grid-template-columns: 1.4fr 1fr 1fr 0.9fr 0.9fr auto auto; gap: 10px; align-items: end; padding: 14px; border: 1px solid var(--border-color); border-radius: 16px; margin-bottom: 10px; background: var(--surface-alt); }
    @media (max-width: 1000px) { .season-row { grid-template-columns: 1fr 1fr; } }
    .season-remove { background: transparent; border: 1px solid #fca5a5; color: #dc2626; border-radius: 10px; width: 40px; height: 40px; cursor: pointer; }
    .season-remove:hover { background: rgba(220, 38, 38, 0.1); }
    .season-add { background: transparent; border: 1px dashed #f59e0b; color: #d97706; border-radius: 10px; padding: 10px 16px; font-size: 0.7rem; font-weight: 800; text-transform: uppercase; letter-spacing: 1px; cursor: pointer; }
    .season-add:hover { background: rgba(245, 158, 11, 0.1); }
    .season-empty { font-size: 0.75rem; color: #999; font-style: italic; margin-bottom: 10px; }
    .yearly-box { display: flex; align-items: center; gap: 6px; font-size: 0.7rem; font-weight: 800; color: var(--text-main); height: 40px; white-space: nowrap; }
    html[data-theme="dark"] .labor-panel { border-color: var(--border-color); }
    html[data-theme="dark"] .labor-label, html[data-theme="dark"] .labor-help { color: var(--text-light); }
    html[data-theme="dark"] .labor-input { color-scheme: dark; }
</style>
<main style="padding: 1.5rem; max-width: 1200px; margin: 0 auto;">
    <div class="mb-10">
        <h1 class="brand-font text-5xl font-black" style="color: var(--text-main);">Labor &amp; Delivery Fee</h1>
        <p class="text-sm font-medium mt-1" style="color: var(--text-light);">Set the AR bouquet labor cost and the delivery fee rule. Changes apply to every branch.</p>
    </div>

    <form id="laborForm" class="labor-panel">
        <div class="labor-title">Delivery fee (all delivery orders)</div>
        <p class="labor-help">The fee is the distance in km times the price per km. It is never lower than the minimum, and never higher than the maximum (leave the maximum at 0 for no limit, up to ₱2,000).</p>
        <div class="labor-grid">
            <div>
                <label class="labor-label">Price per km (₱)</label>
                <input type="number" min="0" step="0.01" id="deliveryFeePerKm" class="labor-input" required>
            </div>
            <div>
                <label class="labor-label">Minimum fee (₱)</label>
                <input type="number" min="0" max="2000" step="0.01" id="deliveryFeeMin" class="labor-input" required>
            </div>
            <div>
                <label class="labor-label">Maximum fee (₱, 0 = no limit)</label>
                <input type="number" min="0" max="2000" step="0.01" id="deliveryFeeMax" class="labor-input" required>
            </div>
        </div>

        <div class="labor-title">AR bouquet labor: regular days (when no season applies)</div>
        <p class="labor-help">Labor is added automatically once the flowers in the bouquet reach the amount below. Under that amount, there is no labor charge. A labor cost of ₱0 means no labor.</p>
        <div class="labor-grid">
            <div>
                <label class="labor-label">Labor cost (₱)</label>
                <input type="number" min="0" step="0.01" id="defaultLaborCost" class="labor-input" required>
            </div>
            <div>
                <label class="labor-label">Charged when flowers total reaches (₱)</label>
                <input type="number" min="0" step="0.01" id="defaultMinOrder" class="labor-input" required>
            </div>
        </div>

        <div class="labor-title">AR bouquet labor: seasons</div>
        <p class="labor-help">A season has its own dates, labor cost and trigger amount. While today falls inside a season, that season's rate replaces the regular one. Tick "Repeats every year" for holidays like Valentine's so you do not have to re-enter them. If two seasons overlap, the first one in the list wins.</p>
        <div id="seasonList"></div>
        <button type="button" class="season-add" onclick="addSeasonRow()"><i class="fa-solid fa-plus"></i> Add season</button>

        <div style="display:flex; align-items:center; gap:14px; margin-top:28px;">
            <button type="submit" id="saveLaborBtn" class="btn-primary" style="padding:14px 28px; text-transform:uppercase; letter-spacing:1px; font-size:0.75rem;">Save Labor Settings</button>
            <span id="laborSaved" style="font-size:0.75rem; font-weight:800; color:#16a34a; opacity:0; transition:opacity 0.3s;"><i class="fa-solid fa-circle-check"></i> Saved</span>
        </div>
    </form>
</main>
<script>
    const LABOR_DOC = () => firebase.firestore().collection('settings').doc('labor_config');

    function escapeAttr(v) { return String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;'); }

    // One season = one row of inputs.
    function addSeasonRow(s) {
        s = s || {};
        const list = document.getElementById('seasonList');
        const empty = list.querySelector('.season-empty');
        if (empty) empty.remove();
        const row = document.createElement('div');
        row.className = 'season-row';
        row.innerHTML =
            `<div><label class="labor-label">Season name</label><input type="text" class="labor-input s-name" maxlength="40" placeholder="e.g. Valentine's" value="${escapeAttr(s.name)}"></div>
             <div><label class="labor-label">From</label><input type="date" class="labor-input s-start" value="${escapeAttr(s.start)}"></div>
             <div><label class="labor-label">To</label><input type="date" class="labor-input s-end" value="${escapeAttr(s.end)}" min="${escapeAttr(s.start)}"></div>
             <div><label class="labor-label">Labor cost (₱)</label><input type="number" min="0" step="0.01" class="labor-input s-cost" value="${escapeAttr(s.laborCost)}"></div>
             <div><label class="labor-label">Charged from (₱)</label><input type="number" min="0" step="0.01" class="labor-input s-min" value="${escapeAttr(s.minOrder)}"></div>
             <label class="yearly-box"><input type="checkbox" class="s-yearly" ${s.yearly ? 'checked' : ''}> Repeats every year</label>
             <button type="button" class="season-remove" title="Remove this season" aria-label="Remove this season"><i class="fa-solid fa-trash-can"></i></button>`;
        const startEl = row.querySelector('.s-start');
        const endEl = row.querySelector('.s-end');
        startEl.addEventListener('change', () => { endEl.min = startEl.value; });
        row.querySelector('.season-remove').addEventListener('click', () => {
            row.remove();
            if (!list.querySelector('.season-row')) list.innerHTML = '<div class="season-empty">No seasons yet. Regular-day labor applies all year.</div>';
        });
        list.appendChild(row);
    }

    function renderSeasons(seasons) {
        const list = document.getElementById('seasonList');
        list.innerHTML = '';
        const rows = Array.isArray(seasons) ? seasons : [];
        if (!rows.length) { list.innerHTML = '<div class="season-empty">No seasons yet. Regular-day labor applies all year.</div>'; return; }
        rows.forEach(addSeasonRow);
    }

    // Reads the rows back into plain objects. Returns null (and tells the admin) when a row is incomplete.
    function collectSeasons() {
        const out = [];
        for (const row of document.querySelectorAll('#seasonList .season-row')) {
            const name = row.querySelector('.s-name').value.trim();
            const start = row.querySelector('.s-start').value;
            const end = row.querySelector('.s-end').value;
            const cost = row.querySelector('.s-cost').value;
            const min = row.querySelector('.s-min').value;
            if (!name && !start && !end && cost === '' && min === '') continue; // a blank row is ignored
            if (!name || !start || !end || cost === '' || min === '') {
                alert('Please fill in the name, both dates, the labor cost and the amount for every season (or remove the row).');
                return null;
            }
            if (end < start && !row.querySelector('.s-yearly').checked) {
                alert('The season "' + name + '" ends before it starts.');
                return null;
            }
            out.push({
                name, start, end,
                yearly: row.querySelector('.s-yearly').checked,
                laborCost: parseFloat(cost),
                minOrder: parseFloat(min)
            });
        }
        return out;
    }

    // Fills the form with what is ACTUALLY stored.
    async function loadLabor() {
        const doc = await LABOR_DOC().get();
        const cfg = doc.exists ? doc.data() : {};
        document.getElementById('defaultLaborCost').value = cfg.defaultLaborCost !== undefined ? cfg.defaultLaborCost : 0;
        // Delivery fee: when nothing is saved yet, show today's behaviour (₱1 per km, no min / max).
        document.getElementById('deliveryFeePerKm').value = cfg.deliveryFeePerKm !== undefined ? cfg.deliveryFeePerKm : 1;
        document.getElementById('deliveryFeeMin').value = cfg.deliveryFeeMin !== undefined ? cfg.deliveryFeeMin : 0;
        document.getElementById('deliveryFeeMax').value = cfg.deliveryFeeMax !== undefined ? cfg.deliveryFeeMax : 0;
        document.getElementById('defaultMinOrder').value = cfg.defaultMinOrder !== undefined ? cfg.defaultMinOrder : 0;
        renderSeasons(cfg.seasons);
    }

    document.getElementById('laborForm').onsubmit = async (e) => {
        e.preventDefault();
        const seasons = collectSeasons();
        if (seasons === null) return;
        const feeMin = parseFloat(document.getElementById('deliveryFeeMin').value) || 0;
        const feeMax = parseFloat(document.getElementById('deliveryFeeMax').value) || 0;
        if (feeMax > 0 && feeMax < feeMin) {
            alert('The maximum delivery fee cannot be lower than the minimum fee.');
            return;
        }
        const btn = document.getElementById('saveLaborBtn');
        const badge = document.getElementById('laborSaved');
        btn.disabled = true;
        btn.innerText = 'Saving...';
        badge.style.opacity = 0;
        try {
            await LABOR_DOC().set({
                deliveryFeePerKm: parseFloat(document.getElementById('deliveryFeePerKm').value) || 0,
                deliveryFeeMin: feeMin,
                deliveryFeeMax: feeMax,
                defaultLaborCost: parseFloat(document.getElementById('defaultLaborCost').value) || 0,
                defaultMinOrder: parseFloat(document.getElementById('defaultMinOrder').value) || 0,
                seasons: seasons
            });
            await loadLabor();
            badge.style.opacity = 1;
            setTimeout(() => { badge.style.opacity = 0; }, 3000);
        } catch (err) {
            alert('Error saving labor settings: ' + err.message);
        } finally {
            btn.disabled = false;
            btn.innerText = 'Save Labor Settings';
        }
    };

    // Wait for the admin's Firebase login before reading, so the rules allow it.
    firebase.auth().onAuthStateChanged(user => {
        if (user) loadLabor().catch(err => console.error('Could not load labor settings:', err));
    });
</script>
<?php include 'templates/footer.php'; ?>
