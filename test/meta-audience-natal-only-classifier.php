<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/scripts/crm-meta-audience-purchase-classifier.php';

function verifyNatalDecision(
    string $name,
    array $orders,
    bool $buyer,
    bool $ambiguous,
    bool $partialPaidWaiting = false
): void {
    $result = evyMetaAudienceClassifyNatalPurchases2026($orders);
    $expected = [
        'buyer' => $buyer,
        'ambiguous' => $ambiguous,
        'partial_paid_waiting_payment' => $partialPaidWaiting,
    ];
    if ($result !== $expected) {
        fwrite(STDERR, "FAIL [{$name}]: got " . json_encode($result) . " expected " . json_encode($expected) . "\n");
        exit(1);
    }
}

function natalOrder(array $overrides = []): array
{
    return array_merge([
        'is_natal' => true,
        'created_2026' => true,
        'status' => 'payment_confirmed',
        'has_status' => true,
        'paid_2026' => false,
        'valid_in_canonical_query' => null,
        'has_unreversed_payment' => null,
        'aborted_after_evidence' => false,
        'reactivated' => false,
    ], $overrides);
}

// 1. Cliente sem compra Natal 2026 entra
verifyNatalDecision('T01: no orders -> eligible', [], false, false);

// 2. Comprador Natal 2025 entra (mesmo com parcela paga em 2026!)
verifyNatalDecision('T02a: Natal 2025 completed -> eligible', [
    natalOrder(['is_natal' => true, 'created_2026' => false, 'status' => 'order_completed', 'paid_2026' => false]),
], false, false);
verifyNatalDecision('T02b: Natal 2025 paid installment in 2026 -> eligible', [
    natalOrder(['is_natal' => true, 'created_2026' => false, 'status' => 'order_completed', 'paid_2026' => true]),
], false, false);

// 3. Comprador de aniversario em 2026 entra
verifyNatalDecision('T03: 2026 birthday order confirmed -> eligible', [
    natalOrder(['is_natal' => false, 'created_2026' => true, 'status' => 'payment_confirmed', 'paid_2026' => true]),
], false, false);

// 4. Comprador de outro produto em 2026 entra (gestante/infantil)
verifyNatalDecision('T04: 2026 maternity/kids order completed -> eligible', [
    natalOrder(['is_natal' => false, 'created_2026' => true, 'status' => 'order_completed', 'paid_2026' => true]),
], false, false);

// 5. Comprador Natal 2026 com pagamento parcial valido sai (inclusive ainda em waiting_payment)
verifyNatalDecision('T05: Natal 2026 partial paid still waiting_payment -> excluded', [
    natalOrder([
        'status' => 'waiting_payment',
        'paid_2026' => true,
        'has_unreversed_payment' => true,
        'valid_in_canonical_query' => false,
    ]),
], true, false, true);

// 6. Comprador Natal 2026 sem sessao agendada sai (payment_confirmed / session_schedule)
verifyNatalDecision('T06a: Natal 2026 payment_confirmed unscheduled -> excluded', [
    natalOrder(['status' => 'payment_confirmed', 'valid_in_canonical_query' => true]),
], true, false);
verifyNatalDecision('T06b: Natal 2026 session_schedule unscheduled -> excluded', [
    natalOrder(['status' => 'session_schedule', 'valid_in_canonical_query' => true]),
], true, false);

// 7. Comprador Natal 2026 com sessao realizada sai
verifyNatalDecision('T07a: Natal 2026 session_schedule_confirmed -> excluded', [
    natalOrder(['status' => 'session_schedule_confirmed', 'valid_in_canonical_query' => true]),
], true, false);
verifyNatalDecision('T07b: Natal 2026 order_completed -> excluded', [
    natalOrder(['status' => 'order_completed', 'valid_in_canonical_query' => true]),
], true, false);

// 8. Pedido Natal cancelado ou estornado segue regra comercial canonica
verifyNatalDecision('T08a: Natal 2026 order_aborted unpaid -> eligible', [
    natalOrder(['status' => 'order_aborted', 'paid_2026' => false, 'valid_in_canonical_query' => false]),
], false, false);
verifyNatalDecision('T08b: Natal 2026 payment_refunded not reactivated -> eligible', [
    natalOrder(['status' => 'payment_refunded', 'paid_2026' => true, 'has_unreversed_payment' => false, 'valid_in_canonical_query' => false]),
], false, false);
verifyNatalDecision('T08c: Natal 2026 payment_chargeback not reactivated -> eligible', [
    natalOrder(['status' => 'payment_chargeback', 'paid_2026' => true, 'has_unreversed_payment' => false, 'valid_in_canonical_query' => false]),
], false, false);
verifyNatalDecision('T08d: Natal 2026 aborted then reactivated -> excluded', [
    natalOrder(['status' => 'payment_confirmed', 'reactivated' => true, 'valid_in_canonical_query' => true]),
], true, false);
verifyNatalDecision('T08e: Natal 2026 waiting_payment unpaid -> eligible', [
    natalOrder(['status' => 'waiting_payment', 'paid_2026' => false, 'has_unreversed_payment' => false]),
], false, false);

// Quarantine edge cases: missing/unknown status on Natal 2026 order
verifyNatalDecision('T_EDGE1: Natal 2026 missing status -> quarantined', [
    natalOrder(['has_status' => false, 'status' => null]),
], false, true);
verifyNatalDecision('T_EDGE2: Natal 2026 unknown status -> quarantined', [
    natalOrder(['status' => 'custom_unexpected_status']),
], false, true);
// Non-Natal order with unknown status does NOT quarantine Natal-only rule
verifyNatalDecision('T_EDGE3: Non-Natal 2026 unknown status ignored by Natal-only rule', [
    natalOrder(['is_natal' => false, 'status' => 'custom_unexpected_status']),
], false, false);

fwrite(STDOUT, "META_AUDIENCE_NATAL_ONLY_CLASSIFIER: 18/18 synthetic cases PASS\n");
