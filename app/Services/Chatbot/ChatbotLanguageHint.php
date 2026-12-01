<?php

namespace App\Services\Chatbot;

use App\Actions\Chatbot\ClassifyChatbotInquiry;
use App\Enums\ChatbotQueryCategory;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ChatbotLanguageHint
{
    private const MARKERS = 'ang mga sa ni ini sini nito iyon ba po kamo kita ninyo ko ako mo may ara naa unsa pila magkano presyo '
        .'diin asa saan barato mura mahal manubo lang pa bay bang nga na ng ug og kag at indi dili hindi '
        .'diri dinhi dito didto dapit dampi subong karon ngayon abi bala gid gyud jud kaayo gusto pwede puwede '
        .'how much where which available cheaper please any';

    /** @param (Closure(): int)|null $monotonicTime */
    public function __construct(
        private ClassifyChatbotInquiry $boundary,
        private ChatbotLanguage $language,
        private ?Closure $monotonicTime = null,
    ) {}

    public function configured(): bool
    {
        $origin = config('ai_integration.language_hint.origin');
        $token = config('ai_integration.language_hint.token');
        $version = config('ai_integration.language_hint.model_version');

        return is_string($origin) && preg_match('~\Ahttps://[a-z0-9.-]+(?::[0-9]{1,5})?/?\z~i', $origin)
            && is_string($token) && $token !== ''
            && is_string($version) && preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', $version)
            && $this->allowedLanguages() !== [];
    }

    /** @return list<string> */
    public function allowedLanguages(): array
    {
        return array_values(array_intersect(ChatbotLanguage::LANGUAGES, config('ai_integration.language_hint.languages', [])));
    }

    /** @param array<string, mixed> $state */
    public function suggest(string $message, array $state): ?string
    {
        $mode = config('ai_integration.language_hint.mode');
        $evaluation = (bool) config('ai_integration.evaluation');
        $replay = config('ai_integration.offline') && $evaluation
            ? config('ai_integration.language_hint.replay') : null;
        $live = in_array($mode, ['observe', 'enabled'], true)
            && ! config('ai_integration.offline')
            && (! $evaluation || config('ai_integration.language_hint.live_evaluation'));
        if ((! $live && ! $evaluation)
            || ($state['active'] ?? null) === 'order'
            || isset($state['pending']['order']) || isset($state['references']['order'])
            || $this->language->isAcknowledgement($message)
            || preg_match('/\b(?:bf[\s\W_]*\d+|order|tracking|refund|return|cancel|account|password|address|payment|ignore|instructions?)\b/iu', $message)) {
            return null;
        }

        $public = [ChatbotQueryCategory::Product, ChatbotQueryCategory::Store, ChatbotQueryCategory::Faq];
        foreach ([$message, ...$this->language->clauses($message)] as $clause) {
            $classification = $this->boundary->execute($clause);
            if ($this->boundary->containsSensitiveInput($clause)
                || ! in_array($classification['category'], $public, true)
                || in_array($classification['owner'], ['unsupported', 'order'], true)
                || isset($classification['choices']['order'])) {
                return null;
            }
        }

        $allowedMarkers = array_fill_keys(explode(' ', self::MARKERS), true);
        preg_match_all('/\p{L}+/u', mb_strtolower($message), $words);
        $markers = array_values(array_filter($words[0], fn (string $word): bool => isset($allowedMarkers[$word])));
        if (count(array_unique($markers)) < 2 || count($markers) > 24) {
            return null;
        }

        if ($evaluation) {
            app(ChatbotFailureTrace::class)->languageHintObservation = [
                'outcome' => 'eligible', 'language' => null, 'duration_ms' => null,
            ];
        }
        if (is_array($replay)) {
            $hint = $replay[implode(' ', $markers)] ?? null;

            return in_array($hint, $this->allowedLanguages(), true) ? $hint : null;
        }
        if (! $live || ! $this->configured()) {
            return null;
        }

        $origin = config('ai_integration.language_hint.origin');
        $token = config('ai_integration.language_hint.token');
        $expectedVersion = config('ai_integration.language_hint.model_version');

        $now = $this->monotonicTime ?? static fn (): int => hrtime(true);
        $started = $now();
        try {
            $response = Http::acceptJson()->withToken($token)->withoutRedirecting()
                ->connectTimeout(0.1)->timeout(0.15)
                ->post(rtrim($origin, '/').'/internal/v1/language-hint', ['markers' => $markers]);
            $body = $response->successful() && strlen($response->body()) <= 512 ? $response->json() : null;
        } catch (ConnectionException) {
            $body = null;
        }

        $duration = ($now() - $started) / 1_000_000;
        $valid = $duration <= 150 && is_array($body) && count($body) === 2 && array_key_exists('language', $body)
            && ($body['language'] === null || in_array($body['language'], ChatbotLanguage::LANGUAGES, true))
            && ($body['model_version'] ?? null) === $expectedVersion;
        $language = $valid ? $body['language'] : null;
        $accepted = $language !== null && in_array($language, $this->allowedLanguages(), true);
        $observation = [
            'outcome' => ! $valid ? 'unavailable' : ($accepted ? 'accepted' : ($language === null ? 'abstained' : 'language_disabled')),
            'language' => $language,
            'duration_ms' => (int) round($duration),
        ];
        if ($evaluation) {
            app(ChatbotFailureTrace::class)->languageHintObservation = $observation;
        } else {
            Log::debug('Chatbot language hint outcome.', $observation + [
                'mode' => $mode, 'model_version' => $valid ? $body['model_version'] : null,
            ]);
        }

        return $mode === 'enabled' && $accepted ? $language : null;
    }
}
