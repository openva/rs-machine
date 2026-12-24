# LLM Instructions

This file provides guidance to LLMs for working with code in this repository.

## About This Project

Richmond Sunlight Machine is the backend infrastructure that powers [Richmond Sunlight](https://www.richmondsunlight.com), a civic transparency website tracking Virginia's General Assembly. This repository contains scrapers, parsers, and data processing jobs that run on a dedicated server to collect and process legislative data without interfering with the main website's performance.

The codebase scrapes data from Virginia's Legislative Information System (LIS), processes it, and updates a MariaDB database. It handles bills, legislators, votes, committee assignments, fiscal impact statements, and legislative video.

## Common Development Commands

### Local Development Setup

**Start the local Docker environment:**
```bash
./docker-run.sh
```

This script:
- Builds `deploy/database.sql` from the `richmondsunlight.com` repository's deploy branch, via
  [deploy/build_database.sh](deploy/build_database.sh) (see "Test Database" below)
- Builds and starts Docker containers (application + MariaDB)
- Waits for MariaDB to be healthy
- Runs `deploy/docker-setup.sh` inside the container to populate the `includes/` directory, or refreshes it if it's older than 12 hours

**Stop the Docker environment:**
```bash
./docker-stop.sh
```

### Testing

**Run all tests:**
```bash
./docker-tests.sh
```

This runs:
1. PHP syntax linting on all `.php` files (excluding `includes/vendor`)
2. PHP_CodeSniffer, for errors against [phpcs.xml](phpcs.xml) (not warnings), only locally: it's
   skipped when `CI=true`, as in GitHub Actions
3. PHPUnit test suite with `--testdox` output

**Run PHPUnit tests directly in container:**
```bash
docker exec rs_machine includes/vendor/bin/phpunit --testdox
```

**Run a single test file:**
```bash
docker exec rs_machine includes/vendor/bin/phpunit deploy/tests/BillsCsvParserTest.php
```

**Lint PHP files manually:**
```bash
find . -path './includes/vendor' -prune -o -name '*.php' -type f -print0 | xargs -0 -n1 php -l
```

### Code Quality

**Run Rector for PHP modernization:**
```bash
docker exec rs_machine includes/vendor/bin/rector process --dry-run             # see what it would change
docker exec rs_machine includes/vendor/bin/rector process src/SomeClass.php     # apply it to a file
```

[rector.php](rector.php) upgrades code to PHP 8.4, in `src/`, `cron/`, `utilities/` and `deploy/`. Nothing
runs it automatically, and most of its changes (to about 90 files, as of December 2026) haven't been
applied. Apply them a file at a time, as files are changed, and run the tests afterward.

**Run PHP_CodeSniffer:**
```bash
docker exec rs_machine includes/vendor/bin/phpcs     # check
docker exec rs_machine includes/vendor/bin/phpcbf    # fix what it can
```

[phpcs.xml](phpcs.xml) applies PSR-12 to `src/`, `cron/tasks/`, `cron/run.php` and `cron/tasks.php`,
not to the legacy scripts. New code there should pass it (lines over 120 characters are warnings).

### Dependency Management

**Install dependencies:**
```bash
composer install
```

Note: Composer is configured to install dependencies to `includes/vendor/` rather than the default `vendor/` directory.

**Update dependencies:**
```bash
composer update
```

### Database Access

**Access MariaDB in container:**
```bash
docker exec -it rs_machine_db mariadb -u ricsun -ppassword richmondsunlight
```

### Running Individual Cron Jobs

All cron jobs can be run manually for testing. The entry point is [cron/run.php](cron/run.php),
which takes task names defined in [cron/tasks.php](cron/tasks.php):

```bash
# See every task, its schedule, and its timeout
docker exec rs_machine php cron/run.php --list

# Run a specific task
docker exec rs_machine php cron/run.php bills
docker exec rs_machine php cron/run.php history
docker exec rs_machine php cron/run.php summaries
docker exec rs_machine php cron/run.php full_text
docker exec rs_machine php cron/run.php fiscal_impact
docker exec rs_machine php cron/run.php legislators
docker exec rs_machine php cron/run.php vote
docker exec rs_machine php cron/run.php dockets
docker exec rs_machine php cron/run.php meetings
docker exec rs_machine php cron/run.php minutes

# Run several, in the order given
docker exec rs_machine php cron/run.php bills summaries

# Run the combined "all" pass
docker exec rs_machine php cron/run.php all

# Start whatever the manifest says is due this minute, each job as its own background process,
# with its output in logs/run-<job>.out (what production's heartbeat does)
docker exec rs_machine php cron/run.php --due
```

An unknown task name exits 1 with the list of valid names, so a typo fails immediately rather than
silently doing nothing.

**Note:** `cron/update.php`, the previous entry point, was removed in December 2026. Its
`php cron/update.php <type>` invocations map directly to `php cron/run.php <type>`.

## Architecture Overview

### Core Components

**1. Cron Job System**
The heart of this codebase is the PHP scripts in `cron/` (and `cron/tasks/`), which
[cron/run.php](cron/run.php) runs on the schedules in [cron/tasks.php](cron/tasks.php). These jobs:
- Fetch CSV files from LIS over HTTPS (with [fetch_csv.sh](cron/fetch_csv.sh)), and query the LIS API
- Parse them and update the database
- Download bills' PDFs, and start rs-video-processor when there's new floor video
- Generate exports for public consumption
- Sync data to S3 for public downloads

The scripts are:
- Task runner: [run.php](cron/run.php) + [tasks.php](cron/tasks.php) (superseding update.php, since removed)
- Bill processing: [bills.php](cron/bills.php), [history.php](cron/history.php), [summaries.php](cron/summaries.php), [full_text.php](cron/full_text.php)
- Legislative activity: [vote.php](cron/vote.php), [meetings.php](cron/meetings.php), [dockets.php](cron/dockets.php) (the Senate's committees' dockets, from DOCKET.CSV), [tasks/house_dockets.php](cron/tasks/house_dockets.php) (the House's, from its website), [tasks/floor_calendars.php](cron/tasks/floor_calendars.php) (the bills on each chamber's floor calendars, today's and upcoming), [minutes.php](cron/minutes.php)
- Legislator data: [legislators.php](cron/legislators.php), [tasks/committees.php](cron/tasks/committees.php) (makes the committees and subcommittees match LIS's, daily in the legislative season), [committee_members.php](cron/committee_members.php), [tasks/archive_websites.php](cron/tasks/archive_websites.php) (has the Wayback Machine archive legislators' websites), [tasks/check_websites.php](cron/tasks/check_websites.php) (monthly, reports current legislators' websites that are gone for good, and points former legislators' at the Wayback Machine; see `DeadWebsites` and `FormerWebsites`)
- Bill metadata: [copatrons.php](cron/copatrons.php), [code_sections.php](cron/code_sections.php), [tags.php](cron/tags.php), [related_bills.php](cron/related_bills.php), [articles.php](cron/articles.php) (news articles about bills)
- Code of Virginia: [code_structure.php](cron/code_structure.php) (loads the Code's structure and citations from vacode.org), [code_placement.php](cron/code_placement.php) (places the sections bills name within it)
- Fiscal data: [fiscal_impact.php](cron/fiscal_impact.php), [summarize_fis.php](cron/summarize_fis.php)
- Analysis and writing: [partisanship.php](cron/partisanship.php), [bills_status_narratives.php](cron/bills_status_narratives.php) (bills' status narratives, with OpenAI), [day_highlights.php](cron/day_highlights.php) and [day_briefs.php](cron/day_briefs.php) (the website's day pages)
- Data maintenance: [cleanup.php](cron/cleanup.php), [cache.php](cron/cache.php), [export.php](cron/export.php), [checks.php](cron/checks.php), [tasks/data_checks.php](cron/tasks/data_checks.php) (daily, logs data that can't be right; see `DataChecks`), [tasks/sessions.php](cron/tasks/sessions.php) (adds new sessions from LIS)
- Logs: [log_prune.php](cron/log_prune.php) (trims the `logs` table), [tasks/log_rotate.php](cron/tasks/log_rotate.php) (archives `logs/site.log`)
- Media: [tasks/download_pdfs.php](cron/tasks/download_pdfs.php) (copies the PDF of each version of bills' text to S3; see `BillPdfs`), and [start_video_processor.php](cron/start_video_processor.php), which launches a video processor when there's new House or Senate video or pending work (a source of video that can't be scraped is reported, and doesn't stop the rest; see `VideoSources`)
- Places: [update_places.php](cron/update_places.php) (run by the crontab, not the runner)
- Photosynthesis: [tasks/photosynthesis.php](cron/tasks/photosynthesis.php) (fills smart portfolios), [tasks/portfolio_email.php](cron/tasks/portfolio_email.php) (each evening's email to users about their portfolios' bills; `PORTFOLIO_EMAIL` decides whether it sends, or only logs what it would send), and [tasks/daily_email.php](cron/tasks/daily_email.php) (each evening's email of the day's page, to everybody who's signed up for it and confirmed their address, at the same time; `DAILY_EMAIL` decides whether it sends. The website's `DailyEmail` does the work, and the signup and confirmation)

**2. Task Runner ([cron/run.php](cron/run.php) + [cron/tasks.php](cron/tasks.php))**

The current entry point. `cron/tasks.php` is a manifest declaring every task — its schedule, its
timeout, whether it belongs to the combined "all" pass, and which CSVs to fetch beforehand.
`cron/run.php` reads that manifest and executes what was asked for.

The runner owns the concerns that were previously absent or scattered:
- **Per-task locking**, keyed on the task name, so a task cannot overlap itself however it was invoked,
  plus a lock on the "all" pass, so two passes can't overlap
- **Separate processes per job**: `--due` starts "all" and each scheduled task as its own process,
  so a long pass can't keep later tasks from starting. The heartbeat must not be wrapped in
  `flock`, since the jobs it starts would inherit the lock
- **Per-task timeouts** from the manifest, rather than one global 20-minute ceiling. They're
  wall-clock limits: scheduled tasks, and each task of the "all" pass, run in their own process
  under coreutils' `timeout`, which `set_time_limit()` can't replace, since it doesn't count time
  spent waiting on the network. `run.php <task>` by hand runs in-process, with no limit;
  `run.php --time-limited <task>` runs it as the schedule does
- **Failure isolation** — one task throwing no longer aborts the rest of a pass
- **Per-task timing and structured logging**, including a one-line summary of a whole pass
- **CSV prefetch** declared on the task that consumes the file
- `error_reporting(E_ALL)`, reversing update.php's `E_ERROR`, which hid the warnings worth seeing

Tasks report their outcome as a `TaskResult` — `completed`, `skipped` (correctly had nothing to do)
or `failed` — so "the source file was unchanged" is distinguishable from "the source file could not
be read." Both previously looked identical in the logs.

Available tasks are whatever `cron/tasks.php` declares; run `php cron/run.php --list` for the
current set rather than relying on a list (or a count) here.

**Task file formats.** The runner accepts two, so conversion can happen file by file:
- **Converted:** the file returns a closure taking a `TaskContext` and returning a `TaskResult`.
  These live in `cron/tasks/` and take precedence over a legacy file of the same name. See
  [cron/tasks/photosynthesis.php](cron/tasks/photosynthesis.php) for the reference example.
- **Legacy:** a bare procedural script in `cron/`, `require`d exactly as update.php did, with
  `$log`, `$db`, `$dbh`, `$mc` and `$session_id` extracted into scope first. Most tasks are still
  this form and need no changes to work. A file-scope `return false;` is reported as a failure, so
  a legacy file with nothing to do should `return \RsMachine\TaskResult::skipped('why');` instead.

**3. Previous Orchestrator (`cron/update.php`)**

Superseded by the runner, and removed in December 2026.

It dispatched via a chain of `if ($type == 'all' || $type == 'foo')` statements, each doing
`require 'foo.php'`. Two problems motivated the replacement:
- The schedule lived in two places — this file and `deploy/crontab.txt` — with nothing enforcing
  agreement. Seven types drifted into being both inside the "all" pass and separately scheduled,
  so they could run twice concurrently.
- A fatal in one task killed every task after it in an "all" pass, silently: the closing
  `$log->put('Updated ' . $type)` never fired, so the absence of a success line was the only signal.

It also accepted `?type=` over HTTP, meaning anything that could reach the web server could trigger
an update. `run.php` is CLI-only.

**Note:** LIS rate limiting (max 15 requests per 30 seconds) applies to scraping, not API calls.

**Recent Improvements:**
- [cron/history.php](cron/history.php) was recently refactored to use efficient status change detection
- Instead of polling every bill's history, it now caches bill statuses in `cron/bill-statuses.json`
- Only bills with changed statuses trigger LIS API calls for full history
- This dramatically reduces API load and improves performance (see commit [79c3137](https://github.com/openva/rs-machine/commit/79c3137))
- Many events don't change a bill's status (a subcommittee's recommendation, say), so each run also
  refetches the 40 bills fetched longest ago, covering every bill about once a day, and every 20
  minutes, the bills on today's committee and subcommittee dockets (`dockets`: the Senate's from
  DOCKET.CSV, and the House's, which LIS doesn't publish, from the House's website; see
  `RsMachine\HouseDockets`); and every 30 minutes, the bills on today's floor calendars (`calendars`). When each was
  last fetched is in `cron/bill-history-fetched.json`; the rules are in `RsMachine\HistoryRefresh`
- A changed bill that isn't in the database yet (LIS's API lists bills hours before BILLS.CSV does)
  is left out of `bill-statuses.json`, so its history is fetched once bills.php adds it
- bills.php takes bills' LIS IDs from `GetLegislationIdsListAsync`, which omits many bills (1,523 of
  2025's 3,512), and a bill without one never has its history fetched. history.php fills in
  missing IDs from `getlegislationsessionlistasync`, which is complete. History is fetched only
  for the current session, so once a session is over, run
  `php cron/run.php --session=<sessions.id> history` and then
  `php utilities/translate_statuses.php <sessions.id>` to bring its bills' outcomes up to date
- An entry is the same entry if it has the same text on the same day, ignoring "Block Vote", extra
  spaces, and a leading "G " or "C ": LIS's CSV dated entries at midnight (and began some with a
  space, and the governor's and conference committees' actions with "G " and "C "), its API gives
  them times (and adds "Block Vote" to some), and LIS changes some entries' times.
  `Import::store_status_history()` once matched entries exactly, so refetching 2025's history on
  November 16, 2026 stored most of it twice. `RsMachine\StatusHistoryDuplicates` merges such
  copies, via [utilities/merge_status_duplicates.php](utilities/merge_status_duplicates.php), and
  the two must match entries the same way
- LIS's API still lists events that LIS has deleted (about 8% of 2026's), with a `DeletionDate`.
  `Import::normalize_status_history()` marks them, and `store_status_history()` doesn't store them,
  and removes any stored before they were deleted
- Sessions before 2025 were imported from LIS's CSV, and parts of their history are missing (2016's
  stops in mid-March, before the governor acted; 2007's lacks most bills' final actions). LIS has
  also reworded many old entries since, so refetching them with history.php would store much of
  them twice. [utilities/sync_history.php](utilities/sync_history.php) (`RsMachine\HistorySync`)
  instead makes a finished session's history match the API's, in LIS's order (old entries are all
  dated at midnight, so their IDs order each day's), keeping the translations and recorded dates of
  the entries that match, then translates statuses, sets outcomes and clears caches. Without
  `--apply` it only reports what it would change. A session takes about 12 minutes (two API
  requests per bill)

**4. CSV Fetching and Parsing**
- CSV files are downloaded from LIS via [cron/fetch_csv.sh](cron/fetch_csv.sh) shell scripts
- Files are stored in `cron/` directory (e.g., `cron/bills.csv`, `cron/summaries.csv`)
- LIS publishes each session's files only once it has data for them, so early in a session some
  are missing (a 404, for which fetch_csv.sh exits 4). The runner then removes the local copy,
  which is the previous session's, and skips a task when LIS has none of its files. That's
  logged as an error, except between the start of the legislative season and the session
  (`LEGISLATIVE_SEASON` and not `IN_SESSION`), when it's expected. Any other failed fetch keeps
  the last copy, for the task to use
- Each parser maintains MD5 hashes in `cron/hashes/` to avoid reprocessing unchanged records
  - Hash files are session-specific (e.g., `cron/hashes/bills-30.md5` for session 30)
  - Hashes are serialized PHP arrays with bill number as key, MD5 as value
- [cron/bills.php](cron/bills.php) uses the LIS API to fetch legislation IDs and map them to bill numbers
  - Calls `GetLegislationIdsListAsync` endpoint with session API ID
  - Builds `$bill_ids_map` array mapping lowercase bill numbers to LIS IDs
  - Uses this map to populate the `lis_id` column when inserting/updating bills
- **LIS's `BILLS.CSV` is ASCII-only.** LIS replaces every non-ASCII character with a literal `?`
  when generating it ("Damaré" → "Damar?", "Glory’s" → "Glory?s", "REALTORS®" → "REALTORS?"), so
  the original is unrecoverable from the file and re-encoding cannot help. When a catch line
  contains `?`, [cron/bills.php](cron/bills.php) retrieves the intact title from the LIS API via
  `RsMachine\CatchLineRepair`, accepting it only if it equals the CSV's title with its non-ASCII
  characters masked as `?`.
- **Catch lines are stored as plain text** ("enforcement & regulation"), made so by the website's
  `Import::plain_catch_line()`, which removes markup and decodes entities. They were stored as HTML
  ("&amp;") from 2024 until December 2026, and a few earlier ones had markup (italicized titles);
  [utilities/plain_catch_lines.php](utilities/plain_catch_lines.php) converted them. Escape them
  wherever they're put in HTML.

**5. Data Flow**
```
crontab heartbeat (* * * * * run.php --due)
    ↓ (consults cron/tasks.php for what is due, and starts each due job as its own process)
cron/run.php <job>
    ↓ (takes the task's lock, then fetches its declared CSVs via fetch_csv.sh)
LIS's file storage (lis.blob.core.windows.net, over HTTPS) → CSV files in cron/
    ↓
Task file (bills.php, history.php, etc.)
    ↓
MySQL Database
    ↓
Export scripts + S3 sync
    ↓
Public downloads (JSON, PDFs, etc.)
```

Note that CSV fetching now happens *inside* the task, after it takes its lock, rather than as a
separate crontab line scheduled a minute earlier. This closes a race where a fetch could overwrite
a CSV that a concurrent run was mid-parse on.

**6. Shared Code (`includes/` directory)**
This directory is **NOT part of this repository**. It's pulled from the `deploy` branch of the [richmondsunlight.com](https://github.com/openva/richmondsunlight.com/tree/deploy/htdocs/includes) repository during builds and setup. It contains:
- `settings.inc.php` - Production configuration constants (API keys, database credentials)
- `functions.inc.php` - Shared utility functions
- Classes like `Log`, `Database`, `Import`, `Portfolio` (smart portfolios; the `photosynthesis`
  task calls `Portfolio::populate()`), `PortfolioDigest` (portfolio email), and more
- Composer autoloader from both repositories

**Local Development Setup:**
- [docker-run.sh](docker-run.sh) clones richmondsunlight.com if needed
- [deploy/docker-setup.sh](deploy/docker-setup.sh) populates `includes/` from the clone
- Refreshes `includes/` if it's older than 12 hours
- [deploy/settings-docker.inc.php](deploy/settings-docker.inc.php) overrides production settings for Docker
- Create `settings.local.inc.php` for local overrides (not tracked in git)

**Important:** The `includes/vendor/` directory contains Composer dependencies from both this repository and richmondsunlight.com, because `composer.json` sets `"vendor-dir": "includes/vendor"`.

**7. This Repository's Own Classes (`src/` directory)**

⚠️ **Never add rs-machine's own classes to `includes/`. They will be silently deleted on the next deploy.**

`includes/` is a drop zone for code owned by richmondsunlight.com, and it is destroyed and
repopulated on every build. There is no merge step:

- **CI** ([.github/workflows/deploy.yml](.github/workflows/deploy.yml)) runs `mkdir includes/` then
  `cp richmondsunlight.com/htdocs/includes/*.php includes/`. Note that the bare `mkdir` *fails if
  the directory already exists*, so committing any file under `includes/` also breaks the build.
- **Local Docker** ([deploy/docker-setup.sh](deploy/docker-setup.sh)) runs an explicit
  `rm -Rf includes` before copying. It does preserve locally-modified `class.*.php` files, but via
  a modification-time heuristic (files newer than the modal mtime) intended for hand-editing during
  development. Do not rely on it to persist anything.

Additionally, `.gitignore` ignores `includes/` wholesale, so files there are not tracked at all.

Code that *this* repository owns goes in `src/`, which is tracked in git and deployed untouched:

| | `includes/` | `src/` |
|---|---|---|
| Owned by | richmondsunlight.com | this repository |
| Tracked in git | No | Yes |
| Survives deploy | Replaced wholesale | Yes |
| Namespace | Global | `RsMachine\` (PSR-4) |

`composer.json` maps `"RsMachine\\": "src/"`. Classes there are namespaced, so they need `use`
statements; the legacy `includes/` classes (`Log`, `Database`, `Import`, …) are global and do not:

```php
use RsMachine\TaskContext;   // src/TaskContext.php
use RsMachine\TaskResult;    // src/TaskResult.php
// Log and Database need no import — they are in the global namespace.
```

Current contents of `src/`: `TaskRunner.php`, `TaskContext.php`, `TaskResult.php` — the update task
harness — and `CatchLineRepair.php`, which restores characters that LIS's CSV export destroys (see
"CSV Fetching and Parsing") — and `ImpactStatements.php`, the rules for which fiscal impact statement
is current (see "Fiscal Impact Statements") — and `SessionPhase.php`, which says whether a session
is underway, adjourned with the governor's actions pending, or final, so that
[cron/bills_status_narratives.php](cron/bills_status_narratives.php) describes bills' outcomes
correctly and rewrites each narrative once as the session's phase changes — and
`StatusTranslation.php`, the rules by which [cron/cleanup.php](cron/cleanup.php) turns LIS's history
entries ("Left in Finance") into bills' statuses ("failed committee"). LIS's CSV history prefixed
entries with their chamber ("House: Left in Finance") and the API's doesn't, so rules must accept
both. LIS also records some committee motions that fail ("Continued to 2027 in Finance and
Appropriations", on the day that committee reported the bill), so a committee failure followed
later that day by "Reported from" that committee isn't translated (one that follows the report is
real). LIS dates most committee actions at midnight, so the referral that preceded one sorts after
it; a same-day referral to a committee that failed the bill doesn't set its status. Subcommittees'
entries are out of order too: a subcommittee's recommendation is dated after its committee's
action, so it doesn't count when a committee acted on the bill that day, and LIS assigns some bills
to a subcommittee after a committee failed them, or after they passed or failed outright (years
later, for some), which doesn't count either. "Assigned
Chapter" enacts a bill (not a resolution, since constitutional amendments get chapters too),
unless the governor's signature was recorded. `apply()` translates every entry on every run, not
only those without a translation, so a change to the rules corrects what's stored (the importer
before it translated "Bill text as passed House and Senate", which records no action, as "passed
house"). A bill with no translated entry is "introduced".
`setOutcomes()` sets bills' outcomes (`bills.outcome`) from their statuses, and once a
session has adjourned (`sessions.date_ended`), fails the bills still at "introduced."
[cron/history.php](cron/history.php) also applies both to the bills whose history it just stored,
given their IDs, so a new status reaches the website within 10 minutes; cleanup.php's hourly run
over the whole session catches anything missed.
[utilities/translate_statuses.php](utilities/translate_statuses.php) applies them to past
sessions, which cleanup.php doesn't revisit, setting outcomes but not clearing them (a bill left in
committee when a session ended failed, though its status doesn't say so). `WebsiteArchiving` and `WaybackMachine` are
how [cron/tasks/archive_websites.php](cron/tasks/archive_websites.php) has the Wayback Machine archive
legislators' websites (`terms.url`), using Save Page Now 2 with `IA_ACCESS_KEY` and `IA_SECRET_KEY`:
monthly, or weekly from May through November of their chamber's election years, one site per run.
When each was last submitted is in `cron/website-archives.json`; the website gets the date of the
latest capture from the Wayback Machine's CDX API instead. `CodeSections` reads which sections of the Code of Virginia a bill amends, adds or repeals from its latest text's enactment clauses, for [cron/code_sections.php](cron/code_sections.php); [utilities/parse_code_sections.php](utilities/parse_code_sections.php) applies it to past sessions. `Summaries` picks each bill's latest summary from Summaries.csv, which lists all of a bill's summaries sorted by document ID, not by date, for [cron/summaries.php](cron/summaries.php). `BillsCsv` reads the fields of BILLS.CSV that `Import::prepare_bill()` doesn't, such as the date each bill was introduced, and the versions of each bill's text, which it reads more strictly, skipping any not named for the bill or a chapter, or without a date; [utilities/update_introduction_dates.php](utilities/update_introduction_dates.php) applies it to bills already stored. `SessionMembers` maps LIS member IDs ("H0173") to person IDs, among everyone who served during a session, for copatrons and votes. Every reference to a legislator — `bills.chief_patron_id`, `bills_copatrons.legislator_id`, `representatives_votes.representative_id`, `committee_members.representative_id` and `video_clips.legislator_id` — holds the person's ID (`people.id`); never a term's. [utilities/refetch_votes.php](utilities/refetch_votes.php) restores a session's votes from LIS. `Partisanship` scores each current legislator, 0 (Democratic) to 100 (Republican), from whom they copatron bills with, for [cron/partisanship.php](cron/partisanship.php), counting each person in the party of the term they served when the bill was introduced, and storing the score on the person's current term (`terms.partisanship`, shown on legislators' pages); [utilities/score_partisanship.php](utilities/score_partisanship.php) scores past terms (which the website shows in the averages on bill pages), each from the bills introduced by the day it ended. `VoteContention` scores how contested each vote was (`votes.contested`, 0 unanimous to 1 an even split), for [cron/cleanup.php](cron/cleanup.php); [utilities/rescore_votes.php](utilities/rescore_votes.php) corrects the scores stored before December 2026, when every tally without abstentions was scored 0. `DataChecks` is the checks that [cron/tasks/data_checks.php](cron/tasks/data_checks.php) runs daily for data that can't be right (a session with too few votes or copatrons, a legislator on too many committees, a bill with more copatrons than there were legislators, contradictory outcomes, overlapping terms), each a query returning public identifiers of the offending records. Checks of big tables cover only the past three years' sessions. The task logs only what's changed since its last run (`cron/data-checks.json`): new records at the check's level (6, to Slack, for missing data; 5 otherwise), and resolved ones at 3. A new check needs only a new entry in `DataChecks::checks()`; `DataChecksTest` runs every one against the test database. `VoteTally` makes a vote's tally, total and outcome from LIS's Vote API, for [cron/vote.php](cron/vote.php) and [utilities/refetch_votes.php](utilities/refetch_votes.php): the yeas and nays from LIS's tally (its list of members sometimes omits one), plus those not voting, as tallies were through 2024 (abstentions aren't counted), and LIS's outcome (`PassFail`), since some votes need more than a majority and some ties pass. Voice votes and quorum calls aren't recorded. `TagSync` says which tags [cron/cleanup.php](cron/cleanup.php) copies between identical bills (those with the same summary), comparing them as the tags table's unique key does, ignoring case and trailing spaces. `BillCache` clears the website's cached bill records (`bill-<id>` in Memcached, kept a week), which every task that changes a bill's fields, copatrons, tags, status history, text versions or places must do; [cron/cleanup.php](cron/cleanup.php), which changes bills in bulk, compares fingerprints of them from before and after to tell which it changed. (The website caches legislators as `legislator-<people.id>`, and current bills' IDs as `bill-<year>-<number>`, which [cron/cache.php](cron/cache.php) fills.) `OpenAiQuota` is how the tasks that use OpenAI (tags.php, summarize_fis.php, bills_status_narratives.php, update_places.php) handle its spend limit: the first to get `insufficient_quota` stops, and all of them skip their requests for 6 hours (`cron/openai-quota.json`), alerting once a day at most; a successful request ends the pause. A new task that calls OpenAI should check it the same way. `StateFile` is the JSON files in `cron/` that tasks keep between runs. `LogRotation` is how [cron/tasks/log_rotate.php](cron/tasks/log_rotate.php) archives `logs/site.log` daily as `logs/site.log-<date>.gz`, keeping 30 days (log_prune trims the database's `logs` table). `HistoryRefresh` picks which bills [cron/history.php](cron/history.php) refetches though their status hasn't changed. `BillPdfs` copies the PDF of each version of a session's bills' text (each row of `bills_full_text`: "HB1", "HB1ER", "CHAP0350") from LIS to S3, as `bills/<year>/<version>.pdf` (a special session's in `bills/<year>/<suffix>/`, as the website's URLs have it), and records its URL in `bills_full_text.pdf_url`, for [cron/tasks/download_pdfs.php](cron/tasks/download_pdfs.php), up to 100 a run; run against a past session (`run.php --session=<id> download_pdfs`), it does all of that session's. It asks the website's `Import::get_bill_pdf_api()` for each version by name. LIS has a PDF of nearly every version we store, but not of the governor's recommendations, nor of some older versions, and it doesn't list a few that we have; those are asked about again a week later, and a version whose PDF couldn't be retrieved, a day later (`cron/bill-pdf-retry.json`). LIS publishes amendments and conference reports only as HTML, but `bills_full_text` doesn't store them. LIS's API lists a bill's versions in `TextsList`; asked for active ones (`IsActive`), it lists only the current ones, and its `documentNumber` filter misses the codes it pads with spaces ("HB882     ", in sessions before 2025). `FloorCalendars` stores the bills on each chamber's floor calendars, today's and upcoming, in `calendars`, from LIS's Calendar API (`GetCalendarListAsync`, then `GetCalendarsByIdAsync` for each), for [cron/tasks/floor_calendars.php](cron/tasks/floor_calendars.php): each calendar's bills, in order (`sequence`), with their categories ("Senate Bills on Third Reading"). A chamber can have more than one calendar a day (`calendar_number`), and a bill can be in more than one category. Each run makes the stored calendars from today on match LIS's, unless a request fails, when it keeps them. The table was added in December 2026, by richmondsunlight.com's `deploy/migrate-calendars.sql`; the website doesn't show it yet. `HouseDockets` stores the House's committees' and subcommittees' dockets in `dockets`, for [cron/tasks/house_dockets.php](cron/tasks/house_dockets.php), since LIS publishes only the Senate's (DOCKET.CSV, stored by [cron/dockets.php](cron/dockets.php), which leaves the House's rows alone). LIS's schedule (`GetScheduleListAsync`) links each House meeting to its agenda on the House's website (`https://house.vga.virginia.gov/agendas/<ID>`; the committee in the link's path is wrong, but the ID is right), and each agenda lists its bills in tables headed "Bill(s)", linked to LIS. Each run reads the agendas from today through six days ahead, a second apart (at most about 70 pages), and makes the House's stored dockets for those days match them, keeping the stored docket of any agenda it can't read. A page that isn't recognizably an agenda, or lists bills outside those tables, counts as unreadable, and fails the task, since it means the website has changed. `PlaceNames` and `PlaceTagger` tag bills with the counties, cities, and towns they name (`bills_places`), for the website's places pages, in [cron/update_places.php](cron/update_places.php). Every bill from 2024 on is checked once, and `bills.places_checked` records when, even if it names no places; [cron/full_text.php](cron/full_text.php) clears it when a bill's text changes, so that it's checked again (and its old tags replaced). Only the language that a bill changes is searched, not the existing law that it reprints: text it adds (`<ins>` or `<em class="new">`) or strikes (`<s>`) in a section it amends, plus all of any section or enactment clause with nothing marked (that's new), and all of a resolution; see `PlaceNames::changedLanguage()`. (The API's `changes` list isn't used, since it's empty for nearly every current bill.) Counties and cities named plainly ("Fairfax County," "County of Fairfax," "City of Norfolk") are tagged by exact matching, for free; only bills that name places other ways ("Counties of Henrico and Chesterfield," towns) are sent to GPT, 10 per run, with the first 100,000 characters of their text (about six cents' worth; some bills are 700,000 characters, more than a model accepts). Newest bills go first. A bill's summary and text are read from the database, not the API (which was slow for some bills, most likely because it calls recordedvote.org, with no timeout, for current-session bills it hasn't cached), so a run checks up to 1,000 bills in seconds; GPT, 10 bills a run, is the limit. Earlier sessions aren't checked by the task; [utilities/tag_places_exact.php](utilities/tag_places_exact.php) (`PlaceTagger::exactMatchSession()`) checks a past session's unchecked bills by exact matching alone, recording as checked only those it settles, and tagging the rest with what it found, unchecked, for GPT. Bills from 2006 to 2015 were tagged by an earlier tagger, and only those it tagged are recorded as checked. `Meetings` turns LIS's schedule (the API's `GetScheduleListAsync`, every meeting since 2022, of commissions too) into rows of `meetings`, for [cron/meetings.php](cron/meetings.php): the upcoming meetings of the House, the Senate, and their committees and caucuses, matched to committees by LIS's committee number ("H14003"), since LIS's names differ from ours ("Labor and Commerce"). Each run makes the stored meetings from today on match the schedule, so a meeting that LIS cancels or moves is removed. The website parses `description` ("House Finance Committee," "Senate Convenes Other"), so its format mustn't change. `DistrictAddress` puts legislators' district office addresses in the form "street, city, ST ZIP", since the website's `Legislator::get()` puts a line break before the city by splitting on the last two commas; [utilities/fix_district_addresses.php](utilities/fix_district_addresses.php) applies it to every term. `Sessions` is how [cron/tasks/sessions.php](cron/tasks/sessions.php) keeps the `sessions` table in step with LIS's list of sessions (the API's `GetSessionListAsync`), daily: it adds each session that begins after the latest we have (regular sessions are listed months ahead; special sessions are announced in Slack), and fills in what we lack, such as `lis_api_id`, or when a session adjourned, never replacing what we have, except the projected adjournment of a session LIS still lists as active. LIS records no adjournment for some special sessions, which it keeps open for months (2024's first, until the 2026 session began), so a special session without one is taken to have adjourned at its Closing, once that has passed; a Closing isn't otherwise an adjournment (2021's second special session adjourned two months before it closed). It then writes every session to `downloads/sessions.json` (https://downloads.richmondsunlight.com/sessions.json), from which richmondsunlight.com's session-update workflow gets a new session's ID when it proposes switching the website's settings (and so rs-machine's) to it. `StatusHistoryDuplicates` merges history entries stored more than once (see "Recent Improvements"), keeping the first recorded, since cleanup.php compares when statuses were recorded with when narratives were written. `HistorySync` makes a finished session's history match LIS's API (see "Recent Improvements"), for [utilities/sync_history.php](utilities/sync_history.php). `Committees` is how [cron/tasks/committees.php](cron/tasks/committees.php) makes the `committees` table match LIS's list of the session's committees and subcommittees (the Committee API's `getcommitteelistasync`), daily during the legislative season: adding those we lack, renaming those LIS has renamed (LIS reuses subcommittees' numbers, "H02003", for different subcommittees), reopening those it lists again, and ending those it doesn't. It also stores when and where each meets (`meeting_time`, e.g. "Friday, 9:00 a.m., House Committee Room B-205, General Assembly Building"), which the list leaves empty, from each committee's details (`getCommitteeByIdAsync`, one request per committee), keeping the stored one if that request fails. A committee's shortname is never changed, since it's the website's URL. The API must be given LIS's session ID (`SESSION_LIS_API_ID`), not ours: given ours, it returns a long-past session's committees, which is how 2013's came to be stored in January 2026. It changes nothing if LIS's list would end more than half of the open committees; [utilities/committees.php](utilities/committees.php) `--force` applies such a change, and runs the sync at any time of year. `LegislatorBluesky` is how [cron/legislators.php](cron/legislators.php) fills in legislators' Bluesky accounts (`people.bluesky`), for each legislator it refreshes or adds: only from their own website (`terms.url`), as richmondsunlight.com's `BlueskyAccounts::from_website()` reads it (the account whose handle is the site's domain, or else the one account the site links to, either only if it has the legislator's name), never by searching names, since it runs unattended. It only fills in a missing handle, never changing or removing one (most were reviewed by hand), and never gives one account to two people; each addition is logged at level 5, and each account a site names that isn't taken at 4 or 5. Neither LIS nor the chambers' sites give legislators' websites, so a new legislator's account is found by a later refresh, once their `terms.url` has been added. `Bluesky` posts to Bluesky, as one account with an app password, through the AT Protocol's HTTP API (createSession, then createRecord), for [cron/tasks/day_post.php](cron/tasks/day_post.php), which each evening posts what richmondsunlight.com's `DayPost` writes about the day, with a link to its day page; `BlueskyPosts` records each post in `bluesky_posts`, so that a day is posted only once (a row is stored as `posting` before posting, so a run that stops midway isn't repeated until someone has looked). `BLUESKY_POST` is `off`, `dry-run` (write and record it, but don't post), or `on`; [utilities/write_day_posts.php](utilities/write_day_posts.php) prints past days' posts without posting them. [cron/tasks/bill_posts.php](cron/tasks/bill_posts.php) posts about single bills, at richmondsunlight.com's `BillPosts::RUN_TIMES` (it's scheduled at the hours and half hours around them, and does nothing at the others), as that class chooses and writes them, with a picture in its link card that the website draws (`/bluesky/{id}.png`, from the post as stored) and `Bluesky::uploadBlob()` uploads, posting without it if that fails; tagging each bill's patron (`people.bluesky`) with a mention facet, by the DID that `Bluesky::resolveHandle()` finds, and leaving the handle as plain text if it finds none. Each run stores every candidate it scored in `bluesky_posts` (`BlueskyPosts::addBill()`), those passed over as `skipped`, with why, and the whole candidate as JSON, from which the next run takes those passed over only because the run had posted enough; the latest stored run is where the next one looks back to. It runs all year, for the governor's actions into May and for special sessions. `BLUESKY_POST` governs it as it does day_post; in a dry run, its dry-run posts count toward the day's limit, and in `on`, only real ones do. `OpenAiChat::completer()` asks OpenAI as days' briefs and posts do, honoring `OpenAiQuota`. `DeadWebsites` is how [cron/tasks/check_websites.php](cron/tasks/check_websites.php) finds current legislators' websites that are gone for good, monthly, and lists them in one message to Slack, for removal by hand. It keeps no state, so a site that's only down mustn't look gone: failing to load never counts, only signs that can't be temporary do. Those are RDAP's saying the domain isn't registered, has expired, or is on hold or being deleted; the host's not resolving though its domain's nameservers answer; and a parking or for-sale page, or a hosting platform's page for a lapsed site (`PARKING_HOSTS` and `GONE_PHRASES`, to be added to as such pages turn up). A gone site is reported each month until it's removed. `FormerWebsites` is how the same task points former legislators' websites at the Wayback Machine, since most of the sites are gone or someone else's by then: each ended term's `terms.url` is replaced with the latest capture from before the term ended that's a page and passes `DeadWebsites::pageReason()` (`https://web.archive.org/web/<timestamp>/<original URL>`), 25 terms a run; [utilities/archive_former_websites.php](utilities/archive_former_websites.php) did the terms that ended before it. A term whose URL starts with that prefix is done, so nothing records which have been converted; one with no good capture keeps its URL and is tried again. Nothing else reads ended terms' URLs. The website shows a former legislator's website only if it's such a link, named for the original site (`Legislator::websiteDisplay()`). Requests to the Wayback Machine are 5 seconds apart, since it refuses connections for a while from those that ask too often, and a run stops at the first that fails. `terms.url` was widened to 255 characters for this, by richmondsunlight.com's `deploy/migrate-terms-url.sql`. When adding a class, ask whether the *website* needs it. If yes, it belongs in the
richmondsunlight.com repo; if no (which is usually the case for cron-related code), it goes in
`src/`.

**8. Test Architecture**
Tests live in `deploy/tests/`, and are all PHPUnit test classes (extending
`PHPUnit\Framework\TestCase`). They never go to the network: tests of code that calls LIS or other
sites subclass it to serve saved responses from `deploy/tests/data/` instead (see, for example,
[LegislatorApiTest.php](deploy/tests/LegislatorApiTest.php) and
[ImportBillPdfTest.php](deploy/tests/ImportBillPdfTest.php)). The website's `Import` makes its
requests through `protected` methods for this (`lis_api_request()`,
`performHttpDownload()`, `http_get()`).

The test suite is configured via `phpunit.xml` with:
- Bootstrap: `includes/vendor/autoload.php`
- Test directory: `deploy/tests/`
- Test environment variables for `APP_ENV` and `DB_CONNECTION`

**Local tests (data checks).** `deploy/tests/local/` is a separate PHPUnit suite, `local`, that
checks the data rs-machine writes (e.g., every person has a term; current committee members serve
in that chamber; bills from finished sessions have a final status; narratives aren't stale). It
runs against the local-only sample of production's database, which `deploy/export_test_data.sh`
uploads to S3 weekly (daily in session), and which isn't in Git because this repository is public.
To run it locally:
```bash
aws s3 cp s3://deploy.richmondsunlight.com/test-data/local-test-records.sql.gz - | gunzip \
    > deploy/local-test-records.sql
docker compose down -v && ./docker-run.sh
docker exec rs_machine includes/vendor/bin/phpunit --testsuite local --testdox
```
The default suite excludes it, and its tests skip when the sample isn't loaded. The sample is loaded before
the fixtures, so that where both have a record, production's is the one tested (every dump uses
`INSERT IGNORE`, so the first loaded is kept). A bill that only the fixtures have is as old as they
are, so it can fail a local test though production is right; CI avoids that by loading only the
sample (`deploy/build_database.sh --sample-only`).
[.github/workflows/local-tests.yml](.github/workflows/local-tests.yml) runs it on a schedule; it
doesn't gate deployment, since a failure means something in the data needs fixing, not the code.
Tests in it must state things true of any data, never expect particular records, and never print
anything from the sample but public identifiers (bill numbers, shortnames, record IDs).

**9. Fiscal Impact Statements**
[cron/fiscal_impact.php](cron/fiscal_impact.php) stores `FiscalImpactStatements.csv` in
`fiscal_impact_statements`, one row per bill and reference ID. A reference ID names the bill
version and the agency (`SB738S1F122`: agency 122 on substitute S1; before 2025, `FS1122`). LIS
numbers PDFs in publication order, so the highest-numbered PDF is the newest; the CSV is *not* in
publication order, and lists a reissued statement once per PDF. So the cron keeps the newest PDF
per reference ID, never replaces a stored PDF with a lower-numbered one, and clears `summary` when
the PDF changes. The website shows only the newest statement from each agency, and
[cron/summarize_fis.php](cron/summarize_fis.php) summarizes only those. The rules are in
`RsMachine\ImpactStatements`, which must agree with richmondsunlight.com's
`Bill2::latest_impact_statements()`.

### Key Design Patterns

**Hash-Based Change Detection:**
Most parsers (e.g., [cron/bills.php](cron/bills.php)) maintain serialized hash files in `cron/hashes/` containing MD5 hashes of each record. The pattern is:
1. Load existing hashes from `cron/hashes/{type}-{SESSION_ID}.md5`
2. For each CSV row, calculate `md5(serialize($bill))`
3. Compare with stored hash - if identical, skip processing with `continue`
4. If different or new, update the hash and process the record
5. Save updated hashes back to file with `serialize($hashes)`

This prevents unnecessary database writes and cache invalidations, dramatically improving performance. Example from bills.php:
```php
if (isset($hashes[$number]) && ($hash == $hashes[$number])) {
    continue;  // Skip unchanged bill
}
```

**Memcached Integration:**
The code connects to Memcached and deletes cached entries when updating records (e.g., `$mc->delete('bill-' . $existing_bill['id'])`). This ensures the website serves fresh data.

**Subquery-Based Lookups:**
SQL statements use subqueries extensively to look up foreign keys on the fly, e.g.:
```sql
chief_patron_id = (SELECT person_id FROM terms WHERE lis_id = "..." AND ...)
```

**Modular Cron Jobs:**
Each data source has its own PHP file in `cron/`, making it easy to run, test, and debug individual components independently.

### Database Schema Context

The database structure includes (key tables):
- **`bills`** - Legislation records with:
  - `number` (lowercase, e.g., "hb1234"), `chamber`, `status`, `catch_line`
  - `chief_patron_id` (FK to terms.person_id), `last_committee_id` (FK to committees.id)
  - `session_id` (FK to sessions), `lis_id` (LIS legislation ID for API calls)
  - `date_created`, `date_introduced`
- **`bills_status`** - Status history with date, status code, committee references
- **`bills_full_text`** - Multiple versions of bill text with `bill_id`, `number`, `date_introduced`
- **`terms`** - Legislator terms with `person_id`, `lis_id`, `chamber`, `date_started`, `date_ended`,
  and `lis_shortname`: LIS's `PatronDisplayName`, lowercased, the name it uses for a member in vote
  tallies ("cole", or "scott, d." while there are two Scotts). LIS changes it as namesakes come and
  go, so [cron/legislators.php](cron/legislators.php) updates every open term's daily, via
  `Import::update_lis_shortnames()`
- **`people`** - Legislator personal information (name, photo, etc.)
- **`committees`** - Committee structure with `lis_id`, `parent_id`, `chamber`, `name`
- **`representatives`** - Legacy table, replaced by `people` and `terms` (with the website's `Legislator::termJoin()`). Nothing reads or updates it any more (the website's search index took names from it until December 2026), and it's to be dropped. Don't use it
- **`votes`** - Individual legislator votes on bills
- **`tags`** - Bill categorization and tagging

**Schema Patterns:**
- Bill numbers stored in **lowercase** throughout the database
- LIS IDs used extensively for matching between RS and LIS systems
- Session-based partitioning (most queries filter by `session_id`)
- Subquery-based foreign key lookups in INSERT/UPDATE statements

### Test Database

`deploy/database.sql` is not tracked in Git. [deploy/build_database.sh](deploy/build_database.sh)
assembles it from richmondsunlight.com's deploy branch (cloned to `richmondsunlight.com/`):
`structure.sql`, `basic-contents.sql`, `test-records.sql`, and `fiscal-impact-fixtures.sql`, from
that repository's `deploy/mysql/`. Both `docker-run.sh` and CI ([.github/workflows/tests.yml](.github/workflows/tests.yml))
run it, so tests here run against the same schema and test data as the website's.

**To change the schema or the test data, change them in richmondsunlight.com**, whose
`deploy/database_export.sh` regenerates the dumps from production and whose `*-fixtures.sql` files
are maintained by hand. A test here that needs a record the dumps lack should insert it itself,
and clean it up afterward (see [deploy/tests/LegislatorAddTest.php](deploy/tests/LegislatorAddTest.php)).

MariaDB loads `database.sql` only when its volume is first created. To reload it:
```bash
docker compose down -v && ./docker-run.sh
```

For a quick local experiment, alter the running database directly:
```bash
docker exec -it rs_machine_db mariadb -u ricsun -ppassword richmondsunlight -e \
  "ALTER TABLE bills_status ADD COLUMN chamber ENUM('house','senate') DEFAULT NULL AFTER status"
```

Never edit a SQL dump with text tools (Edit, Write, sed, awk). Dumps contain binary data, such as
`bills_places.coordinates`, which re-encoding corrupts. If a dump must be edited, read and write it
in binary mode (e.g. Python's `open(path, 'rb')`), and check the diff for unintended changes.

### Configuration

**Session Management:**
Configuration constants in `deploy/settings-docker.inc.php` define the current legislative session:
- `SESSION_ID` - Richmond Sunlight's internal session ID (e.g., 30 for 2025)
- `SESSION_LIS_ID` - LIS's session identifier (e.g., '251' for 2025)
- `SESSION_YEAR` - Calendar year (e.g., 2025)
- `SESSION_START` and `SESSION_END` - Date range (e.g., '2025-01-08' to '2025-12-31')
- `SESSION_SUFFIX` - Empty for regular sessions, may be used for special sessions

**Important:** `SESSION_LIS_API_ID` is not defined in settings-docker.inc.php. It must come from the richmondsunlight.com includes/ directory or be defined in a local settings override.

It reaches task files as `$session_api_id`, and [cron/bills.php](cron/bills.php#L18) uses it to call the LIS `GetLegislationIdsListAsync` endpoint. **When it is empty, bills.php skips that lookup silently** — no error, but `bills.lis_id` goes unpopulated. [cron/run.php](cron/run.php) passes it through as `TaskContext::$lisApiSessionId`, guarded with `defined()` so a missing constant does not fatal.

These must be updated annually before each new legislative session.

**Environment-Specific Settings:**
- Production uses `includes/settings.inc.php` from the richmondsunlight.com repository
- Docker uses `deploy/settings-docker.inc.php`
- Local overrides can be placed in `settings.local.inc.php`

**API Keys:**
The code interacts with:
- LIS API (requires `LIS_KEY`)
- LIS's CSV files (public, at lis.blob.core.windows.net; no credentials)
- OpenAI API (for summarization)
- AWS S3 (for hosting downloads)
- Slack (for notifications)

### Deployment

**Production Infrastructure:**
- Runs on a dedicated AWS EC2 Nano instance (separate from main website)
- Deployed via GitHub Actions → AWS CodeDeploy → RS-Machine-Fleet
- CodeDeploy configuration in [appspec.yml](appspec.yml)
- Pre/post-deployment hooks in [deploy/predeploy.sh](deploy/predeploy.sh) and [deploy/postdeploy.sh](deploy/postdeploy.sh)
- Scheduled jobs are paused during a deployment, since CodeDeploy deletes the old revision's files
  before copying in the new ones, and a job running then finds them missing. predeploy.sh replaces
  the crontab with one that only restores it after 20 minutes (in case the deployment fails), and
  waits up to 10 minutes for running jobs (any process whose command line names `rs-machine/`);
  postdeploy.sh restores the crontab
- This isolation prevents resource-intensive cron jobs from interfering with website performance

**CI/CD Pipeline ([.github/workflows/deploy.yml](.github/workflows/deploy.yml)):**
1. **Build job:**
   - Sets up PHP 8.4 on Ubuntu 22.04 (pinned, as local Docker and production are; [deploy/predeploy.sh](deploy/predeploy.sh) installs 8.4 on the server)
   - Clones `richmondsunlight.com` deploy branch to get shared `includes/` files
   - Installs Composer dependencies for both repositories (with caching)
   - Lints every PHP file the repo owns — `cron/`, `cron/tasks/`, `src/`, `deploy/`, `utilities/` — in parallel with `xargs -P8`, excluding `includes/` (owned by richmondsunlight.com)
   - Runs one test, `PrepareBillTest`, against `settings-default.inc.php` placeholders (it parses rows of BILLS.CSV and needs no real credentials)
   - Uploads a **credential-free** artifact, retained 1 day
2. **Deploy job (conditional on build success, and only from `main`):**
   - Downloads artifact from build job
   - Populates credentials — `config_variables.sh`, `sftp_credentials.sh` run *here*, not in the build
   - Gets short-lived AWS credentials by assuming the IAM role `rs-machine-github-actions` through
     GitHub's OIDC provider, with no stored keys (`local-tests.yml` does too). Its ARN is the
     repository variable `AWS_ROLE_ARN`. It may only upload and deploy the bundle and read the local
     test data; its policy is in AWS (`aws iam get-role-policy --role-name rs-machine-github-actions
     --policy-name rs-machine-github-actions`), not in this repository
   - Uploads to S3: `s3://deploy.richmondsunlight.com/rs-machine-master.zip`
   - Triggers CodeDeploy to RS-Machine-Fleet with OneAtATime deployment

**Automatic Deployment Triggers:**
- On push to `main` branch
- Manual trigger via workflow_dispatch
- Daily at 4 AM UTC (`cron: 0 4 * * *`) to ensure fresh `includes/` files
- On pull requests (build only, no deploy)

## Important Context

### LIS Rate Limiting
Virginia's LIS server blacklists IPs that exceed **15 requests within a 30-second window**. This applies to:
- ✅ **Web scraping** (parsing HTML pages from lis.virginia.gov)
- ❌ **NOT API calls** (the LIS API at `https://lis.virginia.gov/Legislation/api/` has different limits)

When blacklisted, the server blocks connections for several minutes. Be cautious when adding new scrapers or increasing request frequency.

### Cron Job Timing
Jobs are scheduled to align with when LIS publishes data. **The authoritative source is
[cron/tasks.php](cron/tasks.php)** — run `php cron/run.php --list` for the current table rather than
trusting a copy in prose. As of writing:

- **The "all" pass:** hourly at :01, hours 6-23 (the manifest's `@all` key)
- **Summaries:** :02, hours 6-23
- **History:** every 10 minutes at :03,:13,:23,:33,:43,:53, hours 6-23
- **Meetings:** :03 and :33, hours 6-23
- **Full text:** :11, :31, :51, hours 6-23
- **Votes:** five times daily at 10:04, 13:04, 16:04, 18:04, 21:04 (18:04 records the afternoon's roll calls before the daily email's highlights)
- **Dockets:** :09, hours 6-15
- **Floor calendars:** :17, hours 7-13, and 19:17
- **House dockets:** :39, hours 6-15, and 19:39
- **Day briefs:** 3:24, 6:24, and 19:24 (the evening run writes today's, for the daily email)
- **Portfolio email and daily email:** 19:30
- **Archive websites:** :07, :22, :37, :52, around the clock (one legislator's site per run)
- **Export to S3:** hourly at :05 (a plain crontab line; not a runner task)

Each task also declares a `timeout` that must fit inside its own scheduling interval —
`TaskManifestTest` fails the build otherwise. This prevents the situation that existed under
`update.php`, where a single global `set_time_limit(1200)` exceeded `history`'s 10-minute interval,
so one slow run would silently eat the next two ticks.

The historical data parser has built-in safeguards requiring 18+ hours between refreshes unless explicitly overridden.

### Autoloading
The PSR-4 autoloader maps:
- `RsMachine\` → `src/`
- `RsMachine\Tests\` → `deploy/tests/`

The `RsMachine\` mapping previously pointed at `includes/`, where it did nothing: every class in
that directory is in the global namespace, so none of them were ever autoloaded. It now points at
`src/`, which holds this repository's own namespaced classes — see "This Repository's Own Classes"
above for why they cannot live in `includes/`.

Most of the legacy code in `cron/` still uses `include`/`require` rather than namespaced classes.

### Code Age and Style
Some code dates back to 2005-2008 and predates modern PHP practices. The codebase intentionally uses:
- **Mix of mysqli and PDO**: `$GLOBALS['db']` for mysqli, `$dbh` for PDO (both initialized by the entry point, [cron/run.php](cron/run.php))
- **Global variables**: `$GLOBALS['db']`, `$GLOBALS['banned_words']`
- **Procedural code alongside classes**: Most cron scripts are procedural, shared code uses classes
- **Warnings that were long hidden**: the old `cron/update.php` set `error_reporting(E_ERROR)`; [cron/run.php](cron/run.php) deliberately uses `E_ALL`, so tasks may surface warnings that were previously hidden rather than absent.
- **No namespaces in legacy code**: cron scripts use `include`/`require`, not autoloading. New code in `src/` is namespaced under `RsMachine\` and autoloaded.
- **Direct database access**: No ORM, raw SQL with string concatenation and escaping

**Modernization Approach:**
- [rector.php](rector.php) configured to upgrade code to PHP 8.4 (see "Code Quality" above)
- Processes `src/`, `cron/`, `utilities/` and `deploy/`
- **Be conservative**: Avoid breaking functionality for the sake of modernization
- **Test thoroughly**: Changes to cron jobs affect production data processing

When adding new code, prefer modern PHP patterns (typed properties, constructor promotion, etc.) while respecting the existing style of files you're modifying.

Modernize legacy files as they're changed for other reasons, not all at once:
- **Queries**: move a file's SQL from `mysqli_query($GLOBALS['db'], ...)` with
  `mysqli_real_escape_string()` to PDO prepared statements (`$dbh`). Retire `$GLOBALS['db']` once
  nothing uses it.
- **Tasks**: convert a legacy task in `cron/` to the `TaskContext`/`TaskResult` form in
  `cron/tasks/` (see [cron/tasks/photosynthesis.php](cron/tasks/photosynthesis.php)).
- **Don't `stripslashes()` text read from the database.** Stored text isn't escaped (the last
  escaped records were fixed in December 2026, by [utilities/unescape_text.php](utilities/unescape_text.php)),
  so it would only remove real backslashes.

## Development Tips

- **Always populate `includes/` first**: Use `./docker-run.sh` to handle this automatically. The application will fail without these shared files.
- **Testing individual cron jobs**: Ensure you have necessary CSV files in `cron/` and database records populated. Example:
  ```bash
  docker exec rs_machine php cron/run.php bills
  ```
- **Understanding production schedule**: Check [cron/tasks.php](cron/tasks.php), not the crontab — `deploy/crontab.txt` is now just a one-line heartbeat plus the handful of jobs the runner doesn't manage. `php cron/run.php --list` prints the schedule as a table.
- **LIS credentials required**: The codebase assumes access to LIS's API (`LIS_KEY`); its CSV files need none. For local development, `settings-docker.inc.php` stubs out most API keys as empty strings, so some functionality won't work without real credentials.
- **Local overrides**: Create `settings.local.inc.php` (gitignored) to override configuration constants without modifying tracked files.
- **Memcached dependency**: Some scripts expect Memcached running on localhost:11211. Docker Compose handles this automatically.
- **Missing legislators are normal**: During session start, some bills may reference legislators not yet in the database. These are logged and should be addressed by running the legislators update.

## Recent Development Activity

Based on recent commits, active development focuses on:
- **Performance optimization**: The bill status checking system was recently improved to only poll changed bills (commit 79c3137, 498fd57)
- **Shared includes refresh**: Regular updates to the `includes/` directory refresh mechanism (commit f710052)
- **Documentation improvements**: Adding LLM-specific guidance for code maintenance (commit 2eaefa5)

This is a mature, production-critical system that prioritizes stability and data integrity over rapid feature development. Changes should be tested thoroughly and deployed incrementally.
