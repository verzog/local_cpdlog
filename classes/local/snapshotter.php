<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Freezes members' CPD totals into immutable compliance snapshots.
 *
 * @package    local_cpdlog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_cpdlog\local;

use local_cpdlog\persistent\entry;
use local_cpdlog\persistent\snapshot;

/**
 * Freezes members' CPD totals into immutable compliance snapshots (decision 27).
 *
 * The live logbook tally is always derived from entries, so it changes when entries are edited,
 * reversed or deleted. A snapshot writes that tally down at a moment and never changes it, giving a
 * certified record of what a member had: automatically when a reporting period closes, and on demand
 * when a staff member asks. It stores approved hours per category, from progress, which already counts
 * entries from every source (manual, course completions and iMIS imports) once approved. Snapshots are
 * append-only: a new certification never alters an earlier one.
 */
final class snapshotter
{
    /**
     * Freezes a member's approved CPD in a period: one snapshot row per category with approved hours.
     *
     * A category the member had no approved hours in is left out, and reads as zero. Every row of one
     * certification shares a freshly generated batch id, so the certification is one record however
     * its rows fall across a second boundary, and two certifications are never merged. Writing the
     * rows is wrapped in a transaction, so a member is never half-certified.
     *
     * @param int $userid The member.
     * @param int $periodid The period.
     * @param string $reason Why it was taken: snapshot::REASON_PERIODCLOSE or REASON_MANUAL.
     * @return int How many category rows were written; 0 when the member had no approved hours.
     */
    public static function snapshot_member(int $userid, int $periodid, string $reason): int {
        global $DB;
        $approved = progress::get_hours_by_category($userid, $periodid)['approved'];
        $batchid = str_replace('-', '', \core\uuid::generate());
        $written = 0;
        $transaction = $DB->start_delegated_transaction();
        foreach ($approved as $categoryid => $hours) {
            if ($hours < 0.01) {
                continue;
            }
            (new snapshot(0, (object) [
                'userid' => $userid,
                'periodid' => $periodid,
                'categoryid' => (int) $categoryid,
                'hours' => $hours,
                'reason' => $reason,
                'batchid' => $batchid,
            ]))->create();
            $written++;
        }
        $transaction->allow_commit();
        return $written;
    }

    /**
     * Freezes every member with approved CPD in a period.
     *
     * For a period-close certification, members already certified for that close are skipped, so
     * closing, reopening and closing a period again never certifies the same member twice for the
     * close. A manual certification is always taken, as staff asked for it.
     *
     * @param int $periodid The period.
     * @param string $reason Why it was taken: snapshot::REASON_PERIODCLOSE or REASON_MANUAL.
     * @return int How many members were certified (those with at least one category row written).
     */
    public static function snapshot_period(int $periodid, string $reason): int {
        global $DB;
        $members = $DB->get_fieldset_sql(
            'SELECT DISTINCT userid
               FROM {' . entry::TABLE . '}
              WHERE periodid = :periodid AND status = :approved
           ORDER BY userid',
            ['periodid' => $periodid, 'approved' => entry::STATUS_APPROVED]
        );
        $certified = 0;
        foreach ($members as $member) {
            $userid = (int) $member;
            if ($reason === snapshot::REASON_PERIODCLOSE) {
                $alreadydone = $DB->record_exists(snapshot::TABLE, [
                    'userid' => $userid,
                    'periodid' => $periodid,
                    'reason' => $reason,
                ]);
                if ($alreadydone) {
                    // A period close certifies each member once, so a re-run skips those already frozen.
                    continue;
                }
            }
            $certified += self::snapshot_member($userid, $periodid, $reason) ? 1 : 0;
        }
        return $certified;
    }

    /**
     * Returns a period's certifications, newest first, each summarising one member's frozen totals.
     *
     * @param int $periodid The period.
     * @return \stdClass[] One per certification: userid, reason, timecreated, total (float), lines
     *                     (hours keyed by category id) and the member's name fields.
     */
    public static function get_snapshots(int $periodid): array {
        global $DB;
        $names = \core_user\fields::for_name()->get_sql('u', true);
        $sql = "SELECT s.id, s.userid, s.categoryid, s.hours, s.reason, s.batchid, s.timecreated {$names->selects}
                  FROM {" . snapshot::TABLE . "} s
                  JOIN {user} u ON u.id = s.userid
                 WHERE s.periodid = :periodid
              ORDER BY s.timecreated DESC, u.lastname, u.firstname, s.userid, s.batchid, s.categoryid";
        $events = [];
        foreach ($DB->get_records_sql($sql, $names->params + ['periodid' => $periodid]) as $row) {
            if (!isset($events[$row->batchid])) {
                $event = clone $row;
                unset($event->id, $event->categoryid, $event->hours);
                $event->lines = [];
                $event->total = 0.0;
                $events[$row->batchid] = $event;
            }
            $events[$row->batchid]->lines[(int) $row->categoryid] = (float) $row->hours;
            $events[$row->batchid]->total += (float) $row->hours;
        }
        return array_values($events);
    }

    /**
     * Counts the certifications recorded for a period.
     *
     * @param int $periodid The period.
     * @return int How many distinct certifications (one per freeze of one member) the period has.
     */
    public static function count_snapshots(int $periodid): int {
        global $DB;
        $sql = 'SELECT COUNT(DISTINCT batchid) FROM {' . snapshot::TABLE . '} WHERE periodid = :periodid';
        return (int) $DB->count_records_sql($sql, ['periodid' => $periodid]);
    }
}
