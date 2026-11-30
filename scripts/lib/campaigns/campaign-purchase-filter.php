<?php
declare(strict_types=1);

/**
 * Universal Campaign Engine — 3-State Canonical Purchase Filter.
 *
 * Rules:
 *  - escopo_compra = 'natal': delegates to App\Services\Reports\NatalValidOrdersQuery
 *    with canonical productSlug = 'natal' (verified for 2021–2026 Natal packages) when bound,
 *    with deterministic SQL/PHP fallback matching the exact same canonical commercial rules.
 *  - escopo_compra = 'qualquer_produto' | 'produto_especifico': generalizes
 *    scripts/crm-meta-audience-purchase-classifier.php rules (abortive statuses excluded,
 *    waiting_payment requires positive paid installment).
 *  - Strict 3-state semantics: true | false | null.
 *    Contacts without verified customer_id (or shared phone ambiguity) ALWAYS remain null,
 *    NEVER falsely classified as non-buyers (false).
 */

require_once __DIR__ . '/campaign-pagination.php';
require_once dirname(__DIR__, 2) . '/crm-meta-audience-purchase-classifier.php';

/**
 * Pure 3-state purchase evaluation for a single contact given their verified customer ID
 * and pre-loaded valid order timestamps for that customer.
 *
 * @param ?int $customerId Verified unambiguous customer_id (null if unresolved or shared phone)
 * @param array<int,array{order_id:int,order_uuid:?string,confirmed_at:?string,created_at:?string}> $validOrders
 * @return array{
 *   purchased: ?bool,
 *   purchased_after_proposal: ?bool,
 *   orders_count: ?int,
 *   first_purchase_at: ?string,
 *   last_purchase_at: ?string,
 *   orders: array<int,array>
 * }
 */
function evyCampaignEvaluateCustomerPurchase(
    ?int $customerId,
    bool $purchaseAvailable,
    array $validOrders,
    bool $ambiguousPurchase,
    ?string $proposalRefAtBrt = null
): array {
    if (!$purchaseAvailable || $customerId === null || $ambiguousPurchase) {
        return [
            'purchased' => null,
            'purchased_after_proposal' => null,
            'orders_count' => null,
            'first_purchase_at' => null,
            'last_purchase_at' => null,
            'orders' => [],
        ];
    }

    if ($validOrders === []) {
        return [
            'purchased' => false,
            'purchased_after_proposal' => $proposalRefAtBrt !== null ? false : null,
            'orders_count' => 0,
            'first_purchase_at' => null,
            'last_purchase_at' => null,
            'orders' => [],
        ];
    }

    $firstAt = null;
    $lastAt = null;
    $afterProposal = false;
    foreach ($validOrders as $o) {
        $moment = $o['confirmed_at'] ?? $o['created_at'] ?? null;
        if ($moment !== null) {
            if ($firstAt === null || $moment < $firstAt) {
                $firstAt = $moment;
            }
            if ($lastAt === null || $moment > $lastAt) {
                $lastAt = $moment;
            }
            if ($proposalRefAtBrt !== null && $moment >= $proposalRefAtBrt) {
                $afterProposal = true;
            }
        }
    }

    return [
        'purchased' => true,
        'purchased_after_proposal' => $proposalRefAtBrt !== null ? $afterProposal : null,
        'orders_count' => count($validOrders),
        'first_purchase_at' => $firstAt,
        'last_purchase_at' => $lastAt,
        'orders' => $validOrders,
    ];
}

/**
 * Batch-resolve valid purchases for a set of verified customer IDs (zero N+1).
 *
 * @param int[] $customerIds
 * @param array{
 *   scope: string,            // 'natal' | 'qualquer_produto' | 'produto_especifico'
 *   year?: ?int,              // target purchase year (e.g. 2026)
 *   product_slug?: ?string,   // required when scope === 'produto_especifico'
 *   as_of_brt: string
 * } $opts
 * @return array{
 *   available: bool,
 *   source: string,
 *   by_customer: array<int,array<int,array>>,
 *   ambiguous_customers: array<int,bool>
 * }
 */
function evyCampaignBatchLoadPurchases(array $customerIds, array $opts): array
{
    $DB = \Illuminate\Support\Facades\DB::class;
    $Schema = \Illuminate\Support\Facades\Schema::class;

    $customerIds = array_values(array_unique(array_filter(array_map('intval', $customerIds), static fn (int $x): bool => $x > 0)));
    $scope = strtolower((string) ($opts['scope'] ?? 'natal'));
    $year = isset($opts['year']) && $opts['year'] !== null ? (int) $opts['year'] : null;
    $productFilter = isset($opts['product_slug']) && is_string($opts['product_slug']) ? trim($opts['product_slug']) : null;
    $asOfBrt = (string) ($opts['as_of_brt'] ?? evyCampaignNowBrt()->format('Y-m-d H:i:s'));

    if ($customerIds === []) {
        return ['available' => true, 'source' => $scope === 'natal' ? 'NatalValidOrdersQuery' : 'CanonicalPurchaseClassifier', 'by_customer' => [], 'ambiguous_customers' => []];
    }
    if (!$Schema::hasTable('orders') || !$Schema::hasTable('orders_status')) {
        return ['available' => false, 'source' => 'unavailable', 'by_customer' => [], 'ambiguous_customers' => []];
    }

    $seasonStartStr = $year !== null ? sprintf('%04d-01-01 00:00:00', $year) : null;
    $seasonEndStr = $year !== null ? sprintf('%04d-01-01 00:00:00', $year + 1) : null;

    // 1. Canonical NatalValidOrdersQuery path when running inside full Laravel app
    if (
        $scope === 'natal'
        && class_exists(\App\Services\Reports\NatalValidOrdersQuery::class)
        && function_exists('app')
        && class_exists(\Carbon\CarbonImmutable::class)
    ) {
        try {
            $svc = app(\App\Services\Reports\NatalValidOrdersQuery::class);
            $asOfCarbon = \Carbon\CarbonImmutable::parse($asOfBrt, EVY_CAMPAIGN_TZ);
            $sStart = $seasonStartStr !== null ? \Carbon\CarbonImmutable::parse($seasonStartStr, EVY_CAMPAIGN_TZ) : null;
            $sEnd = $seasonEndStr !== null ? \Carbon\CarbonImmutable::parse($seasonEndStr, EVY_CAMPAIGN_TZ)->subSecond() : null;

            $byCust = [];
            foreach (array_chunk($customerIds, 400) as $chunk) {
                $rows = $svc->validNatalOrders($asOfCarbon, $sStart, $sEnd, 'natal')
                    ->whereIn('o.customer_id', $chunk)
                    ->select(['o.id', 'o.uuid', 'o.customer_id', 'o.created_at', 'evidence.first_confirmed_at'])
                    ->orderBy('o.id')
                    ->get();
                foreach ($rows as $r) {
                    $cid = (int) $r->customer_id;
                    $uuid = (string) ($r->uuid ?? '');
                    $byCust[$cid][] = [
                        'order_id' => (int) $r->id,
                        'order_uuid' => $uuid !== '' ? $uuid : null,
                        'created_at' => evyCampaignNormalizeBrtTimestamp($r->created_at ?? null),
                        'confirmed_at' => evyCampaignNormalizeBrtTimestamp($r->first_confirmed_at ?? $r->created_at ?? null),
                        'crm_order_url' => $uuid !== '' ? 'https://evydencia.com/gestao/pedidos/' . $uuid . '/detalhes' : null,
                    ];
                }
            }
            return [
                'available' => true,
                'source' => 'NatalValidOrdersQuery',
                'by_customer' => $byCust,
                'ambiguous_customers' => [],
            ];
        } catch (\Throwable) {
            // Fall through only when service is not bound (e.g. SQLite unit test); on real DB failure mark unavailable
            if ($DB::connection()->getDriverName() !== 'sqlite') {
                return ['available' => false, 'source' => 'unavailable', 'by_customer' => [], 'ambiguous_customers' => []];
            }
        }
    }

    // 2. Canonical multi-product / standalone SQLite-compatible purchase classifier
    try {
        $hasItems = $Schema::hasTable('orders_items') && $Schema::hasTable('products');
        $hasInst = $Schema::hasTable('orders_installments');

        $ordersById = [];
        foreach (array_chunk($customerIds, 400) as $chunk) {
            $q = $DB::table('orders as o')
                ->whereIn('o.customer_id', $chunk)
                ->where('o.created_at', '<=', $asOfBrt);

            if ($scope === 'natal' && $hasItems) {
                $q->whereExists(static function ($sub): void {
                    $sub->selectRaw('1')
                        ->from('orders_items as oi')
                        ->join('products as p', 'p.id', '=', 'oi.product_id')
                        ->whereColumn('oi.order_id', 'o.id')
                        ->where('p.slug', 'natal');
                });
            } elseif ($scope === 'produto_especifico' && $productFilter !== null && $productFilter !== '' && $hasItems) {
                $pfLower = strtolower($productFilter);
                $pfInt = ctype_digit($productFilter) ? (int) $productFilter : null;
                $q->whereExists(static function ($sub) use ($pfLower, $pfInt): void {
                    $sub->selectRaw('1')
                        ->from('orders_items as oi')
                        ->join('products as p', 'p.id', '=', 'oi.product_id')
                        ->whereColumn('oi.order_id', 'o.id')
                        ->where(static function ($w) use ($pfLower, $pfInt): void {
                            $w->whereRaw('LOWER(COALESCE(p.slug, "")) = ?', [$pfLower])
                              ->orWhereRaw('LOWER(COALESCE(p.reference, "")) = ?', [$pfLower]);
                            if ($pfInt !== null) {
                                $w->orWhere('p.id', $pfInt);
                            }
                        });
                });
            }

            foreach ($q->get(['o.id', 'o.uuid', 'o.customer_id', 'o.created_at']) as $ord) {
                $ordersById[(int) $ord->id] = $ord;
            }
        }

        if ($ordersById === []) {
            return ['available' => true, 'source' => 'CanonicalPurchaseClassifier', 'by_customer' => [], 'ambiguous_customers' => []];
        }

        $orderIds = array_keys($ordersById);

        // Latest status and earliest commercial confirmation status per order
        $latestStatusByOrder = [];
        $firstConfirmedByOrder = [];
        $commercialStatuses = [
            'payment_confirmed' => true, 'session_schedule' => true, 'session_schedule_confirmed' => true,
            'selection_schedule' => true, 'selection_schedule_confirmed' => true,
            'waiting_product_retrieve' => true, 'product_retrieve_confirmed' => true, 'order_completed' => true,
        ];
        foreach (array_chunk($orderIds, 400) as $chunk) {
            $stRows = $DB::table('orders_status')
                ->whereIn('order_id', $chunk)
                ->where('created_at', '<=', $asOfBrt)
                ->orderBy('created_at')->orderBy('id')
                ->get(['id', 'order_id', 'status', 'created_at']);
            foreach ($stRows as $st) {
                $oid = (int) $st->order_id;
                $sKey = (string) $st->status;
                $ts = evyCampaignNormalizeBrtTimestamp($st->created_at ?? null);
                $latestStatusByOrder[$oid] = $sKey;
                if (isset($commercialStatuses[$sKey]) && !isset($firstConfirmedByOrder[$oid]) && $ts !== null) {
                    $firstConfirmedByOrder[$oid] = $ts;
                }
            }
        }

        // Paid installments in target period
        $paidInPeriod = [];
        $firstPaidAt = [];
        if ($hasInst) {
            foreach (array_chunk($orderIds, 400) as $chunk) {
                $instRows = $DB::table('orders_installments')
                    ->whereIn('order_id', $chunk)
                    ->whereNotNull('payment_at')
                    ->where('payment_at', '<=', $asOfBrt)
                    ->where('payment_total', '>', 0)
                    ->get(['order_id', 'payment_at', 'payment_total']);
                foreach ($instRows as $ir) {
                    $oid = (int) $ir->order_id;
                    $pTs = evyCampaignNormalizeBrtTimestamp($ir->payment_at);
                    if ($pTs === null) {
                        continue;
                    }
                    if (!isset($firstPaidAt[$oid]) || $pTs < $firstPaidAt[$oid]) {
                        $firstPaidAt[$oid] = $pTs;
                    }
                    if ($seasonStartStr === null || ($pTs >= $seasonStartStr && $pTs < $seasonEndStr)) {
                        $paidInPeriod[$oid] = true;
                    }
                }
            }
        }

        $ordersPerCustomer = [];
        foreach ($ordersById as $oid => $ord) {
            $createdTs = evyCampaignNormalizeBrtTimestamp($ord->created_at ?? null);
            $createdInPeriod = $seasonStartStr === null
                || ($createdTs !== null && $createdTs >= $seasonStartStr && $createdTs < $seasonEndStr);
            $paid = !empty($paidInPeriod[$oid]);
            if (!$createdInPeriod && !$paid) {
                continue;
            }
            $cid = (int) $ord->customer_id;
            $hasStatus = isset($latestStatusByOrder[$oid]);
            $ordersPerCustomer[$cid][] = [
                'order' => $ord,
                'created_at' => $createdTs,
                'confirmed_at' => $firstConfirmedByOrder[$oid] ?? $firstPaidAt[$oid] ?? $createdTs,
                'classifier_input' => [
                    'status' => $latestStatusByOrder[$oid] ?? null,
                    'has_status' => $hasStatus,
                    'created_2026' => $createdInPeriod,
                    'paid_2026' => $paid,
                ],
            ];
        }

        $byCust = [];
        $ambiguousCust = [];
        foreach ($ordersPerCustomer as $cid => $entries) {
            $inputs = array_column($entries, 'classifier_input');
            $cls = evyMetaAudienceClassifyPurchases2026($inputs);
            if ($cls['ambiguous'] && !$cls['buyer']) {
                $ambiguousCust[$cid] = true;
                continue;
            }
            if ($cls['buyer']) {
                foreach ($entries as $e) {
                    $single = evyMetaAudienceClassifyPurchases2026([$e['classifier_input']]);
                    if ($single['buyer']) {
                        $uuid = (string) ($e['order']->uuid ?? '');
                        $byCust[$cid][] = [
                            'order_id' => (int) $e['order']->id,
                            'order_uuid' => $uuid !== '' ? $uuid : null,
                            'created_at' => $e['created_at'],
                            'confirmed_at' => $e['confirmed_at'],
                            'crm_order_url' => $uuid !== '' ? 'https://evydencia.com/gestao/pedidos/' . $uuid . '/detalhes' : null,
                        ];
                    }
                }
            }
        }

        return [
            'available' => true,
            'source' => 'CanonicalPurchaseClassifier',
            'by_customer' => $byCust,
            'ambiguous_customers' => $ambiguousCust,
        ];
    } catch (\Throwable) {
        return ['available' => false, 'source' => 'unavailable', 'by_customer' => [], 'ambiguous_customers' => []];
    }
}
