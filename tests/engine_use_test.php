<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_catquizlab;

use local_catquizlab\local\attempt_history;
use local_catquizlab\local\engine_use;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\engine_use::class)]
/**
 * The engine a run was really played under, as its history and Moodle's upgrade log prove it (#198 AK02).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\engine_use
 */
final class engine_use_test extends \advanced_testcase {
    /** @var int The first version and the second one. */
    protected const A = 2026010100;

    /** @var int The version of the update. */
    protected const B = 2026020200;

    /** @var int When everything begins. */
    protected const T = 1790000000;

    /**
     * What happened, in hours after the beginning, and what is proven of the engine.
     *
     * The run is set up at hour 10, its manifest names version A unless the case says otherwise.
     *
     * @return array<string, array<mixed>> log [hour, version, info], history [hour, outcome, version stamped or null],
     *     manifest version (or false for none), the version proven or the problem.
     */
    public static function courses(): array {
        $install = [1, self::A, 'Plugin installed'];
        $update = static fn(int $hour): array => [$hour, self::B, 'Plugin upgraded'];

        return [
            'the pin untouched' => [[$install], [[20, 'started', null], [21, 'collected', null]], self::A, self::A],
            'the pin untouched, recorded' => [[$install], [[20, 'started', self::A], [20, 'bound', self::A],
                [21, 'collected', null]], self::A, self::A],
            'updated between the setup and the play' => [[$install, $update(15)],
                [[20, 'started', null], [21, 'collected', null]], self::A, self::B],
            'updated between the setup and the play, recorded' => [[$install, $update(15)],
                [[20, 'started', self::B], [21, 'collected', null]], self::A, self::B],
            'updated after the last end' => [[$install, $update(30)],
                [[20, 'started', null], [21, 'collected', null]], self::A, self::A],
            'updated between two tries' => [[$install, $update(22)],
                [[20, 'started', null], [21, 'failed', null], [23, 'started', null], [24, 'collected', null]], self::A,
                'engine-changed-while-played'],
            'updated between two tries, recorded' => [[$install, $update(22)],
                [[20, 'started', self::A], [21, 'failed', null], [23, 'started', self::B], [24, 'collected', null]],
                self::A, 'engine-changed-while-played'],
            'updated between two tries, the log lost' => [[],
                [[20, 'started', self::A], [21, 'failed', null], [23, 'started', self::B], [24, 'collected', null]],
                self::A, 'engine-changed-while-played'],
            'resumed under another engine' => [[$install, $update(20)],
                [[19, 'started', self::A], [21, 'bound', self::B], [24, 'collected', null]], self::A,
                'engine-changed-while-played'],
            'updated while the only try was played' => [[$install, $update(21)],
                [[20, 'started', self::A], [24, 'collected', null]], self::A, 'engine-changed-while-played'],
            'one try of before the recording, one after, the same engine' => [[$install],
                [[20, 'started', null], [21, 'failed', null], [23, 'started', self::A], [24, 'collected', null]], self::A,
                self::A],
            'no upgrade log, only the manifest' => [[], [[20, 'started', null], [21, 'collected', null]], self::A,
                'engine-version-unproven'],
            'no upgrade log, recorded' => [[], [[20, 'started', self::A], [21, 'collected', null]], self::A, self::A],
            'an update begun and never finished' => [[$install, [15, self::B, 'Starting plugin upgrade']],
                [[20, 'started', null], [21, 'collected', null]], self::A, 'engine-version-unproven'],
            'the manifest names another engine than this site had' => [[$install],
                [[20, 'started', null], [21, 'collected', null]], self::B, 'engine-version-unproven'],
            'the manifest names none' => [[$install], [[20, 'started', null], [21, 'collected', null]], false, self::A],
            'sittings of before the history' => [[$install], [], self::A, self::A],
            'sittings of before the history, updated before their last change' => [[$install, $update(15)], [], self::A,
                'engine-changed-while-played'],
        ];
    }

    /**
     * Each course of events: the version proven, or why there is none; nothing written.
     *
     * @dataProvider courses
     * @param mixed[] $log The upgrade log.
     * @param mixed[] $history The history of the run's sitting.
     * @param int|false $manifest The version the manifest names.
     * @param int|string $proven The version, or the problem.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('courses')]
    public function test_what_is_proven(array $log, array $history, int|false $manifest, int|string $proven): void {
        global $DB;

        $this->resetAfterTest();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run(['experimentid' => $generator->create_experiment()->id]);
        $person = $generator->create_person(['runid' => $run->id]);
        $plugins = $manifest === false ? [] : array_fill_keys(engine_use::COMPONENTS, (string) $manifest);
        $DB->update_record('local_catquizlab_run', (object) ['id' => $run->id, 'timecreated' => self::T + 10 * HOURSECS,
            'manifestjson' => json_encode(['plugins' => $plugins, 'engine' => ['githash' => null]])]);
        $sitting = $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id, 'personid' => $person->id,
            'status' => 20, 'tries' => 1, 'timecreated' => self::T + 10 * HOURSECS, 'timemodified' => self::T + 21 * HOURSECS]);
        $DB->delete_records_list('upgrade_log', 'plugin', engine_use::COMPONENTS);
        foreach (engine_use::COMPONENTS as $component) {
            foreach ($log as [$hour, $version, $info]) {
                $DB->insert_record('upgrade_log', (object) ['type' => 0, 'plugin' => $component, 'details' => '',
                    'backtrace' => '', 'userid' => 0, 'version' => $version, 'targetversion' => $version, 'info' => $info,
                    'timemodified' => self::T + $hour * HOURSECS]);
            }
        }
        foreach ($history as [$hour, $outcome, $version]) {
            $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $sitting, 'runid' => $run->id,
                'outcome' => $outcome, 'timecreated' => self::T + $hour * HOURSECS,
                'engine' => $version === null ? null : implode('/', [$version, $version, $version, '-'])]);
        }
        $record = $DB->get_record('local_catquizlab_run', ['id' => $run->id]);
        $use = engine_use::of_runs([$record])[(int) $run->id];

        $this->assertSame(
            array_fill_keys(engine_use::COMPONENTS, is_int($proven) ? (string) $proven : null),
            $use['plugins']
        );
        $this->assertSame(
            is_int($proven) ? [] : array_map(static fn(string $c): string => $proven . ':' . $c, engine_use::COMPONENTS),
            $use['problems']
        );
        $this->assertEquals($record, $DB->get_record('local_catquizlab_run', ['id' => $run->id]), 'nothing filled in');
    }

    /**
     * The same versions from another commit are another engine.
     *
     * @return void
     */
    public function test_the_commit_counts(): void {
        global $DB;

        $this->resetAfterTest();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run(['experimentid' => $generator->create_experiment()->id]);
        $write = static fn(string $commit): int => (int) $DB->insert_record('local_catquizlab_attemptlog', (object) [
            'attemptid' => 1, 'runid' => $run->id, 'outcome' => attempt_history::STARTED, 'timecreated' => time() + 10,
            'engine' => '1/1/1/' . $commit]);
        $write(str_repeat('a', 40));
        $record = $DB->get_record('local_catquizlab_run', ['id' => $run->id]);
        $use = engine_use::of_runs([$record])[(int) $run->id];
        $this->assertSame(str_repeat('a', 40), $use['commit']);
        $this->assertSame([], $use['problems']);
        $write(str_repeat('b', 40));
        $this->assertSame(['engine-changed-while-played:commit'], engine_use::of_runs([$record])[(int) $run->id]['problems']);
    }

    /**
     * An execution writes its engine when it begins and when it goes on, not when it ends.
     *
     * @return void
     */
    public function test_the_history_records_the_engine(): void {
        global $DB;

        $this->resetAfterTest();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run(['experimentid' => $generator->create_experiment()->id]);
        $person = $generator->create_person(['runid' => $run->id]);
        $sitting = $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id, 'personid' => $person->id,
            'status' => 10, 'tries' => 1, 'timecreated' => time(), 'timemodified' => time()]);
        foreach ([attempt_history::STARTED, attempt_history::BOUND, attempt_history::FAILED] as $outcome) {
            attempt_history::record((int) $sitting, $outcome);
        }
        $of = static fn(): array => array_values($DB->get_records_menu(
            'local_catquizlab_attemptlog',
            ['attemptid' => $sitting],
            'id ASC',
            'id, engine'
        ));
        $now = engine_use::now();
        $this->assertSame([$now, $now, null], $of());
        $this->assertStringStartsWith(get_config('local_catquiz', 'version') . '/' . get_config('mod_adaptivequiz', 'version')
            . '/', $now);
        set_config('version', self::B, 'local_catquiz');
        engine_use::reset_caches();
        attempt_history::record((int) $sitting, attempt_history::STARTED);
        $this->assertStringStartsWith(self::B . '/', (string) $of()[3]);
        engine_use::reset_caches();
    }
}
