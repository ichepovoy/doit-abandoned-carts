# MVP acceptance checklist

Test on staging only, with a test mail inbox. Classic checkout only; Checkout Blocks capture is not implemented. UAH only for sending. Defaults are fixed: 60 minutes, 50 UAH, 48 hours, 30 days retention. No automatic mail.

- Guest enters valid email and explicitly checks consent without placing order; verify row after 60 minutes.
- No consent or unchecked consent: verify no active row. Check slow connections and immediate tab close (AJAX may not finish).
- Create a COD or online order before sending: verify send is blocked (including HPOS).
- Send once with a test mailbox; double click and repeat requests must not send twice.
- Validate fixed-cart coupon, email restriction, expiry, single use and interaction with existing discounts.
- Open recovery link in a new browser; confirm explicitly, verify items, quantities and coupon. Test unavailable products and existing cart.
- Verify unsubscribe link requires confirmation and removes saved cart.
- Verify cleanup and capabilities; no customer data in Git.
- Before production: add durable unsubscribe suppression, privacy export/erase integration, settings, pagination, Blocks support, release ZIP/update mechanism, race-condition and checkout session tests. Review recovery CSRF and email timing. No production readiness claim.
