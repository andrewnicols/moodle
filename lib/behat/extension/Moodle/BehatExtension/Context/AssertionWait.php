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

namespace Moodle\BehatExtension\Context;

use Behat\Behat\Definition\Call\DefinitionCall;
use Behat\Mink\Driver\BrowserKitDriver;
use Behat\Mink\Session;
use Behat\Testwork\Call\Call;
use Behat\Testwork\Call\Filter\CallFilter;
use ReflectionMethod;
use WeakMap;

// phpcs:disable moodle.NamingConventions.ValidFunctionName.LowercaseMethod

/**
 * Share a negative assertion grace period between consecutive read-only steps.
 *
 * Only definitions explicitly marked with ReadOnlyStep preserve the deadline;
 * every other definition invalidates it. Nested implicit polls in a read-only
 * definition make one attempt, leaving retries to the outermost poll.
 *
 * @package    core
 * @category   test
 * @copyright  2026 Andrew Nicols <andrew@nicols.co.uk>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class AssertionWait implements CallFilter {
    /** @var WeakMap<Session, array{deadline: float, document: string}>|null Deadlines shared across contexts. */
    private static ?WeakMap $waits = null;

    /** @var Session|null Session belonging to the currently executing read-only definition. */
    private static ?Session $readonlysession = null;

    /** @var WeakMap<Session, int>|null Active polling depth in each browser session. */
    private static ?WeakMap $spins = null;

    /**
     * Scope read-only classification to one definition execution.
     *
     * @param callable $callback Step execution
     * @return mixed Step result
     */
    public static function run_step(callable $callback): mixed {
        $previous = self::$readonlysession;
        self::$readonlysession = null;
        try {
            return $callback();
        } finally {
            self::$readonlysession = $previous;
        }
    }

    /**
     * Enter a poll and determine whether an outer read-only poll owns retries.
     *
     * @param Session $session Browser session
     * @return bool Whether this poll should make only one attempt
     */
    public static function enter_spin(Session $session): bool {
        self::$spins ??= new WeakMap();
        $depth = self::$spins[$session] ?? 0;
        self::$spins[$session] = $depth + 1;
        return $depth > 0 && self::$readonlysession === $session;
    }

    /**
     * Leave a poll, whether it succeeded, failed or threw an error.
     *
     * @param Session $session Browser session
     */
    public static function leave_spin(Session $session): void {
        if (--self::$spins[$session] === 0) {
            unset(self::$spins[$session]);
        }
    }

    /**
     * Only step definitions can start or invalidate an assertion block.
     *
     * @param Call $call Call being executed
     * @return bool
     */
    public function supportsCall(Call $call): bool {
        return $call instanceof DefinitionCall;
    }

    /**
     * Classify the resolved definition before it executes, including chained steps.
     *
     * @param Call $call Call being executed
     * @return Call
     */
    public function filterCall(Call $call): Call {
        self::$readonlysession = null;
        if (!$call instanceof DefinitionCall) {
            return $call;
        }

        $reflection = $call->getCallee()->getReflection();
        if (
            $reflection instanceof ReflectionMethod &&
            $reflection->getDeclaringClass()->getName() === \behat_hooks::class &&
            $reflection->getName() === 'i_look_for_exceptions'
        ) {
            // This is an automatic framework probe after every step, not a scenario action.
            return $call;
        }

        $callable = $call->getEnvironment()->bindCallee($call->getCallee());
        if (!is_array($callable) || !($callable[0] instanceof \behat_session_interface)) {
            self::reset();
            return $call;
        }

        $session = $callable[0]->getSession();
        if ($session->getDriver() instanceof BrowserKitDriver) {
            self::reset($session);
            return $call;
        }

        $readonly = (bool) $reflection->getAttributes(ReadOnlyStep::class);
        self::$readonlysession = $readonly ? $session : null;
        $document = '';
        if ($readonly) {
            $document = (string) $session->evaluateScript(<<<'JS'
                return (document.__behatAssertionWaitId ??= Date.now() + ':' + Math.random()) + ':' + location.href;
                JS);
        }
        self::start_step($session, $readonly, \behat_base::get_reduced_timeout(), $document);

        return $call;
    }

    /**
     * Start or preserve a read-only block, or invalidate it before an action.
     *
     * @param Session $session Browser session
     * @param bool $readonly Whether the step is explicitly read-only
     * @param int $timeout Grace period in seconds, including the configured timeout multiplier
     * @param string $document Identity of the current document and URL
     */
    public static function start_step(Session $session, bool $readonly, int $timeout, string $document = ''): void {
        if (!$readonly) {
            self::reset($session);
            return;
        }

        self::$waits ??= new WeakMap();
        if (!isset(self::$waits[$session]) || self::$waits[$session]['document'] !== $document) {
            self::$waits[$session] = ['deadline' => microtime(true) + $timeout, 'document' => $document];
        }
    }

    /**
     * Get the remaining appearance grace period without shortening other kinds of wait.
     *
     * @param Session $session Browser session
     * @param int $timeout Normal grace period
     * @return float Remaining seconds, or the normal timeout outside a shared assertion block
     */
    public static function get_timeout(Session $session, int $timeout): float {
        if (!isset(self::$waits[$session])) {
            return (float) $timeout;
        }

        return max(0.0, min($timeout, self::$waits[$session]['deadline'] - microtime(true)));
    }

    /**
     * Forget a session's deadline, or all deadlines between scenarios.
     *
     * @param Session|null $session Session to reset, or null for all sessions
     */
    public static function reset(?Session $session = null): void {
        if ($session === null) {
            self::$waits = null;
        } else if (self::$waits !== null) {
            unset(self::$waits[$session]);
        }
    }
}
