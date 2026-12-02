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

use Behat\Gherkin\Node\TableNode;
use Behat\Mink\Driver\CoreDriver;
use Behat\Mink\Element\NodeElement;
use Behat\Mink\Session;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/lib/behat/classes/behat_context_helper.php');
require_once($CFG->dirroot . '/lib/behat/classes/behat_selectors.php');
require_once($CFG->dirroot . '/lib/tests/behat/behat_forms.php');
require_once($CFG->dirroot . '/blocks/tests/behat/behat_blocks.php');
require_once($CFG->dirroot . '/completion/tests/behat/behat_completion.php');

/**
 * Optional UI probes must not consume the timeout for required elements.
 *
 * @package    core
 * @category   test
 * @copyright  2026 Andrew Nicols <andrew@nicols.co.uk>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\behat_blocks::class)]
#[CoversClass(\behat_completion::class)]
#[CoversClass(\behat_forms::class)]
final class behat_optional_lookups_test extends \basic_testcase {
    /**
     * Optional completion dropdowns never prevent the required condition assertion.
     *
     * @param string $state Dropdown state
     */
    #[DataProvider('dropdown_provider')]
    public function test_completion_dropdown_is_probed_without_waiting(string $state): void {
        $driver = $this->createMock(CoreDriver::class);
        $context = $this->createPartialMock(\behat_completion::class, [
            'getSession', 'running_javascript', 'spin', 'wait_for_pending_js', 'execute',
        ]);
        $context->method('getSession')->willReturn(new Session($driver));
        $context->method('running_javascript')->willReturn(true);
        $context->expects($this->once())->method('wait_for_pending_js')->willReturn(true);
        $context->expects($this->never())->method('spin');
        $nodes = [];
        if ($state !== 'absent') {
            $dropdown = $this->createMock(NodeElement::class);
            $dropdown->expects($this->once())->method('hasClass')->with('show')->willReturn($state === 'open');
            $nodes[] = $dropdown;
        }
        $driver->expects($this->once())->method('find')->willReturn($nodes);
        $calls = [];
        $context->method('execute')->willReturnCallback(
            static function ($method, $arguments) use (&$calls): void {
                $calls[] = [$method, $arguments];
            },
        );

        $context->activity_completion_condition_displayed_as('View', 'Activity', 'todo');

        $this->assertCount($state === 'closed' ? 2 : 1, $calls);
        if ($state === 'closed') {
            $this->assertSame('behat_general::i_click_on_in_the', $calls[0][0]);
        }
        $assertion = $calls[array_key_last($calls)];
        $this->assertSame('behat_general::assert_element_contains_text', $assertion[0]);
        $this->assertSame(get_string('completion_automatic:todo', 'core_course'), $assertion[1][0]);
        $this->assertStringContainsString("//span[text()='View']", $assertion[1][1]);
    }

    /**
     * Completion dropdown states.
     *
     * @return array
     */
    public static function dropdown_provider(): array {
        return [
            'activity page without dropdown' => ['absent'],
            'open dropdown' => ['open'],
            'closed dropdown' => ['closed'],
        ];
    }

    /**
     * Missing blocks are added immediately, but existing blocks are left alone.
     *
     * @param bool $exists Whether the block is already present
     */
    #[DataProvider('optional_control_provider')]
    public function test_optional_block_is_probed_without_waiting(bool $exists): void {
        $driver = $this->createMock(CoreDriver::class);
        $context = $this->createPartialMock(\behat_blocks::class, [
            'getSession', 'running_javascript', 'spin', 'wait_for_pending_js', 'execute', 'transform_text_selector',
        ]);
        $context->method('getSession')->willReturn(new Session($driver));
        $context->method('running_javascript')->willReturn(true);
        $context->expects($this->once())->method('wait_for_pending_js')->willReturn(true);
        $context->expects($this->never())->method('spin');
        $context->method('transform_text_selector')->with('block', 'Test block')->willReturn(['xpath', '//aside']);
        $node = new NodeElement('//aside', $context->getSession());
        $driver->expects($this->once())->method('find')->willReturn($exists ? [$node] : []);
        $context->expects($exists ? $this->never() : $this->once())->method('execute')
            ->with('behat_blocks::i_add_the_block', ['Test block']);

        $context->i_add_the_block_if_not_present('Test block');
    }

    /**
     * Existing and absent optional controls.
     *
     * @return array
     */
    public static function optional_control_provider(): array {
        return [
            'existing' => [true],
            'absent' => [false],
        ];
    }

    /**
     * Optional expansion controls are clicked when present, without delaying form filling when absent.
     *
     * @param bool $exists Whether an expansion control is present
     */
    #[DataProvider('optional_control_provider')]
    public function test_optional_form_controls_are_probed_without_waiting(bool $exists): void {
        $driver = $this->createMock(CoreDriver::class);
        $context = $this->createPartialMock(\behat_forms::class, [
            'getSession', 'running_javascript', 'spin', 'wait_for_pending_js', 'set_field_value',
        ]);
        $context->method('getSession')->willReturn(new Session($driver));
        $context->method('running_javascript')->willReturn(true);
        $context->expects($this->atLeastOnce())->method('wait_for_pending_js')->willReturn(true);
        $context->expects($this->never())->method('spin');
        $expand = $this->createMock(NodeElement::class);
        $expand->expects($exists ? $this->once() : $this->never())->method('click');
        $driver->expects($this->exactly(2))->method('find')->willReturnOnConsecutiveCalls($exists ? [$expand] : [], []);
        $context->expects($this->once())->method('set_field_value')->with('Name', 'Example');

        $context->i_set_the_following_fields_to_these_values(new TableNode([['Name', 'Example']]));
    }
}
