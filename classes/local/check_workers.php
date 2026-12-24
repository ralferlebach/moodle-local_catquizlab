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
 * The workers a command line check finds running, and whether they may play its sittings (#201).
 *
 * A worker keeps the environment it was started with for as long as it lives, the faults of a test included
 * (CATQUIZLAB_FAULTS). A check that takes over a worker of an earlier one plays under that one's faults: in the Worker CI
 * run 51362249979 three of six lines held every seventh answer of the next step back for 65 s and ended every sitting
 * after 14 answers, because a worker of the step before was still asking for work. So a check asks first: a worker of
 * this host whose faults are not its own is asked to stop, finishes the sitting it plays, and is waited for.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class check_workers {
    /** @var string The variable that carries a test's faults to its workers. */
    public const VARIABLE = 'CATQUIZLAB_FAULTS';

    /**
     * The faults a process was started with.
     *
     * @param int $pid The process.
     * @return string|null '' for none, null where its environment cannot be read (another host, another user, gone).
     */
    public static function faults_of(int $pid): ?string {
        if ($pid <= 0 || !@is_readable("/proc/$pid/environ")) {
            return null;
        }
        $environment = @file_get_contents("/proc/$pid/environ");
        if ($environment === false || $environment === '') {
            return null;
        }
        foreach (explode("\0", $environment) as $entry) {
            if (str_starts_with($entry, self::VARIABLE . '=')) {
                return substr($entry, strlen(self::VARIABLE) + 1);
            }
        }

        return '';
    }

    /**
     * The live workers of this host that were started with other faults than the check has.
     *
     * @param string|null $own The check's faults; null: those of this process.
     * @return array<string, string> Worker => its faults.
     */
    public static function foreign(?string $own = null): array {
        $own ??= (string) getenv(self::VARIABLE);
        $out = [];
        foreach (worker_registry::live() as $worker) {
            if ((string) $worker->hostname !== '' && (string) $worker->hostname !== (string) gethostname()) {
                continue;
            }
            $faults = self::faults_of((int) $worker->pid);
            if ($faults !== null && $faults !== $own) {
                $out[(string) $worker->workerid] = $faults;
            }
        }

        return $out;
    }

    /**
     * Ask those workers to stop and wait until they have.
     *
     * @param int $seconds How long to wait: a sitting in play is finished first.
     * @param string|null $own The check's faults; null: those of this process.
     * @return array{stopped: array<string, string>, left: array<string, string>} Worker => its faults.
     */
    public static function send_away(int $seconds, ?string $own = null): array {
        $asked = [];
        $until = time() + $seconds;
        do {
            // Those whose process is gone are no workers any more, whatever their row says.
            worker_registry::reap();
            $foreign = self::foreign($own);
            foreach (array_diff_key($foreign, $asked) as $workerid => $faults) {
                worker_registry::request_stop((string) $workerid);
                $asked[$workerid] = $faults;
            }
            if ($foreign === []) {
                break;
            }
            sleep(1);
        } while (time() < $until);

        return ['stopped' => array_diff_key($asked, $foreign), 'left' => $foreign];
    }

    /**
     * What a check does before its first sitting: send such workers away, say so, and end where one stays.
     *
     * @param int $seconds How long to wait.
     * @return void
     */
    public static function begin(int $seconds = 180): void {
        $named = static fn(array $workers): string => implode(', ', array_map(
            static fn(string $worker, string $faults): string => $worker . ' (' . ($faults !== '' ? $faults : 'no faults') . ')',
            array_keys($workers),
            $workers
        ));
        ['stopped' => $stopped, 'left' => $left] = self::send_away($seconds);
        if ($stopped !== []) {
            mtrace('  Workers of an earlier check, started with other faults, asked to stop and gone: ' . $named($stopped) . '.');
        }
        if ($left !== []) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', 'Workers with the faults of an earlier check still'
                . ' run after ' . $seconds . ' s: ' . $named($left) . '. This check would be played under them.');
        }
    }
}
