# Fix repeated chatbot catalog facts and empty-result links

- P1. Trace Python hints, provider validation and Laravel presentation across single and multipart replies.
- P2. Deduplicate card facts in multilingual openings while preserving reviewed advice and canonical product names.
- P3. Open the full catalog from empty product results and retain matching-product navigation when cards exist.
- P4. Verify the reported flow and similar reply shapes in focused offline tests.

- P5. Normalize every web catalog link after an unsuccessful search, including links from restored and multipart presentations.

- P6. Reproduce the reported Hiligaynon RAM availability reply against the shared formatter and identify which product details survive in the opening.
- P7. For resolved, straightforward catalog availability requests, build the localized availability opening directly from the current catalog result. Show product names, prices, and individual stock quantities in the structured product cards. Keep the existing catalog link and use the same presentation for web, mobile, and plain text. Preserve reviewed comparison and compatibility explanations where the user asked for them.
- P8. Verify the exact reported prompt and reply, equivalent requests across the four supported languages, empty results, and a request that needs reviewed advice. Check that each product appears once per representation and that branch, current prices, and stock match the fixtures. Review copy with a fluent Hiligaynon speaker.
- P9. Remove duplicate labeled product values while preserving adjacent advice and standalone explanatory paragraphs.
- P10. Remove paired bold markup from displayed assistant prose while preserving literal asterisks and card fields.
- P11. Render bullet runs and surrounding prose in order in incoming and restored web replies. Preserve escaped text and existing link placement.
