<?php

declare(strict_types=1);

namespace RsMachine;

use PDO;
use RuntimeException;
use ZipArchive;

/**
 * The structure of the Code of Virginia (its titles, subtitles, parts, chapters and articles), the
 * sections in each unit, and which sections cite which, from vacode.org's bulk download. They're
 * stored in code_structure, code_sections and code_references, whose contents are replaced
 * whenever vacode.org's download changes.
 *
 * The download has a JSON file for each section, listing the units that contain it (its
 * "ancestry"), and the sections it cites ("refers_to"). Units are keyed on their paths on
 * vacode.org (tokens, such as 23.1/III/10), not its IDs, which change with each edition.
 */
final class CodeStructure
{
    public const URL = 'https://vacode.org/downloads/current/code-json.zip';

    /**
     * Fewer sections than this means that the download is broken, not that the Code shrank. (It had
     * 33,573 in 2026.) The tables are left as they are.
     */
    public const MINIMUM_SECTIONS = 30000;

    /** How many rows each INSERT adds. */
    private const BATCH = 500;

    /**
     * Download vacode.org's bulk JSON to a file.
     *
     * @throws RuntimeException If it can't be downloaded, saying why (see refusal()).
     */
    public static function download(string $path, string $url = self::URL): void
    {
        $file = fopen($path, 'wb');
        if ($file === false) {
            throw new RuntimeException('Unable to write to ' . $path);
        }

        // The last response's headers, by lowercase name. A redirect starts a new response.
        $headers = [];
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_FILE           => $file,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_TIMEOUT        => 600,
            CURLOPT_USERAGENT      => 'Richmond Sunlight',
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
        ]);
        $ok = curl_exec($curl);
        $error = curl_error($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $landed = (string) curl_getinfo($curl, CURLINFO_EFFECTIVE_URL);
        fclose($file);

        if ($ok === false) {
            throw new RuntimeException('Unable to download ' . $url . ': ' . $error);
        }
        if ($status !== 200) {
            throw new RuntimeException(self::refusal($status, $headers, $url));
        }

        // vacode.org redirects a file that isn't there to a page, rather than answering 404.
        $type = $headers['content-type'] ?? 'nothing';
        if (!preg_match('#^application/(zip|x-zip-compressed|octet-stream)\b#i', $type)) {
            throw new RuntimeException('vacode.org sent ' . $type . ' from ' . $landed . ', rather than a zip'
                . ' file, for ' . $url . ', so the Code\'s structure wasn\'t updated. If the download has'
                . ' moved, change CodeStructure::URL.');
        }
    }

    /**
     * Why a download was refused, and what to do about it.
     *
     * vacode.org is behind Cloudflare, which marks a challenge page (the "Just a moment..." page,
     * which only a browser can get past) with "cf-mitigated: challenge", and each response with a
     * Ray ID ("cf-ray"), by which Cloudflare's Security Events finds the request and what stopped
     * it. Bot Fight Mode challenges servers' downloads, and Cloudflare's custom rules can't skip
     * it; an IP Access rule that allows the server's IP can.
     *
     * @param array<string, string> $headers The response's headers, by lowercase name.
     */
    public static function refusal(int $status, array $headers, string $url): string
    {
        $ray = isset($headers['cf-ray']) ? ', Ray ID ' . $headers['cf-ray'] : '';
        $mitigated = $headers['cf-mitigated'] ?? null;

        if ($mitigated === 'challenge') {
            return 'Cloudflare challenged the download of ' . $url . ' (HTTP ' . $status . $ray . '), as if this'
                . ' server were a bot, so the Code\'s structure wasn\'t updated. Find the request in'
                . ' Cloudflare\'s Security Events for vacode.org, whose "Service" says what challenged it. If'
                . ' it\'s Bot Fight Mode, which custom rules can\'t skip, add an IP Access rule allowing this'
                . ' server\'s IP, or turn Bot Fight Mode off (Security > Settings, filtered by Bot traffic).';
        }
        if ($mitigated !== null) {
            return 'Cloudflare stopped the download of ' . $url . ' (HTTP ' . $status . ', cf-mitigated: '
                . $mitigated . $ray . '), so the Code\'s structure wasn\'t updated. Find the request in'
                . ' Cloudflare\'s Security Events for vacode.org, whose "Service" says what stopped it.';
        }
        if ($status === 403) {
            return 'vacode.org refused the download of ' . $url . ' (HTTP 403' . $ray . '), so the Code\'s'
                . ' structure wasn\'t updated. Cloudflare didn\'t challenge it (there\'s no cf-mitigated'
                . ' header), so vacode.org\'s server refused it: check that the file can be read there.';
        }

        return 'vacode.org answered HTTP ' . $status . ' for ' . $url . $ray . ', so the Code\'s structure'
            . ' wasn\'t updated.';
    }

    /**
     * Read the units, sections and citations in a download.
     *
     * @return array{
     *     structure: array<string, array{token: string, parent_token: ?string, label: string,
     *         identifier: string, name: ?string, depth: int, order_by: ?int}>,
     *     sections: list<array{section_number: string, catch_line: string, structure_token: ?string,
     *         title_token: ?string, chapter_token: ?string}>,
     *     references: list<array{0: string, 1: string}>
     * }
     *
     * @throws RuntimeException If the file isn't a zip that can be read.
     */
    public static function read(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Unable to open ' . $path . ' as a zip file');
        }

        $structure = [];
        $sections = [];
        $references = [];
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (!str_ends_with($name, '.json')) {
                    continue;
                }
                $law = json_decode((string) $zip->getFromIndex($i), true);
                if (!is_array($law) || empty($law['section_number'])) {
                    continue;
                }

                [$units, $section] = self::fromLaw($law);
                $structure += $units;
                $sections[] = $section;

                $cited = [];
                foreach (self::listOf($law, 'refers_to') as $reference) {
                    $target = $reference['section_number'] ?? '';
                    if ($target !== '' && $target !== $section['section_number']) {
                        $cited[$target] = true;
                    }
                }
                foreach (array_keys($cited) as $target) {
                    $references[] = [$section['section_number'], (string) $target];
                }
            }
        } finally {
            $zip->close();
        }

        return ['structure' => $structure, 'sections' => $sections, 'references' => $references];
    }

    /**
     * The units that contain one section, keyed on their tokens, and the section's own row.
     *
     * @param array<string, mixed> $law One file of the download.
     *
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, ?string>}
     */
    public static function fromLaw(array $law): array
    {
        // Each unit names its parent by vacode.org's ID, so tokens are looked up by ID.
        $tokens = [];
        foreach (self::listOf($law, 'ancestry') as $unit) {
            if (isset($unit['id'], $unit['permalink']['token'])) {
                $tokens[$unit['id']] = (string) $unit['permalink']['token'];
            }
        }

        $units = [];
        foreach (self::listOf($law, 'ancestry') as $unit) {
            $token = $tokens[$unit['id'] ?? ''] ?? null;
            if ($token === null) {
                continue;
            }
            $units[$token] = [
                'token'        => $token,
                'parent_token' => $tokens[$unit['parent_id'] ?? ''] ?? null,
                'label'        => (string) ($unit['label'] ?? ''),
                'identifier'   => (string) ($unit['identifier'] ?? ''),
                'name'         => isset($unit['name']) ? (string) $unit['name'] : null,
                'depth'        => (int) ($unit['depth'] ?? 0),
                'order_by'     => isset($unit['order_by']) ? (int) $unit['order_by'] : null,
            ];
        }

        // The smallest unit is the deepest one. (Array keys are tokens, which PHP turns into
        // integers when they look like one, such as title 55's, so they're made strings again.)
        $byDepth = array_column($units, 'depth', 'token');
        arsort($byDepth);
        $labels = array_column($units, 'label', 'token');
        $token = static fn(int|string|false|null $key): ?string
            => $key === null || $key === false ? null : (string) $key;

        return [$units, [
            'section_number'  => (string) $law['section_number'],
            'catch_line'      => (string) ($law['catch_line'] ?? ''),
            'structure_token' => $token(array_key_first($byDepth)),
            'title_token'     => $token(array_search('title', $labels, true)),
            'chapter_token'   => $token(array_search('chapter', $labels, true)),
        ]];
    }

    /**
     * A list in one file of the download. A section that cites nothing has false for its
     * "refers_to", rather than an empty list.
     *
     * @param array<string, mixed> $law
     *
     * @return array<mixed>
     */
    private static function listOf(array $law, string $key): array
    {
        return is_array($law[$key] ?? null) ? $law[$key] : [];
    }

    /**
     * Replace the contents of code_structure, code_sections and code_references, all at once, so
     * that nothing reads a mix of old and new.
     *
     * @param array{structure: array<string, array<string, mixed>>, sections: list<array<string, ?string>>,
     *     references: list<array{0: string, 1: string}>} $code What read() returns.
     *
     * @return array{units: int, sections: int, references: int} How many rows each table has now.
     */
    public static function replace(PDO $dbh, array $code): array
    {
        $dbh->beginTransaction();
        try {
            // DELETE, not TRUNCATE, which would end the transaction.
            foreach (['code_structure', 'code_sections', 'code_references'] as $table) {
                $dbh->exec('DELETE FROM ' . $table);
            }

            self::insert(
                $dbh,
                'code_structure',
                ['token', 'parent_token', 'label', 'identifier', 'name', 'depth', 'order_by'],
                array_values($code['structure'])
            );
            self::insert(
                $dbh,
                'code_sections',
                ['section_number', 'catch_line', 'structure_token', 'title_token', 'chapter_token'],
                $code['sections']
            );
            self::insert($dbh, 'code_references', ['section_number', 'cites'], $code['references']);

            $dbh->commit();
        } catch (\Throwable $e) {
            $dbh->rollBack();
            throw $e;
        }

        return [
            'units'      => count($code['structure']),
            'sections'   => count($code['sections']),
            'references' => count($code['references']),
        ];
    }

    /**
     * Insert rows, a batch at a time.
     *
     * @param string[]                $columns
     * @param list<array<mixed>>      $rows    Each keyed by column name, or listed in column order.
     */
    private static function insert(PDO $dbh, string $table, array $columns, array $rows): void
    {
        $placeholders = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        foreach (array_chunk($rows, self::BATCH) as $batch) {
            $statement = $dbh->prepare(
                'INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES '
                . implode(', ', array_fill(0, count($batch), $placeholders))
            );
            $values = [];
            foreach ($batch as $row) {
                foreach (array_values($row) as $value) {
                    $values[] = $value;
                }
            }
            $statement->execute($values);
        }
    }
}
