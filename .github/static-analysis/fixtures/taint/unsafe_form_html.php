<?php
// Fixture (#190 DoD01), never part of the plugin: a form's submitted value echoed.
// Expected: TaintedHtml
require(__DIR__ . '/../../../../config.php');
function fixture_show(\moodleform $form): void {
    $data = $form->get_data();
    echo '<p>' . $data->name . '</p>';
}
