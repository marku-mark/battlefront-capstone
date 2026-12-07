# Handoff

- [x] P1. Scheduled webhook recovery, projection retries, and the development listener now inherit the configured queue.
- [x] P2. All 91 targeted tests passed with `php artisan test --compact --parallel --processes=4 tests/Feature --filter='DefaultQueueRoutingTest|DevProcessesTest|AiRetrievalTest|ChatbotEmbeddingFallbackTest|PayMongoWebhookTest'`. Pint passed with `php vendor/bin/pint --dirty --format agent`.
- [x] P3. `graphify update .` refreshed the code graph. `git diff --check` reported no whitespace errors.

All plan items complete.

## Laravel Cloud cutover

In the environment canvas, confirm there is one managed queue and it is the environment default. Keep scheduled tasks enabled so webhook inbox recovery can enqueue work. With a self-managed database queue, run one `php artisan queue:work --tries=3 --timeout=60` background process using the environment's default connection and queue.

Check any previously used queue before removing its worker or switching backends. Wait for its queued, delayed, and in-flight work to drain. A deployment routes future dispatches through the default but does not transfer jobs already stored on an old queue.

If chatbot indexing is enabled, a quota reset can defer projection jobs beyond a standard managed queue's 15-minute per-job delay limit. The database-backed worker supports those existing delays. [Laravel Cloud managed queues](https://laravel.com/cloud/docs/queues)
