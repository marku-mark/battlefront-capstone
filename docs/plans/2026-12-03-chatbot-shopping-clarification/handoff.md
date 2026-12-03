# Handoff

- [x] P1 - Added validated shopping goals, exact host references, and candidate missing inputs to intent understanding. Local requests use the same decision contract.
- [x] P2 - Added a shared decision before product selection. Exact facts and browsing can answer directly. Compatibility recommendations use approved model facts and existing PHP checks.
- [x] P3 - Reused bounded conversation context for partial answers, budget changes, host references, explicit browsing, and pending compound sections.
- [x] P4 - Added per-section outcomes to the shared reply presentation. Unresolved sections hide cards, result references, and shopping actions while independent ready sections can still answer.
- [ ] P5 - Automated verification passed. Human review of the phrasing and regional-language fluency remains open. In web and mobile, review a vague recommendation, a partial answer, an explicit browse request, and a compatibility request with missing evidence. Expect only ready or browse sections to show cards.

## Automated verification

- php artisan test --compact --parallel --processes=4 --filter=Chatbot passed 1,729 tests and 7,544 assertions.
- php artisan test --compact --parallel --processes=4 '--filter=ChatbotShopping|ChatbotDialogueReply|ChatbotCatalogParameters|ChatbotCompoundSearch' passed 198 tests and 1,031 assertions after the final browse-priority refinement.
- vendor/bin/pint --dirty --format agent passed.
- PHPStan passed on the affected application files.
- graphify update . completed.
