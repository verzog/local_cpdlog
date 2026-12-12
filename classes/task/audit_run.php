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
 * Adhoc task auditing CPD history from iMIS for one member, off the web request.
 *
 * @package    local_cpdlog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_cpdlog\task;

use local_cpdlog\local\import\auditor;

/**
 * Audits a queued iMIS run, so a slow iMIS never holds up the import page.
 *
 * Custom data: runid.
 */
class audit_run extends \core\task\adhoc_task
{
    /**
     * Audits the queued run.
     */
    public function execute(): void {
        global $DB;
        $runid = (int) $this->get_custom_data()->runid;
        auditor::run_queued($runid);
        $counts = $DB->get_field(auditor::RUN_TABLE, 'counts', ['id' => $runid]);
        mtrace(get_string('import:audited', 'local_cpdlog', (object) json_decode((string) $counts)));
    }
}
