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
 * Tests for auditing CPD history from an iMIS IQA, and the nightly import.
 *
 * @package    local_cpdlog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_cpdlog\local\import;

use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use local_cpdlog\local\imis\client;
use local_cpdlog\local\imis\connection;
use local_cpdlog\persistent\entry;
use local_cpdlog\task\audit_run;
use local_cpdlog\task\import_nightly;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\RequestInterface;

/**
 * Tests for the iMIS IQA source and the nightly import, against a fake iMIS.
 */
#[CoversClass(imis_iqa_source::class)]
#[CoversClass(import_nightly::class)]
#[CoversClass(auditor::class)]
#[CoversClass(audit_run::class)]
#[CoversClass(client::class)]
final class imis_import_test extends \advanced_testcase
{
    /** @var array Replies by path prefix. */
    private array $replies = [];

    /** @var string[] Requests made. */
    private array $requests = [];

    /**
     * Sets up the connection, the IQA, the mapping, a 2026 period, a member and the fake iMIS.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setTimezone('Australia/Sydney');
        set_config('imisbaseurl', 'https://imis.example.org', 'local_cpdlog');
        set_config('imisusername', 'moodle-service', 'local_cpdlog');
        set_config('imispassword', 'secret', 'local_cpdlog');
        set_config('importiqa', '$/_SCCA/CPD/History', 'local_cpdlog');
        set_config('importmapmember', 'ID', 'local_cpdlog');
        set_config('importmapkey', 'Ordinal', 'local_cpdlog');
        set_config('importmapdate', 'ActivityDate', 'local_cpdlog');
        set_config('importmaphours', "EA=EducationPoints\nMO=MeasuringOutcomesPoints", 'local_cpdlog');
        $this->getDataGenerator()->get_plugin_generator('local_cpdlog')
            ->create_period(['name' => '2026', 'firstday' => '01/01/2026', 'lastday' => '31/12/2026']);
        $this->getDataGenerator()->create_user(['idnumber' => '1001']);

        $handler = function (RequestInterface $request) {
            $uri = $request->getUri();
            $target = $uri->getPath() . ($uri->getQuery() !== '' ? '?' . $uri->getQuery() : '');
            $this->requests[] = $request->getMethod() . ' ' . $target;
            if ($target === '/token') {
                return Create::promiseFor(new Response(200, [], json_encode(['access_token' => 't', 'expires_in' => 3600])));
            }
            foreach ($this->replies as $prefix => $reply) {
                if (str_starts_with($target, $prefix)) {
                    return Create::promiseFor($reply instanceof \Closure ? $reply($request) : $reply);
                }
            }
            return Create::promiseFor(new Response(404));
        };
        \core\di::set(\core\http_client::class, new \core\http_client(['handler' => HandlerStack::create($handler)]));
    }

    /**
     * Returns an IQA row (GenericEntityData).
     *
     * @param array $values Column => value.
     * @return array
     */
    private static function row(array $values): array {
        $props = [];
        foreach ($values as $name => $value) {
            $props[] = ['Name' => $name, 'Value' => is_float($value) ? ['$type' => 'System.Decimal', '$value' => $value] : $value];
        }
        return ['Properties' => ['$values' => $props]];
    }

    /**
     * Sets the IQA's reply.
     *
     * @param array[] $rows Rows of column => value.
     */
    private function iqa(array $rows): void {
        $this->replies['/api/iqa?QueryName=%24%2F_SCCA%2FCPD%2FHistory'] = new Response(200, [], json_encode([
            'Items' => ['$values' => array_map([self::class, 'row'], $rows)],
            'HasNext' => false,
        ]));
    }

    /**
     * The IQA's rows are read and audited; one member's ID goes to its first prompt; the fields
     * helper lists the IQA's columns and a business object's fields.
     */
    public function test_iqa_source(): void {
        $this->iqa([
            ['ID' => '1001', 'Ordinal' => '7', 'ActivityDate' => '2026-03-10T00:00:00', 'EducationPoints' => 1.5,
                'MeasuringOutcomesPoints' => 0.5],
        ]);
        $this->replies['/api/metadata/CPDLogbook'] = new Response(200, [], json_encode([
            'Properties' => ['$values' => [['Name' => 'ID'], ['Name' => 'Ordinal'], ['Name' => 'Hours']]],
        ]));
        $source = new imis_iqa_source();
        $this->assertTrue($source->is_configured());
        $this->assertSame(['ID', 'Ordinal', 'ActivityDate', 'EducationPoints', 'MeasuringOutcomesPoints'], $source->get_fields());
        $this->assertSame(['ID', 'Ordinal', 'Hours'], $source->get_object_fields('CPDLogbook'));

        $run = auditor::run($source, '1001', 2);
        $this->assertSame('imis', $run->source);
        $this->assertSame(2, json_decode($run->counts, true)['new']);
        $query = 'GET /api/iqa?QueryName=%24%2F_SCCA%2FCPD%2FHistory&Parameter=1001&limit=100&offset=0';
        $this->assertContains($query, $this->requests);
        // It only reads.
        $this->assertSame([], preg_grep('~^(PUT|DELETE|POST /api)~', $this->requests));

        $this->expectException(\moodle_exception::class);
        $source->get_object_fields('Bad name; drop');
    }

    /**
     * Without the IQA or the connection, the source cannot be used.
     */
    public function test_not_configured(): void {
        set_config('importiqa', '', 'local_cpdlog');
        $source = new imis_iqa_source();
        $this->assertFalse($source->is_configured());
        $this->expectException(\moodle_exception::class);
        // A generator reads nothing until iterated, so iterate it to trigger the read.
        iterator_to_array($source->get_rows());
    }

    /**
     * A large history is read a page at a time and every row audited, without loading it all at once.
     */
    public function test_large_read_is_streamed_in_pages(): void {
        global $DB;
        $all = [];
        for ($i = 1; $i <= 250; $i++) {
            $all[] = self::row([
                'ID' => '1001',
                'Ordinal' => (string) $i,
                'ActivityDate' => '2026-03-10T00:00:00',
                'EducationPoints' => 1.0,
            ]);
        }
        $this->replies['/api/iqa?QueryName=%24%2F_SCCA%2FCPD%2FHistory'] = function ($request) use ($all) {
            parse_str($request->getUri()->getQuery(), $query);
            $offset = (int) ($query['offset'] ?? 0);
            $limit = (int) ($query['limit'] ?? 100);
            return new Response(200, [], json_encode([
                'Items' => ['$values' => array_values(array_slice($all, $offset, $limit))],
                'HasNext' => ($offset + $limit) < count($all),
                'NextOffset' => $offset + $limit,
            ]));
        };

        $run = auditor::run(new imis_iqa_source(), '1001', 2);
        $this->assertSame(250, json_decode($run->counts, true)['new']);
        $this->assertSame(250, $DB->count_records(auditor::ROW_TABLE, ['runid' => $run->id]));
        // 250 rows at 100 per page is three GETs (offset 0, 100, 200), not one giant read.
        $this->assertCount(3, preg_grep('~/api/iqa\?.*offset=~', $this->requests));
    }

    /**
     * A query that always claims another page at the same offset stops itself instead of looping.
     */
    public function test_a_runaway_read_stops_itself(): void {
        $page = array_map([self::class, 'row'], array_fill(0, 100, [
            'ID' => '1001', 'Ordinal' => '7', 'ActivityDate' => '2026-03-10T00:00:00', 'EducationPoints' => 1.0,
        ]));
        $this->replies['/api/iqa?QueryName=%24%2F_SCCA%2FCPD%2FHistory'] = function () use ($page) {
            return new Response(200, [], json_encode([
                'Items' => ['$values' => $page],
                'HasNext' => true,
                'NextOffset' => 0,
            ]));
        };
        $rows = iterator_to_array((new imis_iqa_source())->get_rows('1001'));
        $this->assertCount(100, $rows);
    }

    /**
     * A strict read of more rows than the cap fails, so a truncated history is never passed off as
     * complete (which would import only a prefix and never audit the rest).
     */
    public function test_too_large_a_read_fails_rather_than_truncating(): void {
        $page = array_map([self::class, 'row'], array_fill(0, 100, [
            'ID' => '1001', 'Ordinal' => '7', 'ActivityDate' => '2026-03-10T00:00:00', 'EducationPoints' => 1.0,
        ]));
        $this->replies['/api/iqa?QueryName=%24%2F_SCCA%2FCPD%2FHistory'] = function ($request) use ($page) {
            parse_str($request->getUri()->getQuery(), $query);
            $offset = (int) ($query['offset'] ?? 0);
            return new Response(200, [], json_encode([
                'Items' => ['$values' => $page],
                'HasNext' => true,
                'NextOffset' => $offset + 100,
            ]));
        };
        $client = new client(connection::get());
        $this->expectException(\moodle_exception::class);
        iterator_to_array($client->rows('/api/iqa?QueryName=' . rawurlencode('$/_SCCA/CPD/History'), 150, true));
    }

    /**
     * A staff member's iMIS audit is queued, not run on the page: the run starts as 'auditing' with
     * no rows, and the adhoc task fills it in and marks it 'audited'.
     */
    public function test_queue_background_audit(): void {
        global $DB;
        $this->iqa([
            ['ID' => '1001', 'Ordinal' => '7', 'ActivityDate' => '2026-03-10T00:00:00', 'EducationPoints' => 1.5,
                'MeasuringOutcomesPoints' => 0.5],
        ]);

        // Queuing returns at once without reading iMIS.
        $run = auditor::queue('1001', 2);
        $this->assertSame('auditing', $run->status);
        $this->assertSame([], $this->requests);
        $this->assertSame(0, $DB->count_records(auditor::ROW_TABLE, ['runid' => $run->id]));

        $task = \core\task\manager::get_next_adhoc_task(time());
        $this->assertInstanceOf(audit_run::class, $task);
        ob_start();
        $task->execute();
        $this->assertStringContainsString('Audit done: 2 new', ob_get_clean());
        \core\task\manager::adhoc_task_complete($task);

        // The run is now audited, with the IQA read once, for this member.
        $audited = $DB->get_record(auditor::RUN_TABLE, ['id' => $run->id], '*', MUST_EXIST);
        $this->assertSame('audited', $audited->status);
        $this->assertSame(2, json_decode($audited->counts, true)['new']);
        $query = 'GET /api/iqa?QueryName=%24%2F_SCCA%2FCPD%2FHistory&Parameter=1001&limit=100&offset=0';
        $this->assertContains($query, $this->requests);
        $this->assertSame([], preg_grep('~^(PUT|DELETE|POST /api)~', $this->requests));
    }

    /**
     * progress() reports the wait and flags a run as stalled once it has waited a while with no
     * sign of the task runner, so the import page can warn that cron may not be running.
     */
    public function test_progress_detects_a_stalled_task(): void {
        global $DB;
        $this->iqa([
            ['ID' => '1001', 'Ordinal' => '7', 'ActivityDate' => '2026-03-10T00:00:00', 'EducationPoints' => 1.0],
        ]);
        $run = auditor::queue('1001', 2);

        // Just queued: waiting is tiny, so it is not flagged as stalled yet.
        $fresh = auditor::progress($run);
        $this->assertLessThan(5, $fresh->waiting);
        $this->assertFalse($fresh->stalled);

        // Pretend it has waited ten minutes and no scheduled task has ever run: cron looks stopped.
        $DB->set_field(auditor::RUN_TABLE, 'timecreated', time() - 600, ['id' => $run->id]);
        $run->timecreated = time() - 600;
        $DB->execute('UPDATE {task_scheduled} SET lastruntime = 0');
        $stalled = auditor::progress($run);
        $this->assertGreaterThanOrEqual(600, $stalled->waiting);
        $this->assertNull($stalled->lastcron);
        $this->assertTrue($stalled->stalled);

        // Once the task runs, the run is audited and no longer in progress.
        $task = \core\task\manager::get_next_adhoc_task(time());
        ob_start();
        $task->execute();
        ob_get_clean();
        \core\task\manager::adhoc_task_complete($task);
        $this->assertSame('audited', $DB->get_field(auditor::RUN_TABLE, 'status', ['id' => $run->id]));
    }

    /**
     * The nightly task does nothing until switched on, only audits in a dry run, and imports into
     * the logbook once the dry run is off.
     */
    public function test_nightly(): void {
        $this->iqa([
            ['ID' => '1001', 'Ordinal' => '7', 'ActivityDate' => '2026-03-10', 'EducationPoints' => 2.0],
        ]);
        $task = new import_nightly();
        ob_start();
        $task->execute();
        $this->assertSame('', ob_get_clean());
        $this->assertSame([], $this->requests);

        set_config('importnightly', 1, 'local_cpdlog');
        ob_start();
        $task->execute();
        $output = ob_get_clean();
        $this->assertStringContainsString('Audit done: 1 new', $output);
        $this->assertStringContainsString('Dry run', $output);
        $this->assertFalse(entry::record_exists_select('source = :source', ['source' => entry::SOURCE_IMIS]));

        set_config('importdryrun', 0, 'local_cpdlog');
        ob_start();
        $task->execute();
        $this->assertStringContainsString('CPD history records imported: 1.', ob_get_clean());
        $entry = entry::get_record(['source' => entry::SOURCE_IMIS, 'externalref' => '7/EA']);
        $this->assertSame(entry::STATUS_APPROVED, $entry->get('status'));
        $this->assertSame('iMIS', $entry->get('provider'));
        $this->assertNull($entry->get('reviewedby'));
    }
}
