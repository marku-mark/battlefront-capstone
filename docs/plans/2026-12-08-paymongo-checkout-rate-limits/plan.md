# PayMongo checkout rate limits

- P1. Reproduce a Battlefront payment retry throttled by unrelated requests and a provider 429 retried too early.
- P2. Isolate the payment retry limiter. Apply the provider cooldown to checkout creation recovery, preserving the existing operation and idempotency key.
- P3. Verify the payment, queue, and route regressions. Record the deployed verification still needed.
