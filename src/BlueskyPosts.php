<?php

declare(strict_types=1);

namespace RsMachine;

use PDO;

/**
 * The posts to Bluesky in `bluesky_posts` (added by richmondsunlight.com's
 * deploy/migrate-bluesky-posts.sql), for cron/tasks/day_post.php: each evening's post about the day,
 * whether it was posted, or only written (BLUESKY_POST is dry-run).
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
