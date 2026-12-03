<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace core\router\middleware;

use core\debug;
use core\di;
use core\tests\router\route_testcase;
use GuzzleHttp\Psr7\ServerRequest;

/**
 * Tests for the no debug display middleware.
 *
 * @package    core
 * @category   test
 * @copyright  Meirza Arson <meirza.arson@moodle.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(no_debug_display_middleware::class)]
final class no_debug_display_middleware_test extends route_testcase {
    /**
     * Debugging is not displayed while the route handles the request.
     */
    public function test_debugging_not_displayed_in_route(): void {
        $app = $this->get_simple_app();
        $app->add(di::get(no_debug_display_middleware::class));
        $app->addRoutingMiddleware();

        $displayed = null;
        $app->map(['GET'], '/test', function ($request, $response) use (&$displayed) {
            $displayed = debug::should_display_debugging();
            return $response;
        })->setArgument(no_debug_display_middleware::class, '1');

        $this->assertTrue(debug::should_display_debugging());
        $app->handle(new ServerRequest('GET', '/test'));
        $this->assertFalse($displayed);
    }
}
