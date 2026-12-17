=== KD Purchase Transfer ===

Lets past buyers upload a receipt and get the same products in this store at no charge.

== Setup ==

1. Upload and activate (WooCommerce must be active).
2. Make a page (e.g. "Claim Your Past Purchases") and add: [past_purchase_transfer]
3. WooCommerce > KD Purchase Transfer > Settings:
   - Words to ignore: add the shop name exactly as it prints on receipts.
   - Leave the scores at 85 / 55 to start.
4. Check WooCommerce > Settings > Emails: "Completed order" and "New account" must be enabled.
5. Test with a real receipt PDF and a fresh email address.

== How it works ==

- The buyer's browser reads the text from the PDF (pdf.js), fills in the order number, and sends the file + text.
- Each receipt line is compared to every downloadable product title. Products whose SKU is the original product ID match exactly.
- Matches scoring 85+ are granted right away: account created (if needed), $0 completed order, Woo's Completed Order email with download links, and a New Account email with a set-password link.
- New buyers are logged in and sent to Woo's order thank-you page with their downloads.
- Buyers who already have an account see their download links on the form page (they aren't logged in automatically).
- Anything weaker, image receipts, and unreadable PDFs go to WooCommerce > KD Purchase Transfer for review. They show in a Dashboard box and as a count on the menu item, and you get an email.
- Each order number can only be used once (unless that claim was rejected). The same file can't be sent twice.

== Reviewing a claim ==

Open the claim, open the receipt, fix any product dropdowns, check what to grant, and click "Grant checked products". Unchecked items are marked rejected. Use the 3 extra rows to add products the matcher missed.

== Notes ==

- Receipts are stored in wp-content/uploads/kdppt-receipts with random names and a deny rule. On nginx hosts, the deny rule doesn't apply, but the names can't be guessed.
- Transfer orders are real $0 orders, so they show in order lists and reports at $0. The admin "New order" email is off for them by default.
- If "Downloads require login" is on in WooCommerce, existing customers will need to log in to use the links.

== Redeemed log ==

WooCommerce > KD Purchase Transfer > Redeemed lists every claim that got products, with email, IP, receipt #, orders, who granted it (Automatic or the admin's name), and flags:
- "IP used by X emails" - several people claiming from one connection (could be a school, could be someone making accounts).
- "X claims from this email" - more than 2 receipts from one person.
The search box finds names, emails, IPs, and receipt numbers. "Download redeemed log (CSV)" exports one row per granted product.
