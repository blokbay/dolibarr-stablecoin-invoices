# Blokbay Crypto Invoices – Decentralized USDT & USDC Payments for Dolibarr

> **Decentralized crypto payment gateway** by [Blokbay](https://blokbay.com/crypto-payment-gateway): non-custodial, each payment is settled on the blockchain and goes straight to your own wallet, never to a Blokbay wallet. The 1% fee is withheld in the same transaction.

Dolibarr USDC and USDT invoices and a crypto payment method: accept crypto payments on your customer invoices and sales orders,
straight to your own wallet (non-custodial). Blokbay keeps 1% of each payment; there is no monthly fee. The module adds a **Pay with Blokbay** button to validated customer invoices: it creates a
Blokbay invoice with the same lines, taxes and total, and puts the payment link on the invoice card, in the invoice PDF and in the
invoice email. Your customer pays the stablecoin invoice from a wallet or an exchange on Ethereum, Solana, Base, Polygon, Arbitrum
or BNB Chain. When your customer pays, the signed Blokbay webhook registers the payment on the bank account you choose and the
invoice is classified paid.

- Author: Blokbay, mail@blokbay.com, https://blokbay.com
- API documentation: https://blokbay.com/docs/api#invoices
- License: GPL-3.0-or-later (see LICENSE)
- Module number: 530877
- Dolibarr 19 to 24 (tested with Dolibarr 24.0.4 on PHP 8.6, MariaDB)
- 16 languages: English, Italian, French, German, Spanish, Portuguese, Russian, Chinese, Japanese, Hindi, Korean, Turkish,
  Indonesian, Arabic, Vietnamese, Polish

## Installation

1. In Dolibarr open **Home > Setup > Modules/Applications > Deploy/install external app/module** and upload
   `module_blokbay-1.2.0.zip` (or unzip it so that the folder `blokbay` is in `htdocs/custom`).
2. In **Modules/Applications** enable **Blokbay** (family "Financial modules"). Invoices and Banks are enabled with it.
3. Open the settings of the module and click **Connect with Blokbay** (or start with just a wallet address and your email): the secret
   key and the webhook are set up for you. Choose the bank account for the payments (for example a new account named "Stablecoins") and save.
4. Only if you prefer: in **Advanced settings** paste the secret key `sk_live_...` and the webhook signing secret `whsec_...` from your
   Blokbay panel and copy the **Webhook URL** in the webhook settings of your Blokbay panel.

Update from 1.0.0: upload `module_blokbay-1.2.0.zip` the same way (or replace the folder `htdocs/custom/blokbay`), then open the
settings page of the module once: it creates the new table `llx_blokbay_payment` (disabling and enabling the module does the same).
Settings and existing payment links are kept.

## How it works

1. On a validated customer invoice that is not paid yet, click **Pay with Blokbay**. The module calls `POST /api/v1/invoices` from
   your server (never from the browser) with `send: false`: Dolibarr sends its own invoice email. Each line goes with its net amount
   (discounts included) and the taxes as one line, so the Blokbay total is exactly the Dolibarr total. A partly paid invoice goes as
   one line with the amount still to pay. Web addresses are removed from the texts, as Blokbay refuses them.
2. The link appears on the invoice card (button **Pay in USDC/USDT** and a "Blokbay payment link" row), in the PDF (added to the
   public note when the PDF is generated) and in the proposed message of the invoice email. In email templates, public notes and
   ODT templates you can also use `__BLOKBAY_PAY_URL__` (the link) and `__BLOKBAY_PAY_TEXT_AND_URL__` (text and link).
3. The webhook (`/custom/blokbay/public/webhook.php`) checks the `Blokbay-Signature` header (HMAC-SHA256, 5 minutes of tolerance,
   constant time comparison), then reads the invoice again with `GET /api/v1/invoices/<id>` and acts only on that status:
   - `paid`: one payment (class Paiement) for the amount left to pay, on the chosen bank account and payment method, with the
     transaction hash as number; the invoice is classified paid. The same event delivered again does not create a second payment.
   - `void`: the link is removed from the invoice, the PDF and the emails.
   A wrong signature gets 400; unknown or repeated events get 200. The same webhook URL also receives `payment.paid` and
   `payment.expired` for the online payment page (see below).
4. If the invoice is paid another way, cancelled, set back to draft or deleted, the Blokbay invoice is cancelled too, so your
   customer cannot pay twice. **Cancel the Blokbay link** on the card does the same by hand.

## Crypto payments on the online payment page (new in 1.1.0)

Blokbay is also an online payment method of Dolibarr, like the Stripe and PayPal modules. Once the module is set up, Dolibarr shows
the online payment link (`/public/payment/newpayment.php`) on customer invoices and sales orders, in the emails
(`__ONLINE_PAYMENT_URL__`, `__ONLINE_PAYMENT_TEXT_AND_URL__`) and, if you switched it on in Dolibarr, in the PDF.

1. On the online payment page your customer clicks **Pay in crypto** (USDT, USDC, ETH, BTC or SOL).
2. The module creates the Blokbay payment from your server (`POST /api/v1/payments`) with the amount computed from the invoice (what
   is left to pay) or the order (its total): an amount typed or changed in the page is not used. The customer goes to the Blokbay
   payment page. Opening the page again reuses the same payment while it is open, and creates a new one after it expired.
3. When the customer comes back (`/custom/blokbay/public/return.php`, link with a key) and when the signed webhook `payment.paid`
   arrives, the module reads the payment again with `GET /api/v1/payments/<id>`, checks reference, amount and currency, and registers
   the payment once on the bank account and payment method of the settings (transaction hash as number, source Blokbay):
   - invoice: the invoice is classified paid;
   - sales order: as Dolibarr does for online payments of orders, the invoice is created from the order, validated and paid, and the
     order is classified billed (an unpaid invoice already linked to the order is paid instead).
   The customer is sent back to the Dolibarr online payment page, which shows the invoice paid (or "being confirmed" until the
   blockchain confirms the payment).
4. An open "Pay with Blokbay" invoice link of an invoice paid this way is cancelled, so the customer cannot pay twice.

Switch: **Crypto payments on the online payment page** in the settings (on by default). The online payment page is public: the
links carry a security key (`PAYMENT_SECURITY_TOKEN`, the same as the Stripe and PayPal modules; the settings page of Blokbay
creates one if your Dolibarr has none yet), so they cannot be guessed from the reference of the invoice.

Currencies: the currency of the invoice (with the Multicurrency module) or of your company, among USD, EUR, GBP, CHF, JPY, CAD, AUD,
SGD, HKD and AED. With another currency the button is disabled. The customer (or its billing contact) needs an email address.

The secret key and the webhook secret are stored encrypted in the Dolibarr settings and are never shown again after saving.

## Settings

| Setting | Constant |
| --- | --- |
| API URL (default https://blokbay.com) | `BLOKBAY_API_URL` |
| Secret key | `BLOKBAY_SECRET_KEY` (encrypted) |
| Webhook signing secret | `BLOKBAY_WEBHOOK_SECRET` (encrypted) |
| Bank account for the payments | `BLOKBAY_BANK_ACCOUNT` |
| Payment method (default bank transfer) | `BLOKBAY_PAYMENT_MODE` |
| User for automatic payments | `BLOKBAY_USER_ACCOUNT_FOR_ACTIONS` |
| Link in the PDF / in the email | `BLOKBAY_ADD_TO_PDF`, `BLOKBAY_ADD_TO_EMAIL` |
| Crypto payments on the online payment page | `BLOKBAY_ONLINE_PAYMENT` (default 1) |

With several entities (Multicompany), each entity has its own settings and its webhook URL ends with `?entity=<id>`.

Changes: see `ChangeLog.md`.

Keywords: Dolibarr USDC, Dolibarr crypto payments, Dolibarr payment gateway, Dolibarr online payment, crypto payment gateway, crypto invoice, stablecoin invoice, USDC invoice, USDT invoice, invoice payment link, accept crypto, B2B crypto payments, non-custodial, Web3 invoicing, blockchain invoice, accounts receivable, international payments.

## Test mode

In the Blokbay dashboard ([Payments on your site](https://blokbay.com/dashboard/gateway)) turn on Test mode. It is off by default and turns off on its own after 24 hours. While it is on, the payments your site creates are test payments: the payment page says TEST, shows no address or QR code and has a "Simulate payment" button, which sends your site the usual payment.paid webhook with "test": true. No money moves and no fee is charged.

Warning: while test mode is on, real orders on your site can also be marked as paid without any payment. Turn it off before you go back to real sales.

Test mode covers the payments created with your API keys and payment links; Split payments and invoices stay real payments.

A real payment of 1 USD with USDC on Polygon or Base also stays available, for a few cents of network fee.
