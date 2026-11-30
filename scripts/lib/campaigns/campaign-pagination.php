<?php
declare(strict_types=1);

/**
 * Universal Campaign Engine — Temporal Windowing & HMAC-Signed Keyset Pagination.
 * Pure PHP (no Laravel required for unit tests).
 * All commercial dates use America/Sao_Paulo with half-open intervals [start, end).
 */

const EVY_CAMPAIGN_TZ = 'America/Sao_Paulo';
const EVY_CURSOR_TTL_SECONDS = 1800; // 30 min snapshot cursor lifetime

function evyCampaignTimezone(): DateTimeZone
{
    static $tz = null;
    if ($tz === null) {
        $tz = new DateTimeZone(EVY_CAMPAIGN_TZ);
    }
    return $tz;
}

function evyCampaignNowBrt(?string $overrideIso = null): DateTimeImmutable
{
    $tz = evyCampaignTimezone();
    if (is_string($overrideIso) && trim($overrideIso) !== '') {
        try {
            return (new DateTimeImmutable(trim($overrideIso), $tz))->setTimezone($tz);
        } catch (Throwable) {
            throw new InvalidArgumentException('campaign_invalid_as_of');
        }
    }
    return new DateTimeImmutable('now', $tz);
}

/**
 * Parse a timestamp stored in BRT (MySQL America/Sao_Paulo) or ISO-8601 into BRT 'Y-m-d H:i:s'.
 */
function evyCampaignNormalizeBrtTimestamp(mixed $value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    $tz = evyCampaignTimezone();
    if ($value instanceof DateTimeInterface) {
        return DateTimeImmutable::createFromInterface($value)->setTimezone($tz)->format('Y-m-d H:i:s');
    }
    $str = trim((string) $value);
    if ($str === '' || str_starts_with($str, '0000-00-00')) {
        return null;
    }
    try {
        return (new DateTimeImmutable($str, $tz))->setTimezone($tz)->format('Y-m-d H:i:s');
    } catch (Throwable) {
        return null;
    }
}

/**
 * Parse half-open commercial date windows [start, end) in America/Sao_Paulo.
 * Supports:
 *  - ano (int 2020..2035)
 *  - anos (int[])
 *  - data_inicio / data_fim (YYYY-MM-DD or YYYY-MM-DD HH:MM:SS or ISO-8601)
 * When data_fim is date-only (YYYY-MM-DD), end becomes the NEXT day 00:00:00 (exclusive)
 * so the whole requested end day is included in half-open [start, end).
 *
 * @return array{
 *   years: int[],
 *   ranges: array<int,array{start:string,end:string}>,
 *   min_start: ?string,
 *   max_end: ?string,
 *   has_window: bool
 * }
 */
function evyCampaignBuildTimeWindows(array $filters, ?DateTimeImmutable $nowBrt = null): array
{
    $tz = evyCampaignTimezone();
    $refNow = $nowBrt !== null ? $nowBrt->setTimezone($tz) : evyCampaignNowBrt($filters['as_of'] ?? null);
    $todayStart = new DateTimeImmutable($refNow->format('Y-m-d') . ' 00:00:00', $tz);

    $years = [];
    if (isset($filters['ano']) && $filters['ano'] !== null && $filters['ano'] !== '') {
        $y = filter_var($filters['ano'], FILTER_VALIDATE_INT);
        if ($y === false || $y < 2015 || $y > 2100) {
            throw new InvalidArgumentException('campaign_invalid_year');
        }
        $years[] = (int) $y;
    }
    if (isset($filters['anos']) && is_array($filters['anos'])) {
        foreach ($filters['anos'] as $rawY) {
            $y = filter_var($rawY, FILTER_VALIDATE_INT);
            if ($y === false || $y < 2015 || $y > 2100) {
                throw new InvalidArgumentException('campaign_invalid_year');
            }
            $years[] = (int) $y;
        }
    }
    $years = array_values(array_unique($years));
    sort($years);

    $parseBound = static function (mixed $raw, bool $isEnd) use ($tz): ?string {
        if ($raw === null || $raw === '') {
            return null;
        }
        $s = trim((string) $raw);
        if ($s === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) === 1) {
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $s, $tz);
            if ($dt === false || $dt->format('Y-m-d') !== $s) {
                throw new InvalidArgumentException('campaign_invalid_date');
            }
            return ($isEnd ? $dt->modify('+1 day') : $dt)->format('Y-m-d H:i:s');
        }
        try {
            $dt = (new DateTimeImmutable($s, $tz))->setTimezone($tz);
            return $dt->format('Y-m-d H:i:s');
        } catch (Throwable) {
            throw new InvalidArgumentException('campaign_invalid_date');
        }
    };

    $explicitStart = $parseBound($filters['data_inicio'] ?? null, false);
    $explicitEnd = $parseBound($filters['data_fim'] ?? null, true);

    // Preset / relative BRT windows when explicit data_inicio/data_fim not given
    $preset = is_string($filters['periodo_predefinido'] ?? null) ? trim((string) $filters['periodo_predefinido']) : null;
    if (!empty($filters['hoje']) && $preset === null) {
        $preset = 'hoje';
    }
    $lastDays = isset($filters['ultimos_dias']) && is_numeric($filters['ultimos_dias']) ? (int) $filters['ultimos_dias'] : null;
    if ($explicitStart === null && $explicitEnd === null) {
        if ($preset === 'hoje') {
            $explicitStart = $todayStart->format('Y-m-d H:i:s');
            $explicitEnd = $todayStart->modify('+1 day')->format('Y-m-d H:i:s');
        } elseif ($preset === 'ontem') {
            $explicitStart = $todayStart->modify('-1 day')->format('Y-m-d H:i:s');
            $explicitEnd = $todayStart->format('Y-m-d H:i:s');
        } elseif ($preset === 'ultimos_7_dias') {
            $explicitStart = $todayStart->modify('-6 days')->format('Y-m-d H:i:s');
            $explicitEnd = $todayStart->modify('+1 day')->format('Y-m-d H:i:s');
        } elseif ($preset === 'ultimos_30_dias') {
            $explicitStart = $todayStart->modify('-29 days')->format('Y-m-d H:i:s');
            $explicitEnd = $todayStart->modify('+1 day')->format('Y-m-d H:i:s');
        } elseif ($preset === 'mes_atual') {
            $monthStart = new DateTimeImmutable($todayStart->format('Y-m-01') . ' 00:00:00', $tz);
            $explicitStart = $monthStart->format('Y-m-d H:i:s');
            $explicitEnd = $monthStart->modify('+1 month')->format('Y-m-d H:i:s');
        } elseif ($preset === 'ano_atual') {
            $yCur = (int) $todayStart->format('Y');
            $explicitStart = sprintf('%04d-01-01 00:00:00', $yCur);
            $explicitEnd = sprintf('%04d-01-01 00:00:00', $yCur + 1);
        } elseif ($lastDays !== null && $lastDays >= 1) {
            $d = min(3650, $lastDays);
            $explicitStart = $todayStart->modify('-' . ($d - 1) . ' days')->format('Y-m-d H:i:s');
            $explicitEnd = $todayStart->modify('+1 day')->format('Y-m-d H:i:s');
        }
    }

    if ($explicitStart !== null && $explicitEnd !== null && $explicitStart >= $explicitEnd) {
        throw new InvalidArgumentException('campaign_invalid_date_range');
    }

    $ranges = [];
    if ($years !== []) {
        foreach ($years as $y) {
            $yStart = sprintf('%04d-01-01 00:00:00', $y);
            $yEnd = sprintf('%04d-01-01 00:00:00', $y + 1);
            $s = $explicitStart !== null && $explicitStart > $yStart ? $explicitStart : $yStart;
            $e = $explicitEnd !== null && $explicitEnd < $yEnd ? $explicitEnd : $yEnd;
            if ($s < $e) {
                $ranges[] = ['start' => $s, 'end' => $e];
            }
        }
    } elseif ($explicitStart !== null || $explicitEnd !== null) {
        $ranges[] = [
            'start' => $explicitStart ?? '2020-01-01 00:00:00',
            'end' => $explicitEnd ?? '2036-01-01 00:00:00',
        ];
    }

    $minStart = null;
    $maxEnd = null;
    foreach ($ranges as $r) {
        if ($minStart === null || $r['start'] < $minStart) {
            $minStart = $r['start'];
        }
        if ($maxEnd === null || $r['end'] > $maxEnd) {
            $maxEnd = $r['end'];
        }
    }

    return [
        'years' => $years,
        'ranges' => $ranges,
        'min_start' => $minStart,
        'max_end' => $maxEnd,
        'has_window' => $ranges !== [],
    ];
}

function evyCampaignTimestampInRanges(?string $tsBrt, array $ranges): bool
{
    if ($ranges === []) {
        return true;
    }
    if ($tsBrt === null || $tsBrt === '') {
        return false;
    }
    foreach ($ranges as $r) {
        if ($tsBrt >= $r['start'] && $tsBrt < $r['end']) {
            return true;
        }
    }
    return false;
}

function evyCampaignBase64UrlEncode(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function evyCampaignBase64UrlDecode(string $str): ?string
{
    if ($str === '' || preg_match('/^[A-Za-z0-9_-]+$/', $str) !== 1) {
        return null;
    }
    $pad = strlen($str) % 4;
    if ($pad > 0) {
        $str .= str_repeat('=', 4 - $pad);
    }
    $decoded = base64_decode(strtr($str, '-_', '+/'), true);
    return is_string($decoded) ? $decoded : null;
}

function evyCampaignFiltersHash(string $action, array $normalizedFilters): string
{
    $canonicalize = static function (mixed $v) use (&$canonicalize): mixed {
        if (!is_array($v)) {
            return $v;
        }
        if (array_is_list($v)) {
            return array_map($canonicalize, $v);
        }
        ksort($v);
        $out = [];
        foreach ($v as $k => $val) {
            $out[$k] = $canonicalize($val);
        }
        return $out;
    };
    $encoded = json_encode([$action, $canonicalize($normalizedFilters)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return substr(hash('sha256', (string) $encoded), 0, 24);
}

/**
 * Encode an operator-bound, HMAC-signed keyset cursor.
 */
function evyCampaignEncodeCursor(array $state, string $secret): string
{
    if (strlen($secret) < 16) {
        throw new RuntimeException('campaign_cursor_secret_missing');
    }
    $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        throw new RuntimeException('campaign_cursor_encode_failed');
    }
    $body = evyCampaignBase64UrlEncode($json);
    $sig = evyCampaignBase64UrlEncode(hash_hmac('sha256', 'evyc1.' . $body, $secret, true));
    return 'c1.' . $body . '.' . $sig;
}

/**
 * Decode and validate an HMAC-signed keyset cursor.
 * Throws InvalidArgumentException with safe error code on tampering, expiry,
 * operator mismatch, action mismatch, or filter mismatch.
 */
function evyCampaignDecodeCursor(
    string $cursor,
    string $secret,
    string $expectedOperatorId,
    string $expectedAction,
    string $expectedFiltersHash,
    ?int $nowEpoch = null
): array {
    if (strlen($secret) < 16) {
        throw new RuntimeException('campaign_cursor_secret_missing');
    }
    if (strlen($cursor) > 1024) {
        throw new InvalidArgumentException('campaign_cursor_invalid');
    }
    $parts = explode('.', $cursor);
    if (count($parts) !== 3 || $parts[0] !== 'c1') {
        throw new InvalidArgumentException('campaign_cursor_invalid');
    }
    [$prefix, $body, $sig] = $parts;
    $expectedSig = evyCampaignBase64UrlEncode(hash_hmac('sha256', 'evyc1.' . $body, $secret, true));
    if (!hash_equals($expectedSig, $sig)) {
        throw new InvalidArgumentException('campaign_cursor_invalid');
    }
    $raw = evyCampaignBase64UrlDecode($body);
    if ($raw === null) {
        throw new InvalidArgumentException('campaign_cursor_invalid');
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || ($data['v'] ?? null) !== 1) {
        throw new InvalidArgumentException('campaign_cursor_invalid');
    }
    $now = $nowEpoch ?? time();
    if (!isset($data['exp']) || !is_int($data['exp']) || $data['exp'] < $now) {
        throw new InvalidArgumentException('campaign_cursor_expired');
    }
    if ((string) ($data['op'] ?? '') !== $expectedOperatorId) {
        throw new InvalidArgumentException('campaign_cursor_operator_mismatch');
    }
    if ((string) ($data['act'] ?? '') !== $expectedAction) {
        throw new InvalidArgumentException('campaign_cursor_invalid');
    }
    if ((string) ($data['fh'] ?? '') !== $expectedFiltersHash) {
        throw new InvalidArgumentException('campaign_cursor_filter_mismatch');
    }
    return $data;
}

/**
 * Deterministic comparator for keyset pagination rows.
 * Each row must expose _sort_ts (string 'Y-m-d H:i:s'), _source_rank (int), _row_id (string|int).
 * Direction: 'desc' (latest first) or 'asc' (oldest / first acquisition first).
 */
function evyCampaignCompareSortKeys(array $a, array $b, string $direction = 'desc'): int
{
    $tsA = (string) ($a['_sort_ts'] ?? '');
    $tsB = (string) ($b['_sort_ts'] ?? '');
    $cmpTs = $direction === 'asc' ? ($tsA <=> $tsB) : ($tsB <=> $tsA);
    if ($cmpTs !== 0) {
        return $cmpTs;
    }
    $srA = (int) ($a['_source_rank'] ?? 0);
    $srB = (int) ($b['_source_rank'] ?? 0);
    if ($srA !== $srB) {
        return $srA <=> $srB;
    }
    $idA = (string) ($a['_row_id'] ?? '');
    $idB = (string) ($b['_row_id'] ?? '');
    if (ctype_digit($idA) && ctype_digit($idB)) {
        $nA = (int) $idA;
        $nB = (int) $idB;
        return $direction === 'asc' ? ($nA <=> $nB) : ($nB <=> $nA);
    }
    return $direction === 'asc' ? ($idA <=> $idB) : ($idB <=> $idA);
}

/**
 * Slice a deterministically sorted list using keyset cursor (after last seen tuple).
 *
 * @return array{rows: array, has_more: bool, next_cursor: ?string}
 */
function evyCampaignPaginateSortedRows(
    array $sortedRows,
    int $limit,
    ?array $cursorState,
    string $direction,
    string $secret,
    string $operatorId,
    string $action,
    string $filtersHash,
    string $asOfBrt,
    ?int $nowEpoch = null
): array {
    $filtered = $sortedRows;
    if ($cursorState !== null) {
        $anchor = [
            '_sort_ts' => (string) ($cursorState['ts'] ?? ''),
            '_source_rank' => (int) ($cursorState['sr'] ?? 0),
            '_row_id' => (string) ($cursorState['id'] ?? ''),
        ];
        $filtered = array_values(array_filter(
            $sortedRows,
            static fn (array $row): bool => evyCampaignCompareSortKeys($row, $anchor, $direction) > 0
        ));
    }

    $hasMore = count($filtered) > $limit;
    $pageRows = array_slice($filtered, 0, $limit);
    $nextCursor = null;
    if ($hasMore && $pageRows !== []) {
        $last = $pageRows[count($pageRows) - 1];
        $nextCursor = evyCampaignEncodeCursor([
            'v' => 1,
            'op' => $operatorId,
            'act' => $action,
            'fh' => $filtersHash,
            'as_of' => $asOfBrt,
            'ts' => (string) ($last['_sort_ts'] ?? ''),
            'sr' => (int) ($last['_source_rank'] ?? 0),
            'id' => (string) ($last['_row_id'] ?? ''),
            'exp' => ($nowEpoch ?? time()) + EVY_CURSOR_TTL_SECONDS,
        ], $secret);
    }

    return [
        'rows' => $pageRows,
        'has_more' => $hasMore,
        'next_cursor' => $nextCursor,
    ];
}
