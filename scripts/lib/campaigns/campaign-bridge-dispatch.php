<?php
declare(strict_types=1);

/**
 * Universal Campaign Engine — Forensic Bridge Action Dispatcher.
 * Included ONLY by scripts/crm-forensic-bridge.php after Laravel boot,
 * MySQL READ ONLY session verification, and query write-guard activation.
 *
 * Security invariants:
 *  - Disables Laravel query log (zero SQL text / nominal PII retained in RAM)
 *  - Collects aggregate SQL count & timing only via DB::listen()
 *  - Runs inside consistent REPEATABLE READ snapshot transaction (rolled back before emit)
 *  - Closed allowlist of parameterized actions (never accepts raw SQL)
 */

if (!isset($payload, $forensicStartedMs) || !function_exists('emitForensicJson')) {
    fwrite(STDERR, "CAMPAIGN_BRIDGE_BLOCKED: bridge_context_missing\n");
    exit(4);
}

require_once __DIR__ . '/campaign-statistics-query.php';

$action = (string) ($payload['action'] ?? '');
$allowedActions = [
    'campaigns.list',
    'campaigns.contacts',
    'campaigns.proposals',
    'campaigns.statistics',
    'campaigns.export.read',
];
if (!in_array($action, $allowedActions, true)) {
    emitForensicJson(['error' => 'unknown_campaign_action'], $forensicStartedMs);
}

$operatorId = trim((string) ($payload['_operator_id'] ?? 'standalone'));
$cursorSecret = (string) ($payload['_cursor_secret'] ?? '');
if (strlen($cursorSecret) < 16) {
    $fallbackKey = function_exists('config') ? (string) config('app.key', '') : '';
    $cursorSecret = hash('sha256', 'evy-campaign-cursor-fallback:' . $fallbackKey);
}

// Disable Laravel query log so nominal bindings are never stored in memory
\Illuminate\Support\Facades\DB::disableQueryLog();
$campaignSql = (object) ['count' => 0, 'ms' => 0.0];
\Illuminate\Support\Facades\DB::listen(static function ($event) use ($campaignSql): void {
    $campaignSql->count++;
    $campaignSql->ms += (float) ($event->time ?? 0.0);
});

$inTx = false;
$response = null;
try {
    \Illuminate\Support\Facades\DB::beginTransaction();
    $inTx = true;

    $response = match ($action) {
        'campaigns.list' => evyExecuteCampaignsList($payload, $operatorId, $cursorSecret),
        'campaigns.contacts' => evyExecuteCampaignsContacts($payload, $operatorId, $cursorSecret, false),
        'campaigns.proposals' => evyExecuteCampaignsProposals($payload, $operatorId, $cursorSecret, false),
        'campaigns.statistics' => evyExecuteCampaignsStatistics($payload),
        'campaigns.export.read' => (($payload['fonte'] ?? 'contatos') === 'propostas')
            ? evyExecuteCampaignsProposals($payload, $operatorId, $cursorSecret, true)
            : evyExecuteCampaignsContacts($payload, $operatorId, $cursorSecret, true),
    };
} catch (InvalidArgumentException $e) {
    $code = $e->getMessage();
    $safe = preg_match('/^[a-z0-9_]{3,64}$/', $code) === 1 ? $code : 'campaign_invalid_arguments';
    $response = ['error' => $safe];
} catch (Throwable $e) {
    // Never leak exception messages, SQL statements, or customer PII
    $code = $e->getMessage();
    $safeKnown = [
        'forensic_bridge_write_blocked',
        'forensic_bridge_readonly_verification_failed',
        'campaign_cursor_secret_missing',
    ];
    $response = ['error' => in_array($code, $safeKnown, true) ? $code : 'campaign_engine_unavailable'];
} finally {
    if ($inTx) {
        try {
            \Illuminate\Support\Facades\DB::rollBack();
        } catch (Throwable) {
        }
    }
}

emitForensicJson($response, $forensicStartedMs, $campaignSql);
