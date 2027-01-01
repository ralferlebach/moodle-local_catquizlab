#!/usr/bin/env python3
"""The PHP coverage of local_catquizlab, checked before anything publishes it (#190 AK05, DoD03).

    coverage_check.py report --clover coverage.xml --installed <plugin dir in the Moodle tree> \
        --repo <plugin checkout> --sha <commit> --out <dir> [--least 90]
    coverage_check.py publish-ready --dir <downloaded artifact dir> --sha <commit> --repo <its checkout> \
        [--run <run id>] --expect php [--expect ...] [--least 90]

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
  statement.

  Layers (#205): root (the pages), classes, cli (the operators' commands), db (installation and upgrade) and, apart from
  them, tools: the development commands below cli/, which .gitattributes keeps out of the delivered archive. They stay in
  the report with their own figure; the total that is published is of what is delivered. With --least, every delivered
  layer and their total need at least that percentage (the operator's decision of 27.12.2026: 90); one layer never makes
  up for another. <out>/clover-delivered.xml is the report without tools.

  - a figure is claimed that was not measured: metrics without the lines they count, lines, file metrics and project
    metrics that disagree, a file with code and no line, a statement beyond the end of its file or
    between two statements, a return of the source that is not counted.

publish-ready: before an upload to Coveralls, every expected report is there (one per --expect flag, in coverage-<flag>/)
  and is read again: of <commit> and of the run that measured it, the very file its summary was made of (SHA-256), of
  exactly the productive files of the checkout, its lines, metrics and summary in agreement, and its lines those of the
  source (the same check of the lines as above, made again: a hash only says that two files were changed together). Otherwise exit 1 and
  nothing is published.
"""

import argparse
import hashlib
import json
import os
import re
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


def development_files(repo):
    """The commands below cli/ that are not delivered: named one by one in .gitattributes."""
    path = os.path.join(repo, '.gitattributes')
    if not os.path.isfile(path):
        return set()
    with open(path, encoding='utf-8') as f:
        return {m.group(1) for m in (re.match(r'/(cli/[^\s*?\[]+\.php)\s+export-ignore\s*$', line) for line in f) if m}


def layer_of(rel, development):
    if rel in development:
        return 'tools'
    return rel.split('/')[0] if '/' in rel else 'root'


def layers(counts, development):
    """Files, statements and covered statements per layer, and of everything that is delivered."""
    out = {}
    for rel, (statements, covered) in counts.items():
        names = [layer_of(rel, development)]
        names += [] if names[0] == 'tools' else ['delivered']
        for name in names:
            entry = out.setdefault(name, {'files': 0, 'statements': 0, 'covered': 0})
            entry['files'] += 1
            entry['statements'] += statements
            entry['covered'] += covered
    for entry in out.values():
        # Rounded down: 89.999 is not 90.
        entry['percent'] = int(10000 * entry['covered'] / entry['statements']) / 100 if entry['statements'] else 0.0
    return out


def below(bylayer, least):
    """The delivered layers with less than they need, in words. A layer that is not there at all has nothing to show."""
    if least is None:
        return []
    out = []
    for name in ('root', 'classes', 'cli', 'db', 'delivered'):
        entry = bylayer.get(name)
        if entry is None or entry['statements'] == 0:
            out.append(f'{name}: no statement')
        elif 100 * entry['covered'] < least * entry['statements']:
            out.append(f"{name}: {entry['covered']} of {entry['statements']} statements, {entry['percent']} %, needed {least} %")
    return out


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


def number(element, name, where):
    """A count as the report writes it: a whole number, not negative."""
    value = element.get(name)
    if value is None or not value.isdigit():
        raise CoverageError(f'{where}: {name} is {value!r}, not a count')
    return int(value)


def file_counts(element, where):
    """Statements and covered statements of one <file>: counted from its lines, and its own metrics say the same.

    The lines are what was measured. Metrics without lines are a claim, so they are never taken in place of them.
    """
    seen = set()
    statements = covered = 0
    for line in element.iter('line'):
        if line.get('type') != 'stmt':
            continue
        at = number(line, 'num', where)
        if at < 1 or at in seen:
            raise CoverageError(f'{where}: line {at} is counted twice or does not exist')
        seen.add(at)
        statements += 1
        covered += 1 if number(line, 'count', where) > 0 else 0
    metrics = element.find('metrics')
    if metrics is None:
        raise CoverageError(f'{where}: no metrics')
    claimed = (number(metrics, 'statements', where), number(metrics, 'coveredstatements', where))
    if claimed != (statements, covered):
        raise CoverageError(f'{where}: its metrics say {claimed[1]} of {claimed[0]} statements, its lines {covered} of '
                            f'{statements}')
    return statements, covered, seen


def code_of(source):
    """The lines of a PHP source without comments, the text of strings blanked: what can hold a statement at all."""
    out = []
    i, php = 0, False
    token = re.compile(r'''(?P<close>\?>)|(?P<block>/\*.*?\*/)|(?P<line>(?://|\#(?!\[))[^\n]*?(?=\n|\?>|\Z))'''
                       r'''|(?P<one>'(?:[^'\\]|\\.)*')|(?P<two>"(?:[^"\\]|\\.)*")'''
                       r'''|<<<[ \t]*(?P<q>["']?)(?P<name>\w+)(?P=q)\n(?P<here>.*?\n)?[ \t]*(?P=name)\b|(?P<rest>.)''', re.S)
    while i < len(source):
        if not php:
            at = source.find('<?php', i)
            end = len(source) if at < 0 else at + 5
            # Text outside PHP is put out by a statement: it can hold one where it is not empty.
            out.append(source[i:end if at < 0 else at])
            i, php = end, True
            continue
        m = token.match(source, i)
        text = m.group(0)
        i = m.end()
        if m.group('close'):
            php = False
            out.append(';')
        elif m.group('block') or m.group('line'):
            out.append(re.sub(r'[^\n]', ' ', text))
        elif m.group('rest'):
            out.append(text)
        else:
            out.append(re.sub(r'[^\n]', 'x', text))
    return ''.join(out).split('\n')


def check_lines(rel, path, seen):
    """What the lines a report counts have to do with the source it is about: '' when they fit, else what does not.

    Read from the source itself, by the report's check and again before anything is sent: no line beyond the end, none
    between two statements, and every return that stands on a line of its own is there. Such a line is a statement in every
    function; a report that leaves one out was cut to look better.
    """
    with open(path, encoding='utf-8') as f:
        lines = code_of(f.read())
    # A last line break ends the last line and starts none.
    length = len(lines) - (1 if lines and lines[-1] == '' else 0)
    beyond = sorted(at for at in seen if at > length)
    if beyond:
        return f'{rel}: a statement on line {beyond[-1]} of {length}'
    # PHPUnit counts a comment inside an unfinished expression with it; between two statements nothing can be counted.
    last, between = ';', set()
    for at, text in enumerate(lines, 1):
        if text.strip():
            last = text.rstrip()[-1]
        elif last in ';{}':
            between.add(at)
    empty = sorted(between & set(seen))
    if empty:
        return f'{rel}: a statement on line {empty[0]}, which holds no code'
    due = {at for at, text in enumerate(lines, 1) if re.match(r'\s*return\b[^{}]*;\s*$', text)}
    left = sorted(due - set(seen))
    if left:
        return f'{rel}: {len(left)} statements of the source are not counted, the first on line {left[0]}'
    if not seen and not without_statements(path):
        return f'{rel}: no line measured, though the file has code (an untested file has its lines, uncovered)'
    return ''


def without_statements(path):
    """Whether a source file can have no statement: an interface or constants, no function with a body."""
    with open(path, encoding='utf-8') as f:
        source = re.sub(r'/\*.*?\*/|//[^\n]*|#[^\n\[]*', '', f.read(), flags=re.S)
    return re.search(r'\b(interface|class|trait|enum)\b', source) is not None \
        and re.search(r'\bfunction\b[^;{]*\{', source) is None


def project_counts(project, counts):
    """The sums over all files; the report's own project metrics say the same."""
    statements, covered = sum(c[0] for c in counts), sum(c[1] for c in counts)
    metrics = project.find('metrics')
    if metrics is None:
        raise CoverageError('the report has no metrics of the project')
    claimed = (number(metrics, 'files', 'project'), number(metrics, 'statements', 'project'),
               number(metrics, 'coveredstatements', 'project'))
    if claimed != (len(counts), statements, covered):
        raise CoverageError(f'the project metrics say {claimed}, the files {(len(counts), statements, covered)}')
    return statements, covered


def check_report(clover, installed, repo, sha, least=None):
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
        try:
            statements, covered, lines = file_counts(element, rel)
        except CoverageError as e:
            problems.append(str(e))
            continue
        apart = check_lines(rel, real, lines)
        if apart:
            problems.append(apart)
        seen[rel] = (element, (statements, covered))
    missing = [rel for rel in expected if rel not in seen]
    problems += [f'{rel}: missing from the report (an untested file counts in the denominator)' for rel in missing]
    if problems:
        raise CoverageError('\n'.join(problems))
    statements, covered = project_counts(project, [c for _, c in seen.values()])
    if statements == 0:
        raise CoverageError('the report holds no statement')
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
        'by_layer': layers({rel: c for rel, (_, c) in seen.items()}, development_files(repo)),
        'threshold': least,
        # The run whose cell measured it, when a workflow did.
        'run': os.environ.get('GITHUB_RUN_ID', ''),
    }
    return tree, {rel: e for rel, (e, _) in seen.items()}, summary


def write_delivered(clover, path, development):
    """The same report without the commands that are not delivered, its sums made anew."""
    tree = ET.parse(clover)
    project = tree.getroot().find('project')
    for parent in [project] + list(project.iter('package')):
        for element in [e for e in parent.findall('file') if e.get('name') in development]:
            parent.remove(element)
    files = list(project.iter('file'))
    metrics = project.find('metrics')
    metrics.set('files', str(len(files)))
    for name in ('statements', 'coveredstatements', 'elements', 'coveredelements', 'methods', 'coveredmethods', 'loc', 'ncloc',
                 'classes', 'conditionals', 'coveredconditionals'):
        if metrics.get(name) is not None:
            metrics.set(name, str(sum(int(e.find('metrics').get(name) or 0) for e in files)))
    tree.write(path, encoding='UTF-8', xml_declaration=True)


def write_outputs(tree, elements, summary, out, repo):
    os.makedirs(out, exist_ok=True)
    for rel, element in elements.items():
        element.set('name', rel)
    clover = os.path.join(out, 'clover.xml')
    tree.write(clover, encoding='UTF-8', xml_declaration=True)
    # The summary is of this very file: read again before it is published.
    summary['clover_sha256'] = digest(clover)
    delivered = os.path.join(out, 'clover-delivered.xml')
    write_delivered(clover, delivered, development_files(repo))
    summary['delivered_sha256'] = digest(delivered)
    with open(os.path.join(out, 'coverage-summary.json'), 'w') as f:
        json.dump(summary, f, indent=2)
    needed = f"at least {summary['threshold']:g} % in each delivered layer and in all" if summary['threshold'] is not None \
        else 'no threshold set'
    lines = [f"### PHP coverage, commit {summary['commit']}", '',
             f"Lines/statements, {needed}. Every productive file is in the denominator.", '',
             '| Layer | Files | Statements | Covered | % |', '|---|---:|---:|---:|---:|']
    names = {'root': 'pages (top level)', 'classes': 'classes', 'cli': 'operator commands (cli)', 'db': 'installation, upgrade (db)',
             'delivered': '**everything delivered**', 'tools': 'development commands (cli, not delivered)'}
    for name, label in names.items():
        e = summary['by_layer'].get(name)
        if e:
            lines.append(f"| {label} | {e['files']} | {e['statements']} | {e['covered']} | {e['percent']:.2f} |")
    lines.append(f"| all PHP, with development commands | {summary['files']} | {summary['statements']} | {summary['covered']} | "
                 f"{summary['percent']:.2f} |")
    lines += ['', f"Files without any covered statement: {len(summary['files_without_coverage'])}"]
    with open(os.path.join(out, 'coverage-summary.md'), 'w') as f:
        f.write('\n'.join(lines) + '\n')


def published_report(directory, flag, sha, run, repo, least=None):
    """The downloaded report of one flag, read again: the one the summary was made of, of this commit's files."""
    path = os.path.join(directory, f'coverage-{flag}', 'coverage-summary.json')
    clover = os.path.join(directory, f'coverage-{flag}', 'clover.xml')
    if not os.path.isfile(path) or not os.path.isfile(clover):
        raise CoverageError(f'report missing ({path})')
    try:
        with open(path) as f:
            summary = json.load(f)
    except ValueError as e:
        raise CoverageError(f'the summary cannot be read: {e}') from e
    if not isinstance(summary, dict) or summary.get('commit') != sha:
        raise CoverageError(f"report of commit {summary.get('commit') if isinstance(summary, dict) else None}, not {sha}")
    if run and str(summary.get('run', '')) != run:
        raise CoverageError(f"report of run {summary.get('run')!r}, not {run}")
    if summary.get('clover_sha256') != digest(clover):
        raise CoverageError('the Clover report is not the one its summary was made of')
    _, project = read_clover(clover)
    counts = {}
    for element in project.iter('file'):
        name = element.get('name', '')
        if name in counts:
            raise CoverageError(f'{name}: twice in the report')
        counts[name] = file_counts(element, name)
    expected = productive_files(repo)
    if sorted(counts) != expected:
        apart = sorted(set(counts) ^ set(expected))
        raise CoverageError(f'the files of the report are not those of the commit ({len(apart)} differ: {apart[:5]})')
    # The report was made by a run, and is read here as a claim: every file against its source in this checkout.
    apart = [text for rel, (_, _, lines) in sorted(counts.items())
             if (text := check_lines(rel, os.path.join(repo, rel), lines))]
    if apart:
        raise CoverageError(f'{len(apart)} files do not fit their source: {"; ".join(apart[:5])}')
    statements, covered = project_counts(project, list(counts.values()))
    if statements == 0:
        raise CoverageError('report without statements')
    if (summary.get('files'), summary.get('statements'), summary.get('covered')) != (len(counts), statements, covered):
        raise CoverageError('the summary says other figures than its report')
    # What is sent is the delivered part: cut out of this report once more, and the same bytes.
    development = development_files(repo)
    sent = os.path.join(directory, f'coverage-{flag}', 'clover-delivered.xml')
    if not os.path.isfile(sent):
        raise CoverageError(f'report missing ({sent})')
    again = sent + '.again'
    write_delivered(clover, again, development)
    same = digest(again) == digest(sent) == summary.get('delivered_sha256')
    os.remove(again)
    if not same:
        raise CoverageError('the report of what is delivered is not cut out of the whole one')
    short = below(layers({rel: c[:2] for rel, c in counts.items()}, development), least)
    if short:
        raise CoverageError('; '.join(short))


def publish_ready(directory, sha, flags, repo, run='', least=None):
    problems = []
    if not flags:
        problems.append('no expected report named')
    for flag in flags:
        try:
            published_report(directory, flag, sha, run, repo, least)
        except CoverageError as e:
            problems.append(f'{flag}: {e}')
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
    rep.add_argument('--least', type=float)
    pub = sub.add_parser('publish-ready')
    pub.add_argument('--dir', required=True)
    pub.add_argument('--sha', required=True)
    pub.add_argument('--repo', required=True)
    pub.add_argument('--run', default='')
    pub.add_argument('--expect', action='append', default=[])
    pub.add_argument('--least', type=float)
    args = parser.parse_args(argv)
    try:
        if args.command == 'report':
            tree, elements, summary = check_report(args.clover, args.installed, args.repo, args.sha, args.least)
            write_outputs(tree, elements, summary, args.out, args.repo)
            print(f"coverage: {summary['covered']}/{summary['statements']} statements, {summary['files']} files, "
                  f"{summary['percent']} %, commit {args.sha}")
            for name, e in sorted(summary['by_layer'].items()):
                print(f"coverage:   {name}: {e['covered']}/{e['statements']}, {e['percent']} %")
            short = below(summary['by_layer'], args.least)
            if short:
                raise CoverageError('\n'.join(short))
        else:
            publish_ready(args.dir, args.sha, args.expect, args.repo, args.run, args.least)
            print(f"coverage: reports {', '.join(args.expect)} of commit {args.sha} complete")
    except CoverageError as e:
        print(f'coverage: FAIL\n{e}', file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
