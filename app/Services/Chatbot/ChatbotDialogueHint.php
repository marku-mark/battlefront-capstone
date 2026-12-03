<?php

namespace App\Services\Chatbot;

use App\Actions\Chatbot\CategorizeChatbotQuery;
use App\Actions\Chatbot\ClassifyChatbotInquiry;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class ChatbotDialogueHint
{
    private const TOPICS = ['product', 'store', 'faq'];

    private const CUES = [
        'resume' => 'back resume balik bumalik padayon continue pick left balikan tuloy dayon',
        'repeat' => 'again repeat ulit muli usab liwat say explain over recap ulitin',
        'earlier' => 'earlier previous kanina ganiha kaganina kagina before',
        'reference' => 'it that this one ito iyan iyon kana kini ina ini yung katong',
        'which' => 'which aling alin unsa ano diin',
        'product' => 'product produkto catalog item',
        'store' => 'store shop branch tindahan sanga',
        'faq' => 'faq guidance policy',
    ];

    private const NEUTRAL = 'a the to on up from about go for me my we i please you can could would what was is question more once last said lets let s with where kung sa ang ng sang nga gid po ba man na lang naman ta tayo natin nato ninyo nimo niyo palihog palihug ko mo kami';

    public function __construct(
        private ClassifyChatbotInquiry $boundary,
        private CategorizeChatbotQuery $categorizer,
        private ChatbotProviderBudget $budget,
    ) {}

    /** @param array<string, mixed> $state
     * @return array{operation: string, topic: string|null}|null
     */
    public function suggest(string $message, array $state, string $language): ?array
    {
        $evaluation = (bool) config('ai_integration.evaluation');
        $offline = $evaluation && config('ai_integration.offline');
        $observe = ! $evaluation && ! config('ai_integration.offline')
            && config('ai_integration.dialogue_hint.mode') === 'observe';
        if ((! $offline && ! $observe) || $this->budget->remainingSeconds() < 1) {
            return null;
        }
        $features = $this->features($message, $state, $language);
        if ($features === null) {
            return null;
        }
        $trace = app(ChatbotFailureTrace::class);
        if ($offline) {
            $trace->dialogueFeatures = $features;
            $replay = config('ai_integration.dialogue_hint.replay_turn');
            if (! is_array($replay) || ($replay['features'] ?? null) !== $features) {
                return null;
            }
            $hint = $this->validHint($replay['hint'] ?? null, $features, config('ai_integration.dialogue_hint.replay_version'));
            $trace->dialogueHint = $hint;

            return $hint;
        }

        $origin = config('ai_integration.dialogue_hint.origin');
        $token = config('ai_integration.dialogue_hint.token');
        $version = config('ai_integration.dialogue_hint.model_version');
        if (! is_string($origin) || ! preg_match('~\Ahttps://[a-z0-9.-]+(?::[0-9]{1,5})?/?\z~i', $origin)
            || parse_url($origin) === false || parse_url($origin, PHP_URL_PORT) === 0
            || ! is_string($token) || $token === '' || ! is_string($version) || ! preg_match('/\A[a-f0-9]{64}\z/D', $version)) {
            return null;
        }

        $started = hrtime(true);
        try {
            $response = Http::acceptJson()->withToken($token)->withoutRedirecting()
                ->connectTimeout(0.1)->timeout(0.15)
                ->post(rtrim($origin, '/').'/internal/v1/dialogue-hint', $features);
            $body = $response->successful() && strlen($response->body()) <= 512 ? $response->json() : null;
        } catch (ConnectionException) {
            $body = null;
        }
        $duration = (hrtime(true) - $started) / 1_000_000;
        $hint = $duration <= 150 ? $this->validHint($body, $features, $version) : null;
        $this->budget->recordStage('dialogue_hint', $hint === null ? 'invalid_response'
            : ($hint['operation'] === 'abstain' ? 'abstained' : 'completed'), (int) ceil($duration));

        return null;
    }

    /** @param array<string, mixed> $state
     * @return array{version: int, language: string, cues: list<string>, active: string|null, suspended: list<string>, product_references: string}|null
     */
    private function features(string $message, array $state, string $language): ?array
    {
        $active = $state['active'] ?? null;
        if (! in_array($active, self::TOPICS, true) || ! empty($state['references']['order'])
            || ! empty($state['pending']) || isset($state['pending_catalog']) || isset($state['pending_clarification'])
            || isset($state['pending_section']) || isset($state['pending_compound']) || isset($state['product_clarification'])
            || $this->boundary->containsSensitiveInput($message) || $this->boundary->isPrivateSupport($message)
            || $this->categorizer->isBlocked($message) || mb_strlen($message) > 100
            || preg_match("/[^\\p{L}\\s.!?'’]/u", $message) !== 0) {
            return null;
        }

        $words = preg_split("/[\\s.!?'’]+/u", mb_strtolower($message), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $allowed = explode(' ', self::NEUTRAL.' '.implode(' ', self::CUES));
        if (count($words) < 2 || count($words) > 14 || array_diff($words, $allowed) !== []) {
            return null;
        }
        $cues = [];
        foreach (self::CUES as $cue => $vocabulary) {
            if (array_intersect($words, explode(' ', $vocabulary)) !== []) {
                $cues[] = $cue;
            }
        }
        if (array_intersect($cues, ['resume', 'repeat', 'reference', 'which']) === []) {
            return null;
        }
        $suspended = array_values(array_filter(self::TOPICS, fn (string $topic): bool => $topic !== $active
            && ($state['resumable_topics'][$topic]['expires_at'] ?? 0) > now()->timestamp));
        $references = count($state['references']['product'] ?? []);

        return ['version' => 1, 'language' => $language, 'cues' => $cues, 'active' => $active,
            'suspended' => $suspended, 'product_references' => $references > 1 ? 'many' : (string) $references];
    }

    /** @param array{cues: list<string>, active: string|null, suspended: list<string>, product_references: string} $features
     * @return array{operation: string, topic: string|null}|null
     */
    private function validHint(mixed $hint, array $features, mixed $version): ?array
    {
        if (! is_array($hint) || count($hint) !== 3 || ! array_key_exists('topic', $hint)
            || ! is_string($version) || ($hint['model_version'] ?? null) !== $version) {
            return null;
        }
        $topic = $hint['topic'];
        $operation = $hint['operation'] ?? null;
        $cues = $features['cues'];
        $active = $features['active'];
        $topics = array_values(array_intersect($cues, self::TOPICS));
        $valid = match ($operation) {
            'resume_topic' => in_array($topic, $features['suspended'], true)
                && array_intersect($cues, ['resume', 'earlier']) !== []
                && ($topics === [] || $topics === [$topic]),
            'repeat_active' => $topic === null && $active !== null && in_array('repeat', $cues, true)
                && ! in_array('resume', $cues, true) && ($topics === [] || $topics === [$active])
                && ($active !== 'product' || $features['product_references'] === '1'),
            'clarify_product' => $topic === null && $active === 'product' && $features['product_references'] === 'many'
                && array_intersect($cues, ['which', 'reference', 'repeat']) !== [] && ($topics === [] || $topics === ['product']),
            'abstain' => $topic === null,
            default => false,
        };

        return $valid ? ['operation' => $operation, 'topic' => $topic] : null;
    }
}
