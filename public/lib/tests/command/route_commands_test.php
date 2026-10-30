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

namespace core\command;

use PHPUnit\Framework\Attributes\CoversClass;
use Slim\Factory\AppFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests for the core:route:* commands.
 *
 * @package    core
 * @category   test
 * @copyright  Andrew Lyons <andrew@nicols.co.uk>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(route_list::class)]
#[CoversClass(route_show::class)]
#[CoversClass(route_cache_clear::class)]
final class route_commands_test extends \advanced_testcase {
    public function test_list(): void {
        $tester = $this->get_testable_command('core:route:list');
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('Pattern', $tester->getDisplay());
        $this->assertStringContainsString('route(s) listed.', $tester->getDisplay());
        $this->assertStringNotContainsString('Callable', $tester->getDisplay());
        $this->assertStringNotContainsString('Source', $tester->getDisplay());
    }

    public function test_list_search(): void {
        $tester = $this->get_testable_command('core:route:list');
        $tester->execute(['search' => 'no-route-will-ever-match-this']);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('No routes match the given criteria.', $tester->getDisplay());
    }

    public function test_list_search_filters(): void {
        $tester = $this->get_testable_command('core:route:list');
        $tester->execute([]);
        preg_match('/(\d+) route\(s\) listed/', $tester->getDisplay(), $all);

        $tester->execute(['search' => 'GET']);
        $tester->assertCommandIsSuccessful();
        preg_match('/(\d+) route\(s\) listed/', $tester->getDisplay(), $filtered);

        $this->assertLessThanOrEqual((int) $all[1], (int) $filtered[1]);
    }

    public function test_list_verbose_shows_source(): void {
        $tester = $this->get_testable_command('core:route:list');
        $tester->execute([], ['verbosity' => \Symfony\Component\Console\Output\OutputInterface::VERBOSITY_VERBOSE]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('Callable', $tester->getDisplay());
        $this->assertStringContainsString('Source', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/\.php:\d+/', $tester->getDisplay());

        $tester->execute([]);
        $this->assertStringNotContainsString('Source', $tester->getDisplay());
    }

    public function test_show_not_found(): void {
        $tester = $this->get_testable_command('core:route:show');
        $tester->execute(['uri' => '/no-route-will-ever-match-this']);

        $this->assertEquals(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Route not found', $tester->getDisplay());
    }

    public function test_show_found(): void {
        $tester = $this->get_testable_command('core:route:list');
        $tester->execute([]);
        // Pick the first route without any placeholders from the table so that it can be resolved.
        $this->assertEquals(1, preg_match('/^\|\s+(\/[^\s{|]*)\s+\|\s+GET\b/m', $tester->getDisplay(), $matches));

        $tester = $this->get_testable_command('core:route:show');
        $tester->execute(['uri' => $matches[1]]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('Route callable', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/Route source\s+: .+\.php:\d+/', $tester->getDisplay());
    }

    public function test_route_metadata_in_list(): void {
        $tester = $this->get_metadata_command_tester(route_list::class);
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        $this->assertMatchesRegularExpression(
            '/\|\s+\/deprecated\s+\|.*Deprecated title\s+\|\s+D\s+\|/',
            $tester->getDisplay(),
        );
        $this->assertMatchesRegularExpression('/\|\s+\/route-flag\s+\|.*\|\s+D\s+\|/', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/\|\s+\/ordinary\s+\|.*\|\s+\|/', $tester->getDisplay());
        $this->assertStringContainsString('D = Deprecated', $tester->getDisplay());
        $this->assertStringContainsString('A long route title that should', $tester->getDisplay());
        $this->assertStringContainsString('wrap onto a second line', $tester->getDisplay());

        $tester->execute(['search' => 'long_title_handler']);
        $this->assertStringContainsString('/long-title', $tester->getDisplay());
        $this->assertStringNotContainsString('/ordinary', $tester->getDisplay());
        $this->assertStringNotContainsString('long_title_handler', $tester->getDisplay());

        $tester->execute([], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
        $this->assertMatchesRegularExpression('/\|\s+\/deprecated\s+\|.*\|\s+D\s+\|/', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/\|\s+\/ordinary\s+\|.*\|\s+\|/', $tester->getDisplay());
        $this->assertStringContainsString('long_title_handler', $tester->getDisplay());
        $this->assertStringContainsString('A long route title that should', $tester->getDisplay());
        $this->assertStringContainsString('wrap onto a second line', $tester->getDisplay());
        $this->assertStringContainsString('Source', $tester->getDisplay());

        $tester->execute([], ['decorated' => true]);
        $this->assertStringContainsString("\033[33mD\033[39m", $tester->getDisplay());
    }

    public function test_route_metadata_in_show(): void {
        $tester = $this->get_metadata_command_tester(route_show::class);
        $tester->execute(['uri' => '/deprecated']);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Deprecated title', $display);
        $this->assertMatchesRegularExpression('/Deprecated\s+: Yes/', $display);
        $this->assertStringContainsString('Use replacement instead.', $display);
        $this->assertStringContainsString('since 6.0', $display);
        $this->assertMatchesRegularExpression('/Final deprecation\s+: Yes/', $display);
        $this->assertMatchesRegularExpression('/Deprecation emitted\s*: No/', $display);

        $tester->execute(['uri' => '/route-flag']);
        $this->assertMatchesRegularExpression('/Deprecated\s+: Yes/', $tester->getDisplay());
        $this->assertStringNotContainsString('Deprecation details', $tester->getDisplay());

        $tester->execute(['uri' => '/ordinary']);
        $this->assertMatchesRegularExpression('/Deprecated\s+: No/', $tester->getDisplay());
        $this->assertStringNotContainsString('Route title', $tester->getDisplay());
    }

    public function test_class_deprecation_in_show(): void {
        $tester = $this->get_metadata_command_tester(route_show::class);
        $tester->execute(['uri' => '/class-deprecated']);
        $this->assertMatchesRegularExpression('/Deprecated\s+: Yes/', $tester->getDisplay());
        $this->assertStringContainsString('Use not_deprecated_class instead.', $tester->getDisplay());
    }

    /**
     * Create a command with isolated routes to test metadata.
     *
     * @param string $commandclass The command to test
     * @return CommandTester
     */
    private function get_metadata_command_tester(string $commandclass): CommandTester {
        global $CFG;
        require_once($CFG->dirroot . '/lib/tests/fixtures/deprecated_fixtures.php');

        $app = AppFactory::create();
        $app->get('/deprecated', [self::class, 'deprecated_handler']);
        $app->get('/route-flag', [self::class, 'route_flag_handler']);
        $app->get('/ordinary', static fn() => null);
        $app->get('/long-title', [self::class, 'long_title_handler']);
        $app->get('/class-deprecated', [\core\fixtures\deprecated_class::class, 'not_deprecated_method']);

        $router = $this->createMock(\core\router::class);
        $router->method('get_app')->willReturn($app);
        return new CommandTester(new $commandclass($router));
    }

    /**
     * Route with deprecation metadata.
     */
    #[\core\router\route(title: 'Deprecated title')]
    #[\core\attribute\deprecated(replacement: 'replacement', since: '6.0', final: true, emit: false)]
    public function deprecated_handler(): void {
    }

    /**
     * Route deprecated in its route attribute.
     */
    #[\core\router\route(deprecated: true)]
    public function route_flag_handler(): void {
    }

    /**
     * Route with a long title.
     */
    #[\core\router\route(title: 'A long route title that should wrap onto a second line')]
    public function long_title_handler(): void {
    }

    public function test_cache_clear(): void {
        $this->resetAfterTest();

        $tester = $this->get_testable_command('core:route:cache:clear');
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('Route cache cleared.', $tester->getDisplay());
    }
}
