# Handoff

P1 through P3 are implemented in Laravel. The feature is gated by `CHATBOT_GREETING_AI_ENABLED`, the master AI flag, and the model-led flag. Both endpoint response contracts support the new wording.

P4 automated verification passed. The four-worker Pest run reported 1,910 passing tests and 8,899 assertions. Pint and `git diff --check` passed, and Graphify was refreshed.

- [ ] P4. Obtain developer review and separate staging authorization. In staging, send first and repeated standalone greetings through web and mobile in English, Tagalog, Cebuano, and Hiligaynon. Expect reviewed natural wording, appropriate local openings and shortcuts, and local replies when the provider exceeds the two-second stage timeout. Record end-to-end latency and fluent-speaker feedback before enabling the feature for customers.
