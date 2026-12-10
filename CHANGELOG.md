# Changelog

All notable changes to `nickdekruijk/laravel-beacon` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.8.0] - 2026-12-10

### Changed

- A job that waits too long on the database queue no longer makes `/up` answer 500. Visitors notice nothing of a worker that stopped, while an uptime monitor called the whole site down. It is now reported as an exception of its own, `QueueWaiting`, at most once an hour. A queue that cannot be read, because its database is gone, still answers 500.

## [1.7.0] - 2026-12-08

### Changed

- A repeated query (an N+1) is reported once its runs took at least 100 ms together, instead of 50 ms. Most of what came in under that cost next to nothing. `BEACON_QUERY_REPEATS_MS=50` brings back the old threshold.

## [1.6.0] - 2026-12-05

### Added

- Health checks on Laravel's `/up` route, through its `DiagnosingHealth` event: the default database connection, the default cache store, the directories Laravel writes to, and the database queue (a job that waited 15 minutes or more). A failing check makes `/up` answer 500 and reports a `HealthCheckFailed` with the cause. Each check skips what the site does not use, such as SQLite without its file, an `array` cache or a queue that is not the database one. In every environment.
- `BEACON_HEALTH=false` switches them off, `BEACON_HEALTH_CHECKS` narrows the list, `BEACON_HEALTH_QUEUE_MINUTES` sets how long a job may wait (`0` switches the queue check off).
- `beacon:test` shows what each health check says on the site.

## [1.5.0] - 2026-12-04

### Added

- `site.repository` in every report: the git remote the site was cloned from, read from `.git/config` without running git (`origin`, or else the first remote). A user or token in the URL is left out, and so is a query string or fragment. A dashboard can find the sites of a repository with it; `null` without a `.git` directory.
- `BEACON_REPOSITORY=false` sends no repository.

## [1.4.0] - 2026-12-03

### Changed

- Reports in `staging` as well as in `production` by default. On staging nobody is watching the screen when something goes wrong, and every report already says which environment it came from. Publish the config to go back to `['production']`.
- Slow and repeated queries are reported by default. `BEACON_QUERIES=false` switches it off.

## [1.3.0] - 2026-11-26

### Added

- Content-Security-Policy reports: browsers post them to `POST /beacon/csp` on the site itself, in the format of `report-uri` and of `report-to`, and the site sends them on to the dashboard as a report of `type` `csp`, after the response. Always a `204`, no CSRF or session, at most 30 posts per minute per address and 32 KB per post.
- Left out: violations caused by browser extensions or the browser itself, and pages that are not of the site. Query strings, fragments and path segments that look like a token are taken out of every URL.
- The same violation on the same page is sent once an hour, with the number of times it was seen since, and at most 10 CSP reports a minute, apart from the exceptions.
- `Beacon::cspReportUri()` for the `report-uri` and `Reporting-Endpoints` of a policy: null where nothing is reported. `BEACON_CSP=false` switches it off.

### Changed

- The limit per minute follows the clock of the application, so a test that travels in time is counted the same way.

## [1.2.0] - 2026-11-20

### Added

- The lines of code around a frame of the site's own code: five before and five after, for the first ten such frames, in a new `source` field of the frame. Not for a compiled view, whose line numbers are not those of its Blade file.

## [1.1.0] - 2026-11-20

### Added

- `php artisan beacon:test` sends a test exception and says what the dashboard answered: taken, unknown sender, a token wanted, too many, or not reachable. It works in every environment and with Beacon switched off.

## [1.0.1] - 2026-11-20

### Fixed

- Installs next to Guzzle 8, which Laravel allows since 13: the package asked for Guzzle 7 and could not be required on a site that had moved on.

## [1.0.0] - 2026-11-20

### Added

- Reports every exception Laravel reports to a dashboard, as JSON, in the configured environments. Auto-discovered: no key and no code in the site.
- The stack trace with paths relative to the site, a compiled view as its Blade file, and the route, command or queued job the exception happened in.
- Request data, scrubbed before it is sent: secret fields masked, values cut, uploads by field name only, a fixed list of headers, the address of the visitor anonymized. Each part has a switch in `.env`.
- `BEACON_URL` and `BEACON_TOKEN` for a dashboard of your own, and `SPEC.md` with the format of a report.
- Sends after the response, at most 20 reports a minute, stays silent for an hour after a 403 and for as long as `Retry-After` says after a 429.
- `Beacon::sendUsing()` for an application that is its own dashboard.
- With `BEACON_QUERIES=true`: reports a slow query and a query that runs many times in one request or queued job (an N+1), with its placeholders and the place in the code that asked for it. Off by default.
