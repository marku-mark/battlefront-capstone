# System-aligned decisions and test credential setup

Updated 2026-12-08. This runbook describes the current test-mode integration and operational checks.

## Where to put test credentials

Use the existing project-root `.env` at `C:\Users\mark\Desktop\battlefront-capstone\.env`. The file exists, matches the repository `.gitignore`, and is not tracked. Its contents were not printed or read for this preparation. Add these project-selected variable names locally, filling the values privately:

```dotenv
PAYMONGO_ENABLED=false
PAYMONGO_MODE=test
PAYMONGO_SECRET_KEY=
PAYMONGO_PUBLIC_KEY=
PAYMONGO_WEBHOOK_SECRET=
```

### Enable flag and recovery contract

`PAYMONGO_ENABLED=false` blocks new gateway checkout creation and method switches into PayMongo. It must not disable signature verification, durable webhook receipt, status retrieval, reconciliation, or closure for already issued flows. Disabling a method follows the same rule. Keep recovery credentials available while those flows remain unresolved; missing credentials must produce a visible blocked recovery condition, never a paid/cancelled decision or stock release. Each operation validates only its required credentials; unrelated application boot must not require payment keys. Test mode rejects live credentials and live events. A mode/secret change requires a separately reviewed drain plan.

Acceptance must cover disabling new starts while a payment is in flight, subsequent verified success, duplicate delivery, reconciliation and safe closure. Flag changes alone never invalidate a provider URL or refund money.

Battlefront reads these variables through `config/services.php`. Set `PAYMONGO_ENABLED=false` until the environment is ready for new test checkouts.

- Obtain the test API keys from the PayMongo Dashboard Developers/API Keys area in test mode. The secret key starts with `sk_test_`; a public test key starts with `pk_test_`. Put them only in the corresponding local entries. Hosted Checkout is server-created; do not expose a secret to Vue or mobile code. Keep a public key private in server configuration until a verified banking operation specifically requires client use.
- `PAYMONGO_WEBHOOK_SECRET` is the signing secret belonging to the separately configured test webhook endpoint. It is not the API secret key. Leave it empty until an authorized test endpoint exists; the handler rejects requests when the signing secret is missing.
- Do not paste keys into chat, documentation, `.env.example`, committed files or `VITE_*` variables. Do not run commands that print `.env`, service configuration or authorization headers. A test key is still a credential.
- Do not add credentials to the existing GCash/Maya account-number variables; those are historical manual-wallet instructions and must remain available to existing orders.
- Automated tests use synthetic keys and HTTP fakes.
- If local configuration was cached when implementation is ready, `php artisan config:clear` refreshes configuration on subsequent application boot. Restart long-running workers after credential/configuration changes. Do not print the loaded values to verify them; use boolean presence/mode checks. No cache/worker command was executed during preparation.

Official sources: [PayMongo authentication](https://docs.paymongo.com/reference/authentication), [testing](https://docs.paymongo.com/docs/payment-acceptance-testing), [webhook setup and signing](https://docs.paymongo.com/docs/developer-tools-webhook-setup-management). Laravel's [configuration guidance](https://laravel.com/docs/13.x/configuration#configuration-caching) explains why `env()` belongs in config files and cached configuration needs refresh.

## Verified local baseline

| Area                     | Inspected evidence                                                                                                                                                                              | Preparation decision                                                                                                                                                                            |
| ------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Runtime                  | Boost reports Laravel 13.30.1 and PHP 8.5; project instructions target PHP 8.4                                                                                                                  | Preserve PHP 8.4 compatibility; do not introduce 8.5-only syntax. Confirm deployment runtime separately.                                                                                        |
| Database                 | Read-only query reports MySQL 8.0.46, REPEATABLE-READ; orders/order_items/shipments/inventories/jobs/failed_jobs use InnoDB                                                                     | Design and validate concurrency against this existing MySQL baseline; SQLite alone is insufficient. No new database/dependency.                                                                 |
| Secrets                  | Root `.env` is ignored and untracked; `config/services.php` already maps external-service secrets                                                                                               | Use the environment contract above and the existing services configuration convention.                                                                                                          |
| Async | The local database queue defaults to a 90-second reservation timeout. | Jobs inherit the environment default connection and queue. |
| Payment jobs | The inbox job timeout is 30 seconds and the reconciliation job timeout is 60 seconds. | Keep both below the effective queue reservation timeout. |
| Scheduling | Both payment recovery tasks are registered every minute. | Enable one scheduler and confirm execution in each environment. |
| Authorization            | `docs/ADMINISTRATION_SETUP.md` and gated routes distinguish Owner, configurable Staff/Manager and technical IT                                                                                  | Business payment exceptions belong to Owner or appropriately permitted business staff. IT operates technical configuration but receives no blanket business payment privileges.                 |
| Refunds                  | `CustomerReturnController`, `HandleCustomerReturn`, customer_refunds/customer_refund_payments/customer_refund_payment_reviews and returns.record_payment/returns.reconcile routes already exist | Preserve existing manual refund records, independent review and reporting. No parallel refund subsystem or PayMongo automated refund API is introduced.                                         |

The local SQL checks selected only server metadata/storage engines, not customer rows or credentials. Deployment settings still require environment-specific confirmation.

## Resolved design choices within existing conventions

1. Extend existing order Actions/Services and server presenters for both web/API. Keep controllers thin. Reuse order locking, commercial snapshots, cancellation stock restoration, and fulfillment/sales rules. Persist payment origin so historical manual GCash/Maya continue to use their original rules.
2. Serialize recovery and closure with the order lock. Persist flow, attempt, operation, and inbox records. Keep provider calls outside retried database transactions.
3. Use existing exact decimal handling for commerce and explicit minor-unit conversion at the provider boundary. Reconcile the full saved payable amount including delivery. Preserve existing merchandise-only sales reports and verified-refund treatment; provider fee/net settlement must not overwrite either.
4. Recover checkout creation within the existing replay window using the original operation and request fingerprint. Retrieve provider state after ambiguous closure. Honor provider cooldowns before more calls.
5. Sweep due work every minute in batches of up to 100. Five-minute dispatch claims recover missed work. Unmatched inbox events back off after 1, 5, 15, and then 60 minutes until retained for review at 24 hours.
6. Preserve minimal verified payment identifiers, immutable state transitions and existing financial history without automatic deletion in the first release, following current history preservation. Do not persist full raw payloads or credentials. Any later financial-history retention/deletion policy requires explicit review; this choice is not a legal retention determination. Recovery must work from verified minimal data plus authenticated provider retrieval.
7. Reuse existing return/refund workflow for supported existing cases and external-payment reference/review recording where its rules allow. A cancellation without a return case must not fabricate a customer return or mark a refund verified. Keep it as a payment exception for Owner review; any new refund-case behavior needs explicit design scope. PayMongo automatic refunds remain excluded. Customer no-receipt confirmation does not remove internal refund evidence or independent review.
8. Reuse current business permissions when specifying operator actions; explicitly map new gateway reconciliation operations to an appropriate reviewed gate before exposing them. No new role is assumed. Keep technical secret management separate from refund verification. Use existing sanitized diagnostics for technical failures and reviewed business views for payment exceptions.
9. Keep banking in approved scope but disabled per bank until official authentication, amount, test availability, stale-link/closure and retry behavior is verified. There is no basis to invent a standalone bank cancellation endpoint. Keep pass-on fees off under the supplied AGENTS policy until the documented permissions/disclosures are confirmed.

## Official-guide checklist for later work

The `paymongo-api` skill must reopen the relevant official page before implementing its operation and record date, endpoint/version, credential type, request/response, error handling, limits, events and uncertainty in `01-official-sources.md` or the assigned design evidence. Use current PayMongo documentation, not copied SDK examples from unrelated frameworks.

- [Hosted Checkout](https://docs.paymongo.com/docs/payment-channels-hosted-checkout) and [channel concepts](https://docs.paymongo.com/docs/payment-channels-key-concepts): hosted URL, retry, session expiry, paid evidence and configured methods.
- [Direct Online Banking](https://docs.paymongo.com/docs/payment-acceptance-direct-online-banking): per-bank intent/method/attach/redirect flow, credential boundaries and limits; do not assume Checkout support.
- [Idempotency](https://docs.paymongo.com/reference/idempotent-requests): verify each mutation because the introduction and Notes differ about update support; preserve uncertainty beyond key expiry.
- [Testing](https://docs.paymongo.com/docs/payment-acceptance-testing): only documented test flows; use QR Ph test URL, not a real bank/wallet scan.
- [Webhook setup/signing](https://docs.paymongo.com/docs/developer-tools-webhook-setup-management): endpoint-specific secret, raw-body verification, correct environment. Register nothing during preparation.

## Remaining external evidence, with safe outcomes

Developer update: test keys and webhook setup are reported handled, and payment methods are confirmed by the developer for development/test mode only. Record these as supplied account prerequisites, not independently verified endpoint delivery or live activation. No actual key values or dashboard records were accessed. Do not repeatedly ask for keys or method approval; inspect only redacted/presence evidence during the authorized implementation test setup.

- Test keys and development-only method availability are reported ready by the developer. Validate presence/mode and the precise selected bank list during authorized test setup without exposing values or requesting the same approval again. Missing keys or unavailable methods still fail closed.
- Provider evidence must establish each banking route's safe lifecycle. If it cannot, that route remains unavailable rather than risking a duplicate charge or premature stock release.
- Webhook setup is reported handled by the developer. Actual signed delivery to the implemented receiver remains a later end-to-end acceptance check; registration alone does not prove application processing. No webhook registration or tunnel was performed by this preparation.
- Verify scheduled tasks and the environment default worker during deployment acceptance.
- Runtime Codex agent discovery remains to be demonstrated in the normal CLI session; documented roles/skills remain usable explicitly. No missing-home workaround or global configuration change is assumed.

These are account/environment/provider evidence requirements, not unanswered repository design choices. Do not report them as completed without evidence.

## Worker and scheduler checks

Check task registration and the backlog from the project root.

```powershell
php artisan schedule:list --no-interaction
php artisan paymongo:diagnostics --no-interaction
```

Confirm that `paymongo-webhook-inbox-recovery` and `paymongo:reconcile-overdue` are scheduled every minute. Diagnostics reports aggregate backlog age, review cases, flow exceptions, and dispatch failures.

For local tests, use the existing development launcher or run one worker and one scheduler in separate terminals.

```powershell
php artisan queue:work --sleep=1 --tries=3 --timeout=60 --no-interaction
php artisan schedule:work --no-interaction
```

On Laravel Cloud, enable scheduled tasks and verify the managed default queue receives a test job. Before switching queue backends, inspect ready, delayed, and reserved jobs on the old backend. Existing jobs stay on their original backend.

Use Linux with PCNTL for forced-termination acceptance. In a disposable test environment, terminate the worker after it reserves the job. Resume scheduling and consumption after the claim expires. Verify the signed event is processed once and a stale job cannot clear the replacement claim. For the database connection, confirm the reservation timeout exceeds both payment job timeouts. [Laravel queue timeouts](https://laravel.com/docs/13.x/queues#timeout) · [Laravel Cloud managed queues](https://laravel.com/cloud/docs/queues)

## PayMongo Money Movement and customer bank payments

The developer requested Money Movement documentation as a reference. [Money Movement introduction](https://docs.paymongo.com/docs/money-movement-introduction) and [key concepts](https://docs.paymongo.com/docs/money-movement-key-concepts) explain wallet balances, settlement, transfers and rails. Use those guides for settlement vocabulary and reconciliation context. They do not establish cancellation behavior for a customer checkout Payment Intent merely because both involve banks.

Customer bank acceptance continues to use the [Direct Online Banking guide](https://docs.paymongo.com/docs/payment-acceptance-direct-online-banking). Match states and callbacks to the actual resource/API involved; do not substitute transfer success for order payment success or import wallet-transfer cancellation semantics into checkout. Merchant wallet transfers, payouts and disbursements are not added to this implementation scope. If a specific Money Movement operation is later proposed for checkout, require an explicit scope decision and resource-level contract first.
