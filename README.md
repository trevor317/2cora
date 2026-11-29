# CORA — Collection Optimization and Risk Assessment

Procedural PHP 8 / MySQL (MariaDB 10.4+) collections platform for microfinance
lenders. One deployment can serve many companies; every table row is scoped to
an `Organization_ID`.

## Roles

| Role | Lands on | Can do |
| --- | --- | --- |
| `super_admin` | `public/organizations.php` | Platform-level: `dashboard.php` shows the company portfolio (no client records) and the sidebar is limited to Overview + Companies. Open a company to get the full admin dashboard and all company pages, plus create companies, first company admin, and switch between companies |
| `admin` | `public/dashboard.php` | Everything inside their own company: staff, risk weights, task board, activity log, payments, voiding payments |
| `supervisor` | `public/dashboard.php` | Staff-level access (kept for compatibility) |
| `officer` | `public/my_tasks.php` | Only the accounts assigned to them: work tasks, log attempts, send SMS, record payments |

The login page has **no role picker**. The role comes from the database row and
decides the landing page. Wrong email/password always returns the same generic
"Incorrect email or password" message.

New staff are created with `Must_Change_Password = 1`, so their first login is
redirected to `public/profile.php`.

## Setup

```bash
# 1. schema (MySQL 8.0.16+ / MariaDB 10.4+)
mysql -uroot < cora_schema_mysql.sql

# 2. database credentials
#    config/database.php holds the host/db/user/password

# 3. upgrade an existing database (idempotent)
php scripts/migrations/migrate.php

# 4. first company + super admin (CLI only)
php setup_admin.php "Company Name" "admin@example.com" "StrongPass123" "Full Name"

# 5. optional demo data (50 Ugandan customers, payments, promises, attempts)
php public/seed_cases.php --force
```

`setup_admin.php`, `public/seed_cases.php`, `public/update_payment_table.php`,
`public/update_payment_created_at.php`, `setup_database.php` and
`scripts/rescore_daily.php` refuse to run over the web.

## Pages

- `dashboard.php` — company dashboard (metrics, risk mix, priority worklist); for a super admin
  who has not opened a company it renders the platform portfolio instead
  (`includes/super_admin_portfolio.php`: company cards with totals and an "Open company" action)
- `customers.php` — search (name/phone), scope filter (all / open balance / overdue / no accounts),
  sort (newest, oldest, name A–Z/Z–A) and an outstanding column
- `customers.php`, `customer_add.php`, `customer_view.php`
- `accounts.php`, `account_add.php`, `account_view.php`
- `payments.php` (void action, plus the super admin's consolidated `?scope=all` ledger),
  `record_payment.php` (preview → confirm), `payment_receipt.php`
- `contact_account.php` (SMS, blocked until a provider is wired in)
- `promises.php` — promise-to-pay tracking
- `ranked_accounts.php` — accounts ranked by latest risk score
- `tasks.php` (admin board) / `my_tasks.php` (officer workspace)
- `activity_log.php` — audit trail (append-only table)
- `officers.php` — staff creation, role assignment, activate/deactivate
- `risk_settings.php` — risk factor weights (must total 100)
- `organizations.php`, `switch_org.php` — super admin only: create companies, switch in,
  and **pause / reactivate** a company (see below)
- `team.php` — supervisor/admin **Team presence**: live counts of available /
  busy / paused / offline staff (last-seen within 5 minutes), each person's open
  tasks and workload points, and a "Waiting accounts" table where an overdue
  account with no active task is assigned to a working officer through
  `assignAccountToOfficer()`. Ticking rows (or the header checkbox) fills a
  bulk bar — "Assign selected" posts `action=assign_bulk`, reports how many
  were assigned and why any were skipped (max 50 per batch). Assignment is
  `manual` and audited.
- `profile.php` — change password (company admins, supervisors and the super
  admin only) and open the availability dialog
- The availability dialog (`includes/availability_modal.php`, POST
  `availability.php`) is a popup rendered by the sidebar, so officers change
  available / busy / paused without leaving the page. Officers cannot change
  their own password: `profile.php` hides the form, the POST is refused with
  "Officers cannot change their own password", and the forced first-login
  password change is skipped for them — their administrator sets and resets
  credentials. A migration clears any `Must_Change_Password` flag left on
  officer rows.
- Availability belongs to company staff only. The super admin gets no
  availability button or dialog (`availability.php` returns 403 for them,
  `renderAvailabilityModal()` skips them), and `officers.php` never lists
  `super_admin` rows, so a company cannot see whether the platform owner is
  online.

## Spreadsheet import (borrowers + loans)

A four-stage, admin-only import. Nothing is written to `customer` or
`account` until the preview is confirmed.

1. **Upload** — `import.php`. `.xlsx` (PhpSpreadsheet) or `.csv`, max 5 MB,
   2,000 data rows and 40 columns. The file is read, staged into
   `import_batch` / `import_row`, then deleted from disk. `.htaccess` denies
   direct access to the staged tables' code and SQL.
2. **Map** — `import_mapping.php`. Headers are auto-detected
   (`IMPORT_HEADER_ALIASES`) and every field shows three live sample values.
   Loan reference, borrower name, phone, total payable and due date plus
   amount paid / outstanding balance are required.
3. **Preview** — `import_preview.php`. Counters for create / update /
   unchanged / warning / error, row-level messages, old → new diffs for
   updates, filters and an error-rows CSV. Errors are always skipped;
   `skip_warnings` optionally excludes warning rows.
4. **Commit + score** — `import_progress.php`. One transaction locks the
   organization, re-checks every row, applies creates/updates (payments are
   never invented), closes open tasks and pending promises for fully paid
   accounts, then rescores in chunks of 100 with resumable progress
   (`Scoring_Done`). A failed commit rolls back to `failed`.

Re-importing the same file is safe: rows match on loan reference inside the
organization, so a second upload reports everything unchanged. `--` sample:
`php scripts/make_sample_import.php` writes `sample_import.csv` and
`sample_import.xlsx` (40 fictional rows, deliberate errors; phones are fake,
never use them with the live SMS driver). A CSV template is downloadable from
the upload page (`import_template.php`).

Imported risk history is kept on the account: `Imported_Broken_Promises` and
`Imported_Failed_Attempts` are added to the live promise / attempt counts by
`getAccountRiskInputs()`, so prior behaviour affects the score before any new
CORA activity. The account page labels those as "includes N from before CORA".

Limits and safety: CSRF on every POST, organization-scoped queries, staged
rows with personal data are cleared after commit and deleted after 7 days,
and CSV/Excel formula prefixes are neutralised on export.

## Risk engine

Score 0–100 from six weighted factors (must total 100):
days overdue 25, outstanding balance 20, missed instalments 15,
failed contact attempts 10, broken promises 20, repayment history 10.
Bands: Low ≤ 39, Medium 40–59, High 60–79, Critical ≥ 80. Three broken
promises force at least High. Every save stores a `weights_snapshot` so
historic scores stay explainable.

Payment, promise and attempt events rescore the account through
`includes/risk_events.php`.

## Tests

CLI scripts, no PHPUnit:

```bash
php tests/risk_engine_test.php
php tests/risk_events_test.php
php tests/auth_test.php
php tests/payments_test.php
php tests/messaging_test.php
php tests/tasks_test.php
php tests/import_test.php
php tests/promise_scenario.php
php tests/score_accounts.php
```

They create and delete their own organizations, so they can run against a live
database safely. `import_test.php` is the exception: it builds and drops its own
scratch database (`cora_import_test`) from `cora_schema_mysql.sql`, because
`activity_log` is append-only and would block deleting a test organization.

## Frontend workspace (React + TypeScript + Tailwind + shadcn)

The admin dashboard embeds a React component, `components/ui/glassy-dashboard.tsx`,
built into `public/assets/glassy/`. The PHP side never runs Node: it only serves
the prebuilt `app.js` / `app.css` and mounts the bundle into a div.

Structure (shadcn conventions):

```
components.json            shadcn config (aliases @/components, @/lib/utils)
components/ui/             UI components (glassy-dashboard.tsx, demo.tsx)
lib/utils.ts               cn() helper (clsx + tailwind-merge)
src/glassy/main.tsx        mount entry: reads #cora-glassy-root data attributes
src/glassy/index.css       Tailwind directives + embedded-panel overrides
tailwind.config.js         Tailwind (preflight off so the CDN pages keep their look)
vite.config.ts             builds to public/assets/glassy (publicDir disabled)
tsconfig.json              strict TS, @/* path alias
```

Install and build:

```bash
npm install          # react, gsap, @gsap/react, lucide-react, manrope, tailwind, vite
npm run build        # -> public/assets/glassy/app.js + app.css + fonts
npm run typecheck    # tsc --noEmit
```

The bundle is kept in `public/assets/glassy/` and is **not currently mounted** — the
admin dashboard no longer embeds the React panel. It stays in the repo (and is
one line away from being re-mounted) so the component can be reused later.

### Navigation: fixed left rail

`includes/cora_navigation.php` renders a fixed glass sidebar (`renderCoraSidebar()`,
also exported as the old `renderCoraHeader()` name) instead of the top bar:

- brand + current company / role at the top
- grouped links: **Workspace** for everyone, **Admin** for admins, **Company** for
  super admins (active item = coral/ink gradient pill)
- user card with profile link + sign-out at the bottom
- hamburger + off-canvas drawer under 1024px, Escape / scrim closes it

Pages keep calling `renderCoraHeader()`; the rail is fixed and the shared layout
CSS (`coraSidebarCss()` in `includes/theme.php`) offsets `body` by 292px and
widens the `w-[1400px]` content wrapper to 100%. The rail inherits the active
skin, so it is cream glass for admins and white/orange for officers. Print pages
(`payment_receipt.php`) render no rail.

### Glassy design system for every account

`includes/theme.php` picks the glassy skin for **any signed-in account** —
super admin, company admin/supervisor and officer — so the whole app shares one
visual language. Only public screens (login, setup) keep the original orange/sky
theme, because no session exists yet.

| Session | Skin |
| --- | --- |
| signed in (`user_id` in session), any role | Glassy: warm scene photo, cream glass panels, Manrope, ink/coral/teal |
| login, setup, no session | Original CORA orange/sky theme |

Admin is the reference implementation: dashboard, customers, accounts, payments,
promises, task board, activity log, staff, risk settings, ranked accounts,
profile and companies. Officer pages (my tasks, dashboard, customers, accounts,
ranked accounts, payments, promises, profile, add customer/account) use the same
skin tokens, so nothing looks like a separate product.

The skin is scoped under `html.cora-admin` and emitted by
`renderGlassyAdminTheme()`, so it cannot leak into public pages. It maps the
existing utility classes the pages already use:

- `.glass-card` / `.glass-pill` → translucent cream glass like the React panel
- `.orange-gradient` → coral primary buttons and active nav pills
- white/slate fills and borders → warm cream equivalents
- inputs, selects, tables, zebra rows, modals, scrollbars → warm variants

Background: `public/assets/glassy/scene.jpg` (the same photo the component uses),
painted as a fixed scene behind the page. Pages never have to include markup for
it — the theme CSS handles pages that don't call `renderCoraBackground()`.

### Add-customer dialog

"Add Customer" links (customers page and dashboard admin strip) open a dialog
instead of navigating: `includes/customer_modal.php` renders it once per page and
any link marked `data-customer-modal` opens it. The form posts to
`customer_add.php` over `fetch` (`ajax=1`), gets JSON back, shows validation
errors inline, then reloads the list so the new customer appears immediately.
The underlying page still works without JavaScript (plain POST → redirect to the
customer profile), and `.cora-modal` styling is shared by both skins.

### Dropdowns and progress bars

- Every `<select>` is upgraded at runtime into a glass button with a cream,
  rounded option panel (`initSelects()` in `renderCoraClientScripts()`). The real
  `<select>` stays in the form (hidden), so submits, `onchange` handlers, filters
  and no-JS behaviour are unchanged. Keyboard: Enter/Space opens, arrows move,
  Enter selects, Escape closes; the panel is `position: fixed` so it is never
  clipped by table scroll containers, and it flips upward near the viewport edge.
- The dashboard's two hero bars keep their original look (full bar + orange/striped
  split) but are fed by real figures: `total collected ÷ lifetime issued principal`
  (`ACCOUNT.Principal_Amount`, written on account creation and backfilled by the
  migration from balance + valid payments). The split bar shows recovered vs
  outstanding, and a small caption gives the lifetime issued total. The other bars
  (30-day share, promise fulfilment, risk coverage, risk mix) are data-driven too;
  a zero 30-day bar says so explicitly.
- Progress bars marked `data-cora-bar="NN%"` start at 0 and fill to their target
  (~900 ms ease-out) when they scroll into view (IntersectionObserver), with a
  2.5 s safety net and instant fill under `prefers-reduced-motion`. The real width
  is still in the markup for no-JS.

### Responsive layout and animated numbers

Layout rules live in `coraSidebarCss()` (shared by both skins):

- the `w-[1400px]` content wrapper is fluid (`width:100%; max-width:1400px`)
- at **≤1240px** the 12-column grids become two columns (`col-span-3/4` = one
  column, `col-span-5+` = full row), fixed card heights become auto, hero images
  stay 240px
- at **≤760px** every grid is one column, flex rows (`space-x-*`) wrap, fixed
  widths (`w-[600px]`, ...) cap at 100%, hero images drop to 180px
- tables always scroll inside their card (`.cora-table-scroll` wrapper added by
  the client script for tables that aren't already in an `overflow-x-auto` box)

The shared client script also animates numbers. Output a value with
`coraCountUp($value, 'UGX ')`, optionally a suffix and decimals:

```php
<?= coraCountUp($totalOutstanding, 'UGX ') ?>      // UGX 108,934,000
<?= coraCountUp($fulfillmentRate, '', '%') ?>      // 72%
<?= coraCountUp($payments30) ?>                    // 128
```

Each counter starts at zero, eases to the real value in ~0.9s, and only starts
when the element scrolls into view. The formatted real value is also in the
markup, so pages stay correct with JavaScript off; reduced-motion users get the
final value immediately. Counters are currently wired on the dashboard KPIs,
customers, accounts and payments totals.

To add more shadcn components later:

```bash
npx shadcn@latest add button
npm run build
```

### Super admin scope

A super admin has no company of their own, so company pages are only available
after opening one from the portfolio:

- platform scope (no company open): sidebar shows **Overview** and **Companies**
  only; `dashboard.php` renders the platform portfolio
- opening a company (`switch_org.php`, CSRF-protected) sets
  `$_SESSION['cora_company_view']` and unlocks the normal admin nav, including
  accounts, ranked accounts, promises, payments, staff, risk settings and activity
- direct visits to a company page while no company is open redirect to
  `dashboard.php?scope=companies` with a short explanation
  (`requireCompanyScope()` in `includes/auth.php`)
- **All companies** in the sidebar or the dashboard banner returns to the portfolio
- **Payments** is available in both scopes: `payments.php` shows the open company,
  `payments.php?scope=all` is a read-only platform ledger with a Company column and
  a company filter. Voiding and receipts stay inside a company

### Pausing a company

The platform owner can pause any company from `organizations.php` (table row
**Pause**) or from a card on the super-admin portfolio. Pausing sets
`ORGANIZATION.Is_Active = 0` and nothing else:

- staff of that company are signed out within a minute (`requireLogin()` re-checks
  the flag at most once a minute) and get "This company is temporarily paused"
  on the login page; signing in is refused while paused
- the company cannot be opened or switched into
- all customers, accounts, payments, tasks and the audit log stay untouched

**Reactivate** restores access immediately. Both actions are CSRF-protected,
super-admin only, and write a `company_deactivated` / `company_activated` row to
that company's activity log. Pausing the company you are currently working in
moves your session to another active company first; the last active company
cannot be paused.

### Lifetime issued principal

`ACCOUNT.Principal_Amount` holds the principal a loan was issued with. It is
written by `models/Account.php` when an account is created and by
`public/seed_cases.php` for demo data; `scripts/migrations/migrate.php` adds the
column and backfills old rows with `GREATEST(Outstanding_Balance, valid payments)`
so the dashboard can show recovery against everything ever issued, not only the
current book.

## Security notes

- CSRF token required on every POST form (`csrfGenerateToken()` / `csrfValidateToken()`).
- All queries filter by `Organization_ID`. Officers can open any account in their own
  company (e.g. from Ranked Accounts) but the page is read-only unless the account is
  assigned to them (`canAccessAccount()`); payment, SMS and promise actions stay gated.
- `activity_log` is append-only at the database level (BEFORE UPDATE/DELETE triggers).
- Sessions are regenerated on login; passwords use `password_hash()`.
- Set `config/database.php` credentials from environment variables in production
  and serve only the `public/` directory.

## Spreadsheet exports

`phpoffice/phpspreadsheet` 5.12 is installed via Composer (`vendor/`,
git-ignored). Requires the `zip` and `gd` PHP extensions. `composer.bat` runs
`composer.phar` with XAMPP's PHP.
