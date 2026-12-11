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
     * With no admin setting an interactive caller waits the default, and never retries.
     *
     * @return void
     */
    public function test_interactive_connection_uses_the_default_wait(): void {
        $this->resetAfterTest();
        $this->assertSame(connection::DEFAULT_TIMEOUT, connection::get()->timeout);
        $this->assertSame(15, connection::get()->timeout);
        $this->assertSame(0, connection::get()->retries);
    }

    /**
     * The admin's wait setting drives an interactive page and is clamped to a sane range.
     *
     * @return void
     */
    public function test_admin_wait_setting_is_used_and_clamped(): void {
        $this->resetAfterTest();
        set_config('imistimeout', 30, 'local_cpdlog');
        $this->assertSame(30, connection::get()->timeout);
        set_config('imistimeout', 5000, 'local_cpdlog');
        $this->assertSame(connection::MAX_TIMEOUT, connection::get()->timeout);
        set_config('imistimeout', 1, 'local_cpdlog');
        $this->assertSame(connection::MIN_TIMEOUT, connection::get()->timeout);
    }

    /**
     * A staff audit and a background task raise the floor above the admin's page wait.
     *
     * @return void
     */
    public function test_heavier_reads_raise_the_wait_floor(): void {
        $this->resetAfterTest();
        set_config('imistimeout', 30, 'local_cpdlog');
        $this->assertSame(connection::AUDIT_TIMEOUT, connection::get(connection::AUDIT_TIMEOUT)->timeout);
        $this->assertSame(60, connection::get(connection::AUDIT_TIMEOUT)->timeout);
        $this->assertSame(connection::TASK_TIMEOUT, connection::get(connection::TASK_TIMEOUT)->timeout);
        $this->assertSame(120, connection::get(connection::TASK_TIMEOUT)->timeout);
    }

    /**
     * A caller may ask for a number of timeout retries, which the request layer reads.
     *
     * @return void
     */
    public function test_retries_are_recorded_on_the_connection(): void {
        $this->resetAfterTest();
        $this->assertSame(0, connection::get()->retries);
        $this->assertSame(1, connection::get(connection::TASK_TIMEOUT, 1)->retries);
    }
}
