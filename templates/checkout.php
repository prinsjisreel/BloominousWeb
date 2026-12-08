<?php
/**
 * BLOOMINOUS - Checkout Page
 * Handles order summary, shipping details, initiates payment, calculates fraud thresholds, and tracks distance anomalies.
 *
 * CUSTOMER INFO FLOW (aligned with BloominousApp's delivery_details_page.dart):
 *   Recipient Information -> Gift Checkout -> Delivery Location (Region /
 *   Province / City / Barangay picker popup, postal auto-fill, street search
 *   with suggestions, GPS auto-fill of ALL location fields) -> Route map +
 *   Nearest Branch -> Order Notes -> Payment Method -> Summary.
 *   The address string, delivery-fee formula, nearest-branch rule and
 *   payment-method values are IDENTICAL on web and app, so orders from both
 *   platforms land in Firestore in one consistent shape.
 *
 * CART SOURCE:
 *   The Order Summary reads the customer's Firestore cart (carts/{uid})
 *   through assets/script/bloom_cart.js — the same service shop.php uses.
 *
 * PAYMENT FLOW (GCash / Maya via PayMongo):
 *   1. submit_order.php creates the order (fraud checks, paymentStatus 'Pending').
 *   2. assets/script/online_payment.js -> create_payment_session.php returns a
 *      PayMongo-hosted GCash/Maya page, and the browser is sent there.
 *   3. PayMongo's webhook (paymongo_webhook.php) marks the order 'Paid'.
 * If step 2 fails or the customer backs out, the created order is remembered
 * in sessionStorage so "Continue Payment" retries THAT order instead of
 * creating a duplicate one.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Security Check - Allow both users and admins
$user_id = $_SESSION['user_id'] ?? $_SESSION['admin_id'] ?? null;
if (!$user_id) {
    header("Location: ../index.php");
    exit();
}

$user_name = $_SESSION['username'] ?? $_SESSION['admin_name'] ?? 'Valued Customer';
$user_email = $_SESSION['email'] ?? '';

// Get order details from session or URL
$amount = isset($_GET['amount']) ? floatval($_GET['amount']) : (isset($_SESSION['checkout_amount']) ? $_SESSION['checkout_amount'] : 0);
$items = isset($_SESSION['cart']) ? $_SESSION['cart'] : [];
// NOTE: cancel.php's "Try Again" link arrives as checkout.php?resume=1 with no
// amount and an already-cleared cart, so let it through. The JS below then
// checks whether an unpaid GCash/Maya order really exists to resume.
$allowResume = isset($_GET['resume']);
if ($amount <= 0 && empty($items) && !$allowResume) {
    header("Location: shop.php");
    exit();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Checkout | BloomShop</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    
    <!-- Firebase SDK -->
    <script src="https://www.gstatic.com/firebasejs/10.8.0/firebase-app-compat.js"></script>
    <script src="https://www.gstatic.com/firebasejs/10.8.0/firebase-firestore-compat.js"></script>
    <script src="https://www.gstatic.com/firebasejs/10.8.0/firebase-auth-compat.js"></script>
    <!-- Shared Firestore cart service (must load AFTER the Firebase SDK) -->
    <script src="../assets/script/bloom_cart.js"></script>
    <script src="../assets/script/device_fingerprint.js"></script>
    <!-- GCash / Maya (PayMongo) client helper -->
    <script src="../assets/script/online_payment.js"></script>
    <!-- Rewards Catalog (same rules as the app's reward_catalog.dart) -->
    <script src="../assets/script/reward_catalog.js?v=1"></script>
    <!-- Restriction notice + appeal link (same flow as BloominousApp).
         It only draws the notice + appeal link into #restrictionNotice. This
         page locks the payment dropdown and the place-order button itself
         (updatePaymentAvailability), so lockSelectors stays empty to avoid
         two scripts fighting over the same buttons. -->
    <script>
        window.BLOOM_APPEAL_CONFIG = {
            mount: '#restrictionNotice',
            lockSelectors: []
        };
    </script>
    <script src="../assets/script/restriction_appeal.js"></script>
    <script>
        // SAFETY NET: if online_payment.js fails to load (missing file, wrong
        // path, 404 on the server), the page must NOT crash. Without this, the
        // first call to bloomIsOnlinePayment() throws "is not a function" and
        // stops the whole checkout script — taking the location picker, map,
        // and branch loading down with it. The `||` keeps the real helper when
        // it did load, and only fills in a stand-in when it didn't.
        window.bloomIsOnlinePayment = window.bloomIsOnlinePayment || function (method) {
            const m = String(method || '').trim().toLowerCase();
            return m === 'gcash' || m === 'maya' || m === 'paymaya';
        };
        window.bloomStartOnlinePayment = window.bloomStartOnlinePayment || async function () {
            console.error('online_payment.js did not load — check assets/script/online_payment.js exists on the server.');
            throw new Error('GCash/Maya payment is temporarily unavailable. Your order is saved — please try again shortly or choose another payment method.');
        };
    </script>

    <!-- Leaflet (OpenStreetMap) - free, no API key needed, works on localhost -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js"></script>
    
    <style>
        :root {
            --primary: #f97316;
            --primary-light: #fff7ed;
            --text-main: #1f2937;
            --text-muted: #6b7280;
            --white: #ffffff;
            --bg: #fcf9f2;
        }
        body { 
            font-family: 'Poppins', sans-serif; 
            background-color: var(--bg); 
            color: var(--text-main); 
        }
        .glass-nav {
            background: rgba(255, 255, 255, 0.8);
            backdrop-filter: blur(10px);
            border-bottom: 1px solid rgba(255, 255, 255, 0.3);
        }
        /* Inline SVG fallback for items that have no photo saved in the cart */
        .checkout-container { 
            max-width: 1100px; 
            margin: 0 auto; 
            padding: 40px 20px 60px; 
        }
        .card { 
            background: var(--white); 
            border-radius: 16px; 
            padding: 28px 30px; 
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.03); 
            border: 1px solid #f1ede4; 
        }
        .section-title {
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 1.5px;
            text-transform: uppercase;
            color: #aab;
            margin-bottom: 22px;
        }
        
        .form-group-fieldset {
            position: relative;
            margin-bottom: 24px;
        }
        .form-group-fieldset label.field-label {
            position: absolute;
            top: -10px;
            left: 15px;
            background: white;
            padding: 0 6px;
            font-size: 0.75rem;
            font-weight: 600;
            color: #aaa;
            z-index: 10;
        }
        .form-fieldset-input {
            width: 100%;
            padding: 14px 20px;
            border: 1.5px solid #e2e8f0;
            border-radius: 12px;
            font-size: 0.95rem;
            font-weight: 500;
            color: var(--text-main);
            outline: none;
            transition: all 0.3s;
            background: #fff;
        }
        .form-fieldset-input:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(249, 115, 22, 0.1);
        }
        .form-fieldset-input.input-error {
            border-color: #ff5b5b;
            box-shadow: 0 0 0 3px rgba(255, 91, 91, 0.1);
        }
        select.form-fieldset-input {
            appearance: none;
            -webkit-appearance: none;
            padding-right: 44px;
            cursor: pointer;
        }
        .select-chevron {
            pointer-events: none;
            position: absolute;
            top: 0;
            bottom: 0;
            right: 16px;
            display: flex;
            align-items: center;
            color: #9ca3af;
            font-size: 0.7rem;
        }

        /* Gift toggle switch (mirrors the app's SwitchListTile) */
        .switch { position: relative; width: 48px; height: 28px; flex-shrink: 0; }
        .switch input { opacity: 0; width: 0; height: 0; }
        .switch .slider {
            position: absolute; inset: 0; background: #e2e8f0;
            border-radius: 999px; transition: 0.2s; cursor: pointer;
        }
        .switch .slider::before {
            content: ''; position: absolute; width: 22px; height: 22px; left: 3px; top: 3px;
            background: #fff; border-radius: 50%; transition: 0.2s;
            box-shadow: 0 2px 6px rgba(0,0,0,0.15);
        }
        .switch input:checked + .slider { background: var(--primary); }
        .switch input:checked + .slider::before { transform: translateX(20px); }
        .switch input:focus-visible + .slider { outline: 2px solid var(--primary); outline-offset: 2px; }

        /* Street search suggestions (mirrors the app's suggestion list) */
        .suggestion-list {
            margin-top: -14px;
            margin-bottom: 20px;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            background: #fff;
            box-shadow: 0 10px 25px rgba(0,0,0,0.06);
            overflow: hidden;
        }
        .suggestion-item {
            display: flex;
            gap: 10px;
            align-items: flex-start;
            width: 100%;
            text-align: left;
            padding: 10px 14px;
            font-size: 12px;
            color: var(--text-main);
            border-bottom: 1px solid #f1f5f9;
        }
        .suggestion-item:last-child { border-bottom: none; }
        .suggestion-item:hover { background: #fffdf8; }

        .btn-checkout {
            width: 100%;
            padding: 20px;
            background: var(--primary);
            color: #fff;
            border-radius: 14px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 2px;
            transition: 0.3s;
            box-shadow: 0 8px 20px rgba(249, 115, 22, 0.2);
        }
        .btn-checkout:hover {
            background: #ea580c;
            transform: translateY(-2px);
            box-shadow: 0 12px 28px rgba(249, 115, 22, 0.3);
        }
        .btn-checkout:disabled {
            background: #ccc;
            cursor: not-allowed;
            transform: none;
            box-shadow: none;
        }
        .order-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 15px 0;
            border-bottom: 1px dashed #f3e8d6;
            gap: 12px;
        }
        .order-item:last-child { border-bottom: none; }
        .order-thumb {
            width: 64px;
            height: 64px;
            border-radius: 12px;
            object-fit: cover;
            background: #f3efe8;
            border: 1px solid #f1ede4;
            flex-shrink: 0;
        }

        .qty-btn:disabled {
            opacity: 0.4;
            cursor: wait;
        }

        .map-box {
            width: 100%;
            height: 240px;
            border-radius: 16px;
            border: 1px solid #e2e8f0;
        }
        #map-canvas {
            background-color: #e5e7eb;
            position: relative;
            z-index: 0;
            isolation: isolate;
            overflow: hidden;
        }

        /* Location picker popup tabs (original design) */
        .tab-btn.active {
            color: #ff5252;
            border-bottom: 2px solid #ff5252;
        }
        .tab-btn:disabled {
            cursor: not-allowed;
            opacity: 0.6;
        }

        /* ---- Delivery Date & Time (same look rules as the rest of the form) ---- */
        .schedule-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 12px;
        }
        .schedule-mode-btn, .slot-btn {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 14px 12px;
            border-radius: 16px;
            border: 2px solid #eef0f6;
            background: var(--white);
            color: var(--text-muted);
            font-weight: 800;
            font-size: 12px;
            line-height: 1.3;
            text-align: center;
            cursor: pointer;
            transition: all 0.2s ease;
        }
        .slot-btn { font-size: 11px; padding: 12px 8px; }
        .schedule-mode-btn:hover:not(:disabled), .slot-btn:hover:not(:disabled) {
            border-color: var(--primary);
            color: var(--primary);
        }
        .schedule-mode-btn.active, .slot-btn.active {
            border-color: var(--primary);
            background: var(--primary-light);
            color: var(--primary);
        }
        .slot-btn:disabled {
            opacity: 0.45;
            cursor: not-allowed;
            text-decoration: line-through;
        }

        /* ---------- Saved addresses (address book) ---------- */
        .addr-book-btn { display: inline-flex; align-items: center; gap: 8px; padding: 9px 14px; border-radius: 999px; border: 1px solid #fed7aa; background: #fff7ed; color: #f97316; font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: .1em; cursor: pointer; transition: .2s; }
        .addr-book-btn:hover { background: #ffedd5; }
        .addr-count { background: #f97316; color: #fff; border-radius: 999px; font-size: 9px; padding: 1px 7px; }
        .addr-card { border: 1.5px solid #f1ede4; border-radius: 14px; padding: 14px 16px; background: #fff; }
        .addr-card.active { border-color: #f97316; background: #fffaf5; }
        .addr-name { font-weight: 800; font-size: .85rem; color: #1f2937; }
        .addr-text { font-size: .75rem; color: #6b7280; margin-top: 4px; line-height: 1.5; word-break: break-word; }
        .addr-badge { display: inline-block; background: #f97316; color: #fff; font-size: 9px; font-weight: 800; text-transform: uppercase; letter-spacing: .08em; padding: 2px 7px; border-radius: 5px; margin-left: 6px; }
        .addr-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; }
        .addr-actions button { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: .08em; padding: 7px 12px; border-radius: 9px; border: 1px solid #f1ede4; background: #fff; color: #6b7280; cursor: pointer; }
        .addr-actions button:hover { border-color: #f97316; color: #f97316; }
        .addr-actions button.primary { background: #f97316; border-color: #f97316; color: #fff; }
        .addr-actions button.primary:hover { background: #ea580c; color: #fff; }
        .addr-actions button.danger:hover { border-color: #ef4444; color: #ef4444; }
    </style>
    <!-- Responsive layer for phones/tablets (customer pages) -->
    <link rel="stylesheet" href="../assets/css/bloom-responsive-customer.css?v=<?php echo @filemtime(__DIR__ . '/../assets/css/bloom-responsive-customer.css') ?: 1; ?>">
</head>
<body>
<nav id="shopNav" class="bg-white py-4 shadow-sm sticky top-0 z-50">
    <div class="shop-nav-inner max-w-7xl mx-auto px-4 flex justify-between items-center">
        <a href="landing_page.php" class="flex items-center gap-2">
            <img src="../assets/images/asset.jpg" alt="BLOOM" class="h-8 object-contain">
            <h1 class="text-xl font-black italic tracking-tighter text-orange-500">BLOOM</h1>
        </a>
        <div class="flex items-center gap-6">
            <a href="shop.php" class="text-gray-400 font-bold text-xs uppercase tracking-widest hover:text-orange-500">Shop</a>
            <a href="my_orders.php" class="text-gray-400 font-bold text-xs uppercase tracking-widest hover:text-orange-500">My Orders</a>
            <a href="../logout.php" class="text-red-400 font-bold text-xs uppercase tracking-widest">Logout</a>
        </div>
    </div>
</nav>

<div class="checkout-container">
    <!-- Restriction notice + "Appeal this restriction" link (drawn by restriction_appeal.js) -->
    <div id="restrictionNotice" class="mb-8"></div>

    <!-- Unpaid GCash/Maya Order Notice (shown when an order was created but not yet paid) -->
    <div id="pendingPaymentNotice" class="hidden w-full mb-8 bg-[#fff7ed] border border-[#fed7aa] text-[#1f2937] p-5 rounded-3xl flex flex-col sm:flex-row sm:items-center gap-4 shadow-sm">
        <div class="w-10 h-10 bg-white rounded-full flex items-center justify-center text-[#f97316] flex-shrink-0 text-lg">
            <i class="fa-solid fa-wallet"></i>
        </div>
        <div class="flex-1">
            <h4 class="font-black uppercase text-xs tracking-wider">Order Awaiting Payment</h4>
            <p class="text-xs font-semibold text-[#6b7280] mt-0.5" id="pendingPaymentMessage">Your order was created but not yet paid. Continue with GCash or Maya to complete it.</p>
        </div>
        <button type="button" id="discardPendingBtn" class="text-[10px] font-black uppercase tracking-widest text-gray-400 hover:text-red-500 transition-colors">
            Start a new order
        </button>
    </div>

    <div class="mb-8">
        <h2 class="text-3xl font-extrabold text-[#1f2937] uppercase tracking-tight">Checkout</h2>
        <p class="text-[#6b7280] font-medium mt-2">Complete your order and bring beauty home</p>
    </div>
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-10">
        <!-- Delivery Details (same section order as the app's DeliveryDetailsPage) -->
        <div class="lg:col-span-2 space-y-6">

            <!-- 1. Recipient Information -->
            <div class="card">
                <h3 class="section-title">Recipient Information</h3>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <div class="form-group-fieldset">
                        <label class="field-label" for="recipientName">Recipient Name</label>
                        <input type="text" id="recipientName" class="form-fieldset-input" value="<?php echo htmlspecialchars($_SESSION['username'] ?? ''); ?>" autocomplete="name">
                    </div>
                    <div class="form-group-fieldset">
                        <label class="field-label" for="phone">Phone Number</label>
                        <input type="tel" id="phone" class="form-fieldset-input" placeholder="09XX XXX XXXX" inputmode="tel" maxlength="16" autocomplete="tel">
                        <p id="phoneError" class="hidden text-[10px] font-bold text-red-400 mt-1 ml-2">Enter a valid PH mobile number (11 digits, starts with 09).</p>
                    </div>
                </div>
            </div>

            <!-- 2. Gift Checkout -->
            <div class="card">
                <h3 class="section-title">Gift Checkout</h3>
                <label class="flex items-center justify-between gap-4 cursor-pointer">
                    <div>
                        <p class="text-sm font-bold text-[#1f2937]"><i class="fa-solid fa-gift text-pink-500 mr-1"></i> Send this order as a gift</p>
                        <p id="giftSubtitle" class="text-[11px] text-[#6b7280] font-medium mt-1">Recipient contact details will be kept secure.</p>
                    </div>
                    <span class="switch">
                        <input type="checkbox" id="isGiftCheckbox">
                        <span class="slider"></span>
                    </span>
                </label>
            </div>

            <!-- 3. Delivery Location -->
            <div class="card">
                <div class="flex items-center justify-between gap-3 flex-wrap mb-[22px]">
                    <h3 class="section-title !mb-0">Delivery Location</h3>
                    <!-- Same address book as the app: customers/{uid}/addresses -->
                    <button type="button" id="openAddressBookBtn" class="addr-book-btn">
                        <i class="fa-regular fa-address-book"></i> Saved addresses <span id="addressCountBadge" class="addr-count hidden">0</span>
                    </button>
                </div>

                <!-- Original location picker: opens the Region / Province / City / Barangay popup -->
                <div class="form-group-fieldset">
                    <label class="field-label" for="regionCityBarangay">Region, Province, City, Barangay</label>
                    <div class="relative">
                        <input type="text" id="regionCityBarangay" class="form-fieldset-input cursor-pointer pr-10" readonly placeholder="Select Location">
                        <div class="absolute inset-y-0 right-0 flex items-center px-4 text-gray-400 pointer-events-none">
                            <i class="fa-solid fa-chevron-down text-xs"></i>
                        </div>
                    </div>
                </div>

                <div class="form-group-fieldset">
                    <label class="field-label" for="street" id="streetLabel">Street Name, Building, House No.</label>
                    <textarea id="street" rows="2" class="form-fieldset-input resize-none pr-12" placeholder="e.g., 64 Lias Road" autocomplete="off"></textarea>
                    <span id="streetSpinner" class="hidden absolute right-4 top-4 text-[#f97316]"><i class="fa-solid fa-spinner fa-spin"></i></span>
                </div>
                <div id="streetSuggestions" class="hidden suggestion-list"></div>

                <div id="recipientConfirmedBadge" class="hidden -mt-3 mb-6 p-3 rounded-xl bg-green-50 text-green-600 text-[11px] font-bold flex items-center gap-2">
                    <i class="fa-solid fa-circle-check"></i> Recipient address confirmed for delivery.
                </div>

                <!-- Route map: branch -> delivery destination -->
                <div id="mapPlaceholder" class="map-box bg-slate-50 flex flex-col items-center justify-center gap-2 text-gray-400">
                    <i class="fa-solid fa-map-location-dot text-4xl text-[#f97316]/40"></i>
                    <span id="mapPlaceholderText" class="text-xs font-bold text-center px-6">Your delivery route will appear here</span>
                </div>
                <div id="map-canvas" class="map-box hidden"></div>

                <div id="nearestBranchCard" class="hidden mt-4 p-4 rounded-2xl bg-blue-50/60 border border-blue-100 flex items-center gap-3">
                    <i class="fa-solid fa-store text-blue-500"></i>
                    <div>
                        <p id="nearestBranchName" class="text-sm font-bold text-[#1f2937]"></p>
                        <p id="nearestBranchDistance" class="text-[11px] font-semibold text-[#6b7280]"></p>
                    </div>
                </div>

                <!-- Shown instead of the branch card when no branch delivers to the chosen address -->
                <div id="outsideAreaCard" class="hidden mt-4 p-4 rounded-2xl bg-red-50 border border-red-100 flex items-start gap-3">
                    <i class="fa-solid fa-circle-exclamation text-red-500 mt-0.5"></i>
                    <div>
                        <p class="text-sm font-bold text-red-600">Outside our delivery area</p>
                        <p id="outsideAreaText" class="text-[11px] font-semibold text-red-500 leading-relaxed"></p>
                    </div>
                </div>

                <button type="button" id="getLocationBtn" class="mt-4 px-5 py-3 bg-[#f97316] text-white rounded-xl font-black text-[10px] uppercase tracking-widest hover:bg-[#ea580c] transition-all flex items-center gap-2 shadow-sm disabled:opacity-60 disabled:cursor-wait">
                    <i class="fa-solid fa-location-crosshairs text-xs"></i> Get Current Location
                </button>

                <!-- Save for next time (ticked by default for a first address) -->
                <label id="saveAddressRow" class="mt-5 flex items-center gap-3 cursor-pointer text-[12px] font-semibold text-[#1f2937]">
                    <input type="checkbox" id="saveAddressCheckbox" class="w-4 h-4" style="accent-color:#f97316;">
                    <span id="saveAddressLabel">Save this address for next time</span>
                </label>
                <div id="editingAddressRow" class="hidden mt-5 p-4 rounded-2xl bg-orange-50 border border-orange-100 flex items-center justify-between gap-3 flex-wrap">
                    <p class="text-[11px] font-bold text-[#1f2937] m-0"><i class="fa-solid fa-pen text-orange-500 mr-1"></i> You are editing a saved address.</p>
                    <div class="flex gap-2">
                        <button type="button" id="cancelEditAddressBtn" class="px-4 py-2 rounded-xl border border-gray-200 bg-white text-[10px] font-black uppercase tracking-widest text-gray-500">Cancel</button>
                        <button type="button" id="updateSavedAddressBtn" class="px-4 py-2 rounded-xl bg-[#f97316] text-white text-[10px] font-black uppercase tracking-widest">Update saved address</button>
                    </div>
                </div>
            </div>

            <!-- 4. Order Notes -->
            <div class="card">
                <h3 class="section-title">Order Notes</h3>
                <div class="form-group-fieldset !mb-0">
                    <label class="field-label" for="orderNotes">Specific instructions (Optional)</label>
                    <textarea id="orderNotes" rows="3" maxlength="500" class="form-fieldset-input resize-none" placeholder="e.g., Leave at the guardhouse, call upon arrival"></textarea>
                </div>
            </div>

            <!-- 4b. Delivery Date & Time — same choices and rules as the app:
                 "As soon as possible" or a date + one of five 2-hour windows,
                 at least 3 hours ahead and at most 30 days ahead (Manila time). -->
            <div class="card" id="deliveryScheduleCard">
                <h3 class="section-title">Delivery Date &amp; Time</h3>
                <div class="schedule-grid mb-4">
                    <button type="button" id="scheduleAsapBtn" class="schedule-mode-btn active">
                        <i class="fa-solid fa-bolt"></i> As soon as possible
                    </button>
                    <button type="button" id="scheduleLaterBtn" class="schedule-mode-btn">
                        <i class="fa-regular fa-calendar"></i> Pick date &amp; time
                    </button>
                </div>
                <p id="scheduleAsapHint" class="text-[11px] text-[#6b7280] font-semibold leading-relaxed">
                    We will prepare and deliver your flowers as soon as we can.
                </p>
                <!-- ASAP only: an optional exact "deliver by" time today -->
                <div id="asapTimeWrap" class="mt-4">
                    <div class="form-group-fieldset">
                        <label class="field-label" for="asapTime">Deliver by (required, today)</label>
                        <input type="time" id="asapTime" class="form-fieldset-input" step="900">
                    </div>
                    <div class="flex items-center justify-between gap-3 -mt-2">
                        <p id="asapTimeMessage" class="text-[11px] text-[#6b7280] font-semibold leading-relaxed m-0"></p>
                    </div>
                </div>
                <div id="schedulePicker" class="hidden">
                    <div class="form-group-fieldset">
                        <label class="field-label" for="scheduleDate">Delivery date</label>
                        <input type="date" id="scheduleDate" class="form-fieldset-input">
                    </div>
                    <p class="text-[10px] text-gray-400 font-black uppercase tracking-widest mb-3">Time window</p>
                    <div id="scheduleSlots" class="schedule-grid"></div>
                    <p id="scheduleMessage" class="text-[11px] text-[#6b7280] font-semibold leading-relaxed mt-4"></p>
                </div>
            </div>

            <!-- 5. Payment Method — values are the shared Bloominous contract: 'gcash' | 'maya' | 'cod' -->
            <div class="card">
                <h3 class="section-title">Payment Method</h3>
                <div class="form-group-fieldset">
                    <label class="field-label" for="paymentMethod">Select Payment Method</label>
                    <select id="paymentMethod" class="form-fieldset-input">
                        <option value="gcash">GCash</option>
                        <option value="maya">Maya</option>
                        <option value="cod" id="codOption">Cash on Delivery</option>
                    </select>
                    <span class="select-chevron"><i class="fa-solid fa-chevron-down"></i></span>
                </div>
                <div id="onlinePaymentHint" class="-mt-3 p-4 rounded-2xl bg-[#fffdf8] border border-gray-100 flex items-start gap-3">
                    <i class="fa-solid fa-shield-halved text-[#f97316] mt-0.5"></i>
                    <p class="text-[11px] text-[#6b7280] font-semibold leading-relaxed">
                        After placing your order, you'll be taken to PayMongo's secure page to approve the payment in your
                        <span id="onlinePaymentHintWallet" class="font-black text-[#1f2937]">GCash</span> app. No screenshots needed — we confirm your payment automatically.
                    </p>
                </div>
                <div id="codRestrictedNotice" class="hidden -mt-3 p-4 rounded-2xl bg-amber-50 border border-amber-200 flex items-start gap-3">
                    <i class="fa-solid fa-shield-cat text-amber-600 mt-0.5 text-base flex-shrink-0"></i>
                    <div>
                        <p class="text-xs font-black text-amber-900 m-0">Dynamic COD Gating Active (Restricted Tier: 50-86% Risk)</p>
                        <p class="text-[11px] text-amber-800 font-semibold leading-relaxed m-0 mt-1">
                            Cash-on-Delivery is unavailable for this account to protect fresh perishable bouquet inventory. Please pay online via <strong>GCash</strong> or <strong>Maya</strong> so our florists can safely begin handcrafting your floral arrangement.
                        </p>
                    </div>
                </div>
            </div>

            <!-- 6. Reward Voucher: tap to open the Rewards Catalog (one per order) -->
            <div class="card">
                <h3 class="section-title">Reward Voucher</h3>
                <button type="button" id="rewardPickBtn" class="w-full flex items-center gap-3 p-4 rounded-2xl bg-amber-50 border border-amber-200 text-left">
                    <i class="fa-solid fa-ticket text-[#f59e0b]"></i>
                    <span class="flex-1 min-w-0">
                        <span class="block text-sm font-bold text-[#1f2937]" id="rewardPickTitle">Select a reward</span>
                        <span class="block text-xs text-[#6b7280] mt-0.5" id="rewardPickSub">Tap to open the Rewards Catalog</span>
                    </span>
                    <i class="fa-solid fa-chevron-right text-gray-400"></i>
                </button>
            </div>
        </div>

        <!-- Order Summary -->
        <div class="lg:col-span-1">
            <div class="card sticky top-32">
                <h3 class="text-xl font-black text-[#1f2937] mb-8 uppercase tracking-tight">Order Summary</h3>
                <div class="mb-8" id="orderItemsDisplay"></div>
                <div class="space-y-4 pt-6 border-t border-gray-100">
                    <div class="flex justify-between items-center">
                        <span class="text-sm font-bold text-[#6b7280]">Subtotal</span>
                        <span class="font-bold text-[#1f2937]" id="subtotalDisplay">₱0.00</span>
                    </div>
                    <div class="flex justify-between items-center hidden" id="voucherRow">
                        <span class="text-sm font-bold text-[#6b7280]" id="voucherLabel">Voucher</span>
                        <span class="font-bold text-green-600" id="voucherDisplay"></span>
                    </div>
                    <div class="flex justify-between items-start gap-3">
                        <span class="text-sm font-bold text-[#6b7280] min-w-0 break-words" id="deliveryFeeLabel">Delivery Fee</span>
                        <span class="font-bold text-[#1f2937] whitespace-nowrap" id="shippingDisplay">—</span>
                    </div>
                    <div class="flex justify-between items-start gap-3">
                        <span class="text-sm font-bold text-[#6b7280]">Delivery</span>
                        <span class="font-bold text-[#1f2937] text-right text-sm" id="deliveryScheduleDisplay">As soon as possible</span>
                    </div>
                    <div class="flex justify-between items-center pt-4 border-t border-gray-100">
                        <span class="text-lg font-black text-[#1f2937]">Total</span>
                        <span class="text-2xl font-black text-[#f97316]" id="totalDisplay">₱0.00</span>
                    </div>
                </div>
                <button type="button" id="placeOrderBtn" class="btn-checkout mt-10">
                    Place Order &amp; Pay
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Location Selection Dialog Modal Box Area (original design) -->
<div id="locationModal" class="fixed inset-0 z-50 bg-black/40 backdrop-blur-sm hidden flex items-center justify-center p-4 animate-fade-in">
    <div class="bg-white rounded-3xl w-full max-w-xl overflow-hidden shadow-2xl flex flex-col h-[500px]">
        <div class="p-6 border-b border-gray-100 flex justify-between items-center bg-gray-50/50">
            <h3 class="text-lg font-bold text-gray-800">Select Delivery Location</h3>
            <button type="button" id="closeLocationModalBtn" class="text-gray-400 hover:text-red-500 transition-colors">
                <i class="fa-solid fa-xmark text-lg"></i>
            </button>
        </div>
        <div class="grid grid-cols-4 text-center border-b border-gray-100 text-sm font-bold text-gray-400 bg-white">
            <button type="button" id="tab-regions" class="tab-btn py-3 active">Region</button>
            <button type="button" id="tab-provinces" class="tab-btn py-3" disabled>Province</button>
            <button type="button" id="tab-cities" class="tab-btn py-3" disabled>City</button>
            <button type="button" id="tab-barangays" class="tab-btn py-3" disabled>Barangay</button>
        </div>
        <div id="modal-list-container" class="flex-1 overflow-y-auto p-4 space-y-1 bg-white">
            <p class="text-center text-xs text-gray-400 italic py-8">Loading geo directories data...</p>
        </div>
    </div>
</div>

<!-- Saved addresses (address book) -->
<div id="addressBookModal" class="fixed inset-0 z-50 bg-black/40 backdrop-blur-sm hidden flex items-center justify-center p-4">
    <div class="bg-white rounded-3xl w-full max-w-xl overflow-hidden shadow-2xl flex flex-col max-h-[85vh]">
        <div class="p-6 border-b border-gray-100 flex justify-between items-center bg-gray-50/50">
            <h3 class="text-lg font-bold text-gray-800">Saved Addresses</h3>
            <button type="button" id="closeAddressBookBtn" class="text-gray-400 hover:text-red-500 transition-colors" aria-label="Close">
                <i class="fa-solid fa-xmark text-lg"></i>
            </button>
        </div>
        <div id="addressBookList" class="flex-1 overflow-y-auto p-5 space-y-3 bg-white"></div>
        <div class="p-5 border-t border-gray-100 bg-white">
            <button type="button" id="addNewAddressBtn" class="w-full py-3 rounded-xl bg-[#f97316] text-white font-black text-[11px] uppercase tracking-widest hover:bg-[#ea580c] transition-all">
                <i class="fa-solid fa-plus mr-1"></i> Add new address
            </button>
        </div>
    </div>
</div>

<!-- Toast (the web's version of the app's SnackBar) -->
<div id="toast" class="hidden fixed bottom-6 left-1/2 -translate-x-1/2 z-[70] max-w-md w-[calc(100%-2rem)] px-5 py-4 rounded-2xl shadow-2xl text-xs font-bold text-white"></div>

<style>
    .otp-box {
        width: 40px;
        height: 48px;
        border: 2px solid #e2e8f0;
        border-radius: 12px;
        text-align: center;
        font-weight: 900;
        font-size: 1.1rem;
        color: var(--text-main);
    }
    .otp-box:focus { border-color: var(--primary); outline: none; }
</style>

<script>
    <?php
        $configPath = __DIR__ . '/../firebase-applet-config.json';
        if (file_exists($configPath)) {
            $firebaseConfigJson = file_get_contents($configPath);
            echo "const firebaseConfig = " . $firebaseConfigJson . ";";
        } else {
            echo "const firebaseConfig = {};";
        }

        // The Google Maps key lives in config.local.php (git-ignored, like the other keys).
        $localConfig = __DIR__ . '/../config.local.php';
        if (file_exists($localConfig)) { require_once $localConfig; }
        $mapsKey = getenv('GOOGLE_MAPS_PLATFORM_KEY') ?: '';
        if (strpos($mapsKey, 'PASTE_') === 0) { $mapsKey = ''; }   // still the placeholder = no key
        echo 'const GOOGLE_MAPS_KEY = ' . json_encode((string) $mapsKey) . ';';
    ?>
    
    if (firebaseConfig.apiKey) {
        firebase.initializeApp(firebaseConfig);
        const db = firebase.firestore();
        const auth = firebase.auth();
        const userId = "<?php echo $user_id; ?>";

        // Resolves once Firebase has restored the signed-in user after a page
        // load. Firestore reads made before this can fail with "permission
        // denied" simply because auth wasn't ready yet.
        const authReady = new Promise(resolve => {
            const unsubscribe = auth.onAuthStateChanged(user => {
                unsubscribe();
                resolve(user);
            });
        });

        // =====================================================================
        // SHARED CONTRACT CONSTANTS — must match delivery_details_page.dart
        // =====================================================================
        // Delivery fee rule: price per km, minimum, maximum. These start as the old
        // rule (PHP 1 per km, no min / max) and are replaced live by
        // loadDeliveryFeeRules() with what the admin saved in "Labor & Delivery Fee".
        let FEE_PER_KM = 1.0;                   // app: DeliveryFeeRule.perKm
        let FEE_MIN = 0;                        // never charge less than this (when there is a delivery)
        let FEE_MAX = 0;                        // never charge more than this (0 = no limit)
        const DEFAULT_BRANCH_LAT = 14.7573;     // app's fallback for a branch with no coordinates
        const DEFAULT_BRANCH_LNG = 120.9439;
        const NCR_REGION_CODE = '130000000';    // Metro Manila has no provinces
        const PSGC_BASE = 'https://psgc.gitlab.io/api';
        const NOMINATIM_BASE = 'https://nominatim.openstreetmap.org';

        const POSTAL_CODES = {
            "Meycauayan": "3020",
            "Malolos": "3000",
            "Marilao": "3019",
            "Bacoor City": "4102",
            "Imus City": "4103",
            "Tagaytay City": "4120",
            "Baguio City": "2600",
            "Cebu City": "6000",
            "Mandaue City": "6014",
            "Quezon City": "1100",
            "Manila": "1000",
            "Makati City": "1200",
            "Taguig City": "1630",
            "Pasig City": "1600",
            "Angeles City": "2009",
            "Santa Rosa City": "4026",
            "Calamba City": "4027"
        };

        const CITY_COORDINATES = {
            "Meycauayan": { lat: 14.7410, lng: 120.9634 },
            "Malolos": { lat: 14.8510, lng: 120.8162 },
            "Marilao": { lat: 14.7584, lng: 120.9575 },
            "Bacoor City": { lat: 14.4613, lng: 120.9622 },
            "Imus City": { lat: 14.4294, lng: 120.9367 },
            "Tagaytay City": { lat: 14.1153, lng: 120.9621 },
            "Baguio City": { lat: 16.4164, lng: 120.5930 },
            "Cebu City": { lat: 10.3157, lng: 123.8854 },
            "Mandaue City": { lat: 10.3446, lng: 123.9390 },
            "Quezon City": { lat: 14.6760, lng: 121.0437 },
            "Manila": { lat: 14.5995, lng: 120.9842 },
            "Makati City": { lat: 14.5547, lng: 121.0244 },
            "Taguig City": { lat: 14.5176, lng: 121.0509 },
            "Pasig City": { lat: 14.5764, lng: 121.0851 },
            "Angeles City": { lat: 15.1441, lng: 120.5887 },
            "Santa Rosa City": { lat: 14.3121, lng: 121.0933 },
            "Calamba City": { lat: 14.2128, lng: 121.1649 }
        };

        // =====================================================================
        // DOM REFERENCES (looked up once)
        // =====================================================================
        const recipientInput = document.getElementById('recipientName');
        const phoneInput = document.getElementById('phone');
        const giftCheckbox = document.getElementById('isGiftCheckbox');
        const giftSubtitle = document.getElementById('giftSubtitle');
        const locationInput = document.getElementById('regionCityBarangay');
        const locationModal = document.getElementById('locationModal');
        const modalList = document.getElementById('modal-list-container');
        const locationTabs = {
            regions: document.getElementById('tab-regions'),
            provinces: document.getElementById('tab-provinces'),
            cities: document.getElementById('tab-cities'),
            barangays: document.getElementById('tab-barangays')
        };
        const streetInput = document.getElementById('street');
        const streetLabel = document.getElementById('streetLabel');
        const streetSpinner = document.getElementById('streetSpinner');
        const streetSuggestionsBox = document.getElementById('streetSuggestions');
        const recipientConfirmedBadge = document.getElementById('recipientConfirmedBadge');
        const mapPlaceholder = document.getElementById('mapPlaceholder');
        const mapPlaceholderText = document.getElementById('mapPlaceholderText');
        const mapCanvas = document.getElementById('map-canvas');
        const nearestBranchCard = document.getElementById('nearestBranchCard');
        const nearestBranchNameEl = document.getElementById('nearestBranchName');
        const nearestBranchDistanceEl = document.getElementById('nearestBranchDistance');
        const outsideAreaCard = document.getElementById('outsideAreaCard');
        const outsideAreaText = document.getElementById('outsideAreaText');
        const getLocationBtn = document.getElementById('getLocationBtn');
        const notesInput = document.getElementById('orderNotes');
        const paymentDropdown = document.getElementById('paymentMethod');
        const codOption = document.getElementById('codOption');
        const codRestrictedNotice = document.getElementById('codRestrictedNotice');
        const placeOrderBtn = document.getElementById('placeOrderBtn');

        // =====================================================================
        // PAGE STATE — declared BEFORE any function that reads it runs
        // =====================================================================
        let assignedBranchId = localStorage.getItem('bloom_branch_id') || 'main_branch';

        // Restriction / Dynamic COD Gating
        // accountIsRestrictedCurrently = a restriction that is ACTIVE right now
        // (isRestricted is true AND restrictedUntil is empty or still in the
        // future). While true, NO payment method can be used and the customer
        // sees the appeal link instead.
        let accountIsRestrictedCurrently = false;
        let isCodRestricted = false;
        let codRestrictionReason = '';
        let restrictedUntilText = 'for 30 days';

        // COD SESSION FIX — re-entry guard. Prevents a double-click on "Place
        // Order" (very common when the button feels slow because the network
        // is slow) from firing TWO submit_order.php POSTs. Two POSTs from one
        // click is exactly what trips submit_order.php's per-UID rate limiter
        // (5 orders/10min), which the user then sees as "too many order
        // attempts" — indistinguishable from a session problem. One click,
        // one POST, always.
        let submittingOrder = false;

        function updatePaymentAvailability() {
            if (accountIsRestrictedCurrently) {
                // Restricted: every payment method is off, not just COD.
                // (submit_order.php and create_payment_session.php also refuse
                // on the server, so this is the visible half of the lock.)
                codOption.disabled = true;
                paymentDropdown.disabled = true;
                if (codRestrictedNotice) codRestrictedNotice.classList.add('hidden');
                applyRestrictionLock();
                updatePaymentHint();
                return;
            }
            paymentDropdown.disabled = false;
            if (sendAsGift) {
                codOption.disabled = true;
                codOption.text = 'Cash on Delivery (unavailable for gifts)';
                if (codRestrictedNotice) codRestrictedNotice.classList.add('hidden');
                if (paymentDropdown.value === 'cod') paymentDropdown.value = 'gcash';
            } else if (isCodRestricted) {
                codOption.disabled = true;
                codOption.text = 'Cash on Delivery (Restricted: 50-86% Risk)';
                if (codRestrictedNotice) codRestrictedNotice.classList.remove('hidden');
                if (paymentDropdown.value === 'cod') paymentDropdown.value = 'gcash';
            } else {
                codOption.disabled = false;
                codOption.text = 'Cash on Delivery';
                if (codRestrictedNotice) codRestrictedNotice.classList.add('hidden');
            }
            applyRestrictionLock();
            updatePaymentHint();
        }

        // Keeps the place-order button off while the account is restricted.
        // Called from everywhere that could switch the button back on.
        function applyRestrictionLock() {
            if (accountIsRestrictedCurrently) {
                placeOrderBtn.disabled = true;
                placeOrderBtn.innerHTML = 'Ordering paused (account restricted)';
            }
        }

        // Location selection — the popup AND "Get Current Location" both write here
        let selectedRegion = null;        // { code, name }
        let selectedProvince = null;      // { code, name }  (Metro Manila: { code: null, name: 'Metro Manila' })
        let selectedCity = null;          // { code, name }
        let selectedBarangayName = '';
        let isMetroManila = false;
        let activeLocationStep = 'regions';
        let locationStepToken = 0;        // only the newest popup list may render

        // Gift + locations
        let sendAsGift = false;
        let recipientConfirmed = false;   // gift: picked from a street suggestion
        let deviceLat = null;             // REAL device GPS only -> sent as customerLat
        let deviceLng = null;
        let destinationLat = null;        // where the flowers go (fee + map)
        let nearestRadiusKm = null;       // delivery radius of the branch that will deliver (shown on the map)
        let destinationLng = null;

        // Delivery estimate (mirrors the app's distanceKm / deliveryFee / nearestBranchName)
        let branchLat = null;
        let branchLng = null;
        let nearestBranchName = '';
        let distanceKm = 0;
        let deliveryFee = 0;
        let deliveryReady = false;
        let isUsingRealRoadDistance = false;
        let isCalculatingFee = false;
        let outsideDeliveryArea = false;  // true = no branch delivers to the chosen address
        let outsideAreaMessage = '';
        let isAutoFillingAddress = false;
        let feeRequestId = 0;             // only the newest fee calculation may update the page

        // Street search
        let streetDebounce = null;
        let streetSearchId = 0;

        // Map
        let leafletInfo = null;
        let leafletMap = null, leafletDestMarker = null, leafletBranchMarker = null, leafletLine = null;

        // Cart mirror
        // Shown when a cart line has no photo (or the photo link is broken).
        const CART_PLACEHOLDER_IMG = window.CART_PLACEHOLDER_IMG = 'data:image/svg+xml;utf8,' + encodeURIComponent(
            '<svg xmlns="http://www.w3.org/2000/svg" width="120" height="120"><rect width="100%" height="100%" fill="#f3efe8"/><text x="50%" y="58%" font-size="56" text-anchor="middle">🌸</text></svg>'
        );
        let cartState = {};
        let cartStatus = 'loading'; // 'loading' | 'ready' | 'error'
        const qtyUpdatesInFlight = new Set();

        // =====================================================================
        // SMALL HELPERS
        // =====================================================================
        let toastTimer = null;
        function showToast(message, tone = 'info') {
            const toast = document.getElementById('toast');
            toast.innerText = message;
            toast.classList.remove('hidden', 'bg-[#1f2937]', 'bg-red-500', 'bg-emerald-500');
            toast.classList.add(tone === 'error' ? 'bg-red-500' : tone === 'success' ? 'bg-emerald-500' : 'bg-[#1f2937]');
            clearTimeout(toastTimer);
            toastTimer = setTimeout(() => toast.classList.add('hidden'), 4500);
        }

        function escapeHtml(value) {
            return String(value ?? '').replace(/[&<>"']/g, ch => (
                { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]
            ));
        }

        function formatPeso(amount) {
            return '₱' + Number(amount || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        // The "Minimum Fee" is charged PER KILOMETRE (if it is 0, price per km is the rate).
        // A trip is billed at least 1 km, and never above the maximum. Same as the app.
        function computeDeliveryFee(km) {
            const rate = FEE_MIN > 0 ? FEE_MIN : FEE_PER_KM;
            const billableKm = (FEE_MIN > 0 && km < 1) ? 1 : km;
            let fee = billableKm * rate;
            if (FEE_MAX > 0 && fee > FEE_MAX) fee = FEE_MAX;
            return roundMoney(fee);
        }

        // Live subscription to the admin's delivery fee rule (settings/labor_config).
        function loadDeliveryFeeRules() {
            db.collection('settings').doc('labor_config').onSnapshot(doc => {
                const d = doc.exists ? doc.data() : {};
                const perKm = Number(d.deliveryFeePerKm);
                FEE_PER_KM = d.deliveryFeePerKm !== undefined && isFinite(perKm) && perKm >= 0 ? perKm : 1.0;
                FEE_MIN = Math.max(Number(d.deliveryFeeMin) || 0, 0);
                FEE_MAX = Math.max(Number(d.deliveryFeeMax) || 0, 0);
                if (FEE_MAX > 0 && FEE_MAX < FEE_MIN) FEE_MAX = FEE_MIN; // a broken rule can never charge less than the minimum
                if (distanceKm > 0) deliveryFee = computeDeliveryFee(distanceKm); // an address is already chosen: re-price it
                renderCart();
            }, err => console.warn('Delivery fee rules unavailable, using defaults:', err));
        }

        function roundMoney(amount) {
            return Math.round(amount * 100) / 100;
        }

        function lc(value) {
            return String(value || '').toLowerCase().trim();
        }

        // fetch() with a time limit, like the app's .timeout(Duration(seconds: 8))
        async function fetchWithTimeout(url, ms = 8000, options = {}) {
            const controller = new AbortController();
            const timer = setTimeout(() => controller.abort(), ms);
            try {
                return await fetch(url, { ...options, signal: controller.signal });
            } finally {
                clearTimeout(timer);
            }
        }

        // PSGC names look like "City of Meycauayan" while the lookup tables use
        // "Meycauayan" / "Bacoor City". Normalizing both sides lets them match.
        function normalizeCityName(name) {
            return lc(name)
                .replace(/^city of\s+/, '')
                .replace(/\s+city$/, '')
                .trim();
        }

        // "Barangay Lias" / "Brgy. Lias" / "Lias" all become "lias".
        function normalizeBarangayName(name) {
            return lc(name)
                .replace(/^(barangay|brgy\.?)\s+/, '')
                .replace(/\s+/g, ' ')
                .trim();
        }

        function lookupByCityName(table, cityName) {
            const target = normalizeCityName(cityName);
            const key = Object.keys(table).find(k => normalizeCityName(k) === target);
            return key ? table[key] : null;
        }

        // =====================================================================
        // DELIVERY COVERAGE — which places may the customer pick?
        // The branches' delivery circles (branch pin + radius, whole km only,
        // exactly like the order check) decide which provinces, cities and
        // street suggestions are offered. The order check itself stays the
        // final judge; this only keeps customers from picking places we
        // could never deliver to.
        // =====================================================================
        // Centers of places near the branches (extra to CITY_COORDINATES above).
        const COVERAGE_EXTRA_CITIES = {
            // Bulacan
            "Angat": { lat: 14.9347, lng: 121.0306 }, "Balagtas": { lat: 14.8150, lng: 120.9100 },
            "Baliuag": { lat: 14.9544, lng: 120.8961 }, "Bocaue": { lat: 14.7992, lng: 120.9267 },
            "Bulakan": { lat: 14.7930, lng: 120.8786 }, "Bustos": { lat: 14.9575, lng: 120.9156 },
            "Calumpit": { lat: 14.9167, lng: 120.7667 }, "Doña Remedios Trinidad": { lat: 15.0300, lng: 121.1100 },
            "Guiguinto": { lat: 14.8333, lng: 120.8833 }, "Hagonoy": { lat: 14.8333, lng: 120.7333 },
            "Norzagaray": { lat: 14.9167, lng: 121.0431 }, "Obando": { lat: 14.7092, lng: 120.9367 },
            "Pandi": { lat: 14.8667, lng: 120.9500 }, "Paombong": { lat: 14.8300, lng: 120.7900 },
            "Plaridel": { lat: 14.8833, lng: 120.8564 }, "Pulilan": { lat: 14.8983, lng: 120.8483 },
            "San Ildefonso": { lat: 15.0792, lng: 120.9400 }, "San Jose del Monte": { lat: 14.8139, lng: 121.0453 },
            "San Miguel": { lat: 15.1450, lng: 120.9783 }, "San Rafael": { lat: 14.9764, lng: 120.9367 },
            "Santa Maria": { lat: 14.8190, lng: 120.9600 },
            // Metro Manila
            "Caloocan": { lat: 14.6500, lng: 120.9667 }, "Las Piñas": { lat: 14.4500, lng: 120.9833 },
            "Malabon": { lat: 14.6625, lng: 120.9569 }, "Mandaluyong": { lat: 14.5794, lng: 121.0359 },
            "Marikina": { lat: 14.6507, lng: 121.1029 }, "Muntinlupa": { lat: 14.4081, lng: 121.0415 },
            "Navotas": { lat: 14.6667, lng: 120.9417 }, "Parañaque": { lat: 14.4793, lng: 121.0198 },
            "Pasay": { lat: 14.5378, lng: 121.0014 }, "Pateros": { lat: 14.5444, lng: 121.0689 },
            "San Juan": { lat: 14.6019, lng: 121.0355 }, "Valenzuela": { lat: 14.7011, lng: 120.9830 },
            // Pampanga / Nueva Ecija
            "San Fernando": { lat: 15.0286, lng: 120.6898 }, "Mabalacat": { lat: 15.2200, lng: 120.5700 },
            "Apalit": { lat: 14.9500, lng: 120.7600 }, "Candaba": { lat: 15.0933, lng: 120.8283 },
            "Guagua": { lat: 14.9667, lng: 120.6333 }, "Lubao": { lat: 14.9400, lng: 120.5900 },
            "Macabebe": { lat: 14.9100, lng: 120.7000 }, "Masantol": { lat: 14.8900, lng: 120.7300 },
            "Mexico": { lat: 15.0667, lng: 120.7167 }, "Arayat": { lat: 15.1500, lng: 120.7667 },
            "Cabanatuan": { lat: 15.4859, lng: 120.9670 }, "Gapan": { lat: 15.3069, lng: 120.9461 },
            // Rizal
            "Antipolo": { lat: 14.5860, lng: 121.1750 }, "Cainta": { lat: 14.5786, lng: 121.1222 },
            "Taytay": { lat: 14.5694, lng: 121.1325 }, "Rodriguez": { lat: 14.7592, lng: 121.1450 },
            "San Mateo": { lat: 14.6969, lng: 121.1219 }, "Angono": { lat: 14.5269, lng: 121.1536 },
            "Binangonan": { lat: 14.4650, lng: 121.1925 }, "Cardona": { lat: 14.4875, lng: 121.2294 },
            "Morong": { lat: 14.5167, lng: 121.2389 }, "Tanay": { lat: 14.4986, lng: 121.2858 },
            // Cavite / Laguna
            "Dasmariñas": { lat: 14.3294, lng: 120.9367 }, "Cavite City": { lat: 14.4791, lng: 120.8970 },
            "Kawit": { lat: 14.4333, lng: 120.9000 }, "Noveleta": { lat: 14.4300, lng: 120.8750 },
            "General Trias": { lat: 14.3869, lng: 120.8814 }, "Carmona": { lat: 14.3133, lng: 121.0575 },
            "San Pedro": { lat: 14.3589, lng: 121.0475 }, "Biñan": { lat: 14.3333, lng: 121.0833 },
            "Cabuyao": { lat: 14.2786, lng: 121.1236 }
        };
        const COVERAGE_CITY_COORDS = Object.assign({}, CITY_COORDINATES, COVERAGE_EXTRA_CITIES);

        // Rough center of every province. Provinces are big, so a province is
        // kept when its center is within (radius + REACH) of a branch.
        const PROVINCE_CENTERS = {
            'abra': [17.59, 120.75], 'agusan del norte': [9.00, 125.55], 'agusan del sur': [8.60, 125.95], 'aklan': [11.70, 122.35],
            'albay': [13.18, 123.60], 'antique': [11.10, 122.05], 'apayao': [18.10, 121.15], 'aurora': [15.95, 121.60],
            'basilan': [6.50, 122.05], 'bataan': [14.65, 120.45], 'batanes': [20.45, 121.95], 'batangas': [13.95, 121.05],
            'benguet': [16.55, 120.75], 'biliran': [11.55, 124.45], 'bohol': [9.85, 124.20], 'bukidnon': [8.00, 125.10],
            'bulacan': [14.90, 120.90], 'cagayan': [17.85, 121.80], 'camarines norte': [14.15, 122.65], 'camarines sur': [13.60, 123.30],
            'camiguin': [9.17, 124.72], 'capiz': [11.50, 122.65], 'catanduanes': [13.75, 124.25], 'cavite': [14.30, 120.90],
            'cebu': [10.30, 123.90], 'cotabato': [7.15, 124.85], 'davao de oro': [7.55, 126.15], 'davao del norte': [7.50, 125.70],
            'davao del sur': [6.60, 125.35], 'davao occidental': [6.15, 125.60], 'davao oriental': [7.30, 126.45], 'dinagat islands': [10.20, 125.55],
            'eastern samar': [11.50, 125.50], 'guimaras': [10.60, 122.60], 'ifugao': [16.80, 121.15], 'ilocos norte': [18.15, 120.75],
            'ilocos sur': [17.20, 120.50], 'iloilo': [10.90, 122.55], 'isabela': [16.80, 121.85], 'kalinga': [17.45, 121.35],
            'la union': [16.50, 120.40], 'laguna': [14.25, 121.35], 'lanao del norte': [8.00, 123.90], 'lanao del sur': [7.85, 124.30],
            'leyte': [10.85, 124.90], 'maguindanao del norte': [7.20, 124.35], 'maguindanao del sur': [6.90, 124.45], 'marinduque': [13.40, 122.00],
            'masbate': [12.35, 123.60], 'misamis occidental': [8.40, 123.75], 'misamis oriental': [8.50, 124.60], 'mountain province': [17.05, 121.10],
            'negros occidental': [10.30, 123.00], 'negros oriental': [9.60, 123.15], 'northern samar': [12.40, 124.60], 'nueva ecija': [15.55, 121.00],
            'nueva vizcaya': [16.25, 121.20], 'occidental mindoro': [13.15, 120.85], 'oriental mindoro': [12.95, 121.30], 'palawan': [10.00, 118.75],
            'pampanga': [15.05, 120.65], 'pangasinan': [15.90, 120.30], 'quezon': [14.05, 121.95], 'quirino': [16.50, 121.55],
            'rizal': [14.60, 121.30], 'romblon': [12.55, 122.30], 'samar': [11.95, 125.00], 'sarangani': [5.95, 125.20],
            'siquijor': [9.20, 123.55], 'sorsogon': [12.85, 124.00], 'south cotabato': [6.30, 124.85], 'southern leyte': [10.35, 125.05],
            'sultan kudarat': [6.50, 124.30], 'sulu': [6.00, 121.00], 'surigao del norte': [9.75, 125.60], 'surigao del sur': [8.75, 126.15],
            'tarlac': [15.45, 120.40], 'tawi-tawi': [5.10, 120.00], 'zambales': [15.30, 120.05], 'zamboanga del norte': [8.35, 123.20],
            'zamboanga del sur': [7.85, 123.30], 'zamboanga sibugay': [7.60, 122.75]
        };
        const PROVINCE_REACH_KM = 60;                 // default "half-size" of a province
        const BIG_PROVINCE_REACH_KM = { 'quezon': 110, 'isabela': 100, 'palawan': 160, 'cagayan': 100, 'aurora': 80, 'camarines sur': 80,
            'nueva ecija': 65, 'pangasinan': 65, 'nueva vizcaya': 65, 'zambales': 70, 'occidental mindoro': 85, 'oriental mindoro': 70,
            'bukidnon': 100, 'cotabato': 85, 'negros occidental': 90, 'cebu': 80, 'leyte': 85, 'samar': 95, 'davao del sur': 75 };
        const CITY_COVERAGE_SLACK_KM = 3;             // a city center a hair outside is still worth showing
        const NCR_CENTER = { lat: 14.5995, lng: 120.9842 };
        const COVERAGE_OPEN = { unlimited: true, circles: [] };   // "no restriction" fallback
        let coveragePromise = null;

        // Branch circles from the SAME resolved positions the order check uses.
        async function buildCoverage() {
            await branchesLoadedPromise;
            const branches = await resolveBranches();
            const circles = [];
            let unlimited = false;
            branches.forEach(b => {
                const radius = typeof b.deliveryRadiusKm === 'number' ? b.deliveryRadiusKm : null;
                if (radius === null || radius <= 0) { unlimited = true; return; }  // no limit set = delivers anywhere
                circles.push({ name: b.name, lat: parseFloat(b.latitude), lng: parseFloat(b.longitude), radiusKm: radius });
            });
            if (unlimited || circles.length === 0) return COVERAGE_OPEN;
            return { unlimited: false, circles };
        }

        // Never blocks the customer for long: after 12 s we simply don't filter.
        async function getCoverage() {
            if (!coveragePromise) coveragePromise = buildCoverage().catch(() => { coveragePromise = null; return COVERAGE_OPEN; });
            const timeout = new Promise(resolve => setTimeout(() => resolve(null), 12000));
            return (await Promise.race([coveragePromise, timeout])) || COVERAGE_OPEN;
        }

        // Inside a delivery circle? Whole km only (35.2 km counts as 35), like the order check.
        function isPointCovered(cov, lat, lng, slackKm = 0) {
            if (cov.unlimited) return true;
            return cov.circles.some(c => Math.floor(calculateDistance(c.lat, c.lng, lat, lng)) <= c.radiusKm + slackKm);
        }

        function filterProvincesByCoverage(cov, provinces) {
            if (cov.unlimited) return provinces;
            return provinces.filter(p => {
                const key = lc(p.name);
                const center = PROVINCE_CENTERS[key];
                if (!center) return true;                       // unknown place: keep, never hide by guessing
                return isPointCovered(cov, center[0], center[1], BIG_PROVINCE_REACH_KM[key] || PROVINCE_REACH_KM);
            });
        }

        function filterCitiesByCoverage(cov, cities) {
            if (cov.unlimited) return cities;
            return cities.filter(c => {
                const spot = lookupByCityName(COVERAGE_CITY_COORDS, c.name);
                if (!spot) return true;                         // no known center: keep
                return isPointCovered(cov, spot.lat, spot.lng, CITY_COVERAGE_SLACK_KM);
            });
        }

        async function filterRegionsByCoverage(cov, regions) {
            if (cov.unlimited) return regions;
            const keep = await Promise.all(regions.map(async r => {
                if (r.code === NCR_REGION_CODE) return isPointCovered(cov, NCR_CENTER.lat, NCR_CENTER.lng, 25);
                try {
                    const provinces = await fetchProvinces(r.code);
                    if (provinces.length === 0) return true;
                    return filterProvincesByCoverage(cov, provinces).length > 0;
                } catch (e) { return true; }                    // could not check: keep
            }));
            return regions.filter((r, i) => keep[i]);
        }

        // Rectangle around all circles, for Nominatim's viewbox.
        function coverageBounds(cov) {
            let south = 90, north = -90, west = 180, east = -180;
            cov.circles.forEach(c => {
                const dLat = (c.radiusKm + 1) / 111;
                const dLng = (c.radiusKm + 1) / (111 * Math.cos(deg2rad(c.lat)));
                south = Math.min(south, c.lat - dLat); north = Math.max(north, c.lat + dLat);
                west = Math.min(west, c.lng - dLng);   east = Math.max(east, c.lng + dLng);
            });
            return { south, north, west, east };
        }

        function coverageNote(cov) {
            const list = cov.circles.map(c => c.name + ' (' + c.radiusKm + ' km)').join(', ');
            return 'Showing only places inside our delivery area: ' + list + '.';
        }

        // =====================================================================
        // ACCOUNT RESTRICTION (same rules as the app)
        // Watches customers/{uid}. A restriction is ACTIVE only while
        // isRestricted is true AND restrictedUntil is empty or in the future.
        // Active -> every payment method is off and restriction_appeal.js shows
        // the "Appeal this restriction" link. When an admin approves the appeal
        // the server clears the flag, this listener fires, and the page unlocks.
        // =====================================================================
        if (userId) {
            db.collection('customers').doc(userId).onSnapshot(doc => {
                if (!doc.exists) return;
                const c = doc.data();
                const until = (c.restrictedUntil && typeof c.restrictedUntil.toDate === 'function')
                    ? c.restrictedUntil.toDate() : null;
                const wasRestricted = accountIsRestrictedCurrently;
                accountIsRestrictedCurrently = (c.isRestricted === true) && (!until || until.getTime() > Date.now());

                const score = parseInt(c.riskScore ?? c.fraudScore ?? 0, 10);
                const isBanned = (c.isBanned === true) || (c.status === 'blocked');

                if (isBanned || score >= 87) {
                    isCodRestricted = true;
                    codRestrictionReason = "Account flagged for severe fraud risk. Cash on Delivery is disabled.";
                } else if (score >= 50 && score <= 86) {
                    isCodRestricted = true;
                    codRestrictionReason = "Cash-on-Delivery (COD) disabled due to a high risk rating (50-86%). Please use online payment.";
                } else {
                    isCodRestricted = false;
                    codRestrictionReason = "";
                }

                if (!accountIsRestrictedCurrently && wasRestricted) {
                    // Restriction just lifted: give the button its normal look back.
                    placeOrderBtn.disabled = false;
                    refreshPlaceOrderLabel();
                }
                updatePaymentAvailability();

                // Redraw (or clear) the appeal notice: instantly from what this
                // page already knows, then confirm with the server.
                if (window.BloomAppeal) {
                    window.BloomAppeal.hint(accountIsRestrictedCurrently, until);
                    window.BloomAppeal.refresh();
                }
            }, error => console.warn('Restriction listener error:', error));

            // Start the notice explicitly (no guessing): it draws into
            // #restrictionNotice when the server says this account is restricted.
            if (window.BloomAppeal) {
                window.BloomAppeal.init({ mount: '#restrictionNotice', lockSelectors: [] });
            } else {
                console.error('restriction_appeal.js did not load - check that assets/script/restriction_appeal.js exists on the server.');
            }
        }

        // =====================================================================
        // PHONE HELPERS (the old SMS / OTP "restore trust" step was removed:
        // a restricted account now appeals to an admin instead)
        // =====================================================================
        // Philippine mobile validator. Accepts "0917 123 4567",
        // "+63 917 123 4567", "639171234567" or "9171234567" and returns the
        // canonical 11-digit local form "09171234567" — or null if it isn't a
        // real PH mobile number. The 11-digit form is what gets stored on the
        // order, so submit_order.php's phone-reuse fraud check compares
        // like-with-like across orders.
        function toLocalPhMobile(p) {
            let digits = (p || '').replace(/\D/g, '');
            if (digits.startsWith('63')) {
                digits = '0' + digits.substring(2);
            } else if (digits.length === 10 && digits.startsWith('9')) {
                digits = '0' + digits;
            }
            return /^09\d{9}$/.test(digits) ? digits : null;
        }

        function validatePhoneField() {
            const errorText = document.getElementById('phoneError');
            const localPhone = toLocalPhMobile(phoneInput.value);
            phoneInput.classList.toggle('input-error', localPhone === null);
            errorText.classList.toggle('hidden', localPhone !== null);
            return localPhone;
        }

        // Live feedback: clear the red state as soon as the number becomes valid.
        phoneInput.addEventListener('input', () => {
            if (phoneInput.classList.contains('input-error')) {
                validatePhoneField();
            }
        });

        // =====================================================================
        // CART (Firestore carts/{uid} via assets/script/bloom_cart.js)
        // =====================================================================
        function renderCart() {
            const items = Object.values(cartState);
            const subtotal = BloomCart.total(cartState);
            let itemsHtml = '';

            if (cartStatus === 'loading') {
                itemsHtml = '<p class="text-xs italic text-gray-400 text-center py-4"><i class="fa-solid fa-spinner fa-spin mr-1"></i> Loading your cart...</p>';
            } else if (cartStatus === 'error') {
                itemsHtml = '<p class="text-xs font-bold text-red-400 text-center py-4">We couldn\'t load your cart. Please refresh the page.</p>';
            } else if (items.length === 0) {
                itemsHtml = '<p class="text-xs italic text-gray-400 text-center py-4">Your cart is empty.</p>';
            } else {
                items.forEach(item => {
                    const itemTotal = item.price * item.qty;
                    const busy = qtyUpdatesInFlight.has(item.id) ? 'disabled' : '';
                    // Photo saved in the cart by the shop (BloomCart.add -> image); old cart lines
                    // without one, or a broken link, fall back to a soft flower tile.
                    const photo = item.image ? escapeHtml(item.image) : CART_PLACEHOLDER_IMG;
                    itemsHtml += `
                        <div class="order-item group">
                            <img src="${photo}" alt="${escapeHtml(item.name)}" class="order-thumb" loading="lazy"
                                 onerror="this.onerror=null;this.src=CART_PLACEHOLDER_IMG;">
                            <div class="flex flex-col flex-1 min-w-0">
                                <span class="text-sm font-bold text-[#1f2937] break-words">${escapeHtml(item.name)}</span>
                                <div class="flex items-center gap-3 mt-2 flex-wrap">
                                    <div class="flex items-center bg-[#fffdf8] rounded-xl border border-[#f3e8d6] overflow-hidden">
                                        <button type="button" ${busy} onclick="updateQty('${escapeHtml(item.id)}', -1)" class="qty-btn w-8 h-8 flex items-center justify-center text-[#f97316] hover:bg-[#f97316] hover:text-white transition-all text-xs">
                                            <i class="fa-solid fa-minus"></i>
                                        </button>
                                        <span class="w-8 text-center text-[10px] font-black text-[#1f2937]">${item.qty}</span>
                                        <button type="button" ${busy} onclick="updateQty('${escapeHtml(item.id)}', 1)" class="qty-btn w-8 h-8 flex items-center justify-center text-[#f97316] hover:bg-[#f97316] hover:text-white transition-all text-xs">
                                            <i class="fa-solid fa-plus"></i>
                                        </button>
                                    </div>
                                    <span class="text-[10px] text-gray-400 font-bold uppercase tracking-widest">${formatPeso(item.price)} ea</span>
                                </div>
                            </div>
                            <span class="font-black text-[#1f2937] whitespace-nowrap">${formatPeso(itemTotal)}</span>
                        </div>
                    `;
                });
            }
            document.getElementById('orderItemsDisplay').innerHTML = itemsHtml;
            document.getElementById('subtotalDisplay').innerText = formatPeso(subtotal);

            document.getElementById('shippingDisplay').innerText = isCalculatingFee
                ? 'Calculating...'
                : (deliveryReady ? formatPeso(deliveryFee) : '—');
            // Reward voucher: takes a percentage off the items only, never the delivery fee.
            const discount = window.BloomRewards
                ? window.BloomRewards.update(cartStatus === 'ready' ? subtotal : 0)
                : 0;
            document.getElementById('voucherRow').classList.toggle('hidden', discount <= 0);
            if (discount > 0) {
                document.getElementById('voucherLabel').innerText = `Voucher (${window.BloomRewards.percent()}% off)`;
                document.getElementById('voucherDisplay').innerText = '-' + formatPeso(discount);
            }
            document.getElementById('totalDisplay').innerText = formatPeso(subtotal - discount + (deliveryReady ? deliveryFee : 0));

            // submitOrder() reads these. Until the cart has really loaded,
            // they stay empty so an order can never be built from a guess.
            window.currentSubtotal = cartStatus === 'ready' ? subtotal : 0;
            window.currentItems = cartStatus === 'ready' ? items : [];
        }

        // +/- buttons. Saves the new quantity to Firestore; 0 removes the item.
        window.updateQty = async function(itemId, delta) {
            const item = cartState[itemId];
            if (!item || qtyUpdatesInFlight.has(itemId)) return;

            qtyUpdatesInFlight.add(itemId);
            renderCart();

            try {
                await BloomCart.setQty(itemId, item.qty + delta);
            } catch (error) {
                console.error('Cart quantity update failed:', error);
                showToast('Could not update your cart. Please check your connection and try again.', 'error');
            } finally {
                qtyUpdatesInFlight.delete(itemId);
                renderCart();
            }
        };

        async function startCartSync() {
            const user = await authReady;
            if (!user) {
                window.location.href = '../index.php';
                return;
            }
            try {
                await BloomCart.migrateLegacy();
            } catch (error) {
                console.warn('Legacy cart migration skipped:', error);
            }
            BloomCart.listen(
                items => {
                    cartState = items;
                    cartStatus = 'ready';
                    renderCart();
                },
                () => {
                    cartStatus = 'error';
                    renderCart();
                }
            );
        }

        // =====================================================================
        // BRANCHES (loaded once; used for nearest-branch + delivery fee)
        // =====================================================================
        const allBranches = [];
        const branchesLoadedPromise = db.collection('branches').get().then(snap => {
            snap.forEach(doc => {
                const d = doc.data();
                allBranches.push({ id: doc.id, name: d.name || doc.id, latitude: d.latitude, longitude: d.longitude, deliveryRadiusKm: d.deliveryRadiusKm, address: d.address || d.location || '' });
            });
        }).catch(error => console.warn('Could not load branches:', error));

        // =====================================================================
        // DELIVERY LOCATION — DATA LAYER
        // Selection state + PSGC fetches. BOTH the popup and "Get Current
        // Location" go through these functions, so they always fill the same
        // fields the same way.
        // =====================================================================
        const psgcCache = new Map();

        async function psgcGet(path) {
            if (psgcCache.has(path)) return psgcCache.get(path);
            const res = await fetchWithTimeout(PSGC_BASE + path, 10000);
            if (!res.ok) throw new Error('Location service returned ' + res.status);
            const data = await res.json();
            const items = data
                .map(d => ({ code: d.code, name: d.name }))
                .sort((a, b) => a.name.localeCompare(b.name));
            psgcCache.set(path, items);
            return items;
        }

        const fetchRegions = () => psgcGet('/regions/');
        const fetchProvinces = regionCode => psgcGet(`/regions/${regionCode}/provinces/`);
        const fetchBarangays = cityCode => psgcGet(`/cities-municipalities/${cityCode}/barangays/`);

        // Metro Manila's cities hang directly off the region; everywhere else
        // they hang off the province.
        function fetchCitiesForSelection() {
            return isMetroManila
                ? psgcGet(`/regions/${selectedRegion.code}/cities-municipalities/`)
                : psgcGet(`/provinces/${selectedProvince.code}/cities-municipalities/`);
        }

        // A gift recipient's confirmed pin no longer matches a newly chosen area.
        function onLocationChanged() {
            if (sendAsGift && recipientConfirmed) clearDeliveryEstimate();
        }

        // Shows the chosen parts in the original "Region, Province, City, Barangay" field.
        function updateLocationDisplay() {
            locationInput.value = [
                selectedRegion && selectedRegion.name,
                selectedProvince && selectedProvince.name,
                selectedCity && selectedCity.name,
                selectedBarangayName
            ].filter(Boolean).join(', ');
        }

        function setRegion(region) {
            onLocationChanged();
            selectedRegion = region;
            isMetroManila = region.code === NCR_REGION_CODE;
            selectedProvince = isMetroManila ? { code: null, name: 'Metro Manila' } : null;
            selectedCity = null;
            selectedBarangayName = '';
            updateLocationDisplay();
        }

        function setProvince(province) {
            onLocationChanged();
            selectedProvince = province;
            selectedCity = null;
            selectedBarangayName = '';
            updateLocationDisplay();
        }

        function setCity(city, { recalculateFee = true } = {}) {
            onLocationChanged();
            selectedCity = city;
            selectedBarangayName = '';
            updateLocationDisplay();
            if (recalculateFee && !sendAsGift) calculateDeliveryFeeFromGps();
        }

        function setBarangay(name) {
            selectedBarangayName = name;
            updateLocationDisplay();
        }

        // Same format as the app's _updateFullAddress():
        // "street, Brgy. X, City, Province, Region"
        function buildFullAddress() {
            const parts = [];
            const street = streetInput.value.trim();
            if (street) parts.push(street);
            if (selectedBarangayName) parts.push('Brgy. ' + selectedBarangayName);
            if (selectedCity) parts.push(selectedCity.name);
            if (selectedProvince) parts.push(selectedProvince.name);
            if (selectedRegion) parts.push(selectedRegion.name);
            return parts.join(', ');
        }

        // =====================================================================
        // DELIVERY LOCATION — POPUP (original Region / Province / City / Barangay tabs)
        // =====================================================================
        function updateLocationTabs() {
            Object.entries(locationTabs).forEach(([step, tab]) => {
                tab.classList.toggle('active', step === activeLocationStep);
            });
            locationTabs.regions.disabled = false;
            locationTabs.provinces.disabled = !selectedRegion || isMetroManila;
            locationTabs.cities.disabled = !(isMetroManila ? selectedRegion : (selectedProvince && selectedProvince.code));
            locationTabs.barangays.disabled = !selectedCity;
        }

        function showModalMessage(text, isError = false) {
            modalList.innerHTML = '';
            const p = document.createElement('p');
            p.className = isError
                ? 'text-center text-xs text-red-400 py-8'
                : 'text-center text-xs text-gray-400 italic py-8';
            p.textContent = text;
            modalList.appendChild(p);
        }

        // Builds the clickable list with real DOM elements (names are shown as
        // plain text, so an apostrophe in a place name can't break anything).
        let modalNote = '';   // "Showing only places inside our delivery area..." (empty = nothing was hidden)
        function renderModalList(items, isSelected, onPick) {
            modalList.innerHTML = '';
            if (items.length === 0) {
                showModalMessage('No locations found here.');
                return;
            }
            if (modalNote) {
                const note = document.createElement('p');
                note.className = 'text-[11px] text-gray-400 px-4 pb-2 leading-snug';
                note.textContent = modalNote;
                modalList.appendChild(note);
            }
            items.forEach(item => {
                const button = document.createElement('button');
                button.type = 'button';
                const selected = isSelected(item);
                button.className = 'w-full text-left px-4 py-3 rounded-xl hover:bg-red-50 hover:text-red-500 font-semibold text-sm transition-all '
                    + (selected ? 'bg-red-50 text-red-500' : 'text-gray-700');
                button.textContent = item.name;
                button.addEventListener('click', () => onPick(item));
                modalList.appendChild(button);
            });
        }

        async function showLocationStep(step) {
            activeLocationStep = step;
            updateLocationTabs();
            const token = ++locationStepToken;

            const loadingText = {
                regions: 'Fetching regions...',
                provinces: 'Fetching provinces...',
                cities: 'Fetching cities...',
                barangays: 'Fetching barangays...'
            };
            showModalMessage(loadingText[step]);

            try {
                const cov = await getCoverage();     // delivery circles (or "no limit")
                modalNote = '';
                if (step === 'regions') {
                    const allRegions = await fetchRegions();
                    let regions = await filterRegionsByCoverage(cov, allRegions);
                    if (regions.length === 0) regions = allRegions;       // never leave the customer with an empty list
                    if (regions.length < allRegions.length) modalNote = coverageNote(cov);
                    if (token !== locationStepToken) return;
                    renderModalList(regions, r => selectedRegion && r.code === selectedRegion.code, region => {
                        setRegion(region);
                        showLocationStep(isMetroManila ? 'cities' : 'provinces');
                    });
                } else if (step === 'provinces') {
                    const allProvinces = await fetchProvinces(selectedRegion.code);
                    let provinces = filterProvincesByCoverage(cov, allProvinces);
                    if (provinces.length === 0) provinces = allProvinces;
                    if (provinces.length < allProvinces.length) modalNote = coverageNote(cov);
                    if (token !== locationStepToken) return;
                    renderModalList(provinces, p => selectedProvince && p.code === selectedProvince.code, province => {
                        setProvince(province);
                        showLocationStep('cities');
                    });
                } else if (step === 'cities') {
                    const allCities = await fetchCitiesForSelection();
                    let cities = filterCitiesByCoverage(cov, allCities);
                    if (cities.length === 0) cities = allCities;
                    if (cities.length < allCities.length) modalNote = coverageNote(cov);
                    if (token !== locationStepToken) return;
                    renderModalList(cities, c => selectedCity && c.code === selectedCity.code, city => {
                        setCity(city);
                        showLocationStep('barangays');
                    });
                } else {
                    const barangays = await fetchBarangays(selectedCity.code);
                    if (token !== locationStepToken) return;
                    renderModalList(barangays, b => b.name === selectedBarangayName, barangay => {
                        setBarangay(barangay.name);
                        closeLocationModal();
                    });
                }
            } catch (error) {
                if (token === locationStepToken) {
                    showModalMessage('Error loading locations. Please check your connection and try again.', true);
                }
            }
        }

        function openLocationModal() {
            locationModal.classList.remove('hidden');
            // Reopen where the customer left off (or where GPS stopped).
            let startStep = 'regions';
            if (selectedCity) startStep = 'barangays';
            else if (selectedRegion && (isMetroManila || selectedProvince)) startStep = 'cities';
            else if (selectedRegion) startStep = 'provinces';
            showLocationStep(startStep);
        }

        function closeLocationModal() {
            locationModal.classList.add('hidden');
        }

        locationInput.addEventListener('click', openLocationModal);
        locationInput.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                openLocationModal();
            }
        });
        document.getElementById('closeLocationModalBtn').addEventListener('click', closeLocationModal);
        locationModal.addEventListener('click', (event) => {
            if (event.target === locationModal) closeLocationModal(); // click on the dark backdrop
        });
        Object.entries(locationTabs).forEach(([step, tab]) => {
            tab.addEventListener('click', () => {
                if (!tab.disabled) showLocationStep(step);
            });
        });

        // =====================================================================
        // STREET SEARCH WITH SUGGESTIONS (mirrors _searchStreetSuggestions)
        // =====================================================================
        streetInput.addEventListener('input', () => {
            // Gift: editing the street by hand un-confirms the recipient pin,
            // so the customer must pick a suggestion again.
            if (sendAsGift && recipientConfirmed) clearDeliveryEstimate();

            clearTimeout(streetDebounce);
            const query = streetInput.value.trim();
            if (query.length < 4) {
                renderStreetSuggestions([]);
                return;
            }
            streetDebounce = setTimeout(() => searchStreetSuggestions(query), 600);
        });

        async function searchStreetSuggestions(query) {
            const searchId = ++streetSearchId;
            streetSpinner.classList.remove('hidden');
            try {
                const cov = await getCoverage();
                if (searchId !== streetSearchId) return;
                const cityContext = selectedCity ? ', ' + selectedCity.name : '';
                let url = `${NOMINATIM_BASE}/search?format=jsonv2&addressdetails=0&limit=${cov.unlimited ? 5 : 10}&countrycodes=ph&q=`
                    + encodeURIComponent(`${query}${cityContext}, Philippines`);
                if (!cov.unlimited) {
                    // Ask Nominatim to search only inside the box that holds our delivery circles.
                    const b = coverageBounds(cov);
                    url += `&viewbox=${b.west},${b.north},${b.east},${b.south}&bounded=1`;
                }
                const res = await fetchWithTimeout(url, 8000);
                if (!res.ok || searchId !== streetSearchId) return;

                const data = await res.json();
                if (searchId !== streetSearchId) return; // a newer search already started

                const found = data
                    .map(e => ({ displayName: e.display_name, lat: parseFloat(e.lat), lng: parseFloat(e.lon) }))
                    .filter(s => s.displayName && !isNaN(s.lat) && !isNaN(s.lng));
                // The box has corners outside the circles, so check each result precisely.
                const suggestions = found.filter(s => isPointCovered(cov, s.lat, s.lng)).slice(0, 5);
                renderStreetSuggestions(suggestions);
                if (suggestions.length === 0 && found.length > 0) showOutOfAreaHint();
            } catch (error) {
                console.warn('Address search failed:', error);
            } finally {
                if (searchId === streetSearchId) streetSpinner.classList.add('hidden');
            }
        }

        function renderStreetSuggestions(suggestions) {
            streetSuggestionsBox.innerHTML = '';
            if (suggestions.length === 0) {
                streetSuggestionsBox.classList.add('hidden');
                return;
            }
            suggestions.forEach(s => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'suggestion-item';

                const icon = document.createElement('i');
                icon.className = 'fa-solid fa-location-dot text-[#f97316] mt-0.5';

                const text = document.createElement('span');
                text.textContent = s.displayName; // textContent = never interpreted as HTML

                button.append(icon, text);
                button.addEventListener('click', () => selectStreetSuggestion(s));
                streetSuggestionsBox.appendChild(button);
            });
            streetSuggestionsBox.classList.remove('hidden');
        }

        // Results existed but all were outside the delivery area: say so instead of showing nothing.
        function showOutOfAreaHint() {
            streetSuggestionsBox.innerHTML = '';
            const hint = document.createElement('div');
            hint.className = 'suggestion-item';
            hint.style.cursor = 'default';
            hint.textContent = 'That place is outside our delivery area.';
            streetSuggestionsBox.appendChild(hint);
            streetSuggestionsBox.classList.remove('hidden');
        }

        async function selectStreetSuggestion(suggestion) {
            streetInput.value = suggestion.displayName.split(',')[0];
            clearTimeout(streetDebounce);
            streetSearchId++;                 // ignore any search that is still running
            renderStreetSuggestions([]);

            if (sendAsGift) {
                recipientConfirmed = true;
                recipientConfirmedBadge.classList.remove('hidden');
            }
            // The picked place is where the flowers go, for a gift AND for the customer's own order:
            // measure the distance, check the branch's delivery radius and draw the route on the map.
            await calculateDeliveryFeeForDestination(suggestion.lat, suggestion.lng);
        }

        // Close the suggestion list when clicking anywhere else.
        document.addEventListener('click', (event) => {
            if (!streetSuggestionsBox.contains(event.target) && event.target !== streetInput) {
                streetSuggestionsBox.classList.add('hidden');
            }
        });

        // =====================================================================
        // GET CURRENT LOCATION — fills street, postal AND
        // Region / Province / City / Barangay, then calculates the fee.
        // =====================================================================
        function updateLocationButton() {
            const busy = isAutoFillingAddress || isCalculatingFee;
            getLocationBtn.disabled = busy;
            getLocationBtn.innerHTML = busy
                ? '<i class="fa-solid fa-spinner fa-spin text-xs"></i> Locating...'
                : '<i class="fa-solid fa-location-crosshairs text-xs"></i> Get Current Location';
        }

        getLocationBtn.addEventListener('click', handleGetCurrentLocation);

        async function handleGetCurrentLocation() {
            if (!navigator.geolocation) {
                showToast('Geolocation is not supported by this browser.', 'error');
                return;
            }
            isAutoFillingAddress = true;
            updateLocationButton();

            try {
                const position = await new Promise((resolve, reject) =>
                    navigator.geolocation.getCurrentPosition(resolve, reject, { enableHighAccuracy: true, timeout: 8000 })
                );
                deviceLat = position.coords.latitude;
                deviceLng = position.coords.longitude;

                if (sendAsGift) {
                    showToast("Your location has been recorded for verification. Please search and select the RECIPIENT's address below.");
                    return;
                }

                const geocoded = await reverseGeocode(deviceLat, deviceLng);
                if (geocoded) {
                    await applyReverseGeocodedAddress(geocoded);
                } else {
                    showToast("We couldn't look up your address from GPS. Please tap the location field to select it.");
                }

                await calculateDeliveryFeeFromGps();
            } catch (error) {
                const message = error && error.code === 1
                    ? 'Location permission was denied. Please allow location access in your browser settings.'
                    : 'Could not determine location: ' + (error && error.message ? error.message : error);
                showToast(message, 'error');
            } finally {
                isAutoFillingAddress = false;
                updateLocationButton();
            }
        }

        async function reverseGeocode(lat, lng) {
            try {
                const res = await fetchWithTimeout(
                    `${NOMINATIM_BASE}/reverse?format=jsonv2&lat=${lat}&lon=${lng}&addressdetails=1`, 8000
                );
                if (!res.ok) return null;
                return await res.json();
            } catch (error) {
                console.warn('Reverse geocode failed:', error);
                return null;
            }
        }

        // Walks Region -> Province -> City -> Barangay using the GPS address.
        // Returns the deepest level it managed to fill: null | 'region' |
        // 'province' | 'city' | 'barangay'.
        async function autoSelectLocation(addr) {
            // OpenStreetMap stores PH areas under different keys depending on
            // the place, so every candidate name is tried at each level.
            const areaNames = [addr.region, addr.state, addr.state_district, addr.province, addr.county]
                .filter(Boolean)
                .map(lc);
            const cityGuess = addr.city || addr.town || addr.municipality || '';
            const barangayGuess = addr.suburb || addr.village || addr.quarter || addr.neighbourhood || addr.hamlet || '';

            // 1. Region
            const regions = await fetchRegions();
            const region = regions.find(r => r.code === NCR_REGION_CODE
                ? areaNames.some(n => n.includes('metro manila') || n.includes('national capital') || n === 'ncr')
                : areaNames.some(n => n.length >= 4 && lc(r.name).includes(n)));
            if (!region) return null;
            setRegion(region);

            // 2. Province (Metro Manila has none)
            if (!isMetroManila) {
                const provinces = await fetchProvinces(region.code);
                const province = provinces.find(p =>
                    areaNames.some(n => n === lc(p.name) || (n.length >= 4 && lc(p.name).includes(n)))
                );
                if (!province) return 'region';
                setProvince(province);
            }

            // 3. City
            if (!cityGuess) return isMetroManila ? 'region' : 'province';
            const cityTarget = normalizeCityName(cityGuess);
            const cities = await fetchCitiesForSelection();
            const city = cities.find(c => normalizeCityName(c.name) === cityTarget)
                || cities.find(c => {
                    const n = normalizeCityName(c.name);
                    return n.length >= 4 && (n.includes(cityTarget) || cityTarget.includes(n));
                });
            if (!city) return isMetroManila ? 'region' : 'province';
            setCity(city, { recalculateFee: false }); // the GPS flow calculates the fee itself afterwards

            // 4. Barangay
            if (!barangayGuess) return 'city';
            const barangayTarget = normalizeBarangayName(barangayGuess);
            const barangays = await fetchBarangays(city.code);
            const barangay = barangays.find(b => normalizeBarangayName(b.name) === barangayTarget)
                || barangays.find(b => {
                    const n = normalizeBarangayName(b.name);
                    return n.length >= 4 && barangayTarget.length >= 4 && (n.includes(barangayTarget) || barangayTarget.includes(n));
                });
            if (!barangay) return 'city';
            setBarangay(barangay.name);
            return 'barangay';
        }

        async function applyReverseGeocodedAddress(geocoded) {
            const addr = geocoded.address || {};

            // Street line: the road if OpenStreetMap has one, else the nearest street-like
            // name, else the place's own name (shop, building...), else the first part of
            // the full address -- so the box is not left empty.
            const streetName = addr.road || addr.pedestrian || addr.footway || addr.path
                || addr.residential || addr.highway || addr.neighbourhood || addr.amenity || addr.building
                || addr.shop || addr.office || addr.tourism || geocoded.name
                || (geocoded.display_name ? String(geocoded.display_name).split(',')[0].trim() : '');
            if (streetName) {
                streetInput.value = (addr.house_number && addr.road) ? `${addr.house_number} ${addr.road}` : streetName;
            }

            let reached = null;
            try {
                reached = await autoSelectLocation(addr);
            } catch (error) {
                console.warn('Could not auto-select the location:', error);
            }

            if (reached === 'barangay') {
                showToast('Address filled in from your location — please double-check it.', 'success');
            } else if (reached) {
                showToast('We filled in what we could. Tap the location field to confirm the rest.');
            } else {
                showToast('Detected your general area — please select Region, Province, City and Barangay manually.');
            }
        }

        // =====================================================================
        // BRANCH LOCATOR (mirrors the app's BranchLocator)
        // A saved pin is trusted only when it is a real number, not 0/0 and not shared
        // with another branch. Otherwise the branch ADDRESS is looked up on OpenStreetMap,
        // so "nearest branch" is measured from where each branch really is.
        // =====================================================================
        const branchEstimates = {};      // branch id -> {lat, lng} found from the address
        const branchLookupFailed = {};   // branch id -> true (do not retry)
        let resolvedBranches = null;

        function branchPin(b) {
            const la = parseFloat(b.latitude), lo = parseFloat(b.longitude);
            if (isNaN(la) || isNaN(lo) || (la === 0 && lo === 0)) return null;
            return { lat: la, lng: lo };
        }
        function pinKey(p) { return p.lat.toFixed(4) + ',' + p.lng.toFixed(4); }
        const sleep = ms => new Promise(r => setTimeout(r, ms));

        function addressVariants(raw) {
            let clean = String(raw || '').replace(/\s+/g, ' ').trim()
                .replace(/\bSta\.?(?=\s)/gi, 'Santa').replace(/\bSto\.?(?=\s)/gi, 'Santo');
            const out = [clean];
            const parts = clean.split(/\s[-–]\s|,/).map(x => x.trim()).filter(Boolean);
            if (parts.length > 1) out.push(parts.slice(1).join(', '));
            const words = clean.replace(/,/g, ' ').split(' ').filter(Boolean);
            if (words.length >= 4) out.push(words.slice(-3).join(' '));
            if (words.length >= 3) out.push(words.slice(-2).join(' '));
            const seen = {};
            return out.filter(v => v.length >= 5 && !seen[v.toLowerCase()] && (seen[v.toLowerCase()] = true)).slice(0, 4);
        }

        async function geocodeAddressText(address) {
            const variants = addressVariants(address);
            for (let i = 0; i < variants.length; i++) {
                if (i > 0) await sleep(1100);              // Nominatim: 1 request per second
                try {
                    const res = await fetchWithTimeout(
                        `${NOMINATIM_BASE}/search?format=jsonv2&limit=1&countrycodes=ph&q=${encodeURIComponent(variants[i])}`, 8000);
                    if (!res.ok) continue;
                    const data = await res.json();
                    if (!data.length) continue;
                    const lat = parseFloat(data[0].lat), lng = parseFloat(data[0].lon);
                    if (!isNaN(lat) && !isNaN(lng)) return { lat, lng };
                } catch (e) { /* try the next, simpler version */ }
            }
            return null;
        }

        async function resolveBranches() {
            if (resolvedBranches) return resolvedBranches;
            const shared = {};
            allBranches.forEach(b => { const p = branchPin(b); if (p) shared[pinKey(p)] = (shared[pinKey(p)] || 0) + 1; });

            let lookups = 0;
            for (const b of allBranches) {
                const p = branchPin(b);
                const trusted = p && shared[pinKey(p)] === 1;
                if (trusted || branchEstimates[b.id] || branchLookupFailed[b.id]) continue;
                if (!String(b.address || '').trim()) { branchLookupFailed[b.id] = true; continue; }
                if (lookups++ > 0) await sleep(1100);
                const found = await geocodeAddressText(b.address);
                if (found) branchEstimates[b.id] = found; else { branchLookupFailed[b.id] = true; console.warn('Could not locate branch from its address:', b.name, b.address); }
            }

            const out = [];
            allBranches.forEach(b => {
                const p = branchPin(b);
                const trusted = p && shared[pinKey(p)] === 1;
                const est = branchEstimates[b.id];
                if (trusted) out.push({ ...b, latitude: p.lat, longitude: p.lng });
                else if (est) out.push({ ...b, latitude: est.lat, longitude: est.lng });
                else if (p) out.push({ ...b, latitude: p.lat, longitude: p.lng });   // last resort: suspect pin
                // no position at all: left out, it cannot be measured
            });
            resolvedBranches = out;
            return out;
        }

        // =====================================================================
        // DELIVERY FEE (mirrors _calculateDeliveryFeeFromGps / ForDestination)
        // =====================================================================
        async function geocodeSelectedCity() {
            try {
                const place = [
                    selectedCity && selectedCity.name,
                    selectedProvince && selectedProvince.name,
                    'Philippines'
                ].filter(Boolean).join(', ');
                const res = await fetchWithTimeout(
                    `${NOMINATIM_BASE}/search?format=jsonv2&limit=1&countrycodes=ph&q=${encodeURIComponent(place)}`, 8000
                );
                if (!res.ok) return null;
                const data = await res.json();
                if (!data.length) return null;
                const lat = parseFloat(data[0].lat), lng = parseFloat(data[0].lon);
                return isNaN(lat) || isNaN(lng) ? null : { lat, lng };
            } catch (error) {
                console.warn('City geocode failed:', error);
                return null;
            }
        }

        // Non-gift: destination = device GPS, else the city's known center,
        // else the city looked up online.
        async function calculateDeliveryFeeFromGps() {
            let destination = null;
            if (deviceLat !== null && deviceLng !== null) {
                destination = { lat: deviceLat, lng: deviceLng };
            } else if (selectedCity) {
                destination = lookupByCityName(CITY_COORDINATES, selectedCity.name) || await geocodeSelectedCity();
            }

            if (!destination) {
                showToast('Tap "Get Current Location" or select your city to determine the delivery fee.', 'error');
                return;
            }
            await calculateDeliveryFeeForDestination(destination.lat, destination.lng);
        }

        // Same multipliers as the app when Google road distance isn't available.
        function estimateRoadKm(straightLineKm) {
            if (straightLineKm < 3) return straightLineKm * 1.3;
            if (straightLineKm < 15) return straightLineKm * 1.8;
            return straightLineKm * 3.1;
        }

        async function calculateDeliveryFeeForDestination(destLat, destLng) {
            const requestId = ++feeRequestId;
            isCalculatingFee = true;
            updateLocationButton();
            renderCart();

            try {
                await branchesLoadedPromise;
                if (allBranches.length === 0) throw new Error('No branches found to calculate delivery.');

                // Nearest branch that can actually deliver here (straight-line distance
                // against the branch's delivery radius), plus the nearest branch of all
                // so we can explain WHY an address is out of range.
                let nearest = null;
                let minDistanceKm = Infinity;   // straight-line km of the chosen branch
                let roadKm = null;              // road km of the chosen branch (null = could not be measured)
                let tooFarByRoad = null;        // closest branch that passed straight-line but fails by road
                const candidates = [];          // branches that pass the quick straight-line check
                let nearestAny = null;
                let nearestAnyKm = Infinity;
                const measurable = await resolveBranches();
                if (measurable.length === 0) throw new Error('The shop has not set the branch locations yet.');
                measurable.forEach(b => {
                    const bLat = b.latitude;
                    const bLng = b.longitude;
                    const radiusKm = typeof b.deliveryRadiusKm === 'number' ? b.deliveryRadiusKm : null;
                    const d = calculateDistance(bLat, bLng, destLat, destLng);

                    if (d < nearestAnyKm) {
                        nearestAnyKm = d;
                        nearestAny = { name: b.name, radiusKm: radiusKm };
                    }
                    // A branch with no radius set (older branches) has no limit.
                    const canDeliver = radiusKm === null || radiusKm <= 0 || Math.floor(d) <= radiusKm; // whole km only: 35.2 km counts as 35
                    if (canDeliver) {
                        candidates.push({ id: b.id, name: b.name, lat: bLat, lng: bLng, d: d, radiusKm: (radiusKm !== null && radiusKm > 0) ? radiusKm : null });
                    }
                });

                // Straight-line is only a quick filter (a road is never shorter than the
                // straight line). The REAL limit is the road distance: measure each
                // candidate branch (Google, else OpenStreetMap) and apply the radius to that.
                // If a road can't be measured at all, the straight-line check above stands.
                if (candidates.length > 0) {
                    const roads = await Promise.all(candidates.map(c => getRealRoadDistance(c.lat, c.lng, destLat, destLng)));
                    if (requestId !== feeRequestId) return; // a newer calculation replaced this one
                    let bestKm = Infinity;
                    candidates.forEach((c, i) => {
                        const rk = roads[i];
                        const checkKm = rk !== null ? rk : c.d;
                        const ok = c.radiusKm === null || Math.floor(checkKm) <= c.radiusKm; // whole km only
                        if (!ok) {
                            if (!tooFarByRoad || checkKm < tooFarByRoad.km) tooFarByRoad = { name: c.name, radiusKm: c.radiusKm, km: checkKm };
                            return;
                        }
                        if (checkKm < bestKm) {
                            bestKm = checkKm;
                            nearest = c;
                            roadKm = rk;
                            minDistanceKm = c.d;
                        }
                    });
                }

                // No branch reaches this address: say so, and block the order.
                if (!nearest) {
                    if (requestId !== feeRequestId) return;
                    const limit = nearestAny.radiusKm !== null ? ' and delivers within ' + nearestAny.radiusKm + ' km' : '';
                    outsideDeliveryArea = true;
                    outsideAreaMessage = tooFarByRoad
                        ? "Sorry, we don't deliver to this address. " + tooFarByRoad.name + ' delivers within '
                            + tooFarByRoad.radiusKm + ' km, but this address is about ' + tooFarByRoad.km.toFixed(1) + ' km away by road.'
                        : "Sorry, we don't deliver to this address. " + nearestAny.name
                            + ' is the closest branch' + limit + ', but this address is about ' + nearestAnyKm.toFixed(1) + ' km away.';
                    nearestBranchName = '';
                    branchLat = null;
                    branchLng = null;
                    destinationLat = null;
                    destinationLng = null;
                    distanceKm = 0;
                    deliveryFee = 0;
                    deliveryReady = false;
                    isUsingRealRoadDistance = false;
                    renderNearestBranch();
                    renderOutsideArea();
                    renderRouteMap();
                    showToast(outsideAreaMessage, 'error');
                    return;
                }

                // Road distance was already measured above (Google, else OpenStreetMap); else the estimate
                const km = roadKm !== null ? roadKm : estimateRoadKm(minDistanceKm);

                if (requestId !== feeRequestId) return; // a newer calculation replaced this one

                nearestBranchName = nearest.name;
                nearestRadiusKm = nearest.radiusKm;
                assignedBranchId = nearest.id;
                branchLat = nearest.lat;
                branchLng = nearest.lng;
                destinationLat = destLat;
                destinationLng = destLng;
                distanceKm = km;
                isUsingRealRoadDistance = roadKm !== null;
                deliveryFee = computeDeliveryFee(km);
                deliveryReady = true;
                outsideDeliveryArea = false;
                outsideAreaMessage = '';

                renderNearestBranch();
                renderOutsideArea();
                renderRouteMap();
            } catch (error) {
                if (requestId === feeRequestId) {
                    showToast('Could not calculate the delivery fee: ' + error.message, 'error');
                }
            } finally {
                if (requestId === feeRequestId) {
                    isCalculatingFee = false;
                    updateLocationButton();
                    renderCart();
                }
            }
        }

        // Forget the current estimate (gift toggle, recipient address changed, ...)
        function clearDeliveryEstimate() {
            feeRequestId++; // any calculation still running is now ignored
            isCalculatingFee = false;
            recipientConfirmed = false;
            recipientConfirmedBadge.classList.add('hidden');
            nearestBranchName = '';
            destinationLat = null;
            destinationLng = null;
            distanceKm = 0;
            deliveryFee = 0;
            deliveryReady = false;
            isUsingRealRoadDistance = false;
            outsideDeliveryArea = false;
            outsideAreaMessage = '';
            renderNearestBranch();
            renderOutsideArea();
            renderRouteMap();
            updateLocationButton();
            renderCart();
        }

        // Red card shown when no branch delivers to the chosen address.
        function renderOutsideArea() {
            if (!outsideDeliveryArea) {
                outsideAreaCard.classList.add('hidden');
                return;
            }
            outsideAreaText.innerText = outsideAreaMessage;
            outsideAreaCard.classList.remove('hidden');
        }

        function renderNearestBranch() {
            if (!nearestBranchName) {
                nearestBranchCard.classList.add('hidden');
                return;
            }
            nearestBranchCard.classList.remove('hidden');
            nearestBranchNameEl.innerText = 'Nearest Branch: ' + nearestBranchName;
            nearestBranchDistanceEl.innerText = (isUsingRealRoadDistance ? 'OpenStreetMap Road Distance: ' : 'Est. Road Distance: ')
                + distanceKm.toFixed(1) + ' KM';
            nearestBranchDistanceEl.className = isUsingRealRoadDistance
                ? 'text-[11px] font-bold text-green-600'
                : 'text-[11px] font-semibold text-[#6b7280]';
        }

        // =====================================================================
        // ROUTE MAP (branch -> destination), Leaflet with Google map tiles (OpenStreetMap as backup)
        // =====================================================================
        // Google's Map Tiles API: ask once for a "session" (a pass for downloading tiles).
        // Returns null when there is no key or Google refuses; the map then uses OpenStreetMap.
        let googleTileSessionPromise = null;
        let googleTileError = '';   // why Google tiles are off (shown under the map)
        // Turns true the first time any Google service (Routes or Map Tiles) fails.
        // After that the page skips Google completely and relies on OpenStreetMap only.
        let googleDown = false;
        function getGoogleTileSession() {
            if (!GOOGLE_MAPS_KEY || googleDown) return Promise.resolve(null);
            if (!googleTileSessionPromise) {
                googleTileSessionPromise = fetchWithTimeout(
                    'https://tile.googleapis.com/v1/createSession?key=' + encodeURIComponent(GOOGLE_MAPS_KEY), 8000, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ mapType: 'roadmap', language: 'en-US', region: 'PH' })
                    })
                    .then(async r => {
                        if (r.ok) return r.json();
                        let reason = '';
                        try { const e = await r.json(); reason = (e && e.error && e.error.message) || ''; } catch (x) {}
                        googleTileError = 'HTTP ' + r.status + (reason ? ': ' + reason : '');
                        return null;
                    })
                    .then(d => (d && d.session) ? d.session : null)
                    .catch(err => { if (!googleTileError) googleTileError = String(err && err.message || err); return null; })
                    .then(session => {
                        if (!session) { googleTileSessionPromise = null; googleDown = true; } // Google refused: OSM only from now on
                        return session;
                    });
            }
            return googleTileSessionPromise;
        }

        async function addBaseMapTiles(map) {
            const session = await getGoogleTileSession();
            if (session) {
                L.tileLayer('https://tile.googleapis.com/v1/2dtiles/{z}/{x}/{y}?session=' + encodeURIComponent(session)
                    + '&key=' + encodeURIComponent(GOOGLE_MAPS_KEY), {
                    maxZoom: 21,
                    attribution: 'Map data &copy; Google'
                }).addTo(map);
                return;
            }
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 19,
                attribution: '&copy; OpenStreetMap contributors'
                    + (GOOGLE_MAPS_KEY && googleTileError ? ' | Google map off: ' + googleTileError.replace(/[<>&]/g, '') : '')
            }).addTo(map);
        }

        function renderRouteMap() {
            const hasRoute = destinationLat !== null && destinationLng !== null && branchLat !== null && branchLng !== null;
            if (!hasRoute) {
                mapCanvas.classList.add('hidden');
                mapPlaceholder.classList.remove('hidden');
                mapPlaceholderText.innerText = sendAsGift
                    ? "Search and select the recipient's address to see the route"
                    : 'Your delivery route will appear here';
                return;
            }

            mapPlaceholder.classList.add('hidden');
            mapCanvas.classList.remove('hidden');

            if (!leafletMap) {
                leafletMap = L.map(mapCanvas, { zoomControl: true, attributionControl: true });
                addBaseMapTiles(leafletMap);   // Google tiles when possible, else OpenStreetMap
            }

            const destinationPoint = [destinationLat, destinationLng];
            const branchPoint = [branchLat, branchLng];

            if (leafletDestMarker) leafletMap.removeLayer(leafletDestMarker);
            if (leafletBranchMarker) leafletMap.removeLayer(leafletBranchMarker);
            if (leafletLine) leafletMap.removeLayer(leafletLine);

            leafletDestMarker = L.marker(destinationPoint).addTo(leafletMap)
                .bindPopup(sendAsGift ? 'Recipient' : 'Delivery location');
            leafletBranchMarker = L.marker(branchPoint).addTo(leafletMap).bindPopup(nearestBranchName || 'Branch');
            leafletLine = L.polyline([destinationPoint, branchPoint], { color: '#f97316', weight: 3, dashArray: '6 6' }).addTo(leafletMap);

            // Distance + delivery radius badge on the map (top-left).
            if (leafletInfo) { leafletMap.removeControl(leafletInfo); leafletInfo = null; }
            leafletInfo = L.control({ position: 'topleft' });
            leafletInfo.onAdd = () => {
                const div = L.DomUtil.create('div', 'route-km-badge');
                div.style.cssText = 'background:#fff;color:#1f2937;padding:6px 10px;border-radius:10px;font:800 11px/1.3 Inter,sans-serif;box-shadow:0 2px 8px rgba(0,0,0,.2);';
                div.innerHTML = '<i class="fa-solid fa-route" style="color:#f97316;margin-right:6px"></i>' + distanceKm.toFixed(1) + ' km'
                    + (nearestRadiusKm !== null ? '<br><span style="font-weight:700;color:#6b7280">Delivers within ' + nearestRadiusKm + ' km</span>' : '');
                return div;
            };
            leafletInfo.addTo(leafletMap);

            // Leaflet needs a resize nudge because the container was just un-hidden
            setTimeout(() => {
                leafletMap.invalidateSize();
                leafletMap.fitBounds(leafletLine.getBounds(), { padding: [40, 40] });
            }, 100);
        }

        // =====================================================================
        // GIFT TOGGLE (mirrors the app's SwitchListTile onChanged)
        // =====================================================================
        giftCheckbox.addEventListener('change', () => {
            sendAsGift = giftCheckbox.checked;
            clearDeliveryEstimate();
            updatePaymentAvailability();

            giftSubtitle.innerText = sendAsGift
                ? "You'll need to search and confirm the recipient's exact address below. Cash on Delivery is unavailable for gifts."
                : 'Recipient contact details will be kept secure.';
            streetLabel.innerText = sendAsGift
                ? "Search recipient's Street / Building / House No."
                : 'Street Name, Building, House No.';
            getLocationBtn.classList.toggle('hidden', sendAsGift);

            updatePaymentHint();
            refreshPlaceOrderLabel();

            // Switching back to a normal order: re-estimate from what we already know.
            if (!sendAsGift && (deviceLat !== null || selectedCity)) {
                calculateDeliveryFeeFromGps();
            }
        });

        // =====================================================================
        // ONLINE PAYMENT STATE (GCash / Maya)
        // An order that was CREATED but not yet PAID is remembered here, so the
        // button retries payment for that same order instead of creating a
        // second one. sessionStorage survives a refresh and the round-trip to
        // PayMongo's cancel page, but not closing the tab.
        // =====================================================================
        const PENDING_ORDER_KEY = 'bloom_pending_online_order';
        let pendingOnlineOrder = null; // { orderId, invoiceId, method, total }

        function savePendingOnlineOrder(order) {
            pendingOnlineOrder = order;
            try { sessionStorage.setItem(PENDING_ORDER_KEY, JSON.stringify(order)); } catch (_) {}
            showPendingNotice();
            refreshPlaceOrderLabel();
        }

        function clearPendingOnlineOrder() {
            pendingOnlineOrder = null;
            try { sessionStorage.removeItem(PENDING_ORDER_KEY); } catch (_) {}
            document.getElementById('pendingPaymentNotice').classList.add('hidden');
            refreshPlaceOrderLabel();
        }

        function showPendingNotice() {
            if (!pendingOnlineOrder) return;
            const label = pendingOnlineOrder.invoiceId || pendingOnlineOrder.orderId;
            const totalText = typeof pendingOnlineOrder.total === 'number'
                ? ` (${formatPeso(pendingOnlineOrder.total)})`
                : '';
            document.getElementById('pendingPaymentMessage').innerText =
                `Order ${label}${totalText} was created but isn't paid yet. Tap "Continue Payment" to finish with GCash or Maya.`;
            document.getElementById('pendingPaymentNotice').classList.remove('hidden');
        }

        // One place decides the button's words.
        function refreshPlaceOrderLabel() {
            if (placeOrderBtn.disabled) return;
            if (pendingOnlineOrder) {
                placeOrderBtn.innerHTML = 'Continue Payment';
            } else if (window.bloomIsOnlinePayment(paymentDropdown.value)) {
                placeOrderBtn.innerHTML = 'Place Order &amp; Pay';
            } else {
                placeOrderBtn.innerHTML = 'Place Order';
            }
        }

        function updatePaymentHint() {
            const hint = document.getElementById('onlinePaymentHint');
            const isOnline = window.bloomIsOnlinePayment(paymentDropdown.value);
            hint.classList.toggle('hidden', !isOnline);
            document.getElementById('onlinePaymentHintWallet').innerText =
                paymentDropdown.value === 'maya' ? 'Maya' : 'GCash';
        }

        function setButtonBusy(text) {
            placeOrderBtn.disabled = true;
            placeOrderBtn.innerHTML = `<i class="fa-solid fa-spinner fa-spin mr-2"></i> ${text}`;
        }

        function setButtonReady() {
            placeOrderBtn.disabled = false;
            refreshPlaceOrderLabel();
            applyRestrictionLock();   // a restricted account never gets the button back
        }

        // Hands an EXISTING order to PayMongo. Used right after the order is
        // created, and again by "Continue Payment" on retry.
        async function startOnlinePaymentFor(orderId) {
            if (accountIsRestrictedCurrently) {
                showToast('Your account is restricted, so payment is paused. Use "Appeal this restriction" above.', 'error');
                return;
            }
            setButtonBusy('Opening ' + (paymentDropdown.value === 'maya' ? 'Maya' : 'GCash') + '...');
            try {
                // COD SESSION FIX — forceRefresh, so a stale cached token can
                // never reach create_payment_session.php either. This mirrors
                // the token refresh we now do in submitOrder() itself; both
                // sides of the payment flow are now guaranteed to hold a
                // token with plenty of life left.
                const idToken = await auth.currentUser.getIdToken(true);
                await window.bloomStartOnlinePayment({
                    orderId: orderId,
                    paymentMethod: paymentDropdown.value,
                    idToken: idToken
                });
                // Success: the browser is now leaving for PayMongo, so the
                // button deliberately stays disabled (no double-clicks).
            } catch (error) {
                showToast(error.message || 'Could not start your payment. Please try again.', 'error');
                setButtonReady();
            }
        }

        // On page load: is there an unpaid order from earlier in this tab?
        // Double-check it with Firestore before offering "Continue Payment".
        async function restorePendingOnlineOrder() {
            let saved = null;
            try { saved = JSON.parse(sessionStorage.getItem(PENDING_ORDER_KEY) || 'null'); } catch (_) {}
            if (!saved || !saved.orderId) return;

            try {
                await authReady;
                const snap = await db.collection('orders').doc(saved.orderId).get();
                const order = snap.exists ? snap.data() : null;
                const stillPayable = order
                    && order.paymentStatus !== 'Paid'
                    && String(order.status || '').toLowerCase() === 'pending';

                if (!stillPayable) {
                    clearPendingOnlineOrder();
                    return;
                }

                paymentDropdown.value = window.bloomIsOnlinePayment(saved.method) ? saved.method : 'gcash';
                saved.total = typeof order.total_price === 'number' ? order.total_price : saved.total;
                savePendingOnlineOrder(saved);
                updatePaymentHint();
            } catch (error) {
                console.warn('Could not check the pending online order:', error);
            }
        }

        document.getElementById('discardPendingBtn').addEventListener('click', () => {
            if (confirm('Start a new order? The unpaid order will stay in My Orders as pending.')) {
                clearPendingOnlineOrder();
            }
        });

        paymentDropdown.addEventListener('change', () => {
            // An unpaid GCash/Maya order can switch between GCash <-> Maya,
            // but can't silently become COD (it's already an online order).
            if (pendingOnlineOrder && !window.bloomIsOnlinePayment(paymentDropdown.value)) {
                showToast('This order was placed for online payment. You can switch between GCash and Maya, or tap "Start a new order" to pay another way.', 'error');
                paymentDropdown.value = pendingOnlineOrder.method || 'gcash';
            }
            if (pendingOnlineOrder) {
                pendingOnlineOrder.method = paymentDropdown.value;
                try { sessionStorage.setItem(PENDING_ORDER_KEY, JSON.stringify(pendingOnlineOrder)); } catch (_) {}
            }
            updatePaymentHint();
            refreshPlaceOrderLabel();
        });

        // =====================================================================
        // VALIDATION + PLACE ORDER (mirrors _handlePlaceOrderTapped / _processCheckout)
        // =====================================================================
        // Returns an error message, or null when everything is ready.
        // =====================================================================
        // DELIVERY DATE & TIME
        // Same contract as BloominousApp (delivery_schedule.dart): the five
        // 2-hour windows and their `value` strings, the 3-hour lead time and the
        // 30-day limit. The server (submit_order.php) repeats every check, so a
        // tampered browser cannot skip them. All times are Asia/Manila (UTC+8).
        // =====================================================================
        const DELIVERY_SLOTS = [
            { value: '08:00-10:00', label: '8:00 AM – 10:00 AM', startHour: 8 },
            { value: '10:00-12:00', label: '10:00 AM – 12:00 PM', startHour: 10 },
            { value: '12:00-14:00', label: '12:00 PM – 2:00 PM', startHour: 12 },
            { value: '14:00-16:00', label: '2:00 PM – 4:00 PM', startHour: 14 },
            { value: '16:00-18:00', label: '4:00 PM – 6:00 PM', startHour: 16 }
        ];
        const DELIVERY_LEAD_MINUTES = 180;   // florists need 3 hours to prepare
        const DELIVERY_MAX_DAYS_AHEAD = 30;

        let scheduleMode = 'asap';   // 'asap' | 'scheduled'
        let scheduleDate = '';       // 'yyyy-MM-dd' (empty until chosen)
        let scheduleSlot = '';       // '08:00-10:00' (empty until chosen)
        let asapTime = '';           // ASAP only: optional "deliver by" time today, 'HH:mm' (empty = none)

        // ASAP "deliver by" rules: same numbers as the app (delivery_schedule.dart)
        // and the server (submit_order.php).
        const ASAP_LEAD_MINUTES = 60;          // at least 1 hour from now
        // The shop's real opening / closing time. These start as 8:00 AM - 6:00 PM
        // and are replaced by loadStoreHours() with whatever the admin saved in
        // Sales Anomalies > Store Hours (Firestore: settings/store_hours).
        let ASAP_EARLIEST_MINUTE = 8 * 60;     // opening time (minute of the day)
        let ASAP_LATEST_MINUTE = 18 * 60;      // closing time (minute of the day)

        // "Now" on the Manila wall clock, whatever time zone this computer uses.
        // The returned Date is only a container: its LOCAL getters (getHours...)
        // read as Manila time, and every date below is built the same way, so
        // they can be compared directly.
        function manilaNow() {
            const d = new Date();
            return new Date(d.getTime() + d.getTimezoneOffset() * 60000 + 8 * 3600000);
        }
        function pad2(n) { return String(n).padStart(2, '0'); }
        function dateKey(d) { return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate()); }
        // 'yyyy-MM-dd' -> Date at local midnight, or null when it is not a real date.
        function parseDateKey(key) {
            const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(key || ''));
            if (!m) return null;
            const d = new Date(+m[1], +m[2] - 1, +m[3]);
            const real = d.getFullYear() === +m[1] && d.getMonth() === +m[2] - 1 && d.getDate() === +m[3];
            return real ? d : null;
        }
        function slotStart(day, slot) {
            return new Date(day.getFullYear(), day.getMonth(), day.getDate(), slot.startHour);
        }
        // The very last moment a delivery may be booked for (end of today + 30 days).
        function lastAllowedMoment(now) {
            return new Date(now.getFullYear(), now.getMonth(), now.getDate() + DELIVERY_MAX_DAYS_AHEAD, 23, 59, 59);
        }
        function isSlotAvailable(day, slot, now) {
            now = now || manilaNow();
            // A 2-hour window must fit completely inside the shop's open hours.
            if (slot.startHour * 60 < ASAP_EARLIEST_MINUTE || (slot.startHour + 2) * 60 > ASAP_LATEST_MINUTE) return false;
            const start = slotStart(day, slot);
            if (start < new Date(now.getTime() + DELIVERY_LEAD_MINUTES * 60000)) return false;
            if (start > lastAllowedMoment(now)) return false;
            return true;
        }
        function isDateSelectable(day, now) {
            return DELIVERY_SLOTS.some(slot => isSlotAvailable(day, slot, now));
        }
        // The first day that still has a bookable window (usually today or tomorrow).
        function earliestSelectableDate() {
            const now = manilaNow();
            for (let i = 0; i <= DELIVERY_MAX_DAYS_AHEAD; i++) {
                const day = new Date(now.getFullYear(), now.getMonth(), now.getDate() + i);
                if (isDateSelectable(day, now)) return day;
            }
            return null;
        }
        function lastSelectableDate() {
            const now = manilaNow();
            return new Date(now.getFullYear(), now.getMonth(), now.getDate() + DELIVERY_MAX_DAYS_AHEAD);
        }

        // A friendly error message, or null when the choice is fine.
        // The earliest "deliver by" minute-of-day still possible today (rounded up
        // to a quarter hour), or null when it is too late today.
        function earliestAsapMinute() {
            const now = manilaNow();
            let m = now.getHours() * 60 + now.getMinutes() + ASAP_LEAD_MINUTES;
            m = Math.ceil(m / 15) * 15;
            if (m < ASAP_EARLIEST_MINUTE) m = ASAP_EARLIEST_MINUTE;
            return m > ASAP_LATEST_MINUTE ? null : m;
        }
        function minuteToHHMM(m) { return pad2(Math.floor(m / 60)) + ':' + pad2(m % 60); }
        function hhmmToMinute(t) {
            const m = /^([01]\d|2[0-3]):([0-5]\d)$/.exec(String(t || ''));
            return m ? (+m[1]) * 60 + (+m[2]) : null;
        }
        function hhmmToLabel(t) {
            const minute = hhmmToMinute(t);
            if (minute === null) return t;
            const h = Math.floor(minute / 60);
            return ((h % 12) || 12) + ':' + pad2(minute % 60) + ' ' + (h < 12 ? 'AM' : 'PM');
        }
        // "Store hours" text for messages, e.g. "9:00 AM to 5:30 PM".
        function storeHoursText() {
            return hhmmToLabel(minuteToHHMM(ASAP_EARLIEST_MINUTE)) + ' to ' + hhmmToLabel(minuteToHHMM(ASAP_LATEST_MINUTE));
        }
        // Reads the shop hours the admin saved in Sales Anomalies. If anything is
        // missing or invalid (open >= close), the 8 AM - 6 PM defaults stay.
        function loadStoreHours() {
            // onSnapshot = a live subscription: whenever the admin saves new hours in
            // Sales Anomalies, this runs again by itself - no page refresh needed.
            db.collection('settings').doc('store_hours').onSnapshot(doc => {
                if (!doc.exists) return;
                const open = hhmmToMinute(doc.data().storeOpenTime);
                const close = hhmmToMinute(doc.data().storeCloseTime);
                if (open === null || close === null || open >= close) return;
                ASAP_EARLIEST_MINUTE = open;
                ASAP_LATEST_MINUTE = close;
                renderDeliverySchedule();   // refresh the note, the time limits and the slot buttons
            }, err => console.warn('Store hours unavailable, using defaults:', err));
        }

        function validateDeliverySchedule() {
            if (scheduleMode !== 'scheduled') {
                // The time is REQUIRED for "as soon as possible".
                if (!asapTime) {
                    return earliestAsapMinute() === null
                        ? 'Same-day delivery times are closed for today. Please pick a date and time instead.'
                        : 'Please set the time you want your flowers delivered today.';
                }
                const minute = hhmmToMinute(asapTime);
                if (minute === null) return 'Please choose a valid delivery time.';
                if (minute < ASAP_EARLIEST_MINUTE || minute > ASAP_LATEST_MINUTE) {
                    return 'We deliver from ' + storeHoursText() + '. Please choose a time in that range.';
                }
                const now = manilaNow();
                if (minute < now.getHours() * 60 + now.getMinutes() + ASAP_LEAD_MINUTES) {
                    return 'That time is too soon. Please choose a time at least ' + ASAP_LEAD_MINUTES + ' minutes from now.';
                }
                return null;
            }
            const day = parseDateKey(scheduleDate);
            if (!day) return 'Please choose a delivery date.';
            const slot = DELIVERY_SLOTS.find(s => s.value === scheduleSlot);
            if (!slot) return 'Please choose a delivery time window.';

            const now = manilaNow();
            const start = slotStart(day, slot);
            if (start < new Date(now.getTime() + DELIVERY_LEAD_MINUTES * 60000)) {
                return 'That delivery time is too soon. Our florists need at least ' +
                    (DELIVERY_LEAD_MINUTES / 60) + ' hours to prepare your order. Please choose a later time.';
            }
            if (start > lastAllowedMoment(now)) {
                return 'Deliveries can be scheduled up to ' + DELIVERY_MAX_DAYS_AHEAD +
                    ' days ahead. Please choose an earlier date.';
            }
            return null;
        }

        // The exact object submit_order.php reads as `deliverySchedule`.
        function getDeliverySchedulePayload() {
            if (scheduleMode === 'scheduled' && validateDeliverySchedule() === null) {
                return { mode: 'scheduled', date: scheduleDate, slot: scheduleSlot };
            }
            if (scheduleMode !== 'scheduled' && asapTime && validateDeliverySchedule() === null) {
                return { mode: 'asap', time: asapTime };
            }
            return { mode: 'asap' };
        }

        // Short text for the Order Summary, same wording as the app.
        function deliveryScheduleSummary() {
            if (scheduleMode !== 'scheduled') {
                return asapTime ? 'As soon as possible · by ' + hhmmToLabel(asapTime) : 'Set a delivery time';
            }
            const day = parseDateKey(scheduleDate);
            const slot = DELIVERY_SLOTS.find(s => s.value === scheduleSlot);
            if (!day || !slot) return 'Pick a date and time';
            const dayText = day.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });
            return dayText + ' · ' + slot.label;
        }

        // Redraws the whole Delivery Date & Time card from the three state
        // variables above, and keeps them honest (a window that has just closed
        // is dropped instead of being sent).
        function renderDeliverySchedule() {
            const asapBtn = document.getElementById('scheduleAsapBtn');
            const laterBtn = document.getElementById('scheduleLaterBtn');
            const hint = document.getElementById('scheduleAsapHint');
            const picker = document.getElementById('schedulePicker');
            const dateInput = document.getElementById('scheduleDate');
            const slotsEl = document.getElementById('scheduleSlots');
            const messageEl = document.getElementById('scheduleMessage');
            if (!asapBtn || !laterBtn || !picker) return;

            const scheduled = scheduleMode === 'scheduled';
            asapBtn.classList.toggle('active', !scheduled);
            laterBtn.classList.toggle('active', scheduled);
            hint.classList.toggle('hidden', scheduled);
            picker.classList.toggle('hidden', !scheduled);
            renderAsapTime();

            let message = '';
            if (scheduled) {
                const earliest = earliestSelectableDate();
                if (!earliest) {
                    message = 'No delivery windows are available right now. Please choose "As soon as possible".';
                    slotsEl.innerHTML = '';
                } else {
                    dateInput.min = dateKey(earliest);
                    dateInput.max = dateKey(lastSelectableDate());

                    // First visit, or the chosen day is no longer bookable: use the earliest day.
                    const chosen = parseDateKey(scheduleDate);
                    if (!chosen || chosen < earliest || chosen > lastSelectableDate()) {
                        scheduleDate = dateKey(earliest);
                        scheduleSlot = '';
                    }
                    dateInput.value = scheduleDate;

                    const day = parseDateKey(scheduleDate);
                    const now = manilaNow();
                    if (scheduleSlot) {
                        const stillOpen = DELIVERY_SLOTS.some(s => s.value === scheduleSlot && isSlotAvailable(day, s, now));
                        if (!stillOpen) {
                            scheduleSlot = '';
                            message = 'That time window is no longer available. Please choose another.';
                        }
                    }

                    slotsEl.innerHTML = DELIVERY_SLOTS.map(slot => {
                        const open = isSlotAvailable(day, slot, now);
                        const active = slot.value === scheduleSlot ? ' active' : '';
                        const title = open ? '' : ' title="Unavailable: too soon (we need 3 hours to prepare) or outside our delivery hours"';
                        return '<button type="button" class="slot-btn' + active + '" data-slot="' + slot.value + '"' +
                            (open ? '' : ' disabled') + title + '>' + slot.label + '</button>';
                    }).join('');

                    if (!message) {
                        message = scheduleSlot
                            ? 'Your flowers will arrive in this window.'
                            : 'Choose a time window. We need at least 3 hours to prepare, and you can book up to 30 days ahead.';
                    }
                }
            }
            messageEl.textContent = message;

            const summaryEl = document.getElementById('deliveryScheduleDisplay');
            if (summaryEl) summaryEl.textContent = deliveryScheduleSummary();
        }

        // The optional "deliver by" time under ASAP: shows only in ASAP mode and
        // keeps its limits current (the earliest time moves forward all day).
        function renderAsapTime() {
            const wrap = document.getElementById('asapTimeWrap');
            const input = document.getElementById('asapTime');
            const msg = document.getElementById('asapTimeMessage');
            if (!wrap || !input) return;
            wrap.classList.toggle('hidden', scheduleMode === 'scheduled');
            if (scheduleMode === 'scheduled') return;

            const earliest = earliestAsapMinute();
            if (earliest === null) {
                // Too late today for a set time: plain ASAP only.
                asapTime = '';
                input.value = '';
                input.disabled = true;
                msg.textContent = 'Same-day delivery times are closed for today. Please pick a date and time instead.';
            } else {
                input.disabled = false;
                input.min = minuteToHHMM(earliest);
                input.max = minuteToHHMM(ASAP_LATEST_MINUTE);
                // A chosen time that has become too soon is dropped, not sent.
                if (asapTime && hhmmToMinute(asapTime) < earliest) {
                    asapTime = '';
                    msg.textContent = 'That time has passed. Please choose a later time.';
                } else {
                    msg.textContent = asapTime
                        ? 'Your flowers should arrive by ' + hhmmToLabel(asapTime) + ' today.'
                        : 'Required. Between ' + storeHoursText() + ', at least ' + ASAP_LEAD_MINUTES + ' minutes from now.';
                }
                input.value = asapTime;
            }
        }

        function initDeliverySchedule() {
            document.getElementById('asapTime').addEventListener('change', (e) => {
                asapTime = e.target.value || '';
                const err = asapTime ? validateDeliverySchedule() : null;
                if (err) {
                    asapTime = '';
                    e.target.value = '';
                    renderDeliverySchedule();
                    document.getElementById('asapTimeMessage').textContent = err;
                    return;
                }
                renderDeliverySchedule();
            });

            document.getElementById('scheduleAsapBtn').addEventListener('click', () => {
                scheduleMode = 'asap';
                renderDeliverySchedule();
            });
            document.getElementById('scheduleLaterBtn').addEventListener('click', () => {
                scheduleMode = 'scheduled';
                renderDeliverySchedule();
            });
            document.getElementById('scheduleDate').addEventListener('change', (e) => {
                scheduleDate = e.target.value;
                scheduleSlot = '';          // a window belongs to ONE day: pick again
                renderDeliverySchedule();
            });
            // One listener for all five buttons (they are redrawn often).
            document.getElementById('scheduleSlots').addEventListener('click', (e) => {
                const btn = e.target.closest('button[data-slot]');
                if (!btn || btn.disabled) return;
                scheduleSlot = btn.dataset.slot;
                renderDeliverySchedule();
            });
            renderDeliverySchedule();
            // Windows close as the day goes on: re-check every minute.
            setInterval(() => { renderDeliverySchedule(); }, 60000);
        }

        function validateCheckoutForm() {
            if (!recipientInput.value.trim()) {
                return 'Please enter the recipient name.';
            }
            if (validatePhoneField() === null) {
                return 'Please enter a valid PH mobile number (11 digits, starts with 09).';
            }
            if (!selectedRegion || !selectedCity || !selectedBarangayName || !streetInput.value.trim()) {
                return 'Please fill in all recipient, contact and location choices.';
            }
            if (sendAsGift && !recipientConfirmed) {
                return "Please search and select the recipient's exact delivery address using the suggestions below the street field.";
            }
            if (sendAsGift && paymentDropdown.value === 'cod') {
                return "Cash on Delivery isn't available for gift orders. Please choose GCash or Maya.";
            }
            const scheduleError = validateDeliverySchedule();
            if (scheduleError) {
                return scheduleError;
            }
            if (isCalculatingFee) {
                return 'Still calculating your delivery fee — one moment.';
            }
            if (outsideDeliveryArea) {
                return outsideAreaMessage;
            }
            if (!deliveryReady) {
                return sendAsGift
                    ? "Please select the recipient's address from the suggestions so we can calculate the delivery fee."
                    : 'Tap "Get Current Location" or select your city so we can calculate the delivery fee.';
            }
            return null;
        }

        placeOrderBtn.addEventListener('click', () => {
            // A restricted account cannot order or pay by ANY method. The
            // button is already off; this stops a console-forced click too.
            if (accountIsRestrictedCurrently) {
                showToast('Your account is restricted, so ordering is paused. Use "Appeal this restriction" above.', 'error');
                if (window.BloomAppeal) window.BloomAppeal.refresh();
                return;
            }

            // Retry path: the order already exists — only redo the payment step.
            if (pendingOnlineOrder) {
                startOnlinePaymentFor(pendingOnlineOrder.orderId);
                return;
            }

            const formError = validateCheckoutForm();
            if (formError) {
                showToast(formError, 'error');
                if (phoneInput.classList.contains('input-error')) phoneInput.focus();
                return;
            }

            submitOrder();
        });

        async function submitOrder() {
            // COD SESSION FIX — re-entry guard. Two rapid clicks from a slow
            // network (or a user who thinks the first click "didn't work")
            // used to fire TWO submit_order.php POSTs. The second hits
            // submit_order.php's per-UID rate limiter (5 orders/10min) and
            // shows as "too many order attempts" — the classic "session
            // problem" symptom on COD. Now the second click is silently
            // ignored while the first is still in flight.
            if (submittingOrder) return;

            if (accountIsRestrictedCurrently) {
                return showToast('Your account is restricted, so ordering is paused. Use "Appeal this restriction" above.', 'error');
            }

            if (cartStatus !== 'ready') {
                return showToast('Your cart is still loading. Please wait a moment and try again.', 'error');
            }
            const items = window.currentItems || [];
            const subtotal = window.currentSubtotal || 0;
            if (items.length === 0) return showToast('Your cart is empty.', 'error');

            const formError = validateCheckoutForm();
            if (formError) return showToast(formError, 'error');

            const localPhone = validatePhoneField();
            const paymentMethod = paymentDropdown.value; // 'gcash' | 'maya' | 'cod'
            const shippingFee = deliveryFee;
            // Only the CODE is sent: the server looks up and checks the discount itself.
            const voucherCode = window.BloomRewards ? window.BloomRewards.code() : null;
            const finalTotal = subtotal - (voucherCode ? window.BloomRewards.update(subtotal) : 0) + shippingFee;

            if (paymentMethod === 'cod') {
                if (sendAsGift) {
                    return showToast("Cash on Delivery is unavailable for gift orders. Please select GCash or Maya.", 'error');
                }
                if (isCodRestricted) {
                    return showToast(codRestrictionReason || "Cash-on-Delivery is disabled for this account (50-86% risk rating). Please choose GCash or Maya.", 'error');
                }
            }

            submittingOrder = true;
            setButtonBusy('Analyzing Security Protocols...');

            try {
                // Fraud scoring, the restriction gate, and the order/customer
                // writes all happen server-side in submit_order.php.
                //
                // COD SESSION FIX — forceRefresh=true. This is the direct fix
                // for the "COD gives a session error but GCash/Maya works"
                // symptom: the previous code used the CACHED token, which on
                // COD was whatever remained from login (potentially seconds
                // from expiry). GCash/Maya never hit it because
                // startOnlinePaymentFor() re-fetched a fresh token inside
                // bloomStartOnlinePayment — COD had no such second chance.
                // Forcing a refresh guarantees submit_order.php's
                // bloom_verify_id_token() sees a token with a full 60-minute
                // window, every time, on every payment method.
                const idToken = await auth.currentUser.getIdToken(true);
                const deviceHash = await window.bloomGetDeviceId();

                const response = await fetch('../submit_order.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Authorization': 'Bearer ' + idToken
                    },
                    body: JSON.stringify({
                        user_id: userId,
                        name: recipientInput.value.trim(),
                        email: <?php echo json_encode($_SESSION['email'] ?? ''); ?>,
                        address: buildFullAddress(),
                        phone: localPhone,
                        paymentMethod: paymentMethod,
                        items: items,
                        subtotal: subtotal,
                        shippingFee: shippingFee,
                        branchId: assignedBranchId,
                        isGift: sendAsGift,
                        customerLat: deviceLat,   // real device GPS only (fraud signal), or null
                        customerLng: deviceLng,
                        // Where the flowers go (the recipient for a gift). The server checks
                        // it against the branch's delivery radius.
                        destinationLat: destinationLat,
                        destinationLng: destinationLng,
                        deviceHash: deviceHash,
                        notes: notesInput.value.trim(),
                        // {mode:'asap'} or {mode:'scheduled', date:'yyyy-MM-dd', slot:'08:00-10:00'}
                        // (same shape the app sends)
                        deliverySchedule: getDeliverySchedulePayload(),
                        ...(voucherCode ? { voucherCode: voucherCode } : {})
                    })
                });

                // Guard against a PHP error page (HTML) instead of JSON.
                let result = {};
                try { result = await response.json(); } catch (_) { result = {}; }

                // COD SESSION FIX — explicit 401 handling. Previously a 401
                // (expired token, or a session rejected by
                // bloom_verify_id_token) fell into the generic
                // "Transaction failed" toast, which did not tell the user
                // what to do. Now it produces a clear, actionable message
                // and sends them to login with the correct reason code, so
                // they can retry without losing the cart.
                if (response.status === 401) {
                    sessionStorage.setItem('bloom_shop_error', 'Your login expired. Please sign in again to complete your order — your cart is saved.');
                    window.location.href = '../index.php?error=session_expired';
                    return;
                }

                if (!result.success) {
                    if (result.code === 'COD_RESTRICTED') {
                        isCodRestricted = true;
                        updatePaymentAvailability();
                        showToast(result.message, 'error');
                        setButtonReady();
                        return;
                    }
                    if (result.code === 'OUT_OF_DELIVERY_AREA') {
                        outsideDeliveryArea = true;
                        outsideAreaMessage = result.message || "Sorry, we don't deliver to this address.";
                        deliveryReady = false;
                        renderOutsideArea();
                        renderCart();
                        showToast(outsideAreaMessage, 'error');
                        setButtonReady();
                        return;
                    }
                    if (result.code === 'INVALID_SCHEDULE') {
                        // The server re-checked the chosen window and refused it
                        // (e.g. it slipped inside the 3-hour lead): clear the
                        // window so the customer must pick a valid one again.
                        scheduleSlot = '';
                        renderDeliverySchedule();
                        document.getElementById('deliveryScheduleCard').scrollIntoView({ behavior: 'smooth', block: 'center' });
                        showToast(result.message || 'Please choose a valid delivery date and time.', 'error');
                        setButtonReady();
                        return;
                    }
                    if (result.code === 'INVALID_VOUCHER') {
                        // Used, expired or below its min spend: remove it so the total is right again.
                        if (window.BloomRewards) window.BloomRewards.clear();
                        showToast(result.message || 'That voucher cannot be used.', 'error');
                        setButtonReady();
                        return;
                    }
                    if (result.code === 'RESTRICTED') {
                        // Stay on checkout: lock every payment method and show
                        // the appeal link (restriction_appeal.js also hears this).
                        accountIsRestrictedCurrently = true;
                        updatePaymentAvailability();
                        if (window.BloomAppeal) window.BloomAppeal.showRestriction(result.message);
                        showToast(result.message || 'Your account is restricted.', 'error');
                        return;
                    }
                    if (result.code === 'BLOCKED') {
                        sessionStorage.setItem('bloom_shop_error', result.message);
                        window.location.href = 'shop.php';
                        return;
                    }
                    showToast(result.message || 'Transaction failed.', 'error');
                    setButtonReady();
                    return;
                }

                // The order exists on the server, so the cart has done its job.
                // Best-effort: a failed clear must never block the payment step.
                try {
                    await BloomCart.clear();
                } catch (clearError) {
                    console.warn('Order placed, but the cart could not be cleared:', clearError);
                }
                await autoSaveAddressAfterOrder();   // best-effort, never blocks the payment step

                if (window.bloomIsOnlinePayment(paymentMethod)) {
                    savePendingOnlineOrder({
                        orderId: result.orderId,
                        invoiceId: result.invoiceId || '',
                        method: paymentMethod,
                        total: typeof result.total === 'number' ? result.total : finalTotal
                    });
                    placeOrderBtn.disabled = false; // let startOnlinePaymentFor manage it
                    await startOnlinePaymentFor(result.orderId);
                } else {
                    window.location.href = '../track_order.php?id=' + result.orderId + '&success=true';
                }
            } catch (error) {
                showToast("Transaction Failed: " + error.message, 'error');
                setButtonReady();
            } finally {
                // COD SESSION FIX — release the re-entry guard once the request
                // is no longer in flight. Placed in `finally` so the guard is
                // cleared on success (where we navigate away) AND on failure
                // (where the user must be able to retry).
                submittingOrder = false;
            }
        }

        // =====================================================================
        // SAVED ADDRESSES (address book) - the web twin of the app's SavedAddressService
        // =====================================================================
        // SHARED CONTRACT: customers/{uid}/addresses/{addressId}. The fields, the 10-address
        // limit and "only ONE default" are the same as saved_address_service.dart and
        // isValidSavedAddress() in firestore.rules, so an address saved here shows up in
        // the app and the other way round.
        const ADDRESS_LIMIT = 10;
        let savedAddresses = [];
        let activeSavedAddressId = null;   // the saved address currently shown in the form
        let editingAddressId = null;       // set while the customer edits one
        let applyingSavedAddress = false;

        const openAddressBookBtn = document.getElementById('openAddressBookBtn');
        const addressCountBadge = document.getElementById('addressCountBadge');
        const addressBookModal = document.getElementById('addressBookModal');
        const addressBookList = document.getElementById('addressBookList');
        const saveAddressCheckbox = document.getElementById('saveAddressCheckbox');
        const saveAddressRow = document.getElementById('saveAddressRow');
        const saveAddressLabel = document.getElementById('saveAddressLabel');
        const editingAddressRow = document.getElementById('editingAddressRow');

        function addressCol() {
            const user = auth.currentUser;
            if (!user) throw new Error('Please sign in to save addresses.');
            return db.collection('customers').doc(user.uid).collection('addresses');
        }

        // Default address first, then the most recently changed (sorted here, so no index is needed).
        function sortAddresses(list) {
            return list.slice().sort((a, b) => {
                if (a.isDefault !== b.isDefault) return a.isDefault ? -1 : 1;
                return (b.updatedMs || 0) - (a.updatedMs || 0);
            });
        }

        function addressFromDoc(doc) {
            const d = doc.data() || {};
            const text = k => (typeof d[k] === 'string' ? d[k] : '');
            return {
                id: doc.id,
                fullName: text('fullName'), phone: text('phone'), address: text('address'),
                regionCode: text('regionCode') || null, regionName: text('regionName'),
                provinceCode: text('provinceCode') || null, provinceName: text('provinceName'),
                cityCode: text('cityCode') || null, cityName: text('cityName'),
                barangay: text('barangay'), street: text('street'), postalCode: text('postalCode'),
                destLat: typeof d.destLat === 'number' ? d.destLat : null,
                destLng: typeof d.destLng === 'number' ? d.destLng : null,
                isDefault: d.isDefault === true,
                updatedMs: d.updatedAt && typeof d.updatedAt.toMillis === 'function' ? d.updatedAt.toMillis() : 0
            };
        }

        async function fetchSavedAddresses() {
            const snap = await addressCol().get();
            return sortAddresses(snap.docs.map(addressFromDoc));
        }

        // Creates (no id) or updates (with id) one address. Keeps "only ONE default" true by
        // switching the other defaults off in the SAME batch.
        async function saveAddressDoc(addr, id = '', makeDefault = false) {
            const col = addressCol();
            const existing = await col.get();
            const isNew = !id;
            if (isNew && existing.size >= ADDRESS_LIMIT) {
                throw new Error('Your address book is full (' + ADDRESS_LIMIT + ' addresses). Delete one to save a new address.');
            }
            const becomesDefault = makeDefault || existing.empty || addr.isDefault === true;
            const ref = isNew ? col.doc() : col.doc(id);
            const stamp = firebase.firestore.FieldValue.serverTimestamp();
            const batch = db.batch();

            if (becomesDefault) {
                existing.docs.forEach(other => {
                    if (other.id !== ref.id && other.data().isDefault === true) {
                        batch.update(other.ref, { isDefault: false, updatedAt: stamp });
                    }
                });
            }
            // Only the keys firestore.rules allows (hasOnly); createdAt only for a new address.
            const data = {
                fullName: addr.fullName, phone: addr.phone, address: addr.address,
                regionCode: addr.regionCode, regionName: addr.regionName,
                provinceCode: addr.provinceCode, provinceName: addr.provinceName,
                cityCode: addr.cityCode, cityName: addr.cityName,
                barangay: addr.barangay, street: addr.street, postalCode: addr.postalCode || '',
                destLat: addr.destLat, destLng: addr.destLng,
                isDefault: becomesDefault, updatedAt: stamp
            };
            if (isNew) batch.set(ref, Object.assign({}, data, { createdAt: stamp }));
            else batch.set(ref, data, { merge: true });
            await batch.commit();
            return ref.id;
        }

        async function setDefaultAddress(id) {
            const col = addressCol();
            const all = await col.get();
            const stamp = firebase.firestore.FieldValue.serverTimestamp();
            const batch = db.batch();
            all.docs.forEach(doc => {
                const shouldBe = doc.id === id;
                if ((doc.data().isDefault === true) !== shouldBe) batch.update(doc.ref, { isDefault: shouldBe, updatedAt: stamp });
            });
            await batch.commit();
        }

        // If the deleted one was the default and others remain, the newest becomes the default.
        async function deleteAddressDoc(id) {
            const col = addressCol();
            const all = sortAddresses((await col.get()).docs.map(addressFromDoc));
            const target = all.find(a => a.id === id);
            if (!target) return;
            const batch = db.batch();
            batch.delete(col.doc(id));
            if (target.isDefault) {
                const next = all.find(a => a.id !== id);
                if (next) batch.update(col.doc(next.id), { isDefault: true, updatedAt: firebase.firestore.FieldValue.serverTimestamp() });
            }
            await batch.commit();
        }

        async function refreshSavedAddresses() {
            try {
                savedAddresses = await fetchSavedAddresses();
                if (!savedAddresses.some(a => a.id === activeSavedAddressId)) activeSavedAddressId = null;
                if (!savedAddresses.some(a => a.id === editingAddressId)) editingAddressId = null;
            } catch (error) {
                console.warn('Could not refresh saved addresses:', error);
            }
            updateAddressUi();
        }

        function updateAddressUi() {
            addressCountBadge.textContent = savedAddresses.length;
            addressCountBadge.classList.toggle('hidden', savedAddresses.length === 0);
            const editing = editingAddressId !== null;
            editingAddressRow.classList.toggle('hidden', !editing);
            saveAddressRow.classList.toggle('hidden', editing);
            const full = savedAddresses.length >= ADDRESS_LIMIT;
            saveAddressCheckbox.disabled = full;
            if (full) saveAddressCheckbox.checked = false;
            saveAddressLabel.textContent = full
                ? 'Address book is full (' + ADDRESS_LIMIT + '). Delete one to save a new address.'
                : 'Save this address for next time';
        }

        // ---- reading the form ------------------------------------------------
        function buildAddressFromForm(isDefault = false) {
            const name = recipientInput.value.trim();
            const phone = toLocalPhMobile(phoneInput.value);
            const street = streetInput.value.trim();
            const full = buildFullAddress();
            if (!name) return { error: 'Enter the recipient name first.' };
            if (!phone) return { error: 'Enter a valid phone number first.' };
            if (!selectedRegion || !selectedCity || !selectedBarangayName) return { error: 'Choose Region, City/Municipality and Barangay first.' };
            if (!isMetroManila && !(selectedProvince && selectedProvince.code)) return { error: 'Choose a Province first.' };
            if (!street) return { error: 'Enter the street / building / house number first.' };
            if (full.length < 10) return { error: 'The address is too short to save.' };
            return {
                address: {
                    fullName: name.slice(0, 100), phone: phone, address: full.slice(0, 400),
                    regionCode: selectedRegion.code, regionName: String(selectedRegion.name || '').slice(0, 100),
                    provinceCode: isMetroManila ? null : selectedProvince.code,
                    provinceName: String((selectedProvince && selectedProvince.name) || '').slice(0, 100),
                    cityCode: selectedCity.code, cityName: String(selectedCity.name || '').slice(0, 100),
                    barangay: selectedBarangayName.slice(0, 100), street: street.slice(0, 200),
                    postalCode: '',
                    // the map point the delivery fee was calculated from
                    destLat: typeof destinationLat === 'number' ? destinationLat : null,
                    destLng: typeof destinationLng === 'number' ? destinationLng : null,
                    isDefault: isDefault
                }
            };
        }

        // ---- filling the form from a saved address ------------------------------
        // Same steps as if the customer had typed it: recipient, phone, then Region -> Province ->
        // City -> Barangay (each choice loads the next list), street, and finally the delivery fee.
        function findByCodeOrName(list, code, name) {
            if (code) {
                const byCode = list.find(i => i.code === code);
                if (byCode) return byCode;
            }
            const target = lc(name);
            if (!target) return null;
            return list.find(i => lc(i.name) === target)
                || list.find(i => normalizeCityName(i.name) === normalizeCityName(name))
                || null;
        }

        async function applySavedAddress(a) {
            applyingSavedAddress = true;
            openAddressBookBtn.disabled = true;
            try {
                recipientInput.value = a.fullName;
                phoneInput.value = a.phone;
                validatePhoneField();
                streetInput.value = a.street;          // setting .value by code does not trigger the street search
                clearTimeout(streetDebounce);
                streetSearchId++;
                renderStreetSuggestions([]);

                const regions = await fetchRegions();
                const region = findByCodeOrName(regions, a.regionCode, a.regionName);
                if (!region) {
                    showToast('We could not match the saved region. Please choose Region, Province, City and Barangay again.');
                    return;
                }
                setRegion(region);

                let province = null;
                if (!isMetroManila) {
                    const provinces = await fetchProvinces(region.code);
                    province = findByCodeOrName(provinces, a.provinceCode, a.provinceName);
                    if (province) setProvince(province);
                }

                let city = null;
                if (isMetroManila || province) {
                    const cities = await fetchCitiesForSelection();
                    city = findByCodeOrName(cities, a.cityCode, a.cityName);
                }

                let barangay = null;
                if (city) {
                    setCity(city, { recalculateFee: false });   // the fee is calculated ONCE below
                    const barangays = await fetchBarangays(city.code);
                    barangay = barangays.find(b => normalizeBarangayName(b.name) === normalizeBarangayName(a.barangay)) || null;
                    if (barangay) setBarangay(barangay.name);
                }

                activeSavedAddressId = a.id;

                // Delivery fee: reuse the saved map point; without one the city centre is used.
                if (a.destLat !== null && a.destLng !== null) {
                    if (sendAsGift) {
                        recipientConfirmed = true;
                        recipientConfirmedBadge.classList.remove('hidden');
                    }
                    await calculateDeliveryFeeForDestination(a.destLat, a.destLng);
                } else if (!sendAsGift && city) {
                    await calculateDeliveryFeeFromGps();
                }

                const missing = [];
                if (!isMetroManila && !province) missing.push('Province');
                if (!city) missing.push('City/Municipality');
                if (!barangay) missing.push('Barangay');
                if (missing.length) showToast('Address loaded, but please choose ' + missing.join(' and ') + ' again.');
            } catch (error) {
                console.warn('Applying the saved address failed:', error);
                showToast('Could not load that address: ' + (error.message || error), 'error');
            } finally {
                applyingSavedAddress = false;
                openAddressBookBtn.disabled = false;
                updateAddressUi();
            }
        }

        // "Add new address": empties the location part of the form (name and phone stay).
        function resetAddressForm() {
            clearTimeout(streetDebounce);
            streetSearchId++;
            streetInput.value = '';
            renderStreetSuggestions([]);
            selectedRegion = null;
            selectedProvince = null;
            selectedCity = null;
            selectedBarangayName = '';
            isMetroManila = false;
            updateLocationDisplay();
            clearDeliveryEstimate();
            activeSavedAddressId = null;
            editingAddressId = null;
            saveAddressCheckbox.checked = savedAddresses.length < ADDRESS_LIMIT;
            updateAddressUi();
        }

        // ---- the popup -----------------------------------------------------------
        function renderAddressBook() {
            if (savedAddresses.length === 0) {
                addressBookList.innerHTML = '<p class="text-center text-xs text-gray-400 italic py-10">No saved addresses yet. Tick "Save this address for next time" when you order, and it will show up here (and in the app).</p>';
                return;
            }
            addressBookList.innerHTML = savedAddresses.map(a => `
                <div class="addr-card ${a.id === activeSavedAddressId ? 'active' : ''}">
                    <div class="addr-name">${escapeHtml(a.fullName)}${a.isDefault ? '<span class="addr-badge">Default</span>' : ''}</div>
                    <div class="addr-text">${escapeHtml(a.phone)}<br>${escapeHtml(a.address)}</div>
                    <div class="addr-actions" data-id="${escapeHtml(a.id)}">
                        <button type="button" class="primary" data-act="use">Use</button>
                        <button type="button" data-act="edit">Edit</button>
                        ${a.isDefault ? '' : '<button type="button" data-act="default">Set as default</button>'}
                        <button type="button" class="danger" data-act="delete">Delete</button>
                    </div>
                </div>`).join('');
        }

        function openAddressBook() {
            renderAddressBook();
            addressBookModal.classList.remove('hidden');
        }
        function closeAddressBook() { addressBookModal.classList.add('hidden'); }

        openAddressBookBtn.addEventListener('click', async () => {
            await refreshSavedAddresses();
            openAddressBook();
        });
        document.getElementById('closeAddressBookBtn').addEventListener('click', closeAddressBook);
        addressBookModal.addEventListener('click', e => { if (e.target === addressBookModal) closeAddressBook(); });
        document.getElementById('addNewAddressBtn').addEventListener('click', () => {
            closeAddressBook();
            resetAddressForm();
        });

        addressBookList.addEventListener('click', async (event) => {
            const btn = event.target.closest('button[data-act]');
            if (!btn) return;
            const id = btn.closest('.addr-actions').dataset.id;
            const address = savedAddresses.find(a => a.id === id);
            if (!address) return;
            const act = btn.dataset.act;

            try {
                if (act === 'use') {
                    closeAddressBook();
                    editingAddressId = null;
                    await applySavedAddress(address);
                } else if (act === 'edit') {
                    closeAddressBook();
                    await applySavedAddress(address);
                    editingAddressId = address.id;
                    updateAddressUi();
                    showToast('Change what you need, then press "Update saved address".');
                } else if (act === 'default') {
                    await setDefaultAddress(id);
                    await refreshSavedAddresses();
                    renderAddressBook();
                } else if (act === 'delete') {
                    // two taps: the first one asks "Sure?", so a stray click never deletes
                    if (btn.dataset.sure !== '1') {
                        btn.dataset.sure = '1';
                        btn.textContent = 'Sure? Tap again';
                        setTimeout(() => { if (btn.isConnected) { btn.dataset.sure = ''; btn.textContent = 'Delete'; } }, 3000);
                        return;
                    }
                    await deleteAddressDoc(id);
                    await refreshSavedAddresses();
                    renderAddressBook();
                }
            } catch (error) {
                showToast(error.message || 'Something went wrong with your address book.', 'error');
            }
        });

        document.getElementById('cancelEditAddressBtn').addEventListener('click', () => {
            editingAddressId = null;
            updateAddressUi();
        });

        // "Update saved address" button (only visible while editing one).
        document.getElementById('updateSavedAddressBtn').addEventListener('click', async () => {
            if (!editingAddressId) return;
            const wasDefault = savedAddresses.some(a => a.id === editingAddressId && a.isDefault);
            const built = buildAddressFromForm(wasDefault);
            if (!built.address) { showToast(built.error, 'error'); return; }
            try {
                const id = await saveAddressDoc(built.address, editingAddressId);
                editingAddressId = null;
                activeSavedAddressId = id;
                await refreshSavedAddresses();
                showToast('Saved address updated.', 'success');
            } catch (error) {
                showToast(error.message || 'Could not update the address.', 'error');
            }
        });

        // Loads the book when the page opens and fills the form with the DEFAULT address,
        // unless the customer has already started typing one.
        async function loadAddressBook() {
            const user = await authReady;
            if (!user) return;
            try {
                savedAddresses = await fetchSavedAddresses();
            } catch (error) {
                console.warn('Could not load the address book:', error);
                return;
            }
            if (savedAddresses.length === 0) saveAddressCheckbox.checked = true;   // first address: tick "save it"
            updateAddressUi();
            if (savedAddresses.length === 0) return;
            if (selectedRegion || streetInput.value.trim()) return;                // never overwrite typing
            await applySavedAddress(savedAddresses.find(a => a.isDefault) || savedAddresses[0]);
        }

        // Runs right after an order is accepted: if "Save this address" is ticked, store it.
        // It NEVER blocks or fails the order - the order already exists, so a problem is only logged.
        async function autoSaveAddressAfterOrder() {
            if (!saveAddressCheckbox.checked || editingAddressId) return;
            try {
                const built = buildAddressFromForm();
                if (!built.address) return;
                const clean = s => String(s || '').toLowerCase().replace(/[^a-z0-9]/g, '');
                if (savedAddresses.some(s => clean(s.address) === clean(built.address.address) && s.phone === built.address.phone)) return;
                if (savedAddresses.length >= ADDRESS_LIMIT) return;
                await saveAddressDoc(built.address);
            } catch (error) {
                console.warn('Auto-save of the address failed (the order is unaffected):', error);
            }
        }

        // =====================================================================
        // DISTANCE HELPERS
        // =====================================================================
        function calculateDistance(lat1, lon1, lat2, lon2) {
            const R = 6371;
            const dLat = deg2rad(lat2 - lat1);
            const dLon = deg2rad(lon2 - lon1);
            const a = Math.sin(dLat / 2) * Math.sin(dLat / 2) + Math.cos(deg2rad(lat1)) * Math.cos(deg2rad(lat2)) * Math.sin(dLon / 2) * Math.sin(dLon / 2);
            return 2 * R * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
        }
        function deg2rad(deg) { return deg * (Math.PI / 180); }

        // Road distance in km. Google Routes first; if Google has no key, is already
        // known to be down, or fails, we use OpenStreetMap's OSRM server instead.
        // Returns null only when both fail (the caller then uses its estimate).
        // Delivery distance comes from OpenStreetMap only (Google's road distance was not
        // accurate enough). Set to true to use Google Routes first again.
        const USE_GOOGLE_ROUTES = false;
        async function getRealRoadDistance(originLat, originLng, destLat, destLng) {
            if (USE_GOOGLE_ROUTES && GOOGLE_MAPS_KEY && !googleDown) {
                try {
                    const response = await fetchWithTimeout('https://routes.googleapis.com/directions/v2:computeRoutes', 8000, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-Goog-Api-Key': GOOGLE_MAPS_KEY,
                            'X-Goog-FieldMask': 'routes.distanceMeters,routes.duration'
                        },
                        body: JSON.stringify({
                            "origin": { "location": { "latLng": { "latitude": originLat, "longitude": originLng } } },
                            "destination": { "location": { "latLng": { "latitude": destLat, "longitude": destLng } } },
                            "travelMode": "DRIVE",
                            "routingPreference": "TRAFFIC_AWARE"
                        })
                    });
                    const data = await response.json();
                    if (data.routes && data.routes.length > 0) return data.routes[0].distanceMeters / 1000;
                } catch (err) { /* fall through to OpenStreetMap */ }
                googleDown = true; // Google failed once: stop using it for routes and map tiles
            }
            return getOsmRoadDistance(originLat, originLng, destLat, destLng);
        }

        // OpenStreetMap road distance (public OSRM server, no key needed). Note: lng,lat order.
        async function getOsmRoadDistance(originLat, originLng, destLat, destLng) {
            try {
                const url = 'https://router.project-osrm.org/route/v1/driving/'
                    + originLng + ',' + originLat + ';' + destLng + ',' + destLat + '?overview=false';
                const response = await fetchWithTimeout(url, 10000);
                const data = await response.json();
                if (data.code === 'Ok' && data.routes && data.routes.length > 0) return data.routes[0].distance / 1000;
                return null;
            } catch (err) { return null; }
        }

        // =====================================================================
        // START-UP
        // =====================================================================
        renderCart();          // first paint: "Loading your cart..."
        initDeliverySchedule(); // Delivery Date & Time card + summary row
        loadStoreHours();      // swap in the shop's real open/close time (Sales Anomalies)
        loadDeliveryFeeRules(); // price per km / minimum / maximum (Labor & Delivery Fee page)
        renderRouteMap();      // placeholder until a route exists
        updatePaymentHint();
        refreshPlaceOrderLabel();
        fetchRegions().catch(() => {}); // warm the cache so the popup opens instantly
        startCartSync();

        // Rewards Catalog: redraws the totals whenever the chosen voucher changes.
        if (window.BloomRewards) {
            window.BloomRewards.init({
                db: db,
                ready: authReady,
                onChange: renderCart,
                toast: showToast,
                blockedReason: () => accountIsRestrictedCurrently
                    ? 'Your account is restricted, so rewards are paused.'
                    : (pendingOnlineOrder ? 'Finish or discard your unpaid order first.' : '')
            });
        }
        loadAddressBook();
        // COD SESSION FIX — wrapped so a failure while checking a pending
        // order can never block the page from finishing its boot (the previous
        // version silently ignored this, but an uncaught promise rejection in
        // a top-level script is exactly the kind of thing that "feels like a
        // session problem" to the user — blank fields, dead buttons, no clear
        // error). Failures here are non-fatal: they just mean there was no
        // pending order to offer to resume.
        restorePendingOnlineOrder().catch(err => {
            console.warn('restorePendingOnlineOrder() failed (non-fatal):', err);
        });
    }
</script>
</body>
</html>