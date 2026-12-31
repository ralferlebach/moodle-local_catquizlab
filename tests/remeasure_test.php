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

use local_catquizlab\external\job_complete;
use local_catquizlab\local\analysis_population;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\global_control;
use local_catquizlab\local\mass_chain;
use local_catquizlab\local\registry;
use local_catquizlab\local\remeasure;
use local_catquizlab\local\research_package;
use local_catquizlab\local\results_export;
use local_catquizlab\local\results_query;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/remeasure_world.php');
require_once(__DIR__ . '/fixtures/mass_packets.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\remeasure::class)]
/**
 * Sittings that gave no result, chosen by a person and measured again from the first question (#215).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\remeasure
 */
final class remeasure_test extends \advanced_testcase {
    use mass_packets;
    use remeasure_world;

    /** @var string What a sitting is, for "unchanged". */
    protected const ROW = 'id, runid, personid, status, tries, executionid, engineattemptid, tracejson, digestjson, completionjson,
        runtimems, timemodified';

    /**
     * An administrator on a clean site.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        // The setup has transactions of its own.
        $this->preventResetByRollback();
        $this->setAdminUser();
    }

    /**
     * The packets' size is the usual one again.
     *
     * @return void
     */
    protected function tearDown(): void {
        mass_chain::$limit = null;
        parent::tearDown();
    }

    /**
     * Confirm a choice as the page does: what is shown, then its fingerprint.
     *
     * @param mixed[] $choice The choice.
     * @param mixed[]|null $shown What was shown; the preview of now by default.
     * @param string $batch The confirmation's token.
     * @return mixed[]
     */
    protected function confirm(array $choice, ?array $shown = null, string $batch = ''): array {
        $shown ??= remeasure::assess($choice);

        return remeasure::accept($choice, $shown['fingerprint'], $batch ?: random_string(20), 'cooling repaired', 2);
    }

    /**
     * What of the sittings could change, by id.
     *
     * @param int[] $runs The runs.
     * @param int[] $without Sittings left out.
     * @return string[] Id => hash.
     */
    protected function stand(array $runs, array $without = []): array {
        global $DB;

        [$in, $params] = $DB->get_in_or_equal($runs);
        $out = [];
        $rows = $DB->get_recordset_select('local_catquizlab_attempt', "runid {$in}", $params, 'id', self::ROW);
        foreach ($rows as $row) {
            $out[(int) $row->id] = sha1(json_encode($row));
        }
        $rows->close();

        return array_diff_key($out, array_flip($without));
    }

    /**
     * How many valid results a choice of the results has.
     *
     * @param int $experimentid The experiment.
     * @return array{planned: int, collected: int, valid: int}
     */
    protected function funnel(int $experimentid): array {
        $funnel = analysis_population::funnel(new results_query(['experimentid' => $experimentid]));

        return array_map('intval', array_intersect_key($funnel, array_flip(['planned', 'collected', 'valid'])));
    }

    /**
     * Twelve runs of a thousand: 11,969 results and 31 technical ends, none failed. All 31 can be chosen, they alone are
     * played again, and with 31 regular ends the design is complete (DoD01).
     *
     * @return void
     */
    public function test_twelve_thousand_sittings_with_31_technical_ends(): void {
        global $DB;

        $world = $this->world(['classic', 'fastest', 'allsubs'], 2, ['ideal', 'shifted']);
        $this->assertCount(12, $world['runs']);
        // 31 of them, spread: more in some runs than in others, one run without any.
        $technical = [];
        foreach ($world['runs'] as $n => $runid) {
            $ends = array_fill(0, 1000, 'regular');
            foreach (array_slice([3, 250, 600, 999, 77], 0, [5, 4, 3, 3, 3, 3, 2, 2, 2, 2, 2, 0][$n]) as $i) {
                $ends[$i] = $i === 250 ? 'error' : 'timeout';
            }
            foreach ($this->ended($runid, $ends) as $i => $sittingid) {
                if ($ends[$i] !== 'regular') {
                    $technical[] = $sittingid;
                }
            }
        }
        $this->assertCount(31, $technical);
        $this->assertSame(['planned' => 12000, 'collected' => 12000, 'valid' => 11969], $this->funnel($world['experimentid']));
        $others = $this->stand($world['runs'], $technical);

        $choice = remeasure::choice($world['experimentid']);
        $shown = remeasure::assess($choice);
        $totals = $shown['totals'];
        $this->assertSame([11969, 31, 0], [$totals['regular'], $totals['technical'], $totals['exhausted']]);
        $this->assertSame([31, 0], [$shown['eligible'], $shown['blocked']], json_encode(array_column($shown['runs'], 'why')));
        $this->assertSame(31, remeasure::candidates($world['experimentid']));
        $done = $this->confirm($choice, $shown);
        $this->assertSame([true, 31], [$done['ok'], $done['approved']], json_encode($done));
        $this->do_packets();

        $this->assertSame($others, $this->stand($world['runs'], $technical), 'not one of the others is touched');
        $queued = $DB->get_fieldset_select('local_catquizlab_attempt', 'id', 'status = ?', [attempt_scheduler::STATUS_QUEUED]);
        $this->assertEqualsCanonicalizing($technical, array_map('intval', $queued));
        $open = $DB->count_records('local_catquizlab_run', ['status' => registry::STATUS_READY]);
        $this->assertSame(11, $open, 'only runs with one');
        $this->assertSame(['planned' => 12000, 'collected' => 11969, 'valid' => 11969], $this->funnel($world['experimentid']));

        // Each is played to its regular end.
        foreach ($DB->get_records_list('local_catquizlab_attempt', 'id', $technical, '', 'id, runid') as $row) {
            $this->played((int) $row->runid, [(int) $row->id => 'regular']);
        }
        $this->assertSame(['planned' => 12000, 'collected' => 12000, 'valid' => 12000], $this->funnel($world['experimentid']));
        $this->assertSame($others, $this->stand($world['runs'], $technical));
        $rows = remeasure::rows($world['runs']);
        $this->assertCount(31, $rows, 'each once');
        $this->assertSame([['regular']], [array_values(array_unique(array_map(
            static fn(array $row): string => $row['followingend'] === 'se' ? 'regular' : $row['followingend'],
            $rows
        )))]);
        $this->assertSame(0, remeasure::assess($choice)['eligible'], 'nothing left to choose');
    }

    /**
     * One run with every kind of end, by what is shown and what can be chosen. Reading it writes nothing.
     *
     * @return void
     */
    public function test_two_kinds_can_be_chosen_and_the_others_are_said_apart(): void {
        global $DB;

        $world = $this->world();
        $ends = ['regular', 'timeout', 'error', 'closed', 'incomplete', 'unknown', 'exhausted', 'held', 'decided', 'cancelled',
            'open'];
        $of = array_combine($ends, $this->ended($world['runs'][0], $ends));
        $choice = remeasure::choice($world['experimentid']);
        $writes = $DB->perf_get_writes();
        $shown = remeasure::assess($choice);
        $this->assertSame($writes, $DB->perf_get_writes(), 'the preview only reads');
        $this->assertEquals(['regular' => 1, 'exhausted' => 1, 'technical' => 2, 'held' => 1, 'decided' => 1, 'incomplete' => 1,
            'closed' => 1, 'unknown' => 1, 'open' => 1, 'cancelled' => 1], $shown['totals']);
        $this->assertSame([$of['timeout'], $of['error'], $of['exhausted']], array_map('intval', array_keys($shown['rows'])));
        $this->assertSame(['host_timeout', 'engine_error', 'browser_timeout'], array_column($shown['rows'], 'reasoncode'));
        $this->assertSame([3, 0], [$shown['eligible'], $shown['blocked']], json_encode($shown['runs']));
        $this->assertSame([1 => 3], $shown['runs'][$world['runs'][0]]['generations'], 'each for the first time');

        // One kind; one sitting; a sitting that cannot be chosen.
        $exhausted = remeasure::assess(remeasure::choice($world['experimentid'], [], 0, [remeasure::EXHAUSTED]));
        $this->assertSame([$of['exhausted']], array_map('intval', array_keys($exhausted['rows'])));
        $one = remeasure::choice(0, [], $of['error']);
        $this->assertSame([$world['experimentid'], [$world['runs'][0]]], [$one['experimentid'], $one['runids']]);
        $this->assertSame([$of['error']], array_map('intval', array_keys(remeasure::assess($one)['rows'])));
        foreach (['regular', 'closed', 'incomplete', 'unknown', 'held', 'decided', 'cancelled', 'open'] as $end) {
            $choice = remeasure::choice(0, [], $of[$end]);
            $this->assertSame(0, remeasure::assess($choice)['eligible'], $end);
            $this->assertSame('none-eligible', $this->confirm($choice)['reason'], $end);
        }
        $this->assertSame(0, $DB->count_records('local_catquizlab_remeasure'));
    }

    /**
     * A run of another experiment named in the choice is not taken in.
     *
     * @return void
     */
    public function test_runs_of_another_experiment_are_left_out(): void {
        $mine = $this->world();
        $theirs = $this->world();
        $this->ended($mine['runs'][0], ['timeout', 'regular']);
        [$foreign] = $this->ended($theirs['runs'][0], ['timeout', 'regular']);
        $choice = remeasure::choice($mine['experimentid'], array_merge($mine['runs'], $theirs['runs']));
        $this->assertSame($mine['runs'], $choice['runids']);
        $this->assertSame([], remeasure::choice($mine['experimentid'], $theirs['runs'])['runids']);
        $this->assertSame([], remeasure::choice($mine['experimentid'], [], $foreign)['runids'], 'nor by its sitting');
        $before = $this->stand($theirs['runs']);
        $this->assertSame(1, $this->confirm($choice)['approved']);
        $this->assertSame($before, $this->stand($theirs['runs']));
        $this->assertSame('none-eligible', $this->confirm(remeasure::choice($mine['experimentid'], $theirs['runs']))['reason']);
    }

    /**
     * More than the 200 a list shows: as many reads for 260 as for 4, all of them put back, in packets.
     *
     * @return void
     */
    public function test_more_than_a_list_shows_in_as_many_reads(): void {
        global $DB;

        $world = $this->world(['classic'], 2);
        $this->ended($world['runs'][0], ['exhausted', 'timeout', 'regular', 'exhausted']);
        $reads = [];
        $count = static function (array $choice) use (&$reads): array {
            global $DB;
            $from = $DB->perf_get_reads();
            $out = remeasure::assess($choice);
            $reads[] = $DB->perf_get_reads() - $from;

            return $out;
        };
        $this->assertSame(3, $count(remeasure::choice($world['experimentid'], [$world['runs'][0]]))['eligible']);
        $this->ended($world['runs'][1], array_merge(array_fill(0, 260, 'exhausted'), ['regular']));
        $shown = $count(remeasure::choice($world['experimentid'], [$world['runs'][1]]));
        $this->assertSame(260, $shown['eligible']);
        $this->assertSame($reads[0], $reads[1], 'no read per sitting');
        $done = $this->confirm(remeasure::choice($world['experimentid'], [$world['runs'][1]]), $shown);
        $this->assertSame(260, $done['approved']);
        $terms = remeasure::terms(remeasure::PHASE);
        $this->assertSame($terms['limit'], $DB->count_records('local_catquizlab_remeasure', ['state' => remeasure::REQUEUED]));
        $this->do_packets();
        $this->assertSame(260, $DB->count_records('local_catquizlab_attempt', ['runid' => $world['runs'][1],
            'status' => attempt_scheduler::STATUS_QUEUED]));
        $this->assertSame(registry::STATUS_FINISHED, (int) $DB->get_field('local_catquizlab_run', 'status', [
            'id' => $world['runs'][0]]), 'the other run stays finished');
    }

    /**
     * Each condition that is not shown to be the one of then stands in the way, and is named.
     *
     * @return void
     */
    public function test_what_has_changed_stands_in_the_way(): void {
        global $DB;

        $world = $this->world();
        $runid = $world['runs'][0];
        [$timeout, $exhausted] = $this->ended($runid, ['timeout', 'exhausted', 'regular']);
        $choice = remeasure::choice($world['experimentid']);
        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid]);
        $item = $DB->get_record('local_catquizlab_item', ['runid' => $runid], '*', IGNORE_MULTIPLE);
        $param = $DB->get_record_sql('SELECT ip.* FROM {local_catquiz_itemparams} ip JOIN {local_catquiz_items} ci
            ON ci.activeparamid = ip.id WHERE ci.componentid = ? AND ci.catscaleid = ?', [
                $item->questionid, $item->assignedcatscaleid]);
        $person = $DB->get_record_sql('SELECT p.* FROM {local_catquizlab_person} p
            JOIN {local_catquizlab_attempt} a ON a.personid = p.id WHERE a.id = ?', [$exhausted]);
        $manifest = json_decode($run->manifestjson, true);
        $unseeded = $manifest;
        unset($unseeded['config']['seeds']);
        $set = static fn(string $table, int $id, array $to): \Closure => static fn() =>
            $DB->update_record($table, (object) (['id' => $id] + $to));
        $runset = static fn(array $to): \Closure => $set('local_catquizlab_run', $runid, $to);
        $runback = $runset((array) $run);
        $policy = $DB->get_record('local_catquizlab_runlog', ['runid' => $runid, 'event' => local\run_log::ENGINE_POLICY_RECORDED]);
        $starts = $DB->get_records('local_catquizlab_attemptlog', ['runid' => $runid, 'outcome' => 'started']);
        $stamp = static function (?string $engine) use ($DB, $runid): void {
            $DB->set_field('local_catquizlab_attemptlog', 'engine', $engine, ['runid' => $runid, 'outcome' => 'started']);
        };
        $cases = [
            'experiment-deleting' => [
                $set('local_catquizlab_experiment', $world['experimentid'], ['timedeleting' => time()]),
                $set('local_catquizlab_experiment', $world['experimentid'], ['timedeleting' => 0])],
            'run-cancelled' => [$runset(['status' => registry::STATUS_CANCELLED]), $runback],
            'no-activity' => [$runset(['testcmid' => 0]), $runback],
            'no-seeds' => [$runset(['manifestjson' => json_encode($unseeded)]), $runback],
            'engine-differs' => [static fn() => $stamp('1/2/3/abc'), static fn() => $stamp(local\engine_use::now())],
            'engine-changed' => [
                static fn() => $DB->set_field('local_catquizlab_attemptlog', 'engine', '1/2/3/abc', ['id' => key($starts)]),
                static fn() => $stamp(local\engine_use::now())],
            'policy-unproven' => [
                $set('local_catquizlab_runlog', (int) $policy->id, ['event' => 'other']),
                $set('local_catquizlab_runlog', (int) $policy->id, ['event' => $policy->event])],
            'policy-differs' => [
                $set('local_catquizlab_runlog', (int) $policy->id, ['detail' => '{"population":{"state":"on","threshold":7}}']),
                $set('local_catquizlab_runlog', (int) $policy->id, ['detail' => $policy->detail])],
            'pool-broken' => [
                $set('local_catquizlab_item', (int) $item->id, ['questionid' => 0]),
                $set('local_catquizlab_item', (int) $item->id, ['questionid' => $item->questionid])],
            'pool-changed' => [
                $set('local_catquiz_itemparams', (int) $param->id, ['difficulty' => $param->difficulty + 0.5]),
                $set('local_catquiz_itemparams', (int) $param->id, ['difficulty' => $param->difficulty])],
        ];
        // The same by the pool's fingerprint, for what is not compared one by one.
        $cases['pool-changed '] = [
            $set('local_catquizlab_item', (int) $item->id, ['fingerprint' => 'other']),
            $set('local_catquizlab_item', (int) $item->id, ['fingerprint' => $item->fingerprint])];
        foreach ($cases as $code => [$change, $undo]) {
            $this->assertSame(2, remeasure::assess($choice)['eligible'], 'before ' . $code);
            $shown = remeasure::assess($choice);
            $change();
            $now = remeasure::assess($choice);
            $this->assertSame(0, $now['eligible'], $code);
            $this->assertContains(trim($code), $now['runs'][$runid]['why'], $code);
            $this->assertTrue(get_string_manager()->string_exists('remeasure:why_' . trim($code), 'local_catquizlab'), $code);
            $this->assertFalse($this->confirm($choice, $shown)['ok'], $code);
            $undo();
        }

        // Of one sitting: its account, its profile, its engine attempts, its cleanup.
        $sets = [
            'account' => [$set('user', (int) $person->moodleuserid, ['email' => 'someone@example.org']),
                $set('user', (int) $person->moodleuserid, ['email' => 'someone@' . local\simulated_account::DOMAIN])],
            'no-profile' => [$set('local_catquizlab_person', (int) $person->id, ['profilejson' => null]),
                $set('local_catquizlab_person', (int) $person->id, ['profilejson' => $person->profilejson])],
            'finalising' => [$set('local_catquizlab_attempt', $exhausted, ['paramcleanup' => 1]),
                $set('local_catquizlab_attempt', $exhausted, ['paramcleanup' => 0])],
            'identity' => [$set('local_catquizlab_attempt', $exhausted, ['engineattemptid' => 4]), static fn() => null],
        ];
        foreach ($sets as $code => [$change, $undo]) {
            $change();
            $now = remeasure::assess($choice);
            $this->assertSame([1, ''], [$now['eligible'], $now['rows'][$timeout]->why], $code);
            $this->assertSame($code, $now['rows'][$exhausted]->why);
            $undo();
        }
        $this->assertSame(0, $DB->count_records('local_catquizlab_remeasure'));
    }

    /**
     * A confirmation says why, is taken once, and is refused when what it was shown is no longer so, or while the suite rests.
     *
     * @return void
     */
    public function test_a_confirmation_is_what_was_shown_and_taken_once(): void {
        global $DB;

        $world = $this->world();
        [$one, $two] = $this->ended($world['runs'][0], ['timeout', 'exhausted', 'regular']);
        $choice = remeasure::choice($world['experimentid']);
        $shown = remeasure::assess($choice);
        $before = $this->stand($world['runs']);
        $batch = random_string(20);
        $this->assertSame('no-note', remeasure::accept($choice, $shown['fingerprint'], $batch, '  ', 2)['reason']);
        $this->assertSame('no-batch', remeasure::accept($choice, $shown['fingerprint'], 'x', 'why', 2)['reason']);
        foreach (['pause', 'stop'] as $order) {
            global_control::$order(2, 'test');
            $this->assertSame(global_control::hold_reason(), $this->confirm($choice, $shown)['reason'], $order);
            $this->assertNotSame('', global_control::hold_reason());
            set_config('globalcontrol', json_encode(['mode' => 'running', 'seq' => 99, 'opid' => 0]), 'local_catquizlab');
            $DB->delete_records('task_adhoc');
        }
        // One of them is played by somebody else in the meantime.
        $DB->set_field('local_catquizlab_attempt', 'executionid', 77, ['id' => $one]);
        $this->assertSame('changed-since-shown', $this->confirm($choice, $shown)['reason']);
        $DB->set_field('local_catquizlab_attempt', 'executionid', 5000 + $one, ['id' => $one]);
        $this->assertSame($before, $this->stand($world['runs']), 'refused is nothing done');
        $this->assertSame(0, $DB->count_records('local_catquizlab_remeasure'));

        $done = $this->confirm($choice, $shown, $batch);
        $this->assertSame([true, true, 2], [$done['ok'], $done['changed'], $done['approved']]);
        $after = $this->stand($world['runs']);
        $again = $this->confirm($choice, $shown, $batch);
        $this->assertSame([true, false, 'already-approved', 2], array_values($again));
        $this->assertSame('none-eligible', $this->confirm($choice, $shown)['reason'], 'nor with another token');
        $this->assertSame($after, $this->stand($world['runs']));
        $this->assertSame(2, $DB->count_records('local_catquizlab_remeasure'));
        foreach ([$one, $two] as $id) {
            $this->assertSame(1, $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $id,
                'reasoncode' => remeasure::CODE]));
        }
    }

    /**
     * What a sitting held is kept, its engine attempt retired, and it starts as new: the same person, twin and run.
     *
     * @return void
     */
    public function test_what_is_kept_and_what_starts_anew(): void {
        global $DB;

        $world = $this->world();
        [$id] = $this->ended($world['runs'][0], ['timeout', 'regular']);
        $before = $DB->get_record('local_catquizlab_attempt', ['id' => $id]);
        $userid = (int) $DB->get_field('local_catquizlab_person', 'moodleuserid', ['id' => $before->personid]);
        $root = $DB->get_record('local_catquizlab_scalemap', ['runid' => $world['runs'][0], 'parentcatscaleid' => 0]);
        $DB->insert_record('local_catquiz_personparams', (object) ['userid' => $userid, 'catscaleid' => $root->catscaleid,
            'contextid' => $root->contextid, 'ability' => 1.5, 'timecreated' => 1, 'timemodified' => 1]);
        $this->assertTrue($this->confirm(remeasure::choice($world['experimentid']))['ok']);

        $now = $DB->get_record('local_catquizlab_attempt', ['id' => $id]);
        $this->assertSame([$before->runid, $before->personid], [$now->runid, $now->personid]);
        $this->assertSame([attempt_scheduler::STATUS_QUEUED, 0, null, null, null, null], [(int) $now->status, (int) $now->tries,
            $now->engineattemptid, $now->tracejson, $now->digestjson, $now->completionjson]);
        $kept = $DB->get_record('local_catquizlab_remeasure', ['attemptid' => $id]);
        $this->assertSame([$before->tracejson, $before->digestjson, $before->completionjson, $before->engineattemptid,
            $before->executionid, $before->status], [$kept->tracejson, $kept->digestjson, $kept->completionjson,
            $kept->oldengineattemptid, $kept->oldexecutionid, $kept->oldstatus]);
        $this->assertSame([remeasure::REQUEUED, 'cooling repaired', '2', 'host_timeout'], [$kept->state, $kept->note, $kept->userid,
            $kept->reasoncode]);
        $this->assertTrue($DB->record_exists('local_catquizlab_retired', ['engineattemptid' => $before->engineattemptid]));
        $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $before->engineattemptid]), 'the host keeps it');
        $this->assertSame(0, $DB->count_records('local_catquiz_personparams', ['userid' => $userid,
            'contextid' => $root->contextid]), 'no estimate goes over into the new measurement');

        // The report of the process that played it before.
        $this->assertFalse($this->report($id, (int) $before->executionid, (int) $before->engineattemptid));
        $this->assertEquals($now, $DB->get_record('local_catquizlab_attempt', ['id' => $id]));
    }

    /**
     * The new measurement is played with an account that has seen nothing; the one before keeps what it did, goes with the run.
     *
     * With the same account the engine avoided the very questions of the first measurement (its penalty for questions seen,
     * ten days by default): in the real check of 31.12.2026 the two had none in common.
     *
     * @return void
     */
    public function test_the_new_measurement_has_an_account_that_has_seen_nothing(): void {
        global $DB;

        $world = $this->world();
        $runid = $world['runs'][0];
        [$id] = $this->ended($runid, ['timeout', 'regular', 'regular']);
        $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $id]);
        $account = static fn(): \stdClass => $DB->get_record_sql('SELECT u.* FROM {user} u JOIN {local_catquizlab_person} p
            ON p.moodleuserid = u.id WHERE p.id = ?', [$sitting->personid]);
        $person = $DB->get_record('local_catquizlab_person', ['id' => $sitting->personid]);
        $old = $account();
        $courseid = (int) $DB->get_field('local_catquizlab_run', 'courseid', ['id' => $runid]);
        $this->getDataGenerator()->enrol_user($old->id, $courseid, 'student');
        $others = $DB->get_records_menu('local_catquizlab_person', ['runid' => $runid], 'id', 'id, moodleuserid');

        $this->assertTrue($this->confirm(remeasure::choice($world['experimentid']))['ok']);
        $new = $account();
        $this->assertNotSame($old->id, $new->id);
        $this->assertTrue(local\simulated_account::is($new));
        $this->assertStringStartsWith("catlab_r{$runid}_", $new->username);
        $this->assertSame(['1', '0'], [$new->suspended, $new->deleted], 'closed until its sitting is claimed');
        $this->assertSame([], \local_catquiz\catquiz::get_user_question_stats((int) $new->id));
        $this->assertTrue(is_enrolled(\context_course::instance($courseid), (int) $new->id, '', true));
        $this->assertEquals(
            array_column(get_user_roles(\context_course::instance($courseid), (int) $old->id), 'roleid'),
            array_column(get_user_roles(\context_course::instance($courseid), (int) $new->id), 'roleid')
        );
        // Nothing else of the person is another, and nobody else has a new account.
        $person->moodleuserid = $new->id;
        $this->assertEquals($person, $DB->get_record('local_catquizlab_person', ['id' => $person->id]));
        $others[$person->id] = $new->id;
        $this->assertSame($others, $DB->get_records_menu(
            'local_catquizlab_person',
            ['runid' => $runid],
            'id',
            'id, moodleuserid'
        ));
        $this->assertEquals($old, $DB->get_record('user', ['id' => $old->id]), 'the account before is as it was');

        // What it was played in before is still told: by the sitting's page, and as discarded in the counts.
        $state = local\sitting_recovery::state($id);
        $this->assertSame([[(int) $sitting->engineattemptid, true]], array_map(
            static fn(array $c): array => [$c['engineattemptid'], $c['retired']],
            $state['candidates']
        ));
        $figures = local\question_progress::for_runs([$runid => true])[$runid];
        $this->assertSame([1, 5], array_slice(array_values($figures['buckets']['discarded']), 0, 2));
        $this->assertSame([], $figures['diagnostics']);

        // Once more, and a third account.
        $this->played($runid, [$id => 'timeout']);
        $this->assertTrue($this->confirm(remeasure::choice($world['experimentid']))['ok']);
        $third = $account();
        $this->assertCount(3, array_unique([$old->id, $new->id, $third->id]));
        $this->assertSame([(int) $old->id, (int) $new->id], local\simulated_account::earlier($runid));

        // With the run's accounts, two at a time, all of them go, and nobody else's.
        $real = $this->getDataGenerator()->create_user(['username' => "catlab_r{$runid}_somebody"]);
        $removed = 0;
        do {
            $gone = local\purger::delete_simulated_people($runid, 2);
            $removed += (int) ($gone['users'] ?? 0);
        } while (!empty($gone['more']));
        $this->assertSame(5, $removed);
        $this->assertSame(0, $DB->count_records_select('user', 'deleted = 0 AND ' . $DB->sql_like('email', '?'), [
            '%@' . local\simulated_account::DOMAIN]));
        $this->assertSame('0', $DB->get_field('user', 'deleted', ['id' => $real->id]));
    }

    /**
     * A worker's report of a sitting under an execution.
     *
     * @param int $id The sitting.
     * @param int $execution The execution.
     * @param int $engine The engine attempt.
     * @return bool Whether it was applied.
     */
    protected function report(int $id, int $execution, int $engine): bool {
        $answer = job_complete::execute($id, 'finished', 1000, $engine, '', '', 'old-worker', '', $execution);

        return empty($answer['fenced']) && !empty($answer['acknowledged']);
    }

    /**
     * New ends as they come: one regular, one technical again, one refused because it changed between the confirmation and
     * its turn. A technical end counts as none each time, and after the third new measurement there is no other.
     *
     * @return void
     */
    public function test_a_mixed_outcome_is_counted_as_it_is(): void {
        global $DB;

        $world = $this->world();
        $runid = $world['runs'][0];
        [$good, $again, $blocked] = $this->ended($runid, ['timeout', 'timeout', 'exhausted', 'regular', 'regular']);
        $choice = remeasure::choice($world['experimentid']);
        // Two in the first packet; the third one's account is somebody else's when its turn comes.
        mass_chain::$limit = 2;
        $this->assertSame(3, $this->confirm($choice)['approved']);
        $this->assertTrue(remeasure::waiting($runid));
        $userid = (int) $DB->get_field_sql('SELECT p.moodleuserid FROM {local_catquizlab_person} p
            JOIN {local_catquizlab_attempt} a ON a.personid = p.id WHERE a.id = ?', [$blocked]);
        $DB->set_field('user', 'email', 'someone@example.org', ['id' => $userid]);
        $this->do_packets();
        $this->assertFalse(remeasure::waiting($runid));
        $row = $DB->get_record('local_catquizlab_remeasure', ['attemptid' => $blocked]);
        $this->assertSame([remeasure::REFUSED, 'account'], [$row->state, $row->refusal]);
        $this->assertSame(attempt_scheduler::STATUS_FAILED, (int) $DB->get_field('local_catquizlab_attempt', 'status', [
            'id' => $blocked]));

        $this->played($runid, [$good => 'regular', $again => 'timeout']);
        $this->assertSame(['planned' => 5, 'collected' => 4, 'valid' => 3], $this->funnel($world['experimentid']));
        $only = remeasure::choice(0, [], $again);
        for ($n = 2; $n <= remeasure::MOST; $n++) {
            $this->assertSame([$n => 1], remeasure::assess($only)['runs'][$runid]['generations']);
            $this->assertTrue($this->confirm($only)['ok'], 'measurement ' . $n);
            $this->played($runid, [$again => 'timeout']);
        }
        $this->assertSame('generations', remeasure::assess($only)['rows'][$again]->why, 'no endless loop');
        $this->assertSame('none-eligible', $this->confirm($only)['reason']);
        $this->assertSame(['planned' => 5, 'collected' => 4, 'valid' => 3], $this->funnel($world['experimentid']));

        $rows = array_values(array_filter(remeasure::rows([$runid]), static fn(array $r): bool => $r['attemptid'] === $again));
        $this->assertSame([1, 2, 3], array_column($rows, 'number'));
        $this->assertSame(['timeout', 'timeout', 'timeout'], array_map(
            static fn(array $r): string => str_replace('host_', '', $r['followingend']),
            $rows
        ));
        $of = remeasure::of_sittings([$runid]);
        $this->assertSame([[1, 'prefix'], [3, 'same']], [[$of[$good]['remeasurements'], $of[$good]['itemsequence']],
            [$of[$again]['remeasurements'], $of[$again]['itemsequence']]]);
        $this->assertArrayNotHasKey($blocked, $of);
    }

    /**
     * A pause between two packets: what is approved waits, the run is not over, and it goes on after the pause.
     *
     * @return void
     */
    public function test_a_pause_between_packets(): void {
        global $DB;

        $world = $this->world();
        $runid = $world['runs'][0];
        $this->ended($runid, array_merge(array_fill(0, 60, 'exhausted'), ['regular']));
        $this->assertSame(60, $this->confirm(remeasure::choice($world['experimentid']))['approved']);
        $done = $DB->count_records('local_catquizlab_remeasure', ['state' => remeasure::REQUEUED]);
        $this->assertSame(25, $done);
        global_control::pause(2, 'test');
        $chain = $DB->get_record('local_catquizlab_chain', ['phase' => remeasure::PHASE], '*', MUST_EXIST);
        mass_chain::work((int) $chain->id, (int) $chain->packet);
        $this->assertSame($done, $DB->count_records('local_catquizlab_remeasure', ['state' => remeasure::REQUEUED]), 'none more');
        // Those put back are taken from the queue; the run is not over for that.
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_COLLECTED, ['runid' => $runid,
            'status' => attempt_scheduler::STATUS_QUEUED]);
        $this->assertNull(local\run_lifecycle::attempt_finished($runid));
        global_control::resume(2, 'test');
        $this->do_packets();
        mass_chain::close_gaps();
        $this->do_packets();
        $this->assertSame(60, $DB->count_records('local_catquizlab_remeasure', ['state' => remeasure::REQUEUED]));
        $this->assertSame(35, $DB->count_records('local_catquizlab_attempt', ['runid' => $runid,
            'status' => attempt_scheduler::STATUS_QUEUED]));
    }

    /**
     * The new measurement draws the answers the first one drew, item by item, under both ways of drawing and with partial
     * credit; another twin does not.
     *
     * @return void
     */
    public function test_an_item_met_again_is_answered_as_before(): void {
        global $DB;

        $world = $this->world();
        $runid = $world['runs'][0];
        $steps = 0;
        foreach ($DB->get_records('local_catquizlab_item', ['runid' => $runid], 'id', 'id') as $item) {
            // Every other item in three steps.
            if ($steps++ % 2) {
                $DB->update_record('local_catquizlab_item', (object) ['id' => $item->id, 'model' => 'gpcm',
                    'stepsjson' => '[-0.8,0.1,0.9]']);
            }
        }
        [$id] = $this->ended($runid, ['timeout', 'regular']);
        $answers = function () use ($DB, $runid, $id): array {
            $run = $DB->get_record('local_catquizlab_run', ['id' => $runid]);
            $person = $DB->get_record_sql('SELECT p.* FROM {local_catquizlab_person} p
                JOIN {local_catquizlab_attempt} a ON a.personid = p.id WHERE a.id = ?', [$id]);
            $out = [];
            foreach ($DB->get_records('local_catquizlab_item', ['runid' => $runid], 'questionid') as $item) {
                $out[$item->questionid] = local\twin_response::draw(
                    $run,
                    $person,
                    json_decode($person->profilejson, true),
                    $item,
                    [],
                    (int) $item->questionid
                );
            }

            return $out;
        };
        $manifest = json_decode($DB->get_field('local_catquizlab_run', 'manifestjson', ['id' => $runid]), true);
        $this->assertSame(2, local\seed_domains::rng_schema($manifest));
        $old = $manifest;
        unset($old['config']['seeds'][local\seed_domains::DOMAIN_RESPONSE_CRN]);
        foreach ([2 => $manifest, 1 => $old] as $schema => $of) {
            $DB->set_field('local_catquizlab_run', 'manifestjson', json_encode($of), ['id' => $runid]);
            $this->assertSame($schema, local\seed_domains::rng_schema($of));
            $before = $answers();
            $partial = array_filter($before, static fn(array $a): bool => $a['fraction'] > 0 && $a['fraction'] < 1);
            $this->assertNotSame([], $partial, 'some partial credit');
            $this->assertTrue($this->confirm(remeasure::choice(0, [], $id))['ok'], 'schema ' . $schema);
            $this->assertSame($before, $answers(), 'schema ' . $schema . ': the same draw, the same category');
            $this->assertSame([$schema], array_values(array_unique(array_column($before, 'schema'))));
            $this->played($runid, [$id => 'timeout']);
        }
        $rows = remeasure::rows([$runid]);
        $this->assertSame([5, 5], [$rows[0]['commonitems'], $rows[0]['sameanswers']]);

        // Said where it is not so.
        $first = ['items' => [1, 2, 3], 'responses' => [1 => 1.0, 2 => 0.0, 3 => 0.5]];
        $this->assertSame(['commonitems' => 3, 'sameanswers' => 2, 'itemsequence' => 'different'], remeasure::same($first, [
            'items' => [2, 1, 3, 4], 'responses' => [1 => 1.0, 2 => 0.0, 3 => 1.0, 4 => 1.0]]));
        $this->assertSame('prefix', remeasure::same($first, ['items' => [1, 2]] + $first)['itemsequence']);
        $this->assertSame('same', remeasure::same($first, $first)['itemsequence']);
        $this->assertSame('', remeasure::same($first, null)['itemsequence']);
    }

    /**
     * The exports before and after: the other rows are the same to the byte, the sitting's own row says that it was measured
     * again and how it ended first, and the measurements stand beside each other in a table of their own and in the package.
     *
     * @return void
     */
    public function test_the_exports_before_and_after(): void {
        $world = $this->world();
        $runid = $world['runs'][0];
        [$id] = $this->ended($runid, ['timeout', 'regular', 'regular']);
        $all = ['experimentid' => $world['experimentid'], 'validity' => 'all'];
        $read = static function (string $level) use ($all): array {
            results_export::reset_caches();

            return results_export::dataset(new results_query($all), $level)['rows'];
        };
        $before = $read(results_export::LEVEL_ATTEMPT);
        $this->assertSame([], $read(results_export::LEVEL_REMEASUREMENT));
        $this->assertTrue($this->confirm(remeasure::choice($world['experimentid']))['ok']);
        $this->played($runid, [$id => 'regular']);
        $after = $read(results_export::LEVEL_ATTEMPT);
        $this->assertCount(3, $after, 'one result per place in the design');
        $own = static fn(array $rows): array => array_values(array_filter(
            $rows,
            static fn(array $row): bool => (int) $row['attemptid'] === $id
        ))[0];
        $others = static fn(array $rows): array => array_values(array_filter(
            $rows,
            static fn(array $row): bool => (int) $row['attemptid'] !== $id
        ));
        $this->assertSame($others($before), $others($after));
        $this->assertSame([1, 'host_timeout', 'prefix'], [$own($after)['remeasurements'], $own($after)['originalend'],
            $own($after)['itemsequence']]);
        $this->assertSame($own($before)['twinid'], $own($after)['twinid']);

        $rows = $read(results_export::LEVEL_REMEASUREMENT);
        $this->assertCount(1, $rows);
        $this->assertSame(remeasure::COLUMNS, array_keys($rows[0]));
        $this->assertSame([$id, 1, 'host_timeout', 5, 16, 5, 5], [$rows[0]['attemptid'], $rows[0]['number'],
            $rows[0]['previousend'], $rows[0]['previousitems'], $rows[0]['followingitems'], $rows[0]['commonitems'],
            $rows[0]['sameanswers']]);
        // The package has the same table, and its codebook every column of it.
        $path = make_request_directory() . '/package.zip';
        research_package::write_file(['experimentid' => $world['experimentid']], $path);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $csv = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (str_ends_with((string) $zip->getNameIndex($i), 'remeasurements.csv')) {
                $csv = (string) $zip->getFromIndex($i);
            }
        }
        $zip->close();
        $lines = array_values(array_filter(explode("\n", trim($csv))));
        $this->assertCount(2, $lines, 'a head and one row');
        $this->assertStringContainsString('host_timeout', $lines[1]);
        $this->assertStringNotContainsString('@', $csv);
    }
}
