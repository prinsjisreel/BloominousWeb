<?php
/**
 * BLOOMINOUS - Email Status Check (for the mobile app's sign-up / login screens)
 *
 * WHY THIS EXISTS
 * The app used to ask Firestore directly, while the person was still signed out:
 *   "is there a users document with this email?"      (is it a staff account?)
 *   "is there a customers document with this email?"   (is the email already taken?)
 * That forced firestore.rules to let ANYONE read users / customers documents.
 * Now the app asks THIS endpoint instead, the rules can lock those collections
 * down, and a stranger who knows an email gets back two booleans, not a profile.
 *
 * REQUEST  (POST JSON):  { "email": "someone@example.com" }
 * RESPONSE (JSON):       { "success": true, "exists": bool, "isStaff": bool, "role": string|null }
 *   exists  = a Firebase Auth account with this email exists (Auth is the real source of truth)
 *   isStaff = that account's users/{uid}.role is admin / super-admin / staff / employee / delivery
 *   role    = only filled when isStaff is true (the app shows it in its "use the Employee Portal" message)
 *
 * Uses Firebase Auth (HTTP) + the REST Firestore helper, so it needs no gRPC,
 * same approach as check_account_exists.php.
 * Fails toward "don't block": on an infrastructure error it answers
 * exists=false / isStaff=false with success=false, and the app carries on
 * (Firebase Auth itself still rejects a duplicate or a wrong password).
 */

require_once __DIR__ . '/includes/firebase_admin.php';
require_once __DIR__ . '/includes/rate_limiter.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    bloom_json_response(['success' => false, 'message' => 'Method not allowed'], 405);
}

// Stop someone scripting this to test thousands of emails.
$clientIp = bloom_get_client_ip();
if (!bloom_check_and_record_attempt('email_status_check', $clientIp, 30, 600)) {
    bloom_json_response(['success' => false, 'message' => 'Too many requests. Please wait a few minutes.'], 429);
}

$body  = bloom_json_input();
$email = filter_var(trim((string)($body['email'] ?? '')), FILTER_VALIDATE_EMAIL);
if (!$email) {
    bloom_json_response(['success' => false, 'message' => 'Invalid email format.'], 400);
}
$email = strtolower($email);

$staffRoles = ['admin', 'super-admin', 'staff', 'employee', 'delivery'];

try {
    // 1) Does a login with this email exist at all?
    try {
        $authUser = bloom_auth()->getUserByEmail($email);
    } catch (\Kreait\Firebase\Exception\Auth\UserNotFound $e) {
        bloom_json_response(['success' => true, 'exists' => false, 'isStaff' => false, 'role' => null]);
    }

    // 2) If so, is it a staff account? (users/{uid}.role is the pointer the whole system uses)
    $role = null;
    $userDoc = bloom_firestore_get_document_rest('users', $authUser->uid);
    if (is_array($userDoc) && isset($userDoc['role']) && is_string($userDoc['role'])) {
        $role = $userDoc['role'];
    }
    $isStaff = $role !== null && in_array($role, $staffRoles, true);

    bloom_json_response([
        'success' => true,
        'exists'  => true,
        'isStaff' => $isStaff,
        'role'    => $isStaff ? $role : null,
    ]);
} catch (\Throwable $e) {
    error_log('check_email_status failed: ' . $e->getMessage());
    bloom_json_response(['success' => false, 'exists' => false, 'isStaff' => false, 'role' => null,
                         'message' => 'Could not check right now.'], 200);
}
