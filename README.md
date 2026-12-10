# Pizza Haus website (pizzahaus.org)

Hosted on Hostinger (PHP). Deployed from this branch.

- `index.html`: the whole site. The menu and prices live in its script.
- Pictures are files in `assets/` (one copy each, linked wherever they are used). Never store a picture inside
  `index.html` as a `data:` URI: that made the page 1.5 MB and slow to start (fixed in v8, Dec 2026).
- Ordering: the website doesn't take orders. Order buttons open a store picker; each store offers Call and,
  if it has a link in `SQUARE_ORDER_LINKS` in `index.html`, Order online (that store's Square ordering page).
  The 4 store pages (`wardsville/` etc.) have the same buttons.
- `api/`: party room bookings, job applications, the "Ask us" helper and the latest-post pop-up.
- Private settings (email addresses, API keys) are in `config.php` in the `private` folder next to
  `public_html` on the server, never in this repository.
