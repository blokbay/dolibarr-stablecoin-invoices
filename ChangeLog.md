# ChangeLog

## 1.2.0 (2026-12-02)

- **Connect with Blokbay** on the settings page: one click (sign in to Blokbay, confirm the wallet, come back) sets the secret key and the
  webhook secret for you. Same keys for the customer invoices and for the online payment page. Also "start with just a wallet"
  (wallet address and email: Blokbay creates the account, never touches an existing one), a **Status** panel (keys valid, wallet set,
  payment notifications, last payment) and a box for who has no wallet yet. The API keys by hand moved to "Advanced settings".
- Safe by design: administrators only, Dolibarr CSRF token on the start and on the saving of the settings, random one-time state kept in
  the session (30 minutes), PKCE (the verifier never leaves the server), return and webhook on the same host as the site.
- The signed webhook records the date of the last event; the "Pay in crypto" button on the online payment page lists only the coins
  your Blokbay account can receive.
- Texts in the 16 languages of the module.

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
