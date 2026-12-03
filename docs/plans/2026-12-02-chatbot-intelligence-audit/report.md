# Chatbot systems audit and implementation report

The current system already combines deterministic support, bounded conversation state, and feature-gated catalog assistance. The next local changes address overflow in compound support questions, repeated topic resumption, and measurement of individual dialogue outcomes. The [traceability matrix](matrix.md) preserves the master-plan catalogue and maps each item to the findings and work below. The [roadmap](plan.md) and [handoff](handoff.md) identify priorities, validation, and remaining external gates.

## F1 — Existing architecture and lifecycle

```mermaid
flowchart LR
    Web[Vue storefront] --> WebRoute[Session and customer gate]
    Mobile[Mobile API] --> ApiRoute[Optional Sanctum customer token]
    Python[Optional FastAPI guest proxy] --> ApiRoute
    WebRoute --> Turn[Laravel conversation and authorization]
    ApiRoute --> Turn
    Turn --> Local[Local order, FAQ, branch and product handling]
    Turn --> Public[Screened public catalog handling]
    Public --> Candidates[SQL, Scout / Algolia, Qdrant and Neo4j candidates]
    Candidates --> Facts[MySQL and PHP compatibility]
    Local --> Facts
    Facts --> Review[Eligible Gemini wording and review]
    Facts --> Response[Structured reply and retention decision]
    Review --> Response
    Turn --> State[Expiring token and optional encrypted MySQL memory]
```

Web and mobile controllers both validate the message and continuation tokens, then call `ChatbotConversation::respond`. `ClassifyChatbotInquiry` screens private and unsupported requests. `RouteChatbotQuery` resolves topics and `ChatbotOrchestrationService` selects the appropriate fact resolver. Provider failure returns local wording, explicit clarification, or an unavailable-information response. `ChatbotPresentation` creates cards, actions and choices. The browser stores only exchanges approved by the server. MySQL schema inspection confirmed the conversations, knowledge and failure-event tables without examining customer rows.

Inventory confirmed in the environment includes PHP 8.5, Laravel 13.30.1, Laravel AI SDK 0.11.2, Scout 11.9.0, Algolia PHP 4.51.0, Sanctum 4.3.3, Vue 3, Inertia 3, Pest 5.1.3, and a sibling FastAPI/Pydantic project with pytest and an optional scikit-learn evaluation group. Source evidence includes `routes/web.php`, `routes/api.php`, both `ChatbotController` classes, `StoreChatbotMessageRequest`, `CustomerChatAssistant.vue`, `config/ai_integration.php`, and the sibling `app/main.py` and `pyproject.toml`.

## Findings and feasibility

| ID | Evidence, impact and root cause | Decision, requirements and verification |
| --- | --- | --- |
| F2 | `ChatbotLanguage`, `ClassifyChatbotInquiry`, and `ChatbotUnderstandingAgent` implement lexical normalization, multilingual cues, entity clues, negation and scoped structured interpretation. Fixture-backed coverage and fallible cues leave pragmatic, implicit and ambiguous inputs partially covered. Medium impact. | Retain rules and bounded public understanding. Expand labeled cases for typos, code switching, frustration, omitted references and material ambiguity. Require fluent reviews before a quality claim. PHP tests and the offline evaluator verify behavior. |
| F2a | The understanding schema expresses intents, constraints, references and clarification, with no independently verified semantic role, discourse or inference classifier. Medium potential value for residual ambiguity. | Offline comparison is feasible after obtaining labels for failure families. Defer new inference infrastructure until it beats existing structured understanding on those failures. |
| F3 | `ChatbotConversation::respondToMessage` checks exactly two independently routed topics. `resumePublicTopic` consumes a saved topic and bypasses the interruption snapshot for the topic it leaves. Medium impact for compound questions and a customer switching back repeatedly. | Extend the existing bounded dialogue branches under the repair flag. Verify customer order, overflow, clarification, current facts, public-only snapshots, and zero egress with provider fakes. Roll back via the repair flag. |
| F4 | `ChatbotConversationToken`, `ChatbotMemory`, `PruneChatbotMemory`, and `chatContextStorage.js` implement expiring opaque context, optional encrypted versioned storage, and same-tab retention. The database history is local and disabled by default. Runtime consent/deletion workflow beyond expiry and pruning needs product and operational verification. | Keep bounded references and corrections, rehydrate live facts and verify expiry and isolation. Reuse the existing flag for rollback. Any broader retention needs an approved data lifecycle. |
| F4a | Existing snapshots store bounded structured state. Summarization, salience scoring and free-text compression would introduce another interpretation and retention surface. | Keep structured snapshots. Reconsider only if measured lost context persists under current limits. |
| F5 | `ModelLedChatbot`, `ChatbotAiAdapter`, `ChatbotGroundedResponse`, and `CompatibilityEngine` implement typed interpretation, policy and fact checks, reviewed prose, fallback, role-based model fallback and abstention. Customer turns use allowlisted application operations. | Keep policy outside model control. Validate privacy, evidence and completeness with fakes. Keep consequences limited to answering inquiries. |
| F5a | Existing orchestration already decomposes bounded requests and uses a generator and reviewer. A general supervisor, iterative ReAct, plan-and-execute, self-consistency or multiple sampling increases calls and failure surface. | Defer until a labeled residual task benefits within the shared deadline and attempt budget. Use local deterministic replies as the safe fallback. |
| F6 | `ResolveProductContext`, `ProductCatalogRepository`, `SemanticCatalogCandidates`, `SemanticFaqCandidates` and `GraphCatalogCandidates` provide lexical and semantic candidates, filters, current record and hash checks, short caching and fallback. MySQL and approved revisions establish facts. | Preserve authoritative rehydration, selective retrieval and approved graph relationships. Verify exact, discovery, filtered and empty cases. Existing SQL fallback permits an independent rollback. |
| F6a | Current graph retrieval is bounded and evidence-backed. Additional hops, hierarchical retrieval, speculative documents, routing agents and cross-encoders lack matched evidence of benefit. | Evaluate offline from the same judgments, stop when no gain or budget breach, and keep candidates separate from authority. |
| F6b | `EvaluateChatbotRetrieval` supports frozen snapshots and offline RRF. The existing 200-case relevance packet has zero completed grades. The historical 16-case synthetic SQL snapshot reported 58.3% recall@10 with zero false positives on four expected-empty cases. | Obtain independent judgments and matched representative snapshots. Compare precision, recall, hit@1, MRR, nDCG, empty-case errors and measured retrieval latency before a routing change. The development score describes only its fixture. |
| F7 | `ChatbotEvidenceAgent`, `ChatbotValidationAgent`, `ChatbotReviewedWording`, `ChatbotLocalizedResponse` and `ChatbotPresentation` cover grounded wording, instructions and few-shot examples, fallback localization, and duplicate presentation cleanup. Phrase quality, mirroring, empathy and natural transitions still require human review. | Extend verified templates and reviewed examples only where measured dialogue cases show benefit. Use answer-hash-bound reviews for factual consistency, directness, completeness and fluency. |
| F8 | Sibling `app/main.py`, `app/language_hint.py`, `app/language_experiment.py` and `.chatbot-toolkit` implement the typed FastAPI guest proxy, portable hint classifier, offline scikit-learn candidate, and pytest-based harness. Laravel remains the system of record. | Keep optional paths off by default. Use reviewed development labels and independent holdouts for language-hint experiments. Keep Python tests and lint as regression controls. |
| F8a | The current Python manifest does not install the other listed NLP, model-training, agent, reranking or evaluation platforms. Training, mining, distillation and preference optimization lack reviewed datasets and resource evidence. | Prototype a named library or training technique offline only after choosing a measurable residual failure and approved data. Avoid paid services or added runtime dependencies in this batch. |
| F9 | `ChatbotProviderBudget`, `ChatbotFailureTrace`, `ChatbotFailureRecorder`, `ChatbotDiagnostics`, and the adapter implement bounded failures, cooldowns, review rejection, retrieval degradation and diagnostics. | Verify provider and review failure with fakes. Keep diagnostic output aggregate or bounded and keep successful local answers distinct from failures. |
| F9a | Human transfer and confidence calibration require a staffed destination and reviewed outcomes. A published branch action exists as local recovery. | Preserve the existing action. Add no transfer promise or probabilistic confidence threshold without a verified operating contract or labels. |
| F10 | `ChatbotProviderBudget` enforces one shared turn budget and records stage metrics. The Qdrant and Neo4j readers cap timeouts. Catalog projection sync uses jobs. | Measure representative stage p50/p95, attempts, tokens, lookup count and freshness lag before tuning. Preserve three text attempts, 25-second server deadline and 30-second browser wait. |
| F10a | Streaming would publish text before final validation unless buffered. Shared semantic answer caches risk stale business facts and mixed-user context. Parallel retrieval can add work to already resolved requests. | Keep existing stage exits, request memoization and bounded candidate caches. Revisit only with timings and contract-safe design. |
| F11 | `AuthorizeApiChatbot`, `AppServiceProvider`, `PublicChatbotQuery`, token and browser controls, and provider adapters enforce gates, throttling, sensitive input screening, and no-store replies. Projection and memory jobs have separate controls. | Exercise forged/foreign context, private mixed turns, stored-content safety and provider failure offline. Verify deployment ingress, secrets handling, dependency advisories and actual operational retention using separately available evidence. |
| F12 | `EvaluateChatbot`, `ChatbotEvaluationMetrics` and the retrieval evaluator cover automated fixtures, state, attributes, coverage, usage, latency and review hashes. Current checks lack separate turn-level denominators for entity, clarification and section answers. | Add optional labels and score only labeled turns. Compare matched synthetic fixtures before and after, and use human review for prose quality. Preserve the legacy dataset shape. |
| F12a | Staging outcomes, real satisfaction, representative latency, human language judgments, A/B and shadow behavior lack current inputs. A model judge is fallible and cannot attest for fluent speakers. | Keep these metrics explicitly unmeasured. Obtain approved synthetic staging conditions or independent human evidence before scoring. |
| F13 | Expiring failure samples, local aggregate review and hash-bound evaluation support a review loop. | Diagnose bounded categories, label vetted examples, change one layer at a time, rerun regression and holdout tests, and require review for rollout. Keep unreviewed conversations out of training. |
| F14 | Existing archive and scorecard document the deployed architecture assumptions and previous local evidence. Some remaining milestones are external. | Reconcile matrix, roadmap, actual changes, verification, release gates and remaining work in this report and handoff. Preserve the previous audit evidence as historical. |

## Proposed flow

```mermaid
flowchart LR
    Screen[Existing privacy and identity checks] --> Dialogue[Bounded dialogue repair]
    Dialogue --> Resume[Swap active and suspended public topics]
    Dialogue --> Parts[Resolve two ordered local sections and signal overflow]
    Resume --> Facts[Existing authoritative resolvers]
    Parts --> Facts
    Facts --> Reply[Existing presentation and retention contract]
    Reply --> Eval[Offline labeled turn evaluation]
```

The current scope requires no new dependencies, credentials, database migration, provider activation, or deployment. The archive retains the feature flags and rollback instructions, targeted and matched validation, and still-open release prerequisites.

## Implementation and measurement

| Work | Files | Customer behavior and verification |
| --- | --- | --- |
| P1.3 | `app/Services/Chatbot/ChatbotConversation.php`, `tests/Feature/ChatbotConversationTest.php` | Explicit resumption preserves the public topic being left. Customers can switch between branch and product questions, and the latest correction and live facts win. Existing saved expiration and the two-topic bound apply. The new resumption assertion failed on the baseline because the branch snapshot was absent. |
| P1.4 | `ChatbotConversation.php`, `ChatbotLocalizedResponse.php`, `ChatbotConversationTest.php` | The first two recognized independent questions receive local sections in input order. A short follow-up asks for additional questions separately. The baseline returned no sections for the product, branch and private-order example. The candidate returns two sections, makes zero outbound HTTP requests, omits the unprocessed order reference, and marks the exchange ineligible for browser retention. |
| P2.3 | `app/Console/Commands/EvaluateChatbot.php`, `app/Services/Chatbot/ChatbotEvaluationMetrics.php`, `tests/Feature/ChatbotEvaluationTest.php` | Optional turn labels compare public product IDs and branch names carried in working context, clarification signals, and ordered presentation sections with required text. Matching headings alone cannot pass a section. A section asking for clarification cannot pass as answered. Existing labels and review hashes continue to use their prior semantics. |

The matched offline fixture uses the same input JSON and catalog with dialogue repair off and on. Ordered section coverage increased from 0/1 to 1/1, with zero provider calls. The enabled case also matched 2/2 entity-reference labels and 2/2 clarification labels. Its unlabeled Tagalog case contributed zero labeled turns and reported a null accuracy.

The separate opt-in run of `php artisan chatbot:evaluate --dataset=resources/data/chatbot-evaluation-extended.json --no-interaction` passed 300/300 synthetic cases, 75 each in English, Cebuano, Tagalog and Hiligaynon. Pipeline and catalog fingerprints remained stable during the run, with zero provider calls and zero fluent-speaker reviews. Dataset fingerprint `0b953dc05b3ad69f8b70f9538b6143f62f200d7471a2a18bd62b070f45cb60c4`. Catalog fingerprint `070dc15e2332d9864e2b54e393c4e532aa8fe65ae32d5a16135a2dd58b462afa`.

| Verification | Result |
| --- | --- |
| `php artisan test --compact --parallel --processes=4` | 6,422 passed, 41 skipped, 250,399 assertions, zero failures. The run started before the final small presentation and evaluator report adjustments. |
| `php artisan test --compact --parallel --processes=4 tests/Feature --filter='ChatbotConversationTest\|matching fixtures'` | 41 passed, 192 assertions on the final implementation. |
| `npm.cmd run test:frontend` | 497 passed, 18 skipped, zero failures. |
| Sibling Python `pytest -q -p no:cacheprovider tests .chatbot-toolkit` | 54 passed in the baseline. Ruff lint and format checks passed. Python source was unchanged in this continuation. |
| Task-scoped Pint and PHPStan, `git diff --check`, and `graphify update .` | Passed on the final implementation. |

To reproduce the matched comparison, run `php artisan test --compact --parallel --processes=4 tests/Feature/ChatbotEvaluationTest.php --filter="matching fixtures"`. New dataset fields belong inside `expected_turns`. An example label is `{"turn":2,"entities":{"branch_cities":["Sagay City"]},"clarification":false,"answered_sections":[]}`. An empty section list expects an unsectioned reply. A nonempty list contains ordered objects with `heading` and `contains`. Results report `labeled`, `passed` and `accuracy` for each language under `dialogue`. These checks measure structured context and observable answer content. Human reviews assess semantic completeness, prose quality, and factual grounding.

## Release gates and rollback

- Preserve web and mobile response envelopes, customer and guest access, FAQ and policy precedence, explicit product follow-ups, current MySQL price and stock, approved spec revisions, and PHP compatibility. Context remains encrypted, identity-bound and expiring. No dependency, environment, schema, Python, or frontend source changes were required in this continuation.
- In an approved local or staging configuration, use `CHATBOT_DIALOGUE_REPAIR_ENABLED=false` for behavioral rollback. The existing token readers accept the existing versions. The evaluator fields are additive. A code revert of the six implementation and test files rolls back this continuation independently of the earlier work.
- Keep the existing release thresholds per language. The evaluator requires at least 50 unique cases, complete hash-bound review, at least 95% automated checks, 90% grounding, a language score of at least 4/5, and zero privacy failures. The accuracy gate additionally requires reviewed held-out cases with a versioned catalog, at least 95% intent macro F1, 98% state accuracy, 95% grounding and completeness of at least 4/5. Reach these gates using actual reviews and sufficient labeled turns.
- Re-score frozen retrieval after the missing human relevance grades arrive. Validate any candidate ranking on matching catalog fingerprints and representative live inputs before enabling it. Use staging aggregate measurements to compare p50/p95, timeouts, provider usage, and retrieval freshness within the existing turn limits. Confirm independent ingress limits, dependency advisory review and operational retention without exposing sensitive configuration.
- Keep fluent-speaker review of the new overflow wording, authenticated staging/provider evidence, reviewed retrieval grades, staffed support, and customer satisfaction open. The published branch directory remains the available local recovery action.

One maintenance candidate surfaced in the audit. `ChatbotAiAdapter::generate` has direct test coverage. The source scan found customer generation calls through `grounded`. Removal of the older method requires a separate caller inventory and compatibility review.

## Bounded Python dialogue assistance

The continuation keeps the customer request in Laravel. The optional guest FastAPI gateway forwards the existing request fields without caller credentials, then returns the Laravel response with caching disabled. Laravel's conversation resolver selects language from the original wording and handles explicit repeats and topic resumption locally. The private FastAPI helper evaluates allowlisted cue IDs and public context metadata when the existing route has an unresolved continuation. Laravel checks each candidate against the current token-derived state and supplies all answer content and live facts. Customer traffic can use observation mode, which records aggregate outcomes and latency buckets while leaving the existing reply path in control. Offline replay can apply a candidate to synthetic cases.

```mermaid
flowchart LR
    Entry[Web, mobile, or guest gateway] --> Laravel[Laravel validation, ownership, and context]
    Laravel --> Local[Existing local dialogue and business routing]
    Local --> Reply[Authoritative facts and reviewed reply]
    Local -->|Eligible unresolved public continuation| Hints[Fixed public features]
    Hints -->|Observation| Python[Private FastAPI classifier]
    Python --> Metrics[Aggregate outcomes and timing]
    Hints -->|Synthetic offline replay| Review[Laravel checks the suggested action]
    Review --> Reply
```

| Finding | Severity and evidence | Disposition |
| --- | --- | --- |
| Gateway returned cacheable replies and could expose an unhandled upstream protocol error | High. Reproduced with the existing forwarding test and an interrupted read in `chatbot-langauge/tests/test_main.py`. | P5.1 adds no-store across response outcomes, closes upstream error bodies, and maps connection, protocol, and invalid-response failures. |
| Legacy language artifacts could load with modified counts | Medium. `app/language_benchmark.py` already emitted a checksum that `app/language_hint.py` did not validate. | P5.1 validates the existing checksummed format. Invalid artifacts disable only their corresponding helper. |
| Local resumption lost language context | Medium. The conversation regression received English on a Tagalog request before the fix. | P5.2 resolves language before rephrasing and reloads current product and branch facts. |
| Some public continuations remain unresolved under local wording rules | Medium. The frozen dialogue fixture includes indirect repeats, topic resumption, ambiguous references, and protected private handling. | P5.3–P5.5 add an abstaining Python classifier, private bearer-authenticated transport, matched replay, and operational observation counters. |
| Naturalness, grounding, ranking, and live performance need independent evidence | Release gate. Existing reviewed relevance, fluent reviews, and staging ingress and timings are pending. | Keep the helper off. Preserve SQL rehydration, existing candidate stores, reviewed Gemini generation, local private support, and the existing retention scheme. |

The PHP source additions are the dialogue adapter, conversation/language handling, evaluator replay, and diagnostics. The sibling FastAPI source adds typed inference, portable artifact loading, and offline calibration over grouped cases. Existing scikit-learn is used by the offline evaluation group. Runtime inference uses the Python standard library and existing FastAPI/Pydantic packages. No dependency, schema, external configuration, provider, or deployment changes were required.

The shipped schema and transport intentionally target short public follow-ups. The existing Laravel system still handles multi-intent questions, full catalog NLU, structured state, grounded text generation, and transactional authorization. The candidate uses no raw conversation history, product identifiers, customer data, Gemini calls, or retrieval tools. Redis, new NLP stacks, model fine-tuning, additional graph or vector retrieval, streaming, and autonomous tools remain deferred until evidence shows a specific gap. Deployment and rollback are documented in the sibling toolkit's public dialogue suggestions runbook.

### Matched offline results

The Laravel-only arm and Python replay arm shared dataset, catalog, and pipeline fingerprints. Both ran with the local resumption fix. Before that fix, the targeted resumption regression returned English for a Tagalog continuation. It now passes with both explicit and inferred Tagalog.

| Measure | Laravel only | Python replay |
| --- | ---: | ---: |
| Held-out synthetic answer checks | 3/6 | 6/6 |
| Held-out positive tasks requesting a resume or repeat | 1/4 | 4/4 |
| Whole fixture, including non-replayed development and calibration turns | 11/21 | 14/21 |
| Private control with unchanged reply and no helper suggestion | 1/1 | 1/1 |
| Gemini text calls across 69 turns | 0 | 0 |
| Local deterministic turn p50 / p95 | 326 / 690 ms | 391 / 1,259 ms |

The matched arms intentionally apply suggestions only to held-out cases. Both complete evaluator commands return exit 1 because unresolved development and calibration cases remain in the fixture. The provisional candidate matched 6/6 dialogue-action labels, including two abstentions, and 4/4 accepted suggestions. Denominators by language were English 2 eligible / 2 accepted, Tagalog 2/1, Hiligaynon 1/1, and Cebuano 1/0. Product disambiguation was verified independently in a feature test using active and deactivated records. Store and FAQ resumption remain supported protocol actions with no scored examples in this fixture.

The arm timings came from local runs under varying concurrent test load and exclude the private HTTP hop. They establish neither a speed improvement nor a staging latency gate. The smoke fixture did not measure independent intent accuracy, fluent naturalness, factual grounding in generated prose, retrieval relevance, or real customer task completion. No production activation or suggestion artifact was released from this provisional run.

### Regression verification

- Four-worker Laravel chatbot suite passed 1,714 tests with 7,330 assertions. Scoped PHPStan and Pint passed.
- The offline extended corpus passed 300/300 cases, 75 each in English, Cebuano, Tagalog, and Hiligaynon. It used zero Gemini calls and zero fluent reviews.
- FastAPI and toolkit pytest passed 65 tests. Ruff lint and format checks passed.
- Local diagnostics confirmed the dialogue helper is off and showed the new observation counters and latency buckets. There were zero observed calls, so no live p95 is available.
