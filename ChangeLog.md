# ChangeLog

## 1.1.0 (2026-12-01)

- Crypto payments on the Dolibarr online payment page (`newpayment.php`) for customer invoices and sales orders: Blokbay is a valid
  online payment method (hooks getValidPayment, doAddButton, doPayment, doCheckStatus), "Pay in crypto" button, payment created from
  the server with the amount of the invoice or the order, return page that checks the payment with the API, `payment.paid` and
  `payment.expired` in the webhook. Payment registered once on the chosen bank account; for an order, invoice created from the order,
  validated and paid, order classified billed.
- New table `llx_blokbay_payment` (created by the settings page after an update, or by enabling the module again).
- New setting `BLOKBAY_ONLINE_PAYMENT` (on by default).
- New texts in 16 languages.

## 1.0.0 (2026-11-26)

- Stablecoin invoices: "Pay with Blokbay" on validated customer invoices, payment link on the card, in the PDF and in the email,
  payment registered by the signed webhook `invoice.paid`, link cancelled when the invoice is paid another way, cancelled or deleted.
