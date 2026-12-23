<?php
declare(strict_types=1);

namespace Tests\Unit\Services\Ai\Providers\Adapters\Implementations;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Reproduces the token-budget behaviour of the GWDG models against the live GWDG API
 * (see GWDG_TOKEN_STALL.md at the repository root for the experiments and their results).
 *
 * GWDG serves several models as reasoning models: they think before they answer, and the
 * reasoning tokens count against `max_tokens`. With the 4096 fallback budget such a model
 * spends the whole budget on thinking and returns an empty answer.
 *
 * Excluded from the default run (see phpunit.xml); run it explicitly inside the app container:
 *
 *   docker exec hawki-app vendor/bin/phpunit --group gwdg-live --no-coverage
 *
 * Skipped when no API key is configured (GWDG_API_KEY). Every request is a real generation
 * on GWDG's hardware and counts towards the API's rate limit, so the full group takes several
 * minutes. Optional env variables:
 *   GWDG_LIVE_MODELS       comma-separated model ids to restrict the per-model tests to
 *   GWDG_LIVE_CONCURRENCY  requests in flight at the same time (default: 4)
 *
 * Only request failures fail the test. Token counts and latencies depend on the models, so
 * they are reported on STDERR instead of asserted, with one exception: the two tests that
 * reproduce the original problem (GLM 5.3 Flash cut off at 4096, complete with its budget).
 */
#[Group('gwdg-live')]
#[CoversNothing]
final class GwdgMaxTokensLiveTest extends TestCase
{
    private const string DEFAULT_URL = 'https://chat-ai.academiccloud.de/v1';

    /** Budget HAWKI sends to a sampling-capable model that has none configured. */
    private const int FALLBACK_BUDGET = 4096;

    /** The model the original report was about: it reasons for thousands of tokens on any prompt. */
    private const string STALLING_MODEL = 'glm-5.3-flash';

    /** An everyday question with a long answer; nothing hard, so the token counts are a lower bound. */
    private const string ESSAY_PROMPT = 'Ich schreibe eine Hausarbeit über die Ursachen des Dreißigjährigen Krieges. Erkläre mir die wichtigsten Ursachen strukturiert in etwa 500 Wörtern und nenne am Ende drei Leitfragen für die Einleitung.';

    /** Far above any context window, so GWDG answers with the served context length instead of generating. */
    private const int CONTEXT_PROBE_BUDGET = 100_000_000;

    private const int TIMEOUT_SECONDS = 1800;

    public function testItCutsGlmOffAtTheFallbackBudget(): void
    {
        $result = $this->complete(self::STALLING_MODEL, self::FALLBACK_BUDGET);

        $this->reportTable([$result]);
        $this->report("\n");

        static::assertNull($result['error'], self::STALLING_MODEL . ' did not answer: ' . (string)$result['error']);
        static::assertSame('length', $result['finish'], 'Expected the budget to be used up before the answer started.');
        static::assertSame(0, $result['contentChars'], 'Expected an empty answer because the whole budget went into reasoning.');
        static::assertSame(self::FALLBACK_BUDGET, $result['completionTokens'], 'Expected the generation to stop exactly at the budget.');
    }

    public function testItCompletesGlmWithinItsConfiguredBudget(): void
    {
        $budget = $this->budgetOf($this->modelConfig(self::STALLING_MODEL));

        $result = $this->complete(self::STALLING_MODEL, $budget);

        $this->reportTable([$result]);
        $this->report("\n");

        static::assertNull($result['error'], self::STALLING_MODEL . ' did not answer: ' . (string)$result['error']);
        static::assertSame('stop', $result['finish'], 'Expected a complete answer within the configured budget.');
        static::assertGreaterThan(0, $result['contentChars'], 'Expected an answer, not only reasoning.');
    }

    /**
     * Every configured GWDG model must answer an everyday question completely within its
     * configured budget. Reports the share of the budget each model spends on reasoning.
     */
    public function testItCompletesAnEverydayPromptWithinTheConfiguredBudgetOnEveryModel(): void
    {
        $models = $this->selectedModels();

        $results = $this->runInPool($models, fn (string $id, array $config): array => $this->body($id, $this->budgetOf($config)));

        $this->reportTable($results);
        $this->report("\n");

        static::assertSame([], $this->incomplete($results), 'Models that did not answer completely within their configured budget.');
    }

    /**
     * GWDG rejects a budget at or above the context length it serves a model with, so every
     * configured budget has to stay below it. The served length is read from that rejection.
     */
    public function testItServesEnoughContextForEveryConfiguredBudget(): void
    {
        $models = $this->selectedModels();

        $responses = $this->sendInPool($models, fn (string $id, array $config): array => $this->body($id, self::CONTEXT_PROBE_BUDGET));

        $tooLarge = [];
        $this->report("\n--- Served context per model ---\n");
        foreach ($responses as $id => $response) {
            $message = $response instanceof Response ? (string)$response->json('error.message') : 'no response';
            $servedContext = preg_match('/max_model_len=(\d+)/', $message, $matches) === 1 ? (int)$matches[1] : null;
            $budget = $this->budgetOf($models[$id]);

            $this->report(sprintf(
                "%-32s budget=%-8d served context=%s\n",
                $id,
                $budget,
                $servedContext === null ? 'unknown' : number_format((float)$servedContext, 0, ',', '.')
            ));

            if ($servedContext === null) {
                $tooLarge[] = sprintf('%s: no served context length in the rejection: %s', $id, $message);
            } elseif ($budget >= $servedContext) {
                $tooLarge[] = sprintf('%s: budget %d is not below the served context of %d tokens', $id, $budget, $servedContext);
            }
        }
        $this->report("\n");

        static::assertSame([], $tooLarge, 'Configured budgets that GWDG would reject.');
    }

    /**
     * Reports which models stop reasoning when asked to. Reported only, because the switch
     * is a chat-template feature: models without one ignore it.
     */
    public function testItReportsWhichModelsStopReasoningWhenAskedTo(): void
    {
        $models = $this->selectedModels();

        $results = $this->runInPool(
            $models,
            fn (string $id, array $config): array => $this->body(
                $id,
                $this->budgetOf($config),
                ['chat_template_kwargs' => ['enable_thinking' => false]]
            )
        );

        $this->reportTable($results);
        $this->report("\n");

        $failed = [];
        foreach ($results as $result) {
            if ($result['error'] !== null) {
                $failed[] = sprintf('%s: %s', $result['model'], $result['error']);
            }
        }

        static::assertSame([], $failed, 'Requests that GWDG did not answer.');
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * The active models of the GWDG model list, by model id, restricted to GWDG_LIVE_MODELS if set.
     *
     * @return array<string, array<string, mixed>>
     */
    private function selectedModels(): array
    {
        $provider = config('model_providers.providers.gwdg');
        static::assertIsArray($provider, 'The gwdg provider is not configured.');

        $only = array_filter(array_map('trim', explode(',', (string)getenv('GWDG_LIVE_MODELS'))));

        $models = [];
        foreach ($provider['models'] ?? [] as $config) {
            if (!is_array($config) || ($config['active'] ?? true) !== true) {
                continue;
            }
            if ($only !== [] && !in_array((string)$config['id'], $only, true)) {
                continue;
            }

            $models[(string)$config['id']] = $config;
        }

        static::assertNotSame([], $models, 'No GWDG models selected; check GWDG_LIVE_MODELS.');

        return $models;
    }

    /** @return array<string, mixed> */
    private function modelConfig(string $modelId): array
    {
        return $this->selectedModels()[$modelId] ?? [];
    }

    /**
     * The budget HAWKI stores for the model, read the way the config sync reads it.
     * Required of every model: without one the agent falls back to 4096.
     *
     * @param array<string, mixed> $config
     */
    private function budgetOf(array $config): int
    {
        $budget = ($config['default_params'] ?? [])['max_tokens'] ?? null;
        static::assertTrue(
            is_numeric($budget) && (int)$budget > 0,
            'The model list must configure a positive default_params.max_tokens for this model.'
        );

        return (int)$budget;
    }

    /**
     * The request HAWKI's agent sends for the model: its temperature and top_p defaults and
     * the given budget, non-streaming like the builder guide and the title generator.
     *
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function body(string $modelId, int $budget, array $extra = []): array
    {
        $params = $this->modelConfig($modelId)['default_params'] ?? [];

        $body = ['model' => $modelId, 'messages' => [['role' => 'user', 'content' => self::ESSAY_PROMPT]], 'max_tokens' => $budget];
        foreach (['temp' => 'temperature', 'top_p' => 'top_p'] as $configured => $sent) {
            if (isset($params[$configured]) && is_numeric($params[$configured])) {
                $body[$sent] = (float)$params[$configured];
            }
        }

        return $extra + $body;
    }

    /**
     * @return array{model: string, budget: int, finish: string|null, reasoningTokens: int|null, completionTokens: int|null, contentChars: int, seconds: float|null, error: string|null}
     */
    private function complete(string $modelId, int $budget): array
    {
        $startedAt = microtime(true);
        $response = null;
        $error = null;

        try {
            $response = $this->client()->post($this->url() . '/chat/completions', $this->body($modelId, $budget));
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }

        $result = $this->summarize($response);
        $result['seconds'] ??= round(microtime(true) - $startedAt, 1);
        $result['error'] = $error ?? $result['error'];

        return ['model' => $modelId, 'budget' => $budget] + $result;
    }

    /**
     * Sends one request per model, several at a time, and summarizes each response with the
     * model's configured budget.
     *
     * @param array<string, array<string, mixed>>                       $models
     * @param callable(string, array<string, mixed>): array<string, mixed> $body
     * @return list<array<string, mixed>>
     */
    private function runInPool(array $models, callable $body): array
    {
        $results = [];
        foreach ($this->sendInPool($models, $body) as $id => $response) {
            $results[] = ['model' => $id, 'budget' => $this->budgetOf($models[$id])] + $this->summarize($response);
        }

        return $results;
    }

    /**
     * @param array<string, array<string, mixed>>                       $models
     * @param callable(string, array<string, mixed>): array<string, mixed> $body
     * @return array<string, Response|\Throwable>
     */
    private function sendInPool(array $models, callable $body): array
    {
        $key = $this->apiKey();
        $url = $this->url();
        $concurrency = max(1, (int)(getenv('GWDG_LIVE_CONCURRENCY') ?: 4));

        return Http::pool(static function (Pool $pool) use ($models, $body, $key, $url): array {
            $requests = [];
            foreach ($models as $id => $config) {
                $requests[$id] = $pool->as($id)
                    ->timeout(self::TIMEOUT_SECONDS)
                    ->connectTimeout(60)
                    ->withToken($key)
                    ->acceptJson()
                    ->post($url . '/chat/completions', $body($id, $config));
            }

            return $requests;
        }, $concurrency);
    }

    /**
     * @return array{finish: string|null, reasoningTokens: int|null, completionTokens: int|null, contentChars: int, seconds: float|null, error: string|null}
     */
    private function summarize(mixed $response): array
    {
        if (!$response instanceof Response) {
            return [
                'finish' => null,
                'reasoningTokens' => null,
                'completionTokens' => null,
                'contentChars' => 0,
                'seconds' => null,
                'error' => $response instanceof \Throwable ? $response->getMessage() : 'no response',
            ];
        }

        $status = $response->status();
        $content = $response->json('choices.0.message.content');

        return [
            'finish' => $response->json('choices.0.finish_reason'),
            'reasoningTokens' => $response->json('usage.completion_tokens_details.reasoning_tokens'),
            'completionTokens' => $response->json('usage.completion_tokens'),
            'contentChars' => is_string($content) ? mb_strlen($content) : 0,
            'seconds' => $response->transferStats?->getTransferTime(),
            'error' => $status === 200 ? null : sprintf('HTTP %d: %s', $status, (string)$response->json('error.message')),
        ];
    }

    /**
     * Models that did not come back with a complete answer.
     *
     * @param list<array<string, mixed>> $results
     * @return list<string>
     */
    private function incomplete(array $results): array
    {
        $incomplete = [];
        foreach ($results as $result) {
            if ($result['error'] !== null || $result['finish'] !== 'stop' || $result['contentChars'] === 0) {
                $incomplete[] = sprintf(
                    '%s: %s',
                    $result['model'],
                    $result['error'] ?? sprintf('finish_reason=%s, %d content characters', (string)$result['finish'], $result['contentChars'])
                );
            }
        }

        return $incomplete;
    }

    /** @param list<array<string, mixed>> $rows */
    private function reportTable(array $rows): void
    {
        $this->report(sprintf("\n%-32s %-8s %-7s %10s %11s %8s %7s\n", 'model', 'budget', 'finish', 'reasoning', 'completion', 'chars', 'secs'));
        foreach ($rows as $row) {
            $this->report(sprintf(
                "%-32s %-8s %-7s %10s %11s %8s %7s%s\n",
                $row['model'],
                $row['budget'],
                $row['finish'] ?? '-',
                $row['reasoningTokens'] ?? '-',
                $row['completionTokens'] ?? '-',
                $row['contentChars'],
                $row['seconds'] === null ? '-' : number_format((float)$row['seconds'], 1, '.', ''),
                $row['error'] === null ? '' : '  ERROR: ' . $row['error']
            ));
        }
    }

    /** STDERR, because phpunit.xml marks tests that print to STDOUT as risky (and fails on risky). */
    private function report(string $text): void
    {
        fwrite(STDERR, $text);
    }

    private function apiKey(): string
    {
        $key = trim((string)config('model_providers.providers.gwdg.api_key', ''));
        if ($key === '') {
            $this->markTestSkipped('No GWDG API key configured: set GWDG_API_KEY.');
        }

        return $key;
    }

    private function url(): string
    {
        return rtrim((string)(config('model_providers.providers.gwdg.api_url') ?: self::DEFAULT_URL), '/');
    }

    private function client(): PendingRequest
    {
        return Http::timeout(self::TIMEOUT_SECONDS)->connectTimeout(60)->withToken($this->apiKey())->acceptJson();
    }
}
