<?php

namespace App\Services\Chatbot;

class ChatbotReviewedWording
{
    /** @var array<string, mixed> */
    private array $pack;

    /** @var array<string, mixed> */
    private array $contract;

    public function __construct(?string $packPath = null)
    {
        $this->pack = $this->read($packPath ?? resource_path('data/chatbot-reviewed-wording.json'));
        $this->contract = $this->read(resource_path('data/chatbot-wording-contract.json'));
    }

    public function phrase(string $message, string $language): ?string
    {
        foreach ($this->contract['templates'] ?? [] as $id => $definition) {
            $text = $this->approvedText('templates', $id, $language);
            if ($text === null) {
                continue;
            }
            $source = $definition['source'];
            $fields = $definition['fields'];
            if ($fields === []) {
                if ($source !== $message) {
                    continue;
                }
                $values = [];
            } else {
                $field = '{'.$fields[0].'}';
                $pattern = str_replace(preg_quote($field, '~'), '(.+)', preg_quote($source, '~'));
                if (preg_match('~^'.$pattern.'$~Du', $message, $match) !== 1) {
                    continue;
                }
                $values = [$field => $match[1]];
            }

            preg_match_all('/\{[a-z][a-z0-9_]*\}/', $text, $placeholders);
            if ($placeholders[0] !== array_keys($values) || strpbrk(str_replace($placeholders[0], '', $text), '{}') !== false) {
                return null;
            }
            foreach (['PHP', 'Sagay'] as $term) {
                if (preg_match_all('/\b'.$term.'\b/u', $text) !== preg_match_all('/\b'.$term.'\b/u', $source)) {
                    return null;
                }
            }

            return strtr($text, $values);
        }

        return null;
    }

    /** @return list<string> */
    public function examples(string $language): array
    {
        $examples = [];
        foreach ($this->contract['example_ids'] ?? [] as $id) {
            $example = $this->approvedText('examples', $id, $language);
            if ($example !== null && strpbrk($example, '{}') === false) {
                $examples[] = $example;
            }
        }

        return $examples;
    }

    private function approvedText(string $kind, string $id, string $language): ?string
    {
        $entry = $this->pack[$kind][$language][$id] ?? null;
        $value = $entry['text'] ?? null;
        if (! in_array($language, ChatbotLanguage::LANGUAGES, true) || ! is_string($value)
            || $value !== trim($value) || $value === '' || mb_strlen($value) > 400
            || preg_match('~[\p{C}<>]|https?://~iu', $value) !== 0) {
            return null;
        }
        $payload = json_encode([1, $kind, $id, $language, $value], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);

        return ($entry['approved_sha256'] ?? null) === hash('sha256', $payload) ? $value : null;
    }

    /** @return array<string, mixed> */
    private function read(string $path): array
    {
        $contents = is_file($path) ? @file_get_contents($path, length: 65537) : false;
        $data = is_string($contents) && strlen($contents) <= 65536 ? json_decode($contents, true) : null;

        return is_array($data) && ($data['version'] ?? null) === 1 ? $data : [];
    }
}
