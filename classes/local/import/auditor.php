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
 * Audits CPD history from another system against the logbook.
 *
 * @package    local_cpdlog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_cpdlog\local\import;

use local_cpdlog\local\data_deleter;
use local_cpdlog\local\entry_manager;
use local_cpdlog\local\imis\connection;
use local_cpdlog\local\push\payload;
use local_cpdlog\local\push\pusher;
use local_cpdlog\persistent\category;
use local_cpdlog\persistent\entry;

/**
 * Compares a source's CPD history with the logbook, without changing either (decision 25).
 *
 * Each category's hours on a source row is one candidate entry. A run records every candidate with
 * its outcome, and everything an import needs, so importing later does not read the source again:
 * - new: can be imported;
 * - existing: already imported, unchanged;
 * - changed: already imported, but the source now differs (listed, not changed);
 * - conflict: looks like an entry already in the logbook (same member, day, category and hours),
 *   so staff decide;
 * - skipped: a conflict staff chose to skip before;
 * - unmatched: cannot be imported, with the reason.
 */
class auditor
{
    /** @var string Table of runs. */
    const RUN_TABLE = 'local_cpdlog_import_run';

    /** @var string Table of audited rows. */
    const ROW_TABLE = 'local_cpdlog_import_row';

    /** @var string[] Every outcome, in the order they are listed. */
    const OUTCOMES = ['new', 'conflict', 'changed', 'unmatched', 'existing', 'skipped'];

    /** @var string[] Statuses in which the audit has finished, so its rows are complete and settled. */
    const COMPLETE_STATUSES = ['audited', 'queued', 'imported'];

    /** @var int Days runs are kept; rows staff decided on are kept for good. */
    const KEEP_DAYS = 90;

    /** @var int Rows inserted per batch, so a large source is never held in memory all at once. */
    const INSERT_BATCH = 100;

    /**
     * Returns the logbook source of entries imported from a source.
     *
     * @param string $source imis or csv.
     * @return string
     */
    public static function entry_source(string $source): string {
        return $source === 'imis' ? entry::SOURCE_IMIS : entry::SOURCE_IMPORT;
    }

    /**
     * Audits a source now, creating a run and filling it in. Used for a quick source such as a CSV
     * file and for the nightly task; a slow source such as iMIS is better queued (see queue()).
     *
     * @param source $source The source.
     * @param string $memberid Only this member, by their ID in the source; '' for everyone.
     * @param int $requestedby The staff member running it; 0 for the nightly task.
     * @return \stdClass The run.
     * @throws \moodle_exception If the mapping is incomplete or the source cannot be read.
     */
    public static function run(source $source, string $memberid, int $requestedby): \stdClass {
        self::require_mapping();
        $run = self::create_run($source->get_name(), $memberid, $requestedby, 'audited');
        self::populate($run, $source, trim($memberid));
        return $run;
    }

    /**
     * Queues a background audit of iMIS for one member (or everyone), so a slow iMIS never holds up
     * the page. The run starts as 'auditing' and an adhoc task fills it in.
     *
     * @param string $memberid Only this member, by their iMIS ID; '' for everyone.
     * @param int $requestedby The staff member running it.
     * @return \stdClass The run, waiting to be audited.
     * @throws \moodle_exception If the mapping is incomplete.
     */
    public static function queue(string $memberid, int $requestedby): \stdClass {
        self::require_mapping();
        $run = self::create_run('imis', $memberid, $requestedby, 'auditing');
        $task = new \local_cpdlog\task\audit_run();
        $task->set_custom_data(['runid' => $run->id]);
        \core\task\manager::queue_adhoc_task($task);
        return $run;
    }

    /**
     * Fills in a queued iMIS run in the background, with the task timeout and one retry so a slow
     * page does not fail it. On failure the run is marked failed and the error re-thrown, so the
     * adhoc task retries.
     *
     * @param int $runid The run to audit.
     * @return int How many rows were audited.
     * @throws \moodle_exception If the mapping is incomplete or iMIS cannot be read.
     */
    public static function run_queued(int $runid): int {
        global $DB;
        self::require_mapping();
        $run = $DB->get_record(self::RUN_TABLE, ['id' => $runid], '*', MUST_EXIST);
        try {
            $source = new imis_iqa_source(connection::get(connection::TASK_TIMEOUT, 1));
            $audited = self::populate($run, $source, (string) ($run->memberid ?? ''));
            $DB->update_record(self::RUN_TABLE, (object) ['id' => $runid, 'status' => 'audited', 'timemodified' => time()]);
            return $audited;
        } catch (\Throwable $e) {
            // Any catchable failure marks the run failed so it never hangs on 'auditing'; the task
            // still rethrows, so Moodle records and retries it. A hard memory/time kill cannot be
            // caught here, which is why populate() now streams instead of loading everything at once.
            $DB->update_record(self::RUN_TABLE, (object) ['id' => $runid, 'status' => 'failed', 'timemodified' => time()]);
            throw $e;
        }
    }

    /**
     * How a background run ('auditing' or 'queued') is getting on, for the import page: how long it
     * has waited, and whether it looks stalled because the task runner (cron) is not running.
     *
     * A queued adhoc task is normally picked up within a minute. If the run's task is still due but
     * unrun after a few minutes, and no scheduled task has run recently either, cron is probably
     * not running, so the run will never finish on its own until it is.
     *
     * @param \stdClass $run A run whose status is 'auditing' or 'queued'.
     * @return \stdClass waiting (seconds waited), stalled (bool), lastcron (int epoch, or null).
     */
    public static function progress(\stdClass $run): \stdClass {
        global $DB;
        $now = time();
        $waiting = max(0, $now - (int) $run->timecreated);
        // The newest scheduled-task run time is a rough "when did cron last run at all".
        $lastcron = (int) $DB->get_field_sql('SELECT MAX(lastruntime) FROM {task_scheduled}');
        $lastcron = $lastcron > 0 ? $lastcron : null;
        // Is this run's own adhoc task still queued and due to run?
        $classname = '\\' . ($run->status === 'queued'
            ? \local_cpdlog\task\import_run::class
            : \local_cpdlog\task\audit_run::class);
        $pending = false;
        foreach ($DB->get_records('task_adhoc', ['classname' => $classname], '', 'id, customdata, nextruntime') as $task) {
            $data = json_decode((string) $task->customdata);
            if ($data && (int) ($data->runid ?? 0) === (int) $run->id) {
                $pending = (int) $task->nextruntime <= $now;
                break;
            }
        }
        $stalled = $pending && $waiting > 150 && ($lastcron === null || $now - $lastcron > 180);
        return (object) ['waiting' => $waiting, 'stalled' => $stalled, 'lastcron' => $lastcron];
    }

    /**
     * Throws when the import mapping is not complete enough to audit.
     *
     * @return void
     * @throws \moodle_exception If a required mapping column is not set.
     */
    private static function require_mapping(): void {
        if ($missing = mapping::get()->get_missing()) {
            throw new \moodle_exception('import:mappingincomplete', 'local_cpdlog', '', implode(', ', $missing));
        }
    }

    /**
     * Creates a run record.
     *
     * @param string $source imis or csv.
     * @param string $memberid The member audited, or '' for everyone.
     * @param int $requestedby The staff member running it; 0 for the nightly task.
     * @param string $status The run's starting status.
     * @return \stdClass The run, with its id.
     */
    private static function create_run(string $source, string $memberid, int $requestedby, string $status): \stdClass {
        global $DB;
        $now = time();
        $run = (object) [
            'source' => $source,
            'memberid' => trim($memberid) === '' ? null : trim($memberid),
            'status' => $status,
            'counts' => null,
            'requestedby' => $requestedby,
            'importedby' => 0,
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        $run->id = $DB->insert_record(self::RUN_TABLE, $run);
        return $run;
    }

    /**
     * Reads a source and records every candidate row against the run, with its outcome and counts.
     * Any rows already on the run are cleared first, so a retried audit does not double them.
     *
     * @param \stdClass $run The run to fill in.
     * @param source $source The source to read.
     * @param string $memberid Only this member, by their ID in the source; '' for everyone.
     * @return int How many rows were recorded.
     * @throws \moodle_exception If the source cannot be read.
     */
    private static function populate(\stdClass $run, source $source, string $memberid): int {
        global $DB;
        // A whole CPD history is large, so read it a row at a time and insert in batches, tallying
        // as we go, rather than holding every row and record in memory (which exhausted PHP's).
        raise_memory_limit(MEMORY_EXTRA);
        $mapping = mapping::get();
        $DB->delete_records(self::ROW_TABLE, ['runid' => $run->id]);
        $categories = [];
        foreach (category::get_records() as $category) {
            $categories[$category->get('shortname')] = (int) $category->get('id');
        }
        $auditor = new self($run, $categories);
        $counts = array_fill_keys(self::OUTCOMES, 0);
        $batch = [];
        $total = 0;
        foreach ($source->get_rows($memberid) as $row) {
            $mapped = $mapping->map($row);
            if ($memberid !== '' && $mapped->memberid !== $memberid) {
                continue;
            }
            foreach ($auditor->classify($mapped) as $record) {
                $counts[$record->outcome]++;
                $batch[] = $record;
                if (count($batch) >= self::INSERT_BATCH) {
                    $DB->insert_records(self::ROW_TABLE, $batch);
                    $total += count($batch);
                    $batch = [];
                }
            }
        }
        if ($batch) {
            $DB->insert_records(self::ROW_TABLE, $batch);
            $total += count($batch);
        }
        $run->counts = json_encode($counts);
        $DB->set_field(self::RUN_TABLE, 'counts', $run->counts, ['id' => $run->id]);
        self::prune();
        return $total;
    }

    /** @var \stdClass The run. */
    protected \stdClass $run;

    /** @var int[] Category ids by short name. */
    protected array $categories;

    /** @var array Users found, by member ID (null when none). */
    protected array $users = [];

    /** @var array[] Entries by user id, for spotting likely duplicates. */
    protected array $entries = [];

    /**
     * Creates an auditor for one run.
     *
     * @param \stdClass $run The run.
     * @param int[] $categories Category ids by short name.
     */
    protected function __construct(\stdClass $run, array $categories) {
        $this->run = $run;
        $this->categories = $categories;
    }

    /**
     * Classifies one mapped source row: one record per category with hours.
     *
     * @param \stdClass $mapped From mapping::map().
     * @return \stdClass[] Records for the row table.
     */
    protected function classify(\stdClass $mapped): array {
        global $DB;
        $base = [
            'runid' => $this->run->id,
            'memberid' => \core_text::substr($mapped->memberid, 0, 100) ?: null,
            'userid' => null,
            'categoryid' => null,
            'periodid' => null,
            'activitydate' => (int) $mapped->date,
            'hours' => 0,
            'title' => $mapped->title ?: null,
            'provider' => $mapped->provider ?: null,
            'description' => $mapped->description ?: null,
            'reason' => null,
            'matchentryid' => null,
            'decision' => null,
            'decidedby' => 0,
            'timedecided' => null,
            'entryid' => null,
            'timecreated' => $this->run->timecreated,
        ];
        $unmatched = fn(string $reason, string $rowkey = '') => [(object) array_merge($base, [
            'rowkey' => \core_text::substr($rowkey, 0, 255),
            'outcome' => 'unmatched',
            'reason' => $reason,
        ])];

        if ($mapped->key === '') {
            return $unmatched('nokey');
        }
        if ($mapped->date === null) {
            return $unmatched('baddate', $mapped->key);
        }
        // Records Moodle wrote to iMIS (decision 26) are never imported back.
        $pushedentry = $this->run->source === 'imis' ? pusher::find_pushed($mapped->key, $mapped->memberid) : null;
        if ($pushedentry || ($mapped->origin !== '' && $mapped->origin === payload::origin())) {
            // Linked to the member like any other row, so privacy requests and data deletion find it.
            $user = $pushedentry ? (object) ['id' => $DB->get_field(entry::TABLE, 'userid', ['id' => $pushedentry])]
                : $this->find_user($mapped->memberid);
            return [(object) array_merge($base, [
                'rowkey' => \core_text::substr($mapped->key, 0, 255),
                'userid' => $user && $user->id ? (int) $user->id : null,
                'outcome' => 'existing',
                'reason' => 'pushed',
                'matchentryid' => $pushedentry,
            ])];
        }
        if (!$mapped->hours) {
            return $unmatched('nohours', $mapped->key);
        }
        $user = $this->find_user($mapped->memberid);
        $period = entry_manager::find_period($mapped->date);

        $records = [];
        foreach ($mapped->hours as $shortname => $hours) {
            // A key is never shortened: two records, or two categories, would then share one.
            $rowkey = $mapped->key . '/' . $shortname;
            if (\core_text::strlen($rowkey) > 255) {
                return $unmatched('longkey', \core_text::substr($mapped->key, 0, 200) . '…');
            }
            $record = (object) array_merge($base, [
                'rowkey' => $rowkey,
                'hours' => $hours,
                'outcome' => 'new',
            ]);
            $record->userid = $user ? (int) $user->id : null;
            $record->categoryid = $this->categories[$shortname] ?? null;
            $record->periodid = $period ? (int) $period->get('id') : null;
            $this->decide($record);
            $records[] = $record;
        }
        return $records;
    }

    /**
     * Works out a candidate entry's outcome.
     *
     * @param \stdClass $record The record, outcome new until shown otherwise.
     */
    protected function decide(\stdClass $record): void {
        global $DB;
        if ($record->hours > entry::MAX_HOURS) {
            // Too large for the hours column too, so it is not kept.
            $record->outcome = 'unmatched';
            $record->reason = 'badhours';
            $record->hours = 0;
            return;
        }
        $existing = $DB->get_record(entry::TABLE, [
            'source' => self::entry_source($this->run->source),
            'externalref' => $record->rowkey,
        ]);
        if ($existing) {
            $record->matchentryid = (int) $existing->id;
            $same = (int) $existing->userid === (int) $record->userid
                && (int) $existing->categoryid === (int) $record->categoryid
                && self::day($existing->activitydate) === self::day($record->activitydate)
                && abs((float) $existing->hours - (float) $record->hours) < 0.005
                // A blank title or provider was imported as a default, so only a given one is compared.
                && ((string) $record->title === '' || $record->title === $existing->activityname)
                && ((string) $record->provider === '' || $record->provider === $existing->provider)
                && (string) $record->description === (string) $existing->description;
            $record->outcome = $same ? 'existing' : 'changed';
            return;
        }
        $required = ['nomember' => $record->userid, 'nocategory' => $record->categoryid, 'noperiod' => $record->periodid];
        foreach ($required as $reason => $value) {
            if ($value === null) {
                $record->outcome = 'unmatched';
                $record->reason = $reason;
                return;
            }
        }
        if (self::blocked_by_deletion($record->userid, $record->activitydate)) {
            $record->outcome = 'unmatched';
            $record->reason = 'deleted';
            return;
        }
        $skipped = $DB->record_exists_sql(
            'SELECT 1 FROM {' . self::ROW_TABLE . '} r JOIN {' . self::RUN_TABLE . '} u ON u.id = r.runid
              WHERE r.rowkey = :rowkey AND r.decision = :skip AND u.source = :source',
            ['rowkey' => $record->rowkey, 'skip' => 'skip', 'source' => $this->run->source]
        );
        if ($skipped) {
            $record->outcome = 'skipped';
            return;
        }
        foreach ($this->entries_for($record->userid) as $entry) {
            // Entries released from course completions keep the time of day, so days are compared.
            if (
                self::day($entry->activitydate) === self::day($record->activitydate)
                && (int) $entry->categoryid === (int) $record->categoryid
                && abs((float) $entry->hours - (float) $record->hours) < 0.005
            ) {
                $record->outcome = 'conflict';
                $record->matchentryid = (int) $entry->id;
                return;
            }
        }
    }

    /**
     * Returns the calendar day a time falls on, in the site timezone.
     *
     * @param int|string $time The time.
     * @return string YYYY-MM-DD.
     */
    protected static function day($time): string {
        return (new \DateTimeImmutable('@' . (int) $time))->setTimezone(\core_date::get_server_timezone_object())->format('Y-m-d');
    }

    /**
     * Finds the Moodle user a source member ID belongs to, as the import setting says to match them.
     *
     * @param string $memberid The member ID.
     * @return \stdClass|null
     */
    protected function find_user(string $memberid): ?\stdClass {
        if (!array_key_exists($memberid, $this->users)) {
            $match = (string) get_config('local_cpdlog', 'importmatch');
            $this->users[$memberid] = in_array($match, ['idnumber', 'username', 'email'], true)
                ? connection::find_user_by($match, $memberid)
                : connection::find_user($memberid);
        }
        return $this->users[$memberid];
    }

    /**
     * Returns a member's entries that count or may count: not rejected or reversed.
     *
     * @param int $userid The member.
     * @return \stdClass[]
     */
    protected function entries_for(int $userid): array {
        global $DB;
        if (!isset($this->entries[$userid])) {
            [$insql, $params] = $DB->get_in_or_equal(
                [entry::STATUS_REJECTED, entry::STATUS_REVERSED],
                SQL_PARAMS_NAMED,
                'status',
                false
            );
            $this->entries[$userid] = $DB->get_records_select(
                entry::TABLE,
                "userid = :userid AND status {$insql}",
                $params + ['userid' => $userid],
                '',
                'id, activitydate, categoryid, hours'
            );
        }
        return $this->entries[$userid];
    }

    /**
     * Whether a deletion of the member's CPD data is queued, or ran after this activity, so the
     * history must not come back.
     *
     * @param int $userid The member.
     * @param int $activitydate The activity's date.
     * @return bool
     */
    public static function blocked_by_deletion(int $userid, int $activitydate): bool {
        global $DB;
        $select = 'userid = :userid AND (status = :queued OR (status = :done AND timecompleted >= :date))';
        return $DB->record_exists_select(data_deleter::TABLE, $select, [
            'userid' => $userid,
            'queued' => data_deleter::STATUS_QUEUED,
            'done' => data_deleter::STATUS_DONE,
            'date' => $activitydate,
        ]);
    }

    /**
     * Deletes runs older than the keeping period, except rows staff decided on and their runs.
     */
    public static function prune(): void {
        global $DB;
        $cutoff = time() - self::KEEP_DAYS * DAYSECS;
        $old = $DB->get_fieldset_select(self::RUN_TABLE, 'id', 'timecreated < :cutoff', ['cutoff' => $cutoff]);
        if (!$old) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($old, SQL_PARAMS_NAMED);
        $DB->delete_records_select(self::ROW_TABLE, "runid {$insql} AND decision IS NULL", $params);
        $DB->delete_records_select(
            self::RUN_TABLE,
            "id {$insql} AND NOT EXISTS (SELECT 1 FROM {" . self::ROW_TABLE . "} r WHERE r.runid = {" . self::RUN_TABLE . "}.id)",
            $params
        );
    }
}
