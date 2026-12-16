# v0.3.0 staging acceptance checklist

Classic checkout, UAH, manual mail only. No automatic marketing emails. Defaults: 60 minutes, 50 UAH, 48 hours, 30 days retention. Consent checkbox hidden by default; manual sending without consent requires explicit administrator setting and lawful basis.

- Upgrade from 0.2.0 without losing existing carts. Verify schema adds sent_at and recovered.
- Guest enters email without placing order: immediately visible as active; after threshold becomes abandoned. Check no email is sent automatically.
- Test opt-in mode and unchecking; verify no eligible row without consent. Test hidden-checkbox mode on a test mailbox.
- Confirm pending/COD/online orders prevent sending; test HPOS.
- Edit subject and body in settings; check placeholder substitution and automatic coupon, recovery and unsubscribe links. Preview must not create a coupon or send mail.
- Send manually once; verify actual received message, date and code in list, single-use email-restricted coupon and expiration. Test repeated requests and mail failure.
- Restore in a new browser; confirm items and coupon, then create test order with coupon. Verify recovered counter and order link. Order without coupon must not count as recovered. Recovered counts created orders, not necessarily paid orders.
- Test deletion confirmation, capability and nonce checks. Verify pagination and empty state.
- Unsubscribe and start a new cart with same email; verify suppression.
- Verify cleanup after retention. Dashboard counts only retained rows; historical pre-0.3 send dates/recovery cannot be reconstructed reliably.

Outstanding before production: real checkout and SMTP tests, concurrent request review, recovery CSRF and partial restore handling, privacy export/erase integration, durable unsubscribe link beyond retention, Checkout Blocks capture, release ZIP/updater. No production readiness claim.
