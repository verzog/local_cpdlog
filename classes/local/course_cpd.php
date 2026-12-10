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
 * Releases course completions to members' CPD logbooks, as staff choose.
 *
 * @package    local_cpdlog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_cpdlog\local;

use core_customfield\category_controller;
use core_customfield\field_controller;
use local_cpdlog\event\entry_created;
use local_cpdlog\event\entry_approved;
use local_cpdlog\persistent\category;
use local_cpdlog\persistent\entry;

/**
 * Releases course completions to members' CPD logbooks, as staff choose.
 *
 * A course may award CPD in several categories at once. Each enabled CPD category has its own
 * "CPD hours" course custom field, such as "CPD hours (Educational Activities)"; a course awards
 * that category's CPD when its field is above zero. So one course can award, for example, 16 hours
 * in Educational Activities, 4 in Reviewing Performance and 12 in Measuring Outcomes. Hours above
 * the site's maximum per entry are capped at it, per category.
 *
 * Nothing is added automatically (decision 21). Members who complete such a course wait on the
 * course's release checklist until an approver releases them, which adds one approved entry per
 * awarded category at the completion date with the approver as its reviewer, or excludes them, which
 * keeps them out until someone releases them later. local_cpdlog_completion records each decision,
 * so a completion is released at most once. Completions are held back while a deletion of the
 * member's CPD data is queued, or if they happened before one ran, and wait while no open reporting
 * period covers their date. Approvers get a notice when new completions are waiting. The setting
 * local_cpdlog/completionenabled switches it all off.
 *
 * The "CPD hours" fields belong to the "CPD logbook" course custom field category. There is one per
 * enabled CPD category, keyed by the category's id so a rename never loses a course's value, and they
 * only ever grow: a category is disabled, never deleted, so its field is kept but stops awarding.
 */
final class course_cpd
{
    /** @var string The log of completions that created an entry. */
    const TABLE = 'local_cpdlog_completion';

    /** @var string Prefix of the per-category "CPD hours" course custom field short names, then the category id. */
    const FIELD_PREFIX = 'cpdlog_hours_c';

    /** @var string A completion released to the member's logbook as an approved entry. */
    const STATUS_RELEASED = 'released';

    /** @var string A completion staff chose not to release; it can still be released later. */
    const STATUS_EXCLUDED = 'excluded';

    /**
     * Whether completions create entries.
     *
     * The setting defaults to on; until an administrator saves it, it is unset, which counts as on.
     *
     * @return bool
     */
    public static function is_enabled(): bool {
        $enabled = get_config('local_cpdlog', 'completionenabled');
        return $enabled === false || (bool) $enabled;
    }

    /**
     * Returns the course custom field handler.
     *
     * @return \core_course\customfield\course_handler
     */
    private static function handler(): \core_course\customfield\course_handler {
        return \core_course\customfield\course_handler::create();
    }

    /**
     * Returns one course custom field by its short name, if it exists.
     *
     * @param string $shortname The field short name.
     * @return field_controller|null
     */
    public static function get_field(string $shortname): ?field_controller {
        foreach (self::handler()->get_categories_with_fields() as $category) {
            foreach ($category->get_fields() as $field) {
                if ($field->get('shortname') === $shortname) {
                    return $field;
                }
            }
        }
        return null;
    }

    /**
     * Returns the short name of a category's "CPD hours" course custom field.
     *
     * @param category $category The CPD category.
     * @return string
     */
    public static function field_shortname(category $category): string {
        return self::FIELD_PREFIX . (int) $category->get('id');
    }

    /**
     * Returns the "CPD hours" course custom fields, one per category, keyed by CPD category id.
     *
     * @return field_controller[]
     */
    public static function get_hours_fields(): array {
        $fields = [];
        $pattern = '/^' . preg_quote(self::FIELD_PREFIX, '/') . '(\d+)$/';
        foreach (self::handler()->get_categories_with_fields() as $category) {
            foreach ($category->get_fields() as $field) {
                if (preg_match($pattern, (string) $field->get('shortname'), $match)) {
                    $fields[(int) $match[1]] = $field;
                }
            }
        }
        return $fields;
    }

    /**
     * Returns the ids of the enabled categories' "CPD hours" course custom fields, for finding
     * courses that award CPD. Disabled categories' fields are left out, as they award nothing.
     *
     * @return int[]
     */
    public static function hours_field_ids(): array {
        $enabled = array_map('intval', array_keys(category::get_records(['enabled' => 1], 'id')));
        $ids = [];
        foreach (self::get_hours_fields() as $categoryid => $field) {
            if (in_array($categoryid, $enabled, true)) {
                $ids[] = (int) $field->get('id');
            }
        }
        return $ids;
    }

    /**
     * Creates the "CPD logbook" course custom field category if it is missing, and a "CPD hours"
     * field for every enabled CPD category.
     *
     * Safe to run more than once.
     */
    public static function setup_fields(): void {
        $handler = self::handler();
        $found = false;
        foreach ($handler->get_categories_with_fields() as $cfcategory) {
            if ($cfcategory->get('name') === get_string('pluginname', 'local_cpdlog')) {
                $found = true;
            }
        }
        if (!$found) {
            $handler->create_category(get_string('pluginname', 'local_cpdlog'));
        }
        self::sync_fields();
    }

    /**
     * Creates a "CPD hours" field for any enabled CPD category that has none, and keeps each field's
     * name in step with its category. Called after CPD categories are added, renamed or enabled.
     *
     * Fields of disabled categories are kept, so no course loses a value and no field is reused.
     */
    public static function sync_fields(): void {
        $handler = self::handler();
        $cfcategoryid = null;
        foreach ($handler->get_categories_with_fields() as $cfcategory) {
            if ($cfcategory->get('name') === get_string('pluginname', 'local_cpdlog')) {
                $cfcategoryid = (int) $cfcategory->get('id');
            }
        }
        if ($cfcategoryid === null) {
            return;
        }
        $cfcategory = category_controller::create($cfcategoryid);
        $fields = self::get_hours_fields();
        foreach (category::get_records(['enabled' => 1], 'sortorder') as $category) {
            $name = get_string('coursefield:hoursfor', 'local_cpdlog', str_replace(["\r", "\n"], ' ', $category->get('name')));
            $existing = $fields[(int) $category->get('id')] ?? null;
            if ($existing) {
                if ($existing->get('name') !== $name) {
                    $existing->set('name', $name);
                    $existing->save();
                }
            } else {
                self::create_hours_field($cfcategory, $category, $name);
            }
        }
    }

    /**
     * Removes every "CPD hours" field, with every course's values, and the "CPD logbook" field
     * category if it is then empty. Used when the plugin is uninstalled.
     */
    public static function remove_fields(): void {
        $handler = self::handler();
        foreach (self::get_hours_fields() as $field) {
            $handler->delete_field_configuration($field);
        }
        foreach ($handler->get_categories_with_fields() as $cfcategory) {
            if ($cfcategory->get('name') === get_string('pluginname', 'local_cpdlog') && !$cfcategory->get_fields()) {
                $handler->delete_category($cfcategory);
            }
        }
    }

    /**
     * Creates one "CPD hours" course custom field for a CPD category.
     *
     * @param category_controller $cfcategory The "CPD logbook" custom field category.
     * @param category $category The CPD category the field awards.
     * @param string $name The field's display name.
     */
    private static function create_hours_field(category_controller $cfcategory, category $category, string $name): void {
        $field = field_controller::create(0, (object) ['type' => 'number'], $cfcategory);
        $cfcategory->get_handler()->save_field_configuration($field, (object) [
            'name' => $name,
            'shortname' => self::field_shortname($category),
            'description' => get_string('coursefield:hoursfor_desc', 'local_cpdlog'),
            'descriptionformat' => FORMAT_HTML,
            // Locked, so only users who may change locked fields (managers) set them; shown on course listings.
            'configdata' => [
                'required' => 0,
                'uniquevalues' => 0,
                'locked' => 1,
                'visibility' => 2,
                'defaultvalue' => '',
                'minimumvalue' => '0',
                'maximumvalue' => '',
                'decimalplaces' => 2,
                'display' => '{value}',
                'displaywhenzero' => 0,
            ],
        ]);
    }

    /**
     * Returns the CPD a course awards, one entry per enabled category whose hours are above zero.
     *
     * @param int $courseid The course.
     * @return \stdClass[] One per awarded category, in category order: category (an enabled category)
     *                     and hours (float, capped at the site maximum). Empty when the course awards none.
     */
    public static function get_course_awards(int $courseid): array {
        $fields = self::get_hours_fields();
        if (!$fields) {
            return [];
        }
        $categorybyfield = [];
        foreach ($fields as $categoryid => $field) {
            $categorybyfield[(int) $field->get('id')] = $categoryid;
        }
        $max = entry_manager::get_max_hours();
        $awards = [];
        foreach (self::handler()->get_instance_data($courseid, true) as $data) {
            $fieldid = (int) $data->get_field()->get('id');
            if (!isset($categorybyfield[$fieldid])) {
                continue;
            }
            $hours = round((float) $data->get_value(), 2);
            if ($hours < 0.01) {
                continue;
            }
            $category = category::get_record(['id' => $categorybyfield[$fieldid], 'enabled' => 1]);
            if (!$category) {
                continue;
            }
            // No more than an entry may claim, as for entries members log.
            $awards[] = (object) ['category' => $category, 'hours' => min($hours, $max)];
        }
        usort($awards, static fn($a, $b) => $a->category->get('sortorder') <=> $b->category->get('sortorder'));
        return $awards;
    }

    /**
     * Returns the completions of a course that wait to be released or excluded.
     *
     * Members whose CPD data deletion is queued, or ran after they completed, are left out.
     *
     * @param int $courseid The course.
     * @return \stdClass[] One per member: userid, timecompleted, the user name fields, and releasable
     *                     (whether an open reporting period covers the completion date).
     */
    public static function get_waiting(int $courseid): array {
        global $DB;
        $names = \core_user\fields::for_name()->get_sql('u', true);
        $sql = "SELECT cc.userid, cc.timecompleted, u.email {$names->selects}
                  FROM {course_completions} cc
                  JOIN {user} u ON u.id = cc.userid AND u.deleted = 0
                 WHERE cc.course = :courseid AND cc.timecompleted > 0
                   AND NOT EXISTS (SELECT 1 FROM {" . self::TABLE . "} l WHERE l.userid = cc.userid AND l.courseid = cc.course)
                   AND NOT EXISTS (SELECT 1 FROM {" . data_deleter::TABLE . "} x
                                    WHERE x.userid = cc.userid
                                      AND (x.status = :queued OR (x.status = :done AND x.timecompleted >= cc.timecompleted)))
              ORDER BY u.lastname, u.firstname, u.id";
        $params = $names->params + [
            'courseid' => $courseid,
            'queued' => data_deleter::STATUS_QUEUED,
            'done' => data_deleter::STATUS_DONE,
        ];
        $waiting = $DB->get_records_sql($sql, $params);
        foreach ($waiting as $row) {
            $period = entry_manager::find_period((int) $row->timecompleted);
            $row->releasable = $period && !$period->is_closed();
        }
        return $waiting;
    }

    /**
     * Returns the members excluded from a course's CPD, with who excluded them.
     *
     * @param int $courseid The course.
     * @return \stdClass[] One per member: userid, timecompleted, timemodified, the member's name fields,
     *                     and the staff member's name fields prefixed "staff".
     */
    public static function get_excluded(int $courseid): array {
        global $DB;
        $names = \core_user\fields::for_name();
        $member = $names->get_sql('u', true);
        $staff = $names->get_sql('s', true, 'staff', 'staffid', false);
        $sql = "SELECT l.userid, l.timecompleted, l.timemodified, u.email {$member->selects}, {$staff->selects}
                  FROM {" . self::TABLE . "} l
                  JOIN {user} u ON u.id = l.userid
             LEFT JOIN {user} s ON s.id = l.actionedby
                 WHERE l.courseid = :courseid AND l.status = :excluded
              ORDER BY u.lastname, u.firstname, u.id";
        return $DB->get_records_sql($sql, $member->params + $staff->params + [
            'courseid' => $courseid,
            'excluded' => self::STATUS_EXCLUDED,
        ]);
    }

    /**
     * Counts each course's completions waiting to be released, for the courses that award CPD.
     *
     * @return int[] Counts keyed by course id; courses with none waiting are left out.
     */
    public static function count_waiting(): array {
        global $DB;
        $fieldids = self::hours_field_ids();
        if (!$fieldids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($fieldids, SQL_PARAMS_NAMED, 'field');
        $sql = 'SELECT cc.course, COUNT(1) AS waiting
                  FROM {course_completions} cc
                  JOIN {user} u ON u.id = cc.userid AND u.deleted = 0
                 WHERE cc.timecompleted > 0
                   AND EXISTS (SELECT 1 FROM {customfield_data} d
                                WHERE d.instanceid = cc.course AND d.fieldid ' . $insql . ' AND d.decvalue > 0)
                   AND NOT EXISTS (SELECT 1 FROM {' . self::TABLE . '} l WHERE l.userid = cc.userid AND l.courseid = cc.course)
                   AND NOT EXISTS (SELECT 1 FROM {' . data_deleter::TABLE . '} x
                                    WHERE x.userid = cc.userid
                                      AND (x.status = :queued OR (x.status = :done AND x.timecompleted >= cc.timecompleted)))
              GROUP BY cc.course';
        $params += ['queued' => data_deleter::STATUS_QUEUED, 'done' => data_deleter::STATUS_DONE];
        return array_map('intval', $DB->get_records_sql_menu($sql, $params));
    }

    /**
     * Releases a member's completion of a course to their logbook as an approved entry per awarded
     * category.
     *
     * The staff member releasing it is recorded as each entry's reviewer, and the member is told. Runs
     * under the per-member lock that queuing a deletion of their CPD data takes. A member excluded
     * earlier can be released. Each category's entry is keyed by the category, so a category added to
     * the course after an earlier release is never a reason to import its hours twice.
     *
     * @param int $userid The member.
     * @param int $courseid The course.
     * @param int $staffid The staff member releasing it.
     * @return string What happened: released, exists (already released), or skipped (no completion,
     *                no CPD for the course, switched off, blocked by a deletion, or no open period).
     */
    public static function release(int $userid, int $courseid, int $staffid): string {
        global $DB;
        if (!self::is_enabled()) {
            return 'skipped';
        }
        $awards = self::get_course_awards($courseid);
        $timecompleted = (int) $DB->get_field('course_completions', 'timecompleted', ['userid' => $userid, 'course' => $courseid]);
        if (!$awards || !$timecompleted) {
            return 'skipped';
        }
        $lock = \core\lock\lock_config::get_lock_factory(data_deleter::LOCK_TYPE)
            ->get_lock(data_deleter::lock_key($userid), 5);
        if (!$lock) {
            return 'skipped';
        }
        $created = [];
        $releasedawards = [];
        try {
            $log = $DB->get_record(self::TABLE, ['userid' => $userid, 'courseid' => $courseid]);
            if ($log && $log->status === self::STATUS_RELEASED) {
                return 'exists';
            }
            if (self::blocked_by_deletion($userid, $timecompleted)) {
                return 'skipped';
            }
            // Entries in a closed period cannot be changed, so the completion waits until it reopens.
            $period = entry_manager::find_period($timecompleted);
            if (!$period || $period->is_closed()) {
                return 'skipped';
            }
            $course = $DB->get_record('course', ['id' => $courseid], 'id, fullname', MUST_EXIST);

            $now = time();
            $firstentryid = null;
            $transaction = $DB->start_delegated_transaction();
            foreach ($awards as $award) {
                $ref = 'completion:' . $courseid . ':' . $userid . ':c' . (int) $award->category->get('id');
                $existingid = $DB->get_field(entry::TABLE, 'id', [
                    'source' => entry::SOURCE_MOODLE,
                    'externalref' => $ref,
                ], IGNORE_MISSING);
                if ($existingid) {
                    $firstentryid = $firstentryid ?? (int) $existingid;
                    continue;
                }
                $entry = (new entry(0, (object) [
                    'userid' => $userid,
                    'categoryid' => $award->category->get('id'),
                    'periodid' => $period->get('id'),
                    'courseid' => $courseid,
                    'coursename' => $course->fullname,
                    'hours' => $award->hours,
                    'activitydate' => $timecompleted,
                    'description' => get_string('coursecompleted:description', 'local_cpdlog', $course->fullname),
                    'descriptionformat' => FORMAT_PLAIN,
                    'status' => entry::STATUS_APPROVED,
                    'source' => entry::SOURCE_MOODLE,
                    'externalref' => $ref,
                    'timesubmitted' => $now,
                    'reviewedby' => $staffid,
                    'timereviewed' => $now,
                ]))->create();
                $created[] = $entry;
                $releasedawards[] = $award;
                $firstentryid = $firstentryid ?? (int) $entry->get('id');
            }
            $record = (object) [
                'userid' => $userid,
                'courseid' => $courseid,
                'entryid' => $firstentryid,
                'status' => self::STATUS_RELEASED,
                'timecompleted' => $timecompleted,
                'actionedby' => $staffid,
                'timemodified' => $now,
            ];
            if ($log) {
                $record->id = $log->id;
                $DB->update_record(self::TABLE, $record);
            } else {
                $record->timecreated = $now;
                $DB->insert_record(self::TABLE, $record);
            }
            foreach ($created as $entry) {
                entry_created::create_from_entry($entry)->trigger();
                entry_approved::create_from_entry($entry)->trigger();
            }
            $transaction->allow_commit();
        } finally {
            $lock->release();
        }
        if ($created) {
            // One notice per release, listing every category awarded, not one per category.
            notifier::course_cpd_released($userid, $course, $timecompleted, $releasedawards);
        }
        return $created ? 'released' : 'exists';
    }

    /**
     * Excludes a member's completion of a course, so it is not released; it can be released later.
     *
     * @param int $userid The member.
     * @param int $courseid The course.
     * @param int $staffid The staff member excluding it.
     * @return bool Whether it was excluded; false if already released or excluded, or not completed.
     */
    public static function exclude(int $userid, int $courseid, int $staffid): bool {
        global $DB;
        $timecompleted = (int) $DB->get_field('course_completions', 'timecompleted', ['userid' => $userid, 'course' => $courseid]);
        if (!$timecompleted || $DB->record_exists(self::TABLE, ['userid' => $userid, 'courseid' => $courseid])) {
            return false;
        }
        $now = time();
        $DB->insert_record(self::TABLE, (object) [
            'userid' => $userid,
            'courseid' => $courseid,
            'entryid' => null,
            'status' => self::STATUS_EXCLUDED,
            'timecompleted' => $timecompleted,
            'actionedby' => $staffid,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        return true;
    }

    /**
     * Whether a deletion of the member's CPD data is queued, or ran after this completion.
     *
     * @param int $userid The member.
     * @param int $timecompleted When the course was completed.
     * @return bool
     */
    private static function blocked_by_deletion(int $userid, int $timecompleted): bool {
        global $DB;
        $select = 'userid = :userid AND (status = :queued OR (status = :done AND timecompleted >= :completed))';
        return $DB->record_exists_select(data_deleter::TABLE, $select, [
            'userid' => $userid,
            'queued' => data_deleter::STATUS_QUEUED,
            'done' => data_deleter::STATUS_DONE,
            'completed' => $timecompleted,
        ]);
    }

    /**
     * Migrates the old single "CPD hours" and "CPD category" course fields to one "CPD hours" field
     * per category. Each course that set hours above zero keeps them in its chosen category, or in the
     * configured default category when none was chosen or it is disabled. The old fields are removed.
     */
    public static function migrate_single_category(): void {
        global $DB;
        $handler = self::handler();
        $oldhours = self::get_field('cpdlog_hours');
        $oldcategory = self::get_field('cpdlog_category');
        // Create the new per-category fields before moving values into them.
        self::setup_fields();
        if ($oldhours) {
            foreach ($DB->get_records('customfield_data', ['fieldid' => $oldhours->get('id')]) as $data) {
                $hours = round((float) $data->decvalue, 2);
                if ($hours < 0.01) {
                    continue;
                }
                $category = self::migrate_category_for((int) $data->instanceid, $oldcategory);
                if ($category) {
                    // The field is created on demand for a disabled category too, so no hours are lost.
                    self::set_course_hours((int) $data->instanceid, self::ensure_hours_field($category), $hours);
                }
            }
        }
        foreach ([$oldhours, $oldcategory] as $field) {
            if ($field) {
                $handler->delete_field_configuration($field);
            }
        }
    }

    /**
     * Returns a category's "CPD hours" course custom field, creating it if it does not exist yet,
     * even for a disabled category. Used so migration never drops a course's configured hours.
     *
     * @param category $category The CPD category.
     * @return field_controller
     */
    private static function ensure_hours_field(category $category): field_controller {
        $fields = self::get_hours_fields();
        $id = (int) $category->get('id');
        if (isset($fields[$id])) {
            return $fields[$id];
        }
        $handler = self::handler();
        $cfcategoryid = null;
        foreach ($handler->get_categories_with_fields() as $cfcategory) {
            if ($cfcategory->get('name') === get_string('pluginname', 'local_cpdlog')) {
                $cfcategoryid = (int) $cfcategory->get('id');
            }
        }
        $cfcategoryid = $cfcategoryid ?? $handler->create_category(get_string('pluginname', 'local_cpdlog'));
        $name = get_string('coursefield:hoursfor', 'local_cpdlog', str_replace(["\r", "\n"], ' ', $category->get('name')));
        self::create_hours_field(category_controller::create($cfcategoryid), $category, $name);
        return self::get_hours_fields()[$id];
    }

    /**
     * Works out which category a course's old single award belonged to, during migration.
     *
     * @param int $courseid The course.
     * @param field_controller|null $oldcategory The old "CPD category" select field, if any.
     * @return category|null The course's chosen category (even if now disabled), else the default or
     *                       first enabled, else any category; null only if none exist at all.
     */
    private static function migrate_category_for(int $courseid, ?field_controller $oldcategory): ?category {
        $shortname = '';
        if ($oldcategory) {
            foreach (self::handler()->get_instance_data($courseid, true) as $data) {
                if ((int) $data->get_field()->get('id') === (int) $oldcategory->get('id')) {
                    if (preg_match('/\(([^()]+)\)$/', (string) $data->export_value(), $match)) {
                        $shortname = $match[1];
                    }
                }
            }
        }
        // The course's own choice wins, even if the category is now disabled, so its hours are kept.
        if ($shortname !== '' && ($category = category::get_record(['shortname' => $shortname]))) {
            return $category;
        }
        $default = (string) get_config('local_cpdlog', 'completioncategory');
        foreach ([$default, 'EA'] as $candidate) {
            if ($candidate !== '' && ($category = category::get_record(['shortname' => $candidate, 'enabled' => 1]))) {
                return $category;
            }
        }
        $enabled = category::get_records(['enabled' => 1], 'sortorder', 'ASC', 0, 1);
        if ($enabled) {
            return reset($enabled);
        }
        // No category is enabled: keep the hours against any category, so re-enabling one restores them.
        $any = category::get_records([], 'sortorder', 'ASC', 0, 1);
        return $any ? reset($any) : null;
    }

    /**
     * Sets a course's value for one "CPD hours" custom field, during migration.
     *
     * @param int $courseid The course.
     * @param field_controller $field The field.
     * @param float $hours The hours to store.
     */
    private static function set_course_hours(int $courseid, field_controller $field, float $hours): void {
        foreach (self::handler()->get_instance_data($courseid, true) as $data) {
            if ((int) $data->get_field()->get('id') === (int) $field->get('id')) {
                // A field the course has no value for yet comes back without these, so set them to save.
                $data->set('instanceid', $courseid);
                $data->set('contextid', \context_course::instance($courseid)->id);
                $data->set('value', (string) $hours);
                $data->set('decvalue', $hours);
                $data->save();
                return;
            }
        }
    }

    /**
     * Tells approvers which courses have completions waiting to be released, when new ones arrived.
     *
     * Sends nothing unless a completion waiting now was completed since the last notice, so staff
     * are not reminded every day about the same people.
     *
     * @param int|null $now The time to work from; now if null.
     * @return int How many approvers were told.
     */
    public static function notify_waiting(?int $now = null): int {
        global $DB;
        $now = $now ?? time();
        if (!self::is_enabled()) {
            return 0;
        }
        $since = (int) get_config('local_cpdlog', 'completionnoticetime');
        $waiting = self::count_waiting();
        if (!$waiting) {
            set_config('completionnoticetime', $now, 'local_cpdlog');
            return 0;
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($waiting), SQL_PARAMS_NAMED);
        $select = "course {$insql} AND timecompleted > :since
                   AND NOT EXISTS (SELECT 1 FROM {" . self::TABLE . "} l
                                    WHERE l.userid = {course_completions}.userid AND l.courseid = {course_completions}.course)";
        if (!$DB->record_exists_select('course_completions', $select, $params + ['since' => $since])) {
            return 0;
        }
        $courses = $DB->get_records_list('course', 'id', array_keys($waiting), 'fullname', 'id, fullname');
        $told = notifier::completions_waiting($courses, $waiting);
        set_config('completionnoticetime', $now, 'local_cpdlog');
        return $told;
    }
}
