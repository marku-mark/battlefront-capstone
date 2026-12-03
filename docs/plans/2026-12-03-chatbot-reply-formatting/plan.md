# Conversational chatbot replies

## Reply behavior

- P1 - Use the customer's intent to choose the response. Acknowledge greetings and thanks briefly. Answer specific shopping and support questions directly. For broad shopping, show matches and ask for missing details that can narrow the results. When nothing matches, name the known constraints and offer one useful adjustment when confirmed.
- P2 - Use the existing identity-bound context for short answers, corrections, active topics, and public-topic resumption. Keep applicable constraints and recheck live facts. Clarify when a short reply could refer to different sections. Let a clear new topic take precedence.

## Shared formatting and grounding

- P3 - Finalize replies through Laravel's shared presentation step for web, mobile, and multipart sections. Keep card fields on cards. Retain explanations, qualifications, approved support wording, product links, and section-specific choices.
- P4 - Let existing grounded generation compose fresh answers to eligible catalog questions. Use local wording for simple social turns, shopping prompts, and provider fallback. Keep the approved language, authorization, provider budgets, privacy, and evidence boundaries.

## Verification

- P5 - Verify the laptop example and distinct categories across multiple turns. Cover budget, purpose, corrections, empty results, topic changes, mixed support, provider failure, reviewed AI prose, and English, Tagalog, Cebuano, and Hiligaynon. Run the affected Pest suites with four workers and review representative transcripts for conversational quality.
