<?php

namespace App\Services\Chatbot;

use App\Repositories\Catalog\CatalogSearchIntent;
use Illuminate\Support\Str;

class ChatbotReplyWording
{
    private const GREETING = '(?:hi|hello|hey|good morning|good afternoon|good evening|kumusta|kamusta|maayong buntag|maayong adlaw|maayong hapon|maayong gabii|maayong aga|maayong gab-i)(?:\s+(?:brother|bro|boss|po|sir|ma\x27am))?';

    private const USE_CASE = 'school|classes|office work|work|gaming|video editing|streaming|programming|coding|pag-aaral|eskwela|trabaho';

    public function social(string $question, string $language): ?string
    {
        $question = trim($question, " \t\r\n.!?");
        if (preg_match('/^(?:thanks(?: a lot)?|thank you(?: so much)?|salamat(?: gid| po| kaayo)?|daghang salamat|maraming salamat)$/iu', $question)) {
            return match ($language) {
                'tl' => 'Walang anuman!',
                'ceb' => 'Walay sapayan!',
                'hil' => 'Wala sing anuman!',
                default => "You're welcome.",
            };
        }
        if (! preg_match('/^'.self::GREETING.'$/iu', $question)) {
            return null;
        }

        return match ($language) {
            'tl' => 'Hello po! Paano ko kayo matutulungan?',
            'ceb' => 'Maayong adlaw! Unsa akong ikatabang nimo?',
            'hil' => 'Maayong adlaw! Ano ang mabulig ko sa imo?',
            default => 'Hi! How can I help you with Battlefront today?',
        };
    }

    public function withoutGreeting(string $question): string
    {
        return preg_replace('/^\s*'.self::GREETING.'\s*[,!.]\s+(?=\S)/iu', '', $question) ?? $question;
    }

    /** @return array{query: string, category: string, use_case: string}|null */
    public function shoppingRequest(string $question): ?array
    {
        $query = app(ChatbotLanguage::class)->canonical($this->withoutGreeting($question));
        if (! preg_match('/^(?:please\s+)?(?:(?:can|could|would) you\s+)?(?:find me|help me (?:find|pick|choose)|i(?: am|\x27m|\x{2019}m) looking for|i need|i want|recommend|suggest|naghahanap (?:po )?ako ng|nangita ko (?:og|ug)|nagapangita ako sang)\s+(?:(?:a|an|some|me)\s+)?(.+)$/iu', $query, $match)) {
            return null;
        }
        $query = app(ChatbotPriceIntent::class)->resolve($match[1])['query'];
        $use = '';
        $query = preg_replace_callback('/\s+for\s+('.self::USE_CASE.')\s*[.!?]*$/iu', function (array $match) use (&$use): string {
            $use = mb_strtolower($match[1]);

            return '';
        }, $query) ?? $query;
        $query = trim($query, ' .?!,');
        $category = app(CatalogSearchIntent::class)->resolveStandalone($query)['category'] ?? null;
        if ($category === null) {
            return null;
        }
        $family = match ($query) {
            'laptop', 'laptops', 'notebook', 'notebooks' => 'laptop',
            'desktop', 'desktops' => 'desktop',
            default => ChatbotProductRanking::FAMILIES[$category] ?? 'other',
        };

        return ['query' => $query, 'category' => $family, 'use_case' => $use];
    }

    /** @param array<string, mixed> $constraints
     * @return array{budget: string, use_case: string, updates: array<string, string>}|null
     */
    public function refinement(string $question, array $constraints): ?array
    {
        if (! in_array($constraints['intent'] ?? '', ['discovery', 'recommendation'], true)
            || ($constraints['search_query'] ?? '') === '') {
            return null;
        }
        $question = trim(Str::lower(app(ChatbotLanguage::class)->canonical($question)), " \t.!?,");
        if ($question === 'any price' || $question === 'any brand') {
            $updates = $question === 'any price' ? ['budget' => 'clear'] : ['brand' => 'clear', 'excluded_brands' => 'clear'];

            return ['budget' => '', 'use_case' => '', 'updates' => $updates];
        }
        $question = preg_replace('/^(?:actually|make it|my budget is|budget is)\s*,?\s+/u', '', $question) ?? $question;
        $use = '';
        if (in_array($constraints['category_key'] ?? '', ['laptop', 'desktop', 'computer'], true)) {
            $question = preg_replace_callback('/(?:^|\s*[,;]\s*|\s+(?:and\s+)?)(?:(?:mostly|mainly)\s+)?(?:for\s+)?('.self::USE_CASE.')$/iu', function (array $match) use (&$use): string {
                $use = mb_strtolower($match[1]);

                return '';
            }, $question) ?? $question;
        }
        $question = trim($question, ' ,;');
        if (preg_match('/^(?:php\s*|\x{20b1}\s*)?(?:\d{1,3}(?:,\d{3})+|\d{3,}|\d+\s*k)(?:\.\d{1,2})?$/iu', $question)) {
            $question = 'up to '.$question;
        }
        $price = app(ChatbotPriceIntent::class)->resolve($question);
        if ($question !== '' && ($price['query'] !== '' || (! $price['has_maximum'] && ! $price['has_minimum']))) {
            return null;
        }

        return $question === '' && $use === '' ? null : ['budget' => $question, 'use_case' => $use, 'updates' => []];
    }

    /** @param array<string, mixed> $constraints */
    public function shoppingOpening(string $question, array $constraints, string $language): ?string
    {
        $request = $this->shoppingRequest($question);
        $refinement = $this->refinement($question, $constraints);
        if ($request === null && ($refinement === null || $refinement['updates'] !== [])) {
            return null;
        }
        if (! in_array($constraints['intent'] ?? 'discovery', ['discovery', 'recommendation'], true)) {
            return null;
        }
        $family = $constraints['category_key'] ?? $request['category'] ?? 'other';
        $use = ($constraints['use_case'] ?? '') ?: ($request['use_case'] ?? '');
        $needsUse = $use === '' && in_array($family, ['laptop', 'desktop', 'computer'], true);
        $price = app(ChatbotPriceIntent::class)->resolve(app(ChatbotLanguage::class)->canonical($question));
        $needsBudget = ! isset($constraints['price']['minimum']) && ! isset($constraints['price']['maximum'])
            && ! $price['has_minimum'] && ! $price['has_maximum'];
        if (! $needsUse && ! $needsBudget) {
            return null;
        }
        $prompt = match ($language) {
            'tl' => $needsBudget && $needsUse ? 'Magkano po ang budget ninyo at saan ninyo ito pangunahing gagamitin?' : ($needsBudget ? 'Magkano po ang budget ninyo?' : 'Saan ninyo ito pangunahing gagamitin?'),
            'ceb' => $needsBudget && $needsUse ? 'Pila imong budget ug unsa nimo kini kasagarang gamiton?' : ($needsBudget ? 'Pila imong budget?' : 'Unsa nimo kini kasagarang gamiton?'),
            'hil' => $needsBudget && $needsUse ? 'Pila ang budget mo, kag sa diin mo ini masami gamiton?' : ($needsBudget ? 'Pila ang budget mo?' : 'Sa diin mo ini masami gamiton?'),
            default => $needsBudget && $needsUse ? 'What’s your budget, and what will you mainly use it for?' : ($needsBudget ? 'What’s your budget?' : 'What will you mainly use it for?'),
        };

        return $language === 'en' && $family === 'laptop' && $needsBudget && $needsUse
            ? 'Sure, I can help you find a laptop. '.$prompt
            : $prompt;
    }

    public function suitabilityNotice(string $language): string
    {
        return match ($language) {
            'tl' => 'May mga tugma sa paghahanap ninyo. Kailangan pang tingnan ang specs para masabing angkop ang mga ito sa paggagamitan ninyo.',
            'ceb' => 'Adunay mga produkto nga mohaom sa imong pagpangita. Kinahanglan pang tan-awon ang specs aron makumpirma kung angay kini sa imong gamitan.',
            'hil' => 'May mga produkto nga nagaigo sa imo ginapangita. Kinahanglan pa tan-awon ang specs para makumpirma kon bagay ini sa imo gamitan.',
            default => 'I found options that match your search. I’d need more detailed specs to confirm they’re a good fit for your intended use.',
        };
    }
}
