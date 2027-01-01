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

use core_external\external_api;
use core_external\external_description;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

#[\PHPUnit\Framework\Attributes\CoversNothing]
/**
 * Every declared web service: described in full, for the right people only, and exactly those in a service (#205, #204).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class service_contract_test extends \advanced_testcase {
    /**
     * What db/services.php declares.
     *
     * @return mixed[][] [functions, services]
     */
    private static function declared(): array {
        $functions = [];
        $services = [];
        require(__DIR__ . '/../db/services.php');

        return [$functions, $services];
    }

    /**
     * The functions, one case each.
     *
     * @return mixed[][]
     */
    public static function function_names(): array {
        $names = array_keys(self::declared()[0]);

        return array_combine($names, array_map(static fn(string $name): array => [$name], $names));
    }

    /**
     * A value of a parameter's type, for a call that must not get as far as looking at it.
     *
     * @param external_description $description The parameter.
     * @return mixed
     */
    private function some(external_description $description): mixed {
        if ($description instanceof external_value) {
            return in_array($description->type, [PARAM_INT, PARAM_FLOAT, PARAM_BOOL], true) ? 1 : 'a';
        }
        if ($description instanceof external_multiple_structure) {
            return [];
        }
        $out = [];
        foreach ($description->keys ?? [] as $key => $part) {
            if ($part->required === VALUE_REQUIRED) {
                $out[$key] = $this->some($part);
            }
        }

        return $out;
    }

    /**
     * Every part of a description says what it is.
     *
     * @param external_description|null $description The description.
     * @param string $where Where it stands.
     */
    private function assert_described(?external_description $description, string $where): void {
        $this->assertNotNull($description, $where);
        if ($description instanceof external_value) {
            $this->assertNotSame('', trim((string) $description->desc), $where . ' says what it is');
            $this->assertNotSame(PARAM_RAW_TRIMMED, $description->type, $where);
        } else if ($description instanceof external_multiple_structure) {
            $this->assert_described($description->content, $where . '[]');
        } else if ($description instanceof external_single_structure) {
            foreach ($description->keys as $key => $part) {
                $this->assert_described($part, $where . '.' . $key);
            }
        }
    }

    /**
     * Moodle can describe the function: parameters, answer, kind and right are what the class has.
     *
     * @dataProvider function_names
     * @param string $name The function.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('function_names')]
    public function test_it_is_described(string $name): void {
        $this->resetAfterTest();
        $info = external_api::external_function_info($name);
        $this->assert_described($info->parameters_desc, $name . ' parameters');
        $this->assert_described($info->returns_desc, $name . ' answer');
        $this->assertTrue($info->loginrequired, $name . ' is for somebody who is signed in');
        $this->assertContains($info->type, ['read', 'write']);
        $this->assertNotEmpty(get_capability_info($info->capabilities), 'one existing capability');
    }

    /**
     * Without the capability a well-formed call is refused before anything is looked up or written.
     *
     * @dataProvider function_names
     * @param string $name The function.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('function_names')]
    public function test_it_refuses_who_may_not(string $name): void {
        global $DB;
        $this->resetAfterTest();
        set_config('hub_offered', 1, 'local_catquizlab');
        set_config('instancerole', 'hub', 'local_catquizlab');
        $this->setUser($this->getDataGenerator()->create_user());
        $info = external_api::external_function_info($name);
        $rows = static fn(): array => array_map(
            static fn(string $table): int => $DB->count_records($table),
            array_filter($DB->get_tables(false), static fn(string $t): bool => str_starts_with($t, 'local_catquizlab_'))
        );
        $before = $rows();
        $arguments = array_values(external_api::validate_parameters($info->parameters_desc, $this->some($info->parameters_desc)));
        try {
            $info->classname::{$info->methodname}(...$arguments);
            $this->fail($name . ' answered somebody without ' . $info->capabilities);
        } catch (\required_capability_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
        $this->assertSame($before, $rows(), 'nothing was written');
    }

    /**
     * The two services hold the functions of their capability and no other; both are off and for named people only.
     */
    public function test_the_services(): void {
        [$functions, $services] = self::declared();
        $by = [];
        foreach ($functions as $name => $function) {
            $by[$function['capabilities']][] = $name;
        }
        $in = array_column($services, 'functions', 'shortname');
        $this->assertEqualsCanonicalizing($by['local/catquizlab:worker'], $in['local_catquizlab_worker']);
        $this->assertEqualsCanonicalizing($by['local/catquizlab:hubtransfer'], $in['local_catquizlab_hub']);
        $this->assertCount(2, $services);
        foreach ($services as $service) {
            $this->assertSame([1, 0, 0, 0], [$service['restrictedusers'], $service['enabled'], $service['downloadfiles'],
                $service['uploadfiles']]);
        }
        foreach ($by['local/catquizlab:view'] as $name) {
            $this->assertTrue($functions[$name]['ajax'], $name . ' is called by a page');
        }
    }
}
