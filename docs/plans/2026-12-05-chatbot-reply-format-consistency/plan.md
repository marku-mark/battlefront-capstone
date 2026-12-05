# Enforce the reply format across chatbot outcomes

- P1 — Finalize every conversation presentation centrally and derive both endpoints' message text from it. Preserve existing response fields and ordered multipart sections.
- P2 — Keep verified product facts in cards. Use the existing deterministic responses for clarification, missing evidence, unsupported topics, and provider failures. Preserve approved support wording and privacy boundaries.
- P3 — Render transient chatbot request failures in the assistant layout and preserve retry state and HTTP error contracts. Check the separate `battlefront-mobile` client for equivalent handling.
- P4 — Verify both endpoints and the available client paths offline, then review representative wording in the four supported languages.
