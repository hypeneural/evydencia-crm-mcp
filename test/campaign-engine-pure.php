<?php
declare(strict_types=1);

/**
 * Pure PHP Unit Tests for Universal Campaign Engine (zero Laravel/DB required).
 * Safe to run in CI on any PHP 8.2+ runtime without private CRM dependencies.
 */

require_once __DIR__ . '/../scripts/lib/campaigns/campaign-pagination.php';
require_once __DIR__ . '/../scripts/lib/campaigns/campaign-resolver.php';
require_once __DIR__ . '/../scripts/lib/campaigns/campaign-identity-resolver.php';
require_once __DIR__ . '/../scripts/lib/campaigns/campaign-evidence-projector.php';
require_once __DIR__ . '/../scripts/lib/campaigns/campaign-purchase-filter.php';

$passed = 0;
$failed = 0;

function tAssert(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        return;
    }
    $failed++;
    fwrite(STDERR, "FAIL: {$label}\n");
}

function tAssertThrows(callable $fn, string $expectedCode, string $label): void
{
    global $passed, $failed;
    try {
        $fn();
        $failed++;
        fwrite(STDERR, "FAIL (no exception thrown): {$label}\n");
    } catch (Throwable $e) {
        if ($e->getMessage() === $expectedCode) {
            $passed++;
        } else {
            $failed++;
            fwrite(STDERR, "FAIL (expected '{$expectedCode}', got '{$e->getMessage()}'): {$label}\n");
        }
    }
}

// 1. NFKD text normalization & diacritics
tAssert(evyNormalizeCampaignText('Proposta Natal 2024 — São José!') === 'proposta natal 2024 sao jose', 'NFKD folds accents and punctuation');
tAssert(evyNormalizeCampaignText('  CONCEIÇÃO   Álvares  ') === 'conceicao alvares', 'NFKD trims and collapses spaces');
tAssert(evyNormalizeCampaignText(null) === '', 'NFKD handles null');

// 2. 5-tier campaign evidence classifier
$cFlow = evyClassifyCampaignRecord([
    'campaign_id' => 415,
    'name' => 'Proposta Natal 2026 - Sem Nome',
    'product_slug' => 'natal-2026',
    'communication_class' => 'marketing',
    'in_proposal_flow' => true,
    'observed_years' => [2025, 2026],
]);
tAssert($cFlow['category'] === 'proposal' && $cFlow['evidence_tier'] === 1, 'Tier 1 confirmed proposal via proposal_flow');
tAssert($cFlow['is_proposal_confirmed'] === true, 'Tier 1 is_proposal_confirmed');
tAssert($cFlow['product_family'] === 'natal', 'Detects natal product family');

$cLead = evyClassifyCampaignRecord([
    'campaign_id' => 293,
    'name' => 'Natal 2024 - Proposta',
    'lead_integration' => 1,
    'observed_years' => [2024, 2025],
]);
tAssert($cLead['category'] === 'proposal' && $cLead['evidence_reason'] === 'confirmed_lead_integration', 'Tier 2 confirmed_lead_integration');
tAssert($cLead['is_proposal_confirmed'] === true, 'Tier 2 is_proposal_confirmed');
tAssert($cLead['season_confidence'] === 'medium_multi_year_reused', 'Detects multi-year reuse confidence on #293');

$cBilling = evyClassifyCampaignRecord([
    'campaign_id' => 111,
    'name' => 'Cobrança Boleto Proposta Vencida',
    'observed_years' => [2025],
]);
tAssert($cBilling['category'] === 'billing_ruler', 'Billing exclusion overrides textual proposta keyword');
tAssert($cBilling['is_proposal_confirmed'] === false && $cBilling['is_proposal_candidate'] === false, 'Billing is neither confirmed nor candidate');

$cOp = evyClassifyCampaignRecord([
    'campaign_id' => 112,
    'name' => 'Lembrete Sessão Agendada Natal 2026',
    'communication_class' => 'operational',
    'observed_years' => [2026],
]);
tAssert($cOp['category'] === 'operational_notification', 'Operational communication classified operational_notification');

$cPilot = evyClassifyCampaignRecord([
    'campaign_id' => 113,
    'name' => 'Teste Piloto Proposta Natal 2026',
    'observed_years' => [2026],
]);
tAssert($cPilot['category'] === 'pilot_or_test', 'Pilot/test excluded from commercial proposals');

$cCand = evyClassifyCampaignRecord([
    'campaign_id' => 114,
    'name' => 'Campanha Orçamento Dia das Mães 2025',
    'observed_years' => [2025],
]);
tAssert($cCand['category'] === 'proposal_candidate', 'Textual-only orcamento classified as proposal_candidate');
tAssert($cCand['is_proposal_confirmed'] === false && $cCand['is_proposal_candidate'] === true, 'Candidate separated from confirmed');

$cBlast = evyClassifyCampaignRecord([
    'campaign_id' => 115,
    'name' => 'Disparo Black Friday VIP 2025',
    'observed_years' => [2025],
]);
tAssert($cBlast['category'] === 'marketing_blast', 'Disparo marketing campaign classified marketing_blast');

$cGen = evyClassifyCampaignRecord([
    'campaign_id' => 116,
    'name' => 'Campanha Especial Outono 2025',
    'observed_years' => [2025],
]);
tAssert($cGen['category'] === 'general_campaign', 'General campaign classified general_campaign');

// 3. BRT half-open [start, end) time windows & year boundary
$tw2024 = evyCampaignBuildTimeWindows(['ano' => 2024], new DateTimeImmutable('2026-11-30 15:00:00', evyCampaignTimezone()));
tAssert($tw2024['has_window'] === true, 'Year 2024 builds time window');
tAssert(evyCampaignTimestampInRanges('2024-12-31 23:59:59', $tw2024['ranges']) === true, 'BRT 2024-12-31 23:59:59 in 2024');
tAssert(evyCampaignTimestampInRanges('2025-01-01 00:00:00', $tw2024['ranges']) === false, 'BRT 2025-01-01 00:00:00 excluded from 2024 (half-open)');
tAssert(evyCampaignTimestampInRanges('2024-01-01 00:00:00', $tw2024['ranges']) === true, 'BRT 2024-01-01 00:00:00 included in 2024');

$twHoje = evyCampaignBuildTimeWindows(['hoje' => true], new DateTimeImmutable('2026-11-30 15:00:00', evyCampaignTimezone()));
tAssert($twHoje['ranges'][0]['start'] === '2026-11-30 00:00:00' && $twHoje['ranges'][0]['end'] === '2026-12-01 00:00:00', 'hoje=true builds BRT day [00:00, next 00:00)');

tAssertThrows(
    static fn () => evyCampaignBuildTimeWindows(['data_inicio' => '2026-12-10', 'data_fim' => '2026-12-01']),
    'campaign_invalid_date_range',
    'Rejects inverted date range'
);

// 4. HMAC-SHA256 Cursor Security & Tamper Detection
$secret = str_repeat('s', 43);
$fh = evyCampaignFiltersHash('campaigns.contacts', ['ano' => 2026, 'produto' => 'natal']);
$cursor = evyCampaignEncodeCursor([
    'v' => 1,
    'op' => '2',
    'act' => 'campaigns.contacts',
    'fh' => $fh,
    'as_of' => '2026-11-30 15:00:00',
    'ts' => '2026-11-30 10:15:22',
    'sr' => 1,
    'id' => 50001,
    'exp' => 1796001800,
], $secret);

$decoded = evyCampaignDecodeCursor($cursor, $secret, '2', 'campaigns.contacts', $fh, 1796000100);
tAssert($decoded['id'] === 50001 && $decoded['ts'] === '2026-11-30 10:15:22', 'Valid cursor decodes accurately');

tAssertThrows(
    static fn () => evyCampaignDecodeCursor($cursor . 'x', $secret, '2', 'campaigns.contacts', $fh, 1796000100),
    'campaign_cursor_invalid',
    'Rejects tampered cursor signature'
);
tAssertThrows(
    static fn () => evyCampaignDecodeCursor($cursor, $secret, '7', 'campaigns.contacts', $fh, 1796000100),
    'campaign_cursor_operator_mismatch',
    'Rejects cross-operator cursor reuse'
);
tAssertThrows(
    static fn () => evyCampaignDecodeCursor($cursor, $secret, '2', 'campaigns.proposals', $fh, 1796000100),
    'campaign_cursor_invalid',
    'Rejects cross-action cursor reuse'
);
tAssertThrows(
    static fn () => evyCampaignDecodeCursor($cursor, $secret, '2', 'campaigns.contacts', 'differenthash1234', 1796000100),
    'campaign_cursor_filter_mismatch',
    'Rejects filter-changed cursor reuse'
);
tAssertThrows(
    static fn () => evyCampaignDecodeCursor($cursor, $secret, '2', 'campaigns.contacts', $fh, 1796005000),
    'campaign_cursor_expired',
    'Rejects expired cursor'
);

// 5. Name provenance & dedupe-before-limit
$nr = evyCampaignResolveName([
    'customer_name' => 'Ana Paula Exemplo',
    'proposal_name' => 'Ana',
    'contact_name' => 'Ana P',
    'lead_name' => null,
]);
tAssert($nr['name'] === 'Ana Paula Exemplo' && $nr['name_source'] === 'customer_verified', 'Name provenance prefers verified customer');
tAssert(count($nr['name_divergences']) === 2, 'Records nominal divergences without overwriting');

$nrFallback = evyCampaignResolveName(['customer_name' => null, 'proposal_name' => null, 'contact_name' => null, 'lead_name' => 'Lead Teste']);
tAssert($nrFallback['name'] === 'Lead Teste' && $nrFallback['name_source'] === 'lead', 'Falls back to lead_name cleanly');

$dedupeRows = [
    ['_phone_e164' => '+5548999990001', '_customer_id' => 10, '_identity_status' => 'verified', '_sort_ts' => '2026-11-30 12:00:00', '_source_rank' => 1, '_row_id' => 2],
    ['_phone_e164' => '+5548999990001', '_customer_id' => 10, '_identity_status' => 'verified', '_sort_ts' => '2026-11-29 12:00:00', '_source_rank' => 1, '_row_id' => 1],
    ['_phone_e164' => '+5548999990002', '_customer_id' => null, '_identity_status' => 'ambiguous_shared_phone', '_sort_ts' => '2026-11-30 11:00:00', '_source_rank' => 1, '_row_id' => 4],
    ['_phone_e164' => '+5548999990002', '_customer_id' => null, '_identity_status' => 'ambiguous_shared_phone', '_sort_ts' => '2026-11-28 11:00:00', '_source_rank' => 1, '_row_id' => 3],
];
$dExact = evyCampaignDeduplicateRows($dedupeRows, 'exact_phone');
tAssert(count($dExact) === 2 && $dExact[0]['_occurrences'] === 2, 'exact_phone collapses duplicate phone rows and counts occurrences');
$dVerified = evyCampaignDeduplicateRows($dedupeRows, 'verified_identity');
tAssert(count($dVerified) === 3, 'verified_identity collapses verified customer but NEVER collapses ambiguous shared phone');
$dNone = evyCampaignDeduplicateRows($dedupeRows, 'none');
tAssert(count($dNone) === 4, 'none keeps all raw rows');

// 6. Strict 3-state purchase evaluation
$pUnknown = evyCampaignEvaluateCustomerPurchase(null, true, [], false, '2024-11-10 10:00:00');
tAssert($pUnknown['purchased'] === null && $pUnknown['orders_count'] === null, 'Null customer_id yields strict null purchased (never false!)');

$pNoBuy = evyCampaignEvaluateCustomerPurchase(10, true, [], false, '2024-11-10 10:00:00');
tAssert($pNoBuy['purchased'] === false && $pNoBuy['orders_count'] === 0, 'Verified customer with 0 valid orders yields false');

$pBoughtAfter = evyCampaignEvaluateCustomerPurchase(
    10,
    true,
    [['order_id' => 9001, 'created_at' => '2026-10-15 14:00:00', 'product_slug' => 'natal']],
    false,
    '2024-11-10 10:00:00'
);
tAssert($pBoughtAfter['purchased'] === true && $pBoughtAfter['purchased_after_proposal'] === true, 'Verified buyer after proposal date');

// 7. Honest delivery evidence (pre-2026-08-13 & provider_recipient mismatch)
$evPre = evyCampaignSummarizeContactEvidence(
    [],
    ['input_e164' => '+5548999990001', 'variants_e164' => ['+5548999990001']],
    null,
    true,
    '2024-11-15 10:00:00',
    true
);
tAssert($evPre['delivery_state'] === 'unknown' && $evPre['coverage'] === 'partial' && $evPre['legacy_stage_completed'] === true && $evPre['delivered'] === null, 'Pre-2026-08-13 stage-only contact is unknown/partial and never delivered');

$evMismatch = evyCampaignSummarizeContactEvidence(
    [(object) [
        'item_id' => 1,
        'delivery_id' => 10,
        'stage_id' => 563,
        'channel' => 'whatsapp',
        'delivery_channel' => 'whatsapp',
        'provider' => 'zapi',
        'status' => 'delivered',
        'delivery_status' => 'delivered',
        'outbox_status' => 'sent',
        'provider_recipient' => '5548911112222', // DIFFERENT recipient!
        'provider_message_id' => 'msg-1',
        'sent_at' => '2026-10-01 09:59:58',
        'accepted_at' => '2026-10-01 10:00:00',
        'delivered_at' => '2026-10-01 10:00:05',
        'read_at' => null,
        'failed_at' => null,
    ]],
    ['input_e164' => '+5548999990001', 'variants_e164' => ['+5548999990001']],
    null,
    false,
    '2026-10-01 09:59:00',
    true
);
tAssert($evMismatch['recipient_mismatch_detected'] === true && $evMismatch['delivered'] === false, 'Provider recipient mismatch prevents false delivery proof');

// 8. Phone normalization (8/9-digit variants & landlines)
$ph9 = evyCampaignAnalyzePhone('(48) 99924-4309');
tAssert($ph9['phone_e164'] === '+5548999244309' && count($ph9['variants_e164']) >= 2, 'Mobile 9-digit produces both 8 and 9-digit variants');
$phLand = evyCampaignAnalyzePhone('(48) 3234-5678');
tAssert($phLand['phone_status'] === 'landline' && $phLand['phone_e164'] === '+554832345678', 'Landline detected cleanly');
$phBad = evyCampaignAnalyzePhone('123');
tAssert($phBad['phone_status'] === 'invalid' && $phBad['phone_e164'] === null, 'Short number classified invalid');

fwrite(STDOUT, sprintf("campaign-engine-pure: %d passed, %d failed\n", $passed, $failed));
exit($failed > 0 ? 1 : 0);
