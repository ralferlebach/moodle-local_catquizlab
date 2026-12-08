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

namespace local_catquizlab\local;

/**
 * Everything somebody would need to believe a result, in one file.
 *
 * A number from a simulation is worth what the reader can check about it. This
 * gathers the things that make that possible: what was asked for, what was
 * actually run, which versions of which plugins ran it, which seeds, and what
 * happened on the way — including the attempts that failed, because an average
 * over the attempts that happened to succeed is a different quantity from an
 * average over the design.
 *
 * It is a snapshot, not a re-run: it says what was done, so a reader can decide
 * whether to trust it and a future maintainer can reconstruct it.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reproducibility {
    /**
     * How complete the data behind an experiment's results actually is.
     *
     * Shown above the analyses rather than beside them: a mean over 40 of 120
     * planned attempts is not a worse version of the same number, it is a
     * different number, and the reader has to know before reading it.
     *
     * @param int $experimentid The experiment.
     * @return array{complete: bool, runs: array<mixed>, attempts: array<mixed>, unfinished: array<mixed>, hasunfinished: bool,
     *     summary: string, progressurl: string}
     */
    public static function completeness(int $experimentid): array {
        global $DB;

        $component = 'local_catquizlab';

        $runs = $DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid], 'id ASC');
        $bystatus = ['finished' => 0, 'running' => 0, 'failed' => 0, 'cancelled' => 0, 'other' => 0];
        $unfinished = [];
        $inflight = [registry::STATUS_READY, registry::STATUS_RUNNING, registry::STATUS_AGGREGATING];

        foreach ($runs as $run) {
            $status = (int) $run->status;
            if ($status === registry::STATUS_FINISHED) {
                $bystatus['finished']++;
                continue;
            }

            if ($status === registry::STATUS_FAILED) {
                $bystatus['failed']++;
            } else if ($status === registry::STATUS_CANCELLED) {
                // Stopped by an operator (#166): incomplete, and not failed.
                $bystatus['cancelled']++;
            } else if (in_array($status, $inflight, true)) {
                $bystatus['running']++;
            } else {
                $bystatus['other']++;
            }

            $unfinished[] = ['id' => (int) $run->id, 'cellkey' => (string) $run->cellkey];
        }

        $attempts = ['planned' => 0, 'collected' => 0, 'failed' => 0, 'cancelled' => 0];
        $counted = [];
        if ($runs !== []) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($runs), SQL_PARAMS_NAMED, 'r');
            $counted = $DB->get_records_sql_menu(
                "SELECT runid, COUNT(1) FROM {local_catquizlab_attempt} WHERE runid {$insql} GROUP BY runid",
                $params
            );
            $attempts['planned'] = (int) array_sum($counted);
            $attempts['collected'] = $DB->count_records_select(
                'local_catquizlab_attempt',
                'runid ' . $insql . ' AND status IN (:collected, :validated)',
                $params + ['collected' => attempt_scheduler::STATUS_COLLECTED,
                    'validated' => attempt_scheduler::STATUS_VALIDATED]
            );
            $attempts['failed'] = $DB->count_records_select(
                'local_catquizlab_attempt',
                'runid ' . $insql . ' AND status = :failed',
                $params + ['failed' => attempt_scheduler::STATUS_FAILED]
            );
            $attempts['cancelled'] = $DB->count_records_select(
                'local_catquizlab_attempt',
                'runid ' . $insql . ' AND status = :cancelled',
                $params + ['cancelled' => attempt_scheduler::STATUS_CANCELLED]
            );
        }

        // The plan as the denominator (#186 AK05): a run's planned sittings its setup has not created, and the planned
        // runs whose rows are missing, count as planned — 1000 collected of a plan of 6000 is not "complete" because
        // the other five runs were never set up or never created.
        $unbuilt = 0;
        foreach ($runs as $run) {
            $manifest = json_decode((string) ($run->manifestjson ?? ''), true) ?: [];
            $unbuilt += max(0, setup_evidence::planned_sittings($manifest) - (int) ($counted[(int) $run->id] ?? 0));
        }
        // Before the first row, the whole plan (re-audit 08.12.2026).
        $notcreated = experiment_service::planned_without_rows($experimentid, $runs);
        $attempts['unbuilt'] = $unbuilt;
        $attempts['notcreated'] = (int) array_sum(array_column($notcreated, 'sittings'));
        $attempts['planned'] += $attempts['unbuilt'] + $attempts['notcreated'];
        foreach ($notcreated as $cell) {
            $unfinished[] = ['id' => 0, 'cellkey' => (string) $cell['cellkey']];
            $bystatus['other']++;
        }

        // Nothing planned is nothing complete (#186 AK05: 0/0 is not a success).
        $complete = $unfinished === [] && $attempts['failed'] === 0 && $attempts['planned'] > 0
            && $attempts['planned'] === $attempts['collected'];

        return [
            'complete'   => $complete,
            'runs'       => $bystatus + ['total' => count($runs) + count($notcreated), 'notcreated' => count($notcreated)],
            'attempts'   => $attempts,
            'unfinished' => $unfinished,
            'hasunfinished' => $unfinished !== [],
            'summary'    => $complete
                ? get_string('repro:complete', $component, (object) [
                    'runs'     => count($runs),
                    'attempts' => $attempts['collected'],
                ])
                : get_string('repro:incomplete', $component, (object) [
                    'collected' => $attempts['collected'],
                    'planned'   => $attempts['planned'],
                    'unfinished' => count($unfinished),
                ]) . ($notcreated === [] ? '' : ' ' . get_string('repro:notcreated', $component, (object) [
                    'runs' => count($notcreated), 'sittings' => $attempts['notcreated']])),
            'progressurl' => (new \moodle_url('/local/catquizlab/runs.php', [
                'experimentid' => $experimentid,
            ]))->out(false),
        ];
    }

    /**
     * The package itself.
     *
     * @param int $experimentid The experiment.
     * @param bool $includelog Whether to carry the execution log.
     * @param array<mixed>|null $filter The results selection the package was downloaded from; null: the
     *      experiment's valid sittings under the uniform rule, the results page's default.
     * @return array<mixed>
     */
    public static function package(int $experimentid, bool $includelog = true, ?array $filter = null): array {
        global $DB, $CFG;

        $experiment = $DB->get_record('local_catquizlab_experiment', ['id' => $experimentid], '*', MUST_EXIST);
        $definition = json_decode((string) $experiment->configjson, true) ?: [];

        $runs = [];
        $pools = $DB->get_records_sql_menu(
            'SELECT p.runid, p.fingerprint
               FROM {local_catquizlab_pool} p
               JOIN {local_catquizlab_run} r ON r.id = p.runid
              WHERE r.experimentid = :experimentid',
            ['experimentid' => $experimentid]
        );
        foreach ($DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid], 'id ASC') as $run) {
            $manifest = json_decode((string) $run->manifestjson, true) ?: [];

            $entry = [
                'id'          => (int) $run->id,
                'cellkey'     => (string) $run->cellkey,
                'status'      => run_registry::status_label((int) $run->status),
                // The seeds are the whole claim to reproducibility: without them
                // the design is a description and not an instruction.
                'seed'        => (int) $run->seed,
                'masterseed'  => (int) $run->masterseed,
                'replication' => (int) $run->replication,
                'manifest'    => $manifest,
                // The experiment's name when this run was made (#152): the current one is the experiment's, above.
                'experimentnameatrun' => (string) ($manifest['config']['definition']['name'] ?? ''),
                // The realised pool (#154): its fingerprint over every item key and item fingerprint; null for a pool
                // materialised before 0.7.61 or not yet.
                'itempool'    => ['schema' => ($pools[(int) $run->id] ?? null) !== null ? item_identity::SCHEMA : 0,
                    'fingerprint' => $pools[(int) $run->id] ?? null],
                // How its answers were drawn (#155): schema 2 from replication, twin and item; 1 per run.
                'rng'         => ['schema' => seed_domains::rng_schema($manifest),
                    'responsedomain' => seed_domains::rng_schema($manifest) >= 2
                        ? seed_domains::DOMAIN_RESPONSE_CRN : seed_domains::DOMAIN_RESPONSE,
                    'seedfingerprint' => $manifest['config']['seeds'][seed_domains::DOMAIN_RESPONSE_CRN]['seed'] ?? null],
            ];

            // What the engine was given, not only what was asked for (#121):
            // the definition as this run used it, the parameters the
            // provisioning derived from it, and the stop rules they make.
            $entry += self::effective($run);
            // The chain from request to observation, with every limit a sitting broke (#123).
            $entry['contract'] = run_contract::chain((int) $run->id);

            if ($includelog) {
                $entry['log'] = run_log::entries((int) $run->id);
            }

            $runs[] = $entry;
        }

        return [
            'generated'   => date('c'),
            'experiment'  => [
                'id'         => (int) $experiment->id,
                // The current name; a rename changes only this and the description, never the design (#152).
                'name'       => (string) $experiment->name,
                // Null where the definition cannot be read; 'normalised' says why.
                'designhash' => self::design_hash((string) $experiment->configjson),
                'definition' => $definition,
                // What the plugin made of it, which is what actually ran. From
                // the stored text rather than the decoded array: a definition
                // that does not decode becomes an empty array on the way, and
                // an empty array normalises to defaults that never ran.
                'normalised' => self::normalised_definition((string) $experiment->configjson),
            ],
            // Which code produced this. A result from a version nobody can name
            // is a result nobody can reproduce.
            'versions'    => self::versions(),
            'moodle'      => ['release' => $CFG->release, 'version' => $CFG->version],
            'runs'        => $runs,
            // Which runs share their item pool and whether they really do; what the variants change (#154).
            'itemidentity' => item_identity::compare($experimentid),
            'completeness' => self::completeness($experimentid),
            // Which sittings a figure from this experiment stands on (#115): the selection, the rule that
            // decided validity, which sittings were shown, and the counting chain behind them.
            'analysis'    => self::analysis($experimentid, $filter),
        ];
    }

    /**
     * The analysis basis: filter, validity rule and population.
     *
     * @param int $experimentid The experiment.
     * @param array<mixed>|null $filter The selection, or null for the results page's default.
     * @return array<mixed> filter, validityrule, validityshown, population — or populationerror where it is not computed.
     */
    public static function analysis(int $experimentid, ?array $filter = null): array {
        $filter = ($filter ?? []) + ['validity' => result_validity::VALID, 'validityrule' => engine_validity::RULE_UNIFORM];
        // The package is of one experiment; a selection naming another is not this package's.
        $filter['experimentid'] = $experimentid;
        ksort($filter);
        $out = [
            'filter' => $filter,
            'validityrule' => (string) $filter['validityrule'],
            'validityshown' => (string) $filter['validity'],
        ];
        try {
            $query = new results_query($filter);
            $size = $query->size_check();
            if ($size['toolarge']) {
                // Said, not attempted: the same limit the results page keeps.
                $out['populationerror'] = 'toolarge: ' . $size['count'] . ' > ' . $size['limit'];
                return $out;
            }
            $out['population'] = analysis_population::metadata($query);
        } catch (\Throwable $e) {
            // The package is what makes a broken experiment checkable; it does not fail with it. The rest of it —
            // definition as stored, runs, logs — is what somebody needs to find out why the analysis could not run.
            $out['populationerror'] = \core_text::substr(get_class($e) . ': ' . $e->getMessage(), 0, 300);
        }

        return $out;
    }

    /**
     * The package as a file: JSON, with anything that looks like a secret redacted (#121).
     *
     * @param int $experimentid The experiment.
     * @param array<mixed>|null $filter The results selection it was downloaded from, see package().
     * @return string
     * @throws \moodle_exception When there is no such experiment.
     */
    public static function package_json(int $experimentid, ?array $filter = null): string {
        global $DB;

        if (!$DB->record_exists('local_catquizlab_experiment', ['id' => $experimentid])) {
            throw new \moodle_exception('repro:nosuchexperiment', 'local_catquizlab', '', $experimentid);
        }
        $json = (string) json_encode(
            self::package($experimentid, true, $filter),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );

        return attempt_history::redact($json);
    }

    /**
     * A run's definition, effective parameters and stop rules.
     *
     * @param \stdClass $run The run record.
     * @return array<mixed> definition, effective, stoprules — or effectiveerror where they cannot be derived.
     */
    protected static function effective(\stdClass $run): array {
        try {
            $definition = run_registry::definition_for($run);
            if ($definition === [] || !isset($definition['strategy'])) {
                return ['definition' => $definition, 'effective' => null, 'stoprules' => []];
            }
            $effective = test_provisioner::effective_parameters($definition);

            return [
                'definition' => $definition,
                'effective' => $effective,
                'stoprules' => strategy_parameters::stop_rules($effective),
            ];
        } catch (\Throwable $e) {
            // Said, not hidden: a package without them cannot claim to be complete.
            return ['effective' => null, 'effectiveerror' => $e->getMessage()];
        }
    }

    /**
     * The hash of the experimental design (#152), or null for a definition the plugin can no longer read.
     *
     * @param string $configjson The stored definition.
     * @return string|null sha256, or null.
     */
    protected static function design_hash(string $configjson): ?string {
        try {
            return experiment_metadata::design_hash($configjson);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The definition as the plugin understands it.
     *
     * @param string $configjson The stored definition, as stored.
     * @return array<mixed>
     */
    protected static function normalised_definition(string $configjson): array {
        try {
            return experiment_definition::from_json($configjson)->get_normalised();
        } catch (\Throwable $e) {
            // A definition the plugin can no longer read is worth saying so
            // about: it means this package cannot be replayed as it stands.
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * The versions of everything that took part.
     *
     * @return array<string, string>
     */
    public static function versions(): array {
        $components = [
            'local_catquizlab',
            'local_catquiz',
            'mod_adaptivequiz',
            'adaptivequizcatmodel_catquiz',
        ];

        $versions = [];
        foreach ($components as $component) {
            $version = get_config($component, 'version');
            $versions[$component] = $version === false ? 'absent' : (string) $version;
        }

        return $versions;
    }
}
