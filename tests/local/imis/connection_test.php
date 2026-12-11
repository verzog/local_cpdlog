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
 * Tests for the iMIS connection's timeouts.
 *
 * @package    local_cpdlog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_cpdlog\local\imis;

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests that interactive callers wait briefly while background tasks may wait much longer.
 */
#[CoversClass(connection::class)]
final class connection_test extends \advanced_testcase
{
    /**
     * An interactive caller keeps the short wait so a page listing records never hangs on iMIS.
     *
     * @return void
     */
    public function test_interactive_connection_keeps_the_short_timeout(): void {
        $this->resetAfterTest();
        $this->assertSame(connection::DEFAULT_TIMEOUT, connection::get()->timeout);
        $this->assertSame(10, connection::get()->timeout);
    }

    /**
     * A staff-triggered audit waits on a page but reads more than a list, so it waits longer.
     *
     * @return void
     */
    public function test_audit_connection_waits_a_middle_amount(): void {
        $this->resetAfterTest();
        $this->assertSame(connection::AUDIT_TIMEOUT, connection::get(connection::AUDIT_TIMEOUT)->timeout);
        $this->assertSame(60, connection::get(connection::AUDIT_TIMEOUT)->timeout);
    }

    /**
     * A background task has no page waiting on it, so it may wait much longer for a slow IQA.
     *
     * @return void
     */
    public function test_background_connection_waits_much_longer(): void {
        $this->resetAfterTest();
        $this->assertSame(connection::TASK_TIMEOUT, connection::get(connection::TASK_TIMEOUT)->timeout);
        $this->assertSame(120, connection::get(connection::TASK_TIMEOUT)->timeout);
    }
}
