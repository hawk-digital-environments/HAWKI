<?php
declare(strict_types=1);

namespace Tests\Unit\Services\WebSearch\Implementations;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Load test for a real SearXNG instance used as web search provider.
 *
 * Sends search requests in parallel, like several HAWKI users searching at the same time, and reports
 * latency, HTTP errors, empty results and the upstream engines SearXNG reported as unresponsive.
 * Excluded from the default run (see phpunit.xml); run it explicitly inside the app container:
 *
 *   docker exec hawki-app vendor/bin/phpunit --group searxng-loadtest --no-coverage
 *
 * Skipped when no SearXNG url is configured (SEARXNG_SEARCH_API_URL). Optional env variables:
 *   SEARXNG_LOADTEST_REQUESTS     total number of requests (default: 20)
 *   SEARXNG_LOADTEST_CONCURRENCY  requests in flight at the same time (default: 10)
 *
 * Every request is a real search that the instance forwards to its upstream engines (Google, Bing, ...)
 * from the instance's IP. Large runs can get that IP rate-limited or CAPTCHA-blocked by those engines.
 *
 * Only failed requests (HTTP error, timeout, connection error) fail the test. Latency and empty results
 * depend on the upstream engines, so they are reported on STDERR instead of asserted.
 */
#[Group('searxng-loadtest')]
#[CoversNothing]
final class SearxngLoadTest extends TestCase
{
    /** Different queries per request, so the test is not just one repeated search. */
    private const QUERIES = [
        'HAWKI Hildesheim', 'Wetter Berlin heute', 'Laravel release notes', 'Bundestag Sitzung aktuell',
        'Photosynthese einfach erklärt', 'EU AI Act Pflichten Hochschulen', 'Python asyncio tutorial',
        'Deutsche Bahn Streik', 'Klimawandel Studien', 'DSGVO Auftragsverarbeitung',
        'Quantencomputer Grundlagen', 'Göttingen Veranstaltungen', 'Open Source Lizenzen Vergleich',
        'Mensa Speiseplan', 'Nobelpreis Physik', 'Wikipedia Hildesheim', 'Machine Learning Einführung',
        'Inflation Deutschland aktuell', 'Fußball Bundesliga Tabelle', 'Solarenergie Förderung',
    ];

    public function testSearxngHandlesParallelSearches(): void
    {
        $url = trim((string)config('web_search.services.searxng.api_url', ''));
        if ($url === '') {
            $this->markTestSkipped('No SearXNG url configured: set SEARXNG_SEARCH_API_URL.');
        }

        $total = max(1, (int)(getenv('SEARXNG_LOADTEST_REQUESTS') ?: 20));
        $concurrency = max(1, min($total, (int)(getenv('SEARXNG_LOADTEST_CONCURRENCY') ?: 10)));

        $this->report(sprintf("\nSearXNG load test: %d requests, %d in parallel\n%s\n", $total, $concurrency, $url));

        // Same request as SearxngSearch, with the HTTP client's default timeouts.
        $startedAt = microtime(true);
        $responses = Http::pool(static function (Pool $pool) use ($url, $total) {
            $requests = [];
            for ($i = 0; $i < $total; $i++) {
                $requests[] = $pool->as((string)$i)->acceptJson()->get($url, [
                    'q' => self::QUERIES[$i % count(self::QUERIES)],
                    'format' => 'json',
                ]);
            }

            return $requests;
        }, $concurrency);
        $wallTime = microtime(true) - $startedAt;

        $results = [];
        for ($i = 0; $i < $total; $i++) {
            $results[] = $this->summarize($i, $responses[(string)$i] ?? null);
        }

        $this->reportSummary($results, $wallTime);

        $failed = array_filter($results, static fn(array $r) => $r['error'] !== null);
        $this->assertSame([], array_map(
            static fn(array $r) => sprintf('#%d %s: %s', $r['index'] + 1, $r['query'], $r['error']),
            array_values($failed)
        ), 'SearXNG requests failed (HTTP error, timeout or connection error).');
    }

    /**
     * @return array{index: int, query: string, error: string|null, seconds: float|null, results: int, unresponsive: list<string>}
     */
    private function summarize(int $index, mixed $response): array
    {
        $result = [
            'index' => $index,
            'query' => self::QUERIES[$index % count(self::QUERIES)],
            'error' => null,
            'seconds' => null,
            'results' => 0,
            'unresponsive' => [],
        ];

        if (!$response instanceof Response) {
            $result['error'] = $response instanceof \Throwable ? $response->getMessage() : 'no response';
        } else {
            $result['seconds'] = $response->transferStats?->getTransferTime();
            if ($response->status() !== 200) {
                $result['error'] = 'HTTP ' . $response->status();
            } else {
                $data = $response->json();
                $result['results'] = is_array($data['results'] ?? null) ? count($data['results']) : 0;
                foreach ((array)($data['unresponsive_engines'] ?? []) as $engine) {
                    $result['unresponsive'][] = is_array($engine)
                        ? implode(': ', array_map('strval', $engine))
                        : (string)$engine;
                }
            }
        }

        $this->report(sprintf(
            "#%-3d %-4s %6s %3d results  %-32s %s\n",
            $index + 1,
            $result['error'] !== null ? 'ERR' : '200',
            $result['seconds'] !== null ? sprintf('%.2fs', $result['seconds']) : '-',
            $result['results'],
            mb_strimwidth($result['query'], 0, 32),
            $result['error'] ?? ($result['unresponsive'] === [] ? '' : 'unresponsive: ' . implode(', ', $result['unresponsive']))
        ));

        return $result;
    }

    /**
     * @param list<array{index: int, query: string, error: string|null, seconds: float|null, results: int, unresponsive: list<string>}> $results
     */
    private function reportSummary(array $results, float $wallTime): void
    {
        $ok = array_filter($results, static fn(array $r) => $r['error'] === null);
        $empty = array_filter($ok, static fn(array $r) => $r['results'] === 0);

        $latencies = array_values(array_filter(array_column($results, 'seconds'), static fn($s) => $s !== null));
        sort($latencies);
        $percentile = static fn(float $p): float => $latencies[max(0, (int)ceil($p * count($latencies)) - 1)];

        $engineFailures = [];
        foreach ($results as $result) {
            foreach ($result['unresponsive'] as $engine) {
                $engineFailures[$engine] = ($engineFailures[$engine] ?? 0) + 1;
            }
        }
        arsort($engineFailures);

        $lines = ["\n--- Summary ---"];
        $lines[] = sprintf('Wall time:        %.2fs (%.1f requests/s)', $wallTime, count($results) / max($wallTime, 0.001));
        $lines[] = sprintf('HTTP 200:         %d / %d', count($ok), count($results));
        $lines[] = sprintf('Failed:           %d (HTTP error, timeout or connection error)', count($results) - count($ok));
        $lines[] = sprintf('Empty results:    %d (HTTP 200 but 0 results; HAWKI does not fall back in this case)', count($empty));
        if ($latencies !== []) {
            $lines[] = sprintf(
                'Latency:          min %.2fs | p50 %.2fs | p95 %.2fs | max %.2fs',
                $latencies[0], $percentile(0.5), $percentile(0.95), $latencies[count($latencies) - 1]
            );
        }
        $lines[] = 'Unresponsive engines (requests affected):';
        if ($engineFailures === []) {
            $lines[] = '  none';
        }
        foreach ($engineFailures as $engine => $count) {
            $lines[] = sprintf('  %3d  %s', $count, $engine);
        }

        $this->report(implode("\n", $lines) . "\n");
    }

    /** STDERR, because phpunit.xml marks tests that print to STDOUT as risky (and fails on risky). */
    private function report(string $text): void
    {
        fwrite(STDERR, $text);
    }
}
