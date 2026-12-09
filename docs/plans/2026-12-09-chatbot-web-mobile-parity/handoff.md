# Handoff

- [ ] P1. Implemented and covered by the web chatbot tests. On narrow and desktop web and Android/iOS, open a product from each link type with a draft in the composer, go back, and reopen chat. Expect one navigation, minimized chat and intact conversation. Device and browser smoke checks are pending.
- [ ] P2. Implemented and the shortcut context regression test passes. In the mobile app, open both submenus and verify opening sends no request. Pick a question, reopen shortcuts from the composer, and confirm the unsent draft is intact.
- [x] P3. Mobile tests pass for localized, multipart and deduplicated actions.
- [x] P4. Mobile tests pass for retention eligibility, legacy storage and stale context.

- Web: `node --test resources/js/components/chatbot/CustomerChatAssistant.test.js resources/js/components/chatbot/chatContextStorage.test.js` passed, 42 tests.
- Mobile: `npm.cmd test -- tests/chat.test.mjs` passed, 13 tests.
- Mobile: `npx.cmd --no-install tsc --noEmit` reports the existing `tabPress` type error at `app/(tabs)/index.tsx:52`. Expected result after that separate issue is resolved is exit code 0.
