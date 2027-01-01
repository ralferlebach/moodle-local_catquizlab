#!/usr/bin/env python3
"""D1: the cells of the campaign, which of them a dispatch plays, and how (#177 AK01/AK03/DoD01/DoD02, #183 AK04/AK05/
DoD03; order of 08.12.2026: only the cells still missing, one consolidated measurement).

A cell is DB:VARIANT:ANSWERS:WORKERS —
  DB       pgsql | mariadb
  VARIANT  release  the commit dispatched, its release engine set
           labbase  the same commit and engine set, with the oracle's question lookup as it was before #183 AK01 (the
                    whole question usage loaded per answer, d1-lab-baseline.py): the lab's optimisation alone differs
           engprev  the same commit with the previous engine set (the engine's change alone differs)
  ANSWERS  25 | 100 | 625 | 2500 (classical sittings: each sitting answers that many questions)
  WORKERS  1 | 5 | 20 | 30 (above 30 only with the operator's approval: not accepted here)

The original matrix of #183 DoD03 is {pgsql, mariadb} x {labbase, release} x {25, 100, 625, 2500} x {1, 5, 20, 30}:
64 cells, before (labbase) and after (release) paired cell by cell. COVERED holds the cells measured validly, each with
the evidence that carries it (re-audit 16.12.2026: the 20 MariaDB cells of run 134224899386 whose step passed in a green
job, both legs of each pair); "missing" plays only the others.

Selection (the dispatch's `cells` input): "missing" (the original matrix without COVERED), "all", or a list of cells,
each part may be "*" (pgsql:*:2500:30). Unknown values end the plan red, nothing is guessed. The selection is named
before anything is measured, and it must hold exactly as many cells as the dispatch's `expect` input says (re-audit
2026121800 5.2: D1 50507193371 was asked for one cell and measured nine — the input's default was "missing"); there is
no default and no fallback to the missing cells.

Answers (re-audit 2026121800 5.3): ANSWERS is the nominal count of a cell. A classical sitting answers its whole pool,
which smoke.php makes of three subscales of max(12, ceil(2 * floor(ANSWERS / 2) / 3)) items — 36, 102, 624 and 2502
for 25, 100, 625 and 2500. The plan manifests both counts per cell before anything is played (`nominal`,
`effective`); d1-segment.sh refuses a prepared pool of another size and checks the finished traces against the
effective count, never against the nominal one nor against whatever the run happened to hold.

Plan: cells of up to 625 answers, and of 2500 answers at 1 or 5 workers, are steps of one job per DB, variant and
answer count (load_matrix.sh plays the steps one after another); a cell of 2500 answers at 20 or 30 workers does not
fit one job (estimate below) and is played in segments, as the long run of #172 is (d1-segment.sh, up to 4 segments).

    d1_cells.py plan --cells "missing" --expect N [--manifest d1-manifest.json] [--github-output FILE]
                                                                 the jobs, as JSON for the workflow's matrices; with
                                                                 the merged manifest (d1_manifest.py) its covered cells
                                                                 are not played again
    d1_cells.py estimate --cells "missing"                       minutes per cell and in all
    d1_cells.py self-test
"""
import json
import os
import sys

DBS = ('pgsql', 'mariadb')
VARIANTS = ('release', 'labbase', 'engprev')
ANSWERS = (25, 100, 625, 2500)
WORKERS = (1, 5, 20, 30)
ORIGINAL_VARIANTS = ('labbase', 'release')

# Cells already measured validly (same campaign design: paired, Apache + PHP-FPM, both legs on the same commit and
# engine set, full telemetry). None so far; see analyse/d1-zellen.md for every existing measurement and why it does
# not carry a D1 cell. An entry: 'db:variant:answers:workers': 'evidence (run/job/artefact)'.
# The D1 dispatch of 16.12.2026 (workflow run 134224899386, commit 53a9df9): a cell counts when its step passed (every
# sitting collected, no 5xx, no fatal, telemetry complete: d1_telemetry_check) in a job that ended green. The four
# MariaDB 625 jobs passed their steps but ended red (classic-w30 without traces): not counted, w1–w20 included, since
# their reports come from the same job. PostgreSQL: no cell (the extension was enabled in the wrong order).
COVERED = {
    'mariadb:%s:%d:%d' % (variant, answers, workers):
        'D1 run 134224899386 (commit 53a9df9), job measure, artefact d1-mariadb-%s-%d' % (variant, answers)
    for variant in ORIGINAL_VARIANTS
    for answers, workers in ((25, 1), (25, 5), (25, 20), (25, 30), (100, 1), (100, 5), (100, 20), (100, 30),
                             (2500, 1), (2500, 5))
}
# The D1 dispatch of 16./17.12.2026 (workflow run 49918437499, build 2026121700, commit 0d5eaf0), accepted by the
# auditor's own reading of the original artefacts (re-audit of build 2026121701, 17.12.2026, section 5.1: d1_manifest.py
# and d1_telemetry_check.py on the downloaded ZIPs): 35 further cells, 55 of 64 in all. Not covered: pgsql labbase
# 625/30 (no requests, no traces) and the eight segmented 2500/20 and 2500/30 cells (segment 1 red).
_ARTEFACTS_49918437499 = {
    ('pgsql', 'labbase', 25): 17056960472, ('pgsql', 'release', 25): 17058610350,
    ('pgsql', 'labbase', 100): 17056363942, ('pgsql', 'release', 100): 17058154167,
    ('pgsql', 'labbase', 625): 17078069366, ('pgsql', 'release', 625): 17068134678,
    ('pgsql', 'labbase', 2500): 17064224337, ('pgsql', 'release', 2500): 17069698105,
    ('mariadb', 'labbase', 625): 17068769269, ('mariadb', 'release', 625): 17070547657,
}
for (_db, _variant, _answers), _artefact in _ARTEFACTS_49918437499.items():
    for _workers in ((1, 5) if _answers == 2500 else WORKERS):
        if (_db, _variant, _answers, _workers) == ('pgsql', 'labbase', 625, 30):
            continue
        COVERED['%s:%s:%d:%d' % (_db, _variant, _answers, _workers)] = (
            'D1 run 49918437499 (commit 0d5eaf0), artefact %d d1-%s-%s-%d, accepted in the re-audit of 17.12.2026'
            % (_artefact, _db, _variant, _answers))
# pgsql labbase 625/30, the one cell of run 49918437499 without requests or traces, measured in D1 run 50507193371
# (commit 51041da, job 155844760745, artefact 17325121245 d1-pgsql-labbase-625) and revalidated offline against its
# reference leg (104 files, 18 720 oracle answers per leg; 177-183-d1-pg625-30-offline.txt of build 2026122200):
# accepted in the re-audit of 22.12.2026, section 3.3 — not measured again.
COVERED['pgsql:labbase:625:30'] = (
    'D1 run 50507193371 (commit 51041da), job 155844760745, artefact 17325121245 d1-pgsql-labbase-625, revalidated '
    'offline and accepted in the re-audit of 22.12.2026')
# The measurement design of a D1 cell that is not segmented (load_matrix in the job "measure"): the same in run
# 49918437499 and now. A change of the measuring path counts it up, and accepted cells of an older design then pair
# with nothing.
DESIGN = 1
# What made the cells of run 49918437499: commit 0d5eaf0, the release engine set of .github/engine-pins.env (both
# variants), DESIGN 1. Between 0d5eaf0 and build 2026121702 the plugin changed in result evaluation and in the
# collection of a finished sitting (#197) and in D1's segmented path; not in the requests a worker makes per answer
# (start, question, answer, oracle) nor in load_matrix. A leg accepted from that run pairs with a new leg as long as
# the engine set and DESIGN are the same.
ACCEPTED_FROM = {'49918437499': {'commit': '0d5eaf0290e98124236f0e62181934fb708bf507', 'design': 1,
                                  'moodle': 'MOODLE_405_STABLE', 'artefacts': _ARTEFACTS_49918437499, 'pins': {
    'LEGACY_CATQUIZ_SHA': 'b59e40da7b76ca76c0032d301f0117fe44cd1c75',
    'LEGACY_ADAPTIVEQUIZ_SHA': 'd4139530ff808c7eddd7f8dfabc5b45f2963ebbc',
    'LEGACY_CATMODEL_SHA': '4b23376d4b9e082cfe2a02d729410ad3c9f8b46c'}}}
# The pages of a sitting's collection and finalisation: changed after 0d5eaf0 (#197, the collection of a finished
# sitting), so a leg of this checkout and a historical reference differ there by the commit, not by the lab's
# optimisation. The comparison shows them apart, as a before/after of the commits (re-audit 2026121703, section 5.1).
COLLECTION_PAGES = ('local_catquizlab_job_complete', 'local_catquizlab_sitting_state', 'local_catquizlab_sitting_bind')
PINS_FILE = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'engine-pins.env')


def release_pins(path=PINS_FILE):
    """The release engine set this checkout plays: KEY=SHA lines of engine-pins.env."""
    pins = {}
    try:
        with open(path, encoding='utf-8') as f:
            for line in f:
                line = line.strip()
                if line and not line.startswith('#') and '=' in line:
                    k, v = line.split('=', 1)
                    pins[k] = v
    except OSError:
        pass
    return pins


def compatible_partner(cell, pins=None):
    """The provenance of an accepted leg that may pair with a new one, or None."""
    ref = reference(cell, pins)
    return None if ref is None else ref['provenance']


def reference(cell, pins=None):
    """The accepted leg CELL as the historical reference of a pair, or None (re-audit 2026121703, section 5.1).

    Everything the comparison needs to fetch it and to check it independently: the run, the artefact (id and name),
    the step in it, the commit, the release engine set and the design it was measured with, and the pages that are
    compared as a before/after of the commits only."""
    provenance = COVERED.get(cell)
    if provenance is None:
        return None
    for run, made in ACCEPTED_FROM.items():
        if run not in provenance:
            continue
        current = release_pins() if pins is None else pins
        if made['design'] != DESIGN or not all(current.get(k) == v for k, v in made['pins'].items()):
            return None
        db, variant, answers, workers = cell.split(':')
        artefact = made['artefacts'].get((db, variant, int(answers)))
        if artefact is None:
            return None
        return {'mate': cell, 'run': run, 'artifact': artefact, 'name': f'd1-{db}-{variant}-{answers}',
                'step': f'classic-w{workers}', 'commit': made['commit'], 'design': made['design'],
                'moodle': made['moodle'], 'pins': dict(made['pins']), 'collection': list(COLLECTION_PAGES),
                'provenance': provenance + f' (commit {made["commit"][:7]}, same engine set and design)'}
    return None


# The nine cells the re-audit of 17.12.2026 left open (section 5.1), in its order; pgsql labbase 625/30 accepted since
# (re-audit of 22.12.2026), the eight segmented 2500/20 and 2500/30 cells open.
OPEN_20261217 = ('pgsql:labbase:625:30 pgsql:labbase:2500:20 pgsql:labbase:2500:30 pgsql:release:2500:20 '
                 'pgsql:release:2500:30 mariadb:labbase:2500:20 mariadb:labbase:2500:30 mariadb:release:2500:20 '
                 'mariadb:release:2500:30')
OPEN_20261222 = ' '.join(k for k in OPEN_20261217.split() if k != 'pgsql:labbase:625:30')

# Seconds per answer of one sitting at answer position p, by workers on the CI runner (4 CPUs, Apache + PHP-FPM 64):
# a + b * p. From the evidence (analyse/d1-zellen.md, section "Laufzeit"): W1 from the single sittings of 2502 answers
# (3271 s legacy, Acceptance 47519877490 job 145673839952) and the local 0.7.85 profile (attempt.php +0.54 ms per
# answer); W20 from segment 1 of the twenty sittings (5.9 s at 306, 9.0 at 965, 13.1 at 1809 answers, same run); W5
# from the #110 throughput (240.9 vs 113.3 answers/min at W1); W30 from W20 times 1.5 (the throughput saturates from
# 12 workers on: 259.5/255.4/222.2 answers/min at 12/25/50). An estimate for the time budget, not a measurement.
RATE = {1: (0.60, 0.00056), 5: (1.40, 0.0013), 20: (4.43, 0.0048), 30: (6.6, 0.0072)}
# MariaDB and the labbase oracle are not measured: a margin.
MARGIN = 1.35
SETUP_MIN = 25
JOB_LIMIT_MIN = 330
# Minutes of play per segment (re-audit 2026121701): the 330-minute step less 45 kept for the checkpoint and the reports
# (d1-segment.sh POST_MIN) and about 35 for the preparation of the pool (segment 1) or the restore (segments 2-4). Before,
# 290 minutes of play were planned inside the same step as both, and all eight segment-1 jobs of run 49918437499 were red.
SEGMENT_MIN = 250
SEGMENTS = 4



def cell_seconds(answers, workers):
    a, b = RATE[workers]
    return answers * (a + b * answers / 2.0)


def cell_minutes(answers, workers):
    return cell_seconds(answers, workers) * MARGIN / 60.0


# smoke.php's sizing of a classical pool (cli/smoke.php, "Enough items to answer $minanswers of them"): the D1 steps and
# segments prepare with --minanswers = ANSWERS / 2, three subscales, at least 12 items each.
SUBSCALES = 3


def effective_answers(answers):
    """The answers a classical sitting of a cell of ANSWERS nominal answers really gives: its whole pool."""
    minanswers = int(answers) // 2
    peritem = max(12, -(-(minanswers * 2) // SUBSCALES))
    return peritem * SUBSCALES


def segmented(answers, workers):
    return answers == 2500 and workers >= 20


def parse_cell(text):
    parts = text.split(':')
    if len(parts) != 4:
        raise ValueError(f'not a cell (DB:VARIANT:ANSWERS:WORKERS): {text!r}')
    return parts


def expand(token):
    db, variant, answers, workers = parse_cell(token)
    dbs = DBS if db == '*' else (db,)
    variants = ORIGINAL_VARIANTS if variant == '*' else (variant,)
    answerss = ANSWERS if answers == '*' else (answers,)
    workerss = WORKERS if workers == '*' else (workers,)
    out = []
    for d in dbs:
        if d not in DBS:
            raise ValueError(f'unknown database {d!r}')
        for v in variants:
            if v not in VARIANTS:
                raise ValueError(f'unknown variant {v!r}')
            for a in answerss:
                if not str(a).isdigit() or int(a) not in ANSWERS:
                    raise ValueError(f'unknown answer count {a!r}')
                for w in workerss:
                    if not str(w).isdigit() or int(w) not in WORKERS:
                        raise ValueError(f'unknown worker count {w!r} (above 30 only with the operator\'s approval)')
                    out.append((d, v, int(a), int(w)))
    return out


def original():
    return [(d, v, a, w) for d in DBS for v in ORIGINAL_VARIANTS for a in ANSWERS for w in WORKERS]


def key(cell):
    return '%s:%s:%d:%d' % cell


def select(spec):
    spec = ' '.join(spec.split())
    if spec == '':
        raise ValueError('no cells selected')
    if spec == 'all':
        cells = original()
    elif spec == 'missing':
        cells = [c for c in original() if key(c) not in COVERED]
    else:
        cells = []
        for token in spec.split(' '):
            cells.extend(expand(token))
    seen = []
    for c in cells:
        if c not in seen:
            seen.append(c)
    return seen


def plan(cells):
    """steps: one job per (db, variant, answers) with its workers; chains: one segmented cell each."""
    groups = {}
    chains = []
    for c in cells:
        d, v, a, w = c
        if segmented(a, w):
            minutes = cell_minutes(a, w)
            segments = int(-(-minutes // SEGMENT_MIN))
            if segments > SEGMENTS:
                raise ValueError(f'{key(c)}: about {minutes:.0f} min, more than {SEGMENTS} segments')
            chains.append({'db': d, 'variant': v, 'answers': a, 'workers': w, 'cell': key(c),
                           'line': f'd1-{d}-{v}-{a}-w{w}', 'estimate': round(minutes), 'segments': segments,
                           'nominal': a, 'effective': effective_answers(a),
                           # The play of each segment the plan counts on: d1-segment.sh takes it (re-audit 2026121702).
                           'segmentmin': SEGMENT_MIN})
            continue
        groups.setdefault((d, v, a), []).append(w)
    steps = []
    for (d, v, a), ws in sorted(groups.items(), key=lambda kv: (kv[0][0], kv[0][1], kv[0][2])):
        ws = sorted(ws)
        minutes = sum(cell_minutes(a, w) for w in ws)
        # The time limit of each step: twice the estimate of the step, at least 20 minutes.
        steplimit = max(20, int(2 * max(cell_minutes(a, w) for w in ws)) + 1)
        total = SETUP_MIN + minutes
        if total > JOB_LIMIT_MIN:
            raise ValueError(f'{d}:{v}:{a}: about {total:.0f} min for workers {ws}, more than one job takes')
        steps.append({'db': d, 'variant': v, 'answers': a, 'workers': ' '.join(str(w) for w in ws),
                      'cells': ' '.join(key((d, v, a, w)) for w in ws), 'minutes': steplimit,
                      'nominal': a, 'effective': effective_answers(a),
                      'estimate': round(total)})
    # Every leg's pair must be in the plan, or accepted already as a compatible measurement (re-audit 2026121702,
    # D1 50053782633: the nine open cells were refused, as pgsql labbase 625/30's release leg is accepted, not
    # replanned). A cell without either is no comparison (#183 DoD03).
    unpaired = []
    partners = {}
    references = []
    for c in cells:
        d, v, a, w = c
        other = 'labbase' if v in ('release',) else 'release'
        if v == 'engprev':
            other = 'release'
        mate = (d, other, a, w)
        if mate in cells:
            continue
        accepted = reference(key(mate))
        if accepted is not None:
            partners[key(c)] = accepted['provenance']
            references.append(dict(accepted, cell=key(c)))
        else:
            unpaired.append(key(c))
    return {'steps': steps, 'chains': chains, 'unpaired': unpaired, 'partners': partners, 'references': references}


def estimate_text(cells):
    p = plan(cells)
    lines = []
    total = 0
    for s in p['steps']:
        lines.append(f"job   {s['db']}:{s['variant']}:{s['answers']} workers {s['workers']}: ~{s['estimate']} min")
        total += s['estimate']
    longest_chain = 0
    for c in p['chains']:
        runner = c['estimate'] + SETUP_MIN * c['segments'] + 10 * c['segments']
        lines.append(f"chain {c['cell']}: ~{c['estimate']} min playing, {c['segments']} segment(s), ~{runner} runner-min")
        total += runner
        longest_chain = max(longest_chain, c['segments'] * (SEGMENT_MIN + SETUP_MIN + 15))
    longest_job = max([s['estimate'] for s in p['steps']] + [0])
    lines.append(f"cells {len(cells)}, jobs {len(p['steps'])}, chains {len(p['chains'])}, "
                 f"runner time ~{total / 60:.1f} h, wall time at least ~{max(longest_job, longest_chain) / 60:.1f} h "
                 f"(with enough parallel runners)")
    if p['unpaired']:
        lines.append('UNPAIRED: ' + ' '.join(p['unpaired']))
    return '\n'.join(lines)


def self_test():
    cases = 0
    failed = 0

    def check(label, ok):
        nonlocal cases, failed
        cases += 1
        if not ok:
            failed += 1
        print(('ok   ' if ok else 'FAIL ') + label)

    cells = select('all')
    check('the original matrix has 64 cells', len(cells) == 64)
    check('"missing" is the matrix without the covered cells, each covered cell part of it',
          len(select('missing')) == 64 - len(COVERED) and all(k in {key(c) for c in cells} for k in COVERED))
    check('the covered cells are paired (both legs of each)',
          [k for k in COVERED if not (k.replace(':labbase:', ':release:') in COVERED
                                      and k.replace(':release:', ':labbase:') in COVERED)] == [])
    p = plan(cells)
    check('2500 answers at 20 and 30 workers are chains: 8', len(p['chains']) == 8)
    check('every chain fits 4 segments', all(c['segments'] <= SEGMENTS for c in p['chains']))
    check('steps: 2 DBs x 2 variants x 4 answer counts = 16 jobs', len(p['steps']) == 16)
    check('2500 answers at 1 and 5 workers in one job', any(s['answers'] == 2500 and s['workers'] == '1 5'
                                                            for s in p['steps']))
    check('every job fits its time limit', all(s['estimate'] <= JOB_LIMIT_MIN for s in p['steps']))
    check('"missing" is the eight cells the re-audit of 22.12.2026 left open',
          sorted(key(c) for c in select('missing')) == sorted(OPEN_20261222.split()))
    check('the eight open cells: eight chains, no step', len(plan(select('missing'))['steps']) == 0
          and len(plan(select('missing'))['chains']) == 8)
    check('a segment plays at most what its step leaves after preparation and the checkpoint',
          SEGMENT_MIN + 35 + 45 <= JOB_LIMIT_MIN)
    check('the full matrix is paired', p['unpaired'] == [])
    one = select('pgsql:release:2500:20')
    check('one cell selected', one == [('pgsql', 'release', 2500, 20)])
    check('a single leg whose other leg is not accepted is said unpaired',
          plan(one)['unpaired'] == ['pgsql:release:2500:20'])
    check('a wildcard expands', len(select('mariadb:*:2500:*')) == 8)
    for bad in ('pgsql:release:625:50', 'oracle:release:25:1', 'pgsql:release:300:5', 'pgsql:rel:25:1',
                'pgsql:release:25', '', 'pgsql:release:x:1'):
        try:
            select(bad)
            ok = False
        except ValueError:
            ok = True
        check(f'refused: {bad!r}', ok)
    check('duplicates are played once', len(select('pgsql:release:25:1 pgsql:release:25:1')) == 1)
    before = len(select('missing'))
    COVERED['pgsql:labbase:2500:20'] = 'test'
    try:
        check('a covered cell leaves "missing"', len(select('missing')) == before - 1
              and ('pgsql', 'labbase', 2500, 20) not in select('missing'))
        check('an explicit list still plays a covered cell',
              select('pgsql:labbase:625:30') == [('pgsql', 'labbase', 625, 30)])
    finally:
        del COVERED['pgsql:labbase:2500:20']
    # The CLI path (re-audit 2026121800 5.2): no default selection, the count expected given, the selection named.
    import contextlib
    import io

    def cli(*args):
        out, err = io.StringIO(), io.StringIO()
        with contextlib.redirect_stdout(out), contextlib.redirect_stderr(err):
            code = main(['d1_cells.py', 'plan', *args])
        return code, out.getvalue(), err.getvalue()

    code, _out, err = cli()
    check('CLI plan without --cells: red, no fallback to "missing"', code == 1 and 'no default' in err)
    code, _out, err = cli('--cells', 'pgsql:labbase:625:30')
    check('CLI plan without --expect: red', code == 1 and '--expect' in err)
    code, out, err = cli('--cells', 'pgsql:labbase:625:30', '--expect', '9')
    check('one cell asked, nine expected: red, nothing planned', code == 1 and 'holds 1 cell(s), 9 expected' in err)
    code, out, err = cli('--cells', 'pgsql:labbase:625:30', '--expect', '1')
    check('one cell asked and expected: exactly that cell, no chain', code == 0
          and '= 1 cell(s): pgsql:labbase:625:30' in out and '"chains": "[]"' in out)
    code, out, err = cli('--cells', 'missing', '--expect', '8')
    check('CLI plan of "missing" expecting its eight cells: exit 0, no unpaired cell', code == 0 and 'without' not in
          err)
    code, out, err = cli('--cells', 'missing', '--expect', '9')
    check('CLI plan of "missing" expecting nine: red, nothing planned', code == 1 and 'holds 8 cell(s), 9 expected' in err)
    code, out, err = cli('--cells', 'missing')
    check('CLI plan of "missing" without --expect: red', code == 1 and '--expect' in err)
    code, out, err = cli('--cells', 'pgsql:labbase:625:3O', '--expect', '1')
    check('a typo is refused, not widened', code == 1 and 'unknown worker count' in err)
    check('nominal and effective answers: 25/36, 100/102, 625/624, 2500/2502',
          [effective_answers(a) for a in ANSWERS] == [36, 102, 624, 2502])
    check('every chain manifests nominal 2500 and effective 2502', all(
        c['nominal'] == 2500 and c['effective'] == 2502 for c in plan(select('missing'))['chains']))
    pm = plan(select('missing'))
    check('the eight open chains pair among themselves: no accepted partner needed, none unpaired',
          pm['unpaired'] == [] and list(pm['partners']) == [])
    pe = plan(select('pgsql:labbase:625:30'))
    check('pgsql labbase 625/30 asked explicitly still pairs with the accepted release leg of run 49918437499',
          pe['unpaired'] == [] and list(pe['partners']) == ['pgsql:labbase:625:30']
          and '49918437499' in pe['partners']['pgsql:labbase:625:30'])
    check('another engine set: the accepted leg does not pair', compatible_partner(
        'pgsql:release:625:30', pins={'LEGACY_CATQUIZ_SHA': 'other'}) is None)
    check('a leg neither planned nor accepted stays unpaired', plan(select('pgsql:labbase:2500:20'))['unpaired']
          == ['pgsql:labbase:2500:20'])
    check('this checkout plays the release set the accepted legs were measured with',
          all(release_pins().get(k) == v for k, v in ACCEPTED_FROM['49918437499']['pins'].items()))
    check('every chain carries the play per segment of the plan',
          all(c['segmentmin'] == SEGMENT_MIN for c in plan(select('missing'))['chains']))
    check('estimate: 2500 at W30 needs 4 segments',
          [c['segments'] for c in plan(select('pgsql:release:2500:30'))['chains']] == [4])
    print(f'{cases - failed} of {cases} cases as expected.')
    return 0 if failed == 0 else 1


def main(argv):
    if argv[1:2] == ['self-test']:
        return self_test()
    if len(argv) < 2 or argv[1] not in ('plan', 'estimate'):
        print(__doc__)
        return 2
    args = dict(zip(argv[2::2], argv[3::2]))
    if args.get('--manifest'):
        # The merged 64-cell manifest (d1_manifest.py, re-audit rev2 16.12.2026): the cells its validated sources carry
        # count as covered beside the static list; "missing" is then what neither carries.
        merged = json.load(open(args['--manifest'], encoding='utf-8'))
        for name, entry in (merged.get('cells') or {}).items():
            if entry.get('verdict') == 'COVERED' and name not in COVERED:
                COVERED[name] = 'd1_manifest.py: ' + ', '.join(str(s.get('name')) for s in entry.get('sources') or [])
    try:
        if not str(args.get('--cells', '')).strip():
            raise ValueError('no cells given (--cells): there is no default selection')
        cells = select(args['--cells'])
        if argv[1] == 'estimate':
            print(estimate_text(cells))
            return 0
        # The selection, named before anything is measured, and held to the count the dispatch expects.
        print(f'D1 plan: selection "{" ".join(args["--cells"].split())}" = {len(cells)} cell(s): '
              + ' '.join(key(c) for c in cells))
        expect = str(args.get('--expect', '')).strip()
        if not expect.isdigit():
            raise ValueError('the number of cells expected is not given (--expect N): a selection is never taken '
                             'unseen')
        if int(expect) != len(cells):
            raise ValueError(f'the selection holds {len(cells)} cell(s), {expect} expected: nothing is measured')
        p = plan(cells)
    except ValueError as e:
        print(f'D1 plan: {e}', file=sys.stderr)
        return 1
    if p['unpaired'] and args.get('--allow-unpaired') != 'true':
        print('D1 plan: cells without their other leg (no comparison): ' + ' '.join(p['unpaired']), file=sys.stderr)
        return 1
    for cell, accepted in sorted(p['partners'].items()):
        print(f'D1 plan: {cell} pairs with the accepted {accepted}')
    out = {'steps': json.dumps(p['steps']), 'chains': json.dumps(p['chains']),
           'hassteps': 'true' if p['steps'] else 'false', 'haschains': 'true' if p['chains'] else 'false',
           'cells': ' '.join(key(c) for c in cells),
           # The accepted legs the comparison fetches from their own run and checks (re-audit 2026121703, 5.1).
           'references': json.dumps(p['references']),
           'refids': ','.join(sorted({str(r['artifact']) for r in p['references']})),
           'refrun': ','.join(sorted({r['run'] for r in p['references']})),
           # Nominal and effective answers per cell, manifested before anything is played (5.3).
           'design': json.dumps({'design': DESIGN, 'cells': {key(c): {'nominal': c[2], 'effective':
                                 effective_answers(c[2])} for c in cells}})}
    print(estimate_text(cells))
    print('D1 design (before anything is played): ' + out['design'])
    if args.get('--github-output'):
        with open(args['--github-output'], 'a', encoding='utf-8') as f:
            for k, v in out.items():
                f.write(f'{k}={v}\n')
    else:
        print(json.dumps(out, indent=1))
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
