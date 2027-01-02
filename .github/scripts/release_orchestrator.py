#!/usr/bin/env python3
"""One start that proves a tagged release and, only when it is proven, has it built and published.

    release_orchestrator.py run  OWNER/REPO TAG [--config=FILE] [--dir=CHECKOUT]
    release_orchestrator.py gate OWNER/REPO TAG [--config=FILE] [--dir=CHECKOUT]

run   resolves the tag to its commit once and refuses a tag that is malformed, unknown or not the release version.php
      names. Then, stage by stage (.github/release-orchestrator.json), it takes the newest run of every workflow on exactly
      that commit: a green one is reused, a running one waited for, and where there is none or a red one the workflow is
      started on the tag, once. Only when every stage is green does it start the release artefact, which asks "gate" again
      before it builds. Last it reads back that the release carries its files and that they are of this commit.
gate  asks the same question and starts nothing.

Fail closed: a missing, red, cancelled or unfinished run, a run of another commit, a green run that left the needed jobs
out, or an API that does not answer never counts as proof. A pull request's run does not count either: it tested the merge
of the branch, not the commit. Started again after a failure, it reuses what is green and does not publish twice.

The GitHub calls go through gh; the workflow's own GITHUB_TOKEN is enough. Standard library only.
Exit code: 0 released (run) or proven (gate), 1 not, 2 wrong use.
"""

import json
import os
import re
import subprocess
import sys
import time

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
CONFIG = '.github/release-orchestrator.json'
SHA = re.compile(r'[0-9a-f]{40}')

# Overridable for the tests. The whole wait ends before the job's own limit of 360 minutes, so that the summary is written.
POLL = float(os.environ.get('ORCH_POLL_SECONDS', '30'))
TIMEOUT = float(os.environ.get('ORCH_TIMEOUT_SECONDS', str(340 * 60)))
APPEAR = float(os.environ.get('ORCH_APPEAR_SECONDS', '300'))
RETRY = float(os.environ.get('ORCH_RETRY_SECONDS', '10'))

GREEN, WAITING, RED, MISSING = 'success', 'running', 'failed', 'missing'


class Stop(Exception):
    """The release cannot be proven; the text says why."""


def gh(*args, tries=4):
    """What gh prints. A call that keeps failing stops the release: no answer is no proof."""
    for attempt in range(tries):
        done = subprocess.run(['gh', *args], capture_output=True, text=True)
        if done.returncode == 0:
            return done.stdout
        if attempt + 1 < tries:
            time.sleep(RETRY)
    raise Stop(f'gh {" ".join(args[:2])}: {done.stderr.strip()[:300] or "no answer"}')


def pages(path, key):
    """Every entry of a paged list."""
    out, page = [], 1
    while True:
        part = json.loads(gh('api', f'{path}{"&" if "?" in path else "?"}per_page=100&page={page}'))[key]
        out += part
        if len(part) < 100:
            return out
        page += 1


def git(directory, *args):
    done = subprocess.run(['git', '-C', directory, *args], capture_output=True, text=True)
    return done.stdout if done.returncode == 0 else None


def resolve(directory, tag, pattern):
    """The commit of the tag, which has to be the release that version.php declares there."""
    if not re.fullmatch(pattern, tag) or '..' in tag or tag.endswith(('.', '.lock')):
        raise Stop(f'{tag!r} is no release tag of this plugin')
    sha = (git(directory, 'rev-parse', '--verify', '--quiet', '--end-of-options', f'refs/tags/{tag}^{{commit}}') or '').strip()
    if not SHA.fullmatch(sha):
        raise Stop(f'there is no tag {tag} in this repository')
    version = git(directory, 'show', f'{sha}:version.php') or ''
    declared = re.search(r"^\s*\$plugin->release\s*=\s*['\"]([^'\"]+)['\"]\s*;", version, re.M)
    if not declared or 'v' + declared.group(1) != tag:
        raise Stop(f'version.php of {sha[:7]} declares release {declared.group(1) if declared else "(none)"}, the tag is {tag}')
    return sha


class Release:
    """One tag of one repository."""

    def __init__(self, repo, tag, sha, config):
        self.repo, self.tag, self.sha, self.config = repo, tag, sha, config
        self.deadline = time.monotonic() + TIMEOUT
        self.chosen = {}    # workflow -> id of the run that counts
        self.rows = []

    def fill(self, text):
        return re.sub(r'\{run:([^}]+)\}', lambda found: str(self.chosen[found.group(1)]), text)

    def runs(self, entry):
        """The workflow's runs on this commit, newest first."""
        found = pages(f'repos/{self.repo}/actions/workflows/{entry["workflow"]}/runs?head_sha={self.sha}', 'workflow_runs')
        titles = [self.fill(text) for text in entry.get('title', [])]
        return sorted((run for run in found
                       if run['head_sha'] == self.sha and not run['event'].startswith('pull_request')
                       and all(text in (run.get('display_title') or '') for text in titles)),
                      key=lambda run: run['id'], reverse=True)

    def judge(self, entry, run):
        """(state, why) of one run; (None, why) for one that is green but left the needed jobs out."""
        if run['status'] != 'completed':
            return WAITING, run['status']
        ended = run['conclusion']
        needed = entry.get('jobs', [])
        jobs = {}
        if needed:
            for job in pages(f'repos/{self.repo}/actions/runs/{run["id"]}/jobs?filter=latest', 'jobs'):
                jobs.setdefault(job['name'], []).append(job['conclusion'])
        lacking = [name for name in needed if jobs.get(name) != ['success']]
        if not lacking and (ended == 'success' or (needed and entry.get('judge') == 'jobs')):
            return GREEN, ''
        if lacking and ended == 'success' and all(set(jobs.get(name, ['skipped'])) == {'skipped'} for name in lacking):
            return None, 'did not run: ' + ', '.join(lacking)
        return RED, ended if not lacking else f'{ended}; not green: ' + ', '.join(lacking)

    def newest(self, entry, above=0):
        """(state, run, why): the newest run that says something. Older ones are not asked once it is red."""
        why = 'no run on this commit'
        for run in self.runs(entry):
            if run['id'] <= above:
                break
            state, said = self.judge(entry, run)
            if state:
                return state, run, said
            why = f'{run["html_url"]} {said}'
        return MISSING, None, why

    def start(self, entry):
        args = ['workflow', 'run', entry['workflow'], '--repo', self.repo, '--ref', self.tag]
        for key, value in sorted(entry.get('inputs', {}).items()):
            args += ['-f', f'{key}={self.fill(value)}']
        print(f'{entry["workflow"]}: started on {self.tag}', flush=True)
        # Never repeated: a start that only seemed to fail would run twice.
        gh(*args, tries=1)

    def settle(self, entries, dispatch, fresh=False):
        """Wait until every workflow has its verdict; starts what is missing or red, once each. True when all are green."""
        began, verdict, said = {}, {}, {}
        while True:
            for entry in entries:
                name = entry['workflow']
                if name in verdict:
                    continue
                above, since = began.get(name, (0, None))
                if fresh and since is None:
                    state, run, why = MISSING, None, ''
                else:
                    state, run, why = self.newest(entry, above)
                if state in (MISSING, RED) and dispatch and since is None:
                    known = [r['id'] for r in self.runs(entry)]
                    self.start(entry)
                    began[name] = (max(known, default=0), time.monotonic())
                    continue
                if state == MISSING and since is not None:
                    if time.monotonic() - since < APPEAR or self.unfinished(entry, above):
                        continue
                    why = f'started, but {why}'
                if state == WAITING and dispatch:
                    if said.get(name) != run['id']:
                        said[name] = run['id']
                        print(f'{name}: waiting for {run["html_url"]}', flush=True)
                    continue
                verdict[name] = (state, run, why, since is not None)
                print(f'{name}: {state} {why}', flush=True)
            if len(verdict) == len(entries):
                break
            if time.monotonic() > self.deadline:
                for entry in entries:
                    verdict.setdefault(entry['workflow'], (WAITING, None, 'not finished in time; start again later', False))
                break
            time.sleep(POLL)
        for entry in entries:
            state, run, why, started = verdict[entry['workflow']]
            if state == GREEN:
                self.chosen[entry['workflow']] = run['id']
                why = 'started here' if started else 'reused'
            link = f'[run {run["id"]}]({run["html_url"]})' if run else '–'
            self.rows.append(f'| {entry["workflow"]} | {state} | {link} | {why.replace("|", "/")} |')
        return all(state == GREEN for state, *_ in verdict.values())

    def unfinished(self, entry, above):
        return any(run['id'] > above and run['status'] != 'completed' for run in self.runs(entry))

    def prove(self, dispatch):
        """Every stage, each only when the one before is green."""
        for stage in self.config['stages']:
            if not self.settle(stage, dispatch):
                return False
        return True

    def published(self):
        """True when the release carries every file, of this commit; False when it lacks one; stops on another commit's."""
        listed = [r for r in json.loads(gh('api', f'repos/{self.repo}/releases?per_page=100')) if r['tag_name'] == self.tag]
        if not listed:
            return False
        names = [asset['name'] for asset in listed[0]['assets']]
        proof = [n for n in names if re.fullmatch(self.config['commit_asset'], n)]
        for name in proof:
            if self.sha not in gh('release', 'download', self.tag, '--repo', self.repo, '--pattern', name, '--output', '-'):
                raise Stop(f'the release {self.tag} carries {name} of another commit: the tag was moved after it was published')
        return not listed[0]['draft'] and all(any(re.fullmatch(p, n) for n in names) for p in self.config['assets'])


def summary(lines):
    text = '\n'.join(lines) + '\n'
    print(text)
    if os.environ.get('GITHUB_STEP_SUMMARY'):
        with open(os.environ['GITHUB_STEP_SUMMARY'], 'a', encoding='utf-8') as handle:
            handle.write(text)


def main(argv):
    options = dict(a[2:].split('=', 1) for a in argv if a.startswith('--') and '=' in a)
    words = [a for a in argv if not a.startswith('--')]
    if len(words) != 3 or words[0] not in ('run', 'gate') or set(options) - {'config', 'dir'}:
        print(__doc__, file=sys.stderr)
        return 2
    command, repo, tag = words
    with open(options.get('config', os.path.join(ROOT, CONFIG)), encoding='utf-8') as handle:
        config = json.load(handle)
    head = [f'## Release {tag}' + (' — gate' if command == 'gate' else ''), '']
    release = None
    try:
        sha = resolve(options.get('dir', ROOT), tag, config['tag'])
        head += [f'Commit `{sha}`', '', '| Workflow | Result | Run | |', '|---|---|---|---|']
        release = Release(repo, tag, sha, config)
        if command == 'run':
            release.published()    # A release of another commit stops here, before hours of CI.
        if not release.prove(command == 'run'):
            raise Stop('not every required run is green on this commit')
        end = '**Proven.** Every required run is green on this commit.'
        if command == 'run':
            if release.published():
                end = '**Already released** with all its files; nothing was built again.'
            else:
                if not release.settle([config['artefact']], True, fresh=True):
                    raise Stop('the release artefact was not built and published')
                if not release.published():
                    raise Stop('the release does not carry all its files')
                end = f'**Released:** https://github.com/{repo}/releases/tag/{tag}'
        code = 0
    except Stop as stop:
        end, code = f'**Stopped, nothing further is published:** {stop}', 1
    summary(head + (release.rows if release else []) + ['', end])
    return code


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
