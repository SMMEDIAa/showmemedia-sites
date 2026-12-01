# Pizza Haus website (pizzahaus.org)

Hosted on Hostinger (PHP). Deployed from this branch.

- `index.html`: the whole site. Prices live in the pricing block near the top of its script.
- `api/`: server code. `_menu.json` is exported from the pricing block in `index.html`, so the server
  re-prices online orders exactly like the website. Re-export it whenever prices change.
- Private settings (Square token, email addresses, API keys) are in `config.php` in the `private`
  folder next to `public_html` on the server, never in this repository.
- Online ordering turns on once the Square Production Access Token is pasted into `config.php`. Each store's
  Square Location ID has its own slot there too (`square_locations`); a blank slot is found by the store's address.
- `api/square-menu` is a read-only report of the Square menu (items, sizes, prices, topping lists) used to
  check the website against Square. It shows nothing secret.
