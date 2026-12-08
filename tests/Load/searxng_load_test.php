<?php
declare(strict_types=1);

/**
 * Load test for a SearXNG instance used as web search provider.
 *
 * Sends search requests in parallel, like several HAWKI users searching at the same time, and reports
 * latency, HTTP errors, empty results and the upstream engines SearXNG reported as unresponsive.
 * Not part of the PHPUnit suites; run it manually inside the app container:
 *
 *   bin/env php tests/Load/searxng_load_test.php --url=http://hawki-searxng-test:8080/search --requests=20 --concurrency=10
 *
 * Every request is a real search that the instance forwards to its upstream engines (Google, Bing, ...)
 * from the instance's IP. Large runs can get that IP rate-limited or CAPTCHA-blocked by those engines.
 *
 * Options:
 *   --url          SearXNG search endpoint (default: SEARXNG_SEARCH_API_URL)
 *   --requests     total number of requests (default: 20)
 *   --concurrency  requests in flight at the same time (default: 10)
 *   --timeout      seconds per request, same as HAWKI's HTTP client default (default: 30)
 */

$options = getopt('', ['url:', 'requests:', 'concurrency:', 'timeout:']);
$url = $options['url'] ?? getenv('SEARXNG_SEARCH_API_URL') ?: '';
$total = max(1, (int)($options['requests'] ?? 20));
$concurrency = max(1, min($total, (int)($options['concurrency'] ?? 10)));
$timeout = max(1, (int)($options['timeout'] ?? 30));

if ($url === '') {
    fwrite(STDERR, "No SearXNG url: pass --url or set SEARXNG_SEARCH_API_URL.\n");
    exit(2);
}

// Different queries per request, so the test is not just one repeated search.
$queries = [
    'HAWKI Hildesheim', 'Wetter Berlin heute', 'Laravel release notes', 'Bundestag Sitzung aktuell',
    'Photosynthese einfach erklärt', 'EU AI Act Pflichten Hochschulen', 'Python asyncio tutorial',
    'Deutsche Bahn Streik', 'Klimawandel Studien 2026', 'DSGVO Auftragsverarbeitung',
    'Quantencomputer Grundlagen', 'Göttingen Veranstaltungen', 'Open Source Lizenzen Vergleich',
    'Mensa Speiseplan', 'Nobelpreis Physik', 'Wikipedia Hildesheim', 'Machine Learning Einführung',
    'Inflation Deutschland aktuell', 'Fußball Bundesliga Tabelle', 'Solarenergie Förderung',
];

$makeHandle = static function (int $index) use ($url, $queries, $timeout) {
    $query = $queries[$index % count($queries)];
    $handle = curl_init($url . '?' . http_build_query(['q' => $query, 'format' => 'json']));
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);

    return [$handle, $query];
};

printf("SearXNG load test: %d requests, %d in parallel, timeout %ds\n%s\n\n", $total, $concurrency, $timeout, $url);

$multi = curl_multi_init();
$running = [];
$results = [];
$next = 0;
$startedAt = microtime(true);

while ($next < $total || $running !== []) {
    while ($next < $total && count($running) < $concurrency) {
        [$handle, $query] = $makeHandle($next);
        curl_multi_add_handle($multi, $handle);
        $running[(int)$handle] = ['handle' => $handle, 'query' => $query, 'index' => $next];
        $next++;
    }

    curl_multi_exec($multi, $active);
    curl_multi_select($multi, 0.1);

    while ($info = curl_multi_info_read($multi)) {
        $handle = $info['handle'];
        $request = $running[(int)$handle];
        unset($running[(int)$handle]);

        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $data = json_decode((string)curl_multi_getcontent($handle), true);
        $unresponsive = [];
        foreach ((array)($data['unresponsive_engines'] ?? []) as $engine) {
            $unresponsive[] = is_array($engine) ? implode(': ', array_map('strval', $engine)) : (string)$engine;
        }

        $result = [
            'index' => $request['index'],
            'query' => $request['query'],
            'status' => $status,
            'curl_error' => $info['result'] !== CURLE_OK ? curl_error($handle) : null,
            'seconds' => (float)curl_getinfo($handle, CURLINFO_TOTAL_TIME),
            'results' => is_array($data['results'] ?? null) ? count($data['results']) : 0,
            'unresponsive' => $unresponsive,
        ];
        $results[] = $result;

        printf(
            "#%-3d %-4s %6.2fs %3d results  %-32s %s\n",
            $result['index'] + 1,
            $result['curl_error'] !== null ? 'ERR' : $result['status'],
            $result['seconds'],
            $result['results'],
            mb_strimwidth($result['query'], 0, 32),
            $result['curl_error'] ?? ($unresponsive === [] ? '' : 'unresponsive: ' . implode(', ', $unresponsive))
        );

        curl_multi_remove_handle($multi, $handle);
        curl_close($handle);
    }
}
curl_multi_close($multi);

$wallTime = microtime(true) - $startedAt;
$ok = array_filter($results, static fn(array $r) => $r['curl_error'] === null && $r['status'] === 200);
$empty = array_filter($ok, static fn(array $r) => $r['results'] === 0);
$failed = count($results) - count($ok);

$latencies = array_column($results, 'seconds');
sort($latencies);
$percentile = static fn(float $p): float => $latencies[max(0, (int)ceil($p * count($latencies)) - 1)];

$engineFailures = [];
foreach ($results as $result) {
    foreach ($result['unresponsive'] as $engine) {
        $engineFailures[$engine] = ($engineFailures[$engine] ?? 0) + 1;
    }
}
arsort($engineFailures);

echo "\n--- Summary ---\n";
printf("Wall time:        %.2fs (%.1f requests/s)\n", $wallTime, count($results) / max($wallTime, 0.001));
printf("HTTP 200:         %d / %d\n", count($ok), count($results));
printf("Failed:           %d (HTTP error, timeout or connection error)\n", $failed);
printf("Empty results:    %d (HTTP 200 but 0 results; HAWKI does not fall back in this case)\n", count($empty));
printf("Latency:          min %.2fs | p50 %.2fs | p95 %.2fs | max %.2fs\n", $latencies[0], $percentile(0.5), $percentile(0.95), end($latencies));
echo "Unresponsive engines (requests affected):\n";
if ($engineFailures === []) {
    echo "  none\n";
}
foreach ($engineFailures as $engine => $count) {
    printf("  %3d  %s\n", $count, $engine);
}

exit($failed > 0 ? 1 : 0);
