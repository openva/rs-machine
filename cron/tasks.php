<?php

/**
 * TASK MANIFEST
 *
 * The single source of truth for what update tasks exist, when they run, and how long they may
 * take. This replaces two overlapping sources that had to be kept in sync by hand:
 *
 *   1. The chain of `if ($type == 'all' || $type == 'foo')` statements in update.php, which
 *      decided what an "all" run covered.
 *   2. The individual `update.php <type>` lines in deploy/crontab.txt, which decided what ran
 *      on its own schedule.
 *
 * Because nothing enforced agreement between the two, seven types ended up both inside "all"
 * and separately scheduled: summaries, full_text, code_sections, download_pdfs, dockets,
 * meetings and fiscal_impact. Those are now marked `in_all => false` — they have their own
 * schedule, so "all" no longer duplicates them.
 *
 * KEYS
 *
 *   file      Task file in cron/, relative to this directory. Defaults to "<name>.php".
 *   schedule  Cron expression for when this task runs on its own, or null for "only via all".
 *             Parsed by dragonmantank/cron-expression, so the same syntax a crontab accepts.
 *   in_all    Whether a bare `run.php all` includes this task.
 *   timeout   Ceiling in seconds. Scheduled runs (and each task of the "all" pass) run under
 *             coreutils' timeout, which enforces it as wall-clock time (see
 *             TaskRunner::timeLimitedCommand()). The runner also passes it to set_time_limit(),
 *             which counts only time PHP spends running, not time waiting on the network or the
 *             database, so a task run by hand has no wall-clock limit. Must fit inside the
 *             task's own interval (TaskManifestTest).
 *   prefetch  CSV files to download from LIS before the task runs, as
 *             [remote LIS filename => local filename in cron/].
 *   comment   Why this task is scheduled the way it is. Kept here so the reasoning travels
 *             with the schedule instead of living in crontab comments.
 *   per_session  Whether the task can be run against a session other than the current one, with
 *             `run.php --session=<sessions.id>`. Only tasks that work on one session's bills are.
 *   state     Files in cron/ that the task keeps between runs (besides its prefetched CSVs).
 *             A --session run puts them back as they were afterwards, so that the current
 *             session's next run doesn't pick up the other session's data.
 *
 * INVARIANT: no task may have both a non-null `schedule` and `in_all => true`. That is the
 * duplication this manifest exists to prevent, and TaskManifestTest asserts it.
 *
 * THE "ALL" PASS
 *
 * Tasks with `in_all => true` have no schedule of their own; they run together as one pass, on the
 * schedule given by the `@all` key below. Keeping that schedule here rather than in the crontab is
 * what lets deploy/crontab.txt collapse to a single heartbeat line — `run.php --due` consults this
 * file for everything, including when the "all" pass is due.
 */

return [

    /*
     * When the combined "all" pass runs. Hourly at :01 during the hours LIS publishes, matching
     * the schedule the bare `update.php` invocation used. The leading @ marks this as
     * configuration rather than a task; run.php reads it separately.
     */
    '@all' => '1 6-23 * * *',


    /*
     * ---- Bill data -------------------------------------------------------------------------
     */

    'bills' => [
        'schedule' => null,
        'in_all'   => true,
        'timeout'  => 600,
        'per_session' => true,
        'prefetch' => [
            'BILLS.CSV'   => 'bills.csv',
            'Sponsors.csv' => 'sponsors.csv',
        ],
        'comment'  => 'LIS publishes at 6:51 AM; the hourly "all" run picks it up. bills.php '
                    . 'refuses to reparse a CSV younger than 50 minutes, so running it more '
                    . 'often than hourly accomplishes nothing.',
    ],

    'history' => [
        'schedule' => '3,13,23,33,43,53 6-23 * * *',
        'in_all'   => false,
        'timeout'  => 540,
        'per_session' => true,
        'state'    => ['bill-statuses.json', 'bill-history-fetched.json'],
        'comment'  => 'Every 10 minutes during session hours. The timeout is deliberately under '
                    . 'the 10-minute interval: update.php used a single global 1200s ceiling, so '
                    . 'a long run would silently eat the next two ticks. Fails fast instead.',
    ],

    'summaries' => [
        'schedule' => '2 6-23 * * *',
        'in_all'   => false,
        'timeout'  => 300,
        'per_session' => true,
        'prefetch' => ['Summaries.csv' => 'summaries.csv'],
        'comment'  => 'Was both in "all" and scheduled here. Now scheduled only.',
    ],

    'full_text' => [
        'schedule' => '11,31,51 6-23 * * *',
        'in_all'   => false,
        'timeout'  => 600,
        'per_session' => true,
        'comment'  => 'Was both in "all" and scheduled here. Now scheduled only. Scrapes LIS '
                    . 'HTML, so subject to the 15-request/30-second rate limit.',
    ],

    'code_sections' => [
        'schedule' => '5,15,25,35,45,55 * * 1-3,10-12 *',
        'in_all'   => false,
        'timeout'  => 480,
        'per_session' => true,
        'state'    => ['code-sections-parsed.json'],
        'comment'  => 'Was both in "all" and scheduled here. Now scheduled only. Session months '
                    . 'only (Jan-Mar, Oct-Dec).',
    ],

    'code_placement' => [
        'schedule' => '40 4 * * *',
        'in_all'   => false,
        'timeout'  => 600,
        'per_session' => true,
        'comment'  => 'Nightly, after code_structure (4:20 on the 5th) reloads the Code. Places the '
                    . 'sections that code_sections couldn\'t, or whose place has changed.',
    ],

    'related_bills' => [
        'schedule' => '55 4 * * *',
        'in_all'   => false,
        'timeout'  => 600,
        'per_session' => true,
        'comment'  => 'Nightly, after code_placement (4:40), so that it sees where new sections are. '
                    . 'Takes about 10 seconds for a session.',
    ],

    'similar_bills' => [
        'schedule' => '5 5 * * *',
        'in_all'   => false,
        'timeout'  => 600,
        'per_session' => true,
        'comment'  => 'Nightly, after related_bills (4:55). Compares the session\'s bills with every '
                    . 'earlier year\'s, which takes about 10 seconds, plus reading them.',
    ],

    'copatrons' => [
        'schedule' => null,
        'in_all'   => true,
        'timeout'  => 300,
        'per_session' => true,
    ],

    /*
     * ---- Legislative activity --------------------------------------------------------------
     */

    'vote' => [
        'schedule' => '4 10,13,16,18,21 * * *',
        'in_all'   => false,
        'timeout'  => 600,
        'per_session' => true,
        'state'    => ['votes.json'],
        'comment'  => 'Five times daily, after each likely floor session. The 6:04 run, after the '
                    . 'day\'s meetings have ended, records the afternoon\'s roll calls before '
                    . 'day_highlights\' 7:17 run, which scores how they divided the parties, for the '
                    . 'daily email at 7:30.',
    ],

    'dockets' => [
        'schedule' => '9 6-15 * * *',
        'in_all'   => false,
        'timeout'  => 300,
        'prefetch' => ['DOCKET.CSV' => 'docket.csv'],
        'comment'  => 'Was both in "all" and scheduled here. Now scheduled only.',
    ],

    'floor_calendars' => [
        'schedule' => '17 7-13,19 * * *',
        'in_all'   => false,
        'timeout'  => 300,
        'comment'  => 'Each chamber\'s floor calendars, today\'s and upcoming (see '
                    . 'cron/tasks/floor_calendars.php), whose bills history refetches. Hourly in the '
                    . 'morning, as LIS publishes them before the chambers convene around noon, and once '
                    . 'in the evening, for the next day\'s. It skips itself outside the legislative '
                    . 'season.',
    ],

    'house_dockets' => [
        'schedule' => '39 6-15,19 * * *',
        'in_all'   => false,
        'timeout'  => 900,
        'comment'  => 'The House\'s committees\' dockets, read from the agendas on its website that '
                    . 'LIS\'s schedule links to (see cron/tasks/house_dockets.php), since LIS publishes '
                    . 'only the Senate\'s. Hourly through the committees\' day, and once in the '
                    . 'evening, for the next morning\'s. About 70 pages a run at most, a second apart. '
                    . 'It skips itself outside the legislative season.',
    ],

    'meetings' => [
        'schedule' => '3,33 6-23 * * *',
        'in_all'   => false,
        'timeout'  => 300,
        'comment'  => 'Was both in "all" and scheduled here. Now scheduled only.',
    ],

    'minutes' => [
        'schedule' => '4 16,20 * * *',
        'in_all'   => false,
        'timeout'  => 600,
        'comment'  => 'After each chamber posts floor minutes.',
    ],

    /*
     * ---- Legislators -----------------------------------------------------------------------
     */

    'legislators' => [
        'schedule' => '41 12 * * *',
        'in_all'   => false,
        'timeout'  => 900,
        'comment'  => 'Checks for missing/excess legislators. Deliberately not in "all" — it '
                    . 'deactivates records, so it should run on a predictable daily cadence.',
    ],

    'committees' => [
        'schedule' => '1 13 * * *',
        'in_all'   => false,
        'timeout'  => 300,
        'comment'  => 'Makes the committees and subcommittees match LIS\'s list (see '
                    . 'cron/tasks/committees.php), before committee_members fetches their members. '
                    . 'Daily, so that subcommittees are added as they\'re formed at the start of a '
                    . 'session; it skips itself outside the legislative season. Until December '
                    . '2026, it was only ever run by hand (as utilities/committees.php, which still '
                    . 'works at any time of year).',
    ],

    'committee_members' => [
        'schedule' => '11 13 * * *',
        'in_all'   => false,
        'timeout'  => 600,
        'comment'  => 'After legislators, so that new legislators have terms to be matched to. '
                    . 'Ends the memberships of anybody LIS no longer lists, including legislators '
                    . 'who have left office, so memberships needn\'t be ended by hand before a '
                    . 'session (which would only have it reopen them all as new rows). Until '
                    . 'November 2026, it was only ever run by hand.',
    ],

    'partisanship' => [
        'schedule' => null,
        'in_all'   => true,
        'timeout'  => 300,
    ],

    /*
     * ---- Fiscal ----------------------------------------------------------------------------
     */

    'fiscal_impact' => [
        'schedule' => '53 11,13,15,17,19,21 * * *',
        'in_all'   => false,
        'timeout'  => 300,
        'per_session' => true,
        'prefetch' => ['FiscalImpactStatements.csv' => 'FiscalImpactStatements.csv'],
        'comment'  => 'Was both in "all" and scheduled here. Now scheduled only.',
    ],

    'summarize_fis' => [
        'schedule' => null,
        'in_all'   => true,
        'timeout'  => 900,
        'per_session' => true,
        'comment'  => 'Calls OpenAI; the generous timeout absorbs API latency.',
    ],

    /*
     * ---- Analysis and categorisation -------------------------------------------------------
     */

    'bills_status_narratives' => [
        'schedule' => null,
        'in_all'   => true,
        'timeout'  => 900,
        'comment'  => 'Calls OpenAI.',
    ],

    'tags' => [
        'schedule' => null,
        'in_all'   => true,
        'timeout'  => 300,
        'per_session' => true,
    ],

    'photosynthesis' => [
        'schedule' => null,
        'in_all'   => true,
        'timeout'  => 300,
        'comment'  => 'Smart portfolio repopulation. The only task whose body lived inline in '
                    . 'update.php rather than in its own file; see cron/tasks/photosynthesis.php.',
    ],

    'portfolio_email' => [
        'schedule' => '30 19 * * *',
        'in_all'   => false,
        'timeout'  => 900,
        'comment'  => 'Emails Photosynthesis users what happened to their bills since their last '
                    . 'message (see cron/tasks/portfolio_email.php). Each evening, by when history has '
                    . 'recorded nearly all of the day\'s actions (98% of 2026\'s same-day entries were '
                    . 'in by 7:30), and after the 7:01 "all" pass has refilled smart portfolios; what '
                    . 'comes later goes in the next evening\'s. It skips itself outside the legislative '
                    . 'season. PORTFOLIO_EMAIL decides whether it sends, or only logs what it would send.',
    ],

    'daily_email' => [
        'schedule' => '30 19 * * *',
        'in_all'   => false,
        'timeout'  => 900,
        'comment'  => 'Emails what the General Assembly did today (its day page: the brief and the '
                    . 'highlights) to everybody who has signed up for it and confirmed their address '
                    . '(see cron/tasks/daily_email.php), with the portfolio email. After day_highlights\' '
                    . '7:17 run and day_briefs\' 7:24 run have done today. It skips itself outside the '
                    . 'legislative season, and on days when nothing happened. DAILY_EMAIL decides whether '
                    . 'it sends, or only logs what it would send.',
    ],

    'day_post' => [
        'schedule' => '31 19 * * *',
        'in_all'   => false,
        'timeout'  => 600,
        'comment'  => 'Posts to Bluesky a sentence or two about what the General Assembly did today, '
                    . 'written by OpenAI (or, if that fails its checks, made from the day\'s summary), '
                    . 'with a link to its day page (see cron/tasks/day_post.php). After day_highlights\' '
                    . '7:17 run, since it\'s written from the day\'s highlights. It skips itself outside '
                    . 'the legislative season, on days when nothing happened, and on days already '
                    . 'posted. BLUESKY_POST decides whether it posts, or only records what it would post.',
    ],

    'bill_posts' => [
        'schedule' => '0,30 12,15,18 * * *',
        'in_all'   => false,
        'timeout'  => 600,
        'comment'  => 'Posts to Bluesky about the bills that the General Assembly did the most '
                    . 'important things with since its last run, at most two a run and three a day, '
                    . 'tagging their patrons (see cron/tasks/bill_posts.php). It runs at '
                    . 'BillPosts::RUN_TIMES (12:30, 3:30, and 6:00), and so is scheduled at the hours and '
                    . 'half hours around them, doing nothing at the others. It runs all year, for the '
                    . 'governor\'s actions into May and for special sessions, doing nothing when nothing '
                    . 'has happened. BLUESKY_POST decides whether it posts, or only records what it '
                    . 'would post.',
    ],

    /*
     * ---- Maintenance -----------------------------------------------------------------------
     */

    'cleanup' => [
        'schedule' => null,
        'in_all'   => true,
        'timeout'  => 900,
        'per_session' => true,
        'comment'  => 'The largest task file (838 lines) and the slowest; hence the wide ceiling.',
    ],

    'articles' => [
        'schedule' => null,
        'in_all'   => true,
        'timeout'  => 300,
    ],

    'day_highlights' => [
        'schedule' => '17 3,6-23 * * *',
        'in_all'   => false,
        'timeout'  => 900,
        'comment'  => 'Scores the bills acted on each day, and chooses its highlights, for the day '
                    . 'pages (/day/). Hourly, it scores today and yesterday, as votes, video, news, '
                    . 'and comments arrive; at 3 a.m., the past two weeks. After the hourly "all" '
                    . 'pass, so that it sees that pass\'s votes and news.',
    ],

    'day_briefs' => [
        'schedule' => '24 3,6,19 * * *',
        'in_all'   => false,
        'timeout'  => 900,
        'comment'  => 'Writes the past three days\' briefs, with OpenAI, for the day pages (/day/) and '
                    . 'their RSS feed, which publishes each day at 7 a.m., and in the evening, today\'s '
                    . 'too, for the daily email at 7:30. After day_highlights\' 3:17, 6:17, and 7:17 '
                    . 'runs, since a brief is written from the day\'s highlights. A day\'s brief is '
                    . 'written again only if its highlights or news change.',
    ],

    'cache' => [
        'schedule' => null,
        'in_all'   => true,
        'timeout'  => 300,
    ],

    'checks' => [
        'schedule' => null,
        'in_all'   => true,
        'timeout'  => 300,
        'comment'  => 'Data integrity checks. Reports problems; does not mutate.',
    ],

    'data_checks' => [
        'schedule' => '30 5 * * *',
        'in_all'   => false,
        'timeout'  => 600,
        'state'    => ['data-checks.json'],
        'comment'  => 'Looks for data that can\'t be right (see RsMachine\\DataChecks), and logs what\'s '
                    . 'changed since the day before. Reports problems; does not mutate. Before the day\'s '
                    . 'first "all" pass, after the night\'s tasks. Takes about 20 seconds.',
    ],

    'download_pdfs' => [
        'schedule' => '41 2,16 * * *',
        'in_all'   => false,
        'timeout'  => 900,
        'per_session' => true,
        'state'    => ['bill-pdf-retry.json'],
        'comment'  => 'Was both in "all" and scheduled here. Now scheduled only. Up to 100 PDFs a run.',
    ],

    'export' => [
        'schedule'       => '30 2 * * *',
        'in_all'         => false,
        // The bills JSONL export fetches each of the year's bills from the API, pausing 0.2s
        // between them: about 3,600 bills in 2026, which took over 20 minutes.
        'timeout'        => 3600,
        'needs_database' => false,
        'comment'        => 'Nightly flat-file export, and the one task that tolerates a dead '
                          . 'database connection: it writes flat files from data fetched over '
                          . 'HTTP, so it can produce partial output regardless. update.php '
                          . 'hardcoded this exception; it is now declared here.',
    ],

    'archive_websites' => [
        'schedule' => '7,22,37,52 * * * *',
        'in_all'   => false,
        'timeout'  => 300,
        'comment'  => 'Submits at most one legislator\'s website to the Wayback Machine per run, '
                    . 'to spare it; each site is due monthly, or weekly in election season. '
                    . 'Unrelated to LIS, so it runs around the clock.',
    ],

    'check_websites' => [
        'schedule' => '45 4 1 * *',
        'in_all'   => false,
        // About 110 sites, a second apart, each taking under a second (December 2026): about 3
        // minutes. Then up to 25 ended terms' Wayback Machine lookups, its requests 5 seconds apart:
        // about 10 minutes.
        'timeout'  => 1800,
        'comment'  => 'Reports current legislators\' websites that are gone for good (see RsMachine\\DeadWebsites), '
                    . 'and points ended terms\' websites at the Wayback Machine (see RsMachine\\FormerWebsites), '
                    . 'monthly, on the 1st. Keeps no state, so a gone site is reported each month until '
                    . 'it\'s removed.',
    ],

    'code_structure' => [
        'schedule' => '20 4 5 * *',
        'in_all'   => false,
        'timeout'  => 900,
        'comment'  => 'Loads the Code of Virginia\'s structure and citations from vacode.org\'s bulk '
                    . 'download (about 116 MB). Monthly, on the 5th: vacode.org updates on the 2nd. '
                    . 'Replaces the tables only when the download has changed.',
    ],

    'sessions' => [
        'schedule' => '50 5 * * *',
        'in_all'   => false,
        'timeout'  => 120,
        'comment'  => 'Adds new sessions from LIS, and publishes downloads/sessions.json, which '
                    . 'richmondsunlight.com\'s session-update workflow reads. Daily, before the '
                    . 'day\'s first S3 sync (at :05).',
    ],

    'log_prune' => [
        'schedule' => null,
        'in_all'   => true,
        'timeout'  => 120,
        'comment'  => 'Runs last in an "all" pass so it prunes that run\'s own debug output.',
    ],

    'log_rotate' => [
        'schedule'       => '45 5 * * *',
        'in_all'         => false,
        // The first run compresses the whole log that built up before this task existed.
        'timeout'        => 1800,
        'needs_database' => false,
        'comment'        => 'Archives logs/site.log daily, compressed, keeping 30 days, before the '
                          . 'day\'s first "all" pass.',
    ],
];
