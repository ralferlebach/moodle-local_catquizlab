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

use local_catquizlab\local\attempt_collector;
use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\attempt_history::class)]
/**
 * Every event the lab writes into a sitting's history has its words in both languages (#214).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\attempt_history
 */
final class attempt_history_labels_test extends \advanced_testcase {
    /**
     * The outcomes the code writes: whatever is handed to record() or record_many() as a constant or as a literal, found in
     * the source, so that an outcome added tomorrow is asked for its words too.
     *
     * @return string[]
     */
    protected static function written(): array {
        global $CFG;

        $constants = (new \ReflectionClass(attempt_history::class))->getConstants();
        $constants['CLEANUP_EVENT'] = attempt_collector::CLEANUP_EVENT;
        $out = [];
        $root = $CFG->dirroot . '/local/catquizlab';
        foreach ([$root . '/classes', $root . '/cli'] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir)) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                // The second argument, up to the array of details: a constant, a choice between constants or a literal.
                preg_match_all(
                    '/(?:attempt_history|\$history|self|static)::record(?:_many)?\(\s*(.*?)(?:\[|\);)/s',
                    (string) file_get_contents($file->getPathname()),
                    $calls
                );
                foreach ($calls[1] as $call) {
                    preg_match_all('/::([A-Z][A-Z_]+)\b/', $call, $names);
                    foreach ($names[1] as $name) {
                        if (isset($constants[$name])) {
                            $out[] = (string) $constants[$name];
                        }
                    }
                    preg_match_all("/,\s*'([a-z]+)'\s*,/", $call, $literals);
                    $out = array_merge($out, $literals[1]);
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * The strings of a language file as they are in it.
     *
     * @param string $lang The language.
     * @return string[]
     */
    protected static function file(string $lang): array {
        global $CFG;

        $string = [];
        include($CFG->dirroot . '/local/catquizlab/lang/' . $lang . '/local_catquizlab.php');

        return $string;
    }

    /**
     * Each outcome that is written has its text in both files, and each one its own.
     *
     * @return void
     */
    public function test_every_outcome_written_has_its_words_in_both_languages(): void {
        $written = self::written();
        foreach (
            [attempt_history::INTERRUPTED, attempt_history::FAILED, attempt_history::RESUMED, attempt_history::CANCELLED,
                attempt_history::COLLECTED, attempt_history::STALE, attempt_history::HELD, attempt_history::RECOVERED,
                attempt_collector::CLEANUP_EVENT] as $outcome
        ) {
            $this->assertContains($outcome, $written, 'the source is read');
        }
        foreach (['en', 'de'] as $lang) {
            $strings = self::file($lang);
            $texts = [];
            foreach ($written as $outcome) {
                $this->assertNotEmpty($strings['attemptlog:' . $outcome] ?? '', "$lang: $outcome");
                $texts[] = $strings['attemptlog:' . $outcome];
            }
            $this->assertSame($texts, array_unique($texts), "$lang: no two outcomes read the same");
            $this->assertStringContainsString('{$a}', $strings['attemptlog:unknown']);
        }
        foreach ($written as $outcome) {
            $this->assertSame(get_string('attemptlog:' . $outcome, 'local_catquizlab'), attempt_history::outcome_label($outcome));
        }
        $this->assertDebuggingNotCalled();
    }

    /**
     * A sitting interrupted by the global stop and taken up again, beside events nobody knows: all of them are shown, in
     * order, none with a missing string.
     *
     * @return void
     */
    public function test_the_history_shows_an_interruption_and_a_code_of_another_version(): void {
        global $DB;
        $this->resetAfterTest();

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();
        $person = $generator->create_person(['runid' => $run->id]);
        $sitting = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id,
            'personid' => $person->id, 'status' => attempt_scheduler::STATUS_QUEUED, 'tries' => 1, 'nextruntime' => 0,
            'timecreated' => time(), 'timemodified' => time()]);
        $codes = [attempt_history::STARTED, attempt_history::INTERRUPTED, attempt_history::RESUMED, attempt_history::STARTED,
            attempt_history::COLLECTED];
        foreach ($codes as $code) {
            attempt_history::record($sitting, $code, ['tryno' => 1]);
        }
        $strange = ['quarantined', 'heading', 'Old_Code', '<b>x</b>', '../x', ''];
        foreach ($strange as $code) {
            $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $sitting, 'runid' => $run->id,
                'tryno' => 1, 'outcome' => $code, 'timecreated' => time()]);
        }
        $history = attempt_history::of_attempt($sitting);
        $this->assertSame(array_merge($codes, $strange), array_column($history, 'outcome'), 'nothing is hidden or changed');
        $this->assertSame(get_string('attemptlog:interrupted', 'local_catquizlab'), $history[1]['outcomelabel']);
        $this->assertFalse($history[1]['failed'], 'an interruption is not a failure');
        foreach ($history as $entry) {
            $this->assertStringNotContainsString('[[', $entry['outcomelabel']);
            $this->assertNotSame('', $entry['outcomelabel']);
        }
        $this->assertSame(get_string('attemptlog:unknown', 'local_catquizlab', 'quarantined'), $history[5]['outcomelabel']);
        $this->assertSame(get_string('attemptlog:unknown', 'local_catquizlab', 'heading'), $history[6]['outcomelabel']);
        $this->assertDebuggingNotCalled();
    }
}
