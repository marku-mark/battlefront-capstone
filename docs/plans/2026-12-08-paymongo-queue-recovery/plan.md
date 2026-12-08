# PayMongo queue recovery

- P1. Inspect the local queue, scheduler, and webhook inbox. Identify the stranded jobs and check worker routing.
- P2. Prevent the webhook scheduler from enqueueing a duplicate while the same inbox event is already queued or processing. Verify that an unmatched event can still be retried after the job finishes.
- P3. Recover the local legacy payment backlog through the normal worker and verify the remaining queue state. Record the catalog projection backlog and any external replay approval needed.
- P4. Verify and release the stale PayMongo reconciliation scheduler lock locally. Bound the expiry of both PayMongo scheduler locks and verify that an interrupted task can run again.
- P5. Report non-default database queue backlogs in the existing diagnostics command and verify the configured queue totals still work.
- P6. Audit the fallback catalog index and recover the legacy catalog queue while preserving any unresolved work and the failed-job history.
