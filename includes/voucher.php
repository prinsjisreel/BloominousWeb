<?php
/**
 * BLOOMINOUS - Reward Vouchers (shared server rule)
 *
 * A voucher is a document in `redemptions` (its id is the coupon code),
 * created when a customer spends points in the app's Rewards Catalog:
 *   { customerId, discountPercentage, status: 'active', validUntil?: 'yyyy-MM-dd' }
 *
 * THE RULE (same formula in BloominousApp: lib/voucher.dart):
 *   discount = items subtotal x percentage. Delivery is never discounted.
 *   ONE voucher per order, and each voucher works ONCE.
 *   If the promo has a required_spend, THIS order's items subtotal must reach it.
 */

require_once __DIR__ . '/firestore_rest.php';

/** Why this voucher can't be used by this customer, or null when it can. */
function bloom_voucher_problem(?array $voucher, string $uid, string $today): ?string
{
    // Same message for "missing" and "someone else's", so codes can't be probed.
    if ($voucher === null || ($voucher['customerId'] ?? null) !== $uid) {
        return 'That voucher was not found on your account.';
    }
    if (($voucher['status'] ?? null) !== 'active') {
        return 'That voucher has already been used.';
    }
    $validUntil = (string) ($voucher['validUntil'] ?? '');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $validUntil) && $today > $validUntil) {
        return 'That voucher has expired.';
    }
    $percent = $voucher['discountPercentage'] ?? null;
    if (!is_numeric($percent) || (int) $percent < 1 || (int) $percent > 100) {
        return 'That voucher is not valid.';
    }
    return null;
}

/** Minimum items subtotal from the voucher's promo (0 when it has none). */
function bloom_voucher_min_spend(array $voucher): float
{
    $promoId = (string) ($voucher['promoId'] ?? '');
    if ($promoId === '') {
        return 0.0;
    }
    $promo = bloom_firestore_get_document_rest('promos', $promoId);
    return (float) ($promo['required_spend'] ?? 0);
}

/** Peso discount, rounded to centavos. */
function bloom_voucher_discount(float $subtotal, int $percent): float
{
    return round($subtotal * $percent) / 100;
}

/** Today's date in the shop's time zone, 'yyyy-MM-dd'. */
function bloom_voucher_today(): string
{
    return (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format('Y-m-d');
}

/**
 * Marks the voucher used, inside a transaction. If two orders try to use the
 * same voucher at the same moment, only ONE gets true.
 */
function bloom_claim_voucher(string $code, string $uid): bool
{
    return bloom_firestore_transaction_rest(function (BloomRestTransaction $tx) use ($code, $uid) {
        $voucher = $tx->get('redemptions', $code);
        if (bloom_voucher_problem($voucher, $uid, bloom_voucher_today()) !== null) {
            return false;
        }
        $tx->update('redemptions', $code, ['status' => 'used', 'usedAt' => bloom_rest_now()]);
        return true;
    });
}
