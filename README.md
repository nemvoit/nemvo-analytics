# Nemvo Analytics

Self-hosted, cookieless web analytics for WordPress, with company identification and bot detection. Statistics are stored in your own database, and nothing is sent to third parties.

![The dashboard](.wordpress-org/screenshot-1.png)

## What it does

- **The usual reports.** Visitors, visits, pageviews, duration, bounce rate, time on page, scroll depth and conversions, compared with the previous period or the same period last year. You also get traffic sources and UTM campaigns, top, entry and exit pages, page journeys, a world map, devices, a weekday × hour heatmap, goals and events.
- **Who visits.** Every visit's network is looked up locally. Organisations with their own network are named. On internet-provider networks, optional reverse DNS (off by default) tells an office line (`fw.acme.se` → *acme.se*) from a home line, so you can see when a prospect's office reads your pricing page.
- **Server hits and JavaScript together.** Every page request is recorded on the server and matched with the tracker's hit, so bots and visitors without JavaScript are counted, and nothing twice.
- **People and bots, separated.** Nothing is blocked. Every visit gets a bot score from request, network, browser and behaviour signals, plus an optional proof of work: built in, or a self-hosted [Cap](https://capjs.js.org) server. The dashboard shows people by default and can switch to automated traffic, listing what was filtered out and why.
- **Drill down anywhere.** Every chart point, map country, heatmap cell and table row filters the whole dashboard. The visit log opens single visits with their pages, time on each page, events and classification.
- **Private by design.** No cookies, no identifiers in the browser and no fingerprinting; local storage only holds an opt-out flag for visitors who opt out. Visitors are counted with a daily-salted hash, and IP addresses and hostnames are never stored.
- **Fast.** The tracker is about 3 KB gzipped and printed inline. A hit is a handful of small queries in one transaction, written after the response has been sent. An optional Valkey queue writes batches of hundreds.

## Requirements

WordPress 6.2 or later and PHP 7.4 or later, with MySQL 5.7+ or MariaDB 10.4+. Optional: Valkey or Redis for the queue, a Cap server, and a separate MySQL/MariaDB database for statistics.

Nemvo Analytics is built for sites **without page caching or a CDN in front**. It works with them, but JavaScript optimizers can delay the tracker and proxies hide visitor addresses. The setup checklist and Site Health warn about both.

## Install

Download `nemvo-analytics-x.y.z.zip` from [Releases](https://github.com/nemvoit/nemvo-analytics/releases) and upload it under **Plugins › Add New › Upload Plugin**. Statistics are collected as soon as the plugin is active. Then open **Nemvo Analytics › Settings**: its setup checklist shows what is worth doing next, such as downloading the free IP databases (countries, and networks for company identification) or adding goals.

## Configuration

Everything can be set on the settings page. Connections can also come from `wp-config.php` constants or environment variables, which win over the settings page. Each of these also accepts a `_FILE` variant pointing at a file, for Docker secrets.

| Variable | Purpose |
|---|---|
| `NEMVO_ANALYTICS_DB_HOST`, `_NAME`, `_USER`, `_PASSWORD`, `_PREFIX` | External statistics database. `_PREFIX` defaults to `nemvo_analytics_`; the old default `nemvo_` is treated as `nemvo_analytics_` and its tables are renamed. |
| `NEMVO_ANALYTICS_KEY` | Key for the passwords and keys saved on the settings page (default: derived from the WordPress salts) |
| `NEMVO_ANALYTICS_STORAGE` | `local` or `external`: where a new installation starts. After that, **Move statistics** on the settings page decides. |
| `NEMVO_ANALYTICS_QUEUE_URL` | `redis://[:password@]host[:port][/db]` turns the queue on |
| `NEMVO_ANALYTICS_QUEUE_PREFIX` | Key prefix (default `nemvo:`) |
| `NEMVO_ANALYTICS_CAP_URL`, `_SITE_KEY`, `_SECRET`, `_PUBLIC_URL` | Cap server |

### Everything with Docker Compose

```yaml
x-wordpress-env: &wordpress-env
  WORDPRESS_DB_HOST: db
  WORDPRESS_DB_USER: wordpress
  WORDPRESS_DB_PASSWORD_FILE: /run/secrets/db_password
  WORDPRESS_DB_NAME: wordpress
  NEMVO_ANALYTICS_DB_HOST: statsdb
  NEMVO_ANALYTICS_DB_NAME: analytics
  NEMVO_ANALYTICS_DB_USER: analytics
  NEMVO_ANALYTICS_DB_PASSWORD_FILE: /run/secrets/analytics_db_password
  NEMVO_ANALYTICS_QUEUE_URL: redis://valkey:6379/0
  NEMVO_ANALYTICS_CAP_URL: http://cap:3000
  NEMVO_ANALYTICS_CAP_SITE_KEY: your-site-key
  NEMVO_ANALYTICS_CAP_SECRET_FILE: /run/secrets/cap_secret

services:
  wordpress:
    image: wordpress:php8.3-apache
    environment: *wordpress-env
    volumes: [wordpress:/var/www/html]
    secrets: [db_password, analytics_db_password, cap_secret]

  analytics-worker:              # writes queued hits in batches
    image: wordpress:cli-php8.3
    user: "33:33"
    command: wp nemvo-analytics queue work --loop
    environment: *wordpress-env
    volumes: [wordpress:/var/www/html]
    secrets: [db_password, analytics_db_password, cap_secret]

  db:                            # WordPress
    image: mariadb:11.4
    # ...

  statsdb:                       # statistics
    image: mariadb:11.4
    environment:
      MARIADB_DATABASE: analytics
      MARIADB_USER: analytics
      MARIADB_PASSWORD_FILE: /run/secrets/analytics_db_password
      MARIADB_RANDOM_ROOT_PASSWORD: "1"
    secrets: [analytics_db_password]
    volumes: [statsdb:/var/lib/mysql]

  valkey:                        # queue (db 0) and Cap (db 1)
    image: valkey/valkey:9-alpine
    command: valkey-server --save "" --appendonly no --maxmemory 128mb --maxmemory-policy noeviction

  cap:
    image: tiago2/cap:latest
    environment:
      ADMIN_KEY: ${CAP_ADMIN_KEY}
      REDIS_URL: redis://valkey:6379/1
    ports: ["127.0.0.1:3000:3000"] # dashboard, server only

secrets:
  db_password: { file: ./secrets/db_password.txt }
  analytics_db_password: { file: ./secrets/analytics_db_password.txt }
  cap_secret: { file: ./secrets/cap_secret.txt }

volumes:
  wordpress:
  statsdb:
```

Each piece is optional: leave out the services and variables you don't need. The settings page has a step-by-step version of each.

## How it works

```
page request ─► template_redirect: recorded on the server (pageview id P)
                │  the page carries P to the tracker
browser ── tracker.js (inline, ~3 KB) ──► POST /wp-json/nemvo-analytics/v1/e  (pageview P)
                                             │  validate, attribute source, parse device,
                                             │  locate (IP database or time zone), network + company,
                                             │  bot signals; the IP stays in memory only
                                             ▼
                          ┌──── queue on? ── Valkey list ── worker (batches of 500) ──┐
                          │                                                           ▼
                          └──── no ─────────────────────────────────────────► Processor
                                                                   one transaction per batch:
                                                                   sessions, pageviews, events
```

- **Server and browser, matched.** Every page request is recorded on the server before the page is sent. The tracker's hit carries the same pageview id and confirms that pageview: it adds time on page, scroll, screen and human signals, and removes the "did not run JavaScript" signal. A cached copy of a page re-used by someone else gets a new id, so nobody's pageviews are merged.
- **Visitors** are a SHA-256 hash of a rotating secret salt, the site, the IP address and the user agent. The salt changes daily by default, so a visitor is only recognised within one day.
- **Sessions** end after 30 minutes without activity. A single-page visit counts as engaged (not a bounce) after 10 seconds of attention, an event, or a second page.
- **Engaged time** only counts while the tab is visible and the visitor was active in the last five minutes.
- **Networks:** the ASN database gives the network owner. Hosting, education and government networks are recognised by name and number. On ISP networks, a forward-confirmed reverse DNS name separates home, mobile and business lines.
- **Bot score:** the sum of signal weights, from 0 to 100. Visits at or above the threshold (50 by default) count as automated. The settings page lists all signals and their weights.
- **Storage:** WordPress's own database by default, in `{prefix}nemvo_analytics_sessions`, `_pageviews`, `_events` and `_meta` (up to 1.0.2 `{prefix}nemvo_*`; renamed on update in one atomic `RENAME TABLE`, only when the new tables don't exist yet). Statistics can be moved to an external MySQL/MariaDB database and back while tracking continues. `Install::DB_VERSION` drives upgrades; `dbDelta` keeps both databases' tables current.
- **REST:** `nemvo-analytics/v1`. The public routes are `POST /e` (hits) and `POST /cap/challenge|redeem` (the Cap relay), throttled per anonymous visitor (`nemvo_analytics_rate_limit`). Reports (`/stats/*`) and admin actions (`/admin/*`) need a capability, answer 401/403 before looking at parameters and are not in the REST index. All routes also answer under `nemvo/v1`, the namespace up to 1.0.2, for pages cached before an update.

## Linking to visits from other code

Another plugin or a theme can tie what a visitor does (a form sent, a download, a search) to the
visit in the dashboard, through three filters (`includes/class-visits.php`):

```php
// When it happens: the anonymous visitor reference of this request ('' when it is not tracked).
$visitor = apply_filters( 'nemvo_analytics_current_visitor', '' );
// Store it with the time. Later, find the visits (one query for any number of references):
$visits = apply_filters( 'nemvo_analytics_find_visits', array(), array( 7 => array( 'visitor' => $visitor, 'time' => $time ) ) );
// $visits[7]: id, started, pages, country, region, city, company, network, org, automated, score, url.
// Showing a visit's country, city or network elsewhere? Show the credit its database asks for (1.0.7):
$credit = apply_filters( 'nemvo_analytics_geo_credit', array() ); // array( 'text' => …, 'url' => … ) or empty.
// A link to the dashboard: a visit, a day or a range, traffic and filters.
$url = apply_filters( 'nemvo_analytics_dashboard_url', '', array( 'day' => '2026-12-11', 'filters' => array( array( 'd' => 'company', 'v' => 'Example AB' ) ) ) );
```

- The reference is the visitor hash the plugin stores with each session (the salt changes daily by
  default), never the IP address. It is empty when tracking is off, for excluded roles and
  addresses, and for DNT/GPC signals when those are respected.
- A visit is found when it had started by the time the reference was taken (two minutes of slack)
  and was still going then (session timeout). It works later too, so it also finds visits the
  queue stores with a delay; references only match within one salt period.
- `#visit=<id>` in a dashboard address opens that visit's dialog once and is then dropped from
  the address.

## WP-CLI

```sh
wp nemvo-analytics status                     # storage, queue, Cap, IP databases, warnings
wp nemvo-analytics migrate --to=external      # or --to=local
wp nemvo-analytics queue work --loop          # the queue worker
wp nemvo-analytics lookup 203.0.113.7         # location, network and company for an IP
wp nemvo-analytics geoip-update --edition=asn # country | city | asn
wp nemvo-analytics purge --before=2025-01-01
wp nemvo-analytics report --to=you@example.com
wp nemvo-analytics seed --days=90 --reset     # demo traffic (only in this repository, not in the zip)
```

## Development

The dev container (`.devcontainer/`) runs WordPress, its database, a separate statistics database, Valkey with a queue worker, Cap, Mailpit and Adminer. It sets up demo pages, downloads the free IP databases and seeds 120 days of demo traffic, including automated visits and fictional prospect companies.

```sh
docker compose -f .devcontainer/docker-compose.yml up -d
docker compose -f .devcontainer/docker-compose.yml exec wordpress bash /workspace/.devcontainer/setup.sh
```

| | |
|---|---|
| WordPress | http://localhost:8090 (admin / admin) |
| Mailpit | http://localhost:8095 |
| Adminer | http://localhost:8091 |
| Cap | http://localhost:8092 |

### Tests

```sh
dc="docker compose -f .devcontainer/docker-compose.yml exec -T wordpress"
$dc wp eval-file /workspace/tests/pipeline-test.php   # collection, queue, bot signals, PoW, Cap relay, migration, reports
$dc wp eval-file /workspace/tests/network-test.php    # company/network classification and reverse DNS
$dc wp eval-file /workspace/tests/diagnostics-test.php  # Check tracking
$dc wp eval-file /workspace/tests/matching-test.php   # server hits matched with tracker hits
$dc wp eval-file /workspace/tests/visits-test.php     # visitor references, finding visits, dashboard links
phpcs --standard=phpcs.xml.dist                       # WordPress Coding Standards 3 + PHPCompatibilityWP
cd tests/e2e && npm install && npm test                # real Chrome: tracker, dashboard, a visit link, settings, migration UI
tests/upgrade-test.sh dist/nemvo-analytics-1.0.2.zip dist/nemvo-analytics-1.0.5.zip  # update from an older release (1.0.2: later zips have no demo seeder), throwaway containers
```

`tests/e2e/screenshots.mjs` regenerates the screenshots, icon and banners in `.wordpress-org/`.

### Build and release

```sh
./build.sh                                     # dist/nemvo-analytics-<version>.zip
./smoke-test.sh dist/nemvo-analytics-1.0.4.zip # clean WordPress + Plugin Check (no errors or warnings) + PHP 7.4 lint
```

`tools/minify-tracker.sh` regenerates the inline copy of the tracker; `build.sh` runs it. See [PUBLISHING.md](PUBLISHING.md) for releases and WordPress.org.

## Changelog

### 1.0.7

- `assets/js/tracker.js` sends the page address without its fragment (`location.href.split('#')[0]`). The opt-out links (`#nemvo-analytics-ignore`, `#nemvo-analytics-track`) are read in the browser as before.
- Opt-out and server-side counting: the server cannot see the browser's opt-out note, so a page request was still counted. The tracker now posts `{t:'f', id:<the page's pageview id>}` when it stops for the note, and `Collector::forget()` drops that pageview (only the same visitor hash, only within `Collector::FORGET_WINDOW`, 10 minutes). With the queue on, the id waits in the transient `nemvo_analytics_forget` and `Processor::process()` leaves the hit out. A browser without JavaScript cannot opt out this way.
- `Privacy::policy_text()` rewritten: what the browser reports, the visitor hash in plain words, the reverse DNS lookup when `rdns_lookup` is on, Do Not Track only when `respect_dnt` is on, and a note for the site owner about server-side counting.
- New filter `nemvo_analytics_geo_credit` (`Geo::filter_credit()`): `array( 'text' => …, 'url' => … )` when a DB-IP Lite database is in use, for plugins that show a visit's place or network (see "Linking to a visit").
- `assets/vendor/chart/LICENSE-d3-and-topojson.txt` (new) and the @kurkle/color text in `LICENSE-chart.js.txt`; `assets/vendor/cap/README.txt` says how to use another build of HashWX.

### 1.0.6

- Top-level admin menu renamed to *Nemvo Analytics* (was *Analytics*); menu slug `nemvo-analytics` unchanged, the submenus are unchanged. Docs and texts that name a menu path use *Nemvo Analytics*.

### 1.0.5

- `Visits` (`includes/class-visits.php`): the filters `nemvo_analytics_current_visitor`, `nemvo_analytics_find_visits` and `nemvo_analytics_dashboard_url` (see "Linking to visits from other code").
- The dashboard opens the visit named by `#visit=<id>` and then drops it from the address.
- Tested up to WordPress 7.2.

### 1.0.4

- Cap widget 0.1.58 → 0.1.63 (`assets/vendor/cap/cap.min.js`, tiagozip/cap `18a9750`, the "widget@0.1.63" release). `@cap.js/wasm` 0.0.8, HashWX and pako 2.1.0 are unchanged. The tracker still runs Cap invisibly through `new Cap({ apiEndpoint }).solve()`.
- The tracker sets `window.CAP_ISOLATE`, so instrumentation code from the Cap server keeps running in a frame isolated from the page, as with 0.1.58. Cap site keys that block automated input or AI agents reject isolated solves (`instr_isolated`).

### 1.0.3

- Prefixes: tables `{prefix}nemvo_analytics_*` (renamed from `{prefix}nemvo_*` by a versioned upgrade, `Install::DB_VERSION` 2, also in an external database with the old default prefix `nemvo_`), REST namespace `nemvo-analytics/v1` (the `nemvo/v1` routes stay as aliases), script handles `nemvo-analytics-*`, JS globals `nemvoAnalyticsConfig`, `nemvoAnalyticsTrack`, `nemvoAnalyticsSettings`, `nemvoAnalyticsDashboard`, attributes `data-nemvo-analytics-*`, local storage keys `nemvo-analytics-*`, cron schedule `nemvo_analytics_minute`, query args `nemvo-analytics-check`, `nemvo_analytics_report`. `nvaTrack`, `data-nva-*`, `#nva-ignore` and the old storage keys keep working. CSS classes and tokens keep `nva-`.
- Reverse DNS is off by default on new sites (existing settings are kept) and needs the ASN database.
- Secrets saved on the settings page are encrypted with sodium (key from `NEMVO_ANALYTICS_KEY` or the salts) and not autoloaded.
- REST hardening: `show_in_index => false` for every non-public route; arguments are only coerced before the permission check; purge, install and migrate require the `wp_rest` nonce; per-visitor throttle on `/e` and the Cap relay.
- Cap connection test fixed (token `<site_key>:connection-test:0`); Site Health reports keys that Cap rejects.
- CSV formula escaping (server export and dashboard tables), robust payload casting, `wp_set_script_translations` for the settings script, the dashboard widget style and the tracker through registered handles, DB-IP credit in the weekly email and the lookup, uninstall removes the diagnostics log and handles multisite.
- readme.txt: complete External services, exact source commits for the Cap widget, the Cap WASM solver and HashWX (LGPL-3.0, its license texts added), full Apache-2.0 text for Cap.
- PHPCS (WPCS 3 + PHPCompatibilityWP) clean and in CI; the smoke test requires Plugin Check without warnings; the seeder is left out of the zip and the WordPress.org deploy.

### 1.0.2

- The proxy warning in the setup checklist follows the current "Forwarded visitor addresses" setting and clears once visitor addresses come through.

### 1.0.1

- Server-side hits matched with the tracker's hit by pageview id; Settings › Check tracking with a live log; "Forwarded visitor addresses" (Automatic, Always, Never); datacenter weight 30; map view buttons fixed.

### 1.0.0

- First release.

## License

[MIT](nemvo-analytics/LICENSE). Bundled third-party code is listed in [`assets/vendor/README.txt`](nemvo-analytics/assets/vendor/README.txt). IP databases by [DB-IP](https://db-ip.com), CC BY 4.0.
