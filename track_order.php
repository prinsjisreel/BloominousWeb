<?php
/**
 * BLOOMINOUS - Order Tracking (Firebase Spoke)
 *
 * Same look as the rest of the ordering pages (templates/my_orders.php): the white BLOOM
 * nav, cream background, orange accent, white rounded cards. The timeline follows the
 * order live (one Firestore listener) and the yellow/orange line fills DOWNWARDS as the
 * order moves to the next step - same behaviour as the app's Track Order screen.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Security check (same rule as templates/my_orders.php)
$user_id = $_SESSION['customer_id'] ?? $_SESSION['user_id'] ?? $_SESSION['admin_id'] ?? null;
if (!$user_id) {
    header("Location: index.php");
    exit();
}

if (!isset($_GET['id'])) {
    header("Location: templates/my_orders.php");
    exit();
}

$order_id = $_GET['id'];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Track Order | Bloominous</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">

    <!-- Firebase SDK -->
    <script src="https://www.gstatic.com/firebasejs/10.8.0/firebase-app-compat.js"></script>
    <script src="https://www.gstatic.com/firebasejs/10.8.0/firebase-auth-compat.js"></script>
    <script src="https://www.gstatic.com/firebasejs/10.8.0/firebase-firestore-compat.js"></script>

    <style>
        :root {
            --accent: #f97316;        /* BLOOM orange (same as My Orders) */
            --accent-dark: #ea580c;
            --teal: #14b8a6;
            --text-main: #1f2937;
            --text-muted: #9ca3af;
            --border: #f1ede4;
            --soft: #fcf9f2;
            --track: #e5e7eb;
        }
        body { font-family: 'Poppins', sans-serif; background-color: var(--soft); color: var(--text-main); margin: 0; }
        .track-container { max-width: 760px; margin: 0 auto; padding: 32px 20px 60px; }

        /* Page title row */
        .track-back { width: 44px; height: 44px; background: #fff; border-radius: 12px; display: flex; align-items: center; justify-content: center; color: var(--text-muted); box-shadow: 0 4px 16px rgba(0,0,0,0.04); transition: color .2s; flex-shrink: 0; }
        .track-back:hover { color: var(--accent); }

        /* Cards (same family as .order-card on My Orders) */
        .card { background: #fff; border-radius: 16px; box-shadow: 0 4px 16px rgba(0,0,0,0.03); margin-bottom: 16px; overflow: hidden; }
        .card-head { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 18px 24px 14px; border-bottom: 1px solid #f3f4f6; flex-wrap: wrap; }
        .card-body { padding: 20px 24px; }
        .tag { background: var(--accent); color: #fff; font-size: 0.6rem; font-weight: 800; padding: 3px 7px; border-radius: 4px; text-transform: uppercase; letter-spacing: 0.05em; }
        .label { font-size: 0.65rem; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.12em; }
        .status-badge { display: inline-block; padding: 6px 14px; border-radius: 9999px; font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; background: #fff7ed; color: var(--accent); border: 1px solid #fed7aa; }
        .status-badge.done { background: #f0fdfa; color: var(--teal); border-color: #99f6e4; }
        .status-badge.cancelled { background: #f3f4f6; color: #6b7280; border-color: #e5e7eb; }

        .info-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
        .info-box { background: #fffdf8; border: 1px solid #f3e8d6; border-radius: 12px; padding: 14px 16px; }
        .info-box p.value { margin: 6px 0 0; font-size: 0.88rem; font-weight: 500; line-height: 1.5; word-break: break-word; }
        .info-box .total { color: var(--accent); font-size: 1.5rem; font-weight: 600; }

        .eta-box { display: flex; gap: 12px; align-items: center; background: #fff7ed; border: 1px solid #fed7aa; border-radius: 12px; padding: 12px 16px; margin-top: 14px; }
        .eta-box i { color: var(--accent); font-size: 1.2rem; }

        .item-row { display: flex; gap: 12px; align-items: center; padding: 10px 0; border-bottom: 1px solid #f9fafb; }
        .item-row:last-child { border-bottom: none; }
        .item-row img { width: 52px; height: 52px; border-radius: 10px; object-fit: cover; background: #f3f4f6; border: 1px solid #f3f4f6; flex-shrink: 0; }

        /* ============ TIMELINE ============ */
        .timeline { position: relative; }
        .tl-step { position: relative; display: flex; gap: 16px; }
        .tl-rail { width: 24px; display: flex; flex-direction: column; align-items: center; flex-shrink: 0; }
        .tl-dot { width: 18px; height: 18px; border-radius: 50%; border: 3px solid var(--track); background: #fff; margin-top: 3px; transition: background .4s, border-color .4s, box-shadow .4s; z-index: 1; }
        .tl-step.active .tl-dot { border-color: var(--accent); background: var(--accent); box-shadow: 0 0 0 6px rgba(249,115,22,0.15); }
        /* The line to the next step: a grey track with an orange fill that grows DOWNWARDS. */
        .tl-line { position: relative; width: 3px; flex: 1; background: var(--track); border-radius: 3px; margin: 2px 0; }
        .tl-line .fill { position: absolute; left: 0; top: 0; width: 100%; height: 0; background: var(--accent); border-radius: 3px; transition: height .7s ease-in-out; }
        .tl-step.filled .tl-line .fill { height: 100%; }
        .tl-content { padding-bottom: 26px; }
        .tl-step:last-child .tl-content { padding-bottom: 0; }
        .tl-content h4 { margin: 0 0 4px; font-size: 0.92rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--text-main); transition: color .4s; }
        .tl-step.active .tl-content h4 { color: var(--accent); }
        .tl-content p { margin: 0; font-size: 0.82rem; color: #6b7280; line-height: 1.55; }
        .tl-date { margin-top: 6px; font-size: 0.68rem; color: var(--text-muted); font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; }
        .tl-eta { margin-top: 6px; font-size: 0.78rem; font-weight: 600; color: var(--text-main); }

        .state-msg { text-align: center; padding: 40px 20px; color: #6b7280; font-weight: 600; font-size: 0.9rem; }

        @media (max-width: 560px) {
            .track-container { padding: 20px 14px 40px; }
            .info-grid { grid-template-columns: 1fr; }
            .card-head, .card-body { padding-left: 16px; padding-right: 16px; }
        }
    </style>
    <!-- Responsive layer for phones/tablets (customer pages) -->
    <link rel="stylesheet" href="assets/css/bloom-responsive-customer.css?v=<?php echo @filemtime(__DIR__ . '/assets/css/bloom-responsive-customer.css') ?: 1; ?>">
</head>
<body>

<!-- Same white nav as shop.php / my_orders.php -->
<nav id="shopNav" class="bg-white py-4 shadow-sm sticky top-0 z-50">
    <div class="shop-nav-inner max-w-7xl mx-auto px-4 flex justify-between items-center">
        <a href="templates/landing_page.php" class="flex items-center gap-2">
            <img src="assets/images/asset.jpg" alt="BLOOM" class="h-8 object-contain">
            <h1 class="text-xl font-black italic tracking-tighter text-orange-500">BLOOM</h1>
        </a>
        <div class="flex items-center gap-6">
            <a href="templates/shop.php" class="text-gray-400 font-bold text-xs uppercase tracking-widest hover:text-orange-500">Shop</a>
            <a href="templates/my_orders.php" class="text-orange-500 font-bold text-xs uppercase tracking-widest">My Orders</a>
            <a href="logout.php" class="text-red-400 font-bold text-xs uppercase tracking-widest">Logout</a>
        </div>
    </div>
</nav>

<div class="track-container">
    <div class="flex items-center gap-4 mb-6">
        <a href="templates/my_orders.php" class="track-back" aria-label="Back to My Orders"><i class="fa-solid fa-arrow-left"></i></a>
        <div>
            <h1 class="text-2xl font-extrabold text-gray-800 leading-tight">Track Order</h1>
            <p class="label" style="margin:2px 0 0;">Order <span id="displayOrderId">...</span></p>
        </div>
    </div>

    <!-- Who / status -->
    <div class="card">
        <div class="card-head">
            <div class="flex items-center gap-2">
                <span class="tag">Order</span>
                <span class="text-sm font-bold" id="customerName">Loading...</span>
            </div>
            <span id="currentStatus" class="status-badge">Loading...</span>
        </div>
        <div class="card-body">
            <div class="info-grid">
                <div class="info-box">
                    <p class="label" style="margin:0;">Delivery Address</p>
                    <p class="value" id="deliveryAddress">Loading address...</p>
                </div>
                <div class="info-box">
                    <p class="label" style="margin:0;">Order Total</p>
                    <p class="value total" id="orderTotal">₱0.00</p>
                </div>
            </div>
            <div id="trackingNoRow" class="info-box" style="margin-top:14px; display:none;">
                <p class="label" style="margin:0;">Tracking No.</p>
                <p class="value" id="trackingNo"></p>
            </div>
            <div id="etaBox" class="eta-box" style="display:none;">
                <i class="fa-solid fa-truck-fast"></i>
                <div>
                    <p class="label" style="margin:0;">Your chosen delivery</p>
                    <p class="text-sm font-semibold" style="margin:2px 0 0;" id="etaText"></p>
                </div>
            </div>
        </div>
    </div>

    <!-- Timeline -->
    <div class="card">
        <div class="card-head"><span class="text-sm font-bold">Order Progress</span></div>
        <div class="card-body">
            <div class="timeline" id="timeline">
                <div class="state-msg"><i class="fa-solid fa-spinner fa-spin text-orange-400 text-2xl"></i></div>
            </div>
        </div>
    </div>

    <!-- Items -->
    <div class="card" id="itemsCard" style="display:none;">
        <div class="card-head"><span class="text-sm font-bold">Items</span></div>
        <div class="card-body" id="itemsList"></div>
    </div>
</div>

<script>
    <?php
        $configPath = __DIR__ . '/firebase-applet-config.json';
        if (file_exists($configPath)) {
            $firebaseConfigJson = file_get_contents($configPath);
            echo "const firebaseConfig = " . $firebaseConfigJson . ";";
        } else {
            echo "const firebaseConfig = {};";
        }
    ?>

    // Order flow (same words as the shop's Order Management page and the app):
    // pending -> processing -> prepared -> in transit -> confirmed (delivered).
    const RANK = {
        'pending': 0, 'paid': 0,
        'processing': 1,
        'prepared': 2,
        'in transit': 3, 'in_transit': 3, 'shipped': 3, 'out_for_delivery': 3, 'out for delivery': 3,
        'confirmed': 4, 'delivered': 4, 'completed': 4
    };
    const LABELS = ['Order Placed', 'Preparing', 'Prepared', 'In Transit', 'Delivered'];
    const STEP_TEXT = [
        'Your order has been received and is being processed by our florists.',
        'Our expert florists are hand-crafting your unique arrangement.',
        'Your order is ready and waiting to be handed to a rider.',
        'Your flowers are on the way to the delivery address.',
        'The order has been successfully delivered. Enjoy your blooms!'
    ];

    const $ = id => document.getElementById(id);
    function esc(v) { return String(v == null ? '' : v).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }

    function toDate(v) {
        if (!v) return null;
        if (typeof v.toDate === 'function') return v.toDate();
        const d = new Date(v);
        return isNaN(d) ? null : d;
    }

    // The delivery time the customer chose at checkout (same wording as the app).
    function scheduleText(sc) {
        if (!sc || typeof sc !== 'object') return '';
        if (sc.mode !== 'scheduled') {
            const m = /^([01]\d|2[0-3]):([0-5]\d)$/.exec(sc.time || '');
            if (!m) return 'As soon as possible';
            const h = parseInt(m[1], 10);
            return 'As soon as possible, by ' + ((h % 12) || 12) + ':' + m[2] + ' ' + (h < 12 ? 'AM' : 'PM');
        }
        const d = new Date((sc.date || '') + 'T00:00:00');
        if (isNaN(d)) return 'Scheduled';
        const day = d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });
        const one = t => { const [hh, mm] = t.split(':').map(Number); return ((hh % 12) || 12) + ':' + String(mm).padStart(2, '0') + ' ' + (hh < 12 ? 'AM' : 'PM'); };
        const parts = (sc.slot || '').split('-');
        return parts.length === 2 ? day + ', ' + one(parts[0]) + ' – ' + one(parts[1]) : day;
    }

    function showProblem(message) {
        $('customerName').innerText = '—';
        $('currentStatus').className = 'status-badge cancelled';
        $('currentStatus').innerText = 'Unavailable';
        $('deliveryAddress').innerText = message;
        $('timeline').innerHTML = '<div class="state-msg">' + esc(message) + '</div>';
        timelineBuilt = false;
    }

    // The timeline is built ONCE; later updates only flip CSS classes, so the browser can
    // animate the orange line filling downwards instead of redrawing the whole list.
    let timelineBuilt = false;
    function buildTimeline() {
        $('timeline').innerHTML = LABELS.map((label, i) => `
            <div class="tl-step" id="tl-${i}">
                <div class="tl-rail">
                    <div class="tl-dot"></div>
                    ${i < LABELS.length - 1 ? '<div class="tl-line"><div class="fill"></div></div>' : ''}
                </div>
                <div class="tl-content">
                    <h4>${label}</h4>
                    <p>${STEP_TEXT[i]}</p>
                    <div class="tl-date" id="tl-date-${i}" style="display:none;"></div>
                </div>
            </div>`).join('');
        timelineBuilt = true;
    }

    if (firebaseConfig.apiKey) {
        firebase.initializeApp(firebaseConfig);
        const db = firebase.firestore();
        const orderId = <?php echo json_encode((string) $order_id); ?>;
        $('displayOrderId').innerText = '#' + orderId.substring(0, 8).toUpperCase();

        // The database only answers SIGNED-IN customers (Firestore rules), so wait until
        // Firebase has restored the login before asking for the order.
        firebase.auth().onAuthStateChanged(user => {
            if (!user) {
                window.location.href = 'index.php';
                return;
            }

            db.collection('orders').doc(orderId).onSnapshot(doc => {
                if (!doc.exists) {
                    showProblem('We could not find this order.');
                    return;
                }

                const o = doc.data();
                $('customerName').innerText = o.customer_name || o.customerName || 'Valued Customer';
                $('deliveryAddress').innerText = o.address || o.deliveryAddress || 'No address provided';
                $('orderTotal').innerText = '₱' + parseFloat(o.total_price || 0).toLocaleString(undefined, {minimumFractionDigits: 2});

                const status = String(o.status || 'pending').toLowerCase().trim();
                const cancelled = status === 'cancelled';
                const rank = RANK[status] !== undefined ? RANK[status] : 0;

                const badge = $('currentStatus');
                badge.innerText = cancelled ? 'Cancelled' : LABELS[rank];
                badge.className = 'status-badge' + (cancelled ? ' cancelled' : (rank === 4 ? ' done' : ''));

                if (o.trackingNumber) {
                    $('trackingNo').innerText = o.trackingNumber;
                    $('trackingNoRow').style.display = '';
                } else {
                    $('trackingNoRow').style.display = 'none';
                }

                const sched = scheduleText(o.deliverySchedule);
                $('etaText').innerText = sched;
                $('etaBox').style.display = (sched && !cancelled) ? '' : 'none';

                // Items
                const items = Array.isArray(o.items) ? o.items : [];
                $('itemsCard').style.display = items.length ? '' : 'none';
                $('itemsList').innerHTML = items.map(i => {
                    const img = i.image || i.imageUrl || '';
                    const qty = Number(i.qty || i.quantity || 1);
                    const price = Number(i.price || 0) * qty;
                    return `<div class="item-row">
                        ${img ? `<img src="${esc(img)}" alt="">` : '<div style="width:52px;height:52px;border-radius:10px;background:#f3f4f6;flex-shrink:0;"></div>'}
                        <div style="flex:1;min-width:0;">
                            <div class="text-sm font-medium" style="word-break:break-word;">${esc(i.name || 'Item')}</div>
                            <div class="text-xs text-gray-400">x${qty}</div>
                        </div>
                        <div class="text-sm font-semibold" style="color:var(--accent);">₱${price.toLocaleString(undefined,{minimumFractionDigits:2})}</div>
                    </div>`;
                }).join('');

                if (cancelled) {
                    $('timeline').innerHTML = '<div class="state-msg">This order was cancelled.</div>';
                    timelineBuilt = false;
                    return;
                }

                if (!timelineBuilt) buildTimeline();

                const placed = toDate(o.createdAt) || toDate(o.timestamp);
                LABELS.forEach((_, i) => {
                    const step = $('tl-' + i);
                    step.classList.toggle('active', rank >= i);
                    // The line under a step fills only once the order has moved on to the NEXT step.
                    step.classList.toggle('filled', rank > i);
                });
                const d0 = $('tl-date-0');
                if (placed) {
                    d0.innerText = placed.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' });
                    d0.style.display = '';
                }
            }, error => {
                console.error('Error tracking order:', error);
                showProblem(error && error.code === 'permission-denied'
                    ? 'This order is not available for your account.'
                    : 'We could not load this order. Please try again.');
            });
        });
    } else {
        showProblem('The page is not configured correctly.');
    }
</script>

</body>
</html>
