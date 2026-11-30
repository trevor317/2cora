# Deploying CORA

CORA is a PHP 8 application with a MySQL/MariaDB database. It is **not** a
static site and **not** a Node application, which rules out Vercel, Netlify and
GitHub Pages: those hosts have no PHP runtime and no database. The React bundle
in `public/assets/glassy/` is prebuilt static asset *for* the PHP pages; it does
not make the app deployable on a static host.

What the app needs:

| Requirement | Why |
|---|---|
| PHP 8.1+ with `pdo_mysql` and `mbstring` | Database access; name and CSV handling |
| MySQL 8.0+ or MariaDB 10.4+ | The schema uses `CHECK` constraints and generated defaults |
| Document root pointing at `public/` | Everything else is code and configuration and must not be served |
| HTTPS | Passwords and client financial data travel over it |

The container in this repo is `php:8.2-apache` with the document root moved to
`public/`, so the code above it is outside the web root rather than just denied
by a rule.

---

## Choosing a host

| Option | Rough cost | Effort | Choose it when |
|---|---|---|---|
| **cPanel shared hosting** (HostPinnacle, Truehost, Hostinger) | $3–8/mo | lowest: upload, import the schema, set five env vars | You want it live this week and nobody is on call to patch a server |
| **Small VPS + this Dockerfile** (DigitalOcean, Hetzner, Contabo) | $5–12/mo | medium: you own updates, TLS, backups | You need staging + production, a cron schedule, and full control |
| **Railway / Render** | $5–20/mo | low: `git push` | A pilot or demo, or a managed database you do not want to run |
| **Vercel / Netlify / GitHub Pages** | — | — | Never. No PHP runtime, no MySQL |

**Recommendation for CORA:** start on **cPanel shared hosting from an East African
provider** if the team has no one to maintain a server. It gives PHP 8, MySQL,
cron and free TLS, it is the closest thing to the XAMPP setup you develop on, and
it keeps latency low for Ugandan users. Move to the **VPS + Docker** setup when
you need a staging copy or automated deploys — the container in this repo is
ready for it.

Whichever you choose, the app itself needs no code changes: `config/database.php`
reads `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` and `DB_PASS` from the
environment.

---

## 1. Run it locally with Docker

```bash
cp .env.example .env          # then change DB_PASS and DB_ROOT_PASS
docker compose up --build     # first run imports cora_schema_mysql.sql
```

Open <http://localhost:8080/login.php>.

A fresh database has **no users** — the schema is structure only — so create the
first platform administrator:

```bash
docker compose exec app php scripts/create_super_admin.php \
    you@company.com 'a-strong-password' 'Your Name' 'Your Company'
```

That account is created with `Must_Change_Password = 1`: the password you type
is only a first key and is replaced the first time you sign in. From the
platform overview you then create companies, each with its own company admin.

To rebuild after pulling changes: `docker compose up --build -d`.
The database lives in the `cora_db` volume, so rebuilding the app keeps the data.

---

## 2. Railway (closest to one-click for MySQL)

1. **New Project → Deploy from GitHub repo**, pick the repository. Railway finds
   the `Dockerfile`.
2. **New → Database → MySQL** (or MariaDB) in the same project.
3. On the app service, **Variables**, add:

   | Variable | Value |
   |---|---|
   | `DB_HOST` | the MySQL host from the database service |
   | `DB_PORT` | its port |
   | `DB_NAME` | database name |
   | `DB_USER` / `DB_PASS` | its user and password |

   Railway's database variables (`MYSQLHOST`, `MYSQLUSER`, …) can be referenced
   directly, e.g. `DB_HOST = ${{MySQL.MYSQLHOST}}`.
4. **Settings → Networking → Public Networking**, target port **80** (the Apache
   container listens there, not on `$PORT`).
5. Import the schema once, against the managed database:

   ```bash
   mysql -h <host> -P <port> -u <user> -p <db> < cora_schema_mysql.sql
   ```

   …or `docker compose exec` equivalent, then run the bootstrap script with the
   production environment variables in place.
6. Enable **HTTPS** (automatic on Railway) and uncomment
   `session.cookie_secure = 1` in `docker/php.ini`.

## 3. Render, Fly.io, or any Docker host

The image is a plain container on port **80**, so anything that runs Docker
works. Two notes:

- **Render has no managed MySQL** — use an external one (Aiven, PlanetScale,
  or a Railway database) and pass `DB_*` variables to the web service.
- Expose port **80**, not `$PORT`; this image does not read a `PORT` variable.
  If your platform insists on one, override Apache's listen port in
  `docker/apache-vhost.conf` and in `ports.conf`.

## 4. Shared hosting / cPanel (no Docker)

This is closest to the XAMPP setup you develop on.

1. Upload the project **above** the web root where possible; if you must upload
   it inside `public_html`, the project-root `.htaccess` denies `config/`,
   `includes/`, `models/`, `.sql` files and dotfiles — keep it.
2. Better: set the domain's document root to the `public/` folder.
3. Create a MySQL database and user in cPanel, then import
   `cora_schema_mysql.sql` through phpMyAdmin.
4. Set the `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` environment
   variables, or edit the defaults in `config/database.php`.
5. Run `php scripts/create_super_admin.php …` from SSH, or import a user row by
   hand with a `password_hash()`-generated value.

---

## 4a. GitHub: what it can and cannot do

**GitHub Pages cannot host this app.** Pages serves static files only — no PHP
runtime, no MySQL. Uploading CORA there would publish the `.php` source as
downloadable text with nothing executing. It is the same limitation as Vercel.

What GitHub *can* do for free:

| Feature | Use it for |
|---|---|
| **Codespaces** (120 core-hours/month on the Free plan) | Running the **real app** — Apache, PHP 8.2 and MariaDB — in a browser-accessible environment |
| Actions | Building and pushing the Docker image, running `php -l` on every push |
| Pages | A static landing page or documentation, never the application |

### Run CORA free in a Codespace

The repository already contains a `.devcontainer`, so:

1. On the GitHub page for `trevor317/2cora`: **Code → Codespaces → Create codespace on main**.
2. Wait for the build. `scripts/codespace_bootstrap.sh` starts MariaDB, imports
   the schema and creates an administrator, printing the credentials in the
   terminal.
3. In the **Ports** tab, port **8080** is forwarded; open it (visibility is set
   to public in `.devcontainer/devcontainer.json`, so the URL works for anyone).

> **If VS Code says** *"Starting directory (cwd) /var/www/html does not exist"* — the
> container started without the repository mounted where Apache serves from.
> The fix is already in `.devcontainer/`: `workspaceMount` binds the checkout to
> `/var/www/html`. Pull the latest commit, then run **Codespaces: Rebuild
> Container** (Command Palette) so the new mount is applied.

Limits to know: a Codespace **stops when idle** (30 minutes by default) and the
forwarded URL dies with it — start it again to get the same app back on a new
URL. Free accounts get 120 core-hours a month, which is roughly 60 hours of a
2-core machine. The database lives in the Codespace volume and is discarded if
the Codespace is deleted, so this is a demo and development environment, not a
place for a real loan book.

---

## 4b. Hosting it for free

Free PHP hosting still exists; what does not exist is free hosting that behaves
like production. Use it for a pilot, a demo or a coursework submission with test
data — not for a live book of client loans, because there are no backups you
control and accounts are suspended for using too many resources.

| Route | Cost | Catch |
|---|---|---|
| **Cloudflare quick tunnel** from your own PC | free, no signup | The URL dies when the laptop sleeps |
| **InfinityFree** | free, no card | Subdomain only, no cron, ~10 MB PHP upload limit |
| **HelioHost** | free, no card | Unlimited databases and cron, smaller disk, occasional signup queue |
| **Oracle Cloud Always Free** | free forever, card for identity check (not charged) | Real VM — you install PHP/MySQL and keep it patched |

### Fastest zero-cost demo: a tunnel

```bash
npx cloudflared tunnel --url http://localhost:80
```

Open the printed `https://…trycloudflare.com/CORA/public/login.php`. Real app,
real database, HTTPS, no account. It only lives while your machine is on.

### InfinityFree / HelioHost (no card)

Neither panel lets you point the document root at `public/`, so the project goes
in `htdocs/` whole and a rewrite serves everything out of `public/`:

1. Sign up, create the account, and note the FTP details and the subdomain.
2. Create a **MySQL database** in the control panel. The host gives you a name
   like `if0_12345678_cora_db` with its own user and password.
3. Upload the project into `htdocs/` (FTP or the file manager).
4. Copy `deploy/flat-root.htaccess` to `htdocs/.htaccess`. It forwards every
   request into `public/` and refuses `config/`, `includes/`, `models/`,
   `scripts/` and `*.sql`.
5. Copy `config/database.local.example.php` to `config/database.local.php` and
   put the database details in it. This file is gitignored; the environment
   variables used by the container stay untouched.
6. Import `cora_schema_mysql.sql` through phpMyAdmin.
7. Create the first administrator over the host's terminal, if it has one:

   ```bash
   php scripts/create_super_admin.php you@company.com 'a-strong-password'
   ```

   If there is no shell, run it locally against the hosted database by pointing
   `DB_*` at the host, then delete nothing else.
8. Open `https://<subdomain>/login.php`.

Caveats specific to these hosts: no cron on InfinityFree (so no nightly rescore
or backup — export the database by hand), a PHP upload limit around 10 MB (split
large CSV imports), and outbound connections restricted (the SMS gateway is
simulated, so nothing needs them).

---

## 4c. Moving CORA to another computer

Three routes, easiest first. None of them needs the original machine afterwards.

**1. Docker — nothing to install but Docker Desktop**

```bash
git clone https://github.com/trevor317/2cora
cd 2cora
cp .env.example .env          # set DB_PASS and DB_ROOT_PASS
docker compose up --build
```

Then create your administrator and open <http://localhost:8080/login.php>:

```bash
docker compose exec app php scripts/create_super_admin.php you@company.com 'a-strong-password'
```

**2. XAMPP / WAMP — the setup you already know**

1. Install XAMPP (PHP 8.1 or newer), start Apache and MySQL.
2. Copy the project into the `htdocs` folder, e.g. `C:/xampp/htdocs/CORA`.
3. phpMyAdmin → create a database (`cora_db` by default) → import
   `cora_schema_mysql.sql`.
4. Copy `config/database.local.example.php` to `config/database.local.php` and
   fill it in — or change nothing if you are using XAMPP's default `root` with
   no password.
5. From the command line: `php scripts/create_super_admin.php you@company.com 'a-strong-password'`
6. Open <http://localhost/CORA/public/login.php>.

**3. Codespace — nothing installed at all**

See §4a: Code → Codespaces → Create codespace. Works from any machine with a
browser, including one you do not own.

### Carrying the data across

The repository holds code, never your database. On the old machine:

```bash
DB_PASS='…' ./scripts/backup_db.sh          # writes storage/backups/cora-<date>.sql.gz
```

Copy that file to the new machine, then:

```bash
DB_PASS='…' DB_NAME=cora_db ./scripts/restore_db.sh storage/backups/cora-20261129-020000.sql.gz
```

`restore_db.sh` refuses to run against a database that already has customers
unless you pass `--force`, because a restore replaces the tables. It ends by
reporting how many customers and users came back, so you can see the move worked
before anyone signs in.

**The one thing that does not travel by itself:** `config/database.local.php`.
It is gitignored on purpose — recreate it on the new machine.

---

## 4d. Importing into shared hosting (the foreign-key error)

A phpMyAdmin export ends with `ALTER TABLE ... ADD CONSTRAINT ... FOREIGN KEY`
statements. Those are the usual place a shared-host import dies, and the message
blames foreign keys even when the real cause is one of three things:

| Error | Real cause | Fix |
|---|---|---|
| `1227` / `1449` | Triggers carry ``DEFINER=`root`@`localhost``, and the host has no root user | Strip DEFINER (the generated file does) |
| `1452` | A log row points at a user/account that no longer exists | Clear the orphans first |
| `1215` | Column collations differ between the child and parent tables | Create the database as `utf8mb4_general_ci` and import the generated file |

**Build a hosting-safe dump:**

```bash
php scripts/make_hosting_dump.php
```

It writes three files into `deploy/`:

- `cora-hosting-import.sql` — structure, data and triggers, **no foreign keys and
  no DEFINER**. Import this into an empty database.
- `cora-hosting-import.sql.gz` — the same, 170 KB instead of 985 KB, for hosts
  that cap upload size.
- `cora-hosting-constraints.sql` — the 27 foreign keys as a separate, optional
  step. It drops the append-only trigger, deletes orphaned log rows, adds the
  constraints and puts the trigger back.

**You do not need the third file.** CORA never relies on a cascade: companies are
deactivated rather than deleted, and accounts and customers are never removed. The
database is fully usable without foreign keys — they are a safety net, not a
dependency.

Verified end to end on a database created with a *different* default collation
(`utf8mb4_unicode_ci`) than the source: 14 tables, 265 customers, 1,183 log rows
imported, both triggers present, and afterwards 27 constraints applied with both
triggers still in place.

---

## 4e. "Access denied" / connection refused on a Hostinger-style host

On shared hosting PHP and MySQL are **the same machine**, so the application must
connect to `localhost`. The `srv….hstgr.io` hostname is the *external* address: it
only works from your own PC, and only after your IP is whitelisted.

That is the whole trap. Three symptoms, three causes:

| Message | What it means | Fix |
|---|---|---|
| `1045 Access denied for user 'u…'@'<your IP>'` | The user may not connect from your IP, or the password differs | Server: use `localhost`. Remote tools: hPanel → Databases → **Remote MySQL** → add your public IP |
| `2002/2003 Connection refused` | Port 3306 is closed to you | Same as above — remote access is off until the IP is whitelisted |
| `1049 Unknown database` | The name is wrong | Copy it exactly from hPanel, including the `u…` prefix |

**On the server**, `config/database.local.php` should look like the file in
`deploy/database.local.php`:

```php
return [
    'host'     => 'localhost',      // not srv1017.hstgr.io
    'port'     => '3306',
    'database' => 'u…_cora',
    'username' => 'u…_cora',
    'password' => '…',
];
```

**Verify the whole chain** once the files are up:

```bash
php scripts/doctor.php
```

It reports the PHP version and required extensions, whether the configuration
file exists, whether the connection opens, whether the 14 tables are there,
whether any account exists, whether `CUSTOMER` has the `First_Name` column
(an out-of-date database is the classic "it worked on my PC"), and how many
slides and covers shipped. It prints the host, database and user but never the
password, and exits non-zero if anything is broken.

---

## 5. Backups and scheduled jobs

Two things run on a timer in production.

**Nightly database backup** — `scripts/backup_db.sh` uses the same `DB_*`
variables, gzips the dump, checks that it actually contains the tables, and
prunes anything older than 14 days:

```cron
15 2 * * * cd /var/www/cora && ./scripts/backup_db.sh >> /var/log/cora-backup.log 2>&1
```

On cPanel, paste the same line into **Cron Jobs** (adjust the path). Copy the
dumps off the host — a backup on the same disk as the database is not a backup.

**Daily risk rescore** — `scripts/rescore_daily.php` refreshes every open
account's score so the ranked list is not stale:

```cron
30 2 * * * cd /var/www/cora && php scripts/rescore_daily.php >> /var/log/cora-rescore.log 2>&1
```

Test a restore before you rely on either: download a dump, import it into a
scratch database, and confirm the row counts look right.

---

## 6. Before real client data goes in

- [ ] Change every default database credential; never run with `root`/empty.
- [ ] Delete the seeded demo accounts (`admin@cora.local`, `supervisor@cora.local`,
      `officer@cora.local`, `admi@skf.com`, `james@cora.com`) from any database
      that is not a local demo.
- [ ] Serve over HTTPS and set `session.cookie_secure = 1`.
- [ ] Replace `CORA_SUPPORT_EMAIL` in `includes/subscription.php` with the real
      address that lapsed companies are told to write to.
- [ ] Put real credentials in `config/messaging.php` before anyone believes an
      SMS was sent — the “simulated delivery” notice in the send confirmation
      disappears once a real key is present.
- [ ] Schedule `scripts/rescore_daily.php` once a day (cron or a host scheduler).
- [ ] Take database backups; `activity_log` is append-only by trigger, so it is
      the audit trail and must not be truncated.
- [ ] The browser must reach the app over one origin: there is no CORS setup,
      so do not split frontend and backend across domains.
