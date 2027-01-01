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

namespace local_catquizlab;

use local_catquizlab\local\run_log;
use local_catquizlab\local\worker_launcher;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\worker_launcher::class)]
/**
 * The runtime checked in the context that will run the workers (#196 incident 09.12.2026, #184): a home that cannot be
 * created or written is a blocker named with its class, path and account — before any slot is reserved — and the same
 * installation in a correct context passes.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\worker_launcher
 */
final class runtime_preflight_test extends \advanced_testcase {
    /**
     * A home below a file cannot be created: blocked with its class and path, recorded once, no worker row; then the
     * corrected home passes.
     *
     * @return void
     */
    public function test_a_wrong_context_is_a_named_blocker_and_the_right_one_passes(): void {
        global $DB;

        $this->resetAfterTest();
        $file = make_request_directory() . '/not-a-directory';
        file_put_contents($file, '');
        set_config('worker_home', $file . '/worker-home', 'local_catquizlab');
        set_config('worker_cache_dir', '', 'local_catquizlab');

        $blocked = worker_launcher::runtime_preflight(worker_launcher::config_from_settings());
        $this->assertStringStartsWith('runtime-blocked:failed:' . $file . '/worker-home', $blocked);
        $this->assertStringContainsString('(user ', $blocked, 'the account the check ran as');
        $this->assertSame(0, $DB->count_records('local_catquizlab_worker'), 'no slot reserved');
        $refused = $DB->get_records('local_catquizlab_runlog', ['event' => run_log::WORKER_REFUSED]);
        $this->assertCount(1, $refused);
        $this->assertStringContainsString('runtime-blocked', reset($refused)->detail);

        $home = make_request_directory() . '/worker-home';
        set_config('worker_home', $home, 'local_catquizlab');
        $this->assertSame('', worker_launcher::runtime_preflight(worker_launcher::config_from_settings()));
        $this->assertDirectoryExists($home . '/.cache/puppeteer');
        $this->assertSame('0700', substr(sprintf('%o', fileperms($home)), -4), 'not loosened');
    }
}
