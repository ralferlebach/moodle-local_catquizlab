#!/usr/bin/env python3
"""D1: each cell's two legs side by side (#183 DoD03 before/after, #177 AK01/DoD02).

    d1_compare.py DIR "CELLS" --expect N --design FILE [--run ID --commit SHA]
                  [--references FILE --reference-root REFDIR]
                                     DIR: the downloaded artefacts (d1-<db>-<variant>-<answers>/d1/ of the step jobs,
                                     d1-<db>-<variant>-2500-w<W>-seg<N>/d1/ of the segmented cells); CELLS: the plan's
                                     cells, N their number; --design: the plan's design (d1_cells.py plan: nominal
                                     and effective answers per cell); FILE: the plan's references (d1_cells.py),
                                     REFDIR: their artefacts, fetched from their own run; --run/--commit: the
                                     workflow run and commit every leg measured now must name (the dispatch's own)
    d1_compare.py --self-test

A leg the plan pairs with an accepted leg of an earlier run (d1_cells.py reference, re-audit 2026121703 section 5.1)
is compared with that leg as a historical reference: fetched from its run, and checked here, independently of the plan
— its manifest (run, commit, release engine set, Moodle branch, database), the engine pins and the design of this
checkout, its step's telemetry and matrix row (PASS), the request count of the raw CSV against the step's report and
row, and the SHA-256 of every file, printed. A reference that is missing, altered or incompatible is a gap. The pages of
a sitting's collection changed after the reference's commit: they are shown apart, as a before/after of the commits,
never as the lab's optimisation.

A cell is DB:VARIANT:ANSWERS:WORKERS; its pair is labbase against release (the lab's optimisation alone) or engprev
against release (the engine's change alone). Per pair and page: n, p50, p95, p99, max of the request time of A and B and
the ratio B/A of the medians with a 95 % bootstrap interval (from the raw requests); the database's time per request
(p50/p95) and the reads per request by page; PHP peak and queries per request; the throughput — oracle answers per
minute of the step, the persisted answers (answered after minus before in a segment) where the segment says them; and
the statement statistics of the step (calls, rows, time, the bytes as the server counts them).

No cause is named here. Exit 1 when a planned cell has no data, or a leg has no pair: never left out, never a PASS.

What a leg must prove before it is compared (re-audit 2026122200 3.2; the two probes there passed with an empty plan
and with legs of one answer each):
- the plan: not empty, as many cells as expected, each in the plan's design with its effective answers;
- the manifest of every part (manifest.json beside d1/): one run and one commit for all parts of a leg, the engine set
  of the variant with the pins of this checkout, Moodle 4.5, the leg's database, the lab variant (labbase.diff for
  labbase only); and the same commit, Moodle, pins and database on both sides of a pair measured now;
- per part: exactly one matrix row, a PASS, whose request count is the raw CSV's and the report's; every request with
  a valid duration; samples present and readable; the oracle answers at least the answers persisted;
- a job's step (classic-wW): its smoke summary a pass with W sittings collected, none failed, W valid, and exactly
  W x effective oracle answers;
- a chain of segments: segment 1 to N without a gap, one run, one experiment, the same W sittings with the same
  engine attempts in every segment, each segment starting where the one before ended (per sitting and in total), no
  count going back, segment 1 from zero with its design.json (nominal, effective, pool); the segment that ends it
  done with W sittings collected at exactly the effective answers each (W x effective in total), its check.json
  without a problem for the effective count, its lifecycle.ndjson complete with every sitting collected; nothing
  played after it, and four segments at most.
"""
import csv
import hashlib
import json
import math
import os
import random
import re
import shutil
import statistics
import sys
import tempfile

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import d1_cells  # noqa: E402  the design and the release pins of this checkout
import d1_telemetry_check  # noqa: E402  the same telemetry a step of this run must have

PAIRS = {'labbase': 'release', 'engprev': 'release'}


def pct(values, p):
    if not values:
        return None
    v = sorted(values)
    k = (len(v) - 1) * p / 100.0
    lo = int(k)
    hi = min(lo + 1, len(v) - 1)
    return v[lo] + (v[hi] - v[lo]) * (k - lo)


def boot_ratio(a, b, rounds=1000, seed=177):
    """95 % bootstrap interval of median(b)/median(a); None when a side has fewer than 20 values."""
    if len(a) < 20 or len(b) < 20:
        return None
    rnd = random.Random(seed)
    ratios = []
    for _ in range(rounds):
        ma = statistics.median(rnd.choices(a, k=len(a)))
        mb = statistics.median(rnd.choices(b, k=len(b)))
        if ma > 0:
            ratios.append(mb / ma)
    ratios.sort()
    if not ratios:
        return None
    return ratios[int(0.025 * len(ratios))], ratios[int(0.975 * len(ratios)) - 1]


# The kinds of gap, each said apart (re-audit 2026121800 5.2): a comparison with any of them is not a PASS.
FAILED, SAMPLES, NONTERMINAL, INCOMPLETE, MISSING, REFERENCE = ('FAILED', 'MISSING SAMPLES', 'NOT TERMINAL',
                                                                'INCOMPLETE', 'MISSING', 'REFERENCE')
# Re-audit 2026122200 3.2: the plan itself, and the manifests of the parts and of the two sides.
PLAN, DESIGN, MANIFEST = 'PLAN', 'DESIGN', 'MANIFEST'


def step_dirs(root, db, variant, answers, workers):
    """(directory, step name) holding the cell's data: the step of a job, or every segment of a chain."""
    out = []
    if not root:
        return out
    job = os.path.join(root, f'd1-{db}-{variant}-{answers}', 'd1')
    if os.path.isfile(os.path.join(job, f'classic-w{workers}-requests.csv')):
        out.append((job, f'classic-w{workers}'))
    prefix = f'd1-{db}-{variant}-{answers}-w{workers}-seg'
    numbers = sorted(int(n[len(prefix):]) for n in os.listdir(root) if n.startswith(prefix)
                     and n[len(prefix):].isdigit()) if os.path.isdir(root) else []
    for seg in numbers:
        d = os.path.join(root, f'{prefix}{seg}', 'd1')
        if os.path.isfile(os.path.join(d, f'seg{seg}-requests.csv')):
            out.append((d, f'seg{seg}'))
    return out


def rows_of(d, step):
    """The matrix rows of a step and the unreadable lines of its matrix.jsonl (None: no matrix.jsonl)."""
    rows, bad = [], 0
    try:
        with open(os.path.join(d, 'matrix.jsonl'), encoding='utf-8') as f:
            for line in f:
                if not line.strip():
                    continue
                try:
                    row = json.loads(line)
                except ValueError:
                    bad += 1
                    continue
                if row.get('step') == step:
                    rows.append(row)
    except OSError:
        return None, 0
    return rows, bad



STATUS_COLLECTED, STATUS_VALIDATED, STATUS_CANCELLED = 20, 30, 45
SEGMENTS = 4


def read_json(path):
    """The JSON of a file, or None when it is missing or unreadable."""
    try:
        with open(path, encoding='utf-8') as f:
            return json.load(f)
    except (OSError, ValueError):
        return None


def number(v):
    """A finite, non-negative number of a measurement, or None (empty, text, nan, inf, negative)."""
    if isinstance(v, bool):
        return None
    try:
        v = float(v)
    except (TypeError, ValueError):
        return None
    return v if math.isfinite(v) and v >= 0 else None


# What every request and every sample carries (request_log, load_sampler.php): one without is no measurement of it.
REQUEST_FIELDS = ('unixms', 'peakmb', 'queries', 'dbms', 'dbreads', 'dbwrites')
SAMPLE_FIELDS = ('time', 'webprocs', 'webrssmb', 'workerslive', 'dbconnections', 'load1', 'memavailablemb')
# The engine's components as the manifest lists them, by the pin that names each (engine-pins.env).
COMPONENTS = {'CATQUIZ': 'local_catquiz', 'ADAPTIVEQUIZ': 'mod_adaptivequiz', 'CATMODEL': 'adaptivequizcatmodel_catquiz',
              'TABLE': 'local_wunderbyte_table'}


def component_of(pin):
    """The component a pin (LEGACY_CATQUIZ_SHA, WUNDERBYTE_TABLE_SHA) belongs to."""
    return COMPONENTS[pin[:-len('_SHA')].split('_', 1)[1]]


def terminal(v, effective):
    """Whether a sitting of a segment summary ended as it must: collected, played, its attempt complete at the count."""
    return (isinstance(v, dict) and v.get('status') in (STATUS_COLLECTED, STATUS_VALIDATED)
            and v.get('answered') == effective and v.get('hoststate') == 'complete'
            and number(v.get('engineattemptid')) not in (None, 0) and number(v.get('tries')) not in (None, 0))


def segment_agrees(d, step, row, workers, effective, where):
    """The matrix row of a segment and its summary say the same, in both directions (re-audit 2026122201 4.1).

    The probe there: matrix row done, summary not done, every sitting cancelled with its attempt in progress, no
    check.json, no lifecycle - a PASS, because the end was only proven where the summary itself said done. The end is
    now a claim of either file, and each must carry it: row, summary, the sittings' states and their number.
    """
    summary = read_json(os.path.join(d, f'segment-{step[3:]}.json'))
    if not isinstance(summary, dict):
        return []
    problems = []
    for name, value in (('matrix row', row.get('done')), ('segment summary', summary.get('done'))):
        if not isinstance(value, bool):
            problems.append(f'{NONTERMINAL}: {where}: the {name} says done={value!r}, neither true nor false')
    if row.get('done') != summary.get('done'):
        problems.append(f"{NONTERMINAL}: {where}: the matrix row says done={row.get('done')!r}, the segment summary "
                        f"done={summary.get('done')!r}: they contradict each other")
    if summary.get('problems') != []:
        problems.append(f"{FAILED}: {where}: the segment summary names problems {summary.get('problems')!r}")
    pair = (row.get('answered_before'), row.get('answered_after'))
    if pair != (summary.get('answeredbefore'), summary.get('answeredafter')):
        problems.append(f"{INCOMPLETE}: {where}: the matrix row counts {pair[0]} -> {pair[1]} answers, the segment "
                        f"summary {summary.get('answeredbefore')} -> {summary.get('answeredafter')}")
    if row.get('workers') != workers or row.get('persons') != workers:
        problems.append(f"{INCOMPLETE}: {where}: the matrix row played {row.get('workers')} worker(s) and "
                        f"{row.get('persons')} person(s), {workers} each planned")
    after = summary.get('after')
    if isinstance(after, dict):
        states = {}
        for v in after.values():
            k = str(v.get('status')) if isinstance(v, dict) else '?'
            states[k] = states.get(k, 0) + 1
        if summary.get('counts') != states:
            problems.append(f"{INCOMPLETE}: {where}: the segment summary counts {summary.get('counts')} by status, its "
                            f'sittings are {states}')
        ended = bool(after) and all(terminal(v, effective) for v in after.values())
        claimed = row.get('done') is True or summary.get('done') is True
        if claimed and not ended:
            wrong = sorted((k for k, v in after.items() if not terminal(v, effective)), key=str)
            problems.append(f"{NONTERMINAL}: {where}: said to end the cell, but sitting(s) {', '.join(wrong[:10])} not "
                            f'collected at {effective} answers with the engine attempt complete')
        if ended and not claimed:
            problems.append(f'{NONTERMINAL}: {where}: every sitting has ended, but neither the matrix row nor the '
                            'segment summary says done')
        if not claimed:
            open_ = [k for k, v in after.items() if not isinstance(v, dict)
                     or v.get('status') not in (STATUS_CANCELLED, STATUS_COLLECTED, STATUS_VALIDATED)
                     or (v.get('status') != STATUS_CANCELLED and not terminal(v, effective))]
            if open_:
                problems.append(f"{INCOMPLETE}: {where}: sitting(s) {', '.join(sorted(open_)[:10])} neither stopped for "
                                'the next segment nor collected')
    return problems


def pins_of(variant):
    """The engine set a variant plays and the pins of this checkout it must carry (Moodle 4.5: the legacy line)."""
    if variant == 'engprev':
        name, path = 'previous', os.path.join(os.path.dirname(os.path.abspath(d1_cells.PINS_FILE)),
                                              'engine-pins-previous.env')
    else:
        name, path = 'release', d1_cells.PINS_FILE
    pins = d1_cells.release_pins(path)
    return name, {k: v for k, v in pins.items() if k.endswith('_SHA') and (k.startswith('LEGACY_')
                                                                          or k.startswith('WUNDERBYTE_'))}


def manifest_identity(d, db, variant, where, expect_pins=True):
    """(identity, problems) of the manifest beside a part's d1/: run, commit, engine set and pins, Moodle, database."""
    base = os.path.dirname(d)
    manifest = read_json(os.path.join(base, 'manifest.json'))
    if not isinstance(manifest, dict):
        return None, [f'{MANIFEST}: {where}: manifest.json missing or unreadable']
    problems = []
    engine = manifest.get('engine') or {}
    ident = {'run': str(manifest.get('runid') or ''), 'commit': str((manifest.get('catquizlab') or {}).get('commit') or ''),
             'moodle': str((manifest.get('moodle') or {}).get('branch') or ''), 'set': str(engine.get('set') or ''),
             'database': str(manifest.get('database') or ''), 'engine': str(engine.get('manifest') or '')}
    # The engine as its components and commits (the manifest's header carries a time, and the lab's own line its
    # commit: neither is the engine).
    ident['components'] = ' '.join(sorted(
        f'{bits[0]}={sha}' for bits in (line.split() for line in ident['engine'].splitlines())
        if bits and not bits[0].startswith('#') and bits[0] != 'local_catquizlab'
        for sha in bits[1:] if re.fullmatch(r'[0-9a-f]{40}', sha)))
    if not ident['run'] or not ident['commit']:
        problems.append(f'{MANIFEST}: {where}: the manifest names no run or no commit')
    if ident['moodle'] != 'MOODLE_405_STABLE':
        problems.append(f"{MANIFEST}: {where}: Moodle {ident['moodle'] or '?'}, not MOODLE_405_STABLE")
    if not ident['database'].lower().startswith('postgres' if db == 'pgsql' else 'mysql'):
        problems.append(f"{MANIFEST}: {where}: database {ident['database'] or '?'}, not {db}")
    want, pins = pins_of(variant)
    if ident['set'] != want:
        problems.append(f"{MANIFEST}: {where}: engine set {ident['set'] or '?'}, the variant {variant} plays {want}")
    if expect_pins:
        listed = {}
        for bits in (line.split() for line in ident['engine'].splitlines()):
            if bits and not bits[0].startswith('#'):
                listed.setdefault(bits[0], []).extend(b for b in bits[1:] if re.fullmatch(r'[0-9a-f]{40}', b))
        for k, v in sorted(pins.items()):
            component = component_of(k)
            if listed.get(component) != [v]:
                problems.append(f'{MANIFEST}: {where}: its engine manifest does not carry {k} {v[:8]} of this checkout '
                                f"for {component} ({', '.join(x[:8] for x in listed.get(component) or []) or 'not listed'})")
    lab = os.path.isfile(os.path.join(base, 'labbase.diff')) and os.path.getsize(os.path.join(base, 'labbase.diff')) > 0
    if (variant == 'labbase') != lab:
        problems.append(f'{MANIFEST}: {where}: ' + ('no labbase.diff: not the lab before #183 AK01' if variant == 'labbase'
                                                    else 'a labbase.diff in a leg of the lab as it is'))
    return ident, problems


def request_problems(d, step, where, row):
    """The request counts of a part, said apart: raw CSV, report and matrix row must agree (as for the reference)."""
    problems = []
    report = read_json(os.path.join(d, f'{step}-requests.json'))
    try:
        with open(os.path.join(d, f'{step}-requests.csv'), encoding='utf-8') as f:
            csvrows = sum(1 for _ in csv.DictReader(f))
    except OSError:
        csvrows = None
    reported = report.get('requests') if isinstance(report, dict) else None
    if row is not None and not (isinstance(reported, int) and csvrows == reported == row.get('requests')):
        problems.append(f"{INCOMPLETE}: {where}: requests disagree — raw CSV {csvrows}, report {reported}, matrix row "
                        f"{row.get('requests')} (altered or incomplete)")
    # The samples: every line a JSON object, as many as the matrix row counts. The one exception, named: the last
    # line "Terminated: 15" is the shell's notice of the sampler stopped at the step's end (load_matrix.sh,
    # d1-segment.sh kill it), not a sample (D1 50507193371 and 49918437499 end so).
    samples, bad, lacking, stopped = 0, 0, 0, False
    try:
        with open(os.path.join(d, f'{step}-samples.jsonl'), encoding='utf-8') as f:
            lines = [x for x in f if x.strip()]
    except OSError:
        lines = []
    if lines and lines[-1].strip() in ('Terminated', 'Terminated: 15'):
        lines, stopped = lines[:-1], True
    for line in lines:
        try:
            sample = json.loads(line)
            if isinstance(sample, dict):
                samples += 1
                if any(number(sample.get(k)) is None for k in SAMPLE_FIELDS):
                    lacking += 1
                continue
        except ValueError:
            pass
        bad += 1
    if lacking:
        problems.append(f"{SAMPLES}: {where}: {lacking} sample(s) in {step}-samples.jsonl without a finite "
                        f"{'/'.join(SAMPLE_FIELDS)}")
    if bad:
        problems.append(f'{SAMPLES}: {where}: {bad} unreadable sample line(s) in {step}-samples.jsonl')
    if samples == 0:
        problems.append(f'{SAMPLES}: {where}: no samples in {step}-samples.jsonl')
    elif row is not None and row.get('samples') != samples:
        problems.append(f"{SAMPLES}: {where}: {samples} sample(s) in {step}-samples.jsonl, the matrix row counts "
                        f"{row.get('samples')}")
    if stopped and row is not None:
        row.setdefault('_notes', []).append('the sampler\'s stop notice ("Terminated") at the end of its samples')
    return problems


def job_end(d, step, workers, effective, oracle, where):
    """The end of a job's step: its smoke summary a pass, W sittings collected and valid, W x effective oracle answers."""
    problems = []
    smoke = read_json(os.path.join(d, f'{step}-smoke.json'))
    if not isinstance(smoke, dict):
        return [f'{NONTERMINAL}: {where}: {step}-smoke.json missing or unreadable: no end proven']
    sittings = smoke.get('sittings') or {}
    valid = (((smoke.get('outputs') or {}).get('ids') or {}).get('valid')) or []
    if smoke.get('verdict') != 'pass':
        problems.append(f"{NONTERMINAL}: {where}: the smoke verdict is {smoke.get('verdict')!r}, not pass")
    if not (sittings.get('total') == sittings.get('collected') == workers) or sittings.get('failed'):
        problems.append(f"{NONTERMINAL}: {where}: sittings total {sittings.get('total')}, collected "
                        f"{sittings.get('collected')}, failed {sittings.get('failed')}; {workers} collected expected")
    if len(set(valid)) != workers or len(valid) != workers:
        problems.append(f'{NONTERMINAL}: {where}: {len(valid)} valid sitting id(s), {workers} distinct expected')
    if (smoke.get('executions') or {}).get('failed'):
        problems.append(f"{FAILED}: {where}: {(smoke.get('executions') or {}).get('failed')} execution(s) failed")
    if oracle != workers * effective:
        problems.append(f'{INCOMPLETE}: {where}: {oracle} oracle answers, {workers} x {effective} = '
                        f'{workers * effective} expected')
    return problems


def lifecycle_problems(path, sittings, where, experiment=None):
    """The lifecycle of a chain's end: meta first, its end complete, every sitting collected."""
    try:
        with open(path, encoding='utf-8') as f:
            lines = [json.loads(x) for x in f if x.strip()]
    except OSError:
        return [f'{NONTERMINAL}: {where}: lifecycle.ndjson missing']
    except ValueError:
        return [f'{NONTERMINAL}: {where}: lifecycle.ndjson with an unreadable line']
    problems = []
    if not lines or 'meta' not in lines[0]:
        problems.append(f'{NONTERMINAL}: {where}: lifecycle.ndjson without its meta line')
    if not lines or not ((lines[-1].get('end') or {}).get('complete') is True):
        problems.append(f'{NONTERMINAL}: {where}: lifecycle.ndjson not complete (no end line, or cut)')
    of = (((lines[0].get('meta') or {}).get('filter') or {}).get('experimentid')) if lines else None
    if experiment is None or of != experiment:
        problems.append(f'{NONTERMINAL}: {where}: lifecycle.ndjson is of experiment {of}, the segment of {experiment}')
    end = (lines[-1].get('end') or {}) if lines else {}
    entries = sum(1 for x in lines if 'meta' not in x and 'end' not in x)
    if end and end.get('count') != entries:
        problems.append(f"{NONTERMINAL}: {where}: lifecycle.ndjson holds {entries} entries, its end counts "
                        f"{end.get('count')}")
    foreign = sorted({str(x.get('attemptid')) for x in lines if x.get('attemptid')} - set(sittings))
    if foreign:
        problems.append(f"{NONTERMINAL}: {where}: lifecycle.ndjson names sitting(s) {', '.join(foreign[:10])} the "
                        'segment did not play')
    collected = {str(x.get('attemptid')) for x in lines if x.get('action') == 'attempt_collected'}
    lacking = sorted(set(sittings) - collected, key=lambda k: int(k) if k.isdigit() else 0)
    if lacking:
        problems.append(f"{NONTERMINAL}: {where}: lifecycle.ndjson without the collection of sitting(s) "
                        f"{', '.join(lacking[:10])}")
    return problems


def chain_end(d, summary, workers, effective, where):
    """The proofs of the segment that ends a chain, structured: summary, check.json, lifecycle (no text marker)."""
    problems = []
    after = summary.get('after') or {}
    engines = [v.get('engineattemptid') for v in after.values() if isinstance(v, dict)]
    if len(after) != workers or len(set(engines)) != workers:
        problems.append(f'{NONTERMINAL}: {where}: {len(after)} sitting(s) on {len(set(engines))} engine attempt(s) ended, '
                        f'{workers} on an attempt of its own each expected')
    if summary.get('answeredafter') != workers * effective:
        problems.append(f"{NONTERMINAL}: {where}: done at {summary.get('answeredafter')} answers, {workers} x {effective}"
                        f" = {workers * effective} expected")
    check = read_json(os.path.join(d, 'check.json'))
    if not isinstance(check, dict):
        problems.append(f'{NONTERMINAL}: {where}: check.json missing or unreadable (a text PASS is no proof)')
    else:
        runs = check.get('runs') or {}
        if check.get('problems') != [] or check.get('sittings') != workers:
            problems.append(f"{NONTERMINAL}: {where}: the long run check has {len(check.get('problems') or [])} "
                            f"problem(s) over {check.get('sittings')} sitting(s), {workers} without a problem expected")
        if not runs or any((r or {}).get('expected') != effective for r in runs.values()):
            problems.append(f'{NONTERMINAL}: {where}: the long run check did not hold the traces to {effective} answers')
        # The check is of these sittings, not of some that ended well (re-audit 2026122201 4.1): experiment, sitting
        # and engine attempt ids, states and counts, one by one (long_run_check.php --json).
        if summary.get('experimentid') is None or check.get('experimentid') != summary.get('experimentid'):
            problems.append(f"{NONTERMINAL}: {where}: check.json is of experiment {check.get('experimentid')}, the "
                            f"segment of {summary.get('experimentid')}")
        checked = check.get('attempts')
        checked = checked if isinstance(checked, dict) else {}
        want = {k: tuple(v.get(x) for x in ('status', 'engineattemptid', 'answered', 'hoststate'))
                for k, v in after.items() if isinstance(v, dict)}
        have = {k: tuple(v.get(x) for x in ('status', 'engineattemptid', 'answered', 'enginestate'))
                for k, v in checked.items() if isinstance(v, dict)}
        if want != have:
            differ = sorted((k for k in set(want) | set(have) if want.get(k) != have.get(k)), key=str)
            problems.append(f"{NONTERMINAL}: {where}: check.json did not check the segment's sittings as they ended "
                            f"(sitting(s) {', '.join(differ[:10])}: status, engine attempt, answers or state)")
    problems += lifecycle_problems(os.path.join(d, 'lifecycle.ndjson'), after.keys(), where, summary.get('experimentid'))
    return problems


def chain_problems(parts, workers, effective, design_cell, claimed=()):
    """The state chain of a segmented leg: identities, counters before and after, its end."""
    problems = []
    previous = None
    experiment = None
    ended = None
    for d, step in parts:
        where = os.path.basename(os.path.dirname(d))
        seg = int(step[3:])
        summary = read_json(os.path.join(d, f'segment-{seg}.json'))
        if not isinstance(summary, dict) or not isinstance(summary.get('before'), dict) \
                or not isinstance(summary.get('after'), dict):
            problems.append(f'{INCOMPLETE}: {where}: segment-{seg}.json missing or without its sittings: no state chain')
            previous = None
            continue
        before, after = summary['before'], summary['after']
        if experiment is None:
            experiment = summary.get('experimentid')
        elif summary.get('experimentid') != experiment:
            problems.append(f"{INCOMPLETE}: {where}: experiment {summary.get('experimentid')}, the chain plays {experiment}")
        if len(after) != workers or set(before) != set(after):
            problems.append(f'{INCOMPLETE}: {where}: {len(before)} sitting(s) before, {len(after)} after, {workers} '
                            'the same expected')
        # A sitting not started yet (segment 1 before its play: queued, no engine attempt) has no count: 0 answers. Any
        # other sitting without a count is no state to chain (D1 50874566701, segment 1: answered null while queued).
        def count(v):
            if not isinstance(v, dict):
                return None
            if v.get('answered') is None:
                return 0 if not v.get('engineattemptid') and not v.get('tries') else None
            try:
                return int(v.get('answered'))
            except (TypeError, ValueError):
                return None
        counts = ([count(v) for v in before.values()], [count(v) for v in after.values()])
        sums = None if None in counts[0] or None in counts[1] else (sum(counts[0]), sum(counts[1]))
        if sums is None or sums != (summary.get('answeredbefore'), summary.get('answeredafter')):
            problems.append(f"{INCOMPLETE}: {where}: the sittings' answers {sums} are not the segment's "
                            f"{summary.get('answeredbefore')} -> {summary.get('answeredafter')}")
        # Within a segment: no count going back, no try lost, and the engine attempt kept — bound once where there was
        # none yet (a sitting started in this segment), never another one.
        back = [k for k in after if isinstance(after.get(k), dict) and isinstance(before.get(k), dict)
                and ((count(after[k]) or 0) < (count(before[k]) or 0)
                     or int(after[k].get('tries') or 0) < int(before[k].get('tries') or 0)
                     or (before[k].get('engineattemptid') or 0) not in (0, after[k].get('engineattemptid')))]
        if back:
            problems.append(f"{INCOMPLETE}: {where}: sitting(s) {', '.join(sorted(back)[:10])} went back or changed their "
                            'engine attempt within the segment')
        if seg == 1:
            if summary.get('answeredbefore') != 0:
                problems.append(f"{INCOMPLETE}: {where}: segment 1 starts at {summary.get('answeredbefore')} answers, not 0")
            design = read_json(os.path.join(d, 'design.json'))
            want = {'nominal': design_cell.get('nominal'), 'effective': effective, 'poolitems': effective}
            if design != want:
                problems.append(f'{INCOMPLETE}: {where}: design.json {design}, the plan manifests {want}')
            started = [k for k, v in before.items() if count(v) != 0 or (isinstance(v, dict) and v.get('engineattemptid'))]
            if started:
                problems.append(f"{INCOMPLETE}: {where}: sitting(s) {', '.join(sorted(started)[:10])} started before "
                                'segment 1')
        if previous is not None:
            pwhere, pafter = previous
            if set(pafter) != set(before):
                problems.append(f'{INCOMPLETE}: {where}: its sittings are not those {pwhere} ended with')
            moved = [k for k in before if isinstance(pafter.get(k), dict) and isinstance(before.get(k), dict)
                     and (count(before[k]) != count(pafter[k]) or before[k].get('tries') != pafter[k].get('tries')
                          or before[k].get('engineattemptid') != pafter[k].get('engineattemptid'))]
            if moved:
                problems.append(f"{INCOMPLETE}: {where}: sitting(s) {', '.join(sorted(moved)[:10])} do not start where "
                                f'{pwhere} ended them (answers or engine attempt)')
        if summary.get('done') is True or seg in claimed:
            ended = seg
            problems += chain_end(d, summary, workers, effective, where)
        previous = (where, after)
    if ended is None and len(parts) >= SEGMENTS:
        problems.append(f'{NONTERMINAL}: {SEGMENTS} segments played, none ended the cell')
    return problems


def leg(root, db, variant, answers, workers, only=None, effective=None, design_cell=None, reference=False):
    """The measurement of one leg, with every reason it cannot be compared (fail-closed, re-audit 2026121800 5.2)."""
    parts = [p for p in step_dirs(root, db, variant, answers, workers) if only is None or p[1] == only]
    if not parts:
        return None
    pages = {}
    seconds = 0
    oracle = 0
    persisted = 0
    sql = {'calls': 0, 'rows': 0, 'total_ms': 0.0, 'bytes': 0}
    results = []
    problems = []
    jobs = [p for p in parts if not p[1].startswith('seg')]
    segments = [p for p in parts if p[1].startswith('seg')]
    if jobs and segments:
        problems.append(f'{INCOMPLETE}: the cell has data of a job and of segments: which one it is is not clear')
    if segments:
        numbers = [int(s[3:]) for _d, s in segments]
        if only is None and numbers != list(range(1, len(numbers) + 1)):
            problems.append(f'{INCOMPLETE}: segments {numbers}: not a chain from segment 1 without a gap')
        if len(numbers) > SEGMENTS:
            problems.append(f'{INCOMPLETE}: {len(numbers)} segments, at most {SEGMENTS} planned')
    if effective is None:
        problems.append(f'{DESIGN}: the plan gives no effective answers for this cell: nothing to hold it to')
        effective = -1
    ended = None
    claimed = []
    idents = []
    for d, step in parts:
        where = os.path.basename(os.path.dirname(d))
        unreadable = 0
        invalid = 0
        lacking = 0
        here_oracle = oracle
        ident, mproblems = manifest_identity(d, db, variant, where, expect_pins=not reference)
        problems += mproblems
        if ident is not None:
            idents.append((where, ident))
        with open(os.path.join(d, f'{step}-requests.csv'), encoding='utf-8') as f:
            for r in csv.DictReader(f):
                page = (r.get('wsfunction') or '') or r.get('page') or '?'
                p = pages.setdefault(page, {'ms': [], 'db': [], 'reads': [], 'peak': [], 'queries': []})
                try:
                    ms = float(r['durationms'])
                except (TypeError, ValueError, KeyError):
                    unreadable += 1
                    continue
                if number(ms) is None:
                    invalid += 1
                    continue
                if any(number(r.get(k)) is None for k in REQUEST_FIELDS):
                    lacking += 1
                p['ms'].append(ms)
                for col, key in (('dbms', 'db'), ('dbreads', 'reads'), ('peakmb', 'peak'), ('queries', 'queries')):
                    try:
                        p[key].append(float(r.get(col)))
                    except (TypeError, ValueError):
                        pass
                if r.get('wsfunction') == 'local_catquizlab_oracle_answer':
                    oracle += 1
        if unreadable:
            problems.append(f'{SAMPLES}: {where}: {unreadable} request(s) of {step} without a duration')
        if invalid:
            problems.append(f'{SAMPLES}: {where}: {invalid} request(s) of {step} with a negative or impossible duration')
        if lacking:
            problems.append(f"{SAMPLES}: {where}: {lacking} request(s) of {step} without a finite "
                            f"{'/'.join(REQUEST_FIELDS)}")
        here_oracle = oracle - here_oracle
        # The step's matrix row: exactly one, and a PASS (a step without its row, run 134224899386, is a named gap).
        rows, bad = rows_of(d, step)
        if rows is None:
            problems.append(f'{MISSING}: {where}: matrix.jsonl missing')
            rows = []
        elif not rows:
            problems.append(f'{MISSING}: {where}: no matrix row for {step}')
        if bad:
            problems.append(f'{INCOMPLETE}: {where}: {bad} unreadable matrix.jsonl line(s)')
        if len(rows) > 1:
            problems.append(f'{INCOMPLETE}: {where}: {len(rows)} matrix rows for {step}, one expected (counted none)')
        row = rows[0] if len(rows) == 1 else None
        problems += request_problems(d, step, where, row)
        if row is not None:
            if not isinstance(row.get('seconds'), int) or row.get('seconds') <= 0:
                problems.append(f"{INCOMPLETE}: {where}: {step} took {row.get('seconds')!r} s: no step time")
            seconds += int(row.get('seconds') or 0)
            results.append(row.get('result'))
            if row.get('result') != 'PASS':
                problems.append(f"{FAILED}: {where}: {step} {row.get('result')}"
                                + (': ' + '; '.join(row.get('verdict_reasons') or [])[:240]
                                   if row.get('verdict_reasons') else ''))
            if step.startswith('seg'):
                before, after = row.get('answered_before'), row.get('answered_after')
                if not (isinstance(before, int) and isinstance(after, int) and 0 <= before <= after):
                    problems.append(f'{INCOMPLETE}: {where}: answers {before!r} -> {after!r}: not a count going forward')
                else:
                    persisted += after - before
                    if here_oracle < after - before:
                        problems.append(f'{INCOMPLETE}: {where}: {after - before} answers persisted, only {here_oracle}'
                                        ' oracle answers asked')
            else:
                problems += job_end(d, step, workers, effective, here_oracle, where)
            if step.startswith('seg'):
                problems += segment_agrees(d, step, row, workers, effective, where)
            if step.startswith('seg') and row.get('done') is True:
                claimed.append(int(step[3:]))
                if ended is not None:
                    problems.append(f'{INCOMPLETE}: {where}: a second segment ending the cell (seg{ended} ended it)')
                ended = int(step[3:])
                if not isinstance(read_json(os.path.join(d, f'segment-{ended}.json')), dict):
                    problems.append(f'{NONTERMINAL}: {where}: done by its matrix row, without the segment summary that '
                                    'would prove it')
            elif ended is not None and step.startswith('seg'):
                problems.append(f'{INCOMPLETE}: {where}: played after the cell ended in seg{ended}')
        # The same telemetry the reference must carry (d1_telemetry_check.py), for the legs measured now too.
        for problem in d1_telemetry_check.problems_of(d, step):
            if not problem.startswith('matrix.jsonl'):
                problems.append(f'{MISSING}: {where}: {problem}')
        if not d1_telemetry_check.vmstat_ok(d):
            problems.append(f'{MISSING}: {where}: vmstat.txt missing or without figures')
        try:
            with open(os.path.join(d, f'{step}-sqlstats.json'), encoding='utf-8') as f:
                st = json.load(f)
            for stmt in st.get('statements') or []:
                sql['calls'] += int(stmt.get('calls') or 0)
                sql['rows'] += int(stmt.get('rows') or stmt.get('rows_sent') or 0)
                sql['total_ms'] += float(stmt.get('total_ms') or 0)
                sql['bytes'] += int(stmt.get('buffer_bytes') or 0)
        except (OSError, ValueError):
            sql = None
    # A chain is measured when it ended: a segment done with its check (an early end is valid with that proof; no
    # four segments are asked of a chain that ended sooner). A chain whose last segment is open did not end.
    if segments and only is None and ended is None:
        problems.append(f'{NONTERMINAL}: segments 1–{len(segments)} played, none ended the cell (no done segment)')
    if segments:
        problems += chain_problems(segments, workers, effective, design_cell or {}, claimed)
        if ended is not None and persisted != workers * effective:
            problems.append(f'{INCOMPLETE}: the chain persisted {persisted} answers in its segments, {workers} x '
                            f'{effective} = {workers * effective} expected')
    # One run and one commit for every part of a leg: a chain's state is handed on within its run only.
    for key in ('run', 'commit', 'set', 'components', 'database'):
        values = sorted({i[key] for _w, i in idents})
        if len(values) > 1:
            problems.append(f'{MANIFEST}: the parts of the leg name {len(values)} different {key}s: '
                            + ', '.join(v[:12] for v in values))
    return {'pages': pages, 'seconds': seconds, 'oracle': oracle, 'persisted': persisted, 'sql': sql,
            'results': results, 'problems': problems, 'identity': idents[0][1] if idents else None}


def reference_bases(refroot, refs):
    """Where each reference artefact lies, or why it cannot be told (download-artifact layout, re-audit 2026121800).

    download-artifact v5 and later extract a single artefact downloaded by id straight into the path, more than one each
    into path/<artefact name> (v4 put a single one there too). D1 50507193371 fetched its one reference into ref/ and the
    comparison looked for ref/<name>: "not fetched". Both layouts are read; a mixed or ambiguous one is a gap, and the
    artefact found is still checked against its record (manifest run and commit, pins, design, files hashed).
    """
    names = [str(r.get('name')) for r in refs]
    out, problems = {}, {}
    for n in names:
        if names.count(n) > 1:
            problems.setdefault(n, []).append(f'reference {n}: listed {names.count(n)} times in the plan')
    flat = bool(refroot) and os.path.isfile(os.path.join(refroot, 'manifest.json'))
    for n in dict.fromkeys(names):
        nested = bool(refroot) and os.path.isdir(os.path.join(refroot, n))
        if nested and flat:
            problems.setdefault(n, []).append(f'reference {n}: files in {refroot}/{n} and at the top of {refroot}: '
                                              'which one is the artefact is not clear')
        elif nested:
            out[n] = os.path.join(refroot, n)
        elif flat and len(set(names)) == 1:
            out[n] = refroot
        elif flat:
            problems.setdefault(n, []).append(f'reference {n}: files at the top of {refroot} while the plan names '
                                              f'{len(set(names))} references: whose they are is not clear')
    return out, problems


def verify_reference(refroot, ref, pins=None, design=None, base=None, layout=None):
    """(problems, receipt) of a historical reference leg, checked against its record and this checkout."""
    problems = []
    receipt = {}
    pins = d1_cells.release_pins() if pins is None else pins
    design = d1_cells.DESIGN if design is None else design
    label = f"reference {ref.get('name')} (run {ref.get('run')}, artefact {ref.get('artifact')})"
    if layout:
        return [f'{label}: {p}' for p in layout], receipt
    if base is None:
        base = os.path.join(refroot or '', str(ref.get('name')))
    if not refroot or not os.path.isdir(base):
        return [f'{label}: not fetched (expired, deleted or not downloadable)'], receipt
    for here, _dirs, files in os.walk(base):
        for name in sorted(files):
            path = os.path.join(here, name)
            with open(path, 'rb') as f:
                receipt[os.path.relpath(path, base)] = hashlib.sha256(f.read()).hexdigest()
    if ref.get('design') != design:
        problems.append(f"{label}: measured with design {ref.get('design')}, this checkout plays design {design}")
    for k, v in (ref.get('pins') or {}).items():
        if pins.get(k) != v:
            problems.append(f'{label}: engine pin {k} {v[:8]} is not the release set of this checkout '
                            f'({str(pins.get(k))[:8]})')
    try:
        with open(os.path.join(base, 'manifest.json'), encoding='utf-8') as f:
            manifest = json.load(f)
    except (OSError, ValueError):
        manifest = None
        problems.append(f'{label}: manifest.json missing or unreadable')
    if manifest is not None:
        if str(manifest.get('runid')) != str(ref.get('run')):
            problems.append(f"{label}: manifest names run {manifest.get('runid')}")
        if (manifest.get('catquizlab') or {}).get('commit') != ref.get('commit'):
            problems.append(f"{label}: manifest names commit {(manifest.get('catquizlab') or {}).get('commit')}")
        engine = manifest.get('engine') or {}
        if engine.get('set') != 'release':
            problems.append(f"{label}: engine set {engine.get('set')}, not release")
        listed = str(engine.get('manifest') or '')
        for k, v in (ref.get('pins') or {}).items():
            if v not in listed:
                problems.append(f'{label}: its engine manifest does not carry {k} {v[:8]}')
        if (manifest.get('moodle') or {}).get('branch') != ref.get('moodle'):
            problems.append(f"{label}: Moodle {(manifest.get('moodle') or {}).get('branch')}, not {ref.get('moodle')}")
        db = str(ref.get('mate', '')).split(':')[0]
        if not str(manifest.get('database') or '').lower().startswith('postgres' if db == 'pgsql' else 'mariadb'):
            problems.append(f"{label}: database {manifest.get('database')}, not {db}")
    d1 = os.path.join(base, 'd1')
    step = str(ref.get('step'))
    for problem in d1_telemetry_check.problems_of(d1, step):
        problems.append(f'{label}: {problem}')
    if not d1_telemetry_check.vmstat_ok(d1):
        problems.append(f'{label}: vmstat.txt missing or without figures')
    try:
        with open(os.path.join(d1, f'{step}-requests.csv'), encoding='utf-8') as f:
            csvrows = sum(1 for _ in csv.DictReader(f))
        with open(os.path.join(d1, f'{step}-requests.json'), encoding='utf-8') as f:
            reported = json.load(f).get('requests')
        rows, bad = rows_of(d1, step)
        rows = rows or []
        if bad:
            problems.append(f'{label}: {bad} unreadable matrix.jsonl line(s)')
        if len(rows) > 1:
            problems.append(f'{label}: {len(rows)} matrix rows for {step}, one expected (none taken)')
        row = rows[0] if len(rows) == 1 else None
        if row is None and len(rows) <= 1:
            problems.append(f'{label}: the step {step} has no matrix row')
        elif row is not None and row.get('result') != 'PASS':
            problems.append(f'{label}: the step {step} is not a PASS in its matrix row')
        elif row is not None and not (csvrows == reported == row.get('requests')):
            problems.append(f"{label}: requests disagree — raw CSV {csvrows}, report {reported}, matrix row "
                            f"{row.get('requests')} (altered or incomplete)")
    except (OSError, ValueError) as e:
        problems.append(f'{label}: step {step} unreadable ({e.__class__.__name__})')
    return problems, receipt


def fmt(values):
    if not values:
        return '-'
    return f"{len(values)}/{pct(values, 50):.0f}/{pct(values, 95):.0f}/{pct(values, 99):.0f}/{max(values):.0f}"


def parse_cells(cells, expect, plan_design):
    """(wanted cells, their design entries, problems) of the plan given to the comparison (re-audit 2026122200 3.2)."""
    wanted, entries, problems = [], {}, []
    names = str(cells or '').split()
    if not names:
        problems.append(f'{PLAN}: the plan names no cell: nothing compared is no PASS')
    if expect is None or not str(expect).isdigit():
        problems.append(f'{PLAN}: the number of cells expected is not given (--expect N)')
    elif int(expect) != len(names):
        problems.append(f'{PLAN}: the plan names {len(names)} cell(s), {expect} expected')
    if not isinstance(plan_design, dict) or plan_design.get('design') != d1_cells.DESIGN \
            or not isinstance(plan_design.get('cells'), dict):
        problems.append(f'{DESIGN}: the plan\'s design is missing or not design {d1_cells.DESIGN} of this checkout')
        plan_design = {'cells': {}}
    for c in names:
        bits = c.split(':')
        if len(bits) != 4 or bits[0] not in ('pgsql', 'mariadb') or bits[1] not in ('labbase', 'release', 'engprev') \
                or not bits[2].isdigit() or not bits[3].isdigit() or int(bits[3]) < 1:
            problems.append(f'{PLAN}: {c} is not a cell DB:VARIANT:ANSWERS:WORKERS')
            continue
        cell = (bits[0], bits[1], int(bits[2]), int(bits[3]))
        if cell in wanted:
            problems.append(f'{INCOMPLETE}: {c} named twice in the plan')
            continue
        entry = plan_design['cells'].get(c)
        if not isinstance(entry, dict) or entry.get('nominal') != cell[2] \
                or entry.get('effective') != d1_cells.effective_answers(cell[2]):
            problems.append(f'{DESIGN}: {c}: the design gives {entry}, nominal {cell[2]} and effective '
                            f'{d1_cells.effective_answers(cell[2])} expected')
            entry = None
        wanted.append(cell)
        entries[cell] = entry
    return wanted, entries, problems


def compare(root, cells, references=None, refroot=None, pins=None, design=None, expect=None, plan_design=None,
            bind=None):
    lines = []
    refs = {r['mate']: r for r in (references or [])}
    bases, layout = reference_bases(refroot, references or [])
    wanted, entries, missing = parse_cells(cells, expect, plan_design)
    done = set()
    for db, variant, answers, workers in wanted:
        if variant == 'release':
            continue
        other = PAIRS.get(variant)
        entry = entries.get((db, variant, answers, workers)) or {}
        effective = entry.get('effective')
        a = leg(root, db, variant, answers, workers, effective=effective, design_cell=entry)
        mate = f'{db}:{other}:{answers}:{workers}'
        ref = refs.get(mate) if (db, other, answers, workers) not in wanted else None
        done.add((db, variant, answers, workers))
        done.add((db, other, answers, workers))
        title = f'{db}, {answers} answers, {workers} workers: {variant} (A) against {other} (B)'
        if ref is not None:
            title += f" — B is the historical reference of run {ref['run']}, artefact {ref['artifact']}, commit " \
                     f"{ref['commit'][:7]}"
        lines.append('\n== ' + title)
        if ref is not None:
            base = bases.get(str(ref.get('name')))
            problems, receipt = verify_reference(refroot, ref, pins, design, base=base,
                                                 layout=layout.get(str(ref.get('name'))))
            for problem in problems:
                lines.append(f'   REFERENCE INVALID: {problem}')
                missing.append(f'{REFERENCE}: {db}:{variant}:{answers}:{workers}: {problem}')
            lines.append(f"   reference checked: {len(receipt)} file(s), SHA-256 below"
                         + (f' (artefact at {base})' if base else ''))
            for name, digest in sorted(receipt.items()):
                lines.append(f'   sha256 {digest}  {ref["name"]}/{name}')
            b = None
            if not problems:
                # The reference's leg read where the artefact is: its own directory or, single, the top of ref/.
                root_b = os.path.dirname(base) if os.path.basename(base) == str(ref['name']) else None
                if root_b is None:
                    with tempfile.TemporaryDirectory() as alias:
                        os.symlink(os.path.abspath(base), os.path.join(alias, str(ref['name'])))
                        b = leg(alias, db, other, answers, workers, only=ref['step'], effective=effective,
                                design_cell=entry, reference=True)
                else:
                    b = leg(root_b, db, other, answers, workers, only=ref['step'], effective=effective,
                            design_cell=entry, reference=True)
        else:
            b = leg(root, db, other, answers, workers, effective=effective, design_cell=entry)
            if (db, other, answers, workers) not in wanted:
                missing.append(f'{MISSING}: {db}:{variant}:{answers}:{workers} without its {other} leg in the plan')
        if a is None or b is None:
            missing.append(f'{MISSING}: {db}:{answers}:{workers}: '
                           + ', '.join(n for n, x in ((variant, a), (other, b)) if x is None) + ' without data')
            lines.append('   MISSING data: no comparison')
            continue
        lines.append(f"   steps: A {a['results']}, B {b['results']}")
        # The legs measured now, bound to the run and commit that compare them (the workflow: github.run_id, .sha).
        for label, x, current in (('A', a, True), ('B', b, ref is None)):
            for key, want in (bind or {}).items():
                if current and want and x.get('identity') and x['identity'][key] != str(want):
                    gap = (f"{MANIFEST}: {db}:{answers}:{workers} {label}: measured in {key} "
                           f"{x['identity'][key][:12]}, this comparison is of {str(want)[:12]}")
                    lines.append('   ' + gap)
                    missing.append(gap)
        # The two sides measured now: the same commit, Moodle, database and engine pins (a pair, not two builds).
        if ref is None and a.get('identity') and b.get('identity'):
            keys = ('commit', 'moodle', 'database') + (('components',) if a['identity']['set'] == b['identity']['set']
                                                       else ())
            for key in keys:
                if a['identity'][key] != b['identity'][key]:
                    gap = (f"{MANIFEST}: {db}:{answers}:{workers}: A and B differ in {key} "
                           f"({a['identity'][key][:12]} / {b['identity'][key][:12]}): not one pair")
                    lines.append('   ' + gap)
                    missing.append(gap)
        for label, x in (('A', a), ('B', b)):
            for problem in x['problems']:
                lines.append(f'   {label}: {problem}')
                kind, _sep, rest = problem.partition(': ')
                missing.append(f'{kind}: {db}:{answers}:{workers} {label}: {rest}')
        collection = set(ref['collection']) if ref is not None else set()
        pages = sorted(set(a['pages']) | set(b['pages']), key=lambda p: (p in collection, p))
        for page in pages:
            if page in collection and page == next(p for p in pages if p in collection):
                lines.append(f"   -- the collection of a sitting: changed after {ref['commit'][:7]}; A against B here is "
                             f"this commit against {ref['commit'][:7]}, a before/after of the commits, not of the lab's "
                             f"optimisation")
            pa = a['pages'].get(page, {'ms': [], 'db': [], 'reads': [], 'peak': [], 'queries': []})
            pb = b['pages'].get(page, {'ms': [], 'db': [], 'reads': [], 'peak': [], 'queries': []})
            ratio = ''
            if pa['ms'] and pb['ms'] and pct(pa['ms'], 50):
                ci = boot_ratio(pa['ms'], pb['ms'])
                ratio = f"  median B/A {pct(pb['ms'], 50) / pct(pa['ms'], 50):.2f}"
                ratio += f" [{ci[0]:.2f}, {ci[1]:.2f}]" if ci else ' [n<20: no interval]'
            lines.append(f"   {page[:44]:<44} ms n/p50/p95/p99/max A {fmt(pa['ms']):<24} B {fmt(pb['ms']):<24}{ratio}")
            lines.append(f"   {'':<44} DB ms p50/p95 A {pct(pa['db'], 50) or '-'}/{pct(pa['db'], 95) or '-'}"
                         f" B {pct(pb['db'], 50) or '-'}/{pct(pb['db'], 95) or '-'}; reads p95 A {pct(pa['reads'], 95) or '-'}"
                         f" B {pct(pb['reads'], 95) or '-'}; PHP peak MB max A {max(pa['peak'], default='-')}"
                         f" B {max(pb['peak'], default='-')}; queries p95 A {pct(pa['queries'], 95) or '-'}"
                         f" B {pct(pb['queries'], 95) or '-'}")
        for label, x in (('A', a), ('B', b)):
            rate = 60.0 * x['oracle'] / x['seconds'] if x['seconds'] else None
            lines.append(f"   {label}: {x['seconds']} s, oracle answers {x['oracle']}"
                         f" ({rate:.1f}/min)" if rate is not None else f"   {label}: no step time")
            if x['persisted']:
                lines.append(f"   {label}: answers persisted in the segments {x['persisted']}")
            lines.append(f"   {label}: SQL " + (json.dumps(x['sql']) if x['sql'] is not None else 'statistics missing'))
            if x['sql'] is None:
                missing.append(f'{MISSING}: {db}:{answers}:{workers} {label}: SQL statistics missing')
    for db, variant, answers, workers in wanted:
        if (db, variant, answers, workers) not in done:
            missing.append(f'{MISSING}: {db}:{variant}:{answers}:{workers} without its other leg in the plan')
    return lines, missing


def _sample(t):
    """A line of load_sampler.php (the fields a sample must have)."""
    return json.dumps({'time': t, 'webprocs': 68, 'webrssmb': 1340.3, 'workerslive': 1, 'dbconnections': 2, 'load1': 1.1,
                       'memavailablemb': 13791, 'cpupercent': None}) + '\n'


def _telemetry(d, step, requests, slow=1):
    """A step's whole telemetry as load_matrix.sh and d1-segment.sh leave it (for the fixtures)."""
    with open(os.path.join(d, f'{step}-requests.json'), 'w', encoding='utf-8') as f:
        json.dump({'requests': requests, 'http5xx': 0, 'fatals': 0}, f)
    with open(os.path.join(d, f'{step}-traces.json'), 'w', encoding='utf-8') as f:
        json.dump({'traces': 3, 'selector': {'p50': 4}}, f)
    with open(os.path.join(d, f'{step}-spans.ndjson'), 'w', encoding='utf-8') as f:
        f.write('{"span": "strategy:select_question", "ms": 4}\n')
    with open(os.path.join(d, f'{step}-samples.jsonl'), 'w', encoding='utf-8') as f:
        f.write(_sample(1))
    with open(os.path.join(d, f'{step}-db.json'), 'w', encoding='utf-8') as f:
        json.dump({'connections': 3}, f)
    with open(os.path.join(d, f'{step}-sqlstats.json'), 'w', encoding='utf-8') as f:
        json.dump({'statements': [{'calls': 10, 'rows': 100 * slow, 'total_ms': 5.0, 'buffer_bytes': 8192}]}, f)
    with open(os.path.join(os.path.dirname(d), 'vmstat.txt'), 'w', encoding='utf-8') as f:
        f.write(' 1  0 0 100 0 0 0 0 0 0 1 1 1 1 98 0\n')


def _requests(d, step, slow, n=40, other=0):
    """n oracle answers and `other` other requests; their count is the report's."""
    with open(os.path.join(d, f'{step}-requests.csv'), 'w', encoding='utf-8', newline='') as f:
        w = csv.writer(f)
        w.writerow(['unixms', 'page', 'method', 'status', 'durationms', 'peakmb', 'rssmb', 'queries', 'connection',
                    'pid', 'attemptid', 'correlationid', 'wsfunction', 'dbms', 'dbreads', 'dbwrites'])
        for i in range(n):
            w.writerow([i, '/webservice/rest/server.php', 'POST', 200, 30 * slow + i % 5, 9, '', 7, 'normal', 1, 1,
                        'c', 'local_catquizlab_oracle_answer', 3 * slow, 7, 0])
        for i in range(other):
            w.writerow([n + i, '/webservice/rest/server.php', 'POST', 200, 20 * slow + i % 3, 9, '', 7, 'normal', 1, 1,
                        'c', 'local_catquizlab_worker_heartbeat', 2 * slow, 4, 0])
    return n + other


def _manifest(base, db, variant, run='9001', commit='c' * 40, pins=None):
    """manifest.json beside d1/ as release-manifest.sh writes it, with the engine pins of this checkout."""
    setname, wanted = pins_of(variant)
    pins = wanted if pins is None else pins
    os.makedirs(base, exist_ok=True)
    with open(os.path.join(base, 'manifest.json'), 'w', encoding='utf-8') as f:
        json.dump({'runid': run, 'catquizlab': {'commit': commit}, 'moodle': {'branch': 'MOODLE_405_STABLE'},
                   'engine': {'set': setname, 'manifest': '\n'.join(f'{component_of(k)}  ref  {v} 2026120401'
                                                                      for k, v in sorted(pins.items()))},
                   'database': 'postgres 16.16' if db == 'pgsql' else 'mysql 10.11.20-MariaDB'}, f)
    if variant == 'labbase':
        with open(os.path.join(base, 'labbase.diff'), 'w', encoding='utf-8') as f:
            f.write('--- a/x\n+++ b/x\n')


def _design(cells):
    return {'design': d1_cells.DESIGN, 'cells': {c: {'nominal': int(c.split(':')[2]),
                                                     'effective': d1_cells.effective_answers(int(c.split(':')[2]))}
                                                 for c in cells.split()}}


def _run(cells, root, **kw):
    """compare() as the CLI calls it: the plan's count and design given."""
    return compare(root, cells, expect=kw.pop('expect', len(cells.split())),
                   plan_design=kw.pop('plan_design', _design(cells)), **kw)


def self_test():
    cases = failed = 0

    def expect(label, ok):
        nonlocal cases, failed
        cases += 1
        failed += 0 if ok else 1
        print(('ok   ' if ok else 'FAIL ') + label)

    def has(missing, *words):
        return any(all(w in m for w in words) for m in missing)

    # Jobs (up to 625 answers): one step per cell, its smoke summary and W x effective oracle answers.
    with tempfile.TemporaryDirectory() as root:
        eff = d1_cells.effective_answers(25)

        def make(variant, slow, oracle=eff, smoke=None):
            base = os.path.join(root, f'd1-pgsql-{variant}-25')
            d = os.path.join(base, 'd1')
            os.makedirs(d, exist_ok=True)
            _manifest(base, 'pgsql', variant)
            n = _requests(d, 'classic-w1', slow, oracle, other=4)
            _telemetry(d, 'classic-w1', n, slow)
            with open(os.path.join(d, 'matrix.jsonl'), 'w', encoding='utf-8') as f:
                f.write(json.dumps({'step': 'classic-w1', 'seconds': 60, 'result': 'PASS', 'samples': 1,
                                    'requests': n}) + '\n')
            with open(os.path.join(d, 'classic-w1-smoke.json'), 'w', encoding='utf-8') as f:
                json.dump(smoke or {'verdict': 'pass', 'sittings': {'total': 1, 'collected': 1, 'failed': 0},
                                    'outputs': {'ids': {'valid': [1]}}, 'executions': {'failed': 0}}, f)
            return d

        make('labbase', 3)
        rel = make('release', 1)
        cell = 'pgsql:labbase:25:1 pgsql:release:25:1'
        lines, missing = _run(cell, root)
        text = '\n'.join(lines)
        expect('a complete pair of jobs has no gap', missing == [])
        expect('the median ratio is said with its interval', 'median B/A 0.3' in text and '[' in text)
        expect('the throughput is said', f'({eff + 4 - 4}.0/min)' in text or f'({eff}.0/min)' in text)
        # Re-audit 2026122200 3.2, probe 1: an empty plan was a PASS.
        lines, missing = _run('', root)
        expect('RED probe 1: an empty plan is a gap, never a PASS', has(missing, 'PLAN', 'no cell'))
        lines, missing = compare(root, cell)
        expect('a plan without its count and design is a gap', has(missing, 'PLAN', '--expect')
               and has(missing, 'DESIGN'))
        lines, missing = _run(cell, root, expect=1)
        expect('a plan of another count than expected is a gap', has(missing, 'PLAN', '1 expected'))
        bad = _design(cell)
        bad['cells']['pgsql:labbase:25:1']['effective'] = 25
        lines, missing = _run(cell, root, plan_design=bad)
        expect('a design with the nominal count as the effective one is a gap', has(missing, 'DESIGN', 'labbase:25:1'))
        lines, missing = _run('pgsql:labbase:25 pgsql:release:25:1', root)
        expect('a cell that is no DB:VARIANT:ANSWERS:WORKERS is a gap', has(missing, 'PLAN', 'is not a cell'))
        lines, missing = _run('pgsql:labbase:25:1 pgsql:release:25:1 pgsql:labbase:25:5 pgsql:release:25:5', root)
        expect('a planned cell without data is a gap', has(missing, 'without data'))
        lines, missing = _run('pgsql:release:25:1', root)
        expect('a release leg without its pair is a gap', has(missing, 'other leg'))
        lines, missing = _run('pgsql:labbase:25:1 pgsql:release:25:1 pgsql:labbase:25:1', root, expect=3)
        expect('a cell named twice is a gap', has(missing, 'named twice'))
        make('release', 1, oracle=eff - 1)
        lines, missing = _run(cell, root)
        expect('a job short of W x effective oracle answers is INCOMPLETE', has(missing, 'INCOMPLETE', 'oracle answers'))
        make('release', 1, smoke={'verdict': 'pass', 'sittings': {'total': 1, 'collected': 0, 'failed': 1},
                                  'outputs': {'ids': {'valid': []}}, 'executions': {'failed': 1}})
        lines, missing = _run(cell, root)
        expect('a job whose sitting was not collected is NOT TERMINAL', has(missing, 'NOT TERMINAL', 'collected'))
        make('release', 1)
        os.remove(os.path.join(rel, 'classic-w1-smoke.json'))
        lines, missing = _run(cell, root)
        expect('a job without its smoke summary proves no end', has(missing, 'NOT TERMINAL', 'smoke.json'))
        make('release', 1)
        with open(os.path.join(rel, 'matrix.jsonl'), 'w', encoding='utf-8') as f:
            f.write(json.dumps({'step': 'classic-w1', 'seconds': 60, 'result': 'FAIL', 'samples': 1, 'requests': eff + 4,
                                'verdict_reasons': ['3 sittings failed']}) + '\n')
        lines, missing = _run(cell, root)
        expect('a step that failed is a FAILED gap with its reason', has(missing, 'FAILED', '3 sittings failed'))
        with open(os.path.join(rel, 'matrix.jsonl'), 'w', encoding='utf-8') as f:
            for _ in range(2):
                f.write(json.dumps({'step': 'classic-w1', 'seconds': 60, 'result': 'PASS', 'samples': 1,
                                    'requests': eff + 4}) + '\n')
        lines, missing = _run(cell, root)
        expect('two rows of one step: a gap, counted none', has(missing, '2 matrix rows'))
        make('release', 1)
        with open(os.path.join(rel, 'matrix.jsonl'), 'w', encoding='utf-8') as f:
            f.write(json.dumps({'step': 'classic-w1', 'seconds': 60, 'result': 'PASS', 'samples': 1,
                                'requests': eff + 3}) + '\n')
        lines, missing = _run(cell, root)
        expect('a matrix row counting other requests than the raw CSV is a gap', has(missing, 'requests disagree'))
        make('release', 1)
        with open(os.path.join(rel, 'classic-w1-requests.csv'), 'a', encoding='utf-8') as f:
            f.write('41,/x,POST,200,,9,,7,normal,1,1,c,local_catquizlab_oracle_answer,3,7,0\n')
        lines, missing = _run(cell, root)
        expect('a request without a duration is a missing sample', has(missing, 'MISSING SAMPLES', 'without a duration'))
        make('release', 1)
        with open(os.path.join(rel, 'classic-w1-requests.csv'), 'a', encoding='utf-8') as f:
            f.write('41,/x,POST,200,-5,9,,7,normal,1,1,c,local_catquizlab_worker_heartbeat,3,7,0\n')
        lines, missing = _run(cell, root)
        expect('a negative duration is an invalid sample', has(missing, 'MISSING SAMPLES', 'negative'))
        make('release', 1)
        with open(os.path.join(rel, 'classic-w1-samples.jsonl'), 'a', encoding='utf-8') as f:
            f.write('{"t": 2, "workers\n')
        lines, missing = _run(cell, root)
        expect('an unreadable sample line is a gap', has(missing, 'MISSING SAMPLES', 'unreadable sample'))
        make('release', 1)
        with open(os.path.join(rel, 'classic-w1-samples.jsonl'), 'a', encoding='utf-8') as f:
            f.write('Terminated: 15\n')
        lines, missing = _run(cell, root)
        expect('the sampler\'s stop notice as its last line is no sample and no gap', missing == [])
        with open(os.path.join(rel, 'classic-w1-samples.jsonl'), 'a', encoding='utf-8') as f:
            f.write(_sample(2))
        lines, missing = _run(cell, root)
        expect('a line after the stop notice is a gap', has(missing, 'MISSING SAMPLES', 'unreadable sample'))
        make('release', 1)
        with open(os.path.join(rel, 'classic-w1-samples.jsonl'), 'a', encoding='utf-8') as f:
            f.write(_sample(2))
        lines, missing = _run(cell, root)
        expect('more samples than the matrix row counts is a gap', has(missing, 'MISSING SAMPLES', 'the matrix row counts'))
        make('release', 1)
        os.remove(os.path.join(rel, 'classic-w1-spans.ndjson'))
        lines, missing = _run(cell, root)
        expect('the leg measured now must carry its spans too', has(missing, 'spans.ndjson'))
        make('release', 1)
        os.remove(os.path.join(rel, 'classic-w1-sqlstats.json'))
        lines, missing = _run(cell, root)
        expect('missing SQL statistics are a gap', has(missing, 'SQL statistics missing'))
        make('release', 1)
        os.remove(os.path.join(rel, 'matrix.jsonl'))
        try:
            lines, missing = _run(cell, root)
            expect('a step without matrix.jsonl is a named gap', has(missing, 'matrix.jsonl missing'))
        except OSError:
            expect('a step without matrix.jsonl is a named gap', False)
        # The manifests: of each part, and the same build on both sides.
        make('release', 1)
        os.remove(os.path.join(os.path.dirname(rel), 'manifest.json'))
        lines, missing = _run(cell, root)
        expect('a part without its manifest is a gap', has(missing, 'MANIFEST', 'manifest.json missing'))
        _manifest(os.path.dirname(rel), 'pgsql', 'release', commit='d' * 40)
        lines, missing = _run(cell, root)
        expect('A and B of two commits are not one pair', has(missing, 'MANIFEST', 'differ in commit'))
        _manifest(os.path.dirname(rel), 'pgsql', 'release', pins={'LEGACY_CATQUIZ_SHA': '0' * 40})
        lines, missing = _run(cell, root)
        expect('a leg without the engine pins of this checkout is a gap', has(missing, 'MANIFEST', 'does not carry'))
        _manifest(os.path.dirname(rel), 'pgsql', 'release')
        lines, missing = _run(cell, root, bind={'run': '9001', 'commit': 'c' * 40})
        expect('legs of the run and commit that compare them: no gap', missing == [])
        lines, missing = _run(cell, root, bind={'run': '9002'})
        expect('legs of another run than the comparison\'s are a gap', has(missing, 'MANIFEST', 'measured in run'))
        _manifest(os.path.dirname(rel), 'mariadb', 'release')
        lines, missing = _run(cell, root)
        expect('a leg on another database than its cell is a gap', has(missing, 'MANIFEST', 'not pgsql'))
        _manifest(os.path.dirname(rel), 'pgsql', 'labbase')
        lines, missing = _run(cell, root)
        expect('a release leg carrying the labbase diff is a gap', has(missing, 'MANIFEST', 'labbase.diff'))
        os.remove(os.path.join(os.path.dirname(rel), 'labbase.diff'))
        os.remove(os.path.join(root, 'd1-pgsql-labbase-25', 'labbase.diff'))
        lines, missing = _run(cell, root)
        expect('a labbase leg without its diff is a gap', has(missing, 'MANIFEST', 'no labbase.diff'))

    # Chains (2500 answers at 20 or 30 workers): one run, one experiment, the same sittings, each segment starting
    # where the one before ended, the end proven by structured content — or no comparison.
    with tempfile.TemporaryDirectory() as root:
        eff = d1_cells.effective_answers(2500)
        workers = 2
        cell = f'pgsql:labbase:2500:{workers} pgsql:release:2500:{workers}'
        split = (0, 1000, eff)

        def sittings(answered, done=False):
            return {str(i): {'status': STATUS_COLLECTED if done else STATUS_CANCELLED, 'tries': 2, 'engineattemptid': i + 1,
                             'answered': answered, 'hoststate': 'complete' if done else 'inprogress'}
                    for i in range(1, workers + 1)}

        def checked(after, expected=eff, problems=()):
            return {'experimentid': 1, 'runs': {'1': {'pool': eff, 'expected': expected, 'sittings': workers}},
                    'sittings': workers, 'problems': list(problems),
                    'attempts': {k: {'status': v['status'], 'engineattemptid': v['engineattemptid'],
                                     'answered': v['answered'], 'enginestate': v['hoststate']} for k, v in after.items()}}

        def segment(variant, seg, done, a0, a1, result='PASS', proofs=True, oracle=None, run='9001'):
            base = os.path.join(root, f'd1-pgsql-{variant}-2500-w{workers}-seg{seg}')
            d = os.path.join(base, 'd1')
            if os.path.isdir(base):
                shutil.rmtree(base)
            os.makedirs(d)
            _manifest(base, 'pgsql', variant, run=run)
            persisted = workers * (a1 - a0)
            n = _requests(d, f'seg{seg}', 1, persisted if oracle is None else oracle, other=3)
            _telemetry(d, f'seg{seg}', n)
            before, after = sittings(a0), sittings(a1, done)
            if seg == 1:
                # As the real segment 1 summary (D1 50874566701): queued, no engine attempt, no count yet.
                before = {k: {'status': 0, 'tries': 0, 'engineattemptid': 0, 'answered': None, 'hoststate': ''}
                          for k in before}
            with open(os.path.join(d, f'segment-{seg}.json'), 'w', encoding='utf-8') as f:
                json.dump({'experimentid': 1, 'done': done, 'problems': [], 'before': before, 'after': after,
                           'counts': {str(STATUS_COLLECTED if done else STATUS_CANCELLED): workers},
                           'answeredbefore': workers * a0, 'answeredafter': workers * a1}, f)
            with open(os.path.join(d, 'matrix.jsonl'), 'w', encoding='utf-8') as f:
                f.write(json.dumps({'step': f'seg{seg}', 'kind': 'segment', 'seconds': 60, 'result': result,
                                    'workers': workers, 'persons': workers,
                                    'samples': 1, 'requests': n, 'answered_before': workers * a0,
                                    'answered_after': workers * a1, 'done': done}) + '\n')
            if seg == 1:
                with open(os.path.join(d, 'design.json'), 'w', encoding='utf-8') as f:
                    json.dump({'nominal': 2500, 'effective': eff, 'poolitems': eff}, f)
            if done and proofs:
                with open(os.path.join(d, 'check.json'), 'w', encoding='utf-8') as f:
                    json.dump(checked(after), f)
                with open(os.path.join(d, 'check.txt'), 'w', encoding='utf-8') as f:
                    f.write('PASS\n')
                with open(os.path.join(d, 'lifecycle.ndjson'), 'w', encoding='utf-8') as f:
                    f.write(json.dumps({'meta': {'filter': {'experimentid': 1}}}) + '\n')
                    for i in after:
                        f.write(json.dumps({'attemptid': int(i), 'action': 'attempt_collected'}) + '\n')
                    f.write(json.dumps({'end': {'count': workers, 'nextcursor': None, 'complete': True}}) + '\n')
            return d

        def chain(variant):
            segment(variant, 1, False, split[0], split[1])
            return segment(variant, 2, True, split[1], split[2])

        chain('labbase')
        end = chain('release')
        lines, missing = _run(cell, root)
        expect('GREEN: two segments, the second ends the cell with its structured proofs: a comparison', missing == [])
        expect('the persisted answers of the segments are said', f'answers persisted in the segments {workers * eff}'
               in '\n'.join(lines))
        # Re-audit 2026122200 3.2, probe 2: both legs one segment of 1 answer, done, check.txt "PASS", lifecycle {}.
        with tempfile.TemporaryDirectory() as probe:
            for variant in ('labbase', 'release'):
                base = os.path.join(probe, f'd1-pgsql-{variant}-2500-w20-seg1')
                d = os.path.join(base, 'd1')
                os.makedirs(d)
                _manifest(base, 'pgsql', variant)
                n = _requests(d, 'seg1', 1, 1)
                _telemetry(d, 'seg1', n)
                with open(os.path.join(d, 'matrix.jsonl'), 'w', encoding='utf-8') as f:
                    f.write(json.dumps({'step': 'seg1', 'kind': 'segment', 'seconds': 60, 'result': 'PASS',
                                        'samples': 1, 'requests': n, 'answered_before': 0, 'answered_after': 1,
                                        'done': True}) + '\n')
                with open(os.path.join(d, 'check.txt'), 'w', encoding='utf-8') as f:
                    f.write('PASS\n')
                with open(os.path.join(d, 'lifecycle.ndjson'), 'w', encoding='utf-8') as f:
                    f.write('{}\n')
            lines, missing = _run('pgsql:labbase:2500:20 pgsql:release:2500:20', probe)
            expect('RED probe 2: legs of 1 answer with a text PASS are no measurement', bool(missing)
                   and has(missing, 'NOT TERMINAL') and has(missing, 'INCOMPLETE', '50040 expected'))
            expect('RED probe 2: the missing segment summary is named', has(missing, 'segment-1.json missing'))
        # The same part missing or altered on both sides: still red (not a symmetric "pair").
        for name in ('check.json', 'lifecycle.ndjson'):
            chain('labbase')
            chain('release')
            for v in ('labbase', 'release'):
                os.remove(os.path.join(root, f'd1-pgsql-{v}-2500-w{workers}-seg2', 'd1', name))
            lines, missing = _run(cell, root)
            expect(f'{name} missing on both sides: NOT TERMINAL on both', has(missing, 'NOT TERMINAL', 'A:', name)
                   and has(missing, 'NOT TERMINAL', 'B:', name))
        chain('labbase')
        chain('release')
        for v in ('labbase', 'release'):
            p = os.path.join(root, f'd1-pgsql-{v}-2500-w{workers}-seg2', 'd1', 'check.json')
            with open(p, 'w', encoding='utf-8') as f:
                json.dump({'runs': {'1': {'expected': 2500}}, 'sittings': workers, 'problems': []}, f)
        lines, missing = _run(cell, root)
        expect('a check held to the nominal 2500 on both sides is NOT TERMINAL', has(missing, 'A:', 'to 2502 answers')
               and has(missing, 'B:', 'to 2502 answers'))
        chain('labbase')
        chain('release')
        with open(os.path.join(end, 'check.json'), 'w', encoding='utf-8') as f:
            json.dump({'runs': {'1': {'expected': eff}}, 'sittings': workers, 'problems': ['sitting 1: x']}, f)
        lines, missing = _run(cell, root)
        expect('a check with a problem is NOT TERMINAL', has(missing, 'NOT TERMINAL', '1 problem'))
        chain('release')
        segment('release', 2, True, split[1], eff - 1)
        lines, missing = _run(cell, root)
        expect('done short of the effective answers is NOT TERMINAL', has(missing, 'NOT TERMINAL', 'not collected at'))
        segment('release', 1, False, split[0], split[1])
        segment('release', 2, True, split[1] + 1, eff)
        lines, missing = _run(cell, root)
        expect('a segment not starting where the one before ended is INCOMPLETE', has(missing, 'do not start where'))
        segment('release', 2, True, split[1], split[2], oracle=10)
        lines, missing = _run(cell, root)
        expect('more answers persisted than oracle answers asked is INCOMPLETE', has(missing, 'oracle answers asked'))
        segment('release', 2, True, split[1], split[2], run='9002')
        lines, missing = _run(cell, root)
        expect('segments of two runs are no chain', has(missing, 'MANIFEST', 'different runs'))
        p1 = os.path.join(root, f'd1-pgsql-release-2500-w{workers}-seg1', 'd1', 'segment-1.json')
        with open(p1, encoding='utf-8') as f:
            one = json.load(f)
        one['before']['1'] = {'status': 10, 'tries': 1, 'engineattemptid': 5, 'answered': None, 'hoststate': ''}
        with open(p1, 'w', encoding='utf-8') as f:
            json.dump(one, f)
        lines, missing = _run(cell, root)
        expect('a started sitting without a count is no state', has(missing, "the sittings' answers None"))
        segment('release', 1, False, split[0], split[1])
        segment('release', 2, True, split[1], split[2])
        p2 = os.path.join(root, f'd1-pgsql-release-2500-w{workers}-seg2', 'd1', 'segment-2.json')
        with open(p2, encoding='utf-8') as f:
            two = json.load(f)
        two['after']['1']['engineattemptid'] = 99
        with open(p2, 'w', encoding='utf-8') as f:
            json.dump(two, f)
        lines, missing = _run(cell, root)
        expect('another engine attempt within a segment is a gap', has(missing, 'changed their engine attempt'))
        segment('release', 2, False, split[1], 2000)
        lines, missing = _run(cell, root)
        expect('a chain whose last segment is open is NOT TERMINAL', has(missing, 'NOT TERMINAL', 'none ended'))
        segment('release', 2, True, split[1], split[2], result='FAIL')
        lines, missing = _run(cell, root)
        expect('a segment that failed is FAILED', has(missing, 'FAILED', 'seg2'))
        segment('release', 2, True, split[1], split[2])
        segment('release', 3, False, eff, eff)
        lines, missing = _run(cell, root)
        expect('a segment played after the end is a gap', has(missing, 'after the cell ended'))
        shutil.rmtree(os.path.join(root, f'd1-pgsql-release-2500-w{workers}-seg3'))
        os.remove(os.path.join(root, f'd1-pgsql-release-2500-w{workers}-seg1', 'd1', 'design.json'))
        lines, missing = _run(cell, root)
        expect('segment 1 without its design.json is INCOMPLETE', has(missing, 'design.json'))
        shutil.rmtree(os.path.join(root, f'd1-pgsql-release-2500-w{workers}-seg1'))
        lines, missing = _run(cell, root)
        expect('a chain without segment 1 is INCOMPLETE', has(missing, 'INCOMPLETE', 'not a chain'))
        # Re-audit 2026122201 4.1: row, summary, states, check and lifecycle must say the same, in every direction.
        def edited(name, change, seg=2):
            chain('labbase')
            d = chain('release')
            d = d if seg == 2 else os.path.join(root, f'd1-pgsql-release-2500-w{workers}-seg{seg}', 'd1')
            path = os.path.join(d, name)
            if name.endswith('.ndjson'):
                with open(path, encoding='utf-8') as f:
                    data = [json.loads(x) for x in f]
                change(data)
                with open(path, 'w', encoding='utf-8') as f:
                    f.write(''.join(json.dumps(x) + '\n' for x in data))
            elif name == 'matrix.jsonl':
                with open(path, encoding='utf-8') as f:
                    data = json.loads(f.read())
                change(data)
                with open(path, 'w', encoding='utf-8') as f:
                    f.write(json.dumps(data) + '\n')
            else:
                with open(path, encoding='utf-8') as f:
                    data = json.load(f)
                change(data)
                with open(path, 'w', encoding='utf-8') as f:
                    json.dump(data, f)
            return _run(cell, root)[1]

        def put(*path, value):
            def change(data):
                for k in path[:-1]:
                    data = data[k]
                data[path[-1]] = value
            return change

        expect('GREEN: the rewritten chain without a change has no gap', edited('check.json', lambda x: None) == [])
        negatives = (
            ('the row says done, the summary not', 'segment-2.json', put('done', value=False), 'contradict'),
            ('the summary says done, the row not', 'matrix.jsonl', put('done', value=False), 'contradict'),
            ('done as text is neither true nor false', 'matrix.jsonl', put('done', value='true'), 'neither true nor false'),
            ('the row counts other answers than the summary', 'matrix.jsonl', put('answered_after', value=5000),
             'the matrix row counts'),
            ('a summary with a problem', 'segment-2.json', put('problems', value=['x']), 'names problems'),
            ('the row of another number of workers', 'matrix.jsonl', put('workers', value=1), 'worker(s)'),
            ('the counts by status are not the sittings', 'segment-2.json', put('counts', value={'20': 1}), 'by status'),
            ('a cancelled sitting in the end segment', 'segment-2.json', put('after', '1', 'status', value=45),
             'said to end the cell'),
            ('an attempt in progress in the end segment', 'segment-2.json', put('after', '1', 'hoststate', value='inprogress'),
             'said to end the cell'),
            ('two sittings on one engine attempt', 'segment-2.json', put('after', '1', 'engineattemptid', value=3),
             'an attempt of its own'),
            ('a check of another experiment', 'check.json', put('experimentid', value=2), 'check.json is of experiment'),
            ('a check that names no sitting', 'check.json', put('attempts', value=[]), 'did not check'),
            ('a check of another engine attempt', 'check.json', put('attempts', '1', 'engineattemptid', value=77),
             'did not check'),
            ('a lifecycle of another experiment', 'lifecycle.ndjson', lambda x: x[0]['meta']['filter'].update(experimentid=2),
             'lifecycle.ndjson is of experiment'),
            ('a lifecycle whose end counts other entries', 'lifecycle.ndjson', lambda x: x[-1]['end'].update(count=9),
             'its end counts'),
            ('a lifecycle with a foreign sitting', 'lifecycle.ndjson', lambda x: x[1].update(attemptid=99), 'did not play'),
        )
        for label, name, change, words in negatives:
            expect(f'RED: {label}', has(edited(name, change), words))
        expect('RED: a middle segment with a failed sitting', has(
            edited('segment-1.json', lambda x: (x['after']['1'].update(status=40), x.update(counts={'40': 1, '45': 1})), 1),
            'neither stopped'))
        expect('RED: a middle segment whose sittings all ended says so', has(
            edited('segment-1.json', lambda x: x.update(after=sittings(eff, True), counts={'20': workers}), 1),
            'every sitting has ended'))
        expect('RED: a sitting losing a try between two segments', has(
            edited('segment-2.json', put('before', '1', 'tries', value=1)), 'do not start where'))
        # Four segments, the planned most, and one segment that ends the cell alone: both are measurements.
        for v in ('labbase', 'release'):
            for seg, (a0, a1) in enumerate(((0, 700), (700, 1400), (1400, 2100), (2100, eff)), 1):
                segment(v, seg, seg == 4, a0, a1)
        expect('GREEN: a chain of four segments, the last one ends it', _run(cell, root)[1] == [])
        for v in ('labbase', 'release'):
            for seg in (2, 3, 4):
                shutil.rmtree(os.path.join(root, f'd1-pgsql-{v}-2500-w{workers}-seg{seg}'))
            segment(v, 1, True, 0, eff)
        expect('GREEN: one segment that ends the cell alone', _run(cell, root)[1] == [])
        # The auditor's probe itself, both legs: row done, summary not, all cancelled in progress, no check, no lifecycle.
        for v in ('labbase', 'release'):
            d = segment(v, 1, False, 0, eff)
            with open(os.path.join(d, 'matrix.jsonl'), encoding='utf-8') as f:
                row = json.loads(f.read())
            with open(os.path.join(d, 'matrix.jsonl'), 'w', encoding='utf-8') as f:
                f.write(json.dumps(dict(row, done=True)) + '\n')
        missing = _run(cell, root)[1]
        expect('RED probe 23.12.: done by the row alone on both legs is NOT TERMINAL', all(
            has(missing, 'NOT TERMINAL', side, words) for side in ('A:', 'B:')
            for words in ('contradict', 'said to end', 'check.json', 'lifecycle.ndjson')))
        # Telemetry fields: a request or a sample without its figures is no measurement of it.
        segment('release', 1, True, 0, eff)
        d = segment('labbase', 1, True, 0, eff)
        path = os.path.join(d, 'seg1-requests.csv')
        with open(path, encoding='utf-8') as f:
            lines = f.read().split('\n')
        lines[1] = lines[1].replace(',9,', ',nan,')
        with open(path, 'w', encoding='utf-8') as f:
            f.write('\n'.join(lines))
        with open(os.path.join(d, 'seg1-samples.jsonl'), 'w', encoding='utf-8') as f:
            f.write('{"time": 1}\n')
        missing = _run(cell, root)[1]
        expect('RED: a request without a finite figure', has(missing, 'MISSING SAMPLES', 'request(s) of seg1 without a finite'))
        expect('RED: a sample without its fields', has(missing, 'MISSING SAMPLES', 'sample(s) in seg1-samples'))
        d = segment('labbase', 1, True, 0, eff)
        path = os.path.join(os.path.dirname(d), 'manifest.json')
        with open(path, encoding='utf-8') as f:
            m = json.load(f)
        m['engine']['manifest'] = m['engine']['manifest'].replace('local_catquiz ', 'X ').replace(
            'mod_adaptivequiz ', 'local_catquiz ').replace('X ', 'mod_adaptivequiz ')
        with open(path, 'w', encoding='utf-8') as f:
            json.dump(m, f)
        expect('RED: the pins at each other\'s components', has(_run(cell, root)[1], 'MANIFEST', 'does not carry'))
    print(f'{cases - failed} of {cases} cases as expected.')
    return 0 if failed == 0 else 1


def main(argv):
    if argv[1:2] == ['--self-test']:
        return self_test()
    if len(argv) < 3 or len(argv) % 2 == 0:
        print(__doc__)
        return 2
    opts = dict(zip(argv[3::2], argv[4::2]))
    unknown = sorted(set(opts) - {'--references', '--reference-root', '--expect', '--design', '--run', '--commit'})
    if unknown:
        print(f'D1 comparison: unknown option(s) {unknown}')
        return 2
    references = None
    if opts.get('--references'):
        references = read_json(opts['--references'])
        if not isinstance(references, list):
            print('D1 comparison: the plan\'s references are unreadable')
            return 1
    plan_design = read_json(opts['--design']) if opts.get('--design') else None
    bind = {k: opts[f'--{k}'] for k in ('run', 'commit') if opts.get(f'--{k}')}
    out, gaps = compare(argv[1], argv[2], references, opts.get('--reference-root'), expect=opts.get('--expect'),
                        plan_design=plan_design, bind=bind)
    print('D1 paired comparison (A: the variant, B: release)')
    print('\n'.join(out))
    for g in gaps:
        print('GAP ' + g)
    kinds = {}
    for g in gaps:
        kinds[g.split(':', 1)[0]] = kinds.get(g.split(':', 1)[0], 0) + 1
    print(f'\n{len(gaps)} gap(s): ' + ', '.join(f'{k} {n}' for k, n in sorted(kinds.items())) + ' — NOT A PASS.'
          if gaps else '\nEvery planned cell measured, terminal and paired: PASS.')
    return 1 if gaps else 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
