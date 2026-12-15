<?php
// Shared by the standings page and the admin page. Defines functions only; requesting it directly is a 404.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

const RANKINGS_API_URL   = 'https://api.ifpapinball.com/rankings/custom/430?start_pos=1&count=250&api_key=55b97a4ccf9b9c4ee2d443b2737574ab';
const RANKINGS_CACHE_TTL = 3600; // 60 minutes
const QUALIFY_EVENTS     = 5;    // events needed to qualify for finals

/**
 * IFPA custom-ranking data, from a 60-minute file cache, falling back to a stale copy when the API is down.
 * Returns ['data' => ?array, 'error' => ?string, 'from_cache' => bool, 'cache_age' => ?int].
 */
function load_rankings(): array {
    $cache_file = sys_get_temp_dir() . '/ifpa_rankings_430.json';

    // Read existing cache
    $cached_data = null;
    $cache_age   = null;
    if (file_exists($cache_file)) {
        $raw = file_get_contents($cache_file);
        $obj = $raw ? json_decode($raw, true) : null;
        if ($obj && isset($obj['timestamp'], $obj['data'])) {
            $cache_age   = time() - $obj['timestamp'];
            $cached_data = $obj['data'];
        }
    }

    if ($cached_data !== null && $cache_age <= RANKINGS_CACHE_TTL) {
        return ['data' => $cached_data, 'error' => null, 'from_cache' => true, 'cache_age' => $cache_age];
    }

    // Fetch fresh data from API
    $ch = curl_init(RANKINGS_API_URL);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json']);
    $response  = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response !== false && $http_code === 200) {
        $fresh = json_decode($response, true);
        if ($fresh !== null) {
            file_put_contents($cache_file, json_encode(['timestamp' => time(), 'data' => $fresh]));
            return ['data' => $fresh, 'error' => null, 'from_cache' => false, 'cache_age' => null];
        }
        return ['data' => null, 'error' => 'Invalid response from IFPA API.', 'from_cache' => false, 'cache_age' => null];
    }

    // API unavailable — fall back to stale cache if we have it
    if ($cached_data !== null) {
        return ['data' => $cached_data, 'error' => null, 'from_cache' => true, 'cache_age' => $cache_age];
    }
    return ['data' => null, 'error' => "Could not load rankings (HTTP $http_code).", 'from_cache' => false, 'cache_age' => null];
}

function is_qualified(array $p): bool {
    $e = $p['event_count'] ?? 0;
    return is_numeric($e) && $e >= QUALIFY_EVENTS;
}

function esc(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}
