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

use Behat\Behat\Hook\Scope\AfterStepScope;
use Behat\Behat\Tester\Result\StepResult;
use Behat\Gherkin\Node\ExampleNode;
use Behat\Gherkin\Node\FeatureNode;
use Behat\Gherkin\Node\ScenarioInterface;
use Behat\Gherkin\Node\ScenarioNode;
use Behat\Gherkin\Node\StepNode;
use Behat\Testwork\Environment\Environment;
use Behat\Testwork\Suite\Suite;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/lib/tests/behat/behat_hooks.php');

/**
 * Tests for Behat failure artifacts.
 *
 * @package    core
 * @category   test
 * @copyright  2026 Andrew Nicols <andrew@nicols.co.uk>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\behat_hooks::class)]
final class behat_hooks_test extends \advanced_testcase {
    /**
     * Generate a filename using the real hook implementation.
     *
     * @param string $path Repository-relative feature path
     * @param ScenarioInterface $scenario Current scenario or outline example
     * @param string $filetype Dump extension
     * @param string $suitename Behat suite
     * @param string $steptext Failed step text
     * @return string
     */
    private function filename(
        string $path,
        ScenarioInterface $scenario,
        string $filetype = 'html',
        string $suitename = 'default',
        string $steptext = 'the following text assertions should hold:',
    ): string {
        global $CFG;
        $CFG->behat_faildump_path = make_request_directory();
        $suite = $this->createMock(Suite::class);
        $suite->method('getName')->willReturn($suitename);
        $environment = $this->createMock(Environment::class);
        $environment->method('getSuite')->willReturn($suite);
        $feature = new FeatureNode('Shared title', null, [], null, [], 'Feature', 'en', $CFG->root . '/' . $path, 1);
        $step = new StepNode('Then', $steptext, [], 13);
        $scope = new AfterStepScope($environment, $feature, $step, $this->createMock(StepResult::class));
        $context = $this->createPartialMock(\behat_hooks::class, ['get_run_faildump_dir']);
        $context->method('get_run_faildump_dir')->willReturn('run');
        (new \ReflectionProperty($context, 'currentscenario'))->setValue($context, $scenario);
        return (new \ReflectionMethod($context, 'get_faildump_filename'))->invoke($context, $scope, $filetype)[1];
    }

    /**
     * The feature's source path and both scenario and step lines identify ordinary failures.
     */
    public function test_filename_identifies_feature_scenario_and_step(): void {
        $scenario = new ScenarioNode('Scenario', [], [], 'Scenario', 11);
        $filename = $this->filename('public/user/tests/behat/filter_participants.feature', $scenario);
        $this->assertStringStartsWith('public-user-tests-behat-filter_participants_', $filename);
        $this->assertStringContainsString('_scenario-11_step-13_', $filename);
        $this->assertStringEndsWith('.html', $filename);
    }

    /**
     * Even identical example values must not overwrite one another's dumps.
     */
    public function test_outline_examples_have_distinct_dumps(): void {
        $first = new ExampleNode('| same |', [], [], ['value' => 'same'], 51, 'Outline', 1);
        $second = new ExampleNode('| same |', [], [], ['value' => 'same'], 52, 'Outline', 2);
        $path = 'public/user/tests/behat/filter_participants.feature';
        $firstfile = $this->filename($path, $first);
        $secondfile = $this->filename($path, $second);
        $this->assertStringContainsString('_example-51_step-13_', $firstfile);
        $this->assertStringContainsString('_example-52_step-13_', $secondfile);
        $this->assertNotSame($firstfile, $secondfile);
    }

    /**
     * Long names and unsafe suite/step characters remain portable and keep paired dump stems.
     */
    public function test_long_names_remain_safe_and_paired(): void {
        $scenario = new ScenarioNode('Scenario', [], [], 'Scenario', 11);
        $path = 'public/' . str_repeat('long/', 60) . 'feature.feature';
        $suite = str_repeat('../odd suite/', 40);
        $step = str_repeat("quotes \" and / separators \u{2603}", 40);
        $html = $this->filename($path, $scenario, 'html', $suite, $step);
        $png = $this->filename($path, $scenario, 'png', $suite, $step);
        $txt = $this->filename($path, $scenario, 'txt', $suite, $step);
        foreach ([$html, $png, $txt] as $filename) {
            $this->assertLessThanOrEqual(255, strlen($filename));
            $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_-]+\.(html|png|txt)$/D', $filename);
            $this->assertStringContainsString('_scenario-11_step-13_suite-', $filename);
            $this->assertSame(pathinfo($html, PATHINFO_FILENAME), pathinfo($filename, PATHINFO_FILENAME));
        }
    }

    /**
     * Truncated source paths still distinguish otherwise identical failures.
     */
    public function test_truncated_source_paths_remain_distinct(): void {
        $scenario = new ScenarioNode('Scenario', [], [], 'Scenario', 11);
        $prefix = 'public/' . str_repeat('long/', 60);
        $first = $this->filename($prefix . 'first.feature', $scenario);
        $second = $this->filename($prefix . 'second.feature', $scenario);
        $this->assertNotSame($first, $second);
    }
}
