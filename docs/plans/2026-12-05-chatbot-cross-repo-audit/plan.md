# Repair the Battlefront chatbot integration

- P1 Resolve public FAQ repeats and resumes by current exact approved wording. Clear the saved FAQ when a new answer uses application rule guidance.
- P2 Enforce the 2,048-byte Python reply limit during transfer. Preserve the existing timeout, transport restrictions, fallback and call budget. Verify the FastAPI v1 wire contract in `../chatbot-langauge`.
- P3 Require matched held-out reports for reply-prompt comparisons. Record eligibility in both arms and verify candidate helper completion and reviewed generation on eligible turns. Keep blinded reviews and existing release thresholds.
- P4 Run regression and full-suite verification in both repositories with six test workers. Keep local verification offline and leave staging quality review and activation as separate release gates.
