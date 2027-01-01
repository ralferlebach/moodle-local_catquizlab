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
 * Which lines of the plugin a PHP process executed: every page, command, task and upgrade of a measured site (#205).
 *
 * Put before each process by auto_prepend_file (tools/coverage/run.sh), never part of the plugin: it counts lines and
 * changes nothing of what runs. One JSON file per process in CQL_COV_DIR; tools/coverage/merge.py puts them together with
 * the report of PHPUnit.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Put in front of every script of a measured site; does nothing without its environment.
// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
(static function (): void {
    $dir = (string) getenv('CQL_COV_DIR');
    $plugin = (string) getenv('CQL_COV_PLUGIN');
    if ($dir === '' || $plugin === '' || !extension_loaded('pcov')) {
        return;
    }
    // By name: the extension is there in a measuring process only.
    call_user_func('pcov\\start');
    $write = static function () use ($dir, $plugin): void {
        $out = [];
        foreach ((array) call_user_func('pcov\\collect', constant('pcov\\all')) as $file => $lines) {
            if (str_starts_with($file, $plugin . '/')) {
                $hit = array_keys(array_filter($lines, static fn(int $n): bool => $n > 0));
                if ($hit !== []) {
                    $out[substr($file, strlen($plugin) + 1)] = $hit;
                }
            }
        }
        if ($out !== []) {
            $name = $dir . '/' . getmypid() . '-' . bin2hex(random_bytes(6)) . '.json';
            file_put_contents($name, json_encode($out));
        }
    };
    // Moodle's own shutdown handler still runs plugin code: registered from inside the first one, this comes after it.
    register_shutdown_function(static function () use ($write): void {
        register_shutdown_function($write);
    });
})();
