# Monster — Energy-Drink P&L Tracker

A small, login-protected **profit & loss tracker** for a side business selling
energy drinks. Hosted at **monster.warpstrand.com** (Caddy + PHP-FPM).

## What it does

- **Login-protected, multi-user** (hashed passwords, session cookies), with
  **admin** and **member** roles. Everyone shares the same ledger.
- **Sell** (`/sell`): tap the drinks sold, choose how they were paid (an
  account or a customer's tab) and record the sale. Each drink becomes a
  linked sale, so stock, best sellers and margin stay complete. A different
  total (a deal or a discount) is split across the drinks.
- Record **sales** (money in) and **expenses** (money out) with date, category
  and note; filter by date preset, type, category or text; edit, duplicate
  and delete entries. Editing a linked entry's item, quantity or type updates
  stock to match.
- **Dashboard**: this month so far against the same days last month, money on
  hand, who owes you, what needs reordering and recent activity.
- **Report**: date presets (this month, last month, last 3 months, this year,
  last year, all time) or a custom range, filtered by type and category.
  Summary cards follow the filters and compare with the previous period
  (a running period with the same days so far). **Product margin** from
  item-linked sales and each unit's average cost; month-by-month revenue /
  expenses / profit chart; best sellers; expenses by category; running
  profit; export to **CSV** or **PDF**.
- **Categories** (Settings, admins): add, rename or merge (every transaction
  using it is updated), and remove (its transactions move to another
  category). A backup is taken before any change that touches transactions.
  Restocks are filed under **Stock**, and keep following it if it is renamed.
- **Inventory** per unit (a can, a bottle): stock levels, unit cost (weighted average across
  restocks), unit price, per-item profit, and a **discontinued** flag.
  Sales and expenses can be linked to an item to move stock automatically.
  **count** corrects what's on the shelf without recording a sale.
- **Needs reorder** (Inventory → Needs reorder): items to restock, based on a
  manual threshold or on recent **sales velocity** (safety / coverage /
  lookback days set in Settings).
- **Tabs**: customers who pay later. Each customer has a statement of
  charges and payments with what they owe after each; sell on their tab from
  **Sell**, record a payment (or **Paid in full**) into an account, and
  delete a payment entered by mistake.
- **Accounting** (`/accounting`): money accounts (Cash box, Bank, Venmo by default) with
  opening balances, so you see how much money you have and where. Sales,
  expenses, restocks and tab payments are tagged with an account; transfers
  between accounts, the owner's own money in/out, and **cash counts** (enter
  what is really there; the difference is recorded and the balance corrected)
  never touch profit. Per-account history and a monthly **cash-flow** table.
  Tab charges move no cash until they are paid. An **Owed to owner** account
  tracks money the business owes you (stock bought out of pocket): pay
  expenses from it, repay yourself by moving money into it; it is kept out of
  the cash total.
- **Backups**: automatic daily and manual snapshots of the business data, with
  download, upload, restore and delete (admins only).
- **Read-only JSON API** with a bearer token (see [API](#api)).
- Installable on phones as a web app (manifest + mobile layout): a bottom
  tab bar (Home, Sell, Transactions, Accounting, Inventory, Report), a menu
  button for Settings, Tabs, Users, Backups and Log out, and add / edit
  forms in a bottom sheet.

## Architecture

```
monster/
├── web/                    # document root (the only directory served)
│   ├── index.php           # front controller: sessions, headers, sign-in, dispatch
│   ├── manifest.json       # web-app manifest
│   └── assets/             # style.css, mobile.css, mobile.js, charts.js, icons
├── src/
│   ├── App.php             # wiring + data-dir resolution
│   ├── Storage.php         # SQLite storage (single data/db.sqlite file)
│   ├── Auth.php            # sessions, roles, hashed passwords, login lockout
│   ├── Backup.php          # JSON snapshots of the business data
│   ├── Transaction*.php    # sales/expenses + repository
│   ├── Inventory*.php      # stock items + repository
│   ├── Customer*.php, TabPayment*.php   # tabs
│   ├── Account*.php, CashEntry*.php     # money accounts, transfers, counts
│   ├── CashBook.php        # balances, account history, cash flow
│   ├── Categories.php      # managed category list, rename / merge / remove
│   ├── Report.php, Charts.php           # report figures and SVG charts
│   ├── Restock.php         # restock settings and what needs reordering
│   ├── Stock.php           # keeps stock in step with linked sales / purchases
│   ├── Pdf.php, ReportPdf.php           # dependency-free PDF export
│   ├── helpers.php         # escaping, CSRF, flash, security headers, CSV/SVG helpers
│   ├── web/
│   │   ├── routes/         # one file per area: dashboard, sell, transactions, …
│   │   ├── api.php         # the read-only JSON API
│   │   └── functions.php   # request helpers and view rendering
│   └── views/              # page templates + layout
├── bin/
│   ├── backup.php          # CLI: take a snapshot now
│   ├── create-admin.php    # CLI: create/reset an admin (recovery)
│   └── dev-server          # local dev server manager
├── scripts/backup-remote.sh  # off-box push to zen (not in use; see Backups)
├── monster-status.sh       # prints key numbers via the API
├── data/                   # created at runtime, gitignored, never web-served
│   ├── db.sqlite           # the database (mode 0600)
│   ├── backups/            # JSON snapshots (mode 0600)
│   └── sessions/           # PHP session files
├── deploy.sh               # deploy / update on the server
├── deploy-caddyfile.example
└── smoke-test.php          # end-to-end test (also run by GitHub Actions)
```

There are no third-party PHP packages: Composer only builds the autoloader.

### Why SQLite?

PHP ships `pdo_sqlite`, so a real SQL database needs no server and no setup: one
`data/db.sqlite` file with transactional writes. `Storage` is the only class
that knows how data is stored.

**Migrating from the old JSON store:** if a legacy `data/db.json` is found on
first boot it is imported automatically and renamed to `db.json.imported`.

## Running locally

```bash
composer install         # builds vendor/autoload.php (no dependencies to download)
bin/dev-server start     # http://127.0.0.1:8010 -> first visit asks you to create the admin
bin/dev-server status
bin/dev-server stop
# other port: MONSTER_DEV_PORT=8080 bin/dev-server start
```

`php -S 127.0.0.1:8000 web/index.php` also works, but `bin/dev-server` avoids
leaving stray servers running.

## Tests

```bash
php smoke-test.php   # boots php -S on ports 8137/8138, drives the app with curl
```

> **Warning:** the smoke test **deletes the repo's `data/` directory** and
> replaces it with a throwaway test store. Never run it in a checkout whose
> `data/` you want to keep (and never on the server).

GitHub Actions runs the same test on every push and pull request
(`.github/workflows/tests.yml`), on PHP 8.3 like the server.

## Deploying

Production: Caddy serves `/opt/caddy/monster.warpstrand.com/web` and passes PHP
to **PHP-FPM 8.3** through Monster's own pool (`[monster]`, socket
`/run/php/php_monster.sock`), which runs as its own user **`php_monster`**, so
other sites' PHP on the server cannot read its data. Caddy obtains and renews
the TLS certificate automatically through the ACME DNS challenge (Porkbun API).
See `deploy-caddyfile.example`.

Deploy or update from the server, as root:

```bash
sudo ./deploy.sh
```

It:

1. takes a `pre-deploy` snapshot with `bin/backup.php` (and stops if that fails),
2. syncs the code to `origin/main` (`data/` and `vendor/` are never touched),
3. builds the autoloader,
4. makes the code **root-owned and read-only** to the app; only `data/` is
   owned by the app user (`php_monster`; the deploy keeps whoever owns the
   database now, `APP_USER=...` moves it). `db.sqlite` and backups are `0600`,
5. reloads PHP-FPM so the new code is picked up.

**First install:** until an account exists, whoever opens `/setup` first becomes
admin. Create the admin from the shell instead:

```bash
sudo -u php_monster php bin/create-admin.php <username>
```

## Users & roles

- **Admin**: everything, plus user management, backups, categories, restock
  defaults, the API token, and "Delete all transactions". The **last admin can
  never be demoted or deleted**.
- **Member**: dashboard, sell, transactions, report and exports, inventory
  and tabs (including edit and delete), accounting entries (transfers, owner
  money, counts), and changing their own password. Adding or editing money
  accounts is admin-only.

Locked out, or forgot the admin password? On the server:

```bash
sudo -u php_monster php bin/create-admin.php <username> --reset
```

This sets a new password, makes the user an admin and clears their login lockout.
The password is typed at a prompt, never on the command line.

A legacy single-owner install (credentials stored under `settings`) is migrated
into the users table automatically, with the owner as admin.

## Backups

- A **daily snapshot** (`daily-YYYYMMDD.json`) is taken on the first request of
  each day the site is used; the 14 newest are kept. **Manual** snapshots
  (`monster-…json`, including `pre-deploy` ones) are kept until deleted.
- Take one from the shell with `sudo -u php_monster php bin/backup.php [label]`.
- Snapshots hold the **business data only**: transactions, inventory,
  customers, tab payments, money accounts, cash entries, categories and
  restock settings. They contain **no
  user accounts, password hashes, API token or login-lockout state**.
- **Restoring never changes accounts or the API token**, so it cannot lock
  anyone out. Older full backups that still contain users are accepted; those
  parts are ignored.
- After a total loss: create an admin with `bin/create-admin.php`, sign in,
  then upload and restore a snapshot on the Backups page.
- **Off-site copies are not set up yet.** `scripts/backup-remote.sh` (push to
  zen) is not scheduled on the current server; a pull-based backup to a home
  NAS is planned instead.

## API

Read-only JSON, authenticated with `Authorization: Bearer <token>`. An admin
creates or regenerates the token in **Settings**. Every endpoint is `GET`;
responses are sent with `Cache-Control: no-store`. `GET /api` lists them.

| Endpoint | Returns |
| --- | --- |
| `/api/stats` | this month so far, cash on hand, owed by customers / to the owner, low-stock count, stock value, entries dated in the last 7 days |
| `/api/inventory` | all items with velocity / reorder metrics and how many to order |
| `/api/inventory/low` | only items that need reordering (not discontinued ones) |
| `/api/inventory/{id}` | one item, with its lifetime units sold and revenue |
| `/api/transactions` | sales and expenses, newest first, paged (`page`, `per_page` up to 200); also `q`, `customer_id`, `item_id`, `account_id` |
| `/api/transactions/{id}` | one transaction |
| `/api/customers` | tab customers: charged, paid, balance, last activity (`owing=1` for only those who owe) |
| `/api/customers/{id}` | one customer and their statement, with the balance after each line |
| `/api/report/summary` | the Report's figures: revenue, expenses, net, product margin, per-category totals, and the previous period |
| `/api/report/monthly` | revenue, expenses and profit per month, with running profit |
| `/api/report/products` | item-linked sales per product: units, revenue, cost, profit, margin |
| `/api/report/expenses` | expenses per category with each one's share |
| `/api/cash` | balance of each money account, the total, and how many entries have no account |
| `/api/cash/flow` | month-by-month money in and out (cash basis) |
| `/api/cash/{id}` | one account and its history with a running balance |
| `/api/categories` | categories with their transaction count and totals |

The report, transaction and cash endpoints take the Report page's filters:
`preset` (`this-month`, `last-month`, `last-3-months`, `this-year`,
`last-year`, `all`) or `from` / `to` (`YYYY-MM-DD`), plus `type` (`sale`,
`expense`, `all`) and `category`. Without a range they cover all time. A bad
date, preset or number is refused with `400` instead of being ignored.

`monster-status.sh` prints revenue, net profit and the low-stock count. Put the
token in its `API_KEY` variable locally; don't commit it.

## Security notes

- **Passwords**: bcrypt (cost 13). Failed logins lock for 15 minutes: a
  username from one IP after 5 failures (so a stranger's guesses lock only
  them out, not the owner), an IP after 20 failures across any usernames, and
  a username everywhere after 100 (a guessing attack spread over many
  addresses). Failures older than 15 minutes are forgotten. An unknown
  username takes as long to refuse as a wrong password, so timing doesn't
  reveal which usernames exist. Changing your password needs the current
  one, and wrong guesses there count towards the lockout.
- **Sessions**: cookie is `HttpOnly`, `SameSite=Lax` and `Secure` over HTTPS;
  new session ID on login; strict mode (unknown IDs are rejected); 30-minute
  idle and 8-hour absolute timeout. Deleting a user or changing their password
  ends their other sessions. Expired session files are cleaned up automatically.
- **CSRF**: every state-changing form carries a token checked on the server.
- **Authorization**: admin-only areas return 403 to members, enforced on the
  server, not just hidden in the UI.
- **Output**: all user text is HTML-escaped; confirm dialogs read their text
  from `data-confirm` attributes (no inline JS built from data); CSV cells
  that start with `= + - @` are prefixed with `'` to block spreadsheet formulas.
- **Headers**: HSTS, CSP, `X-Frame-Options: DENY`, `nosniff`,
  `Referrer-Policy: no-referrer`, and a `Permissions-Policy` denying camera,
  microphone, location and other unused features. (The CSP still allows inline
  scripts; moving them into files would let it drop `'unsafe-inline'`.)
- **Files**: `data/` lives outside the web root. `db.sqlite` and backups are
  `0600`, owned by `php_monster` (its own PHP-FPM pool user, not shared with
  other sites); the code is root-owned, so the app cannot
  modify itself.
