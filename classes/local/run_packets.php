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

namespace local_catquizlab\local;

/**
 * Mass work over runs, or over what of a run cannot be done in one statement (#219).
 *
 * These take locks of their own (a run's setup, a sitting's), so a packet is not one transaction: every record is done by
 * itself, finds what was done before, and the cursor is confirmed after the last one of the packet.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class run_packets implements chain_work {
    /** @var string Every held run released (circuit_breaker::reset_and_continue()). */
    public const RELEASE_HELD = 'release_held_runs';

    /** @var string The drafts of an experiment started. */
    public const START_DRAFTS = 'start_drafts';

    /** @var string The finished sittings of a run collected again. */
    public const COLLECT = 'collect_run';

    /**
     * How a phase is worked.
     *
     * @param string $phase The phase.
     * @return array{limit: int, atomic: bool, share: string, held: bool}
     */
    public static function terms(string $phase): array {
        return match ($phase) {
            // A readiness check per run, up to a second each.
            self::RELEASE_HELD => ['limit' => 10, 'atomic' => false, 'share' => work_budget::BULK, 'held' => true],
            // A preflight check and a task per run.
            self::START_DRAFTS => ['limit' => 25, 'atomic' => false, 'share' => work_budget::BULK, 'held' => true],
            // A trace is read, written and checked per sitting; collecting is a closing work and waits for no share.
            default => ['limit' => 50, 'atomic' => false, 'share' => '', 'held' => false],
        };
    }

    /**
     * Do the next packet.
     *
     * @param \stdClass $chain The chain.
     * @param int $limit The most records.
     * @return array{lastid: int, done: int, more: bool, carry: mixed[]}
     */
    public static function packet(\stdClass $chain, int $limit): array {
        global $DB;

        $lastid = (int) $chain->lastid;
        $carry = $chain->carry;
        if ($chain->phase === self::COLLECT) {
            $result = attempt_collector::collect_run((int) $chain->runid, $lastid, $limit);
            $carry['collected'] = (int) ($carry['collected'] ?? 0) + $result['collected'];

            return ['lastid' => $result['lastid'], 'done' => $result['candidates'], 'more' => $result['candidates'] === $limit,
                'carry' => $carry];
        }
        if ($chain->phase === self::RELEASE_HELD) {
            [$where, $params] = circuit_breaker::held_sql();
            $ids = array_keys($DB->get_records_sql(
                "SELECT id FROM {local_catquizlab_run} WHERE id > :lastid AND {$where} ORDER BY id",
                $params + ['lastid' => $lastid],
                0,
                $limit
            ));
            foreach ($ids as $runid) {
                $reset = circuit_breaker::reset_and_continue((int) $runid);
                $carry['released'] = (int) ($carry['released'] ?? 0) + (int) $reset['released'];
                $carry['refused'] = (int) ($carry['refused'] ?? 0) + (int) !$reset['ok'];
            }
        } else {
            $ids = array_keys($DB->get_records_select(
                'local_catquizlab_run',
                'experimentid = ? AND status = ? AND id > ?',
                [(int) $chain->data['experimentid'], registry::STATUS_DRAFT, $lastid],
                'id',
                'id',
                0,
                $limit
            ));
            foreach ($ids as $runid) {
                $context = (int) ($chain->data['contextid'] ?? 0) > 0
                    ? \context::instance_by_id((int) $chain->data['contextid'], IGNORE_MISSING) : null;
                $start = run_lifecycle::start(
                    (int) $runid,
                    (array) ($chain->data['options'] ?? []),
                    $context instanceof \context ? $context : null
                );
                $carry['started'] = (int) ($carry['started'] ?? 0) + (int) $start['started'];
                $carry['blocked'] = (int) ($carry['blocked'] ?? 0) + (int) !$start['started'];
                if (!$start['started'] && ($carry['reason'] ?? '') === '') {
                    $carry['reason'] = (string) ($start['reason'] ?? '');
                }
            }
        }

        return ['lastid' => $ids === [] ? $lastid : (int) end($ids), 'done' => count($ids), 'more' => count($ids) === $limit,
            'carry' => $carry];
    }

    /**
     * Nothing beyond what each record's own check says: a run refused stays held or a draft, with its reason.
     *
     * @param \stdClass $chain The chain.
     * @return string
     */
    public static function verify(\stdClass $chain): string {
        return '';
    }

    /**
     * After the last packet: what the line shows of the experiment's preparation.
     *
     * @param \stdClass $chain The chain.
     * @return void
     */
    public static function finished(\stdClass $chain): void {
        if ($chain->phase === self::START_DRAFTS && (int) $chain->packet > 0) {
            execution_queue::note_preparation((int) $chain->data['experimentid'], execution_queue::PREPARING
                . ((int) ($chain->carry['blocked'] ?? 0) > 0 ? ': ' . ($chain->carry['reason'] ?? '') : ''));
        }
    }
}
