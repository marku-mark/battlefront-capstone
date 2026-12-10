<?php

namespace App\Services\Chatbot;

use App\Repositories\Catalog\CatalogSearchIntent;
use Illuminate\Support\Str;

class ChatbotReplyWording
{
    public const FOLLOW_UP_GREETING_COUNT = 3;

    private const GREETING = '(?<greeting>(?:hi|hello|hey)(?:\s+(?:there|again))?|how are you(?: doing)?|good (?:day|morning|afternoon|evening)|(?:kumusta|kamusta)(?:\s+(?:ka|kayo|kamo))?|magandang (?:araw|umaga|hapon|gabi)|maayong (?:buntag|adlaw|hapon|gabii|aga|gab[- ]i))(?:\s+(?:brother|bro|boss|po|sir|ma\x27am))?';

    private const USE_CASE = 'school|classes|office work|work|gaming|video editing|streaming|programming|coding|pag-aaral|eskwela|trabaho';

    public function thanks(string $question, string $language): ?string
    {
        $question = Str::squish(trim($question, " \t\r\n.!?"));
        if (preg_match('/^(?:thanks(?: a lot)?|thank you(?: so much)?|salamat(?: gid| po| kaayo)?|daghang salamat|maraming salamat)$/iu', $question)) {
            return match ($language) {
                'tl' => 'Walang anuman!',
                'ceb' => 'Walay sapayan!',
                'hil' => 'Wala sing anuman!',
                default => "You're welcome.",
            };
        }

        return null;
    }

    /** @return array{opening: string, invitation: string, type: 'general'|'time_of_day'|'check_in', period: 'day'|'morning'|'afternoon'|'evening'|null}|null */
    public function greeting(string $question, string $language, int $greetingVariant): ?array
    {
        $greeting = $this->greetingPhrase($question);
        if ($greeting === null) {
            return null;
        }

        $period = match ($greeting) {
            'good day', 'magandang araw', 'maayong adlaw' => 'day',
            'good morning', 'magandang umaga', 'maayong buntag', 'maayong aga' => 'morning',
            'good afternoon', 'magandang hapon', 'maayong hapon' => 'afternoon',
            'good evening', 'magandang gabi', 'maayong gabii', 'maayong gab-i', 'maayong gab i' => 'evening',
            default => null,
        };
        $checkIn = str_starts_with($greeting, 'how are you');
        $type = $checkIn ? 'check_in' : ($period === null ? 'general' : 'time_of_day');

        [$openings, $prompt] = match ($language) {
            'tl' => [
                ['day' => 'Magandang araw po', 'morning' => 'Magandang umaga po', 'afternoon' => 'Magandang hapon po', 'evening' => 'Magandang gabi po'],
                'Paano ko po kayo matutulungan sa Battlefront?',
            ],
            'ceb' => [
                ['day' => 'Maayong adlaw', 'morning' => 'Maayong buntag', 'afternoon' => 'Maayong hapon', 'evening' => 'Maayong gabii'],
                'Unsa akong ikatabang nimo dinhi sa Battlefront?',
            ],
            'hil' => [
                ['day' => 'Maayong adlaw', 'morning' => 'Maayong aga', 'afternoon' => 'Maayong hapon', 'evening' => 'Maayong gab-i'],
                'Ano ang mabulig ko sa imo diri sa Battlefront?',
            ],
            default => [
                ['day' => 'Good day', 'morning' => 'Good morning', 'afternoon' => 'Good afternoon', 'evening' => 'Good evening'],
                'How can I help you with Battlefront today?',
            ],
        };

        if ($greetingVariant > 0) {
            [$opening, $prompt] = $this->followUpGreeting($language, $greetingVariant, $openings[$period] ?? null);
        } elseif ($checkIn) {
            $opening = match ($language) {
                'tl' => 'Nandito po ako para tumulong.',
                'ceb' => 'Andam ko motabang.',
                'hil' => 'Ari ako para magbulig.',
                default => "I'm here and ready to help.",
            };
        } else {
            $period ??= $this->localGreetingPeriod();
            $opening = $openings[$period].'!';
        }

        return ['opening' => $opening, 'invitation' => $prompt, 'type' => $type, 'period' => $period];
    }

    /** @return array{string, string} */
    private function followUpGreeting(string $language, int $variant, ?string $timeGreeting): array
    {
        $replies = match ($language) {
            'tl' => [
                ['Hi po', 'Ano po ang hinahanap ninyo?'],
                ['Hello po', 'Sabihin lang po ninyo kung ano ang kailangan ninyo.'],
                ['Kumusta po', 'May gusto po ba kayong tingnan sa Battlefront?'],
            ],
            'ceb' => [
                ['Kumusta', 'Unsay imong gipangita?'],
                ['Hello', 'Isulti lang unsay imong kinahanglan.'],
                ['Hi', 'Unsa man ang gusto nimong tan-awon sa Battlefront?'],
            ],
            'hil' => [
                ['Kumusta', 'Ano ang ginapangita mo?'],
                ['Hello', 'Hambala lang ko kon ano ang kinahanglan mo.'],
                ['Hi', 'Ano ang gusto mo tan-awon sa Battlefront?'],
            ],
            default => [
                ['Hey', 'What are you looking for today?'],
                ['Hi there', 'Tell me what you’re shopping for or what you need help with.'],
                ['Hello again', 'What would you like to check at Battlefront?'],
            ],
        };
        [$opening, $prompt] = $replies[($variant - 1) % self::FOLLOW_UP_GREETING_COUNT];

        return [($timeGreeting ?? $opening).'!', $prompt];
    }

    public function greetingLanguage(string $question, ?string $previous): ?string
    {
        $greeting = $this->greetingPhrase($question);

        return match ($greeting) {
            'magandang araw', 'magandang umaga', 'magandang hapon', 'magandang gabi' => 'tl',
            'maayong buntag', 'maayong gabii' => 'ceb',
            'maayong aga', 'maayong gab-i', 'maayong gab i' => 'hil',
            'maayong adlaw', 'maayong hapon' => $previous ?? 'hil',
            null => null,
            default => $previous ?? (preg_match('/^(?:kumusta|kamusta)\b/u', $greeting) === 1 ? 'tl' : 'en'),
        };
    }

    public function supportOverviewLanguage(string $question): ?string
    {
        $question = Str::squish(trim($this->withoutGreeting($question), " \t\r\n.!?"));
        $requests = [
            'en' => 'help(?: me)?|what can you (?:do|help(?: me)? with)|how can you help(?: me)?|what can i ask(?: you)?',
            'tl' => 'paano mo (?:po )?ako matutulungan|ano ang (?:puwede|pwede) kong itanong(?: sa iyo)?',
            'ceb' => 'unsa (?:may |ang )?imong ikatabang(?: nako)?|unsa (?:ang )?pwede nako ipangutana',
            'hil' => 'ano ang mabulig mo sa akon|ano ang pwede ko ipamangkot',
        ];
        foreach ($requests as $language => $patterns) {
            if (preg_match('/\A(?:'.$patterns.')\z/iu', $question) === 1) {
                return $language;
            }
        }

        return null;
    }

    public function supportOverview(string $language): string
    {
        return match ($language) {
            'tl' => 'Makakatulong ako sa paghahanap ng produkto, pag-check ng presyo at stock, at mga tanong tungkol sa PC Builder, mga branch, order, pagbabayad, pickup, at delivery.',
            'ceb' => 'Makatabang ko sa pagpangita og produkto, pag-check sa presyo ug stock, ug sa mga pangutana bahin sa PC Builder, mga branch, order, pagbayad, pickup, ug delivery.',
            'hil' => 'Makabulig ako sa pagpangita sang produkto, pag-check sang presyo kag stock, kag sa mga pamangkot parte sa PC Builder, mga branch, order, pagbayad, pickup, kag delivery.',
            default => 'I can help you find products, check prices and stock, and answer questions about PC Builder, branches, orders, payments, pickup, and delivery.',
        };
    }

    private function greetingPhrase(string $question): ?string
    {
        $question = Str::squish(trim($question, " \t\r\n.!?"));

        return preg_match('/^'.self::GREETING.'$/iu', $question, $matches) === 1
            ? Str::lower($matches['greeting']) : null;
    }

    private function localGreetingPeriod(): string
    {
        $hour = now(config('battlefront.timezone'))->hour;

        return match (true) {
            $hour < 5 => 'day',
            $hour < 12 => 'morning',
            $hour < 18 => 'afternoon',
            default => 'evening',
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
