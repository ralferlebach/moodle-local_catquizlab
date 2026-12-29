#!/usr/bin/env python3
"""Lines of JavaScript that ran, per file and per layer, from LCOV (#205 AK03, #190 AK05).

    js.py --root <plugin> --layer worker=lcov.info [--layer worker=pages.info] --layer amd=amd.info [--least 90]
        [--markdown FILE] [--json FILE]

Node's coverage and testlib/amd_page.js give every line of a file. Counted here are the lines with code: blank lines and
comments would make the figure better the more is explained. A file of the layer that no report has counts with all its
lines as not run; a report that names a file outside the layer, or none of it, is refused. Branches are Node's (BRDA), for
the worker; they are told beside the lines, never mixed with them. Several reports of a layer are put together: a line ran
when one of them says so. A file that .gitattributes keeps out of the delivery is told by itself and is not in the layer.

Exit 0 when every layer has at least --least percent, 1 when one has less, 2 when a report cannot be used.
"""

import argparse
import json
import re
import sys
from pathlib import Path

# Where a layer's files lie, below the plugin.
FILES = {'worker': 'worker', 'amd': 'amd/src'}


def code_lines(text):
    """The numbers of the lines with code: not blank, not only comment, not only a closing bracket."""
    out = set()
    inside = False
    for number, line in enumerate(text.split('\n'), 1):
        rest = line.strip()
        if inside:
            if '*/' not in rest:
                continue
            rest = rest.split('*/', 1)[1].strip()
            inside = False
        while rest.startswith('/*'):
            if '*/' not in rest:
                inside = True
                rest = ''
                break
            rest = rest.split('*/', 1)[1].strip()
        if rest and not rest.startswith('//') and re.search(r'\w', rest):
            out.add(number)
    return out


def undelivered(root):
    """Files .gitattributes keeps out of the delivery, below the plugin."""
    path = root / '.gitattributes'
    text = path.read_text(encoding='utf-8') if path.is_file() else ''
    return set(re.findall(r'^/(\S+\.js)\s+export-ignore', text, re.M))


def read(path):
    """File name -> (line -> count, branches found, branches taken)."""
    files = {}
    name = None
    for raw in Path(path).read_text(encoding='utf-8').splitlines():
        key, _, value = raw.partition(':')
        if key == 'SF':
            name = value
            files.setdefault(name, ({}, set(), set()))
        elif key == 'DA':
            line, count = value.split(',')[:2]
            files[name][0][int(line)] = max(files[name][0].get(int(line), 0), int(count))
        elif key == 'BRDA':
            line, block, branch, taken = value.split(',')
            files[name][1].add((line, block, branch))
            if taken not in ('-', '0'):
                files[name][2].add((line, block, branch))
    return files


def measure(root, layer, reports):
    """The layer's files with their figures; raises ValueError for a report that is not of it."""
    seen = {}
    for report in reports:
        for name, (lines, found, taken) in read(report).items():
            path = Path(name)
            for base in (root, root / layer):
                if (base / path).resolve().is_file():
                    path = (base / path).resolve()
                    break
            own = seen.setdefault(path, ({}, set(), set()))
            for line, count in lines.items():
                own[0][line] = max(own[0].get(line, 0), count)
            own[1].update(found)
            own[2].update(taken)
    wanted = [p.resolve() for p in sorted((root / FILES[layer]).glob('*.js'))]
    if not wanted:
        raise ValueError(f'{layer}: no files under {root}')
    foreign = [str(p) for p in seen if p not in wanted]
    if foreign:
        raise ValueError(f'{layer}: the report names files that are not of the layer: {", ".join(foreign[:3])}')
    if not seen:
        raise ValueError(f'{layer}: the report has none of its files')
    rows = []
    apart = undelivered(root)
    for path in wanted:
        code = code_lines(path.read_text(encoding='utf-8'))
        lines, found, taken = seen.get(path, ({}, set(), set()))
        if lines and max(lines) > len(path.read_text(encoding='utf-8').split('\n')):
            raise ValueError(f'{layer}: {path.name} in the report is longer than the file')
        name = str(path.relative_to(root.resolve()))
        rows.append({'file': name, 'delivered': name not in apart, 'lines': len(code),
                     'covered': sum(1 for n in code if lines.get(n, 0) > 0),
                     'missing': sorted(n for n in code if lines.get(n, 0) == 0),
                     'branches': len(found), 'taken': len(taken)})
    return rows


def main(argv=None):
    parser = argparse.ArgumentParser()
    parser.add_argument('--root', required=True, type=Path)
    parser.add_argument('--layer', action='append', required=True)
    parser.add_argument('--least', type=float, default=90.0)
    parser.add_argument('--markdown', type=Path)
    parser.add_argument('--json', type=Path)
    given = parser.parse_args(argv)
    out = {}
    try:
        reports = {}
        for item in given.layer:
            layer, _, report = item.partition('=')
            if layer not in FILES:
                raise ValueError(f'unknown layer {layer}')
            reports.setdefault(layer, []).append(report)
        for layer, paths in reports.items():
            out[layer] = measure(given.root, layer, paths)
    except (OSError, ValueError, KeyError, TypeError) as error:
        print(f'not usable: {error}', file=sys.stderr)
        return 2
    text = ['| JavaScript | Lines | Covered | % | Branches |', '|---|---:|---:|---:|---:|']
    low = []
    apart = []
    for layer, every in out.items():
        rows = [r for r in every if r['delivered']]
        apart += [r for r in every if not r['delivered']]
        lines = sum(r['lines'] for r in rows)
        covered = sum(r['covered'] for r in rows)
        percent = 100.0 * covered / lines
        branches = sum(r['branches'] for r in rows)
        taken = sum(r['taken'] for r in rows)
        of = f'{taken}/{branches} ({100.0 * taken / branches:.1f} %)' if branches else 'not measured'
        text.append(f'| **{layer}** | {lines} | {covered} | **{percent:.2f}** | {of} |')
        for r in rows:
            own = f"{r['taken']}/{r['branches']}" if r['branches'] else ''
            text.append(f"| {r['file']} | {r['lines']} | {r['covered']} | {100.0 * r['covered'] / max(1, r['lines']):.2f} | {own} |")
        if percent < given.least:
            low.append(f'{layer} {percent:.2f} %')
    for r in apart:
        text.append(f"| not delivered: {r['file']} | {r['lines']} | {r['covered']} | {100.0 * r['covered'] / max(1, r['lines']):.2f} | |")
    print('\n'.join(text))
    if given.markdown:
        given.markdown.write_text('\n'.join(text) + '\n', encoding='utf-8')
    if given.json:
        given.json.write_text(json.dumps(out, indent=1), encoding='utf-8')
    if low:
        print(f'below {given.least} %: ' + ', '.join(low), file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
