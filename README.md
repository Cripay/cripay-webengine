# Cripay for WebEngine CMS

Crypto payment gateway for WebEngine CMS. Accept USDT, USDC and Bitcoin payments for MU Online servers running the WebEngine CMS website. This is a WebEngine CMS donation module that sells credits packages paid in crypto: the player picks a package, pays in crypto on Cripay's checkout, and the credits are added to the account once, after the payment is confirmed by Cripay's signed webhook. A repeated webhook never adds them twice. Payments go straight to the server owner's own wallet.

- Product page: https://cripay.app/for/webengine
- Setup guide: https://docs.cripay.app/docs/plugins/webengine
- Download: https://cripay.app/downloads/cripay-webengine.zip

## Install

1. Copy `api/`, `admincp/`, `includes/` and `modules/` from this repository into the root of your WebEngine CMS install (they only add files named `cripay`).
2. Create a test API key and a webhook in the Cripay console, then follow the setup guide to paste them into the module settings.
3. Test a purchase in test mode with the checkout's simulator, then switch to your live key and payout wallet.

All servers using Cripay pay a 0.5% fee per confirmed payment, with no monthly fee.

## License

MIT. See [LICENSE](LICENSE).

Cripay is not affiliated with, endorsed by or sponsored by WebEngine CMS, Webzen or MU Online. WebEngine CMS is named here only as the software this module is compatible with.
