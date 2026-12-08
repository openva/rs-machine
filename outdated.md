# What's outdated in rs-machine

A review, as of December 7, 2026, of what in this repository, its dependencies, its build and its
server is old, unmaintained, deprecated or dead, and what to do about each. Findings were checked
against the code, `composer outdated` and `composer audit`, production's database (MariaDB
11.4.10), and the RS Machine server (Ubuntu 24.04.5, PHP 8.4.28, read-only).

It's in four parts: what's broken or insecure now, what can be removed outright, what should be
modernized, and what's fine.

---

## 1. Broken or insecure now

### PHPMailer 6.12.0 has eight security advisories
`composer audit` reports eight advisories against `phpmailer/phpmailer` (header injection via the
DKIM, Priority and type properties, address injection with SMTPUTF8, a ReDoS in `html2text()`, and
others), all fixed in 7.4.0. It isn't idle: the portfolio email (`cron/tasks/portfolio_email.php`)
sends through the website's `class.PhpMailerMailer.php`, which loads PHPMailer from this
repository's `includes/vendor/`.

Two constraints block the upgrade: `"phpmailer/phpmailer": "~6.1"` here and `"^6.5"` in
rs-video-processor's `composer.json`. Raise both to `^7.4`, and test the portfolio email against
7.x's API changes, on the website too, since it runs the same class.

### The deploy's package install fails on every deploy
In [deploy/predeploy.sh](deploy/predeploy.sh):

```bash
sudo apt-get install -y composer zip ruby awscli npm expect poppler-utils mariadb-client
```

Ubuntu 24.04 has no `awscli` package (`apt-cache policy awscli`: no candidate), so apt refuses the
whole command and installs none of the listed packages. The script has no `set -e`, so the deploy
continues anyway. Everything on the list is already on the server from earlier, so nothing has
broken yet, but a rebuilt server would lack `poppler-utils` (`pdftotext`, which
`summarize_fis.php` needs), `zip` and `mariadb-client`. The AWS CLI on the server is v2.32,
installed by hand. Fix: drop `awscli` from the list and install AWS CLI v2 from AWS's installer. Also
drop `ruby`, `expect` and `npm` (see 2.6).

### The crontab runs two scripts that don't exist
[deploy/crontab.txt](deploy/crontab.txt) runs `cron/poll_senate_video.php` and
`cron/poll_house_video.php` at :44, hours 12–20. Neither file is in the repository or on the server,
so each fails 9 times a day, with no output anywhere. `cron/start_video_processor.php` and
rs-video-processor now find new video. Remove both lines (and their mentions in AGENTS.md).

### The mysqli path sets the connection to `utf8` (utf8mb3)
`cron/cleanup.php:34` reconnects with `SET NAMES "utf8"`, as does the website's
`Database::connect_mysqli()` (`includes/class.Database.php:88`), which `$GLOBALS['db']` comes from.
In MariaDB, `utf8` means `utf8mb3`, which can't carry 4-byte characters (emoji, some CJK), while the
PDO connection uses `utf8mb4`. Anything written through mysqli, which includes most of the legacy
tasks (bills, full_text, summarize_fis, cleanup), is subject to that. Change both to
`utf8mb4` (the website's in richmondsunlight.com).

---

## 2. Remove entirely

### 2.1 Scripts nothing runs

| File | Why it can go |
|---|---|
| [cron/search_index.php](cron/search_index.php) | Writes Elasticsearch bulk-index files. Not in `cron/tasks.php` or the crontab, last changed in January 2024 (a lint pass), and the website searches with Sphinx, not Elasticsearch. Its `_type` field was removed in Elasticsearch 8. |
| [cron/mirror_to_s3.sh](cron/mirror_to_s3.sh) and its crontab line | Copies `/vol/www/richmondsunlight.com/html/mirror/`, a path on the old web server that doesn't exist on rs-machine, so it does nothing each Sunday. Also drop the commented-out `mirror.php` line (that file is gone). |
| [deploy/log_deployment.php](deploy/log_deployment.php) | Called by nothing; `postdeploy.sh` writes `deploy.log` itself. Delete it, or call it from `postdeploy.sh` if a deploy should be in the `logs` table. |
| [cron/update.php](cron/update.php) | Superseded by `run.php`, and nothing schedules it. Two tests still go through it: [deploy/tests/test_crossover_date.php](deploy/tests/test_crossover_date.php) and [deploy/tests/BillsJsonlExportTest.php](deploy/tests/BillsJsonlExportTest.php). Point them at `run.php` first. The `@usage Must be invoked from within update.php` notes in `checks.php` and `cache.php` go with it. |

[cron/committees.php](cron/committees.php) is a judgment call: it's neither in `tasks.php` nor the
crontab, yet it was edited on November 28, 2026. If it's meant to be run by hand, move it to
`utilities/`; if it should run on a schedule, add it to `tasks.php`; otherwise delete it.

### 2.2 Web-era utilities

These were written to run as pages on the old combined web server. rs-machine serves nothing over
HTTP, so their HTML output, `$_GET` parameters and meta refreshes don't work.

| File | Problem |
|---|---|
| [utilities/reimport_bill_text.php](utilities/reimport_bill_text.php) | Broken: it `die()`s on the first row, includes `includes/htmlpurifier/HTMLPurifier.auto.php` (which doesn't exist), and puts `$_GET['id']` straight into SQL. [utilities/repair_bill_text.php](utilities/repair_bill_text.php) supersedes it. |
| [utilities/resolve_zips.php](utilities/resolve_zips.php), [utilities/resolve_districts.php](utilities/resolve_districts.php) | Meta-refreshing HTML pages that geocode *users*, which is the website's concern, not this repository's. `resolve_districts` relies on the website's `Location` class and Open States. If anything still needs doing for users' ZIPs, it belongs on the website. |
| [utilities/resolve_chyrons.php](utilities/resolve_chyrons.php) | Matches video chyrons (`video_index`) to bills and legislators, the job rs-video-processor now does. Confirm that the processor covers it, then delete. |
| [utilities/next_meeting.php](utilities/next_meeting.php) | Says how long until a chamber convenes, apparently for old video-recording scripts. Nothing calls it, and its relative `include`s only work from inside `utilities/`. |
| [utilities/external_legislation.sh](utilities/external_legislation.sh) | Hard-coded to `/vol/www/.../bills/2016/pdf/` on the old web server, and uses `recode`, which isn't installed. |
| [utilities/.htaccess](utilities/.htaccess) | Apache 2.2 syntax (`order deny,allow`), a password file on the old web server, and a hard-coded IP. No web server serves this directory. |

### 2.3 Unused files at the top level

- **[php.ini](php.ini)**: referenced by nothing (not copied into the Docker image or onto the
  server), and its settings (`session.cookie_httponly`, `error_reporting = 7`) are for a website.
- **[sonar-project.properties](sonar-project.properties)**: no workflow runs Sonar, and its
  exclusion `htdocs/includes/**` names a path this repository doesn't have. Delete it, unless
  SonarCloud's automatic analysis is turned on for the repository (in which case fix the
  exclusion to `includes/**`).
- **[.pre-commit-config.yaml](.pre-commit-config.yaml)**: can't run. It's in pre-commit's pre-1.0
  format (a top-level list, `sha:` rather than `rev:`), uses the `git://` protocol, which GitHub
  turned off in 2022, and pins hooks v1.2.0, from 2018. Delete it, or rewrite it for current
  pre-commit if anyone uses it.

### 2.4 Unused Composer packages

- **`sunra/php-simple-html-dom-parser` 1.5.2**: last released in 2016, and abandoned. Nothing here,
  in `includes/`, or in rs-video-processor uses it (`composer why` names only this repository's
  `composer.json`). Remove it.
- **`phpcompatibility/php-compatibility` 9.3.5**: from 2019, so it knows PHP only up to 7.4, and
  no ruleset or script uses it. Remove it. (If PHP-version checks are wanted, PHPCompatibility 10
  supports 8.x.)
- **The `romainneutron/sphinx-search-api-php-client` package stanza** in `composer.json`'s
  `repositories` exists only because rs-video-processor requires that package. Sphinx is the
  website's search engine; the video processor shouldn't need its client. Drop it from the
  processor, then the stanza here.

### 2.5 Leftovers on the server

- **PHP 8.3**: `php8.3-*` packages are still installed beside 8.4. Composer from Ubuntu's apt (2.7.1,
  from early 2024) is one thing that keeps them there, since it depends on `php-cli`. Install
  Composer from getcomposer.org instead, then `apt-get purge 'php8.3-*'`.
- **CSVs no task reads**: `cron/history.csv`, `members.csv`, `committees.csv` and
  `committee_members.csv`. Only `update.php` refers to any of them.

### 2.6 Node.js, Ruby and expect on the server

- **Node.js 18** (end-of-life April 2025) and **npm** are on the server for one thing: the hourly
  `csvtojson` crontab line that writes `downloads/bills.json` from `BILLS.CSV`. That CSV replaces
  every non-ASCII character with `?` (see AGENTS.md), so `bills.json` publishes damaged titles that
  the database has repaired. Either generate it from the database in `cron/export.php`, or drop
  it if no one downloads it (S3's access logs would tell). Then remove Node.js and `csvtojson`.
- **Ruby** and **expect**: nothing uses them. Remove them from `predeploy.sh` and the server.

### 2.7 Stale configuration

- **[.github/dependabot.yml](.github/dependabot.yml)**: about 60 lines of ignored versions of
  `aws/aws-sdk-php` 3.172–3.178 and PHPMailer 6.3.0, from 2021. Delete them. While there, add the
  `github-actions` ecosystem, so that action versions get bumped too.
- **The build job's apt line** in `deploy.yml` installs `awscli php-cli php-curl php-memcached
  php-mysql yarn`. `setup-php` already provides PHP 8.4 (so this adds Ubuntu 22.04's PHP 8.1
  alongside), the runner image already has AWS CLI v2, and nothing uses `yarn`. Delete the step, and
  the repeated `sudo apt-get update -qq`.

---

## 3. Modernize

### 3.1 Local and CI database: MariaDB 10.5 vs. production's 11.4
[deploy/MySQL.Dockerfile](deploy/MySQL.Dockerfile) uses `mariadb:10.5`, which reached end of life
in June 2025, while production runs 11.4.10. Tests run against a server two major versions older
than production's. Switch to `mariadb:11.4`. Doing so needs:

- A new healthcheck in `docker-compose.yml`: 11.x images don't include `mysqladmin`. Use
  `healthcheck.sh --connect --innodb_initialized`.
- `MARIADB_*` environment variables, in `ENV key=value` form (`ENV key value` is deprecated).
- Removing `RUN apt-get update && rm -rf /var/lib/apt/lists/`, which does nothing.

The server's client is MariaDB 10.11's, also older than the server it talks to. `db_backup.sh`,
`sync_staging_db.sh` and `export_test_data.sh` call `mysqldump`, which MariaDB 11 deprecates in
favor of `mariadb-dump`. Install the 11.4 client from MariaDB's repository and use the `mariadb-*`
names.

### 3.2 rs-video-processor is unpinned
`"openva/rs-video-processor": "dev-main"`, fetched over SSH, means every `composer update` takes
whatever is on its main branch (the lock is now behind: 2ac6e3f against a176a0a). Tag releases and
require a version. Its `composer.json` also autoloads `includes/functions.inc.php`, the website's
file, which is why [deploy/fix_video_processor_autoload.php](deploy/fix_video_processor_autoload.php)
must plant a stub inside `vendor/` after every install. Making the processor stop autoloading the
website's functions would retire that shim. (Its dependencies also pin PHPMailer to 6.x and pull in
the Sphinx client; see above.)

### 3.3 Composer's PHP constraint
`"php": ">=8.3"`, but everything runs 8.4, and the lock already needs 8.4. Change it to `"~8.4.0"`,
and add `"config": {"platform": {"php": "8.4.28"}}`, so that `composer update` on a machine with a
newer PHP can't lock dependencies that need 8.5 or later.

### 3.4 Other dependencies
From `composer outdated --direct`:

| Package | Installed | Latest | Note |
|---|---|---|---|
| phpmailer/phpmailer | 6.12.0 | 7.5.0 | See part 1 |
| squizlabs/php_codesniffer | 3.13.6 | 4.0.4 | No ruleset uses it either; add a `phpcs.xml` (PSR-12, for `src/`) or remove it |
| aws/aws-sdk-php | 3.407.2 | 3.412.1 | Routine |
| phpunit/phpunit | 13.4.8 | 13.5.1 | Routine |

`start_video_processor.php` uses Guzzle directly, but only gets it through the AWS SDK. Require
`guzzlehttp/guzzle` explicitly.

### 3.5 Rector isn't installed, and its config is for Rector 0.x
[rector.php](rector.php) imports `Rector\Core\ValueObject\PhpVersion`, which Rector 1.0 removed in
February 2024, targets PHP 8.3, and covers only `cron/` and `deploy/`, not `src/` or `utilities/`.
`rector/rector` isn't in `require-dev`, so the command in AGENTS.md doesn't work. Either add
`rector/rector:^2` and rewrite the config (`RectorConfig::configure()->withPaths(...)
->withPhpSets(php84: true)`), or delete the file and the instructions.

### 3.6 GitHub Actions
- **`runs-on: ubuntu-22.04`** in `deploy.yml`, the oldest Ubuntu image GitHub offers, which it will
  retire as Ubuntu 22.04's standard support ends in 2027. Production is 24.04, and `tests.yml`
  uses `ubuntu-latest`. Move to `ubuntu-24.04`.
- **A wrong comment**: `deploy.yml` says "production runs 8.5". It runs 8.4.28.
- **Inconsistent pinning**: `local-tests.yml` pins `aws-actions/configure-aws-credentials` to a
  commit SHA (v6.3.0); `deploy.yml` uses `@v5`. Pick one practice (SHAs, with Dependabot keeping
  them current) and use the same version in both.
- **Long-lived AWS keys**: both workflows use `AWS_ACCESS_KEY`/`AWS_SECRET_KEY` secrets. GitHub's
  OIDC provider and an IAM role (`role-to-assume`) would replace them with short-lived
  credentials. The same keys are written into `settings.inc.php` for the server, which could use
  its EC2 instance role instead.

### 3.7 S3 uploads: public ACLs and Reduced Redundancy
The hourly sync uses `--grants read=uri=http://acs.amazonaws.com/groups/global/AllUsers
--storage-class REDUCED_REDUNDANCY`, and `cron/download_pdfs.php` sets `'ACL' => 'public-read'`.

- AWS has recommended against Reduced Redundancy Storage for years; it's now priced higher than
  Standard in most regions, for less durability. Drop the flag.
- Since April 2023, new buckets disable ACLs by default. Granting public read in a bucket policy, and
  setting Object Ownership to "bucket owner enforced," would let the uploads drop their ACLs, and
  keep them from failing if the bucket's setting ever changes.

### 3.8 Legacy PHP in the tasks
Not deprecated as such, but older than what the rest of the codebase does:

- **mysqli and concatenated SQL.** About 20 files (`bills`, `cleanup`, `export`, `full_text`,
  `copatrons`, `cache`, `summaries`, `summarize_fis`, `minutes`, `dockets`, `checks`,
  `bills_status_narratives`, and utilities) query `$GLOBALS['db']` with SQL built from
  `mysqli_real_escape_string()`, beside PDO elsewhere. Move each to PDO prepared statements when it's
  next changed, and retire `$GLOBALS['db']` once none use it.
- **`stripslashes()` on values read from the database** (`export.php`, `bills.php`,
  `search_index.php`) is left over from magic quotes, which PHP removed in 5.4. It now strips
  legitimate backslashes. Check that stored data no longer has escaped quotes, then remove it.
- **`curl_close()`**: six calls. It has done nothing since PHP 8.0 and is deprecated in 8.5.
  Delete them.
- **Legacy task files.** Only five tasks use the `TaskContext`/`TaskResult` form; the rest are
  scripts `require`d with variables extracted into their scope. Convert them as they're changed,
  rather than all at once.

### 3.9 Tests outside PHPUnit
Seven scripts in `deploy/tests/` (`bill_pdfs.php`, `bill_text.php`, `fetch_photos.php`,
`legislators.php`, `legislators_api.php`, `representatives_table.php`, `test_crossover_date.php`)
aren't PHPUnit tests. `docker-tests.sh` runs them separately, recognizing failure by grepping their
output for "Failure:", and creates a `/htdocs/includes` symlink for them. Some fetch from live LIS
and General Assembly servers. Convert them to PHPUnit, with saved responses in `deploy/tests/data/`
like the others, and then drop the special handling and the symlink.

### 3.10 The `representatives` table
`cron/representatives_table.php` rebuilds this legacy table nightly only because the website's
Sphinx index (`sphinx.conf`) reads legislators' names from it. Once that index reads `people` and
`terms`, the task, the table and `deploy/tests/RepresentativesTableTest.php` can go. That change is
in richmondsunlight.com.

### 3.11 Database backups
[deploy/db_backup.sh](deploy/db_backup.sh) dumps the whole production database nightly onto the
server's own disk (3 kept), with a client older than the server (see 3.1). RDS already takes
automated snapshots. If these dumps are meant as a copy outside RDS, they should go to S3 (or
another account), not to the disk of the instance most likely to be rebuilt. Otherwise, remove the
script and its crontab line.

### 3.12 AGENTS.md
Mentions things that no longer exist: `poll_house_video.php`, `poll_senate_video.php`,
`update_contributions.php`, `search_index.php`, and "29 PHP scripts." Update it along with the
removals above.

---

## 4. Fine as it is

- **PHP 8.4.28** from packages.sury.org, everywhere, with `ppa:ondrej/php` removed.
- **Ubuntu 24.04** on the server and in the app container.
- **Composer 2** in the Docker image (from the official image), PHPUnit 13, AWS SDK v3, HTML
  Purifier 4.19 (September 2026), `dragonmantank/cron-expression` 3.
- **The task runner** (`run.php`, `tasks.php`, `src/TaskRunner.php`) and everything in `src/`.
- **LIS access**: HTTPS from blob storage, and the LIS API; no FTP or HTML scraping left in the
  CSV path.
- **OpenAI calls** use `gpt-5-mini` through Chat Completions, which is current.
- **CodeDeploy** via `aws deploy push`, still supported.

---

## Suggested order

1. Upgrade PHPMailer to 7.4+ (here and in rs-video-processor).
2. Fix `predeploy.sh`'s apt line; remove the two missing video scripts from the crontab.
3. Switch the mysqli connection to `utf8mb4`.
4. Delete the dead files and packages in part 2 (one commit).
5. Move the test database to MariaDB 11.4, and the server's client with it.
6. Pin rs-video-processor to tagged versions; tighten the PHP constraint.
7. Workflows: Ubuntu 24.04, OIDC, Dependabot for actions.
8. S3: bucket policy instead of ACLs; drop Reduced Redundancy.
9. Ongoing: PDO, task conversion, PHPUnit for the remaining scripts.
