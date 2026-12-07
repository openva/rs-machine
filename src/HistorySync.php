<?php

declare(strict_types=1);

namespace RsMachine;

use PDO;

/**
 * Making a finished session's bill histories (bills_status) match LIS's API, for
 * utilities/sync_history.php.
 *
 * Sessions before 2025 were imported from LIS's CSV files, and parts are missing: most of 2016's
 * history was last imported on March 17, 2016, before the governor acted, and 2007's lacks most
 * bills' final actions ("Left in Courts of Justice"). LIS's API has them. But LIS has reworded
 * many old entries since ("Constitutional reading dispensed" is now "Constitutional reading
 * dispensed (on 1st reading)"), and the CSV had entries the API doesn't (a bare "Committee"), so
 * fetching the history again, as history.php does, would store much of it twice. Instead, each
 * bill's history is replaced with LIS's, keeping the entries that match.
 *
 * An entry matches a stored one if it has the same text on the same day, as
 * StatusHistoryDuplicates::key() says, ignoring case. It keeps the stored one's translation (unless
 * LIS has reworded it, when it's translated again), when it was recorded (date_created), and its
 * time, if LIS's is midnight and the stored one's isn't, and any chamber or vote ID that LIS lacks.
 * Any other copies of it, and stored entries that LIS doesn't list, or lists as deleted, are
 * removed, and entries that LIS lists and we lack are added.
 *
 * A bill whose history changes has all of it written again, in LIS's order. Old sessions' entries
 * are dated at midnight, so a day's entries are in the order of their IDs, and an entry added
 * after the rest would sort after them: HB2605 (2007) was "Rereferred from Commerce and Labor",
 * "Rereferred to Courts of Justice", and "Failed to report (defeated) in Courts of Justice", the
 * same day, and adding the first (reworded) after the others made the bill's status "passed
 * committee". Nothing refers to entries' IDs, which only order them.
 */
final class HistorySync
{
    /**
     * How to make a bill's stored history match LIS's.
     *
     * @param list<array<string,mixed>> $stored Rows of bills_status (id, status, date, translation,
     *                                          chamber, lis_vote_id, date_created): one bill's.
     * @param list<array<string,mixed>> $lis    LIS's entries, as Import::normalize_status_history()
     *                                          returns them (status, date, chamber, lis_vote_id),
     *                                          with those that LIS deleted already left out.
     * @return array{rows:list<array<string,mixed>>,delete:list<int>,update:array<int,array<string,mixed>>,insert:list<array<string,mixed>>}
     *     The bill's history as it should be, in LIS's order (status, date, chamber, lis_vote_id,
     *     translation, and date_created, which is null for an entry to be added), and how that
     *     differs from what's stored: the IDs of stored rows to remove, the changes to those kept,
     *     by ID, and the entries to add. Nothing at all if LIS lists no entries, since that's more
     *     likely a failed request than a bill with no history.
     */
    public static function plan(array $stored, array $lis): array
    {
        $plan = ['rows' => [], 'delete' => [], 'update' => [], 'insert' => []];

        // LIS's entries, once each.
        $entries = [];
        foreach ($lis as $entry) {
            $status = (string) ($entry['status'] ?? '');
            $date = substr((string) ($entry['date'] ?? ''), 0, 19);
            if (trim($status) === '' || $date === '') {
                continue;
            }
            $entries[self::key($status, $date)] ??= ['date' => $date] + $entry;
        }
        if ($entries === []) {
            return $plan;
        }

        // The stored copies of each entry, the first recorded first.
        usort($stored, static fn($a, $b) => [(string) $a['date_created'], (int) $a['id']]
            <=> [(string) $b['date_created'], (int) $b['id']]);
        $copies = [];
        foreach ($stored as $row) {
            $copies[self::key((string) $row['status'], (string) $row['date'])][] = $row;
        }

        foreach ($entries as $key => $entry) {
            $row = [
                'status'       => (string) $entry['status'],
                'date'         => (string) $entry['date'],
                'chamber'      => $entry['chamber'] ?? null,
                'lis_vote_id'  => $entry['lis_vote_id'] ?? null,
                'translation'  => null,
                'date_created' => null,
            ];
            if (!isset($copies[$key]) || $copies[$key] === []) {
                $plan['rows'][] = $row;
                $plan['insert'][] = array_slice($row, 0, 4);
                continue;
            }
            $keep = array_shift($copies[$key]);
            $set = [];
            if ($row['status'] !== $keep['status']) {
                $set['status'] = $row['status'];
                if ($keep['translation'] !== null) {
                    $set['translation'] = null;
                }
            } else {
                $row['translation'] = $keep['translation'];
            }
            if (str_ends_with($row['date'], ' 00:00:00')) {
                $row['date'] = (string) $keep['date'];
            } elseif ($row['date'] !== $keep['date']) {
                $set['date'] = $row['date'];
            }
            foreach (['chamber', 'lis_vote_id'] as $column) {
                if (($keep[$column] ?? null) === null && $row[$column] !== null) {
                    $set[$column] = $row[$column];
                } else {
                    $row[$column] = $keep[$column] ?? null;
                }
            }
            $row['date_created'] = (string) $keep['date_created'];
            $plan['rows'][] = $row;
            if ($set !== []) {
                $plan['update'][(int) $keep['id']] = $set;
            }
        }

        // Whatever is left: further copies, and entries that LIS doesn't list.
        foreach ($copies as $rows) {
            foreach ($rows as $row) {
                $plan['delete'][] = (int) $row['id'];
            }
        }
        sort($plan['delete']);

        return $plan;
    }

    /**
     * StatusHistoryDuplicates::key(), ignoring case, as bills_status's unique key does, so that two
     * entries that differ only in case aren't both stored.
     */
    private static function key(string $status, string $date): string
    {
        return mb_strtolower(StatusHistoryDuplicates::key($status, $date));
    }

    /**
     * Carries out a plan for a bill, in one transaction, writing its history again in LIS's order
     * if any of it changes.
     *
     * @param array{rows:list<array<string,mixed>>,delete:list<int>,update:array<int,array<string,mixed>>,insert:list<array<string,mixed>>} $plan
     */
    public static function apply(PDO $dbh, int $billId, int $sessionId, array $plan): void
    {
        if ($plan['rows'] === [] || ($plan['delete'] === [] && $plan['update'] === [] && $plan['insert'] === [])) {
            return;
        }

        $dbh->beginTransaction();
        try {
            $dbh->prepare('DELETE FROM bills_status WHERE bill_id = ? AND session_id = ?')
                ->execute([$billId, $sessionId]);
            $insert = $dbh->prepare(
                'INSERT INTO bills_status
                    (bill_id, session_id, status, chamber, translation, date, lis_vote_id, date_created)
                VALUES (:bill_id, :session_id, :status, :chamber, :translation, :date, :lis_vote_id,
                    COALESCE(:date_created, NOW()))'
            );
            foreach ($plan['rows'] as $row) {
                $insert->execute([
                    'bill_id'      => $billId,
                    'session_id'   => $sessionId,
                    'status'       => mb_substr($row['status'], 0, 255),
                    'chamber'      => in_array($row['chamber'], ['house', 'senate'], true) ? $row['chamber'] : null,
                    'translation'  => $row['translation'],
                    'date'         => $row['date'],
                    'lis_vote_id'  => $row['lis_vote_id'] === null ? null : substr((string) $row['lis_vote_id'], 0, 10),
                    'date_created' => $row['date_created'],
                ]);
            }
            $dbh->commit();
        } catch (\Throwable $e) {
            $dbh->rollBack();
            throw $e;
        }
    }
}
