#!/usr/bin/env python3
"""Tests of coverage_check.py (#190 AK05, DoD03): synthetic Clover reports and plugin trees, no PHPUnit.

    python3 .github/scripts/test_coverage_check.py
"""

import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import unittest
import unittest.mock

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)

import yaml  # noqa: E402

import coverage_check as cc  # noqa: E402

FILES = {
    rel: '<?php\n' + f'$x = "{rel}";\n' * 20
    for rel in ('version.php', 'lib.php', 'classes/a.php', 'classes/local/b.php', 'cli/run.php', 'db/access.php')
}
NOT_PRODUCTIVE = {
    'tests/x_test.php': '<?php // test',
    'tests/generator/lib.php': '<?php // generator',
    'lang/en/local_catquizlab.php': '<?php // strings',
    'tools/coverage_gate.php': '<?php // dev tool',
    'worker/x.js': '// js',
}


class Base(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.mkdtemp()
        self.repo = os.path.join(self.tmp, 'repo')
        self.installed = os.path.join(self.tmp, 'moodle', 'public', 'local', 'catquizlab')
        for root in (self.repo, self.installed):
            for rel, text in {**FILES, **NOT_PRODUCTIVE}.items():
                path = os.path.join(root, rel)
                os.makedirs(os.path.dirname(path), exist_ok=True)
                with open(path, 'w') as f:
                    f.write(text)
        self.counts = {rel: (2, 1) for rel in FILES}

    def tearDown(self):
        shutil.rmtree(self.tmp)

    def clover(self, counts=None, extra=(), name='coverage.xml', claims=None, project=None):
        """A report; claims: rel => (lines written, metrics claimed) in place of the honest ones."""
        claims = claims or {}
        counts = self.counts if counts is None else counts
        parts = ['<?xml version="1.0"?>', '<coverage generated="1"><project timestamp="1">']
        for rel, (statements, covered) in list(counts.items()) + list(extra):
            path = rel if rel.startswith('/') else os.path.join(self.installed, rel)
            parts.append(f'<file name="{path}">')
            written, claimed = claims.get(rel, ((statements, covered), (statements, covered)))
            for i in range(written[0]):
                parts.append(f'<line num="{i + 2}" type="stmt" count="{1 if i < written[1] else 0}"/>')
            parts.append(f'<metrics statements="{claimed[0]}" coveredstatements="{claimed[1]}"/></file>')
        every = list(counts.values()) + [c for _, c in extra]
        total = project or (len(every), sum(c[0] for c in every), sum(c[1] for c in every))
        parts.append(f'<metrics files="{total[0]}" statements="{total[1]}" coveredstatements="{total[2]}"/>'
                     '</project></coverage>')
        path = os.path.join(self.tmp, name)
        with open(path, 'w') as f:
            f.write('\n'.join(parts))
        return path

    def report(self, clover):
        out = os.path.join(self.tmp, 'out')
        code = cc.main(['report', '--clover', clover, '--installed', self.installed, '--repo', self.repo,
                        '--sha', 'abc123', '--out', out])
        return code, out


class Report(Base):
    def test_a_complete_report_passes_with_one_aggregate(self):
        self.counts['classes/a.php'] = (10, 9)
        self.counts['cli/run.php'] = (4, 0)
        code, out = self.report(self.clover())
        self.assertEqual(code, 0)
        summary = json.load(open(os.path.join(out, 'coverage-summary.json')))
        # 4 files with 2/1, one with 10/9, one with 4/0: 22 statements, 13 covered — not the mean of percentages.
        self.assertEqual((summary['statements'], summary['covered'], summary['files']), (22, 13, 6))
        self.assertEqual(summary['percent'], round(100 * 13 / 22, 2))
        self.assertEqual(summary['files_without_coverage'], ['cli/run.php'])
        self.assertIsNone(summary['threshold'])
        self.assertEqual(summary['commit'], 'abc123')

    def test_the_published_report_has_repository_paths(self):
        code, out = self.report(self.clover())
        self.assertEqual(code, 0)
        text = open(os.path.join(out, 'clover.xml')).read()
        self.assertIn('name="classes/local/b.php"', text)
        self.assertNotIn(self.installed, text)

    def test_an_untested_file_missing_from_the_report_fails(self):
        del self.counts['cli/run.php']
        code, _ = self.report(self.clover())
        self.assertEqual(code, 1)

    def test_a_test_generator_in_the_report_fails(self):
        code, _ = self.report(self.clover(extra=[('tests/generator/lib.php', (3, 3))]))
        self.assertEqual(code, 1)

    def test_lang_strings_in_the_report_fail(self):
        code, _ = self.report(self.clover(extra=[('lang/en/local_catquizlab.php', (3, 3))]))
        self.assertEqual(code, 1)

    def test_a_moodle_core_file_in_the_report_fails(self):
        code, _ = self.report(self.clover(extra=[('/var/www/moodle/lib/moodlelib.php', (100, 50))]))
        self.assertEqual(code, 1)

    def test_a_file_of_other_code_fails(self):
        with open(os.path.join(self.installed, 'classes/a.php'), 'w') as f:
            f.write('<?php // changed')
        code, _ = self.report(self.clover())
        self.assertEqual(code, 1)

    def test_no_report_fails(self):
        code, _ = self.report(os.path.join(self.tmp, 'none.xml'))
        self.assertEqual(code, 1)

    def test_an_unreadable_report_fails(self):
        path = os.path.join(self.tmp, 'broken.xml')
        with open(path, 'w') as f:
            f.write('<coverage><project>')
        code, _ = self.report(path)
        self.assertEqual(code, 1)

    def test_a_report_without_statements_fails(self):
        code, _ = self.report(self.clover({rel: (0, 0) for rel in FILES}))
        self.assertEqual(code, 1)

    def test_figures_without_measured_lines_fail(self):
        # Every expected file named, not one line in the report, and one file claiming 1 of 1: was 100 % and exit 0.
        counts = {rel: (0, 0) for rel in FILES}
        counts['lib.php'] = (1, 1)
        claims = {rel: ((0, 0), counts[rel]) for rel in FILES}
        self.assertEqual(self.report(self.clover(counts, claims=claims))[0], 1)

    def test_one_measured_file_among_silent_ones_fails(self):
        counts = {rel: (0, 0) for rel in FILES}
        counts['lib.php'] = (1, 1)
        self.assertEqual(self.report(self.clover(counts))[0], 1)

    def test_metrics_other_than_the_lines_fail(self):
        self.assertEqual(self.report(self.clover(claims={'lib.php': ((2, 1), (2, 2))}))[0], 1)

    def test_project_metrics_other_than_the_files_fail(self):
        self.assertEqual(self.report(self.clover(project=(6, 12, 12)))[0], 1)

    def test_a_statement_beyond_the_file_fails(self):
        self.counts['lib.php'] = (99, 99)
        self.assertEqual(self.report(self.clover())[0], 1)

    def test_an_interface_has_no_statement(self):
        for root in (self.repo, self.installed):
            with open(os.path.join(root, 'classes/i.php'), 'w') as f:
                f.write('<?php\n// function named() { in a comment }\ninterface i {\n    public function x(int $a): int;\n}\n')
        self.counts['classes/i.php'] = (0, 0)
        self.assertEqual(self.report(self.clover())[0], 0)

    def test_a_file_twice_fails(self):
        code, _ = self.report(self.clover(extra=[('lib.php', (2, 2))]))
        self.assertEqual(code, 1)

    def test_the_productive_files_are_the_scope(self):
        self.assertEqual(cc.productive_files(self.repo), sorted(FILES))


class Layers(Base):
    def setUp(self):
        super().setUp()
        for root in (self.repo, self.installed):
            for rel, text in {'cli/check.php': '<?php\n' + '$x = 1;\n' * 20,
                              '.gitattributes': '# not delivered\n/tests export-ignore\n/cli/check.php export-ignore\n'}.items():
                with open(os.path.join(root, rel), 'w') as f:
                    f.write(text)
        self.counts = {rel: (10, 9) for rel in FILES}
        self.counts['cli/check.php'] = (10, 0)

    def least(self, least='90'):
        out = os.path.join(self.tmp, 'out')
        code = cc.main(['report', '--clover', self.clover(), '--installed', self.installed, '--repo', self.repo, '--sha',
                        'abc123', '--out', out, '--least', least])
        return code, json.load(open(os.path.join(out, 'coverage-summary.json')))

    def test_every_layer_has_its_ninety(self):
        code, summary = self.least()
        self.assertEqual(code, 0)
        self.assertEqual({k: v['percent'] for k, v in summary['by_layer'].items()},
                         {'root': 90.0, 'classes': 90.0, 'cli': 90.0, 'db': 90.0, 'delivered': 90.0, 'tools': 0.0})
        self.assertEqual((summary['statements'], summary['covered']), (70, 54), 'what is not delivered stays in the report')

    def test_one_layer_below_is_not_made_up_for_by_the_others(self):
        self.counts.update({'classes/a.php': (20, 20), 'classes/local/b.php': (20, 20), 'db/access.php': (10, 8)})
        code, summary = self.least()
        self.assertGreater(summary['by_layer']['delivered']['percent'], 90)
        self.assertEqual(code, 1)

    def test_just_below_is_below(self):
        self.counts['db/access.php'] = (20, 17)
        self.assertEqual(self.least()[0], 1)
        self.assertEqual(self.least('85')[0], 0)

    def test_a_layer_without_a_statement_has_nothing_to_show(self):
        self.counts['db/access.php'] = (0, 0)
        for root in (self.repo, self.installed):
            with open(os.path.join(root, 'db/access.php'), 'w') as f:
                f.write('<?php\ninterface i {}\n')
        self.assertEqual(self.least()[0], 1)

    def test_a_pattern_takes_nothing_out(self):
        for root in (self.repo, self.installed):
            with open(os.path.join(root, '.gitattributes'), 'w') as f:
                f.write('/cli/*.php export-ignore\n/classes/a.php export-ignore\n')
        self.assertEqual(self.least()[1]['by_layer']['cli']['statements'], 20)

    def test_what_is_sent_is_what_is_delivered(self):
        self.least()
        text = open(os.path.join(self.tmp, 'out', 'clover-delivered.xml')).read()
        self.assertNotIn('cli/check.php', text)
        self.assertIn('<metrics files="6" statements="60" coveredstatements="54"', text)


class PublishReady(Base):
    def artifact(self, flag, sha='abc123', run='77'):
        """What the coverage cell keeps, made by the check itself."""
        d = os.path.join(self.tmp, 'dl', f'coverage-{flag}')
        with unittest.mock.patch.dict(os.environ, {'GITHUB_RUN_ID': run}):
            self.assertEqual(cc.main(['report', '--clover', self.clover(), '--installed', self.installed, '--repo',
                                      self.repo, '--sha', sha, '--out', d]), 0)
        return d

    def ready(self, *flags, run='77'):
        args = ['publish-ready', '--dir', os.path.join(self.tmp, 'dl'), '--sha', 'abc123', '--repo', self.repo,
                '--run', run]
        for flag in flags:
            args += ['--expect', flag]
        return cc.main(args)

    def change(self, directory, **values):
        path = os.path.join(directory, 'coverage-summary.json')
        summary = json.load(open(path))
        summary.update(values)
        with open(path, 'w') as f:
            json.dump(summary, f)

    def test_all_expected_reports_of_the_commit(self):
        self.artifact('php')
        self.assertEqual(self.ready('php'), 0)

    def test_a_report_without_its_directory_is_not_found(self):
        # As download-artifact lays out one artifact fetched by a pattern: the files themselves, in the path (#190).
        flat = self.artifact('php')
        for name in os.listdir(flat):
            os.rename(os.path.join(flat, name), os.path.join(os.path.dirname(flat), name))
        self.assertEqual(self.ready('php'), 1)

    def test_the_workflow_puts_each_report_where_it_is_looked_for(self):
        with open(os.path.join(HERE, '..', 'workflows', 'coverage-publish.yml'), encoding='utf-8') as f:
            steps = yaml.safe_load(f)['jobs']['coveralls']['steps']
        run = ' '.join(step.get('run', '') for step in steps)
        expected = re.findall(r'--expect (\S+)', run)
        self.assertEqual(expected, ['php'])
        self.assertIn('--dir reports ', run)
        fetched = [step['with'] for step in steps if 'download-artifact' in step.get('uses', '')]
        self.assertEqual([(w.get('name'), w.get('path'), w.get('pattern')) for w in fetched],
                         [(f'coverage-{flag}', f'reports/coverage-{flag}', None) for flag in expected])
        sent = [step['with']['file'] for step in steps if 'file' in step.get('with', {})]
        self.assertEqual(sent, [f'reports/coverage-{flag}/clover-delivered.xml' for flag in expected])

    def test_an_incomplete_parallel_set_is_not_published(self):
        self.artifact('php')
        self.assertEqual(self.ready('php', 'js'), 1)

    def test_a_report_of_another_commit_or_run_is_not_published(self):
        self.artifact('php', sha='def456')
        self.assertEqual(self.ready('php'), 1)
        self.artifact('php')
        self.assertEqual(self.ready('php', run='78'), 1)

    def test_nothing_expected_is_not_published(self):
        self.artifact('php')
        self.assertEqual(self.ready(), 1)

    def test_a_report_that_is_no_xml_is_not_published(self):
        # The summary of this commit beside a file that is no report: was exit 0. Also with the hash made to fit.
        d = self.artifact('php')
        with open(os.path.join(d, 'clover.xml'), 'w') as f:
            f.write('not xml')
        self.assertEqual(self.ready('php'), 1)
        self.change(d, clover_sha256=cc.digest(os.path.join(d, 'clover.xml')))
        self.assertEqual(self.ready('php'), 1)

    def test_a_delivered_part_made_better_is_not_published(self):
        d = self.artifact('php')
        path = os.path.join(d, 'clover-delivered.xml')
        text = open(path).read()
        with open(path, 'w') as f:
            f.write(text.replace('count="0"', 'count="1"'))
        self.assertEqual(self.ready('php'), 1)
        self.change(d, delivered_sha256=cc.digest(path))
        self.assertEqual(self.ready('php'), 1)
        os.remove(path)
        self.assertEqual(self.ready('php'), 1)

    def test_too_little_is_not_published(self):
        self.artifact('php')
        args = ['publish-ready', '--dir', os.path.join(self.tmp, 'dl'), '--sha', 'abc123', '--repo', self.repo, '--run', '77',
                '--expect', 'php', '--least']
        self.assertEqual(cc.main(args + ['50']), 0)
        self.assertEqual(cc.main(args + ['51']), 1)

    def test_a_summary_of_other_figures_is_not_published(self):
        d = self.artifact('php')
        self.change(d, statements=123)
        self.assertEqual(self.ready('php'), 1)

    def test_a_report_of_other_files_is_not_published(self):
        self.artifact('php')
        with open(os.path.join(self.repo, 'classes/new.php'), 'w') as f:
            f.write('<?php\n$x = 1;\n')
        self.assertEqual(self.ready('php'), 1)

    def made_to_fit(self, directory, old, new):
        """The report changed, and everything derived from it made to agree again: hashes, sums, the delivered part."""
        path = os.path.join(directory, 'clover.xml')
        text = open(path).read()
        self.assertIn(old, text)
        with open(path, 'w') as f:
            f.write(text.replace(old, new, 1))
        sent = os.path.join(directory, 'clover-delivered.xml')
        cc.write_delivered(path, sent, cc.development_files(self.repo))
        self.change(directory, clover_sha256=cc.digest(path), delivered_sha256=cc.digest(sent))

    def test_a_line_the_source_does_not_have_is_not_published(self):
        # Audit of 2026122900: line 29 of index.php made 1000000, every sum and hash agreeing, was published.
        d = self.artifact('php')
        self.assertEqual(self.ready('php'), 0)
        self.made_to_fit(d, '<line num="3" type="stmt"', '<line num="1000000" type="stmt"')
        self.assertEqual(self.ready('php'), 1)

    def test_a_line_that_is_no_statement_is_not_published(self):
        self.commented()
        d = self.artifact('php')
        self.assertEqual(self.ready('php'), 0)
        # Line 5 of the file is a comment between two statements.
        self.made_to_fit(d, '<line num="3" type="stmt"', '<line num="5" type="stmt"')
        self.assertEqual(self.ready('php'), 1)

    def test_a_statement_left_out_is_not_published(self):
        self.commented()
        d = self.artifact('php')
        path = os.path.join(d, 'clover.xml')
        self.made_to_fit(d, '<line num="3" type="stmt" count="0" />', '')
        text = open(path).read()
        first = text.index('<metrics ')
        text = text[:first] + text[first:].replace('statements="2"', 'statements="1"', 1)
        text = text.replace('statements="12"', 'statements="11"')
        with open(path, 'w') as f:
            f.write(text)
        self.made_to_fit(d, '', '')
        self.change(d, statements=11)
        # The figures agree with each other. The source has a return on line 3 that nobody counted.
        with self.assertRaisesRegex(cc.CoverageError, 'classes/a.php: 1 statements of the source are not counted'):
            cc.publish_ready(os.path.join(self.tmp, 'dl'), 'abc123', ['php'], self.repo, '77')
        self.assertEqual(self.ready('php'), 1)

    def commented(self):
        """classes/a.php, first in the report: a function whose second statement is a return, then a comment."""
        for root in (self.repo, self.installed):
            with open(os.path.join(root, 'classes/a.php'), 'w') as f:
                f.write("<?php\n$a = function () {\n    return 'a; // {';\n};\n// return 1;\n$b = <<<X\nreturn 2;\nX;\n")
        self.counts = {'classes/a.php': (2, 1), **{rel: (2, 1) for rel in FILES if rel != 'classes/a.php'}}


class Source(unittest.TestCase):
    """What the check reads from a source before it believes a line of a report."""

    def test_comments_and_texts_are_told_from_code(self):
        source = ('<?php\n/* return 1; */ $a = 1; // return 2;\n# return 3;\n#[Attribute]\n$b = "return 4; // no";\n'
                  "$c = 'it\\'s';\n$d = <<<'EOT'\n  return 5;\n  EOT;\n?>\n<p>text</p>\n<?php\nreturn $a;\n")
        lines = cc.code_of(source)
        self.assertEqual(len(lines), source.count('\n') + 1)
        self.assertNotIn('return', ''.join(lines[:12]))
        self.assertEqual(lines[2].strip(), '')
        self.assertEqual(lines[3], '#[Attribute]')
        self.assertEqual(lines[12], 'return $a;')

    def test_a_comment_inside_an_expression_may_be_counted(self):
        # PHPUnit does so. Between two statements nobody does.
        with tempfile.NamedTemporaryFile('w', suffix='.php') as f:
            f.write('<?php\n$a = 1\n    // More.\n    + 2;\n// Next.\n$b = 1;\n')
            f.flush()
            self.assertEqual(cc.check_lines('a.php', f.name, {2, 3, 4, 6}), '')
            self.assertIn('line 5, which holds no code', cc.check_lines('a.php', f.name, {2, 5, 6}))
            self.assertIn('line 7 of 6', cc.check_lines('a.php', f.name, {2, 7}))


class CommandLine(Base):
    def test_the_exit_code_reaches_the_shell(self):
        script = os.path.join(HERE, 'coverage_check.py')
        bad = subprocess.run([sys.executable, script, 'report', '--clover', os.path.join(self.tmp, 'none.xml'),
                              '--installed', self.installed, '--repo', self.repo, '--sha', 'x', '--out',
                              os.path.join(self.tmp, 'o')], capture_output=True, text=True)
        self.assertEqual(bad.returncode, 1)
        self.assertIn('no Clover report', bad.stderr)
        good = subprocess.run([sys.executable, script, 'report', '--clover', self.clover(), '--installed',
                               self.installed, '--repo', self.repo, '--sha', 'x', '--out',
                               os.path.join(self.tmp, 'o')], capture_output=True, text=True)
        self.assertEqual(good.returncode, 0, good.stderr)


if __name__ == '__main__':
    unittest.main(verbosity=2)
