# Printable Sales Transaction

Add an administration-only print action for each completed, verified order with a recorded sale. Use the title **Sales Transaction** and browser printing or Save as PDF. BIR invoicing is outside the feature scope.

- **P1** Add a read-only order print route protected by the existing administration and `orders.view` gates. Share print eligibility with the order details page.
- **P2** Print the sale date, order reference, fulfillment and payment methods, purchased items, and original amounts in pesos. Use saved order amounts and purchase-time line amounts. Support legacy missing fields and preserve original sale amounts after a return.
- **P3** Open an A4-friendly standalone print view from the order details page using Wayfinder. Repeat table headers across pages, hide print controls on paper, and prevent browser caching of the document.
- **P4** Verify staff access, eligibility, historical and returned sales, read-only behavior, and single- and multi-page browser printing. Submit the result for human review.
