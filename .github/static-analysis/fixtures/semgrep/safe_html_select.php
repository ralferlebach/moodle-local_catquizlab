<?php
// Fixture (#223): the plugin's own select box escapes every label.
// Expected: no finding
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
$names = $DB->get_records_menu('local_catquizlab_experiment', null, 'name', 'id, name');
echo \local_catquizlab\output\menu::select($names, 'experimentid');
