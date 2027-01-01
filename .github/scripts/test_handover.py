#!/usr/bin/env python3
"""Tests of handover.py (#210 DoD02): a small repository of their own, every kind of deviation once.

    python3 .github/scripts/test_handover.py
"""

import contextlib
import io
import os
import shutil
import subprocess
import sys
import tempfile
import unittest
import zipfile

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)

import handover  # noqa: E402

FILES = {
    'version.php': "<?php\n$plugin->version = 2026123100;\n",
    'lib.php': '<?php\n',
    'classes/a.php': '<?php // Ä.\n',
    'docs/with space.md': 'text\n',
    'tools/run.sh': '#!/bin/sh\n',
}


class Handover(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.mkdtemp()
        self.root = os.path.join(self.tmp, 'repo')
        os.makedirs(self.root)
        self.git('init', '-q', '-b', 'main')
        for name, text in FILES.items():
            self.put(name, text)
        self.put('classes/old.php', '<?php\n')
        self.base = self.commit('base')
        # The round: a file less, a mode more, a text changed.
        os.remove(os.path.join(self.root, 'classes/old.php'))
        os.chmod(os.path.join(self.root, 'tools/run.sh'), 0o755)
        self.put('lib.php', '<?php // New.\n')
        self.commit('round')
        self.assertEqual(self.run_it('write', '--base=' + self.base)[0], 0)
        self.head = self.commit('freeze')

    def tearDown(self):
        shutil.rmtree(self.tmp)

    def git(self, *args):
        env = {**os.environ, 'GIT_CONFIG_GLOBAL': '/dev/null', 'GIT_CONFIG_SYSTEM': '/dev/null'}
        return subprocess.run(['git', '-C', self.root, '-c', 'user.name=t', '-c', 'user.email=t@example.invalid', '-c',
                               'commit.gpgsign=false', *args], check=True, capture_output=True, text=True, env=env).stdout.strip()

    def put(self, name, text):
        path = os.path.join(self.root, name)
        os.makedirs(os.path.dirname(path), exist_ok=True)
        with open(path, 'w', encoding='utf-8') as f:
            f.write(text)

    def commit(self, text):
        self.git('add', '-A')
        self.git('commit', '-q', '-m', text)
        return self.git('rev-parse', 'HEAD')

    def run_it(self, *args):
        out = io.StringIO()
        with contextlib.redirect_stdout(out), contextlib.redirect_stderr(out):
            code = handover.main(list(args), root=self.root)
        return code, out.getvalue()

    def refused(self, *lines, args=('check',)):
        code, text = self.run_it(*args)
        self.assertEqual(code, 1, text)
        for line in lines:
            self.assertIn(line, text)
        return text

    def test_the_same_tree_passes(self):
        code, text = self.run_it('check', '--sha=' + self.head, '--history')
        self.assertEqual(code, 0, text)
        self.assertIn('PASS', text)

    def test_a_merge_of_the_same_tree_passes(self):
        self.git('checkout', '-q', '-b', 'side', self.base)
        self.git('merge', '-q', '--no-ff', '-m', 'merge', self.head)
        self.assertNotEqual(self.git('rev-parse', 'HEAD'), self.head)
        self.assertEqual(self.run_it('check', '--history')[0], 0)

    def test_a_file_that_was_not_deleted_fails(self):
        # The ZIP copied over the old checkout: what the round deleted is still there.
        self.put('classes/old.php', '<?php\n')
        self.commit('push')
        text = self.refused('additional: classes/old.php (deleted in this delivery)')
        self.assertIn('git rm -- classes/old.php', text)

    def test_any_other_additional_file_fails(self):
        self.put('docs/more text.md', 'x')
        self.commit('push')
        self.assertIn("git rm -- 'docs/more text.md'", self.refused('additional: docs/more text.md'))

    def test_a_missing_file_fails(self):
        os.remove(os.path.join(self.root, 'classes/a.php'))
        self.commit('push')
        self.refused('missing: classes/a.php')

    def test_a_changed_file_fails(self):
        self.put('classes/a.php', '<?php // Ä. \n')
        self.commit('push')
        self.refused('changed: classes/a.php')

    def test_a_lost_mode_fails(self):
        os.chmod(os.path.join(self.root, 'tools/run.sh'), 0o644)
        self.commit('push')
        text = self.refused('mode: tools/run.sh is 100644, checked as 100755')
        self.assertIn('git update-index --chmod=+x -- tools/run.sh', text)
        # The command is the right one.
        self.git('update-index', '--chmod=+x', '--', 'tools/run.sh')
        self.git('commit', '-q', '-m', 'mode')
        self.assertEqual(self.run_it('check')[0], 0)

    def test_a_mode_too_many_fails(self):
        os.chmod(os.path.join(self.root, 'lib.php'), 0o755)
        self.commit('push')
        self.assertIn('--chmod=-x -- lib.php', self.refused('mode: lib.php is 100755, checked as 100644'))

    def test_another_commit_fails(self):
        self.refused('was asked for', args=('check', '--sha=' + self.base))
        self.refused('was asked for', args=('check', '--sha='))

    def test_a_tree_without_its_base_fails(self):
        self.git('checkout', '-q', '--orphan', 'alone')
        self.commit('alone')
        self.assertEqual(self.run_it('check')[0], 0)
        self.refused('base: ' + self.base, args=('check', '--history'))

    def test_a_version_raised_without_a_new_check_fails(self):
        self.put('version.php', "<?php\n$plugin->version = 2026123101;\n")
        self.commit('push')
        self.refused('version: 2026123101, checked as 2026123100', 'changed: version.php')

    def test_no_manifest_or_a_changed_one_never_passes(self):
        path = os.path.join(self.root, handover.NAME)
        with open(path, encoding='utf-8') as f:
            text = f.read()
        for changed in (text.replace('"100755"', '"100644"'), text[:-20], '{}', text.replace('"format": 1', '"format": 2')):
            self.assertNotEqual(changed, text)
            with open(path, 'w', encoding='utf-8') as f:
                f.write(changed)
            self.commit('push')
            self.assertEqual(self.run_it('check')[0], 2)
        os.remove(path)
        self.commit('push')
        self.assertEqual(self.run_it('check')[0], 2)

    def test_the_export_is_held_to_the_same_list(self):
        export = os.path.join(self.tmp, 'export.zip')
        self.git('archive', '--format=zip', '--prefix=catquizlab/', '-o', export, 'HEAD')
        self.assertEqual(self.run_it('check', '--zip=' + export)[0], 0)
        self.assertEqual(self.run_it('check', '--dir=' + self.root)[0], 0)
        short = os.path.join(self.tmp, 'short.zip')
        with zipfile.ZipFile(export) as old, zipfile.ZipFile(short, 'w') as new:
            for entry in old.infolist():
                if entry.filename.endswith('run.sh'):
                    entry.external_attr = 0o100644 << 16
                if not entry.filename.endswith('lib.php'):
                    new.writestr(entry, old.read(entry))
        self.refused('missing: lib.php', 'mode: tools/run.sh', args=('check', '--zip=' + short))
        with open(short, 'w') as f:
            f.write('no zip')
        self.assertEqual(self.run_it('check', '--zip=' + short)[0], 2)

    def test_the_steps_put_a_copied_checkout_right(self):
        # What the operator does: the export over a checkout of the base, then the commands.
        export = os.path.join(self.tmp, 'export.zip')
        self.git('archive', '--format=zip', '-o', export, 'HEAD')
        self.git('checkout', '-q', '-b', 'push', self.base)
        with zipfile.ZipFile(export) as packed:
            packed.extractall(self.root)
        self.git('add', '-A')
        self.git('update-index', '--chmod=-x', '--', 'tools/run.sh')
        self.git('commit', '-q', '-m', 'copied')
        self.refused('additional: classes/old.php', 'mode: tools/run.sh')
        code, text = self.run_it('steps')
        self.assertEqual(code, 0)
        subprocess.run(['sh', '-e', '-c', text], cwd=self.root, check=True, capture_output=True)
        self.git('commit', '-q', '-m', 'right')
        self.assertEqual(self.run_it('check', '--history')[0], 0)

    def test_the_base_is_a_full_id(self):
        self.assertEqual(self.run_it('write', '--base=' + self.base[:8])[0], 2)
        self.assertEqual(self.run_it('write', '--base=' + 'f' * 40)[0], 2)


class CommandLine(unittest.TestCase):
    def test_the_exit_code_reaches_the_shell(self):
        with tempfile.TemporaryDirectory() as empty:
            done = subprocess.run([sys.executable, os.path.join(HERE, 'handover.py'), 'check', '--dir=' + empty],
                                  capture_output=True, text=True)
        self.assertEqual(done.returncode, 2)
        self.assertIn('handover: FAIL', done.stderr)


if __name__ == '__main__':
    unittest.main(verbosity=2)
