#!/usr/bin/env python3
"""The checked full export and the pushed tree are the same tree (#210 AK03, DoD02).

    handover.py write --base=SHA [--ref=HEAD]
    handover.py check [--ref=HEAD] [--sha=COMMIT] [--history]
    handover.py check --zip=FILE | --dir=DIR
    handover.py steps [--dir=CHECKOUT]

write  puts .github/handover.json down: every versioned file with its mode and its git blob id, the version of
       version.php, the commit the work started from (its full id), and what has to be done by hand when the export is
       copied over a checkout of that commit: files to delete, modes to set. A copy deletes nothing, and on the way
       through a ZIP the modes can get lost. That is how four deleted files and three modes went wrong on 29.12.2026.

check  compares a commit of this repository, a ZIP or a directory with it, both ways: missing, additional and changed
       files, wrong modes, another version. With --sha the commit read must be that one; with --history the commit the
       work started from must be among its ancestors (needs the history, not a shallow checkout). Every deviation is on a
       line of its own, followed by the commands that put it right. Nothing is changed.

steps  prints the commands for the files to delete and the modes to set, for a checkout the export was copied over.

The manifest cannot hold its own id: it is the one file compared by being read. What it lists is bound together in
"content", a SHA-256 over all its lines, so that a line changed by hand is noticed too.

Exit code: 0 the same, 1 not the same, 2 wrong use or unreadable. A file that cannot be read never passes.
"""

import argparse
import hashlib
import json
import os
import re
import shlex
import stat
import subprocess
import sys
import zipfile

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
NAME = '.github/handover.json'
FORMAT = 1
# What lies in a working directory and is never versioned.
UNVERSIONED = {'.git', 'node_modules', '__pycache__', '.pytest_cache'}


class HandoverError(Exception):
    """Nothing can be compared."""


def git(root, *args, text=True):
    done = subprocess.run(['git', '-C', root, *args], capture_output=True, text=text)
    if done.returncode != 0:
        said = done.stderr if text else done.stderr.decode('utf-8', 'replace')
        raise HandoverError(f'git {" ".join(args[:3])}: {said.strip()}')
    return done.stdout


def blob(data):
    """The id git gives these bytes."""
    return hashlib.sha1(b'blob %d\0' % len(data) + data).hexdigest()


def tree_of_commit(root, ref):
    """path => (mode, blob id) of a commit."""
    out = {}
    for entry in git(root, 'ls-tree', '-r', '-z', '--full-tree', ref).split('\0'):
        if entry:
            meta, path = entry.split('\t', 1)
            mode, _, name = meta.split()
            out[path] = (mode, name)
    if not out:
        raise HandoverError(f'{ref} has no file')
    return out


def tree_of_dir(directory):
    out = {}
    for base, dirs, files in os.walk(directory):
        for name in [d for d in dirs if os.path.islink(os.path.join(base, d))]:
            files.append(name)
        dirs[:] = [d for d in dirs if d not in UNVERSIONED and not os.path.islink(os.path.join(base, d))]
        for name in files:
            path = os.path.join(base, name)
            rel = os.path.relpath(path, directory).replace(os.sep, '/')
            if rel == '.git':
                continue
            if os.path.islink(path):
                out[rel] = ('120000', blob(os.fsencode(os.readlink(path))))
                continue
            with open(path, 'rb') as f:
                out[rel] = ('100755' if os.stat(path).st_mode & stat.S_IXUSR else '100644', blob(f.read()))
    if not out:
        raise HandoverError(f'{directory} has no file')
    return out


def tree_of_zip(path):
    """The files of a ZIP, below its one top directory when all of them are in one."""
    out = {}
    try:
        with zipfile.ZipFile(path) as packed:
            for entry in packed.infolist():
                if entry.is_dir():
                    continue
                if entry.filename in out:
                    raise HandoverError(f'{entry.filename} is in the ZIP twice')
                mode = entry.external_attr >> 16
                kind = '120000' if stat.S_ISLNK(mode) else '100755' if mode & stat.S_IXUSR else '100644'
                out[entry.filename] = (kind, blob(packed.read(entry)))
    except (OSError, zipfile.BadZipFile) as e:
        raise HandoverError(f'{path}: {e}') from e
    if not out:
        raise HandoverError(f'{path} has no file')
    if 'version.php' not in out:
        tops = {name.split('/', 1)[0] for name in out}
        if len(tops) != 1:
            raise HandoverError(f'{path}: no version.php at the top and not one directory')
        out = {name.split('/', 1)[1]: entry for name, entry in out.items() if '/' in name}
    return out


def content_id(files):
    lines = ''.join(f'{mode} {name} {path}\n' for path, (mode, name) in sorted(files.items()))
    return hashlib.sha256(lines.encode('utf-8')).hexdigest()


def version_in(text):
    match = re.search(r'^\$plugin->version\s*=\s*(\d+)\s*;', text, re.M)
    if not match:
        raise HandoverError('version.php names no version')
    return match.group(1)


def write(root, base, ref):
    """The manifest of a commit; the manifest itself is not part of it."""
    if not re.fullmatch(r'[0-9a-f]{40}', base or ''):
        raise HandoverError('--base needs the full id of the commit the work started from')
    files = tree_of_commit(root, ref)
    before = tree_of_commit(root, base)
    for tree in (files, before):
        tree.pop(NAME, None)
    manifest = {
        'format': FORMAT,
        'version': version_in(git(root, 'show', f'{ref}:version.php')),
        'base': base,
        'content': content_id(files),
        'deleted': sorted(set(before) - set(files)),
        'modes': {p: files[p][0] for p in sorted(set(files) & set(before)) if files[p][0] != before[p][0]},
        'executable': sorted(p for p, (mode, _) in files.items() if mode == '100755'),
        'files': {p: list(files[p]) for p in sorted(files)},
    }
    # One file on one line: a change of one file is a change of one line.
    head = json.dumps({k: v for k, v in manifest.items() if k != 'files'}, indent=1, ensure_ascii=False)
    body = ',\n'.join(f'  {json.dumps(p, ensure_ascii=False)}: {json.dumps(e)}' for p, e in manifest['files'].items())
    os.makedirs(os.path.dirname(os.path.join(root, NAME)), exist_ok=True)
    with open(os.path.join(root, NAME), 'w', encoding='utf-8') as f:
        f.write(head[:-2] + ',\n "files": {\n' + body + '\n }\n}\n')
    return manifest


def parse(data, where):
    try:
        manifest = json.loads(data)
        files = {p: (mode, name) for p, (mode, name) in manifest['files'].items()}
        good = manifest['format'] == FORMAT and files and re.fullmatch(r'\d{10}', manifest['version']) \
            and re.fullmatch(r'[0-9a-f]{40}', manifest['base']) and isinstance(manifest['deleted'], list) \
            and isinstance(manifest['modes'], dict)
    except (ValueError, KeyError, TypeError, AttributeError) as e:
        raise HandoverError(f'{where}: the manifest cannot be read ({type(e).__name__}: {e})') from e
    if not good:
        raise HandoverError(f'{where}: the manifest is not complete')
    if manifest['content'] != content_id(files):
        raise HandoverError(f'{where}: the manifest was changed after it was made')
    manifest['files'] = files
    return manifest


def compare(manifest, found, version):
    """What differs, and the commands that put a checkout right."""
    expected = manifest['files']
    found = {p: e for p, e in found.items() if p != NAME}
    wrong, commands = [], []
    for path in sorted(set(expected) - set(found)):
        wrong.append(f'missing: {path}')
    for path in sorted(set(found) - set(expected)):
        wrong.append(f'additional: {path}' + (' (deleted in this delivery)' if path in manifest['deleted'] else ''))
        commands.append(f'git rm -- {shlex.quote(path)}')
    for path in sorted(set(found) & set(expected)):
        if found[path][1] != expected[path][1]:
            wrong.append(f'changed: {path}')
        if found[path][0] != expected[path][0]:
            wrong.append(f'mode: {path} is {found[path][0]}, checked as {expected[path][0]}')
            if expected[path][0] in ('100755', '100644'):
                commands.append(f'git update-index --chmod={"+x" if expected[path][0] == "100755" else "-x"} -- '
                                + shlex.quote(path))
    if version != manifest['version']:
        wrong.append(f'version: {version}, checked as {manifest["version"]}')
    return wrong, commands


def check_commit(root, ref, sha, history):
    commit = git(root, 'rev-parse', '--verify', ref + '^{commit}').strip()
    found = tree_of_commit(root, commit)
    if NAME not in found:
        raise HandoverError(f'{commit} has no {NAME}')
    manifest = parse(git(root, 'show', f'{commit}:{NAME}'), commit)
    wrong, commands = compare(manifest, found, version_in(git(root, 'show', f'{commit}:version.php')))
    if sha is not None and sha != commit:
        wrong.insert(0, f'commit: {commit} was read, {sha or "none"} was asked for')
    if history:
        done = subprocess.run(['git', '-C', root, 'merge-base', '--is-ancestor', manifest['base'], commit], capture_output=True)
        if done.returncode != 0:
            wrong.append(f'base: {manifest["base"]} is not among the ancestors of {commit}, or this checkout has no history')
    return manifest, wrong, commands, commit


def check_export(found, where, read):
    if NAME not in found:
        raise HandoverError(f'{where} has no {NAME}')
    manifest = parse(read(NAME), where)
    if 'version.php' not in found:
        raise HandoverError(f'{where} has no version.php')
    wrong, commands = compare(manifest, found, version_in(read('version.php').decode('utf-8')))
    return manifest, wrong, commands


def read_dir(directory):
    def read(name):
        with open(os.path.join(directory, name), 'rb') as f:
            return f.read()
    return read


def read_zip(path):
    def read(name):
        with zipfile.ZipFile(path) as packed:
            hit = [n for n in packed.namelist() if n == name or n.split('/', 1)[-1] == name]
            return packed.read(hit[0])
    return read


def main(argv=None, root=ROOT):
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = parser.add_subparsers(dest='command', required=True)
    make = sub.add_parser('write')
    make.add_argument('--base', required=True)
    make.add_argument('--ref', default='HEAD')
    see = sub.add_parser('check')
    see.add_argument('--ref', default='HEAD')
    see.add_argument('--sha')
    see.add_argument('--history', action='store_true')
    see.add_argument('--zip')
    see.add_argument('--dir')
    do = sub.add_parser('steps')
    do.add_argument('--dir', default=root)
    args = parser.parse_args(argv)
    try:
        if args.command == 'write':
            manifest = write(root, args.base, args.ref)
            print(f'{NAME}: {len(manifest["files"])} files, version {manifest["version"]}, content {manifest["content"]}, '
                  f'{len(manifest["deleted"])} deleted, {len(manifest["modes"])} modes changed since {args.base}')
            return 0
        if args.command == 'steps':
            manifest = parse(read_dir(args.dir)(NAME), args.dir)
            for path in manifest['deleted']:
                print(f'git rm --ignore-unmatch -- {shlex.quote(path)}')
            for path in manifest['executable']:
                print(f'git update-index --chmod=+x -- {shlex.quote(path)}')
            return 0
        if args.zip and args.dir:
            raise HandoverError('one of --zip and --dir')
        if args.zip:
            where = args.zip
            manifest, wrong, commands = check_export(tree_of_zip(args.zip), where, read_zip(args.zip))
        elif args.dir:
            where = args.dir
            manifest, wrong, commands = check_export(tree_of_dir(args.dir), where, read_dir(args.dir))
        else:
            manifest, wrong, commands, where = check_commit(root, args.ref, args.sha, args.history)
    except (HandoverError, OSError) as e:
        print(f'handover: FAIL\n{e}', file=sys.stderr)
        return 2
    for line in wrong:
        print(line)
    if commands:
        print('\nTo put a checkout right:\n' + '\n'.join(commands))
    print(f'handover: {"FAIL, " + str(len(wrong)) + " deviations" if wrong else "PASS"}: {where}, '
          f'{len(manifest["files"])} files, version {manifest["version"]}, content {manifest["content"]}')
    return 1 if wrong else 0


if __name__ == '__main__':
    sys.exit(main())
