<?php
// FILE: app/lib/supplier_markup_ext.php
// PER-PROPERTY OWN-INVENTORY PLATFORM MARKUP (Report 12.1 #1).
//
// THE PROBLEM this solves: the single `hotels` module markup (modules.markup_b2c,
// default 3%) was applied by MARKUP() to EVERY stays booking — both third-party
// inventory (where it is the platform's legitimate resale margin) AND a supplier's
// OWN hotel room (where the platform already earns via the commission withheld at
// payout). So an own-inventory room silently gained ~3% at payment with "no
// explanation" (540,000 → 556,200), and the platform double-dipped (markup + commission).
//
// THE MODEL (owner decision, 2026-12-01): PER-PROPERTY choice, applied identically
// across all three surfaces (marketplace, white-label site, management/front-desk):
//   stays.own_inventory_markup_pct:
//      NULL  → use the platform default (modules.markup_b2c / _b2b) — unchanged behaviour
//      0     → WAIVED: supplier's listed rate == guest's charge (platform earns only
//              via commission at payout)
//      N>0   → custom own-inventory markup % (overrides the platform default)
//
// This is OWN-INVENTORY only ($supplier ∈ stays/hotels). Third-party/integration
// stays keep the module markup untouched — their resale margin is legitimate.

if (!function_exists('stays_markup_ext_ensure_schema')) {
    /** Idempotently add stays.own_inventory_markup_pct (NULL = platform default). */
    function stays_markup_ext_ensure_schema($db): void
    {
        try {
            $col = $db->query("SHOW COLUMNS FROM `stays` LIKE 'own_inventory_markup_pct'")->fetch();
            if (!$col) {
                // DECIMAL(6,3) NULL: NULL=use platform default, 0.000=waived, else custom %.
                $db->query("ALTER TABLE `stays` ADD COLUMN `own_inventory_markup_pct` DECIMAL(6,3) NULL DEFAULT NULL");
            }
        } catch (\Throwable $e) {
            error_log('stays_markup_ext_ensure_schema: ' . $e->getMessage());
        }
    }
}

if (!function_exists('stays_is_own_inventory_supplier')) {
    /** True when a stays booking's supplier means OWN inventory (not a 3rd-party integration). */
    function stays_is_own_inventory_supplier($supplier): bool
    {
        return in_array(strtolower(trim((string) $supplier)), ['stays', 'hotels'], true);
    }
}

if (!function_exists('stays_own_markup_pct')) {
    /**
     * Resolve the own-inventory markup % for a property.
     * Returns:
     *   null  → no per-property override; caller should use the platform module markup
     *   float → the explicit per-property % (0.0 means WAIVED → no markup)
     * Only meaningful for own-inventory; callers gate on stays_is_own_inventory_supplier().
     */
    function stays_own_markup_pct($db, int $stayId): ?float
    {
        if ($stayId <= 0) { return null; }
        try {
            $v = $db->get('stays', 'own_inventory_markup_pct', ['id' => $stayId]);
            if ($v === null || $v === '') { return null; } // use platform default
            return max(0.0, (float) $v);
        } catch (\Throwable $e) {
            // Column missing / DB error → behave exactly as before (platform default).
            return null;
        }
    }
}

if (!function_exists('stays_own_markup_apply')) {
    /**
     * THE ENTRY POINT every own-inventory MARKUP call site routes through.
     * Given the supplier NET and the property, returns the sell price honouring the
     * per-property own-inventory markup rule — SAME result on all three surfaces.
     *
     *   $stayId     the property
     *   $net        supplier's own net/listed amount (server-computed, never client)
     *   $moduleRow  the stays module row (for the platform-default fallback via MARKUP)
     *   $currency   booking currency (markup is applied before conversion; callers pass
     *               from==to so MARKUP does no FX here)
     *
     * Returns a float sell price. Behaviour:
     *   - per-property override set → net + net*pct/100  (pct 0 ⇒ sell == net, WAIVED)
     *   - no override (null)        → fall back to the platform MARKUP() (unchanged)
     */
    function stays_own_markup_apply($db, int $stayId, float $net, $moduleRow, string $currency): float
    {
        $net = round($net, 2);
        $pct = stays_own_markup_pct($db, $stayId);
        if ($pct !== null) {
            // Explicit per-property rule set by admin. 0 ⇒ no markup (sell == net); N ⇒ +N%.
            return round($net + ($net * $pct / 100.0), 2);
        }
        // DEFAULT (owner decision, Report 12.7): own-inventory has NO platform markup. A
        // supplier selling their OWN room charges exactly their listed rate — the platform
        // does NOT silently add the hotels-module markup (that is the resale margin for
        // THIRD-PARTY inventory, which never routes through here). The platform still earns
        // via the commission withheld at payout. An admin may ADD a per-property markup by
        // setting own_inventory_markup_pct; until then the guest pays the listed net.
        // (This was the repeated "+N16,200 with no explanation" complaint: NULL used to
        // fall through to MARKUP() and apply 3%. It no longer does.)
        return $net;
    }
}
