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

use local_catquizlab\external\hub_fetch_results;
use local_catquizlab\external\hub_submit_run;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\hub;
use local_catquizlab\local\hub_client;
use local_catquizlab\local\registry;
use local_catquizlab\local\result_aggregator;
use local_catquizlab\local\run_package;
use local_catquizlab\local\scale_provisioner;
use local_catquizlab\local\subscale_evaluator;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\hub::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\hub_client::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\run_package::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\external\hub_submit_run::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\external\hub_fetch_results::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\task\hub_compute::class)]
/**
 * A finished run on its way to the central installation (#203).
 *
 * One site plays both parts: it builds the package as an installation that runs experiments, and takes it as a hub.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\hub
 * @covers     \local_catquizlab\local\hub_client
 * @covers     \local_catquizlab\local\run_package
 * @covers     \local_catquizlab\external\hub_submit_run
 * @covers     \local_catquizlab\external\hub_fetch_results
 * @covers     \local_catquizlab\task\hub_compute
 */
final class hub_test extends \advanced_testcase {
    /** @var array<int, string> The run's scales: id of the engine => "category:subscale". */
    protected const SCALES = [101 => '1:1', 102 => '1:2', 201 => '2:1', 202 => '2:2'];

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->preventResetByRollback();
        set_config('hub_offered', 1, 'local_catquizlab');
    }

    protected function tearDown(): void {
        hub::$beforecommit = null;
        parent::tearDown();
    }

    /**
     * A finished run: two strata, a twin pair, a failed and a cancelled sitting, a deviating profile, its figures.
     *
     * @param mixed[] $record What of the run differs.
     * @return \stdClass
     */
    protected function run_of(array $record = []): \stdClass {
        global $DB;

        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run($record + ['cellkey' => 'cell-x', 'masterseed' => 7, 'seed' => 4711,
            'manifestjson' => '{"engine":{"git":"abc"},"empty":{}}']);
        $now = ['timecreated' => 1, 'timemodified' => 1];
        $DB->insert_record('local_catquizlab_scalemap', (object) (['runid' => $run->id, 'catscaleid' => 100,
            'parentcatscaleid' => 5, 'level' => 0, 'name' => 'Root', 'nodekey' => 'root'] + $now));
        foreach (self::SCALES as $id => $key) {
            [$c, $s] = array_map('intval', explode(':', $key));
            $DB->insert_record('local_catquizlab_scalemap', (object) (['runid' => $run->id, 'catscaleid' => $id,
                'parentcatscaleid' => 100, 'level' => scale_provisioner::LEVEL_SUBSCALE, 'categoryindex' => $c,
                'subscaleindex' => $s, 'name' => $key, 'nodekey' => "c{$c}s{$s}"] + $now));
        }
        foreach ([501, 502, 503] as $i => $questionid) {
            $DB->insert_record('local_catquizlab_item', (object) ['runid' => $run->id, 'questionid' => $questionid,
                'itemname' => "I$i", 'model' => 'raschbirnbaum', 'truedifficulty' => 0.12345 * $i, 'storeddifficulty' => 0.1,
                'discrimination' => 1.1, 'guessing' => 0, 'truecategory' => 1, 'truesubscale' => 1, 'itemkey' => "k$i",
                'timecreated' => 1]);
        }
        $statuses = [attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_VALIDATED,
            attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_FAILED, attempt_scheduler::STATUS_CANCELLED];
        foreach ($statuses as $i => $status) {
            $person = $generator->create_person(['runid' => $run->id, 'stratum' => $i % 2 ? 'conforming' : 'chaotic',
                'twinid' => "t$i", 'twinindex' => $i, 'severity' => $i % 2 ? 'none' : 'strong', 'abilityglobal' => 0.33333 * $i - 1,
                'profilejson' => json_encode(['global' => 0.1 * $i, 'categories' => [
                    ['index' => 1, 'theta' => 0.2, 'subscales' => [
                        ['index' => 1, 'theta' => -1.1 + 0.1 * $i], ['index' => 2, 'theta' => 0.6]]],
                    ['index' => 2, 'theta' => -0.2, 'subscales' => [
                        ['index' => 1, 'theta' => 0.31], ['index' => 2, 'theta' => -0.7]]]]])]);
            $played = $status !== attempt_scheduler::STATUS_FAILED && $status !== attempt_scheduler::STATUS_CANCELLED;
            $DB->insert_record('local_catquizlab_attempt', (object) (['runid' => $run->id, 'personid' => $person->id,
                'status' => $status, 'engineattemptid' => 9000 + $i, 'runtimems' => 1000 + 7 * $i,
                'tracejson' => $played ? json_encode([
                    'finaltheta' => 1 / 3 * $i - 0.9, 'finalse' => 0.31 + 0.01 * $i, 'finalsesource' => 'engine-root',
                    'items' => [501, 502, 503], 'nitems' => 3, 'responses' => ['501' => 1.0, '502' => 0.0, '503' => 1.0],
                    'note' => 'ä€', 'empty' => new \stdClass(),
                    'scaleabilities' => [101 => -1.0 + 0.07 * $i, 102 => 0.5, 201 => 0.3 - 0.2 * $i, 202 => -0.8],
                ]) : null] + $now));
        }
        result_aggregator::aggregate((int) $run->id);
        subscale_evaluator::evaluate_run((int) $run->id);
        $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_FINISHED, ['id' => $run->id]);

        return $DB->get_record('local_catquizlab_run', ['id' => $run->id]);
    }

    /**
     * An account of another installation: may transfer, nothing else.
     *
     * @return \stdClass
     */
    protected function node(): \stdClass {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $role = $DB->get_field('role', 'id', ['shortname' => 'hubnode'])
            ?: $this->getDataGenerator()->create_role(['shortname' => 'hubnode']);
        assign_capability('local/catquizlab:hubtransfer', CAP_ALLOW, $role, \context_system::instance()->id, true);
        role_assign($role, $user->id, \context_system::instance()->id);

        return $user;
    }

    /**
     * How many rows every table of the plugin has, the transfers apart.
     *
     * @return int[]
     */
    protected function counts(): array {
        global $DB;

        $out = [];
        foreach ($DB->get_tables(false) as $table) {
            if (str_starts_with($table, 'local_catquizlab_') && $table !== 'local_catquizlab_transfer') {
                $out[$table] = $DB->count_records($table);
            }
        }
        $out['user'] = $DB->count_records('user');

        return $out;
    }

    /**
     * What a hub holds: entries, packages, tasks.
     *
     * @return int[]
     */
    protected function held(): array {
        global $DB;

        return [$DB->count_records('local_catquizlab_transfer', ['direction' => hub::RECEIVED]),
            $DB->count_records_select('files', "filearea = 'hubpackage' AND filename <> '.'"),
            count(\core\task\manager::get_adhoc_tasks('\local_catquizlab\task\hub_compute'))];
    }

    /**
     * Run the hub's queued work.
     *
     * @return void
     */
    protected function work(): void {
        global $USER;

        $caller = $USER;
        ob_start();
        $this->runAdhocTasks('\local_catquizlab\task\hub_compute');
        ob_end_clean();
        $this->setUser($caller);
    }

    /**
     * The hub computes from the package alone exactly what the node computed, and keeps the received run apart.
     *
     * @return void
     */
    public function test_a_run_arrives_whole_and_its_figures_are_the_same(): void {
        global $DB;

        $run = $this->run_of();
        $package = run_package::build((int) $run->id);
        $this->assertSame($package, run_package::build((int) $run->id), 'the same run, the same bytes');
        $data = json_decode($package['payload'], true);
        $this->assertSame([7, 4711, 1], [$data['run']['masterseed'], $data['run']['seed'], $data['run']['replication']]);
        $this->assertSame($run->manifestjson, $data['run']['manifestjson']);
        foreach (array_values($DB->get_records('local_catquizlab_attempt', ['runid' => $run->id], 'id')) as $i => $attempt) {
            $this->assertSame($attempt->tracejson, $data['attempts'][$i]['tracejson'], 'a trace byte for byte');
        }
        $this->assertSame(['t0', 0, 'strong'], array_values(array_intersect_key(
            $data['persons'][0],
            ['twinid' => 0, 'twinindex' => 0, 'severity' => 0]
        )));
        // The node's own ids and accounts stay there.
        $this->assertStringNotContainsString('9001', $package['payload']);
        $this->assertStringNotContainsString('engineattemptid', $package['payload']);

        set_config('instancerole', 'hub', 'local_catquizlab');
        $before = $this->counts();
        $this->setUser($this->node());
        $before['user']++;
        $said = hub_submit_run::execute($package['payload'], $package['hash']);
        $said = \core_external\external_api::clean_returnvalue(hub_submit_run::execute_returns(), $said);
        $this->assertSame([true, true, 'pending', $package['runref']], [$said['accepted'], $said['verified'], $said['state'],
            $said['runref']]);
        $this->assertSame('pending', hub_fetch_results::execute($package['runref'])['state']);
        $this->assertFalse(hub_fetch_results::execute($package['runref'])['available']);
        $this->work();
        $answer = hub_fetch_results::execute($package['runref']);
        \core_external\external_api::clean_returnvalue(hub_fetch_results::execute_returns(), $answer);
        $this->assertSame([true, 'ready'], [$answer['available'], $answer['state']]);
        $result = json_decode($answer['resultsjson'], true);

        $local = $DB->get_records('local_catquizlab_result', ['runid' => $run->id], 'id', 'id, metric, scope, value, detailjson');
        $this->assertSame([], $result['comparison']['different']);
        $this->assertSame(count($local), $result['comparison']['equal']);
        $this->assertCount(count($local), $result['results']);
        $theirs = array_column($result['results'], 'value', 'metric');
        $this->assertNotNull($theirs['dpf_localrmse']);
        foreach ($local as $row) {
            foreach ($result['results'] as $his) {
                if ([$his['scope'], $his['metric']] === [$row->scope, $row->metric]) {
                    $this->assertSame($row->value === null, $his['value'] === null, $row->metric);
                    $this->assertEqualsWithDelta((float) $row->value, (float) $his['value'], 1e-9, $row->scope . $row->metric);
                }
            }
        }
        $this->assertSame($before, $this->counts(), 'a received run is no run of this site');
    }

    /**
     * Sittings that were measured again are named in what is sent (#215): which, how often, and how the one before ended.
     *
     * @return void
     */
    public function test_new_measurements_are_named(): void {
        global $DB;

        $run = $this->run_of();
        $before = json_decode(run_package::build((int) $run->id)['payload'], true);
        $ids = array_keys($DB->get_records('local_catquizlab_attempt', ['runid' => $run->id], 'id', 'id'));
        foreach ([[1, 'requeued'], [2, 'requeued'], [3, 'refused']] as [$generation, $state]) {
            $DB->insert_record('local_catquizlab_remeasure', (object) ['attemptid' => $ids[1], 'runid' => $run->id,
                'experimentid' => $run->experimentid, 'generation' => $generation, 'batch' => 'b' . $generation,
                'kind' => 'technical', 'reasoncode' => 'timelimit', 'state' => $state, 'oldstatus' => 3, 'timecreated' => 1]);
        }
        $package = run_package::build((int) $run->id);
        $data = json_decode($package['payload'], true);
        $manifest = json_decode($data['run']['manifestjson'], true);
        $this->assertSame([
            ['attempt' => 1, 'number' => 1, 'kind' => 'technical', 'previousend' => 'timelimit'],
            ['attempt' => 1, 'number' => 2, 'kind' => 'technical', 'previousend' => 'timelimit'],
        ], $manifest['remeasurements']);
        unset($manifest['remeasurements']);
        $this->assertSame(json_decode((string) $run->manifestjson, true) ?: [], $manifest, 'the rest as it was stored');
        unset($data['run']['manifestjson'], $before['run']['manifestjson']);
        $this->assertSame($before, $data, 'and nothing else is different');
        $this->assertNotEmpty(run_package::read($package['payload'], $package['hash']), 'a hub takes it');
    }

    /**
     * Two installations with the same cell, and even the same run reference: each sees its own.
     *
     * @return void
     */
    public function test_two_sources_are_kept_apart(): void {
        $one = $this->run_of();
        $two = $this->run_of(['seed' => 99, 'experimentid' => $one->experimentid]);
        $this->assertSame($one->cellkey, $two->cellkey);
        $packages = [run_package::build((int) $one->id), run_package::build((int) $two->id)];
        $this->assertNotSame($packages[0]['runref'], $packages[1]['runref']);
        set_config('instancerole', 'hub', 'local_catquizlab');
        $nodes = [$this->node(), $this->node()];
        foreach ([0, 1] as $i) {
            $this->setUser($nodes[$i]);
            $this->assertTrue(hub_submit_run::execute($packages[$i]['payload'], $packages[$i]['hash'])['accepted']);
        }
        $this->work();
        $this->setUser($nodes[1]);
        $this->assertTrue(hub_fetch_results::execute($packages[1]['runref'])['available']);
        $this->assertSame('unknown', hub_fetch_results::execute($packages[0]['runref'])['state'], 'the other one\'s run');
        // The same package from both: two entries, neither touches the other.
        $this->assertTrue(hub_submit_run::execute($packages[0]['payload'], $packages[0]['hash'])['accepted']);
        $this->assertSame('pending', hub_fetch_results::execute($packages[0]['runref'])['state']);
        $this->setUser($nodes[0]);
        $this->assertSame('ready', hub_fetch_results::execute($packages[0]['runref'])['state']);
        $this->assertSame(3, $this->held()[0]);
    }

    /**
     * Only an installation that is a hub takes runs, and only from who may.
     *
     * @return void
     */
    public function test_role_and_right(): void {
        $package = run_package::build((int) $this->run_of()->id);
        $calls = [
            static fn(): array => hub_submit_run::execute($package['payload'], $package['hash']),
            static fn(): array => hub_fetch_results::execute($package['runref']),
        ];
        $refused = function (string $code) use ($calls): void {
            foreach ($calls as $call) {
                try {
                    $call();
                    $this->fail("not refused: $code");
                } catch (\moodle_exception $e) {
                    $this->assertSame($code, $e->errorcode);
                }
            }
        };
        // Not a hub, for anybody.
        $refused('hub:notahub');
        $this->setUser($this->node());
        $refused('hub:notahub');
        set_config('instancerole', 'hub', 'local_catquizlab');
        $this->setUser($this->getDataGenerator()->create_user());
        $refused('nopermissions');
        $this->assertSame([0, 0, 0], $this->held());
        try {
            hub::receive($package['payload'], $package['hash'], 1);
            set_config('instancerole', 'node', 'local_catquizlab');
            hub::receive($package['payload'], $package['hash'], 1);
            $this->fail('the class itself asks for the role');
        } catch (\moodle_exception $e) {
            $this->assertSame('hub:notahub', $e->errorcode);
        }
    }

    /**
     * Not offered (#203): an installation upgraded with the role, the address, the key, the service, a token and the capability
     * of before neither sends nor takes nor computes, and its other settings stay as they are. Offered, the same one does.
     *
     * @return void
     */
    public function test_not_offered_nothing_is_sent_or_taken_whatever_is_left_from_before(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/filelib.php');

        $run = $this->run_of();
        $package = run_package::build((int) $run->id);
        $left = ['instancerole' => 'hub', 'hub_url' => 'https://hub.example', 'hub_token' => 'abc'];
        foreach ($left as $name => $value) {
            set_config($name, $value, 'local_catquizlab');
        }
        set_config('enablewebservices', 1);
        $DB->set_field('external_services', 'enabled', 1, ['shortname' => 'local_catquizlab_hub']);
        // One taken while it was offered, whose figures are still to come.
        $this->setUser($this->node());
        hub_submit_run::execute($package['payload'], $package['hash']);
        $before = $this->held();
        $this->assertSame(1, $before[0]);

        // As after the upgrade: nobody has answered the new question.
        unset_config('hub_offered', 'local_catquizlab');
        \curl::mock_response(json_encode(['accepted' => true, 'verified' => true, 'state' => 'pending', 'message' => 'ok']));
        $calls = [
            static fn() => hub_submit_run::execute($package['payload'], $package['hash']),
            static fn() => hub_fetch_results::execute($package['runref']),
            static fn() => hub::receive($package['payload'], $package['hash'], 1),
            static fn() => hub::find($package['runref'], 1),
            static fn() => hub_client::submit((int) $run->id),
            static fn() => hub_client::fetch((int) $run->id),
        ];
        foreach (['hub', 'node'] as $role) {
            set_config('instancerole', $role, 'local_catquizlab');
            foreach ($calls as $n => $call) {
                try {
                    $call();
                    $this->fail("call $n went through as $role");
                } catch (\moodle_exception $e) {
                    $this->assertSame('hub:notoffered', $e->errorcode, "call $n as $role");
                }
            }
        }
        set_config('instancerole', 'hub', 'local_catquizlab');
        $this->work();
        $this->assertSame($before[0], $this->held()[0], 'nothing taken, nothing lost');
        $this->assertSame(0, $DB->count_records('local_catquizlab_transfer', ['direction' => hub_client::SENT]), 'nothing sent');
        $this->assertSame(0, $DB->count_records_select('local_catquizlab_transfer', 'resultjson IS NOT NULL'), 'nothing computed');
        foreach ($left as $name => $value) {
            $this->assertSame($value, get_config('local_catquizlab', $name));
        }
        $this->setAdminUser();
        require_once($CFG->libdir . '/adminlib.php');
        $settings = admin_get_root(true, true)->locate('local_catquizlab_settings')->settings;
        $this->assertEquals(0, $settings->local_catquizlabhub_offered->get_defaultsetting(), 'off by default');
        $this->setUser($this->node());

        set_config('hub_offered', 1, 'local_catquizlab');
        $this->assertTrue(hub_submit_run::execute($package['payload'], $package['hash'])['accepted']);
        set_config('instancerole', 'node', 'local_catquizlab');
        $this->assertTrue(hub_client::submit((int) $run->id)['accepted']);
    }

    /**
     * What makes a package none.
     *
     * @return array<string, array{0: \Closure, 1: string}>
     */
    public static function malformed(): array {
        $set = static fn(string $path, $value): \Closure => static function (array &$data) use ($path, $value): void {
            $at = &$data;
            foreach (explode('.', $path) as $key) {
                $at = &$at[$key];
            }
            $at = $value;
        };
        $drop = static fn(string $part, string $key): \Closure => static function (array &$data) use ($part, $key): void {
            unset($data[$part][0][$key]);
        };

        return [
            'another schema' => [$set('schema', 'something'), 'schema'],
            'an older version' => [$set('version', 1), 'schema'],
            'no reference' => [$set('runref', 'x'), 'runref'],
            'a part missing' => [static function (array &$data): void {
                unset($data['items']);
            }, 'without items'],
            'an unknown part' => [$set('extra', 1), 'unknown field'],
            'a part that is no list' => [$set('persons', ['a' => 1]), 'persons: not a list'],
            'a part that is text' => [$set('persons', 'x'), 'persons: not an object'],
            'fewer than counted' => [static function (array &$data): void {
                array_pop($data['results']);
            }, 'not as many as counted'],
            'an entry that is text' => [$set('persons.0', 'x'), 'persons[0]: not an object'],
            'an unknown field' => [$set('persons.0.email', 'a@b'), 'persons[0]: unknown field'],
            'a field missing' => [$drop('persons', 'severity'), 'without severity'],
            'a number as text' => [$set('persons.0.abilityglobal', '0.5'), 'persons[0].abilityglobal'],
            'text too long' => [$set('persons.0.stratum', str_repeat('x', 65)), 'persons[0].stratum'],
            'a negative index' => [$set('persons.0.twinindex', -1), 'persons[0].twinindex'],
            'a profile that is no JSON' => [$set('persons.0.profilejson', '{'), 'persons[0].profilejson'],
            'a trace that is a number' => [$set('attempts.0.tracejson', '5'), 'attempts[0].tracejson'],
            'a sitting of nobody' => [$set('attempts.0.person', 77), 'nobody of this package'],
            'a sitting in play' => [$set('attempts.0.status', attempt_scheduler::STATUS_RUNNING), 'not ended'],
            'a decision on no sitting' => [$set('observations.0.attempt', 77), 'no sitting of this package'],
            'two decisions on one' => [$set('observations.1.attempt', 0), 'a second one'],
            'a decision on a failed one' => [$set('observations.0.attempt', 4), 'without a result'],
            'an answer that is an object' => [$set('observations.0.items', [['x' => 1]]), 'observations[0].items'],
            'a verdict that is a word' => [$set('observations.0.valid', 'yes'), 'observations[0].valid'],
            'a scale twice' => [$set('scales.1.id', 100), 'an id twice'],
            'a scale under none' => [$set('scales.1.parent', 555), 'no scale of this package'],
            'without the run\'s figures' => [static function (array &$data): void {
                foreach ($data['results'] as &$row) {
                    $row['scope'] = 'dpf';
                }
            }, 'without the figures'],
        ];
    }

    /**
     * A package that is not what the contract says is refused as a whole, and nothing of it is kept.
     *
     * @dataProvider malformed
     * @param \Closure $change What is done to a good one.
     * @param string $why What the answer names.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformed')]
    public function test_malformed_packages(\Closure $change, string $why): void {
        $data = json_decode(run_package::build((int) $this->run_of()->id)['payload'], true);
        $change($data);
        $payload = json_encode($data);
        set_config('instancerole', 'hub', 'local_catquizlab');
        $before = $this->counts();
        $said = hub_submit_run::execute($payload, hash('sha256', $payload));
        $this->assertSame([false, true, 'refused'], [$said['accepted'], $said['verified'], $said['state']]);
        $this->assertStringContainsString($why, $said['message']);
        $this->assertSame([0, 0, 0], $this->held());
        $this->assertSame($before, $this->counts());
    }

    /**
     * What is damaged, not JSON or too large.
     *
     * @return void
     */
    public function test_damaged_and_oversized(): void {
        $package = run_package::build((int) $this->run_of()->id);
        set_config('instancerole', 'hub', 'local_catquizlab');
        $said = hub_submit_run::execute($package['payload'] . ' ', $package['hash']);
        $this->assertSame([false, false], [$said['accepted'], $said['verified']]);
        $said = hub_submit_run::execute('{', hash('sha256', '{'));
        $this->assertSame([false, true], [$said['accepted'], $said['verified']]);
        $large = str_repeat(' ', run_package::MAX_BYTES + 1);
        $this->assertStringContainsString(
            display_size(run_package::MAX_BYTES),
            hub_submit_run::execute($large, hash('sha256', $large))['message']
        );
        $this->assertSame([0, 0, 0], $this->held());
    }

    /**
     * Only a run that is over is handed on.
     *
     * @return void
     */
    public function test_an_unfinished_run_is_not_packed(): void {
        global $DB;

        $run = $this->run_of();
        $broken = [
            ['local_catquizlab_run', 'status', registry::STATUS_RUNNING, ['id' => $run->id]],
            ['local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_TRACEPENDING, ['runid' => $run->id]],
            ['local_catquizlab_result', 'runid', 0, ['runid' => $run->id]],
        ];
        foreach ($broken as [$table, $column, $value, $where]) {
            $transaction = $DB->start_delegated_transaction();
            $DB->set_field($table, $column, $value, $where);
            try {
                run_package::build((int) $run->id);
                $this->fail("packed in spite of $table.$column");
            } catch (\moodle_exception $e) {
                $this->assertSame('hub:notfinished', $e->errorcode);
            }
            try {
                $transaction->rollback(new \RuntimeException('back'));
            } catch (\RuntimeException $e) {
                $this->assertSame('back', $e->getMessage());
            }
        }
        $this->assertNotEmpty(run_package::build((int) $run->id)['hash']);
    }

    /**
     * The same again is the same; something else under the same name is refused; removed, it can come again.
     *
     * @return void
     */
    public function test_replay_conflict_and_removal(): void {
        global $DB;

        $run = $this->run_of();
        $package = run_package::build((int) $run->id);
        set_config('instancerole', 'hub', 'local_catquizlab');
        $this->setUser($this->node());
        foreach (['pending', 'pending'] as $state) {
            $said = hub_submit_run::execute($package['payload'], $package['hash']);
            $this->assertSame([true, $state], [$said['accepted'], $said['state']]);
            $this->assertSame([1, 1, 1], $this->held(), 'one entry, one package, one task');
        }
        $this->work();
        $ready = $DB->get_record('local_catquizlab_transfer', ['direction' => hub::RECEIVED]);
        $this->assertSame('ready', hub_submit_run::execute($package['payload'], $package['hash'])['state']);
        $this->assertSame([1, 1, 0], $this->held(), 'nothing is computed again');

        $DB->set_field('local_catquizlab_run', 'seed', 1, ['id' => $run->id]);
        $other = run_package::build((int) $run->id);
        $this->assertSame($package['runref'], $other['runref']);
        $said = hub_submit_run::execute($other['payload'], $other['hash']);
        $this->assertSame([false, 'refused'], [$said['accepted'], $said['state']]);
        $this->assertStringContainsString($package['runref'], $said['message']);
        $this->assertEquals($ready, $DB->get_record('local_catquizlab_transfer', ['id' => $ready->id]), 'untouched');

        $this->assertTrue(hub::remove((int) $ready->id));
        $this->assertFalse(hub::remove((int) $ready->id));
        $this->assertSame([0, 0, 0], $this->held());
        $this->assertTrue(hub_submit_run::execute($other['payload'], $other['hash'])['accepted']);
    }

    /**
     * The same run twice at the same moment: the second finds the first by the unique key.
     *
     * @return void
     */
    public function test_two_requests_at_once(): void {
        global $DB;

        $package = run_package::build((int) $this->run_of()->id);
        set_config('instancerole', 'hub', 'local_catquizlab');
        // The other request commits while this one, which has looked before, is about to insert: seen as a key already taken.
        $entry = hub::receive($package['payload'], $package['hash'], 5);
        $DB->delete_records('local_catquizlab_transfer', ['id' => $entry->id]);
        unset($entry->id);
        $row = $entry;
        hub::$beforecommit = static function (int $id) use ($DB, $row): void {
            hub::$beforecommit = null;
            // What the database answers when the key is taken.
            $DB->insert_record('local_catquizlab_transfer', $row);
        };
        try {
            hub::receive($package['payload'], $package['hash'], 5);
            $this->fail('the key is not unique');
        } catch (\dml_write_exception $e) {
            $this->assertSame(0, $DB->count_records('local_catquizlab_transfer', ['direction' => hub::RECEIVED]), 'both undone');
        }
        $this->assertSame($package['runref'], hub::receive($package['payload'], $package['hash'], 5)->runref);
    }

    /**
     * Interrupted while it is stored: nothing is left, and the same submission goes through afterwards.
     *
     * @return void
     */
    public function test_an_interrupted_submission_leaves_nothing(): void {
        $package = run_package::build((int) $this->run_of()->id);
        set_config('instancerole', 'hub', 'local_catquizlab');
        hub::$beforecommit = static function (int $id): void {
            throw new \RuntimeException('the server goes away');
        };
        try {
            hub_submit_run::execute($package['payload'], $package['hash']);
            $this->fail('not interrupted');
        } catch (\RuntimeException $e) {
            $this->assertSame([0, 0, 0], $this->held());
        }
        hub::$beforecommit = null;
        $this->assertTrue(hub_submit_run::execute($package['payload'], $package['hash'])['accepted']);
        $this->assertSame([1, 1, 1], $this->held());
    }

    /**
     * Computing fails: said, never shown as figures, and done when it is tried again.
     *
     * @return void
     */
    public function test_a_failed_computation_is_taken_up_again(): void {
        global $DB;

        $package = run_package::build((int) $this->run_of()->id);
        set_config('instancerole', 'hub', 'local_catquizlab');
        $said = hub_submit_run::execute($package['payload'], $package['hash']);
        $id = (int) $DB->get_field('local_catquizlab_transfer', 'id', ['runref' => $said['runref'], 'direction' => hub::RECEIVED]);
        // The package in the file area is another one than the one that was accepted.
        $fs = get_file_storage();
        $where = ['contextid' => \context_system::instance()->id, 'component' => 'local_catquizlab', 'filearea' => hub::FILEAREA,
            'itemid' => $id, 'filepath' => '/', 'filename' => 'run.json'];
        $fs->delete_area_files($where['contextid'], 'local_catquizlab', hub::FILEAREA, $id);
        foreach ([null, str_replace('4711', '4712', $package['payload'])] as $content) {
            if ($content !== null) {
                $fs->create_file_from_string($where, $content);
            }
            try {
                hub::compute($id);
                $this->fail('computed from something else');
            } catch (\moodle_exception $e) {
                $this->assertSame($content === null ? 'hub:nopackage' : 'hub:hashmismatch', $e->errorcode);
            }
            $answer = hub_fetch_results::execute($package['runref']);
            $this->assertSame([false, 'failed', ''], [$answer['available'], $answer['state'], $answer['resultsjson']]);
        }
        $fs->delete_area_files($where['contextid'], 'local_catquizlab', hub::FILEAREA, $id);
        $fs->create_file_from_string($where, $package['payload']);
        $this->assertSame('failed', hub_submit_run::execute($package['payload'], $package['hash'])['state'], 'asks for it again');
        $this->work();
        $this->assertTrue(hub_fetch_results::execute($package['runref'])['available']);
        $this->assertNull($DB->get_field('local_catquizlab_transfer', 'error', ['id' => $id]));
        $this->assertFalse(hub::compute($id), 'done once');
        $this->assertFalse(hub::compute(0));
    }

    /**
     * Figures that do not follow from the package are not passed on in silence.
     *
     * @return void
     */
    public function test_a_figure_that_does_not_follow_is_named(): void {
        global $DB;

        $run = $this->run_of();
        $DB->set_field('local_catquizlab_result', 'value', 0.001, ['runid' => $run->id, 'metric' => 'rmse', 'scope' => 'run']);
        $package = run_package::build((int) $run->id);
        set_config('instancerole', 'hub', 'local_catquizlab');
        hub_submit_run::execute($package['payload'], $package['hash']);
        $this->work();
        $result = json_decode(hub_fetch_results::execute($package['runref'])['resultsjson'], true);
        $this->assertSame(['run/rmse'], $result['comparison']['different']);
    }

    /**
     * The sending side: what it refuses to do, what it says of each answer, and that a repeat is one entry.
     *
     * @return void
     */
    public function test_the_sending_side(): void {
        global $DB, $CFG;
        require_once($CFG->libdir . '/filelib.php');

        $run = $this->run_of();
        $refused = function (string $code, string $call = 'submit') use ($run): void {
            try {
                hub_client::$call((int) $run->id);
                $this->fail("not refused: $code");
            } catch (\moodle_exception $e) {
                $this->assertSame($code, $e->errorcode);
            }
        };
        $refused('hub:notconfigured');
        set_config('hub_token', 'abc', 'local_catquizlab');
        foreach (['http://hub.example', 'https://user:pw@hub.example', 'https://hub.example/?a=1', 'ftp://hub.example'] as $url) {
            set_config('hub_url', $url, 'local_catquizlab');
            $refused('hub:nothttps');
        }
        set_config('hub_url', 'https://hub.example/moodle/', 'local_catquizlab');
        set_config('instancerole', 'hub', 'local_catquizlab');
        $refused('hub:notanode');
        $refused('hub:notanode', 'fetch');
        set_config('instancerole', 'node', 'local_catquizlab');
        $this->assertSame(0, $DB->count_records('local_catquizlab_transfer'));

        $states = fn(): array => $DB->get_fieldset_select('local_catquizlab_transfer', 'status', "direction = 'submit'");
        \curl::mock_response('<html>');
        $refused('hub:noanswer');
        $this->assertEquals([hub_client::PENDING], $states(), 'nobody knows whether it arrived');
        \curl::mock_response(json_encode(['exception' => 'x', 'message' => 'Invalid token']));
        $said = hub_client::submit((int) $run->id);
        $this->assertSame([false, 'Invalid token'], [$said['accepted'], $said['message']]);
        $this->assertEquals([hub_client::FAILED], $states());
        \curl::mock_response(json_encode(['accepted' => true, 'verified' => true, 'state' => 'pending', 'message' => 'ok']));
        $said = hub_client::submit((int) $run->id);
        $this->assertSame([true, 'pending', run_package::runref($run)], [$said['accepted'], $said['state'], $said['runref']]);
        $this->assertEquals([hub_client::ACCEPTED], $states(), 'one entry');

        \curl::mock_response(json_encode(['available' => false, 'state' => 'pending', 'resultsjson' => '', 'message' => 'later']));
        $this->assertNull(hub_client::fetch((int) $run->id)['comparison']);
        \curl::mock_response(json_encode(['available' => true, 'state' => 'ready', 'resultsjson' => 'x', 'message' => '']));
        $refused('hub:noanswer', 'fetch');
        $data = json_decode(run_package::build((int) $run->id)['payload'], true);
        $figures = run_package::figures($data);
        \curl::mock_response(json_encode(['available' => true, 'state' => 'ready', 'message' => '',
            'resultsjson' => json_encode(['results' => $figures])]));
        $said = hub_client::fetch((int) $run->id);
        $this->assertSame(['equal' => count($figures), 'different' => []], $said['comparison']);
        array_shift($figures);
        $figures[0]['value'] = 12;
        \curl::mock_response(json_encode(['available' => true, 'state' => 'ready', 'message' => '',
            'resultsjson' => json_encode(['results' => $figures])]));
        $this->assertCount(2, hub_client::fetch((int) $run->id)['comparison']['different'], 'one missing, one other');
    }
}
