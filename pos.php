<?php
/**
 * BLOOMINOUS - POS Sales Report (Firebase Spoke)
 *
 * - Four cards (Daily / Weekly / Monthly / Annual Sales) built from the
 *   branch's actual sales records in `orders`.
 * - A "sale" = an order that is completed / confirmed / delivered and was
 *   NOT voided, refunded or cancelled. Works for orders written by the web
 *   POS (total_amount), web checkout (total_price) and BloominousApp (totalAmount).
 * - Brand amber everywhere (no pink), including the line graph.
 * - Print button: prints a clean, light, paper-ready report.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Security Check
if (!isset($_SESSION['user_id']) && !isset($_SESSION['admin_id'])) {
    header("Location: index.php");
    exit();
}

$preparedBy = $_SESSION['admin_name'] ?? $_SESSION['username'] ?? 'Staff';

include 'templates/header.php'; 
?>

<style>
    .pos-content { padding: 1.5rem; max-width: 1400px; margin: 0 auto; }
    
    .header-area { margin-bottom: 3rem; }
    
    .analytics-grid { 
        display: grid; 
        grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
        gap: 1.5rem; 
        margin-bottom: 3rem;
    }
    
    .stat-card { 
        background: var(--surface); 
        padding: 2.5rem; 
        border-radius: 30px; 
        box-shadow: 0 10px 30px rgba(0,0,0,0.02); 
        display: flex; 
        align-items: center; 
        gap: 25px;
        border: 1px solid var(--border-color);
    }
    
    .stat-card .icon-box {
        width: 70px;
        height: 70px;
        border-radius: 20px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.5rem;
        flex-shrink: 0;
    }

    /* Icon colors. Daily used to be pink -> now brand amber. */
    .amber-bg { background: rgba(245, 158, 11, 0.12); color: #F59E0B; }
    .orange-bg { background: rgba(255, 177, 66, 0.1); color: #f39c12; }
    .indigo-bg { background: rgba(123, 121, 242, 0.1); color: var(--secondary); }
    .teal-bg { background: rgba(0, 206, 209, 0.1); color: #00ced1; }
    
    .amount-text { font-family: 'Cormorant Garamond', serif; font-size: 2.2rem; font-weight: 800; color: var(--text-main); margin: 0; line-height: 1; }
    .label-text { color: var(--text-light); font-size: 0.7rem; text-transform: uppercase; font-weight: 800; margin-bottom: 8px; letter-spacing: 1px; }
    .sub-text { color: var(--text-light); font-size: 0.72rem; font-weight: 600; margin-top: 8px; }

    .chart-card { 
        background: var(--surface); 
        border-radius: 35px; 
        padding: 3rem; 
        box-shadow: 0 10px 30px rgba(0,0,0,0.02); 
        border: 1px solid var(--border-color);
    }
    .chart-wrap { height: 400px; position: relative; }

    .btn-terminal {
        background: var(--primary);
        color: white;
        padding: 16px 35px;
        border-radius: 18px;
        text-decoration: none;
        font-weight: 800;
        display: inline-flex;
        align-items: center;
        gap: 12px;
        transition: 0.3s;
        box-shadow: 0 10px 25px rgba(245, 158, 11, 0.2);
        text-transform: uppercase;
        letter-spacing: 1px;
        font-size: 0.8rem;
        border: none;
        cursor: pointer;
    }
    .btn-terminal:hover {
        background: #d97706;
        transform: translateY(-2px);
        box-shadow: 0 15px 30px rgba(245, 158, 11, 0.3);
    }

    .btn-print {
        background: var(--surface);
        color: var(--primary);
        border: 1px solid rgba(245, 158, 11, 0.4);
        padding: 16px 28px;
        border-radius: 18px;
        font-weight: 800;
        display: inline-flex;
        align-items: center;
        gap: 10px;
        transition: 0.3s;
        text-transform: uppercase;
        letter-spacing: 1px;
        font-size: 0.8rem;
        cursor: pointer;
    }
    .btn-print:hover { background: rgba(245, 158, 11, 0.08); transform: translateY(-2px); }

    /* Only visible on paper */
    .print-only { display: none; }
    .print-letterhead, .print-footer { display: none; }
    .print-info, .print-section, .print-report { display: none; }
    .org-logo { height: 48px; width: auto; }
    .print-meta { font-size: 0.8rem; color: var(--text-light); margin-top: 6px; line-height: 1.6; }
    .print-table { width: 100%; border-collapse: collapse; margin-top: 1.5rem; font-size: 0.8rem; }
    .print-table th, .print-table td { padding: 8px 10px; border-bottom: 1px solid #ddd; text-align: left; }
    .print-table th { font-size: 0.65rem; text-transform: uppercase; letter-spacing: 1px; color: #555; }
    .print-table td.num, .print-table th.num { text-align: right; }
    .print-table tr.total td { font-weight: 800; border-top: 2px solid #333; border-bottom: none; }

    /* ============ REPORT FILTER (screen only) ============ */
    .filter-card {
        background: var(--surface);
        border: 1px solid var(--border-color);
        border-radius: 24px;
        padding: 1.25rem 1.5rem;
        margin-bottom: 1.5rem;
    }
    .filter-head { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 1rem; }
    .filter-title { font-weight: 800; font-size: 0.8rem; text-transform: uppercase; letter-spacing: 1px; color: var(--text-main); }
    .filter-title i { color: var(--primary); margin-right: 8px; }
    .filter-reset {
        background: transparent; border: 1px solid rgba(245, 158, 11, 0.5); color: var(--primary);
        border-radius: 999px; padding: 6px 14px; font-size: 0.7rem; font-weight: 800;
        text-transform: uppercase; letter-spacing: 0.5px; cursor: pointer;
    }
    .filter-reset:hover { background: rgba(245, 158, 11, 0.1); }
    .filter-row { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr); gap: 1.25rem; align-items: start; }
    .filter-label { display: block; font-size: 0.65rem; font-weight: 800; text-transform: uppercase; letter-spacing: 1px; color: var(--text-light); margin-bottom: 8px; }

    /* Date range (From / To) */
    .filter-dates { margin-top: 1.1rem; display: flex; flex-wrap: wrap; gap: 1rem; align-items: flex-end; }
    .date-field { display: flex; flex-direction: column; min-width: 0; flex: 0 1 200px; }
    .date-field .filter-label { margin-bottom: 8px; }
    .date-field input {
        width: 100%; box-sizing: border-box; background: var(--surface-alt); color: var(--text-main);
        border: 1px solid var(--border-color); border-radius: 14px; padding: 10px 14px;
        font: inherit; font-size: 0.85rem; font-weight: 600; cursor: pointer; color-scheme: light;
    }
    /* Follow the site theme (not the phone/PC theme) so the little calendar icon is always visible. */
    html[data-theme="dark"] .date-field input { color-scheme: dark; }
    .date-field input::-webkit-calendar-picker-indicator { cursor: pointer; opacity: 0.85; }
    .date-field input:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 3px rgba(245, 158, 11, 0.15); }
    /* Own calendar popup (works in every browser; the browser's built-in one was unreliable) */
    .dp-wrap { position: relative; }
    .dp-wrap input { padding-right: 44px; }
    .dp-btn {
        position: absolute; right: 6px; top: 50%; transform: translateY(-50%); width: 32px; height: 32px;
        border: none; background: transparent; color: var(--primary); border-radius: 10px; cursor: pointer; font-size: 0.95rem;
    }
    .dp-btn:hover { background: rgba(245, 158, 11, 0.12); }
    .dp-pop {
        position: absolute; top: calc(100% + 8px); left: 0; z-index: 60; width: 292px; max-width: calc(100vw - 32px);
        background: var(--surface); color: var(--text-main); border: 1px solid var(--border-color);
        border-radius: 18px; padding: 14px; box-shadow: 0 18px 40px rgba(0, 0, 0, 0.22); display: none;
    }
    .dp-pop.open { display: block; }
    .dp-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 10px; }
    .dp-title { font-weight: 800; font-size: 0.85rem; }
    .dp-nav { width: 32px; height: 32px; border: 1px solid var(--border-color); background: var(--surface-alt); color: var(--text-main); border-radius: 10px; cursor: pointer; }
    .dp-nav:hover { border-color: var(--primary); color: var(--primary); }
    .dp-grid { display: grid; grid-template-columns: repeat(7, 1fr); gap: 4px; }
    .dp-dow { text-align: center; font-size: 0.6rem; font-weight: 800; text-transform: uppercase; color: var(--text-light); padding: 4px 0; }
    .dp-day {
        aspect-ratio: 1; border: none; background: transparent; color: var(--text-main); border-radius: 10px;
        font: inherit; font-size: 0.8rem; font-weight: 700; cursor: pointer;
    }
    .dp-day:hover:not(:disabled) { background: rgba(245, 158, 11, 0.15); }
    .dp-day.today { box-shadow: inset 0 0 0 1.5px var(--primary); }
    .dp-day.sel { background: var(--primary); color: #fff; }
    .dp-day:disabled { opacity: 0.3; cursor: not-allowed; }
    .dp-day.blank { visibility: hidden; }
    .dp-foot { display: flex; justify-content: space-between; margin-top: 10px; }
    .dp-link { background: transparent; border: none; color: var(--primary); font-weight: 800; font-size: 0.72rem; text-transform: uppercase; letter-spacing: 0.5px; cursor: pointer; padding: 6px 8px; border-radius: 8px; }
    .dp-link:hover { background: rgba(245, 158, 11, 0.12); }
    .date-sep { color: var(--text-light); font-size: 0.75rem; font-weight: 800; text-transform: uppercase; padding-bottom: 12px; }
    @media (max-width: 560px) { .date-field { flex: 1 1 130px; } .date-sep { display: none; } }

    /* Product type chips */
    .type-chips { display: flex; gap: 8px; flex-wrap: wrap; }
    .type-chip {
        background: var(--surface-alt); color: var(--text-main); border: 1px solid var(--border-color);
        border-radius: 999px; padding: 8px 16px; font-size: 0.75rem; font-weight: 700; cursor: pointer; transition: 0.2s;
    }
    .type-chip:hover { border-color: rgba(245, 158, 11, 0.6); }
    .type-chip.active { background: var(--primary); border-color: var(--primary); color: #fff; }

    /* Specific product search box */
    .product-search { position: relative; min-width: 0; }
    .ps-box {
        display: flex; align-items: center; gap: 10px; background: var(--surface-alt);
        border: 1px solid var(--border-color); border-radius: 14px; padding: 0 14px; min-height: 44px;
    }
    .ps-box.open, .ps-box:focus-within { border-color: var(--primary); box-shadow: 0 0 0 3px rgba(245, 158, 11, 0.15) !important; }
    .ps-icon { color: var(--text-light); font-size: 0.85rem; }
    .ps-box input {
        flex: 1; min-width: 0; background: transparent; border: none; outline: none;
        color: var(--text-main); font-size: 0.85rem; font-weight: 600; padding: 10px 0;
    }
    .ps-selected {
        display: none; align-items: center; gap: 8px; background: rgba(245, 158, 11, 0.12);
        border-radius: 999px; padding: 4px 6px 4px 4px; max-width: 55%; min-width: 0;
    }
    .ps-selected img { width: 24px; height: 24px; border-radius: 50%; object-fit: cover; flex-shrink: 0; }
    .ps-selected span { font-size: 0.75rem; font-weight: 700; color: var(--text-main); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .ps-selected button { background: transparent; border: none; color: var(--text-light); font-size: 1rem; line-height: 1; cursor: pointer; padding: 0 6px; }
    .ps-selected button:hover { color: #e11d48; }

    /* Suggestion dropdown (with product images) */
    .ps-list {
        display: none; position: absolute; left: 0; right: 0; top: calc(100% + 6px); z-index: 50;
        background: var(--surface); border: 1px solid var(--border-color); border-radius: 16px;
        max-height: 320px; overflow-y: auto; padding: 6px; box-shadow: 0 18px 40px rgba(0, 0, 0, 0.18);
    }
    .ps-list.open { display: block; }
    .ps-item { display: flex; align-items: center; gap: 12px; padding: 8px 10px; border-radius: 12px; cursor: pointer; }
    .ps-item.active, .ps-item:hover { background: rgba(245, 158, 11, 0.12); }
    .ps-item b { display: block; font-size: 0.82rem; color: var(--text-main); }
    .ps-item small { display: block; font-size: 0.68rem; color: var(--text-light); margin-top: 2px; }
    .ps-thumb {
        width: 44px; height: 44px; border-radius: 10px; object-fit: cover; flex-shrink: 0;
        background: var(--surface-alt); display: flex; align-items: center; justify-content: center; color: var(--primary);
    }
    .ps-empty { padding: 12px; text-align: center; font-size: 0.75rem; color: var(--text-light); }
    .filter-summary { margin-top: 12px; font-size: 0.75rem; color: var(--text-light); }
    .filter-summary:empty { display: none; }
    .filter-summary b { color: var(--text-main); }

    @media (max-width: 820px) {
        .filter-row { grid-template-columns: minmax(0, 1fr); }
        .filter-card { padding: 1rem; border-radius: 18px; }
        .type-chips { flex-wrap: nowrap; overflow-x: auto; padding-bottom: 4px; scrollbar-width: none; }
        .type-chip { flex-shrink: 0; }
    }

    /* ============ DARK MODE ============ */
    html[data-theme="dark"] :is(.stat-card, .chart-card) { box-shadow: none; }
    html[data-theme="dark"] .pos-content :is(.text-gray-800, .text-gray-700) { color: var(--text-main); }
    html[data-theme="dark"] .pos-content :is(.text-gray-500, .text-gray-400, .text-gray-300) { color: var(--text-light); }
    html[data-theme="dark"] .pos-content .bg-white { background-color: var(--surface); }
    html[data-theme="dark"] .pos-content :is(.bg-gray-50, .bg-gray-100) { background-color: var(--surface-alt); }
    html[data-theme="dark"] .pos-content :is(.border-gray-50, .border-gray-100, .border-gray-200) { border-color: var(--border-color); }

    /* ============ PRINT ============
       A formal, black-on-white paper report. It ignores the screen theme completely
       (light OR dark), hides the admin chrome, and drops the colourful icon boxes.
       The !important flags are deliberate: the dark-mode rules above are more specific. */
    /* @page must sit OUTSIDE @media print (browsers ignore it when nested). Standard document margins. */
    @page { size: A4 portrait; margin: 8mm 0; }   /* top/bottom margin on EVERY page; the side space comes from the padding below, so it is the same whatever the print dialog's Margins setting is */

    @media print {
        .sidebar, .kiri-topbar, .no-print, .bloom-appbar, .bloom-backdrop { display: none !important; }
        /* A4 is only ~794px wide, so the phone/tablet app bar rules from bloom-responsive.css would
           otherwise kick in on paper. Switch them off here. */
        html body .main-content { margin: 0 !important; padding: 0 !important; width: 100% !important; max-width: none !important; }

        :root, html[data-theme="light"], html[data-theme="dark"] {
            --background: #ffffff;
            --surface: #ffffff;
            --surface-alt: #ffffff;
            --border-color: #bdbdbd;
            --text-main: #111111;
            --text-light: #555555;
        }
        html, body { background: #fff !important; color: #111 !important; }
        * { -webkit-print-color-adjust: exact; print-color-adjust: exact; box-shadow: none !important; text-shadow: none !important; }

        .print-only { display: block !important; }
        /* Inner padding = the document margin. It still applies if the print dialog is set to Margins: None. */
        html[data-theme] body .pos-content { padding: 14mm 15mm 0 !important; max-width: none; background: #fff !important; box-sizing: border-box; }
        html[data-theme] body .pos-content * { color: #111 !important; }

        /* --- Letterhead --- */
        .print-letterhead { display: flex !important; align-items: center; gap: 12px; border-bottom: 2px solid #111; padding-bottom: 6px; margin-bottom: 8px; }
        .print-letterhead .org-logo { height: 46px; width: auto; display: block; }
        .print-letterhead .org { font-family: 'Cormorant Garamond', serif; font-size: 1.5rem; font-weight: 800; letter-spacing: 4px; margin: 0; }
        html[data-theme] body .pos-content .print-letterhead .org { color: #F59E0B !important; }  /* brand amber */
        .print-letterhead .org-sub { font-size: 0.65rem; letter-spacing: 1.5px; text-transform: uppercase; color: #555 !important; margin: 2px 0 0; }

        .header-area { margin-bottom: 8px; }
        html[data-theme] body .pos-content .header-area h1 { display: block !important; font-size: 1.7rem !important; letter-spacing: 0.5px; margin: 0 0 6px; }
        .header-area .flex:not(.no-print) { display: block !important; }
        html[data-theme] body .pos-content .no-print { display: none !important; }

        /* Report details as a tidy two-column block */
        html[data-theme] body .pos-content .print-meta { display: block !important; font-size: 0.72rem; line-height: 1.45; color: #111 !important;
                      border: 1px solid #bdbdbd; padding: 6px 12px; border-radius: 3px; max-width: 100%; }
        .print-meta strong { font-weight: 700; }

        /* --- Summary figures: plain white boxes, no icons --- */
        html body .pos-content .analytics-grid { grid-template-columns: repeat(4, minmax(0, 1fr)) !important; gap: 8px !important; margin-bottom: 8px; }
        html[data-theme] body .pos-content .stat-card { background: #fff !important; border: 1px solid #bdbdbd !important; border-radius: 3px !important;
                      padding: 10px 12px; display: block; break-inside: avoid; }
        html[data-theme] body .pos-content .stat-card .icon-box { display: none !important; }
        html[data-theme] body .pos-content .label-text { font-size: 0.6rem; color: #555 !important; margin-bottom: 4px; }
        html[data-theme] body .pos-content .amount-text { font-size: 1.25rem; color: #111 !important; }
        html[data-theme] body .pos-content .sub-text { font-size: 0.58rem; color: #555 !important; margin-top: 4px; line-height: 1.3; }

        /* --- Chart + table block --- */
        html[data-theme] body .pos-content .chart-card { background: #fff !important; border: 1px solid #bdbdbd !important; border-radius: 3px !important;
                      padding: 12px 14px; break-inside: avoid; }
        .chart-card > div:first-child { margin-bottom: 8px !important; }
        html[data-theme] body .pos-content .chart-card h4 { font-size: 1rem !important; font-weight: 700; margin: 0; }
        html[data-theme] body .pos-content .chart-card h4 i { display: none; }
        html[data-theme] body .pos-content .chart-card { padding: 8px 12px; }
        .chart-wrap { height: 140px !important; overflow: hidden; }
        .chart-wrap canvas { width: 100% !important; height: 100% !important; }

        html body .pos-content table.print-table { display: table !important; width: 100% !important; line-height: 1.2; }
        .print-table { margin-top: 8px; font-size: 0.72rem; border: 1px solid #bdbdbd; }
        html[data-theme] body .pos-content .print-table th { background: #f1f1f1 !important; color: #111 !important; border-bottom: 1.5px solid #111; font-size: 0.62rem; }
        .print-table th, .print-table td { padding: 2px 10px; border-bottom: 1px solid #d6d6d6; }
        html[data-theme] body .pos-content .print-table tr.total td { background: #f1f1f1 !important; border-top: 1.5px solid #111; font-weight: 800; }

        /* --- Signature block + footer --- */
        .print-footer { display: block !important; margin-top: 12px; break-inside: avoid; }
        .print-footer .sign-row { display: flex; gap: 40px; margin-bottom: 8px; }
        .print-footer .sign { flex: 1; font-size: 0.68rem; color: #555 !important; }
        .print-footer .sign .line { border-bottom: 1px solid #111; height: 20px; margin-bottom: 4px; }
        .print-footer .note { font-size: 0.6rem; color: #555 !important; border-top: 1px solid #bdbdbd; padding-top: 6px; text-align: center; }

        /* ===== Formal report layout: title band, info table, then the 3 standard sections ===== */
        html[data-theme] body .pos-content .header-area h1 { text-align: center !important; text-transform: uppercase; letter-spacing: 3px;
                      font-size: 1.35rem !important; background: #fdf1d6 !important; border: 1px solid #bdbdbd; padding: 7px 0; margin: 0 0 10px !important; }

        /* Report details: info table */
        html[data-theme] body .pos-content table.print-info { display: table !important; width: 100%; border-collapse: collapse; margin: 0 0 12px; font-size: 0.8rem; }
        .print-info td { border: 1px solid #bdbdbd; padding: 5px 10px; vertical-align: middle; }
        html[data-theme] body .pos-content .print-info td.k { background: #f6f6f6 !important; font-weight: 700; width: 17%; white-space: nowrap; color: #555 !important; text-transform: uppercase; font-size: 0.68rem; letter-spacing: 1px; }

        /* The on-screen cards and chart are not part of the paper report */
        html body .pos-content .analytics-grid, html body .pos-content .chart-card { display: none !important; }

        /* The report body */
        html[data-theme] body .pos-content .print-report { display: block !important; }
        html[data-theme] body .pos-content .print-section { display: block !important; background: #fdf1d6 !important; border: 1px solid #bdbdbd; border-bottom: none;
                      padding: 5px 12px; font-size: 0.74rem; font-weight: 800; text-transform: uppercase; letter-spacing: 1.5px; break-after: avoid; }
        html body .pos-content table.rep-table { margin: 0 0 12px; border: 1px solid #bdbdbd; font-size: 0.82rem; }
        .print-table.rep-table td, .print-table.rep-table th { padding: 4px 12px; }
        .rep-table td, .rep-table th { border: 1px solid #d6d6d6; }
        .rep-table tr { break-inside: avoid; }
        .rep-table td.k { font-weight: 700; width: 60%; }
        html[data-theme] body .pos-content .rep-table th { border-bottom: 1.5px solid #111; font-size: 0.7rem; }
        html[data-theme] body .pos-content .rep-table tr.sub td { background: #f6f6f6 !important; font-weight: 700; }
        html[data-theme] body .pos-content .rep-table tr.total td { background: #fdf1d6 !important; border-top: 1.5px solid #111; font-weight: 800; }

        /* Note box */
        .print-footer { margin-top: 16px !important; break-inside: avoid; page-break-inside: avoid; }
        .print-footer .sign { font-size: 0.78rem !important; }
        .print-footer .sign .line { height: 22px !important; }
        .print-footer .note { text-align: left; border: 1px solid #bdbdbd; padding: 6px 12px; min-height: 24px; margin-top: 10px; font-size: 0.72rem !important; }
        .print-footer .note strong { display: block; font-size: 0.7rem; letter-spacing: 1.5px; margin-bottom: 2px; }

        .type-chips::-webkit-scrollbar { display: none; }
        .ps-selected { max-width: 60%; }
    }
</style>

<main class="pos-content">
    <!-- Paper-only letterhead -->
    <div class="print-letterhead">
        <img class="org-logo" src="assets/images/asset.png" alt="Bloominous logo" onerror="this.onerror=null;this.src='assets/images/asset.jpg'">
        <div>
            <p class="org">BLOOMINOUS</p>
            <p class="org-sub">Flower Shop &middot; Point of Sale &amp; Sales Records</p>
        </div>
    </div>

    <div class="header-area">
        <div class="flex justify-between items-start flex-wrap gap-8">
            <div>
                <h1 class="brand-font text-5xl font-black text-gray-800">Sales Report</h1>
                <p class="text-gray-400 text-sm font-medium mt-1 no-print">Real-time sales, revenue, and product analytics.</p>
                <!-- Paper-only details -->
                <!-- Paper-only details table -->
                <table class="print-info">
                    <tr>
                        <td class="k">Branch</td><td><strong id="printBranch">—</strong></td>
                        <td class="k">Prepared by</td><td><span class="prepared-by-name"><?php echo htmlspecialchars($preparedBy, ENT_QUOTES); ?></span></td>
                    </tr>
                    <tr>
                        <td class="k">Generated</td><td><span id="printGenerated">—</span></td>
                        <td class="k">Filter</td><td><span id="printFilterLine" style="display:none;"><strong id="printFilter">—</strong></span><span id="printNoFilter">None (all sales)</span></td>
                    </tr>
                    <tr>
                        <td class="k">Report period</td><td colspan="3"><span id="printPeriod">—</span></td>
                    </tr>
                </table>
            </div>
            <div class="flex gap-4 items-center flex-wrap no-print">
                <button type="button" class="btn-print" onclick="printReport()">
                    <i class="fa-solid fa-print"></i> <span>Print Report</span>
                </button>
                <a href="pos_terminal.php" class="btn-terminal">
                    <i class="fa-solid fa-cash-register"></i> <span>Launch Terminal</span>
                </a>
                <div class="bg-white px-8 py-4 border border-gray-100 rounded-3xl font-black text-xs text-gray-800 uppercase tracking-widest shadow-sm flex items-center">
                    <i class="fa-regular fa-calendar-days mr-3 text-sm" style="color: var(--primary);"></i> <?php echo date('F d, Y'); ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Report filter: narrows every number, the chart and the printout to one product type and/or one product -->
    <div class="filter-card no-print" id="reportFilter">
        <div class="filter-head">
            <span class="filter-title"><i class="fa-solid fa-filter"></i> Report Filter</span>
            <button type="button" class="filter-reset" id="filterReset" style="display:none;" onclick="resetReportFilters()">Clear filters</button>
        </div>
        <div class="filter-row">
            <div>
                <span class="filter-label">Product Type</span>
                <div class="type-chips" id="typeChips"></div>
            </div>
            <div class="product-search">
                <label class="filter-label" for="productSearchInput">Specific Product</label>
                <div class="ps-box" id="psBox">
                    <i class="fa-solid fa-magnifying-glass ps-icon"></i>
                    <div class="ps-selected" id="psSelected"><img id="psSelectedImg" alt=""><span id="psSelectedName"></span><button type="button" onclick="clearProductFilter(event)" title="Remove product filter" aria-label="Remove product filter">&times;</button></div>
                    <input type="text" id="productSearchInput" placeholder="Search a product..." autocomplete="off" role="combobox" aria-expanded="false" aria-controls="psList">
                </div>
                <div class="ps-list" id="psList" role="listbox"></div>
            </div>
        </div>
        <!-- Date range: only sales dated from the first day to the last day (both included) -->
        <div class="filter-dates">
            <div class="date-field">
                <label class="filter-label" for="dateFrom">From date</label>
                <div class="dp-wrap"><input type="text" id="dateFrom" placeholder="YYYY-MM-DD" autocomplete="off" inputmode="numeric"><button type="button" class="dp-btn" aria-label="Open calendar"><i class="fa-regular fa-calendar"></i></button></div>
            </div>
            <span class="date-sep">to</span>
            <div class="date-field">
                <label class="filter-label" for="dateTo">To date</label>
                <div class="dp-wrap"><input type="text" id="dateTo" placeholder="YYYY-MM-DD" autocomplete="off" inputmode="numeric"><button type="button" class="dp-btn" aria-label="Open calendar"><i class="fa-regular fa-calendar"></i></button></div>
            </div>
        </div>
        <div class="filter-summary" id="filterSummary"></div>
    </div>

    <div class="analytics-grid">
        <div class="stat-card">
            <div class="icon-box amber-bg"><i class="fa-solid fa-calendar-day"></i></div>
            <div>
                <p class="label-text">Daily Sales</p>
                <h3 class="amount-text" id="dailySales">₱0.00</h3>
                <p class="sub-text" id="dailyMeta">Loading...</p>
            </div>
        </div>
        
        <div class="stat-card">
            <div class="icon-box orange-bg"><i class="fa-solid fa-calendar-week"></i></div>
            <div>
                <p class="label-text">Weekly Sales</p>
                <h3 class="amount-text" id="weeklySales">₱0.00</h3>
                <p class="sub-text" id="weeklyMeta">Loading...</p>
            </div>
        </div>
        
        <div class="stat-card">
            <div class="icon-box indigo-bg"><i class="fa-solid fa-calendar-check"></i></div>
            <div>
                <p class="label-text">Monthly Sales</p>
                <h3 class="amount-text" id="monthlySales">₱0.00</h3>
                <p class="sub-text" id="monthlyMeta">Loading...</p>
            </div>
        </div>
        
        <div class="stat-card">
            <div class="icon-box teal-bg"><i class="fa-solid fa-chart-line"></i></div>
            <div>
                <p class="label-text">Annual Sales</p>
                <h3 class="amount-text" id="annualSales">₱0.00</h3>
                <p class="sub-text" id="annualMeta">Loading...</p>
            </div>
        </div>

        <!-- Shown only while a From/To date range is set (screen only; the printout carries it in the Filter line and the table total) -->
        <div class="stat-card no-print" id="rangeCard" style="display:none; grid-column: 1 / -1;">
            <div class="icon-box amber-bg"><i class="fa-solid fa-calendar-days"></i></div>
            <div>
                <p class="label-text">Selected Date Range</p>
                <h3 class="amount-text" id="rangeSales">₱0.00</h3>
                <p class="sub-text" id="rangeMeta">—</p>
            </div>
        </div>
    </div>

    <div class="chart-card">
        <div class="flex justify-between items-center mb-10">
            <h4 class="brand-font text-3xl font-black text-gray-800"><i class="fa-solid fa-chart-area mr-4" style="color: var(--primary);"></i> <span id="trendTitle">Sales Trend (Last 7 Days)</span></h4>
            <div class="text-xs text-gray-400 font-bold uppercase tracking-widest bg-gray-50 px-4 py-2 rounded-full no-print">Synchronized Live</div>
        </div>
        <div class="chart-wrap">
            <canvas id="salesTrendChart"></canvas>
        </div>

        <!-- Paper-only day-by-day breakdown -->
        <table class="print-table print-only bloom-keep-table">
            <thead>
                <tr><th>Period</th><th class="num">Transactions</th><th class="num">Sales</th></tr>
            </thead>
            <tbody id="printTableBody">
                <tr><td colspan="3">Loading...</td></tr>
            </tbody>
        </table>
    </div>

    <!-- Paper-only report body: the 3 standard sections of a sales report -->
    <div class="print-report">
        <div class="print-section">1. Sales Summary</div>
        <table class="print-table rep-table">
            <tbody id="repSummaryBody"><tr><td>Loading...</td><td class="num">—</td></tr></tbody>
        </table>

        <div class="print-section">2. Sales Details</div>
        <table class="print-table rep-table">
            <thead>
                <tr><th>Date</th><th>Product</th><th class="num">Quantity</th><th class="num">Unit Price</th><th class="num">Total</th></tr>
            </thead>
            <tbody id="repDetailBody"><tr><td colspan="5">Loading...</td></tr></tbody>
        </table>

        <div class="print-section">3. Best-Selling Products</div>
        <table class="print-table rep-table">
            <thead>
                <tr><th>Rank</th><th>Product</th><th class="num">Quantity Sold</th><th class="num">Sales</th></tr>
            </thead>
            <tbody id="repBestBody"><tr><td colspan="4">Loading...</td></tr></tbody>
        </table>
    </div>

    <!-- Paper-only signature block + footer -->
    <div class="print-footer">
        <div class="note"><strong>NOTE</strong>System-generated report &middot; Bloominous POS &middot; Only Confirmed, Completed or Delivered orders are counted as sales.</div>
    </div>
</main>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
    // ---------- Settings ----------
    const BRAND_AMBER = '#F59E0B';
    // Order statuses that mean "the money is in" (web POS, web orders, BloominousApp).
    const SALE_STATUSES = ['completed', 'confirmed', 'delivered'];
    // Payment statuses that cancel a sale out.
    const NOT_A_SALE_PAYMENTS = ['voided', 'refunded'];

    let chart = null;
    let branchName = window.currentBranch;

    // ---------- Small helpers ----------
    function themeColor(varName, fallback) {
        const value = getComputedStyle(document.documentElement).getPropertyValue(varName).trim();
        return value || fallback;
    }

    function peso(n) {
        return '₱' + (Number(n) || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    // "2026-10-28" in LOCAL time (toISOString() would use UTC and shift Manila sales by a day).
    function dayKey(d) {
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }

    function shortDate(d) {
        return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
    }

    function plural(count, word) {
        return `${count} ${word}${count === 1 ? '' : 's'}`;
    }

    // Is this order a real, finished sale?
    function isCountedSale(o) {
        const firstItem = (o.items && o.items[0]) ? o.items[0] : {};
        const status = String(o.status || firstItem.status || '').toLowerCase();
        const deliveryStatus = String(o.delivery_status || '').toLowerCase();
        const payment = String(o.paymentStatus || '').toLowerCase();

        if (status === 'cancelled' || NOT_A_SALE_PAYMENTS.includes(payment)) return false;
        return SALE_STATUSES.includes(status) || deliveryStatus === 'delivered';
    }

    // Each platform names the total differently, so read whichever exists.
    function saleAmount(o) {
        const firstItem = (o.items && o.items[0]) ? o.items[0] : {};
        return parseFloat(
            o.totalAmount || o.total_amount || o.total_price ||
            firstItem.totalAmount || firstItem.total_amount || 0
        ) || 0;
    }

    function saleDate(o) {
        const ts = o.createdAt || o.timestamp;
        // A just-written serverTimestamp is null for a moment locally -> treat as "now".
        return (ts && typeof ts.toDate === 'function') ? ts.toDate() : new Date();
    }

    function setCard(prefix, bucket, rangeText) {
        document.getElementById(prefix + 'Sales').innerText = peso(bucket.total);
        // With a filter on, also say how many pieces were sold in that period.
        const unitsText = filterActive() ? ` · ${plural(bucket.units || 0, 'unit')}` : '';
        document.getElementById(prefix + 'Meta').innerText = `${plural(bucket.count, 'transaction')}${unitsText} · ${rangeText}`;
    }

    // ---------- Chart colors (screen vs paper) ----------
    function chartTheme(forPrint) {
        const dark = !forPrint && window.isBloomThemeDark && window.isBloomThemeDark();
        return {
            grid: dark ? themeColor('--border-color', '#3F382F') : '#eeeeee',
            tick: dark ? themeColor('--text-light', '#A0998F') : '#666666',
            point: forPrint ? '#ffffff' : themeColor('--surface', '#ffffff')
        };
    }

    function applyChartTheme(forPrint) {
        if (!chart) return;
        const t = chartTheme(forPrint);
        chart.options.scales.y.grid.color = t.grid;
        chart.options.scales.y.ticks.color = t.tick;
        chart.options.scales.x.ticks.color = t.tick;
        chart.data.datasets[0].pointBackgroundColor = t.point;
        // Paper = formal dark-slate line; screen = brand amber.
        const ds = chart.data.datasets[0];
        ds.borderColor = forPrint ? '#374151' : BRAND_AMBER;
        ds.backgroundColor = forPrint ? 'rgba(55, 65, 81, 0.08)' : 'rgba(245, 158, 11, 0.12)';
        ds.pointBorderColor = forPrint ? '#374151' : BRAND_AMBER;
        ds.borderWidth = forPrint ? 2 : 4;
        ds.pointRadius = forPrint ? 4 : 6;
        chart.update('none');
    }

    function drawChart(labels, data) {
        // Update in place after the first draw (smoother than destroying it).
        if (chart) {
            chart.data.labels = labels;
            chart.data.datasets[0].data = data;
            chart.update();
            return;
        }

        const t = chartTheme(false);
        const ctx = document.getElementById('salesTrendChart').getContext('2d');
        chart = new Chart(ctx, {
            type: 'line',
            data: {
                labels: labels,
                datasets: [{
                    label: 'Sales',
                    data: data,
                    borderColor: BRAND_AMBER,
                    backgroundColor: 'rgba(245, 158, 11, 0.12)',
                    borderWidth: 4,
                    fill: true,
                    tension: 0.4,
                    pointBackgroundColor: t.point,
                    pointBorderColor: BRAND_AMBER,
                    pointBorderWidth: 3,
                    pointRadius: 6,
                    pointHoverRadius: 8
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: '#121212',
                        titleFont: { family: 'Inter', size: 12, weight: '800' },
                        bodyFont: { family: 'Inter', size: 12 },
                        padding: 15,
                        cornerRadius: 15,
                        displayColors: false,
                        callbacks: {
                            label: (context) => 'Sales: ' + peso(context.parsed.y)
                        }
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        grid: { color: t.grid, drawBorder: false },
                        ticks: {
                            font: { family: 'Inter', size: 10, weight: '700' },
                            color: t.tick,
                            callback: (value) => '₱' + value.toLocaleString()
                        }
                    },
                    x: {
                        grid: { display: false },
                        ticks: { font: { family: 'Inter', size: 10, weight: '700' }, color: t.tick }
                    }
                }
            }
        });
    }

    function renderPrintTable(days, totalLabel) {
        let totalCount = 0, totalSales = 0;
        const rows = days.map(d => {
            totalCount += d.count;
            totalSales += d.total;
            return `<tr><td>${d.fullLabel}</td><td class="num">${d.count}</td><td class="num">${peso(d.total)}</td></tr>`;
        }).join('');
        document.getElementById('printTableBody').innerHTML = rows +
            `<tr class="total"><td>${totalLabel || 'Total (7 days)'}</td><td class="num">${totalCount}</td><td class="num">${peso(totalSales)}</td></tr>`;
    }

    // ---------- Printing ----------
    function stampPrintTime() {
        document.getElementById('printGenerated').innerText = new Date().toLocaleString('en-US', {
            month: 'long', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit'
        });
        document.getElementById('printBranch').innerText = branchName;
        document.getElementById('printFilterLine').style.display = (filterActive() || rangeActive()) ? 'inline' : 'none';
        document.getElementById('printNoFilter').style.display = (filterActive() || rangeActive()) ? 'none' : 'inline';
        document.getElementById('printFilter').innerText = [filterActive() ? filterLabel() : '', rangeActive() ? rangeText() : ''].filter(Boolean).join(' · ');
    }

    // "Prepared by" shows the full name the super admin assigned (Profile > First / Middle / Last name),
    // not the login username. If no profile name exists, the username printed by PHP stays.
    if (window.bloomUserNames) {
        window.bloomUserNames.then((n) => {
            if (!n || !n.full) return;
            document.querySelectorAll('.prepared-by-name').forEach(el => { el.textContent = n.full; });
        });
    }

    function printReport() {
        window.print(); // beforeprint below prepares the page
    }

    // Also fires for Ctrl+P, not just the button.
    window.addEventListener('beforeprint', () => {
        stampPrintTime();
        applyChartTheme(true);
        if (chart) chart.resize();
    });
    window.addEventListener('afterprint', () => {
        applyChartTheme(false);
        if (chart) chart.resize();
    });

    // ---------- Report filter ----------
    // Order items look like { id, name, price, qty, lineTotal, image }. They do not carry a category,
    // so the product type is looked up from the inventory item with the same id.
    let inventoryCatalog = new Map();   // id -> product from this branch's inventory
    let catalog = new Map();            // inventory + products that only appear in old orders
    let ordersCache = [];               // raw orders from Firestore
    const filter = { type: '', productKey: '', from: '', to: '' };

    // ---------- Date range (From / To) ----------
    // The inputs give 'YYYY-MM-DD'. Build a LOCAL date from it (new Date('2026-05-01') would be UTC and can land on the day before).
    function parseDay(str) {
        const [y, m, d] = String(str).split('-').map(Number);
        return new Date(y, m - 1, d);
    }
    function rangeActive() { return !!(filter.from || filter.to); }

    // First and last day of the range. Only "From" -> up to today. Only "To" -> from the very first sale.
    function rangeBounds() {
        if (!rangeActive()) return null;
        const today = new Date(); today.setHours(0, 0, 0, 0);
        let start, end;
        if (filter.to) end = parseDay(filter.to); else end = today;
        if (filter.from) start = parseDay(filter.from);
        else {
            start = end;
            ordersCache.forEach(o => { if (isCountedSale(o)) { const d = saleDate(o); d.setHours(0, 0, 0, 0); if (d < start) start = d; } });
        }
        if (start > end) { const t = start; start = end; end = t; }
        const endExclusive = new Date(end); endExclusive.setDate(endExclusive.getDate() + 1);
        return { start, end, endExclusive };
    }

    function fullDate(d) { return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }); }

    function rangeText() {
        const rb = rangeBounds();
        if (!rb) return '';
        return rb.start.getTime() === rb.end.getTime() ? fullDate(rb.start) : `${fullDate(rb.start)} – ${fullDate(rb.end)}`;
    }

    // Chart / table rows for the range: one per day (up to 14 days), one per week (up to ~6 months), else one per month.
    function buildRangeBuckets(rb) {
        const days = Math.round((rb.endExclusive - rb.start) / 86400000);
        const unit = days <= 14 ? 'day' : (days <= 183 ? 'week' : 'month');
        const buckets = {};
        const keyOf = (d) => {
            if (unit === 'day') return dayKey(d);
            if (unit === 'month') return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0');
            const w = new Date(d.getFullYear(), d.getMonth(), d.getDate());
            const dow = w.getDay(); w.setDate(w.getDate() - (dow === 0 ? 6 : dow - 1));   // Monday of that week
            return dayKey(w);
        };
        const cursor = new Date(rb.start);
        while (cursor < rb.endExclusive) {
            const k = keyOf(cursor);
            if (!buckets[k]) {
                let label, fullLabel;
                if (unit === 'day') {
                    label = shortDate(cursor);
                    fullLabel = cursor.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });
                } else if (unit === 'month') {
                    label = fullLabel = cursor.toLocaleDateString('en-US', { month: 'short', year: 'numeric' });
                } else {
                    const wkStart = new Date(parseDay(k)); const wkEnd = new Date(wkStart); wkEnd.setDate(wkEnd.getDate() + 6);
                    const a = wkStart < rb.start ? rb.start : wkStart, z = wkEnd > rb.end ? rb.end : wkEnd;
                    label = shortDate(a); fullLabel = `${shortDate(a)} – ${shortDate(z)}, ${z.getFullYear()}`;
                }
                buckets[k] = { label, fullLabel, total: 0, count: 0, units: 0 };
            }
            cursor.setDate(cursor.getDate() + 1);
        }
        return { buckets, keyOf, unit, days };
    }
    let psIndex = -1;

    function escHtml(v) {
        return String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }
    function safeImg(url) { return /^https?:\/\//i.test(url || '') ? url : ''; }

    function filterActive() { return !!(filter.type || filter.productKey); }

    // Items without an id (custom bouquets) are matched by their name instead.
    function itemKey(i) { return i.id ? String(i.id) : 'name:' + String(i.name || '').trim().toLowerCase(); }

    function itemCategory(i) {
        const p = catalog.get(itemKey(i));
        return (p && p.category) || 'Uncategorized';
    }

    function lineAmount(i) {
        const qty = Number(i.qty || i.quantity || 0);
        return Number(i.lineTotal) || ((Number(i.price) || 0) * qty);
    }

    function matchesFilter(i) {
        if (filter.productKey && itemKey(i) !== filter.productKey) return false;
        if (filter.type && itemCategory(i) !== filter.type) return false;
        return true;
    }

    function filterLabel() {
        const parts = [];
        if (filter.type) parts.push(filter.type);
        if (filter.productKey) { const p = catalog.get(filter.productKey); parts.push(p ? p.name : 'Selected product'); }
        return parts.join(' / ') || 'None';
    }

    // Inventory first, then anything sold in an order that inventory no longer lists (archived items).
    function rebuildCatalog() {
        catalog = new Map(inventoryCatalog);
        ordersCache.forEach(o => (o.items || []).forEach(i => {
            const k = itemKey(i);
            if (!catalog.has(k)) catalog.set(k, { key: k, name: (i.name || 'Unnamed').trim(), category: 'Uncategorized', image: i.image || '', price: i.price });
        }));
        renderTypeChips();
        if (document.getElementById('psList').classList.contains('open')) renderSuggestions();
    }

    function renderTypeChips() {
        // 'Bundle' is always offered, even before the first bundle product exists; the rest come from real inventory.
        const types = [...new Set([...[...catalog.values()].map(p => p.category), 'Bundle'])].sort((a, b) => a.localeCompare(b));
        document.getElementById('typeChips').innerHTML =
            `<button type="button" class="type-chip ${filter.type ? '' : 'active'}" data-type="">All types</button>` +
            types.map(t => `<button type="button" class="type-chip ${filter.type === t ? 'active' : ''}" data-type="${escHtml(t)}">${escHtml(t)}</button>`).join('');
    }

    function setTypeFilter(type) {
        filter.type = type;
        // A chosen product that is not in the new type no longer makes sense, so drop it.
        if (filter.productKey) {
            const p = catalog.get(filter.productKey);
            if (type && (!p || p.category !== type)) filter.productKey = '';
        }
        syncFilterUi();
        recompute();
    }

    function selectProduct(key) {
        filter.productKey = key;
        const p = catalog.get(key);
        if (p && filter.type && p.category !== filter.type) filter.type = '';   // product wins over a different type
        document.getElementById('productSearchInput').value = '';
        closeSuggestions();
        syncFilterUi();
        recompute();
    }

    function clearProductFilter(ev) {
        if (ev) ev.stopPropagation();
        filter.productKey = '';
        syncFilterUi();
        recompute();
    }

    function resetReportFilters() {
        filter.type = ''; filter.productKey = ''; filter.from = ''; filter.to = '';
        document.getElementById('dateFrom').value = '';
        document.getElementById('dateTo').value = '';
        document.getElementById('productSearchInput').value = '';
        closeSuggestions();
        syncFilterUi();
        recompute();
    }

    // Keeps chips, the "selected product" pill, the clear button and the summary line in step with `filter`.
    function syncFilterUi() {
        renderTypeChips();
        const sel = document.getElementById('psSelected');
        const p = filter.productKey ? catalog.get(filter.productKey) : null;
        sel.style.display = p ? 'flex' : 'none';
        if (p) {
            document.getElementById('psSelectedName').textContent = p.name;
            const img = document.getElementById('psSelectedImg');
            img.src = safeImg(p.image) || 'data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==';
        }
        document.getElementById('productSearchInput').placeholder = p ? 'Change product...' : 'Search a product...';
        document.getElementById('filterReset').style.display = (filterActive() || rangeActive()) ? '' : 'none';
    }

    function renderSuggestions() {
        const q = document.getElementById('productSearchInput').value.trim().toLowerCase();
        let list = [...catalog.values()].filter(p => (!filter.type || p.category === filter.type) &&
            (!q || (p.name || '').toLowerCase().includes(q) || (p.category || '').toLowerCase().includes(q)));
        list.sort((a, b) => (a.name || '').localeCompare(b.name || ''));
        const total = list.length;
        list = list.slice(0, 40);
        psIndex = list.length ? 0 : -1;

        const box = document.getElementById('psList');
        box.innerHTML = list.length
            ? list.map((p, idx) => {
                const img = safeImg(p.image);
                const price = (p.price != null && p.price !== '') ? ' · ₱' + Number(p.price).toLocaleString('en-PH', { minimumFractionDigits: 2 }) : '';
                return `<div class="ps-item ${idx === 0 ? 'active' : ''}" role="option" data-key="${escHtml(p.key)}">
                            ${img ? `<img class="ps-thumb" src="${escHtml(img)}" alt="" loading="lazy" onerror="this.style.visibility='hidden'">` : `<div class="ps-thumb"><i class="fa-solid fa-seedling"></i></div>`}
                            <div><b>${escHtml(p.name)}</b><small>${escHtml(p.category)}${price}</small></div>
                        </div>`;
            }).join('') + (total > 40 ? `<div class="ps-empty">Showing 40 of ${total}. Type to narrow the list.</div>` : '')
            : `<div class="ps-empty">No matching product</div>`;
    }

    function openSuggestions() {
        renderSuggestions();
        document.getElementById('psList').classList.add('open');
        document.getElementById('psBox').classList.add('open');
        document.getElementById('productSearchInput').setAttribute('aria-expanded', 'true');
    }
    function closeSuggestions() {
        document.getElementById('psList').classList.remove('open');
        document.getElementById('psBox').classList.remove('open');
        document.getElementById('productSearchInput').setAttribute('aria-expanded', 'false');
    }
    function moveSuggestion(step) {
        const items = [...document.querySelectorAll('#psList .ps-item')];
        if (!items.length) return;
        psIndex = (psIndex + step + items.length) % items.length;
        items.forEach((el, i) => el.classList.toggle('active', i === psIndex));
        items[psIndex].scrollIntoView({ block: 'nearest' });
    }

    function initReportFilter() {
        const input = document.getElementById('productSearchInput');
        const list = document.getElementById('psList');

        document.getElementById('typeChips').addEventListener('click', e => {
            const chip = e.target.closest('.type-chip');
            if (chip) setTypeFilter(chip.dataset.type);
        });
        // Clicking anywhere in the box opens the list, so admins do not have to aim for the tiny input.
        document.getElementById('psBox').addEventListener('click', () => { input.focus(); openSuggestions(); });
        input.addEventListener('focus', openSuggestions);
        input.addEventListener('input', openSuggestions);
        input.addEventListener('keydown', e => {
            if (e.key === 'ArrowDown') { e.preventDefault(); if (!list.classList.contains('open')) openSuggestions(); else moveSuggestion(1); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); moveSuggestion(-1); }
            else if (e.key === 'Enter') { e.preventDefault(); const el = list.querySelector('.ps-item.active'); if (el) selectProduct(el.dataset.key); }
            else if (e.key === 'Escape') { closeSuggestions(); input.blur(); }
            else if (e.key === 'Backspace' && !input.value && filter.productKey) clearProductFilter();
        });
        // mousedown (not click) so the choice lands before the input loses focus
        list.addEventListener('mousedown', e => {
            const el = e.target.closest('.ps-item');
            if (el) { e.preventDefault(); selectProduct(el.dataset.key); }
        });
        document.addEventListener('mousedown', e => { if (!e.target.closest('.product-search')) closeSuggestions(); });
        syncFilterUi();
    }

    // ---------- The numbers (cards, 7-day chart, print table) ----------
    function recompute() {
        const now = new Date();
        const todayStart = new Date(now.getFullYear(), now.getMonth(), now.getDate());

        // Week starts on Monday.
        const weekStart = new Date(todayStart);
        const day = weekStart.getDay();
        weekStart.setDate(weekStart.getDate() - (day === 0 ? 6 : day - 1));

        const monthStart = new Date(now.getFullYear(), now.getMonth(), 1);
        const yearStart = new Date(now.getFullYear(), 0, 1);

        const daily = { total: 0, count: 0, units: 0 };
        const weekly = { total: 0, count: 0, units: 0 };
        const monthly = { total: 0, count: 0, units: 0 };
        const annual = { total: 0, count: 0, units: 0 };

        // One bucket per day for the last 7 days (oldest first).
        const last7 = {};
        for (let i = 6; i >= 0; i--) {
            const d = new Date(todayStart);
            d.setDate(d.getDate() - i);
            last7[dayKey(d)] = {
                label: shortDate(d),
                fullLabel: d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' }),
                total: 0,
                count: 0,
                units: 0
            };
        }

        const active = filterActive();
        const rb = rangeBounds();
        const rangeInfo = rb ? buildRangeBuckets(rb) : null;
        const range = { total: 0, count: 0, units: 0 };
        // Printed report: every sale inside the report period (the chosen From/To days, else the last 7 days).
        const rep = { orders: 0, sales: 0, units: 0, rows: new Map() };
        ordersCache.forEach(o => {
            if (!isCountedSale(o)) return;

            // No filter: the order's own total (exactly as before).
            // Filter on: only the lines that match, so an order of 3 products counts just the one asked for.
            let amount, units = 0;
            if (active) {
                const lines = (o.items || []).filter(matchesFilter);
                if (!lines.length) return;
                amount = lines.reduce((sum, i) => sum + lineAmount(i), 0);
                units = lines.reduce((sum, i) => sum + (Number(i.qty || i.quantity) || 0), 0);
            } else {
                amount = saleAmount(o);
            }
            const date = saleDate(o);

            if (date >= todayStart) { daily.total += amount; daily.count++; daily.units += units; }
            if (date >= weekStart) { weekly.total += amount; weekly.count++; weekly.units += units; }
            if (date >= monthStart) { monthly.total += amount; monthly.count++; monthly.units += units; }
            if (date >= yearStart) { annual.total += amount; annual.count++; annual.units += units; }

            const bucket = last7[dayKey(date)];
            if (bucket) { bucket.total += amount; bucket.count++; bucket.units += units; }

            // Same period as the chart/table used to show; feeds the printed report only.
            const inPeriod = rb ? (date >= rb.start && date < rb.endExclusive) : !!bucket;
            if (inPeriod) {
                rep.orders++;
                rep.sales += amount;
                (active ? (o.items || []).filter(matchesFilter) : (o.items || [])).forEach(i => {
                    const qty = Number(i.qty || i.quantity) || 0;
                    const total = lineAmount(i);
                    const unit = qty > 0 ? total / qty : (Number(i.price) || 0);
                    const name = i.name || 'Item';
                    const day0 = new Date(date.getFullYear(), date.getMonth(), date.getDate());
                    const key = dayKey(day0) + '|' + name + '|' + unit.toFixed(2);
                    let row = rep.rows.get(key);
                    if (!row) { row = { day: day0, name, unit, qty: 0, total: 0 }; rep.rows.set(key, row); }
                    row.qty += qty;
                    row.total += total;
                    rep.units += qty;
                });
            }

            // Inside the chosen From/To days (both included)?
            if (rb && date >= rb.start && date < rb.endExclusive) {
                range.total += amount; range.count++; range.units += units;
                const rBucket = rangeInfo.buckets[rangeInfo.keyOf(date)];
                if (rBucket) { rBucket.total += amount; rBucket.count++; rBucket.units += units; }
            }
        });

        setCard('daily', daily, todayStart.toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' }));
        setCard('weekly', weekly, `${shortDate(weekStart)} – ${shortDate(now)}`);
        setCard('monthly', monthly, now.toLocaleDateString('en-US', { month: 'long', year: 'numeric' }));
        setCard('annual', annual, `Year ${now.getFullYear()}`);

        const summary = document.getElementById('filterSummary');
        const summaryParts = [];
        if (active) summaryParts.push(`Showing sales for <b>${escHtml(filterLabel())}</b> only. Totals count just the matching items, not whole orders.`);
        if (rb) summaryParts.push(`Date range: <b>${escHtml(rangeText())}</b> (both days included).`);
        summary.style.display = summaryParts.length ? 'block' : 'none';
        summary.innerHTML = summaryParts.join('<br>');

        // The range card + the chart/table follow the From/To dates; without a range they show the last 7 days as before.
        const rangeCard = document.getElementById('rangeCard');
        rangeCard.style.display = rb ? '' : 'none';
        if (rb) setCard('range', range, rangeText());

        const days = Object.values(rb ? rangeInfo.buckets : last7);
        document.getElementById('trendTitle').textContent = rb
            ? `Sales Trend (${rangeText()})`
            : 'Sales Trend (Last 7 Days)';
        drawChart(days.map(d => d.label), days.map(d => d.total));
        renderPrintTable(days, rb ? `Total (${rangeText()})` : 'Total (7 days)');

        const periodStart = new Date(todayStart); periodStart.setDate(periodStart.getDate() - 6);
        renderPrintReport(rep, rb ? rangeText() : `${fullDate(periodStart)} – ${fullDate(todayStart)} (Last 7 days)`);
    }

    // Fills the 3 sections of the printed report: Sales Summary, Sales Details, Best-Selling Products.
    function renderPrintReport(rep, periodLabel) {
        document.getElementById('printPeriod').textContent = periodLabel;

        // 1) Summary
        document.getElementById('repSummaryBody').innerHTML =
            `<tr><td class="k">Total Sales</td><td class="num">${peso(rep.sales)}</td></tr>` +
            `<tr><td class="k">Total Orders</td><td class="num">${rep.orders}</td></tr>` +
            `<tr><td class="k">Total Bouquets Sold</td><td class="num">${rep.units}</td></tr>`;

        // 2) Details: one line per date + product, oldest first
        const rows = Array.from(rep.rows.values()).sort((a, b) => (a.day - b.day) || a.name.localeCompare(b.name));
        const itemsTotal = rows.reduce((sum, r) => sum + r.total, 0);
        const extra = rep.sales - itemsTotal;   // delivery fees / adjustments that are in the order total but not in the item lines
        let html = rows.map(r =>
            `<tr><td>${fullDate(r.day)}</td><td>${escHtml(r.name)}</td><td class="num">${r.qty}</td><td class="num">${peso(r.unit)}</td><td class="num">${peso(r.total)}</td></tr>`
        ).join('');
        if (!rows.length) html = '<tr><td colspan="5" style="text-align:center;">No sales in this period.</td></tr>';
        else {
            if (Math.abs(extra) >= 0.005) {
                html += `<tr class="sub"><td colspan="4">Items subtotal</td><td class="num">${peso(itemsTotal)}</td></tr>` +
                        `<tr class="sub"><td colspan="4">Delivery fees &amp; adjustments</td><td class="num">${peso(extra)}</td></tr>`;
            }
            html += `<tr class="total"><td colspan="2">Total Sales</td><td class="num">${rep.units}</td><td></td><td class="num">${peso(rep.sales)}</td></tr>`;
        }
        document.getElementById('repDetailBody').innerHTML = html;

        // 3) Best sellers: top 5 products by quantity sold in the period
        const byProduct = new Map();
        rows.forEach(r => {
            const p = byProduct.get(r.name) || { name: r.name, qty: 0, total: 0 };
            p.qty += r.qty; p.total += r.total;
            byProduct.set(r.name, p);
        });
        const best = Array.from(byProduct.values()).sort((a, b) => (b.qty - a.qty) || (b.total - a.total)).slice(0, 5);
        document.getElementById('repBestBody').innerHTML = best.length
            ? best.map((p, n) => `<tr><td>${n + 1}</td><td>${escHtml(p.name)}</td><td class="num">${p.qty}</td><td class="num">${peso(p.total)}</td></tr>`).join('')
            : '<tr><td colspan="4" style="text-align:center;">No sales in this period.</td></tr>';
    }

    // ---------- Calendar popup (own, so it looks and works the same in every browser) ----------
    // Attach it to a text input. Typing a date still works (YYYY-MM-DD or M/D/YYYY); the calendar is the easy way.
    // Picking a day writes 'YYYY-MM-DD' into the input and fires a normal 'change' event, so the filter code does not care which way the date came in.
    function attachDatePicker(input, maxDate) {
        const wrap = input.closest('.dp-wrap');
        const btn = wrap.querySelector('.dp-btn');
        const pop = document.createElement('div');
        pop.className = 'dp-pop';
        wrap.appendChild(pop);
        let viewY, viewM;
        const MONTHS = ['January','February','March','April','May','June','July','August','September','October','November','December'];

        function isoOf(y, m, d) { return y + '-' + String(m + 1).padStart(2, '0') + '-' + String(d).padStart(2, '0'); }
        function validIso(str) {
            if (!/^\d{4}-\d{2}-\d{2}$/.test(str)) return false;
            const d = parseDay(str);
            return dayKey(d) === str;                          // rejects 2026-02-31 and the like
        }

        function render() {
            const selected = validIso(input.value) ? input.value : '';
            const todayIso = dayKey(new Date());
            const first = new Date(viewY, viewM, 1);
            const blanks = first.getDay();                    // Sunday = 0
            const daysIn = new Date(viewY, viewM + 1, 0).getDate();
            let html = `<div class="dp-head"><button type="button" class="dp-nav" data-nav="-1" aria-label="Previous month">&lsaquo;</button>` +
                       `<span class="dp-title">${MONTHS[viewM]} ${viewY}</span>` +
                       `<button type="button" class="dp-nav" data-nav="1" aria-label="Next month">&rsaquo;</button></div><div class="dp-grid">` +
                       ['Su','Mo','Tu','We','Th','Fr','Sa'].map(x => `<div class="dp-dow">${x}</div>`).join('');
            for (let i = 0; i < blanks; i++) html += '<button type="button" class="dp-day blank" tabindex="-1" disabled></button>';
            for (let d = 1; d <= daysIn; d++) {
                const iso = isoOf(viewY, viewM, d);
                const cls = 'dp-day' + (iso === todayIso ? ' today' : '') + (iso === selected ? ' sel' : '');
                html += `<button type="button" class="${cls}" data-iso="${iso}" ${iso > maxDate ? 'disabled' : ''}>${d}</button>`;
            }
            html += `</div><div class="dp-foot"><button type="button" class="dp-link" data-act="today">Today</button><button type="button" class="dp-link" data-act="clear">Clear</button></div>`;
            pop.innerHTML = html;
        }

        function setValue(iso) {
            input.value = iso;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        }
        function open() {
            document.querySelectorAll('.dp-pop.open').forEach(p => { if (p !== pop) p.classList.remove('open'); });
            const base = validIso(input.value) ? parseDay(input.value) : new Date();
            viewY = base.getFullYear(); viewM = base.getMonth();
            render();
            pop.classList.add('open');
            pop.style.transform = '';
            const r = pop.getBoundingClientRect();              // keep it inside a narrow phone screen
            if (r.right > window.innerWidth - 8) pop.style.transform = `translateX(${window.innerWidth - 8 - r.right}px)`;
        }
        function close() { pop.classList.remove('open'); }

        input.addEventListener('click', open);
        input.addEventListener('focus', open);
        btn.addEventListener('click', (e) => { e.stopPropagation(); pop.classList.contains('open') ? close() : open(); });
        pop.addEventListener('mousedown', (e) => e.preventDefault());   // keep focus, so the input does not blur-and-reformat mid-click
        pop.addEventListener('click', (e) => {
            const nav = e.target.closest('[data-nav]');
            const day = e.target.closest('[data-iso]');
            const act = e.target.closest('[data-act]');
            if (nav) {
                viewM += Number(nav.dataset.nav);
                if (viewM < 0) { viewM = 11; viewY--; } else if (viewM > 11) { viewM = 0; viewY++; }
                render();
            } else if (day && !day.disabled) { setValue(day.dataset.iso); close(); input.blur(); }
            else if (act && act.dataset.act === 'today') { setValue(maxDate); close(); input.blur(); }
            else if (act && act.dataset.act === 'clear') { setValue(''); close(); input.blur(); }
        });
        // pointerdown (not click): a click on 'next month' re-draws the calendar, so by the time 'click' fires the pressed button is already gone from the page and would look like an outside click.
        document.addEventListener('pointerdown', (e) => { if (!wrap.contains(e.target)) close(); });
        input.addEventListener('keydown', (e) => { if (e.key === 'Escape') close(); if (e.key === 'Enter') { e.preventDefault(); close(); input.blur(); } });

        // Typed text -> clean 'YYYY-MM-DD', or cleared if it is not a real date (or is in the future).
        input.addEventListener('change', () => {
            let v = input.value.trim();
            const us = v.match(/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4})$/);              // 11/6/2026
            if (us) v = us[3] + '-' + us[1].padStart(2, '0') + '-' + us[2].padStart(2, '0');
            if (!validIso(v) || v > maxDate) v = '';
            input.value = v;
        });
    }

    // From / To date inputs. A change updates the filter and redraws everything (no new database trip needed).
    function initDateFilter() {
        const fromEl = document.getElementById('dateFrom');
        const toEl = document.getElementById('dateTo');
        const todayStr = dayKey(new Date());                // a sale cannot be dated in the future

        // Attach FIRST: its own 'change' listener cleans the typed text before the filter listener below reads it.
        attachDatePicker(fromEl, todayStr);
        attachDatePicker(toEl, todayStr);

        function onDateChange() {
            // If the person picks a From that is after the To (or the reverse), swap them so the range is never empty by mistake.
            if (fromEl.value && toEl.value && fromEl.value > toEl.value) {
                const t = fromEl.value; fromEl.value = toEl.value; toEl.value = t;
            }
            filter.from = fromEl.value;
            filter.to = toEl.value;
            syncFilterUi();
            recompute();
        }
        fromEl.addEventListener('change', onDateChange);
        toEl.addEventListener('change', onDateChange);
    }

    // ---------- Live data ----------
    document.addEventListener('DOMContentLoaded', () => {
        // Branch display name for the printout (falls back to the id).
        db.collection('branches').doc(window.currentBranch).get()
            .then(doc => { if (doc.exists) branchName = doc.data().name || window.currentBranch; })
            .catch(() => { /* keep the id */ });

        // 1) Product catalog (inventory of this branch) -> feeds the type chips and the product search.
        db.collection('branches').doc(window.currentBranch).collection('inventory').onSnapshot(snap => {
            inventoryCatalog = new Map();
            snap.forEach(doc => {
                const d = doc.data();
                inventoryCatalog.set(doc.id, { key: doc.id, name: d.name || 'Unnamed', category: d.category || 'Uncategorized', image: d.image || '', price: d.price });
            });
            rebuildCatalog();
        }, err => console.warn('Could not load the product list for the filter:', err));

        // 2) Orders. We keep the raw orders and let recompute() do the math, so changing a filter
        //    never needs another trip to the database.
        db.collection('orders').where('branchId', '==', window.currentBranch).onSnapshot(snap => {
            ordersCache = [];
            snap.forEach(doc => ordersCache.push(doc.data()));
            rebuildCatalog();   // also learns about products that were sold but are no longer in inventory
            recompute();
        }, err => {
            console.error('Sales report listener error:', err);
            ['daily', 'weekly', 'monthly', 'annual'].forEach(p => {
                document.getElementById(p + 'Meta').innerText = 'Could not load sales: ' + err.message;
            });
        });

        initReportFilter();
        initDateFilter();
    });
</script>

<?php include 'templates/footer.php'; ?>