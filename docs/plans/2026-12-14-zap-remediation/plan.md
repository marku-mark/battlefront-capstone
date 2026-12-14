# Battlefront ZAP remediation

- P1. Establish a Battlefront-only HTTPS staging baseline with redacted headers for guest, customer, administrator, redirect, error and public asset responses.
- P2. Add nonce-based CSP to Laravel HTML, use report-only mode for staging validation, and deny framing.
- P3. Verify HSTS, MIME protection and correct content types across Laravel and the managed edge.
- P4. Apply private, no-store caching to session-bound responses and sensitive API data. Preserve public fingerprinted asset caching and Inertia Vary behavior.
- P5. Verify cookie attributes and review the timestamp and Vue bundle evidence. Document expected behavior and hosting ownership.
- P6. Run PHP and browser regression checks, repeat the scoped passive assessment in approved staging, then request human review before deployment.
