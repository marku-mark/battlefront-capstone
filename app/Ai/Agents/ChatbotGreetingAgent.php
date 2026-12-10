<?php

namespace App\Ai\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

#[MaxTokens(96)]
class ChatbotGreetingAgent implements Agent, HasStructuredOutput
{
    use Promptable;

    public function instructions(): string
    {
        return <<<'INSTRUCTIONS'
            Write one warm, concise question inviting the customer to ask for help at Battlefront Computer Trading.
            Use the supplied language: en English, tl Tagalog, ceb Cebuano, hil Hiligaynon. Keep Cebuano and Hiligaynon distinct.
            The application already supplies the greeting or check-in acknowledgment. Use the supplied greeting context only for tone.
            Write at most 120 characters of plain text ending with a question mark. Skip salutations, claims, promises, links and personal information requests.
            INSTRUCTIONS;
    }

    public function schema(JsonSchema $schema): array
    {
        return ['invitation' => $schema->string()->required()];
    }
}
