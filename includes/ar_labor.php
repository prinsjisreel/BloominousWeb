<?php
/**
 * BLOOMINOUS - AR Bouquet Labor Cost (shared server rule)
 *
 * The owner sets the labor rules in labor_settings.php. They are stored in ONE
 * Firestore document: settings/labor_config
 *
 *   {
 *     defaultLaborCost: 150,     // used on days that are NOT inside any season
 *     defaultMinOrder:  2000,    // labor is charged once the flowers reach this
 *     seasons: [
 *       { name: "Valentine's", start: "2026-02-10", end: "2026-02-15",
 *         yearly: true, laborCost: 400, minOrder: 2000 }
 *     ]
 *   }
 *
 * THE RULE (same formula in BloominousApp: lib/ar_labor.dart):
 *   1. Find the season that contains today's date (Asia/Manila). None -> use
 *      the default row.
 *   2. If the FLOWERS subtotal is below that row's minOrder -> no labor.
 *   3. Otherwise labor = that row's laborCost.
 *
 * It only applies to custom AR bouquet orders. Regular shop orders never
 * call this file.
 */

require_once __DIR__ . '/firestore_rest.php';

/** True when $mmdd ('MM-DD') is inside start..end, also for ranges that wrap past New Year. */
function bloom_labor_yearly_contains(string $mmdd, string $startMmdd, string $endMmdd): bool
{
    if ($startMmdd <= $endMmdd) {
        return $mmdd >= $startMmdd && $mmdd <= $endMmdd;
    }
    return $mmdd >= $startMmdd || $mmdd <= $endMmdd; // e.g. Dec 20 -> Jan 05
}

/** Does this saved season contain today's date ('YYYY-MM-DD')? */
function bloom_labor_season_matches(array $season, string $today): bool
{
    $start = (string) ($season['start'] ?? '');
    $end = (string) ($season['end'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
        return false; // a half-filled row is ignored
    }
    if (!empty($season['yearly'])) {
        return bloom_labor_yearly_contains(substr($today, 5), substr($start, 5), substr($end, 5));
    }
    return $today >= $start && $today <= $end;
}

/**
 * Pure calculation (no database): easy to test.
 * Returns ['laborCost' => float, 'season' => ?string].
 */
function bloom_labor_from_config(?array $config, float $flowersSubtotal, string $today): array
{
    $none = ['laborCost' => 0.0, 'season' => null];
    if ($config === null) {
        return $none;
    }

    $laborCost = (float) ($config['defaultLaborCost'] ?? 0);
    $minOrder = (float) ($config['defaultMinOrder'] ?? 0);
    $seasonName = null;

    $seasons = is_array($config['seasons'] ?? null) ? $config['seasons'] : [];
    foreach ($seasons as $season) {
        if (is_array($season) && bloom_labor_season_matches($season, $today)) {
            $laborCost = (float) ($season['laborCost'] ?? 0);
            $minOrder = (float) ($season['minOrder'] ?? 0);
            $seasonName = trim((string) ($season['name'] ?? '')) ?: 'Season';
            break; // first matching season wins
        }
    }

    if ($laborCost <= 0 || $flowersSubtotal + 0.009 < $minOrder) {
        return ['laborCost' => 0.0, 'season' => $seasonName];
    }
    return ['laborCost' => round($laborCost, 2), 'season' => $seasonName];
}

/**
 * Reads the owner's rules and computes the labor for one AR order.
 * If the rules cannot be read, labor is 0 and the order still goes through
 * (the problem is written to the server log).
 */
function bloom_compute_ar_labor(float $flowersSubtotal): array
{
    try {
        $config = bloom_firestore_get_document_by_path_rest('settings/labor_config');
    } catch (\Throwable $e) {
        error_log('ar_labor: could not read settings/labor_config: ' . $e->getMessage());
        return ['laborCost' => 0.0, 'season' => null];
    }
    $today = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format('Y-m-d');
    return bloom_labor_from_config($config, $flowersSubtotal, $today);
}
