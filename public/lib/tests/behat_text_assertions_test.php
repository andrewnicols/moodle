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
use Behat\Mink\Exception\ExpectationException;
use Behat\Mink\Session;
use Facebook\WebDriver\Exception\StaleElementReferenceException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/lib/behat/classes/behat_context_helper.php');
require_once($CFG->dirroot . '/lib/behat/classes/behat_selectors.php');
require_once($CFG->dirroot . '/lib/tests/behat/behat_general.php');

/**
 * Tests for grouped text assertions.
 *
 * @package    core
 * @category   test
 * @copyright  2026 Andrew Nicols <andrew@nicols.co.uk>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\behat_general::class)]
final class behat_text_assertions_test extends \basic_testcase {
    /**
     * Create a context using real, non-waiting DOM lookups.
     *
     * @param CoreDriver $driver Session driver
     * @param bool $javascript Whether visibility can be checked
     * @return \behat_general
     */
    private function context(CoreDriver $driver, bool $javascript = true): \behat_general {
        $context = $this->createPartialMock(\behat_general::class, ['getSession', 'running_javascript', 'spin']);
        $context->method('getSession')->willReturn(new Session($driver));
        $context->method('running_javascript')->willReturn($javascript);
        return $context;
    }

    /**
     * Malformed tables must fail before polling.
     *
     * @param array $rows Table contents
     */
    #[DataProvider('invalid_table_provider')]
    public function test_invalid_tables(array $rows): void {
        $driver = $this->createMock(CoreDriver::class);
        $driver->expects($this->never())->method('find');
        $context = $this->context($driver);
        $context->expects($this->never())->method('spin');
        $this->expectException(ExpectationException::class);
        $context->the_following_text_assertions_should_hold(new TableNode($rows));
    }

    /**
     * Invalid table shapes and cells.
     *
     * @return array
     */
    public static function invalid_table_provider(): array {
        $header = ['text', 'assertion', 'container', 'selector'];
        return [
            'empty table' => [[]],
            'header only' => [[$header]],
            'wrong columns' => [[['text', 'expectation', 'container', 'selector'], ['x', 'should see', '//main', 'xpath_element']]],
            'unknown assertion' => [[$header, ['x', 'see', '//main', 'xpath_element']]],
            'empty container' => [[$header, ['x', 'should not see', '', 'xpath_element']]],
            'empty selector' => [[$header, ['x', 'should see', '//main', '']]],
            'unknown selector' => [[$header, ['x', 'should see', '//main', 'not_a_selector']]],
            'deprecated named selector' => [[$header, ['x', 'should see', '//main', 'named']]],
        ];
    }

    /**
     * Visibility is checked only in JavaScript sessions, including every matching node.
     *
     * @param bool $javascript Whether visibility can be checked
     * @param string $assertion Expectation
     * @param array $visible Visibility of matching nodes
     * @param bool $passes Expected outcome
     * @param string $text Text to find, including empty outline substitutions
     */
    #[DataProvider('visibility_provider')]
    public function test_visibility(
        bool $javascript,
        string $assertion,
        array $visible,
        bool $passes,
        string $text = 'Target',
    ): void {
        $driver = $this->createMock(CoreDriver::class);
        $nodes = [];
        foreach ($visible as $visibility) {
            $node = $this->createMock(NodeElement::class);
            $node->expects($javascript ? $this->once() : $this->never())->method('isVisible')->willReturn($visibility);
            $nodes[] = $node;
        }
        $context = $this->context($driver, $javascript);
        $container = new NodeElement('//main', $context->getSession());
        $driver->expects($this->exactly(2))->method('find')->willReturnOnConsecutiveCalls([$container], $nodes);
        $context->expects($this->once())->method('spin')->willReturnCallback(
            function ($callback, $args, $timeout, $exception) use ($context, $passes): bool {
                $this->assertSame(\behat_base::get_timeout(), $timeout);
                $args['settleuntil'] = 0;
                $this->assertSame($passes, $callback($context, $args));
                if (!$passes) {
                    throw $exception;
                }
                return true;
            },
        );
        if (!$passes) {
            $this->expectException(ExpectationException::class);
            $this->expectExceptionMessage('Row 1: "' . $text . '" ' . $assertion . ' in "//main" "xpath_element"');
        }
        $context->the_following_text_assertions_should_hold(new TableNode([
            ['text', 'assertion', 'container', 'selector'],
            [$text, $assertion, '//main', 'xpath_element'],
        ]));
    }

    /**
     * Existing "see" semantics.
     *
     * @return array
     */
    public static function visibility_provider(): array {
        return [
            'visible positive' => [true, 'should see', [false, true], true],
            'hidden positive' => [true, 'should see', [false], false],
            'absent positive' => [true, 'should see', [], false],
            'hidden negative' => [true, 'should not see', [false, false], true],
            'visible negative' => [true, 'should not see', [false, true], false],
            'absent negative' => [true, 'should not see', [], true],
            'non-JS positive' => [false, 'should see', [false], true],
            'non-JS negative' => [false, 'should not see', [false], false],
            'non-JS absence' => [false, 'should not see', [], true],
            'empty positive' => [true, 'should see', [true], true, ''],
            'empty hidden positive' => [true, 'should see', [false], false, ''],
            'empty visible negative' => [true, 'should not see', [true], false, ''],
            'empty non-JS positive' => [false, 'should see', [false], true, ''],
        ];
    }

    /**
     * Containers accept the same named and native selectors as individual assertions.
     *
     * @param string $selector Container selector
     * @param string $locator Container locator
     */
    #[DataProvider('container_selector_provider')]
    public function test_container_selectors(string $selector, string $locator): void {
        $driver = $this->createMock(CoreDriver::class);
        $context = $this->context($driver);
        $handler = $context->getSession()->getSelectorsHandler();
        $handler->registerSelector('named_partial', new \behat_partial_named_selector());
        $handler->registerSelector('named_exact', new \behat_exact_named_selector());
        $container = new NodeElement('//main', $context->getSession());
        $text = $this->createMock(NodeElement::class);
        $text->method('isVisible')->willReturn(true);
        $driver->expects($this->exactly(2))->method('find')->willReturnOnConsecutiveCalls([$container], [$text]);
        $context->expects($this->once())->method('spin')->willReturnCallback(
            function ($callback, $args) use ($context): bool {
                $this->assertTrue($callback($context, $args));
                return true;
            },
        );
        $context->the_following_text_assertions_should_hold(new TableNode([
            ['text', 'assertion', 'container', 'selector'],
            ['Expected', 'should see', $locator, $selector],
        ]));
    }

    /**
     * Named selectors used by adopted tables and native Mink selectors.
     *
     * @return array
     */
    public static function container_selector_provider(): array {
        return [
            'field' => ['field', 'type'],
            'fieldset' => ['fieldset', 'Filter 1'],
            'block' => ['block', 'Course overview'],
            'table' => ['table', 'participants'],
            'CSS alias' => ['css_element', '#main'],
            'XPath alias' => ['xpath_element', '//main'],
            'native CSS' => ['css', '#main'],
            'native XPath' => ['xpath', '//main'],
        ];
    }

    /**
     * Negatives share one settling deadline without querying the DOM during that allowance.
     */
    public function test_negatives_share_one_settling_allowance(): void {
        $driver = $this->createMock(CoreDriver::class);
        $context = $this->context($driver);
        $container = new NodeElement('//main', $context->getSession());
        $driver->expects($this->exactly(4))->method('find')->willReturnOnConsecutiveCalls(
            [$container],
            [],
            [$container],
            [],
        );
        $context->expects($this->once())->method('spin')->willReturnCallback(
            function ($callback, $args) use ($context): bool {
                $this->assertEqualsWithDelta(
                    microtime(true) + \behat_base::get_reduced_timeout(),
                    $args['settleuntil'],
                    0.1,
                );
                $this->assertFalse($callback($context, $args));
                $args['settleuntil'] = 0;
                $this->assertTrue($callback($context, $args));
                return true;
            },
        );
        $context->the_following_text_assertions_should_hold(new TableNode([
            ['text', 'assertion', 'container', 'selector'],
            ['First', 'should not see', '//main', 'xpath_element'],
            ['Second', 'should not see', '//main', 'xpath_element'],
        ]));
    }

    /**
     * Positive visibility retries must look up both the container and the text again.
     */
    public function test_dom_is_refreshed_after_stale_visibility(): void {
        $driver = $this->createMock(CoreDriver::class);
        $context = $this->context($driver);
        $firstcontainer = new NodeElement('//old', $context->getSession());
        $secondcontainer = new NodeElement('//new', $context->getSession());
        $stale = $this->createMock(NodeElement::class);
        $stale->method('isVisible')->willThrowException(new StaleElementReferenceException('Replaced'));
        $visible = $this->createMock(NodeElement::class);
        $visible->method('isVisible')->willReturn(true);
        $driver->expects($this->exactly(4))->method('find')->willReturnOnConsecutiveCalls(
            [$firstcontainer],
            [$stale],
            [$secondcontainer],
            [$visible],
        );
        $context->expects($this->once())->method('spin')->willReturnCallback(
            function ($callback, $args) use ($context): bool {
                $this->assertFalse($callback($context, $args));
                $this->assertTrue($callback($context, $args));
                return true;
            },
        );
        $context->the_following_text_assertions_should_hold(new TableNode([
            ['text', 'assertion', 'container', 'selector'],
            ['Updated', 'should see', '//main', 'xpath_element'],
        ]));
    }

    /**
     * Mixed assertions retry together across different containers and preserve literal quotes in text.
     */
    public function test_mixed_assertions_retry_together(): void {
        $driver = $this->createMock(CoreDriver::class);
        $context = $this->context($driver);
        $firstcontainer = new NodeElement('//first', $context->getSession());
        $secondcontainer = new NodeElement('//second', $context->getSession());
        $visible = $this->createMock(NodeElement::class);
        $visible->method('isVisible')->willReturn(true);
        $text = 'Student\'s "quoted" name';
        $literal = \behat_context_helper::escape($text);
        $results = [[$firstcontainer], [], [$secondcontainer], [$visible], [$firstcontainer], [$visible], [$secondcontainer], []];
        $call = 0;
        $driver->expects($this->exactly(8))->method('find')->willReturnCallback(
            function ($xpath) use (&$call, $literal, $results): array {
                if ($call % 4 === 1) {
                    $this->assertStringContainsString('contains(., ' . $literal . ')', $xpath);
                    $this->assertStringContainsString('//first', $xpath);
                }
                return $results[$call++];
            },
        );
        $context->expects($this->once())->method('spin')->willReturnCallback(
            function ($callback, $args) use ($context): bool {
                $args['settleuntil'] = 0;
                $this->assertFalse($callback($context, $args));
                $this->assertTrue($callback($context, $args));
                return true;
            },
        );
        $context->the_following_text_assertions_should_hold(new TableNode([
            ['text', 'assertion', 'container', 'selector'],
            [$text, 'should see', '//first', 'xpath_element'],
            ['Departed', 'should not see', '//second', 'xpath_element'],
        ]));
    }

    /**
     * A positive that previously passed is checked afresh before the group can succeed.
     */
    public function test_successful_positives_are_rechecked_until_the_group_passes(): void {
        $driver = $this->createMock(CoreDriver::class);
        $context = $this->context($driver);
        $container = new NodeElement('//main', $context->getSession());
        $visible = $this->createMock(NodeElement::class);
        $visible->expects($this->exactly(3))->method('isVisible')->willReturn(true);
        $driver->expects($this->exactly(12))->method('find')->willReturnOnConsecutiveCalls(
            [$container],
            [$visible],
            [$container],
            [$visible],
            [$container],
            [],
            [$container],
            [],
            [$container],
            [$visible],
            [$container],
            [],
        );
        $context->expects($this->once())->method('spin')->willReturnCallback(
            function ($callback, $args) use ($context): bool {
                $args['settleuntil'] = 0;
                $this->assertFalse($callback($context, $args));
                $this->assertFalse($callback($context, $args));
                $this->assertTrue($callback($context, $args));
                return true;
            },
        );
        $context->the_following_text_assertions_should_hold(new TableNode([
            ['text', 'assertion', 'container', 'selector'],
            ['Present', 'should see', '//main', 'xpath_element'],
            ['Absent', 'should not see', '//main', 'xpath_element'],
        ]));
    }

    /**
     * Missing containers never satisfy negatives and every failing row is identified.
     */
    public function test_failure_lists_rows_and_missing_containers(): void {
        $driver = $this->createMock(CoreDriver::class);
        $driver->expects($this->exactly(2))->method('find')->willReturn([]);
        $context = $this->context($driver);
        $context->expects($this->once())->method('spin')->willReturnCallback(
            function ($callback, $args, $timeout, $exception) use ($context): never {
                $args['settleuntil'] = 0;
                $this->assertFalse($callback($context, $args));
                throw $exception;
            },
        );
        $this->expectException(ExpectationException::class);
        $this->expectExceptionMessage(
            "Row 1: \"First\" should not see in \"//first\" \"xpath_element\" (container was not found)\n" .
            'Row 2: "Second" should see in "//second" "xpath_element" (container was not found)',
        );
        $context->the_following_text_assertions_should_hold(new TableNode([
            ['text', 'assertion', 'container', 'selector'],
            ['First', 'should not see', '//first', 'xpath_element'],
            ['Second', 'should see', '//second', 'xpath_element'],
        ]));
    }
}
