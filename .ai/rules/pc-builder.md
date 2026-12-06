---
paths:
  - 'app/Services/PcBuilder/**,resources/js/pages/PcBuilder/**'
---

# Pc Builder

## Enforce confirmed PC Builder conflicts during staged selection
Both pickers use server-evaluated candidates in staged and strict mode. A confirmed conflict disables selection and shows its evidence-based reason. Unknown evidence stays labeled and can be selected only in staged mode. Enabling strict mode requires an approved, in-stock starter template that passes the existing readiness gate.
