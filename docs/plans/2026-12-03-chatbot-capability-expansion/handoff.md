# Handoff

- [x] P1 - The existing offline evaluation and language baseline passed all 47 tests. The new dialogue baseline reproduced failures in repeated-subject budget handling and shorthand shopping after a support interruption.
- [x] P2 - Added casual-prefix handling, shortened request parsing, and price-context correction of compact amounts. Model identifiers and inclusive/exclusive price bounds remain intact.
- [x] P3 - Kept pending shopping intent when the customer repeats its family and subtype with a budget. Added resumption of pending public shopping after a topic switch using only known catalog scope.
- [x] P4 - Allowed mixed public replies to answer a verified branch or support question alongside a pending shopping clarification. Kept existing support facts and privacy boundaries.
- [x] P5 - Verified focused clarification without cards or shopping actions across supported reply paths, including model clarification recovery and local fallback.
- [ ] P6 - Automated verification passed. Human review of naturalness and regional wording remains open. Review representative web and mobile exchanges in each supported language and verify a focused question when a detail matters, verified facts, and cards only on ready sections.

## Verification

- php artisan test --compact --parallel --processes=4 --filter=Chatbot passed 1,735 tests and 7,592 assertions on the final rerun. The preceding run had one provider-budget test failure; the focused rerun and final suite both passed that test.
- The focused shopping clarification and failure review suites passed 36 tests and 214 assertions.
- Pint and targeted PHPStan passed.
- The offline dialogue case verified that the malformed amount resolves to a strict PHP 10,000 ceiling and preserves the recommendation until the intended use arrives.
