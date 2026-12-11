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
 * Tests for the iMIS client's timeout retry.
 *
 * @package    local_cpdlog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_cpdlog\local\imis;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\RequestInterface;

/**
 * Tests that a timed-out page is retried when the connection allows it, against a fake iMIS.
 */
#[CoversClass(client::class)]
final class client_test extends \advanced_testcase
{
    /** @var string The fake iMIS site. */
    const BASE = 'https://imis.example.org';

    /** @var string[] Data-path requests made, as METHOD path. */
    private array $datarequests = [];

    /**
     * Points the plugin at a fake iMIS whose data path times out a given number of times, then answers.
     *
     * @param int $timeouts How many times the data path throws a timeout before it succeeds.
     * @return void
     */
    private function fake_imis(int $timeouts): void {
        $this->resetAfterTest();
        set_config('imisbaseurl', self::BASE, 'local_cpdlog');
        set_config('imisusername', 'moodle-service', 'local_cpdlog');
        set_config('imispassword', 'secret', 'local_cpdlog');
        $left = $timeouts;
        $handler = function (RequestInterface $request) use (&$left) {
            $path = $request->getUri()->getPath();
            if ($path === '/token') {
                return Create::promiseFor(new Response(200, [], json_encode(['access_token' => 'tok', 'expires_in' => 3600])));
            }
            $this->datarequests[] = $request->getMethod() . ' ' . $path;
            if ($left > 0) {
                $left--;
                return Create::rejectionFor(new ConnectException('cURL error 28: Operation timed out', $request));
            }
            return Create::promiseFor(new Response(200, [], json_encode(['ok' => true])));
        };
        \core\di::set(\core\http_client::class, new \core\http_client(['handler' => HandlerStack::create($handler)]));
    }

    /**
     * With one retry allowed, a page that times out once is read on the second try.
     *
     * @return void
     */
    public function test_a_timed_out_page_is_retried_once(): void {
        $this->fake_imis(1);
        $client = new client(connection::get(0, 1));
        $body = $client->get('/api/thing');
        $this->assertInstanceOf(\stdClass::class, $body);
        $this->assertTrue($body->ok);
        $this->assertCount(2, $this->datarequests);
    }

    /**
     * With no retry allowed, a page that times out fails at once.
     *
     * @return void
     */
    public function test_a_timed_out_page_fails_without_a_retry(): void {
        $this->fake_imis(1);
        $client = new client(connection::get());
        $this->expectException(\moodle_exception::class);
        try {
            $client->get('/api/thing');
        } finally {
            $this->assertCount(1, $this->datarequests);
        }
    }
}
