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

namespace Moodle\BehatExtension\Output\Formatter;

use Behat\Behat\EventDispatcher\Event\AfterScenarioSetup;
use Behat\Behat\EventDispatcher\Event\AfterScenarioTested;
use Behat\Behat\EventDispatcher\Event\AfterStepSetup;
use Behat\Behat\EventDispatcher\Event\AfterStepTested;
use Behat\Behat\EventDispatcher\Event\BeforeScenarioTeardown;
use Behat\Behat\EventDispatcher\Event\BeforeScenarioTested;
use Behat\Behat\EventDispatcher\Event\BeforeStepTeardown;
use Behat\Behat\EventDispatcher\Event\BeforeStepTested;
use Behat\Behat\Tester\Result\ExecutedStepResult;
use Behat\Testwork\Output\Formatter;
use Behat\Testwork\Output\Printer\OutputPrinter;
use ReflectionMethod;

// phpcs:disable moodle.NamingConventions.ValidFunctionName.LowercaseMethod

/**
 * Stream per-step and scenario lifecycle timings as JSON Lines.
 *
 * Enable with --format=moodle_profile --out=profile.jsonl. Each parallel worker
 * must use its own output file. Completed records survive an interrupted run.
 * Only active steps are retained in memory; no browser commands are added.
 *
 * CI jobs with fixed CLI formatters can instead set
 * $CFG->behat_config['default']['extensions']['Moodle\BehatExtension']['profile_output']
 * to an output path. Use {pid} in the filename to separate workers and reruns.
 *
 * @package    core
 * @category   test
 * @copyright  2026 Andrew Nicols <andrew@nicols.co.uk>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class MoodleProfileFormatter implements Formatter {
    /** @var string Formatter name. */
    private readonly string $name;

    /** @var string Formatter description. */
    private readonly string $description;

    /** @var array Formatter parameters. */
    private array $parameters;

    /** @var OutputPrinter Streaming output printer. */
    private readonly OutputPrinter $printer;

    /** @var array Stack of active steps, including legacy chained steps. */
    private array $steps = [];

    /** @var array|null Current scenario or outline example. */
    private ?array $scenario = null;

    /** @var int Unique step sequence within this process. */
    private int $sequence = 0;

    /** @var string Distinguishes runs when profiles from several workers are combined. */
    private readonly string $runid;

    /**
     * Initialise the formatter.
     *
     * @param string $name Formatter name
     * @param string $description Formatter description
     * @param array $parameters Formatter parameters
     * @param OutputPrinter $printer Streaming output printer
     */
    public function __construct(
        string $name,
        string $description,
        array $parameters,
        OutputPrinter $printer,
    ) {
        $this->name = $name;
        $this->description = $description;
        $this->parameters = $parameters;
        $this->printer = $printer;
        $this->runid = bin2hex(random_bytes(8));
    }

    /**
     * Return the formatter name.
     *
     * @return string
     */
    public function getName(): string {
        return $this->name;
    }

    /**
     * Return the formatter description.
     *
     * @return string
     */
    public function getDescription(): string {
        return $this->description;
    }

    /**
     * Return the streaming output printer.
     *
     * @return OutputPrinter
     */
    public function getOutputPrinter(): OutputPrinter {
        return $this->printer;
    }

    /**
     * Set a formatter parameter.
     *
     * @param string $name Parameter name
     * @param mixed $value Parameter value
     */
    public function setParameter($name, $value): void {
        $this->parameters[$name] = $value;
    }

    /**
     * Get a formatter parameter.
     *
     * @param string $name Parameter name
     * @return mixed
     */
    public function getParameter($name): mixed {
        return $this->parameters[$name] ?? null;
    }

    /**
     * Subscribe only while this formatter is enabled.
     *
     * @return array
     */
    public static function getSubscribedEvents(): array {
        $events = [
            'tester.step_tested.before' => 'beforeStep',
            'tester.step_tested.after_setup' => 'afterStepSetup',
            'tester.step_tested.before_teardown' => 'beforeStepTeardown',
            'tester.step_tested.after' => 'afterStep',
        ];
        foreach (['scenario', 'example'] as $type) {
            $events["tester.{$type}_tested.before"] = 'beforeScenario';
            $events["tester.{$type}_tested.after_setup"] = 'afterScenarioSetup';
            $events["tester.{$type}_tested.before_teardown"] = 'beforeScenarioTeardown';
            $events["tester.{$type}_tested.after"] = 'afterScenario';
        }
        return $events;
    }

    /**
     * Start timing a scenario, before reset and browser setup hooks.
     *
     * @param BeforeScenarioTested $event Scenario event
     */
    public function beforeScenario(BeforeScenarioTested $event): void {
        $this->scenario = [
            'title' => $event->getScenario()->getTitle(),
            'line' => $event->getScenario()->getLine(),
            'started' => $this->get_time(),
            'step_seconds' => 0.0,
        ];
        $this->steps = [];
    }

    /**
     * Finish timing scenario setup.
     *
     * @param AfterScenarioSetup $event Scenario event
     */
    public function afterScenarioSetup(AfterScenarioSetup $event): void {
        $this->scenario['setup_finished'] = $this->get_time();
    }

    /**
     * Start timing scenario teardown, including browser shutdown.
     *
     * @param BeforeScenarioTeardown $event Scenario event
     */
    public function beforeScenarioTeardown(BeforeScenarioTeardown $event): void {
        $this->scenario['body_finished'] = $this->get_time();
    }

    /**
     * Write a completed scenario immediately.
     *
     * @param AfterScenarioTested $event Scenario event
     */
    public function afterScenario(AfterScenarioTested $event): void {
        $end = $this->get_time();
        $frame = $this->scenario;
        $this->write([
            'type' => 'scenario',
            'suite' => $event->getEnvironment()->getSuite()->getName(),
            'feature' => $event->getFeature()->getFile(),
            'scenario' => $frame['title'],
            'scenario_line' => $frame['line'],
            'result' => $event->getTestResult()->getResultCode(),
            ...$this->phases($frame, $end),
            'step_seconds' => round($frame['step_seconds'], 6),
            'outside_steps_seconds' => round(max(0, $end - $frame['started'] - $frame['step_seconds']), 6),
        ]);
        $this->scenario = null;
    }

    /**
     * Start timing a step before its setup hooks.
     *
     * @param BeforeStepTested $event Step event
     */
    public function beforeStep(BeforeStepTested $event): void {
        $parent = $this->steps ? $this->steps[array_key_last($this->steps)]['id'] : null;
        $this->steps[] = [
            'id' => ++$this->sequence,
            'parent' => $parent,
            'started' => $this->get_time(),
            'children' => 0.0,
        ];
    }

    /**
     * Start timing the step body after setup hooks.
     *
     * @param AfterStepSetup $event Step event
     */
    public function afterStepSetup(AfterStepSetup $event): void {
        $this->steps[array_key_last($this->steps)]['setup_finished'] = $this->get_time();
    }

    /**
     * Finish timing the step body before teardown hooks.
     *
     * @param BeforeStepTeardown $event Step event
     */
    public function beforeStepTeardown(BeforeStepTeardown $event): void {
        $this->steps[array_key_last($this->steps)]['body_finished'] = $this->get_time();
    }

    /**
     * Write a completed step and attribute nested time to its parent.
     *
     * @param AfterStepTested $event Step event
     */
    public function afterStep(AfterStepTested $event): void {
        $end = $this->get_time();
        $frame = array_pop($this->steps);
        $duration = $end - $frame['started'];
        if ($this->steps) {
            $this->steps[array_key_last($this->steps)]['children'] += $duration;
        } else if ($this->scenario !== null) {
            $this->scenario['step_seconds'] += $duration;
        }

        $definition = $definitionfile = $definitionline = null;
        $result = $event->getTestResult();
        if ($result instanceof ExecutedStepResult) {
            $reflection = $result->getCallResult()->getCall()->getCallee()->getReflection();
            $definition = $reflection instanceof ReflectionMethod
                ? $reflection->getDeclaringClass()->getName() . '::' . $reflection->getName()
                : $reflection->getName();
            $definitionfile = $reflection->getFileName();
            $definitionline = $reflection->getStartLine();
        }

        $this->write([
            'type' => 'step',
            'suite' => $event->getEnvironment()->getSuite()->getName(),
            'feature' => $event->getFeature()->getFile(),
            'scenario' => $this->scenario['title'] ?? null,
            'scenario_line' => $this->scenario['line'] ?? null,
            'step_id' => $frame['id'],
            'parent_step_id' => $frame['parent'],
            'depth' => count($this->steps),
            'line' => $event->getStep()->getLine(),
            'step' => $event->getStep()->getText(),
            'definition' => $definition,
            'definition_file' => $definitionfile,
            'definition_line' => $definitionline,
            'result' => $result->getResultCode(),
            ...$this->phases($frame, $end),
            'exclusive_seconds' => round(max(0, $duration - $frame['children']), 6),
        ]);
    }

    /**
     * Get elapsed seconds from a monotonic clock.
     *
     * @return float
     */
    protected function get_time(): float {
        return hrtime(true) / 1e9;
    }

    /**
     * Calculate mutually exclusive lifecycle phases.
     *
     * @param array $frame Active step or scenario
     * @param float $end Completion time
     * @return array
     */
    private function phases(array $frame, float $end): array {
        $setup = $frame['setup_finished'] ?? $frame['started'];
        $body = $frame['body_finished'] ?? $setup;
        return [
            'duration_seconds' => round(max(0, $end - $frame['started']), 6),
            'setup_seconds' => round(max(0, $setup - $frame['started']), 6),
            'body_seconds' => round(max(0, $body - $setup), 6),
            'teardown_seconds' => round(max(0, $end - $body), 6),
        ];
    }

    /**
     * Write one self-contained JSON record without retaining completed tests.
     *
     * @param array $record Timing and source information
     */
    private function write(array $record): void {
        $this->printer->writeln(json_encode([
            'schema' => 1,
            'run_id' => $this->runid,
            'pid' => getmypid(),
            ...$record,
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG));
    }
}
