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
 * Shows the CPD compliance snapshots taken for a reporting period, and takes one on demand.
 *
 * @package    local_cpdlog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_cpdlog\local\snapshotter;
use local_cpdlog\persistent\category;
use local_cpdlog\persistent\period;
use local_cpdlog\persistent\snapshot;

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/adminlib.php');

// Checks login and local/cpdlog:manageperiods at system context.
admin_externalpage_setup('local_cpdlog_snapshots');

$periodid = optional_param('periodid', 0, PARAM_INT);
$url = new moodle_url('/local/cpdlog/admin/snapshots.php');
$PAGE->set_url($url);

$periods = period::get_records([], 'startdate', 'DESC');
if (!$periodid && $periods) {
    $periodid = (int) reset($periods)->get('id');
}
$period = $periodid ? period::get_record(['id' => $periodid]) : null;

// Taking a snapshot now, on demand.
$take = optional_param('take', 0, PARAM_BOOL);
if ($take && $period) {
    require_sesskey();
    $certified = snapshotter::snapshot_period($periodid, snapshot::REASON_MANUAL);
    redirect(
        new moodle_url($url, ['periodid' => $periodid]),
        get_string('snapshot:taken', 'local_cpdlog', $certified),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('snapshots', 'local_cpdlog'));
echo html_writer::tag('p', get_string('snapshots_desc', 'local_cpdlog'));

if (!$periods) {
    echo $OUTPUT->notification(get_string('snapshot:noperiods', 'local_cpdlog'), 'info');
    echo $OUTPUT->footer();
    die();
}

$options = [];
foreach ($periods as $record) {
    $options[(int) $record->get('id')] = format_string($record->get('name'));
}
echo $OUTPUT->single_select($url, 'periodid', $options, $periodid, null);

if ($period) {
    echo $OUTPUT->single_button(
        new moodle_url($url, ['periodid' => $periodid, 'take' => 1, 'sesskey' => sesskey()]),
        get_string('snapshot:takenow', 'local_cpdlog'),
        'post'
    );

    $categories = [];
    foreach (category::get_records() as $category) {
        $categories[(int) $category->get('id')] = format_string($category->get('name'));
    }
    $datetimeformat = get_string('strftimedatetimefull', 'local_cpdlog');
    $events = snapshotter::get_snapshots($periodid);
    if ($events) {
        $table = new html_table();
        $table->attributes['class'] = 'generaltable local-cpdlog-snapshots';
        $table->head = [
            get_string('user'),
            get_string('snapshot:frozen', 'local_cpdlog'),
            get_string('snapshot:how', 'local_cpdlog'),
            get_string('snapshot:breakdown', 'local_cpdlog'),
            get_string('snapshot:total', 'local_cpdlog'),
        ];
        foreach ($events as $event) {
            $lines = [];
            foreach ($event->lines as $categoryid => $hours) {
                $name = $categories[$categoryid] ?? get_string('snapshot:deletedcategory', 'local_cpdlog');
                $lines[] = s($name) . ': ' . format_float($hours, 2);
            }
            $table->data[] = [
                fullname($event),
                userdate($event->timecreated, $datetimeformat, core_date::get_server_timezone()),
                get_string('snapshot:reason:' . $event->reason, 'local_cpdlog'),
                implode(html_writer::empty_tag('br'), $lines),
                format_float($event->total, 2),
            ];
        }
        echo html_writer::table($table);
    } else {
        echo html_writer::tag('p', get_string('snapshot:none', 'local_cpdlog'));
    }
}
echo $OUTPUT->footer();
