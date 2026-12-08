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
 * Whether a run's setup is there, from what it built — not from its status (#186 AK02).
 *
 * A run's status says what somebody or something set it to. Until 0.7.95 the circuit breaker set a run whose setup had
 * failed to "ready" (CLARA 02.12.2026, runs 133–137: five times FAILED→READY by circuit_breaker_reset, no activity, no
 * people, no sittings), and everything that read the status believed it: the line closed the experiment, the progress
 * said "Complete, no problems" with 1000 of 1000 sittings — the 1000 of the one run that had any. The evidence here is
 * what the setup's last stages leave behind and what nothing but a setup creates:
 *
 * - the plan: as many sittings as the run's cell definition plans people (person_generator::planned_count(), the
 *   attempts stage's own postcondition), read from the run's manifest;
 * - the sittings: that many exist. They are the setup's last product: the attempts stage is reached only after a
 *   complete materialisation, the activity and the people (run_orchestrator::stage_failed()), and checks their number.
 *
 * The people and the activity are reported beside it. A run that predates manifested cell definitions has no plan here
 * (0): it needs at least one sitting.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setup_evidence {
    /** @var string Set up: plan, people, sittings and activity are there. */
    public const COMPLETE = 'complete';

    /** @var string Being set up, or waiting to be (draft, scheduled). */
    public const PENDING = 'pending';

    /** @var string The setup failed: the run failed and what it built is not complete. */
    public const FAILED = 'failed';

    /** @var string Said to be set up (ready, running, …) without what a setup builds: the CLARA case. */
    public const MISSING = 'missing';

    /** @var string Cancelled by a stop before or after its setup; the resume decides. */
    public const CANCELLED = 'cancelled';

    /** @var string The reason a run is refused "ready" without its setup. */
    public const REASON_INCOMPLETE = 'setup-incomplete';

    /** @var array<string, int> Planned sittings by manifest hash, for the request. */
    protected static array $planmemo = [];

    /**
     * How many sittings a run's cell definition plans: one per planned person (#117, #186 AK05).
     *
     * @param array<mixed> $manifest The run's decoded manifest.
     * @return int 0 when the run has no cell definition of its own (before manifested cells): unknown.
     */
    public static function planned_sittings(array $manifest): int {
        $cell = $manifest['config']['definition'] ?? null;
        if (!is_array($cell) || $cell === []) {
            return 0;
        }
        if (isset($cell['persons']['count']) && is_numeric($cell['persons']['count'])) {
            // The stored cell is the normalised definition (experiment_service::create_sweep()): its count is the plan.
            return max(0, (int) $cell['persons']['count']);
        }
        $key = sha1((string) json_encode($cell));
        if (!array_key_exists($key, self::$planmemo)) {
            try {
                self::$planmemo[$key] = person_generator::planned_count((new experiment_definition($cell))->get_normalised());
            } catch (\Throwable $e) {
                self::$planmemo[$key] = 0;
            }
        }

        return self::$planmemo[$key];
    }

    /**
     * The evidence of the setup of each run, from three grouped queries for all of them.
     *
     * @param \stdClass[] $runs Run records with id, status, testcmid and manifestjson.
     * @return array<int, array{state: string, planned: int, sittings: int, persons: int, collected: int,
     *      activity: bool, unbuilt: int, missing: string[]}> By run id. unbuilt: planned sittings not created;
     *      missing: what a complete setup has and this one has not ('sittings').
     */
    public static function of_runs(array $runs): array {
        global $DB;

        $out = [];
        if ($runs === []) {
            return $out;
        }
        $ids = array_map(static fn(\stdClass $run): int => (int) $run->id, array_values($runs));
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'se');
        $sittings = [];
        $collected = [];
        $rows = $DB->get_recordset_sql(
            "SELECT runid, COUNT(1) AS n,
                    SUM(CASE WHEN status IN (:collected, :validated) THEN 1 ELSE 0 END) AS done
               FROM {local_catquizlab_attempt} WHERE runid {$insql} GROUP BY runid",
            $params + ['collected' => attempt_scheduler::STATUS_COLLECTED, 'validated' => attempt_scheduler::STATUS_VALIDATED]
        );
        foreach ($rows as $row) {
            $sittings[(int) $row->runid] = (int) $row->n;
            $collected[(int) $row->runid] = (int) $row->done;
        }
        $rows->close();
        $persons = $DB->get_records_sql_menu(
            "SELECT runid, COUNT(1) FROM {local_catquizlab_person} WHERE runid {$insql} GROUP BY runid",
            $params
        );
        $cmids = array_values(array_filter(array_map(static fn(\stdClass $run): int => (int) ($run->testcmid ?? 0), $runs)));
        $present = [];
        if ($cmids !== []) {
            // The activity bound: a course module of an adaptive quiz whose instance is there (re-audit 03.12.2026 §3.5).
            [$cmsql, $cmparams] = $DB->get_in_or_equal($cmids, SQL_PARAMS_NAMED, 'cm');
            $present = array_flip(array_map('intval', $DB->get_fieldset_sql(
                "SELECT cm.id FROM {course_modules} cm
                   JOIN {modules} m ON m.id = cm.module AND m.name = 'adaptivequiz'
                   JOIN {adaptivequiz} q ON q.id = cm.instance
                  WHERE cm.id {$cmsql}",
                $cmparams
            )));
        }
        // Person and sitting paired one to one: sittings of a person not of the run, persons without exactly one
        // sitting (#186 AK02).
        $unpaired = $DB->get_records_sql_menu(
            "SELECT a.runid, COUNT(1) FROM {local_catquizlab_attempt} a
          LEFT JOIN {local_catquizlab_person} p ON p.id = a.personid AND p.runid = a.runid
              WHERE a.runid {$insql} AND p.id IS NULL GROUP BY a.runid",
            $params
        );
        $unsat = $DB->get_records_sql_menu(
            "SELECT p.runid, COUNT(1) FROM {local_catquizlab_person} p
              WHERE p.runid {$insql}
                AND (SELECT COUNT(1) FROM {local_catquizlab_attempt} a WHERE a.personid = p.id AND a.runid = p.runid) <> 1
           GROUP BY p.runid",
            $params
        );
        // The materialised pool: its engine-visible count, written at the end of the materialisation, and the lab's item
        // records of the run, as many.
        $pools = $DB->get_records_sql_menu(
            "SELECT runid, SUM(itemcount) FROM {local_catquizlab_pool} WHERE runid {$insql} GROUP BY runid",
            $params
        );
        $items = $DB->get_records_sql_menu(
            "SELECT runid, COUNT(1) FROM {local_catquizlab_item} WHERE runid {$insql} GROUP BY runid",
            $params
        );
        foreach ($runs as $run) {
            $runid = (int) $run->id;
            $manifest = json_decode((string) ($run->manifestjson ?? ''), true) ?: [];
            $planned = self::planned_sittings($manifest);
            $n = ($sittings[$runid] ?? 0);
            $p = (int) ($persons[$runid] ?? 0);
            $activity = (int) ($run->testcmid ?? 0) > 0 && isset($present[(int) $run->testcmid]);
            $missing = [];
            // A run without a plan of its own (before manifested cells) is judged by what it has: some sittings.
            $expected = $planned > 0 ? $planned : max(1, $n);
            // Planned and not created: what the progress counts as still to come (light; no persons, no activity).
            $unbuilt = max(0, $planned - $n);
            // Until 0.7.95 the sittings alone decided (the attempts stage, the setup's last, creates them only after
            // the rest). Since 0.7.96 a run with a plan of its own is set up only with all of it there: the sittings as
            // planned, the persons as planned, each paired with exactly one sitting, the activity bound (an adaptive quiz
            // that exists) and the materialised pool (re-audit 03.12.2026 §3.5).
            // Exactly as many as planned (re-audit 03.12.2026 §3.5: a count alone is no proof, too many is as wrong as
            // too few); without a plan of its own, at least one.
            if ($planned > 0 ? $n !== $planned : $n < $expected) {
                $missing[] = 'sittings';
            }
            if ($planned > 0) {
                // A plan of its own: the rest of the setup is checked too, not only its last product (#186 AK02).
                if ($p !== $planned) {
                    $missing[] = 'persons';
                }
                if ((int) ($unpaired[$runid] ?? 0) > 0 || (int) ($unsat[$runid] ?? 0) > 0) {
                    $missing[] = 'pairing';
                }
                if (!$activity) {
                    $missing[] = 'activity';
                }
                $pooled = (int) ($pools[$runid] ?? 0);
                if ($pooled <= 0 || (int) ($items[$runid] ?? 0) < $pooled) {
                    $missing[] = 'pool';
                }
            }
            $out[$runid] = [
                'state' => self::classify((int) $run->status, $missing),
                'planned' => $planned,
                'sittings' => $n,
                'persons' => $p,
                'collected' => ($collected[$runid] ?? 0),
                'activity' => $activity,
                'unbuilt' => $unbuilt,
                'missing' => $missing,
            ];
        }

        return $out;
    }

    /**
     * The evidence of one run's setup.
     *
     * @param int $runid The run.
     * @return array<mixed> See of_runs(); state MISSING for a run that does not exist.
     */
    public static function of_run(int $runid): array {
        global $DB;

        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid], 'id, status, testcmid, manifestjson');
        if (!$run) {
            return ['state' => self::MISSING, 'planned' => 0, 'sittings' => 0, 'persons' => 0, 'collected' => 0,
                'activity' => false, 'unbuilt' => 0, 'missing' => ['run']];
        }

        return self::of_runs([$run])[$runid];
    }

    /**
     * Whether a run's setup is complete.
     *
     * @param int $runid The run.
     * @return bool
     */
    public static function is_complete(int $runid): bool {
        return self::of_run($runid)['missing'] === [];
    }

    /**
     * The setup state from the run's status and what is missing.
     *
     * @param int $status The run's status.
     * @param string[] $missing What a complete setup has and this one has not.
     * @return 'cancelled'|'pending'|'complete'|'failed'|'missing' One of the state constants.
     */
    public static function classify(int $status, array $missing): string {
        if ($status === registry::STATUS_CANCELLED) {
            return self::CANCELLED;
        }
        if (in_array($status, [registry::STATUS_DRAFT, registry::STATUS_SCHEDULED], true)) {
            return self::PENDING;
        }
        if ($missing === []) {
            return self::COMPLETE;
        }

        return $status === registry::STATUS_FAILED ? self::FAILED : self::MISSING;
    }

    /**
     * What is missing, in words.
     *
     * @param string[] $missing From of_runs().
     * @return string
     */
    public static function missing_text(array $missing): string {
        return implode(', ', array_map(
            static fn(string $what): string => get_string('setup:missing' . $what, 'local_catquizlab'),
            $missing
        ));
    }

    /**
     * Forget this request's plans (tests).
     *
     * @return void
     */
    public static function reset(): void {
        self::$planmemo = [];
    }
}
