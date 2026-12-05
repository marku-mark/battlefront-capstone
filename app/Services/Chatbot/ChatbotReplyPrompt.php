<?php

namespace App\Services\Chatbot;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use LengthException;
use Psr\Http\Message\ResponseInterface;

class ChatbotReplyPrompt
{
    private const MAX_RESPONSE_BYTES = 2048;

    /** @param array<string, mixed> $intent */
    public function instructions(array $intent, string $language, ChatbotProviderBudget $budget): ?string
    {
        $conversation = $intent['conversation'] ?? null;
        $action = $conversation['turn'] ?? null;
        if (! in_array($language, ['en', 'tl', 'ceb', 'hil'], true)
            || ! in_array($language, (array) config('ai_integration.reply_prompt.languages'), true)
            || ! in_array($action, ['new_search', 'refine', 'select'], true)) {
            return null;
        }

        app(ChatbotFailureTrace::class)->replyPromptEligible = true;
        if (! config('ai_integration.reply_prompt.enabled') || config('ai_integration.offline')
            || (config('ai_integration.evaluation') && ! config('ai_integration.reply_prompt.live_evaluation'))) {
            return null;
        }

        $origin = config('ai_integration.reply_prompt.origin');
        $token = config('ai_integration.reply_prompt.token');
        $revision = config('ai_integration.reply_prompt.template_revision');
        if (! is_string($origin) || ! preg_match('~\Ahttps://[a-z0-9.-]+(?::[0-9]{1,5})?/?\z~i', $origin)
            || parse_url($origin) === false || parse_url($origin, PHP_URL_PORT) === 0
            || ! is_string($token) || ! preg_match('/\A[!-~]+\z/', $token)
            || ! is_string($revision) || $revision === '') {
            return null;
        }

        $changes = $action === 'refine' ? array_filter(
            array_intersect_key($conversation['constraint_changes'] ?? [], array_flip(ChatbotIntentState::FIELDS)),
            fn (mixed $change): bool => in_array($change, ['changed', 'cleared'], true),
        ) : [];
        $replyType = match ($intent['focus'] ?? null) {
            'recommendation' => 'recommendation',
            'comparison' => 'comparison',
            default => 'catalog_fact',
        };

        $started = hrtime(true);
        try {
            $buffer = Utils::streamFor('');
            $sink = FnStream::decorate($buffer, [
                'write' => static function (string $chunk) use ($buffer): int {
                    if (strlen($chunk) > self::MAX_RESPONSE_BYTES - $buffer->tell()) {
                        throw new LengthException('Python reply prompt response exceeds its size limit.');
                    }

                    return $buffer->write($chunk);
                },
            ]);
            $request = Http::acceptJson()->withToken($token)->withoutRedirecting()
                ->connectTimeout(0.1)->timeout(0.25)->sink($sink)
                ->withOptions([
                    'on_headers' => static function (ResponseInterface $response): void {
                        $length = $response->getHeaderLine('Content-Length');
                        if (ctype_digit($length) && (int) $length > self::MAX_RESPONSE_BYTES) {
                            throw new LengthException('Python reply prompt response exceeds its size limit.');
                        }
                    },
                ]);
            $localCaBundle = config('ai_integration.reply_prompt.local_ca_bundle');
            if (app()->environment('local') && parse_url($origin, PHP_URL_HOST) === '127.0.0.1'
                && is_string($localCaBundle) && is_readable($localCaBundle)) {
                $request->withOptions(['verify' => $localCaBundle]);
            }
            $response = $request->post(rtrim($origin, '/').'/internal/v1/reply-prompt', [
                'version' => 1,
                'language' => $language,
                'reply_type' => $replyType,
                'action' => $action,
                'constraint_changes' => (object) $changes,
            ]);
            $body = $response->ok() && strlen($response->body()) <= self::MAX_RESPONSE_BYTES ? $response->json() : null;
        } catch (ConnectionException|RequestException|LengthException) {
            $body = null;
        }

        $duration = (hrtime(true) - $started) / 1_000_000;
        $instructions = $body['instructions'] ?? null;
        $valid = $duration <= 250 && is_array($body) && count($body) === 3
            && ($body['version'] ?? null) === 1 && ($body['template_revision'] ?? null) === $revision
            && is_string($instructions) && trim($instructions) !== '' && strlen($instructions) <= 1000
            && ! preg_match('/[\x00-\x1f\x7f]/', $instructions);
        $budget->recordStage('reply_prompt', $valid ? 'completed' : 'invalid_response', (int) ceil($duration));

        return $valid ? $instructions : null;
    }
}
