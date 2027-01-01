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
 * The structure of a course as Moodle's pages see it, and what it is when Moodle cannot build it just now (#217).
 *
 * Who finds no structure in the cache builds it under a lock of the cache. With the cache store "file", Moodle's default,
 * that lock is a file in one of 256 directories which are made when they are first needed. Of two processes that make the
 * same one at the same moment, the second is told that it cannot be made, and Moodle takes that for a lock it did not get:
 * the page ends with "Unable to acquire a lock for caching" at once, although nobody holds the lock and nobody was waited
 * for (\core\lock\file_lock_factory::get_lock(); CI of 31.12.2026). It happens only while the cache directory is new or has
 * just been purged. The next look finds the directory.
 *
 * So this error says nothing about the course. Here it is told apart from every other one, the look is taken again a few
 * times, and each miss is written down with how long was waited and whether the cache was cold; what is still missed after
 * that is the caller's to come back to, never a run that failed.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_structure {
    /** @var string Moodle's error code: the lock for building the structure was not given. */
    public const NO_LOCK = 'ex_unabletolock';

    /** @var string The reason of a setup that comes back for it. */
    public const REASON = 'course-structure-locked';

    /** @var int[] Milliseconds before each further look. */
    protected const PAUSES = [50, 200, 800];

    /** @var array<int, array{courseid: int, waitms: int, cold: bool}> What this process missed, oldest first. */
    protected static array $missed = [];

    /**
     * Whether an error is only that lock: nothing about the course, and over a moment later.
     *
     * @param \Throwable|null $e The error.
     * @return bool
     */
    public static function is_only_locked(?\Throwable $e): bool {
        for (; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof \moodle_exception && $e->errorcode === self::NO_LOCK) {
                return true;
            }
        }

        return false;
    }

    /**
     * The structure of a course, looked at again where the lock was not given.
     *
     * @param int $courseid The course.
     * @param int $userid Whose view of it, or 0 for the current user's.
     * @return \course_modinfo
     * @throws \moodle_exception NO_LOCK where no look got it; any other error at once.
     */
    public static function of(int $courseid, int $userid = 0): \course_modinfo {
        $pauses = self::PAUSES;
        while (true) {
            $begun = microtime(true);
            try {
                return \course_modinfo::instance($courseid, $userid);
            } catch (\moodle_exception $e) {
                if (!self::is_only_locked($e)) {
                    throw $e;
                }
                self::miss($courseid, $begun);
                $pause = array_shift($pauses);
                if ($pause === null) {
                    throw $e;
                }
                usleep(1000 * $pause);
            }
        }
    }

    /**
     * What was missed since the last call, for the log of who asks; forgotten here.
     *
     * @return array<string, int> Nothing, or: missed (how often), missedms (the longest wait), missedcold (how many cold).
     */
    public static function misses(): array {
        $missed = self::$missed;
        self::$missed = [];

        return $missed === [] ? [] : ['missed' => count($missed), 'missedms' => max(array_column($missed, 'waitms')),
            'missedcold' => count(array_filter(array_column($missed, 'cold')))];
    }

    /**
     * Note a look that did not get the lock.
     *
     * @param int $courseid The course.
     * @param float $begun When it was taken: a wait of nothing means that nobody held the lock.
     * @return void
     */
    protected static function miss(int $courseid, float $begun): void {
        $waited = (int) round((microtime(true) - $begun) * 1000);
        $cold = \cache::make('core', 'coursemodinfo')->get_versioned($courseid, 1) === false;
        self::$missed[] = ['courseid' => $courseid, 'waitms' => $waited, 'cold' => $cold];
    }
}
