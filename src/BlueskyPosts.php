<?php

declare(strict_types=1);

namespace RsMachine;

use PDO;

/**
 * The posts to Bluesky in `bluesky_posts` (added by richmondsunlight.com's
 * deploy/migrate-bluesky-posts*.sql): for cron/tasks/day_post.php, each evening's post about the
 * day, whether it was posted, or only written (BLUESKY_POST is dry-run); and for
 * cron/tasks/bill_posts.php, each run's posts about single bills, and the candidates it passed over.
 *
 * A day is posted only once. Its row is stored as "posting" before it's posted, and so if the task
 * stops midway (and Bluesky may or may not have the post), the day isn't posted again until someone
 * has looked.
 */
final class BlueskyPosts
{
    /**
     * Whether a day's post has been posted, or was being posted.
     */
    public static function posted(PDO $dbh, string $date): bool
    {
        $stmt = $dbh->prepare('SELECT COUNT(*) FROM bluesky_posts
            WHERE kind = "day" AND date = ? AND status IN ("posting", "posted")');
        $stmt->execute([$date]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * Store a day's post.
     *
     * @param string $date
     * @param string $text The whole of the post's text
     * @param array{source: string, draft: ?string, problems: list<string>} $written From DayPost::write()
     * @param ?string $model The model that was asked, if one was
     * @param string $status "dry-run" or "posting"
     * @return int Its ID
     */
    public static function add(
        PDO $dbh,
        string $date,
        string $text,
        array $written,
        ?string $model,
        string $status
    ): int {
        $rejected = $written['source'] === 'template';
        $stmt = $dbh->prepare('INSERT INTO bluesky_posts
                (kind, date, text, source, model, draft, problems, status, date_created)
            VALUES ("day", ?, ?, ?, ?, ?, ?, ?, NOW())');
        $stmt->execute([
            $date,
            $text,
            $written['source'],
            $model,
            $rejected ? $written['draft'] : null,
            $rejected && $written['problems'] !== [] ? implode("\n", $written['problems']) : null,
            $status,
        ]);

        return (int) $dbh->lastInsertId();
    }

    /**
     * Record that a post was posted, and where it is.
     *
     * @param array{uri: string, cid: string} $where From Bluesky::post()
     */
    public static function succeeded(PDO $dbh, int $id, array $where): void
    {
        $dbh->prepare('UPDATE bluesky_posts
                SET status = "posted", uri = ?, cid = ?, date_posted = NOW()
            WHERE id = ?')
            ->execute([$where['uri'], $where['cid'], $id]);
    }

    /**
     * Record that a post couldn't be posted, and why. (It can be tried again: see posted().)
     */
    public static function failed(PDO $dbh, int $id, string $error): void
    {
        $dbh->prepare('UPDATE bluesky_posts SET status = "failed", error = ? WHERE id = ?')
            ->execute([$error, $id]);
    }

    /**
     * The latest run of bill_posts that stored anything.
     *
     * @return ?string Y-m-d H:i:s
     */
    public static function lastBillRun(PDO $dbh): ?string
    {
        $run = $dbh->query('SELECT MAX(run) FROM bluesky_posts WHERE kind = "bill"')->fetchColumn();

        return is_string($run) ? $run : null;
    }

    /**
     * This year's posts about single bills, as BillPosts::choose() takes them: those posted, or
     * being posted, and, in a dry run, those that would have been.
     *
     * @return list<array{id: int, bill_id: int, step: string, date: string}>
     */
    public static function billPosts(PDO $dbh, string $run, bool $dryRun): array
    {
        $stmt = $dbh->prepare('SELECT id, bill_id, step, date
            FROM bluesky_posts
            WHERE kind = "bill" AND date >= ? AND status IN (' . ($dryRun ? '"dry-run", ' : '') . '"posting", "posted")
            ORDER BY id');
        $stmt->execute([substr($run, 0, 4) . '-01-01']);

        return array_map(fn(array $row) => [
            'id'      => (int) $row['id'],
            'bill_id' => (int) $row['bill_id'],
            'step'    => (string) $row['step'],
            'date'    => (string) $row['date'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * The candidates a run passed over, as BillPosts::choose() gave them (for BillPosts::carried()).
     *
     * @return list<array<string, mixed>>
     */
    public static function skippedInRun(PDO $dbh, string $run): array
    {
        $stmt = $dbh->prepare('SELECT candidate FROM bluesky_posts
            WHERE kind = "bill" AND run = ? AND status = "skipped" AND candidate IS NOT NULL
            ORDER BY id');
        $stmt->execute([$run]);

        return array_values(array_filter(array_map(
            fn($json) => json_decode((string) $json, true),
            $stmt->fetchAll(PDO::FETCH_COLUMN)
        ), is_array(...)));
    }

    /**
     * Store a post about a single bill, or a candidate passed over.
     *
     * @param string $run The run that chose it, Y-m-d H:i:s
     * @param array<string, mixed> $candidate From BillPosts::choose() (and, for a post,
     *        BillPosts::describe(), whose clause it stores)
     * @param string $text From BillPosts::text()
     * @param ?string $model The model that writes clauses
     * @param string $status "skipped", "dry-run", or "posting"
     * @return int Its ID
     */
    public static function addBill(
        PDO $dbh,
        string $run,
        array $candidate,
        string $text,
        ?string $model,
        string $status
    ): int {
        $clause = is_array($candidate['clause'] ?? null) ? $candidate['clause'] : null;
        $stmt = $dbh->prepare('INSERT INTO bluesky_posts
                (kind, date, run, bill_id, bills_status_id, step, score, why, candidate, text, clause,
                clause_hash, source, model, draft, problems, status, date_created)
            VALUES ("bill", ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())');
        $stmt->execute([
            substr($run, 0, 10),
            $run,
            $candidate['bill']['id'],
            $candidate['action']['status_id'],
            $candidate['step'],
            round((float) $candidate['score'], 2),
            $status === 'skipped' ? $candidate['why'] : null,
            json_encode($candidate, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            $text,
            $clause['clause'] ?? null,
            $clause['clause_hash'] ?? null,
            ($clause['clause'] ?? null) !== null ? 'model' : 'template',
            ($clause['clause_hash'] ?? null) !== null ? $model : null,
            $clause['draft'] ?? null,
            ($clause['problems'] ?? []) !== [] ? implode("\n", $clause['problems']) : null,
            $status,
        ]);

        return (int) $dbh->lastInsertId();
    }

    /**
     * A post's address on Bluesky's website, from its AT Protocol URI
     * ("at://did:plc:abc/app.bsky.feed.post/3kxyz" is https://bsky.app/profile/did:plc:abc/post/3kxyz).
     */
    public static function url(string $uri): ?string
    {
        return preg_match('#^at://([^/]+)/app\.bsky\.feed\.post/([^/]+)$#', $uri, $m)
            ? 'https://bsky.app/profile/' . $m[1] . '/post/' . $m[2]
            : null;
    }
}
