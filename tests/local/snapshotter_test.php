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
 * Tests for freezing CPD totals into compliance snapshots.
 *
 * @package    local_cpdlog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_cpdlog\local;

use local_cpdlog\persistent\entry;
use local_cpdlog\persistent\snapshot;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for freezing CPD totals into compliance snapshots.
 */
#[CoversClass(snapshotter::class)]
final class snapshotter_test extends \advanced_testcase
{
    /** @var \stdClass A member. */
    private \stdClass $member;

    /** @var int The 2026 period id. */
    private int $periodid;

    /**
     * Sets up the 2026 period and a member.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setTimezone('Australia/Sydney');
        $this->periodid = (int) $this->getDataGenerator()->get_plugin_generator('local_cpdlog')
            ->create_period(['name' => '2026', 'firstday' => '01/01/2026', 'lastday' => '31/12/2026'])->get('id');
        $this->member = $this->getDataGenerator()->create_user();
    }

    /**
     * Creates an approved entry for the test member in a category.
     *
     * @param string $category The CPD category short name.
     * @param float $hours The hours.
     * @param int|null $userid The member; default the test member.
     */
    private function approve(string $category, float $hours, ?int $userid = null): void {
        $this->getDataGenerator()->get_plugin_generator('local_cpdlog')->create_entry([
            'userid' => $userid ?? (int) $this->member->id,
            'periodid' => $this->periodid,
            'category' => $category,
            'hours' => $hours,
            'status' => entry::STATUS_APPROVED,
        ]);
    }

    /**
     * Returns the test member's snapshot hours by category short name, newest certification only.
     *
     * @return float[]
     */
    private function frozen_hours(): array {
        $events = snapshotter::get_snapshots($this->periodid);
        $hours = [];
        foreach (reset($events)->lines as $categoryid => $value) {
            $hours[(new \local_cpdlog\persistent\category($categoryid))->get('shortname')] = $value;
        }
        return $hours;
    }

    /**
     * Freezing a member writes one row per category with approved hours; pending hours are left out,
     * and a member with no approved hours is not frozen.
     */
    public function test_snapshot_member(): void {
        global $DB;
        $this->approve('EA', 16);
        $this->approve('RP', 4);
        $this->approve('MO', 12);
        // A submitted entry is pending, not approved, so it is not frozen.
        $this->getDataGenerator()->get_plugin_generator('local_cpdlog')->create_entry([
            'userid' => (int) $this->member->id,
            'periodid' => $this->periodid,
            'category' => 'RP',
            'hours' => 99,
            'status' => entry::STATUS_SUBMITTED,
        ]);

        $written = snapshotter::snapshot_member((int) $this->member->id, $this->periodid, snapshot::REASON_MANUAL);
        $this->assertSame(3, $written);
        $this->assertEqualsCanonicalizing(['EA' => 16.0, 'RP' => 4.0, 'MO' => 12.0], $this->frozen_hours());
        $this->assertSame(3, $DB->count_records(snapshot::TABLE, ['userid' => $this->member->id]));

        // Nobody with approved hours: nothing frozen.
        $empty = $this->getDataGenerator()->create_user();
        $this->assertSame(0, snapshotter::snapshot_member((int) $empty->id, $this->periodid, snapshot::REASON_MANUAL));
        $this->assertSame(0, $DB->count_records(snapshot::TABLE, ['userid' => $empty->id]));
    }

    /**
     * A snapshot is immutable: changing the entries behind it never changes a frozen total, and a new
     * snapshot adds a fresh certification rather than altering the earlier one.
     */
    public function test_immutable_and_append_only(): void {
        global $DB;
        $this->approve('EA', 16);
        snapshotter::snapshot_member((int) $this->member->id, $this->periodid, snapshot::REASON_MANUAL);

        // Delete the entry behind the snapshot: the frozen row stays as it was.
        $DB->delete_records(entry::TABLE, ['userid' => $this->member->id]);
        $this->assertEqualsCanonicalizing(['EA' => 16.0], $this->frozen_hours());

        // Earn more, freeze again: a second certification is added; the first is untouched.
        $this->approve('EA', 10);
        $this->approve('RP', 3);
        snapshotter::snapshot_member((int) $this->member->id, $this->periodid, snapshot::REASON_MANUAL);
        $this->assertSame(2, snapshotter::count_snapshots($this->periodid));
        $totals = array_map(fn($e) => $e->total, snapshotter::get_snapshots($this->periodid));
        $this->assertEqualsCanonicalizing([16.0, 13.0], $totals);
    }

    /**
     * Freezing a period certifies every member with approved CPD, and leaves out members with none.
     */
    public function test_snapshot_period(): void {
        $other = $this->getDataGenerator()->create_user();
        $this->approve('EA', 5);
        $this->approve('MO', 2, (int) $other->id);
        // A member with only a draft entry is not certified.
        $draftonly = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->get_plugin_generator('local_cpdlog')->create_entry([
            'userid' => (int) $draftonly->id,
            'periodid' => $this->periodid,
            'category' => 'EA',
            'hours' => 1,
            'status' => entry::STATUS_DRAFT,
        ]);

        $certified = snapshotter::snapshot_period($this->periodid, snapshot::REASON_MANUAL);
        $this->assertSame(2, $certified);
        $this->assertSame(2, snapshotter::count_snapshots($this->periodid));
    }

    /**
     * Closing a period freezes everyone once: a second period-close freeze adds nothing, but a manual
     * freeze afterwards is always taken.
     */
    public function test_periodclose_dedupe(): void {
        $this->approve('EA', 8);

        $this->assertSame(1, snapshotter::snapshot_period($this->periodid, snapshot::REASON_PERIODCLOSE));
        $this->assertSame(0, snapshotter::snapshot_period($this->periodid, snapshot::REASON_PERIODCLOSE));
        // A deliberate manual freeze is always taken.
        $this->assertSame(1, snapshotter::snapshot_period($this->periodid, snapshot::REASON_MANUAL));
        $this->assertSame(2, snapshotter::count_snapshots($this->periodid));
    }

    /**
     * get_snapshots groups a member's frozen rows into one certification, newest first, with its total.
     */
    public function test_get_snapshots(): void {
        $this->approve('EA', 16);
        $this->approve('RP', 4);
        snapshotter::snapshot_period($this->periodid, snapshot::REASON_PERIODCLOSE);

        $events = snapshotter::get_snapshots($this->periodid);
        $this->assertCount(1, $events);
        $event = reset($events);
        $this->assertEquals($this->member->id, $event->userid);
        $this->assertSame(snapshot::REASON_PERIODCLOSE, $event->reason);
        $this->assertEqualsWithDelta(20.0, $event->total, 0.001);
        $this->assertCount(2, $event->lines);
    }

    /**
     * Two certifications of the same member, however close in time, stay separate records: each keeps
     * its own categories and total, and neither overwrites the other (the batch id, not the second it
     * fell in, identifies a certification).
     */
    public function test_certifications_stay_separate(): void {
        $this->approve('EA', 16);
        snapshotter::snapshot_member((int) $this->member->id, $this->periodid, snapshot::REASON_MANUAL);
        snapshotter::snapshot_member((int) $this->member->id, $this->periodid, snapshot::REASON_MANUAL);

        $this->assertSame(2, snapshotter::count_snapshots($this->periodid));
        $events = snapshotter::get_snapshots($this->periodid);
        $this->assertCount(2, $events);
        foreach ($events as $event) {
            $this->assertEqualsWithDelta(16.0, $event->total, 0.001);
            $this->assertCount(1, $event->lines);
        }
    }

    /**
     * Deleting a member's CPD data removes their snapshots too (decision 27 follows decision 12).
     */
    public function test_deleted_with_member(): void {
        global $DB;
        $this->approve('EA', 16);
        snapshotter::snapshot_member((int) $this->member->id, $this->periodid, snapshot::REASON_MANUAL);
        $this->assertSame(1, $DB->count_records(snapshot::TABLE, ['userid' => $this->member->id]));

        set_config('enabledeletion', 1, 'local_cpdlog');
        data_deleter::queue((int) $this->member->id, (int) get_admin()->id);
        $this->runAdhocTasks(\local_cpdlog\task\delete_member_data::class);
        $this->assertSame(0, $DB->count_records(snapshot::TABLE, ['userid' => $this->member->id]));
    }
}
