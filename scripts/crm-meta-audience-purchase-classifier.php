<?php
declare(strict_types=1);

/**
 * Pure commercial decision for Meta 2026 audience exclusion.
 * Mirrors App\\Enums\\OrderStatus, but NEVER mutates the CRM or trusts a
 * 'waiting_payment' order without a positive paid installment.
 *
 * @param array<int,array{status:?string,has_status:bool,created_2026:bool,paid_2026:bool}> $orders
 * @return array{buyer:bool,ambiguous:bool}
 */
function evyMetaAudienceClassifyPurchases2026(array $orders): array
{
    $paidOrFulfilled = array_fill_keys([
        'payment_confirmed', 'session_schedule', 'session_schedule_confirmed',
        'selection_schedule', 'selection_schedule_confirmed',
        'waiting_product_retrieve', 'product_retrieve_confirmed', 'order_completed',
    ], true);
    $reversed = array_fill_keys([
        'order_aborted', 'payment_chargeback', 'payment_refunded',
    ], true);
    $pending = ['waiting_payment' => true, 'order_created' => true];

    $buyer = false;
    $ambiguous = false;
    foreach ($orders as $order) {
        if (($order['has_status'] ?? false) !== true) {
            $ambiguous = true;
            continue;
        }
        $status = (string)($order['status'] ?? '');
        $paid = ($order['paid_2026'] ?? false) === true;
        $created = ($order['created_2026'] ?? false) === true;

        if (isset($reversed[$status])) {
            // Even a refunded 2026 transaction is a commercial relationship:
            // quarantine its identity pending operator/legal policy review.
            if ($paid) $ambiguous = true;
            continue;
        }
        if ($paid && (isset($paidOrFulfilled[$status]) || isset($pending[$status]))) {
            $buyer = true;
            continue;
        }
        if ($created && isset($paidOrFulfilled[$status])) {
            $buyer = true;
            continue;
        }
        if ($paid || !isset($pending[$status])) $ambiguous = true;
    }
    return ['buyer' => $buyer, 'ambiguous' => $ambiguous];
}

/**
 * Pure commercial decision for Meta Natal 2026 ONLY audience exclusion
 * (ANY_VALID_NATAL_PURCHASE_2026).
 *
 * Canonical authority rules (Phase 5 / Correction 5.1):
 *  - When $canonicalQueryAvailable is true, App\Services\Reports\NatalValidOrdersQuery
 *    is the PRIMARY authority for valid Natal 2026 orders (valid_in_canonical_query === true).
 *  - If NatalValidOrdersQuery REJECTED an order (valid_in_canonical_query === false):
 *      * ONLY explicit partial-payment waiting_payment/order_created orders with a
 *        positive UNREVERSED installment (has_unreversed_payment === true) are promoted
 *        as additional valid buyers (matching NatalCommercialConversionPolicy).
 *      * Cancelled (order_aborted), refunded (payment_refunded), and chargeback
 *        (payment_chargeback) orders stay non-buyers (tracked in cancelled/refunded counts).
 *      * An order with an apparently commercial status (e.g. payment_confirmed,
 *        order_completed) REJECTED by NatalValidOrdersQuery is NEVER auto-promoted to buyer:
 *        it is logged as a divergence and quarantined (ambiguous = true) for that identity.
 *  - Non-Natal 2026 orders (birthday, maternity, kids, etc.) and prior-season Natal
 *    orders (e.g. Natal 2025) are ignored by this rule and NEVER exclude the customer.
 *
 * @param array<int,array{
 *   is_natal:bool,
 *   created_2026:bool,
 *   status:?string,
 *   has_status:bool,
 *   paid_2026?:bool,
 *   valid_in_canonical_query?:?bool,
 *   has_unreversed_payment?:?bool,
 *   had_historical_abortive?:?bool
 * }> $orders
 * @return array{
 *   buyer:bool,
 *   ambiguous:bool,
 *   canonical_buyer:bool,
 *   partial_paid_waiting_payment:bool,
 *   divergences:int,
 *   ambiguous_orders:int,
 *   cancelled_orders:int,
 *   refunded_orders:int,
 *   reactivated_orders:int
 * }
 */
function evyMetaAudienceClassifyNatalPurchases2026(array $orders, bool $canonicalQueryAvailable = true): array
{
    $paidOrFulfilled = array_fill_keys([
        'payment_confirmed', 'session_schedule', 'session_schedule_confirmed',
        'selection_schedule', 'selection_schedule_confirmed',
        'waiting_product_retrieve', 'product_retrieve_confirmed', 'order_completed',
    ], true);
    $cancelled = ['order_aborted' => true];
    $refunded = ['payment_chargeback' => true, 'payment_refunded' => true];
    $pending = ['waiting_payment' => true, 'order_created' => true];

    $buyer = false;
    $ambiguous = false;
    $canonicalBuyer = false;
    $partialPaidWaiting = false;
    $divergences = 0;
    $ambiguousOrders = 0;
    $cancelledOrders = 0;
    $refundedOrders = 0;
    $reactivatedOrders = 0;

    foreach ($orders as $order) {
        $isNatal = ($order['is_natal'] ?? false) === true;
        $created2026 = ($order['created_2026'] ?? false) === true;
        if (!$isNatal || !$created2026) {
            continue;
        }

        if (($order['has_status'] ?? false) !== true) {
            $ambiguous = true;
            $ambiguousOrders++;
            continue;
        }

        $status = (string) ($order['status'] ?? '');
        $canonicalValid = $order['valid_in_canonical_query'] ?? null;
        $hadHistoricalAbortive = ($order['had_historical_abortive'] ?? false) === true;
        $hasUnreversedPayment = ($order['has_unreversed_payment'] ?? false) === true;

        // 1. Canonical query authority (when available)
        if ($canonicalQueryAvailable) {
            if ($canonicalValid === true) {
                $buyer = true;
                $canonicalBuyer = true;
                if ($hadHistoricalAbortive) {
                    $reactivatedOrders++;
                }
                continue;
            }
            if ($canonicalValid === false) {
                if (isset($cancelled[$status])) {
                    $cancelledOrders++;
                    continue;
                }
                if (isset($refunded[$status])) {
                    $refundedOrders++;
                    continue;
                }
                if (isset($pending[$status])) {
                    // Explicit partial-payment complement (NatalCommercialConversionPolicy)
                    if ($hasUnreversedPayment) {
                        $buyer = true;
                        $partialPaidWaiting = true;
                    }
                    continue;
                }
                if (isset($paidOrFulfilled[$status])) {
                    // NEVER silently promote a commercial-looking order that the
                    // canonical query rejected! Record divergence & quarantine identity.
                    $divergences++;
                    $ambiguous = true;
                    $ambiguousOrders++;
                    continue;
                }
                // Unknown status on a rejected Natal 2026 order -> quarantine
                $ambiguous = true;
                $ambiguousOrders++;
                continue;
            }
            // Canonical query available but valid_in_canonical_query omitted -> fail-safe quarantine
            $ambiguous = true;
            $ambiguousOrders++;
            continue;
        }

        // 2. Fallback diagnostic classification when canonical query is absent.
        // Note: crm-meta-audience-read.php marks purchases_natal_2026_complete = false
        // whenever canonicalQueryAvailable is false, so Natal-only export stays fail-closed.
        if (isset($cancelled[$status])) {
            $cancelledOrders++;
            continue;
        }
        if (isset($refunded[$status])) {
            $refundedOrders++;
            continue;
        }
        if (isset($pending[$status])) {
            if ($hasUnreversedPayment) {
                $buyer = true;
                $partialPaidWaiting = true;
            }
            continue;
        }
        if (isset($paidOrFulfilled[$status])) {
            if ($hadHistoricalAbortive) {
                $divergences++;
                $ambiguous = true;
                $ambiguousOrders++;
                continue;
            }
            $buyer = true;
            continue;
        }
        $ambiguous = true;
        $ambiguousOrders++;
    }

    return [
        'buyer' => $buyer,
        'ambiguous' => $ambiguous,
        'canonical_buyer' => $canonicalBuyer,
        'partial_paid_waiting_payment' => $partialPaidWaiting,
        'divergences' => $divergences,
        'ambiguous_orders' => $ambiguousOrders,
        'cancelled_orders' => $cancelledOrders,
        'refunded_orders' => $refundedOrders,
        'reactivated_orders' => $reactivatedOrders,
    ];
}
