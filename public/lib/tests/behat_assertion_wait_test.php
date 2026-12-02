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

use Behat\Behat\Definition\Call\DefinitionCall;
use Behat\Behat\Definition\Definition;
use Behat\Gherkin\Node\FeatureNode;
use Behat\Gherkin\Node\StepNode;
use Behat\Mink\Driver\CoreDriver;
use Behat\Mink\Element\NodeElement;
use Behat\Mink\Exception\ExpectationException;
use Behat\Mink\Session;
use Behat\Testwork\Environment\Environment;
use Moodle\BehatExtension\Context\AssertionWait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/lib/behat/classes/behat_context_helper.php');
require_once($CFG->dirroot . '/lib/behat/classes/behat_selectors.php');
require_once($CFG->dirroot . '/lib/tests/behat/behat_general.php');
require_once($CFG->dirroot . '/lib/tests/behat/behat_hooks.php');

/**
 * Tests for sharing negative assertion grace periods.
 *
 * @package    core
 * @category   test
 * @copyright  2026 Andrew Nicols <andrew@nicols.co.uk>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(AssertionWait::class)]
#[CoversClass(\behat_general::class)]
#[CoversClass(\behat_session_trait::class)]
final class behat_assertion_wait_test extends \basic_testcase {
    /**
     * Clear the shared wait state between tests.
     */
    protected function tearDown(): void {
        AssertionWait::reset();
        parent::tearDown();
    }

    /**
     * Build a definition call using a real step's metadata.
     *
     * @param \behat_general $context Context bound to the step
     * @param string $method Definition method
     * @param bool $enabled Whether the feature opts in
     * @return DefinitionCall
     */
    private function definition_call(\behat_general $context, string $method, bool $enabled = true): DefinitionCall {
        $definition = $this->createMock(Definition::class);
        $class = $method === 'i_look_for_exceptions' ? \behat_hooks::class : \behat_general::class;
        $definition->method('getReflection')->willReturn(new ReflectionMethod($class, $method));
        $environment = $this->createMock(Environment::class);
        $environment->method('bindCallee')->willReturn([$context, $method]);
        $feature = new FeatureNode(
            'Assertions',
            null,
            $enabled ? ['shared_assertion_wait'] : [],
            null,
            [],
            'Feature',
            'en',
            null,
            1,
        );

        return new DefinitionCall($environment, $feature, new StepNode('Then', 'assertion', [], 2), $definition, []);
    }

    /**
     * Consecutive negative assertions in separate contexts skip polling once their shared budget is exhausted.
     */
    public function test_negative_assertions_share_expired_budget(): void {
        $driver = $this->createMock(CoreDriver::class);
        $driver->expects($this->exactly(2))->method('find')->willReturn([]);
        $session = new Session($driver);
        AssertionWait::start_step($session, true, 0);

        $pagecontext = $this->createPartialMock(\behat_general::class, ['getSession', 'spin']);
        $pagecontext->method('getSession')->willReturn($session);
        $pagecontext->expects($this->never())->method('spin');
        $pagecontext->assert_page_not_contains_text('Absent');

        $containercontext = $this->createPartialMock(\behat_general::class, ['getSession', 'spin', 'get_selected_node']);
        $containercontext->method('getSession')->willReturn($session);
        $containercontext->method('get_selected_node')->willReturn(new NodeElement('//main', $session));
        $containercontext->expects($this->never())->method('spin');
        $containercontext->assert_element_not_contains_text('Also absent', 'main', 'css_element');
    }

    /**
     * Assertions and internal exception checks preserve the budget, but an action or an untagged feature invalidates it.
     *
     * @param string $method Definition being executed
     * @param bool $enabled Whether the feature opts in
     * @param bool $preserved Whether the exhausted budget should be preserved
     */
    #[DataProvider('step_boundary_provider')]
    public function test_step_boundaries(string $method, bool $enabled, bool $preserved): void {
        $session = new Session($this->createMock(CoreDriver::class));
        $context = $this->createPartialMock(\behat_general::class, ['getSession']);
        $context->method('getSession')->willReturn($session);
        AssertionWait::start_step($session, true, 0);
        $filter = new AssertionWait();
        $call = $this->definition_call($context, $method, $enabled);

        $this->assertSame($call, $filter->filterCall($call));
        $this->assertSame($preserved ? 0.0 : 2.0, AssertionWait::get_timeout($session, 2));
    }

    /**
     * Step boundaries and their expected effect on the shared grace period.
     *
     * @return array
     */
    public static function step_boundary_provider(): array {
        return [
            'positive assertion' => ['assert_page_contains_text', true, true],
            'negative assertion' => ['assert_element_not_contains_text', true, true],
            'internal exception check' => ['i_look_for_exceptions', true, true],
            'action' => ['i_click_on', true, false],
            'untagged feature' => ['assert_page_contains_text', false, false],
        ];
    }

    /**
     * Another browser session and a new assertion block both receive a fresh allowance.
     */
    public function test_actions_sessions_and_scenarios_get_fresh_budgets(): void {
        $session = new Session($this->createMock(CoreDriver::class));
        $other = new Session($this->createMock(CoreDriver::class));
        AssertionWait::start_step($session, true, 0);
        AssertionWait::start_step($other, true, 2);

        $this->assertSame(0.0, AssertionWait::get_timeout($session, 2));
        $this->assertGreaterThan(1, AssertionWait::get_timeout($other, 2));

        AssertionWait::start_step($session, false, 2);
        AssertionWait::start_step($session, true, 2);
        $this->assertGreaterThan(1, AssertionWait::get_timeout($session, 2));

        AssertionWait::reset();
        $this->assertSame(2.0, AssertionWait::get_timeout($other, 2));
    }

    /**
     * Navigation to a new document invalidates a previous document's exhausted allowance.
     */
    public function test_document_change_starts_a_fresh_budget(): void {
        $driver = $this->createMock(CoreDriver::class);
        $driver->method('evaluateScript')->willReturn('new document');
        $session = new Session($driver);
        $context = $this->createPartialMock(\behat_general::class, ['getSession']);
        $context->method('getSession')->willReturn($session);
        AssertionWait::start_step($session, true, 0, 'old document');

        $filter = new AssertionWait();
        $filter->filterCall($this->definition_call($context, 'assert_page_not_contains_text'));

        $timeout = \behat_base::get_reduced_timeout();
        $this->assertGreaterThan($timeout - 1, AssertionWait::get_timeout($session, $timeout));
    }

    /**
     * Newly observed asynchronous work invalidates a settled block, while idle checks preserve it.
     *
     * @param array $pending Pending-JS responses from the browser
     * @param bool $invalidated Whether the previous budget should be invalidated
     */
    #[DataProvider('pending_js_provider')]
    public function test_pending_js_invalidates_the_budget(array $pending, bool $invalidated): void {
        $driver = $this->createMock(CoreDriver::class);
        $driver->expects($this->exactly(count($pending)))->method('evaluateScript')->willReturnOnConsecutiveCalls(...$pending);
        $session = new Session($driver);
        AssertionWait::start_step($session, true, 0);

        $this->assertTrue(\behat_base::wait_for_pending_js_in_session($session));
        $this->assertSame($invalidated ? 2.0 : 0.0, AssertionWait::get_timeout($session, 2));
    }

    /**
     * Browser readiness states between consecutive assertions.
     *
     * @return array
     */
    public static function pending_js_provider(): array {
        return [
            'idle' => [[''], false],
            'AJAX update' => [['report-refresh', ''], true],
            'page loading' => [['incomplete', ''], true],
        ];
    }

    /**
     * Negative assertions outside the opt-in still use their full appearance grace period.
     */
    public function test_untagged_negative_assertions_keep_their_timeout(): void {
        $session = new Session($this->createMock(CoreDriver::class));
        $context = $this->createPartialMock(\behat_general::class, ['getSession', 'spin']);
        $context->method('getSession')->willReturn($session);
        $context->expects($this->once())->method('spin')->willReturnCallback(
            function ($callback, $args, $timeout, $exception): never {
                $this->assertSame((float) \behat_base::get_reduced_timeout(), $timeout);
                throw $exception;
            },
        );

        $context->assert_page_not_contains_text('Absent');
    }

    /**
     * Visibility checks retain their own retry timeout even after the appearance grace period has expired.
     *
     * @param bool $visible Whether the matching node is visible
     */
    #[DataProvider('visibility_provider')]
    public function test_expired_budget_preserves_visibility_checks(bool $visible): void {
        $node = $this->createMock(NodeElement::class);
        $node->method('isVisible')->willReturn($visible);
        $driver = $this->createMock(CoreDriver::class);
        $driver->method('find')->willReturn([$node]);
        $session = new Session($driver);
        AssertionWait::start_step($session, true, 0);
        $context = $this->createPartialMock(\behat_general::class, ['getSession', 'spin']);
        $context->method('getSession')->willReturn($session);
        $context->expects($this->once())->method('spin')->willReturnCallback(
            function ($callback, $args, $timeout) use ($context) {
                $this->assertSame(\behat_base::get_reduced_timeout(), $timeout);
                return $callback($context, $args);
            },
        );

        if ($visible) {
            $this->expectException(ExpectationException::class);
        }
        $context->assert_page_not_contains_text('Matching text');
    }

    /**
     * Visibility states for a matching node.
     *
     * @return array
     */
    public static function visibility_provider(): array {
        return [
            'hidden text passes' => [false],
            'visible text fails' => [true],
        ];
    }

    /**
     * An expired negative grace period must not shorten a positive assertion's normal appearance timeout.
     */
    public function test_positive_assertions_keep_their_timeout(): void {
        $session = new Session($this->createMock(CoreDriver::class));
        AssertionWait::start_step($session, true, 0);
        $context = $this->createPartialMock(\behat_general::class, ['getSession', 'spin']);
        $context->method('getSession')->willReturn($session);
        $context->expects($this->once())->method('spin')->willReturnCallback(
            function ($callback, $args, $timeout, $exception): never {
                $this->assertSame(\behat_base::get_timeout(), $timeout);
                throw $exception;
            },
        );

        $this->expectException(ExpectationException::class);
        $context->assert_page_contains_text('Not yet present');
    }
}
