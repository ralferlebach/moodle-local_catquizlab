#!/usr/bin/env python3
"""One PHP coverage report from PHPUnit's and from what the processes of a measured site executed (#205 AK03, #190 AK05).

    merge.py --clover coverage.xml --plugin <plugin dir PHPUnit measured> --lines lines.json --hits DIR [--hits DIR ...]
        --out merged.xml

PHPUnit's Clover report says which lines of every productive file are statements; that list is not changed. A statement
counts as covered when PHPUnit covered it or when a process recorded by prepend.php executed it; one over several lines
with any of them, as PHPUnit counts it (lines.php). A recorded file or
line the report does not know as code is told, never added. Counts are the number of sources, not of executions.
"""

import argparse
import json
import sys
import xml.etree.ElementTree as ET
from pathlib import Path


def read_hits(directories):
    hits = {}
    processes = 0
    for directory in directories:
        for path in sorted(Path(directory).glob('*.json')):
            processes += 1
            for name, lines in json.loads(path.read_text(encoding='utf-8')).items():
                hits.setdefault(name, set()).update(lines)
    return hits, processes


def whole_statements(hits, statements):
    """The executed lines, each with the other lines of its statement."""
    out = {}
    for name, executed in hits.items():
        of = {int(line): statement for line, statement in statements.get(name, {}).items()}
        entered = {of[line] for line in executed if line in of}
        out[name] = executed | {line for line, statement in of.items() if statement in entered}
    return out


def merge(root, plugin, hits):
    """Raises the counts in place. Returns the files recorded that the report does not have."""
    plugin = plugin.rstrip('/') + '/'
    known = set()
    totals = {'statements': 0, 'coveredstatements': 0, 'methods': 0, 'coveredmethods': 0, 'elements': 0, 'coveredelements': 0}
    for element in root.iter('file'):
        name = element.get('name', '')
        short = name[len(plugin):] if name.startswith(plugin) else name
        known.add(short)
        executed = hits.get(short, set())
        lines = element.findall('line')
        statements = [line for line in lines if line.get('type') == 'stmt']
        for line in statements:
            if int(line.get('num')) in executed:
                line.set('count', str(int(line.get('count')) + 1))
        methods = [line for line in lines if line.get('type') == 'method']
        # A method is entered when a statement between its line and the next method's is executed.
        for i, method in enumerate(methods):
            if int(method.get('count') or 0) > 0:
                continue
            first = int(method.get('num'))
            last = int(methods[i + 1].get('num')) if i + 1 < len(methods) else 1 << 30
            if any(first <= int(s.get('num')) < last and int(s.get('count')) > 0 for s in statements):
                method.set('count', '1')
        covered = sum(int(s.get('count')) > 0 for s in statements)
        entered = sum(int(m.get('count') or 0) > 0 for m in methods)
        figures = {'statements': len(statements), 'coveredstatements': covered, 'methods': len(methods),
                   'coveredmethods': entered, 'elements': len(statements) + len(methods), 'coveredelements': covered + entered}
        for metrics in element.findall('metrics'):
            for key, value in figures.items():
                if metrics.get(key) is not None:
                    metrics.set(key, str(value))
        # The per-class figures are PHPUnit's alone and would contradict the file's: not kept.
        for child in element.findall('class'):
            element.remove(child)
        for key, value in figures.items():
            totals[key] += value
    for project in root.iter('project'):
        for metrics in project.findall('metrics'):
            for key, value in totals.items():
                if metrics.get(key) is not None:
                    metrics.set(key, str(value))
    return sorted(set(hits) - known)


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('--clover', required=True)
    parser.add_argument('--plugin', required=True)
    parser.add_argument('--lines', required=True)
    parser.add_argument('--hits', action='append', required=True)
    parser.add_argument('--out', required=True)
    args = parser.parse_args(argv)
    tree = ET.parse(args.clover)
    hits, processes = read_hits(args.hits)
    if processes == 0:
        print('no process was recorded: nothing to merge', file=sys.stderr)
        return 1
    statements = json.loads(Path(args.lines).read_text(encoding='utf-8'))
    beside = merge(tree.getroot(), args.plugin, whole_statements(hits, statements))
    tree.write(args.out, encoding='utf-8', xml_declaration=True)
    print(f'{processes} processes, {len(hits)} files executed by them')
    for name in beside:
        print(f'not in the report: {name}')
    return 0


if __name__ == '__main__':
    sys.exit(main())
