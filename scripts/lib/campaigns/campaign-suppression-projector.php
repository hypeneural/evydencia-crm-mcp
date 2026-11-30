<?php
declare(strict_types=1);

/**
 * Universal Campaign Engine — Batch Suppression & Marketing Eligibility Projector.
 *
 * Uses CRM's canonical CommunicationSuppressionHasher + CommunicationSuppressionEvaluator
 * when running inside Laravel, with persisted hash-integrity check (fail-closed on mismatch).
 * Separates historical visibility from marketing eligibility (never reintroduces opt-outs
 * into marketing lists; returns null/unknown if suppression coverage is unavailable).
 */

require_once __DIR__ . '/campaign-identity-resolver.php';

/**
 * Pure rule evaluation mirroring App\Services\CommunicationSuppression\CommunicationSuppressionEvaluator
 * for standalone / SQLite environments when the Laravel service is not bound.
 *
 * @param array<int,object> $rules
 */
function evyCampaignEvaluateSuppressionRulesFallback(
    array $rules,
    string $channel,
    string $communicationClass,
    string $scopeType,
    ?string $scopeKey,
    string $evaluatedAtBrt
): array {
    $ctxChannel = strtolower(trim($channel));
    $ctxClass = strtolower(trim($communicationClass));
    $ctxScopeType = strtolower(trim($scopeType));
    $ctxScopeKey = $scopeKey !== null ? strtolower(trim($scopeKey)) : null;

    $matchedIds = [];
    $reason = null;

    foreach ($rules as $rule) {
        if (!empty($rule->revoked_at)) {
            continue;
        }
        $starts = evyCampaignNormalizeBrtTimestamp($rule->starts_at ?? null);
        $ends = evyCampaignNormalizeBrtTimestamp($rule->ends_at ?? null);
        if ($starts !== null && $starts > $evaluatedAtBrt) {
            continue;
        }
        if ($ends !== null && $ends <= $evaluatedAtBrt) {
            continue;
        }

        $rChannel = strtolower((string) ($rule->channel ?? 'all'));
        $rClass = strtolower((string) ($rule->communication_class ?? 'marketing'));
        $rScopeType = strtolower((string) ($rule->scope_type ?? 'global'));
        $rScopeKey = isset($rule->scope_key) && $rule->scope_key !== null ? strtolower(trim((string) $rule->scope_key)) : null;

        if ($rChannel !== 'all' && $rChannel !== $ctxChannel) {
            continue;
        }
        if ($rScopeType === 'global' && in_array($rClass, ['all', $ctxClass], true)) {
            $matchedIds[] = (int) $rule->id;
            $reason ??= (string) ($rule->reason_code ?? 'global_suppressed');
            continue;
        }
        if ($rScopeType === $ctxScopeType && ($rScopeKey === null || $rScopeKey === $ctxScopeKey) && in_array($rClass, ['all', $ctxClass], true)) {
            $matchedIds[] = (int) $rule->id;
            $reason ??= (string) ($rule->reason_code ?? 'scoped_suppressed');
        }
    }

    if ($matchedIds !== []) {
        return ['allowed' => false, 'reason_code' => $reason, 'rule_ids' => array_values(array_unique($matchedIds))];
    }
    return ['allowed' => true, 'reason_code' => null, 'rule_ids' => []];
}

/**
 * Load active suppression rules once per bridge invocation (batch, zero N+1) and return an evaluator closure.
 *
 * @return array{
 *   available: bool,
 *   reason: ?string,
 *   rules_loaded: int,
 *   evaluate: callable
 * }
 */
function evyCampaignBuildSuppressionEvaluator(
    string $channel = 'whatsapp',
    string $communicationClass = 'marketing',
    string $scopeType = 'global',
    ?string $scopeKey = null,
    ?string $evaluatedAtBrt = null
): array {
    $DB = \Illuminate\Support\Facades\DB::class;
    $Schema = \Illuminate\Support\Facades\Schema::class;

    $atStr = $evaluatedAtBrt ?? evyCampaignNowBrt()->format('Y-m-d H:i:s');
    $unavailable = static fn (string $why): array => [
        'available' => false,
        'reason' => $why,
        'rules_loaded' => 0,
        'evaluate' => static fn (?string $phoneE164, ?int $customerId = null, array $variantsE164 = []): array => [
            'marketing_eligible' => null,
            'suppressed' => null,
            'suppression_reason' => null,
            'suppression_status' => 'unavailable:' . $why,
        ],
    ];

    if (!$Schema::hasTable('communication_suppressions')) {
        return $unavailable('suppression_table_missing');
    }

    try {
        $useLaravelEvaluator = class_exists(\App\Services\CommunicationSuppression\CommunicationSuppressionHasher::class)
            && class_exists(\App\Services\CommunicationSuppression\CommunicationSuppressionEvaluator::class)
            && class_exists(\App\Services\CommunicationSuppression\Data\CommunicationContext::class)
            && class_exists(\App\Models\CommunicationSuppression::class)
            && function_exists('app')
            && $DB::connection()->getDriverName() !== 'sqlite';

        $hasher = null;
        $evaluator = null;
        $carbonAt = null;
        if ($useLaravelEvaluator) {
            $hasher = app(\App\Services\CommunicationSuppression\CommunicationSuppressionHasher::class);
            $evaluator = app(\App\Services\CommunicationSuppression\CommunicationSuppressionEvaluator::class);
            $carbonAt = \Carbon\CarbonImmutable::parse($atStr, EVY_CAMPAIGN_TZ);
            $rows = \App\Models\CommunicationSuppression::query()
                ->active($carbonAt)
                ->get(['id', 'phone_e164', 'phone_lookup_hash', 'customer_id', 'channel',
                    'communication_class', 'scope_type', 'scope_key', 'reason_code',
                    'starts_at', 'ends_at', 'revoked_at']);
        } else {
            $rows = $DB::table('communication_suppressions')
                ->whereNull('revoked_at')
                ->get(['id', 'phone_e164', 'phone_lookup_hash', 'customer_id', 'channel',
                    'communication_class', 'scope_type', 'scope_key', 'reason_code',
                    'starts_at', 'ends_at', 'revoked_at']);
        }

        $rulesByHash = [];
        $rulesByE164 = [];
        $rulesByCustomer = [];
        foreach ($rows as $rule) {
            $persistedPhone = evyCampaignAnalyzePhone((string) ($rule->phone_e164 ?? ''))['phone_e164'];
            $hash = (string) ($rule->phone_lookup_hash ?? '');
            if ($useLaravelEvaluator && $persistedPhone !== null) {
                if ($hash === '' || !hash_equals($hash, $hasher->hash($persistedPhone))) {
                    return $unavailable('suppression_hash_mismatch');
                }
            }
            if ($hash !== '') {
                $rulesByHash[$hash][] = $rule;
            }
            if ($persistedPhone !== null) {
                $rulesByE164[$persistedPhone][] = $rule;
            }
            if ($rule->customer_id !== null) {
                $rulesByCustomer[(int) $rule->customer_id][] = $rule;
            }
        }

        $evalFn = static function (
            ?string $phoneE164,
            ?int $customerId = null,
            array $variantsE164 = [],
            ?string $overrideScopeType = null,
            ?string $overrideScopeKey = null
        ) use (
            $useLaravelEvaluator, $hasher, $evaluator, $carbonAt,
            $rulesByHash, $rulesByE164, $rulesByCustomer,
            $channel, $communicationClass, $scopeType, $scopeKey, $atStr
        ): array {
            if ($phoneE164 === null && $customerId === null) {
                return [
                    'marketing_eligible' => null,
                    'suppressed' => null,
                    'suppression_reason' => null,
                    'suppression_status' => 'unverifiable_no_identity',
                ];
            }
            $effScopeType = $overrideScopeType ?? $scopeType;
            $effScopeKey = $overrideScopeKey ?? $scopeKey;

            $phonesToCheck = array_values(array_unique(array_filter(array_merge([$phoneE164], $variantsE164))));
            $candidateRules = [];
            foreach ($phonesToCheck as $p) {
                if ($useLaravelEvaluator && $hasher !== null) {
                    foreach ($rulesByHash[$hasher->hash($p)] ?? [] as $r) {
                        $candidateRules[(int) $r->id] = $r;
                    }
                }
                foreach ($rulesByE164[$p] ?? [] as $r) {
                    $candidateRules[(int) $r->id] = $r;
                }
            }
            if ($customerId !== null) {
                foreach ($rulesByCustomer[$customerId] ?? [] as $r) {
                    $candidateRules[(int) $r->id] = $r;
                }
            }
            $ruleList = array_values($candidateRules);

            if ($useLaravelEvaluator && $evaluator !== null && $hasher !== null && $carbonAt !== null) {
                $hash = $phoneE164 !== null ? $hasher->hash($phoneE164) : '';
                $context = \App\Services\CommunicationSuppression\Data\CommunicationContext::create(
                    phoneE164: $phoneE164 ?? '+550000000000',
                    phoneLookupHash: $hash,
                    customerId: $customerId,
                    channel: $channel,
                    communicationClass: $communicationClass,
                    scopeType: $effScopeType,
                    scopeKey: $effScopeKey,
                    evaluatedAt: $carbonAt
                );
                $decision = $evaluator->evaluateRules($ruleList, $context);
                if (!is_bool($decision->allowed)) {
                    return [
                        'marketing_eligible' => null,
                        'suppressed' => null,
                        'suppression_reason' => null,
                        'suppression_status' => 'decision_unavailable',
                    ];
                }
                return [
                    'marketing_eligible' => $decision->allowed,
                    'suppressed' => !$decision->allowed,
                    'suppression_reason' => $decision->allowed ? null : ($decision->reasonCode ?? 'suppressed'),
                    'suppression_status' => 'verified',
                ];
            }

            $res = evyCampaignEvaluateSuppressionRulesFallback(
                $ruleList,
                $channel,
                $communicationClass,
                $effScopeType,
                $effScopeKey,
                $atStr
            );
            return [
                'marketing_eligible' => $res['allowed'],
                'suppressed' => !$res['allowed'],
                'suppression_reason' => $res['reason_code'],
                'suppression_status' => 'verified',
            ];
        };

        return [
            'available' => true,
            'reason' => null,
            'rules_loaded' => count($rows),
            'evaluate' => $evalFn,
        ];
    } catch (\Throwable) {
        return $unavailable('suppression_query_failed');
    }
}
