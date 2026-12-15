<?php

/*
 * Fetch news articles from Virginia publications and link them to bills.
 */

$feeds = \RsMachine\NewsFeeds::FEEDS;

/*
 * Each article's card, on bill pages (its picture and description; see RsMachine\ArticleCards).
 * Pictures are stored on S3, so without that, articles are still recorded, without pictures.
 */
try {
    $cards = \RsMachine\ArticleCards::withS3(fn(string $message) => $log->put('articles: ' . $message, 4));
} catch (Throwable $e) {
    $log->put('articles: Could not set up S3 for article pictures: ' . $e->getMessage(), 4);
    $cards = new \RsMachine\ArticleCards(fn(string $url): string|false => get_content($url), fn(): ?string => null);
}

/*
 * Build a lookup array of bill numbers for the current session.
 */
$sql = 'SELECT id, number FROM bills WHERE session_id = ' . SESSION_ID;
$stmt = $GLOBALS['dbh']->prepare($sql);
$stmt->execute();
$bill_list = $stmt->fetchAll(PDO::FETCH_ASSOC);

$bills = [];
foreach ($bill_list as $bill) {
    $bills[strtolower($bill['number'])] = $bill['id'];
}

if (count($bills) == 0) {
    $log->put('articles: No bills found for current session.', 5);
    return;
}

/*
 * Prepare the INSERT statement, and the query for an article's card, if it's already recorded (for
 * another bill), so that it's made only once.
 */
$insert_sql = 'INSERT IGNORE INTO bills_news
               SET bill_id = :bill_id,
                   url = :url,
                   title = :title,
                   publication = :publication,
                   date = :date,
                   image = :image,
                   description = :description,
                   date_created = NOW()';
$insert_stmt = $GLOBALS['dbh']->prepare($insert_sql);
$card_stmt = $GLOBALS['dbh']->prepare('SELECT image, description FROM bills_news WHERE url = :url LIMIT 1');

$total_inserted = 0;
$log_level = 2;

foreach ($feeds as $feed_url => $publication) {

    $xml_raw = get_content($feed_url);
    if ($xml_raw === false) {
        $log->put('articles: Could not fetch feed for ' . $publication, 5);
        continue;
    }

    $items = \RsMachine\NewsFeeds::items($xml_raw);
    if ($items === false) {
        $log->put('articles: Could not parse feed for ' . $publication, 5);
        continue;
    }

    $feed_inserted = 0;

    foreach ($items as $item) {

        /*
         * Find bill references, in the title, description, and content: by number, by name, and by
         * links to this session's bills (see RsMachine\BillReferences).
         */
        $search_text = $item['title'] . ' ' . $item['description'] . ' ' . $item['content'];
        $found_bills = \RsMachine\BillReferences::find($search_text, (string) SESSION_LIS_ID, (int) SESSION_YEAR);
        $bill_ids = [];
        foreach ($found_bills as $bill_number) {
            if (isset($bills[$bill_number])) {
                $bill_ids[] = $bills[$bill_number];
            }
        }
        if (count($bill_ids) == 0) {
            continue;
        }

        /*
         * The article's card: the one it already has, if it's recorded, or else a new one, from its
         * page and its feed item.
         */
        $card_stmt->execute([':url' => $item['link']]);
        $card = $card_stmt->fetch(PDO::FETCH_ASSOC);
        $card_stmt->closeCursor();
        if ($card === false) {
            $card = $cards->make(
                $item['link'],
                $cards->fromPage($item['link']),
                \RsMachine\ArticleCards::fromFeedItem($item)
            );
        }

        /*
         * Insert a row for each matched bill.
         */
        foreach ($bill_ids as $bill_id) {
            try {
                $insert_stmt->execute([
                    ':bill_id' => $bill_id,
                    ':url' => $item['link'],
                    ':title' => $item['title'],
                    ':publication' => $publication,
                    ':date' => $item['date'],
                    ':image' => $card['image'],
                    ':description' => $card['description'],
                ]);
                if ($insert_stmt->rowCount() > 0) {
                    $feed_inserted++;
                }
            } catch (PDOException $e) {
                $log->put('articles: Insert failed: ' . $e->getMessage(), 5);
                continue;
            }
        }
    }

    $total_inserted += $feed_inserted;
    if ($feed_inserted > 0) {
        $log_level = 3;
    } else {
        $log_level = 2;
    }

    $log->put('Articles: ' . $publication . ': ' . $feed_inserted . ' new article-bill links.', $log_level);
}

if ($total_inserted > 0) {
    $log->put('Articles: Total new article-bill links: ' . $total_inserted, $log_level);
}
