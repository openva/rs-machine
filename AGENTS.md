# LLM Instructions

This file provides guidance to LLMs for working with code in this repository.

## About This Project

Richmond Sunlight Machine is the backend of [Richmond Sunlight](https://www.richmondsunlight.com),
a civic transparency website tracking Virginia's General Assembly. It's the scrapers, parsers and
data-processing jobs that run on their own server, so as not to slow the website: they collect
data from Virginia's Legislative Information System (LIS) and elsewhere, and keep a MariaDB
database up to date with bills, legislators, votes, committees, fiscal impact statements,
meetings and legislative video.

This is a mature, production-critical system that puts stability and data integrity ahead of new
features. Test changes thoroughly; changes to tasks affect production's data.

## Common Development Commands

### Local Development

```bash
./docker-run.sh     # start the application and MariaDB containers
./docker-stop.sh    # stop them
```

`docker-run.sh` builds `deploy/database.sql` (see "Test Database"), starts the containers, waits
for MariaDB, and runs `deploy/docker-setup.sh` in the container to populate `includes/`, or to
refresh it if it's more than 12 hours old.

```bash
docker exec -it rs_machine_db mariadb -u ricsun -ppassword richmondsunlight   # the database
```

### Testing

```bash
./docker-tests.sh                                                        # everything
docker exec rs_machine includes/vendor/bin/phpunit --testdox             # PHPUnit only
docker exec rs_machine includes/vendor/bin/phpunit deploy/tests/BillsCsvParserTest.php
```

`docker-tests.sh` lints every PHP file (except `includes/vendor`), runs PHP_CodeSniffer for errors
(not warnings; locally only, skipped when `CI=true`), then runs PHPUnit.

### Code Quality

```bash
docker exec rs_machine includes/vendor/bin/rector process --dry-run          # what it would change
docker exec rs_machine includes/vendor/bin/rector process src/SomeClass.php  # apply it to a file
docker exec rs_machine includes/vendor/bin/phpcs                             # check style
docker exec rs_machine includes/vendor/bin/phpcbf                            # fix what it can
```

- [rector.php](rector.php) upgrades code to PHP 8.4, in `src/`, `cron/`, `utilities/` and
  `deploy/`. Nothing runs it automatically, and most of its changes haven't been applied. Apply
  them a file at a time, as files are changed, and run the tests afterward.
- [phpcs.xml](phpcs.xml) applies PSR-12 to `src/`, `cron/tasks/`, `cron/run.php` and
  `cron/tasks.php`, not to the legacy scripts. New code there should pass it (lines over 120
  characters are warnings).

### Dependencies

`composer install` installs to `includes/vendor/`, not `vendor/` (`"vendor-dir"` in
`composer.json`), alongside richmondsunlight.com's dependencies.

### Running Tasks

[cron/run.php](cron/run.php) runs the tasks that [cron/tasks.php](cron/tasks.php) declares:

```bash
docker exec rs_machine php cron/run.php --list            # every task, its schedule and timeout
docker exec rs_machine php cron/run.php bills             # run one task
docker exec rs_machine php cron/run.php bills summaries   # run several, in that order
docker exec rs_machine php cron/run.php all               # the combined "all" pass
docker exec rs_machine php cron/run.php --due             # what's due this minute (the heartbeat)
docker exec rs_machine php cron/run.php --session=<id> bills  # for a past session
```

- An unknown task name exits 1 with the list of valid names.
- `--session=<sessions.id>` runs tasks against a past session, with that session's constants
  (`SESSION_ID`, `SESSION_LIS_ID`, and so on).
- A task run by hand runs in-process, with no wall-clock limit (only `set_time_limit()`, which
  doesn't count time waiting on the network); `--time-limited <task>` runs it as the schedule does.
- Running a task locally needs its CSV files in `cron/` and the records it works on in the
  database. Some need real API keys (see "Configuration").
- Early in a session, bills may name legislators who aren't in the database yet. That's logged,
  and resolved by running `legislators`.

## Architecture

### Data Flow

```
crontab heartbeat (* * * * * run.php --due)
    ↓ (starts each job cron/tasks.php says is due, as its own process)
cron/run.php <job>
    ↓ (takes the task's lock, then fetches its declared CSVs via fetch_csv.sh)
LIS's CSV files (lis.blob.core.windows.net) and LIS's API
    ↓
Task file (bills.php, history.php, etc.)
    ↓
MariaDB database (Memcached entries cleared as records change)
    ↓
Exports, synced to S3 (downloads.richmondsunlight.com)
```

### The Task Runner

[cron/tasks.php](cron/tasks.php) is a manifest of every task: its schedule, its timeout, whether
it's in the combined "all" pass, the CSVs to fetch before it runs, and the state files it keeps.
It's the only place schedules are set: [deploy/crontab.txt](deploy/crontab.txt) is a one-line
heartbeat (`run.php --due`) plus the few jobs the runner doesn't manage (`update_places.php`,
`start_video_processor.php`, backups, the S3 sync). Run `php cron/run.php --list` for the current
schedule rather than trusting a copy in prose.

The runner provides:

- **Locking**: a lock per task, keyed on its name, so a task can't overlap itself however it was
  started, and one on the "all" pass. The heartbeat mustn't be wrapped in `flock`, since the jobs
  it starts would inherit the lock.
- **A process per job**: `--due` starts "all" and each scheduled task separately, so a long pass
  can't keep later tasks from starting. Each job's output is in `logs/run-<job>.out`.
- **Wall-clock timeouts** per task, under coreutils' `timeout` (`set_time_limit()` doesn't count
  time waiting on the network). `TaskManifestTest` fails the build if a task's timeout doesn't fit
  in its interval, if a task is both scheduled and in "all", or if a schedule doesn't parse.
- **Failure isolation**: a task that throws doesn't stop the rest of a pass.
- **CSV prefetching** after the task takes its lock, so a download can't overwrite a file a
  concurrent run is reading.
- **Timing and logging** of each task, and a one-line summary of each pass.
- `error_reporting(E_ALL)`, so tasks may show warnings that the old entry point
  (`cron/update.php`, removed in December 2026) hid.

Tasks report a `TaskResult`: `completed`, `skipped` (correctly had nothing to do), or `failed`.

**Task file formats.** The runner accepts two, so tasks can be converted one at a time:

- **Converted:** a file in `cron/tasks/` returning a closure that takes a `TaskContext` and returns
  a `TaskResult`. It takes precedence over a legacy file of the same name. See
  [cron/tasks/photosynthesis.php](cron/tasks/photosynthesis.php).
- **Legacy:** a procedural script in `cron/`, `require`d with `$log`, `$db`, `$dbh`, `$mc` and
  `$session_id` in scope. A file-scope `return false;` counts as a failure, so a legacy file with
  nothing to do should `return \RsMachine\TaskResult::skipped('why');`.

### The Tasks

- **Bills:** [bills.php](cron/bills.php), [history.php](cron/history.php),
  [summaries.php](cron/summaries.php), [full_text.php](cron/full_text.php),
  [copatrons.php](cron/copatrons.php), [related_bills.php](cron/related_bills.php),
  [similar_bills.php](cron/similar_bills.php), [tags.php](cron/tags.php),
  [tasks/download_pdfs.php](cron/tasks/download_pdfs.php)
- **Code of Virginia:** [code_structure.php](cron/code_structure.php) (from vacode.org),
  [code_sections.php](cron/code_sections.php), [code_placement.php](cron/code_placement.php)
- **Fiscal impact:** [fiscal_impact.php](cron/fiscal_impact.php),
  [summarize_fis.php](cron/summarize_fis.php)
- **Votes and schedules:** [vote.php](cron/vote.php), [meetings.php](cron/meetings.php),
  [dockets.php](cron/dockets.php) (the Senate's, from DOCKET.CSV),
  [tasks/house_dockets.php](cron/tasks/house_dockets.php) (the House's, from its website),
  [tasks/floor_calendars.php](cron/tasks/floor_calendars.php), [minutes.php](cron/minutes.php)
- **Legislators and committees:** [legislators.php](cron/legislators.php),
  [tasks/committees.php](cron/tasks/committees.php),
  [committee_members.php](cron/committee_members.php), [partisanship.php](cron/partisanship.php),
  [tasks/archive_websites.php](cron/tasks/archive_websites.php),
  [tasks/check_websites.php](cron/tasks/check_websites.php)
- **Writing (with OpenAI):** [bills_status_narratives.php](cron/bills_status_narratives.php),
  [day_highlights.php](cron/day_highlights.php) and [day_briefs.php](cron/day_briefs.php) (the
  website's day pages)
- **News:** [articles.php](cron/articles.php) (news articles about bills)
- **Email and posts:** [tasks/portfolio_email.php](cron/tasks/portfolio_email.php) (each evening's
  email about users' portfolios' bills; `PORTFOLIO_EMAIL` decides whether it sends or only logs),
  [tasks/daily_email.php](cron/tasks/daily_email.php) (each evening's email of the day page;
  `DAILY_EMAIL`; the website's `DailyEmail` does the work),
  [tasks/photosynthesis.php](cron/tasks/photosynthesis.php) (fills smart portfolios, with the
  website's `Portfolio::populate()`), [tasks/day_post.php](cron/tasks/day_post.php) and
  [tasks/bill_posts.php](cron/tasks/bill_posts.php) (Bluesky)
- **Maintenance:** [cleanup.php](cron/cleanup.php), [cache.php](cron/cache.php),
  [export.php](cron/export.php), [checks.php](cron/checks.php),
  [tasks/data_checks.php](cron/tasks/data_checks.php), [tasks/sessions.php](cron/tasks/sessions.php),
  [log_prune.php](cron/log_prune.php) (the `logs` table),
  [tasks/log_rotate.php](cron/tasks/log_rotate.php) (`logs/site.log`)
- **Outside the runner:** [update_places.php](cron/update_places.php) (tags bills with the places
  they name) and [start_video_processor.php](cron/start_video_processor.php) (launches a video
  processor when there's new floor video or pending work), each run by the crontab

[utilities/](utilities/) holds one-off and backfill scripts, mostly to apply a task's rules to past
sessions. Some only report what they'd change unless given `--apply`, and others change things
unless given `--dry-run`, so read a script's usage before running it.

### CSV Files

- [cron/fetch_csv.sh](cron/fetch_csv.sh) downloads them from
  `https://lis.blob.core.windows.net/lisfiles/<session code>/<file>` into `cron/`.
- LIS publishes a session's files only once it has data for them, so early in a session some are
  missing (a 404, for which fetch_csv.sh exits 4). The runner then removes the local copy (the
  previous session's) and skips a task when LIS has none of its files. That's logged as an error,
  except in the legislative season before the session (`LEGISLATIVE_SEASON` and not
  `IN_SESSION`), when it's expected. Any other failed fetch keeps the last copy.
- LIS no longer serves CSV files for sessions before 2024.
- **`BILLS.CSV` is ASCII-only.** LIS replaces every non-ASCII character with `?` ("Damaré" →
  "Damar?", "Glory’s" → "Glory?s"), so the original can't be recovered from the file. When a
  catch line contains `?`, bills.php gets the intact title from the API via `CatchLineRepair`,
  accepting it only if it equals the CSV's with its non-ASCII characters masked as `?`.
- **Hashes:** bills.php and summaries.php keep an MD5 of each record (serialized arrays, keyed by
  bill number, in `cron/hashes/<type>-<SESSION_ID>.md5`), and skip records that haven't changed,
  to avoid needless writes and cache invalidations.

### Bill History

[cron/history.php](cron/history.php) stores bills' status history from LIS's API.

- It keeps each bill's status in `cron/bill-statuses.json`, and fetches the history only of bills
  whose status changed. A changed bill that isn't in the database yet (the API lists bills hours
  before BILLS.CSV does) is left out of the file, so its history is fetched once bills.php adds it.
- Many events don't change a status, so it also refetches the 40 bills fetched longest ago each
  run (every bill about once a day), the bills on today's committee dockets every 20 minutes, and
  those on today's floor calendars every 30 minutes. When each was fetched is in
  `cron/bill-history-fetched.json`; the rules are in `HistoryRefresh`.
- bills.php takes bills' LIS IDs from `GetLegislationIdsListAsync`, which omits many bills (1,523 of
  2025's 3,512). history.php fills in missing IDs from `getlegislationsessionlistasync`, which is
  complete.
- It fetches only the current session. Once a session is over, run
  `php cron/run.php --session=<id> history`, then `php utilities/translate_statuses.php <id>`.
- **Matching entries:** an entry is the same entry if it has the same text on the same day,
  ignoring "Block Vote", extra spaces, and a leading "G " or "C ". LIS's CSV dated entries at
  midnight (and began some with a space, and the governor's and conference committees' actions
  with "G " and "C "); its API gives them times (and adds "Block Vote" to some), and LIS changes
  some entries' times. `Import::store_status_history()` and `StatusHistoryDuplicates` (which
  merges entries stored twice, via [utilities/merge_status_duplicates.php](utilities/merge_status_duplicates.php),
  keeping the first recorded) must match entries the same way.
- **Deleted entries:** the API still lists events LIS has deleted (about 8% of 2026's), with a
  `DeletionDate`. They aren't stored, and any stored before they were deleted are removed.
- **Sessions before 2025** were imported from the CSV, and parts of their history are missing
  (2016's stops in mid-March; 2007's lacks most bills' final actions). LIS has reworded many old
  entries since, so refetching them with history.php would store much of them twice.
  [utilities/sync_history.php](utilities/sync_history.php) (`HistorySync`) instead makes a
  finished session's history match the API's, in LIS's order, keeping the translations and
  recorded dates of matching entries, then translates statuses, sets outcomes and clears caches.
  Without `--apply` it only reports. It takes about 12 minutes a session (two requests per bill).

### Fiscal Impact Statements

[cron/fiscal_impact.php](cron/fiscal_impact.php) stores `FiscalImpactStatements.csv` in
`fiscal_impact_statements`, one row per bill and reference ID. A reference ID names the bill
version and the agency (`SB738S1F122`: agency 122 on substitute S1; before 2025, `FS1122`). LIS
numbers PDFs in publication order, so the highest-numbered is the newest; the CSV isn't in that
order, and lists a reissued statement once per PDF. So the task keeps the newest PDF per reference
ID, never replaces a stored PDF with a lower-numbered one, and clears `summary` when the PDF
changes. The website shows only each agency's newest statement, and
[cron/summarize_fis.php](cron/summarize_fis.php) summarizes only those. The rules are in
`ImpactStatements`, which must agree with richmondsunlight.com's `Bill2::latest_impact_statements()`.

### `includes/` and `src/`

⚠️ **Never put rs-machine's own classes in `includes/`. They'll be deleted on the next deploy.**

`includes/` holds richmondsunlight.com's code, from the `htdocs/includes/` of its `deploy` branch:
`settings.inc.php`, `functions.inc.php`, and global classes such as `Log`, `Database`, `Import`,
`Portfolio` and `PortfolioDigest`. It's ignored by Git, and replaced on every build:

- **CI** ([.github/workflows/deploy.yml](.github/workflows/deploy.yml)) runs `mkdir includes/` and
  copies the files in. The `mkdir` fails if the directory exists, so committing anything under
  `includes/` breaks the build.
- **Locally,** [deploy/docker-setup.sh](deploy/docker-setup.sh) deletes and recopies it, keeping
  only `includes/settings.local.inc.php` and any `class.*.php` that differs from the checkout's
  (for editing the website's classes during development). Don't rely on that to keep anything.

This repository's own code goes in `src/`, namespaced `RsMachine\` (PSR-4; tests are
`RsMachine\Tests\`, in `deploy/tests/`). Classes there need `use` statements; the `includes/`
classes are global and don't. Most of the legacy code in `cron/` uses `require`, not autoloading.

When adding a class, ask whether the *website* needs it. If it does, it belongs in
richmondsunlight.com; if not (usually the case for task code), in `src/`.

### The Classes in `src/`

**Runner and infrastructure**
- `TaskRunner`, `TaskContext`, `TaskResult`: the task runner.
- `StateFile`: the JSON files in `cron/` that tasks keep between runs.
- `LogRotation`: archives `logs/site.log` daily as `logs/site.log-<date>.gz`, keeping 30 days.
- `OpenAiQuota`: how tasks that use OpenAI (tags, summarize_fis, bills_status_narratives,
  update_places) handle its spend limit. The first to get `insufficient_quota` stops, and all skip
  their requests for 6 hours (`cron/openai-quota.json`), alerting at most once a day; a successful
  request ends the pause. A new task that calls OpenAI should check it too.
- `OpenAiChat::completer()` asks OpenAI as days' briefs and posts do, honoring `OpenAiQuota`.
- `DataChecks`: the daily checks for data that can't be right (a session with too few votes, a
  bill with more copatrons than there were legislators, overlapping terms...), each a query
  returning public identifiers. Checks of big tables cover the past three years' sessions. The task
  logs only what's changed since its last run (`cron/data-checks.json`): new records at the check's
  level (6, to Slack, for missing data; 5 otherwise), resolved ones at 3. A new check needs only an
  entry in `DataChecks::checks()`; `DataChecksTest` runs every one against the test database.

**Sessions**
- `Sessions`: keeps `sessions` in step with LIS's `GetSessionListAsync`, daily. It adds each session
  that begins after the latest we have (so a session that begins earlier must be inserted by
  hand), and fills in what we lack (`lis_api_id`, an adjournment), never replacing what we have,
  except the projected adjournment of a session LIS lists as active. LIS records no adjournment for
  some special sessions, which it keeps open for months (2024's first, until the 2026 session), so
  a special session without one is taken to have adjourned at its Closing, once that's passed; a
  Closing isn't otherwise an adjournment. It then writes every session to
  `downloads/sessions.json`, from which richmondsunlight.com's session-update workflow gets a new
  session's ID.
- `SessionPhase`: whether a session is underway, adjourned with the governor's actions pending, or
  final, so that bills_status_narratives.php describes outcomes correctly and rewrites each
  narrative once as the phase changes.
- `SessionMembers`: maps LIS member IDs ("H0173") to person IDs, among everyone who served during a
  session, for copatrons and votes.

**Bills**
- `BillsCsv`: the fields of BILLS.CSV that the website's `Import::prepare_bill()` doesn't read, such
  as introduction dates, and the versions of each bill's text (skipping any not named for the bill
  or a chapter, or undated). [utilities/update_introduction_dates.php](utilities/update_introduction_dates.php)
  applies it to stored bills.
- `CatchLineRepair`: see "CSV Files".
- `Summaries`: picks each bill's latest summary from Summaries.csv, which is sorted by document ID,
  not date.
- `ImpactStatements`: see "Fiscal Impact Statements".
- `BillCache`: clears the website's cached bill records (`bill-<id>` in Memcached, kept a week),
  which every task that changes a bill's fields, copatrons, tags, history, text versions or places
  must do. cleanup.php, which changes bills in bulk, compares fingerprints from before and after to
  tell which it changed. (The website also caches legislators as `legislator-<people.id>`, and
  current bills' IDs as `bill-<year>-<number>`, which cache.php fills.)
- `BillPdfs`: copies the PDF of each version of a session's bills' text (each row of
  `bills_full_text`: "HB1", "HB1ER", "CHAP0350") from LIS to S3, as `bills/<year>/<version>.pdf`
  (a special session's in `bills/<year>/<suffix>/`), recording `bills_full_text.pdf_url`, up to 100
  a run (all of them, run against a past session). It asks the website's
  `Import::get_bill_pdf_api()` for each version. LIS lacks PDFs of the governor's recommendations
  and some older versions, and doesn't list a few we have; those are asked about again a week
  later, and failed downloads a day later (`cron/bill-pdf-retry.json`). LIS's `TextsList`, asked
  for active versions, lists only current ones, and its `documentNumber` filter misses codes it pads
  with spaces ("HB882     ", before 2025).
- `BillTextRepair`: repairs bill text stored before `Import::sanitize_bill_text()` understood LIS's
  2025 format, for [utilities/repair_bill_text.php](utilities/repair_bill_text.php).
- `TagSync`: which tags cleanup.php copies between identical bills (same summary), comparing them
  as the tags table's unique key does, ignoring case and trailing spaces.
- **Catch lines are plain text** ("enforcement & regulation"), made so by the website's
  `Import::plain_catch_line()`. Escape them wherever they're put in HTML.

**Statuses**
- `StatusTranslation`: the rules by which cleanup.php turns LIS's history entries ("Left in
  Finance") into statuses ("failed committee"), and `setOutcomes()`, which sets `bills.outcome` from
  them, and, once a session has adjourned, fails bills still "introduced". history.php applies both
  to the bills it just updated, so a status reaches the website within 10 minutes; cleanup.php's
  hourly run catches anything missed; [utilities/translate_statuses.php](utilities/translate_statuses.php)
  applies them to past sessions. `apply()` retranslates every entry on every run, so a change to
  the rules corrects what's stored. A bill with no translated entry is "introduced". What the rules
  must allow for:
  - LIS's CSV prefixed entries with their chamber ("House: Left in Finance"); the API doesn't.
  - LIS records some committee motions that fail ("Continued to 2027 in Finance and
    Appropriations", the day that committee reported the bill), so a committee failure followed
    later that day by "Reported from" that committee isn't translated (one after the report is).
  - LIS dates most committee actions at midnight, so the referral before one sorts after it; a
    same-day referral to a committee that failed the bill doesn't set its status.
  - A subcommittee's recommendation is dated after its committee's action, so it doesn't count when
    a committee acted that day. LIS also assigns some bills to subcommittees after they failed or
    passed (years later, for some), which doesn't count either.
  - "Assigned Chapter" enacts a bill (not a resolution: constitutional amendments get chapters
    too), unless the governor's signature was recorded.
- `HistoryRefresh`, `HistorySync`, `StatusHistoryDuplicates`: see "Bill History".

**The Code of Virginia**
- `CodeStructure`: the Code's titles, chapters, articles and sections, and which sections cite
  which, from vacode.org's bulk download, in `code_structure`, `code_sections` and
  `code_references`, replaced when the download changes.
- `CodeSections`: which sections a bill amends, adds or repeals, from its latest text's enactment
  clauses. [utilities/parse_code_sections.php](utilities/parse_code_sections.php) applies it to past
  sessions.
- `CodePlacement`: the smallest unit of the Code containing each section a bill names
  (`bills_section_numbers.structure_token`).

**Places**
- `PlaceNames` and `PlaceTagger` tag bills with the counties, cities and towns they name
  (`bills_places`), for update_places.php. Every bill from 2024 on is checked once, and
  `bills.places_checked` records when; full_text.php clears it when a bill's text changes.
  - Only the language a bill changes is searched, not the law it reprints: what it adds (`<ins>`
    or `<em class="new">`) or strikes (`<s>`) in a section it amends, all of a new section or
    enactment clause, and all of a resolution (`PlaceNames::changedLanguage()`).
  - Places named plainly ("Fairfax County", "City of Norfolk") are tagged by exact matching, for
    free. Only bills naming places other ways ("Counties of Henrico and Chesterfield", towns) go
    to GPT, 10 a run, newest first, with their first 100,000 characters. Summaries and text are
    read from the database, not the API.
  - [utilities/tag_places_exact.php](utilities/tag_places_exact.php) does exact matching for a
    past session, recording as checked only the bills it settles. Bills from 2006 to 2015 were
    tagged by an earlier tagger, and only those it tagged are recorded as checked.

**Votes, legislators and committees**
- `VoteTally`: a vote's tally, total and outcome from LIS's Vote API, for vote.php and
  [utilities/refetch_votes.php](utilities/refetch_votes.php): yeas and nays from LIS's tally (its
  list of members sometimes omits one), plus those not voting (abstentions aren't counted), and
  LIS's outcome (`PassFail`), since some votes need more than a majority and some ties pass. Voice
  votes and quorum calls aren't recorded.
- `VoteContention`: how contested each vote was (`votes.contested`, 0 unanimous to 1 an even split),
  for cleanup.php.
- `Partisanship`: scores each current legislator, 0 (Democratic) to 100 (Republican), by whom they
  copatron with, counting each person in the party of the term they served when the bill was
  introduced, stored on the current term (`terms.partisanship`).
  [utilities/score_partisanship.php](utilities/score_partisanship.php) scores past terms.
- `EarlierTerms`: legislators' earlier terms, from LIS's lists of each session's members, for
  [utilities/backfill_terms.php](utilities/backfill_terms.php). It matches member records to
  `people` by member number, then LIS's IdentityID, then name. (It doesn't yet try
  `people.alternate_names`; see "Database Schema".)
- `DistrictAddress`: puts district office addresses in the form "street, city, ST ZIP", since the
  website's `Legislator::get()` splits on the last two commas.
- `LegislatorBluesky`: fills in missing `people.bluesky` for each legislator legislators.php
  refreshes or adds, only from their own website (`terms.url`), as richmondsunlight.com's
  `BlueskyAccounts::from_website()` reads it, never by searching names. It never changes or
  removes a handle, nor gives one account to two people.
- `WebsiteArchiving` and `WaybackMachine`: have the Wayback Machine archive legislators' websites,
  via Save Page Now 2 (`IA_ACCESS_KEY`, `IA_SECRET_KEY`), monthly, or weekly from May through
  November of their chamber's election years, one site a run (`cron/website-archives.json`).
  SPN2 rejects good keys about one request in a hundred ("You need to be logged in"), so the task
  fails over rejected keys only after four runs in a row.
- `DeadWebsites`: finds current legislators' websites that are gone for good, monthly, and lists
  them in Slack for removal by hand. It keeps no state, so failing to load never counts; only signs
  that can't be temporary do (RDAP says the domain is unregistered, expired, on hold or being
  deleted; the host doesn't resolve though its nameservers answer; a parking or for-sale page, per
  `PARKING_HOSTS` and `GONE_PHRASES`, to be added to as such pages turn up).
- `FormerWebsites`: replaces each ended term's `terms.url` with the latest good Wayback Machine
  capture from before the term ended (`https://web.archive.org/web/<timestamp>/<URL>`), 25 terms a
  run, 5 seconds between requests, stopping at the first failure. A URL with that prefix is done.
- `Committees`: makes `committees` match LIS's `getcommitteelistasync`, daily in the legislative
  season: adding, renaming (LIS reuses subcommittee numbers for different subcommittees),
  reopening and ending them, and storing when and where each meets (`meeting_time`), from
  `getCommitteeByIdAsync`. A shortname is never changed, since it's the website's URL. The API must
  be given LIS's session ID (`SESSION_LIS_API_ID`), not ours, or it returns a long-past session's
  committees. It changes nothing if that would end more than half of the open committees;
  [utilities/committees.php](utilities/committees.php) `--force` applies such a change.

**Schedules**
- `Meetings`: turns LIS's `GetScheduleListAsync` into rows of `meetings`: upcoming meetings of the
  House, the Senate, and their committees and caucuses, matched to committees by LIS's committee
  number ("H14003"). Each run makes the stored meetings from today on match, so cancelled or moved
  meetings are removed. The website parses `description` ("House Finance Committee"), so its
  format mustn't change.
- `FloorCalendars`: the bills on each chamber's floor calendars, today's and upcoming, in
  `calendars`, from `GetCalendarListAsync` and `GetCalendarsByIdAsync`, in order (`sequence`),
  with their categories. A chamber can have more than one calendar a day, and a bill can be in more
  than one category. Stored calendars are kept if a request fails.
- `HouseDockets`: the House's committee and subcommittee dockets, in `dockets` (LIS publishes only
  the Senate's, which dockets.php stores and this leaves alone). LIS's schedule links each House
  meeting to its agenda (`https://house.vga.virginia.gov/agendas/<ID>`), whose bills are in tables
  headed "Bill(s)". Each run reads today's through six days ahead's, a second apart, keeping the
  stored docket of any it can't read. A page that isn't recognizably an agenda fails the task,
  since it means the House's site has changed.

**News and Bluesky**
- `NewsFeeds`: the publications whose articles articles.php links to bills, and their feeds.
- `BillReferences`: the bills an article mentions, by number, name or link. Links naming a past
  session's bill aren't counted.
- `ArticleCards`: the picture and summary a bill page shows for an article, from its Open Graph
  tags or its feed, with the picture cropped to 16:9 and copied to downloads.richmondsunlight.com.
- `Bluesky`: posts to Bluesky through the AT Protocol's HTTP API, with an app password.
  `BlueskyPosts` records each post in `bluesky_posts`, as `posting` before it's posted, so that a
  run that stops midway isn't repeated until someone has looked. `BLUESKY_POST` is `off`, `dry-run`
  or `on`.
  - day_post.php posts what the website's `DayPost` writes about each day.
    [utilities/write_day_posts.php](utilities/write_day_posts.php) prints past days' posts.
  - bill_posts.php posts about single bills at the website's `BillPosts::RUN_TIMES`, as that class
    chooses and writes them, with a picture the website draws (`/bluesky/{id}.png`), mentioning the
    patron (`people.bluesky`) where `Bluesky::resolveHandle()` finds their DID. Each run stores
    every candidate it scored, those passed over as `skipped`, with why; the next takes those
    passed over only because the run had posted enough. In a dry run, dry-run posts count toward
    the day's limit.

**Video**
- `VideoSources`: scrapes each source of video, so one failing doesn't stop the others.
- `VideoProcessorLauncher`: launches disposable rs-video-processor instances from its launch
  template, on Spot if possible and on demand otherwise.
- `VideoProcessorSize`: which instance type to launch, by the work waiting.

### Database Schema

Key tables:

- **`bills`**: `number` (lowercase, "hb1234"), `chamber`, `status`, `outcome`, `catch_line`,
  `chief_patron_id`, `last_committee_id`, `session_id`, `lis_id` (LIS's legislation ID, for the
  API), `date_introduced`
- **`bills_status`**: status history
- **`bills_full_text`**: each version of a bill's text, with `pdf_url`
- **`sessions`**: `lis_id` ("251"), `lis_api_id`, `year`, `suffix` (a special session's number
  less one), `date_started`, `date_ended`, `crossover`
- **`people`**: legislators. `name` ("Last, First") and `name_formal` are the name they use now.
  `alternate_names` (JSON) lists others they go or went by, each written like those two, with
  optional dates of use (inclusive, as terms' are):
  `[{"name": "Campbell, Ellen", "name_formal": "Ellen H. Campbell", "date_ended": "2023-04-12"}]`.
  The dates matter where a name was shared (while Ellen McLaughlin was a Campbell, "Delegate
  Campbell" could be her or Jeff Campbell), so a matcher should take an alternate name only on
  dates it was in use, and skip an entry it can't parse. Nothing here reads it yet;
  rs-video-processor's `AlternateNames` does, to match chyrons and speaker lists. legislators.php
  never updates a name, so when a legislator's name changes, update `name` and `name_formal` by
  hand, add the old ones to `alternate_names` with the day the old name was last used as
  `date_ended`, and leave `shortname` (in the website's URLs) alone. List columns in any `INSERT`
  into `people`.
- **`terms`**: legislators' terms, with `person_id`, `lis_id`, `chamber`, `date_started`,
  `date_ended`, `url`, `partisanship`, and `lis_shortname`, LIS's `PatronDisplayName`, lowercased,
  as in vote tallies ("cole", or "scott, d." while there are two Scotts). LIS changes it as
  namesakes come and go, so legislators.php updates open terms' daily
- **`committees`**: `lis_id`, `parent_id`, `chamber`, `name`, `shortname`
- **`votes`**: roll-call votes, each with its tally; **`representatives_votes`**: each
  legislator's vote in one
- **`tags`**: bills' tags
- **`representatives`**: a legacy table, replaced by `people` and `terms`, unused, and to be
  dropped. Don't use it

Patterns:

- Every reference to a legislator (`bills.chief_patron_id`, `bills_copatrons.legislator_id`,
  `representatives_votes.representative_id`, `committee_members.representative_id`,
  `video_clips.legislator_id`) holds the person's ID (`people.id`), never a term's.
- Bill numbers are lowercase throughout.
- Most queries filter by `session_id`.
- Stored text isn't escaped, so don't `stripslashes()` text read from the database.

### Test Database

`deploy/database.sql` isn't in Git. [deploy/build_database.sh](deploy/build_database.sh) assembles
it from richmondsunlight.com's deploy branch (cloned to `richmondsunlight.com/`): `structure.sql`,
`basic-contents.sql`, `test-records.sql` and `fiscal-impact-fixtures.sql`, from its
`deploy/mysql/`. `docker-run.sh` and CI ([.github/workflows/tests.yml](.github/workflows/tests.yml))
both run it.

- **To change the schema or the test data, change them in richmondsunlight.com.** A test here that
  needs a record the dumps lack should insert it, and clean it up afterward (see
  [LegislatorAddTest.php](deploy/tests/LegislatorAddTest.php)).
- MariaDB loads `database.sql` only when its volume is created. To reload it:
  `docker compose down -v && ./docker-run.sh`. For a quick experiment, alter the running database
  directly.
- **Never edit a SQL dump with text tools** (Edit, Write, sed, awk). Dumps contain binary data,
  such as `bills_places.coordinates`, which re-encoding corrupts. If one must be edited, read and
  write it in binary mode, and check the diff for unintended changes.

### Tests

Tests are PHPUnit classes in `deploy/tests/`, run against the test database. They never use the
network: tests of code that calls LIS or other sites subclass it to serve saved responses from
`deploy/tests/data/` (see [LegislatorApiTest.php](deploy/tests/LegislatorApiTest.php)). The
website's `Import` makes its requests through `protected` methods for this (`lis_api_request()`,
`performHttpDownload()`, `http_get()`).

**Local tests.** `deploy/tests/local/` is a separate suite, `local`, that checks the data
rs-machine writes (every person has a term; bills from finished sessions have a final status...),
against a sample of production's database, which `deploy/export_test_data.sh` uploads to S3 weekly
(nightly in session), and which isn't in Git because this repository is public:

```bash
aws s3 cp s3://deploy.richmondsunlight.com/test-data/local-test-records.sql.gz - | gunzip \
    > deploy/local-test-records.sql
docker compose down -v && ./docker-run.sh
docker exec rs_machine includes/vendor/bin/phpunit --testsuite local --testdox
```

- The default suite excludes it, and its tests skip when the sample isn't loaded.
- The sample is loaded before the fixtures, so where both have a record, production's is tested.
  CI loads only the sample (`build_database.sh --sample-only`), since a bill only the fixtures have
  can fail a local test.
- [.github/workflows/local-tests.yml](.github/workflows/local-tests.yml) runs it on a schedule. It
  doesn't gate deployment: a failure means data needs fixing, not code.
- Its tests must state things true of any data, never expect particular records, and never print
  anything from the sample but public identifiers (bill numbers, shortnames, record IDs).

### Configuration

- **Production** uses `includes/settings.inc.php`, from richmondsunlight.com, with credentials
  filled in at deployment. **Docker** uses [deploy/settings-docker.inc.php](deploy/settings-docker.inc.php),
  copied there by docker-setup.sh, which stubs most API keys as empty strings.
- **Local overrides** go in `includes/settings.local.inc.php` (`rs_define()` calls), which both
  settings files load and docker-setup.sh keeps. Real keys (`LIS_KEY`, `OPENAI_KEY`) go there.
- **The session:** `SESSION_ID` (ours, e.g. 30 for 2025), `SESSION_LIS_ID` ("251"),
  `SESSION_LIS_API_ID` (LIS's API's, e.g. 59), `SESSION_YEAR`, `SESSION_START`, `SESSION_END`,
  `SESSION_SUFFIX` (empty, except for special sessions). In production, richmondsunlight.com's
  session-update workflow changes them for a new session. Docker's are 2025's.
  `SESSION_LIS_API_ID` reaches legacy tasks as `$session_api_id`; if it's empty, bills.php skips
  the API lookup of LIS IDs without an error, leaving `bills.lis_id` empty.
- **External services:** LIS's API (`LIS_KEY`), LIS's CSV files (public), OpenAI, AWS S3, Slack,
  Bluesky, and the Internet Archive.

### LIS's Rate Limit

LIS blocks, for several minutes, IPs that make more than **15 requests in 30 seconds** to its
website (pages scraped from lis.virginia.gov). The API (`https://lis.virginia.gov/<service>/api/`)
has different limits. Be cautious when adding scrapers or making them more frequent.

### Deployment

- Production runs on its own EC2 instance, deployed by GitHub Actions and AWS CodeDeploy (the
  RS-Machine-Fleet group; [appspec.yml](appspec.yml), with hooks in
  [deploy/predeploy.sh](deploy/predeploy.sh) and [deploy/postdeploy.sh](deploy/postdeploy.sh)).
- Scheduled jobs pause during a deployment, since CodeDeploy deletes the old files before copying
  the new ones. predeploy.sh replaces the crontab with one that only restores it after 20 minutes
  (in case the deployment fails), and waits up to 10 minutes for running jobs (any process whose
  command line names `rs-machine/`); postdeploy.sh restores the crontab.
- [.github/workflows/deploy.yml](.github/workflows/deploy.yml) runs on pushes to `main`, pull
  requests (without deploying), daily at 4 AM UTC (to pick up richmondsunlight.com's `includes/`),
  and by hand. It runs the full test suite (tests.yml) and a build job: PHP 8.4 (pinned, as in
  Docker and on the server) on Ubuntu 24.04, richmondsunlight.com's `includes/`, Composer, lint,
  and a credential-free artifact. The deploy job, only from `main` and only if both succeed, fills
  in credentials (`config_variables.sh`, `sftp_credentials.sh`), gets short-lived AWS credentials
  through GitHub's OIDC provider for the IAM role `rs-machine-github-actions` (ARN in the
  repository variable `AWS_ROLE_ARN`; its policy is in AWS, not here), and deploys through S3.

## Code Style

Some code dates from 2005–2008. The legacy code uses both mysqli (`$GLOBALS['db']`) and PDO
(`$dbh`), globals, procedural scripts, and raw SQL with escaping. New code, in `src/`, should use
modern PHP (typed properties, constructor promotion, prepared statements), while respecting the
style of files being changed. Be conservative: don't break things for the sake of modernization.

Modernize legacy files as they're changed for other reasons, not all at once:

- Move a file's SQL from `mysqli_query($GLOBALS['db'], ...)` with `mysqli_real_escape_string()` to
  PDO prepared statements. Retire `$GLOBALS['db']` once nothing uses it.
- Convert a legacy task in `cron/` to the `TaskContext`/`TaskResult` form in `cron/tasks/`.
- Apply Rector's changes to the file.
