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
use Behat\Behat\Definition\SearchResult;
use Behat\Behat\EventDispatcher\Event\AfterScenarioSetup;
use Behat\Behat\EventDispatcher\Event\AfterScenarioTested;
use Behat\Behat\EventDispatcher\Event\AfterStepSetup;
use Behat\Behat\EventDispatcher\Event\AfterStepTested;
use Behat\Behat\EventDispatcher\Event\BeforeScenarioTeardown;
use Behat\Behat\EventDispatcher\Event\BeforeScenarioTested;
use Behat\Behat\EventDispatcher\Event\BeforeStepTeardown;
use Behat\Behat\EventDispatcher\Event\BeforeStepTested;
use Behat\Behat\Tester\Result\ExecutedStepResult;
use Behat\Behat\Tester\Result\StepResult;
use Behat\Gherkin\Node\FeatureNode;
use Behat\Gherkin\Node\ScenarioLikeInterface;
use Behat\Gherkin\Node\StepNode;
use Behat\Testwork\Call\CallResult;
use Behat\Testwork\Environment\Environment;
use Behat\Testwork\Output\Cli\OutputController;
use Behat\Testwork\Output\OutputManager;
use Behat\Testwork\Output\Printer\OutputPrinter;
use Behat\Testwork\Suite\Suite;
use Behat\Testwork\Tester\Setup\SuccessfulSetup;
use Behat\Testwork\Tester\Setup\SuccessfulTeardown;
use Moodle\BehatExtension\Output\Formatter\MoodleProfileFormatter;
use Moodle\BehatExtension\Output\Cli\ProfileController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Tests for streaming Behat performance profiles.
 *
 * @package    core
 * @category   test
 * @copyright  2026 Andrew Nicols <andrew@nicols.co.uk>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(MoodleProfileFormatter::class)]
#[CoversClass(ProfileController::class)]
final class behat_profile_formatter_test extends \basic_testcase {
    /**
     * Configuration-based profiling survives explicit CI formatters without duplicating subscriptions.
     *
     * @param array $formats Explicit CLI formats
     */
    #[DataProvider('profile_formats_provider')]
    public function test_configured_profile_preserves_cli_formatters(array $formats): void {
        $dispatcher = new EventDispatcher();
        $manager = new OutputManager($dispatcher);
        $progressprinter = $this->createMock(OutputPrinter::class);
        $progressprinter->expects($this->never())->method('setOutputPath');
        $profileprinter = $this->createMock(OutputPrinter::class);
        $profileprinter->expects($this->once())->method('setOutputPath')
            ->with('/shared/behat-profile-' . getmypid() . '.jsonl');
        $manager->registerFormatter(new MoodleProfileFormatter('moodle_progress', 'Progress', [], $progressprinter));
        $manager->registerFormatter(new MoodleProfileFormatter('moodle_profile', 'Profile', [], $profileprinter));

        $outputcontroller = new OutputController($manager);
        $command = new Command('behat');
        $outputcontroller->configure($command);
        $input = new ArrayInput(['--format' => $formats], $command->getDefinition());
        $output = new BufferedOutput();
        $outputcontroller->execute($input, $output);

        $controller = new ProfileController($manager, '/shared/behat-profile-{pid}.jsonl');
        $controller->configure($command);
        $this->assertNull($controller->execute($input, $output));

        $listeners = $dispatcher->getListeners(BeforeStepTested::BEFORE);
        $this->assertCount(2, $listeners);
        $this->assertSame(['moodle_progress', 'moodle_profile'], array_map(
            static fn(array $listener): string => $listener[0]->getName(),
            $listeners,
        ));
    }

    /**
     * CLI combinations used alongside configuration-based profiling.
     *
     * @return array
     */
    public static function profile_formats_provider(): array {
        return [
            'CI chooses other formatters' => [['moodle_progress']],
            'CLI also requests profiling' => [['moodle_progress', 'moodle_profile']],
        ];
    }

    /**
     * Create a formatter with deterministic monotonic times and collect its JSON output.
     *
     * @param array $times Monotonic times
     * @param array $records Decoded output records
     * @return MoodleProfileFormatter
     */
    private function formatter(array $times, array &$records): MoodleProfileFormatter {
        $printer = $this->createMock(OutputPrinter::class);
        $printer->method('writeln')->willReturnCallback(function ($line) use (&$records): void {
            $this->assertStringNotContainsString('<info>', $line);
            $records[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        });
        $formatter = $this->getMockBuilder(MoodleProfileFormatter::class)
            ->setConstructorArgs(['moodle_profile', 'Profile', [], $printer])
            ->onlyMethods(['get_time'])
            ->getMock();
        $formatter->method('get_time')->willReturnOnConsecutiveCalls(...$times);
        return $formatter;
    }

    /**
     * Create a minimal Behat environment and feature.
     *
     * @return array
     */
    private function environment(): array {
        $suite = $this->createMock(Suite::class);
        $suite->method('getName')->willReturn('default');
        $environment = $this->createMock(Environment::class);
        $environment->method('getSuite')->willReturn($suite);
        $feature = new FeatureNode('Profile', null, [], null, [], 'Feature', 'en', '/features/profile.feature', 1);
        return [$environment, $feature];
    }

    /**
     * Exercise all step lifecycle events.
     *
     * @param MoodleProfileFormatter $formatter Formatter under test
     * @param Environment $env Behat environment
     * @param FeatureNode $feature Feature being executed
     * @param StepNode $step Step being executed
     * @param StepResult $result Step result
     */
    private function finish_step(
        MoodleProfileFormatter $formatter,
        Environment $env,
        FeatureNode $feature,
        StepNode $step,
        StepResult $result,
    ): void {
        $formatter->beforeStepTeardown(new BeforeStepTeardown($env, $feature, $step, $result));
        $formatter->afterStep(new AfterStepTested($env, $feature, $step, $result, new SuccessfulTeardown()));
    }

    /**
     * The stream separates hook overhead from execution and identifies the actual definition.
     */
    public function test_step_phases_and_definition_are_recorded(): void {
        [$env, $feature] = $this->environment();
        $step = new StepNode('Then', 'I should see "<info>literal</info>"', [], 42);
        $definition = $this->createMock(Definition::class);
        $definition->method('getReflection')->willReturn(new ReflectionMethod($this, __FUNCTION__));
        $call = new DefinitionCall($env, $feature, $step, $definition, []);
        $result = new ExecutedStepResult(new SearchResult($definition), new CallResult($call, null));
        $records = [];
        $formatter = $this->formatter([10.0, 11.0, 14.0, 16.0], $records);

        $formatter->beforeStep(new BeforeStepTested($env, $feature, $step));
        $formatter->afterStepSetup(new AfterStepSetup($env, $feature, $step, new SuccessfulSetup()));
        $this->finish_step($formatter, $env, $feature, $step, $result);

        $this->assertCount(1, $records);
        $record = $records[0];
        $this->assertSame('step', $record['type']);
        $this->assertSame($step->getText(), $record['step']);
        $this->assertSame(42, $record['line']);
        $this->assertSame(self::class . '::' . __FUNCTION__, $record['definition']);
        $this->assertEquals(1, $record['setup_seconds']);
        $this->assertEquals(3, $record['body_seconds']);
        $this->assertEquals(2, $record['teardown_seconds']);
        $this->assertEquals(6, $record['duration_seconds']);
        $this->assertEquals(6, $record['exclusive_seconds']);
    }

    /**
     * Nested chained steps do not double-count time in the parent's exclusive duration.
     */
    public function test_nested_steps_have_exclusive_durations(): void {
        [$env, $feature] = $this->environment();
        $parent = new StepNode('Given', 'parent', [], 2);
        $child = new StepNode('Given', 'child', [], 2);
        $result = $this->createMock(StepResult::class);
        $result->method('getResultCode')->willReturn(StepResult::PASSED);
        $records = [];
        $formatter = $this->formatter([0.0, 1.0, 2.0, 3.0, 5.0, 6.0, 8.0, 9.0], $records);

        $formatter->beforeStep(new BeforeStepTested($env, $feature, $parent));
        $formatter->afterStepSetup(new AfterStepSetup($env, $feature, $parent, new SuccessfulSetup()));
        $formatter->beforeStep(new BeforeStepTested($env, $feature, $child));
        $formatter->afterStepSetup(new AfterStepSetup($env, $feature, $child, new SuccessfulSetup()));
        $this->finish_step($formatter, $env, $feature, $child, $result);
        $this->finish_step($formatter, $env, $feature, $parent, $result);

        $this->assertCount(2, $records);
        $this->assertSame(1, $records[0]['depth']);
        $this->assertSame($records[1]['step_id'], $records[0]['parent_step_id']);
        $this->assertEquals(4, $records[0]['exclusive_seconds']);
        $this->assertEquals(9, $records[1]['duration_seconds']);
        $this->assertEquals(5, $records[1]['exclusive_seconds']);
    }

    /**
     * Scenario setup and teardown are visible even when no steps execute.
     */
    public function test_scenario_lifecycle_is_recorded_without_steps(): void {
        [$env, $feature] = $this->environment();
        $scenario = $this->createMock(ScenarioLikeInterface::class);
        $scenario->method('getTitle')->willReturn('Reset and browser lifecycle');
        $scenario->method('getLine')->willReturn(7);
        $result = $this->createMock(StepResult::class);
        $result->method('getResultCode')->willReturn(StepResult::FAILED);
        $records = [];
        $formatter = $this->formatter([0.0, 2.0, 7.0, 10.0], $records);

        $formatter->beforeScenario(new BeforeScenarioTested($env, $feature, $scenario));
        $formatter->afterScenarioSetup(new AfterScenarioSetup($env, $feature, $scenario, new SuccessfulSetup()));
        $formatter->beforeScenarioTeardown(new BeforeScenarioTeardown($env, $feature, $scenario, $result));
        $formatter->afterScenario(new AfterScenarioTested($env, $feature, $scenario, $result, new SuccessfulTeardown()));

        $this->assertCount(1, $records);
        $this->assertSame('scenario', $records[0]['type']);
        $this->assertSame(7, $records[0]['scenario_line']);
        $this->assertSame(StepResult::FAILED, $records[0]['result']);
        $this->assertEquals(2, $records[0]['setup_seconds']);
        $this->assertEquals(3, $records[0]['teardown_seconds']);
        $this->assertEquals(10, $records[0]['outside_steps_seconds']);
    }
}
