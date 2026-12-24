#!/usr/bin/env python3
"""D1, variant labbase: the lab as it answered before #183 AK01, everything else as dispatched (#183 DoD03 before/after).

The lab's optimisation measured by D1 is #183 AK01: the oracle resolves the question it answers by one bounded read
of the usage's slot (question_attempts by questionusageid + slot, classes/local/oracle_binding.php) instead of loading
the whole question usage per answer (question_engine::load_questions_usage_by_activity, oracle_answer.php until 0.7.88,
13bc85f0). This script turns the checked-out plugin's bounded read back into that whole-usage load and nothing else:
the same commit, engine set, worker, contract, checks and telemetry — the pair labbase/release then differs by the
lookup alone. (An old lab commit as baseline would differ in much more: the worker's contract with workerid and
executionid, which 0.7.88's oracle refuses, the ownership checks of #183 AK02, the measuring tools themselves.)

It refuses, and the job ends red, when the code to replace is not there exactly once (a later change of the binding
would otherwise make the "baseline" silently the release); it writes the diff and both SHA-256 to the evidence.

    d1-lab-baseline.py PLUGIN_DIR EVIDENCE_DIR
    d1-lab-baseline.py --self-test
"""
import difflib
import hashlib
import os
import sys
import tempfile

TARGET = 'classes/local/oracle_binding.php'
BOUNDED = ("        $questionid = $DB->get_field('question_attempts', 'questionid', "
           "['questionusageid' => $qubaid, 'slot' => $slot]);\n")
WHOLE = (
    "        // D1 labbase (d1-lab-baseline.py): the whole usage loaded for one question id, as the oracle did until\n"
    "        // 0.7.88 (#183 AK01 before) - a measuring variant, never a release.\n"
    "        global $CFG;\n"
    "        require_once($CFG->dirroot . '/question/engine/lib.php');\n"
    "        try {\n"
    "            $questionid = (int) \\question_engine::load_questions_usage_by_activity($qubaid)->get_question($slot)->id;\n"
    "        } catch (\\Throwable $e) {\n"
    "            $questionid = false;\n"
    "        }\n"
)


def patch(plugin, evidence):
    path = os.path.join(plugin, TARGET)
    with open(path, encoding='utf-8') as f:
        before = f.read()
    count = before.count(BOUNDED)
    if count != 1:
        raise SystemExit(f'd1-lab-baseline: the bounded lookup is in {TARGET} {count} time(s), not once - no baseline')
    after = before.replace(BOUNDED, WHOLE)
    with open(path, 'w', encoding='utf-8') as f:
        f.write(after)
    os.makedirs(evidence, exist_ok=True)
    diff = ''.join(difflib.unified_diff(before.splitlines(True), after.splitlines(True), 'release/' + TARGET,
                                        'labbase/' + TARGET))
    with open(os.path.join(evidence, 'labbase.diff'), 'w', encoding='utf-8') as f:
        f.write(diff)
    with open(os.path.join(evidence, 'labbase.txt'), 'w', encoding='utf-8') as f:
        f.write(f"{TARGET}\nrelease  sha256 {hashlib.sha256(before.encode()).hexdigest()}\n"
                f"labbase  sha256 {hashlib.sha256(after.encode()).hexdigest()}\n")
    print(f'labbase: {TARGET} - the bounded slot read replaced by the whole-usage load (diff in {evidence})')


def self_test():
    cases = failed = 0

    def check(label, ok):
        nonlocal cases, failed
        cases += 1
        failed += 0 if ok else 1
        print(('ok   ' if ok else 'FAIL ') + label)

    with tempfile.TemporaryDirectory() as tmp:
        plugin = os.path.join(tmp, 'p')
        os.makedirs(os.path.join(plugin, 'classes', 'local'))
        here = os.path.dirname(os.path.abspath(__file__))
        real = os.path.join(os.environ.get('D1_PLUGIN_DIR') or os.path.join(here, '..', '..'), TARGET)
        src = open(real, encoding='utf-8').read() if os.path.isfile(real) else '<?php\n' + BOUNDED
        with open(os.path.join(plugin, TARGET), 'w', encoding='utf-8') as f:
            f.write(src)
        patch(plugin, os.path.join(tmp, 'ev'))
        got = open(os.path.join(plugin, TARGET), encoding='utf-8').read()
        check('the bounded read is gone, the whole-usage load is in', BOUNDED not in got and WHOLE in got)
        check('the diff is written', os.path.getsize(os.path.join(tmp, 'ev', 'labbase.diff')) > 0)
        if os.path.isfile(real):
            import subprocess
            lint = subprocess.run(['php', '-l', os.path.join(plugin, TARGET)], capture_output=True, text=True)
            check('the patched plugin file is valid PHP', lint.returncode == 0)
        try:
            patch(plugin, os.path.join(tmp, 'ev2'))
            check('a second patch is refused', False)
        except SystemExit:
            check('a second patch is refused (nothing to replace)', True)
        with open(os.path.join(plugin, TARGET), 'w', encoding='utf-8') as f:
            f.write(src.replace(BOUNDED, BOUNDED + BOUNDED) if BOUNDED in src else BOUNDED * 2)
        try:
            patch(plugin, os.path.join(tmp, 'ev3'))
            check('twice in the file is refused', False)
        except SystemExit:
            check('twice in the file is refused', True)
    print(f'{cases - failed} of {cases} cases as expected.')
    return 0 if failed == 0 else 1


if __name__ == '__main__':
    if sys.argv[1:2] == ['--self-test']:
        sys.exit(self_test())
    if len(sys.argv) != 3:
        print(__doc__)
        sys.exit(2)
    patch(sys.argv[1], sys.argv[2])
