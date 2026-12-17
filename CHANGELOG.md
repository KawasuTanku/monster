# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- **CI**: GitHub Actions runs a syntax check and the smoke test on every
  push and pull request, on PHP 8.3.
- **API**: `/api/transactions` (paged, filtered, searchable) and
  `/api/transactions/{id}`; `/api/customers` and `/api/customers/{id}` (tab
  balances and statements); `/api/report/products` and
  `/api/report/expenses`; `/api/cash/flow` and `/api/cash/{id}` (account
  history); `/api/categories`; and `GET /api`, which lists the endpoints.
- API report endpoints take the Report page's filters (`preset`, `from`,
  `to`, `type`, `category`); `/api/report/summary` adds product margin and
  the previous period, and `/api/stats` this month so far, cash on hand and
  what customers owe. Inventory items add the order quantity and cost,
  units sold in the look-back window and whether the reorder point is manual
  or from sales velocity.
- **Sell** (`/sell`): a quick-sale screen. Tap the drinks, pick Cash box,
  Bank, Venmo or a customer's tab, and record; each drink is a linked sale
  that takes its cans off stock. A different total is split across the
  drinks. The next sale defaults to how the last one was paid.
- **Dashboard** about today: this month so far against the same days last
  month, money on hand, who owes you, what to reorder, recent activity.
- Transactions gets the Report's date presets and type / category / date
  filters; the Report links to its entries there instead of repeating them.
- Customer page: one statement (charges and payments, newest first, with
  what they owe after each), **Paid in full**, **Sell on this tab** (opens
  Sell with their tab chosen) and deleting a payment entered by mistake.
- **Report overhaul**: date presets; summary cards compared with the previous
  period; product margin (item-linked sales vs each can's average cost) in
  place of ROI; month-by-month revenue / expenses / profit chart with hover,
  tap and keyboard tooltips; best sellers; expenses by category. The PDF
  export follows suit.
- **Category management** in Settings (admins): add, rename / merge, and
  remove with reassignment, each touching transactions only after a backup.
  Category pickers use the managed list; a name typed in another case lands
  in the existing category. The list is included in backups.
- Stock purchases go under **Stock** (was "Wholesale"): the Restock button
  and linked expenses use it, and it follows a rename in Settings. Existing
  "Wholesale" entries merge into it with one rename.
- **Cash tracking** on the **Accounting** page (`/accounting`; `/cash` redirects): money accounts (Cash box, Bank, Venmo seeded)
  with an opening balance as of a date; sales, expenses, restocks and tab
  payments carry an account; transfers, owner money in / draws and cash counts
  (with over/short adjustment) as entries that never affect profit; per-account
  history, monthly cash flow, cash cards on the dashboard, an Account column in
  the CSV export and `GET /api/cash`. An "Owed to owner" account kind tracks
  what the business owes the owner for out-of-pocket purchases and
  repayments, kept out of the cash total. Backups (format version 3) include
  accounts and cash entries; restoring an older backup keeps the current
  accounts.
- **Tabs**: customers who pay later, with charges (optionally linked to an
  inventory item), payments and a running balance; receivables on the dashboard.
- **Read-only JSON API** (`/api/inventory`, `/api/inventory/low`,
  `/api/inventory/{id}`, `/api/report/summary`, `/api/report/monthly`,
  `/api/stats`) with an admin-managed bearer token, plus `monster-status.sh`.
- **Velocity-based reordering**: reorder point and restock quantity from recent
  sales, with global safety / coverage / lookback days in Settings.
- **Discontinued** flag for inventory items; discontinued and zero-stock items
  are hidden behind a toggle and left out of linked-transaction dropdowns.
- **Backup upload/import** on the Backups page.
- **Mobile web app**: manifest and icons, bottom tab bar, add and edit forms
  in a bottom sheet.
- `bin/create-admin.php`: create or reset an admin from the shell (recovery).
- **Managed dev server** (`bin/dev-server`): single fixed-port PHP dev server
  (default `127.0.0.1:8010`) with `start`/`stop`/`restart`/`status` subcommands.
  `start` reclaims the port from any stray `php -S` bound to it, so we stop
  accumulating orphaned dev servers across sessions. Override the port with
  `MONSTER_DEV_PORT`.

### Removed
- The **−1 / +1** stock buttons, which changed stock without recording a
  sale. Use **Sell** to sell and **count** to correct the number on hand.
- The low-stock banner on every page (the Dashboard and Inventory show it).
- The separate Reorder page: it is Inventory's **Needs reorder** view now, and
  `/report/reorder` redirects there.
- **Budgets**: the budget editor, the report's budget-vs-actual section and
  budgets in backups. Restoring an older backup that has budgets still works.

### Changed
- **Inventory**: an item with sales or restocks can no longer be deleted,
  since its sales would drop out of Report → Products while still counting
  in revenue. Mark it Discontinued instead (it leaves Sell and the reorder
  list and keeps its history). Items with no history can still be deleted.
- Shorter menu: Dashboard, Sell, Transactions, Tabs, Accounting, Inventory,
  Report, Settings. Users and Backups are linked from Settings. Phones get
  Sell in the tab bar (Tabs moves to the Dashboard and Settings) and a
  Settings button in the header, so Settings and Log out are reachable there.
- Changes against the previous period are shown in dollars when a percentage
  would mislead (from a tiny or negative amount).
- Links use a readable blue on the dark background.
- Stock is counted in **units** rather than cans (items can be cans or
  bottles): Inventory, Sell, Transactions and the Report say "units".
- The customer page's "Add charge" form gives way to Sell (`/sell?tab=…`);
  the old charge route still works.
- Phone tab bar links open straight away (they waited 0.2 s for a fade; the
  page transitions are gone).
- All delete prompts use the same confirm (`data-confirm`).
- Code: `web/index.php` is split into route files under `src/web/routes/`;
  the restock settings and reorder rules live in one `Restock` service and
  every stock change from a linked entry goes through `Stock`.
- **Hosting moved** from FrankenPHP to Caddy + PHP-FPM 8.3 (pool user
  `www-data`) at monster.warpstrand.com, with a public TLS certificate that
  Caddy obtains and renews via the ACME DNS challenge (Porkbun). `deploy-caddyfile.example` now shows that setup.
- **Backups hold business data only**: transactions, inventory, customers, tab
  payments, money accounts, cash entries, categories and restock settings. No users, password hashes, API token
  or login-lockout state. Restore never changes accounts or the API token, and
  older full backups are accepted with those parts ignored.
- **deploy.sh rewritten**: stops on any error; takes a `pre-deploy` snapshot
  instead of copying `data/` out and back (which could lose or roll back data);
  code is root-owned and read-only to the app, only `data/` belongs to
  `www-data`; verified Composer download; reloads PHP-FPM instead of
  restarting Caddy; removes files deleted upstream from `web/`, `src/`, `bin/`.
- CLI snapshots (`bin/backup.php`) are named in America/Chicago time, like the
  web app's.
- Smoke test starts from, and cleans up, a fresh test data directory.

### Security
- **Login lockout can no longer be used to lock someone out**: 5 failed
  logins locked the username for everyone; now they lock that username from
  that address only. An address is locked after 20 failures across any
  usernames, and a username everywhere after 100.
- **Failed logins now expire after 15 minutes**: the window never started,
  so 5 typos spread over months still locked the account. Expired entries
  are pruned, and each list is capped, so the stored state can't grow
  without end.
- **Usernames can't be found by timing**: an unknown username returned at
  once while a known one ran a bcrypt check; both now take the same time.
- **Changing your password needs the current one**, and wrong guesses there
  count towards the login lockout.
- Production runs in its own PHP-FPM pool as user `php_monster` (socket
  `/run/php/php_monster.sock`) instead of the `www-data` pool shared with
  another site, so a bug in that site can no longer read Monster's database
  or backups. `deploy.sh` now keeps the data with its current owner by
  default and takes the pre-deploy snapshot as that owner, so moving to a
  new pool user (`APP_USER=php_monster`) works and later plain deploys
  don't hand the data back to `www-data`.
- "Delete all transactions" is admin-only (it was open to members).
- Sessions end when the user is deleted or their password changes; changing
  your own password keeps the current session.
- Strict session mode (session IDs the server didn't issue are rejected) and a
  `Permissions-Policy` header.
- Confirm dialogs read their text from `data-confirm` attributes instead of
  inline JS built from usernames/backup names (script injection).
- CSV export neutralizes spreadsheet formulas (`= + - @` prefixed with `'`).
- `db.sqlite` and backup files are `0600`, owner-only.
- CSRF check on logout; CSRF token rotated on login.

### Fixed
- On phones, **edit** on a transaction or inventory item showed no form (it
  was hidden behind +); it now opens by itself, and saving returns to the
  list instead of reopening it.
- On phones, a tab payment could not be recorded (+ opened only the charge
  form); the payment form now shows on the page.
- A tab payment entered by mistake could not be fixed; it can be deleted.
- Editing a linked transaction ignored changes to its item and quantity, so
  stock drifted from sales. Edits now move stock to match.
- The low-stock count ignored sales velocity while the reorder list used it;
  both use the same rule now, and `/api/inventory/low` leaves out
  discontinued items like the app does.
- Report summary cards ignored the type and date filters (always all-time),
  and the ROI card's markup had a stray `>`.
- Saving a transaction with an expired session crashed the page; it now says
  so and nothing is saved.
- Transactions list: the linked inventory item's name now shows (it was looked
  up by the transaction id instead of the item id).
- Restoring a backup whose rows lack a newer column no longer fails on the
  NOT NULL constraint; the column's default is used.
- `smoke-test.php` now runs `php -S` without a shell in between and stops it on
  exit, even after a fatal error, and refuses to run if its port is taken.
  Before, `proc_terminate()` only killed the wrapper shell and left orphaned
  servers holding ports 8137/8138, which later runs then tested against.
- Expired session files in `data/sessions/` are now cleaned up (Ubuntu's PHP
  cleanup cron never covered the app's own session directory).
- **Half-saved actions**: a sale of several drinks, a transaction and its
  stock change, a tab charge, a restock, and a category rename or removal
  each wrote their rows one at a time, so a failure partway through could
  leave part of it recorded. Each is now saved as one unit (all or
  nothing), with the write lock taken up front.
- **Past margins moved with every restock**: the Report costed every sale
  at the item's average cost today. A linked sale now records the cost when
  it is made (existing sales take today's cost on upgrade, so no figure
  changes), and the API shows it as `unit_cost`.
- **A restock's price could not be taken back**: deleting a restock, or
  correcting its amount or quantity, undid the units but left its price in
  the item's average cost (a $25-instead-of-$2.50 typo stuck until the cost
  was edited by hand). The lot is now taken back out of the average. The
  Restock button and stock expenses share one path for this.
- **Deleting a customer** also deleted their tab payments, which took that
  money out of the account it was paid into and out of cash flow. Their
  payments (and charges) are now kept as history.
- **Stock could drift up**: stock stopped at 0, so a sale of more than was
  on hand, once deleted or edited, put back more than had been there. Stock
  can now go below zero (a sale recorded before its restock), shown in red
  on Inventory with a warning when it happens; it holds no stock value, and
  a restock averages in only what is really on hand.
- **Needs reorder**: sales velocity counted a sale by when it was entered,
  not its date, so back-entering old sales looked like a rush and flagged
  items for reorder (and late-entered sales fell in the wrong window). It now
  goes by the sale's date over the last look-back days, today included;
  future-dated sales are not counted.
- API: `/api/inventory/low` reported the value of only the low items as
  `total_stock_value`; it is now the whole stock's value (the cost of the
  suggested orders is `order_cost`).
- API: `/api/stats` counted "transactions in the last 7 days" by when they
  were typed in; it now goes by their date.
- API: bad query parameters return `400` instead of silently giving
  all-time figures; responses are marked `Cache-Control: no-store`.
- The smoke test now uses the app's timezone, so it no longer fails when run
  in the evening (Chicago time) on a machine set to UTC, and it removes its
  whole `data_mig/` folder instead of leaving it behind.

## [0.2.0] - 2026-08-19

Inventory intelligence, profitability, and off-box backups.

### Added
- **Reorder report** (`/report/reorder`): lists items at/below their reorder
  threshold with a suggested restock quantity (top up to 2× threshold) and a
  one-click restock that logs the COGS expense.
- **Per-item profitability** on the inventory page: realized Revenue, COGS, and
  Profit columns derived from item-linked transactions.
- **Weighted-average unit cost** on restock: a new per-can cost field on the
  restock form (and the linked-expense path) blends each batch into `unitCost`,
  so stock value and margins track actual purchase prices.
- **Persistent low-stock notice**: a red banner ("One or more items are low in
  stock.") shown on every page, recomputed live from inventory so it stays until
  the item is restocked, then clears itself.
- **Off-box backups**: a CLI snapshot command (`bin/backup.php`) and
  `scripts/backup-remote.sh` that rsyncs the JSON snapshots to a remote server
  (zen.kawasu.wtf) over SSH, with remote pruning. Runs nightly via cron.

### Changed
- Restock row controls (qty, cost/ea) moved from per-row labels to dedicated
  **Restock Qty** / **Restock Cost** header columns, aligned under their own
  headers.

## [0.1.0] - 2026-08-19

First tagged release of the Monster P&L tracker — a login-protected,
FrankenPHP-served profit & loss tracker.

### Added
- Login-protected P&L tracker with multi-user support (admin/member roles),
  user management, and admin password reset.
- Transaction tracking (sales/expenses) with category, note, and inventory linking.
- Inventory tracking: per-can stock, low-stock flags, adjust, and linked
  transactions that auto-decrement/increment stock and log COGS.
- ROI dashboard: monthly series with inline SVG chart, overall ROI, and a
  monthly breakdown table.
- Transaction filtering + CSV export of the filtered set.
- Backup/restore: manual + daily snapshots, download, and admin restore
  (portable JSON dumps of the store).
- Admin backup deletion on the backups page.
- Tier 1 hardening: session idle (30m) and absolute (8h) timeout, plus
  security headers (HSTS, X-Content-Type-Options, X-Frame-Options,
  Referrer-Policy, Content-Security-Policy) on every response.
- Tier 2 features:
  - Transaction search (note/category) + pagination on /transactions.
  - "Duplicate" action on each transaction to clone it as a new entry dated
    today (inventory linkage cleared so it does not re-touch stock).
  - Per-category monthly **budget vs actual** section on the report, with
    under/over variance; budgets configured in Settings (admin only).
- Login rate-limiting: account/IP lock for 15m after 5 failed attempts.
- Browser page-title suffix changed from "Monster" to "M P&L".

### Changed
- Storage migrated from a JSON file to SQLite (drop-in via the Storage seam;
  legacy JSON auto-imported on first boot).
- Daily backup flooding fixed by splitting `create()` from `createDaily()`
  so a daily snapshot is created at most once per day.
- Report streamlined: removed the standalone "Transactions" stat card and
  added a per-month "Txns" count column to the monthly breakdown.
- UI polish: trash-can and key icons rendered as reliable SVGs/emoji with
  proper contrast; bare red "del" buttons replaced.

### Fixed
- Edit link on transactions (no stray /transactions/edit route); isAdmin
  injected into the layout via view().
- /backup 500 (round() size cast) and un-themed 500 from a broken docblock.
- Data-loss prevention: data/ untracked from git; deploy.sh snapshots/restores
  data/ so a deploy checkout can never clobber the live store.
- Deploy reliability: composer resolved from /opt/caddy/bin/composer.phar,
  FrankenPHP restarted after sync to clear opcode cache, HTTPS-on-8443
  Caddyfile example with internal TLS.

[0.1.0]: https://github.com/KawasuTanku/monster/releases/tag/v0.1.0
[0.2.0]: https://github.com/KawasuTanku/monster/releases/tag/v0.2.0
