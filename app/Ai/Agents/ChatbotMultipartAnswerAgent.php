<?php

namespace App\Ai\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\MaxTokens;

#[MaxTokens(1024)]
class ChatbotMultipartAnswerAgent extends ChatbotEvidenceAgent
{
    public function instructions(): string
    {
        return parent::instructions()."\n\n".<<<'INSTRUCTIONS'
            MULTIPART OUTPUT
            Return answers for EVERY intent.parts entry, in the same order, with part_id, answer and evidence_ids. Do not omit a part or add section numbering; the application formats sections.
            Answer each part directly in the requested language, using that part's conversation context. Acknowledge a changed filter only in the affected part. Skip a shared preamble and repetitive openings. The application appends authoritative labeled product cards.
            Ask at most one follow-up question across the whole reply, only when an unanswered part needs clarification. Keep all parts that can be answered from the evidence.
            Evidence keys begin with that part ID and a colon. Use ONLY that part's evidence, constraints, price scope and compatibility verdict. Never borrow facts across parts. Preserve unknowns and warnings in each affected part.
            INSTRUCTIONS;
    }

    public function schema(JsonSchema $schema): array
    {
        return ['answers' => $schema->array()->items($schema->object(fn (JsonSchema $schema): array => [
            'part_id' => $schema->string()->enum(['a', 'b', 'c'])->required(),
            'answer' => $schema->string()->required(),
            'evidence_ids' => $schema->array()->items($schema->string())->required(),
            ...$this->claimsSchema($schema),
        ]))->required()];
    }
}
