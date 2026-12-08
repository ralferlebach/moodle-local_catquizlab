#!/usr/bin/env python3
"""The PHP coverage of local_catquizlab, checked before anything publishes it (#190 AK05, DoD03).

    coverage_check.py report --clover coverage.xml --installed <plugin dir in the Moodle tree> \
        --repo <plugin checkout> --sha <commit> --out <dir>
    coverage_check.py publish-ready --dir <downloaded artifact dir> --sha <commit> --expect php [--expect ...]

report: reads the Clover report PHPUnit wrote in the coverage cell of the release CI and fails (exit 1) when
  - the report is missing, unreadable or holds no statement at all;
  - a file in it is not one of the plugin's productive PHP files (Moodle core, tests/, tests/generator/, fixtures,
    lang/, tools/, worker/ ...: outside the denominator);
  - a productive PHP file of the plugin is missing from it (an untested file counts with all its statements in the
    denominator; a missing one would make the figure look better than it is);
  - a file measured differs from the same file of the checkout of <commit> (the report would be of other code).
  The productive files are: version.php and every other *.php at the plugin's top level, and every *.php below
  classes/, cli/ and db/. Writes <out>/clover.xml (the report with repository-relative paths, for Coveralls),
  <out>/coverage-summary.json and <out>/coverage-summary.md: statements and covered statements summed over all files
  (one aggregate, not a mean of percentages), per top-level directory, the commit, the files without any covered
  statement. No minimum is enforced: docs/dev/static-analysis-inventar.md proposes thresholds, none is set.

publish-ready: before an upload to Coveralls, the downloaded reports are those of <commit> and every expected one is
  there (one per --expect flag, coverage-<flag>/coverage-summary.json); otherwise exit 1 and nothing is published.
"""

import argparse
import hashlib
import json
import os
import sys
import xml.etree.ElementTree as ET

SCOPE_DIRS = ('classes', 'cli', 'db')


class CoverageError(Exception):
    """The report cannot be accepted."""


def productive_files(repo):
    """The plugin's productive PHP files, repository-relative, sorted."""
    out = []
    for name in os.listdir(repo):
        if name.endswith('.php') and os.path.isfile(os.path.join(repo, name)):
            out.append(name)
    for top in SCOPE_DIRS:
        base = os.path.join(repo, top)
        for root, dirs, files in os.walk(base):
            dirs[:] = sorted(d for d in dirs if d not in ('node_modules', 'tests'))
            for name in files:
                if name.endswith('.php'):
                    out.append(os.path.relpath(os.path.join(root, name), repo).replace(os.sep, '/'))
    return sorted(out)


def digest(path):
    with open(path, 'rb') as f:
        return hashlib.sha256(f.read()).hexdigest()


def read_clover(path):
    if not os.path.isfile(path):
        raise CoverageError(f'no Clover report at {path} (coverage driver missing or PHPUnit did not write it)')
    try:
        tree = ET.parse(path)
    except ET.ParseError as e:
        raise CoverageError(f'the Clover report cannot be read: {e}') from e
    project = tree.getroot().find('project')
    if project is None:
        raise CoverageError('the Clover report has no <project>')
    return tree, project


def file_counts(element):
    """Statements and covered statements of one <file>, from its lines (metrics as a fallback)."""
    lines = [l for l in element.iter('line') if l.get('type') == 'stmt']
    if lines:
        return len(lines), sum(1 for l in lines if int(l.get('count', '0')) > 0)
    metrics = element.find('metrics')
    if metrics is None:
        return 0, 0
    return int(metrics.get('statements', '0')), int(metrics.get('coveredstatements', '0'))


def check_report(clover, installed, repo, sha):
    """The accepted report: (tree, per-file counts, summary); CoverageError when it is not acceptable."""
    tree, project = read_clover(clover)
    installed = os.path.realpath(installed).rstrip('/') + '/'
    expected = productive_files(repo)
    if not expected:
        raise CoverageError(f'no productive PHP file found in {repo}')
    problems = []
    seen = {}
    for element in project.iter('file'):
        name = element.get('name', '')
        real = os.path.realpath(name)
        if not real.startswith(installed):
            problems.append(f'{name}: not a file of the plugin (outside the denominator)')
            continue
        rel = real[len(installed):]
        if rel not in expected:
            problems.append(f'{rel}: not a productive file of the plugin (outside the denominator)')
            continue
        if rel in seen:
            problems.append(f'{rel}: twice in the report')
            continue
        if digest(real) != digest(os.path.join(repo, rel)):
            problems.append(f'{rel}: the file measured is not the one of commit {sha}')
        seen[rel] = (element, file_counts(element))
    missing = [rel for rel in expected if rel not in seen]
    problems += [f'{rel}: missing from the report (an untested file counts in the denominator)' for rel in missing]
    statements = sum(c[0] for _, c in seen.values())
    if statements == 0 and not problems:
        problems.append('the report holds no statement')
    if problems:
        raise CoverageError('\n'.join(problems))
    covered = sum(c[1] for _, c in seen.values())
    bydir = {}
    for rel, (_, (s, c)) in seen.items():
        top = rel.split('/')[0] if '/' in rel else '(top level)'
        entry = bydir.setdefault(top, {'files': 0, 'statements': 0, 'covered': 0})
        entry['files'] += 1
        entry['statements'] += s
        entry['covered'] += c
    summary = {
        'commit': sha,
        'files': len(seen),
        'statements': statements,
        'covered': covered,
        'percent': round(100.0 * covered / statements, 2),
        'by_directory': dict(sorted(bydir.items())),
        'files_without_coverage': sorted(rel for rel, (_, (s, c)) in seen.items() if s > 0 and c == 0),
        'scope': 'top-level *.php, classes/, cli/, db/ (lang/, tests/, tools/, worker/, amd/ excluded)',
        'threshold': None,
    }
    return tree, {rel: e for rel, (e, _) in seen.items()}, summary


def write_outputs(tree, elements, summary, out):
    os.makedirs(out, exist_ok=True)
    for rel, element in elements.items():
        element.set('name', rel)
    tree.write(os.path.join(out, 'clover.xml'), encoding='UTF-8', xml_declaration=True)
    with open(os.path.join(out, 'coverage-summary.json'), 'w') as f:
        json.dump(summary, f, indent=2)
    lines = [f"### PHP coverage, commit {summary['commit']}", '',
             f"{summary['covered']} of {summary['statements']} statements in {summary['files']} files: "
             f"{summary['percent']} % (no threshold set)", '',
             '| Directory | Files | Statements | Covered | % |', '|---|---:|---:|---:|---:|']
    for top, e in summary['by_directory'].items():
        pct = round(100.0 * e['covered'] / e['statements'], 2) if e['statements'] else 0.0
        lines.append(f"| {top} | {e['files']} | {e['statements']} | {e['covered']} | {pct} |")
    lines += ['', f"Files without any covered statement: {len(summary['files_without_coverage'])}"]
    with open(os.path.join(out, 'coverage-summary.md'), 'w') as f:
        f.write('\n'.join(lines) + '\n')


def publish_ready(directory, sha, flags):
    problems = []
    if not flags:
        problems.append('no expected report named')
    for flag in flags:
        path = os.path.join(directory, f'coverage-{flag}', 'coverage-summary.json')
        clover = os.path.join(directory, f'coverage-{flag}', 'clover.xml')
        if not os.path.isfile(path) or not os.path.isfile(clover):
            problems.append(f'{flag}: report missing ({path})')
            continue
        with open(path) as f:
            summary = json.load(f)
        if summary.get('commit') != sha:
            problems.append(f"{flag}: report of commit {summary.get('commit')}, not {sha}")
        if not summary.get('statements'):
            problems.append(f'{flag}: report without statements')
    if problems:
        raise CoverageError('\n'.join(problems))


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = parser.add_subparsers(dest='command', required=True)
    rep = sub.add_parser('report')
    rep.add_argument('--clover', required=True)
    rep.add_argument('--installed', required=True)
    rep.add_argument('--repo', required=True)
    rep.add_argument('--sha', required=True)
    rep.add_argument('--out', required=True)
    pub = sub.add_parser('publish-ready')
    pub.add_argument('--dir', required=True)
    pub.add_argument('--sha', required=True)
    pub.add_argument('--expect', action='append', default=[])
    args = parser.parse_args(argv)
    try:
        if args.command == 'report':
            tree, elements, summary = check_report(args.clover, args.installed, args.repo, args.sha)
            write_outputs(tree, elements, summary, args.out)
            print(f"coverage: {summary['covered']}/{summary['statements']} statements, {summary['files']} files, "
                  f"{summary['percent']} %, commit {args.sha}")
        else:
            publish_ready(args.dir, args.sha, args.expect)
            print(f"coverage: reports {', '.join(args.expect)} of commit {args.sha} complete")
    except CoverageError as e:
        print(f'coverage: FAIL\n{e}', file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
