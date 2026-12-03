# Master plan traceability matrix

Source: `Chatbot_Audit_Feasibility_Implementation_Master_Plan.txt` (SHA-256 `29ad5da72285b12ded200b77a490fc0cd6bbf3259fc5d2c57ddc27f6c2b8c731`). IDs use the original phase or section and source line. Each row links to an evidence and feasibility assessment in [report.md](report.md). Rows can share evidence and implementation when they address the same behavior. The handoff records verification for the linked work.


## OBJECTIVE

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| O-L5 | Audit the existing chatbot architecture, reconstruct a comprehensive, evidence-based improvement plan, and implement and validate all feasible, beneficial improvements to transform it into a natural, dynamic, context-aware, adaptive, reliable conversational AI. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| O-L7 | The chatbot must handle customer inquiries, follow-ups, clarifications, corrections, interruptions, multiple intentions, indirect requests, topic switching, and unpredictable conversation flows. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| O-L9 | **AUDIT FIRST, THEN IMPLEMENT.** During the audit and roadmap construction, do not modify source code, install dependencies, migrate databases, remove features, or implement changes. After the audit validation and feasibility gates are satisfied, proceed with safe, evidence-backed implementation in the local repository. The task is not complete when a plan has merely been written. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |

## EXECUTION CONTRACT AND SCOPE

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| C-L13 | Treat every original phase, technique, technology, capability, metric and deliverable below as mandatory evaluation coverage, not as an optional shortlist or a requirement to install everything. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| C-L14 | Maximize meaningful, feasible implementation across the original catalogue. Prefer implementing a technique when its benefit is supported by evidence, compatible with the system, testable, secure and proportionate to cost and complexity. Do not reject a technique simply because it is advanced, absent today, or requires reasonable engineering work. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| C-L15 | Where several techniques solve the same problem, choose the best supported combination and map equivalent capabilities to the chosen implementation. Do not add redundant services just to satisfy a checklist. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| C-L16 | Distinguish verified existing capabilities, static-code observations, runtime-tested behavior, hypotheses and inaccessible resources. A missing runtime credential or unavailable service is a verification limitation, not proof of a missing feature. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| C-L17 | Read repository instructions (including AGENTS.md where present), inspect the working tree and preserve unrelated user changes. Never expose credentials or customer records. Use safe local fixtures, mocks and test environments; do not contact production systems, mutate production data, deploy, push commits or perform destructive actions without explicit authorization. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| C-L18 | Follow this sequence: discovery and baseline -> complete audit and capability assessment (Phases 1–15) -> validated gap analysis and feasibility decisions -> reconstructed roadmap (Phase 16) -> incremental implementation (Phase 17) -> validation and recovery (Phase 18) -> final evidence and remaining roadmap (Phase 19). | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| C-L19 | Phases 1–15 describe evaluation domains, not a predetermined implementation sequence. The audit findings and dependencies determine the actual sequence. Complete all evaluation domains before starting feature changes. Continue refining the roadmap if implementation exposes new evidence. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| C-L20 | Proceed automatically with safe, feasible, non-destructive local improvements after the gates pass; do not stop at recommendations or request approval for routine local edits. Pause only the affected task if it requires unavailable credentials, paid resources, consequential production operations, destructive changes, or an unresolved material risk. Continue other independent work. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |

## PHASE 1: COMPLETE SYSTEM AUDIT

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| M01-L24 | Scan all relevant source files, directories, configurations, dependencies, database schemas, integrations, prompts, tests, and documentation. | Partially implemented | KEEP | FEASIBLE NOW | F1 | A1 |
| M01-L28 | Laravel backend and frontend. | Partially implemented | KEEP | FEASIBLE NOW | F1 | A1 |
| M01-L29 | Controllers, services, routes, middleware, models, jobs, and events. | Partially implemented | KEEP | FEASIBLE NOW | F1 | A1 |
| M01-L30 | Existing Python services and machine learning components. | Partially implemented | KEEP | FEASIBLE NOW | F1 | A1 |
| M01-L31 | Gemini AI integration, prompts, API management, and model routing. | Partially implemented | KEEP | FEASIBLE NOW | F1 | A1 |
| M01-L32 | Algolia, Qdrant, and Neo4j integrations. | Partially implemented | KEEP | FEASIBLE NOW | F1 | A1 |
| M01-L33 | Conversation history, session management, and memory. | Partially implemented | KEEP | FEASIBLE NOW | F1 | A1 |
| M01-L34 | Intent classification and entity recognition. | Partially implemented | KEEP | FEASIBLE NOW | F1 | A1 |
| M01-L35 | Retrieval and response generation pipelines. | Partially implemented | KEEP | FEASIBLE NOW | F1 | A1 |
| M01-L36 | Business logic, validation, security, and error handling. | Partially implemented | KEEP | FEASIBLE NOW | F1 | A1 |
| M01-L37 | Logging, caching, testing, and performance monitoring. | Partially implemented | KEEP | FEASIBLE NOW | F1 | A1 |
| M01-L39 | Trace the complete lifecycle of a customer message from input to final response. | Partially implemented | KEEP | FEASIBLE NOW | F1 | A1 |
| M01-L41 | Identify actual entry points, service dependencies, data flows, bottlenecks, duplicate logic, hardcoded responses, unused components, and architectural weaknesses. | Partially implemented | KEEP | FEASIBLE NOW | F1 | A1 |
| M01-L43 | Never assume a feature is missing or implemented without inspecting the relevant code. | Partially implemented | KEEP | FEASIBLE NOW | F1 | A1 |

## PHASE 2: GAP AND REDUNDANCY ANALYSIS

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| M02-L49 | Fully implemented. | Partially implemented | ENHANCE | FEASIBLE NOW | F1 | A1 |
| M02-L50 | Partially implemented. | Partially implemented | ENHANCE | FEASIBLE NOW | F1 | A1 |
| M02-L51 | Implemented but inefficient. | Partially implemented | ENHANCE | FEASIBLE NOW | F1 | A1 |
| M02-L52 | Missing. | Partially implemented | ENHANCE | FEASIBLE NOW | F1 | A1 |
| M02-L53 | Redundant. | Partially implemented | ENHANCE | FEASIBLE NOW | F1 | A1 |
| M02-L54 | Broken or unreliable. | Partially implemented | ENHANCE | FEASIBLE NOW | F1 | A1 |
| M02-L55 | Not applicable. | Partially implemented | ENHANCE | FEASIBLE NOW | F1 | A1 |
| M02-L56 | Unable to verify. | Partially implemented | ENHANCE | FEASIBLE NOW | F1 | A1 |
| M02-L58 | For each finding, provide file paths, relevant classes or functions, supporting evidence, impact, severity, and recommended improvements. | Partially implemented | ENHANCE | FEASIBLE NOW | F1 | A1 |
| M02-L60 | Preserve functional implementations. Prefer enhancing existing components over introducing unnecessary replacements. | Partially implemented | ENHANCE | FEASIBLE NOW | F1 | A1 |

## PHASE 3: ADVANCED LANGUAGE UNDERSTANDING

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| M03-L66 | Semantic intent classification. | Partially implemented | ENHANCE | FEASIBLE NOW | F2 | P1.3/P2.3 |
| M03-L67 | Multi-intent recognition. | Partially implemented | FIX | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M03-L68 | Entity recognition and extraction. | Partially implemented | ENHANCE | FEASIBLE NOW | F2 | P1.3/P2.3 |
| M03-L69 | Semantic role labeling. | Missing | DEFER | EXPERIMENTAL | F2a | P4.1 |
| M03-L70 | Coreference resolution. | Partially implemented | FIX | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M03-L71 | Ellipsis resolution. | Partially implemented | FIX | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M03-L72 | Pragmatic language understanding. | Partially implemented | ENHANCE | FEASIBLE NOW | F2 | P1.3/P2.3 |
| M03-L73 | Conversational implicature. | Missing | DEFER | EXPERIMENTAL | F2a | P4.1 |
| M03-L74 | Natural language inference. | Missing | DEFER | EXPERIMENTAL | F2a | P4.1 |
| M03-L75 | Discourse analysis. | Missing | DEFER | EXPERIMENTAL | F2a | P4.1 |
| M03-L76 | Speech act recognition. | Partially implemented | ENHANCE | FEASIBLE NOW | F2 | P1.3/P2.3 |
| M03-L77 | Negation and constraint detection. | Partially implemented | ENHANCE | FEASIBLE NOW | F2 | P1.3/P2.3 |
| M03-L78 | Ambiguity detection. | Partially implemented | FIX | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M03-L79 | Semantic similarity. | Partially implemented | ENHANCE | FEASIBLE NOW | F2 | P1.3/P2.3 |
| M03-L80 | Typographical error tolerance. | Partially implemented | ENHANCE | FEASIBLE NOW | F2 | P1.3/P2.3 |
| M03-L81 | Out-of-distribution detection. | Partially implemented | ENHANCE | FEASIBLE NOW | F2 | P1.3/P2.3 |
| M03-L82 | Multilingual and code-switching understanding. | Partially implemented | ENHANCE | FEASIBLE NOW | F2 | P1.3/P2.3 |
| M03-L83 | Sentiment and frustration detection. | Partially implemented | ENHANCE | FEASIBLE NOW | F2 | P1.3/P2.3 |
| M03-L85 | Support English, Filipino, Cebuano, and mixed-language inquiries where applicable. | Partially implemented | ENHANCE | FEASIBLE NOW | F2 | P1.3/P2.3 |
| M03-L87 | Avoid relying exclusively on keyword matching or rigid intent categories. | Partially implemented | ENHANCE | FEASIBLE NOW | F2 | P1.3/P2.3 |

## PHASE 4: CONVERSATIONAL INTELLIGENCE

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| M04-L93 | Stateful dialogue management. | Partially implemented | ENHANCE | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M04-L94 | Dialogue state tracking. | Partially implemented | ENHANCE | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M04-L95 | Mixed-initiative dialogue. | Partially implemented | ENHANCE | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M04-L96 | Dynamic slot filling. | Partially implemented | ENHANCE | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M04-L97 | Dialogue policy selection. | Partially implemented | ENHANCE | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M04-L98 | Conversational grounding. | Partially implemented | ENHANCE | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M04-L99 | Conversational repair. | Partially implemented | ENHANCE | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M04-L100 | Goal-oriented dialogue. | Partially implemented | ENHANCE | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M04-L101 | Hierarchical dialogue management. | Partially implemented | ENHANCE | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M04-L102 | Context stack management. | Partially implemented | ENHANCE | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M04-L103 | Follow-up question understanding. | Partially implemented | ENHANCE | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M04-L104 | Topic switching and resumption. | Partially implemented | FIX | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M04-L105 | Customer corrections and contradictions. | Partially implemented | FIX | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M04-L106 | Interruption handling. | Partially implemented | FIX | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M04-L107 | Clarification generation and resolution. | Partially implemented | ENHANCE | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M04-L108 | Multiple simultaneous inquiries. | Partially implemented | FIX | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M04-L109 | Proactive assistance when relevant. | Partially implemented | ENHANCE | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M04-L110 | Natural conversation opening and closing. | Partially implemented | ENHANCE | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M04-L112 | The chatbot must distinguish between a customer asking for clarification and the chatbot requiring clarification. | Partially implemented | ENHANCE | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M04-L114 | Ask questions only when missing information materially affects the answer. Answer resolvable portions of compound inquiries without unnecessarily blocking the conversation. | Partially implemented | ENHANCE | FEASIBLE NOW | F3 | P1.3/P1.4 |

## PHASE 5: CONTEXT AND MEMORY ENGINEERING

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| M05-L120 | Short-term and working memory. | Partially implemented | ENHANCE | FEASIBLE NOW | F4 | P1.3 |
| M05-L121 | Long-term memory where appropriate. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F4 | P0.2 |
| M05-L122 | Episodic, semantic, and procedural memory. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F4 | P0.2 |
| M05-L123 | Structured conversation state. | Partially implemented | ENHANCE | FEASIBLE NOW | F4 | P1.3 |
| M05-L124 | Active topics and suspended topics. | Partially implemented | FIX | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M05-L125 | Referenced entities and customer constraints. | Partially implemented | ENHANCE | FEASIBLE NOW | F4 | P1.3 |
| M05-L126 | Pending and resolved inquiries. | Partially implemented | ENHANCE | FEASIBLE NOW | F4 | P1.3 |
| M05-L127 | Conversation summarization. | Missing | DEFER | NOT JUSTIFIED | F4a | P4.1 |
| M05-L128 | Memory salience scoring. | Missing | DEFER | NOT JUSTIFIED | F4a | P4.1 |
| M05-L129 | Context pruning and compression. | Missing | DEFER | NOT JUSTIFIED | F4a | P4.1 |
| M05-L130 | Context window optimization. | Partially implemented | ENHANCE | FEASIBLE NOW | F4 | P1.3 |
| M05-L131 | Context rehydration. | Partially implemented | ENHANCE | FEASIBLE NOW | F4 | P1.3 |
| M05-L132 | Temporal awareness. | Partially implemented | ENHANCE | FEASIBLE NOW | F4 | P1.3 |
| M05-L133 | Memory conflict resolution. | Partially implemented | FIX | FEASIBLE NOW | F3 | P1.3/P1.4 |
| M05-L134 | Entity-centric memory. | Partially implemented | ENHANCE | FEASIBLE NOW | F4 | P1.3 |
| M05-L135 | Session isolation. | Partially implemented | ENHANCE | FEASIBLE NOW | F4 | P1.3 |
| M05-L136 | Memory retention, consent, and deletion. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F4 | P0.2 |
| M05-L138 | Preserve relevant context without sending unnecessary conversation history to Gemini. | Partially implemented | ENHANCE | FEASIBLE NOW | F4 | P1.3 |
| M05-L140 | Ensure corrections override outdated assumptions and prevent cross-customer information leakage. | Partially implemented | ENHANCE | FEASIBLE NOW | F4 | P1.3 |

## PHASE 6: REASONING AND DYNAMIC DECISION-MAKING

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| M06-L146 | Neuro-symbolic AI. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |
| M06-L147 | Adaptive response routing. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |
| M06-L148 | Controlled agentic orchestration. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |
| M06-L149 | Reasoning and Acting (ReAct). | Missing | DEFER | NOT JUSTIFIED | F5a | P4.1 |
| M06-L150 | Task decomposition. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |
| M06-L151 | Plan-and-execute strategies. | Missing | DEFER | NOT JUSTIFIED | F5a | P4.1 |
| M06-L152 | Probabilistic reasoning. | Missing | DEFER | NOT JUSTIFIED | F5a | P4.1 |
| M06-L153 | Constraint-based reasoning. | Fully implemented | KEEP | FEASIBLE NOW | F5 | P0.1 |
| M06-L154 | Confidence calibration. | Unable to verify | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F9a | P3.1 |
| M06-L155 | Selective prediction and abstention. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |
| M06-L156 | Structured outputs. | Fully implemented | KEEP | FEASIBLE NOW | F5 | P0.1 |
| M06-L157 | Function calling. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |
| M06-L158 | Model cascading. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |
| M06-L159 | Generator-critic architecture. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |
| M06-L160 | Self-consistency for difficult inquiries. | Missing | DEFER | NOT JUSTIFIED | F5a | P4.1 |
| M06-L161 | Evidence-based self-verification. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |
| M06-L165 | Direct conversational response. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |
| M06-L166 | Context-based response. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |
| M06-L167 | Clarification request. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |
| M06-L168 | Clarification explanation. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |
| M06-L169 | Knowledge retrieval. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |
| M06-L170 | Corrective retrieval. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |
| M06-L171 | Recommendation. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |
| M06-L172 | Authorized tool execution. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |
| M06-L173 | Business rule evaluation. | Fully implemented | KEEP | FEASIBLE NOW | F5 | P0.1 |
| M06-L174 | Uncertainty disclosure. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |
| M06-L175 | Human escalation. | Unable to verify | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F9a | P3.1 |
| M06-L176 | Conversation repair or topic resumption. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |
| M06-L178 | Use bounded execution and avoid unnecessary AI calls. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |
| M06-L180 | Business policies, calculations, permissions, transactions, prices, and other authoritative facts must remain controlled by validated backend logic. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P3.1 |

## PHASE 7: ADVANCED KNOWLEDGE RETRIEVAL

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| M07-L186 | Adaptive RAG. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F6 | P2.1 |
| M07-L187 | Hybrid RAG. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F6 | P2.1 |
| M07-L188 | Conversational RAG. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F6 | P2.1 |
| M07-L189 | Self-RAG-inspired verification. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F6 | P2.1 |
| M07-L190 | Corrective RAG. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F6 | P2.1 |
| M07-L191 | Controlled Agentic RAG. | Missing | DEFER | EXPERIMENTAL | F6a | P2.1/P4.1 |
| M07-L192 | GraphRAG. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F6 | P2.1 |
| M07-L193 | Multi-hop retrieval. | Missing | DEFER | EXPERIMENTAL | F6a | P2.1/P4.1 |
| M07-L194 | Fusion retrieval. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F6b | P2.1 |
| M07-L195 | Hierarchical retrieval. | Missing | DEFER | EXPERIMENTAL | F6a | P2.1/P4.1 |
| M07-L196 | Contextual retrieval. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F6 | P2.1 |
| M07-L197 | Query rewriting and expansion. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F6 | P2.1 |
| M07-L198 | Query decomposition. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F6 | P2.1 |
| M07-L199 | Hypothetical Document Embeddings (HyDE). | Missing | DEFER | EXPERIMENTAL | F6a | P2.1/P4.1 |
| M07-L200 | Reciprocal Rank Fusion (RRF). | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F6b | P2.1 |
| M07-L201 | Cross-encoder reranking. | Missing | DEFER | EXPERIMENTAL | F6a | P2.1/P4.1 |
| M07-L202 | Metadata filtering. | Fully implemented | KEEP | FEASIBLE NOW | F6 | P2.1 |
| M07-L203 | Semantic deduplication. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F6 | P2.1 |
| M07-L204 | Contextual compression. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F6 | P2.1 |
| M07-L205 | Evidence quality assessment. | Fully implemented | KEEP | FEASIBLE NOW | F6 | P2.1 |
| M07-L206 | Source prioritization and freshness. | Fully implemented | KEEP | FEASIBLE NOW | F6 | P2.1 |
| M07-L207 | Retrieval fallback and retry. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F6 | P2.1 |
| M07-L211 | Algolia: lexical search, exact matching, keyword relevance, and filtering. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F6 | P2.1 |
| M07-L213 | Qdrant: vector similarity, semantic retrieval, embeddings, and relevant contextual knowledge. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F6 | P2.1 |
| M07-L215 | Neo4j: entity relationships, graph traversal, interconnected business knowledge, and multi-hop retrieval. | Missing | DEFER | EXPERIMENTAL | F6a | P2.1/P4.1 |
| M07-L217 | Gemini: language understanding, reasoning, synthesis, and natural response generation. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F6 | P2.1 |
| M07-L219 | Determine when each knowledge source is necessary. Avoid querying all services for every message. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F6 | P2.1 |
| M07-L221 | Verify factual claims against authoritative sources. Treat hypothetical documents and generated queries as retrieval aids, not factual evidence. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F6 | P2.1 |

## PHASE 8: NATURAL GENERATIVE RESPONSES

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| M08-L227 | Dynamic prompt engineering. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F7 | P2.2 |
| M08-L228 | Few-shot and in-context learning. | Fully implemented | KEEP | FEASIBLE NOW | F7 | P2.2 |
| M08-L229 | Context-aware prompt construction. | Fully implemented | KEEP | FEASIBLE NOW | F7 | P2.2 |
| M08-L230 | Persona consistency. | Fully implemented | KEEP | FEASIBLE NOW | F7 | P2.2 |
| M08-L231 | Adaptive response length. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F7 | P2.2 |
| M08-L232 | Linguistic style matching. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F7 | P2.2 |
| M08-L233 | Conversational mirroring. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F7 | P2.2 |
| M08-L234 | Audience-aware explanations. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F7 | P2.2 |
| M08-L235 | Response diversity. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F7 | P2.2 |
| M08-L236 | Anti-repetition mechanisms. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F7 | P2.2 |
| M08-L237 | Emotional awareness. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F7 | P2.2 |
| M08-L238 | Empathetic communication. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F7 | P2.2 |
| M08-L239 | Multilingual response generation. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F7 | P2.2 |
| M08-L240 | Code-switching. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F7 | P2.2 |
| M08-L241 | Information density control. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F7 | P2.2 |
| M08-L242 | Response refinement. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F7 | P2.2 |
| M08-L243 | Natural transitions between topics. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F7 | P2.2 |
| M08-L245 | Avoid repetitive greetings, unnecessary introductions, generic fallback messages, excessive explanations, and robotic templates. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F7 | P2.2 |
| M08-L247 | Generate responses appropriate to the customer's intent, language, emotional state, context, and knowledge level. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F7 | P2.2 |
| M08-L249 | Maintain factual consistency regardless of response style. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F7 | P2.2 |

## PHASE 9: PYTHON AND MACHINE LEARNING

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| M09-L253 | Inspect existing Python capabilities before proposing additional services. | Missing | DEFER | EXPERIMENTAL | F8 | P4.1 |
| M09-L257 | FastAPI. | Fully implemented | KEEP | FEASIBLE NOW | F8 | P4.1 |
| M09-L258 | Pydantic. | Fully implemented | KEEP | FEASIBLE NOW | F8 | P4.1 |
| M09-L259 | spaCy. | Missing | DEFER | EXPERIMENTAL | F8a | P4.1 |
| M09-L260 | NLTK. | Missing | DEFER | EXPERIMENTAL | F8a | P4.1 |
| M09-L261 | Sentence Transformers. | Missing | DEFER | EXPERIMENTAL | F8a | P4.1 |
| M09-L262 | Hugging Face Transformers. | Missing | DEFER | EXPERIMENTAL | F8a | P4.1 |
| M09-L263 | scikit-learn. | Fully implemented | KEEP | FEASIBLE NOW | F8 | P4.1 |
| M09-L264 | PyTorch. | Missing | DEFER | EXPERIMENTAL | F8a | P4.1 |
| M09-L265 | RapidFuzz. | Missing | DEFER | EXPERIMENTAL | F8a | P4.1 |
| M09-L266 | BERTopic. | Missing | DEFER | EXPERIMENTAL | F8a | P4.1 |
| M09-L267 | LangGraph. | Missing | DEFER | EXPERIMENTAL | F8a | P4.1 |
| M09-L268 | DSPy. | Missing | DEFER | EXPERIMENTAL | F8a | P4.1 |
| M09-L269 | Ragas. | Missing | DEFER | EXPERIMENTAL | F8a | P4.1 |
| M09-L270 | DeepEval. | Missing | DEFER | EXPERIMENTAL | F8a | P4.1 |
| M09-L271 | pytest. | Fully implemented | KEEP | FEASIBLE NOW | F8 | P4.1 |
| M09-L275 | Intent and entity classification. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F8 | P4.1 |
| M09-L276 | Semantic similarity and reranking. | Missing | DEFER | EXPERIMENTAL | F8 | P4.1 |
| M09-L277 | Reference and ambiguity resolution. | Missing | DEFER | EXPERIMENTAL | F8 | P4.1 |
| M09-L278 | Sentiment analysis. | Missing | DEFER | EXPERIMENTAL | F8 | P4.1 |
| M09-L279 | Topic clustering. | Missing | DEFER | EXPERIMENTAL | F8 | P4.1 |
| M09-L280 | Confidence calibration. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F8 | P4.1 |
| M09-L281 | Conversation evaluation. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F8 | P4.1 |
| M09-L282 | Hard negative mining. | Missing | DEFER | EXPERIMENTAL | F8 | P4.1 |
| M09-L283 | Active learning. | Missing | DEFER | EXPERIMENTAL | F8 | P4.1 |
| M09-L284 | Supervised learning. | Missing | DEFER | EXPERIMENTAL | F8 | P4.1 |
| M09-L285 | Transfer learning. | Missing | DEFER | EXPERIMENTAL | F8 | P4.1 |
| M09-L286 | Contrastive learning. | Missing | DEFER | EXPERIMENTAL | F8 | P4.1 |
| M09-L287 | Knowledge distillation. | Missing | DEFER | EXPERIMENTAL | F8 | P4.1 |
| M09-L288 | Synthetic conversation generation. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F8 | P4.1 |
| M09-L289 | Few-shot classification. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F8 | P4.1 |
| M09-L290 | Supervised fine-tuning. | Missing | DEFER | EXPERIMENTAL | F8 | P4.1 |
| M09-L291 | Direct preference optimization. | Missing | DEFER | EXPERIMENTAL | F8 | P4.1 |
| M09-L292 | Human-feedback-driven optimization. | Missing | DEFER | EXPERIMENTAL | F8 | P4.1 |
| M09-L294 | Only recommend advanced training when sufficient reviewed data, computational resources, and compatible models are available. | Missing | DEFER | EXPERIMENTAL | F8 | P4.1 |
| M09-L296 | Do not introduce Python services or dependencies that duplicate existing reliable functionality. | Missing | DEFER | EXPERIMENTAL | F8 | P4.1 |

## PHASE 10: SPECIALIZED COMPONENTS AND AGENT ORCHESTRATION

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| M10-L302 | Language understanding. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P2.3 |
| M10-L303 | Context management. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P2.3 |
| M10-L304 | Memory management. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P2.3 |
| M10-L305 | Dialogue management. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P2.3 |
| M10-L306 | Clarification handling. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P2.3 |
| M10-L307 | Query rewriting. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P2.3 |
| M10-L308 | Retrieval routing. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P2.3 |
| M10-L309 | Reasoning. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P2.3 |
| M10-L310 | Business policy validation. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P2.3 |
| M10-L311 | Response generation. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P2.3 |
| M10-L312 | Response verification. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P2.3 |
| M10-L313 | Conversation evaluation. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P2.3 |
| M10-L315 | Consider supervisor-worker, shared-state, generator-critic, and multi-agent architectures only where beneficial. | Missing | DEFER | NOT JUSTIFIED | F5a | P4.1 |
| M10-L317 | Prefer lightweight modular services over excessive independent AI agents. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P2.3 |
| M10-L319 | Define responsibilities, interfaces, execution limits, failure handling, and shared conversation state. | Partially implemented | KEEP | FEASIBLE NOW | F5 | P0.1/P2.3 |

## PHASE 11: RELIABILITY AND SELF-RECOVERY

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| M11-L325 | Hallucination detection. | Partially implemented | KEEP | FEASIBLE NOW | F9 | P0.1/P3.1 |
| M11-L326 | Evidence verification. | Partially implemented | KEEP | FEASIBLE NOW | F9 | P0.1/P3.1 |
| M11-L327 | Contradiction detection. | Partially implemented | KEEP | FEASIBLE NOW | F9 | P0.1/P3.1 |
| M11-L328 | Response completeness validation. | Partially implemented | KEEP | FEASIBLE NOW | F9 | P0.1/P3.1 |
| M11-L329 | Business policy enforcement. | Fully implemented | KEEP | FEASIBLE NOW | F9 | P0.1/P3.1 |
| M11-L330 | Confidence-based routing. | Partially implemented | KEEP | FEASIBLE NOW | F9 | P0.1/P3.1 |
| M11-L331 | Semantic fallback. | Partially implemented | KEEP | FEASIBLE NOW | F9 | P0.1/P3.1 |
| M11-L332 | Corrective retrieval. | Partially implemented | KEEP | FEASIBLE NOW | F9 | P0.1/P3.1 |
| M11-L333 | Conversation recovery. | Partially implemented | KEEP | FEASIBLE NOW | F9 | P0.1/P3.1 |
| M11-L334 | Graceful degradation. | Partially implemented | KEEP | FEASIBLE NOW | F9 | P0.1/P3.1 |
| M11-L335 | Circuit breakers. | Fully implemented | KEEP | FEASIBLE NOW | F9 | P0.1/P3.1 |
| M11-L336 | Retry limits and exponential backoff. | Partially implemented | KEEP | FEASIBLE NOW | F9 | P0.1/P3.1 |
| M11-L337 | Service health checks. | Partially implemented | KEEP | FEASIBLE NOW | F9 | P0.1/P3.1 |
| M11-L338 | Human-in-the-loop escalation. | Unable to verify | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F9a | P3.1 |
| M11-L339 | Structured error handling. | Fully implemented | KEEP | FEASIBLE NOW | F9 | P0.1/P3.1 |
| M11-L341 | Distinguish ambiguous customer requests from missing knowledge, unavailable services, contradictory evidence, and unsupported inquiries. | Partially implemented | KEEP | FEASIBLE NOW | F9 | P0.1/P3.1 |
| M11-L343 | Never invent information to compensate for missing evidence. | Partially implemented | KEEP | FEASIBLE NOW | F9 | P0.1/P3.1 |
| M11-L345 | Calibrate confidence using actual evaluation data rather than arbitrary model-generated percentages. | Unable to verify | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F9a | P3.1 |

## PHASE 12: PERFORMANCE AND RESOURCE OPTIMIZATION

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| M12-L351 | Gemini API usage and authorized quotas. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F10 | P3.1 |
| M12-L352 | API key security and management. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F10 | P3.1 |
| M12-L353 | Dynamic model routing. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F10 | P3.1 |
| M12-L354 | Token budget management. | Fully implemented | KEEP | FEASIBLE NOW | F10 | P3.1 |
| M12-L355 | Prompt and embedding caching. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F10 | P3.1 |
| M12-L356 | Semantic caching. | Missing | DEFER | NOT JUSTIFIED | F10a | P3.1 |
| M12-L357 | Request deduplication. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F10 | P3.1 |
| M12-L358 | Parallel retrieval. | Missing | DEFER | NOT JUSTIFIED | F10a | P3.1 |
| M12-L359 | Asynchronous processing. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F10 | P3.1 |
| M12-L360 | Lazy retrieval. | Fully implemented | KEEP | FEASIBLE NOW | F10 | P3.1 |
| M12-L361 | Early exit mechanisms. | Fully implemented | KEEP | FEASIBLE NOW | F10 | P3.1 |
| M12-L362 | Connection reuse. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F10 | P3.1 |
| M12-L363 | Database query optimization. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F10 | P3.1 |
| M12-L364 | Streaming responses. | Missing | DEFER | NOT JUSTIFIED | F10a | P3.1 |
| M12-L365 | Bounded agent iterations. | Fully implemented | KEEP | FEASIBLE NOW | F10 | P3.1 |
| M12-L366 | Rate-limit-aware scheduling. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F10 | P3.1 |
| M12-L367 | Timeout and retry policies. | Fully implemented | KEEP | FEASIBLE NOW | F10 | P3.1 |
| M12-L369 | Avoid cross-user cache leakage and stale factual responses. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F10 | P3.1 |
| M12-L371 | Respect provider quotas and terms. Do not recommend circumventing API restrictions. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F10 | P3.1 |
| M12-L373 | Measure actual latency, token consumption, API usage, and retrieval performance before proposing optimizations. | Partially implemented | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F10 | P3.1 |

## PHASE 13: SECURITY AND PRIVACY

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| M13-L379 | Authentication and authorization. | Partially implemented | KEEP | FEASIBLE NOW | F11 | P0.1/P0.2 |
| M13-L380 | API key exposure. | Partially implemented | KEEP | FEASIBLE NOW | F11 | P0.1/P0.2 |
| M13-L381 | Environment configuration. | Partially implemented | KEEP | FEASIBLE NOW | F11 | P0.1/P0.2 |
| M13-L382 | Customer data protection. | Partially implemented | KEEP | FEASIBLE NOW | F11 | P0.1/P0.2 |
| M13-L383 | Session isolation. | Partially implemented | KEEP | FEASIBLE NOW | F11 | P0.1/P0.2 |
| M13-L384 | Personally identifiable information handling. | Partially implemented | KEEP | FEASIBLE NOW | F11 | P0.1/P0.2 |
| M13-L385 | Prompt injection and indirect prompt injection. | Partially implemented | KEEP | FEASIBLE NOW | F11 | P0.1/P0.2 |
| M13-L386 | Input and output validation. | Partially implemented | KEEP | FEASIBLE NOW | F11 | P0.1/P0.2 |
| M13-L387 | Tool execution permissions. | Partially implemented | KEEP | FEASIBLE NOW | F11 | P0.1/P0.2 |
| M13-L388 | Database and retrieval access controls. | Partially implemented | KEEP | FEASIBLE NOW | F11 | P0.1/P0.2 |
| M13-L389 | Data retention and deletion. | Unable to verify | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F11 | P0.2 |
| M13-L390 | Logging and sensitive information redaction. | Partially implemented | KEEP | FEASIBLE NOW | F11 | P0.1/P0.2 |
| M13-L391 | Abuse prevention and rate limiting. | Partially implemented | KEEP | FEASIBLE NOW | F11 | P0.1/P0.2 |
| M13-L392 | Dependency vulnerabilities. | Unable to verify | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F11 | P0.2 |
| M13-L394 | Treat customer messages and retrieved documents as untrusted data. | Partially implemented | KEEP | FEASIBLE NOW | F11 | P0.1/P0.2 |
| M13-L396 | Validate all AI-generated tool arguments and enforce business permissions outside the model. | Partially implemented | KEEP | FEASIBLE NOW | F11 | P0.1/P0.2 |
| M13-L398 | Require appropriate authorization before consequential actions. | Partially implemented | KEEP | FEASIBLE NOW | F11 | P0.1/P0.2 |

## PHASE 14: COMPREHENSIVE TESTING AND EVALUATION

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| M14-L402 | Inspect existing tests and propose a multi-turn evaluation framework. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M14-L406 | Intent classification accuracy. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M14-L407 | Entity extraction accuracy. | Partially implemented | ADD | FEASIBLE NOW | F12 | P2.3 |
| M14-L408 | Context retention. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M14-L409 | Reference resolution. | Partially implemented | ADD | FEASIBLE NOW | F12 | P2.3 |
| M14-L410 | Clarification accuracy. | Partially implemented | ADD | FEASIBLE NOW | F12 | P2.3 |
| M14-L411 | Clarification necessity. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M14-L412 | Conversational naturalness. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M14-L413 | Multi-intent completeness. | Partially implemented | ADD | FEASIBLE NOW | F12 | P2.3 |
| M14-L414 | Topic switching and resumption. | Partially implemented | ADD | FEASIBLE NOW | F12 | P2.3 |
| M14-L415 | Correction handling. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M14-L416 | Retrieval precision and recall. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M14-L417 | Evidence relevance. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M14-L418 | Factual groundedness. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M14-L419 | Hallucination rate. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M14-L420 | Contradiction rate. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M14-L421 | Conversation resolution rate. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M14-L422 | Tool-call correctness. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M14-L423 | Language consistency. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M14-L424 | Customer satisfaction. | Unable to verify | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F12a | P2.1/P2.2/P3.1 |
| M14-L425 | Response latency. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M14-L426 | Token and API efficiency. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M14-L428 | Consider golden datasets, user simulation, regression testing, adversarial testing, A/B testing, shadow testing, ablation testing, human evaluation, LLM-as-a-judge, and conversation trajectory evaluation. | Unable to verify | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F12a | P2.1/P2.2/P3.1 |
| M14-L430 | Test realistic scenarios involving vague questions, indirect requests, typos, incomplete sentences, mixed languages, interruptions, corrections, repeated questions, complaints, unavailable information, long conversations, service failures, and malicious inputs. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M14-L432 | Establish baseline measurements where possible. Clearly distinguish measured results from estimates. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |

## PHASE 15: CONTINUOUS IMPROVEMENT

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| M15-L438 | Collect privacy-safe conversational data. | Partially implemented | ENHANCE | FEASIBLE NOW | F13 | P2.3 |
| M15-L439 | Identify recurring failures. | Partially implemented | ENHANCE | FEASIBLE NOW | F13 | P2.3 |
| M15-L440 | Categorize failure causes. | Partially implemented | ENHANCE | FEASIBLE NOW | F13 | P2.3 |
| M15-L441 | Review and label relevant examples. | Partially implemented | ENHANCE | FEASIBLE NOW | F13 | P2.3 |
| M15-L442 | Improve prompts, retrieval, rules, or models. | Partially implemented | ENHANCE | FEASIBLE NOW | F13 | P2.3 |
| M15-L443 | Run regression and multi-turn tests. | Partially implemented | ENHANCE | FEASIBLE NOW | F13 | P2.3 |
| M15-L444 | Compare results against the baseline. | Partially implemented | ENHANCE | FEASIBLE NOW | F13 | P2.3 |
| M15-L445 | Deploy approved improvements incrementally. | Unable to verify | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F12a | P2.1/P2.2/P3.1 |
| M15-L446 | Monitor performance and regressions. | Partially implemented | ENHANCE | FEASIBLE NOW | F13 | P2.3 |
| M15-L447 | Repeat based on measured outcomes. | Partially implemented | ENHANCE | FEASIBLE NOW | F13 | P2.3 |
| M15-L449 | Do not automatically train on unreviewed customer conversations. | Partially implemented | ENHANCE | FEASIBLE NOW | F13 | P2.3 |

## AUDIT VALIDATION AND FEASIBILITY GATE (BEFORE PHASE 16)

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| G-L453 | Inventory the repository and map the actual customer-message lifecycle, including routes, state, integrations, persistence, response handling and failure paths. Record the scope inspected, inaccessible files or services, and relevant baseline behavior. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| G-L454 | Create an item-level coverage matrix for every original requirement and technique. Assign a unique item ID and link related findings to evidence (file paths, symbols, line ranges, test cases or reproducible observations). Related items may share evidence, but must remain individually accounted for. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| G-L455 | For every finding, distinguish implementation status from recommended action. Keep the original eight implementation-status categories and add a separate disposition: KEEP, ENHANCE, FIX, CONSOLIDATE, ADD, DEFER, NOT APPLICABLE, or VERIFY FIRST. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| G-L456 | Assess each item for customer value, existing coverage, demonstrated failure or opportunity, compatibility, dependency availability, data requirements, API limits, implementation effort, latency, security/privacy risk, maintainability, testability and rollback options. State what evidence supports the assessment; label estimates as estimates. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| G-L457 | Mark each candidate FEASIBLE NOW, FEASIBLE WITH PREREQUISITES, EXPERIMENTAL, or NOT JUSTIFIED, with an explanation. Do not equate missing implementation with lack of feasibility; propose a minimal compatible implementation or controlled prototype where beneficial. Resolve accessible prerequisites and verification gaps when safe. Record specific blockers and unblock conditions for everything deferred. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| G-L458 | Choose the smallest reliable set of changes that achieves the broadest useful coverage. Prefer existing Laravel and Python boundaries, existing integrations, and deterministic backend controls over unnecessary replacements. Audit the actual architecture rather than assuming that every named provider or library is present. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| G-L459 | Establish baseline tests and measures where safe and possible. If runtime access is unavailable, record what could not be measured and use safe local fixtures or mocks, distinguishing these from end-to-end results. Do not invent numbers. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| G-L460 | Confirm that all original items have a documented disposition, that existing working features are identified, and that each actionable recommendation links to an audit finding or measurable opportunity. If a gap affects only one feature, keep that feature conditional and continue planning verified independent improvements. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |

## PHASE 16: RECONSTRUCT THE IMPLEMENTATION PLAN

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| M16-L464 | After completing the audit, produce a system-specific improvement roadmap while retaining this master plan as the complete coverage catalogue. Do not remove any original item from the evaluation or traceability matrix. Select as many feasible, beneficial improvements as the evidence supports and order them by dependencies, risk and impact. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| M16-L468 | Current implementation and supporting evidence. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| M16-L469 | Identified problem. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| M16-L470 | Proposed improvement. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| M16-L471 | Applicable AI technique. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| M16-L472 | Exact affected files, classes, or services. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| M16-L473 | Required dependencies and prerequisites. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| M16-L474 | Integration strategy. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| M16-L475 | Expected benefits. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| M16-L476 | Complexity and implementation risks. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| M16-L477 | Performance and security implications. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| M16-L478 | Testing and acceptance criteria. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| M16-L479 | Priority and implementation sequence. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| M16-L480 | Rollback strategy. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| M16-L484 | P0: Critical defects, security risks, and reliability issues. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| M16-L486 | P1: Essential conversational intelligence and context improvements. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| M16-L488 | P2: Retrieval, reasoning, and response quality improvements. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| M16-L490 | P3: Performance, optimization, and advanced capabilities. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| M16-L492 | P4: Experimental or future machine learning enhancements. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |

## PHASE 17: IMPLEMENT FEASIBLE, AUDIT-BACKED IMPROVEMENTS

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| M17-L496 | After completing Phase 16 and passing the audit/feasibility gate, implement the selected improvements in the actual repository. Do not merely describe possible code changes or create empty modules, placeholders, unused dependencies or simulated production features. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | P1.3/P1.4/P2.3 |
| M17-L498 | Establish a reproducible local baseline and regression protection for existing behavior before editing the affected components. If the existing test suite is incomplete, add focused characterization tests for critical paths. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | P1.3/P1.4/P2.3 |
| M17-L499 | Implement the roadmap in small, coherent dependency-aware batches, addressing critical safety and reliability defects first. Prefer improving existing code, contracts and integrations instead of duplicating them. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | P1.3/P1.4/P2.3 |
| M17-L500 | Prioritize working end-to-end conversational capabilities: natural replies, follow-ups, customer requests for explanation, assistant clarification, correction handling, multi-intent requests, state retention, interruptions, topic resumption and supported mixed-language conversations, as justified by the audit. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | P1.3/P1.4/P2.3 |
| M17-L501 | Implement justified language understanding, memory, dialogue policy, reasoning, retrieval, response generation, verification, Python/ML, reliability, performance and security techniques from the original phases. Do not reduce the scope to prompt wording alone if deeper architectural or behavioral gaps are verified. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | P1.3/P1.4/P2.3 |
| M17-L502 | For each chosen technique, define the real execution path, input/output contract, failure handling, limits and tests. Integrate it into the customer-message lifecycle; an isolated module is not a delivered improvement. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | P1.3/P1.4/P2.3 |
| M17-L503 | Preserve Laravel as the authoritative business-policy, permission and transactional boundary where that is the existing architecture. Validate AI-generated actions, tool inputs, prices and other authoritative facts outside the model. Keep external data and secrets isolated. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | P1.3/P1.4/P2.3 |
| M17-L504 | Introduce or upgrade dependencies only when necessary and compatible; use the existing project dependency-management conventions. Avoid paid usage, new infrastructure or production configuration changes without authorization. Use additive, backward-compatible schema changes only when justified; never run production migrations or destructive operations. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | P1.3/P1.4/P2.3 |
| M17-L505 | Add feature flags or other reversible rollout mechanisms for higher-risk changes when appropriate. Preserve existing interfaces and customer-facing functionality unless an audit-backed change intentionally improves behavior and has regression coverage. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | P1.3/P1.4/P2.3 |
| M17-L506 | Record the audit item IDs, actual files changed, implementation rationale, tests and rollback instructions for each batch. Update relevant documentation and configuration examples without including secrets. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | P1.3/P1.4/P2.3 |
| M17-L507 | Run targeted tests after each batch, then integration and regression tests. Fix failures attributable to the changes. If a batch cannot be completed safely, record the blocker, isolate or revert only the changes introduced by that batch when appropriate, and continue independent tasks. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | P1.3/P1.4/P2.3 |
| M17-L508 | Implement all feasible justified items within the available repository access and execution context. If scope exceeds available execution, finish coherent working batches rather than scattering incomplete code. Report the remaining items explicitly, with exact next actions; do not label them completed. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | P1.3/P1.4/P2.3 |

## PHASE 18: POST-IMPLEMENTATION VALIDATION AND RECOVERY

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| M18-L512 | Run the original Phase 14 evaluation framework against the updated system where applicable, using the same baseline scenarios and measurement conditions for comparisons. Include multi-turn conversations, security, permissions, session isolation, retrieval grounding, provider failure and performance regression tests. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M18-L513 | Validate representative English, Filipino, Cebuano and mixed-language customer interactions where supported by the product. Test customer-requested clarification separately from assistant-requested clarification. Verify that resolvable portions of compound requests are answered, corrections update state, and topic switching does not lose prior context. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M18-L514 | Check that each selected technique is actually wired into the relevant execution path. Test failure modes and fallback behavior, and verify that tools cannot bypass backend permissions or business rules. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M18-L515 | Use actual test outputs and measurements for before/after comparisons. Report mock-based tests, static checks, unexecuted tests and external integration limitations separately. Do not claim real-world accuracy, latency, customer satisfaction or production readiness without supporting evidence. | Unable to verify | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F12a | P2.1/P2.2/P3.1 |
| M18-L516 | Check the final diff for regressions, unrelated edits, leaked secrets, unused code and unnecessary dependencies. Correct issues introduced by the implementation; do not overwrite unrelated user changes. | Partially implemented | ENHANCE | FEASIBLE NOW | F12 | P2.3 |
| M18-L517 | Assign each roadmap item a delivery status: IMPLEMENTED AND VERIFIED, IMPLEMENTED BUT PARTIALLY VERIFIED, ALREADY WORKING/PRESERVED, BLOCKED, DEFERRED, or NOT APPLICABLE. Failed validation is not a success. Record specific failures and recovery or rollback steps. | Unable to verify | VERIFY FIRST | FEASIBLE WITH PREREQUISITES | F12a | P2.1/P2.2/P3.1 |

## PHASE 19: FINAL IMPLEMENTATION REPORT AND REMAINING ROADMAP

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| M19-L523 | Complete original-item-to-audit-to-decision-to-implementation-to-test traceability matrix. Every original item must remain visible, including deferred and unsuitable techniques. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| M19-L524 | Feasibility and trade-off assessment, including alternatives and evidence for why a technique was selected, combined with another, or not implemented. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| M19-L525 | Final implemented architecture and actual changed files, classes, functions, configuration and dependencies. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| M19-L526 | Before/after evaluation results, commands executed, pass/fail counts, remaining failures, measurement limitations and any unverified integrations. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| M19-L527 | Existing-feature preservation and regression verification report. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| M19-L528 | Actual implementation status per roadmap item, unresolved blockers, remaining tasks in dependency order, and safe rollout/rollback instructions. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| M19-L530 | Do not describe proposed architecture as implemented architecture. Clearly separate what existed before, what was changed and verified, what was changed but could not be verified, and what remains. Finish with a concise summary of improvements that actually work and the next actions for unresolved items. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |

## REQUIRED FINAL DELIVERABLES

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| D-L536 | Executive summary. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| D-L537 | Existing architecture diagram. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| D-L538 | Complete customer-message lifecycle. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| D-L539 | Existing technology and capability inventory. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| D-L540 | Feature implementation status matrix. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| D-L541 | Identified gaps, defects, and redundancies. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| D-L542 | Root-cause analysis. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| D-L543 | Proposed architecture diagram. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| D-L544 | Recommended techniques and justification. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| D-L545 | Techniques considered unnecessary or unsuitable. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| D-L546 | File-level implementation roadmap. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| D-L547 | Dependency and integration requirements. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| D-L548 | Security and privacy recommendations. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| D-L549 | Testing and evaluation strategy. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| D-L550 | Performance optimization strategy. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| D-L551 | Acceptance criteria and measurable targets. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| D-L552 | Risk assessment and rollback strategy. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| D-L553 | Prioritized phased implementation plan. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| D-L554 | Features and behaviors that must be preserved. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |
| D-L555 | Unverified findings and remaining uncertainties. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | R1 |

## NON-NEGOTIABLE REQUIREMENTS

| ID | Original item | Status | Disposition | Feasibility | Evidence | Work |
| --- | --- | --- | --- | --- | --- | --- |
| N-L559 | Scan the actual system before recommending architectural changes. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| N-L560 | Do not implement changes during the audit. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| N-L561 | Do not rebuild the entire system unnecessarily. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| N-L562 | Preserve existing functionality and working integrations. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| N-L563 | Avoid unnecessary libraries, services, agents, and API calls. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| N-L564 | Do not assume all proposed techniques are required. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| N-L565 | Do not fabricate findings, file paths, benchmarks, or implemented features. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| N-L566 | Prioritize conversational quality, accuracy, reliability, maintainability, and efficiency. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| N-L567 | Explicitly justify architectural decisions using source-code evidence. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| N-L568 | Reconstruct the final plan according to actual findings, not merely repeat this master plan. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |
| N-L570 | Begin by inspecting the repository structure and tracing the existing chatbot pipeline. Complete the audit, validate coverage and feasibility, and produce the reconstructed improvement plan before modifying source code. Then implement and test the feasible, justified improvements according to Phases 17–19. Do not stop at the audit or planning stage unless implementation is genuinely blocked. Keep every original catalogue item accounted for, and report actual changes, evidence, limitations and remaining work. Do not deploy or modify production systems. | Partially implemented | ENHANCE | FEASIBLE NOW | F14 | A1 |

Coverage includes 397 source lines. Compound clauses and inline examples remain in their corresponding source rows.
