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

/**
 * Tests of the CLASSIC reference across campaigns (#198), with the fixture's helper.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab;

use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\classic_reference;
use local_catquizlab\local\engine_use;
use local_catquizlab\local\engine_validity;
use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\item_identity;
use local_catquizlab\local\local_analysis;
use local_catquizlab\local\mode_detection;
use local_catquizlab\local\person_generator;
use local_catquizlab\local\registry;
use local_catquizlab\local\request_mode;
use local_catquizlab\local\result_snapshots;
use local_catquizlab\local\results_export;
use local_catquizlab\local\results_query;
use local_catquizlab\local\run_registry;
use local_catquizlab\local\run_revision;
use local_catquizlab\local\scale_provisioner;
use local_catquizlab\local\trace_reader;
use local_catquizlab\local\twin_response;
use local_catquizlab\output\results_page;
use local_catquizlab\task\build_snapshots;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\classic_reference::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\mode_detection::class)]
/**
 * The CLASSIC reference across campaigns (#198 DoD01, DoD02).
 *
 * Three campaigns of one design — Short, Middle, Long: separate experiments, the same seed, two replications of four
 * twins, the same pool — differ in the item budget of their targeted modes. Short alone plays CLASSIC. Every answer
 * is the oracle's draw for its twin and item (twin_response::draw(), RNG schema 2), so a twin answers an item the
 * same way in all three. Built for two scale structures (one category of four subscales; two of two).
 *
 * RED without an assignment: Middle and Long have no CLASSIC baseline (pairing stays within the experiment). GREEN with
 * one: Short's CLASSIC sittings pair with Middle's and with Long's twins, one source sitting in both contrasts, each
 * contrast on its own, the source untouched. DoD02: every incompatibility on its own fails closed with its reason.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\classic_reference
 * @covers     \local_catquizlab\local\mode_detection
 */
final class classic_reference_test extends \advanced_testcase {
    /** @var int[] Twins per replication. */
    protected const TWINS = [1, 2, 3, 4];

    /** @var array<string, array<int, int[]>> Scale structures: name => category => its subscales. */
    protected const STRUCTURES = ['one-by-four' => [1 => [1, 2, 3, 4]], 'two-by-two' => [1 => [1, 2], 2 => [1, 2]]];

    /** @var string|null What an execution records of the engine it is played under; null as before 2026122400. */
    protected ?string $engine = null;

    /** @var int The admin, who may assign. */
    protected int $admin = 0;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        global $USER;
        $this->admin = (int) $USER->id;
        // Ids come again from test to test; what the process knows of them must not.
        $this->next_request();
        $this->engine = \local_catquizlab\local\engine_use::now();
    }

    /**
     * One campaign: an experiment of the design, swept, provisioned and played as the lab would.
     *
     * @param string $name Short, Middle or Long.
     * @param string[] $strategies The strategies.
     * @param int $maxitems The targeted modes' item budget (the contrast).
     * @param string $structure A key of STRUCTURES.
     * @param callable|null $tweak Changes the definition before it is saved (negative cases).
     * @return int The experiment.
     */
    protected function campaign(
        string $name,
        array $strategies,
        int $maxitems,
        string $structure,
        ?callable $tweak = null
    ): int {
        global $DB;

        $definition = experiment_definition::example_baseline();
        $definition['name'] = $name;
        $definition['seed'] = 4711;
        $definition['replications'] = 2;
        $definition['persons']['count'] = count(self::TWINS);
        $layout = self::STRUCTURES[$structure];
        $definition['pool']['scales'] = ['categories' => count($layout), 'subcategories' => count(reset($layout)),
            'itemspersubscale' => 3];
        $definition['budgets'] = ['global' => ['minitems' => 2, 'maxitems' => $maxitems],
            'subscale' => ['minitems' => 1, 'maxitems' => 3], 'se' => ['min' => 0.35, 'max' => 1.0]];
        $definition['sweep']['factors']['strategy'] = $strategies;
        if ($tweak !== null) {
            $definition = $tweak($definition);
        }
        $experimentid = (int) experiment_service::save($definition)['id'];
        experiment_service::create_sweep($experimentid);
        foreach ($DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid], 'id ASC') as $run) {
            $this->play($run, $layout);
        }

        return $experimentid;
    }

    /**
     * A run's scales, items, twins and sittings; every answer the oracle's draw.
     *
     * @param \stdClass $run The run.
     * @param int[][] $layout Category => subscales.
     * @return void
     */
    protected function play(\stdClass $run, array $layout): void {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $described = run_registry::describe($run);
        $strategy = (string) $described['strategy'];
        $replication = (int) $run->replication;
        $model = (string) $described['model'];
        $base = (int) $run->id * 100;
        $questions = [];
        $truth = [];
        foreach ($layout as $category => $subscales) {
            foreach ($subscales as $subscale) {
                $catscaleid = $base + $category * 10 + $subscale;
                $DB->insert_record('local_catquizlab_scalemap', (object) [
                    'runid' => $run->id, 'level' => scale_provisioner::LEVEL_SUBSCALE, 'catscaleid' => $catscaleid,
                    'parentcatscaleid' => $base, 'contextid' => 1, 'nodekey' => "c{$category}s{$subscale}",
                    'generation' => 1, 'categoryindex' => $category, 'subscaleindex' => $subscale, 'timecreated' => time(),
                ]);
                foreach ([1, 2, 3] as $n) {
                    $questionid = $base * 100 + $category * 1000 + $subscale * 10 + $n;
                    $itemkey = item_identity::key($replication, $model, $category, $subscale, $n);
                    // Canonical and the same in every campaign: what the materialiser makes of the same seeds.
                    $difficulty = round(sin(crc32($itemkey) % 1000) * 1.5, 5);
                    $row = (object) ['runid' => $run->id, 'questionid' => $questionid, 'itemkey' => $itemkey,
                        'contentfp' => hash('sha256', 'content|' . $itemkey . '|' . $difficulty),
                        'fingerprint' => hash('sha256', 'realised|' . $itemkey . '|' . $difficulty),
                        'model' => '2pl', 'truedifficulty' => $difficulty, 'discrimination' => 1.2, 'guessing' => 0,
                        'truecategory' => $category, 'truesubscale' => $subscale, 'assignedcatscaleid' => $catscaleid,
                        'truecatscaleid' => $catscaleid, 'itemname' => $itemkey, 'timecreated' => time()];
                    $row->id = $DB->insert_record('local_catquizlab_item', $row);
                    $truth[$questionid] = $row;
                    $questions[$catscaleid][] = $questionid;
                }
            }
        }
        foreach (self::TWINS as $index) {
            $global = -0.6 + 0.4 * $index + 0.1 * $replication;
            $categories = [];
            foreach ($layout as $category => $subscales) {
                $subs = [];
                foreach ($subscales as $subscale) {
                    $subs[] = ['index' => $subscale, 'theta' => round($global + 0.3 * ($subscale - 2) - 0.2 * $category, 5)];
                }
                $categories[] = ['index' => $category, 'theta' => $global, 'subscales' => $subs];
            }
            $profile = ['global' => $global, 'categories' => $categories];
            $person = $generator->create_person(['runid' => $run->id, 'abilityglobal' => $global,
                'twinid' => person_generator::twin_id($replication, $index), 'twinindex' => $index]);
            $DB->set_field('local_catquizlab_person', 'profilejson', json_encode($profile), ['id' => $person->id]);
            $person = $DB->get_record('local_catquizlab_person', ['id' => $person->id]);
            $this->sitting($run, $person, $profile, $strategy, $questions, $truth);
        }
    }

    /**
     * One collected sitting: CLASSIC plays every item, a targeted mode two of each scale; scores as drawn.
     *
     * @param \stdClass $run The run.
     * @param \stdClass $person The person.
     * @param mixed[] $profile The person's profile.
     * @param string $strategy The strategy.
     * @param int[][] $questions Engine scale => its questions.
     * @param \stdClass[] $truth Question => item row.
     * @return int The attempt.
     */
    protected function sitting(
        \stdClass $run,
        \stdClass $person,
        array $profile,
        string $strategy,
        array $questions,
        array $truth
    ): int {
        global $DB;

        $runrow = $DB->get_record('local_catquizlab_run', ['id' => $run->id], 'id, masterseed, replication, manifestjson');
        $played = [];
        $items = [];
        $responses = [];
        $abilities = [];
        $ses = [];
        foreach ($questions as $catscaleid => $ids) {
            $take = $strategy === 'classic' ? $ids : array_slice($ids, 0, 2);
            foreach ($take as $questionid) {
                $draw = twin_response::draw($runrow, $person, $profile, $truth[$questionid], [], $questionid);
                $played[] = ['id' => $questionid, 'fraction' => (float) $draw['fraction'], 'catscaleid' => $catscaleid];
                $items[] = $questionid;
                $responses[$questionid] = (float) $draw['fraction'];
            }
            $row = reset($ids);
            $true = (float) ($truth[$row]->truecategory ? response_true($profile, $truth[$row]) : 0);
            $abilities[$catscaleid] = round($true + ($strategy === 'classic' ? 0.05 : -0.1), 5);
            $ses[$catscaleid] = $strategy === 'classic' ? 0.3 : 0.45;
        }

        $id = (int) $DB->insert_record('local_catquizlab_attempt', (object) [
            'runid' => $run->id, 'personid' => $person->id, 'status' => attempt_scheduler::STATUS_COLLECTED,
            'tries' => 1, 'timecreated' => time(), 'timemodified' => time(),
            // The engine attempt it was played as, one of its own (#198 AK03).
            'engineattemptid' => 5000000 + (int) $person->id,
            'tracejson' => json_encode(['finaltheta' => (float) $profile['global'], 'finalse' => 0.3,
                'finalsesource' => 'engine-root', 'items' => $items, 'responses' => $responses,
                'progress' => ['playedquestions' => $played], 'nitems' => count($items), 'stopreason' => 'se',
                'scaleabilities' => $abilities, 'scalestandarderrors' => $ses,
                'scalesesource' => array_fill_keys(array_keys($ses), 'engine-scale')]),
        ]);
        // Its execution, with the engine it was played under, as the lab records it.
        foreach ([attempt_history::STARTED, attempt_history::COLLECTED] as $outcome) {
            $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $id, 'runid' => $run->id,
                'outcome' => $outcome, 'timecreated' => time(),
                'engine' => $outcome === attempt_history::STARTED ? $this->engine : null]);
        }

        return $id;
    }

    /**
     * Short (CLASSIC and the targeted modes), Middle and Long (the targeted modes with larger budgets).
     *
     * @param string $structure A key of STRUCTURES.
     * @return int[] [short, middle, long]
     */
    protected function campaigns(string $structure): array {
        $modes = ['lowestsub', 'relsubs'];

        return [
            $this->campaign('Short', array_merge($modes, ['classic']), 6, $structure),
            $this->campaign('Middle', $modes, 9, $structure),
            $this->campaign('Long', $modes, 12, $structure),
        ];
    }

    /**
     * The CLASSIC comparison of a selection: the deficit mode against the classical baseline.
     *
     * @param int $experimentid The experiment, or 0 for every one.
     * @return array<mixed> mode_detection::analyse()'s entry for the baseline.
     */
    protected function classic_of(int $experimentid): array {
        $filter = $experimentid > 0 ? ['experimentid' => $experimentid] : [];
        $analysis = mode_detection::analyse(mode_detection::sittings(new results_query($filter)));

        return $analysis['targets'][mode_detection::DEFICIT]['baselines'][mode_detection::CLASSIC] ?? [];
    }

    /**
     * A fingerprint of everything the source holds, to show that nothing of it changes.
     *
     * @param int $experimentid The experiment.
     * @return string
     */
    protected function fingerprint(int $experimentid): string {
        global $DB;

        $runs = $DB->get_fieldset_select('local_catquizlab_run', 'id', 'experimentid = ?', [$experimentid]);
        $parts = [$DB->get_record('local_catquizlab_experiment', ['id' => $experimentid])];
        foreach (
            ['local_catquizlab_run' => 'id', 'local_catquizlab_person' => 'runid',
                'local_catquizlab_attempt' => 'runid', 'local_catquizlab_item' => 'runid'] as $table => $field
        ) {
            [$in, $params] = $DB->get_in_or_equal($runs);
            $parts[$table] = array_values($DB->get_records_select($table, "$field $in", $params, 'id ASC'));
        }

        return hash('sha256', json_encode($parts));
    }

    /**
     * Two scale structures.
     *
     * @return array<string, string[]>
     */
    public static function structures(): array {
        return ['one category of four subscales' => ['one-by-four'], 'two categories of two' => ['two-by-two']];
    }

    /**
     * DoD01: RED without an assignment, GREEN with it; one CLASSIC sitting in two contrasts; source and the
     * experiment-internal pairing unchanged.
     *
     * @dataProvider structures
     * @param string $structure The scale structure.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('structures')]
    public function test_one_classic_source_for_two_contrasts(string $structure): void {
        [$short, $middle, $long] = $this->campaigns($structure);
        $internal = $this->classic_of($short);
        $this->assertTrue($internal['paired'] ?? false, 'Short pairs within itself, as before');
        $source = $this->fingerprint($short);

        // RED: no assignment, no pairing across campaigns.
        foreach ([$middle, $long] as $target) {
            $this->assertFalse($this->classic_of($target)['available'] ?? true, 'without an assignment no reference');
            $this->assertSame(0, (int) ($this->classic_of($target)['pairs'] ?? 0));
        }

        // GREEN: Short is the explicit reference of Middle and of Long.
        $this->assertTrue(classic_reference::compatibility($middle, $short)['ok']);
        classic_reference::assign($middle, $short, 'Short is Middle\'s CLASSIC reference', $this->admin);
        classic_reference::assign($long, $short, 'Short is Long\'s CLASSIC reference', $this->admin);
        $pairs = [];
        foreach (['middle' => $middle, 'long' => $long] as $label => $target) {
            $comparison = $this->classic_of($target);
            $this->assertTrue($comparison['paired'], "$label pairs with the reference");
            // Two replications of four twins: every one has its reference, and every valid target sitting is paired
            // (a target sitting invalid by the results' own rule pairs with nothing, here as within an experiment).
            $this->assertCount(8, classic_reference::sittings($target)['sittings'], $label);
            $this->assertGreaterThan(0, $comparison['pairs'], $label);
            $this->assertSame($comparison['pairable'], $comparison['pairs'], $label);
            $this->assertSame(0, $comparison['ambiguous'], $label);
            $this->assertSame([], $comparison['excluded'], $label);
            $reference = classic_reference::sittings($target);
            $this->assertSame([], $reference['excluded'], $label);
            $pairs[$label] = array_map(
                static fn(array $s): int => $s['reference']['sourceattemptid'],
                $reference['sittings']
            );
            ksort($pairs[$label]);
        }
        // The same CLASSIC sittings in both contrasts, by the same twins.
        $this->assertSame(array_values($pairs['middle']), array_values($pairs['long']));
        // Two contrasts, not one sample: a selection of every experiment has no reference pairs at all.
        $pooled = $this->classic_of(0);
        $this->assertSame(
            (int) ($internal['pairs'] ?? 0),
            (int) ($pooled['pairs'] ?? 0),
            'pooled: only Short\'s own pairs, the reference counts in no pooled sample'
        );
        // Nothing of the source changed; Short's own comparison is the same.
        $this->assertSame($source, $this->fingerprint($short));
        $this->assertSame($internal, $this->classic_of($short));

        // The export says where each CLASSIC sitting is from.
        $export = mode_detection::export(new results_query(['experimentid' => $middle]));
        $from = [];
        foreach ($export['rows'] as $row) {
            if ($row['mode'] === mode_detection::DEFICIT && $row['baseline_classic_status'] === 'paired') {
                $from[(int) $row['baseline_classic_experiment']] = true;
            }
        }
        $this->assertSame([$short], array_keys($from));

        // Revoked: no pairs any more, the row kept with who and why.
        classic_reference::revoke((int) classic_reference::active($middle)->id, $this->admin, 'test');
        $this->assertSame(0, (int) ($this->classic_of($middle)['pairs'] ?? 0));
        $this->assertCount(1, classic_reference::history($middle));
        $this->assertSame(classic_reference::REVOKED, (int) classic_reference::history($middle)[0]->status);
        $this->assertSame($source, $this->fingerprint($short));
        // Reassigned: the same pairs again.
        classic_reference::assign($middle, $short, 'again', $this->admin);
        $again = $this->classic_of($middle);
        $this->assertSame($again['pairable'], $again['pairs']);
        $this->assertSame($source, $this->fingerprint($short));
    }

    /**
     * DoD02, incompatibilities of a whole campaign: each alone, failed closed with its reason.
     *
     * @return array<string, array<mixed>>
     */
    public static function incompatible_campaigns(): array {
        return [
            'another scale structure' => [null, 'two-by-two', 'no-compatible-cell'],
            'another model' => [static function (array $d): array {
                $d['model'] = '1pl';
                return $d;
            }, 'one-by-four', 'no-classic-run-for-condition'],
            'another person stratum and severity (design condition)' => [static function (array $d): array {
                $d['persons']['stratum'] = 'subscalevariation';
                $d['persons']['severity'] = 'medium';
                return $d;
            }, 'one-by-four', 'no-classic-run-for-condition'],
            'another pool variant' => [static function (array $d): array {
                $d['pool']['variant'] = 'shifted';
                return $d;
            }, 'one-by-four', 'no-classic-run-for-condition'],
            'another master seed' => [static function (array $d): array {
                $d['seed'] = 4712;
                return $d;
            }, 'one-by-four', 'masterseed-differs'],
        ];
    }

    /**
     * Each incompatible target campaign is refused, and nothing is assigned.
     *
     * @dataProvider incompatible_campaigns
     * @param callable|null $tweak The target's change.
     * @param string $structure The target's scale structure.
     * @param string $reason What the check must say.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('incompatible_campaigns')]
    public function test_an_incompatible_campaign_is_refused(?callable $tweak, string $structure, string $reason): void {
        $short = $this->campaign('Short', ['lowestsub', 'classic'], 6, 'one-by-four');
        $target = $this->campaign('Middle', ['lowestsub'], 9, $structure, $tweak);
        $compat = classic_reference::compatibility($target, $short);
        $this->assertFalse($compat['ok']);
        $this->assertStringContainsString($reason, json_encode($compat), json_encode($compat));
        try {
            classic_reference::assign($target, $short, '', $this->admin);
            $this->fail('an incompatible reference was assigned');
        } catch (\moodle_exception $e) {
            $this->assertSame('classicref:incompatible', $e->errorcode);
        }
        $this->assertNull(classic_reference::active($target));
        $this->assertSame(0, (int) ($this->classic_of($target)['pairs'] ?? 0));
    }

    /**
     * DoD02, incompatibilities of single twins, items and sittings, each alone, made after the assignment check or
     * in the data: excluded with their reason, no fallback pair, nothing overwritten.
     *
     * @return array<string, array<mixed>>
     */
    public static function excluded_cases(): array {
        return [
            'another twin profile (theta)' => ['profile', 'twin-profile-differs'],
            'twin missing in the source' => ['missingtwin', 'twin-missing-in-source'],
            'an item fingerprint differs' => ['fingerprint', 'pool-differs:1'],
            'RNG schema 1 (key fallback)' => ['schema1', 'source-rng-schema-1'],
            'a twin sat twice in the source' => ['duplicate', 'twin-sat-2-times'],
            'a second source sitting without its trace' => ['traceless', 'twin-sat-2-times'],
            'two source sittings, none with a trace' => ['alltraceless', 'twin-sat-2-times'],
            'the only source sitting without its trace' => ['notrace', 'sitting-without-trace'],
            'a source sitting without an engine attempt' => ['noengine', 'no-engine-attempt'],
            'an engine attempt two sittings name' => ['sharedengine', 'engine-attempt-shared'],
            'an aborted source sitting' => ['aborted', 'no-collected-sitting'],
            'stored score differs from the oracle' => ['oracle', 'score-differs-from-oracle'],
            'a common item scored otherwise in the target' => ['common', 'common-item-score-differs'],
        ];
    }

    /**
     * Each case on its own: the affected twin or cell is out with its reason, the others pair.
     *
     * @dataProvider excluded_cases
     * @param string $case What is changed.
     * @param string $reason What must be said.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('excluded_cases')]
    public function test_an_unpairable_part_is_said_and_not_paired(string $case, string $reason): void {
        global $DB;

        [$short, $middle] = array_slice($this->campaigns('one-by-four'), 0, 2);
        $runs = (new results_query(['experimentid' => $short]))->runs();
        $classic = array_values(array_filter($runs, static fn(array $r): bool => $r['strategy'] === 'classic'));
        $sourcerun = (int) $classic[0]['id'];
        $targetruns = array_keys((new results_query(['experimentid' => $middle]))->runs());
        $twin = person_generator::twin_id((int) $classic[0]['replication'], 2);
        $person = $DB->get_record('local_catquizlab_person', ['runid' => $sourcerun, 'twinid' => $twin]);
        $attempt = $DB->get_record('local_catquizlab_attempt', ['runid' => $sourcerun, 'personid' => $person->id]);
        $before = $this->fingerprint($short);
        $wholecell = false;
        switch ($case) {
            case 'profile':
                $profile = json_decode($person->profilejson, true);
                $profile['global'] += 0.25;
                $DB->set_field('local_catquizlab_person', 'profilejson', json_encode($profile), ['id' => $person->id]);
                break;
            case 'missingtwin':
                $DB->delete_records('local_catquizlab_attempt', ['id' => $attempt->id]);
                $DB->delete_records('local_catquizlab_person', ['id' => $person->id]);
                break;
            case 'fingerprint':
                $item = $DB->get_records('local_catquizlab_item', ['runid' => $sourcerun], 'id ASC', '*', 0, 1);
                $DB->set_field('local_catquizlab_item', 'fingerprint', str_repeat('f', 64), ['id' => reset($item)->id]);
                $wholecell = true;
                break;
            case 'schema1':
                $run = $DB->get_record('local_catquizlab_run', ['id' => $sourcerun]);
                $manifest = json_decode($run->manifestjson, true);
                unset($manifest['config']['seeds']['response-crn']);
                $DB->set_field('local_catquizlab_run', 'manifestjson', json_encode($manifest), ['id' => $sourcerun]);
                $wholecell = true;
                break;
            case 'duplicate':
            case 'traceless':
                // Traceless: the observation stream leaves the copy out; the database still holds it (AK03).
                $copy = clone $attempt;
                unset($copy->id);
                if ($case === 'traceless') {
                    $copy->tracejson = null;
                }
                $DB->insert_record('local_catquizlab_attempt', $copy);
                break;
            case 'alltraceless':
                $copy = clone $attempt;
                unset($copy->id);
                $copy->tracejson = null;
                $DB->insert_record('local_catquizlab_attempt', $copy);
                $DB->set_field('local_catquizlab_attempt', 'tracejson', null, ['id' => $attempt->id]);
                break;
            case 'notrace':
                $DB->set_field('local_catquizlab_attempt', 'tracejson', null, ['id' => $attempt->id]);
                break;
            case 'noengine':
                $DB->set_field('local_catquizlab_attempt', 'engineattemptid', null, ['id' => $attempt->id]);
                break;
            case 'sharedengine':
                // Another lab sitting, of another run of the source, names the same engine attempt.
                $others = array_filter($runs, static fn(array $r): bool => $r['strategy'] !== 'classic');
                $other = $DB->get_record('local_catquizlab_attempt', ['runid' => reset($others)['id']], '*', IGNORE_MULTIPLE);
                $DB->set_field('local_catquizlab_attempt', 'engineattemptid', $attempt->engineattemptid, ['id' => $other->id]);
                break;
            case 'aborted':
                $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_FAILED, ['id' => $attempt->id]);
                break;
            case 'oracle':
            case 'common':
                $target = $case === 'oracle' ? $attempt : null;
                if ($case === 'common') {
                    $tperson = $DB->get_record_select('local_catquizlab_person', 'twinid = ? AND runid IN ('
                        . implode(',', $targetruns) . ')', [$twin], '*', IGNORE_MULTIPLE);
                    $target = $DB->get_record('local_catquizlab_attempt', ['personid' => $tperson->id]);
                }
                $trace = json_decode($target->tracejson, true);
                $trace['progress']['playedquestions'][0]['fraction'] = 1.0 - $trace['progress']['playedquestions'][0]['fraction'];
                $DB->set_field('local_catquizlab_attempt', 'tracejson', json_encode($trace), ['id' => $target->id]);
                break;
        }
        $changed = $this->fingerprint($short);
        classic_reference::reset_caches();
        $compat = classic_reference::compatibility($middle, $short);
        if ($wholecell) {
            $this->assertStringContainsString($reason, json_encode($compat));
        } else {
            $this->assertTrue($compat['ok'], json_encode($compat['problems']));
        }
        if ($compat['ok']) {
            classic_reference::assign($middle, $short, '', $this->admin);
        }
        $reference = classic_reference::sittings($middle);
        $said = json_encode(array_merge($reference['excluded'], $this->classic_of($middle)['excluded'] ?? []));
        $this->assertStringContainsString($reason, $said);
        $comparison = $this->classic_of($middle);
        if (!$wholecell && $compat['ok']) {
            // The others still pair; the affected twin does not, and nobody takes its place.
            $this->assertSame($comparison['pairable'] - 1, $comparison['pairs'], $said);
        }
        // Assigning reads the source and changes none of it.
        $this->assertSame($changed, $this->fingerprint($short));
        $this->assertTrue($before !== $changed || $case === 'common');
    }

    /**
     * An assignment needs the edit capability; a second one is refused; changed data suspend it.
     *
     * @return void
     */
    public function test_rights_uniqueness_and_a_changed_source(): void {
        global $DB;

        [$short, $middle] = array_slice($this->campaigns('one-by-four'), 0, 2);
        $viewer = $this->getDataGenerator()->create_user();
        $role = $DB->get_field('role', 'id', ['shortname' => 'user']);
        assign_capability('local/catquizlab:view', CAP_ALLOW, $role, \context_system::instance());
        try {
            classic_reference::assign($middle, $short, '', (int) $viewer->id);
            $this->fail('assigned without the edit capability');
        } catch (\required_capability_exception $e) {
            $this->assertNull(classic_reference::active($middle));
        }
        classic_reference::assign($middle, $short, '', $this->admin);
        try {
            classic_reference::assign($middle, $short, '', $this->admin);
            $this->fail('a second active reference');
        } catch (\moodle_exception $e) {
            $this->assertSame('classicref:alreadyassigned', $e->errorcode);
        }
        try {
            classic_reference::revoke((int) classic_reference::active($middle)->id, (int) $viewer->id, 'no');
            $this->fail('revoked without the edit capability');
        } catch (\required_capability_exception $e) {
            $this->assertNotNull(classic_reference::active($middle));
        }
        $paired = $this->classic_of($middle);
        $this->assertSame($paired['pairable'], $paired['pairs']);
        // The source changes after the assignment (another twin profile): suspended, not paired with the new data.
        $sourceruns = $DB->get_fieldset_select('local_catquizlab_run', 'id', 'experimentid = ?', [$short]);
        $person = $DB->get_records_list('local_catquizlab_person', 'runid', $sourceruns, 'id ASC', '*', 0, 1);
        $DB->set_field('local_catquizlab_person', 'stratum', 'chaotic', ['id' => reset($person)->id]);
        classic_reference::reset_caches();
        $reference = classic_reference::sittings($middle);
        $this->assertSame(['changed-since-assignment'], $reference['problems']);
        $this->assertSame([], $reference['sittings']);
        $this->assertSame(0, (int) ($this->classic_of($middle)['pairs'] ?? 0));
        $this->assertNotSame('', classic_reference::revision($middle));
        $this->assertSame('', classic_reference::revision($short));
    }

    /**
     * What is changed of the source alone, without a run's counter moving, and what the reference says after it.
     *
     * @return array<string, array<mixed>>
     */
    public static function source_changes(): array {
        return [
            'the definition' => ['definition', true],
            'a run\'s manifest: another model under the same cell' => ['manifest', false],
            'the evidence of the engine it was played under' => ['upgradelog', false],
            'the settings of the engine\'s test' => ['testsettings', true],
            'a person\'s stratum' => ['person', false],
            'an item\'s content' => ['item', false],
            'revoked and assigned again within the same second' => ['reassigned', true],
        ];
    }

    /**
     * #199 AK05, #198 AK05 (re-audit 2026122301): the page's stored comparison follows its source. Warm, then the source
     * changed and nothing else: another revision, and page, pair list and a fresh computation say the same again.
     *
     * @dataProvider source_changes
     * @param string $change What is changed.
     * @param bool $pairs Whether the reference still pairs after it.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('source_changes')]
    public function test_a_stored_comparison_follows_its_source(string $change, bool $pairs): void {
        global $DB;

        [$short, $middle] = array_slice($this->campaigns('one-by-four'), 0, 2);
        $row = classic_reference::assign($middle, $short, '', $this->admin);
        $sourceruns = $DB->get_fieldset_select('local_catquizlab_run', 'id', 'experimentid = ?', [$short]);
        $targetruns = $DB->get_fieldset_select('local_catquizlab_run', 'id', 'experimentid = ?', [$middle]);
        $DB->set_field_select('local_catquizlab_run', 'status', \local_catquizlab\local\registry::STATUS_FINISHED, '1 = 1');
        array_map([\local_catquizlab\local\run_revision::class, 'start'], array_merge($sourceruns, $targetruns));
        // Played in one second, whichever the fixture took: an upgrade in it is one during every run.
        $played = time();
        $DB->set_field('local_catquizlab_attemptlog', 'timecreated', $played, []);
        if ($change === 'testsettings') {
            // The source's first run bound to a test of the engine: what the lab reads of it, as provisioning writes it.
            $cm = $DB->insert_record('course_modules', (object) ['course' => SITEID, 'instance' => 990001,
                'module' => $DB->get_field('modules', 'id', ['name' => 'adaptivequiz'], MUST_EXIST), 'added' => time()]);
            $DB->insert_record('local_catquiz_tests', (object) ['componentid' => 990001, 'component' => 'mod_adaptivequiz',
                'json' => json_encode(['catquiz_selectteststrategy' => 1]), 'timecreated' => time(), 'timemodified' => time(),
                'courseid' => SITEID, 'catscaleid' => 0, 'status' => 1]);
            $DB->set_field('local_catquizlab_run', 'testcmid', $cm, ['id' => $sourceruns[0]]);
        }
        $fresh = function (): void {
            classic_reference::reset_caches();
            engine_validity::reset();
            results_query::reset_caches();
            result_snapshots::reset();
        };
        // The page, from its snapshot where there is one of this revision; what it says is what is computed now.
        $page = function (bool $warm) use ($middle, $fresh): array {
            $fresh();
            $shown = mode_detection::analysis_of(new results_query(['experimentid' => $middle]));
            $this->assertSame($warm ? 1 : 0, result_snapshots::$figures['hit'], $warm ? 'from its snapshot' : 'computed');
            $fresh();
            $now = $this->classic_of($middle);
            $said = $shown['targets'][mode_detection::DEFICIT]['baselines'][mode_detection::CLASSIC] ?? [];
            $this->assertEquals($now, $said);
            $list = array_filter(
                iterator_to_array(classic_reference::pair_rows($middle), false),
                static fn(array $r): bool => $r['contrast'] === mode_detection::DEFICIT
                    && $r['pairstatus'] === classic_reference::PAIRED
            );
            $this->assertCount((int) ($said['pairs'] ?? 0), $list, 'the pair list of the export');

            return $said;
        };
        $build = function () use ($middle, $fresh): void {
            $fresh();
            result_snapshots::building(static fn(): array =>
                mode_detection::analysis_of(new results_query(['experimentid' => $middle])));
        };
        $build();
        $before = $page(true);
        $this->assertGreaterThan(0, $before['pairs']);
        $revision = classic_reference::revision($middle);
        $counters = $DB->get_records('local_catquizlab_revision', null, 'runid ASC');

        switch ($change) {
            case 'definition':
                $config = json_decode((string) $DB->get_field('local_catquizlab_experiment', 'configjson', ['id' => $short]), true);
                $config['remark'] = 'x';
                $DB->set_field('local_catquizlab_experiment', 'configjson', json_encode($config), ['id' => $short]);
                break;
            case 'manifest':
                foreach ($sourceruns as $id) {
                    $m = json_decode((string) $DB->get_field('local_catquizlab_run', 'manifestjson', ['id' => $id]), true);
                    $m['config']['cat']['ability']['mean'] = 0.5;
                    $DB->set_field('local_catquizlab_run', 'manifestjson', json_encode($m), ['id' => $id]);
                }
                break;
            case 'upgradelog':
                $DB->insert_record('upgrade_log', (object) ['type' => 0, 'plugin' => 'local_catquiz', 'details' => '',
                    'backtrace' => '', 'userid' => 0, 'version' => '2', 'targetversion' => '2', 'info' => 'Plugin upgraded',
                    'timemodified' => $played]);
                break;
            case 'testsettings':
                $DB->set_field(
                    'local_catquiz_tests',
                    'json',
                    json_encode(['catquiz_selectteststrategy' => 1, 'x' => 1]),
                    ['componentid' => 990001]
                );
                break;
            case 'person':
                $person = $DB->get_records_list('local_catquizlab_person', 'runid', $sourceruns, 'id ASC', '*', 0, 1);
                $DB->set_field('local_catquizlab_person', 'stratum', 'chaotic', ['id' => reset($person)->id]);
                break;
            case 'item':
                $DB->set_field_select('local_catquizlab_item', 'contentfp', str_repeat('0', 40), 'runid = ?', [$sourceruns[0]]);
                $DB->set_field_select('local_catquizlab_item', 'contentfp', str_repeat('0', 40), 'runid = ?', [end($sourceruns)]);
                break;
            default:
                classic_reference::revoke((int) $row->id, $this->admin, 'again');
                classic_reference::assign($middle, $short, '', $this->admin);
        }
        $this->assertEquals($counters, $DB->get_records('local_catquizlab_revision', null, 'runid ASC'), 'no counter moved');

        $fresh();
        $this->assertNotSame($revision, classic_reference::revision($middle));
        $after = $page(false);
        $this->assertSame($pairs ? $before['pairs'] : 0, (int) ($after['pairs'] ?? 0));
        $build();
        $page(true);
    }

    /**
     * The statements a call sends, as Moodle logs them.
     *
     * @param callable $call The call.
     * @return string[]
     */
    protected function statements(callable $call): array {
        global $DB;

        $options = new \ReflectionProperty(\moodle_database::class, 'dboptions');
        $before = $options->getValue($DB);
        $last = (int) $DB->get_field_sql('SELECT MAX(id) FROM {log_queries}');
        $options->setValue($DB, ['logall' => true] + (array) $before);
        try {
            $call();
        } finally {
            $options->setValue($DB, $before);
        }

        return $DB->get_fieldset_select('log_queries', 'sqltext', 'id > ?', [$last]);
    }

    /**
     * Forget what this request knows, as the next one does.
     *
     * @return void
     */
    protected function next_request(): void {
        result_snapshots::afresh();
        result_snapshots::reset();
    }

    /**
     * #199 AK02/AK04: what a reference costs does not grow with the runs of source and target — computed, from what was
     * stored, and with one run of the target still playing — on the page, in the pair list and in the export. Stored, the
     * page reads no trace, no history, no item and no profile again.
     *
     * @return void
     */
    public function test_a_reference_costs_the_same_for_any_number_of_runs(): void {
        global $DB, $PAGE;

        $targets = [];
        foreach (['small' => 1, 'large' => 7] as $size => $replications) {
            $times = static function (array $d) use ($replications): array {
                $d['replications'] = $replications;
                return $d;
            };
            $source = $this->campaign('Source ' . $size, ['classic'], 6, 'one-by-four', $times);
            $targets[$size] = $this->campaign('Target ' . $size, ['lowestsub', 'relsubs'], 9, 'one-by-four', $times);
            classic_reference::assign($targets[$size], $source, '', $this->admin);
            // One twin of each source without a sitting: something is out, and said, in both.
            $first = (int) $DB->get_field_sql('SELECT MIN(a.id) FROM {local_catquizlab_attempt} a JOIN {local_catquizlab_run} r
                ON r.id = a.runid WHERE r.experimentid = ?', [$source]);
            $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_FAILED, ['id' => $first]);
        }
        $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_FINISHED, []);
        $runids = $DB->get_fieldset_select('local_catquizlab_run', 'id', '1 = 1');
        array_map([run_revision::class, 'start'], array_map('intval', $runids));
        $views = [
            'page' => static function (int $id) use ($PAGE): string {
                $filter = ['experimentid' => $id, 'validityrule' => 'uniform'];
                $PAGE->set_url('/local/catquizlab/results.php', $filter + ['tab' => 'deficits']);
                return results_page::view('deficits', $filter, $id);
            },
            'pair list' => static fn(int $id): string => json_encode(iterator_to_array(classic_reference::pair_rows($id), false)),
            'export' => static fn(int $id): string => json_encode(iterator_to_array(
                mode_detection::export(new results_query(['experimentid' => $id]))['rows'],
                false
            )),
        ];
        $said = [];
        $grown = [];
        foreach (['computed', 'stored', 'mixed'] as $state) {
            foreach ($state === 'computed' ? [] : $targets as $id) {
                if ($state === 'mixed') {
                    $last = (int) $DB->get_field_sql('SELECT MAX(id) FROM {local_catquizlab_run} WHERE experimentid = ?', [$id]);
                    $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_RUNNING, ['id' => $last]);
                    run_revision::bump($last);
                }
                $this->next_request();
                build_snapshots::build($id);
            }
            foreach ($views as $name => $view) {
                $sent = [];
                foreach ($targets as $size => $id) {
                    // Twice: Moodle's own caches are filled by the first.
                    $this->next_request();
                    $view($id);
                    $this->next_request();
                    trace_reader::reset();
                    $sent[$size] = $this->statements(static function () use ($view, $id, $name, $size, &$said): void {
                        $said[$name][$size][] = $view($id);
                    });
                    $read = trace_reader::figures();
                    if ($name === 'page' && $state !== 'computed') {
                        // The one run that plays, for the counts above the figures and for the comparison; nothing of the source.
                        $this->assertSame($state === 'mixed' ? 2 : 0, $read['batches'], "$size, $state");
                        $again = array_filter($sent[$size], static fn(string $sql): bool => $state === 'stored' && (preg_match(
                            '/tracejson|digestjson|attemptlog|stepsjson|truedifficulty/',
                            $sql
                        ) === 1 || preg_match('/[ ,.]profilejson(?! *\\))/', $sql) === 1));
                        $this->assertSame([], array_values($again), "$size, $state: read again");
                    }
                }
                if (count($sent['small']) !== count($sent['large'])) {
                    $count = static fn(array $list): array => array_count_values(array_map(static fn(string $sql): string =>
                        substr((string) preg_replace(
                            ['/\s+/', '/\d+/', '/(\$#|\?)(, ?(\$#|\?))+/'],
                            [' ', '#', '..'],
                            $sql
                        ), 0, 160), $list));
                    $grown["$name, $state"] = [count($sent['small']), count($sent['large']), array_diff_assoc(
                        $count($sent['large']),
                        $count($sent['small'])
                    )];
                }
            }
        }
        $this->assertSame([], $grown);
        // The same whichever way it came: every page, list and export of an experiment that has ended.
        foreach ($said as $name => $sizes) {
            foreach ($sizes as $size => $answers) {
                $this->assertSame(
                    $this->without_occasion($answers[0]),
                    $this->without_occasion($answers[1]),
                    "$name, $size: computed and stored"
                );
            }
        }
    }

    /**
     * What a target with a reference shows: the page, the pair list of its export, and the figures behind the page.
     *
     * @param int $targetid The target.
     * @return string[] By view.
     */
    protected function shown(int $targetid): array {
        global $PAGE;

        $filter = ['experimentid' => $targetid, 'validityrule' => 'uniform'];
        $PAGE->set_url('/local/catquizlab/results.php', $filter + ['tab' => 'deficits']);
        $out = [];
        $this->next_request();
        $out['page'] = $this->without_occasion(results_page::view('deficits', $filter, $targetid));
        $this->next_request();
        $out['pairs'] = json_encode(iterator_to_array(classic_reference::pair_rows($targetid), false));
        $this->next_request();
        $out['export'] = json_encode(iterator_to_array(
            mode_detection::export(new results_query(['experimentid' => $targetid]))['rows'],
            false
        ));

        return $out;
    }

    /**
     * #199 AK05/AK07: a stored comparison with a reference through a correction of the source in the same second, a build
     * overtaken by one, damage, eviction and a run that plays again. After each, what is shown is what is computed from
     * nothing — and a view never writes.
     *
     * @return void
     */
    public function test_a_stored_reference_through_correction_damage_and_eviction(): void {
        global $DB;

        [$source, $target] = array_slice($this->campaigns('one-by-four'), 0, 2);
        classic_reference::assign($target, $source, '', $this->admin);
        $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_FINISHED, []);
        $runids = $DB->get_fieldset_select('local_catquizlab_run', 'id', '1 = 1');
        array_map([run_revision::class, 'start'], array_map('intval', $runids));
        // From nothing: with no entry in the table, every figure is computed.
        $computed = function () use ($DB, $target): array {
            $DB->delete_records('local_catquizlab_snapshot');
            return $this->shown($target);
        };
        $view = function () use ($DB, $target): array {
            request_mode::view();
            $writes = $DB->perf_get_writes();
            try {
                return $this->shown($target);
            } finally {
                request_mode::reset();
                $this->assertSame($writes, $DB->perf_get_writes(), 'a view writes nothing');
            }
        };
        $build = function () use ($target): void {
            $this->next_request();
            build_snapshots::build($target);
        };
        // A corrected result of one sitting of the source, as a late report stores it: the row, then the counter.
        $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => (int) array_values(array_filter(
            iterator_to_array(classic_reference::pair_rows($target), false),
            static fn(array $r): bool => $r['pairstatus'] === classic_reference::PAIRED
        ))[0]['referenceattemptid']], 'id, runid', MUST_EXIST);
        $correct = static function () use ($DB, $sitting): void {
            $trace = json_decode((string) $DB->get_field('local_catquizlab_attempt', 'tracejson', ['id' => $sitting->id]), true);
            foreach ($trace['scaleabilities'] as &$value) {
                $value += 0.25;
            }
            // The time of the row stays as it was: the same second.
            $DB->set_field('local_catquizlab_attempt', 'tracejson', json_encode($trace), ['id' => $sitting->id]);
            run_revision::bump_attempts((int) $sitting->id);
        };

        $first = $computed();
        $build();
        $this->assertGreaterThan(0, $DB->count_records('local_catquizlab_snapshot', ['name' => 'facts']));
        $this->assertSame($first, $view());

        $correct();
        $second = $view();
        $this->assertNotSame($first['page'], $second['page']);
        // The export names the sitting of the reference and none of its values: the same row.
        $this->assertSame($first['export'], $second['export']);
        $this->assertSame($computed(), $second, 'corrected in the same second');
        $build();
        $this->assertSame($second, $view());

        // Another build in the same process, as cron runs its tasks one after another: of the data as they are now, though this
        // process has the reference as it was before.
        $DB->delete_records('local_catquizlab_snapshot');
        build_snapshots::build($target);
        $correct();
        $entries = $DB->count_records('local_catquizlab_snapshot');
        $DB->delete_records('local_catquizlab_snapshot');
        build_snapshots::build($target);
        $this->assertSame($entries, $DB->count_records('local_catquizlab_snapshot'), 'as complete as the build before it');
        $again = $view();
        $this->assertNotSame($second['page'], $again['page']);
        $this->assertSame($computed(), $again, 'built twice in one process');
        $second = $again;

        // Corrected while a build reads: what it read is not kept under the newer revision.
        $DB->delete_records('local_catquizlab_snapshot');
        $this->next_request();
        $runid = (int) $sitting->runid;
        $say = static fn(string $said, ?callable $between = null): array => result_snapshots::building(
            static fn(): array => result_snapshots::facts('probe', [result_snapshots::class, 'run_tokens'], static function (
                array $runids
            ) use (
                $said,
                $between
            ): array {
                if ($between !== null) {
                    $between();
                }
                return array_fill_keys($runids, $said);
            }, [$runid => $source])
        );
        $this->assertSame([$runid => 'old'], $say('old', $correct), 'the caller gets what it computed');
        $this->assertSame(0, $DB->count_records('local_catquizlab_snapshot', ['name' => 'facts']));
        $this->next_request();
        $this->assertSame([$runid => 'new'], $say('new'));
        $this->next_request();
        $this->assertSame([$runid => 'new'], $say('never asked'));

        // Two builds of the same facts for two selections, each under a lock of its own: the first computed the state
        // before a correction and is overtaken between its computation and its writing by the build that has the
        // corrected one. The newer entry stays, untouched, and the next reader finds it.
        foreach (['corrected' => $correct, 'nothing changed' => static fn() => null] as $what => $change) {
            $DB->delete_records('local_catquizlab_snapshot');
            $this->next_request();
            $newer = null;
            result_snapshots::$beforepublishing = static function () use ($say, $change, $DB, &$newer): void {
                result_snapshots::$beforepublishing = null;
                $change();
                $say('newer');
                $newer = $DB->get_record('local_catquizlab_snapshot', ['name' => 'facts'], '*', MUST_EXIST);
            };
            $this->assertSame([$runid => 'older'], $say('older'), $what);
            $this->assertNotNull($newer, $what);
            $this->assertEquals($newer, $DB->get_record('local_catquizlab_snapshot', ['name' => 'facts']), $what);
            $this->next_request();
            $this->assertSame([$runid => 'newer'], $say('never asked'), $what);
        }

        // Every entry damaged, one after another and all at once: computed in its place, the figures the same.
        $third = $computed();
        $this->assertNotSame($second['page'], $third['page']);
        $build();
        $damage = ['name = ?' => ['facts'], '1 = 1' => []];
        foreach ($damage as $where => $params) {
            $DB->set_field_select('local_catquizlab_snapshot', 'payload', 'd3Jvbmc=', $where, $params);
            $this->assertSame($third, $view(), 'damaged: ' . $where);
        }
        $build();
        $this->next_request();
        $this->assertSame($third, $view());

        // Taken out for the space they need: computed, and built again when asked.
        $this->assertGreaterThan(0, result_snapshots::clean(1)['evicted']);
        $this->assertSame($third, $view());

        // One run of the source, one of the target plays again: the others from what is stored, together as from nothing.
        $build();
        foreach ([$source, $target] as $id) {
            $run = (int) $DB->get_field_sql('SELECT MAX(id) FROM {local_catquizlab_run} WHERE experimentid = ?', [$id]);
            $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_RUNNING, ['id' => $run]);
            run_revision::bump($run);
        }
        $mixed = $view();
        $this->assertSame($computed(), $mixed);
    }

    /**
     * A page without what differs from one call to the next: element ids, the time of the call, the key of a prepared
     * download. The downloads in it are unpacked, so that their figures are compared as well.
     *
     * @param string $said The page.
     * @return string
     */
    protected function without_occasion(string $said): string {
        $said = (string) preg_replace_callback(
            '~;base64,([A-Za-z0-9+/=]+)~',
            static fn(array $m): string => ';' . base64_decode($m[1]),
            $said
        );

        return (string) preg_replace(
            ['/catlab(title|desc)[0-9a-f]+/', '/\d{8}-\d{6}/', '/name="key" value="[0-9a-f]+"/',
                '/\d{4}-\d\d-\d\d[T ]\d\d:\d\d(:\d\d)?(Z|[+-]\d\d:?\d\d)?/',
                '~\d{1,2}/\d\d/\d\d, \d\d:\d\d|\d{1,2}:\d\d(:\d\d)? [AP]M~'],
            ['catlab$1', 'TIME', 'KEY', 'TIME', 'TIME'],
            $said
        );
    }

    /**
     * AK05: the research package carries the assignment, the pair list and the reference sittings; the R re-analysis
     * pairs from the list and reproduces the dashboard's CLASSIC comparison, figure for figure.
     *
     * @return void
     */
    public function test_the_package_and_the_r_reanalysis_carry_the_reference(): void {
        [$short, $middle] = array_slice($this->campaigns('one-by-four'), 0, 2);
        classic_reference::assign($middle, $short, 'package', $this->admin);
        $comparison = $this->classic_of($middle);
        $zip = make_request_directory() . '/package.zip';
        \local_catquizlab\local\research_package::write_file(['experimentid' => $middle], $zip);
        $dir = make_request_directory();
        $archive = new \ZipArchive();
        $this->assertTrue($archive->open($zip) === true);
        $archive->extractTo($dir);
        $archive->close();
        $read = static function (string $table) use ($dir): array {
            $rows = [];
            $handle = fopen($dir . '/data/' . $table . '.csv', 'r');
            $header = fgetcsv($handle, null, ',', '"', '');
            while (($line = fgetcsv($handle, null, ',', '"', '')) !== false) {
                $rows[] = array_combine($header, $line);
            }
            fclose($handle);
            return $rows;
        };
        $assignment = $read('classic_reference');
        $this->assertCount(1, $assignment);
        $this->assertSame((string) $short, $assignment[0]['sourceexperimentid']);
        $pairs = $read('classic_reference_pairs');
        $paired = array_filter($pairs, static fn(array $r): bool => $r['pairstatus'] === 'paired'
            && $r['contrast'] === mode_detection::DEFICIT);
        $this->assertCount($comparison['pairs'], $paired, 'the pair list holds the pairs the page compares');
        $referenced = array_unique(array_column(array_filter($pairs, static fn(array $r): bool =>
            $r['pairstatus'] === 'paired'), 'referenceattemptid'));
        $this->assertCount(count($referenced), $read('reference_attempts'));
        $this->assertNotEmpty($read('reference_estimated_profiles'));
        $this->assertNotEmpty($read('reference_steps'));
        // The reference's attempts are the source's, by their own ids and runs: read, not copied.
        foreach ($read('reference_attempts') as $row) {
            $this->assertContains($row['attemptid'], $referenced);
        }

        $rscript = (string) (getenv('CATQUIZLAB_RSCRIPT') ?: trim((string) shell_exec('command -v Rscript 2>/dev/null')));
        if ($rscript === '') {
            if (getenv('CATQUIZLAB_REQUIRE_R')) {
                $this->fail('Rscript is required (CATQUIZLAB_REQUIRE_R) and was not found.');
            }
            $this->markTestSkipped('Rscript not found: the R re-analysis is not run here.');
        }
        $output = [];
        exec(escapeshellarg($rscript) . ' ' . escapeshellarg($dir . '/reanalysis/run_all.R') . ' ' . escapeshellarg($dir)
            . ' --out=' . escapeshellarg($dir . '/out') . ' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));
        $handle = fopen($dir . '/out/comparison.csv', 'r');
        $header = fgetcsv($handle, null, ',', '"', '');
        $classic = 0;
        while (($line = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $row = array_combine($header, $line);
            $this->assertSame('PASS', $row['status'], json_encode($row));
            if ($row['tab'] === 'detection' && str_contains($row['group'], '|classic|paired') && $row['metric'] === 'pairs') {
                $classic++;
                $this->assertSame((string) $comparison['pairs'], $row['expected'] === '' ? '' : (string) (int) $row['expected']);
            }
        }
        fclose($handle);
        $this->assertGreaterThan(0, $classic, 'the dashboard\'s CLASSIC pairs were compared with R\'s');
    }

    /**
     * Re-audit 2026122200 (#198 AK01): at most one active reference per target, held by the database; a revoked one
     * frees the target; an assign that cannot take the target's lock is refused, not stored.
     *
     * @return void
     */
    public function test_one_active_reference_is_held_by_the_database(): void {
        global $DB;

        [$short, $middle] = array_slice($this->campaigns('one-by-four'), 0, 2);
        $row = classic_reference::assign($middle, $short, '', $this->admin);
        $this->assertSame($middle, (int) $DB->get_field('local_catquizlab_classicref', 'activetarget', ['id' => $row->id]));
        // A concurrent assign that passed its own check before the first committed: the insert itself is refused.
        $second = clone $row;
        unset($second->id);
        try {
            $DB->insert_record('local_catquizlab_classicref', $second);
            $this->fail('a second active row of one target was stored');
        } catch (\dml_write_exception $e) {
            $this->assertSame(1, $DB->count_records('local_catquizlab_classicref', ['targetexperimentid' => $middle,
                'status' => classic_reference::ACTIVE]));
        }
        classic_reference::revoke((int) $row->id, $this->admin, 'again');
        $this->assertNull($DB->get_field('local_catquizlab_classicref', 'activetarget', ['id' => $row->id]));
        $again = classic_reference::assign($middle, $short, 'again', $this->admin);
        $this->assertNotSame((int) $row->id, (int) $again->id);
        classic_reference::revoke((int) $again->id, $this->admin, 'lock');
        // The target's lock held by another assign: refused, nothing stored. The site's locks are re-entrant within
        // one process, so the other holder is a factory that has the lock taken.
        $taken = $this->recording_factory();
        $taken->busy = '*';
        classic_reference::$lockfactory = $taken;
        try {
            classic_reference::assign($middle, $short, '', $this->admin);
            $this->fail('assigned while another assign held the lock');
        } catch (\moodle_exception $e) {
            $this->assertSame('classicref:busy', $e->errorcode);
            $this->assertSame(['experiment-' . min($middle, $short)], $taken->asked);
        } finally {
            classic_reference::$lockfactory = null;
        }
        $this->assertNull(classic_reference::active($middle));
    }

    /**
     * Re-audit 2026122200 (#198 AK02/AK03): provenance and identities that are no evidence of sameness, each alone.
     *
     * @return array<string, array<mixed>>
     */
    public static function conflict_cases(): array {
        return [
            'an item key twice in the source pool' => ['keytwice', 'source-pool-item-key-twice', false],
            'an item without its fingerprint' => ['nofingerprint', 'source-pool-item-without-fingerprint', false],
            'an engine commit on one side only' => ['githashonesided', 'engine-provenance-one-sided', false],
            'engine versions missing on both sides' => ['enginemissing', 'plugin-version-missing:local_catquiz', false],
            'the lab version missing on both sides' => ['labmissing', 'plugin-version-missing:local_catquizlab', false],
            'another lab version, evaluated' => ['labdiffers', 'lab-version-differs', true],
            'versions that are no versions, equal on both sides' => ['noversion', 'plugin-version-missing:local_catquiz', false],
            'the adapter of another version' => ['catmodeldiffers', 'plugin-version-differs:adaptivequizcatmodel_catquiz',
                false],
            'set up under one engine and played under another' => ['playedlater', 'plugin-version-differs:local_catquiz',
                false],
            'the adapter not recorded and nothing proves it' => ['catmodelunproven',
                'plugin-version-missing:adaptivequizcatmodel_catquiz', false],
            'the adapter not recorded, proven by the upgrade log' => ['catmodelproven', '"ok":true', true],
            'the adapter upgraded while the run was played' => ['catmodelupgraded',
                'plugin-version-missing:adaptivequizcatmodel_catquiz', false],
            'the response seed block empty on both sides' => ['crnempty', 'source-response-seed-missing', false],
            'the response seed without its schema on both sides' => ['crnnoschema', 'target-response-seed-missing', false],
            'another run\'s response seed on both sides' => ['crnforeign', 'source-response-seed-not-of-this-run', false],
            'an engine commit that is none' => ['githashtext', 'engine-provenance-unreadable', false],
            'set up under one commit, played under two' => ['githashdiffers', 'engine-differs', false],
            'set up under two commits, played under one' => ['setupsdiffer', '"ok":true', true],
            'played under an engine installed without git' => ['nogit', '"ok":true', true],
            'a checkout whose commit could not be read' => ['gitunread', 'source-engine-commit-unproven', false],
            'the commit recorded on one side, on the other only the setup\'s' => ['recordedonesided',
                'source-engine-commit-unproven', false],
            'nothing recorded, the same commit at both setups' => ['legacysamesetup', 'target-engine-commit-unproven', false],
            'nothing recorded, installed without git and never updated' => ['legacyzip', '"ok":true', true],
            'nothing recorded, updated between the setup and the play' => ['legacyupgraded',
                'source-engine-commit-unproven', false],
            'another ability model under the same cell' => ['ability', 'design-differs:cat.ability', false],
            'a design field recorded on one side only' => ['recipe', 'design-one-sided:model.parameters', false],
            'the pool layout recorded on neither side' => ['noscales', 'design-missing:pool.scales', false],
        ];
    }

    /**
     * Each conflict alone: refused with its reason (never two missing values as the same), or evaluated and said.
     *
     * @dataProvider conflict_cases
     * @param string $case What is changed.
     * @param string $said What the check must say.
     * @param bool $compatible Whether the pair stays compatible.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('conflict_cases')]
    public function test_provenance_and_identity_conflicts(string $case, string $said, bool $compatible): void {
        global $DB;

        // Cases of runs from before the executions recorded their engine: of an engine installed without git, unless the case
        // says otherwise.
        $legacy = in_array($case, ['enginemissing', 'noversion', 'catmodelunproven', 'catmodelproven', 'catmodelupgraded',
            'legacyzip', 'legacysamesetup', 'legacyupgraded'], true);
        $this->engine = $legacy ? null : $this->engine;
        [$short, $middle] = array_slice($this->campaigns('one-by-four'), 0, 2);
        $sourceruns = $DB->get_fieldset_select('local_catquizlab_run', 'id', 'experimentid = ?', [$short]);
        $targetruns = $DB->get_fieldset_select('local_catquizlab_run', 'id', 'experimentid = ?', [$middle]);
        $manifests = static function (array $runs, callable $change) use ($DB): void {
            foreach ($runs as $id) {
                $m = json_decode((string) $DB->get_field('local_catquizlab_run', 'manifestjson', ['id' => $id]), true);
                $DB->set_field('local_catquizlab_run', 'manifestjson', json_encode($change($m)), ['id' => $id]);
            }
        };
        if ($legacy) {
            $manifests(array_merge($sourceruns, $targetruns), static function (array $m): array {
                $m['engine']['githash'] = null;
                return $m;
            });
        }
        // What the executions of these runs recorded: this commit under the versions of now, or nothing.
        $record = static function (array $runs, ?string $commit, ?string $version = null, int $part = 0) use ($DB): void {
            $engine = explode('/', engine_use::now());
            $engine[3] = (string) $commit;
            $engine[$part] = $version ?? $engine[$part];
            [$insql, $params] = $DB->get_in_or_equal($runs);
            $DB->set_field_select(
                'local_catquizlab_attemptlog',
                'engine',
                $commit === null ? null : implode('/', $engine),
                "runid $insql AND outcome = ?",
                array_merge($params, [attempt_history::STARTED])
            );
        };
        // What the manifests note of the setup.
        $setup = static fn(array $runs, ?string $commit) => $manifests($runs, static function (array $m) use ($commit): array {
            $m['engine']['githash'] = $commit;
            return $m;
        });
        [$a, $b] = [str_repeat('a', 40), str_repeat('b', 40)];
        switch ($case) {
            case 'githashonesided':
                $record($sourceruns, $a);
                $record($targetruns, '-');
                break;
            case 'githashdiffers':
                $setup(array_merge($sourceruns, $targetruns), $a);
                $record($sourceruns, $a);
                $record($targetruns, $b);
                break;
            case 'setupsdiffer':
                $setup($sourceruns, $a);
                $setup($targetruns, $b);
                $record(array_merge($sourceruns, $targetruns), $b);
                break;
            case 'nogit':
                $record(array_merge($sourceruns, $targetruns), '-');
                break;
            case 'gitunread':
                $setup(array_merge($sourceruns, $targetruns), $a);
                $record(array_merge($sourceruns, $targetruns), '?');
                break;
            case 'recordedonesided':
                $setup(array_merge($sourceruns, $targetruns), $a);
                $record($sourceruns, null);
                $record($targetruns, $a);
                break;
            case 'legacysamesetup':
                $setup(array_merge($sourceruns, $targetruns), $a);
                break;
            case 'legacyupgraded':
                // Set up without git, the engine then updated by whatever means, played after it: a version, no commit.
                $DB->set_field_select('local_catquizlab_run', 'timecreated', time() - 2 * HOURSECS, '1 = 1');
                foreach (engine_use::COMPONENTS as $component) {
                    $DB->insert_record('upgrade_log', (object) ['type' => 0, 'plugin' => $component, 'details' => '',
                        'backtrace' => '', 'userid' => 0, 'version' => '2099010100', 'targetversion' => '2099010100',
                        'info' => 'Plugin upgraded', 'timemodified' => time() - HOURSECS]);
                }
                break;
            case 'keytwice':
            case 'nofingerprint':
                foreach ($sourceruns as $id) {
                    $items = array_values($DB->get_records('local_catquizlab_item', ['runid' => $id], 'id ASC', '*', 0, 2));
                    if ($case === 'keytwice') {
                        $DB->set_field('local_catquizlab_item', 'itemkey', $items[0]->itemkey, ['id' => $items[1]->id]);
                    } else {
                        $DB->set_field('local_catquizlab_item', 'contentfp', '', ['id' => $items[0]->id]);
                    }
                }
                break;
            case 'scaletwice':
                foreach ($sourceruns as $id) {
                    $maps = array_values($DB->get_records('local_catquizlab_scalemap', ['runid' => $id,
                        'level' => scale_provisioner::LEVEL_SUBSCALE], 'id ASC', '*', 0, 2));
                    $DB->set_field('local_catquizlab_scalemap', 'catscaleid', $maps[0]->catscaleid, ['id' => $maps[1]->id]);
                }
                break;
            case 'enginemissing':
            case 'labmissing':
                $plugin = $case === 'enginemissing' ? 'local_catquiz' : 'local_catquizlab';
                $manifests(array_merge($sourceruns, $targetruns), static function (array $m) use ($plugin): array {
                    $m['plugins'][$plugin] = null;
                    return $m;
                });
                break;
            case 'noversion':
                $manifests(array_merge($sourceruns, $targetruns), static function (array $m): array {
                    $m['plugins']['local_catquiz'] = 'unknown';
                    return $m;
                });
                break;
            case 'catmodeldiffers':
            case 'playedlater':
                // What the history says the target was played under: another adapter; or the engine of an update that came
                // after the target had been set up, whose manifest still names the one before.
                $record($targetruns, explode('/', engine_use::now())[3], '2026010100', $case === 'playedlater' ? 0 : 2);
                break;
            case 'catmodelunproven':
            case 'catmodelproven':
            case 'catmodelupgraded':
                // As the manifests up to 2026122201: the adapter not named. What proves it is Moodle's upgrade log.
                $manifests(array_merge($sourceruns, $targetruns), static function (array $m): array {
                    unset($m['plugins']['adaptivequizcatmodel_catquiz']);
                    return $m;
                });
                $log = ['type' => 0, 'plugin' => 'adaptivequizcatmodel_catquiz', 'details' => '', 'backtrace' => '',
                    'userid' => 0, 'version' => '2026120402', 'targetversion' => '2026120402', 'info' => 'Plugin installed'];
                $DB->delete_records('upgrade_log', ['plugin' => 'adaptivequizcatmodel_catquiz']);
                if ($case !== 'catmodelunproven') {
                    $DB->insert_record('upgrade_log', (object) (['timemodified' => time() - DAYSECS] + $log));
                }
                if ($case === 'catmodelupgraded') {
                    $DB->set_field('local_catquizlab_run', 'timecreated', time() - HOURSECS, ['id' => $sourceruns[0]]);
                    $DB->set_field_select('local_catquizlab_run', 'timecreated', time() - HOURSECS, '1 = 1');
                    $DB->set_field('local_catquizlab_attemptlog', 'timecreated', time() - 600, ['outcome' =>
                        attempt_history::STARTED]);
                    $DB->insert_record('upgrade_log', (object) (['timemodified' => time() - 60, 'info' => 'Plugin upgraded']
                        + $log));
                }
                break;
            case 'crnempty':
            case 'crnnoschema':
            case 'crnforeign':
                $manifests(array_merge($sourceruns, $targetruns), static function (array $m) use ($case): array {
                    $crn = \local_catquizlab\local\seed_domains::DOMAIN_RESPONSE_CRN;
                    if ($case === 'crnempty') {
                        $m['config']['seeds'][$crn] = [];
                    } else if ($case === 'crnnoschema') {
                        unset($m['config']['seeds'][$crn]['schema']);
                    } else {
                        $m['config']['seeds'][$crn]['seed'] = 1;
                    }
                    return $m;
                });
                break;
            case 'githashtext':
                $record(array_merge($sourceruns, $targetruns), 'main');
                break;
            case 'ability':
                $manifests($targetruns, static function (array $m): array {
                    $m['config']['cat']['ability']['mean'] = 0.5;
                    return $m;
                });
                break;
            case 'recipe':
                $manifests($targetruns, static function (array $m): array {
                    $m['config']['model']['parameters'] = ['c' => 0.2];
                    return $m;
                });
                $manifests($sourceruns, static function (array $m): array {
                    $m['config']['model']['parameters'] = [];
                    return $m;
                });
                break;
            case 'noscales':
                $manifests(array_merge($sourceruns, $targetruns), static function (array $m): array {
                    unset($m['config']['pool']['scales']);
                    return $m;
                });
                break;
            case 'labdiffers':
                $manifests($targetruns, static function (array $m): array {
                    $m['plugins']['local_catquizlab'] = '2099010100';
                    return $m;
                });
                break;
        }
        classic_reference::reset_caches();
        $compat = classic_reference::compatibility($middle, $short);
        $this->assertStringContainsString($said, json_encode($compat), json_encode($compat));
        $this->assertSame($compatible, $compat['ok'], json_encode($compat['problems']));
        if ($compatible) {
            classic_reference::assign($middle, $short, '', $this->admin);
            $comparison = $this->classic_of($middle);
            $this->assertSame($comparison['pairable'], $comparison['pairs']);
        }
    }

    /**
     * Re-audit 2026122200 (#198 AK02–AK05): a part of one twin or one run, each alone, in the data after the
     * assignment check; out with its reason in the pair list, the dashboard and the export alike, no first-wins.
     *
     * @return array<string, array<mixed>>
     */
    public static function pair_conflict_cases(): array {
        return [
            'a profile differing in the 12th decimal' => ['decimal', 'twin-profile-differs'],
            'the classical sitting short of its pool' => ['short', 'classic-items-incomplete'],
            'a target item answered twice' => ['targettwice', 'target-item-key-twice'],
            'the twin another person in one target run' => ['onerun', 'twin-not-compatible-in-run'],
            'the twin sat the mode twice' => ['modetwice', 'target-twin-sat-2-times'],
            'a second target sitting without its trace' => ['targettraceless', 'target-twin-sat-again-in-run:2'],
            'the target sitting without its trace' => ['targetnotrace', 'target-without-trace'],
            'the target sitting failed' => ['targetfailed', 'target-not-collected'],
            'the target sitting without an engine attempt' => ['targetnoengine', 'target-engine-attempt:no-engine-attempt'],
            'a target answer that is not the twin\'s draw' => ['targetoracle', 'target-score-differs-from-oracle'],
            'no classical sitting of the twin' => ['sourcegone', 'no-reference-for-twin:no-collected-sitting'],
            'two traceless classical sittings of the twin' => ['sourcetraceless', 'no-reference-for-twin:twin-sat-2-times'],
        ];
    }

    /**
     * Each pair conflict: said with its reason, the twin out on every side, the others pairing.
     *
     * @dataProvider pair_conflict_cases
     * @param string $case What is changed.
     * @param string $reason What must be said.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('pair_conflict_cases')]
    public function test_pair_conflicts_on_every_side(string $case, string $reason): void {
        global $DB;

        [$short, $middle] = array_slice($this->campaigns('one-by-four'), 0, 2);
        $runs = (new results_query(['experimentid' => $short]))->runs();
        $classic = array_values(array_filter($runs, static fn(array $r): bool => $r['strategy'] === 'classic'));
        $sourcerun = (int) $classic[0]['id'];
        $twin = person_generator::twin_id((int) $classic[0]['replication'], 2);
        $targets = array_values(array_filter(
            (new results_query(['experimentid' => $middle]))->runs(),
            static fn(array $r): bool => (int) $r['replication'] === (int) $classic[0]['replication']
                && $r['strategy'] === 'lowestsub'
        ));
        $lowest = (int) $targets[0]['id'];
        $tperson = $DB->get_record('local_catquizlab_person', ['runid' => $lowest, 'twinid' => $twin]);
        $tattempt = $DB->get_record('local_catquizlab_attempt', ['runid' => $lowest, 'personid' => $tperson->id]);
        $sperson = $DB->get_record('local_catquizlab_person', ['runid' => $sourcerun, 'twinid' => $twin]);
        $sattempt = $DB->get_record('local_catquizlab_attempt', ['runid' => $sourcerun, 'personid' => $sperson->id]);
        $assignfirst = !in_array($case, ['decimal', 'onerun'], true);
        if ($assignfirst) {
            classic_reference::assign($middle, $short, '', $this->admin);
        }
        switch ($case) {
            case 'decimal':
            case 'onerun':
                $profile = json_decode($tperson->profilejson, true);
                $profile['global'] += $case === 'decimal' ? 1e-12 : 0.25;
                $DB->set_field('local_catquizlab_person', 'profilejson', json_encode($profile), ['id' => $tperson->id]);
                break;
            case 'short':
                $trace = json_decode($sattempt->tracejson, true);
                array_pop($trace['progress']['playedquestions']);
                $DB->set_field('local_catquizlab_attempt', 'tracejson', json_encode($trace), ['id' => $sattempt->id]);
                break;
            case 'targettwice':
                $trace = json_decode($tattempt->tracejson, true);
                $trace['progress']['playedquestions'][] = $trace['progress']['playedquestions'][0];
                $DB->set_field('local_catquizlab_attempt', 'tracejson', json_encode($trace), ['id' => $tattempt->id]);
                break;
            case 'modetwice':
            case 'targettraceless':
                $copy = clone $tattempt;
                unset($copy->id);
                $copy->tracejson = $case === 'modetwice' ? $copy->tracejson : null;
                $DB->insert_record('local_catquizlab_attempt', $copy);
                break;
            case 'targetnotrace':
                $DB->set_field('local_catquizlab_attempt', 'tracejson', null, ['id' => $tattempt->id]);
                break;
            case 'targetfailed':
                $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_FAILED, ['id' => $tattempt->id]);
                break;
            case 'targetnoengine':
                $DB->set_field('local_catquizlab_attempt', 'engineattemptid', null, ['id' => $tattempt->id]);
                break;
            case 'targetoracle':
                // The answer and the reference's to the same item changed alike would agree; the draw says neither is it.
                $trace = json_decode($tattempt->tracejson, true);
                $trace['progress']['playedquestions'][0]['fraction'] = 1.0 - $trace['progress']['playedquestions'][0]['fraction'];
                $observation = null;
                $DB->set_field('local_catquizlab_attempt', 'tracejson', json_encode($trace), ['id' => $tattempt->id]);
                foreach ((new results_query(['experimentid' => $middle, 'validity' => 'all']))->each_observation() as $o) {
                    $observation = (int) $o['attemptid'] === (int) $tattempt->id ? $o : $observation;
                }
                $this->assertStringContainsString($reason, (string) classic_reference::target_scores_checked($observation)[0]);
                $reason = 'common-item-score-differs';
                break;
            case 'sourcegone':
                $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_FAILED, ['id' => $sattempt->id]);
                break;
            case 'sourcetraceless':
                $copy = clone $sattempt;
                unset($copy->id);
                $copy->tracejson = null;
                $DB->insert_record('local_catquizlab_attempt', $copy);
                $DB->set_field('local_catquizlab_attempt', 'tracejson', null, ['id' => $sattempt->id]);
                break;
        }
        classic_reference::reset_caches();
        if (!$assignfirst) {
            $compat = classic_reference::compatibility($middle, $short);
            $this->assertTrue($compat['ok'], json_encode($compat['problems']));
            classic_reference::assign($middle, $short, '', $this->admin);
        }
        $reference = classic_reference::sittings($middle);
        $this->assertTrue($reference['current'], json_encode($reference['problems']));
        $rows = iterator_to_array(classic_reference::pair_rows($middle), false);
        $said = json_encode(array_merge($rows, $this->classic_of($middle)['excluded'] ?? []));
        $this->assertStringContainsString($reason, $said);
        // The twin's deficit-mode sittings of this replication: none of them paired (both, where it sat twice).
        $mine = array_filter($rows, static fn(array $r): bool => $r['twinid'] === $twin && $r['contrast'] === 'deficit'
            && (int) $r['targetrunid'] === $lowest);
        $this->assertNotEmpty($mine);
        foreach ($mine as $row) {
            $this->assertNotSame('paired', $row['pairstatus'], json_encode($row));
        }
        $others = array_filter($rows, static fn(array $r): bool => $r['twinid'] !== $twin && $r['contrast'] === 'deficit'
            && $r['pairstatus'] === 'paired');
        $this->assertNotEmpty($others, 'the other twins still pair');
        // The dashboard pairs exactly the list's pairs of the contrast.
        $comparison = $this->classic_of($middle);
        $paired = array_filter($rows, static fn(array $r): bool => $r['contrast'] === 'deficit'
            && $r['pairstatus'] === 'paired');
        $this->assertSame(count($paired), (int) $comparison['pairs'], $said);
        // The export names no CLASSIC baseline for the twin's target rows, and says why where the reference has one:
        // sitting by sitting the pair list's status and reason (one decision, re-audit 2026122201 AK05).
        $export = mode_detection::export(new results_query(['experimentid' => $middle]));
        $listed = [];
        foreach ($rows as $row) {
            if ($row['targetattemptid'] !== null) {
                $listed[(int) $row['targetattemptid']] = [$row['pairstatus'], $row['pairreason'], $row['referenceattemptid']];
            }
        }
        foreach ($export['rows'] as $row) {
            if (in_array($row['mode'], mode_detection::TARGETS, true)) {
                $this->assertSame(
                    [$listed[(int) $row['attemptid']][0], $listed[(int) $row['attemptid']][1]],
                    [$row['baseline_classic_status'], $row['baseline_classic_reason']]
                );
                $this->assertSame($row['baseline_classic_status'] === 'paired', $row['baseline_classic'] !== null);
                if ($row['baseline_classic'] !== null) {
                    $this->assertSame($listed[(int) $row['attemptid']][2], (int) $row['baseline_classic']);
                }
            }
            if ((int) $row['runid'] === $lowest && (string) $row['twinid'] === $twin) {
                $this->assertNull($row['baseline_classic'], json_encode($row));
            }
        }
    }

    /**
     * Re-audit 2026122200 (#198 AK04/AK05): the pair list of a filtered selection is of exactly that selection, and
     * the dashboard gets no reference sittings of twins it does not show.
     *
     * @return void
     */
    public function test_a_filtered_selection_has_its_own_pairs(): void {
        [$short, $middle] = array_slice($this->campaigns('one-by-four'), 0, 2);
        classic_reference::assign($middle, $short, '', $this->admin);
        $runs = array_values((new results_query(['experimentid' => $middle]))->runs());
        $one = (int) $runs[0]['id'];
        $all = iterator_to_array(classic_reference::pair_rows($middle), false);
        $filtered = iterator_to_array(classic_reference::pair_rows(
            $middle,
            engine_validity::RULE_UNIFORM,
            local_analysis::DEFAULT_DEFICIT_THRESHOLD,
            ['runid' => $one]
        ), false);
        $targetrows = array_filter($filtered, static fn(array $r): bool => $r['targetrunid'] !== null);
        $this->assertNotEmpty($targetrows);
        $alltargets = array_filter($all, static fn(array $r): bool => $r['targetrunid'] !== null);
        $this->assertLessThan(count($alltargets), count($targetrows));
        foreach ($targetrows as $row) {
            $this->assertSame($one, (int) $row['targetrunid']);
        }
        // The reference's side too: only conditions and twins of the selection (re-audit 2026122201 AK04).
        $firsttwin = (string) reset($targetrows)['twinid'];
        $source = array_values(array_filter(
            (new results_query(['experimentid' => $short]))->runs(),
            static fn(array $r): bool => $r['strategy'] === 'classic' && $r['replication'] !== $runs[0]['replication']
        ))[0];
        global $DB;
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_FAILED, ['runid' => $source['id']]);
        classic_reference::reset_caches();
        $said = static fn(array $filter): array => array_filter(iterator_to_array(classic_reference::pair_rows(
            $middle,
            engine_validity::RULE_UNIFORM,
            local_analysis::DEFAULT_DEFICIT_THRESHOLD,
            $filter
        ), false), static fn(array $r): bool => $r['pairstatus'] === 'reference-excluded');
        $this->assertCount(count(self::TWINS), $said([]), 'the other replication\'s four twins are out');
        $this->assertCount(0, $said(['runid' => $one]), 'and none of them is of this selection: ' . $firsttwin);
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_COLLECTED, ['runid' => $source['id']]);
        classic_reference::reset_caches();
        $keys = [];
        $references = 0;
        foreach (mode_detection::sittings(new results_query(['experimentid' => $middle, 'runid' => $one])) as $sitting) {
            if ($sitting === null) {
                continue;
            }
            if (isset($sitting['reference'])) {
                $references++;
                $this->assertArrayHasKey($sitting['pairkey'], $keys, 'a reference sitting of a twin not shown');
            } else {
                $keys[$sitting['pairkey']] = true;
            }
        }
        $this->assertGreaterThan(0, $references);
        $this->assertLessThanOrEqual(count(self::TWINS), $references);
    }

    /**
     * Deleting the target takes its assignments with it; deleting the source revokes, said, and nothing pairs.
     *
     * @return void
     */
    public function test_deleting_a_source_or_a_target(): void {
        global $DB;

        [$short, $middle, $long] = $this->campaigns('one-by-four');
        classic_reference::assign($middle, $short, '', $this->admin);
        classic_reference::assign($long, $short, '', $this->admin);
        $this->assertTrue(\local_catquizlab\local\purger::delete_experiment($long)['ok']);
        $this->assertSame(0, $DB->count_records('local_catquizlab_classicref', ['targetexperimentid' => $long]));
        $this->assertNotNull(classic_reference::active($middle));
        $this->assertTrue(\local_catquizlab\local\purger::delete_experiment($short)['ok']);
        $this->assertNull(classic_reference::active($middle));
        $row = classic_reference::history($middle)[0];
        $this->assertSame('source experiment deleted', $row->revokereason);
        $this->assertSame(0, (int) ($this->classic_of($middle)['pairs'] ?? 0));
    }

    /**
     * A lock factory that says what it was asked for and can have a resource held by somebody else. The site's locks are
     * re-entrant within one process, so another holder cannot be shown with them.
     *
     * @return object asked, busy, held.
     */
    protected function recording_factory(): object {
        return new class implements \core\lock\lock_factory {
            /** @var string[] The resources asked for. */
            public array $asked = [];

            /** @var string The resource somebody else holds ('*': every one). */
            public string $busy = '';

            /** @var int The locks given and not released. */
            public int $held = 0;

            /**
             * A factory of any type.
             *
             * @param string $type The lock type.
             */
            public function __construct($type = 'test') {
            }

            /**
             * Supports a timeout.
             *
             * @return bool
             */
            public function supports_timeout() {
                return true;
            }

            /**
             * Supports auto release.
             *
             * @return bool
             */
            public function supports_auto_release() {
                return true;
            }

            /**
             * Available.
             *
             * @return bool
             */
            public function is_available() {
                return true;
            }

            /**
             * The lock, unless held by another.
             *
             * @param string $resource The resource.
             * @param int $timeout The wait.
             * @param int $maxlifetime The lifetime.
             * @return \core\lock\lock|bool
             */
            public function get_lock($resource, $timeout, $maxlifetime = 86400) {
                $this->asked[] = $resource;
                if ($this->busy === '*' || $this->busy === $resource) {
                    return false;
                }
                $this->held++;
                return new \core\lock\lock($resource, $this);
            }

            /**
             * Release.
             *
             * @param \core\lock\lock $lock The lock.
             * @return bool
             */
            public function release_lock(\core\lock\lock $lock) {
                $this->held--;
                return true;
            }
        };
    }

    /**
     * DoD02, concurrency: assign, revoke and the deletion of either experiment take the same locks; a deletion between
     * the check and the insert is impossible, a waiting assign finds the source gone, a second revoke changes nothing.
     *
     * @return void
     */
    public function test_assign_revoke_and_deletion_are_one_after_the_other(): void {
        global $DB;

        [$short, $middle] = array_slice($this->campaigns('one-by-four'), 0, 2);
        $factory = $this->recording_factory();
        classic_reference::$lockfactory = $factory;
        try {
            $row = classic_reference::assign($middle, $short, '', $this->admin);
            $ids = [$short, $middle];
            sort($ids);
            $both = array_map(static fn(int $id): string => 'experiment-' . $id, $ids);
            $this->assertSame($both, $factory->asked, 'target and source, in the order of their ids');

            // Held by somebody else: the deletion of the source does not go past its references, and says so.
            $factory->asked = [];
            $factory->busy = 'experiment-' . $short;
            try {
                \local_catquizlab\local\purger::delete_experiment($short);
                $this->fail('deleted while an assignment held the source');
            } catch (\moodle_exception $e) {
                $this->assertSame('classicref:busy', $e->errorcode);
            }
            $this->assertTrue($DB->record_exists('local_catquizlab_experiment', ['id' => $short]));
            $this->assertNotNull(classic_reference::active($middle));
            // Released: the deletion completes under the lock, the reference is taken back, nothing names it any more.
            $factory->busy = '';
            $this->assertTrue(\local_catquizlab\local\purger::delete_experiment($short)['ok']);
            $this->assertContains('experiment-' . $short, $factory->asked);
            $this->assertSame(0, $factory->held, 'every lock released');
            $this->assertNull(classic_reference::active($middle));
            // The assign that waited for the lock checks again under it: refused, no reference to nothing.
            try {
                classic_reference::assign($middle, $short, '', $this->admin);
                $this->fail('assigned a deleted source');
            } catch (\moodle_exception $e) {
                $this->assertStringContainsString('source-missing', $e->getMessage());
            }
            // One outcome: a revocation after it, by somebody else, is refused and rewrites nobody's who and why.
            $stored = $DB->get_record('local_catquizlab_classicref', ['id' => $row->id]);
            $second = $this->getDataGenerator()->create_user();
            $role = $DB->get_field('role', 'id', ['shortname' => 'user']);
            assign_capability('local/catquizlab:edit', CAP_ALLOW, $role, \context_system::instance());
            foreach ([(int) $second->id, $this->admin] as $who) {
                try {
                    classic_reference::revoke((int) $row->id, $who, 'again');
                    $this->fail('revoked twice');
                } catch (\moodle_exception $e) {
                    $this->assertSame('classicref:notactive', $e->errorcode);
                }
            }
            $this->assertEquals($stored, $DB->get_record('local_catquizlab_classicref', ['id' => $row->id]));
            $this->assertSame(0, $DB->count_records('local_catquizlab_classicref', ['status' => classic_reference::ACTIVE]));
        } finally {
            classic_reference::$lockfactory = null;
        }
    }

    /**
     * Privacy: who assigned and revoked is exported and erased like the other audits (the rows stay, anonymous).
     *
     * @return void
     */
    public function test_privacy_of_the_assignments(): void {
        global $DB;

        [$short, $middle] = array_slice($this->campaigns('one-by-four'), 0, 2);
        $operator = $this->getDataGenerator()->create_user();
        $role = $DB->get_field('role', 'id', ['shortname' => 'user']);
        assign_capability('local/catquizlab:edit', CAP_ALLOW, $role, \context_system::instance());
        $row = classic_reference::assign($middle, $short, 'by an operator', (int) $operator->id);
        $contexts = \local_catquizlab\privacy\provider::get_contexts_for_userid((int) $operator->id);
        $this->assertContains((int) \context_system::instance()->id, array_map('intval', $contexts->get_contextids()));
        $list = new \core_privacy\local\request\approved_contextlist(
            $operator,
            'local_catquizlab',
            [\context_system::instance()->id]
        );
        \local_catquizlab\privacy\provider::delete_data_for_user($list);
        $this->assertSame(0, (int) $DB->get_field('local_catquizlab_classicref', 'usercreated', ['id' => $row->id]));
        $this->assertNotNull(classic_reference::active($middle), 'the assignment itself stays');
    }
}

/**
 * The true ability of an item's scale in a profile (for the fixture's estimates only).
 *
 * @package    local_catquizlab
 * @param mixed[] $profile The profile.
 * @param \stdClass $item The item row.
 * @return float
 */
function response_true(array $profile, \stdClass $item): float {
    foreach ($profile['categories'] as $category) {
        if ((int) $category['index'] !== (int) $item->truecategory) {
            continue;
        }
        foreach ($category['subscales'] as $subscale) {
            if ((int) $subscale['index'] === (int) $item->truesubscale) {
                return (float) $subscale['theta'];
            }
        }
    }

    return (float) $profile['global'];
}
