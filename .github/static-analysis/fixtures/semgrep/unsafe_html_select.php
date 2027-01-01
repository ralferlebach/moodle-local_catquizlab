<?php
// Fixture (#223): a label of a select box is put out as it is.
// Expected: moodle-select-unescaped-labels
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
$names = $DB->get_records_menu('local_catquizlab_experiment', null, 'name', 'id, name');
echo html_writer::select($names, 'experimentid');
