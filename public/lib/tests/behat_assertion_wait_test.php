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
use Behat\Behat\Tester\StepTester;
use Behat\Gherkin\Node\FeatureNode;
use Behat\Gherkin\Node\StepNode;
use Behat\Mink\Driver\CoreDriver;
use Behat\Mink\Element\NodeElement;
use Behat\Mink\Exception\ExpectationException;
use Behat\Mink\Session;
use Behat\Testwork\Environment\Environment;
use Moodle\BehatExtension\Context\AssertionWait;
use Moodle\BehatExtension\EventDispatcher\Tester\ChainedStepTester;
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
 * Tests for shared negative assertion grace periods and nested read-only polling.
 *
 * @package    core
 * @category   test
 * @copyright  2026 Andrew Nicols <andrew@nicols.co.uk>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(AssertionWait::class)]
#[CoversClass(\behat_general::class)]
#[CoversClass(\behat_session_trait::class)]
#[CoversClass(ChainedStepTester::class)]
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
     * @param bool $enabled Whether the legacy feature tag is present
     * @return DefinitionCall
     */
    private function definition_call(\behat_general $context, string $method, bool $enabled = true): DefinitionCall {
        $definition = $this->createMock(Definition::class);
        $class = $method === 'i_look_for_exceptions' ? \behat_hooks::class : $context;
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
     * Assertions and internal exception checks preserve the budget, but an action invalidates it.
     *
     * @param string $method Definition being executed
     * @param bool $enabled Whether the legacy feature tag is present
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
            'untagged feature' => ['assert_page_contains_text', false, true],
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
     * Negative assertions without an established shared budget retain their full appearance grace period.
     */
    public function test_negative_assertions_without_shared_budget_keep_their_timeout(): void {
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

    /**
     * Build a context exposing real polling without using a browser.
     *
     * @param Session $session Browser session
     * @return \behat_general
     */
    private function polling_context(Session $session): \behat_general {
        return new class ($session) extends \behat_general {
            /** @var Session Browser session used by the polling callbacks. */
            private Session $pollingsession;

            /**
             * Initialise the polling context.
             *
             * @param Session $session Browser session
             */
            public function __construct(Session $session) {
                $this->pollingsession = $session;
            }

            /**
             * Return the browser session.
             *
             * @param string|null $name Session name
             * @return Session
             */
            public function getSession($name = null) { // phpcs:ignore moodle.NamingConventions.ValidFunctionName.LowercaseMethod
                return $this->pollingsession;
            }

            /**
             * Execute the real polling implementation.
             *
             * @param callable $callback Callback to poll
             * @param float $timeout Timeout in seconds
             * @return mixed Successful callback result
             */
            public function poll(callable $callback, float $timeout = 0.3): mixed {
                return $this->spin($callback, false, $timeout, new \RuntimeException('Not ready'));
            }
        };
    }

    /**
     * Nested searches get one attempt while the outer read-only poll keeps retrying.
     *
     * @param bool $separatecontext Whether the inner lookup uses another context in the same session
     */
    #[DataProvider('nested_context_provider')]
    public function test_readonly_nested_polling(bool $separatecontext): void {
        $session = new Session($this->createMock(CoreDriver::class));
        $outer = $this->polling_context($session);
        $inner = $separatecontext ? $this->polling_context($session) : $outer;
        $attempts = $lookups = 0;

        $result = AssertionWait::run_step(function () use ($outer, $inner, &$attempts, &$lookups) {
            (new AssertionWait())->filterCall($this->definition_call($outer, 'assert_page_contains_text', false));
            return $outer->poll(function () use ($inner, &$attempts, &$lookups) {
                $attempts++;
                return $inner->poll(function () use (&$attempts, &$lookups) {
                    $lookups++;
                    return $attempts > 1;
                }, 0.6);
            });
        });

        $this->assertTrue($result);
        $this->assertSame(2, $attempts);
        $this->assertSame(2, $lookups);
    }

    /**
     * Contexts can share a session without sharing an object.
     *
     * @return array
     */
    public static function nested_context_provider(): array {
        return [
            'same context' => [false],
            'another context' => [true],
        ];
    }

    /**
     * Nested polling outside a read-only step or in another session retains its normal retries.
     *
     * @param bool $othersession Whether an attributed step searches another session
     */
    #[DataProvider('normal_polling_provider')]
    public function test_other_polling_keeps_retries(bool $othersession): void {
        $session = new Session($this->createMock(CoreDriver::class));
        $outer = $this->polling_context($session);
        $inner = $this->polling_context($othersession ? new Session($this->createMock(CoreDriver::class)) : $session);
        $lookups = 0;

        $result = AssertionWait::run_step(function () use ($outer, $inner, $othersession, &$lookups) {
            $method = $othersession ? 'assert_page_contains_text' : 'i_click_on';
            (new AssertionWait())->filterCall($this->definition_call($outer, $method, false));
            return $outer->poll(function () use ($inner, &$lookups) {
                return $inner->poll(function () use (&$lookups) {
                    return ++$lookups > 1;
                });
            });
        });

        $this->assertTrue($result);
        $this->assertSame(2, $lookups);
    }

    /**
     * Cases which must not suppress an inner poll.
     *
     * @return array
     */
    public static function normal_polling_provider(): array {
        return [
            'unmarked action' => [false],
            'other browser session' => [true],
        ];
    }

    /**
     * The existing step tester restores polling state even when executing a step throws.
     */
    public function test_step_tester_cleans_up_after_failure(): void {
        $session = new Session($this->createMock(CoreDriver::class));
        $context = $this->polling_context($session);
        $call = $this->definition_call($context, 'assert_page_contains_text', false);
        $single = $this->createMock(StepTester::class);
        $single->method('test')->willReturnCallback(function () use ($call, $context) {
            (new AssertionWait())->filterCall($call);
            $context->poll(fn() => throw new \LogicException('Step failed'), 0);
        });

        try {
            (new ChainedStepTester($single))->test($call->getEnvironment(), $call->getFeature(), $call->getStep(), false);
            $this->fail('The step should fail');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Not ready', $exception->getMessage());
        }

        $lookups = 0;
        $this->assertTrue($context->poll(function () use ($context, &$lookups) {
            return $context->poll(function () use (&$lookups) {
                return ++$lookups > 1;
            });
        }));
        $this->assertSame(2, $lookups);
    }

    /**
     * An explicit wait still reaches the driver, even inside a read-only poll.
     */
    public function test_deliberate_wait_is_preserved(): void {
        $driver = $this->createMock(CoreDriver::class);
        $driver->expects($this->once())->method('wait')->with(1000, 'false')->willReturn(true);
        $context = $this->polling_context(new Session($driver));

        AssertionWait::run_step(function () use ($context) {
            (new AssertionWait())->filterCall($this->definition_call($context, 'assert_page_contains_text', false));
            $context->poll(function () use ($context) {
                $context->i_wait_seconds(1);
                return true;
            });
        });
    }

    /**
     * An error escaping nested callbacks must not leave the next outer poll classified as nested.
     */
    public function test_polling_depth_is_restored_after_error(): void {
        $context = $this->polling_context(new Session($this->createMock(CoreDriver::class)));

        AssertionWait::run_step(function () use ($context) {
            (new AssertionWait())->filterCall($this->definition_call($context, 'assert_page_contains_text', false));
            try {
                $context->poll(fn() => $context->poll(fn() => throw new \Error('Callback failed')));
                $this->fail('The callback should fail');
            } catch (\Error $exception) {
                $this->assertSame('Callback failed', $exception->getMessage());
            }

            $attempts = 0;
            $this->assertTrue($context->poll(function () use (&$attempts) {
                return ++$attempts > 1;
            }));
            $this->assertSame(2, $attempts);
        });
    }
}
