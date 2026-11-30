<?php
declare(strict_types=1);

/**
 * Universal Campaign Engine — Tool D (campaigns.statistics).
 * Produces aggregate commercial metrics without loading nominal lists into chat.
 * Always states conversion denominators explicitly and never presents partial
 * historical coverage as complete acceptance or conversion metrics.
 */

require_once __DIR__ . '/campaign-proposal-query.php';

function evyExecuteCampaignsStatistics(array $payload): array
{
    $asOfDt = evyCampaignNowBrt($payload['as_of'] ?? null);
    $asOfBrt = $asOfDt->format('Y-m-d H:i:s');

    $agruparPor = in_array($payload['agrupar_por'] ?? 'ano', [
        'campanha', 'ano', 'mes', 'dia', 'hora', 'cidade', 'origem', 'situacao_comercial',
    ], true) ? (string) ($payload['agrupar_por'] ?? 'ano') : 'ano';

    $escopoFonte = in_array($payload['fonte'] ?? 'propostas', ['propostas', 'campanhas'], true)
        ? (string) ($payload['fonte'] ?? 'propostas') : 'propostas';

    $warnings = [];

    if ($escopoFonte === 'propostas') {
        $loadPayload = $payload + ['incluir_compras' => ($payload['incluir_compras'] ?? true) !== false];
        $loaded = evyCampaignLoadUnifiedProposals($loadPayload, $asOfBrt, false);
        $warnings = array_merge($warnings, $loaded['warnings']);
        if ($agruparPor === 'cidade' && !empty($loaded['city_coverage_sparse'])) {
            $warnings[] = 'city_coverage_sparse: apenas ~7.6% dos clientes possuem city_id; maioria agrupada em cidade_desconhecida';
        }

        $buckets = [];
        $totals = [
            'raw_records' => 0,
            'unique_phones_set' => [],
            'verified_identities_set' => [],
            'confirmed_proposals' => 0,
            'scheduled_count' => 0,
            'provider_accepted_count' => 0,
            'delivered_count' => 0,
            'read_count' => 0,
            'failed_count' => 0,
            'unknown_delivery_count' => 0,
            'buyers_verified_set' => [],
            'non_buyers_verified_set' => [],
            'unknown_buyer_count' => 0,
        ];

        foreach ($loaded['events'] as $entry) {
            $ev = $entry['raw'];
            $pInfo = $entry['phone'];
            $cm = $entry['customer'];
            $proof = $entry['evidence'];
            $purch = $entry['purchase'];
            $ts = $entry['ref_ts'] ?? '';

            $key = match ($agruparPor) {
                'campanha' => (string) ($ev['campaign_id'] ?? 'sem_campanha'),
                'ano' => strlen($ts) >= 4 ? substr($ts, 0, 4) : 'desconhecido',
                'mes' => strlen($ts) >= 7 ? substr($ts, 0, 7) : 'desconhecido',
                'dia' => strlen($ts) >= 10 ? substr($ts, 0, 10) : 'desconhecido',
                'hora' => strlen($ts) >= 13 ? substr($ts, 11, 2) . 'h' : 'desconhecido',
                'cidade' => $cm['customer_city'] ?? 'cidade_desconhecida',
                'origem' => (string) ($ev['origin'] ?? 'desconhecida'),
                'situacao_comercial' => $purch === null || $purch['purchased'] === null
                    ? 'identidade_ou_compra_desconhecida'
                    : ($purch['purchased'] ? 'comprador' : 'nao_comprador'),
                default => 'geral',
            };
            $label = $agruparPor === 'campanha'
                ? sprintf('#%s — %s', (string) ($ev['campaign_id'] ?? '?'), (string) ($ev['campaign_name'] ?? 'Sem campanha'))
                : $key;

            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'group_key' => $key,
                    'group_label' => $label,
                    'raw_records' => 0,
                    'unique_phones_set' => [],
                    'verified_identities_set' => [],
                    'confirmed_proposals' => 0,
                    'scheduled_count' => 0,
                    'provider_accepted_count' => 0,
                    'delivered_count' => 0,
                    'read_count' => 0,
                    'failed_count' => 0,
                    'unknown_delivery_count' => 0,
                    'buyers_verified_set' => [],
                    'non_buyers_verified_set' => [],
                    'unknown_buyer_count' => 0,
                ];
            }

            $b = &$buckets[$key];
            $b['raw_records']++;
            $totals['raw_records']++;

            if ($pInfo['phone_e164'] !== null) {
                $b['unique_phones_set'][$pInfo['phone_e164']] = true;
                $totals['unique_phones_set'][$pInfo['phone_e164']] = true;
            }
            if ($cm['customer_id'] !== null && $cm['identity_status'] === 'verified') {
                $b['verified_identities_set'][$cm['customer_id']] = true;
                $totals['verified_identities_set'][$cm['customer_id']] = true;
            }
            if ($ev['dispatch_id'] !== null || $ev['intent_id'] !== null || $proof['provider_accepted'] === true) {
                $b['confirmed_proposals']++;
                $totals['confirmed_proposals']++;
            }
            if ($ev['scheduled_id'] !== null || $ev['scheduled_at'] !== null) {
                $b['scheduled_count']++;
                $totals['scheduled_count']++;
            }
            if ($proof['provider_accepted'] === true) {
                $b['provider_accepted_count']++;
                $totals['provider_accepted_count']++;
            }
            if ($proof['delivered'] === true) {
                $b['delivered_count']++;
                $totals['delivered_count']++;
            }
            if ($proof['read'] === true) {
                $b['read_count']++;
                $totals['read_count']++;
            }
            if ($proof['failed'] === true) {
                $b['failed_count']++;
                $totals['failed_count']++;
            }
            if ($proof['delivery_state'] === 'unknown' || $proof['delivery_state'] === 'outcome_unknown' || $proof['delivery_state'] === 'legacy_stage_done_unverified') {
                $b['unknown_delivery_count']++;
                $totals['unknown_delivery_count']++;
            }

            if ($purch === null || $purch['purchased'] === null) {
                $b['unknown_buyer_count']++;
                $totals['unknown_buyer_count']++;
            } elseif ($purch['purchased'] === true && $cm['customer_id'] !== null) {
                $b['buyers_verified_set'][$cm['customer_id']] = true;
                $totals['buyers_verified_set'][$cm['customer_id']] = true;
            } elseif ($purch['purchased'] === false && $cm['customer_id'] !== null) {
                $b['non_buyers_verified_set'][$cm['customer_id']] = true;
                $totals['non_buyers_verified_set'][$cm['customer_id']] = true;
            }
            unset($b);
        }

        $finalizeBucket = static function (array $b): array {
            $uniqPhones = count($b['unique_phones_set']);
            $verIds = count($b['verified_identities_set']);
            $buyers = count($b['buyers_verified_set']);
            $knownBuyDenom = $verIds;
            $deliveryKnownDenom = max(0, $b['raw_records'] - $b['unknown_delivery_count']);

            return [
                'group_key' => $b['group_key'] ?? 'total',
                'group_label' => $b['group_label'] ?? 'Total',
                'raw_records' => $b['raw_records'],
                'unique_contacts' => $uniqPhones,
                'verified_identities' => $verIds,
                'confirmed_proposals' => $b['confirmed_proposals'],
                'scheduled' => $b['scheduled_count'],
                'provider_accepted' => $b['provider_accepted_count'],
                'delivered' => $b['delivered_count'],
                'read' => $b['read_count'],
                'failed' => $b['failed_count'],
                'delivery_unknown' => $b['unknown_delivery_count'],
                'delivery_coverage' => $b['unknown_delivery_count'] === 0 ? 'complete' : ($deliveryKnownDenom === 0 ? 'unavailable_legacy' : 'partial'),
                'buyers' => $buyers,
                'non_buyers_verified' => count($b['non_buyers_verified_set']),
                'buyer_status_unknown' => $b['unknown_buyer_count'],
                'observable_conversion' => [
                    'buyers_numerator' => $buyers,
                    'verified_identities_denominator' => $knownBuyDenom,
                    'unique_contacts_denominator' => $uniqPhones,
                    'denominator_definition' => 'buyers_verified_customers / verified_identities (contacts with unresolved or shared-phone identity excluded from verified denominator and reported separately in buyer_status_unknown)',
                    'rate_over_verified_identities_pct' => $knownBuyDenom > 0 ? round(($buyers / $knownBuyDenom) * 100, 2) : null,
                    'rate_over_unique_contacts_pct' => $uniqPhones > 0 ? round(($buyers / $uniqPhones) * 100, 2) : null,
                    'complete' => $b['unknown_buyer_count'] === 0 && $uniqPhones > 0,
                ],
                'acceptance_rate_observable' => [
                    'accepted_numerator' => $b['provider_accepted_count'],
                    'known_delivery_denominator' => $deliveryKnownDenom,
                    'rate_pct' => $deliveryKnownDenom > 0 ? round(($b['provider_accepted_count'] / $deliveryKnownDenom) * 100, 2) : null,
                    'complete' => $b['unknown_delivery_count'] === 0,
                ],
            ];
        };

        ksort($buckets);
        $groupsOut = array_values(array_map($finalizeBucket, $buckets));
        $summaryOut = $finalizeBucket($totals);
        unset($summaryOut['group_key'], $summaryOut['group_label']);

        $hasPartial = $loaded['truncated'] || $totals['unknown_delivery_count'] > 0 || $totals['unknown_buyer_count'] > 0;

        return [
            'source' => 'CRM_UNIVERSAL_CAMPAIGN_STATS_READ_ONLY',
            'as_of' => (new DateTimeImmutable($asOfBrt, evyCampaignTimezone()))->format(DateTimeInterface::ATOM),
            'timezone' => EVY_CAMPAIGN_TZ,
            'group_by' => $agruparPor,
            'scope_source' => 'propostas',
            'coverage' => $hasPartial ? 'partial' : 'complete',
            'coverage_by_source' => $loaded['coverage_by_source'],
            'filters_applied' => array_filter([
                'campanhas_ids' => $payload['campanhas_ids'] ?? null,
                'campanha_nome' => $payload['campanha_nome'] ?? null,
                'produto' => $payload['produto'] ?? null,
                'ano' => $payload['ano'] ?? null,
                'anos' => $payload['anos'] ?? null,
                'data_inicio' => $payload['data_inicio'] ?? null,
                'data_fim' => $payload['data_fim'] ?? null,
                'agrupar_por' => $agruparPor,
                'fonte' => $escopoFonte,
            ], static fn ($v): bool => $v !== null),
            'resolved_campaigns' => array_map(static fn (array $c): array => [
                'campaign_id' => $c['campaign_id'],
                'name' => $c['name'],
                'category' => $c['category'],
            ], $loaded['resolved_campaigns']),
            'summary' => $summaryOut,
            'total_matching' => $totals['raw_records'],
            'total_unique' => count($totals['unique_phones_set']),
            'returned_count' => count($groupsOut),
            'has_more' => false,
            'next_cursor' => null,
            'truncated' => $loaded['truncated'],
            'warnings' => array_values(array_unique($warnings)),
            'rows' => $groupsOut,
        ];
    }

    // General campaign statistics (SQL-direct across all 392 campaigns, zero full-table row loading into PHP)
    $timeWindow = evyCampaignBuildTimeWindows($payload, $asOfDt);
    $catalog = evyLoadCampaignCatalog(true, $timeWindow);
    $resolved = evyResolveCampaignFilter($catalog, $payload, false);
    $warnings = array_merge($warnings, $resolved['warnings']);

    $groups = [];
    $totContacts = 0;
    $totSched = 0;
    $totDelivContacts = 0;
    foreach ($resolved['resolved'] as $c) {
        $totContacts += (int) ($c['contact_count'] ?? 0);
        $totSched += (int) ($c['scheduled_count'] ?? 0);
        $totDelivContacts += (int) ($c['contacts_with_deliveries'] ?? 0);
        if ($agruparPor === 'ano') {
            foreach ($c['contacts_by_year'] as $yr => $cnt) {
                $k = (string) $yr;
                if (!isset($groups[$k])) {
                    $groups[$k] = ['group_key' => $k, 'group_label' => $k, 'raw_records' => 0, 'campaigns_count' => 0];
                }
                $groups[$k]['raw_records'] += (int) $cnt;
                $groups[$k]['campaigns_count']++;
            }
        } else {
            $k = (string) $c['campaign_id'];
            $groups[$k] = [
                'group_key' => $k,
                'group_label' => sprintf('#%d — %s', $c['campaign_id'], $c['name']),
                'category' => $c['category'],
                'raw_records' => (int) ($c['contact_count'] ?? 0),
                'unique_contacts_approx' => (int) ($c['distinct_phones_approx'] ?? 0),
                'scheduled' => (int) ($c['scheduled_count'] ?? 0),
                'contacts_with_deliveries' => (int) ($c['contacts_with_deliveries'] ?? 0),
                'delivery_coverage' => $c['delivery_evidence_coverage'],
                'observed_years' => $c['observed_years'],
            ];
        }
    }

    $groupsOut = array_values($groups);
    usort($groupsOut, static fn (array $a, array $b): int => ($b['raw_records'] <=> $a['raw_records']));
    $topLimit = min(200, max(1, (int) ($payload['limite'] ?? 50)));
    $hasMore = count($groupsOut) > $topLimit;
    $groupsOut = array_slice($groupsOut, 0, $topLimit);

    return [
        'source' => 'CRM_UNIVERSAL_CAMPAIGN_STATS_READ_ONLY',
        'as_of' => (new DateTimeImmutable($asOfBrt, evyCampaignTimezone()))->format(DateTimeInterface::ATOM),
        'timezone' => EVY_CAMPAIGN_TZ,
        'group_by' => $agruparPor,
        'scope_source' => 'campanhas',
        'coverage' => $totDelivContacts < $totContacts ? 'partial' : 'complete',
        'coverage_by_source' => [
            'campaigns' => 'complete',
            'contacts' => 'complete',
            'deliveries' => 'available_since_2026_08_13',
        ],
        'filters_applied' => array_filter([
            'busca' => $payload['busca'] ?? null,
            'produto' => $payload['produto'] ?? null,
            'ano' => $payload['ano'] ?? null,
            'anos' => $payload['anos'] ?? null,
            'agrupar_por' => $agruparPor,
            'fonte' => 'campanhas',
        ], static fn ($v): bool => $v !== null),
        'resolved_campaigns' => [],
        'summary' => [
            'campaigns_count' => count($resolved['resolved']),
            'raw_records' => $totContacts,
            'scheduled' => $totSched,
            'contacts_with_deliveries' => $totDelivContacts,
            'delivery_unknown' => max(0, $totContacts - $totDelivContacts),
        ],
        'total_matching' => $totContacts,
        'total_unique' => null,
        'returned_count' => count($groupsOut),
        'has_more' => $hasMore,
        'next_cursor' => null,
        'truncated' => $hasMore,
        'warnings' => array_values(array_unique($warnings)),
        'rows' => $groupsOut,
    ];
}
