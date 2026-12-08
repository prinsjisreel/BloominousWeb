<?php
/**
 * BLOOMINOUS - Create GCash / Maya Payment Session for a RESERVATION deposit
 *
 * Called by BloominousApp (PaymentService.startReservationPayment) when a
 * customer books through the Visual Stylist and picks GCash or Maya.
 * It replaces the old behaviour where the PHONE called PayMongo directly
 * with the secret key. Now the phone only talks to OUR server:
 *
 *   POST /create_reservation_payment_session.php
 *   Authorization: Bearer <Firebase ID token>
 *   Body: { "paymentMethod": "gcash" | "maya",
 *           "budget": 12000,
 *           "customerName": "Maria Santos",
 *           "email": "maria@example.com",
 *           "eventDate": "2026-12-25" }
 *
 *   200 { success: true,  checkoutUrl, sessionId, depositAmount }
 *   4xx { success: false, code?, message }
 *       codes: RATE_LIMITED, BLOCKED, RESTRICTED, BUDGET_TOO_LOW
 *
 * The deposit is ALWAYS computed here (50% of the budget). The phone only
 * says what the budget is; it can never choose the amount that gets charged.
 *
 * Every answer is JSON — even errors — so the app never has to guess what a
 * stray HTML page means.
 *
 * Uses the REST toolkit (no gRPC), so it works on local XAMPP too.
 */

require_once __DIR__ . '/includes/firestore_rest.php';
require_once __DIR__ . '/includes/payment_helper.php';
require_once __DIR__ . '/includes/rate_limiter.php';
require_once __DIR__ . '/includes/fraud_activity.php';

// Must match _minimumBudget in ai_assistant_page.dart.
const BLOOM_RESERVATION_MIN_BUDGET = 10000.0;
const BLOOM_RESERVATION_MAX_BUDGET = 10000000.0;
const BLOOM_RESERVATION_DEPOSIT_RATE = 0.5;

// Rate-limit settings (window in seconds; 600 = 10 minutes).
const BLOOM_RESERVATION_LIMIT_WINDOW_SECONDS = 600;
const BLOOM_RESERVATION_LIMIT_PER_IP = 30;
const BLOOM_RESERVATION_LIMIT_PER_USER = 10;

function bloom_reservation_rate_limited_response(): void
{
    bloom_json_response([
        'success' => false,
        'code' => 'RATE_LIMITED',
        'message' => 'Too many payment attempts. Please wait a few minutes and try again.',
    ], 429);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    bloom_json_response(['success' => false, 'message' => 'Method not allowed'], 405);
}

// --- 0. Per-IP limit, before the token is verified (cheap flood stop) ---
if (!bloom_check_and_record_attempt('create_reservation_session_ip', bloom_get_client_ip(), BLOOM_RESERVATION_LIMIT_PER_IP, BLOOM_RESERVATION_LIMIT_WINDOW_SECONDS)) {
    bloom_reservation_rate_limited_response();
}

// --- 1. Who is asking? ---
$idToken = bloom_get_bearer_token();
if (!$idToken) {
    bloom_json_response(['success' => false, 'message' => 'Missing Authorization token'], 401);
}

try {
    $uid = bloom_verify_id_token($idToken);
} catch (\Throwable $e) {
    bloom_json_response(['success' => false, 'message' => 'Invalid or expired session. Please sign in again.'], 401);
}

// --- 2. Per-account limit (the strict one; cannot be faked) ---
if (!bloom_check_and_record_attempt('create_reservation_session', $uid, BLOOM_RESERVATION_LIMIT_PER_USER, BLOOM_RESERVATION_LIMIT_WINDOW_SECONDS)) {
    bloom_reservation_rate_limited_response();
}

// --- 3. Validate the request body ---
$body = bloom_json_input();
$method = PaymentHelper::normalizeMethod($body['paymentMethod'] ?? '');
$budget = is_numeric($body['budget'] ?? null) ? (float) $body['budget'] : 0.0;
$customerName = trim((string) ($body['customerName'] ?? ''));
$email = trim((string) ($body['email'] ?? ''));
$eventDate = trim((string) ($body['eventDate'] ?? ''));

if (!PaymentHelper::isOnlineMethod($method)) {
    bloom_json_response(['success' => false, 'message' => 'Please choose GCash or Maya for online payment.'], 400);
}
if ($budget < BLOOM_RESERVATION_MIN_BUDGET) {
    bloom_json_response([
        'success' => false,
        'code' => 'BUDGET_TOO_LOW',
        'message' => 'The minimum budget for a reservation is PHP ' . number_format(BLOOM_RESERVATION_MIN_BUDGET, 0) . '.',
    ], 400);
}
if ($budget > BLOOM_RESERVATION_MAX_BUDGET) {
    bloom_json_response(['success' => false, 'message' => 'That budget is too high. Please contact the shop.'], 400);
}
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    bloom_json_response(['success' => false, 'message' => 'Please enter a valid email address.'], 400);
}
// Free-text fields go into the PayMongo page, so keep them short and plain.
$customerName = mb_substr($customerName, 0, 120);
if ($eventDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $eventDate)) {
    $eventDate = '';
}

// The folder this script runs in is the site root, where templates/reservation_return.php hangs,
// so build the return address from how this very request arrived. That way the link
// can never point at a wrong folder, whatever APP_URL says. (The helper still
// refuses any host other than APP_URL's, so a forged Host header gets nowhere.)
$requestHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
$requestDir  = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
$isLocalHost = (strpos($requestHost, 'localhost') === 0 || strpos($requestHost, '127.0.0.1') === 0);
$returnBase  = $requestHost !== '' ? (($isLocalHost ? 'http' : 'https') . '://' . $requestHost . $requestDir) : '';

try {
    // --- 4. A blocked or restricted account cannot pay (same rule and same
    // replies as create_payment_session.php, so web and app behave alike).
    $payer = bloom_firestore_get_document_rest('customers', $uid);
    if ($payer !== null) {
        if (($payer['status'] ?? null) === 'blocked') {
            bloom_json_response(['success' => false, 'code' => 'BLOCKED', 'message' => 'This account has been blocked.'], 403);
        }
        if (bloom_restriction_state($payer)['active']) {
            bloom_json_response([
                'success' => false,
                'code' => 'RESTRICTED',
                'message' => 'Your account is currently restricted, so payments are paused. You can send an appeal for an admin to review.',
                'canAppeal' => true,
            ], 403);
        }
    }

    // --- 5. The server decides the amount: 50% of the budget, to the centavo.
    $deposit = round($budget * BLOOM_RESERVATION_DEPOSIT_RATE, 2);

    // --- 6. Ask PayMongo for the hosted GCash/Maya page (server -> PayMongo).
    $session = PaymentHelper::createReservationCheckoutSession([
        'amount'       => $deposit,
        'method'       => $method,
        'customerName' => $customerName,
        'email'        => $email,
        'eventDate'    => $eventDate,
        'returnBase'   => $returnBase,
    ]);

    bloom_json_response([
        'success'       => true,
        'checkoutUrl'   => $session['checkoutUrl'],
        'sessionId'     => $session['id'],
        'depositAmount' => $deposit,
    ]);

} catch (\InvalidArgumentException $e) {
    bloom_json_response(['success' => false, 'message' => $e->getMessage()], 400);
} catch (\Throwable $e) {
    error_log('create_reservation_payment_session failed: ' . $e->getMessage());

    // A short reason travels with the generic message so a failure can be traced
    // from the app screen without opening the server log. Any API key that
    // might appear in the text is masked first, and the text is capped.
    $reason = preg_replace('/\b(sk|pk|whsk)_(test|live)?_?[A-Za-z0-9]+/', '[key]', $e->getMessage());
    $reason = mb_substr(trim(preg_replace('/\s+/', ' ', (string) $reason)), 0, 200);
    // Say which return page address was used, so a "404" can be checked at a glance.
    $reason .= ' [return page: ' . ($returnBase !== '' ? $returnBase : PaymentHelper::baseUrl()) . '/templates/reservation_return.php]';

    bloom_json_response([
        'success' => false,
        'message' => 'We could not start your GCash/Maya payment. Please try again.',
        'detail'  => $reason,
    ], 502);
}
