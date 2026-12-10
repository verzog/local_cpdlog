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
 * Tests for releasing course completions to CPD logbooks.
 *
 * @package    local_cpdlog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_cpdlog\local;

use core_customfield\field_controller;
use local_cpdlog\persistent\category;
use local_cpdlog\persistent\entry;
use local_cpdlog\task\notify_completions_waiting;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for releasing course completions to CPD logbooks.
 */
#[CoversClass(course_cpd::class)]
#[CoversClass(notify_completions_waiting::class)]
final class course_cpd_test extends \advanced_testcase
{
    /** @var \stdClass A member. */
    private \stdClass $member;

    /** @var \stdClass An approver. */
    private \stdClass $approver;

    /**
     * Returns a timestamp in Sydney.
     *
     * @param string $datetime A date and time.
     * @return int
     */
    private static function sydney(string $datetime): int {
        return (new \DateTimeImmutable($datetime, new \DateTimeZone('Australia/Sydney')))->getTimestamp();
    }

    /**
     * Sets up the 2026 period, a member and an approver.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        $this->setTimezone('Australia/Sydney');
        $CFG->enablecompletion = 1;
        $this->getDataGenerator()->get_plugin_generator('local_cpdlog')
            ->create_period(['name' => '2026', 'firstday' => '01/01/2026', 'lastday' => '31/12/2026']);
        $this->member = $this->getDataGenerator()->create_user();
        $this->approver = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('local/cpdlog:approve', CAP_ALLOW, $roleid, \context_system::instance());
        role_assign($roleid, $this->approver->id, \context_system::instance());
    }

    /**
     * Returns the "CPD hours" course custom field of a CPD category.
     *
     * @param string $shortname The CPD category short name.
     * @return field_controller
     */
    private static function hours_field(string $shortname): field_controller {
        $category = category::get_record(['shortname' => $shortname]);
        return course_cpd::get_field(course_cpd::field_shortname($category));
    }

    /**
     * Creates a course that awards CPD, one category at a time.
     *
     * @param array $hours Hours by CPD category short name, such as ['EA' => 16, 'RP' => 4, 'MO' => 12].
     * @return \stdClass
     */
    private function create_cpd_course(array $hours = []): \stdClass {
        // The fields are locked, so only someone who may change locked fields (here the admin) sets them.
        $this->setAdminUser();
        $record = ['fullname' => 'Dermoscopy basics', 'enablecompletion' => 1];
        foreach ($hours as $shortname => $value) {
            $category = category::get_record(['shortname' => $shortname]);
            $record['customfield_' . course_cpd::field_shortname($category)] = $value;
        }
        return $this->getDataGenerator()->create_course($record);
    }

    /**
     * Records a course completion directly, as on a site that had it before the logbook.
     *
     * @param int $courseid The course.
     * @param int $time When it was completed.
     * @param int|null $userid The member; default the test member.
     */
    private function insert_completion(int $courseid, int $time, ?int $userid = null): void {
        global $DB;
        $DB->insert_record('course_completions', (object) [
            'userid' => $userid ?? $this->member->id,
            'course' => $courseid,
            'timeenrolled' => 0,
            'timestarted' => 0,
            'timecompleted' => $time,
        ]);
    }

    /**
     * Returns the member's single entry for a course; fails if there is more than one.
     *
     * @param int $courseid The course.
     * @return entry|false
     */
    private function entry_for(int $courseid) {
        return entry::get_record(['userid' => $this->member->id, 'courseid' => $courseid]);
    }

    /**
     * Returns the member's entries for a course, keyed by category short name.
     *
     * @param int $courseid The course.
     * @return float[] Hours by category short name.
     */
    private function hours_by_category(int $courseid): array {
        $hours = [];
        foreach (entry::get_records(['userid' => $this->member->id, 'courseid' => $courseid]) as $entry) {
            $hours[(new category($entry->get('categoryid')))->get('shortname')] = (float) $entry->get('hours');
        }
        return $hours;
    }

    /**
     * Installing creates one locked "CPD hours" number field per CPD category, named after it; a new
     * category gets its own field and a renamed one keeps it, renamed to match.
     */
    public function test_fields(): void {
        $fields = course_cpd::get_hours_fields();
        $this->assertCount(3, $fields);
        $ea = self::hours_field('EA');
        $this->assertSame('number', $ea->get('type'));
        $this->assertEquals(1, $ea->get_configdata_property('locked'));
        $this->assertSame('CPD hours (Educational activities)', $ea->get('name'));

        // A new category gets its own field; a renamed category's field is renamed.
        $generated = new category(0, (object) ['name' => 'Clinical audit', 'shortname' => 'CA', 'sortorder' => -1]);
        $generated->create();
        $this->assertCount(4, course_cpd::get_hours_fields());
        $this->assertSame('CPD hours (Clinical audit)', self::hours_field('CA')->get('name'));
        $rp = category::get_record(['shortname' => 'RP']);
        $rp->set('name', 'Reviewing practice');
        $rp->update();
        $this->assertSame('CPD hours (Reviewing practice)', self::hours_field('RP')->get('name'));

        // Running set-up again changes nothing.
        course_cpd::setup_fields();
        $this->assertCount(4, course_cpd::get_hours_fields());
    }

    /**
     * A course's awards are the categories whose hours are above zero, in category order; a disabled
     * category stops awarding, and a zero or unset field awards nothing.
     */
    public function test_get_course_awards(): void {
        $course = $this->create_cpd_course(['EA' => 16, 'RP' => 4, 'MO' => 12]);
        $awards = course_cpd::get_course_awards((int) $course->id);
        $this->assertSame(['EA', 'RP', 'MO'], array_map(fn($a) => $a->category->get('shortname'), $awards));
        $byshort = array_combine(
            array_map(fn($a) => $a->category->get('shortname'), $awards),
            array_map(fn($a) => (float) $a->hours, $awards)
        );
        $this->assertEqualsCanonicalizing(['EA' => 16.0, 'RP' => 4.0, 'MO' => 12.0], $byshort);

        $rp = category::get_record(['shortname' => 'RP']);
        $rp->set('enabled', 0);
        $rp->update();
        $awards = course_cpd::get_course_awards((int) $course->id);
        $this->assertSame(['EA', 'MO'], array_map(fn($a) => $a->category->get('shortname'), $awards));

        $this->assertSame([], course_cpd::get_course_awards((int) $this->create_cpd_course(['EA' => 0])->id));
        $this->assertSame([], course_cpd::get_course_awards((int) $this->getDataGenerator()->create_course()->id));
    }

    /**
     * Releasing a completion of a single-category course creates an approved entry reviewed by the
     * staff member, and tells the member; the same completion is never released twice, even after its
     * entry is gone.
     */
    public function test_release(): void {
        $sink = $this->redirectMessages();
        $course = $this->create_cpd_course(['RP' => 2.5]);
        $this->insert_completion((int) $course->id, self::sydney('2026-03-10 14:00'));
        $events = $this->redirectEvents();

        $result = course_cpd::release((int) $this->member->id, (int) $course->id, (int) $this->approver->id);
        $this->assertSame('released', $result);
        $entry = $this->entry_for((int) $course->id);
        $this->assertSame(entry::STATUS_APPROVED, $entry->get('status'));
        $this->assertSame(entry::SOURCE_MOODLE, $entry->get('source'));
        $this->assertEquals(2.5, $entry->get('hours'));
        $this->assertEquals(self::sydney('2026-03-10 14:00'), $entry->get('activitydate'));
        $this->assertSame('RP', (new category($entry->get('categoryid')))->get('shortname'));
        $this->assertSame('Dermoscopy basics', $entry->get('coursename'));
        $this->assertSame('Completed the course Dermoscopy basics.', $entry->get('description'));
        $this->assertEquals($this->approver->id, $entry->get('reviewedby'));
        $this->assertGreaterThan(0, $entry->get('timereviewed'));
        $this->assertSame(
            [\local_cpdlog\event\entry_created::class, \local_cpdlog\event\entry_approved::class],
            array_values(array_filter(
                array_map('get_class', $events->get_events()),
                fn($class) => str_starts_with($class, 'local_cpdlog')
            ))
        );
        $messages = $sink->get_messages();
        $this->assertEquals([$this->member->id], array_column($messages, 'useridto'));
        $this->assertSame('entryoutcome', $messages[0]->eventtype);
        $this->assertSame([], course_cpd::get_waiting((int) $course->id));

        $this->assertSame('exists', course_cpd::release((int) $this->member->id, (int) $course->id, (int) $this->approver->id));
        $entry->delete();
        $this->assertSame('exists', course_cpd::release((int) $this->member->id, (int) $course->id, (int) $this->approver->id));
        $this->assertFalse(course_cpd::exclude((int) $this->member->id, (int) $course->id, (int) $this->approver->id));
        $this->assertSame([], course_cpd::get_waiting((int) $course->id));
    }

    /**
     * A course that awards several categories releases one approved entry per category, on the
     * completion date, and tells the member in a single notice listing every category; releasing
     * again adds nothing.
     */
    public function test_release_multiple(): void {
        $sink = $this->redirectMessages();
        $course = $this->create_cpd_course(['EA' => 16, 'RP' => 4, 'MO' => 12]);
        $this->insert_completion((int) $course->id, self::sydney('2026-03-10 14:00'));

        $this->assertSame('released', course_cpd::release((int) $this->member->id, (int) $course->id, (int) $this->approver->id));
        $this->assertEqualsCanonicalizing(
            ['EA' => 16.0, 'RP' => 4.0, 'MO' => 12.0],
            $this->hours_by_category((int) $course->id)
        );
        foreach (entry::get_records(['userid' => $this->member->id, 'courseid' => $course->id]) as $entry) {
            $this->assertSame(entry::STATUS_APPROVED, $entry->get('status'));
            $this->assertEquals(self::sydney('2026-03-10 14:00'), $entry->get('activitydate'));
        }
        // The member is told once, in a single notice that lists every category awarded.
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertSame('entryoutcome', $messages[0]->eventtype);
        $body = $messages[0]->fullmessagehtml;
        $this->assertStringContainsString('16.00 hours in Educational activities', $body);
        $this->assertStringContainsString('4.00 hours in Reviewing performance', $body);
        $this->assertStringContainsString('12.00 hours in Measuring outcomes', $body);

        // Released once: re-releasing creates nothing more.
        $this->assertSame('exists', course_cpd::release((int) $this->member->id, (int) $course->id, (int) $this->approver->id));
        $this->assertCount(3, entry::get_records(['userid' => $this->member->id, 'courseid' => $course->id]));
    }

    /**
     * An excluded member leaves the waiting list, is remembered with who excluded them, and can be
     * released later.
     */
    public function test_exclude_then_release(): void {
        global $DB;
        $this->redirectMessages();
        $course = $this->create_cpd_course(['EA' => 1]);
        $this->insert_completion((int) $course->id, self::sydney('2026-02-01 10:00'));
        $staff = (int) $this->approver->id;

        $this->assertTrue(course_cpd::exclude((int) $this->member->id, (int) $course->id, $staff));
        $this->assertFalse(course_cpd::exclude((int) $this->member->id, (int) $course->id, $staff));
        $this->assertSame([], course_cpd::get_waiting((int) $course->id));
        $this->assertSame([], course_cpd::count_waiting());
        $excluded = course_cpd::get_excluded((int) $course->id);
        $this->assertSame([(int) $this->member->id], array_map('intval', array_keys($excluded)));
        $row = reset($excluded);
        $this->assertSame($this->approver->firstname, $row->stafffirstname);
        $this->assertSame($this->member->lastname, $row->lastname);
        $this->assertFalse($this->entry_for((int) $course->id));

        $this->assertSame('released', course_cpd::release((int) $this->member->id, (int) $course->id, $staff));
        $this->assertNotFalse($this->entry_for((int) $course->id));
        $this->assertSame([], course_cpd::get_excluded((int) $course->id));
        $log = $DB->get_record(course_cpd::TABLE, ['userid' => $this->member->id, 'courseid' => $course->id]);
        $this->assertSame(course_cpd::STATUS_RELEASED, $log->status);
        $this->assertEquals($this->entry_for((int) $course->id)->get('id'), $log->entryid);

        // Nothing to exclude without a completion.
        $this->assertFalse(course_cpd::exclude((int) $this->approver->id, (int) $course->id, $staff));
    }

    /**
     * The waiting list and counts include past completions, flag those no open period covers, and
     * leave out deleted members, members whose CPD data deletion is queued, and courses without CPD.
     */
    public function test_waiting(): void {
        $course = $this->create_cpd_course(['EA' => 1]);
        $this->insert_completion((int) $course->id, self::sydney('2026-02-01 10:00'));
        $early = $this->getDataGenerator()->create_user(['lastname' => 'Aardvark']);
        $this->insert_completion((int) $course->id, self::sydney('2025-06-01 10:00'), (int) $early->id);
        $gone = $this->getDataGenerator()->create_user();
        $this->insert_completion((int) $course->id, self::sydney('2026-02-01 10:00'), (int) $gone->id);
        delete_user($gone);
        $leaving = $this->getDataGenerator()->create_user();
        $this->insert_completion((int) $course->id, self::sydney('2026-02-01 10:00'), (int) $leaving->id);
        set_config('enabledeletion', 1, 'local_cpdlog');
        data_deleter::queue((int) $leaving->id, (int) get_admin()->id);
        $nocpd = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $this->insert_completion((int) $nocpd->id, self::sydney('2026-02-01 10:00'));
        $notcompleted = $this->getDataGenerator()->create_user();
        $this->insert_completion((int) $course->id, 0, (int) $notcompleted->id);

        $waiting = course_cpd::get_waiting((int) $course->id);
        $this->assertSame([(int) $early->id, (int) $this->member->id], array_map('intval', array_keys($waiting)));
        $this->assertFalse($waiting[$early->id]->releasable);
        $this->assertTrue($waiting[$this->member->id]->releasable);
        $this->assertSame([(int) $course->id => 2], course_cpd::count_waiting());

        // Without a period it cannot be released; once one covers it, it can.
        $this->assertSame('skipped', course_cpd::release((int) $early->id, (int) $course->id, (int) $this->approver->id));
        $this->getDataGenerator()->get_plugin_generator('local_cpdlog')
            ->create_period(['name' => '2025', 'firstday' => '01/01/2025', 'lastday' => '31/12/2025']);
        $this->assertTrue(course_cpd::get_waiting((int) $course->id)[$early->id]->releasable);
        $this->redirectMessages();
        $this->assertSame('released', course_cpd::release((int) $early->id, (int) $course->id, (int) $this->approver->id));
        $this->assertSame([(int) $course->id => 1], course_cpd::count_waiting());
    }

    /**
     * Nothing is released while switched off, without a completion, for a course without CPD, for a
     * member with a queued deletion or completions before a deletion ran, or in a closed period.
     */
    public function test_release_skipped(): void {
        $this->redirectMessages();
        $course = $this->create_cpd_course(['EA' => 1]);
        $this->insert_completion((int) $course->id, self::sydney('2026-02-01 10:00'));
        $member = (int) $this->member->id;
        $staff = (int) $this->approver->id;

        set_config('completionenabled', 0, 'local_cpdlog');
        $this->assertSame('skipped', course_cpd::release($member, (int) $course->id, $staff));
        set_config('completionenabled', 1, 'local_cpdlog');

        $this->assertSame('skipped', course_cpd::release($staff, (int) $course->id, $staff));
        $nocpd = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $this->insert_completion((int) $nocpd->id, self::sydney('2026-02-01 10:00'));
        $this->assertSame('skipped', course_cpd::release($member, (int) $nocpd->id, $staff));

        $period = \local_cpdlog\persistent\period::get_record(['name' => '2026']);
        $period->set('status', \local_cpdlog\persistent\period::STATUS_CLOSED);
        $period->update();
        $this->assertSame('skipped', course_cpd::release($member, (int) $course->id, $staff));
        $this->assertFalse(course_cpd::get_waiting((int) $course->id)[$member]->releasable);
        $period->set('status', \local_cpdlog\persistent\period::STATUS_OPEN);
        $period->update();

        set_config('enabledeletion', 1, 'local_cpdlog');
        data_deleter::queue($member, (int) get_admin()->id);
        $this->assertSame('skipped', course_cpd::release($member, (int) $course->id, $staff));
        $this->runAdhocTasks(\local_cpdlog\task\delete_member_data::class);
        $this->assertSame('skipped', course_cpd::release($member, (int) $course->id, $staff));
        $this->assertSame([], course_cpd::get_waiting((int) $course->id));
        $this->assertFalse($this->entry_for((int) $course->id));

        // A course completed after the deletion ran can be released.
        $later = $this->create_cpd_course(['EA' => 1]);
        $this->insert_completion((int) $later->id, time() + 60);
        $this->assertSame('released', course_cpd::release($member, (int) $later->id, $staff));
    }

    /**
     * Approvers are told once about new completions waiting, not again for the same ones, and again
     * when more arrive.
     */
    public function test_notify_waiting(): void {
        $sink = $this->redirectMessages();
        $course = $this->create_cpd_course(['EA' => 1]);
        $now = self::sydney('2026-03-01 08:00');
        $this->insert_completion((int) $course->id, $now - DAYSECS);

        $this->assertSame(1, course_cpd::notify_waiting($now));
        $messages = $sink->get_messages();
        $this->assertEquals([$this->approver->id], array_column($messages, 'useridto'));
        $this->assertSame('completionswaiting', $messages[0]->eventtype);
        $this->assertStringContainsString('Dermoscopy basics: 1 waiting', $messages[0]->fullmessagehtml);
        $sink->clear();

        $this->assertSame(0, course_cpd::notify_waiting($now + DAYSECS));
        $other = $this->getDataGenerator()->create_user();
        $this->insert_completion((int) $course->id, $now + HOURSECS, (int) $other->id);
        $this->assertSame(1, course_cpd::notify_waiting($now + 2 * DAYSECS));
        $this->assertStringContainsString('Dermoscopy basics: 2 waiting', $sink->get_messages()[0]->fullmessagehtml);

        // Excluding a new completion means it no longer waits, so it prompts no notice.
        $sink->clear();
        $third = $this->getDataGenerator()->create_user();
        $this->insert_completion((int) $course->id, $now + 3 * DAYSECS, (int) $third->id);
        course_cpd::exclude((int) $third->id, (int) $course->id, (int) $this->approver->id);
        $this->assertSame(0, course_cpd::notify_waiting($now + 4 * DAYSECS));

        set_config('completionenabled', 0, 'local_cpdlog');
        $this->assertSame(0, course_cpd::notify_waiting($now + 5 * DAYSECS));
        $this->assertCount(0, $sink->get_messages());
    }

    /**
     * The daily task reports how many approvers it told, and does nothing while switched off.
     */
    public function test_task(): void {
        $this->redirectMessages();
        $course = $this->create_cpd_course(['EA' => 1]);
        $this->insert_completion((int) $course->id, self::sydney('2026-02-01 10:00'));
        $this->expectOutputRegex('/Approvers told about course completions waiting to be released: 1\./');
        (new notify_completions_waiting())->execute();

        set_config('completionenabled', 0, 'local_cpdlog');
        (new notify_completions_waiting())->execute();
    }

    /**
     * Course hours above the site's maximum per entry are capped at it, per category.
     */
    public function test_max_hours(): void {
        set_config('maxhoursperentry', 2, 'local_cpdlog');
        $course = $this->create_cpd_course(['EA' => 5]);
        $awards = course_cpd::get_course_awards((int) $course->id);
        $this->assertEquals(2, $awards[0]->hours);
    }

    /**
     * Uninstalling removes every "CPD hours" field, their values and their field category.
     */
    public function test_remove_fields(): void {
        global $DB;
        $this->create_cpd_course(['EA' => 2]);
        course_cpd::remove_fields();

        $this->assertSame([], course_cpd::get_hours_fields());
        $this->assertFalse($DB->record_exists('customfield_category', ['name' => 'CPD logbook', 'component' => 'core_course']));
        $this->assertSame(0, $DB->count_records('customfield_data'));
    }

    /**
     * Upgrading moves each course's old single "CPD hours" and "CPD category" into the matching
     * per-category field, falling back to the default category, and removes the old fields.
     */
    public function test_migrate_single_category(): void {
        // Start from a pre-upgrade site: the new per-category fields replaced by the old single pair.
        course_cpd::remove_fields();
        $this->create_old_fields();
        $this->setAdminUser();
        $withcategory = $this->getDataGenerator()->create_course([
            'customfield_cpdlog_hours' => 3.5,
            'customfield_cpdlog_category' => self::old_option('RP'),
        ]);
        // No category chosen: the default (EA) is used.
        $nocategory = $this->getDataGenerator()->create_course(['customfield_cpdlog_hours' => 2]);

        course_cpd::migrate_single_category();

        $this->assertNull(course_cpd::get_field('cpdlog_hours'));
        $this->assertNull(course_cpd::get_field('cpdlog_category'));
        $this->assertCount(3, course_cpd::get_hours_fields());

        $awards = course_cpd::get_course_awards((int) $withcategory->id);
        $this->assertCount(1, $awards);
        $this->assertSame('RP', $awards[0]->category->get('shortname'));
        $this->assertEquals(3.5, $awards[0]->hours);

        $plain = course_cpd::get_course_awards((int) $nocategory->id);
        $this->assertSame('EA', $plain[0]->category->get('shortname'));
        $this->assertEquals(2, $plain[0]->hours);
    }

    /**
     * Upgrading keeps a course's hours even when its chosen category is disabled: the value is placed
     * in that category's field and awards again once the category is re-enabled.
     */
    public function test_migrate_preserves_disabled_category(): void {
        course_cpd::remove_fields();
        $rp = category::get_record(['shortname' => 'RP']);
        $rp->set('enabled', 0);
        $rp->update();
        $this->create_old_fields();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course([
            'customfield_cpdlog_hours' => 2,
            'customfield_cpdlog_category' => self::old_option('RP'),
        ]);

        course_cpd::migrate_single_category();

        // The disabled category awards nothing yet, but its hours were kept and return once re-enabled.
        $this->assertSame([], course_cpd::get_course_awards((int) $course->id));
        $rp = category::get_record(['shortname' => 'RP']);
        $rp->set('enabled', 1);
        $rp->update();
        $awards = course_cpd::get_course_awards((int) $course->id);
        $this->assertCount(1, $awards);
        $this->assertSame('RP', $awards[0]->category->get('shortname'));
        $this->assertEquals(2, $awards[0]->hours);
    }

    /**
     * Creates the old single "CPD hours" (number) and "CPD category" (select) course fields, as the
     * plugin made them before course CPD became multi-category.
     */
    private function create_old_fields(): void {
        $handler = \core_course\customfield\course_handler::create();
        $cfcatid = null;
        foreach ($handler->get_categories_with_fields() as $cfcategory) {
            if ($cfcategory->get('name') === get_string('pluginname', 'local_cpdlog')) {
                $cfcatid = (int) $cfcategory->get('id');
            }
        }
        $cfcatid = $cfcatid ?? $handler->create_category(get_string('pluginname', 'local_cpdlog'));
        $cfcategory = \core_customfield\category_controller::create($cfcatid);
        $common = ['required' => 0, 'uniquevalues' => 0, 'locked' => 1, 'visibility' => 2];

        $hours = \core_customfield\field_controller::create(0, (object) ['type' => 'number'], $cfcategory);
        $cfcategory->get_handler()->save_field_configuration($hours, (object) [
            'name' => 'CPD hours',
            'shortname' => 'cpdlog_hours',
            'description' => '',
            'descriptionformat' => FORMAT_HTML,
            'configdata' => $common + [
                'defaultvalue' => '',
                'minimumvalue' => '0',
                'maximumvalue' => '',
                'decimalplaces' => 2,
                'display' => '{value}',
                'displaywhenzero' => 0,
            ],
        ]);

        $options = [];
        foreach (category::get_records([], 'id') as $category) {
            $options[] = $category->get('name') . ' (' . $category->get('shortname') . ')';
        }
        $select = \core_customfield\field_controller::create(0, (object) ['type' => 'select'], $cfcategory);
        $cfcategory->get_handler()->save_field_configuration($select, (object) [
            'name' => 'CPD category',
            'shortname' => 'cpdlog_category',
            'description' => '',
            'descriptionformat' => FORMAT_HTML,
            'configdata' => $common + ['options' => implode("\n", $options), 'defaultvalue' => ''],
        ]);
    }

    /**
     * Returns the old "CPD category" select field's option position for a category short name.
     *
     * @param string $shortname The CPD category short name.
     * @return int
     */
    private static function old_option(string $shortname): int {
        foreach (course_cpd::get_field('cpdlog_category')->get_options() as $index => $label) {
            if (str_ends_with($label, '(' . $shortname . ')')) {
                return $index;
            }
        }
        throw new \coding_exception('No option for ' . $shortname);
    }
}
