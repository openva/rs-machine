<?php

declare(strict_types=1);

namespace RsMachine;

use PDO;

/**
 * Where each section a bill names sits in the structure of the Code of Virginia: the smallest unit
 * (article, chapter, part...) in code_structure that contains it, stored in
 * bills_section_numbers.structure_token.
 *
 * A section in the Code (code_sections) is in its own unit. A section that isn't, because the bill
 * creates it, is in the unit its enactment clause names ("by adding in Article 2 of Chapter 3 of
 * Title 15.2 a section numbered..."), as far as that unit exists; a new chapter or article goes in
 * the unit that contains it. Failing that, it's in the unit of the section before it in numeric
 * order (58.1-609.13 comes after 58.1-609.2), or of the one after it, if there's none before, or
 * if its number looks more like the next one's (54.1-3300 starts chapter 33, as does 54.1-3301).
 * A section that isn't shaped like a section number, or that's in a title the Code doesn't have,
 * isn't placed.
 */
final class CodePlacement
{
    /** @var array<string, ?string> Section number => its unit's token. */
    private array $sections = [];

    /** @var array<string, list<array{0: list<int>, 1: string}>> Title => its sections' keys and numbers, in order. */
    private array $byTitle = [];

    /** @var array<string, list<array{token: string, label: string, identifier: string}>> Parent token => children. */
    private array $children = [];

    /** @var array<string, string> Title identifier => token. */
    private array $titles = [];

    /**
     * @param array<string, ?string> $sections Section number => the token of its unit.
     * @param list<array{token: string, parent_token: ?string, label: string, identifier: string}> $units
     */
    public function __construct(array $sections, array $units)
    {
        foreach ($sections as $number => $token) {
            $number = (string) $number;
            $this->sections[$number] = $token;
            $key = self::key($number);
            if ($key !== null) {
                $this->byTitle[$key[0]][] = [$key[1], $number];
            }
        }
        foreach ($this->byTitle as &$list) {
            usort($list, static fn(array $a, array $b): int => self::compare($a[0], $b[0]));
        }
        unset($list);

        foreach ($units as $unit) {
            $unit = ['token' => (string) $unit['token'], 'label' => (string) $unit['label'],
                'identifier' => (string) $unit['identifier'], 'parent_token' => $unit['parent_token']];
            if ($unit['parent_token'] === null) {
                if ($unit['label'] === 'title') {
                    $this->titles[$unit['identifier']] = $unit['token'];
                }
            } else {
                $this->children[(string) $unit['parent_token']][] = $unit;
            }
        }
    }

    /** The Code's structure, as stored. */
    public static function load(PDO $dbh): self
    {
        return new self(
            $dbh->query('SELECT section_number, structure_token FROM code_sections')->fetchAll(PDO::FETCH_KEY_PAIR),
            $dbh->query('SELECT token, parent_token, label, identifier FROM code_structure')->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /**
     * The token of the unit a section is in, or null if it can't be placed.
     *
     * @param list<array{0: string, 1: string}> $container Where the enactment clause puts it, as
     *     labels and identifiers, broadest first: [['title', '58.1'], ['chapter', '6']].
     */
    public function place(string $section, array $container = []): ?string
    {
        if (array_key_exists($section, $this->sections)) {
            return $this->sections[$section];
        }

        $key = self::key($section);
        if ($key === null) {
            return null;
        }

        if ($container !== []) {
            $unit = $this->resolve($container, $key[0]);
            if ($unit !== null) {
                return $unit;
            }
        }

        return $this->neighbor($section, $key[0], $key[1]);
    }

    /**
     * The deepest unit of a clause's container that exists: "Article 9 of Chapter 6 of Title 58.1"
     * is chapter 6, if it has no article 9. Null if the title doesn't exist.
     *
     * @param list<array{0: string, 1: string}> $container
     */
    public function resolve(array $container, string $title): ?string
    {
        // "In Article 2 of Chapter 3" names no title, which is the section's.
        if (($container[0][0] ?? '') === 'title') {
            $title = array_shift($container)[1];
        }
        $current = $this->titles[$title] ?? null;
        if ($current === null) {
            return null;
        }

        foreach ($container as [$label, $identifier]) {
            $found = $this->descendant($current, $label, $identifier);
            if ($found === null) {
                break;
            }
            $current = $found;
        }

        return $current;
    }

    /**
     * The unit of the section before this one in its title, or of the one after, if it's the first,
     * or if its number looks more like the one after's.
     *
     * @param list<int> $key
     */
    private function neighbor(string $section, string $title, array $key): ?string
    {
        $list = $this->byTitle[$title] ?? [];
        if ($list === []) {
            return null;
        }

        // The first section that comes after this one.
        $low = 0;
        $high = count($list);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if (self::compare($list[$middle][0], $key) < 0) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        $before = $low > 0 ? $list[$low - 1][1] : null;
        $after = $list[$low][1] ?? null;

        // A section that starts a chapter or article (54.1-3300, before 54.1-3301 in chapter 33)
        // looks more like the section after it than the one before (54.1-3299, in chapter 32).
        if (
            $after !== null && ($before === null
            || self::shared($section, $after) > self::shared($section, $before))
        ) {
            return $this->sections[$after];
        }

        return $this->sections[$before];
    }

    /** How many characters two section numbers have in common, from the start. */
    private static function shared(string $a, string $b): int
    {
        $length = min(strlen($a), strlen($b));
        for ($i = 0; $i < $length && $a[$i] === $b[$i]; $i++) {
        }

        return $i;
    }

    /** The unit within another, at any depth, with this label and identifier. */
    private function descendant(string $token, string $label, string $identifier): ?string
    {
        $queue = [$token];
        while ($queue !== []) {
            foreach ($this->children[array_shift($queue)] ?? [] as $child) {
                if ($child['label'] === $label && strcasecmp($child['identifier'], $identifier) === 0) {
                    return $child['token'];
                }
                $queue[] = $child['token'];
            }
        }

        return null;
    }

    /**
     * A section number's title, and the numbers of the rest, by which sections are ordered:
     * 19.2-83.6:1 is ['19.2', [83, 6, 1]]. Null if it isn't a section number.
     *
     * @return array{0: string, 1: list<int>}|null
     */
    public static function key(string $section): ?array
    {
        if (preg_match('/^(\d+(?:\.\d+)?[A-Z]?)-(\d+(?:[.:]\d+)*)$/', $section, $match) !== 1) {
            return null;
        }

        return [$match[1], array_map('intval', preg_split('/[.:]/', $match[2]) ?: [])];
    }

    /**
     * @param list<int> $a
     * @param list<int> $b
     */
    public static function compare(array $a, array $b): int
    {
        foreach ($a as $i => $part) {
            if (!isset($b[$i])) {
                return 1;
            }
            if ($part !== $b[$i]) {
                return $part <=> $b[$i];
            }
        }

        return count($a) <=> count($b);
    }

    /**
     * Place the sections of a session's bills, from the latest version of each bill's text (which
     * says where new sections go). With $all false, only those not yet placed, or whose unit is no
     * longer in the Code, or which are now in the Code but placed elsewhere. Sections that aren't
     * shaped like section numbers are left alone.
     *
     * @return array{placed: int, unplaced: int} How many rows were placed or changed, and how many
     *     of those considered couldn't be.
     */
    public static function update(PDO $dbh, int $session_id, bool $all = false): array
    {
        $stale = $all ? '' : ' AND (n.structure_token IS NULL OR u.token IS NULL
            OR (c.section_number IS NOT NULL AND NOT (c.structure_token <=> n.structure_token)))';
        $rows = $dbh->prepare(
            'SELECT n.id, n.bill_id, n.section_number, n.structure_token
            FROM bills_section_numbers n
            JOIN bills b ON b.id = n.bill_id
            LEFT JOIN code_structure u ON u.token = n.structure_token
            LEFT JOIN code_sections c ON c.section_number = n.section_number
            WHERE b.session_id = :session_id
            AND n.section_number REGEXP "^[0-9]+([.][0-9]+)?[A-Z]?-[0-9]+([.:][0-9]+)*$"' . $stale
        );
        $rows->execute([':session_id' => $session_id]);

        $byBill = [];
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byBill[(int) $row['bill_id']][] = $row;
        }
        if ($byBill === []) {
            return ['placed' => 0, 'unplaced' => 0];
        }

        $placement = self::load($dbh);
        $text = $dbh->prepare(
            'SELECT text FROM bills_full_text WHERE bill_id = :bill_id AND text IS NOT NULL
            ORDER BY date_introduced DESC, id DESC LIMIT 1'
        );
        $set = $dbh->prepare('UPDATE bills_section_numbers SET structure_token = :token WHERE id = :id');

        $placed = 0;
        $unplaced = 0;
        foreach ($byBill as $bill_id => $sections) {
            $text->execute([':bill_id' => $bill_id]);
            $containers = CodeSections::containers((string) $text->fetchColumn());

            foreach ($sections as $row) {
                $token = $placement->place($row['section_number'], $containers[$row['section_number']] ?? []);
                if ($token === null) {
                    $unplaced++;
                }
                if ($token !== $row['structure_token']) {
                    $set->execute([':token' => $token, ':id' => $row['id']]);
                    if ($token !== null) {
                        $placed++;
                    }
                }
            }
        }

        return ['placed' => $placed, 'unplaced' => $unplaced];
    }
}
