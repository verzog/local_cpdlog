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
 * CPD snapshot persistent.
 *
 * @package    local_cpdlog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_cpdlog\persistent;

use core\lang_string;

/**
 * A member's approved CPD hours in one category of a period, frozen at a moment.
 *
 * A snapshot is a compliance record: it is written once and never changed, so it keeps the member's
 * certified total even if the entries behind it are later edited, reversed or deleted. One row is
 * written per category the member had approved hours in; a category absent from a snapshot was zero.
 * Rows written in the same certification share a userid, periodid, reason and timecreated.
 */
class snapshot extends \core\persistent
{
    /** @var string Database table. */
    const TABLE = 'local_cpdlog_snapshot';

    /** @var string Frozen automatically when the reporting period was closed. */
    const REASON_PERIODCLOSE = 'periodclose';

    /** @var string Frozen on demand by a staff member. */
    const REASON_MANUAL = 'manual';

    /** @var string[] The reasons a snapshot can be taken. */
    const REASONS = [self::REASON_PERIODCLOSE, self::REASON_MANUAL];

    /**
     * Defines the properties of a snapshot row.
     *
     * @return array
     */
    protected static function define_properties(): array {
        return [
            'userid' => [
                'type' => PARAM_INT,
            ],
            'periodid' => [
                'type' => PARAM_INT,
            ],
            'categoryid' => [
                'type' => PARAM_INT,
            ],
            'hours' => [
                'type' => PARAM_FLOAT,
                'default' => 0,
            ],
            'reason' => [
                'type' => PARAM_ALPHA,
                'choices' => self::REASONS,
            ],
            'batchid' => [
                'type' => PARAM_ALPHANUMEXT,
            ],
        ];
    }

    /**
     * Validates that the period exists.
     *
     * @param int $value The period id.
     * @return true|lang_string
     */
    protected function validate_periodid($value) {
        if (!period::record_exists($value)) {
            return new lang_string('invalidrecord', 'error', period::TABLE);
        }
        return true;
    }

    /**
     * Validates that the category exists.
     *
     * @param int $value The category id.
     * @return true|lang_string
     */
    protected function validate_categoryid($value) {
        if (!category::record_exists($value)) {
            return new lang_string('invalidrecord', 'error', category::TABLE);
        }
        return true;
    }
}
