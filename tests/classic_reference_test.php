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

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\classic_reference;
use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\item_identity;
use local_catquizlab\local\mode_detection;
use local_catquizlab\local\person_generator;
use local_catquizlab\local\results_export;
use local_catquizlab\local\results_query;
use local_catquizlab\local\run_registry;
use local_catquizlab\local\scale_provisioner;
use local_catquizlab\local\twin_response;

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

    /** @var int The admin, who may assign. */
    protected int $admin = 0;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        global $USER;
        $this->admin = (int) $USER->id;
        classic_reference::reset_caches();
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

        return (int) $DB->insert_record('local_catquizlab_attempt', (object) [
            'runid' => $run->id, 'personid' => $person->id, 'status' => attempt_scheduler::STATUS_COLLECTED,
            'tries' => 1, 'timecreated' => time(), 'timemodified' => time(),
            'tracejson' => json_encode(['finaltheta' => (float) $profile['global'], 'finalse' => 0.3,
                'finalsesource' => 'engine-root', 'items' => $items, 'responses' => $responses,
                'progress' => ['playedquestions' => $played], 'nitems' => count($items), 'stopreason' => 'se',
                'scaleabilities' => $abilities, 'scalestandarderrors' => $ses,
                'scalesesource' => array_fill_keys(array_keys($ses), 'engine-scale')]),
        ]);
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
            if ($row['mode'] === mode_detection::DEFICIT) {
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
                $copy = clone $attempt;
                unset($copy->id);
                $DB->insert_record('local_catquizlab_attempt', $copy);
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
