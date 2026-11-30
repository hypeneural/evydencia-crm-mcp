<?php
declare(strict_types=1);

/**
 * Universal Campaign Engine — Delivery Evidence Projector.
 * Reuses scripts/crm-proposal-history-evidence.php strictly.
 *
 * Truth hierarchy:
 *  - read_confirmed (read_at)
 *  - delivered_confirmed (delivered_at)
 *  - provider_accepted (accepted_at + non-empty provider_message_id + valid provider_recipient)
 *  - submitted_unconfirmed (sent_at without accepted receipt)
 *  - outcome_unknown (unknown / submitting)
 *  - failed (failed / bounced)
 *  - legacy_stage_done_unverified (scheduled_contact_stage row only, NO provider receipt)
 *  - unknown (pre-2026-08-13 or missing delivery tables)
 *
 * NEVER treats scheduled_at, HTTP 200 alone, contact.status='done',
 * legacy stage completion, or follow-up acceptance as proof of initial proposal delivery.
 */

require_once __DIR__ . '/campaign-pagination.php';
if (!function_exists('formatBrt')) {
    function formatBrt(mixed $value, string $tz = 'America/Sao_Paulo'): ?string
    {
        return evyCampaignNormalizeBrtTimestamp($value);
    }
}
require_once dirname(__DIR__, 2) . '/crm-proposal-history-evidence.php';

const EVY_MODERN_DELIVERY_CUTOFF_BRT = '2026-08-13 00:00:00';

/**
 * Pure aggregation of delivery items for a single contact execution.
 * Testable standalone without DB/Laravel.
 *
 * @param array<int,object> $rawDeliveryItems
 * @param array{input_e164:?string,variants_e164:string[]} $phoneGroup
 * @param ?int $initialStageId Captured Stage-01 ID from execution snapshot (never guessed from current stages)
 */
function evyCampaignSummarizeContactEvidence(
    array $rawDeliveryItems,
    array $phoneGroup,
    ?int $initialStageId,
    bool $hasLegacyStageCompletion,
    ?string $contactCreatedAtBrt,
    bool $progressAvailable = true,
    bool $includeItems = false
): array {
    $isPreModern = $contactCreatedAtBrt !== null && $contactCreatedAtBrt < EVY_MODERN_DELIVERY_CUTOFF_BRT;
    if ($rawDeliveryItems === []) {
        if ($isPreModern) {
            return [
                'delivery_state' => 'unknown',
                'coverage' => 'partial',
                'coverage_reason' => 'pre_2026_08_13_no_provider_receipts',
                'provider_accepted' => null,
                'initial_stage_accepted' => null,
                'delivered' => null,
                'read' => null,
                'failed' => null,
                'recipient_match' => 'not_recorded',
                'recipient_mismatch_detected' => false,
                'accepted_at' => null,
                'delivered_at' => null,
                'read_at' => null,
                'legacy_stage_completed' => $hasLegacyStageCompletion,
                'items_count' => 0,
                'items' => [],
            ];
        }
        return [
            'delivery_state' => $hasLegacyStageCompletion ? 'legacy_stage_done_unverified' : 'not_confirmed',
            'coverage' => $progressAvailable ? 'complete' : 'partial',
            'coverage_reason' => $hasLegacyStageCompletion ? 'legacy_stage_without_delivery_receipt' : null,
            'provider_accepted' => false,
            'initial_stage_accepted' => $initialStageId !== null ? false : null,
            'delivered' => false,
            'read' => false,
            'failed' => false,
            'recipient_match' => 'not_recorded',
            'recipient_mismatch_detected' => false,
            'accepted_at' => null,
            'delivered_at' => null,
            'read_at' => null,
            'legacy_stage_completed' => $hasLegacyStageCompletion,
            'items_count' => 0,
            'items' => [],
        ];
    }

    $anyAccepted = false;
    $initialAccepted = false;
    $anyDelivered = false;
    $anyRead = false;
    $anyFailed = false;
    $anyUnknown = false;
    $anySubmitted = false;
    $mismatchDetected = false;
    $bestMatch = null;
    $matchPriority = ['exact' => 5, 'legacy_variant' => 4, 'not_phone_channel' => 3, 'not_recorded' => 2, 'unverifiable' => 1, 'mismatch' => 0];

    $firstAcceptedAt = null;
    $firstDeliveredAt = null;
    $firstReadAt = null;
    $projectedItems = [];

    foreach ($rawDeliveryItems as $raw) {
        $item = evyProposalItemEvidence($raw);
        $channel = strtolower((string) ($item['channel'] ?? ''));
        $isPhoneChannel = in_array($channel, ['whatsapp', 'sms', 'voip', 'voice'], true);
        $recipientMatch = evyProposalRecipientMatch($raw->provider_recipient ?? '', $channel, $phoneGroup);

        if ($recipientMatch === 'mismatch') {
            $mismatchDetected = true;
        }
        if ($bestMatch === null || ($matchPriority[$recipientMatch] ?? -1) > ($matchPriority[$bestMatch] ?? -1)) {
            $bestMatch = $recipientMatch;
        }

        // Mismatch or unverifiable phone recipient MUST NOT credit acceptance/delivery to this contact
        $recipientValid = !$isPhoneChannel || !in_array($recipientMatch, ['mismatch', 'unverifiable'], true);

        if ($recipientValid && $item['provider_accepted']) {
            $anyAccepted = true;
            $accAt = $item['accepted_at_brt'] ?? $item['delivered_at_brt'] ?? $item['read_at_brt'];
            if ($accAt !== null && ($firstAcceptedAt === null || $accAt < $firstAcceptedAt)) {
                $firstAcceptedAt = $accAt;
            }
            if ($initialStageId !== null && (int) $item['stage_id'] === $initialStageId && $channel === 'whatsapp') {
                $initialAccepted = true;
            }
        }
        if ($recipientValid && $item['state'] === 'delivered_confirmed') {
            $anyDelivered = true;
            if ($item['delivered_at_brt'] !== null && ($firstDeliveredAt === null || $item['delivered_at_brt'] < $firstDeliveredAt)) {
                $firstDeliveredAt = $item['delivered_at_brt'];
            }
        }
        if ($recipientValid && $item['state'] === 'read_confirmed') {
            $anyRead = true;
            $anyDelivered = true;
            if ($item['read_at_brt'] !== null && ($firstReadAt === null || $item['read_at_brt'] < $firstReadAt)) {
                $firstReadAt = $item['read_at_brt'];
            }
            if ($item['delivered_at_brt'] !== null && ($firstDeliveredAt === null || $item['delivered_at_brt'] < $firstDeliveredAt)) {
                $firstDeliveredAt = $item['delivered_at_brt'];
            }
        }
        if ($item['state'] === 'failed') {
            $anyFailed = true;
        }
        if ($item['state'] === 'outcome_unknown') {
            $anyUnknown = true;
        }
        if ($item['state'] === 'submitted_unconfirmed') {
            $anySubmitted = true;
        }

        if ($includeItems) {
            $projectedItems[] = [
                'delivery_id' => $item['delivery_id'],
                'delivery_item_id' => $item['delivery_item_id'],
                'stage_id' => $item['stage_id'],
                'channel' => $item['channel'],
                'provider' => $item['provider'],
                'integration_account_id' => isset($raw->integration_account_id) ? (int) $raw->integration_account_id : null,
                'provider_message_id' => $item['provider_message_id'],
                'state' => $recipientValid ? $item['state'] : 'recipient_mismatch_rejected',
                'recipient_match' => $recipientMatch,
                'accepted_at' => $item['accepted_at_brt'],
                'delivered_at' => $item['delivered_at_brt'],
                'read_at' => $item['read_at_brt'],
                'failed_at' => $item['failed_at_brt'],
            ];
        }
    }

    $overallState = $anyRead ? 'read_confirmed' :
        ($anyDelivered ? 'delivered_confirmed' :
        ($anyAccepted ? 'provider_accepted' :
        ($mismatchDetected ? 'recipient_mismatch' :
        ($anyUnknown ? 'outcome_unknown' :
        ($anyFailed ? 'failed' :
        ($anySubmitted ? 'submitted_unconfirmed' : 'not_confirmed'))))));

    return [
        'delivery_state' => $overallState,
        'coverage' => $progressAvailable ? 'complete' : 'partial',
        'coverage_reason' => $mismatchDetected ? 'provider_recipient_mismatch_detected' : null,
        'provider_accepted' => $anyAccepted,
        'initial_stage_accepted' => $initialStageId !== null ? $initialAccepted : ($anyAccepted ? null : false),
        'delivered' => $anyDelivered,
        'read' => $anyRead,
        'failed' => $anyFailed && !$anyAccepted,
        'recipient_match' => $bestMatch ?? 'not_recorded',
        'recipient_mismatch_detected' => $mismatchDetected,
        'accepted_at' => $firstAcceptedAt,
        'delivered_at' => $firstDeliveredAt,
        'read_at' => $firstReadAt,
        'legacy_stage_completed' => $hasLegacyStageCompletion,
        'items_count' => count($rawDeliveryItems),
        'items' => $includeItems ? array_slice($projectedItems, 0, 20) : [],
    ];
}

/**
 * Batch-load delivery evidence and execution stage snapshots for a set of contact IDs (zero N+1).
 *
 * @param int[] $contactIds
 * @return array{
 *   items_by_contact: array<int,array<int,object>>,
 *   initial_stage_by_contact: array<int,?int>,
 *   legacy_stage_done: array<int,bool>,
 *   progress_available: bool
 * }
 */
function evyCampaignBatchLoadEvidence(array $contactIds): array
{
    $DB = \Illuminate\Support\Facades\DB::class;
    $Schema = \Illuminate\Support\Facades\Schema::class;

    $contactIds = array_values(array_unique(array_filter(array_map('intval', $contactIds), static fn (int $x): bool => $x > 0)));
    if ($contactIds === []) {
        return [
            'items_by_contact' => [],
            'initial_stage_by_contact' => [],
            'legacy_stage_done' => [],
            'progress_available' => true,
        ];
    }

    $itemsByContact = [];
    if ($Schema::hasTable('campaign_stage_action_deliveries') && $Schema::hasTable('campaign_stage_action_delivery_items')) {
        $itemCols = $Schema::getColumnListing('campaign_stage_action_delivery_items');
        $hasIntAcct = in_array('integration_account_id', $itemCols, true);
        $select = [
            'd.id as delivery_id',
            'd.campaign_scheduled_contact_id as contact_id',
            'd.campaign_stage_id as stage_id',
            'd.status as delivery_status',
            'd.channel as delivery_channel',
            'i.id as item_id',
            'i.channel',
            'i.provider',
            'i.provider_recipient',
            'i.status',
            'i.outbox_status',
            'i.provider_message_id',
            'i.sent_at',
            'i.accepted_at',
            'i.delivered_at',
            'i.read_at',
            'i.failed_at',
        ];
        if ($hasIntAcct) {
            $select[] = 'i.integration_account_id';
        }
        foreach (array_chunk($contactIds, 400) as $chunk) {
            $rows = $DB::table('campaign_stage_action_deliveries as d')
                ->leftJoin('campaign_stage_action_delivery_items as i', 'i.delivery_id', '=', 'd.id')
                ->whereIn('d.campaign_scheduled_contact_id', $chunk)
                ->orderBy('d.id')->orderBy('i.id')
                ->get($select);
            foreach ($rows as $r) {
                $itemsByContact[(int) $r->contact_id][] = $r;
            }
        }
    }

    // Legacy stage completion marker (NEVER treated as delivery proof)
    $legacyDone = [];
    if ($Schema::hasTable('scheduled_contact_stage')) {
        foreach (array_chunk($contactIds, 400) as $chunk) {
            foreach ($DB::table('scheduled_contact_stage')->whereIn('scheduled_contact_id', $chunk)->distinct()->pluck('scheduled_contact_id') as $cid) {
                $legacyDone[(int) $cid] = true;
            }
        }
    }

    // Resolve initial stage ID per execution from persisted snapshots (handles multiple Stage-01 revisions on #415/#416)
    $initialStageByContact = [];
    $progressAvailable = true;
    if (class_exists(\App\Services\Proposals\GetProposalExecutionProgress::class) && function_exists('app')) {
        try {
            $svc = app(\App\Services\Proposals\GetProposalExecutionProgress::class);
            foreach (array_chunk($contactIds, 250) as $chunk) {
                $progMap = $svc->getMany($chunk);
                foreach ($progMap as $cid => $prog) {
                    if (($prog['source'] ?? null) === 'captured' && !empty($prog['stages'][0]['id'])) {
                        $initialStageByContact[(int) $cid] = (int) $prog['stages'][0]['id'];
                    }
                }
            }
        } catch (\Throwable) {
            $progressAvailable = false;
        }
    }

    // Fallback: inspect campaign_contact_stage_runs (stage_sort = 0 or min stage_sort) when Laravel service isn't bound (e.g. SQLite unit test)
    $missingInitial = array_values(array_diff($contactIds, array_keys($initialStageByContact)));
    if ($missingInitial !== [] && $Schema::hasTable('campaign_contact_stage_runs')) {
        foreach (array_chunk($missingInitial, 400) as $chunk) {
            $runRows = $DB::table('campaign_contact_stage_runs')
                ->whereIn('campaign_scheduled_contact_id', $chunk)
                ->orderBy('stage_sort')->orderBy('id')
                ->get(['campaign_scheduled_contact_id', 'campaign_stage_id', 'stage_sort']);
            foreach ($runRows as $rr) {
                $cid = (int) $rr->campaign_scheduled_contact_id;
                if (!isset($initialStageByContact[$cid])) {
                    $initialStageByContact[$cid] = (int) $rr->campaign_stage_id;
                }
            }
        }
    }

    return [
        'items_by_contact' => $itemsByContact,
        'initial_stage_by_contact' => $initialStageByContact,
        'legacy_stage_done' => $legacyDone,
        'progress_available' => $progressAvailable,
    ];
}
