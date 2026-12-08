# Hosted PayMongo payment confirmation

- P1. Reproduce the case where an authenticated Checkout Session contains a paid payment but a secondary lookup fails, and the case where a retry reports reconciliation after payment verification.
- P2. Apply validated paid Checkout Session evidence before a secondary read. Return an explicit successful retry outcome without opening another checkout, and preserve reconciliation for ambiguous or rejected payment evidence.
- P3. Run the affected tests and confirm the deployment and order-level verification that remains.
- P4. Verify the Cloud deployment and affected order when deployment access and the order reference are available.
