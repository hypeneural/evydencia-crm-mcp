<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/scripts/crm-meta-audience-purchase-classifier.php';

function verifyNatalDecision(
    string $name,
    array $orders,
    array $expectedPartial,
    bool $canonicalQueryAvailable = true
): void {
    $result = evyMetaAudienceClassifyNatalPurchases2026($orders, $canonicalQueryAvailable);
    foreach ($expectedPartial as $k => $v) {
        if (($result[$k] ?? null) !== $v) {
            fwrite(STDERR, "FAIL [{$name}] key={$k}: got " . json_encode($result[$k] ?? null)
                . " expected " . json_encode($v) . " full=" . json_encode($result) . "\n");
            exit(1);
        }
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
        'valid_in_canonical_query' => true,
        'has_unreversed_payment' => false,
        'had_historical_abortive' => false,
    ], $overrides);
}

// 1. Cliente sem compra Natal 2026 entra
verifyNatalDecision('T01: no orders -> eligible', [], ['buyer' => false, 'ambiguous' => false]);

// 2. Comprador Natal 2025 entra (mesmo com parcela paga em 2026)
verifyNatalDecision('T02a: Natal 2025 completed -> eligible', [
    natalOrder(['is_natal' => true, 'created_2026' => false, 'status' => 'order_completed', 'paid_2026' => false]),
], ['buyer' => false, 'ambiguous' => false]);
verifyNatalDecision('T02b: Natal 2025 paid in 2026 -> eligible', [
    natalOrder(['is_natal' => true, 'created_2026' => false, 'status' => 'order_completed', 'paid_2026' => true]),
], ['buyer' => false, 'ambiguous' => false]);

// 3 & 4. Comprador de aniversario / outro produto em 2026 entra
verifyNatalDecision('T03: 2026 birthday confirmed -> eligible', [
    natalOrder(['is_natal' => false, 'created_2026' => true, 'status' => 'payment_confirmed', 'paid_2026' => true]),
], ['buyer' => false, 'ambiguous' => false]);
verifyNatalDecision('T04: 2026 maternity completed -> eligible', [
    natalOrder(['is_natal' => false, 'created_2026' => true, 'status' => 'order_completed', 'paid_2026' => true]),
], ['buyer' => false, 'ambiguous' => false]);

// 5. Pagamento parcial realmente valido ainda em waiting_payment -> sai como adicional
verifyNatalDecision('T05: Natal 2026 valid partial payment in waiting_payment -> excluded', [
    natalOrder([
        'status' => 'waiting_payment',
        'paid_2026' => true,
        'has_unreversed_payment' => true,
        'valid_in_canonical_query' => false,
    ]),
], ['buyer' => true, 'canonical_buyer' => false, 'partial_paid_waiting_payment' => true, 'ambiguous' => false]);

// 5b. Pagamento em waiting_payment MAS abortado depois (has_unreversed_payment=false) -> NAO vira comprador
verifyNatalDecision('T05b: Natal 2026 waiting_payment with reversed payment -> eligible', [
    natalOrder([
        'status' => 'waiting_payment',
        'paid_2026' => true,
        'has_unreversed_payment' => false,
        'valid_in_canonical_query' => false,
    ]),
], ['buyer' => false, 'partial_paid_waiting_payment' => false, 'ambiguous' => false]);

// 6. Comprador Natal 2026 sem sessao agendada (canonico) -> sai
verifyNatalDecision('T06: Natal 2026 unscheduled canonical -> excluded', [
    natalOrder(['status' => 'payment_confirmed', 'valid_in_canonical_query' => true]),
], ['buyer' => true, 'canonical_buyer' => true, 'ambiguous' => false]);

// 7. Comprador Natal 2026 com sessao realizada (canonico) -> sai
verifyNatalDecision('T07: Natal 2026 session realized canonical -> excluded', [
    natalOrder(['status' => 'order_completed', 'valid_in_canonical_query' => true]),
], ['buyer' => true, 'canonical_buyer' => true, 'ambiguous' => false]);

// 8a. Aborto sem reativacao valida -> cancelled_orders=1, nao comprador
verifyNatalDecision('T08a: order_aborted without reactivation -> eligible + cancelled counter', [
    natalOrder(['status' => 'order_aborted', 'paid_2026' => false, 'valid_in_canonical_query' => false, 'had_historical_abortive' => true]),
], ['buyer' => false, 'ambiguous' => false, 'cancelled_orders' => 1, 'reactivated_orders' => 0]);

// 8b. Estorno com pagamento historico -> refunded_orders=1, nao comprador
verifyNatalDecision('T08b: payment_refunded with historical payment -> eligible + refunded counter', [
    natalOrder(['status' => 'payment_refunded', 'paid_2026' => true, 'has_unreversed_payment' => false, 'valid_in_canonical_query' => false, 'had_historical_abortive' => true]),
], ['buyer' => false, 'ambiguous' => false, 'refunded_orders' => 1]);

// 8c. Chargeback com pagamento historico -> refunded_orders=1, nao comprador
verifyNatalDecision('T08c: payment_chargeback with historical payment -> eligible + refunded counter', [
    natalOrder(['status' => 'payment_chargeback', 'paid_2026' => true, 'has_unreversed_payment' => false, 'valid_in_canonical_query' => false, 'had_historical_abortive' => true]),
], ['buyer' => false, 'ambiguous' => false, 'refunded_orders' => 1]);

// 8d. Pedido abortado e reativado (aprovado pela consulta canonica) -> buyer=true, reactivated_orders=1
verifyNatalDecision('T08d: aborted then reactivated canonical -> excluded + reactivated counter', [
    natalOrder(['status' => 'payment_confirmed', 'valid_in_canonical_query' => true, 'had_historical_abortive' => true]),
], ['buyer' => true, 'canonical_buyer' => true, 'reactivated_orders' => 1, 'divergences' => 0]);

// Phase 5 / Correction 5.1 CRITICAL REGRESSION:
// Pedido rejeitado pela consulta canonica, mas com status aparentemente comercial ->
// JAMAIS promover automaticamente a comprador! Registrar divergencia + quarentena (ambiguous=true).
verifyNatalDecision('P5_R1: canonical rejected despite payment_confirmed status -> NOT buyer, divergence + quarantine', [
    natalOrder(['status' => 'payment_confirmed', 'valid_in_canonical_query' => false, 'paid_2026' => false]),
], ['buyer' => false, 'canonical_buyer' => false, 'divergences' => 1, 'ambiguous' => true, 'ambiguous_orders' => 1]);

verifyNatalDecision('P5_R2: canonical rejected despite order_completed status -> NOT buyer, divergence + quarantine', [
    natalOrder(['status' => 'order_completed', 'valid_in_canonical_query' => false, 'paid_2026' => true]),
], ['buyer' => false, 'divergences' => 1, 'ambiguous' => true]);

// Phase 5 / Correction 5.2: absence of canonical query -> historical abortive with commercial status quarantined
verifyNatalDecision('P5_R3: canonical absent + historical abortive -> quarantined', [
    natalOrder(['status' => 'payment_confirmed', 'valid_in_canonical_query' => null, 'had_historical_abortive' => true]),
], ['buyer' => false, 'divergences' => 1, 'ambiguous' => true], false);

// Edge: missing status / unknown status -> quarantined
verifyNatalDecision('T_EDGE1: missing status -> quarantined', [
    natalOrder(['has_status' => false, 'status' => null, 'valid_in_canonical_query' => false]),
], ['buyer' => false, 'ambiguous' => true, 'ambiguous_orders' => 1]);
verifyNatalDecision('T_EDGE2: unknown status -> quarantined', [
    natalOrder(['status' => 'unexpected_state', 'valid_in_canonical_query' => false]),
], ['buyer' => false, 'ambiguous' => true, 'ambiguous_orders' => 1]);

fwrite(STDOUT, "META_AUDIENCE_NATAL_ONLY_CLASSIFIER: 18/18 Phase 5 synthetic cases PASS\n");
