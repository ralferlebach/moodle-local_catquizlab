#!/usr/bin/env python3
"""The plugin as it is delivered: built from one commit, checked, and described (#204).

    tools/release_archive.py --out=DIR [--ref=HEAD]

writes catquizlab.zip (git archive, what .gitattributes lets through), the unpacked catquizlab/, manifest.json (commit,
tree, version, every file with size, mode and SHA-256, the archive's own SHA-256) and sbom.cdx.json (CycloneDX: the
plugin, the engine components it names and every package of the worker's lock file with its licence).

    tools/release_archive.py --check=DIR/catquizlab --manifest=DIR/manifest.json

holds an unpacked directory to the manifest: the same files, the same bytes, nothing beside them.

Exit code: 0 everything holds, 1 something does not (each on a line of its own), 2 wrong use.
"""

import argparse
import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
PREFIX = 'catquizlab/'

# What a site cannot do without.
REQUIRED = ['version.php', 'lib.php', 'settings.php', 'index.php', 'LICENSE', 'README.md', 'CHANGELOG.md', 'SECURITY.md',
            'db/install.xml', 'db/upgrade.php', 'db/uninstall.php', 'db/access.php', 'db/services.php', 'db/tasks.php',
            'lang/en/local_catquizlab.php', 'lang/de/local_catquizlab.php', 'worker/run_attempt.js', 'worker/navigation.js',
            'worker/sitting_watch.js', 'worker/log_params.json', 'worker/package.json', 'worker/package-lock.json']

# What has no place on a server: also where a later line of .gitattributes would let it through again.
FORBIDDEN = [r'^tests/', r'^docs/', r'^tools/', r'^\.', r'/\.', r'^makefile$', r'^worker/(test|testlib|node_modules)/',
             r'^cli/(smoke|seed_|bench_|clara_|race_|identity_race|e2e_)', r'\.(sh|py|patch|mbox|orig|rej|sql|log)$', r'__pycache__']

# Texts that would be a key. A name of a setting is none.
SECRETS = [r'gh[pousr]_[A-Za-z0-9]{30,}', r'github_pat_[A-Za-z0-9_]{30,}', r'AKIA[0-9A-Z]{16}', r'-----BEGIN [A-Z ]*PRIVATE KEY',
           r'xox[abpr]-[0-9A-Za-z-]{10,}', r'Adm1n!']

# Licences the worker's packages may have beside a GPL-3 plugin.
LICENCES = {'MIT', 'ISC', 'Apache-2.0', 'BSD-2-Clause', 'BSD-3-Clause', '0BSD', 'Python-2.0', 'BlueOak-1.0.0', 'CC0-1.0',
            'MIT-0', 'Unlicense', '(MIT OR CC0-1.0)', '(MIT OR WTFPL)', '(BSD-2-Clause OR MIT OR Apache-2.0)'}


def sha256(path):
    digest = hashlib.sha256()
    with open(path, 'rb') as handle:
        for block in iter(lambda: handle.read(1 << 20), b''):
            digest.update(block)
    return digest.hexdigest()


def git(*args):
    return subprocess.run(['git', '-C', str(ROOT), *args], check=True, capture_output=True, text=True).stdout.strip()


def files_of(directory):
    return sorted(str(p.relative_to(directory)) for p in Path(directory).rglob('*') if p.is_file() or p.is_symlink())


def version_of(directory):
    text = (Path(directory) / 'version.php').read_text(encoding='utf-8')
    out = {}
    for name in ('component', 'version', 'release', 'maturity', 'requires', 'supported'):
        match = re.search(r'\$plugin->' + name + r"\s*=\s*'?([^;']+?)'?\s*;", text)
        out[name] = match.group(1) if match else None
    return out


def dependencies_of(directory):
    text = (Path(directory) / 'version.php').read_text(encoding='utf-8')
    block = re.search(r'\$plugin->dependencies\s*=\s*\[(.*?)\];', text, re.S)
    return dict(re.findall(r"'([a-z_]+)'\s*=>\s*(\d+)", block.group(1))) if block else {}


def check_content(directory):
    """What is wrong with the unpacked archive, one line each."""
    directory = Path(directory)
    wrong = []
    names = files_of(directory)
    for name in REQUIRED:
        if name not in names:
            wrong.append(f'missing: {name}')
    for name in names:
        path = directory / name
        if any(re.search(p, name) for p in FORBIDDEN):
            wrong.append(f'not for a server: {name}')
        if path.is_symlink():
            wrong.append(f'a link: {name}')
            continue
        if path.stat().st_mode & 0o111:
            wrong.append(f'executable: {name}')
        if path.stat().st_size < 2 << 20:
            text = path.read_text(encoding='utf-8', errors='replace')
            for pattern in SECRETS:
                if re.search(pattern, text):
                    wrong.append(f'looks like a key: {name}')
    # Every AMD module with its build, and no build without its source.
    sources = {n[len('amd/src/'):-3] for n in names if n.startswith('amd/src/') and n.endswith('.js')}
    builds = {n[len('amd/build/'):-7] for n in names if n.startswith('amd/build/') and n.endswith('.min.js')}
    for name in sorted(sources ^ builds):
        wrong.append(f'amd: {name} has no {"build" if name in sources else "source"}')
    # A link that worked in the repository has to work here too.
    for name in ('README.md', 'SECURITY.md', 'research/README.md', 'worker/README.md'):
        if name not in names:
            continue
        for target in re.findall(r'\]\(([^)\s]+)\)', (directory / name).read_text(encoding='utf-8')):
            if re.match(r'(https?:|mailto:|#)', target):
                continue
            path = os.path.normpath(os.path.join(os.path.dirname(name), target.split('#')[0]))
            if path not in names and not (directory / path).is_dir():
                wrong.append(f'link: {name} -> {target}')
    # A command the texts name for operators is one that was delivered.
    for name in ('README.md', 'SECURITY.md', 'lang/en/local_catquizlab.php', 'lang/de/local_catquizlab.php'):
        for target in set(re.findall(r'(?<!admin/)\bcli/[a-z0-9_]+\.php', (directory / name).read_text(encoding='utf-8'))):
            if target not in names:
                wrong.append(f'command: {name} names {target}')
    return wrong


def sbom(directory, commit, archive):
    """The inventory of what is delivered and what the delivered worker installs. Returns it and what is wrong."""
    directory = Path(directory)
    version = version_of(directory)
    lock = json.loads((directory / 'worker/package-lock.json').read_text(encoding='utf-8'))
    wrong = []
    components = []
    for name, needs in sorted(dependencies_of(directory).items()):
        components.append({'type': 'application', 'name': name, 'version': '>=' + needs, 'scope': 'required',
                           'licenses': [{'license': {'id': 'GPL-3.0-or-later'}}],
                           'description': 'Moodle plugin, installed by the operator; not part of the delivery'})
    for path, package in sorted(lock.get('packages', {}).items()):
        if path == '':
            continue
        name = path.split('node_modules/')[-1]
        licence = package.get('license')
        if licence not in LICENCES:
            wrong.append(f'licence: {name} {package.get("version")} has {licence!r}')
        if not str(package.get('integrity', '')).startswith('sha512-') or not str(package.get('resolved', '')).startswith(
                'https://registry.npmjs.org/'):
            wrong.append(f'lock: {name} {package.get("version")} is not pinned to the registry with a sha512')
            continue
        import base64
        components.append({'type': 'library', 'name': name, 'version': package['version'],
                           'purl': f'pkg:npm/{name.replace("@", "%40")}@{package["version"]}',
                           'licenses': [{'expression': licence}] if licence and ' ' in licence
                           else [{'license': {'id': licence}}],
                           'hashes': [{'alg': 'SHA-512',
                                       'content': base64.b64decode(package['integrity'][7:].split()[0]).hex()}],
                           'scope': 'optional' if package.get('optional') or package.get('dev') else 'required'})
    return {'bomFormat': 'CycloneDX', 'specVersion': '1.5', 'version': 1,
            'metadata': {'component': {'type': 'application', 'name': version['component'], 'version': version['version'],
                                       'licenses': [{'license': {'id': 'GPL-3.0-or-later'}}],
                                       'hashes': [{'alg': 'SHA-256', 'content': sha256(archive)}],
                                       'properties': [{'name': 'commit', 'value': commit},
                                                      {'name': 'release', 'value': version['release']}]}},
            'components': components}, wrong


def describe(directory):
    out = {}
    for name in files_of(directory):
        path = Path(directory) / name
        out[name] = {'size': path.stat().st_size, 'mode': '%04o' % (path.stat().st_mode & 0o777), 'sha256': sha256(path)}
    return out


def build(ref, out):
    out = Path(out)
    out.mkdir(parents=True, exist_ok=True)
    commit = git('rev-parse', '--verify', ref + '^{commit}')
    archive = out / 'catquizlab.zip'
    target = out / 'catquizlab'
    if target.exists():
        shutil.rmtree(target)
    subprocess.run(['git', '-C', str(ROOT), 'archive', '--format=zip', '--prefix=' + PREFIX, '-o', str(archive.resolve()), commit],
                   check=True)
    with zipfile.ZipFile(archive) as packed:
        for entry in packed.infolist():
            # Python does not keep modes: the archive's own are what an unpacked file has.
            path = packed.extract(entry, out)
            mode = (entry.external_attr >> 16) & 0o777
            os.chmod(path, mode or (0o755 if entry.is_dir() else 0o644))
    wrong = check_content(target)
    bill, more = sbom(target, commit, archive)
    wrong += more
    files = describe(target)
    manifest = {'commit': commit, 'tree': git('rev-parse', commit + '^{tree}'), 'archive': {
        'name': archive.name, 'size': archive.stat().st_size, 'sha256': sha256(archive)},
        'plugin': version_of(target), 'dependencies': dependencies_of(target),
        'count': len(files), 'bytes': sum(f['size'] for f in files.values()), 'files': files}
    (out / 'manifest.json').write_text(json.dumps(manifest, indent=1, sort_keys=True) + '\n', encoding='utf-8')
    (out / 'sbom.cdx.json').write_text(json.dumps(bill, indent=1) + '\n', encoding='utf-8')
    print(f'{manifest["count"]} files, {manifest["bytes"]} bytes, version {manifest["plugin"]["version"]}, commit {commit}')
    print(f'archive sha256 {manifest["archive"]["sha256"]}')
    print(f'{len(bill["components"])} components in the inventory')
    return wrong


def compare(directory, manifest):
    expected = json.loads(Path(manifest).read_text(encoding='utf-8'))['files']
    found = describe(directory)
    wrong = [f'missing: {n}' for n in sorted(set(expected) - set(found))]
    wrong += [f'not delivered: {n}' for n in sorted(set(found) - set(expected))]
    wrong += [f'changed: {n}' for n in sorted(set(found) & set(expected)) if found[n]['sha256'] != expected[n]['sha256']]
    return wrong


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('--out')
    parser.add_argument('--ref', default='HEAD')
    parser.add_argument('--check')
    parser.add_argument('--manifest')
    args = parser.parse_args()
    if args.check and args.manifest:
        wrong = compare(args.check, args.manifest)
    elif args.out:
        wrong = build(args.ref, args.out)
    else:
        parser.print_usage()
        return 2
    for line in wrong:
        print('FAIL ' + line)
    print('PASS' if not wrong else f'FAIL {len(wrong)}')
    return 1 if wrong else 0


if __name__ == '__main__':
    sys.exit(main())
