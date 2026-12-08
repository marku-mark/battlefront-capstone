# Handoff

- [x] P1. The local database worker configuration points at `default`. The old `payments` queue has 6,461 jobs for four unmatched test inbox events and `chatbot-indexing` has 3,264 catalog projection jobs. The 37 historical failures are catalog projection failures on `default`.
- [x] P2. Added a five-minute uniqueness lock per inbox record. The database queue regression reproduced three queued jobs before the fix. Tests cover two distinct inbox IDs and a retry after the first job finishes.
- [x] P3. A bounded Laravel worker drained all 6,461 legacy `payments` jobs. Running `php artisan schedule:test --name=paymongo-webhook-inbox-recovery --no-interaction` added four events to `default`, and a bounded default worker processed all four. The last database check showed zero jobs on either queue, all four test events still unmatched, zero PayMongo flows, and no new failed jobs. Continuous worker and scheduler operation and cloud deployment were outside this local smoke test.
- [x] P4. Bounded both PayMongo scheduler locks to five minutes and released the confirmed local stale lock for overdue reconciliation. `php artisan schedule:test --name=paymongo:reconcile-overdue --no-interaction` completed successfully, and subsequent schedule and database checks confirmed the lock was released.

- [x] P5. `chatbot:diagnostics` now identifies the configured default and reports ready, delayed, and reserved jobs on every other populated queue in the same database table. Observed the live legacy backlog and the zero default count during the drain. The regression first failed against the previous command and then passed in the final 59-test run.
- [x] P6. The read-only Qdrant fallback audit confirmed 654 current catalog records and nine current FAQ records, with zero missing or stale records. Local primary revisions were current. Drained all 3,264 redundant catalog jobs through a worker limited to `chatbot-indexing` with `CHATBOT_AI_SYNC_ENABLED=false` set for that process. The worker exited successfully. The final database check found zero pending jobs, zero pending or failed projections, and 37 historical failed jobs. Normal local configuration still enables catalog synchronization.

All plan items complete.

The payment and worker run passed 231 tests with four skipped. The queue diagnostics follow-up used `php artisan test --compact --parallel --processes=4 tests/Feature --filter='DefaultQueueRoutingTest|ChatbotEvaluationTest|ChatbotPerformanceTest|ChatbotVectorIndexRepairTest|DevProcessesTest'` and passed all 59 tests. Pint, `git diff --check`, and `graphify update .` completed.

The requested full Laravel suite ran with `php artisan test --compact --parallel --processes=6` and finished with 6,595 passed, 41 skipped, zero failures, and 251,687 assertions. The queue diagnostics test name also matches the existing MySQL CI filter, verified with test discovery.
