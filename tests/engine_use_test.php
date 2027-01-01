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
use local_catquizlab\local\manifest;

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
     *     manifest version (or false for none), the version proven or the problem; and what is known of the commit where it is
     *     not that there is none: false for not known.
     */
    public static function courses(): array {
        $install = [1, self::A, 'Plugin installed'];
        $update = static fn(int $hour): array => [$hour, self::B, 'Plugin upgraded'];

        return [
            'the pin untouched' => [[$install], [[20, 'started', null], [21, 'collected', null]], self::A, self::A],
            'the pin untouched, recorded' => [[$install], [[20, 'started', self::A], [20, 'bound', self::A],
                [21, 'collected', null]], self::A, self::A],
            'updated between the setup and the play' => [[$install, $update(15)],
                [[20, 'started', null], [21, 'collected', null]], self::A, self::B, false],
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
     * @param bool|null $commit null: installed without git; false: the commit is not known.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('courses')]
    public function test_what_is_proven(
        array $log,
        array $history,
        int|false $manifest,
        int|string $proven,
        ?bool $commit = null
    ): void {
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
        $problems = $commit === false ? ['engine-commit-unproven:local_catquiz'] : [];
        $this->assertSame(
            is_int($proven) ? $problems : array_map(static fn(string $c): string => $proven . ':' . $c, engine_use::COMPONENTS),
            $use['problems']
        );
        if (is_int($proven)) {
            $this->assertSame($commit, $use['commit']);
        }
        $stamped = count(array_filter($history, static fn(array $h): bool => $h[2] !== null));
        $open = count(array_filter($history, static fn(array $h): bool => $h[1] === 'started' && $h[2] === null));
        $this->assertSame(
            implode('+', array_filter([$stamped > 0 ? 'history' : '', $stamped === 0 || $open > 0 ? 'upgrade-log' : ''])),
            $use['proof']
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
     * The commit noted at the setup proves nothing of the executions: kept as what it is, and the played one said not known
     * where the history does not record it (re-audit 2026122400).
     *
     * @return void
     */
    public function test_the_setups_commit_is_no_execution(): void {
        global $DB;

        $this->resetAfterTest();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run(['experimentid' => $generator->create_experiment()->id]);
        $setup = str_repeat('a', 40);
        $DB->delete_records_list('upgrade_log', 'plugin', engine_use::COMPONENTS);
        foreach (engine_use::COMPONENTS as $component) {
            $DB->insert_record('upgrade_log', (object) ['type' => 0, 'plugin' => $component, 'details' => '',
                'backtrace' => '', 'userid' => 0, 'version' => self::A, 'targetversion' => self::A,
                'info' => 'Plugin installed', 'timemodified' => self::T]);
        }
        $DB->update_record('local_catquizlab_run', (object) ['id' => $run->id, 'timecreated' => self::T + HOURSECS,
            'manifestjson' => json_encode(['engine' => ['githash' => $setup]])]);
        $write = static fn(string $outcome, ?string $commit): int => (int) $DB->insert_record(
            'local_catquizlab_attemptlog',
            (object) ['attemptid' => 1, 'runid' => $run->id, 'outcome' => $outcome, 'timecreated' => self::T + 2 * HOURSECS,
                'engine' => $commit === null ? null : implode('/', [self::A, self::A, self::A, $commit])]
        );
        $use = static function () use ($DB, $run): array {
            return engine_use::of_runs([$DB->get_record('local_catquizlab_run', ['id' => $run->id])])[(int) $run->id];
        };
        $line = static fn(string $commit): string => implode('/', [self::A, self::A, self::A, $commit]);
        // Nothing recorded: the versions from the upgrade log, no commit — whatever the setup noted.
        $first = $write(attempt_history::STARTED, null);
        $this->assertSame([false, $setup, 'upgrade-log', ['engine-commit-unproven:local_catquiz'], $line('?')], [$use()['commit'],
            $use()['setupcommit'], $use()['proof'], $use()['problems'], engine_use::line($use())]);
        // One execution recorded, one not: still not known, of the run as a whole.
        $write(attempt_history::STARTED, $setup);
        $this->assertSame([false, 'history+upgrade-log'], [$use()['commit'], $use()['proof']]);
        // Both recorded: known, and another one than the setup's.
        $played = str_repeat('b', 40);
        $DB->set_field('local_catquizlab_attemptlog', 'engine', $line($played), ['runid' => $run->id]);
        $this->assertSame([$played, $setup, 'history', [], $line($played)], [$use()['commit'], $use()['setupcommit'],
            $use()['proof'], $use()['problems'], engine_use::line($use())]);
        // Recorded that it could not be read: not known, and not "no git".
        $DB->set_field('local_catquizlab_attemptlog', 'engine', $line('?'), ['id' => $first]);
        $this->assertSame(['engine-commit-unproven:local_catquiz'], $use()['problems']);
        $DB->set_field('local_catquizlab_attemptlog', 'engine', $line('-'), ['runid' => $run->id]);
        $this->assertSame([null, []], [$use()['commit'], $use()['problems']]);
    }

    /**
     * The commit of a checkout however git keeps it; no checkout is said as that, and one that cannot be read as neither.
     *
     * @return void
     */
    public function test_a_checkout_is_told_from_an_installation(): void {
        $dir = make_request_directory();
        $hash = str_repeat('c', 40);
        $this->assertNull(manifest::engine_checkout($dir));
        mkdir($dir . '/.git/refs/heads', 0777, true);
        $this->assertFalse(manifest::engine_checkout($dir));
        file_put_contents($dir . '/.git/HEAD', $hash . "\n");
        $this->assertSame($hash, manifest::engine_checkout($dir), 'detached');
        file_put_contents($dir . '/.git/HEAD', "ref: refs/heads/main\n");
        $this->assertFalse(manifest::engine_checkout($dir), 'a branch without a commit');
        file_put_contents($dir . '/.git/packed-refs', "# pack-refs with: peeled fully-peeled sorted\n$hash refs/heads/main\n");
        $this->assertSame($hash, manifest::engine_checkout($dir), 'packed');
        $other = str_repeat('d', 40);
        file_put_contents($dir . '/.git/refs/heads/main', $other . "\n");
        $this->assertSame($other, manifest::engine_checkout($dir), 'loose, the newer one');
        // A worktree of it.
        $tree = make_request_directory();
        mkdir($dir . '/.git/worktrees/w', 0777, true);
        file_put_contents($tree . '/.git', "gitdir: $dir/.git/worktrees/w\n");
        file_put_contents($dir . '/.git/worktrees/w/HEAD', "ref: refs/heads/main\n");
        file_put_contents($dir . '/.git/worktrees/w/commondir', "../..\n");
        $this->assertSame($other, manifest::engine_checkout($tree), 'a worktree');
        file_put_contents($tree . '/.git', 'nothing');
        $this->assertFalse(manifest::engine_checkout($tree));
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
