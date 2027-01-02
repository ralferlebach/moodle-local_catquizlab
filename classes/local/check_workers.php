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
 * One that lives and whose environment cannot be read is not taken for harmless: what it plays under is unknown, so it is
 * sent away like one with other faults, and named as what it is. Of a worker on another host nothing can be read or said
 * here; it is left alone, as it is of no check in this repository.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class check_workers {
    /** @var string The variable that carries a test's faults to its workers. */
    public const VARIABLE = 'CATQUIZLAB_FAULTS';

    /** @var int How long a process that lives is given to show its environment, in milliseconds. */
    public const START_WINDOW = 1000;

    /** @var \Closure|null A test's own reading of a process's environment (process id => its text). */
    public static ?\Closure $reader = null;

    /**
     * The faults a process was started with.
     *
     * The kernel gives a process its new program's name a moment before that program's environment: read in between, the
     * file is empty (measured: 7 of 100 starts on an idle machine, 39 of 100 on a busy one, up to 19 ms). So an empty
     * file of a process that lives is read again for a moment.
     *
     * @param int $pid The process.
     * @return string|null '' for none, null where it is not known: the process is gone, or its environment cannot be read.
     */
    public static function faults_of(int $pid): ?string {
        $until = hrtime(true) + self::START_WINDOW * 1000000;
        do {
            if (!worker_registry::process_alive($pid)) {
                return null;
            }
            $environment = self::$reader !== null ? (self::$reader)($pid) : @file_get_contents("/proc/$pid/environ");
            if ($environment === false) {
                // Another user's: waiting does not change that.
                return null;
            }
            if ($environment !== '') {
                break;
            }
            usleep(5000);
        } while (hrtime(true) < $until);
        if ($environment === '') {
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
     * The live workers of this host that were started with other faults than the check has, or with faults not known.
     *
     * @param string|null $own The check's faults; null: those of this process.
     * @return array<string, string|null> Worker => its faults, null where they cannot be read.
     */
    public static function foreign(?string $own = null): array {
        $own ??= (string) getenv(self::VARIABLE);
        $out = [];
        foreach (worker_registry::live() as $worker) {
            if ((string) $worker->hostname !== '' && (string) $worker->hostname !== (string) gethostname()) {
                continue;
            }
            $faults = self::faults_of((int) $worker->pid);
            // One whose process is gone plays nothing; its row is the registry's to close (reap()).
            if ($faults !== $own && ($faults !== null || self::may_play($worker))) {
                $out[(string) $worker->workerid] = $faults;
            }
        }

        return $out;
    }

    /**
     * Whether a worker whose faults are not known may still play: its process lives, or it is being started and has none yet.
     *
     * @param \stdClass $worker Its row.
     * @return bool
     */
    protected static function may_play(\stdClass $worker): bool {
        return (int) $worker->pid > 0 ? worker_registry::process_alive((int) $worker->pid)
            : (int) $worker->status === worker_registry::STATUS_STARTING;
    }

    /**
     * Ask those workers to stop and wait until they have.
     *
     * One whose faults are not known is asked when it is met a second time: one just being started shows them by then. That
     * second look is taken even where the first used up the time: finding out that an environment stays unreadable takes a
     * second by itself, and a check ended without ever having asked (CI of 01.01.2027).
     *
     * @param int $seconds How long to wait: a sitting in play is finished first.
     * @param string|null $own The check's faults; null: those of this process.
     * @return array{stopped: array<string, string|null>, left: array<string, string|null>} Worker => its faults.
     */
    public static function send_away(int $seconds, ?string $own = null): array {
        $asked = [];
        $met = [];
        $until = time() + $seconds;
        do {
            // Those whose process is gone are no workers any more, whatever their row says.
            worker_registry::reap();
            $foreign = self::foreign($own);
            foreach (array_diff_key($foreign, $asked) as $workerid => $faults) {
                if ($faults === null && !isset($met[$workerid])) {
                    $met[$workerid] = true;
                    continue;
                }
                worker_registry::request_stop((string) $workerid);
                $asked[$workerid] = $faults;
            }
            if ($foreign === []) {
                break;
            }
            sleep(1);
        } while (time() < $until || array_diff_key($foreign, $asked) !== []);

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
            static fn(string $worker, ?string $faults): string => $worker . ' ('
                . ($faults === null ? 'environment not readable' : ($faults !== '' ? $faults : 'no faults')) . ')',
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
