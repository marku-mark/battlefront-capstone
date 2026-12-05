<?php

namespace App\Services\Chatbot;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

class ChatbotProviderBudget
{
    private const LATENCY_BOUNDS_MS = [250, 500, 1000, 1500, 2500, 5000, 8000, 12000, 15000, 20000, 25000];

    public const DIALOGUE_LATENCY_BOUNDS_MS = [10, 25, 50, 75, 100, 125, 150];

    private int $retryAfter = 60;

    public function retryAfter(): int
    {
        return $this->retryAfter;
    }

    private int $calls = 0;

    private int $prepaidCalls = 0;

    /** @var array{lock: string, minute: string, day: string, tokens: int}|null */
    private ?array $reviewReservation = null;

    private ?float $retrievalStarted = null;

    /** @var array<string, mixed> */
    private array $memo = [];

    /** @var list<array{lock: string, minute: string, day: string, tokens: int}> */
    private array $reservations = [];

    private ?float $started = null;

    private bool $conversationTurn = false;

    private ?Lock $lease = null;

    private int $inputTokens = 0;

    private int $outputTokens = 0;

    private int $thoughtTokens = 0;

    public function reset(): void
    {
        if ($this->conversationTurn) {
            return;
        }

        $this->releaseTurn();
        $this->calls = 0;
        $this->prepaidCalls = 0;
        $this->retrievalStarted = null;
        $this->memo = [];
        $this->inputTokens = 0;
        $this->outputTokens = 0;
        $this->thoughtTokens = 0;
        $this->started = microtime(true);
    }

    public function beginConversation(): void
    {
        $this->reset();
        $this->conversationTurn = true;
    }

    public function finishConversation(int $durationMs, string $source, string $channel = 'web'): void
    {
        $this->conversationTurn = false;
        $this->recordTurn($durationMs, $source);
        $this->releaseTurn();
        if (! config('ai_integration.evaluation')) {
            $event = app(ChatbotFailureTrace::class)->event;
            $outcome = match (true) {
                $source === 'gemini' => 'generated',
                $source === 'fallback' && ($event === null || in_array($event['reason'], ['clarification', 'no_match'], true)) => 'deterministic',
                default => 'degraded',
            };
            $bucket = $this->latencyBucket($durationMs);
            try {
                $key = $this->latencyMetricsPrefix($channel, $outcome).$bucket;
                Cache::add($key, 0, 172800);
                Cache::increment($key);
            } catch (\Throwable) {
            }
        }
    }

    public function recordUsage(int $inputTokens, int $outputTokens, int $thoughtTokens = 0): void
    {
        $this->inputTokens += max(0, $inputTokens);
        $this->outputTokens += max(0, $outputTokens);
        $this->thoughtTokens += max(0, $thoughtTokens);
        $reservation = array_shift($this->reservations);
        if ($reservation !== null && $inputTokens > 0) {
            $this->adjustReservation($reservation, $inputTokens - $reservation['tokens'], false);
        }
    }

    /** @return array{calls: int, input_tokens: int, output_tokens: int, thought_tokens: int} */
    public function usage(): array
    {
        return ['calls' => $this->calls, 'input_tokens' => $this->inputTokens, 'output_tokens' => $this->outputTokens, 'thought_tokens' => $this->thoughtTokens];
    }

    public function reserve(string $input, ?string $model = null, ?int $maxAttempts = null): bool
    {
        $this->started ??= microtime(true);
        if ($this->remainingSeconds() === 0) {
            return false;
        }
        if ($this->prepaidCalls > 0) {
            $this->releaseReviewReservation();
            $this->prepaidCalls--;
        }
        try {
            if (Cache::has($this->circuitKey().':open')) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }
        if ($this->calls >= min($maxAttempts ?? 3, max(1, min(3, (int) config('ai_integration.gemini.max_calls', 1))))
            || microtime(true) - $this->started >= (config('ai_integration.full_catalog_pipeline') ? 25 : (int) config('ai_integration.gemini.deadline_seconds', 15))) {
            return false;
        }
        if (! $this->acquireTurn()) {
            return false;
        }
        if (! $this->reserveProject($input, model: $model)) {
            $this->releaseTurn();

            return false;
        }
        $this->calls++;

        return true;
    }

    public function reserveGrounded(string $input, ?string $model = null): bool
    {
        $this->started ??= microtime(true);
        try {
            if (Cache::has($this->circuitKey().':open')) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }
        if ($this->calls + 2 > max(1, min(3, (int) config('ai_integration.gemini.max_calls', 3)))
            || $this->remainingSeconds() <= (config('ai_integration.full_catalog_pipeline') ? 5 : (int) config('ai_integration.gemini.validation_timeout_seconds', 5))
            || ! $this->acquireTurn()) {
            return false;
        }
        if (! $this->reserveProject($input, requests: 2, model: $model)) {
            $this->releaseTurn();

            return false;
        }
        $this->calls++;
        $this->prepaidCalls++;
        $this->reviewReservation = count($this->reservations) > 1 ? array_pop($this->reservations) : null;

        return true;
    }

    public function reserveRetry(string $input, int $downstreamCalls = 0, ?string $model = null): bool
    {
        if ($this->calls + $this->prepaidCalls + $downstreamCalls >= max(1, min(3, (int) config('ai_integration.gemini.max_calls', 3)))) {
            return false;
        }
        $prepaid = $this->prepaidCalls;
        $this->prepaidCalls = 0;
        try {
            return $this->reserve($input, $model);
        } finally {
            $this->prepaidCalls = $prepaid;
        }
    }

    public function recordFailedAttempt(): void
    {
        array_shift($this->reservations);
    }

    private function acquireTurn(): bool
    {
        if ($this->lease !== null) {
            return true;
        }
        try {
            $slots = max(1, min(10, (int) config('ai_integration.gemini.max_concurrent_turns', 2)));
            for ($slot = 0; $slot < $slots; $slot++) {
                $lease = Cache::lock($this->circuitKey().':slot:'.$slot, max(5, (int) config('ai_integration.gemini.deadline_seconds', 60)) + 5);
                if ($lease->get()) {
                    $this->lease = $lease;

                    return true;
                }
            }
        } catch (\Throwable) {
        }

        return false;
    }

    public function releaseTurn(): void
    {
        $this->releaseReviewReservation();
        $this->prepaidCalls = 0;
        $this->reservations = [];
        try {
            $this->lease?->release();
        } catch (\Throwable) {
        }
        $this->lease = null;
    }

    private function releaseReviewReservation(): void
    {
        if ($this->reviewReservation !== null) {
            $this->adjustReservation($this->reviewReservation, -$this->reviewReservation['tokens'], true);
            $this->reviewReservation = null;
        }
    }

    /** @param array{lock: string, minute: string, day: string, tokens: int} $reservation */
    private function adjustReservation(array $reservation, int $tokens, bool $unused): void
    {
        try {
            Cache::lock($reservation['lock'], 3)->get(function () use ($reservation, $tokens, $unused): void {
                $key = $reservation['minute'].':tokens';
                if (Cache::has($key)) {
                    Cache::put($key, max(0, (int) Cache::get($key) + $tokens), 120);
                }
                if ($unused) {
                    foreach ([$reservation['minute'], $reservation['day']] as $period) {
                        $key = $period.':requests';
                        if (Cache::has($key)) {
                            Cache::put($key, max(0, (int) Cache::get($key) - 1), $period === $reservation['day'] ? 172800 : 120);
                        }
                    }
                }
            });
        } catch (\Throwable) {
        }
    }

    public function recordFailure(): void
    {
        try {
            $key = $this->circuitKey();
            Cache::add($key.':failures', 0, 60);
            if (Cache::increment($key.':failures') >= 3) {
                Cache::put($key.':open', true, 60);
            }
        } catch (\Throwable) {
        }
    }

    public function recordSuccess(): void
    {
        try {
            Cache::forget($this->circuitKey().':failures');
        } catch (\Throwable) {
        }
    }

    private function circuitKey(): string
    {
        return 'chatbot:provider:circuit:'.hash('sha256', (string) config('ai_integration.gemini.project_budget_key', 'battlefront').'|'.config('ai_integration.gemini.model'));
    }

    public function remainingSeconds(): int
    {
        return max(0, (int) floor((config('ai_integration.full_catalog_pipeline') ? 25 : (int) config('ai_integration.gemini.deadline_seconds', 15)) - (microtime(true) - ($this->started ?? microtime(true)))));
    }

    public function retrievalTimeout(): int
    {
        if ($this->started === null) {
            return 5;
        }
        $this->retrievalStarted ??= microtime(true);

        return min($this->remainingSeconds(), max(0, (int) floor((config('ai_integration.full_catalog_pipeline') ? 6 : 5) - (microtime(true) - $this->retrievalStarted))));
    }

    public function memoize(string $key, \Closure $resolve): mixed
    {
        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $resolve();
        }

        return $this->memo[$key];
    }

    public function recordStage(string $stage, string $status, int $durationMs = 0): void
    {
        if (! in_array($stage, ['scope', 'generation', 'validation', 'qdrant', 'neo4j', 'dialogue_hint', 'reply_prompt'], true) || ! in_array($status, ['completed', 'abstained', 'failed', 'cache_hit', 'cache_miss', 'disabled', 'unsafe_query', 'empty_query', 'circuit_open', 'no_current_seeds', 'invalid_configuration', 'deadline_exceeded', 'provider_http', 'transport', 'invalid_response', 'embedding_budget', 'local_or_embedding_failure'], true)) {
            return;
        }
        $trace = app(ChatbotFailureTrace::class);
        if (count($trace->stages) < 32) {
            $trace->stages[] = ['stage' => $stage, 'status' => $status, 'duration_ms' => max(0, $durationMs)];
        }
        if (config('ai_integration.evaluation')) {
            return;
        }
        try {
            $prefix = 'chatbot:stage:'.now()->format('Ymd').':'.$stage.':';
            $metrics = [$status => 1, 'duration_ms' => max(0, $durationMs)];
            if (in_array($stage, ['dialogue_hint', 'reply_prompt'], true)) {
                $bucket = array_find(self::DIALOGUE_LATENCY_BOUNDS_MS, fn (int $bound): bool => $durationMs <= $bound);
                $metrics['latency_'.($bucket ?? 'over')] = 1;
            }
            foreach ($metrics as $metric => $value) {
                Cache::add($prefix.$metric, 0, 172800);
                Cache::increment($prefix.$metric, $value);
            }
        } catch (\Throwable) {
        }
    }

    public function recordRoleUsage(string $role, int $inputTokens, int $outputTokens, int $thoughtTokens = 0): void
    {
        if (config('ai_integration.evaluation')) {
            return;
        }
        if (! in_array($role, ['scope', 'response', 'validation'], true)) {
            return;
        }
        try {
            $prefix = 'chatbot:role:'.now()->format('Ymd').':'.$role.':';
            foreach (['responses' => 1, 'input_tokens' => max(0, $inputTokens), 'output_tokens' => max(0, $outputTokens), 'thought_tokens' => max(0, $thoughtTokens)] as $metric => $value) {
                Cache::add($prefix.$metric, 0, 172800);
                Cache::increment($prefix.$metric, $value);
            }
        } catch (\Throwable) {
        }
    }

    public function recordRoleAttempt(string $role): void
    {
        if (config('ai_integration.evaluation') || ! in_array($role, ['scope', 'response', 'validation'], true)) {
            return;
        }

        try {
            $key = 'chatbot:role:'.now()->format('Ymd').':'.$role.':attempts';
            Cache::add($key, 0, 172800);
            Cache::increment($key);
        } catch (\Throwable) {
        }
    }

    public function recordTurn(int $durationMs, string $source): void
    {
        if ($this->conversationTurn) {
            return;
        }

        if (config('ai_integration.evaluation')) {
            return;
        }
        try {
            $prefix = 'chatbot:metrics:'.now()->format('Ymd').':';
            $bucket = match (true) {
                $durationMs <= 1000 => 'le_1000',
                $durationMs <= 5000 => 'le_5000',
                $durationMs <= 15000 => 'le_15000',
                $durationMs <= 25000 => 'le_25000',
                default => 'over_25000',
            };
            foreach (['turns', $bucket, in_array($source, ['gemini', 'fallback'], true) ? $source : 'failed'] as $metric) {
                Cache::add($prefix.$metric, 0, 172800);
                Cache::increment($prefix.$metric);
            }
        } catch (\Throwable) {
        }
    }

    /** @return array{turns: int, p50_upper_ms: int|string|null, p95_upper_ms: int|string|null} */
    public function latencySummary(string $channel, string $outcome): array
    {
        $prefix = $this->latencyMetricsPrefix($channel, $outcome);
        $counts = [];
        foreach ([...self::LATENCY_BOUNDS_MS, 'over_25000'] as $bucket) {
            $counts[$bucket] = (int) Cache::get($prefix.$bucket, 0);
        }
        $turns = array_sum($counts);
        $seen = 0;
        $p50 = $p95 = null;
        foreach ($counts as $bucket => $count) {
            $seen += $count;
            if ($turns > 0 && $seen >= ceil($turns / 2)) {
                $p50 ??= $bucket;
            }
            if ($turns > 0 && $seen >= ceil($turns * 0.95)) {
                $p95 = $bucket;
                break;
            }
        }

        return ['turns' => $turns, 'p50_upper_ms' => $p50, 'p95_upper_ms' => $p95];
    }

    private function latencyBucket(int $durationMs): int|string
    {
        foreach (self::LATENCY_BOUNDS_MS as $bound) {
            if ($durationMs <= $bound) {
                return $bound;
            }
        }

        return 'over_25000';
    }

    private function latencyMetricsPrefix(string $channel, string $outcome): string
    {
        return 'chatbot:latency:'.now()->format('Ymd').':'.$channel.':'.$outcome.':';
    }

    public function reserveEmbedding(string $input): bool
    {
        if ($this->started !== null && $this->remainingSeconds() === 0) {
            return false;
        }

        return $this->reserveProject($input, true);
    }

    private function reserveProject(string $input, bool $embedding = false, int $requests = 1, ?string $model = null): bool
    {
        $this->retryAfter = 60;
        if (strlen($input) > (int) config('ai_integration.gemini.max_input_bytes', 12000)) {
            return false;
        }
        if (! config('ai_integration.'.($embedding ? 'embedding' : 'gemini').'.enforce_project_limits', false)) {
            return true;
        }
        $legacyPrefix = 'chatbot:quota:'.hash('sha256', (string) config('ai_integration.gemini.project_budget_key', 'battlefront'));
        $area = $embedding ? 'embedding' : 'gemini';
        $prefix = $legacyPrefix.':model:'.hash('sha256', $model ?? (string) config('ai_integration.'.$area.'.model'));
        try {
            return Cache::lock($legacyPrefix.':lock', 3)->get(function () use ($prefix, $legacyPrefix, $area, $embedding, $input, $requests): bool {
                $minute = $prefix.':'.now()->format('YmdHi');
                $day = $prefix.':'.now()->setTimezone('America/Los_Angeles')->format('Ymd');
                $legacyDay = $legacyPrefix.':'.now()->setTimezone('America/Los_Angeles')->format('Ymd');
                $legacyMinute = $legacyPrefix.':'.now()->format('YmdHi');
                Cache::add($day.':requests', (int) Cache::get($legacyDay.':requests', 0), 172800);
                Cache::add($minute.':requests', (int) Cache::get($legacyMinute.':requests', 0), 120);
                Cache::add($minute.':tokens', (int) Cache::get($legacyMinute.':tokens', 0), 120);
                $usedRequests = (int) Cache::get($minute.':requests', 0);
                $daily = (int) Cache::get($day.':requests', 0);
                $tokens = (int) Cache::get($minute.':tokens', 0);
                $reservation = $embedding ? strlen($input) + 512 : strlen($input) + 2048;
                $reservation *= $requests;
                if ($daily + $requests > (int) config('ai_integration.'.$area.'.requests_per_day')) {
                    $pacific = now()->setTimezone('America/Los_Angeles');
                    $this->retryAfter = max(60, (int) ceil($pacific->diffInSeconds($pacific->copy()->addDay()->startOfDay())) + 5);

                    return false;
                }
                if ($usedRequests + $requests > (int) config('ai_integration.'.$area.'.requests_per_minute')
                    || $tokens + $reservation > (int) config('ai_integration.'.$area.'.tokens_per_minute')) {
                    return false;
                }
                Cache::put($minute.':requests', $usedRequests + $requests, 120);
                Cache::put($minute.':tokens', $tokens + $reservation, 120);
                Cache::put($day.':requests', $daily + $requests, 172800);
                if (! $embedding) {
                    for ($index = 0; $index < $requests; $index++) {
                        $this->reservations[] = ['lock' => $legacyPrefix.':lock', 'minute' => $minute, 'day' => $day, 'tokens' => intdiv($reservation, $requests)];
                    }
                }

                return true;
            }) === true;
        } catch (\Throwable) {
            return false;
        }
    }
}
