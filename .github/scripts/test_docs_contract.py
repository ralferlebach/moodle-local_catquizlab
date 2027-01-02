#!/usr/bin/env python3
"""What the README, the docs and the CI's header say of dependencies and tested versions is what version.php and the
PHPUnit matrices say (#202 AK01).

A comparison of files only: nothing is installed or run. Exit 1 with every deviation.
"""

import pathlib
import re
import sys

import yaml

ROOT = pathlib.Path(__file__).resolve().parents[2]
failed = []


def check(what, expected, found):
    ok = expected == found
    print(('PASS ' if ok else 'FAIL ') + what + ('' if ok else f'\n  expected: {expected}\n  found:    {found}'))
    if not ok:
        failed.append(what)


def read(name):
    return (ROOT / name).read_text(encoding='utf-8')


def matrix(workflow):
    """The cells of a workflow's PHPUnit job as GitHub expands them: product, less exclude, plus include."""
    m = yaml.safe_load(read('.github/workflows/' + workflow))['jobs']['phpunit']['strategy']['matrix']
    cells = {(moodle, php, db['engine']) for moodle in m['moodle'] for php in m['php'] for db in m['db']}
    for out in m.get('exclude', []):
        cells = {c for c in cells if not (
            out.get('moodle', c[0]) == c[0] and out.get('php', c[1]) == c[1]
            and out.get('db', {}).get('engine', c[2]) == c[2])}
    cells |= {(i['moodle'], i['php'], i['db']['engine']) for i in m.get('include', [])}
    return {(f'{int(c[0][7])}.{int(c[0][8:10])}', c[1], c[2]) for c in cells}


def images(workflow):
    """The database image of each Moodle version in the PHPUnit job."""
    services = yaml.safe_load(read('.github/workflows/' + workflow))['jobs']['phpunit']['services']
    out = {}
    for name in ('mariadb', 'pgsql'):
        found = re.search(r"== 'MOODLE_503_STABLE' && '\w+:([\d.]+)' \|\| '\w+:([\d.]+)'", services[name]['image'])
        out[name] = {'5.3': found.group(1), '*': found.group(2)}
    return out


version = read('version.php')
dependencies = dict(re.findall(r"^\s+'(\w+)'\s*=>\s*(\d+),", version, re.M))
low, high = re.search(r'\$plugin->supported\s*=\s*\[(\d+), (\d+)\]', version).groups()
release = re.search(r"\$plugin->release\s*=\s*'([^']+)'", version).group(1)
maturity = re.search(r'\$plugin->maturity\s*=\s*(\w+);', version).group(1)
readme = read('README.md')

check('README names the hard dependencies of version.php in their minimum versions', dependencies,
      dict(re.findall(r'^\s*\| `(\w+)` \| (\d+) \|', readme, re.M)))
check('README names the supported range of version.php', [f'{low[0]}.{int(low[1:])}', f'{high[0]}.{int(high[1:])}'],
      list(re.search(r'Moodle \*\*([\d.]+) or newer\*\*, declared as supported up to \*\*([\d.]+)\*\*', readme).groups()))
check('README names release and maturity of version.php', True, f'**{release}** (`{maturity}`)' in readme)

cells = matrix('moodle-ci.yml')
check('both CI workflows run the same PHPUnit matrix', cells, matrix('moodle-release.yml'))
image = images('moodle-ci.yml')
check('both CI workflows use the same database versions', image, images('moodle-release.yml'))


def support_table(text):
    """Moodle => PHP, MariaDB, PostgreSQL, as a page has them."""
    rows = re.findall(r'^\s*\| (\d\.\d) \| ([\d., ]+) \| ([\d.]+) \| ([\d.]+) \|', text, re.M)
    return {moodle: (php, maria, postgres) for moodle, php, maria, postgres in rows}


table = support_table(readme)
expected = {}
for moodle in sorted({c[0] for c in cells}):
    expected[moodle] = (', '.join(sorted({c[1] for c in cells if c[0] == moodle})),
                        image['mariadb'].get(moodle, image['mariadb']['*']), image['pgsql'].get(moodle, image['pgsql']['*']))
    check(f'Moodle {moodle}: every PHP version on both databases', set(),
          {(moodle, c[1], db) for c in cells if c[0] == moodle for db in ('mariadb', 'pgsql')} - cells)
check('README names the PHPUnit matrix', expected, table)
# What lies in the declared range and is not played is said to be unconfirmed, and nothing else is (#204 AK05).
RELEASES = ['4.5', '5.0', '5.1', '5.2', '5.3']
inrange = RELEASES[RELEASES.index(f'{low[0]}.{int(low[1:])}'):RELEASES.index(f'{high[0]}.{int(high[1:])}') + 1]
unconfirmed = [f'Moodle {moodle}' for moodle in inrange if moodle not in expected] + ['PHP 8.1']
check('no PHP version is played that is said to be unconfirmed', False, any(c[1] == '8.1' for c in cells))
check('README names what is unconfirmed', unconfirmed,
      re.search(r'\*\*Unconfirmed: ([^*]+)\*\*', readme).group(1).split(', '))
for name in ('docs/dev/supportvertrag.md', 'docs/dev/supportvertrag.en.md'):
    page = read(name)
    check(f'{name} names the PHPUnit matrix', expected, support_table(page))
    check(f'{name} names what is unconfirmed', unconfirmed, re.findall(r'^\| ((?:Moodle|PHP) [\d.]+) \| [^\d|]', page, re.M))
    check(f'{name} names the declared range', True, f'`[{low}, {high}]`' in page)
matrixline = ', '.join(f"{moodle} × {row[0].replace(', ', '/')}" for moodle, row in expected.items())
check("docs/dev/ci-inventar.md names the PHPUnit matrix and its cells", True, bool(re.search(
    r'^\| PHPUnit \(Moodle / PHP / DB\) \| ' + str(len(cells)) + r' .*' + re.escape(matrixline) + r', je mariadb/pgsql',
    read('docs/dev/ci-inventar.md'), re.M)))
pins = dict(re.findall(r'^(\w+)=(\S+)', read('.github/engine-pins.env'), re.M))
engines = {m: re.findall(r'`([\w.-]+)` ([0-9a-f]{8})', rest) for m, rest in
           re.findall(r'^\s*\| ([\d., ]+) \| (`.*)$', readme, re.M)}
check('README names the release engine set of engine-pins.env', {
    moodle: [(pins[f'{key}_{part}_REF'], pins[f'{key}_{part}_SHA'][:8]) for part in ('CATQUIZ', 'ADAPTIVEQUIZ', 'CATMODEL')]
    for moodle, key in (('4.5', 'LEGACY'), ('5.2, 5.3', 'M5'))}, engines)
line = ', '.join(f"{moodle} × {'' if n else 'PHP '}{expected[moodle][0].replace(', ', '/')}" for n, moodle in enumerate(expected))
check("moodle-ci.yml's header names the PHPUnit matrix", True,
      f'# PHPUnit matrix: Moodle {line}; each on MariaDB and PostgreSQL\n' in read('.github/workflows/moodle-ci.yml'))

# Every kind of mass work in packets stands in both tables of the inventory (#219 AK01).
constants = {}
for path in (ROOT / 'classes' / 'local').glob('*.php'):
    for name, value in re.findall(r"const (\w+) = '([\w]+)';", path.read_text(encoding='utf-8')):
        constants[(path.stem, name)] = value
chains = re.search(r'const PHASES = \[(.*?)\];', read('classes/local/mass_chain.php'), re.S).group(1)
chains = sorted(constants[of] for of in re.findall(r'(\w+)::(\w+) =>', chains))
check('there are chains to look for', True, len(chains) >= 10)
for name, word in (('docs/dev/kurssperre-kapazitaet-pakete.md', 'Kette'), ('docs/dev/kurssperre-kapazitaet-pakete.en.md', 'chain')):
    check(f'{name} names every chain', chains, sorted(re.findall(r'^\| [^|]+ \| ' + word + r' `(\w+)` \|', read(name), re.M)))

# Statements from the time before the dependencies were declared (the session logs are history and stay as written).
gone = re.compile(r'no hard plugin dependencies|not declared as hard|installs? stand-?alone|still installs without them'
                  r'|ohne harte Abhängigkeiten|stand-?alone installiert|installiert das Plugin stand-?alone'
                  r'|ohne Engine installierbar|installable (and testable )?without', re.I)
said = []
docs = [p for p in sorted((ROOT / 'docs').rglob('*.md')) if 'sessions' not in p.parts]
for path in [ROOT / 'README.md', *docs, *sorted((ROOT / 'lang').rglob('*.php')),
             ROOT / 'settings.php', *sorted((ROOT / '.github').rglob('*.yml')), *sorted((ROOT / '.github').rglob('*.sh')),
             ROOT / 'CONTRIBUTING.md', *sorted((ROOT / 'classes').rglob('environment.php'))]:
    if path.exists():
        text = re.sub(r'\s+#?\s*', ' ', path.read_text(encoding='utf-8'))
        said += [f'{path.relative_to(ROOT)}: {m.group(0)}' for m in gone.finditer(text)]
check('nothing says the plugin installs without the engine', [], said)

print(f"{'FAIL' if failed else 'PASS'}: {len(failed)} deviation(s)")
sys.exit(1 if failed else 0)
