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

namespace local_catquizlab;

use local_catquizlab\local\db_readiness;
use local_catquizlab\local\experiment_continue;
use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\experiment_runner;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\experiment_status;
use local_catquizlab\local\live_progress;
use local_catquizlab\local\reproducibility;
use local_catquizlab\local\results_query;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\experiment_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\live_progress::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\experiment_status::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\experiment_continue::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\reproducibility::class)]
/**
 * The plan as the denominator before the first run row (#186 AK05, re-audit 08.12.2026).
 *
 * An experiment saved with a valid plan and no run row yet — the line creates its runs at its turn — showed 0 of 0
 * sittings in its progress, its status and its preview: a denominator only the runs that happen to exist make. Each
 * planned cell is planned and not created yet, everywhere the same, and 0/0 is never a success.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\experiment_service
 * @covers     \local_catquizlab\local\live_progress
 * @covers     \local_catquizlab\local\experiment_status
 * @covers     \local_catquizlab\local\experiment_continue
 * @covers     \local_catquizlab\local\reproducibility
 */
final class planned_without_rows_test extends \advanced_testcase {
    /** @var string[] Six strategies, one planned run each. */
    protected const STRATEGIES = ['classic', 'fastest', 'allsubs', 'highestsub', 'lowestsub', 'relsubs'];

    /** @var int Persons, the sittings of each planned run. */
    protected const PERSONS = 3;

    /**
     * An experiment of six planned runs, saved, none created.
     *
     * @return int The experiment.
     */
    protected function planned_experiment(): int {
        $this->resetAfterTest();
        $this->setAdminUser();
        $definition = experiment_definition::example_baseline();
        $definition['name'] = 'Planned, not created';
        $definition['persons']['count'] = self::PERSONS;
        $definition['sweep']['factors']['strategy'] = self::STRATEGIES;
        $saved = experiment_service::save($definition);
        experiment_service::reset_caches();
        experiment_status::reset();

        return (int) $saved['id'];
    }

    /**
     * Before the first row, progress, status, preview, completeness, results and the capacity need all count the plan:
     * 0 of 18 sittings, 0 of 6 runs, each run named — never 0/0, never complete.
     *
     * @return void
     */
    public function test_the_plan_is_the_denominator_before_the_first_row(): void {
        global $DB;
        $experimentid = $this->planned_experiment();
        $this->assertSame(0, $DB->count_records('local_catquizlab_run', ['experimentid' => $experimentid]));
        $planned = count(self::STRATEGIES) * self::PERSONS;
        $cells = array_values(array_unique(array_column(
            experiment_service::planned_without_rows($experimentid, []),
            'cellkey'
        )));
        $this->assertCount(6, $cells);

        $absent = experiment_service::absent([$experimentid])[$experimentid];
        $this->assertSame(['sittings' => $planned, 'runs' => 6, 'rows' => false], $absent);
        $this->assertSame([], experiment_service::missing_runs($experimentid, []), 'what is created stays as it was');

        $progress = live_progress::snapshot($experimentid);
        $this->assertSame([0, $planned, 0, 6], [$progress['done'], $progress['total'], $progress['percent'],
            $progress['plannedruns']]);
        $this->assertSame([$planned, 6], [$progress['now']['absent'], $progress['now']['absentruns']]);
        foreach ($cells as $cell) {
            $this->assertStringContainsString($cell, $progress['reason'], 'each planned run named');
        }
        $this->assertStringContainsString((string) $planned, $progress['sittingstext']);

        $status = experiment_status::snapshot($experimentid, true);
        $this->assertSame([0, $planned, 0, 6], [$status['done'], $status['total'], $status['runsdone'],
            $status['runstotal']]);
        $this->assertNotContains($status['phase'], ['complete', 'completefailures', 'aggregating']);
        $many = experiment_status::library([$experimentid]);
        $this->assertSame([0, $planned, 6], [$many[$experimentid]['done'], $many[$experimentid]['total'],
            $many[$experimentid]['runstotal']], 'the overview counts as the experiment\'s own status');

        $preview = experiment_continue::preview($experimentid);
        $this->assertSame([true, 'norunsyet'], [$preview['ok'], $preview['reason']]);
        $this->assertSame([6, $planned, 6], [$preview['totals']['runs'], $preview['totals']['planned'],
            $preview['totals']['create']]);
        $this->assertSame($cells, array_values(array_unique(array_column($preview['runs'], 'cellkey'))));

        $complete = reproducibility::completeness($experimentid);
        $this->assertFalse($complete['complete']);
        $this->assertSame([$planned, 0, $planned, 6], [$complete['attempts']['planned'], $complete['attempts']['collected'],
            $complete['attempts']['notcreated'], $complete['runs']['notcreated']]);

        $notcreated = (new results_query(['experimentid' => $experimentid]))->notcreated();
        $this->assertCount(6, $notcreated);
        $this->assertSame($planned, (int) array_sum(array_column($notcreated, 'sittings')));

        $need = db_readiness::plan($experimentid);
        $this->assertSame($planned, $need['sittings'], 'the capacity need of an experiment not created yet');

        // The runner still leaves creating to the line: nothing is "missing" that it would count as failed.
        $state = experiment_runner::state($experimentid);
        $this->assertSame(0, $state['runs']['missing']);
    }

    /**
     * Without a valid plan there is nothing to count, and nothing complete: 0/0 stays 0/0 and no success.
     *
     * @return void
     */
    public function test_no_valid_plan_is_nothing_complete(): void {
        global $DB;
        $experimentid = $this->planned_experiment();
        $DB->set_field('local_catquizlab_experiment', 'configjson', '{}', ['id' => $experimentid]);
        experiment_service::reset_caches();
        experiment_status::reset();

        $this->assertSame(
            ['sittings' => 0, 'runs' => 0, 'rows' => false],
            experiment_service::absent([$experimentid])[$experimentid]
        );
        $progress = live_progress::snapshot($experimentid);
        $this->assertSame([0, 0, ''], [$progress['done'], $progress['total'], $progress['reason']]);
        $this->assertFalse(reproducibility::completeness($experimentid)['complete']);
        $status = experiment_status::snapshot($experimentid, true);
        $this->assertNotContains($status['phase'], ['complete', 'completefailures', 'aggregating']);
    }
}
