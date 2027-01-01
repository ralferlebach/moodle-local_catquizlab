<?php
// Fixture (#190 DoD01), never part of the plugin: a web service parameter concatenated into SQL.
// Expected: TaintedSql
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
require(__DIR__ . '/../../../../config.php');
class fixture_external extends \core_external\external_api {
    public static function execute(string $name): array {
        global $DB;
        $params = self::validate_parameters(new \core_external\external_function_parameters([
            'name' => new \core_external\external_value(PARAM_RAW, 'name')]), ['name' => $name]);
        return $DB->get_records_sql("SELECT id FROM {user} WHERE username = '" . $params['name'] . "'");
    }
}
