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
        $request = 'please|can|could|would|will|do|does|is|are|what|which|where|when|how|i|my|show|find|suggest|recommend|mayroon|meron|may|naa|aduna|unsa|asa|diin|pila|magkano|ano';

        return preg_replace('/^\s*'.self::GREETING.'(?:\s*[,!.]\s+(?=\S)|\s+(?=(?:'.$request.')\b))/iu', '', $question) ?? $question;
    }

    /** @return array{query: string, category: string, use_case: string, host: string}|null */
    public function shoppingRequest(string $question): ?array
    {
        $query = app(ChatbotLanguage::class)->canonical($this->withoutGreeting($question));
        if (! preg_match('/^(?:please\s+)?(?:(?:can|could|would)(?: you)?\s+|what would you\s+)?(?:find me|help me (?:find|pick|choose|decide on)|i(?: am|\x27m|\x{2019}m) looking for|i need|i want|recommend|suggest|any (?:suggestions|recommendations) for|naghahanap (?:po )?ako ng|nangita ko (?:og|ug)|nagapangita ako sang)\s+(?:(?:a|an|some|me)\s+)?(.+)$/iu', $query, $match)) {
            return null;
        }
        $query = app(ChatbotPriceIntent::class)->resolve($match[1])['query'];
        $query = preg_replace('/\s+for me[.!?]*$/iu', '', $query) ?? $query;
        $use = '';
        $host = '';
        if (preg_match('/^(.+?)\s+for\s+([\p{L}\p{N}][\p{L}\p{N} .,\/-]{1,90})[.!?]*$/iu', $query, $parts)
            && ($scope = app(CatalogSearchIntent::class)->resolveStandalone(trim($parts[1]))) !== null) {
            $detail = trim($parts[2], ' .?!');
            $dependentProduct = $scope['category'] === 'RAM' || preg_match('/\b(?:adapter|cartridge|toner|charger|ink refill)\b/iu', $parts[1]);
            if ($dependentProduct) {
                $host = preg_replace('/^(?:my|the|an?)\s+/iu', '', $detail) ?? $detail;
            } elseif (! preg_match('/^(?:me|someone|us|my (?:son|daughter|friend)|a gift)$/iu', $detail)) {
                $use = $detail;
            }
            $query = $parts[1];
        }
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

        return ['query' => $query, 'category' => $family, 'use_case' => $use, 'host' => $host];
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
        $priceIntent = app(ChatbotPriceIntent::class);
        $question = $priceIntent->normalizeAmountTypos($question, allowBare: in_array('budget', $constraints['shopping_pending'] ?? [], true));
        if ($question === 'any price' || $question === 'any brand') {
            $updates = $question === 'any price' ? ['budget' => 'clear'] : ['brand' => 'clear', 'excluded_brands' => 'clear'];

            return ['budget' => '', 'use_case' => '', 'updates' => $updates];
        }
        $question = preg_replace('/^(?:actually|make it|what about)\s*,?\s+/u', '', $question) ?? $question;
        $question = preg_replace('/(\d(?:\s*k)?(?:\s+pesos?)?)\s+only$/u', '$1', $question) ?? $question;
        $updates = [];
        $budgetPrefix = '/^(?:(?:my|the|ang)\s+)?budget(?:\s+(?:is|of|ay)|\s*:)(?=\s*\S)\s*/u';
        if (preg_match($budgetPrefix, $question)) {
            $question = preg_replace($budgetPrefix, '', $question) ?? $question;
            $updates['budget'] = 'set';
        }
        $use = '';
        $category = $constraints['category_key'] ?? '';
        if (in_array('use_case', $constraints['shopping_pending'] ?? [], true) || in_array($category, ['laptop', 'desktop', 'computer'], true)) {
            $question = preg_replace_callback('/(?:^|\s*[,;]\s*|\s+(?:and\s+)?)(?:(?:mostly|mainly)\s+)?(?:for\s+|pang[ -]?)?('.self::USE_CASE.')$/iu', function (array $match) use (&$use): string {
                $use = mb_strtolower($match[1]);

                return '';
            }, $question) ?? $question;
        }
        if ($category === 'monitor' && preg_match('/^(?:for my|sa (?:akon|akong|aking))\s+(?:pc|desktop|computer)$/iu', $question)) {
            $question = '';
            $use = 'desktop use';
        }
        $question = trim($question, ' ,;');
        if (preg_match('/^(?:php\s*|\x{20b1}\s*)?(?:\d{1,3}(?:,\d{3})+|\d{3,}|\d+\s*k)(?:\.\d{1,2})?$/iu', $question)) {
            $question = 'up to '.$question;
        }
        $price = $priceIntent->resolve($question);
        if ($question !== '' && ($price['query'] !== '' || (! $price['has_maximum'] && ! $price['has_minimum']))) {
            return null;
        }

        return $question === '' && $use === '' ? null : ['budget' => $question, 'use_case' => $use, 'updates' => $updates];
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
