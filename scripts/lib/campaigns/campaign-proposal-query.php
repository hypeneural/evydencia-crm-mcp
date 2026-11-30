<?php
declare(strict_types=1);

/**
 * Universal Campaign Engine — Tool C (campaigns.proposals).
 *
 * Unifies legacy proposal campaigns (#75, #179, #293, #294, #415, #416...) with modern
 * proposal tables (proposal_dispatches, proposal_intents, natal_proposal_clicks,
 * proposal_group_intents) into 1:1 reconciled commercial events — NEVER counting the same
 * request as 3 distinct events!
 *
 * Supports safe Model projection of encrypted proposal_intents.command (ONLY name & phone,
 * NEVER raw command), delivery evidence filtering, canonical 3-state purchase filtering,
 * and batch marketing suppression evaluation.
 */

require_once __DIR__ . '/campaign-contact-query.php';

/**
 * Safely project ONLY name and phone from an encrypted proposal_intents.command via Eloquent.
 * NEVER returns raw command, keys, tokens, or fails fatally on decryption error.
 *
 * @return array{available:bool,name:?string,phone:?string}
 */
function evyCampaignProjectIntentCommand(object $intentRow): array
{
    if (!class_exists(\App\Models\ProposalIntent::class)) {
        return ['available' => false, 'name' => null, 'phone' => null];
    }
    try {
        $model = new \App\Models\ProposalIntent();
        $model->setRawAttributes((array) $intentRow, true);
        $cmd = $model->command;
        if (!is_array($cmd)) {
            return ['available' => false, 'name' => null, 'phone' => null];
        }
        $name = isset($cmd['name']) && is_string($cmd['name']) ? trim($cmd['name']) : null;
        $phone = isset($cmd['phone']) && is_string($cmd['phone']) ? trim($cmd['phone']) : null;
        return [
            'available' => true,
            'name' => $name !== '' ? $name : null,
            'phone' => $phone !== '' ? $phone : null,
        ];
    } catch (\Throwable) {
        return ['available' => false, 'name' => null, 'phone' => null];
    }
}

/**
 * Build unified, 1:1 reconciled proposal events across legacy + modern sources.
 * Shared by both Tool C (campaigns.proposals) and Tool D (campaigns.statistics).
 *
 * @return array{
 *   events: array<int,array>,
 *   resolved_campaigns: array<int,array>,
 *   candidate_campaigns: array<int,array>,
 *   coverage_by_source: array<string,string>,
 *   warnings: string[],
 *   truncated: bool
 * }
 */
function evyCampaignLoadUnifiedProposals(array $payload, string $asOfBrt, bool $loadAuditItems = false): array
{
    $DB = \Illuminate\Support\Facades\DB::class;
    $Schema = \Illuminate\Support\Facades\Schema::class;

    $warnings = [];
    $truncated = false;
    $timeWindow = evyCampaignBuildTimeWindows($payload, new DateTimeImmutable($asOfBrt, evyCampaignTimezone()));
    $includeCanaries = !empty($payload['incluir_canarios']);
    $includeCandidates = !empty($payload['incluir_candidatas']);
    $phoneSearch = isset($payload['telefone']) && is_string($payload['telefone']) && trim($payload['telefone']) !== ''
        ? evyCampaignAnalyzePhone($payload['telefone']) : null;
    if ($phoneSearch !== null && $phoneSearch['phone_e164'] === null) {
        throw new InvalidArgumentException('campaign_invalid_phone_filter');
    }

    $catalog = evyLoadCampaignCatalog(false, $timeWindow);
    $resolvedCamp = evyResolveCampaignFilter($catalog, $payload, true);
    $warnings = array_merge($warnings, $resolvedCamp['warnings']);

    $campaignIds = $resolvedCamp['resolved_ids'];
    if ($includeCandidates && $resolvedCamp['candidates'] !== []) {
        foreach ($resolvedCamp['candidates'] as $cand) {
            $campaignIds[] = (int) $cand['campaign_id'];
        }
        $campaignIds = array_values(array_unique($campaignIds));
    }

    $coverageBySource = [
        'campaigns' => 'complete',
        'legacy_contacts' => 'complete',
        'proposal_dispatches' => $Schema::hasTable('proposal_dispatches') ? 'complete' : 'unavailable',
        'proposal_intents' => $Schema::hasTable('proposal_intents') ? 'complete' : 'unavailable',
        'natal_proposal_clicks' => $Schema::hasTable('natal_proposal_clicks') ? 'complete' : 'unavailable',
        'proposal_group_intents' => $Schema::hasTable('proposal_group_intents') ? 'complete' : 'unavailable',
        'deliveries' => $Schema::hasTable('campaign_stage_action_deliveries') ? 'available_since_2026_08_13' : 'unavailable',
    ];

    // If campaign/product filters yielded zero confirmed proposal campaigns, return empty cleanly
    $explicitFilterRequested = !empty($payload['campanhas_ids']) || !empty($payload['campanha_id'])
        || !empty($payload['campanha_nome']) || !empty($payload['campanhas_nomes'])
        || !empty($payload['produto']);
    if ($explicitFilterRequested && $campaignIds === []) {
        return [
            'events' => [],
            'resolved_campaigns' => [],
            'candidate_campaigns' => $resolvedCamp['candidates'],
            'coverage_by_source' => $coverageBySource,
            'warnings' => array_values(array_unique(array_merge($warnings, ['no_proposal_campaigns_matched']))),
            'truncated' => false,
        ];
    }

    $phoneTokens = $phoneSearch !== null ? evyCampaignPhoneLookupTokens($phoneSearch['variants_e164']) : null;
    $proposalHashKey = '';
    if (function_exists('config')) {
        try {
            $proposalHashKey = (string) config('proposals.hash_key', '');
        } catch (\Throwable) {
            $proposalHashKey = '';
        }
    }
    $phoneHashes = [];
    if ($phoneSearch !== null && strlen($proposalHashKey) >= 16) {
        foreach ($phoneSearch['variants_e164'] as $vE164) {
            $phoneHashes[] = hash_hmac('sha256', $vE164, $proposalHashKey);
        }
    }

    // 1. Load proposal_dispatches
    $dispatchesById = [];
    $dispatchesByRequest = [];
    $dispatchesByContact = [];
    if ($Schema::hasTable('proposal_dispatches')) {
        $dq = $DB::table('proposal_dispatches as pd')->where('pd.created_at', '<=', $asOfBrt);
        if ($campaignIds !== []) {
            $dq->whereIn('pd.selected_campaign_id', $campaignIds);
        }
        if ($timeWindow['has_window']) {
            $ranges = $timeWindow['ranges'];
            $dq->where(static function ($sub) use ($ranges): void {
                foreach ($ranges as $r) {
                    $sub->orWhere(static function ($w) use ($r): void {
                        $w->where('pd.created_at', '>=', $r['start'])->where('pd.created_at', '<', $r['end']);
                    });
                }
            });
        }
        if ($phoneSearch !== null) {
            $dq->where(static function ($sub) use ($phoneTokens, $phoneHashes): void {
                $sub->whereIn('pd.phone_e164', $phoneTokens['e164']);
                if ($phoneHashes !== []) {
                    $sub->orWhereIn('pd.phone_lookup_hash', $phoneHashes);
                }
            });
        }
        $dCols = $Schema::getColumnListing('proposal_dispatches');
        $dSel = array_values(array_intersect([
            'id', 'uuid', 'request_id', 'proposal_flow_id', 'phone_e164', 'phone_national',
            'phone_lookup_hash', 'personalization_name', 'name_source', 'resolved_customer_id',
            'selected_campaign_id', 'campaign_scheduled_id', 'campaign_scheduled_contact_id',
            'status', 'eligibility_status', 'eligibility_reason', 'scheduled_at', 'failed_at', 'created_at',
        ], $dCols));
        foreach ($dq->orderByDesc('pd.created_at')->orderByDesc('pd.id')->limit(15000)->get($dSel) as $d) {
            $id = (int) $d->id;
            $dispatchesById[$id] = $d;
            if (!empty($d->request_id)) {
                $dispatchesByRequest[(string) $d->request_id] = $d;
            }
            if (!empty($d->campaign_scheduled_contact_id)) {
                $dispatchesByContact[(int) $d->campaign_scheduled_contact_id] = $d;
            }
        }
    }

    // 2. Load proposal_intents (links to dispatches AND captures unmaterialized durable intents!)
    $intentsByRequest = [];
    $intentsByDispatch = [];
    $unmaterializedIntents = [];
    $intentDecryptUnavailable = false;
    if ($Schema::hasTable('proposal_intents')) {
        $iCols = $Schema::getColumnListing('proposal_intents');
        $iq = $DB::table('proposal_intents as pi')->where('pi.created_at', '<=', $asOfBrt);
        if ($campaignIds !== [] && in_array('campaign_id', $iCols, true)) {
            $iq->where(static function ($sub) use ($campaignIds): void {
                $sub->whereIn('pi.campaign_id', $campaignIds)->orWhereNull('pi.campaign_id');
            });
        }
        if ($timeWindow['has_window']) {
            $ranges = $timeWindow['ranges'];
            $iq->where(static function ($sub) use ($ranges): void {
                foreach ($ranges as $r) {
                    $sub->orWhere(static function ($w) use ($r): void {
                        $w->where('pi.created_at', '>=', $r['start'])->where('pi.created_at', '<', $r['end']);
                    });
                }
            });
        }
        if ($phoneHashes !== [] && in_array('phone_lookup_hash', $iCols, true)) {
            $iq->whereIn('pi.phone_lookup_hash', $phoneHashes);
        }
        $iSel = array_values(array_intersect([
            'id', 'request_id', 'proposal_flow_id', 'origin', 'phone_lookup_hash', 'campaign_id',
            'command', 'state', 'error_code', 'accepted_at', 'expires_at',
            'schedule_id', 'contact_id', 'proposal_dispatch_id', 'created_at',
        ], $iCols));
        foreach ($iq->orderByDesc('pi.created_at')->orderByDesc('pi.id')->limit(5000)->get($iSel) as $pi) {
            if (!empty($pi->request_id)) {
                $intentsByRequest[(string) $pi->request_id] = $pi;
            }
            if (!empty($pi->proposal_dispatch_id)) {
                $intentsByDispatch[(int) $pi->proposal_dispatch_id] = $pi;
            } elseif (empty($pi->request_id) || !isset($dispatchesByRequest[(string) $pi->request_id])) {
                // Unmaterialized intent (accepted, pending, processing, blocked, expired, failed, cancelled)
                $proj = evyCampaignProjectIntentCommand($pi);
                if (!$proj['available'] && !empty($pi->command)) {
                    $intentDecryptUnavailable = true;
                }
                if ($phoneSearch !== null && $proj['phone'] !== null) {
                    $pCheck = evyCampaignAnalyzePhone($proj['phone']);
                    if ($pCheck['phone_e164'] === null || !array_intersect($pCheck['variants_e164'], $phoneSearch['variants_e164'])) {
                        continue;
                    }
                }
                $unmaterializedIntents[] = ['row' => $pi, 'projected' => $proj];
            }
        }
        if ($intentDecryptUnavailable) {
            $coverageBySource['proposal_intents'] = 'partial_command_projection_unavailable';
            $warnings[] = 'encrypted_intent_command_projection_unavailable';
        }
    }

    // 3. Load natal_proposal_clicks & proposal_group_intents (for factual origin attribution!)
    $clicksByDispatch = [];
    $clicksByRequest = [];
    if ($Schema::hasTable('natal_proposal_clicks')) {
        $cCols = $Schema::getColumnListing('natal_proposal_clicks');
        $cq = $DB::table('natal_proposal_clicks')->where('created_at', '<=', $asOfBrt);
        if ($timeWindow['has_window']) {
            $ranges = $timeWindow['ranges'];
            $cq->where(static function ($sub) use ($ranges): void {
                foreach ($ranges as $r) {
                    $sub->orWhere(static function ($w) use ($r): void {
                        $w->where('created_at', '>=', $r['start'])->where('created_at', '<', $r['end']);
                    });
                }
            });
        }
        $cSel = array_values(array_intersect(['id', 'request_id', 'proposal_dispatch_id', 'status', 'historical', 'created_at'], $cCols));
        foreach ($cq->limit(5000)->get($cSel) as $ck) {
            if (!empty($ck->proposal_dispatch_id)) {
                $clicksByDispatch[(int) $ck->proposal_dispatch_id] = $ck;
            }
            if (!empty($ck->request_id)) {
                $clicksByRequest[(string) $ck->request_id] = $ck;
            }
        }
    }

    $groupIntentsByRequest = [];
    if ($Schema::hasTable('proposal_group_intents')) {
        $gCols = $Schema::getColumnListing('proposal_group_intents');
        $gSel = array_values(array_intersect(['id', 'uuid', 'request_id', 'action', 'state', 'created_at'], $gCols));
        foreach ($DB::table('proposal_group_intents')->where('created_at', '<=', $asOfBrt)->limit(2000)->get($gSel) as $gi) {
            if (!empty($gi->request_id)) {
                $groupIntentsByRequest[(string) $gi->request_id] = $gi;
            }
        }
    }

    // 4. Load campaign_scheduled_contacts for resolved proposal campaigns
    $contactsById = [];
    $csCols = $Schema::getColumnListing('campaign_scheduleds');
    $hasSnap = in_array('suppression_snapshot', $csCols, true);
    $hasCsCust = in_array('customer_id', $csCols, true);
    $hasLeads = $Schema::hasTable('leads');

    if ($campaignIds !== []) {
        $cq = $DB::table('campaign_scheduled_contacts as cc')
            ->join('campaign_scheduleds as cs', 'cs.id', '=', 'cc.campaign_scheduled_id')
            ->join('campaigns as c', 'c.id', '=', 'cs.campaign_id')
            ->whereIn('cs.campaign_id', $campaignIds)
            ->where('cc.created_at', '<=', $asOfBrt);
        if ($hasLeads) {
            $cq->leftJoin('leads as l', 'l.id', '=', 'cc.lead_id');
        }
        if ($timeWindow['has_window']) {
            $ranges = $timeWindow['ranges'];
            $cq->where(static function ($sub) use ($ranges): void {
                foreach ($ranges as $r) {
                    $sub->orWhere(static function ($w) use ($r): void {
                        $w->where('cc.created_at', '>=', $r['start'])->where('cc.created_at', '<', $r['end']);
                    });
                }
            });
        }
        if ($phoneTokens !== null) {
            $cq->whereIn('cc.whatsapp', $phoneTokens['raw_tokens']);
        }

        $sel = [
            'cc.id as contact_id', 'cc.campaign_scheduled_id', 'cc.whatsapp',
            'cc.name as contact_name', 'cc.status as contact_status', 'cc.lead_id',
            'cc.created_at as contact_created_at', 'cs.campaign_id',
            'cs.created_at as scheduled_created_at', 'c.name as campaign_name',
        ];
        if ($hasSnap) {
            $sel[] = 'cs.suppression_snapshot';
        }
        if ($hasCsCust) {
            $sel[] = 'cs.customer_id as scheduled_customer_id';
        }
        if ($hasLeads) {
            $sel[] = 'l.name as lead_name';
            $sel[] = 'l.status as lead_status';
        }

        $rawContacts = $cq->orderByDesc('cc.created_at')->orderByDesc('cc.id')->limit(25001)->get($sel);
        if ($rawContacts->count() > 25000) {
            $truncated = true;
            $rawContacts = $rawContacts->take(25000);
            $coverageBySource['legacy_contacts'] = 'partial';
            $warnings[] = 'proposal_contacts_scan_cap_reached';
        }
        foreach ($rawContacts as $rc) {
            $contactsById[(int) $rc->contact_id] = $rc;
        }
    }

    // 5. Reconcile 1:1 into unified events (dispatch + intent + click + contact = 1 event!)
    $unifiedRaw = [];
    $consumedContactIds = [];

    foreach ($dispatchesById as $did => $d) {
        $reqId = !empty($d->request_id) ? (string) $d->request_id : null;
        $cid = !empty($d->campaign_scheduled_contact_id) ? (int) $d->campaign_scheduled_contact_id : null;
        $contactRow = ($cid !== null && isset($contactsById[$cid])) ? $contactsById[$cid] : null;
        if ($cid !== null) {
            $consumedContactIds[$cid] = true;
        }
        $intentRow = $intentsByDispatch[$did] ?? ($reqId !== null ? ($intentsByRequest[$reqId] ?? null) : null);
        $clickRow = $clicksByDispatch[$did] ?? ($reqId !== null ? ($clicksByRequest[$reqId] ?? null) : null);
        $groupRow = $reqId !== null ? ($groupIntentsByRequest[$reqId] ?? null) : null;

        $snapRaw = $contactRow && $hasSnap ? (string) ($contactRow->suppression_snapshot ?? '') : '';
        $isCanary = str_contains($snapRaw, '"production_canary"');
        if ($isCanary && !$includeCanaries) {
            continue;
        }

        // Determine factual commercial origin
        $origin = 'operator_dispatch';
        if ($clickRow !== null || str_contains($snapRaw, '"natal_proposal_click"')) {
            $origin = 'natal_click';
        } elseif ($groupRow !== null) {
            $origin = 'zapi_group_intent';
        } elseif ($intentRow !== null && !empty($intentRow->origin)) {
            $origin = (string) $intentRow->origin; // 'extension' or 'manager'
        }

        $sourcesLinked = ['proposal_dispatch'];
        if ($intentRow !== null) {
            $sourcesLinked[] = 'proposal_intent';
        }
        if ($clickRow !== null) {
            $sourcesLinked[] = 'natal_proposal_click';
        }
        if ($groupRow !== null) {
            $sourcesLinked[] = 'proposal_group_intent';
        }
        if ($contactRow !== null || $cid !== null) {
            $sourcesLinked[] = 'campaign_scheduled_contact';
        }

        $campId = !empty($d->selected_campaign_id)
            ? (int) $d->selected_campaign_id
            : ($contactRow ? (int) $contactRow->campaign_id : null);
        $campName = $campId !== null && isset($catalog[$campId])
            ? $catalog[$campId]['name']
            : ($contactRow ? (string) $contactRow->campaign_name : null);

        $rawPhone = !empty($d->phone_e164)
            ? (string) $d->phone_e164
            : ($contactRow ? (string) ($contactRow->whatsapp ?? '') : (string) ($d->phone_national ?? ''));

        $unifiedRaw[] = [
            'event_key' => 'dispatch:' . $did,
            'source_rank' => 1,
            'row_id' => $did,
            'dispatch_id' => $did,
            'dispatch_uuid' => $d->uuid ?? null,
            'request_id' => $reqId,
            'intent_id' => $intentRow ? (int) $intentRow->id : null,
            'intent_state' => $intentRow ? (string) ($intentRow->state ?? null) : null,
            'contact_id' => $cid,
            'scheduled_id' => !empty($d->campaign_scheduled_id) ? (int) $d->campaign_scheduled_id : ($contactRow ? (int) $contactRow->campaign_scheduled_id : null),
            'campaign_id' => $campId,
            'campaign_name' => $campName,
            'origin' => $origin,
            'is_production_canary' => $isCanary,
            'sources_linked' => $sourcesLinked,
            'proposal_status' => (string) ($d->status ?? 'scheduled'),
            'eligibility_status' => $d->eligibility_status ?? null,
            'raw_phone' => $rawPhone,
            'proposal_name' => $d->personalization_name ?? null,
            'contact_name' => $contactRow->contact_name ?? null,
            'lead_name' => ($contactRow && $hasLeads) ? ($contactRow->lead_name ?? null) : null,
            'lead_id' => ($contactRow && $contactRow->lead_id !== null) ? (int) $contactRow->lead_id : null,
            'lead_status' => ($contactRow && $hasLeads) ? ($contactRow->lead_status ?? null) : null,
            'authoritative_customer_id' => !empty($d->resolved_customer_id) ? (int) $d->resolved_customer_id : null,
            'request_created_at' => evyCampaignNormalizeBrtTimestamp($d->created_at ?? null),
            'intent_accepted_at' => $intentRow ? evyCampaignNormalizeBrtTimestamp($intentRow->accepted_at ?? $intentRow->created_at ?? null) : null,
            'scheduled_at' => evyCampaignNormalizeBrtTimestamp($d->scheduled_at ?? ($contactRow->scheduled_created_at ?? null)),
            'contact_created_at' => $contactRow ? evyCampaignNormalizeBrtTimestamp($contactRow->contact_created_at ?? null) : null,
        ];
    }

    // Add unmaterialized proposal_intents (accepted/pending/processing/blocked/expired/failed/cancelled without dispatch)
    foreach ($unmaterializedIntents as $entry) {
        $pi = $entry['row'];
        $proj = $entry['projected'];
        $campId = !empty($pi->campaign_id) ? (int) $pi->campaign_id : null;
        $unifiedRaw[] = [
            'event_key' => 'intent:' . (int) $pi->id,
            'source_rank' => 2,
            'row_id' => (int) $pi->id,
            'dispatch_id' => null,
            'dispatch_uuid' => null,
            'request_id' => $pi->request_id ?? null,
            'intent_id' => (int) $pi->id,
            'intent_state' => (string) ($pi->state ?? 'accepted'),
            'contact_id' => !empty($pi->contact_id) ? (int) $pi->contact_id : null,
            'scheduled_id' => !empty($pi->schedule_id) ? (int) $pi->schedule_id : null,
            'campaign_id' => $campId,
            'campaign_name' => ($campId !== null && isset($catalog[$campId])) ? $catalog[$campId]['name'] : null,
            'origin' => !empty($pi->origin) ? (string) $pi->origin : 'durable_intent',
            'is_production_canary' => false,
            'sources_linked' => ['proposal_intent'],
            'proposal_status' => (string) ($pi->state ?? 'accepted'),
            'eligibility_status' => $pi->error_code ?? null,
            'raw_phone' => $proj['phone'],
            'proposal_name' => $proj['name'],
            'contact_name' => null,
            'lead_name' => null,
            'lead_id' => null,
            'lead_status' => null,
            'authoritative_customer_id' => null,
            'request_created_at' => evyCampaignNormalizeBrtTimestamp($pi->created_at ?? null),
            'intent_accepted_at' => evyCampaignNormalizeBrtTimestamp($pi->accepted_at ?? $pi->created_at ?? null),
            'scheduled_at' => null,
            'contact_created_at' => null,
        ];
    }

    // Add remaining legacy campaign_scheduled_contacts not already covered by a proposal_dispatch
    foreach ($contactsById as $cid => $rc) {
        if (isset($consumedContactIds[$cid])) {
            continue;
        }
        $snapRaw = $hasSnap ? (string) ($rc->suppression_snapshot ?? '') : '';
        $isCanary = str_contains($snapRaw, '"production_canary"');
        if ($isCanary && !$includeCanaries) {
            continue;
        }
        $campId = (int) $rc->campaign_id;
        $origin = str_contains($snapRaw, '"natal_proposal_click"')
            ? 'natal_click'
            : (($catalog[$campId]['category'] ?? '') === 'chatbot' ? 'chatbot' : 'legacy_campaign');

        $contactTs = evyCampaignNormalizeBrtTimestamp($rc->contact_created_at ?? null);
        $unifiedRaw[] = [
            'event_key' => 'contact:' . $cid,
            'source_rank' => 3,
            'row_id' => $cid,
            'dispatch_id' => null,
            'dispatch_uuid' => null,
            'request_id' => null,
            'intent_id' => null,
            'intent_state' => null,
            'contact_id' => $cid,
            'scheduled_id' => (int) $rc->campaign_scheduled_id,
            'campaign_id' => $campId,
            'campaign_name' => (string) $rc->campaign_name,
            'origin' => $origin,
            'is_production_canary' => $isCanary,
            'sources_linked' => ['campaign_scheduled_contact'],
            'proposal_status' => 'legacy_' . (string) ($rc->contact_status ?? 'recorded'),
            'eligibility_status' => null,
            'raw_phone' => $rc->whatsapp !== null ? (string) $rc->whatsapp : null,
            'proposal_name' => null,
            'contact_name' => $rc->contact_name ?? null,
            'lead_name' => $hasLeads ? ($rc->lead_name ?? null) : null,
            'lead_id' => $rc->lead_id !== null ? (int) $rc->lead_id : null,
            'lead_status' => $hasLeads ? ($rc->lead_status ?? null) : null,
            'authoritative_customer_id' => null, // Never assume collective cs.customer_id
            'request_created_at' => $contactTs,
            'intent_accepted_at' => null,
            'scheduled_at' => evyCampaignNormalizeBrtTimestamp($rc->scheduled_created_at ?? null),
            'contact_created_at' => $contactTs,
        ];
    }

    // Batch resolve phones, customers, evidence, purchases, and suppressions (ZERO N+1!)
    $phoneMap = [];
    $explicitCustIds = [];
    $contactIdsForEvidence = [];
    foreach ($unifiedRaw as $idx => $ev) {
        $phoneMap[$idx] = evyCampaignAnalyzePhone($ev['raw_phone']);
        if ($ev['authoritative_customer_id'] !== null) {
            $explicitCustIds[] = $ev['authoritative_customer_id'];
        }
        if ($ev['contact_id'] !== null) {
            $contactIdsForEvidence[] = $ev['contact_id'];
        }
    }

    $resolvedCustomers = evyCampaignBatchResolveCustomers($phoneMap, $explicitCustIds);
    $evidenceBundle = evyCampaignBatchLoadEvidence($contactIdsForEvidence);
    if (!$evidenceBundle['progress_available']) {
        $coverageBySource['deliveries'] = 'partial';
    }

    // Purchase filter setup
    $purchaseScope = in_array($payload['escopo_compra'] ?? 'natal', ['natal', 'qualquer_produto', 'produto_especifico'], true)
        ? (string) ($payload['escopo_compra'] ?? 'natal') : 'natal';
    $purchaseYear = isset($payload['comprou_no_ano']) && $payload['comprou_no_ano'] !== null
        ? (int) $payload['comprou_no_ano']
        : (isset($payload['excluir_compradores_ano']) && $payload['excluir_compradores_ano'] !== null
            ? (int) $payload['excluir_compradores_ano']
            : (isset($payload['ano_compra']) && $payload['ano_compra'] !== null ? (int) $payload['ano_compra'] : null));
    $hasComprouFilter = array_key_exists('comprou', $payload) && $payload['comprou'] !== null;
    $needPurchase = $hasComprouFilter
        || !empty($payload['somente_nao_compradores'])
        || $purchaseYear !== null
        || !empty($payload['compra_apos_proposta'])
        || !empty($payload['incluir_compras']);

    $matchedCustomersByIdx = [];
    $verifiedCustIds = [];
    foreach ($unifiedRaw as $idx => $ev) {
        $cm = evyCampaignMatchCustomer($phoneMap[$idx], $ev['authoritative_customer_id'], $resolvedCustomers);
        $matchedCustomersByIdx[$idx] = $cm;
        if ($cm['customer_id'] !== null) {
            $verifiedCustIds[] = $cm['customer_id'];
        }
    }

    $purchaseBundle = null;
    if ($needPurchase) {
        $purchaseBundle = evyCampaignBatchLoadPurchases($verifiedCustIds, [
            'scope' => $purchaseScope,
            'year' => $purchaseYear,
            'product_slug' => $payload['produto_compra'] ?? ($purchaseScope === 'produto_especifico' ? ($payload['produto'] ?? null) : null),
            'as_of_brt' => $asOfBrt,
        ]);
        $coverageBySource['purchases'] = $purchaseBundle['available'] ? 'complete' : 'unavailable';
    } else {
        $coverageBySource['purchases'] = 'not_requested';
    }

    // Suppression / marketing eligibility setup
    $needMarketing = isset($payload['elegivel_marketing']) || !empty($payload['canal_marketing']) || !empty($payload['incluir_supressao']);
    $marketingChannel = !empty($payload['canal_marketing']) ? strtolower(trim((string) $payload['canal_marketing'])) : 'whatsapp';
    $suppressionScopeKey = null;
    if ($timeWindow['years'] !== [] && count($timeWindow['years']) === 1) {
        $suppressionScopeKey = 'natal:' . $timeWindow['years'][0];
    }
    $suppressionBundle = null;
    if ($needMarketing) {
        $suppressionBundle = evyCampaignBuildSuppressionEvaluator(
            $marketingChannel,
            'marketing',
            $suppressionScopeKey !== null ? 'season' : 'global',
            $suppressionScopeKey,
            $asOfBrt
        );
        $coverageBySource['suppressions'] = $suppressionBundle['available'] ? 'complete' : 'unavailable';
        if (!$suppressionBundle['available']) {
            $warnings[] = 'suppression_coverage_unavailable:' . ($suppressionBundle['reason'] ?? 'unknown');
        }
    } else {
        $coverageBySource['suppressions'] = 'not_requested';
    }

    // Assemble enriched events
    $enriched = [];
    foreach ($unifiedRaw as $idx => $ev) {
        $pInfo = $phoneMap[$idx];
        $cm = $matchedCustomersByIdx[$idx];
        $nr = evyCampaignResolveName([
            'customer_name' => $cm['customer_name'],
            'proposal_name' => $ev['proposal_name'],
            'contact_name' => $ev['contact_name'],
            'lead_name' => $ev['lead_name'],
        ]);

        $cid = $ev['contact_id'];
        $refTs = $ev['request_created_at'] ?? $ev['intent_accepted_at'] ?? $ev['contact_created_at'] ?? $ev['scheduled_at'];
        if ($cid !== null) {
            $evProof = evyCampaignSummarizeContactEvidence(
                $evidenceBundle['items_by_contact'][$cid] ?? [],
                ['input_e164' => $pInfo['phone_e164'], 'variants_e164' => $pInfo['variants_e164']],
                $evidenceBundle['initial_stage_by_contact'][$cid] ?? null,
                !empty($evidenceBundle['legacy_stage_done'][$cid]),
                $ev['contact_created_at'] ?? $refTs,
                $evidenceBundle['progress_available'],
                $loadAuditItems
            );
        } else {
            // Unmaterialized intent or blocked dispatch without contact row
            $evProof = [
                'delivery_state' => $ev['proposal_status'] === 'blocked' ? 'blocked' : ($ev['intent_state'] ?? 'not_scheduled'),
                'coverage' => 'complete',
                'coverage_reason' => 'no_contact_execution_row',
                'provider_accepted' => false,
                'initial_stage_accepted' => false,
                'delivered' => false,
                'read' => false,
                'failed' => in_array($ev['proposal_status'], ['failed', 'expired', 'blocked'], true),
                'recipient_match' => 'not_recorded',
                'recipient_mismatch_detected' => false,
                'accepted_at' => null,
                'delivered_at' => null,
                'read_at' => null,
                'legacy_stage_completed' => false,
                'items_count' => 0,
                'items' => [],
            ];
        }

        $purchaseEval = $purchaseBundle !== null
            ? evyCampaignEvaluateCustomerPurchase(
                $cm['customer_id'],
                $purchaseBundle['available'],
                $cm['customer_id'] !== null ? ($purchaseBundle['by_customer'][$cm['customer_id']] ?? []) : [],
                $cm['customer_id'] !== null && !empty($purchaseBundle['ambiguous_customers'][$cm['customer_id']]),
                $refTs
            )
            : null;

        $suppEval = $suppressionBundle !== null
            ? ($suppressionBundle['evaluate'])($pInfo['phone_e164'], $cm['customer_id'], $pInfo['variants_e164'])
            : null;

        $enriched[] = [
            'raw' => $ev,
            'phone' => $pInfo,
            'customer' => $cm,
            'name' => $nr,
            'evidence' => $evProof,
            'purchase' => $purchaseEval,
            'suppression' => $suppEval,
            'ref_ts' => $refTs,
        ];
    }

    return [
        'events' => $enriched,
        'resolved_campaigns' => $resolvedCamp['resolved'],
        'candidate_campaigns' => $resolvedCamp['candidates'],
        'coverage_by_source' => $coverageBySource,
        'warnings' => array_values(array_unique($warnings)),
        'truncated' => $truncated,
        'city_coverage_sparse' => $resolvedCustomers['city_coverage_sparse'],
    ];
}

/**
 * Tool C: campaigns.proposals (also used by campaigns.export.read with source='proposals')
 */
function evyExecuteCampaignsProposals(array $payload, string $operatorId, string $cursorSecret, bool $exportMode = false): array
{
    $asOfDt = evyCampaignNowBrt($payload['as_of'] ?? null);
    $asOfBrt = $asOfDt->format('Y-m-d H:i:s');
    $maxLimit = $exportMode ? 2000 : 200;
    $defaultLimit = $exportMode ? 1000 : 50;
    $limit = min($maxLimit, max(1, (int) ($payload['limite'] ?? $defaultLimit)));
    $requestAll = !empty($payload['todos']);
    $profile = in_array($payload['formato'] ?? 'compacto', ['compacto', 'completo', 'auditoria'], true)
        ? (string) ($payload['formato'] ?? 'compacto') : 'compacto';
    $requestedFields = isset($payload['campos']) && is_array($payload['campos']) ? $payload['campos'] : null;

    $campoData = in_array($payload['campo_data'] ?? 'proposta_referencia', [
        'proposta_referencia', 'cadastro_contato', 'intencao_aceita', 'agendamento', 'aceite_provedor', 'entrega', 'leitura', 'compra',
    ], true) ? (string) ($payload['campo_data'] ?? 'proposta_referencia') : 'proposta_referencia';
    $ordenacao = in_array($payload['ordenacao'] ?? 'mais_recentes', ['mais_recentes', 'mais_antigos', 'primeira_aquisicao'], true)
        ? (string) ($payload['ordenacao'] ?? 'mais_recentes') : 'mais_recentes';
    $direction = $ordenacao === 'mais_recentes' ? 'desc' : 'asc';

    $dedupeFlag = ($payload['deduplicar'] ?? true) !== false;
    $dedupeMode = $dedupeFlag
        ? (in_array($payload['modo_deduplicacao'] ?? 'exact_phone', ['none', 'exact_phone', 'verified_identity'], true)
            ? (string) ($payload['modo_deduplicacao'] ?? 'exact_phone') : 'exact_phone')
        : 'none';

    $actionKey = $exportMode ? 'campaigns.export.proposals' : 'campaigns.proposals';
    $filtersApplied = array_filter([
        'campanhas_ids' => $payload['campanhas_ids'] ?? null,
        'campanha_nome' => $payload['campanha_nome'] ?? null,
        'campanhas_nomes' => $payload['campanhas_nomes'] ?? null,
        'produto' => $payload['produto'] ?? null,
        'ano' => $payload['ano'] ?? null,
        'anos' => $payload['anos'] ?? null,
        'data_inicio' => $payload['data_inicio'] ?? null,
        'data_fim' => $payload['data_fim'] ?? null,
        'campo_data' => $campoData,
        'origem_proposta' => $payload['origem_proposta'] ?? null,
        'status_proposta' => $payload['status_proposta'] ?? null,
        'somente_solicitadas' => $payload['somente_solicitadas'] ?? null,
        'somente_agendadas' => $payload['somente_agendadas'] ?? null,
        'somente_envio_comprovado' => $payload['somente_envio_comprovado'] ?? null,
        'somente_entregues' => $payload['somente_entregues'] ?? null,
        'somente_lidas' => $payload['somente_lidas'] ?? null,
        'somente_nao_compradores' => $payload['somente_nao_compradores'] ?? null,
        'ano_compra' => $payload['ano_compra'] ?? null,
        'excluir_compradores_ano' => $payload['excluir_compradores_ano'] ?? null,
        'escopo_compra' => $payload['escopo_compra'] ?? null,
        'compra_apos_proposta' => $payload['compra_apos_proposta'] ?? null,
        'elegivel_marketing' => $payload['elegivel_marketing'] ?? null,
        'canal_marketing' => $payload['canal_marketing'] ?? null,
        'nome' => $payload['nome'] ?? null,
        'telefone' => $payload['telefone'] ?? null,
        'cidade' => $payload['cidade'] ?? null,
        'modo_deduplicacao' => $dedupeMode,
        'ordenacao' => $ordenacao,
    ], static fn ($v): bool => $v !== null);
    $filtersHash = evyCampaignFiltersHash($actionKey, $filtersApplied);

    $cursorState = null;
    if (!empty($payload['cursor']) && is_string($payload['cursor'])) {
        $cursorState = evyCampaignDecodeCursor($payload['cursor'], $cursorSecret, $operatorId, $actionKey, $filtersHash);
        if (!empty($cursorState['as_of'])) {
            $asOfBrt = (string) $cursorState['as_of'];
        }
    }

    $loaded = evyCampaignLoadUnifiedProposals($payload, $asOfBrt, $profile === 'auditoria');
    $warnings = $loaded['warnings'];
    $nameFilter = isset($payload['nome']) && is_string($payload['nome']) && trim($payload['nome']) !== ''
        ? evyNormalizeCampaignText($payload['nome']) : null;
    $cityFilter = isset($payload['cidade']) && is_string($payload['cidade']) && trim($payload['cidade']) !== ''
        ? evyNormalizeCampaignText($payload['cidade']) : null;
    if ($cityFilter !== null && !empty($loaded['city_coverage_sparse'])) {
        $warnings[] = 'city_coverage_sparse: apenas ~7.6% dos clientes possuem city_id preenchido no CRM';
    }

    $rawOriginFilter = $payload['origem'] ?? ($payload['origem_proposta'] ?? null);
    $originFilter = is_string($rawOriginFilter) && trim($rawOriginFilter) !== ''
        ? strtolower(trim($rawOriginFilter)) : null;
    $statusFilter = isset($payload['status_proposta']) && is_string($payload['status_proposta']) && trim($payload['status_proposta']) !== ''
        ? strtolower(trim($payload['status_proposta'])) : null;
    $deliveryStateFilter = isset($payload['estado_envio']) && is_string($payload['estado_envio']) && trim($payload['estado_envio']) !== ''
        ? strtolower(trim($payload['estado_envio'])) : null;
    $onlyRequested = !empty($payload['somente_solicitadas']);
    $onlyScheduled = !empty($payload['somente_agendadas']);
    $onlyConfirmedSend = !empty($payload['somente_envio_comprovado']);
    $onlyDelivered = !empty($payload['somente_entregues']);
    $onlyRead = !empty($payload['somente_lidas']);
    $comprouFilter = array_key_exists('comprou', $payload) && $payload['comprou'] !== null
        ? (bool) $payload['comprou']
        : ((!empty($payload['somente_nao_compradores']) || !empty($payload['excluir_compradores_ano'])) ? false : null);
    $requirePostProposalPurchase = !empty($payload['compra_apos_proposta']);
    $filterMarketing = array_key_exists('elegivel_marketing', $payload) && $payload['elegivel_marketing'] !== null
        ? (bool) $payload['elegivel_marketing'] : null;

    $filtered = [];
    $excludedUnknownBuyerCount = 0;
    $partialEvidenceHits = 0;

    foreach ($loaded['events'] as $entry) {
        $ev = $entry['raw'];
        $pInfo = $entry['phone'];
        $cm = $entry['customer'];
        $nr = $entry['name'];
        $proof = $entry['evidence'];
        $purch = $entry['purchase'];
        $supp = $entry['suppression'];

        if ($proof['coverage'] === 'partial') {
            $partialEvidenceHits++;
        }

        if ($nameFilter !== null) {
            $nNorm = evyNormalizeCampaignText($nr['name']);
            if ($nNorm === '' || !str_contains($nNorm, $nameFilter)) {
                continue;
            }
        }
        if ($cityFilter !== null) {
            $cNorm = evyNormalizeCampaignText($cm['customer_city']);
            if ($cNorm === '' || !str_contains($cNorm, $cityFilter)) {
                continue;
            }
        }
        if ($originFilter !== null && strtolower((string) $ev['origin']) !== $originFilter) {
            continue;
        }
        if ($statusFilter !== null && strtolower((string) $ev['proposal_status']) !== $statusFilter) {
            continue;
        }
        if ($onlyRequested && !in_array($ev['origin'], ['natal_click', 'extension', 'manager', 'zapi_group_intent', 'operator_dispatch'], true)) {
            continue;
        }
        if ($onlyScheduled && $ev['scheduled_id'] === null && $ev['scheduled_at'] === null) {
            continue;
        }
        if ($onlyConfirmedSend && $proof['provider_accepted'] !== true) {
            continue;
        }
        if ($onlyDelivered && $proof['delivered'] !== true) {
            continue;
        }
        if ($onlyRead && $proof['read'] !== true) {
            continue;
        }
        if ($deliveryStateFilter !== null) {
            $ds = (string) $proof['delivery_state'];
            $matchesDs = match ($deliveryStateFilter) {
                'delivered' => $proof['delivered'] === true,
                'read' => $proof['read'] === true,
                'accepted' => $proof['provider_accepted'] === true,
                'failed' => $proof['failed'] === true || $ds === 'failed',
                'blocked' => $ds === 'blocked',
                'unknown' => $ds === 'unknown' || $ds === 'outcome_unknown',
                'legacy_stage_only' => $ds === 'legacy_stage_done_unverified' || ($ds === 'unknown' && !empty($proof['legacy_stage_completed'])),
                'queued_or_sent' => in_array($ds, ['submitted_unconfirmed', 'not_confirmed', 'provider_accepted'], true),
                default => $ds === $deliveryStateFilter,
            };
            if (!$matchesDs) {
                continue;
            }
        }
        if ($comprouFilter !== null) {
            if ($purch === null || $purch['purchased'] === null) {
                // Strict 3-state: unknown identity is NEVER silently classified as buyer or non-buyer!
                $excludedUnknownBuyerCount++;
                continue;
            }
            if ($purch['purchased'] !== $comprouFilter) {
                continue;
            }
        }
        if ($requirePostProposalPurchase) {
            if ($purch === null || $purch['purchased_after_proposal'] !== true) {
                continue;
            }
        }
        if ($filterMarketing !== null) {
            if ($supp === null || $supp['marketing_eligible'] !== $filterMarketing) {
                continue;
            }
        }

        $sortTs = match ($campoData) {
            'cadastro_contato' => $ev['contact_created_at'] ?? $entry['ref_ts'] ?? '',
            'intencao_aceita' => $ev['intent_accepted_at'] ?? $entry['ref_ts'] ?? '',
            'agendamento' => $ev['scheduled_at'] ?? $entry['ref_ts'] ?? '',
            'aceite_provedor' => $proof['accepted_at'] ?? '',
            'entrega' => $proof['delivered_at'] ?? '',
            'leitura' => $proof['read_at'] ?? '',
            'compra' => $purch['first_purchase_at'] ?? '',
            default => $entry['ref_ts'] ?? '',
        };
        if ($sortTs === '' && in_array($campoData, ['aceite_provedor', 'entrega', 'leitura', 'compra'], true)) {
            continue;
        }

        $yr = $sortTs !== '' && strlen($sortTs) >= 4 ? (int) substr($sortTs, 0, 4) : null;

        $filtered[] = [
            '_sort_ts' => $sortTs,
            '_source_rank' => (int) $ev['source_rank'],
            '_row_id' => (int) $ev['row_id'],
            '_customer_id' => $cm['customer_id'],
            '_identity_status' => $cm['identity_status'],
            '_phone_e164' => $pInfo['phone_e164'],
            '_entry' => $entry,
            '_year' => $yr,
        ];
    }

    if ($excludedUnknownBuyerCount > 0) {
        $warnings[] = 'unknown_identity_contacts_excluded_from_non_buyers:' . $excludedUnknownBuyerCount;
    }

    $totalMatching = count($filtered);
    usort($filtered, static fn (array $a, array $b): int => evyCampaignCompareSortKeys($a, $b, $direction));
    $deduped = evyCampaignDeduplicateRows($filtered, $dedupeMode);
    $totalUnique = count($deduped);

    $page = evyCampaignPaginateSortedRows(
        $deduped,
        $limit,
        $cursorState,
        $direction,
        $cursorSecret,
        $operatorId,
        $actionKey,
        $filtersHash,
        $asOfBrt
    );

    $rowsOut = [];
    foreach ($page['rows'] as $row) {
        $entry = $row['_entry'];
        $ev = $entry['raw'];
        $pInfo = $entry['phone'];
        $cm = $entry['customer'];
        $nr = $entry['name'];
        $proof = $entry['evidence'];
        $purch = $entry['purchase'];
        $supp = $entry['suppression'];

        $fullRow = [
            'nome' => $nr['name'],
            'telefone' => $pInfo['phone_formatted'] ?? $pInfo['phone_raw'],
            'whatsapp' => $pInfo['phone_e164'] ?? $pInfo['phone_raw'],
            'telefone_e164' => $pInfo['phone_e164'],
            'telefone_status' => $pInfo['phone_status'],
            'campanha_id' => $ev['campaign_id'],
            'campanha_nome' => $ev['campaign_name'],
            'ano' => $row['_year'],
            'data_hora' => $row['_sort_ts'] !== '' ? $row['_sort_ts'] : null,
            'status' => $ev['proposal_status'],
            'origem' => $ev['origin'],
            'envio_estado' => $proof['delivery_state'],
            'cliente_uuid' => $cm['customer_uuid'],
            'compra_verificada' => $purch !== null ? $purch['purchased'] : null,
            'compra_apos_proposta' => $purch !== null ? $purch['purchased_after_proposal'] : null,
            'elegivel_marketing' => $supp !== null ? $supp['marketing_eligible'] : null,
            'nome_origem' => $nr['name_source'],
            'cidade' => $cm['customer_city'],
            'crm_customer_url' => $cm['crm_customer_url'],
            'lead_id' => $ev['lead_id'],
            'lead_status' => $ev['lead_status'],
            'request_id' => $ev['request_id'],
            'dispatch_uuid' => $ev['dispatch_uuid'],
            'intent_state' => $ev['intent_state'],
            'agendamento_id' => $ev['scheduled_id'],
            'contato_id' => $ev['contact_id'],
            'data_solicitacao' => $ev['request_created_at'],
            'data_intencao_aceita' => $ev['intent_accepted_at'],
            'data_agendamento' => $ev['scheduled_at'],
            'envio_aceito_em' => $proof['accepted_at'],
            'entregue_em' => $proof['delivered_at'],
            'lido_em' => $proof['read_at'],
            'primeira_compra_em' => $purch['first_purchase_at'] ?? null,
            'ocorrencias' => $row['_occurrences'] ?? 1,
            'primeira_aparicao' => $row['_first_seen_at'] ?? $row['_sort_ts'],
            'ultima_aparicao' => $row['_last_seen_at'] ?? $row['_sort_ts'],
            'identidade_status' => $cm['identity_status'],
            'telefone_compartilhado' => $cm['shared_phone'],
            'recipient_match' => $proof['recipient_match'],
            'etapa_inicial_aceita' => $proof['initial_stage_accepted'],
            'supressao_motivo' => $supp['suppression_reason'] ?? null,
            'is_production_canary' => $ev['is_production_canary'],
            'fontes_vinculadas' => $ev['sources_linked'],
            'variantes_telefone' => $pInfo['variants_e164'],
            'divergencias_nome' => $nr['name_divergences'],
            'candidatos_cliente' => $cm['ambiguous_candidates'],
            'evidencia_itens' => $proof['items'],
        ];

        $rowsOut[] = evyCampaignProjectRowFields($fullRow, $profile, $requestedFields);
    }

    if ($requestAll && $page['has_more'] && !$exportMode) {
        $warnings[] = 'result_exceeds_single_chat_page_use_cursor_or_crm_campanhas_exportar_contatos';
    }

    $hasPartialCoverage = $loaded['truncated']
        || $partialEvidenceHits > 0
        || in_array('partial', $loaded['coverage_by_source'], true)
        || in_array('unavailable', $loaded['coverage_by_source'], true);

    return [
        'source' => 'CRM_UNIVERSAL_PROPOSALS_READ_ONLY',
        'as_of' => (new DateTimeImmutable($asOfBrt, evyCampaignTimezone()))->format(DateTimeInterface::ATOM),
        'timezone' => EVY_CAMPAIGN_TZ,
        'profile' => $profile,
        'coverage' => $hasPartialCoverage ? 'partial' : 'complete',
        'coverage_by_source' => $loaded['coverage_by_source'],
        'filters_applied' => $filtersApplied,
        'resolved_campaigns' => array_map(static fn (array $c): array => [
            'campaign_id' => $c['campaign_id'],
            'name' => $c['name'],
            'category' => $c['category'],
            'evidence_reason' => $c['evidence_reason'],
            'reused_across_years' => $c['reused_across_years'],
        ], $loaded['resolved_campaigns']),
        'candidate_campaigns' => array_map(static fn (array $c): array => [
            'campaign_id' => $c['campaign_id'],
            'name' => $c['name'],
            'category' => $c['category'],
            'evidence_reason' => $c['evidence_reason'],
        ], $loaded['candidate_campaigns']),
        'total_matching' => $totalMatching,
        'total_unique' => $totalUnique,
        'returned_count' => count($rowsOut),
        'has_more' => $page['has_more'],
        'next_cursor' => $page['next_cursor'],
        'truncated' => $loaded['truncated'],
        'warnings' => array_values(array_unique($warnings)),
        'rows' => $rowsOut,
    ];
}
