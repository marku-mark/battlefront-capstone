<?php

namespace App\Services\Chatbot;

use Illuminate\Container\Attributes\Scoped;

#[Scoped]
class ChatbotFailureTrace
{
    public string $scope = 'unknown';

    public string $path = 'legacy';

    public bool $publicScopeConfirmed = false;

    public ?string $reviewReason = null;

    public ?string $draftReason = null;

    public ?string $typedClaimFailure = null;

    public ?string $languageHint = null;

    public bool $replyPromptEligible = false;

    /** @var array{outcome: string, language: string|null, duration_ms: int|null}|null */
    public ?array $languageHintObservation = null;

    /** @var array<string, mixed>|null */
    public ?array $dialogueFeatures = null;

    /** @var array{operation: string, topic: string|null}|null */
    public ?array $dialogueHint = null;

    /** @var list<array<string, mixed>> */
    public array $retrieval = [];

    /** @var list<array{source: string, filters: list<string>, branch: string, result_count: int, reason: string}> */
    public array $branchSearches = [];

    /** @var array<string, mixed>|null */
    public ?array $understanding = null;

    /** @var list<array{role: string, model: string, input_tokens: int, output_tokens: int, thought_tokens: int, output_limit: int|null, limit_reached: bool}> */
    public array $providerResponses = [];

    /** @var list<array{stage: string, status: string, duration_ms: int}> */
    public array $stages = [];

    /** @var list<array{provider: string, reason: string, http_status: int|null}> */
    public array $retrievalFailures = [];

    /** @var array{reason: string, stage: string}|null */
    public ?array $event = null;

    public function reset(): void
    {
        $this->scope = 'unknown';
        $this->path = 'legacy';
        $this->publicScopeConfirmed = false;
        $this->event = null;
        $this->reviewReason = null;
        $this->draftReason = null;
        $this->typedClaimFailure = null;
        $this->languageHint = null;
        $this->replyPromptEligible = false;
        $this->languageHintObservation = null;
        $this->dialogueFeatures = null;
        $this->dialogueHint = null;
        $this->retrieval = [];
        $this->branchSearches = [];
        $this->understanding = null;
        $this->providerResponses = [];
        $this->stages = [];
        $this->retrievalFailures = [];
    }

    public function recordBranchSearch(?BranchStockSearch $request, string $reason, int $count): void
    {
        if (count($this->branchSearches) >= 2) {
            return;
        }

        $fields = $request->filters ?? [];
        $filters = [];
        foreach (['brand', 'capacity', 'excluded_brands', 'minimum', 'maximum', 'sort'] as $field) {
            if (isset($fields[$field]) && $fields[$field] !== '' && $fields[$field] !== []) {
                $filters[] = $field;
            }
        }
        if ($request?->scope !== null) {
            $filters[] = 'product_scope';
        }
        if ($request?->productIds !== null) {
            $filters[] = 'product_ids';
        }

        $this->branchSearches[] = [
            'source' => $this->understanding === null ? 'local' : 'model',
            'filters' => $filters,
            'branch' => $request->location['outcome'] ?? 'unresolved',
            'result_count' => $count,
            'reason' => $reason,
        ];
    }

    public function record(string $reason, string $stage): void
    {
        if (! in_array($reason, ['understanding_failed', 'understanding_invalid_output', 'budget_exhausted', 'timeout', 'provider_unavailable',
            'rate_limited', 'quota_exhausted', 'authentication_failed', 'connection_failed', 'provider_overloaded',
            'empty_response', 'validation_failed', 'no_match', 'clarification', 'application_error'], true)
            || ! in_array($stage, ['scope', 'retrieval', 'generation', 'validation', 'application'], true)) {
            return;
        }
        $this->event = ['reason' => $reason, 'stage' => $stage];
    }
}
