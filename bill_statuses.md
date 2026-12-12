# Updating bills' statuses more often

A plan for getting bills' history and statuses onto the website faster, starting with the bills
being acted on today.

## How it works now

- **History** (`bills_status`) is fetched from the LIS API every 10 minutes, 6 AM to midnight, by
  [cron/history.php](cron/history.php). It fetches the bills whose LIS status changed since the
  last run, plus 40 others, those fetched longest ago, which covers every bill about once a day
  ([src/HistoryRefresh.php](src/HistoryRefresh.php)). A run of 40 bills takes about 9 seconds.
- **Status** (`bills.status`: "in committee", "failed committee"…) is translated from the history
  by [cron/cleanup.php](cron/cleanup.php), via `StatusTranslation::apply()`, in the hourly "all"
  pass at :01.

## What's slow

1. **A new status waits up to an hour.** An entry stored by history.php at :13 isn't translated
   into the bill's status until cleanup runs at the next :01.
2. **Events that don't change LIS's status wait up to a day.** A subcommittee's recommendation, a
   committee's vote that LIS doesn't reflect in its status, and anything after a bill's last change
   of status, arrive only when the bill's turn for a daily refetch comes. Those are exactly the
   events of bills on a docket or calendar today.

## What LIS provides

All of these are in the LIS API (`https://lis.virginia.gov`, with the `WebAPIKey` header). They
aren't documented; they're what LIS's own website calls. Tested against the 2026 session
(`sessions.lis_api_id` 59).

| What | Endpoint | House | Senate |
|---|---|---|---|
| Committees | `/Committee/api/GetCommitteeListAsync?sessionID=&chamberCode=` | ✅ | ✅ |
| A committee's dockets | `/Calendar/api/GetDocketListAsync?sessionID=&chamberCode=&committeeID=` | ❌ 204, none | ✅ |
| A docket's bills | `/Calendar/api/GetDocketsByIdAsync?docketID=` | — | ✅ |
| Floor calendars | `/Calendar/api/GetCalendarListAsync?sessionID=&chamberCode=` | ✅ | ✅ |
| A calendar's bills | `/Calendar/api/GetCalendarsByIdAsync?calendarID=` | ✅ | ✅ |
| Meetings | `/Schedule/api/GetScheduleListAsync` (already used by `RsMachine\Meetings`) | ✅ | ✅ |

- `committeeID` is LIS's internal ID (e.g. 22), not its committee number ("S01").
- A docket gives its date and time (`DocketDate`), and its bills under
  `DocketCategories[].DocketItems[]`, each with `LegislationID` (our `bills.lis_id`) and
  `LegislationNumber` ("HB70").
- A calendar's bills are under `CalendarCategories[]`, each with `LegislationID` and
  `LegislationNumber`. Calendars are big: the House's of March 12, 2026 listed 335 bills.
- **The House publishes no committee dockets through LIS**, neither in the API nor in
  `DOCKET.CSV`: in 2026, `dockets` held 2,514 entries over 39 days, all Senate. Getting them would
  mean scraping the House's website, which this plan doesn't do.

In 2026, the Senate's dockets averaged 64 bills a day, at most 142.

## The plan

### 1. Translate statuses as soon as history is stored

When a history.php run stores new entries for a bill, translate that bill's status right away,
and clear its cache (`BillCache`), rather than waiting for cleanup.

- `StatusTranslation::apply()` works on a whole session; give it an optional list of bill IDs to
  limit it to. cleanup.php keeps translating the whole session hourly, which catches anything
  missed.
- The outcome flag (`bills.outcome`) and the "introduced" default that cleanup.php sets after
  translating should be applied to those bills too, or the status and outcome can disagree for up
  to an hour. Simplest is to move those queries into `StatusTranslation` so both use them.

This alone brings a new status to the website within 10 minutes of LIS.

### 2. Refetch today's bills more often

Each history.php run also refetches the bills being acted on today, if their history is older
than a set age, ahead of the daily refreshes:

| Bills | Source | Refetch when older than |
|---|---|---|
| On a Senate committee's docket today | `dockets` (already stored daily from `DOCKET.CSV`) | 20 minutes |
| In a House committee that meets today | `meetings` today, joined to bills whose `last_committee_id` is that committee | 20 minutes |
| On either chamber's floor calendar today | New: stored from the API (see below) | 30 minutes |

- The rule goes in `HistoryRefresh` (with tests): given the bills acted on today, when each was
  last fetched, and the time, which are due. They share `bill-history-fetched.json` with the daily
  refreshes, so a bill fetched for any reason isn't fetched again too soon.
- The House approximation is broader than a docket (a committee's bills, not just those it takes
  up), but needs no scraping. It can be dropped if the House's dockets become available.
- Optionally, use the dockets' and meetings' times to refetch only from the meeting's start until
  a few hours after, rather than all day. Not needed at first.

**Cost.** At about 0.2 seconds per bill, a busy day's committee bills (around 150) add about 30
seconds to a run, and a 335-bill floor calendar about 70 seconds every third run, well within
history's 540-second timeout. That's up to about 1,100 extra API calls an hour on the busiest days,
and none out of session. The daily refresh's 40 per run stays as it is.

### 3. Store floor calendars

A new task (or an addition to [cron/dockets.php](cron/dockets.php)) that fetches today's floor
calendars from the API for both chambers, a few times a morning (the chambers convene around
noon), and stores their bills.

- Store them in `dockets` with no committee, or in a new table. A new table is cleaner, and would
  let the website show "on the floor today", but the schema is the website's, so it would be a
  change to richmondsunlight.com's `deploy/mysql/structure.sql` first.
- Senate committee dockets could also move from `DOCKET.CSV` to the API, which gives meeting
  times, but that isn't needed for this plan.

## Order of work

1. Translating statuses right away (1). Small, and the biggest gain for the least risk. **Done, December 11, 2026.**
2. Refetching today's Senate docket bills (part of 2), using data we already have. **Done, December 11, 2026.**
3. The House approximation (rest of 2). **Done, December 11, 2026.**
4. Floor calendars (3), including the schema change in richmondsunlight.com. **Done in code, December 11, 2026**: needs `deploy/migrate-calendars.sql` run in production.

Each step is useful on its own, and can be deployed and watched in the logs (history.php's
summary line) before the next.

## Open questions

- Whether LIS's API has rate limits that 1,000 extra calls an hour would approach. The scraping
  limit (15 requests per 30 seconds) doesn't apply to the API, and history.php's daily refreshes
  already make about 240 calls an hour without trouble.
- Whether to scrape the House's committee dockets from its website, to replace the approximation.
  **Done, December 12, 2026**: `cron/tasks/house_dockets.php` stores them in `dockets`, from the
  agendas that LIS's schedule links to, and history.php refetches the bills on them instead.
- Whether the website should show today's floor calendar, which would decide where to store it.
