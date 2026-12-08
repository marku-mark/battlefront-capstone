# PayMongo audit and queue repair

- P1. Keep the environment default queue and give inbox and flow dispatches atomic, five-minute claims independent of business retry timing. Recover failed dispatches, reject stale deliveries, bound unmatched event retries, and honor provider cooldowns.
- P2. Validate event-to-flow binding and flag conflicting paid evidence through the existing administrator exception workflow. Preserve idempotent payment confirmation and require provider closure before replacement or stock release.
- P3. Reconcile the selected historical flow using its own provider reference. Replay only an eligible existing checkout creation operation with the original fingerprint and idempotency key.
- P4. Add read-only payment recovery diagnostics and update the default-queue and current payment scope guidance.
- P5. Verify focused and full suites, scheduling, formatting, and the graph. Record Linux termination and Cloud smoke checks that require their own environments.
