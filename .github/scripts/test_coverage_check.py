#!/usr/bin/env python3
"""Tests of coverage_check.py (#190 AK05, DoD03): synthetic Clover reports and plugin trees, no PHPUnit.

    python3 .github/scripts/test_coverage_check.py
"""

import json
import os
import shutil
import subprocess
import sys
import tempfile
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)

import coverage_check as cc  # noqa: E402

FILES = {
    'version.php': '<?php // version',
    'lib.php': '<?php // lib',
    'classes/a.php': '<?php // a',
    'classes/local/b.php': '<?php // b',
    'cli/run.php': '<?php // cli',
    'db/access.php': '<?php // access',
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

    def clover(self, counts=None, extra=(), name='coverage.xml'):
        counts = self.counts if counts is None else counts
        parts = ['<?xml version="1.0"?>', '<coverage generated="1"><project timestamp="1">']
        for rel, (statements, covered) in list(counts.items()) + list(extra):
            path = rel if rel.startswith('/') else os.path.join(self.installed, rel)
            parts.append(f'<file name="{path}">')
            for i in range(statements):
                parts.append(f'<line num="{i + 1}" type="stmt" count="{1 if i < covered else 0}"/>')
            parts.append(f'<metrics statements="{statements}" coveredstatements="{covered}"/></file>')
        parts.append('<metrics files="1"/></project></coverage>')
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

    def test_a_file_twice_fails(self):
        code, _ = self.report(self.clover(extra=[('lib.php', (2, 2))]))
        self.assertEqual(code, 1)

    def test_the_productive_files_are_the_scope(self):
        self.assertEqual(cc.productive_files(self.repo), sorted(FILES))


class PublishReady(Base):
    def artifact(self, flag, sha='abc123', statements=10):
        d = os.path.join(self.tmp, 'dl', f'coverage-{flag}')
        os.makedirs(d, exist_ok=True)
        with open(os.path.join(d, 'coverage-summary.json'), 'w') as f:
            json.dump({'commit': sha, 'statements': statements}, f)
        with open(os.path.join(d, 'clover.xml'), 'w') as f:
            f.write('<coverage/>')

    def ready(self, *flags):
        args = ['publish-ready', '--dir', os.path.join(self.tmp, 'dl'), '--sha', 'abc123']
        for flag in flags:
            args += ['--expect', flag]
        return cc.main(args)

    def test_all_expected_reports_of_the_commit(self):
        self.artifact('php')
        self.assertEqual(self.ready('php'), 0)

    def test_an_incomplete_parallel_set_is_not_published(self):
        self.artifact('php')
        self.assertEqual(self.ready('php', 'js'), 1)

    def test_a_report_of_another_commit_is_not_published(self):
        self.artifact('php', sha='def456')
        self.assertEqual(self.ready('php'), 1)

    def test_nothing_expected_is_not_published(self):
        self.artifact('php')
        self.assertEqual(self.ready(), 1)

    def test_an_empty_report_is_not_published(self):
        self.artifact('php', statements=0)
        self.assertEqual(self.ready('php'), 1)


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
