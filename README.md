# Kenya Voter Explorer

A public site and JSON API for IEBC voter registration statistics by county, constituency and
ward: totals, youth (18–35) and sex breakdowns, rankings, comparisons, growth between
snapshots, maps and share graphics. It holds aggregate counts only, never personal voter data.

- Core PHP 8.2+ (no framework), Composer, Twig, MySQL 8 or MariaDB 10.6+ through PDO.
- Tailwind CSS compiled at build time (no CDN), HTMX, Chart.js, Leaflet, html-to-image, all
  served from `public/assets`.
- Optional Redis cache (file cache by default).

## Setup

```bash
git clone https://github.com/alumasinde/datascan.git && cd datascan
composer install --no-dev
cp .env.example .env            # then edit: APP_URL, DB_*, ADMIN_PATH
npm ci && npm run build         # Tailwind CSS + browser libraries into public/assets
```

The built `public/assets` files are committed, so a server without Node can skip `npm`.
Run `npm run build:css` again after changing templates or `resources/css/app.css`.

Create the database and user, then:

```bash
php bin/console migrate
ADMIN_PASSWORD='a long password' php bin/console admin:create --email=you@example.com --name="Your Name"
```

Point the web server's document root at `public/`. Apache uses `public/.htaccess`. For nginx:

```nginx
root /var/www/datascan/public;
location / { try_files $uri /index.php$is_args$args; }
location ~ \.php$ { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root/index.php; fastcgi_pass unix:/run/php/php8.3-fpm.sock; }
```

`storage/` (logs, cache, uploaded files) must be writable by PHP. For local work:
`php -S 127.0.0.1:8000 -t public public/index.php`.

### Shared cPanel hosting

Everything runs in plain PHP: no shell commands, no `proc_open`/`exec`, no poppler or other
programs to install. PDFs are read by the built-in reader in `src/Import/Pdf`.

1. Upload the project (with `vendor/`, or run `composer install --no-dev` in cPanel's
   Terminal) **outside** `public_html`, for example `~/datascan`.
2. Point the domain's document root at `~/datascan/public` (Domains > Manage). If the host
   will not let you change it, copy the contents of `public/` (including `.htaccess` and
   `.user.ini`) into `public_html` and set `$root` in `public_html/index.php` to
   `dirname(__DIR__) . '/datascan'`.
3. Select PHP 8.2 or newer (MultiPHP Manager or Select PHP Version) with `pdo_mysql`,
   `mbstring`, `zlib` and `fileinfo`. `zip` is needed only for `.xlsx` uploads.
4. Create the database and user (MySQL Databases), fill in `.env`, then run
   `php bin/console migrate` and `admin:create` from the Terminal. Without a Terminal, import
   `database/migrations/*.sql` in phpMyAdmin in order.
5. `public/.user.ini` asks for 32 MB uploads, 256 MB of memory and 300 seconds per request.
   Most cPanel hosts (PHP-FPM or LiteSpeed) honour it; if not, set the same values in MultiPHP
   INI Editor. The upload page shows the limit the server really allows.

What fits: IEBC's largest PDF (the 63-page ward list of 8 Dec 2026, 8.5 MB) is read in about
1 second with about 33 MB of memory; the 2022 PDFs need 2 to 10 MB. The 2022 per-polling-station
list (5.3 MB of text, 46,229 rows) needs about 95 MB, and the import raises PHP's limit for that
request where the host allows it. A file that is too big for the server's upload or memory
limit gets a plain message naming the limit, not a blank error page. For very large lists,
import IEBC's text file or a CSV instead of the PDF.

`PDFTOTEXT_BIN` in `.env` is optional and off by default. On a server where PHP may start
programs and poppler is installed, set it to `pdftotext` (or its full path, such as
`C:\poppler\bin\pdftotext.exe` on Windows) and PDFs are read with it instead. If it cannot
run, the built-in reader is used, so a wrong setting never stops an import.

## Admin area

The sign-in page is wherever `ADMIN_PATH` says, for example `ADMIN_PATH=platform/login`.
Every admin page lives under the same prefix (`/platform/...`); nothing answers at `/admin`.
Pick a path that is not easy to guess. `ADMIN_PREFIX` can set a different prefix.

Sessions are bound to the browser, time out after `SESSION_IDLE_MINUTES` idle or
`SESSION_MAX_HOURS` in total, and the cookie is limited to the admin prefix. Accounts lock for
`LOGIN_LOCKOUT_MINUTES` after `LOGIN_MAX_ATTEMPTS` wrong passwords; there is also a per-address
limit. Every form carries a CSRF token. Sign-ins, imports, publishing and changes to users,
roles and keys go to the audit log.

Roles are sets of permissions edited in the admin area. Four roles come built in
(Super Administrator, Data Manager, Publisher, Viewer); add your own under Roles.

## Loading IEBC data

Each IEBC date becomes one snapshot. Snapshots are never overwritten by a later date, and the
public site only shows published ones.

1. **Upload** the file under Imports (PDF, TXT, CSV or Excel). Give the "as at" date when the
   file does not print one (IEBC's 2022 per-constituency and per-centre files), and optionally
   the national total from IEBC's notice. The file is checked and nothing is saved yet.
2. **Read the report**: rows read, totals by county, errors and warnings. A file whose rows do
   not add up to its own printed totals has errors and cannot be imported.
3. **Import**. The snapshot for that date is rebuilt and checked: wards add up to
   constituencies, constituencies to counties, counties to the printed national total, and
   every area is present. If two IEBC files for the same date disagree (the 2022 centre and
   ward files differ by 87 voters in Kimilili), the import stops unless you tick "accept
   differences"; each difference is then recorded.
4. **Accept exceptions** if any, with a note. The note is shown on the public About page.
5. **Publish.** Withdraw takes a snapshot off the site again without deleting it.

A draft that was never published can be deleted (snapshot page, "Delete this draft", or
`snapshot:delete-draft DATE`), for example after importing a file with the wrong date. Rebuild
re-runs the checks without taking a published snapshot off the site.

**Polling stations.** IEBC's 2022 per-polling-station list (`rov_per_polling_station.txt`, or the
same list as a PDF) loads like any other file for its date. It must add up to its printed total
(46,229 stations, 22,120,458 voters in 2022) and is compared with the other files of that date.
Ward pages then list each registration centre with its polling stations, and county,
constituency and ward pages show centre and station counts. When only the registration centre
list is loaded, station counts come from the count it prints per centre. A later snapshot
without its own list shows the latest published one, with its date.

The same steps from the command line:

```bash
php bin/console import data/iebc/2026-12-08-ward-registration.pdf --expected-total=25442749
php bin/console snapshot:publish 2026-12-08

for f in rov_per_county.pdf rov_per_constituency.pdf rov_per_caw.pdf rov_per_prison.pdf rov_for_citizens_residing_outside_Kenya.pdf; do
  php bin/console import data/iebc/2022/$f --as-at=2022-06-21
done
php bin/console import data/iebc/2022/rov_per_Reg_Centre.txt --as-at=2022-06-21 --accept-differences
php bin/console import data/iebc/2022/rov_per_polling_station.txt --as-at=2022-06-21 --accept-differences
php bin/console snapshot:accept 2022-06-21 --note="IEBC's centre and ward files differ by 87 voters in Kimilili wards 1111 and 1112."
php bin/console snapshot:publish 2022-06-21
```

`data/iebc/` holds the IEBC files used so far. IEBC files that are scans with no text layer, and
new-registration or transfer reports, are recognised and refused. So are password-protected
PDFs.

### What the figures mean

- **Official**: counts as IEBC printed them.
- **Calculated**: shares, ranks and changes worked out from official counts.
- **Insights**: sentences describing those numbers.

Where IEBC gives no breakdown (the 2022 files have totals only), the site and API show
"not published" and `null`; nothing is estimated. Age is only ever 18–35 and 36+, the two
bands IEBC publishes. Diaspora (048) and Prisons (049) are shown but left out of county rankings.

## Public API

Versioned under `/api/v1`, read-only, JSON, no key needed. Full list and examples at
`/developers`. A few:

```
GET /api/v1/overview?snapshot=2026-12-08
GET /api/v1/counties/{id}
GET /api/v1/wards?county_id=47&sort=youth_share&order=desc&page=1&limit=20
GET /api/v1/rankings?level=constituency&metric=youth_share
GET /api/v1/comparisons?level=county&ids=47,22
GET /api/v1/trends?level=county&id=47
GET /api/v1/exports/csv?level=ward&county_id=47
GET /api/v1/wards/{id}/polling-stations
```

Each address is limited to `API_RATE_LIMIT_PER_MINUTE` requests a minute. Partners can get an
API key (admin area, API keys) with a higher limit, sent as `X-API-Key`. Only a hash of the key
is stored.

## Maps

`public/geo/` holds county, constituency and ward boundaries already matched to IEBC codes.
See `public/geo/README.md` for sources, licences and how to rebuild them with
`php bin/console geo:build`.

## Tests

```bash
mysql -e "CREATE DATABASE voter_explorer_test; GRANT ALL ON voter_explorer_test.* TO 'voter'@'localhost'"
composer test        # or: php tests/run.php
php tests/run.php --unit   # parser checks only, no database
php -d disable_functions=proc_open,popen,exec,shell_exec,system,passthru tests/run.php --unit
```

The last line runs the parser checks the way shared hosting does, with no way to start
programs. Every IEBC PDF must still read, and where pdftotext is available the normal run
checks that the built-in reader gives exactly the same rows as pdftotext for every file.

The full run empties the test database (`TEST_DB_DATABASE`, its name must contain "test"),
imports the real IEBC files from `data/iebc`, publishes both snapshots, then starts PHP's
built-in server and checks the public pages, the API and the admin area over HTTP: the
configured admin path, CSRF, lockout, roles and API keys. That server runs with process
functions disabled, 128 MB of memory and a 4 MB upload limit, like a small shared host, and
a PDF is uploaded through the admin form.
