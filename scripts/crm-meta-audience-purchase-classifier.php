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
 * Aligns with App\Services\Reports\NatalValidOrdersQuery (product slug 'natal',
 * created in 2026, excluding non-reactivated abortive orders) AND preserves
 * App\Services\Natal\NatalCommercialConversionPolicy for partial payments still
 * in waiting_payment (positive unreversed installment excludes the buyer).
 *
 * Non-Natal 2026 orders (birthday, maternity, kids, etc.) and Natal 2025 orders
 * NEVER trigger exclusion under this rule.
 *
 * @param array<int,array{
 *   is_natal:bool,
 *   created_2026:bool,
 *   status:?string,
 *   has_status:bool,
 *   paid_2026?:bool,
 *   valid_in_canonical_query?:?bool,
 *   has_unreversed_payment?:?bool,
 *   aborted_after_evidence?:?bool,
 *   reactivated?:?bool
 * }> $orders
 * @return array{buyer:bool,ambiguous:bool,partial_paid_waiting_payment:bool}
 */
function evyMetaAudienceClassifyNatalPurchases2026(array $orders): array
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
    $partialPaidWaiting = false;

    foreach ($orders as $order) {
        $isNatal = ($order['is_natal'] ?? false) === true;
        $created2026 = ($order['created_2026'] ?? false) === true;
        // Other products in 2026 and prior-season Natal orders (e.g. Natal 2025)
        // never exclude the customer from the Natal 2026 remarketing list.
        if (!$isNatal || !$created2026) {
            continue;
        }

        if (($order['has_status'] ?? false) !== true) {
            $ambiguous = true;
            continue;
        }

        $status = (string) ($order['status'] ?? '');
        $canonicalValid = $order['valid_in_canonical_query'] ?? null;
        $reactivated = ($order['reactivated'] ?? false) === true;
        $abortedAfterEvidence = ($order['aborted_after_evidence'] ?? false) === true;
        $hasUnreversedPayment = array_key_exists('has_unreversed_payment', $order) && $order['has_unreversed_payment'] !== null
            ? $order['has_unreversed_payment'] === true
            : (($order['paid_2026'] ?? false) === true);

        if ($canonicalValid === true) {
            $buyer = true;
            continue;
        }

        if (isset($reversed[$status])) {
            // Follow canonical NatalValidOrdersQuery rule: cancelled/refunded/chargeback
            // orders are NOT valid purchases unless reactivated by later commercial evidence.
            if ($reactivated) {
                $buyer = true;
            }
            continue;
        }

        if (isset($paidOrFulfilled[$status])) {
            if ($abortedAfterEvidence && !$reactivated) {
                continue;
            }
            $buyer = true;
            continue;
        }

        if (isset($pending[$status])) {
            // Partial payment still in waiting_payment counts as a valid Natal buyer
            // per NatalCommercialConversionPolicy unless superseded by an abortive event.
            if ($hasUnreversedPayment && !$abortedAfterEvidence) {
                $buyer = true;
                $partialPaidWaiting = true;
            }
            continue;
        }

        // Unknown/unrecognized order status on a 2026 Natal order: quarantine identity.
        $ambiguous = true;
    }

    return [
        'buyer' => $buyer,
        'ambiguous' => $ambiguous,
        'partial_paid_waiting_payment' => $partialPaidWaiting,
    ];
}
