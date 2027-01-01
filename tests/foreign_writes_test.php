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

use local_catquizlab\local\access_readiness;
use local_catquizlab\local\experiment_container;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\experiment_container::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\access_readiness::class)]
/**
 * What the plugin writes into tables of Moodle and of the CAT engine (#209).
 *
 * The inventory below is the contract of docs/dev/schreibvertraege.md: every direct write, where it is and nothing else.
 * A new one makes this test fail until it is a decision that somebody wrote down.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\experiment_container
 * @covers     \local_catquizlab\local\access_readiness
 */
final class foreign_writes_test extends \advanced_testcase {
    /** @var array<string, string[]> Table => the functions that write to it directly. */
    protected const INVENTORY = [
        // Moodle.
        'adaptivequiz_attempt' => ['engine_dryrun::first_question'],
        'config_plugins' => ['global_control::locked', 'global_control::write'],
        'files' => ['provider::forget_one'],
        'question_bank_entries' => ['materialiser::flush_idnumbers', 'materialiser::set_idnumber'],
        'question_categories' => ['core_compat::top_question_category', 'experiment_container::question_category'],
        'question_usages' => ['purger::delete_engine_objects'],
        'task_adhoc' => ['purger::delete_tasks_for_run', 'purger::kill_tasks', 'runs::', 'work_budget::wake'],
        'task_scheduled' => ['upgrade::xmldb_local_catquizlab_upgrade'],
        'external_tokens' => ['upgrade::local_catquizlab_upgrade_renew_worker_token'],
        'user' => ['simulated_account::close', 'simulated_account::open', 'uninstall::xmldb_local_catquizlab_uninstall',
            'upgrade::local_catquizlab_upgrade_close_simulated_accounts'],
        // The engine, local_catquiz.
        'local_catquiz_catcontext' => ['purger::delete_engine_objects', 'scale_inventory::cleanup',
            'scale_provisioner::create_context'],
        'local_catquiz_catscales' => ['purger::delete_engine_objects', 'scale_inventory::cleanup',
            'scale_provisioner::create_scale'],
        'local_catquiz_itemparams' => ['cat_item_provisioner::write_parameters', 'purger::delete_engine_objects'],
        'local_catquiz_items' => ['cat_item_provisioner::provision', 'purger::delete_engine_objects',
            'scale_inventory::cleanup'],
        'local_catquiz_personparams' => ['purger::delete_engine_objects', 'user_provisioner::forget_engine_person_params',
            'user_provisioner::remove_run_parameters', 'user_provisioner::seed_person_parameters'],
    ];

    /**
     * @var string[] Functions that write to a table named by a variable: the plugin's own tables, but for log_cleanup, which
     *     deletes the simulation's entries from Moodle's logs on request (log_cleanup::TABLES, log_cleanup_test).
     */
    protected const BY_VARIABLE = ['log_cleanup::packet', 'log_view::prune', 'progress_provenance::add',
        'provider::forget_in_json', 'provider::forget_one', 'purger::delete_experiment', 'purger::delete_lab_rows',
        'purger::delete_results', 'run_lifecycle::reset_locked'];

    /**
     * Every direct write of the delivered code to a table that is not the plugin's own.
     *
     * @return array{0: array<string, string[]>, 1: string[]} By table, and those by a variable.
     */
    protected static function writes(): array {
        $root = dirname(__DIR__);
        $files = array_merge(glob($root . '/*.php'), glob($root . '/db/*.php'), glob($root . '/cli/*.php'));
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/classes')) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        $kept = is_readable($root . '/.gitattributes') ? file_get_contents($root . '/.gitattributes') : '';
        $methods = 'insert_records?|insert_record_raw|update_record|update_record_raw|set_field|set_field_select|delete_records'
            . '|delete_records_select|delete_records_list|import_record';
        $found = [];
        $variable = [];
        foreach ($files as $path) {
            if (str_contains($kept, "\n/cli/" . basename($path) . ' export-ignore')) {
                continue;
            }
            $code = file_get_contents($path);
            $patterns = ["/->(?:$methods)\(\s*'([a-z_0-9]+)'/", '/(?:UPDATE|DELETE FROM|INSERT INTO)\s+\{([a-z_0-9]+)\}/',
                "/->(?:$methods)\(\s*(\\$\w+|self::\w+|static::\w+)/"];
            foreach ($patterns as $i => $pattern) {
                preg_match_all($pattern, $code, $matches, PREG_OFFSET_CAPTURE);
                foreach ($matches[1] as [$table, $offset]) {
                    if (str_starts_with($table, 'local_catquizlab_')) {
                        continue;
                    }
                    preg_match_all('/function (\w+)\(/', substr($code, 0, $offset), $functions);
                    $where = basename($path, '.php') . '::' . (end($functions[1]) ?: '');
                    if ($i === 2) {
                        $variable[$where] = $where;
                    } else {
                        $found[$table][$where] = $where;
                    }
                }
            }
        }
        foreach ($found as &$where) {
            sort($where);
        }
        ksort($found);
        sort($variable);

        return [$found, array_values($variable)];
    }

    /**
     * The inventory is what the code does, no more and no less.
     *
     * @return void
     */
    public function test_every_direct_write_is_a_decision(): void {
        [$found, $variable] = self::writes();
        $expected = self::INVENTORY;
        foreach ($expected as &$where) {
            sort($where);
        }
        ksort($expected);
        $this->assertSame($expected, $found);
        $this->assertSame(self::BY_VARIABLE, $variable);
    }

    /**
     * A section of the experiment course: Moodle's events, its cache, and nothing of the course's other sections.
     *
     * @return void
     */
    public function test_the_experiment_container(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['numsections' => 2]);
        $before = $DB->get_records('course_sections', ['course' => $course->id], 'section');
        set_config('experimentcourseid', $course->id, 'local_catquizlab');
        $experiment = $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->create_experiment(['name' => 'Study A']);
        $sink = $this->redirectEvents();
        $done = experiment_container::provision((int) $experiment->id);
        $sectionid = (int) $DB->get_field('local_catquizlab_experiment', 'sectionid', ['id' => $experiment->id]);
        $this->assertGreaterThan(0, $sectionid, json_encode($done));
        $events = array_map(static fn($e): string => get_class($e), $sink->get_events());
        $this->assertContains('core\event\course_section_created', $events);
        $this->assertContains('core\event\course_section_updated', $events);
        $section = get_fast_modinfo($course)->get_section_info_by_id($sectionid);
        $this->assertSame(experiment_container::section_name($DB->get_record('local_catquizlab_experiment', [
            'id' => $experiment->id])), $section->name, 'the course cache knows it');
        foreach ($before as $row) {
            $this->assertEquals($row, $DB->get_record('course_sections', ['id' => $row->id]));
        }
        experiment_container::provision((int) $experiment->id);
        $this->assertSame(count($before) + 1, $DB->count_records('course_sections', ['course' => $course->id]), 'made once');
    }

    /**
     * A question category under the top category of its context, also where there was none.
     *
     * @return void
     */
    public function test_the_question_category(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $context = \context_course::instance($course->id);
        $DB->delete_records('question_categories', ['contextid' => $context->id]);
        set_config('experimentcourseid', $course->id, 'local_catquizlab');
        $experiment = $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->create_experiment();
        $id = experiment_container::question_category((int) $experiment->id);
        $category = $DB->get_record('question_categories', ['id' => $id], '*', MUST_EXIST);
        $top = $DB->get_records('question_categories', ['contextid' => $context->id, 'parent' => 0]);
        $this->assertCount(1, $top, 'one top category');
        $this->assertSame(['top', (int) reset($top)->id], [reset($top)->name, (int) $category->parent]);
        $this->assertNotSame('', $category->stamp);
        $this->assertSame($id, experiment_container::question_category((int) $experiment->id));
    }

    /**
     * A hidden experiment course is shown again: column, cache and event together.
     *
     * @return void
     */
    public function test_a_hidden_course(): void {
        global $DB;

        if (!\core_component::get_component_directory('mod_adaptivequiz')) {
            $this->markTestSkipped('Needs mod_adaptivequiz, which this job does not install.');
        }
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['visible' => 0]);
        $other = $this->getDataGenerator()->create_course(['visible' => 0]);
        $category = $this->getDataGenerator()->get_plugin_generator('core_question')
            ->create_question_category(['contextid' => \context_course::instance($course->id)->id]);
        $quiz = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id,
            'questionpool' => [$category->id]]);
        $run = $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->create_run(['testcmid' => $quiz->cmid]);
        $sink = $this->redirectEvents();
        $done = access_readiness::repair((int) $run->id);
        $this->assertContains(access_readiness::COURSE_HIDDEN, $done['fixed']);
        $this->assertSame(1, (int) $DB->get_field('course', 'visible', ['id' => $course->id]));
        $this->assertSame(0, (int) $DB->get_field('course', 'visible', ['id' => $other->id]), 'only this one');
        $updated = array_filter($sink->get_events(), static fn($e): bool => $e instanceof \core\event\course_updated
            && (int) $e->objectid === (int) $course->id);
        $this->assertCount(1, $updated);
    }
}
