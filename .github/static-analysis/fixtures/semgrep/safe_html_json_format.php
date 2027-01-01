<?php
// Fixture (#190 AK03, 0.8.0): json_encode() with JSON_HEX_TAG, as an html_writer attribute or escaped with s(), and
// format_text() that cleans.
// Expected: no finding
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
$label = optional_param('label', '', PARAM_TEXT);
echo '<script>var label = ' . json_encode($label, JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>';
echo html_writer::div(format_text($label, FORMAT_HTML), 'box');
echo html_writer::div(format_text($label, FORMAT_HTML, ['context' => context_system::instance()]), 'box');
echo html_writer::tag('div', '', ['data-facts' => json_encode($label)]);
echo html_writer::tag('pre', s(json_encode($label, JSON_PRETTY_PRINT)));
