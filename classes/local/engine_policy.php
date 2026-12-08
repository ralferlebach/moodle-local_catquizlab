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
 * The engine's two operator settings a run is played under, recorded per run, and a run held when they change
 * (order of 01.12.2026 §2.1; local_catquiz #181 minimum population, #182 time penalty).
 *
 * Both settings change what the engine computes: the minimum population decides whether a start value and prior come
 * from other persons' abilities; the time penalty weighs questions a person played before. The engine reads them on
 * every request, so a change while a run is played would give its sittings mixed conditions — reported as one.
 *
 * - The first claim of a run records the policy in force (run log "engine_policy_recorded"): provenance of the run.
 * - Each later claim compares the policy in force with the last one recorded or accepted. Different: nothing more is
 *   handed out ("engine_policy_changed", at most every ten minutes, with the sittings in play then — these may have
 *   seen both). Nothing is changed and nothing is repaired automatically.
 * - The operator decides: cli/accept_engine_policy.php records the policy in force as accepted for the run, with a
 *   note ("engine_policy_accepted"); then the run hands out again. Or the settings are changed back.
 * - A policy that cannot be read is no reason to hold here: the population guard holds an unknown minimum itself, and
 *   the time penalty of an engine without the setting is the engine's fixed one ("legacy").
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class engine_policy {
    /** @var string The engine's time penalty policy, where it has one (local_catquiz #182). */
    protected const TIME_PENALTY = '\local_catquiz\local\time_penalty_policy';

    /** @var int Days of time penalty above which the engine's seconds would overflow an integer: not established. */
    public const MAX_DAYS = 10000000;

    /** @var int Seconds between two "changed" entries of one run. */
    protected const REPEAT = 600;

    /**
     * The policy in force, as the engine reads it.
     *
     * @return array{population: array<mixed>, timepenalty: array<mixed>}
     */
    public static function read(): array {
        return ['population' => population_guard::policy(), 'timepenalty' => static::time_penalty()];
    }

    /**
     * The engine's time penalty in force.
     *
     * @return array{state: string, days: ?int, source: string} state enabled, disabled (0: factor exactly 1.0), legacy
     *     (an engine without the setting) or unknown.
     */
    public static function time_penalty(): array {
        $class = static::TIME_PENALTY;
        if (!class_exists($class)) {
            return ['state' => 'legacy', 'days' => null, 'source' => 'legacy'];
        }
        try {
            $effective = $class::effective();
        } catch (\Throwable $e) {
            return ['state' => 'unknown', 'days' => null, 'source' => 'unknown'];
        }
        $days = $effective['days'] ?? null;
        if (!is_array($effective) || !is_int($days) || $days < 0 || $days > self::MAX_DAYS) {
            return ['state' => 'unknown', 'days' => null, 'source' => 'unknown'];
        }

        return ['state' => $days > 0 ? 'enabled' : 'disabled', 'days' => $days,
            'source' => 'engine:' . preg_replace('/[^a-z-]/', '', (string) ($effective['source'] ?? ''))];
    }

    /**
     * What decides a run's conditions: the states and values, not where they came from (an unset minimum and a set 50
     * are the same condition).
     *
     * @param array<mixed> $policy As read().
     * @return string
     */
    public static function fingerprint(array $policy): string {
        $p = $policy['population'] ?? [];
        $t = $policy['timepenalty'] ?? [];

        return json_encode([
            'population' => [$p['state'] ?? 'unknown', $p['threshold'] ?? null],
            'timepenalty' => [$t['state'] ?? 'unknown', $t['days'] ?? null],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Whether a run may hand out under the policy in force; records it on the run's first claim.
     *
     * @param int $runid The run.
     * @return array{ok: bool, reason: string, policy: array<mixed>, recorded: ?array<mixed>}
     */
    public static function check(int $runid): array {
        global $DB;

        $policy = static::read();
        $last = $DB->get_records_select(
            'local_catquizlab_runlog',
            'runid = :runid AND event IN (:recorded, :accepted)',
            ['runid' => $runid, 'recorded' => run_log::ENGINE_POLICY_RECORDED,
                'accepted' => run_log::ENGINE_POLICY_ACCEPTED],
            'id DESC',
            'id, detail',
            0,
            1
        );
        if ($last === []) {
            run_log::record($runid, run_log::ENGINE_POLICY_RECORDED, $policy);

            return ['ok' => true, 'reason' => 'recorded', 'policy' => $policy, 'recorded' => $policy];
        }
        $recorded = json_decode((string) reset($last)->detail, true);
        $recorded = is_array($recorded) ? $recorded : [];
        if (static::fingerprint($recorded) === static::fingerprint($policy)) {
            return ['ok' => true, 'reason' => 'same', 'policy' => $policy, 'recorded' => $recorded];
        }
        $recent = $DB->record_exists_select(
            'local_catquizlab_runlog',
            'runid = :runid AND event = :event AND timecreated > :since',
            ['runid' => $runid, 'event' => run_log::ENGINE_POLICY_CHANGED, 'since' => time() - self::REPEAT]
        );
        if (!$recent) {
            // The sittings in play now: they may have been played under both (bounded: the first 100 ids).
            $inplay = array_map('intval', array_keys($DB->get_records_select(
                'local_catquizlab_attempt',
                'runid = :runid AND status = :running',
                ['runid' => $runid, 'running' => attempt_scheduler::STATUS_RUNNING],
                'id',
                'id',
                0,
                100
            )));
            run_log::record($runid, run_log::ENGINE_POLICY_CHANGED, ['recorded' => $recorded, 'now' => $policy,
                'inplay' => $inplay]);
        }

        return ['ok' => false, 'reason' => 'changed', 'policy' => $policy, 'recorded' => $recorded];
    }

    /**
     * The operator's decision: the policy in force is accepted for the run from now on.
     *
     * @param int $runid The run.
     * @param string $note Why (kept with the entry).
     * @return array<mixed> The policy accepted.
     */
    public static function accept(int $runid, string $note): array {
        $policy = static::read();
        run_log::record($runid, run_log::ENGINE_POLICY_ACCEPTED, $policy + ['note' => $note]);

        return $policy;
    }
}
