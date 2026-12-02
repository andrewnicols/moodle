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

namespace core;

/**
 * Tests for the debug class.
 *
 * @package    core
 * @category   test
 * @copyright  Meirza Arson <meirza.arson@moodle.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(debug::class)]
final class debug_test extends \advanced_testcase {
    /**
     * Without an explicit value, the display follows the NO_DEBUG_DISPLAY constant.
     */
    public function test_display_defaults_to_constant(): void {
        $this->assertSame(!NO_DEBUG_DISPLAY, debug::should_display_debugging());
    }

    /**
     * Turning display off also stops PHP errors from being displayed.
     */
    public function test_set_display_debugging_off(): void {
        debug::set_display_debugging(false);

        $this->assertFalse(debug::should_display_debugging());
        $this->assertSame('0', ini_get('display_errors'));
        $this->assertSame('1', ini_get('log_errors'));
        $this->assertSame('1', ini_get('zend.exception_ignore_args'));
    }

    /**
     * An explicit value can be changed again later in the request.
     */
    public function test_set_display_debugging_on_again(): void {
        debug::set_display_debugging(false);
        debug::set_display_debugging(true);

        $this->assertTrue(debug::should_display_debugging());
    }

    /**
     * The PHPUnit reset clears the value and restores the PHP error settings.
     */
    public function test_phpunit_reset(): void {
        debug::set_display_debugging(false);
        debug::phpunit_reset();

        $this->assertSame(!NO_DEBUG_DISPLAY, debug::should_display_debugging());
        $this->assertSame('1', ini_get('display_errors'));
    }
}
