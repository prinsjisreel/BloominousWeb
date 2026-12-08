<?php
/**
 * BLOOMINOUS - Server-side Order Submission
 *
 * Replaces the client-side db.collection('orders').add(...) call in
 * templates/checkout.php. All fraud CHECKS and all PRICING run here,
 * against the server's own view of Firestore, so a modified browser or
 * app can't skip them or change what gets charged.
 *
 * The browser can't write straight to `orders`/`customers` fraud fields —
 * see firestore.rules, which denies client `orders` create entirely and
 * denies client writes to the fraud fields on `customers`.
 *
 * --- SHARED WEB + APP CONTRACT ---
 * templates/checkout.php (web) and delivery_details_page.dart /
 * order_submission_service.dart (app) both POST here. Section 3a keeps the
 * two platforms consistent: one payment-method vocabulary ('gcash' | 'maya'
 * | 'cod'), no COD on gift orders, and an optional plain-text `notes` field.
 * Response codes: RESTRICTED, BLOCKED, EMAIL_UNREACHABLE, RATE_LIMITED,
 * plus the pricing codes from includes/order_pricing.php (EMPTY_CART,
 * INVALID_ITEM, INVALID_QUANTITY, TOO_MANY_ITEMS, QUANTITY_LIMIT,
 * PRODUCT_UNAVAILABLE, OUT_OF_STOCK) and INVALID_FEE.
 *
 * --- SERVER-SIDE PRICING (section 3b) ---
 * Client-sent item prices, names and `subtotal` are NOT trusted. Every
 * line is priced from its inventory document (includes/order_pricing.php).
 * The client's `subtotal` is only compared against the real one: if it
 * claimed LESS, that's recorded as a Payment Fraud activity.
 *
 * --- RATE LIMITING (prevention) ---
 * Sections 0 and 1b cap how often orders can be ATTEMPTED, before any
 * paid API call, Firestore query, or invoice number is used:
 *   - per IP address: generous, because mobile carriers put many real
 *     customers behind one shared IP; stops raw request floods cheaply.
 *   - per account (verified uid): the real limit; can't be faked, since
 *     the uid comes from a signed Firebase ID token.
 * This PREVENTS floods; the velocity check in section 4 DETECTS and
 * records unusual-but-allowed repeat orders for admin review.
 *
 * --- SPENDING CHECKS (sections 4b and 4c) ---
 * Before the order is scored, its total is compared with what is "usual":
 *   4b. Rule 13 - returning customers (3+ orders in the last 60 days):
 *       flagged when the total is above their own usual range, i.e. their
 *       60-day average + 2 standard deviations (Chen et al., 2024,
 *       features A15/A16).
 *   4c. Rule 10 - new accounts (30 days old or less) with no usable
 *       history: flagged when the total is above the shop's top 5% of
 *       recent orders (PayMongo "outlier amounts"; Kaggle dataset lift
 *       12.71).
 * One order can trigger at most one of the two. What each check compared
 * against is saved on the order (historyBaseline, shopAmountBaseline).
 *
 * --- SHARED ADDRESSES (section 3f) ---
 * Up to 3 different accounts may order to one address with no sign
 * (families, roommates). The 4th account onward records address_reuse,
 * UNLESS:
 *   - TRUSTED HOUSEHOLD: an order to that address was already delivered
 *     successfully (status delivered/completed), or
 *   - KNOWN HOUSEHOLD: an admin cleared this customer for the address
 *     (False Alarm + "Same household" in fraud_review.php), stored in
 *     known_households/{sha256 of the address}.allowedUids, the same
 *     per-customer allow-list idea as banned_devices.allowedUids.
 *
 * --- COD GATING (section 3a) ---
 * Fresh bouquets can't be resold if a COD delivery is refused. Accounts
 * with an active restriction, a ban flag, or an account score of
 * BLOOM_COD_BLOCK_SCORE (50) or more must pay online. The ORDER is never
 * blocked; only the payment method. An admin "false alarm" decision
 * restores COD until new activity is recorded.
 *
 * --- RESTRICTIONS (section 2) ---
 * A restriction lasts at most BLOOM_RESTRICTION_MAX_DAYS (30) days. While
 * active, the customer must pass phone OTP to order. Once the 30 days
 * are over it is treated as expired: no OTP is asked and the account is
 * unrestricted automatically on its next order (section 6).
 *
 * --- FRAUD ACTIVITIES + TRIAGE ---
 * Each check below answers one yes/no question. Every "yes" is recorded
 * as a fraud ACTIVITY, tagged with a category from the e-commerce fraud
 * studies this module is based on (see includes/fraud_activity.php):
 *   account_takeover | payment_fraud | fake_transaction | malicious_return
 *
 * On top of the activities, includes/fraud_activity.php derives:
 *   - riskLevel (critical/high/medium/low): rule-based, from categories
 *   - riskScore (0-100): evidence-tiered points per activity code
 * Both are saved on the ORDER (this order's activities only) and on the
 * CUSTOMER (whole account history). They decide REVIEW ORDER and how
 * loud the admin notification is. Their only customer-facing effect is
 * the COD gating above. They never block an order or restrict anyone,
 * and the values themselves are never sent back to the customer.
 *
 * The ORDER STILL GOES THROUGH. Deciding whether an activity is real
 * fraud is a human decision, made after reviewing the customer's history
 * in the Fraud Activity Log (fraud_review.php).
 *
 * The ONE automatic action left is hard evidence: an order from a device
 * already banned. That restricts the account at once.
 *
 * --- REST MIGRATION (no gRPC) ---
 * Every Firestore call in this file goes through the plain REST helpers
 * (includes/firestore_rest.php + firebase_admin.php's *_rest functions)
 * instead of bloom_firestore(). The gRPC FirestoreClient crashes PHP on the
 * local XAMPP install (browser sees ERR_CONNECTION_RESET).
 */

require_once __DIR__ . '/includes/firestore_rest.php';
require_once __DIR__ . '/includes/rate_limiter.php';
require_once __DIR__ . '/includes/fraud_activity.php';
require_once __DIR__ . '/includes/order_pricing.php';
require_once __DIR__ . '/includes/ar_labor.php';
require_once __DIR__ . '/includes/abstractapi_ip_client.php';
require_once __DIR__ . '/includes/abstractapi_phone_client.php';

// Rate-limit settings. Window is in seconds (600 = 10 minutes).
const BLOOM_ORDER_LIMIT_WINDOW_SECONDS = 600;
const BLOOM_ORDER_LIMIT_PER_IP = 30;   // shared carrier IPs → keep generous
const BLOOM_ORDER_LIMIT_PER_USER = 5;  // one real customer rarely needs more

// Delivery fee sanity range, in pesos. The fee is ₱1 per road km, so
// ₱2,000 already covers any delivery a branch could realistically make.
// (A full server-side fee calculation is a planned follow-up.)
const BLOOM_ORDER_MAX_SHIPPING_FEE = 2000;

// Risk levels that make an admin notification "high priority".
const BLOOM_PRIORITY_RISK_LEVELS = ['high', 'critical'];

// Safety net: any uncaught error (Firestore/network hiccup) still answers
// with JSON, so checkout shows a clear message instead of a blank
// 500 page or "Failed to fetch".
set_exception_handler(function (\Throwable $e) {
    error_log('submit_order.php failed: ' . $e->getMessage());
    bloom_json_response(['success' => false, 'message' => 'We could not place your order right now. Please try again.'], 500);
});

/**
 * Wraps the shared rate limiter. bloom_check_and_record_attempt() already
 * fails open on its own; this is a second safety net in case that helper
 * ever changes to throw instead.
 */
function bloom_order_rate_limit_allows(string $action, string $key, int $maxAttempts, int $windowSeconds): bool
{
    try {
        return bloom_check_and_record_attempt($action, $key, $maxAttempts, $windowSeconds);
    } catch (\Throwable $e) {
        error_log("submit_order.php: rate limiter failed for {$action}, failing open: " . $e->getMessage());
        return true;
    }
}

function bloom_order_rate_limited_response(): void
{
    bloom_json_response([
        'success' => false,
        'code' => 'RATE_LIMITED',
        'message' => 'Too many order attempts. Please wait a few minutes and try again. If you already placed an order, check My Orders first.',
    ], 429);
}

/**
 * The shop's most recent orders (any customer), newest first, with only
 * the two fields rule 10 needs. One REST runQuery:
 *   - orderBy createdAt DESC: a single-field sort, so Firestore needs no
 *     extra composite index (orders without createdAt are left out).
 *   - select status + total_price: smaller response, no personal data.
 *
 * Returns rows shaped like bloom_firestore_query_rest():
 *   [['id' => ..., 'data' => ['status' => ..., 'total_price' => ...]], ...]
 */
function bloom_recent_shop_order_rows_rest(int $limit): array
{
    [$httpClient, $projectId, $accessToken] = bloom_firestore_rest_context();

    $url = sprintf(
        'https://firestore.googleapis.com/v1/projects/%s/databases/(default)/documents:runQuery',
        $projectId
    );

    $response = $httpClient->request('POST', $url, [
        'headers' => ['Authorization' => 'Bearer ' . $accessToken],
        'json' => [
            'structuredQuery' => [
                'from' => [['collectionId' => 'orders']],
                'select' => ['fields' => [
                    ['fieldPath' => 'status'],
                    ['fieldPath' => 'total_price'],
                ]],
                'orderBy' => [[
                    'field' => ['fieldPath' => 'createdAt'],
                    'direction' => 'DESCENDING',
                ]],
                'limit' => $limit,
            ],
        ],
    ]);

    $rows = json_decode((string) $response->getBody(), true) ?? [];

    $results = [];
    foreach ($rows as $row) {
        if (!isset($row['document'])) {
            continue; // runQuery sends empty progress entries
        }
        $parts = explode('/', $row['document']['name']);
        $results[] = [
            'id' => end($parts),
            'data' => bloom_decode_firestore_fields($row['document']['fields'] ?? []),
        ];
    }

    return $results;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    bloom_json_response(['success' => false, 'message' => 'Method not allowed'], 405);
}

// --- 0. Per-IP rate limit — runs FIRST, before even verifying the token,
// so a flood of requests is turned away as cheaply as possible.
$clientIpForLimit = bloom_get_client_ip();
if (!bloom_order_rate_limit_allows('submit_order_ip', $clientIpForLimit, BLOOM_ORDER_LIMIT_PER_IP, BLOOM_ORDER_LIMIT_WINDOW_SECONDS)) {
    bloom_order_rate_limited_response();
}

// --- 1. Authenticate: the ID token is the only trustworthy identity here ---
$idToken = bloom_get_bearer_token();
if (!$idToken) {
    bloom_json_response(['success' => false, 'message' => 'Missing Authorization token'], 401);
}

try {
    $uid = bloom_verify_id_token($idToken);
} catch (\Throwable $e) {
    bloom_json_response(['success' => false, 'message' => 'Invalid or expired session. Please sign in again.'], 401);
}

// --- 1b. Per-account rate limit — the uid comes from a signed token, so
// switching networks, VPNs, or fake headers can't get around this one.
if (!bloom_order_rate_limit_allows('submit_order_uid', $uid, BLOOM_ORDER_LIMIT_PER_USER, BLOOM_ORDER_LIMIT_WINDOW_SECONDS)) {
    bloom_order_rate_limited_response();
}

$body = bloom_json_input();

// Defense in depth: if the client claims a different user_id than its own
// verified token, something is wrong — never trust the body's user id alone.
if (isset($body['user_id']) && $body['user_id'] !== $uid) {
    bloom_json_response(['success' => false, 'message' => 'User mismatch'], 403);
}

$customer = bloom_firestore_get_document_rest('customers', $uid);

if ($customer === null) {
    bloom_json_response(['success' => false, 'message' => 'Customer profile not found'], 404);
}

if (($customer['status'] ?? null) === 'blocked') {
    bloom_json_response(['success' => false, 'code' => 'BLOCKED', 'message' => 'This account has been blocked.'], 403);
}

// --- 2. Restriction gate: server-trusted, at most 30 days ---
// active  = restricted and the 30 days are not over -> OTP required
// expired = restricted but the 30 days are over     -> lifted in section 6
$restriction = bloom_restriction_state($customer);
$isRestricted = $restriction['active'];
$restrictionExpired = $restriction['expired'];
$otpVerified = ($body['otpVerified'] ?? false) === true;

if ($isRestricted && !$otpVerified) {
    bloom_json_response([
        'success' => false,
        'code' => 'RESTRICTED',
        'message' => 'This account is currently restricted. Verify your phone number to continue.',
    ], 403);
}

// If the client claims OTP verification, confirm it against Auth itself —
// don't just take the flag's word for it.
if ($isRestricted && $otpVerified) {
    try {
        $userRecord = bloom_auth()->getUser($uid);
        $linkedPhone = $userRecord->phoneNumber ?? null;
        if (!$linkedPhone) {
            bloom_json_response(['success' => false, 'message' => 'Phone verification not found on this account.'], 403);
        }
    } catch (\Throwable $e) {
        bloom_json_response(['success' => false, 'message' => 'Could not verify phone status.'], 403);
    }
}

// --- 2b. Email mail-server existence check — free (plain DNS, no API
// quota). Only runs for accounts that are already flagged. Blocks THIS
// order only, never the account.
require_once __DIR__ . '/includes/email_domain_policy.php';

if (bloom_customer_is_fraud_flagged($customer)) {
    $customerEmail = $customer['email'] ?? null;
    if ($customerEmail) {
        $atPos = strrpos($customerEmail, '@');
        $emailDomain = $atPos !== false ? substr($customerEmail, $atPos + 1) : null;

        if ($emailDomain && !bloom_domain_has_mail_server($emailDomain)) {
            bloom_json_response([
                'success' => false,
                'code' => 'EMAIL_UNREACHABLE',
                'message' => 'We couldn\'t verify your email address is still active. Please update your email or try again shortly.',
            ], 403);
        }
    }
}

// --- 3. Validate the minimum shape of the order payload ---
// 'subtotal' is no longer required: the server computes it (section 3b).
$required = ['name', 'phone', 'address', 'items', 'shippingFee', 'paymentMethod', 'branchId'];
foreach ($required as $field) {
    if (!isset($body[$field]) || $body[$field] === '') {
        bloom_json_response(['success' => false, 'message' => "Missing field: $field"], 400);
    }
}

$isGift = ($body['isGift'] ?? false) === true;
$branchId = (string) $body['branchId'];
$customerLat = isset($body['customerLat']) && $body['customerLat'] !== '' ? (float) $body['customerLat'] : null;
$customerLng = isset($body['customerLng']) && $body['customerLng'] !== '' ? (float) $body['customerLng'] : null;
// The phone's REAL GPS position (the app sends it separately from the delivery
// address, and only when it knows it). Used by check 5c below. Missing, empty or
// out-of-range values count as "unknown", never as a mismatch.
$deviceLat = isset($body['deviceLat']) && is_numeric($body['deviceLat']) ? (float) $body['deviceLat'] : null;
$deviceLng = isset($body['deviceLng']) && is_numeric($body['deviceLng']) ? (float) $body['deviceLng'] : null;
if ($deviceLat === null || $deviceLng === null
    || $deviceLat < -90 || $deviceLat > 90 || $deviceLng < -180 || $deviceLng > 180) {
    $deviceLat = null;
    $deviceLng = null;
}
$normalizedPhone = preg_replace('/[^0-9+]/', '', $body['phone']);

if (!bloom_is_valid_doc_id($branchId)) {
    bloom_json_response(['success' => false, 'message' => 'Invalid branch. Please recalculate your delivery location.'], 400);
}

// Delivery fee: still computed by the client for now, but it must be a
// real number inside a sane range.
$shippingFee = is_numeric($body['shippingFee']) ? round((float) $body['shippingFee'], 2) : -1.0;
if ($shippingFee < 0 || $shippingFee > BLOOM_ORDER_MAX_SHIPPING_FEE) {
    bloom_json_response(['success' => false, 'code' => 'INVALID_FEE', 'message' => 'The delivery fee looks wrong. Please recalculate your delivery location and try again.'], 400);
}

// --- 3-area. Delivery area gate ---
// Each branch has an admin-set delivery radius: branches/{id}.deliveryRadiusKm
// (set in manage_branches.php or in the app's branch screen). The website and
// the mobile app BOTH come through this file, so this is the one check neither
// can bypass. A branch with no radius (older ones) has no limit.
//
// The client sends where the flowers are going as destinationLat/destinationLng
// (the recipient's address for a gift). Orders from older app versions send
// neither, so they cannot be measured; they are let through unless this is
// switched to true (do that once everyone has updated).
const BLOOM_REQUIRE_DELIVERY_COORDS = false;

$destLat = isset($body['destinationLat']) && is_numeric($body['destinationLat']) ? (float) $body['destinationLat'] : null;
$destLng = isset($body['destinationLng']) && is_numeric($body['destinationLng']) ? (float) $body['destinationLng'] : null;

try {
    $areaBranch = bloom_firestore_get_document_rest('branches', $branchId);
    if ($areaBranch !== null) {
        $areaRadiusKm  = $areaBranch['deliveryRadiusKm'] ?? null;
        $areaBranchLat = $areaBranch['latitude'] ?? null;
        $areaBranchLng = $areaBranch['longitude'] ?? null;

        if (is_numeric($areaRadiusKm) && (float) $areaRadiusKm > 0
            && is_numeric($areaBranchLat) && is_numeric($areaBranchLng)) {

            $radiusLabel = rtrim(rtrim(number_format((float) $areaRadiusKm, 1), '0'), '.');

            if ($destLat === null || $destLng === null) {
                if (BLOOM_REQUIRE_DELIVERY_COORDS) {
                    bloom_json_response([
                        'success' => false,
                        'code' => 'OUT_OF_DELIVERY_AREA',
                        'message' => 'Please pin your delivery address so we can confirm it is within ' . $radiusLabel . ' km of this branch.',
                    ], 422);
                }
            } else {
                $areaDistanceKm = bloom_haversine_km((float) $areaBranchLat, (float) $areaBranchLng, $destLat, $destLng);
                // Whole km only: the decimals are ignored, so 35.2 km counts as 35 km.
                if (floor($areaDistanceKm) > (float) $areaRadiusKm) {
                    bloom_json_response([
                        'success' => false,
                        'code' => 'OUT_OF_DELIVERY_AREA',
                        'message' => 'Sorry, this branch only delivers within ' . $radiusLabel . ' km of its location. Your address is about ' . number_format($areaDistanceKm, 1) . ' km away.',
                    ], 422);
                }
            }
        }
    }
} catch (\Throwable $e) {
    // Fail open, like the other checks in this file: a lookup problem must
    // never block a customer's order. The details go to the server log.
    error_log('Delivery area check failed: ' . $e->getMessage());
}

// --- 3a. Shared web + app contract ---
// One payment-method vocabulary for both platforms. Older spellings are
// mapped onto it ('COD' from the previous web checkout, 'paymaya' from
// PayMongo's own naming) so every stored order uses the same three values.
$paymentAliases = [
    'gcash' => 'gcash',
    'maya' => 'maya',
    'paymaya' => 'maya',
    'cod' => 'cod',
];
$rawPaymentMethod = strtolower(trim((string) $body['paymentMethod']));
if (!isset($paymentAliases[$rawPaymentMethod])) {
    bloom_json_response(['success' => false, 'message' => 'Unsupported payment method. Please choose GCash, Maya, or Cash on Delivery.'], 400);
}
$paymentMethod = $paymentAliases[$rawPaymentMethod];

// Same rule both checkouts show in their UI — enforced here so a modified
// client can't skip it.
if ($isGift && $paymentMethod === 'cod') {
    bloom_json_response(['success' => false, 'message' => 'Cash on Delivery isn\'t available for gift orders. Please choose GCash or Maya.'], 400);
}

// COD gating (perishable-goods protection). The rule itself lives in
// bloom_customer_cod_blocked() (includes/fraud_activity.php) so the
// dashboards can show the same answer. It uses the ACTIVE restriction
// state from section 2, so a restriction whose 30 days are over no longer
// hides COD. The message never mentions scores or tiers.
if ($paymentMethod === 'cod' && bloom_customer_cod_blocked($customer, $isRestricted)) {
    bloom_json_response([
        'success' => false,
        'code' => 'COD_RESTRICTED',
        'message' => 'Cash on Delivery isn\'t available for this account right now. Please choose GCash or Maya to complete your order.',
    ], 403);
}

// Optional delivery instructions ("Order Notes" on web and app). Plain text
// only, trimmed, and capped so nobody can stuff a huge blob into an order.
$notes = trim(strip_tags((string) ($body['notes'] ?? '')));
$notes = function_exists('mb_substr') ? mb_substr($notes, 0, 500) : substr($notes, 0, 500);

// The delivery time the customer chose at checkout (web and app send the same shape):
//   {mode:'asap'}  or  {mode:'asap', time:'HH:mm'}  or
//   {mode:'scheduled', date:'yyyy-MM-dd', slot:'HH:mm-HH:mm'}
// Only a well-formed value is saved; anything else falls back to plain ASAP, so a
// customer can never store junk text on an order. This is what the My Orders cards,
// the receipt and the rider app show as "Your chosen delivery".
$deliverySchedule = ['mode' => 'asap'];
$schedIn = $body['deliverySchedule'] ?? null;
if (is_array($schedIn)) {
    if (($schedIn['mode'] ?? '') === 'scheduled') {
        $schedDate = (string) ($schedIn['date'] ?? '');
        $schedSlot = (string) ($schedIn['slot'] ?? '');
        $dateObj = DateTime::createFromFormat('Y-m-d', $schedDate);
        $dateOk = $dateObj && $dateObj->format('Y-m-d') === $schedDate;
        if ($dateOk && preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/', $schedSlot)) {
            $deliverySchedule = ['mode' => 'scheduled', 'date' => $schedDate, 'slot' => $schedSlot];
        }
    } else {
        $schedTime = (string) ($schedIn['time'] ?? '');
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $schedTime)) {
            $deliverySchedule['time'] = $schedTime;
        }
    }
}

// Every fraud activity this order triggers is collected here. Each entry is
// { category, code, reason } built by bloom_fraud_activity().
$fraudActivities = [];
$hasHardEvidence = false; // true only for PROOF (banned device), never for a suspicious pattern

// --- 3b. Server-side pricing (Payment Fraud prevention) ---
// Runs BEFORE the paid fraud lookups below, so an out-of-stock or invalid
// cart is refused without spending AbstractAPI quota.
try {
    $pricing = bloom_price_order_items($body['items'], $branchId);
} catch (BloomOrderPricingException $e) {
    bloom_json_response([
        'success' => false,
        'code' => $e->errorCode,
        'message' => $e->getMessage(),
    ], $e->httpStatus);
}

$items = $pricing['items'];
$subtotal = $pricing['subtotal'];

// --- 3b-2. AR bouquet labor (custom AR bouquet orders ONLY) ---
// The app marks an AR order by sending a `bouquet` object. Regular shop orders
// never have one, so they never pay labor. The amount is NOT taken from the
// client: it is worked out here from the owner's rules (settings/labor_config,
// edited in labor_settings.php) using the server-priced flowers subtotal.
$bouquetIn = isset($body['bouquet']) && is_array($body['bouquet']) ? $body['bouquet'] : null;
$isCustomBouquet = $bouquetIn !== null;
$laborCost = 0.0;
$laborSeason = null;
$bouquetSaved = null;
if ($isCustomBouquet) {
    $labor = bloom_compute_ar_labor($subtotal);
    $laborCost = $labor['laborCost'];
    $laborSeason = $labor['season'];
    // Only plain text fields are kept; the photo link must be https.
    $bouquetImage = isset($bouquetIn['imageUrl']) && is_string($bouquetIn['imageUrl']) && preg_match('#^https://#i', $bouquetIn['imageUrl'])
        ? substr($bouquetIn['imageUrl'], 0, 1000) : null;
    $bouquetSaved = [
        'name' => substr(trim(strip_tags((string) ($bouquetIn['name'] ?? 'Custom AR Bouquet'))), 0, 100),
        'wrapper' => substr(trim(strip_tags((string) ($bouquetIn['wrapper'] ?? ''))), 0, 100),
    ];
    if ($bouquetImage !== null) {
        $bouquetSaved['imageUrl'] = $bouquetImage;
    }
}

// The client's own subtotal is kept ONLY to compare. If it claimed LESS
// than the real price, record it (Payment Fraud). Not blocked: the order is
// charged the correct amount anyway, and an honest customer can hold an
// outdated price if an admin changed it while the item sat in their cart.
$clientSubtotal = isset($body['subtotal']) && is_numeric($body['subtotal']) ? round((float) $body['subtotal'], 2) : null;
if ($clientSubtotal !== null && $clientSubtotal + 0.009 < $subtotal) {
    $fraudActivities[] = bloom_fraud_activity('payment_fraud', 'price_mismatch', 'Payment amount mismatch: cart prices sent were lower than current product prices');
}

// Server-captured only — never trust an IP the client claims in the body.
// X-Forwarded-For may hold a chain (client, proxy1, proxy2...); the first
// entry is the original client IF the reverse proxy is trusted to set it.
// Treat this as a fraud SIGNAL, not a hard identity.
$forwardedFor = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;
$requestIp = $forwardedFor ? trim(explode(',', $forwardedFor)[0]) : ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
$deviceHash = isset($body['deviceHash']) && preg_match('/^[a-f0-9]{64}$/', $body['deviceHash']) ? $body['deviceHash'] : null;

// --- 3c. Banned device (Fake Transaction, HARD EVIDENCE) ---
if ($deviceHash !== null) {
    $bannedDevice = bloom_firestore_get_document_rest('banned_devices', $deviceHash);
    // An admin may have reviewed THIS customer and marked the match a false
    // alarm (fraud_review.php adds them to allowedUids). The device stays
    // banned for everyone else.
    $allowedUids = is_array($bannedDevice['allowedUids'] ?? null) ? $bannedDevice['allowedUids'] : [];
    if ($bannedDevice !== null && !in_array($uid, $allowedUids, true)) {
        $fraudActivities[] = bloom_fraud_activity('fake_transaction', 'banned_device', 'Order placed from a previously banned device');
        $hasHardEvidence = true;
    }
}

// --- 3d. IP reputation (Account Theft) ---
// Recorded only — VPNs are also used by ordinary privacy-minded customers.
// Relay/mobile are deliberately NOT recorded. Fails open if the vendor is
// unreachable.
if ($requestIp !== 'unknown') {
    try {
        $ipResult = bloom_abstractapi_check_ip($requestIp);

        if ($ipResult['tor'] || $ipResult['abuse']) {
            $fraudActivities[] = bloom_fraud_activity('account_takeover', 'ip_tor_abuse', 'High-risk IP reputation (Tor/abuse flagged)');
        } elseif ($ipResult['vpn'] || $ipResult['proxy']) {
            $fraudActivities[] = bloom_fraud_activity('account_takeover', 'ip_vpn_proxy', 'VPN/Proxy detected');
        }
    } catch (\Throwable $e) {
        error_log('bloom_abstractapi_check_ip failed, failing open: ' . $e->getMessage());
    }
}

// --- 3e. Phone checks (Fake Transaction) ---
try {
    $phoneResult = bloom_abstractapi_check_phone($normalizedPhone);

    if ($phoneResult['disposable'] || $phoneResult['voip']) {
        $fraudActivities[] = bloom_fraud_activity('fake_transaction', 'phone_disposable_voip', 'Disposable/VOIP phone number used at checkout');
    }
} catch (\Throwable $e) {
    error_log('bloom_abstractapi_check_phone failed, failing open: ' . $e->getMessage());
}

try {
    $phoneReuseRows = bloom_firestore_query_rest('orders', 'phone', $normalizedPhone);
    foreach ($phoneReuseRows as $reuseRow) {
        $reuseData = $reuseRow['data'];
        if (($reuseData['user_id'] ?? null) !== $uid) {
            $fraudActivities[] = bloom_fraud_activity('fake_transaction', 'phone_reuse', 'Phone number already associated with a different account');
            break;
        }
    }
} catch (\Throwable $e) {
    error_log('Phone reuse check failed, failing open: ' . $e->getMessage());
}

// --- 3f. Delivery address reuse (Fake Transaction) ---
// A shared address becomes a sign only when ALL of these are true
// (rules in includes/fraud_activity.php):
//   1. more than BLOOM_ADDRESS_SHARED_ACCOUNT_LIMIT (3) different accounts
//      have ordered to it, counting this customer;
//   2. no order to it was ever delivered successfully (no "trusted
//      household" yet);
//   3. an admin has not cleared THIS customer for it ("known household").
// Check 3 needs a database read, so it runs only when 1 and 2 say "yes".
$normalizedAddress = bloom_normalize_address((string) $body['address']);
$addressKnownHousehold = false;
$addressSharing = null;

try {
    $addressReuseRows = bloom_firestore_query_rest('orders', 'normalizedAddress', $normalizedAddress);
    $addressSharing = bloom_build_address_sharing($addressReuseRows, $uid);

    if (bloom_address_sharing_is_suspicious($addressSharing)) {
        try {
            $household = bloom_firestore_get_document_rest(
                BLOOM_KNOWN_HOUSEHOLDS_COLLECTION,
                bloom_household_doc_id($normalizedAddress)
            );
            $addressKnownHousehold = bloom_household_allows($household, $uid);
        } catch (\Throwable $e) {
            // Could not read the household list: record the sign as usual.
            // It is only 6 points and an admin reviews it, so this is the
            // safe direction to fail.
            error_log('Known-household lookup failed, recording address_reuse as usual: ' . $e->getMessage());
        }

        if (!$addressKnownHousehold) {
            // The text must keep starting with "Delivery address already
            // associated with a different account": both dashboards find
            // this sign by those words.
            $fraudActivities[] = bloom_fraud_activity(
                'fake_transaction',
                'address_reuse',
                sprintf(
                    'Delivery address already associated with a different account (%d accounts share it, limit %d, no successful delivery there yet)',
                    $addressSharing['accountCount'],
                    $addressSharing['limit']
                )
            );
        }
    }
} catch (\Throwable $e) {
    error_log('Address reuse check failed, failing open: ' . $e->getMessage());
}

// --- 4. Velocity (Fake Transaction) ---
// Records repeat/rapid orders that stay UNDER the rate limit, so the admin
// can see how they were bunched together.
$fiveMinAgo = new DateTimeImmutable('-5 minutes');
$pastOrderRows = bloom_firestore_query_rest('orders', 'user_id', $uid);

$recentOrderCount = 0;
$orderCount = 0;
foreach ($pastOrderRows as $orderRow) {
    $orderCount++;
    $oData = $orderRow['data'];
    $ts = $oData['createdAt'] ?? $oData['timestamp'] ?? null;
    if ($ts instanceof \DateTimeInterface && $ts >= $fiveMinAgo) {
        $recentOrderCount++;
    }
}
$isFirstOrder = ($orderCount === 0);

if ($recentOrderCount === 1) {
    $fraudActivities[] = bloom_fraud_activity('fake_transaction', 'velocity_repeat', 'Repeat checkout within a 5-minute window');
} elseif ($recentOrderCount >= 2) {
    $fraudActivities[] = bloom_fraud_activity('fake_transaction', 'velocity_rapid', "Multiple rapid checkouts flagged ({$recentOrderCount} prior orders in under 5 minutes)");
}

// --- 4b. Rule 13: the customer's OWN history (Payment Fraud) ---
// Reuses $pastOrderRows from section 4 (no extra query). The total is the
// server-priced amount that will really be charged.
$finalTotal = round($subtotal + $laborCost + $shippingFee, 2);
$historyBaseline = bloom_build_history_baseline($pastOrderRows);

if (bloom_history_amount_deviates($historyBaseline, $finalTotal)) {
    $fraudActivities[] = bloom_fraud_activity(
        'payment_fraud',
        'history_amount_deviation',
        sprintf(
            'Order total P%s is above this customer\'s usual spending range (average P%s + 2 standard deviations = P%s, from %d orders in the last %d days)',
            number_format($finalTotal, 2),
            number_format((float) $historyBaseline['averageTotal'], 2),
            number_format((float) $historyBaseline['upperLimit'], 2),
            $historyBaseline['orderCount'],
            $historyBaseline['windowDays']
        )
    );
}

// --- 4c. Rule 10: NEW account + unusually large order (Payment Fraud) ---
// Only runs for customers WITHOUT enough history (the ones rule 13 can't
// judge), and only looks things up step by step: account age first, then
// the shop's recent orders only if the account is new enough. Every
// lookup fails open: if it breaks, the order goes through unflagged.
$accountAgeDays = null;
$shopAmountBaseline = null;

if (!$historyBaseline['hasEnoughHistory']) {
    try {
        $authRecord = bloom_auth()->getUser($uid);
        $createdAt = $authRecord->metadata->createdAt ?? null;
        $accountAgeDays = bloom_account_age_days($createdAt instanceof DateTimeInterface ? $createdAt : null);
    } catch (\Throwable $e) {
        error_log('submit_order.php: account age lookup failed, skipping rule 10: ' . $e->getMessage());
    }

    if ($accountAgeDays !== null && $accountAgeDays <= BLOOM_NEW_ACCOUNT_MAX_DAYS) {
        try {
            $shopAmountBaseline = bloom_build_shop_amount_baseline(
                bloom_recent_shop_order_rows_rest(BLOOM_SHOP_BASELINE_ORDERS)
            );
        } catch (\Throwable $e) {
            error_log('submit_order.php: shop order baseline failed, skipping rule 10: ' . $e->getMessage());
        }

        if ($shopAmountBaseline !== null
            && bloom_new_account_high_value($accountAgeDays, $historyBaseline, $shopAmountBaseline, $finalTotal)) {
            $fraudActivities[] = bloom_fraud_activity(
                'payment_fraud',
                'new_account_high_value',
                sprintf(
                    'New account (%d days old) placed a P%s order, above the shop\'s top 5%% of recent orders (P%s)',
                    $accountAgeDays,
                    number_format($finalTotal, 2),
                    number_format((float) $shopAmountBaseline['threshold'], 2)
                )
            );
        }
    }
}

// --- 5. Geo mismatch (Account Theft) ---
function bloom_haversine_km(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $earthRadiusKm = 6371;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
    return $earthRadiusKm * $c;
}

if (!$isGift && $customerLat !== null && $customerLng !== null) {
    $branchData = bloom_firestore_get_document_rest('branches', $branchId);
    if ($branchData !== null) {
        $branchLat = $branchData['latitude'] ?? null;
        $branchLng = $branchData['longitude'] ?? null;
        if (is_numeric($branchLat) && is_numeric($branchLng)) {
            $distance = bloom_haversine_km((float) $branchLat, (float) $branchLng, $customerLat, $customerLng);
            if ($distance > 50) {
                $fraudActivities[] = bloom_fraud_activity('account_takeover', 'geo_mismatch', 'Severe Device-to-Destination Mismatch');
            }
        }
    }
}

// --- 5c. Phone far from the delivery address (soft sign) ---
// Compares where the PHONE is with where the flowers are going. Only a hint:
//   - skipped for gifts (sending flowers to someone else is the honest reason),
//   - skipped when the phone's position or the destination is unknown,
//   - skipped when this customer already had an order DELIVERED to this same
//     address (a trusted place),
//   - only counts when the gap is BLOOM_LOCATION_MISMATCH_KM or more.
// It is recorded on this order, added to the account, and taken off the account
// again after the order is delivered (bloom_forgive_location_mismatch()).
if (!$isGift && $deviceLat !== null && $deviceLng !== null && $destLat !== null && $destLng !== null) {
    $phoneToAddressKm = bloom_haversine_km($deviceLat, $deviceLng, $destLat, $destLng);
    if ($phoneToAddressKm >= BLOOM_LOCATION_MISMATCH_KM) {
        $addressDeliveredBefore = false;
        foreach ($pastOrderRows as $pastRow) {
            $pastOrder = is_array($pastRow['data'] ?? null) ? $pastRow['data'] : [];
            $pastStatus = strtolower(trim((string) ($pastOrder['status'] ?? '')));
            if (in_array($pastStatus, BLOOM_COMPLETED_ORDER_STATUSES, true)
                && (string) ($pastOrder['normalizedAddress'] ?? '') === $normalizedAddress) {
                $addressDeliveredBefore = true;
                break;
            }
        }
        if (!$addressDeliveredBefore) {
            $fraudActivities[] = bloom_fraud_activity('account_takeover', BLOOM_LOCATION_MISMATCH_CODE, BLOOM_LOCATION_MISMATCH_REASON);
        }
    }
}

// --- 5b. Triage for THIS order only ---
// fraudCodes / riskScore / riskLevel from this order's own activities.
// (The customer's account-wide values are built in section 6.)
$orderRisk = bloom_build_fraud_order_fields($fraudActivities);

// --- 6. Save activities on the customer, then apply the only automatic
// actions that remain:
//   (a) banned-device match  -> restrict for 30 days (hard evidence)
//   (b) restricted customer who just passed phone OTP -> lift restriction
//   (c) restriction older than 30 days               -> lift (expired)
// bloom_build_fraud_customer_update() also writes the account-wide
// fraudCodes / riskScore / riskLevel (whole history, merged).
$now = bloom_rest_now();
// Forgive an earlier "phone far from address" sign once those orders were
// delivered. Done BEFORE this order's own signs are merged in, so a customer
// who keeps ordering from other places never piles up more than one open sign.
$forgiven = bloom_forgive_location_mismatch($customer, $pastOrderRows);
if (!empty($forgiven)) {
    $customer = array_merge($customer, $forgiven);
}
$customerUpdate = bloom_build_fraud_customer_update($customer, $fraudActivities, $now);
if (!empty($forgiven)) {
    // build_update returns nothing when this order has no signs; save the forgiveness anyway.
    $customerUpdate = array_merge($forgiven, $customerUpdate);
}

if ($hasHardEvidence) {
    $customerUpdate['isRestricted'] = true;
    $customerUpdate['restrictedUntil'] = new DateTimeImmutable('+' . BLOOM_RESTRICTION_MAX_DAYS . ' days');
    $customerUpdate['fraudFlags'] = bloom_merge_unique(
        $customerUpdate['fraudFlags'] ?? [],
        ['Automated 30-Day Restriction: confirmed hard-evidence match (previously banned device).']
    );
} elseif ($isRestricted && $otpVerified) {
    $existingFlags = $customerUpdate['fraudFlags'] ?? ($customer['fraudFlags'] ?? []);
    $customerUpdate['isRestricted'] = false;
    $customerUpdate['fraudFlags'] = bloom_merge_unique(
        is_array($existingFlags) ? $existingFlags : [],
        ['Identity verified via SMS - Trust Restored']
    );
} elseif ($restrictionExpired) {
    $existingFlags = $customerUpdate['fraudFlags'] ?? ($customer['fraudFlags'] ?? []);
    $customerUpdate['isRestricted'] = false;
    $customerUpdate['fraudFlags'] = bloom_merge_unique(
        is_array($existingFlags) ? $existingFlags : [],
        ['Restriction expired after ' . BLOOM_RESTRICTION_MAX_DAYS . ' days - lifted automatically']
    );
}

if (!empty($customerUpdate)) {
    bloom_firestore_update_fields_rest('customers', $uid, $customerUpdate);
}

if ($hasHardEvidence) {
    bloom_firestore_add_document_rest('notifications', [
        'title' => 'Fraud Alert - Account Restricted',
        'message' => "Account [$uid] was restricted: order placed from a previously banned device.",
        'type' => 'fraud',
        'priority' => 'high',
        'riskLevel' => 'critical',
        'branchId' => $branchId,
        'created_at' => $now,
        'read' => false,
    ]);

    bloom_json_response([
        'success' => false,
        'code' => 'RESTRICTED',
        'message' => 'This order could not be completed. This account has been restricted for 30 days. Verify your phone number to continue.',
    ], 403);
}

// --- 7. Sequential invoice number, transaction-safe ---
$invoiceId = bloom_firestore_transaction_rest(function (BloomRestTransaction $tx) {
    $year = (int) date('Y');
    $data = $tx->get('counters', 'invoices') ?? [];
    $nextNumber = ((int) ($data['year'] ?? 0) === $year ? (int) ($data['current'] ?? 0) : 0) + 1;
    $id = sprintf('INV-%d-%04d', $year, $nextNumber);
    $tx->set('counters', 'invoices', ['current' => $nextNumber, 'year' => $year], true);
    return $id;
});

// --- 8. Create the order (server-computed prices and fraud fields only) ---
// $finalTotal was computed in section 4b (same formula).
$orderCategories = array_values(array_unique(array_column($fraudActivities, 'category')));

$orderId = bloom_firestore_add_document_rest('orders', [
    'user_id' => $uid,
    'invoiceId' => $invoiceId,
    'customer_name' => $body['name'],
    'customerName' => $body['name'],
    'recipientName' => $body['name'],
    'recipientPhone' => $body['phone'],
    'email' => $body['email'] ?? '',
    'address' => $body['address'],
    'normalizedAddress' => $normalizedAddress,
    'addressSharing' => $addressSharing,          // accounts at this address, successful deliveries, limit (null = check failed)
    'knownHousehold' => $addressKnownHousehold,   // true = shared address skipped (admin-cleared household)
    'phone' => $normalizedPhone,
    'payment_method' => $paymentMethod,
    'notes' => $notes,
    'deliverySchedule' => $deliverySchedule,   // the delivery time the customer chose
    'items' => $items,                     // server-priced lines (real name/price)
    'subtotal' => $subtotal,               // server-computed
    'clientSubtotal' => $clientSubtotal,   // what the client claimed, for admin review
    'laborCost' => $laborCost,             // AR bouquet labor (0 for regular orders)
    'laborSeason' => $laborSeason,         // which season's rate was used (null = regular days)
    'isCustomBouquet' => $isCustomBouquet,
    'bouquet' => $bouquetSaved,
    'shipping_fee' => $shippingFee,
    'total_price' => $finalTotal,          // what PayMongo / the rider will collect
    'branchId' => $branchId,
    'status' => 'pending',
    'paymentStatus' => 'Pending',
    'locked' => false,
    'type' => 'WEB',
    'isGift' => $isGift,
    'isFirstOrder' => $isFirstOrder,
    'historyBaseline' => $historyBaseline,          // what rule 13 compared against
    'shopAmountBaseline' => $shopAmountBaseline,    // what rule 10 compared against (null = not needed)
    'accountAgeDays' => $accountAgeDays,            // null = not looked up / unknown
    'fraudActivities' => $fraudActivities,
    'fraudFlags' => array_column($fraudActivities, 'reason'),
    'fraudCategories' => $orderCategories,
    'fraudCodes' => $orderRisk['fraudCodes'],   // triage: this order only
    'riskScore' => $orderRisk['riskScore'],
    'riskLevel' => $orderRisk['riskLevel'],
    'requestIp' => $requestIp,
    'deviceHash' => $deviceHash,
    'timestamp' => $now,
    'createdAt' => $now,
]);

// --- 9. Notifications ---
bloom_firestore_add_document_rest('notifications', [
    'title' => 'New Web Order Placed',
    'message' => "Order {$invoiceId} valued at P" . number_format($finalTotal, 2) . " received from {$body['name']}.",
    'type' => 'sale',
    'branchId' => $branchId,
    'created_at' => $now,
    'read' => false,
]);

if (!empty($fraudActivities)) {
    $categoryLabels = array_map(fn($key) => BLOOM_FRAUD_CATEGORIES[$key], $orderCategories);

    // Account-wide level after this order (falls back to what was stored
    // before, then to this order's level).
    $accountRiskLevel = $customerUpdate['riskLevel'] ?? ($customer['riskLevel'] ?? $orderRisk['riskLevel']);

    // Escalate if EITHER this order or the whole account is high/critical.
    $isPriority = in_array($orderRisk['riskLevel'], BLOOM_PRIORITY_RISK_LEVELS, true)
        || in_array($accountRiskLevel, BLOOM_PRIORITY_RISK_LEVELS, true);

    bloom_firestore_add_document_rest('notifications', [
        'title' => $isPriority ? 'High-Priority Fraud Activity' : 'Fraud Activity Recorded',
        'message' => "Order {$invoiceId} from account [$uid] recorded: " . implode(', ', $categoryLabels)
            . '. Order risk: ' . ucfirst($orderRisk['riskLevel']) . " ({$orderRisk['riskScore']} pts)"
            . '; account risk: ' . ucfirst((string) $accountRiskLevel)
            . '. Review it in the Fraud Activity Log.',
        'type' => 'fraud',
        'priority' => $isPriority ? 'high' : 'normal',
        'riskLevel' => $orderRisk['riskLevel'],
        'riskScore' => $orderRisk['riskScore'],
        'accountRiskLevel' => $accountRiskLevel,
        'branchId' => $branchId,
        'created_at' => $now,
        'read' => false,
    ]);
}

// The server's own totals are returned too, so clients can show the
// customer exactly what was charged. Risk values are deliberately NOT
// returned: telling a fraudster how they were scored helps them adapt.
bloom_json_response([
    'success' => true,
    'orderId' => $orderId,
    'invoiceId' => $invoiceId,
    'subtotal' => $subtotal,
    'laborCost' => $laborCost,
    'shippingFee' => $shippingFee,
    'total' => $finalTotal,
]);