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

namespace local_catquizlab;

/**
 * The directory in which Moodle's file cache keeps its locks: new again, as after a purge, or so that no lock can be made in it
 * (#217). For tests whose other processes share it, on the cache directory of the test site alone.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2027 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait cold_cache {
    /** @var string[] Directories put aside: where it belongs => where it is. */
    protected array $aside = [];

    /**
     * The lock directories of the file cache; the store makes one with its first use.
     *
     * @return string[]
     */
    protected function lock_directories(): array {
        global $CFG;

        \cache::make('core', 'coursemodinfo')->get_versioned(SITEID, 1);

        return glob($CFG->cachedir . '/cachestore_file/*/filelocks');
    }

    /**
     * As after a purge: no structure of a course in the cache, and none of the directories its locks are kept in.
     *
     * @return void
     */
    protected function cool(): void {
        \cache::make('core', 'coursemodinfo')->purge();
        foreach ($this->lock_directories() as $directory) {
            foreach (glob($directory . '/*') as $bucket) {
                remove_dir($bucket);
            }
        }
    }

    /**
     * No lock can be made from now on, as for the process that loses the race for a lock's directory; the cache is cold.
     *
     * @return void
     */
    protected function no_locks(): void {
        $this->cool();
        foreach ($this->lock_directories() as $directory) {
            rename($directory, $directory . '.aside');
            touch($directory);
            $this->aside[$directory] = $directory . '.aside';
        }
        if ($this->aside === []) {
            $this->markTestSkipped('The structure of a course is not kept in the file cache here.');
        }
    }

    /**
     * Locks can be made again.
     *
     * @return void
     */
    protected function locks_again(): void {
        foreach ($this->aside as $directory => $where) {
            unlink($directory);
            rename($where, $directory);
        }
        $this->aside = [];
    }

    /**
     * Without the warning that PHP gives where the directory cannot be made: here it is meant.
     *
     * @param callable $do What is done.
     * @return mixed What it returns.
     */
    protected function quietly(callable $do): mixed {
        set_error_handler(static fn(int $no, string $said): bool => str_contains($said, 'mkdir()'), E_WARNING);
        try {
            return $do();
        } finally {
            restore_error_handler();
        }
    }
}
