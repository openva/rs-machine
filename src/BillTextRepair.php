<?php

declare(strict_types=1);

namespace RsMachine;

/**
 * Repairs bill text stored before Import::sanitize_bill_text() understood the text LIS has given
 * since 2025, by making what that function makes now from what it made then. (It lost nothing; it
 * kept too much, and closed tags wrongly.) See utilities/repair_bill_text.php.
 *
 * It made three mistakes:
 *
 * - It turned every </em> into </ins>, meaning to close the <ins> it made of LIS's
 *   <em class=new>, so other italics were closed with </ins>.
 * - It didn't recognize LIS's <em class="new"> (with quotes), so added language stayed <em>,
 *   closed with </ins>.
 * - LIS's paragraphs have no space between them, so it couldn't find the enacting clause's
 *   paragraph, and kept the paragraphs before it: the bill's title, <p class="ldtitle">.
 */
final class BillTextRepair
{
    /** What begins a bill's text (as in Import::sanitize_bill_text()). */
    private const BEGINNINGS = ['Be it enacted by', 'WHEREAS ', 'RESOLVED by the '];

    /**
     * The text as Import::sanitize_bill_text() makes it now. Text without these mistakes comes
     * back unchanged.
     */
    public static function repair(string $text): string
    {
        $repaired = self::closeTags($text);

        // LIS's text of 2025 on (older text began with the enacting clause, or isn't LIS's).
        if (str_starts_with($repaired, '<p class="ldtitle">')) {
            $repaired = self::fromBeginning(str_replace('</p><p', "</p>\n<p", $repaired));
        }

        return $repaired === $text ? $text : trim($repaired);
    }

    /**
     * Each <em> closed by its own tag: </ins> if it marks added language (and is then <ins>), and
     * </em> otherwise.
     */
    private static function closeTags(string $text): string
    {
        $parts = preg_split('/(<em\b[^>]*>|<\/em>|<ins>|<\/ins>)/i', $text, -1, PREG_SPLIT_DELIM_CAPTURE);

        // The open tags, as [the part that opened it, whether it marks added language].
        $open = [];
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                continue;
            }
            $tag = strtolower($part);
            if ($tag === '<ins>') {
                $open[] = [$i, true];
            } elseif (str_starts_with($tag, '<em')) {
                $open[] = [$i, preg_match('/^<em\s+class=(["\']?)new\1\s*>$/i', $part) === 1];
            } elseif ($open !== []) {
                [$opener, $added] = array_pop($open);
                if ($added) {
                    $parts[$opener] = '<ins>';
                    $parts[$i] = '</ins>';
                } else {
                    $parts[$i] = '</em>';
                }
            }
        }

        return implode('', $parts);
    }

    /**
     * The text from the paragraph that begins it on, or all of it if none does.
     */
    private static function fromBeginning(string $text): string
    {
        $paragraphs = explode("\n", $text);
        foreach ($paragraphs as $i => $paragraph) {
            foreach (self::BEGINNINGS as $beginning) {
                if (stripos($paragraph, $beginning) !== false) {
                    return implode("\n", array_slice($paragraphs, $i));
                }
            }
        }

        return $text;
    }
}
