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
 * Whether debugging may be displayed in the output of the current request.
 *
 * @package    core
 * @copyright  Meirza Arson <meirza.arson@moodle.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class debug {
    /** @var bool|null Whether debugging may be displayed, or null until it is first needed */
    private static ?bool $displaydebugging = null;

    /**
     * Whether debugging may be displayed, rather than sent to the error log.
     *
     * @return bool
     */
    public static function should_display_debugging(): bool {
        if (self::$displaydebugging === null) {
            self::set_initial_debugging_display();
        }

        return self::$displaydebugging;
    }

    /**
     * Set whether debugging may be displayed from this point in the request.
     *
     * @param bool $displaylogs
     */
    public static function set_display_debugging(bool $displaylogs = true): void {
        self::$displaydebugging = $displaylogs;

        if (!$displaylogs) {
            // PHP's own errors do not go through debugging(), so log them too, as setup.php does for NO_DEBUG_DISPLAY.
            ini_set('display_errors', '0');
            ini_set('log_errors', '1');
            ini_set('zend.exception_ignore_args', '1');
        }
    }

    /**
     * Set the initial value from the NO_DEBUG_DISPLAY constant.
     */
    private static function set_initial_debugging_display(): void {
        self::$displaydebugging = !(defined('NO_DEBUG_DISPLAY') && NO_DEBUG_DISPLAY);
    }

    /**
     * Reset the value and PHP error settings between unit tests.
     *
     * @throws \core\exception\coding_exception if used outside of unit tests.
     */
    public static function phpunit_reset(): void {
        if (!PHPUNIT_TEST) {
            throw new \core\exception\coding_exception('Cannot reset debug display outside of phpunit tests!');
        }

        self::$displaydebugging = null;
        // Match the settings from lib/phpunit/bootstrap.php.
        ini_set('display_errors', '1');
        ini_set('log_errors', '1');
        ini_restore('zend.exception_ignore_args');
    }
}
