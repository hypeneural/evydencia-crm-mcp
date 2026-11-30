<?php
declare(strict_types=1);

/**
 * Universal Campaign Engine — Tool A (campaigns.list) & Tool B (campaigns.contacts).
 * Read-only, batch-joined, keyset-paginated, zero N+1, zero PII in SQL logs.
 */

require_once __DIR__ . '/campaign-pagination.php';
require_once __DIR__ . '/campaign-resolver.php';
require_once __DIR__ . '/campaign-identity-resolver.php';
require_once __DIR__ . '/campaign-evidence-projector.php';
require_once __DIR__ . '/campaign-purchase-filter.php';
require_once __DIR__ . '/campaign-suppression-projector.php';

function evyCampaignProjectRowFields(array $fullRow, string $profile, ?array $requestedFields): array
{
    $compactKeys = ['nome', 'telefone', 'whatsapp', 'campanha_id', 'campanha_nome', 'ano', 'data_hora', 'status', 'cliente_uuid'];
    if (array_key_exists('origem', $fullRow)) {
        $compactKeys[] = 'origem';
    }
    if (array_key_exists('envio_estado', $fullRow)) {
        $compactKeys[] = 'envio_estado';
    }
    if (array_key_exists('compra_verificada', $fullRow) && $fullRow['compra_verificada'] !== null) {
        $compactKeys[] = 'compra_verificada';
    }
    if (array_key_exists('elegivel_marketing', $fullRow) && $fullRow['elegivel_marketing'] !== null) {
        $compactKeys[] = 'elegivel_marketing';
    }

    if (is_array($requestedFields) && $requestedFields !== []) {
        $allowedMap = [
            'nome' => 'nome', 'telefone' => 'telefone', 'whatsapp' => 'whatsapp',
            'telefone_e164' => 'telefone_e164', 'campanha_id' => 'campanha_id',
            'campanha_nome' => 'campanha_nome', 'ano' => 'ano', 'data_hora' => 'data_hora',
            'status' => 'status', 'cliente_uuid' => 'cliente_uuid', 'cidade' => 'cidade',
            'origem' => 'origem', 'envio_estado' => 'envio_estado',
            'compra_verificada' => 'compra_verificada', 'elegivel_marketing' => 'elegivel_marketing',
            'lead_id' => 'lead_id', 'crm_customer_url' => 'crm_customer_url',
        ];
        $out = [];
        foreach ($requestedFields as $f) {
            $k = $allowedMap[strtolower(trim((string) $f))] ?? null;
            if ($k !== null && array_key_exists($k, $fullRow)) {
                $out[$k] = $fullRow[$k];
            }
        }
        return $out;
    }

    if ($profile === 'compacto') {
        $out = [];
        foreach ($compactKeys as $k) {
            if (array_key_exists($k, $fullRow)) {
                $out[$k] = $fullRow[$k];
            }
        }
        return $out;
    }

    if ($profile === 'completo') {
        $auditOnly = ['auditoria', 'candidatos_cliente', 'divergencias_nome', 'variantes_telefone', 'fontes_vinculadas', 'evidencia_itens'];
        $out = $fullRow;
        foreach ($auditOnly as $k) {
            unset($out[$k]);
        }
        return $out;
    }

    return $fullRow;
}

/**
 * Tool A: campaigns.list
 */
function evyExecuteCampaignsList(array $payload, string $operatorId, string $cursorSecret): array
{
    $asOfDt = evyCampaignNowBrt($payload['as_of'] ?? null);
    $asOfBrt = $asOfDt->format('Y-m-d H:i:s');
    $includeCounts = ($payload['incluir_contagens'] ?? true) !== false;
    $limit = min(200, max(1, (int) ($payload['limite'] ?? 50)));
    $timeWindow = evyCampaignBuildTimeWindows($payload, $asOfDt);

    $onlyProposals = !empty($payload['apenas_propostas']);
    $onlyWithContacts = !empty($payload['somente_com_contatos']) || (array_key_exists('incluir_vazias', $payload) && $payload['incluir_vazias'] === false);
    $filtersApplied = [
        'busca' => $payload['busca'] ?? null,
        'campanhas_ids' => $payload['campanhas_ids'] ?? null,
        'produto' => $payload['produto'] ?? null,
        'ano' => $payload['ano'] ?? null,
        'anos' => $payload['anos'] ?? null,
        'data_inicio' => $payload['data_inicio'] ?? null,
        'data_fim' => $payload['data_fim'] ?? null,
        'classe_comunicacao' => $payload['classe_comunicacao'] ?? null,
        'categoria' => $payload['categoria'] ?? null,
        'apenas_propostas' => $onlyProposals ?: null,
        'somente_com_contatos' => $onlyWithContacts ?: null,
        'incluir_contagens' => $includeCounts,
    ];
    $filtersHash = evyCampaignFiltersHash('campaigns.list', $filtersApplied);

    $cursorState = null;
    if (!empty($payload['cursor']) && is_string($payload['cursor'])) {
        $cursorState = evyCampaignDecodeCursor($payload['cursor'], $cursorSecret, $operatorId, 'campaigns.list', $filtersHash);
        if (!empty($cursorState['as_of'])) {
            $asOfBrt = (string) $cursorState['as_of'];
        }
    }

    $catalog = evyLoadCampaignCatalog($includeCounts, $timeWindow);
    $resolved = evyResolveCampaignFilter($catalog, $payload, $onlyProposals);
    $rows = $resolved['resolved'];
    if ($onlyWithContacts) {
        $rows = array_values(array_filter($rows, static fn (array $c): bool => (int) ($c['contact_count'] ?? 0) > 0));
    }

    // Deterministic sort: contact_count DESC (when included), campaign_id ASC
    $sortable = [];
    foreach ($rows as $c) {
        $sortable[] = $c + [
            '_sort_ts' => sprintf('%012d', (int) ($c['contact_count'] ?? 0)),
            '_source_rank' => (int) ($c['evidence_tier'] ?? 4),
            '_row_id' => (int) $c['campaign_id'],
        ];
    }
    usort($sortable, static fn (array $a, array $b): int => evyCampaignCompareSortKeys($a, $b, 'desc'));

    $page = evyCampaignPaginateSortedRows(
        $sortable,
        $limit,
        $cursorState,
        'desc',
        $cursorSecret,
        $operatorId,
        'campaigns.list',
        $filtersHash,
        $asOfBrt
    );

    $cleanRows = array_map(static function (array $r): array {
        unset($r['_sort_ts'], $r['_source_rank'], $r['_row_id']);
        return $r;
    }, $page['rows']);

    return [
        'source' => 'CRM_UNIVERSAL_CAMPAIGN_READ_ONLY',
        'as_of' => (new DateTimeImmutable($asOfBrt, evyCampaignTimezone()))->format(DateTimeInterface::ATOM),
        'timezone' => EVY_CAMPAIGN_TZ,
        'coverage' => 'complete',
        'coverage_by_source' => [
            'campaigns' => 'complete',
            'contacts_counts' => $includeCounts ? 'complete' : 'not_requested',
            'deliveries' => $includeCounts ? 'available_since_2026_08_13' : 'not_requested',
        ],
        'filters_applied' => array_filter($filtersApplied, static fn ($v): bool => $v !== null),
        'resolved_campaigns' => array_map(static fn (array $r): array => [
            'campaign_id' => $r['campaign_id'],
            'name' => $r['name'],
            'category' => $r['category'],
            'evidence_reason' => $r['evidence_reason'],
        ], array_slice($cleanRows, 0, 25)),
        'total_matching' => count($sortable),
        'total_unique' => count($sortable),
        'returned_count' => count($cleanRows),
        'has_more' => $page['has_more'],
        'next_cursor' => $page['next_cursor'],
        'truncated' => false,
        'warnings' => $resolved['warnings'],
        'rows' => $cleanRows,
    ];
}

/**
 * Tool B: campaigns.contacts (also used by campaigns.export.read with source='contacts')
 */
function evyExecuteCampaignsContacts(array $payload, string $operatorId, string $cursorSecret, bool $exportMode = false): array
{
    $DB = \Illuminate\Support\Facades\DB::class;
    $Schema = \Illuminate\Support\Facades\Schema::class;

    $asOfDt = evyCampaignNowBrt($payload['as_of'] ?? null);
    $asOfBrt = $asOfDt->format('Y-m-d H:i:s');
    $maxLimit = $exportMode ? 2000 : 200;
    $defaultLimit = $exportMode ? 1000 : 50;
    $limit = min($maxLimit, max(1, (int) ($payload['limite'] ?? $defaultLimit)));
    $requestAll = !empty($payload['todos']);
    $profile = in_array($payload['formato'] ?? 'compacto', ['compacto', 'completo', 'auditoria'], true)
        ? (string) ($payload['formato'] ?? 'compacto') : 'compacto';
    $requestedFields = isset($payload['campos']) && is_array($payload['campos']) ? $payload['campos'] : null;

    $campoData = in_array($payload['campo_data'] ?? 'cadastro_contato', ['cadastro_contato', 'agendamento', 'cadastro_cliente'], true)
        ? (string) ($payload['campo_data'] ?? 'cadastro_contato') : 'cadastro_contato';
    $ordenacao = in_array($payload['ordenacao'] ?? 'mais_recentes', ['mais_recentes', 'mais_antigos', 'primeira_aquisicao'], true)
        ? (string) ($payload['ordenacao'] ?? 'mais_recentes') : 'mais_recentes';
    $direction = $ordenacao === 'mais_recentes' ? 'desc' : 'asc';

    $dedupeFlag = ($payload['deduplicar'] ?? true) !== false;
    $dedupeMode = $dedupeFlag
        ? (in_array($payload['modo_deduplicacao'] ?? 'exact_phone', ['none', 'exact_phone', 'verified_identity'], true)
            ? (string) ($payload['modo_deduplicacao'] ?? 'exact_phone') : 'exact_phone')
        : 'none';

    $timeWindow = evyCampaignBuildTimeWindows($payload, $asOfDt);
    $phoneSearch = isset($payload['telefone']) && is_string($payload['telefone']) && trim($payload['telefone']) !== ''
        ? evyCampaignAnalyzePhone($payload['telefone']) : null;
    if ($phoneSearch !== null && $phoneSearch['phone_e164'] === null) {
        throw new InvalidArgumentException('campaign_invalid_phone_filter');
    }
    $nameFilter = isset($payload['nome']) && is_string($payload['nome']) && trim($payload['nome']) !== ''
        ? evyNormalizeCampaignText($payload['nome']) : null;
    $cityFilter = isset($payload['cidade']) && is_string($payload['cidade']) && trim($payload['cidade']) !== ''
        ? evyNormalizeCampaignText($payload['cidade']) : null;
    $statusFilter = isset($payload['status_contato']) && is_string($payload['status_contato']) && trim($payload['status_contato']) !== ''
        ? strtolower(trim($payload['status_contato'])) : null;
    $comprouFilter = array_key_exists('comprou', $payload) && $payload['comprou'] !== null
        ? (bool) $payload['comprou'] : null;
    $comprouNoAno = isset($payload['comprou_no_ano']) && is_numeric($payload['comprou_no_ano'])
        ? (int) $payload['comprou_no_ano'] : null;
    $escopoCompra = in_array($payload['escopo_compra'] ?? 'qualquer_produto', ['natal', 'qualquer_produto', 'produto_especifico'], true)
        ? (string) ($payload['escopo_compra'] ?? 'qualquer_produto') : 'qualquer_produto';
    $produtoCompra = isset($payload['produto_compra']) && is_string($payload['produto_compra']) && trim($payload['produto_compra']) !== ''
        ? trim($payload['produto_compra']) : null;
    $elegivelMktFilter = array_key_exists('elegivel_marketing', $payload) && $payload['elegivel_marketing'] !== null
        ? (bool) $payload['elegivel_marketing'] : null;

    $actionKey = $exportMode ? 'campaigns.export.contacts' : 'campaigns.contacts';
    $filtersApplied = [
        'campanha_id' => $payload['campanha_id'] ?? null,
        'campanhas_ids' => $payload['campanhas_ids'] ?? null,
        'campanha_nome' => $payload['campanha_nome'] ?? null,
        'campanhas_nomes' => $payload['campanhas_nomes'] ?? null,
        'produto' => $payload['produto'] ?? null,
        'classe_comunicacao' => $payload['classe_comunicacao'] ?? null,
        'categoria' => $payload['categoria'] ?? null,
        'ano' => $payload['ano'] ?? null,
        'anos' => $payload['anos'] ?? null,
        'data_inicio' => $payload['data_inicio'] ?? null,
        'data_fim' => $payload['data_fim'] ?? null,
        'hoje' => !empty($payload['hoje']) ? true : null,
        'ultimos_dias' => $payload['ultimos_dias'] ?? null,
        'periodo_predefinido' => $payload['periodo_predefinido'] ?? null,
        'campo_data' => $campoData,
        'nome' => $payload['nome'] ?? null,
        'telefone' => $phoneSearch['phone_e164'] ?? null,
        'cidade' => $payload['cidade'] ?? null,
        'status_contato' => $statusFilter,
        'comprou' => $comprouFilter,
        'comprou_no_ano' => $comprouNoAno,
        'escopo_compra' => ($comprouFilter !== null || $comprouNoAno !== null) ? $escopoCompra : null,
        'produto_compra' => $produtoCompra,
        'elegivel_marketing' => $elegivelMktFilter,
        'modo_deduplicacao' => $dedupeMode,
        'ordenacao' => $ordenacao,
    ];
    $filtersHash = evyCampaignFiltersHash($actionKey, $filtersApplied);

    $cursorState = null;
    if (!empty($payload['cursor']) && is_string($payload['cursor'])) {
        $cursorState = evyCampaignDecodeCursor($payload['cursor'], $cursorSecret, $operatorId, $actionKey, $filtersHash);
        if (!empty($cursorState['as_of'])) {
            $asOfBrt = (string) $cursorState['as_of'];
        }
    }

    $warnings = [];
    $hasCampaignSpecifier = !empty($payload['campanhas_ids']) || !empty($payload['campanha_id'])
        || !empty($payload['campanha_nome']) || !empty($payload['campanhas_nomes'])
        || !empty($payload['produto']) || !empty($payload['classe_comunicacao']) || !empty($payload['categoria']);

    $catalog = evyLoadCampaignCatalog(false, $timeWindow);
    $resolvedCamp = $hasCampaignSpecifier
        ? evyResolveCampaignFilter($catalog, $payload, false)
        : ['resolved' => [], 'resolved_ids' => [], 'candidates' => [], 'ambiguous' => false, 'warnings' => []];
    $warnings = array_merge($warnings, $resolvedCamp['warnings']);

    // If user specified campaign(s) and none matched, return honest 0-row result
    if ($hasCampaignSpecifier && $resolvedCamp['resolved_ids'] === []) {
        return [
            'source' => 'CRM_UNIVERSAL_CAMPAIGN_READ_ONLY',
            'as_of' => (new DateTimeImmutable($asOfBrt, evyCampaignTimezone()))->format(DateTimeInterface::ATOM),
            'timezone' => EVY_CAMPAIGN_TZ,
            'profile' => $profile,
            'coverage' => 'complete',
            'coverage_by_source' => ['campaigns' => 'complete', 'contacts' => 'complete'],
            'filters_applied' => array_filter($filtersApplied, static fn ($v): bool => $v !== null),
            'resolved_campaigns' => [],
            'total_matching' => 0,
            'total_unique' => 0,
            'returned_count' => 0,
            'has_more' => false,
            'next_cursor' => null,
            'truncated' => false,
            'warnings' => array_values(array_unique(array_merge($warnings, ['no_campaigns_matched_filters']))),
            'rows' => [],
        ];
    }

    $csCols = $Schema::getColumnListing('campaign_scheduleds');
    $hasCsCustomerId = in_array('customer_id', $csCols, true);
    $hasCsStartAt = in_array('start_at', $csCols, true);
    $hasLeads = $Schema::hasTable('leads');

    // Safety cap on raw candidate scan per call (prevents OOM while preserving dedupe-before-limit)
    $rawScanCap = $exportMode ? 60000 : 25000;
    $truncatedRaw = false;

    $q = $DB::table('campaign_scheduled_contacts as cc')
        ->join('campaign_scheduleds as cs', 'cs.id', '=', 'cc.campaign_scheduled_id')
        ->join('campaigns as c', 'c.id', '=', 'cs.campaign_id');
    if ($hasLeads) {
        $q->leftJoin('leads as l', 'l.id', '=', 'cc.lead_id');
    }

    if ($resolvedCamp['resolved_ids'] !== []) {
        $q->whereIn('cs.campaign_id', $resolvedCamp['resolved_ids']);
    }

    // Snapshot cutoff for concurrent-insert stability
    $q->where('cc.created_at', '<=', $asOfBrt);

    if ($timeWindow['has_window'] && $campoData !== 'cadastro_cliente') {
        $dateCol = ($campoData === 'agendamento' && $hasCsStartAt) ? 'cs.start_at' : 'cc.created_at';
        // Verified on prod DB (0/525,452 rows drift > 24h): pre-filter cs.created_at when no campaign_id filter
        if ($resolvedCamp['resolved_ids'] === [] && $phoneSearch === null && $timeWindow['min_start'] !== null) {
            $csPreStart = (new DateTimeImmutable($timeWindow['min_start'], evyCampaignTimezone()))->modify('-1 day')->format('Y-m-d H:i:s');
            $q->where('cs.created_at', '>=', $csPreStart);
            if ($timeWindow['max_end'] !== null) {
                $csPreEnd = (new DateTimeImmutable($timeWindow['max_end'], evyCampaignTimezone()))->modify('+1 day')->format('Y-m-d H:i:s');
                $q->where('cs.created_at', '<=', $csPreEnd);
            }
        }
        $ranges = $timeWindow['ranges'];
        $q->where(static function ($sub) use ($ranges, $dateCol): void {
            foreach ($ranges as $r) {
                $sub->orWhere(static function ($w) use ($r, $dateCol): void {
                    $w->where($dateCol, '>=', $r['start'])->where($dateCol, '<', $r['end']);
                });
            }
        });
    }

    if ($phoneSearch !== null) {
        $toks = evyCampaignPhoneLookupTokens($phoneSearch['variants_e164']);
        $q->whereIn('cc.whatsapp', $toks['raw_tokens']);
    }
    if ($statusFilter !== null) {
        $q->where('cc.status', $statusFilter);
    }

    $select = [
        'cc.id as contact_id',
        'cc.campaign_scheduled_id',
        'cc.whatsapp',
        'cc.name as contact_name',
        'cc.status as contact_status',
        'cc.type as contact_type',
        'cc.lead_id',
        'cc.created_at as contact_created_at',
        'cs.campaign_id',
        'cs.created_at as scheduled_created_at',
        'c.name as campaign_name',
    ];
    if ($hasCsStartAt) {
        $select[] = 'cs.start_at as scheduled_start_at';
    }
    if ($hasCsCustomerId) {
        $select[] = 'cs.customer_id as scheduled_customer_id';
    }
    if ($hasLeads) {
        $select[] = 'l.name as lead_name';
        $select[] = 'l.status as lead_status';
    }

    $orderCol = ($campoData === 'agendamento' && $hasCsStartAt) ? 'cs.start_at' : 'cc.created_at';
    $rawRows = $q->orderBy($orderCol, $direction)->orderBy('cc.id', $direction)->limit($rawScanCap + 1)->get($select);
    if ($rawRows->count() > $rawScanCap) {
        $truncatedRaw = true;
        $rawRows = $rawRows->take($rawScanCap);
        $warnings[] = 'raw_scan_cap_reached_narrow_filters_or_export';
    }

    // Detect collective schedules so cs.customer_id is NEVER attributed to multi-recipient schedules
    $scheduleIdsWithCust = [];
    if ($hasCsCustomerId) {
        foreach ($rawRows as $r) {
            if (!empty($r->scheduled_customer_id)) {
                $scheduleIdsWithCust[(int) $r->campaign_scheduled_id] = true;
            }
        }
    }
    $contactsPerSchedule = [];
    if ($scheduleIdsWithCust !== []) {
        foreach (array_chunk(array_keys($scheduleIdsWithCust), 400) as $chunk) {
            $cntRows = $DB::table('campaign_scheduled_contacts')
                ->whereIn('campaign_scheduled_id', $chunk)
                ->selectRaw('campaign_scheduled_id, COUNT(*) AS cnt')
                ->groupBy('campaign_scheduled_id')
                ->get();
            foreach ($cntRows as $cr) {
                $contactsPerSchedule[(int) $cr->campaign_scheduled_id] = (int) $cr->cnt;
            }
        }
    }

    // Batch phone analysis & customer resolution
    $phoneAnalyzed = [];
    $explicitCustIds = [];
    foreach ($rawRows as $r) {
        $cid = (int) $r->contact_id;
        $phoneAnalyzed[$cid] = evyCampaignAnalyzePhone($r->whatsapp !== null ? (string) $r->whatsapp : null);
        $sid = (int) $r->campaign_scheduled_id;
        if ($hasCsCustomerId && !empty($r->scheduled_customer_id) && ($contactsPerSchedule[$sid] ?? 0) === 1) {
            $explicitCustIds[] = (int) $r->scheduled_customer_id;
        }
    }

    $resolvedCustomers = evyCampaignBatchResolveCustomers($phoneAnalyzed, $explicitCustIds);
    if ($cityFilter !== null && $resolvedCustomers['city_coverage_sparse']) {
        $warnings[] = 'city_coverage_sparse: apenas ~7.6% dos clientes possuem city_id preenchido no CRM; contatos sem cidade registrada nao aparecem no filtro';
    }

    $needPurchases = $comprouFilter !== null || $comprouNoAno !== null;
    $purchaseBundle = null;
    if ($needPurchases) {
        $allCustIds = [];
        foreach ($rawRows as $r) {
            $cid = (int) $r->contact_id;
            $sid = (int) $r->campaign_scheduled_id;
            $authCustId = ($hasCsCustomerId && !empty($r->scheduled_customer_id) && ($contactsPerSchedule[$sid] ?? 0) === 1)
                ? (int) $r->scheduled_customer_id : null;
            $cmTmp = evyCampaignMatchCustomer($phoneAnalyzed[$cid], $authCustId, $resolvedCustomers);
            if ($cmTmp['customer_id'] !== null) {
                $allCustIds[] = $cmTmp['customer_id'];
            }
        }
        $purchaseBundle = evyCampaignBatchLoadPurchases($allCustIds, [
            'scope' => $escopoCompra,
            'year' => $comprouNoAno,
            'product_slug' => $produtoCompra,
            'as_of_brt' => $asOfBrt,
        ]);
    }

    $needSuppression = $elegivelMktFilter !== null;
    $suppressionBundle = null;
    if ($needSuppression) {
        $suppressionBundle = evyCampaignBuildSuppressionEvaluator();
        if (!($suppressionBundle['available'] ?? false)) {
            $warnings[] = 'suppressions_unavailable_or_hash_mismatch:' . ($suppressionBundle['reason'] ?? 'unknown');
        }
    }

    // Assemble candidate rows before dedupe
    $assembled = [];
    foreach ($rawRows as $r) {
        $cid = (int) $r->contact_id;
        $sid = (int) $r->campaign_scheduled_id;
        $pInfo = $phoneAnalyzed[$cid];
        $authCustId = ($hasCsCustomerId && !empty($r->scheduled_customer_id) && ($contactsPerSchedule[$sid] ?? 0) === 1)
            ? (int) $r->scheduled_customer_id : null;

        $custMatch = evyCampaignMatchCustomer($pInfo, $authCustId, $resolvedCustomers);
        $nameRes = evyCampaignResolveName([
            'customer_name' => $custMatch['customer_name'],
            'contact_name' => $r->contact_name ?? null,
            'lead_name' => $hasLeads ? ($r->lead_name ?? null) : null,
        ]);

        // Post-join filters (name, city, cadastro_cliente date window, purchase, suppression)
        if ($nameFilter !== null) {
            $resolvedNameNorm = evyNormalizeCampaignText($nameRes['name']);
            if ($resolvedNameNorm === '' || !str_contains($resolvedNameNorm, $nameFilter)) {
                continue;
            }
        }
        if ($cityFilter !== null) {
            $cityNorm = evyNormalizeCampaignText($custMatch['customer_city']);
            if ($cityNorm === '' || !str_contains($cityNorm, $cityFilter)) {
                continue;
            }
        }

        $contactTs = evyCampaignNormalizeBrtTimestamp($r->contact_created_at ?? null);
        $schedTs = evyCampaignNormalizeBrtTimestamp(($hasCsStartAt ? ($r->scheduled_start_at ?? null) : null) ?? ($r->scheduled_created_at ?? null));
        $custTs = $custMatch['customer_created_at'];
        $sortTs = $campoData === 'agendamento'
            ? ($schedTs ?? $contactTs ?? '')
            : ($campoData === 'cadastro_cliente' ? ($custTs ?? '') : ($contactTs ?? ''));

        if ($campoData === 'cadastro_cliente' && $timeWindow['has_window']) {
            if (!evyCampaignTimestampInRanges($custTs, $timeWindow['ranges'])) {
                continue;
            }
        }

        $purchEval = null;
        if ($purchaseBundle !== null) {
            $purchEval = evyCampaignEvaluateCustomerPurchase(
                $custMatch['customer_id'],
                $purchaseBundle['available'],
                $custMatch['customer_id'] !== null ? ($purchaseBundle['by_customer'][$custMatch['customer_id']] ?? []) : [],
                $custMatch['customer_id'] !== null && !empty($purchaseBundle['ambiguous_customers'][$custMatch['customer_id']]),
                $sortTs !== '' ? $sortTs : $contactTs
            );
            $wantedComprou = $comprouFilter ?? true;
            // Strict 3-state: unknown (null) NEVER silently matches true or false
            if ($purchEval['purchased'] !== $wantedComprou) {
                continue;
            }
        }

        $suppEval = null;
        if ($suppressionBundle !== null) {
            $suppEval = ($suppressionBundle['evaluate'])($pInfo['phone_e164'], $custMatch['customer_id'], $pInfo['variants_e164']);
            if ($suppEval['marketing_eligible'] !== $elegivelMktFilter) {
                continue;
            }
        }

        $yr = $sortTs !== '' && strlen($sortTs) >= 4 ? (int) substr($sortTs, 0, 4) : null;
        $assembled[] = [
            '_sort_ts' => $sortTs,
            '_source_rank' => 1,
            '_row_id' => $cid,
            '_contact_id' => $cid,
            '_customer_id' => $custMatch['customer_id'],
            '_identity_status' => $custMatch['identity_status'],
            '_phone_e164' => $pInfo['phone_e164'],
            '_phone_info' => $pInfo,
            '_cust_match' => $custMatch,
            '_name_res' => $nameRes,
            '_raw' => $r,
            '_contact_ts' => $contactTs,
            '_sched_ts' => $schedTs,
            '_year' => $yr,
            '_purchase' => $purchEval,
            '_suppression' => $suppEval,
        ];
    }

    $totalMatchingRaw = count($assembled);
    usort($assembled, static fn (array $a, array $b): int => evyCampaignCompareSortKeys($a, $b, $direction));
    $deduped = evyCampaignDeduplicateRows($assembled, $dedupeMode);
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

    // Load delivery evidence ONLY for the paginated page (zero N+1, super fast!)
    $pageContactIds = array_column($page['rows'], '_contact_id');
    $needEvidence = $profile !== 'compacto';
    $evidenceBundle = $needEvidence ? evyCampaignBatchLoadEvidence($pageContactIds) : null;

    $rowsOut = [];
    foreach ($page['rows'] as $item) {
        $cid = $item['_contact_id'];
        $r = $item['_raw'];
        $pInfo = $item['_phone_info'];
        $cm = $item['_cust_match'];
        $nr = $item['_name_res'];

        $evSummary = null;
        if ($evidenceBundle !== null) {
            $evSummary = evyCampaignSummarizeContactEvidence(
                $evidenceBundle['items_by_contact'][$cid] ?? [],
                ['input_e164' => $pInfo['phone_e164'], 'variants_e164' => $pInfo['variants_e164']],
                $evidenceBundle['initial_stage_by_contact'][$cid] ?? null,
                !empty($evidenceBundle['legacy_stage_done'][$cid]),
                $item['_contact_ts'],
                $evidenceBundle['progress_available'],
                $profile === 'auditoria'
            );
        }

        $fullRow = [
            'nome' => $nr['name'],
            'telefone' => $pInfo['phone_formatted'] ?? $pInfo['phone_raw'],
            'whatsapp' => $pInfo['phone_e164'] ?? $pInfo['phone_raw'],
            'telefone_e164' => $pInfo['phone_e164'],
            'telefone_status' => $pInfo['phone_status'],
            'campanha_id' => (int) $r->campaign_id,
            'campanha_nome' => (string) $r->campaign_name,
            'ano' => $item['_year'],
            'data_hora' => $item['_sort_ts'] !== '' ? $item['_sort_ts'] : null,
            'status' => (string) ($r->contact_status ?? 'unknown'),
            'cliente_uuid' => $cm['customer_uuid'],
            'nome_origem' => $nr['name_source'],
            'cidade' => $cm['customer_city'],
            'crm_customer_url' => $cm['crm_customer_url'],
            'lead_id' => $r->lead_id !== null ? (int) $r->lead_id : null,
            'lead_status' => $hasLeads ? ($r->lead_status ?? null) : null,
            'agendamento_id' => (int) $r->campaign_scheduled_id,
            'contato_id' => $cid,
            'data_cadastro_contato' => $item['_contact_ts'],
            'data_agendamento' => $item['_sched_ts'],
            'data_cadastro_cliente' => $cm['customer_created_at'],
            'ocorrencias' => $item['_occurrences'] ?? 1,
            'primeira_aparicao' => $item['_first_seen_at'] ?? $item['_sort_ts'],
            'ultima_aparicao' => $item['_last_seen_at'] ?? $item['_sort_ts'],
            'identidade_status' => $cm['identity_status'],
            'telefone_compartilhado' => $cm['shared_phone'],
            'variantes_telefone' => $pInfo['variants_e164'],
            'divergencias_nome' => $nr['name_divergences'],
            'candidatos_cliente' => $cm['ambiguous_candidates'],
        ];
        if ($evSummary !== null) {
            $fullRow['envio_estado'] = $evSummary['delivery_state'];
            $fullRow['envio_aceito_em'] = $evSummary['accepted_at'];
            $fullRow['entregue_em'] = $evSummary['delivered_at'];
            $fullRow['lido_em'] = $evSummary['read_at'];
            if ($profile === 'auditoria') {
                $fullRow['evidencia_itens'] = $evSummary['items'];
            }
        }
        if ($item['_purchase'] !== null) {
            $fullRow['compra_verificada'] = $item['_purchase']['purchased'];
            $fullRow['compra_apos_proposta'] = $item['_purchase']['purchased_after_proposal'];
            $fullRow['primeira_compra_em'] = $item['_purchase']['first_purchase_at'] ?? null;
        }
        if ($item['_suppression'] !== null) {
            $fullRow['elegivel_marketing'] = $item['_suppression']['marketing_eligible'];
            $fullRow['supressao_motivo'] = $item['_suppression']['suppression_reason'] ?? null;
        }

        $rowsOut[] = evyCampaignProjectRowFields($fullRow, $profile, $requestedFields);
    }

    if ($requestAll && $page['has_more'] && !$exportMode) {
        $warnings[] = 'result_exceeds_single_chat_page_use_cursor_or_crm_campanhas_exportar_contatos';
    }

    $resolvedCampSummary = array_map(static fn (array $c): array => [
        'campaign_id' => $c['campaign_id'],
        'name' => $c['name'],
        'category' => $c['category'],
        'reused_across_years' => $c['reused_across_years'],
    ], array_slice($resolvedCamp['resolved'], 0, 25));

    return [
        'source' => 'CRM_UNIVERSAL_CAMPAIGN_READ_ONLY',
        'as_of' => (new DateTimeImmutable($asOfBrt, evyCampaignTimezone()))->format(DateTimeInterface::ATOM),
        'timezone' => EVY_CAMPAIGN_TZ,
        'profile' => $profile,
        'coverage' => $truncatedRaw ? 'partial' : 'complete',
        'coverage_by_source' => [
            'campaigns' => 'complete',
            'contacts' => $truncatedRaw ? 'partial' : 'complete',
            'leads' => $hasLeads ? 'complete' : 'unavailable',
            'customers' => 'complete',
            'deliveries' => $needEvidence ? (($evidenceBundle['progress_available'] ?? true) ? 'available_since_2026_08_13' : 'partial') : 'not_requested_in_compact_profile',
        ],
        'filters_applied' => array_filter($filtersApplied, static fn ($v): bool => $v !== null),
        'resolved_campaigns' => $resolvedCampSummary,
        'total_matching' => $totalMatchingRaw,
        'total_unique' => $totalUnique,
        'returned_count' => count($rowsOut),
        'has_more' => $page['has_more'],
        'next_cursor' => $page['next_cursor'],
        'truncated' => $truncatedRaw,
        'warnings' => array_values(array_unique($warnings)),
        'rows' => $rowsOut,
    ];
}
