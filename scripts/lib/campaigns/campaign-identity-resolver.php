<?php
declare(strict_types=1);

/**
 * Universal Campaign Engine — Identity, Phones & Name Provenance Resolver.
 * Reuses scripts/crm-proposal-history-phones.php strictly (zero divergent phone parsing).
 * Never exposes CPF, residential address, birth date, credentials, or participants.
 */

require_once dirname(__DIR__, 2) . '/crm-proposal-history-phones.php';

function evyFormatBrPhone(?string $e164): ?string
{
    if ($e164 === null || !str_starts_with($e164, '+55')) {
        return null;
    }
    $nat = substr($e164, 3);
    if (strlen($nat) === 11) {
        return sprintf('(%s) %s-%s', substr($nat, 0, 2), substr($nat, 2, 5), substr($nat, 7));
    }
    if (strlen($nat) === 10) {
        return sprintf('(%s) %s-%s', substr($nat, 0, 2), substr($nat, 2, 4), substr($nat, 6));
    }
    return $e164;
}

/**
 * Parse a raw phone into a full canonical identity descriptor without guessing 9th digit as proof.
 */
function evyCampaignAnalyzePhone(?string $raw): array
{
    $trimmed = $raw !== null ? trim($raw) : '';
    if ($trimmed === '') {
        return [
            'phone_raw' => null,
            'phone_e164' => null,
            'phone_canonical_e164' => null,
            'phone_formatted' => null,
            'phone_status' => 'missing',
            'variants_e164' => [],
            'legacy_variant_warning' => null,
        ];
    }
    $parsed = evyProposalPhoneVariants($trimmed);
    if ($parsed === null) {
        return [
            'phone_raw' => $trimmed,
            'phone_e164' => null,
            'phone_canonical_e164' => null,
            'phone_formatted' => null,
            'phone_status' => 'invalid',
            'variants_e164' => [],
            'legacy_variant_warning' => null,
        ];
    }
    return [
        'phone_raw' => $trimmed,
        'phone_e164' => $parsed['input_e164'],
        'phone_canonical_e164' => $parsed['canonical_e164'],
        'phone_formatted' => evyFormatBrPhone($parsed['input_e164']),
        'phone_status' => $parsed['status'],
        'variants_e164' => $parsed['variants_e164'],
        'legacy_variant_warning' => $parsed['match_warning'],
    ];
}

/**
 * Build lookup tokens for exact + legacy-candidate DB matching (never last-8 suffix).
 *
 * @param string[] $variantsE164
 * @return array{e164: string[], raw_tokens: string[]}
 */
function evyCampaignPhoneLookupTokens(array $variantsE164): array
{
    $e164Set = [];
    $tokSet = [];
    foreach ($variantsE164 as $e164) {
        if (!str_starts_with($e164, '+55')) {
            continue;
        }
        $e164Set[$e164] = true;
        $nat = substr($e164, 3);
        $tokSet[$nat] = true;
        $tokSet['55' . $nat] = true;
        $tokSet[$e164] = true;
        $fmt = evyFormatBrPhone($e164);
        if ($fmt !== null) {
            $tokSet[$fmt] = true;
        }
    }
    return [
        'e164' => array_keys($e164Set),
        'raw_tokens' => array_keys($tokSet),
    ];
}

/**
 * Resolve best name using explicit provenance hierarchy without fabricating names.
 *
 * @param array{
 *   customer_name?: ?string,
 *   proposal_name?: ?string,
 *   contact_name?: ?string,
 *   lead_name?: ?string
 * } $sources
 * @return array{name: ?string, name_source: ?string, name_divergences: array<string,string>}
 */
function evyCampaignResolveName(array $sources): array
{
    $order = [
        'customer_verified' => trim((string) ($sources['customer_name'] ?? '')),
        'proposal_input' => trim((string) ($sources['proposal_name'] ?? '')),
        'campaign_contact' => trim((string) ($sources['contact_name'] ?? '')),
        'lead' => trim((string) ($sources['lead_name'] ?? '')),
    ];

    $chosenName = null;
    $chosenSource = null;
    $nonEmpty = [];
    foreach ($order as $src => $val) {
        if ($val !== '') {
            $nonEmpty[$src] = $val;
            if ($chosenName === null) {
                $chosenName = $val;
                $chosenSource = $src;
            }
        }
    }

    $divergences = [];
    if ($chosenName !== null && count($nonEmpty) > 1) {
        $chosenNorm = mb_strtolower(preg_replace('/\s+/u', ' ', $chosenName) ?? $chosenName, 'UTF-8');
        foreach ($nonEmpty as $src => $val) {
            if ($src === $chosenSource) {
                continue;
            }
            $valNorm = mb_strtolower(preg_replace('/\s+/u', ' ', $val) ?? $val, 'UTF-8');
            if ($valNorm !== $chosenNorm) {
                $divergences[$src] = $val;
            }
        }
    }

    return [
        'name' => $chosenName,
        'name_source' => $chosenSource,
        'name_divergences' => $divergences,
    ];
}

/**
 * Batch-resolve customers (and city names) for a list of phone descriptors and optional explicit customer IDs.
 * Detects shared phones cleanly and never merges two distinct customers.
 *
 * @param array<int,array> $phoneDescriptors
 * @param int[] $explicitCustomerIds
 * @return array{
 *   by_e164: array<string,array<int,array>>,
 *   by_id: array<int,array>,
 *   city_coverage_sparse: bool
 * }
 */
function evyCampaignBatchResolveCustomers(array $phoneDescriptors, array $explicitCustomerIds = []): array
{
    $DB = \Illuminate\Support\Facades\DB::class;
    $Schema = \Illuminate\Support\Facades\Schema::class;

    if (!$Schema::hasTable('customers')) {
        return ['by_e164' => [], 'by_id' => [], 'city_coverage_sparse' => true];
    }

    $custCols = $Schema::getColumnListing('customers');
    $hasE164 = in_array('whatsapp_e164', $custCols, true) && in_array('phone_e164', $custCols, true);
    $hasCityId = in_array('city_id', $custCols, true) && $Schema::hasTable('cities');

    $allE164 = [];
    $allRawTokens = [];
    foreach ($phoneDescriptors as $pd) {
        $toks = evyCampaignPhoneLookupTokens($pd['variants_e164'] ?? []);
        foreach ($toks['e164'] as $e) {
            $allE164[$e] = true;
        }
        foreach ($toks['raw_tokens'] as $rt) {
            $allRawTokens[$rt] = true;
        }
    }

    $e164List = array_keys($allE164);
    $rawTokenList = array_keys($allRawTokens);
    $explicitIds = array_values(array_unique(array_filter(array_map('intval', $explicitCustomerIds), static fn (int $x): bool => $x > 0)));

    $selectCols = ['c.id', 'c.uuid', 'c.name', 'c.whatsapp', 'c.phone', 'c.created_at'];
    if ($hasE164) {
        $selectCols[] = 'c.whatsapp_e164';
        $selectCols[] = 'c.phone_e164';
    }
    if ($hasCityId) {
        $selectCols[] = 'c.city_id';
        $selectCols[] = 'ci.name as city_name';
    }

    $byId = [];
    $fetchBatch = static function (callable $applyWhere) use ($DB, $selectCols, $hasCityId, &$byId): void {
        $q = $DB::table('customers as c');
        if ($hasCityId) {
            $q->leftJoin('cities as ci', 'ci.id', '=', 'c.city_id');
        }
        $applyWhere($q);
        foreach ($q->get($selectCols) as $row) {
            $id = (int) $row->id;
            if (!isset($byId[$id])) {
                $byId[$id] = $row;
            }
        }
    };

    foreach (array_chunk($explicitIds, 400) as $chunk) {
        $fetchBatch(static fn ($q) => $q->whereIn('c.id', $chunk));
    }
    if ($hasE164) {
        foreach (array_chunk($e164List, 400) as $chunk) {
            $fetchBatch(static fn ($q) => $q->whereIn('c.whatsapp_e164', $chunk)->orWhereIn('c.phone_e164', $chunk));
        }
    }
    foreach (array_chunk($rawTokenList, 400) as $chunk) {
        $fetchBatch(static fn ($q) => $q->whereIn('c.whatsapp', $chunk)->orWhereIn('c.phone', $chunk));
    }

    $projectedById = [];
    $byE164 = [];
    $withCity = 0;
    foreach ($byId as $id => $row) {
        $phoneInputs = array_filter([
            $hasE164 ? ($row->whatsapp_e164 ?? null) : null,
            $hasE164 ? ($row->phone_e164 ?? null) : null,
            $row->whatsapp ?? null,
            $row->phone ?? null,
        ], static fn ($v): bool => is_string($v) && trim($v) !== '');

        $exactSet = [];
        $allVariantsSet = [];
        foreach ($phoneInputs as $pRaw) {
            $parsed = evyProposalPhoneVariants($pRaw);
            if ($parsed !== null) {
                $exactSet[$parsed['input_e164']] = true;
                foreach ($parsed['variants_e164'] as $vE164) {
                    $allVariantsSet[$vE164] = true;
                }
            }
        }

        $cityName = $hasCityId && !empty($row->city_name) ? trim((string) $row->city_name) : null;
        if ($cityName !== null) {
            $withCity++;
        }

        $uuid = (string) ($row->uuid ?? '');
        $proj = [
            'id' => $id,
            'uuid' => $uuid !== '' ? $uuid : null,
            'name' => trim((string) ($row->name ?? '')) ?: null,
            'city' => $cityName,
            'created_at' => evyCampaignNormalizeBrtTimestamp($row->created_at ?? null),
            'exact_e164s' => array_keys($exactSet),
            'variants_e164' => array_keys($allVariantsSet),
            'crm_customer_url' => $uuid !== '' ? 'https://evydencia.com/gestao/clientes/' . $uuid . '/consultar' : null,
        ];
        $projectedById[$id] = $proj;

        foreach (array_keys($allVariantsSet) as $vE164) {
            $byE164[$vE164][$id] = $proj;
        }
    }

    return [
        'by_e164' => $byE164,
        'by_id' => $projectedById,
        'city_coverage_sparse' => count($projectedById) === 0 || ($withCity / max(1, count($projectedById))) < 0.5,
    ];
}

/**
 * Match a single contact phone (and optional authoritative customer_id) against batch-resolved customers.
 * Never merges shared-phone customers.
 *
 * @return array{
 *   customer_id: ?int,
 *   customer_uuid: ?string,
 *   customer_name: ?string,
 *   customer_city: ?string,
 *   customer_created_at: ?string,
 *   crm_customer_url: ?string,
 *   identity_status: string,
 *   match_strength: string,
 *   shared_phone: bool,
 *   ambiguous_candidates: array<int,array>
 * }
 */
function evyCampaignMatchCustomer(array $phoneInfo, ?int $authoritativeCustomerId, array $resolvedCustomers): array
{
    $byId = $resolvedCustomers['by_id'] ?? [];
    $byE164 = $resolvedCustomers['by_e164'] ?? [];

    // 1. Authoritative direct customer_id (e.g. proposal_dispatches.resolved_customer_id or single-contact schedule)
    if ($authoritativeCustomerId !== null && isset($byId[$authoritativeCustomerId])) {
        $c = $byId[$authoritativeCustomerId];
        $inputE164 = $phoneInfo['phone_e164'];
        $samePhonePeers = $inputE164 !== null ? array_values($byE164[$inputE164] ?? []) : [];
        $exactPeers = array_values(array_filter(
            $samePhonePeers,
            static fn (array $p): bool => $inputE164 !== null && in_array($inputE164, $p['exact_e164s'], true)
        ));
        return [
            'customer_id' => $c['id'],
            'customer_uuid' => $c['uuid'],
            'customer_name' => $c['name'],
            'customer_city' => $c['city'],
            'customer_created_at' => $c['created_at'],
            'crm_customer_url' => $c['crm_customer_url'],
            'identity_status' => 'verified',
            'match_strength' => 'direct_customer_id',
            'shared_phone' => count($exactPeers) > 1,
            'ambiguous_candidates' => [],
        ];
    }

    $inputE164 = $phoneInfo['phone_e164'];
    if ($inputE164 === null) {
        return [
            'customer_id' => null, 'customer_uuid' => null, 'customer_name' => null,
            'customer_city' => null, 'customer_created_at' => null, 'crm_customer_url' => null,
            'identity_status' => 'unresolved', 'match_strength' => 'no_valid_phone',
            'shared_phone' => false, 'ambiguous_candidates' => [],
        ];
    }

    $candidatesMap = [];
    foreach ($phoneInfo['variants_e164'] as $vE164) {
        foreach ($byE164[$vE164] ?? [] as $cid => $cust) {
            $candidatesMap[$cid] = $cust;
        }
    }

    if ($candidatesMap === []) {
        return [
            'customer_id' => null, 'customer_uuid' => null, 'customer_name' => null,
            'customer_city' => null, 'customer_created_at' => null, 'crm_customer_url' => null,
            'identity_status' => 'not_registered_customer', 'match_strength' => 'none',
            'shared_phone' => false, 'ambiguous_candidates' => [],
        ];
    }

    $exact = [];
    $variantOnly = [];
    foreach ($candidatesMap as $cust) {
        if (in_array($inputE164, $cust['exact_e164s'], true)) {
            $exact[] = $cust;
        } else {
            $variantOnly[] = $cust;
        }
    }

    if (count($exact) === 1) {
        $c = $exact[0];
        return [
            'customer_id' => $c['id'],
            'customer_uuid' => $c['uuid'],
            'customer_name' => $c['name'],
            'customer_city' => $c['city'],
            'customer_created_at' => $c['created_at'],
            'crm_customer_url' => $c['crm_customer_url'],
            'identity_status' => 'verified',
            'match_strength' => 'exact',
            'shared_phone' => false,
            'ambiguous_candidates' => array_map(static fn (array $v): array => [
                'customer_uuid' => $v['uuid'], 'name' => $v['name'], 'match_strength' => 'legacy_variant',
            ], $variantOnly),
        ];
    }

    if (count($exact) > 1) {
        // Shared phone across multiple customers: DO NOT merge or pick arbitrarily
        return [
            'customer_id' => null, 'customer_uuid' => null, 'customer_name' => null,
            'customer_city' => null, 'customer_created_at' => null, 'crm_customer_url' => null,
            'identity_status' => 'ambiguous_shared_phone',
            'match_strength' => 'shared_phone_ambiguous',
            'shared_phone' => true,
            'ambiguous_candidates' => array_map(static fn (array $v): array => [
                'customer_uuid' => $v['uuid'], 'name' => $v['name'], 'match_strength' => 'exact_shared',
            ], $exact),
        ];
    }

    // Only 8/9-digit legacy variant candidate(s): NOT automatic identity proof!
    return [
        'customer_id' => null, 'customer_uuid' => null, 'customer_name' => null,
        'customer_city' => null, 'customer_created_at' => null, 'crm_customer_url' => null,
        'identity_status' => 'legacy_variant_candidate_unconfirmed',
        'match_strength' => 'legacy_variant',
        'shared_phone' => count($variantOnly) > 1,
        'ambiguous_candidates' => array_map(static fn (array $v): array => [
            'customer_uuid' => $v['uuid'], 'name' => $v['name'], 'match_strength' => 'legacy_variant',
        ], $variantOnly),
    ];
}

/**
 * Deduplicate sorted rows BEFORE applying final LIMIT.
 * Modes:
 *  - 'none': keep every row
 *  - 'exact_phone': group by exact input_e164 (never merges 8-digit vs 9-digit variants)
 *  - 'verified_identity': group by verified customer_id when unambiguous, else exact input_e164
 *
 * Preserves attempt_count, first_seen_at, last_seen_at on the winning row.
 */
function evyCampaignDeduplicateRows(array $sortedRows, string $mode = 'none'): array
{
    if ($mode === 'none' || $sortedRows === []) {
        return $sortedRows;
    }
    $kept = [];
    $keyToIndex = [];
    foreach ($sortedRows as $row) {
        $custId = $row['_customer_id'] ?? null;
        $identityStatus = (string) ($row['_identity_status'] ?? 'unresolved');
        $exactE164 = $row['_phone_e164'] ?? null;

        if ($mode === 'verified_identity') {
            if ($custId !== null && $identityStatus === 'verified') {
                $dedupeKey = 'cust:' . $custId;
            } elseif ($identityStatus === 'ambiguous_shared_phone') {
                // Never collapse distinct people sharing one phone under verified_identity mode
                $dedupeKey = 'row:' . (string) ($row['_source_rank'] ?? 0) . ':' . (string) ($row['_row_id'] ?? count($kept));
            } elseif (is_string($exactE164) && $exactE164 !== '') {
                $dedupeKey = 'e164:' . $exactE164;
            } else {
                $dedupeKey = 'row:' . (string) ($row['_source_rank'] ?? 0) . ':' . (string) ($row['_row_id'] ?? count($kept));
            }
        } elseif (is_string($exactE164) && $exactE164 !== '') {
            $dedupeKey = 'e164:' . $exactE164;
        } else {
            // Unresolved/invalid phone cannot be safely collapsed
            $dedupeKey = 'row:' . (string) ($row['_source_rank'] ?? 0) . ':' . (string) ($row['_row_id'] ?? count($kept));
        }

        $rowTs = (string) ($row['_sort_ts'] ?? '');
        if (!isset($keyToIndex[$dedupeKey])) {
            $row['_occurrences'] = 1;
            $row['_first_seen_at'] = $rowTs !== '' ? $rowTs : null;
            $row['_last_seen_at'] = $rowTs !== '' ? $rowTs : null;
            $keyToIndex[$dedupeKey] = count($kept);
            $kept[] = $row;
        } else {
            $idx = $keyToIndex[$dedupeKey];
            $kept[$idx]['_occurrences'] = ($kept[$idx]['_occurrences'] ?? 1) + 1;
            if ($rowTs !== '') {
                if ($kept[$idx]['_first_seen_at'] === null || $rowTs < $kept[$idx]['_first_seen_at']) {
                    $kept[$idx]['_first_seen_at'] = $rowTs;
                }
                if ($kept[$idx]['_last_seen_at'] === null || $rowTs > $kept[$idx]['_last_seen_at']) {
                    $kept[$idx]['_last_seen_at'] = $rowTs;
                }
            }
        }
    }
    return $kept;
}
