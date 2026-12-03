---
paths:
  - 'app/Services/Chatbot/**,resources/js/components/chatbot/**'
---

# Js Components Chatbot

## Retain same-tab chat independently of optional AI memory
The approved continuity refinement retains a bounded versioned transcript and opaque context token in sessionStorage for 15 minutes, using the server-shared session/customer identity even when durable AI memory is off. Navigation/restoration must not extend server context validity. Clear on expiry, New chat and identity changes. Internal links use Wayfinder/Inertia; application-generated action kinds and escaped structured presentation apply to normal and fallback replies. Interpretations and restored messages never authorize orders or establish live price/stock.

## Keep multipart replies structured through rendering and storage
Product replies use the existing labeled product presentation in every multipart section; preserve sections through safePresentation and transcript restoration, with one catalog action plus distinct support actions. Never expose intent names as headings. Local list recovery must use shared catalog aliases, distinguish subtypes within a category, and leave filters, reasoning, private support and ambiguous requests to guarded routing; retain existing flags and the shared provider budget.

## Keep public chat egress and browser retention explicit
The AI integration master flag gates chatbot text and semantic provider calls; index maintenance retains its separate flag. Customer replies use reviewed wording or authoritative local facts. Retain an exchange and its browser continuation only when Laravel returns retain_in_browser=true. Discard unclassified drafts and legacy browser snapshots. Private support and mixed private turns stay local and recheck ownership.
