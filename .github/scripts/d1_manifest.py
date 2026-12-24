#!/usr/bin/env python3
"""D1: one 64-cell manifest from validated earlier and new artefacts (re-audit rev2 16.12.2026, #177 AK01/AK03/DoD01,
#183 AK04/AK05/DoD03, #172) — before anything is dispatched again.

The earlier D1 dispatch left artefacts of cells that may carry (the MariaDB 625 group, the 2500 segments); the static
list d1_cells.COVERED holds only the 20 MariaDB cells accepted so far. This script reads downloaded artefacts, checks each
one, and writes for every cell of the original matrix ({pgsql, mariadb} x {labbase, release} x {25, 100, 625, 2500} x
{1, 5, 20, 30}) one verdict with its sources:

  COVERED  every step of the cell has its whole telemetry (d1_telemetry_check.problems_of: requests without 5xx or
           fatal, raw requests, traces, spans, samples, DB health and statements), its matrix row says PASS or CAPACITY,
           the artefact's release manifest names the commit and the engine set that the scope allows (the commits
           given, the release pins of its line), the variant's job; a segmented cell (2500 answers at 20 or 30 workers)
           only with every segment's artefact so checked and the last segment terminal (its row done, the run checked:
           check.txt and lifecycle.ndjson) — a cell is never complete from part of its segments.
  RED      an artefact of the cell exists and fails a check: said which (a w30 without traces, a first segment red, a
           manifest of another commit or engine set, a file missing or empty). Not dispatched blindly again: the reason
           decides (#183: "fehlende Zellen explizit rot/offen").
  MISSING  no artefact of the cell was given — open.

Paired (#183 DoD03): a cell counts for the comparison only with its other leg (labbase/release of the same db, answers,
workers) COVERED as well; the manifest says which pairs are complete. The cells to measure are the others: printed as
the `cells` input of d1-attribution.yml, with the time estimate of d1_cells.py — a list for the owner to decide, never a
dispatch from here.

Each artefact directory is one downloaded artefact (its name as GitHub lists it, e.g. d1-mariadb-release-625 or
d1-mariadb-labbase-2500-w20-seg1), unpacked; beside its files an optional source.json says where it came from
({"artifact_id", "run_id", "job", "job_conclusion", "bytes", "sha256"} — from the API listing; what is absent is "not
verified", never assumed). Every file of an accepted source is hashed into the manifest.

    d1_manifest.py --artefacts DIR [--artefacts DIR ...] --pins engine-pins.env --commit SHA [--commit SHA ...]
                   --out d1-manifest.json
    d1_manifest.py --self-test
"""
import argparse
import hashlib
import json
import os
import re
import sys
import tempfile

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import d1_cells  # noqa: E402
import d1_telemetry_check  # noqa: E402

COVERED = 'COVERED'
RED = 'RED'
MISSING = 'MISSING'
NAME = re.compile(r'^d1-(pgsql|mariadb)-(labbase|release|engprev)-(\d+)(?:-w(\d+)-seg(\d+))?$')
LINE_OF_DB = {'pgsql': None, 'mariadb': None}


def sha256_of(path):
    digest = hashlib.sha256()
    with open(path, 'rb') as handle:
        for block in iter(lambda: handle.read(1 << 20), b''):
            digest.update(block)
    return digest.hexdigest()


def tree_digest(root):
    """Every file under root by relative path and content hash, sorted: what the manifest records of a source."""
    files = {}
    for base, _, names in os.walk(root):
        for name in names:
            path = os.path.join(base, name)
            files[os.path.relpath(path, root)] = sha256_of(path)
    digest = hashlib.sha256()
    for rel in sorted(files):
        digest.update(f'{rel}\0{files[rel]}\n'.encode())
    return digest.hexdigest(), len(files)


def read_pins(path):
    pins = {}
    with open(path) as handle:
        for line in handle:
            if '=' in line and not line.lstrip().startswith('#'):
                key, value = line.strip().split('=', 1)
                pins[key] = value
    return pins


def line_of(branch):
    return 'LEGACY' if str(branch or '').startswith('MOODLE_405') else 'M5'


def manifest_problems(manifest, commits, pins, variant):
    """Whether an artefact's release manifest is in scope: one of the commits, the release engine set of its line."""
    out = []
    if not isinstance(manifest, dict):
        return ['manifest.json missing or unreadable']
    commit = (manifest.get('catquizlab') or {}).get('commit')
    if commit not in commits:
        out.append(f'manifest of plugin commit {commit}, not in scope ({", ".join(sorted(commits))})')
    engine = manifest.get('engine') or {}
    expected_set = 'previous' if variant == 'engprev' else 'release'
    if engine.get('set') != expected_set:
        out.append(f"engine set {engine.get('set')!r}, the variant needs {expected_set!r}")
    if variant != 'engprev':
        line = line_of((manifest.get('moodle') or {}).get('branch'))
        for part, key in (('local_catquiz', 'CATQUIZ'), ('mod_adaptivequiz', 'ADAPTIVEQUIZ'),
                          ('adaptivequizcatmodel_catquiz', 'CATMODEL')):
            want = pins.get(f'{line}_{key}_SHA')
            have = str(engine.get(part) or '')
            if not want or want not in have.split():
                out.append(f'{part} {have or "missing"}, pin {want or "missing"}')
    return out


def matrix_row(outdir, step):
    rows = []
    path = os.path.join(outdir, 'matrix.jsonl')
    if os.path.isfile(path):
        for line in open(path, encoding='utf-8'):
            try:
                row = json.loads(line)
            except ValueError:
                continue
            if row.get('step') == step:
                rows.append(row)
    return rows[-1] if rows else None


def read_source(root):
    meta = {}
    path = os.path.join(root, 'source.json')
    if os.path.isfile(path):
        try:
            meta = json.load(open(path))
        except ValueError:
            meta = {'unreadable': True}
    digest, files = tree_digest(root)
    meta = {k: meta.get(k) for k in ('artifact_id', 'run_id', 'job', 'job_conclusion', 'bytes', 'sha256')} | {
        'name': os.path.basename(os.path.normpath(root)), 'files': files, 'tree_sha256': digest}
    unverified = [k for k in ('artifact_id', 'run_id', 'job', 'job_conclusion') if meta.get(k) in (None, '')]
    meta['not_verified'] = unverified
    return meta


def step_problems(outdir, step):
    """The step's whole telemetry and its matrix row (d1_telemetry_check, the job's own check), and the machine's."""
    problems = d1_telemetry_check.problems_of(outdir, step)
    if not d1_telemetry_check.vmstat_ok(outdir):
        problems.append('vmstat.txt: missing or empty')
    return problems


def judge(dirs, commits, pins):
    """{cell key: entry} for the 64 cells of the original matrix (and any other cell an artefact carries)."""
    plain = {}
    segments = {}
    unknown = []
    for root in dirs:
        name = os.path.basename(os.path.normpath(root))
        match = NAME.match(name)
        if not match:
            unknown.append(name)
            continue
        db, variant, answers, workers, seg = match.groups()
        if seg is None:
            plain[(db, variant, int(answers))] = root
        else:
            segments.setdefault((db, variant, int(answers), int(workers)), {})[int(seg)] = root
    cells = {}
    for cell in d1_cells.original() + [c for c in {(d, v, a, w) for (d, v, a, w) in segments} if c not in
                                       d1_cells.original()]:
        db, variant, answers, workers = cell
        entry = {'cell': d1_cells.key(cell), 'verdict': MISSING, 'problems': [], 'sources': [],
                 'accepted_before': d1_cells.COVERED.get(d1_cells.key(cell))}
        if d1_cells.segmented(answers, workers):
            parts = segments.get(cell, {})
            if parts:
                last = max(parts)
                for seg in sorted(parts):
                    root = parts[seg]
                    entry['sources'].append(read_source(root))
                    outdir = os.path.join(root, 'd1')
                    for p in step_problems(outdir, f'seg{seg}'):
                        entry['problems'].append(f'seg{seg}: {p}')
                    try:
                        manifest = json.load(open(os.path.join(root, 'manifest.json')))
                    except (OSError, ValueError):
                        manifest = None
                    entry['problems'] += [f'seg{seg}: {p}' for p in manifest_problems(manifest, commits, pins, variant)]
                missing = [s for s in range(1, last + 1) if s not in parts]
                if missing:
                    entry['problems'].append(f"segment(s) {missing} not given: no cell from part of its segments")
                outdir = os.path.join(parts[last], 'd1')
                row = matrix_row(outdir, f'seg{last}') or {}
                if not row.get('done'):
                    entry['problems'].append(f'seg{last} is not terminal (the run did not end there): no complete cell')
                for f in ('check.txt', 'lifecycle.ndjson'):
                    path = os.path.join(outdir, f)
                    if not os.path.isfile(path) or os.path.getsize(path) == 0:
                        entry['problems'].append(f'seg{last}: {f} missing or empty (the run is not checked)')
                entry['verdict'] = RED if entry['problems'] else COVERED
        else:
            root = plain.get((db, variant, answers))
            if root is not None:
                entry['sources'].append(read_source(root))
                entry['problems'] += step_problems(os.path.join(root, 'd1'), f'classic-w{workers}')
                try:
                    manifest = json.load(open(os.path.join(root, 'manifest.json')))
                except (OSError, ValueError):
                    manifest = None
                entry['problems'] += manifest_problems(manifest, commits, pins, variant)
                entry['verdict'] = RED if entry['problems'] else COVERED
        for source in entry['sources']:
            if source.get('job_conclusion') not in (None, '', 'success') and entry['verdict'] == COVERED:
                # The job ended red although this cell's step passed (the 625 group: the w30 step without traces):
                # said, the cell judged by its own step — the order's "6 rettbare 625er-Zellen".
                entry.setdefault('notes', []).append(
                    f"job {source.get('job')} ended {source.get('job_conclusion')}; this cell's own step passed")
        cells[entry['cell']] = entry
    # A cell the earlier acceptance carries (COVERED in d1_cells) and no artefact here contradicts stays COVERED by it.
    for key, entry in cells.items():
        if entry['verdict'] == MISSING and entry['accepted_before']:
            entry['verdict'] = COVERED
            entry['notes'] = entry.get('notes', []) + ['accepted earlier: ' + entry['accepted_before']]
    for key, entry in cells.items():
        db, variant, answers, workers = key.split(':')
        if variant in d1_cells.ORIGINAL_VARIANTS:
            other = f"{db}:{'labbase' if variant == 'release' else 'release'}:{answers}:{workers}"
            entry['paired'] = entry['verdict'] == COVERED and cells.get(other, {}).get('verdict') == COVERED
    return cells, unknown


def summary(cells, unknown):
    original = [d1_cells.key(c) for c in d1_cells.original()]
    by = {v: [k for k in original if cells[k]['verdict'] == v] for v in (COVERED, RED, MISSING)}
    todo = [k for k in original if cells[k]['verdict'] != COVERED]
    pairs = sorted({':'.join(k.split(':')[i] for i in (0, 2, 3)) for k in original if cells[k].get('paired')})
    out = {'cells': len(original), 'covered': len(by[COVERED]), 'red': by[RED], 'missing': by[MISSING],
           'pairs_complete': pairs, 'unknown_artefacts': unknown, 'to_measure': todo}
    if todo:
        selected = [tuple(k.split(':')[:2]) + tuple(int(x) for x in k.split(':')[2:]) for k in todo]
        out['dispatch_cells_input'] = ' '.join(todo)
        out['estimate'] = d1_cells.estimate_text(selected)
    return out


def self_test():
    failures = []
    # The cases below are written against the 20 MariaDB cells accepted before run 49918437499: the acceptance of later
    # cells (d1_cells.COVERED: runs 49918437499 and 50507193371) must not change what this test checks.
    accepted = dict(d1_cells.COVERED)
    for cell in [k for k in d1_cells.COVERED if '49918437499' in d1_cells.COVERED[k] or '50507193371' in d1_cells.COVERED[k]]:
        del d1_cells.COVERED[cell]
    try:
        return _self_test(failures)
    finally:
        d1_cells.COVERED.clear()
        d1_cells.COVERED.update(accepted)


def _self_test(failures):

    def check(label, ok):
        print(('ok   ' if ok else 'FAIL ') + label)
        if not ok:
            failures.append(label)

    pins = {f'{line}_{key}_SHA': ch * 40 for line, ch in (('LEGACY', '1'), ('M5', '2'))
            for key in ('CATQUIZ', 'ADAPTIVEQUIZ', 'CATMODEL')}
    commit = 'c' * 40

    def artefact(base, name, steps, branch='MOODLE_405_STABLE', commit_=commit, engine_set='release', drop=(),
                 done=True, result='PASS', source=None):
        root = os.path.join(base, name)
        out = os.path.join(root, 'd1')
        os.makedirs(out)
        open(os.path.join(root, 'vmstat.txt'), 'w').write(' 1 0 0 100 0 0 0 0 0 0 0 0 0 99 0 0\n')
        line = line_of(branch)
        engine = {'set': engine_set}
        for part, key in (('local_catquiz', 'CATQUIZ'), ('mod_adaptivequiz', 'ADAPTIVEQUIZ'),
                          ('adaptivequizcatmodel_catquiz', 'CATMODEL')):
            engine[part] = f"main {pins[f'{line}_{key}_SHA']} 2026120401"
        json.dump({'catquizlab': {'commit': commit_}, 'moodle': {'branch': branch}, 'engine': engine},
                  open(os.path.join(root, 'manifest.json'), 'w'))
        if source is not None:
            json.dump(source, open(os.path.join(root, 'source.json'), 'w'))
        for step in steps:
            files = {f'{step}-requests.json': json.dumps({'requests': 10, 'http5xx': 0, 'fatals': 0}),
                     f'{step}-requests.csv': 'time,url\n1,/x\n',
                     f'{step}-traces.json': json.dumps({'traces': 4, 'selector': {'p50': 1}}),
                     f'{step}-spans.ndjson': '{"a": 1}\n', f'{step}-samples.jsonl': '{"t": 1}\n',
                     f'{step}-db.json': '{}', f'{step}-sqlstats.json': '{"statements": [{"rows": 1}]}'}
            for name_, content in files.items():
                if name_ not in drop:
                    open(os.path.join(out, name_), 'w').write(content)
            with open(os.path.join(out, 'matrix.jsonl'), 'a') as handle:
                handle.write(json.dumps({'step': step, 'result': result, 'done': done, 'samples': 1}) + '\n')
        if steps and steps[0].startswith('seg') and done:
            open(os.path.join(out, 'check.txt'), 'w').write('PASS\n')
            open(os.path.join(out, 'lifecycle.ndjson'), 'w').write('{}\n')
        return root

    with tempfile.TemporaryDirectory() as base:
        src = {'artifact_id': 16948347977, 'run_id': 49653066923, 'job': 'measure', 'job_conclusion': 'failure'}
        dirs = [artefact(base, 'd1-mariadb-release-625', ['classic-w1', 'classic-w5', 'classic-w20', 'classic-w30'],
                         drop=('classic-w30-traces.json',), source=src),
                artefact(base, 'd1-mariadb-labbase-625', ['classic-w1', 'classic-w5', 'classic-w20'], source=src),
                artefact(base, 'd1-mariadb-release-2500-w20-seg1', ['seg1'], done=False),
                artefact(base, 'd1-mariadb-labbase-2500-w20-seg1', ['seg1'], done=False, result='FAIL'),
                artefact(base, 'd1-pgsql-release-25', ['classic-w1'], commit_='d' * 40),
                artefact(base, 'd1-pgsql-labbase-100', ['classic-w1'], engine_set='candidate'),
                os.path.join(base, 'not-a-d1-artefact')]
        os.makedirs(dirs[-1])
        cells, unknown = judge(dirs, {commit}, pins)
        check('64 cells of the original matrix', len([k for k in cells if k.split(':')[1] in ('release', 'labbase')]) == 64)
        check('625 w1/w5/w20 release covered from a red job (own steps passed)',
              all(cells[f'mariadb:release:625:{w}']['verdict'] == COVERED for w in (1, 5, 20)))
        check('the red job is said', any('ended failure' in n for n in cells['mariadb:release:625:1'].get('notes', [])))
        check('625 w30 without traces is red', cells['mariadb:release:625:30']['verdict'] == RED
              and any('traces' in p for p in cells['mariadb:release:625:30']['problems']))
        check('625 labbase w30 without its step is red', cells['mariadb:labbase:625:30']['verdict'] == RED)
        check('6 salvageable 625 cells, 2 w30 apart', sum(1 for w in (1, 5, 20) for v in ('release', 'labbase')
                                                           if cells[f'mariadb:{v}:625:{w}']['verdict'] == COVERED) == 6)
        check('a segment that is not terminal is no cell', cells['mariadb:release:2500:20']['verdict'] == RED
              and any('not terminal' in p for p in cells['mariadb:release:2500:20']['problems']))
        check('a red first segment is red', cells['mariadb:labbase:2500:20']['verdict'] == RED)
        check('another commit is red', cells['pgsql:release:25:1']['verdict'] == RED)
        check('another engine set is red', cells['pgsql:labbase:100:1']['verdict'] == RED)
        check('cells without artefacts and not accepted are missing', cells['pgsql:release:625:5']['verdict'] == MISSING)
        check('the accepted 20 MariaDB cells stay covered', cells['mariadb:release:25:1']['verdict'] == COVERED)
        check('pairs: 625 w5 paired, w30 not', cells['mariadb:release:625:5']['paired']
              and not cells['mariadb:release:625:30']['paired'])
        check('sources hashed, the unverified said', cells['mariadb:release:625:1']['sources'][0]['tree_sha256']
              and cells['pgsql:release:25:1']['sources'][0]['not_verified'] == ['artifact_id', 'run_id', 'job',
                                                                                  'job_conclusion'])
        check('an unknown artefact is said', unknown == ['not-a-d1-artefact'])
        s = summary(cells, unknown)
        check('the cells to measure exclude the covered ones', s['covered'] == 26 and len(s['to_measure']) == 38
              and 'mariadb:release:625:5' not in s['to_measure'] and 'mariadb:release:625:30' in s['to_measure'])
        check('an estimate for the owner', 'runner time' in s.get('estimate', ''))
    if failures:
        print(f'{len(failures)} self-test check(s) failed')
        return 1
    print('d1_manifest self-test passed')
    return 0


def main(argv):
    if argv[1:] == ['--self-test']:
        return self_test()
    parser = argparse.ArgumentParser(description=__doc__.split('\n')[0])
    parser.add_argument('--artefacts', action='append', required=True, help='a directory of unpacked artefacts')
    parser.add_argument('--pins', required=True)
    parser.add_argument('--commit', action='append', required=True, help='a plugin commit in scope')
    parser.add_argument('--out', required=True)
    args = parser.parse_args(argv[1:])
    dirs = []
    for parent in args.artefacts:
        dirs += [os.path.join(parent, n) for n in sorted(os.listdir(parent)) if os.path.isdir(os.path.join(parent, n))]
    cells, unknown = judge(dirs, set(args.commit), read_pins(args.pins))
    result = {'scope': {'commits': sorted(args.commit), 'pins': read_pins(args.pins)}, 'summary': summary(cells, unknown),
              'cells': cells}
    with open(args.out, 'w') as handle:
        json.dump(result, handle, indent=1, sort_keys=True)
    s = result['summary']
    print(f"cells {s['cells']}: covered {s['covered']}, red {len(s['red'])}, missing {len(s['missing'])}; "
          f"complete pairs {len(s['pairs_complete'])}")
    for key in s['red']:
        print(f"RED     {key}: {'; '.join(cells[key]['problems'][:3])}")
    if s.get('to_measure'):
        print('to measure (cells input of d1-attribution.yml, for the owner to decide): ' + s['dispatch_cells_input'])
        print(s['estimate'])
    return 0 if not s['red'] and not s['missing'] else 1


if __name__ == '__main__':
    sys.exit(main(sys.argv))
