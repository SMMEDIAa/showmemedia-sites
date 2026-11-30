# Pizza Haus website (pizzahaus.org)

Hosted on Hostinger (PHP). Deployed from this branch.

- `index.html`: the whole site. Prices live in the pricing block near the top of its script.
- `api/`: server code. `_menu.json` is exported from the pricing block in `index.html`, so the server
  re-prices online orders exactly like the website. Re-export it whenever prices change.
- Private settings (Square token, email addresses, API keys) are in `config.php` in the `private`
  folder next to `public_html` on the server, never in this repository.
