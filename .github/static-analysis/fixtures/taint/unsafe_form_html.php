<?php
// Fixture (#190 DoD01), never part of the plugin: a form's submitted value echoed.
// Expected: TaintedHtml
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
require(__DIR__ . '/../../../../config.php');
function fixture_show(\moodleform $form): void {
    $data = $form->get_data();
    echo '<p>' . $data->name . '</p>';
}
