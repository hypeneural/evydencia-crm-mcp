<?php
declare(strict_types=1);

/**
 * Universal Campaign Engine — Shared Campaign Resolver.
 * Pure classification & matching functions can be tested standalone without Laravel.
 *
 * Evidence hierarchy (strictly avoids mixing proposals with greetings, operational
 * notifications, billing rulers, post-sale or mass blasts):
 *  1. confirmed_flow: linked in proposal_flows or suppression_snapshot->natal_proposal
 *  2. confirmed_lead_integration: campaigns.lead_integration = 1 (official historical proposal flows)
 *  3. operational exclusions: products_notifications / operational class / schedule_ruler / cake_delivery_ruler
 *  4. greeting / pilot_or_test / marketing_blast exclusions
 *  5. proposal_candidate: textual 'proposta'/'orcamento' match with lead_integration=0 (flagged explicitly)
 */

require_once __DIR__ . '/campaign-pagination.php';

function evyNormalizeCampaignText(?string $value): string
{
    if ($value === null || trim($value) === '') {
        return '';
    }
    $s = trim($value);
    if (function_exists('mb_strtolower')) {
        $s = mb_strtolower($s, 'UTF-8');
    } else {
        $s = strtolower($s);
    }
    // Strip common Portuguese accents without requiring ext-intl
    $s = strtr($s, [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c', 'ñ' => 'n',
        '—' => ' ', '–' => ' ', '-' => ' ', '_' => ' ', '/' => ' ',
    ]);
    $s = preg_replace('/[^a-z0-9\s]+/', ' ', $s) ?? $s;
    $s = preg_replace('/\s+/', ' ', trim($s)) ?? trim($s);
    return $s;
}

/**
 * Canonicalize product aliases (e.g. 'natal-2026' -> 'natal' family).
 */
function evyNormalizeProductFamily(?string $slugOrName): ?string
{
    $n = evyNormalizeCampaignText($slugOrName);
    if ($n === '') {
        return null;
    }
    if (preg_match('/\bnatal\b/', $n) === 1) {
        return 'natal';
    }
    if (preg_match('/\b(mae|mamae|maes|mamaes)\b/', $n) === 1) {
        return 'mae';
    }
    if (preg_match('/\b(pai|pais)\b/', $n) === 1) {
        return 'pai';
    }
    if (preg_match('/\b(pascoa)\b/', $n) === 1) {
        return 'pascoa';
    }
    if (preg_match('/\b(gestante)\b/', $n) === 1) {
        return 'gestante';
    }
    if (preg_match('/\b(crianca|criancas|infantil|aniversario|smash)\b/', $n) === 1) {
        return 'infantil';
    }
    return str_replace(' ', '-', $n);
}

/**
 * Classify a single campaign purely from metadata and aggregate context.
 *
 * @param array{
 *   campaign_id:int,
 *   name:string,
 *   product_reference?:?string,
 *   product_slug?:?string,
 *   communication_class?:?string,
 *   suppression_scope_type?:?string,
 *   suppression_scope_key?:?string,
 *   lead_integration?:int|bool,
 *   in_proposal_flow?:bool,
 *   proposal_flow_slug?:?string,
 *   in_products_notifications?:bool,
 *   in_chatbot?:bool,
 *   scheduled_kinds?:string[],
 *   has_natal_proposal_snapshot?:bool,
 *   has_greeting_snapshot?:bool,
 *   observed_years?:int[]
 * } $c
 * @return array{
 *   category:string,
 *   is_proposal_confirmed:bool,
 *   is_proposal_candidate:bool,
 *   evidence_tier:int,
 *   evidence_reason:string,
 *   product_family:?string,
 *   season_confidence:string
 * }
 */
function evyClassifyCampaignRecord(array $c): array
{
    $nameNorm = evyNormalizeCampaignText((string) ($c['name'] ?? ''));
    $prodSlug = (string) ($c['product_slug'] ?? '');
    $prodRef = (string) ($c['product_reference'] ?? '');
    $scopeKey = strtolower((string) ($c['suppression_scope_key'] ?? ''));
    $commClass = strtolower((string) ($c['communication_class'] ?? 'marketing'));
    $leadIntegration = !empty($c['lead_integration']);
    $inFlow = !empty($c['in_proposal_flow']);
    $hasNatalPropSnap = !empty($c['has_natal_proposal_snapshot']);
    $hasGreetingSnap = !empty($c['has_greeting_snapshot']);
    $inProdNotif = !empty($c['in_products_notifications']);
    $inChatbot = !empty($c['in_chatbot']);
    $kinds = array_map('strtolower', (array) ($c['scheduled_kinds'] ?? []));
    $observedYears = array_values(array_filter(array_map('intval', (array) ($c['observed_years'] ?? []))));

    $productFamily = evyNormalizeProductFamily($prodSlug)
        ?? evyNormalizeProductFamily($prodRef)
        ?? evyNormalizeProductFamily($scopeKey)
        ?? evyNormalizeProductFamily($nameNorm);

    $seasonConfidence = 'low';
    if ($inFlow || $hasNatalPropSnap || preg_match('/^[a-z0-9_-]+:\d{4}$/', $scopeKey) === 1) {
        $seasonConfidence = 'high';
    } elseif ($observedYears !== [] && (preg_match('/202[1-9]/', $nameNorm) === 1 || $leadIntegration)) {
        $seasonConfidence = count($observedYears) === 1 ? 'high' : 'medium_multi_year_reused';
    } elseif ($observedYears !== []) {
        $seasonConfidence = 'medium';
    }

    // 1. Confirmed Proposal Flow / Snapshot
    if ($inFlow || $hasNatalPropSnap) {
        return [
            'category' => 'proposal',
            'is_proposal_confirmed' => true,
            'is_proposal_candidate' => false,
            'evidence_tier' => 1,
            'evidence_reason' => $inFlow ? 'confirmed_proposal_flow' : 'confirmed_proposal_snapshot',
            'product_family' => $productFamily,
            'season_confidence' => $seasonConfidence,
        ];
    }

    // 2. Pilot / Test campaigns (never mix into commercial proposals)
    if (preg_match('/\b(piloto|tst de bkp|teste|canary|canario)\b/', $nameNorm) === 1) {
        return [
            'category' => 'pilot_or_test',
            'is_proposal_confirmed' => false,
            'is_proposal_candidate' => false,
            'evidence_tier' => 3,
            'evidence_reason' => 'pilot_or_test_campaign',
            'product_family' => $productFamily,
            'season_confidence' => $seasonConfidence,
        ];
    }

    // 3. Operational Notifications / Billing / Schedule Rulers / Post-sale
    $isRulerKind = in_array('schedule_ruler', $kinds, true) || in_array('cake_delivery_ruler', $kinds, true);
    $isOperationalName = preg_match('/\b(notificacao|regua|cobranca|pix|boleto|pagamento confirmado|sessao agendada|pedido emitido|aguardando retirar|selecao finalizada|pedido concluido|pedido cancelado|pos venda|entrega de fotos)\b/', $nameNorm) === 1;
    if ($inProdNotif || $commClass === 'operational' || $isRulerKind || $isOperationalName) {
        $cat = preg_match('/\b(cobranca|pix|boleto)\b/', $nameNorm) === 1
            ? 'billing_ruler'
            : ($isRulerKind || preg_match('/\bregua\b/', $nameNorm) === 1 ? 'operational_ruler' : 'operational_notification');
        return [
            'category' => $cat,
            'is_proposal_confirmed' => false,
            'is_proposal_candidate' => false,
            'evidence_tier' => 2,
            'evidence_reason' => $inProdNotif ? 'products_notifications_table' : ($commClass === 'operational' ? 'operational_communication_class' : 'operational_ruler_or_post_sale'),
            'product_family' => $productFamily,
            'season_confidence' => $seasonConfidence,
        ];
    }

    // 4. Confirmed Lead-Integrated Proposal Campaigns (e.g. #75, #179, #293, #294, #339...)
    if ($leadIntegration) {
        return [
            'category' => 'proposal',
            'is_proposal_confirmed' => true,
            'is_proposal_candidate' => false,
            'evidence_tier' => 2,
            'evidence_reason' => 'confirmed_lead_integration',
            'product_family' => $productFamily,
            'season_confidence' => $seasonConfidence,
        ];
    }

    // 5. Greeting / Welcome / Chatbot campaigns
    if ($hasGreetingSnap || preg_match('/\b(saudacao|saudacoes|boas vindas|feliz natal|ausencia por ferias|chatbot|chabot)\b/', $nameNorm) === 1) {
        return [
            'category' => 'greeting',
            'is_proposal_confirmed' => false,
            'is_proposal_candidate' => false,
            'evidence_tier' => 3,
            'evidence_reason' => $hasGreetingSnap ? 'whatsapp_greeting_snapshot' : 'greeting_or_chatbot_pattern',
            'product_family' => $productFamily,
            'season_confidence' => $seasonConfidence,
        ];
    }

    // 6. Textual proposal/quote candidates (e.g. #285 PRE VENDA ORCAMENTO NATAL, #69 Proposta NATAL - Sem Nome)
    if (preg_match('/\b(proposta|propostas|orcamento|orcamentos)\b/', $nameNorm) === 1) {
        return [
            'category' => 'proposal_candidate',
            'is_proposal_confirmed' => false,
            'is_proposal_candidate' => true,
            'evidence_tier' => 5,
            'evidence_reason' => 'textual_proposal_candidate_without_lead_integration',
            'product_family' => $productFamily,
            'season_confidence' => $seasonConfidence,
        ];
    }

    // 7. Mass Marketing / Blast / Launch / Remarketing
    if (preg_match('/\b(disparo|lancamento|fechamento|remarketing|matador|campmaster|chuva de premios|convite|bonus)\b/', $nameNorm) === 1) {
        return [
            'category' => 'marketing_blast',
            'is_proposal_confirmed' => false,
            'is_proposal_candidate' => false,
            'evidence_tier' => 4,
            'evidence_reason' => 'marketing_blast_or_launch',
            'product_family' => $productFamily,
            'season_confidence' => $seasonConfidence,
        ];
    }

    return [
        'category' => $inChatbot ? 'chatbot' : 'general_campaign',
        'is_proposal_confirmed' => false,
        'is_proposal_candidate' => false,
        'evidence_tier' => 4,
        'evidence_reason' => $inChatbot ? 'chatbot_table_link' : 'general_marketing_campaign',
        'product_family' => $productFamily,
        'season_confidence' => $seasonConfidence,
    ];
}

/**
 * Score how well a campaign matches a free-text search or name filter.
 * Returns 0 if no match; higher score = stronger match.
 */
function evyScoreCampaignTextMatch(array $campaign, string $query): int
{
    $q = evyNormalizeCampaignText($query);
    if ($q === '') {
        return 1;
    }
    $name = evyNormalizeCampaignText((string) ($campaign['name'] ?? ''));
    $prod = evyNormalizeCampaignText((string) ($campaign['product_slug'] ?? '') . ' ' . (string) ($campaign['product_reference'] ?? ''));
    $scope = evyNormalizeCampaignText((string) ($campaign['suppression_scope_key'] ?? ''));
    $combined = trim($name . ' ' . $prod . ' ' . $scope);

    if ($name === $q) {
        return 100;
    }
    if (str_contains($name, $q)) {
        return 80;
    }

    // Tokenize, ignoring trivial Portuguese stop-words
    $stop = ['de' => 1, 'da' => 1, 'do' => 1, 'das' => 1, 'dos' => 1, 'e' => 1, 'em' => 1, 'para' => 1, 'com' => 1, 'sem' => 1, 'a' => 1, 'o' => 1, 'as' => 1, 'os' => 1];
    $rawTokens = array_values(array_filter(explode(' ', $q), static fn (string $t): bool => $t !== '' && !isset($stop[$t])));
    if ($rawTokens === []) {
        return str_contains($combined, $q) ? 50 : 0;
    }

    // Synonym expansion for commercial queries (orcamento <-> proposta, proposals <-> proposta)
    $synonyms = [
        'propostas' => ['proposta', 'orcamento'],
        'proposta' => ['proposta', 'orcamento'],
        'orcamento' => ['orcamento', 'proposta'],
        'orcamentos' => ['orcamento', 'proposta'],
        'natalina' => ['natal'],
        'natalino' => ['natal'],
    ];

    $matched = 0;
    $yearTokens = [];
    foreach ($rawTokens as $tok) {
        if (preg_match('/^202\d$/', $tok) === 1) {
            $yearTokens[] = (int) $tok;
            continue;
        }
        $alts = $synonyms[$tok] ?? [$tok];
        $hit = false;
        foreach ($alts as $alt) {
            if (str_contains($combined, $alt)) {
                $hit = true;
                break;
            }
            if ($alt === 'proposta' && !empty($campaign['is_proposal_confirmed'])) {
                $hit = true;
                break;
            }
            if ($alt === 'natal' && ($campaign['product_family'] ?? null) === 'natal') {
                $hit = true;
                break;
            }
        }
        if ($hit) {
            $matched++;
        }
    }

    $nonYearCount = count($rawTokens) - count($yearTokens);
    if ($nonYearCount > 0 && $matched < $nonYearCount) {
        return 0;
    }
    if ($yearTokens !== []) {
        $obsYears = array_map('intval', (array) ($campaign['observed_years'] ?? []));
        $yearHit = false;
        foreach ($yearTokens as $yt) {
            if (in_array($yt, $obsYears, true) || str_contains($combined, (string) $yt)) {
                $yearHit = true;
                break;
            }
        }
        if (!$yearHit) {
            return 0;
        }
    }

    return 60 + ($matched * 5);
}

/**
 * Load full campaign catalog with aggregate metadata from DB (read-only).
 * Supports both MySQL and SQLite (for deterministic test suites).
 */
function evyLoadCampaignCatalog(bool $includeCounts = true, array $timeWindow = []): array
{
    $DB = \Illuminate\Support\Facades\DB::class;
    $Schema = \Illuminate\Support\Facades\Schema::class;
    $driver = $DB::connection()->getDriverName();
    $isSqlite = $driver === 'sqlite';

    $cCols = $Schema::getColumnListing('campaigns');
    $selectCols = ['id', 'name'];
    foreach (['product_reference', 'product_slug', 'communication_class', 'suppression_scope_type', 'suppression_scope_key', 'lead_integration', 'created_at'] as $col) {
        if (in_array($col, $cCols, true)) {
            $selectCols[] = $col;
        }
    }
    $campaignsRaw = $DB::table('campaigns')->orderBy('id')->get($selectCols);

    // 1. proposal_flows map
    $flowByCampaign = [];
    if ($Schema::hasTable('proposal_flows')) {
        foreach ($DB::table('proposal_flows')->get(['id', 'slug', 'with_name_campaign_id', 'without_name_campaign_id']) as $pf) {
            if (!empty($pf->with_name_campaign_id)) {
                $flowByCampaign[(int) $pf->with_name_campaign_id] = (string) $pf->slug;
            }
            if (!empty($pf->without_name_campaign_id)) {
                $flowByCampaign[(int) $pf->without_name_campaign_id] = (string) $pf->slug;
            }
        }
    }

    // 2. products_notifications & chatbot sets
    $prodNotifSet = [];
    if ($Schema::hasTable('products_notifications') && $Schema::hasColumn('products_notifications', 'campaign_id')) {
        foreach ($DB::table('products_notifications')->distinct()->pluck('campaign_id') as $cid) {
            if ($cid !== null) {
                $prodNotifSet[(int) $cid] = true;
            }
        }
    }
    $chatbotSet = [];
    if ($Schema::hasTable('chatbot') && $Schema::hasColumn('chatbot', 'campaign_id')) {
        foreach ($DB::table('chatbot')->whereNotNull('campaign_id')->distinct()->pluck('campaign_id') as $cid) {
            $chatbotSet[(int) $cid] = true;
        }
    }

    // 3. Scheduled kinds and snapshot hints per campaign (lightweight on 30k rows)
    $csCols = $Schema::getColumnListing('campaign_scheduleds');
    $kindsByCampaign = [];
    $snapHintsByCampaign = [];
    if (in_array('kind', $csCols, true)) {
        foreach ($DB::table('campaign_scheduleds')->select('campaign_id', 'kind')->distinct()->get() as $kr) {
            if ($kr->kind !== null) {
                $kindsByCampaign[(int) $kr->campaign_id][] = (string) $kr->kind;
            }
        }
    }
    if (in_array('suppression_snapshot', $csCols, true)) {
        // Fast check for natal_proposal / whatsapp_greeting markers per campaign
        $snapRows = $DB::table('campaign_scheduleds')
            ->whereNotNull('suppression_snapshot')
            ->select('campaign_id', 'suppression_snapshot')
            ->limit(6000)
            ->get();
        foreach ($snapRows as $sr) {
            $cid = (int) $sr->campaign_id;
            $rawSnap = (string) $sr->suppression_snapshot;
            if (str_contains($rawSnap, '"natal_proposal"')) {
                $snapHintsByCampaign[$cid]['natal_proposal'] = true;
            }
            if (str_contains($rawSnap, '"whatsapp_greeting"')) {
                $snapHintsByCampaign[$cid]['whatsapp_greeting'] = true;
            }
        }
    }

    // 4. Observed years and contact counts per campaign
    $yearExpr = $isSqlite ? "CAST(strftime('%Y', cc.created_at) AS INTEGER)" : 'YEAR(cc.created_at)';
    $metricsByCampaign = [];
    $yearsByCampaign = [];

    if ($includeCounts || !empty($timeWindow['has_window'])) {
        $q = $DB::table('campaign_scheduleds as cs')
            ->join('campaign_scheduled_contacts as cc', 'cc.campaign_scheduled_id', '=', 'cs.id');
        if (!empty($timeWindow['ranges'])) {
            $ranges = $timeWindow['ranges'];
            $q->where(static function ($sub) use ($ranges): void {
                foreach ($ranges as $r) {
                    $sub->orWhere(static function ($w) use ($r): void {
                        $w->where('cc.created_at', '>=', $r['start'])
                          ->where('cc.created_at', '<', $r['end']);
                    });
                }
            });
        }
        $aggRows = $q->selectRaw("
            cs.campaign_id,
            {$yearExpr} AS yr,
            COUNT(DISTINCT cs.id) AS scheduled_count,
            COUNT(cc.id) AS contact_count,
            COUNT(DISTINCT cc.whatsapp) AS distinct_phones,
            MIN(cc.created_at) AS first_at,
            MAX(cc.created_at) AS last_at
        ")->groupBy('cs.campaign_id', $DB::raw($yearExpr))->get();

        foreach ($aggRows as $ar) {
            $cid = (int) $ar->campaign_id;
            $yr = $ar->yr !== null ? (int) $ar->yr : null;
            if ($yr !== null && $yr > 2000) {
                $yearsByCampaign[$cid][$yr] = (int) $ar->contact_count;
            }
            if (!isset($metricsByCampaign[$cid])) {
                $metricsByCampaign[$cid] = [
                    'scheduled_count' => 0,
                    'contact_count' => 0,
                    'distinct_phones_approx' => 0,
                    'first_contact_at' => null,
                    'last_contact_at' => null,
                ];
            }
            $metricsByCampaign[$cid]['scheduled_count'] += (int) $ar->scheduled_count;
            $metricsByCampaign[$cid]['contact_count'] += (int) $ar->contact_count;
            $metricsByCampaign[$cid]['distinct_phones_approx'] += (int) $ar->distinct_phones;
            $f = evyCampaignNormalizeBrtTimestamp($ar->first_at);
            $l = evyCampaignNormalizeBrtTimestamp($ar->last_at);
            if ($f !== null && ($metricsByCampaign[$cid]['first_contact_at'] === null || $f < $metricsByCampaign[$cid]['first_contact_at'])) {
                $metricsByCampaign[$cid]['first_contact_at'] = $f;
            }
            if ($l !== null && ($metricsByCampaign[$cid]['last_contact_at'] === null || $l > $metricsByCampaign[$cid]['last_contact_at'])) {
                $metricsByCampaign[$cid]['last_contact_at'] = $l;
            }
        }
    }

    // 5. Delivery evidence availability per campaign (only 2026+ table, lightweight)
    $delivByCampaign = [];
    if ($includeCounts && $Schema::hasTable('campaign_stage_action_deliveries')) {
        $dRows = $DB::table('campaign_stage_action_deliveries as d')
            ->join('campaign_scheduleds as cs', 'cs.id', '=', 'd.campaign_scheduled_id')
            ->selectRaw('cs.campaign_id, COUNT(DISTINCT d.id) AS deliveries, COUNT(DISTINCT d.campaign_scheduled_contact_id) AS contacts_with_deliveries')
            ->groupBy('cs.campaign_id')
            ->get();
        foreach ($dRows as $dr) {
            $delivByCampaign[(int) $dr->campaign_id] = [
                'deliveries' => (int) $dr->deliveries,
                'contacts_with_deliveries' => (int) $dr->contacts_with_deliveries,
            ];
        }
    }

    $catalog = [];
    foreach ($campaignsRaw as $row) {
        $cid = (int) $row->id;
        $yrsMap = $yearsByCampaign[$cid] ?? [];
        ksort($yrsMap);
        $obsYears = array_keys($yrsMap);
        $m = $metricsByCampaign[$cid] ?? [
            'scheduled_count' => 0,
            'contact_count' => 0,
            'distinct_phones_approx' => 0,
            'first_contact_at' => null,
            'last_contact_at' => null,
        ];
        $deliv = $delivByCampaign[$cid] ?? ['deliveries' => 0, 'contacts_with_deliveries' => 0];
        $classification = evyClassifyCampaignRecord([
            'campaign_id' => $cid,
            'name' => (string) $row->name,
            'product_reference' => $row->product_reference ?? null,
            'product_slug' => $row->product_slug ?? null,
            'communication_class' => $row->communication_class ?? 'marketing',
            'suppression_scope_type' => $row->suppression_scope_type ?? null,
            'suppression_scope_key' => $row->suppression_scope_key ?? null,
            'lead_integration' => (int) ($row->lead_integration ?? 0),
            'in_proposal_flow' => isset($flowByCampaign[$cid]),
            'proposal_flow_slug' => $flowByCampaign[$cid] ?? null,
            'in_products_notifications' => isset($prodNotifSet[$cid]),
            'in_chatbot' => isset($chatbotSet[$cid]),
            'scheduled_kinds' => $kindsByCampaign[$cid] ?? [],
            'has_natal_proposal_snapshot' => !empty($snapHintsByCampaign[$cid]['natal_proposal']),
            'has_greeting_snapshot' => !empty($snapHintsByCampaign[$cid]['whatsapp_greeting']),
            'observed_years' => $obsYears,
        ]);

        $evidenceCoverage = $m['contact_count'] === 0
            ? 'no_contacts'
            : ($deliv['contacts_with_deliveries'] === 0
                ? 'legacy_no_provider_receipts'
                : ($deliv['contacts_with_deliveries'] >= $m['contact_count'] ? 'complete' : 'partial'));

        $catalog[$cid] = [
            'campaign_id' => $cid,
            'name' => (string) $row->name,
            'product_slug' => $row->product_slug ?? null,
            'product_reference' => $row->product_reference ?? null,
            'product_family' => $classification['product_family'],
            'communication_class' => (string) ($row->communication_class ?? 'marketing'),
            'suppression_scope_type' => $row->suppression_scope_type ?? null,
            'suppression_scope_key' => $row->suppression_scope_key ?? null,
            'lead_integration' => !empty($row->lead_integration),
            'proposal_flow_slug' => $flowByCampaign[$cid] ?? null,
            'category' => $classification['category'],
            'is_proposal_confirmed' => $classification['is_proposal_confirmed'],
            'is_proposal_candidate' => $classification['is_proposal_candidate'],
            'evidence_tier' => $classification['evidence_tier'],
            'evidence_reason' => $classification['evidence_reason'],
            'season_confidence' => $classification['season_confidence'],
            'observed_years' => $obsYears,
            'contacts_by_year' => $yrsMap,
            'reused_across_years' => count($obsYears) > 1,
            'scheduled_count' => $includeCounts ? $m['scheduled_count'] : null,
            'contact_count' => $includeCounts ? $m['contact_count'] : null,
            'distinct_phones_approx' => $includeCounts ? $m['distinct_phones_approx'] : null,
            'first_contact_at' => $m['first_contact_at'],
            'last_contact_at' => $m['last_contact_at'],
            'delivery_evidence_available' => $deliv['deliveries'] > 0,
            'delivery_evidence_coverage' => $evidenceCoverage,
            'contacts_with_deliveries' => $includeCounts ? $deliv['contacts_with_deliveries'] : null,
        ];
    }

    return $catalog;
}

/**
 * Resolve campaign IDs for contacts or proposals queries.
 *
 * @return array{
 *   resolved: array<int,array>,
 *   resolved_ids: int[],
 *   candidates: array<int,array>,
 *   ambiguous: bool,
 *   warnings: string[]
 * }
 */
function evyResolveCampaignFilter(array $catalog, array $filters, bool $proposalsOnly = false): array
{
    $warnings = [];
    $explicitIds = [];
    if (isset($filters['campanhas_ids']) && is_array($filters['campanhas_ids'])) {
        foreach ($filters['campanhas_ids'] as $id) {
            $intId = filter_var($id, FILTER_VALIDATE_INT);
            if ($intId !== false && $intId > 0) {
                $explicitIds[] = (int) $intId;
            }
        }
    }
    if (isset($filters['campanha_id']) && $filters['campanha_id'] !== null && $filters['campanha_id'] !== '') {
        $intId = filter_var($filters['campanha_id'], FILTER_VALIDATE_INT);
        if ($intId !== false && $intId > 0) {
            $explicitIds[] = (int) $intId;
        }
    }
    $explicitIds = array_values(array_unique($explicitIds));

    $names = [];
    if (!empty($filters['campanha_nome']) && is_string($filters['campanha_nome'])) {
        $names[] = trim($filters['campanha_nome']);
    }
    if (!empty($filters['busca']) && is_string($filters['busca'])) {
        $names[] = trim($filters['busca']);
    }
    if (isset($filters['campanhas_nomes']) && is_array($filters['campanhas_nomes'])) {
        foreach ($filters['campanhas_nomes'] as $n) {
            if (is_string($n) && trim($n) !== '') {
                $names[] = trim($n);
            }
        }
    }
    $names = array_values(array_unique(array_filter($names)));

    $productFilter = isset($filters['produto']) && is_string($filters['produto']) && trim($filters['produto']) !== ''
        ? evyNormalizeProductFamily($filters['produto']) : null;
    $classFilter = isset($filters['classe_comunicacao']) && is_string($filters['classe_comunicacao']) && trim($filters['classe_comunicacao']) !== ''
        ? strtolower(trim($filters['classe_comunicacao'])) : null;
    $categoryFilter = isset($filters['categoria']) && is_string($filters['categoria']) && trim($filters['categoria']) !== ''
        ? strtolower(trim($filters['categoria'])) : null;
    $yearsFilter = array_values(array_unique(array_filter(array_map('intval', array_merge(
        isset($filters['ano']) && $filters['ano'] !== null ? [(int) $filters['ano']] : [],
        is_array($filters['anos'] ?? null) ? $filters['anos'] : []
    )))));

    // Explicit IDs bypass heuristic guessing
    if ($explicitIds !== []) {
        $resolved = [];
        $missing = [];
        foreach ($explicitIds as $eid) {
            if (isset($catalog[$eid])) {
                $resolved[] = $catalog[$eid];
            } else {
                $missing[] = $eid;
            }
        }
        if ($missing !== []) {
            $warnings[] = 'campaign_ids_not_found:' . implode(',', $missing);
        }
        return [
            'resolved' => $resolved,
            'resolved_ids' => array_column($resolved, 'campaign_id'),
            'candidates' => [],
            'ambiguous' => false,
            'warnings' => $warnings,
        ];
    }

    $matched = [];
    $candidates = [];
    foreach ($catalog as $c) {
        if ($classFilter !== null && strtolower($c['communication_class']) !== $classFilter) {
            continue;
        }
        if ($categoryFilter !== null) {
            if ($categoryFilter === 'proposta' || $categoryFilter === 'proposal') {
                if (!$c['is_proposal_confirmed'] && !$c['is_proposal_candidate']) {
                    continue;
                }
            } elseif ($c['category'] !== $categoryFilter) {
                continue;
            }
        }
        if ($productFilter !== null) {
            $pf = $c['product_family'];
            $pSlugNorm = evyNormalizeCampaignText($c['product_slug']);
            $pRefNorm = evyNormalizeCampaignText($c['product_reference']);
            if ($pf !== $productFilter && !str_contains($pSlugNorm, $productFilter) && !str_contains($pRefNorm, $productFilter)) {
                continue;
            }
        }
        if ($yearsFilter !== []) {
            $obs = $c['observed_years'];
            $hasYear = false;
            foreach ($yearsFilter as $yf) {
                if (in_array($yf, $obs, true)) {
                    $hasYear = true;
                    break;
                }
            }
            // If campaign has zero contacts overall, only keep if name explicitly mentions the year
            if (!$hasYear) {
                if ($obs === []) {
                    $nameNorm = evyNormalizeCampaignText($c['name']);
                    foreach ($yearsFilter as $yf) {
                        if (str_contains($nameNorm, (string) $yf)) {
                            $hasYear = true;
                            break;
                        }
                    }
                }
                if (!$hasYear) {
                    continue;
                }
            }
        }

        if ($names !== []) {
            $bestScore = 0;
            foreach ($names as $qName) {
                $sc = evyScoreCampaignTextMatch($c, $qName);
                if ($sc > $bestScore) {
                    $bestScore = $sc;
                }
            }
            if ($bestScore === 0) {
                continue;
            }
            $c['_match_score'] = $bestScore;
        } else {
            $c['_match_score'] = 50;
        }

        if ($proposalsOnly) {
            if ($c['is_proposal_confirmed']) {
                $matched[] = $c;
            } elseif ($c['is_proposal_candidate']) {
                $candidates[] = $c;
            }
        } else {
            $matched[] = $c;
        }
    }

    usort($matched, static function (array $a, array $b): int {
        return ($b['_match_score'] <=> $a['_match_score'])
            ?: ($a['evidence_tier'] <=> $b['evidence_tier'])
            ?: (($b['contact_count'] ?? 0) <=> ($a['contact_count'] ?? 0))
            ?: ($a['campaign_id'] <=> $b['campaign_id']);
    });

    // Detect material ambiguity when user asked for a single campaign name and got unrelated categories
    $ambiguous = false;
    if (!$proposalsOnly && count($names) === 1 && count($matched) > 1) {
        $cats = array_values(array_unique(array_column($matched, 'category')));
        $exactHits = array_values(array_filter($matched, static fn (array $x): bool => $x['_match_score'] === 100));
        if (count($exactHits) > 1) {
            $ambiguous = true;
            $warnings[] = 'multiple_campaigns_with_identical_name';
        } elseif (count($cats) > 1 && $matched[0]['_match_score'] < 100) {
            $ambiguous = true;
            $warnings[] = 'multiple_campaign_categories_matched_text_query';
        }
    }

    if ($proposalsOnly && $candidates !== []) {
        $warnings[] = 'textual_proposal_candidates_excluded_from_confirmed_proposals:' . implode(',', array_column($candidates, 'campaign_id'));
    }

    $strip = static function (array $item): array {
        unset($item['_match_score']);
        return $item;
    };

    $resolved = array_map($strip, $matched);
    $candsOut = array_map($strip, $candidates);

    return [
        'resolved' => $resolved,
        'resolved_ids' => array_column($resolved, 'campaign_id'),
        'candidates' => $candsOut,
        'ambiguous' => $ambiguous,
        'warnings' => $warnings,
    ];
}
