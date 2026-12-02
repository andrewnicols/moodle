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

namespace Moodle\BehatExtension\Output\Cli;

use Behat\Testwork\Cli\Controller;
use Behat\Testwork\Output\OutputManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Enable configuration-based profiling after CI has selected its CLI formatters.
 *
 * @package    core
 * @category   test
 * @copyright  2026 Andrew Nicols <andrew@nicols.co.uk>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ProfileController implements Controller {
    /** @var OutputManager Formatter manager. */
    private readonly OutputManager $manager;

    /** @var string Output path, optionally containing a {pid} placeholder. */
    private readonly string $outputpath;

    /**
     * Initialise configuration-based profiling.
     *
     * @param OutputManager $manager Formatter manager
     * @param string $outputpath Output path
     */
    public function __construct(OutputManager $manager, string $outputpath) {
        $this->manager = $manager;
        $this->outputpath = $outputpath;
    }

    /**
     * No additional options are needed: profile_output comes from extension configuration.
     *
     * @param Command $command Behat command
     */
    public function configure(Command $command): void {
    }

    /**
     * Enable profiling without replacing CI's progress, pretty or JUnit output.
     *
     * @param InputInterface $input Command input
     * @param OutputInterface $output Command output
     * @return null Continue with the remaining controllers
     */
    public function execute(InputInterface $input, OutputInterface $output): ?int {
        $this->manager->setFormatterParameter(
            'moodle_profile',
            'output_path',
            str_replace('{pid}', (string) getmypid(), $this->outputpath),
        );
        $this->manager->setFormatterParameter('moodle_profile', 'output_decorate', false);
        $this->manager->disableFormatter('moodle_profile');
        $this->manager->enableFormatter('moodle_profile');
        return null;
    }
}
