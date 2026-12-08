<?php
/**
 * BLOOMINOUS - Set a customer's loyalty points for testing (CLI ONLY)
 *
 * Writes with the service account, so it ignores firestore.rules.
 * SAFE BY DEFAULT: without --confirm it only PRINTS what would change.
 *
 * Usage (from C:\xampp\htdocs\BLOOM):
 *   Show points and vouchers:
 *     C:\xampp\php\php.exe dev_tool\set_points.php <email or uid>
 *   Set the points to an exact number:
 *     C:\xampp\php\php.exe dev_tool\set_points.php <email or uid> set 500 --confirm
 *   Add points (use a negative number to take away):
 *     C:\xampp\php\php.exe dev_tool\set_points.php <email or uid> add 100 --confirm
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('This script only runs from the command line.');
}

ini_set('display_errors', '1');
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

// This file sits in dev_tool/, so includes/ is one folder up.
require_once dirname(__DIR__) . '/includes/firestore_rest.php';

$confirm = in_array('--confirm', $argv, true);
$args = array_values(array_filter(array_slice($argv, 1), fn($a) => $a !== '--confirm'));

$who = $args[0] ?? null;
$action = $args[1] ?? null;
$amount = $args[2] ?? null;

$usage = "Usage: php dev_tool/set_points.php <email or uid> [set|add <number>] [--confirm]\n";

if ($who === null) {
    fwrite(STDERR, $usage);
    exit(1);
}
if ($action !== null && (!in_array($action, ['set', 'add'], true) || filter_var($amount, FILTER_VALIDATE_INT) === false)) {
    fwrite(STDERR, $usage);
    exit(1);
}

try {
    // An email is turned into the account's uid, which is the customers doc id.
    $uid = strpos($who, '@') !== false ? bloom_auth()->getUserByEmail($who)->uid : $who;

    $customer = bloom_firestore_get_document_rest('customers', $uid);
    if ($customer === null) {
        fwrite(STDERR, "No customers/{$uid} document. Nothing to do.\n");
        exit(1);
    }

    $current = (int) ($customer['points'] ?? 0);
    echo "Customer: " . ($customer['email'] ?? '(no email)') . " ({$uid})\n";
    echo "Points now: {$current}\n";

    if ($action === null) {
        $vouchers = bloom_firestore_query_rest('redemptions', 'customerId', $uid);
        echo "Vouchers: " . count($vouchers) . "\n";
        foreach ($vouchers as $v) {
            $d = $v['data'];
            echo "  {$v['id']}  " . ($d['discountPercentage'] ?? '?') . "% off  " . ($d['status'] ?? '?') . "\n";
        }
        exit(0);
    }

    // Points never go below zero.
    $new = max(0, $action === 'set' ? (int) $amount : $current + (int) $amount);

    if (!$confirm) {
        echo "DRY RUN - would change points {$current} -> {$new}. Add --confirm to apply.\n";
        exit(0);
    }

    bloom_firestore_update_fields_rest('customers', $uid, ['points' => $new]);
    echo "Done. Points {$current} -> {$new}\n";
} catch (Throwable $e) {
    fwrite(STDERR, "FAILED: " . $e->getMessage() . "\n");
    exit(1);
}
