<?php

namespace App\Services\Chatbot;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use JsonException;

class ChatbotConversationToken
{
    public const MAX_LENGTH = 16384;

    public function __construct(private ChatbotMemory $memory) {}

    /** @param array<string, mixed> $state */
    public function encode(array $state, string $subject, bool $persist = true): string
    {
        unset($state['last_question']);
        $durableState = $state;
        unset($durableState['greeting_variant']);
        if ($persist && $this->memory->enabled($subject) && $this->memory->canPersist($durableState)) {
            try {
                $reference = $this->memory->save($durableState, $subject);

                return Crypt::encryptString(json_encode([
                    'version' => 2,
                    'subject' => hash('sha256', $subject),
                    'expires_at' => now()->addMinutes(15)->timestamp,
                    'state' => $reference ?? [],
                    'greeting_variant' => $state['greeting_variant'] ?? null,
                ], JSON_THROW_ON_ERROR));
            } catch (QueryException) {
                Log::warning('Chatbot memory unavailable', ['operation' => 'write']);
            }
        }
        unset($state['_memory']);

        $envelope = [
            'version' => config('ai_integration.dialogue_repair') ? 4 : 1,
            'subject' => hash('sha256', $subject),
            'expires_at' => now()->addMinutes(15)->timestamp,
            'state' => $state,
        ];
        $token = Crypt::encryptString(json_encode($envelope, JSON_THROW_ON_ERROR));
        if (strlen($token) <= self::MAX_LENGTH) {
            return $token;
        }

        $envelope['state'] = array_intersect_key($state, array_flip(['active', 'language', 'language_preference', 'greeting_variant']));

        return Crypt::encryptString(json_encode($envelope, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    public function decode(?string $token, string $subject): array
    {
        $payload = $this->open($token, $subject);
        if ($payload === null || ! in_array($payload['version'], [1, 2, 4], true)) {
            return [];
        }

        try {
            $state = $payload['version'] === 2
                ? $this->memory->load($payload['state'], $subject)
                : $payload['state'];
            unset($state['last_question']);
            if ($payload['version'] === 2 && $state !== [] && is_int($payload['greeting_variant'] ?? null)) {
                $state['greeting_variant'] = $payload['greeting_variant'];
            }

            return $state;
        } catch (QueryException) {
            Log::warning('Chatbot memory unavailable', ['operation' => 'read']);

            return [];
        }
    }

    public function isDurableReference(?string $token, string $subject): bool
    {
        return ($this->open($token, $subject)['version'] ?? null) === 2;
    }

    /** @param array<string, mixed> $state
     * @param  list<string>  $questions
     */
    public function encodeChoice(array $state, array $questions, string $subject): ?string
    {
        unset($state['_memory'], $state['last_question']);
        $token = Crypt::encryptString(json_encode([
            'version' => 3,
            'subject' => hash('sha256', $subject),
            'expires_at' => now()->addMinutes(15)->timestamp,
            'state' => $state,
            'questions' => array_map(fn (string $question): string => hash('sha256', trim($question)), $questions),
        ], JSON_THROW_ON_ERROR));

        return strlen($token) <= self::MAX_LENGTH ? $token : null;
    }

    /** @return array<string, mixed>|null */
    public function decodeChoice(string $token, string $question, string $subject): ?array
    {
        $payload = $this->open($token, $subject);
        if ($payload === null || $payload['version'] !== 3
            || ! is_array($payload['questions'] ?? null)
            || ! in_array(hash('sha256', trim($question)), $payload['questions'], true)) {
            return null;
        }

        return $payload['state'];
    }

    /** @return array<string, mixed>|null */
    private function open(?string $token, string $subject): ?array
    {
        if ($token === null || strlen($token) > self::MAX_LENGTH) {
            return null;
        }

        try {
            $payload = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return null;
        }

        if (! is_array($payload)
            || ! is_int($payload['version'] ?? null)
            || ! is_string($payload['subject'] ?? null)
            || ! hash_equals(hash('sha256', $subject), $payload['subject'])
            || ! is_int($payload['expires_at'] ?? null)
            || $payload['expires_at'] <= now()->timestamp
            || ! is_array($payload['state'] ?? null)) {
            return null;
        }

        return $payload;
    }
}
