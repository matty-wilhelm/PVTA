<?php
/**
 * Lot 26 stop: next PVTA departures for the two stops at Computer Science / Green Lot 26, UMass Amherst.
 *
 * GET api.php  ->  {"generated": <epoch s>, "stops": [{stopId, name, side, departures:[...], error}]}
 *
 * Data comes from PVTA's Avail InfoPoint JSON API (the backend of bustracker.pvta.com).
 * Every visitor shares one file cache, so however many people have the page open,
 * PVTA sees at most one departures request per stop every DEPARTURE_TTL seconds.
 * The script takes no input from visitors.
 */

declare(strict_types=1);

define('PVTA_BASE', getenv('MORRILL_STOP_PVTA_BASE') ?: 'https://bustracker.pvta.com/InfoPoint/rest');  // env only for local testing
const USER_AGENT    = 'lot26-stop/1.0 (+https://mattywilhelm.com/lot26-stop/)';
const DEPARTURE_TTL = 20;        // seconds to reuse a stop's departures
const ROUTES_TTL    = 6 * 3600;  // seconds to reuse the route list (names, colours)
const STALE_OK      = 300;       // if PVTA fails, keep serving cached data up to this old

// The two stops on the board: [stop id, name, side]
const STOPS = [
    [49, 'Computer Science / Green Lot 26', 'Lot 26 side · toward Mullins Center'],
    [50, 'Computer Science',               'Computer Science side · toward Orchard Hill'],
];

$CACHE_DIR = __DIR__ . '/cache';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

/** Make the cache folder and keep it unreadable from the web (Apache honours .htaccess). */
function ensure_cache_dir(string $dir): void {
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    if (!file_exists("$dir/.htaccess")) {
        @file_put_contents("$dir/.htaccess", "Require all denied\n");
    }
}

function http_get_json(string $url) {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
            CURLOPT_USERAGENT      => USER_AGENT,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
    } else {
        $ctx  = stream_context_create(['http' => [
            'timeout' => 10,
            'header'  => "Accept: application/json\r\nUser-Agent: " . USER_AGENT . "\r\n",
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        $code = $body === false ? 0 : 200;
    }
    if ($body === false || $code !== 200) {
        throw new RuntimeException("PVTA request failed ($code)");
    }
    $data = json_decode($body, true);
    if (!is_array($data)) {
        throw new RuntimeException('PVTA returned something that is not JSON');
    }
    return $data;
}

/**
 * Fetch PVTA_BASE.$path through the file cache. An exclusive lock means simultaneous
 * visitors wait for the one request already in flight instead of each calling PVTA.
 */
function cached(string $path, int $ttl) {
    global $CACHE_DIR;
    $file = $CACHE_DIR . '/' . preg_replace('/[^A-Za-z0-9]+/', '_', $path) . '.json';
    $fh = @fopen($file, 'c+');
    if ($fh === false) {                       // no writable cache: still work, just uncached
        return http_get_json(PVTA_BASE . $path);
    }
    try {
        flock($fh, LOCK_EX);
        $age = time() - (int) @filemtime($file);
        $raw = stream_get_contents($fh);
        $hit = $raw ? json_decode($raw, true) : null;
        if (is_array($hit) && $age < $ttl) {
            return $hit;
        }
        try {
            $data = http_get_json(PVTA_BASE . $path);
        } catch (Throwable $e) {
            if (is_array($hit) && $age < STALE_OK) {
                return $hit;                   // PVTA hiccup: serve the last good copy
            }
            throw $e;
        }
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($data));
        fflush($fh);
        return $data;
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/** '/Date(1797314631069-0500)/' -> epoch seconds. The ms value is already UTC. */
function parse_ms_date($s): ?float {
    if (!is_string($s) || !preg_match('#/Date\((-?\d+)#', $s, $m)) {
        return null;
    }
    return ((int) $m[1]) / 1000.0;
}

function hex_colour($c, string $fallback): string {
    $c = preg_replace('/[^0-9A-Fa-f]/', '', (string) $c);
    return '#' . substr($c !== '' ? $c : $fallback, 0, 6);
}

function departures_for_stop(int $stopId, array $routes, float $now): array {
    $raw = cached("/StopDepartures/Get/$stopId", DEPARTURE_TTL);
    $out = [];
    foreach ($raw as $stop) {
        foreach ($stop['RouteDirections'] ?? [] as $rd) {
            $route = $routes[$rd['RouteId'] ?? -1] ?? [];
            foreach ($rd['Departures'] ?? [] as $d) {
                if (!empty($d['ADT'])) {
                    continue;                  // actual departure recorded: the bus has left
                }
                $sched = parse_ms_date($d['SDT'] ?? null);
                $est   = parse_ms_date($d['EDT'] ?? null) ?? $sched;
                if ($est === null || ($est - $now) / 60 < -1) {
                    continue;
                }
                $trip  = $d['Trip'] ?? [];
                $label = trim((string) ($d['StopStatusReportLabel'] ?? ''));
                $out[] = [
                    'route'       => (string) ($route['ShortName'] ?? $route['RouteAbbreviation'] ?? $rd['RouteId']),
                    'routeName'   => (string) ($route['LongName'] ?? ''),
                    'color'       => hex_colour($route['Color'] ?? '', 'f5a623'),
                    'textColor'   => hex_colour($route['TextColor'] ?? '', '000000'),
                    'direction'   => (string) ($rd['Direction'] ?? ''),
                    'destination' => (string) ($trip['InternetServiceDesc'] ?? $trip['InternalSignDesc'] ?? ''),
                    'scheduled'   => $sched,
                    'estimated'   => $est,
                    'status'      => $label,
                    // PVTA often labels a live prediction 'Scheduled', so EDT != SDT also counts as live
                    'live'        => !in_array(strtolower($label), ['', 'scheduled'], true)
                                     || ($sched !== null && abs($est - $sched) >= 1),
                ];
            }
        }
    }
    usort($out, fn($a, $b) => $a['estimated'] <=> $b['estimated']);
    return $out;
}

ensure_cache_dir($CACHE_DIR);
$now = microtime(true);

$routes = [];
try {
    foreach (cached('/Routes/GetVisibleRoutes', ROUTES_TTL) as $r) {
        $routes[$r['RouteId']] = $r;
    }
} catch (Throwable $e) {
    // without route names the badges fall back to route IDs; departures still work
}

$result = ['generated' => $now, 'stops' => []];
foreach (STOPS as [$id, $name, $side]) {
    $entry = ['stopId' => $id, 'name' => $name, 'side' => $side, 'departures' => [], 'error' => null];
    try {
        $entry['departures'] = departures_for_stop($id, $routes, $now);
    } catch (Throwable $e) {
        $entry['error'] = 'unavailable';
        error_log("lot26-stop: stop $id: " . $e->getMessage());
    }
    $result['stops'][] = $entry;
}

echo json_encode($result);
