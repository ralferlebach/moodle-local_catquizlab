"""What http_checks.py asks, part by part (#205). Read there first."""

import csv
import io
import json
import pathlib
import re
import shutil
import time
import zipfile

from http_client import Forms

PARTS = []

# Every action that changes something: page, action, parameters and who may. A person's rights grow from left to right:
# nobody, viewer (reads), operator (edits, runs, exports), manager (deletes, holds everything), admin (the site).
RANK = ['guest', 'nobody', 'viewer', 'operator', 'manager', 'admin']


def actions(d):
    planned, finished, running = d['planned'], d['finished'], d['running']
    run, sitting, failed = d['finishedrun'], d['sitting'], d['failedsitting']
    out = []
    for name in ('prepareexperiment', 'startruns', 'startexperiment'):
        out.append(('runs.php', name, {'experimentid': planned}, 'operator'))
    for name in ('stopexperiment', 'resumeexperiment', 'continueexperiment'):
        out.append(('runs.php', name, {'experimentid': running, 'confirm': 1}, 'operator'))
    out.append(('runs.php', 'restartstopped', {'experimentid': d['stopped'], 'confirm': 1, 'understood': 1}, 'operator'))
    for name in ('globalpause', 'globalstop', 'globalresume'):
        out.append(('runs.php', name, {'confirm': 1, 'reason': 'x'}, 'manager'))
    out.append(('runs.php', 'resetallheld', {}, 'operator'))
    out.append(('runs.php', 'requeuetask', {'taskid': d['task']}, 'operator'))
    out.append(('runs.php', 'requeueattempt', {'attemptid': failed}, 'operator'))
    out.append(('runs.php', 'stopattempt', {'attemptid': failed, 'confirm': 1}, 'operator'))
    out.append(('runs.php', 'goonchain', {'chainid': 1}, 'operator'))
    out.append(('remeasure.php', 'remeasure', {'experimentid': finished, 'confirm': 1, 'fingerprint': 'x', 'batch': 'x' * 20,
                                               'note': 'x'}, 'operator'))
    out.append(('logcleanup.php', 'logcleanup', {'delete': 1, 'before': int(time.time()) - 5, 'kinds[]': 'tasks'}, 'admin'))
    out.append(('runs.php', 'restartattempt', {'attemptid': failed, 'confirm': 1}, 'operator'))
    for name in ('requeueincomplete', 'requeuefailed', 'resetcircuit', 'repairaccess', 'provision', 'start', 'cancel',
                 'reset', 'resetrerun', 'resumerun', 'reproduce', 'recheck'):
        out.append(('runs.php', name, {'runid': run, 'confirm': 1}, 'operator'))
    out.append(('runs.php', 'queueexport', {'runid': run}, 'operator'))
    for name in ('delete', 'deletedeep', 'cleanscales'):
        out.append(('runs.php', name, {'runid': run, 'confirm': 1, 'force': 1}, 'manager'))
    out.append(('experiment.php', 'delete', {'id': finished, 'confirmname': d['finishedname'], 'deep': 1}, 'manager'))
    for name in ('archive', 'duplicate'):
        out.append(('experiment.php', name, {'id': planned}, 'operator'))
    for name in ('createsweep', 'createsweepandstart', 'startdrafts'):
        out.append(('experiment.php', name, {'id': planned}, 'operator'))
    out.append(('classicref.php', 'assign', {'experimentid': planned, 'sourceid': finished}, 'operator'))
    out.append(('classicref.php', 'revoke', {'experimentid': planned, 'id': 1}, 'operator'))
    out.append(('presets.php', 'extract', {'fromexperiment': finished, 'kind': 'pool'}, 'operator'))
    out.append(('presets.php', 'delete', {'id': d['preset']}, 'operator'))
    out.append(('tasks.php', 'runscheduled', {'classname': '\\local_catquizlab\\task\\pipeline_tick'}, 'operator'))
    for name in ('wizard', 'wizardstart', 'setupruntime', 'setupaccess', 'installbrowser', 'setphpcli'):
        out.append(('operations.php', name, {'phpclipath': '/bin/true'}, 'admin'))
    for name in ('killpipeline', 'killtasks', 'killworkers', 'releaseguard'):
        out.append(('operations.php', name, {'checked': 1, 'reason': 'x'}, 'manager'))
    out.append(('operations.php', 'cleardebug', {}, 'manager'))
    for name in ('reap', 'releaseorphans', 'startworkers', 'purgeempty'):
        out.append(('operations.php', name, {}, 'operator'))
    for name in ('pauserun', 'resumerun'):
        out.append(('operations.php', name, {'runid': run}, 'operator'))
    return out


def ids(site, d):
    """What the data of run.sh is called, by its use."""
    one = site.one
    d.update(planned=int(d['OVERVIEW__OVERVIEW_PLANNED_EXPERIMENTID']), finished=int(d['FINISHED__PROGRESS_FINISHED_EXPERIMENTID']),
             running=int(d['RUNNING__PROGRESS_RUNNING_EXPERIMENTID']), stopped=int(d['STOPPED__STOPPED_EXPERIMENTID']),
             results=int(d['RESULTS__PLOTS_EXPERIMENTID']), modes=int(d['MODES__MODES_EXPERIMENTID']),
             rows=int(d['ROWS__ROWS_EXPERIMENTID']), provisioned=int(d['PROVISIONED_EXPERIMENTID']),
             provisionedrun=int(d['PROVISIONED_RUNID']))
    d['finishedrun'] = one('SELECT MIN(id) AS x FROM {local_catquizlab_run} WHERE experimentid = ?', d['finished'])
    d['finishedname'] = one('SELECT name FROM {local_catquizlab_experiment} WHERE id = ?', d['finished'])
    d['sitting'] = one('SELECT MIN(id) AS x FROM {local_catquizlab_attempt} WHERE runid = ?', d['finishedrun'])
    d['failedsitting'] = one('SELECT MAX(id) AS x FROM {local_catquizlab_attempt} WHERE status = 40') or d['sitting']
    d['task'] = one("SELECT MIN(id) AS x FROM {task_adhoc} WHERE component = 'local_catquizlab'") or 1
    d['preset'] = one('SELECT MIN(id) AS x FROM {local_catquizlab_preset}') or 0
    return d


def answered(r):
    """Said what was done or why not: a message, or the preview that names what it would do and what stands against it."""
    return r.said() != '' or '/diagnosis.php' in r.url and 'data-region="catquizlab-diagnosis"' in r.text


def part(function):
    PARTS.append(function)
    return function


@part
def refused(checks, site, people, d):
    """Without the right, without the key, or as a link: nothing of the site is another one afterwards."""
    d = ids(site, d)
    if not d['preset']:
        people['admin'].act('presets.php', 'extract', fromexperiment=d['finished'], kind='pool')
        d = ids(site, d)
    before = site.state()

    def unchanged(what):
        nonlocal before
        after = site.state()
        changed = [t for t in after if after[t] != before.get(t)]
        checks.that(what + ' changed nothing', changed == [], ', '.join(changed))
        before = after

    for page, action, params, needs in actions(d):
        what = f'{page} {action}'
        for name in RANK[:RANK.index(needs)]:
            r = people[name].act(page, action, follow=False, **params)
            # To the sign-in, or to the preview that only reads and has its own right.
            said = r.status in (303, 302) and re.search('/login/|/diagnosis[.]php', r.headers.get('Location') or '')
            checks.that(f'{what} by {name}', said or (r.status in (403, 404, 500) and r.said() != '') or 'nopermissions' in r.text
                        or 'Zugriff' in r.said() or 'permission' in r.said().lower(), f'{r.status} {r.said()[:160]}')
            checks.that(f'{what} by {name} is told without a stack trace of a fault', 'Coding error' not in r.text)
        unchanged(f'{what} by those who may not')
        # Who may, but without the session key, and by a link that carries it.
        admin = people['admin']
        r = admin.post(page, {'action': action, **params}, follow=False)
        checks.that(f'{what} without the session key', r.status != 200 or r.said() != '', str(r.status))
        r = admin.get(page, {'action': action, 'sesskey': admin.key, **params}, follow=False)
        checks.that(f'{what} as a link', r.status != 200 or r.said() != '' or 'confirmname' in r.text, str(r.status))
        unchanged(f'{what} without the key or as a link')


@part
def views(checks, site, people, d):
    """Every page as those see it who may, in both languages."""
    d = ids(site, d)
    experiments = [d[k] for k in ('finished', 'running', 'stopped', 'planned', 'results', 'modes', 'rows', 'provisioned')]
    experiments += [int(d[k]) for k in d if k.endswith('_EXPERIMENTID') and int(d[k]) not in experiments]
    pages = [('index.php', {'tab': t}) for t in ('experiments', 'setup', 'settings')]
    pages += [('index.php', {'tab': 'experiments', 'q': 'Overview', 'sort': s}) for s in ('name', 'activity', 'status', 'wrong')]
    pages += [('index.php', {'tab': 'experiments', 'q': 'nothing of the kind'})]
    pages += [('index.php', {'experimentid': e}) for e in experiments[:4]]
    pages += [('experiment.php', {}), ('import.php', {}), ('presets.php', {}), ('logs.php', {}), ('operations.php', {}),
              ('runs.php', {}), ('report.php', {}), ('batch.php', {'ids[]': [int(i) for i in d['BATCH__BATCH_IDS'].split(',')]})]
    for e in experiments:
        pages += [('experiment.php', {'id': e}), ('runs.php', {'experimentid': e}), ('compare.php', {'experimentid': e}),
                  ('classicref.php', {'experimentid': e}), ('report.php', {'experimentid': e})]
    for run in site.rows('SELECT id FROM {local_catquizlab_run} ORDER BY id'):
        pages += [('runs.php', {'runid': run['id']})]
        for show in ('all', 'problems', 'failed', 'done') if run['id'] in (d['finishedrun'], d['provisionedrun']) else ():
            pages += [('runs.php', {'runid': run['id'], 'show': show, 'page': 1})]
        pages += [('diagnosis.php', {'runid': run['id']})]
    pages += [('diagnosis.php', {})] + [('diagnosis.php', {'experimentid': e}) for e in experiments]
    pages += [('diagnosis.php', {'runid': d['provisionedrun'], 'about': about})
              for about in ('cancel', 'reset', 'cleanscales', 'repairaccess', 'requeueincomplete')]
    for sitting in {d['sitting'], d['failedsitting']}:
        pages += [('diagnosis.php', {'attemptid': sitting}), ('diagnosis.php', {'attemptid': sitting, 'about': 'stopattempt'}),
                  ('runs.php', {'runid': site.one('SELECT runid FROM {local_catquizlab_attempt} WHERE id = ?', sitting),
                                'attemptid': sitting})]
    pages += [('remeasure.php', {'experimentid': e}) for e in experiments]
    pages += [('remeasure.php', {'attemptid': d['failedsitting'], 'kinds[]': 'failed', 'page': 1}), ('logcleanup.php', {})]
    pages += [('runs.php', {'strategy': 'fastest', 'status': '30', 'model': 'raschbirnbaum', 'replication': 1}),
              ('report.php', {'runid': d['finishedrun']})]
    tabs = ('overview', 'global', 'subscales', 'deficits', 'robustness', 'testflow', 'rawdata', 'export')
    for e in (d['results'], d['finished'], d['modes']):
        for tab in tabs:
            pages += [('results.php', {'experimentid': e, 'tab': tab, 'compute': 1})]
    for tab in tabs:
        pages += [('results.php', {'experimentid': d['results'], 'tab': tab, 'validity': 'all', 'validityrule': 'engine', 'compute': 1}),
                  ('results.php', {'tab': tab})]
    pages += [('logs.php', {'experimentid': d['running'], 'hours': 0}), ('logs.php', {'channel': 'ui', 'severity': 'error', 'page': 1}),
              ('logs.php', {'from': '2026-01-01', 'to': '2030-01-01', 'newestfirst': 1, 'search': 'run'}),
              ('logs.php', {'runid': d['finishedrun'], 'lifecycleonly': 1}), ('logs.php', {'attemptid': d['sitting']})]
    pages += [('compare.php', {'experimentid': d['results'], 'groupby': g, 'metric': m})
              for g, m in (('model', 'bias'), ('stratum', 'rmse'), ('wrong', 'wrong'))]
    for page, params in pages:
        for name, lang in (('admin', 'de'), ('viewer', 'en')):
            if page in ('import.php', 'batch.php', 'logcleanup.php') and name == 'viewer':
                continue
            r = people[name].get(page, {**params, 'lang': lang})
            what = f'{page} {params} for {name}'
            checks.that(what + ' answers', r.status == 200, f'{r.status} {r.said()[:200]}')
            checks.that(what + ' is whole', r.broken() == '' and '</html>' in r.text, r.broken())
    r = people['viewer'].get('index.php', {'tab': 'settings', 'lang': 'en'})
    checks.that('a viewer is offered no settings to save', not any(n == 'worker_concurrency' for f in Forms(r.text).forms for n, v in f['fields']) and 'submitbutton' not in r.text)
    r = people['admin'].get('/admin/settings.php', {'section': 'local_catquizlab_settings', 'lang': 'en'})
    checks.that('Moodle\'s own settings page', r.status == 200 and 's_local_catquizlab_worker_concurrency' in r.text and not r.broken(),
                r.broken())
    r = people['admin'].get('results.php', {'experimentid': d['results'], 'tab': 'overview', 'profile': 1})
    checks.that('the profile of a request, for administrators', r.status == 200 and not r.broken(), r.broken())


@part
def downloads(checks, site, people, d):
    """Every file: only for whoever may export, whole, and of the selection."""
    d = ids(site, d)
    manager, viewer = people['manager'], people['viewer']
    e = d['results']
    valid = site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_attempt} a JOIN {local_catquizlab_run} r ON r.id = a.runid'
                     ' WHERE r.experimentid = ? AND a.status IN (20, 30)', e)
    for level in ('attempt', 'run', 'cell', 'scale', 'person', 'item', 'step', 'comparison', 'replication', 'subscale'):
        r = manager.get('results.php', {'experimentid': e, 'action': 'csv', 'level': level, 'validity': 'all'})
        if r.status != 200 or 'text/csv' not in r.headers.get('Content-Type', ''):
            checks.that(f'export {level} is said to be unknown', 'unknown' in r.said().lower() or 'level' in r.said().lower(), r.said()[:200])
            continue
        rows = list(csv.reader(io.StringIO(r.text.lstrip('\ufeff'))))
        rows = [row for row in rows if row and not row[0].startswith('#')]
        some = level in ('attempt', 'run', 'person', 'step')
        checks.that(f'export {level} as CSV', len(rows) > (1 if some else 0) and len({len(row) for row in rows}) == 1, f'{len(rows)} rows')
        if level == 'attempt':
            checks.that('one row per sitting', len(rows) - 1 == valid, f'{len(rows) - 1} of {valid}')
        j = manager.get('results.php', {'experimentid': e, 'action': 'json', 'level': level, 'validity': 'all'})
        checks.that(f'export {level} as JSON', isinstance(json.loads(j.text), (dict, list)))
        m = manager.get('results.php', {'experimentid': e, 'action': 'meta', 'level': level, 'validity': 'all'})
        checks.that(f'metadata of {level}', isinstance(json.loads(m.text), dict))
        r = viewer.get('results.php', {'experimentid': e, 'action': 'csv', 'level': level})
        checks.that(f'export {level} not for a viewer', 'text/csv' not in r.headers.get('Content-Type', ''))
    r = manager.act('results.php', 'package', experimentid=e)
    checks.that('the reproducibility package', 'json' in r.headers.get('Content-Type', '') and json.loads(r.text) != {})
    r = viewer.act('results.php', 'package', experimentid=e)
    checks.that('no reproducibility package for a viewer', 'json' not in r.headers.get('Content-Type', '') and r.said() != '')
    r = manager.act('results.php', 'researchpackage', experimentid=e)
    if r.raw[:2] == b'PK':
        names = zipfile.ZipFile(io.BytesIO(r.raw)).namelist()
        checks.that('the research package', zipfile.ZipFile(io.BytesIO(r.raw)).testzip() is None and len(names) > 5, str(names)[:200])
    else:
        checks.that('the research package is said to be too large', r.said() != '')
    r = manager.act('results.php', 'researchpackagelater', experimentid=e)
    checks.that('a package built later is queued', site.one(
        "SELECT COUNT(1) AS n FROM {task_adhoc} WHERE classname LIKE '%build_research_package%'") >= 1, r.said())
    r = manager.act('runs.php', 'queueexport', runid=999999999)
    checks.that('no export is queued of a run that does not exist', r.said() != '' and int(site.one(
        "SELECT COUNT(1) AS n FROM {task_adhoc} WHERE customdata LIKE '%999999999%'")) == 0, r.said())
    checks.that('no research package without an experiment', 'PK' != manager.act('results.php', 'researchpackage').text[:2])
    r = viewer.act('results.php', 'researchpackage', experimentid=e)
    checks.that('no research package for a viewer', r.raw[:2] != b'PK' and r.said() != '')
    for variant in ('declarative', 'full', 'resolved', 'wrong'):
        r = manager.get('experiment.php', {'id': e, 'action': 'export', 'variant': variant})
        checks.that(f'the definition as a file ({variant})', r.text.lstrip().startswith('{') and json.loads(r.text) != {} or r.said() != '',
                    r.text[:100])
    r = viewer.get('experiment.php', {'id': e, 'action': 'export'})
    checks.that('no definition file for a viewer', not r.text.lstrip().startswith('{'))
    r = manager.get('compare.php', {'experimentid': e, 'action': 'export'})
    checks.that('the comparison as a file', 'csv' in r.headers.get('Content-Type', ''), r.said())
    r = manager.get('classicref.php', {'experimentid': e, 'action': 'export'})
    checks.that('the references as a file', 'csv' in r.headers.get('Content-Type', ''), r.said())
    admin = people['admin']
    for name in ('downloadjson', 'downloadlifecycle', 'download'):
        r = admin.post('logs.php', {name: 1, 'sesskey': admin.key, 'hours': 0, 'experimentid': d['running']})
        checks.that(f'logs: {name}', 'attachment' in (r.headers.get('Content-Disposition') or ''), r.said())
        r = admin.get('logs.php', {name: 1, 'sesskey': admin.key})
        checks.that(f'logs: {name} not by a link', 'attachment' not in (r.headers.get('Content-Disposition') or ''))
    r = admin.get('logs.php', {'tail': 1, 'after': 1})
    checks.that('the live tail', isinstance(json.loads(r.text)['lines'], list))
    r = admin.act('operations.php', 'exportdebug')
    checks.that('the action trace as a file', 'attachment' in (r.headers.get('Content-Disposition') or ''), r.said())
    for scope in ('run', 'failed', 'attempt', 'wrong'):
        r = admin.act('runs.php', 'artefactzip', runid=d['finishedrun'], scope=scope, attemptid=d['sitting'])
        checks.that(f'artefacts of {scope}: a file or said that there is none', r.raw[:2] == b'PK' or r.said() != '')
    r = admin.get('plotpdf.php', {'key': 'nothing'})
    checks.that('a plot that is not kept', r.status != 200 or r.said() != '', str(r.status))
    # A plot that the results page just offered.
    for tab in ('global', 'subscales', 'overview'):
        text = admin.get('results.php', {'experimentid': e, 'tab': tab, 'compute': 1}).text
        key = re.search(r'plotpdf\.php\?key=([0-9a-z]+)', text)
        if key:
            r = admin.get('plotpdf.php', {'key': key.group(1)})
            checks.that(f'a plot of {tab} as PDF', r.raw[:5] == b'%PDF-', str(r.status) + r.said())


@part
def library(checks, site, people, d):
    """Presets, references, a copy, an archive: what they leave in the tables, and what they answer when they cannot."""
    d = ids(site, d)
    p = people['operator']
    count = site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_preset}')
    for kind in ('pool', 'persons', 'wrong'):
        r = p.act('presets.php', 'extract', fromexperiment=d['finished'], kind=kind)
        checks.that(f'preset of {kind} taken', r.status == 200 and not r.broken(), r.said())
    now = site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_preset}')
    checks.that('presets are stored', now > count, f'{count} -> {now}')
    new = site.one('SELECT MAX(id) AS n FROM {local_catquizlab_preset}')
    p.act('presets.php', 'delete', id=new)
    checks.that('one is deleted', site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_preset} WHERE id = ?', new) == 0)
    r = p.act('presets.php', 'delete', id=999999)
    checks.that('one that is not there', r.said() != '' and not r.broken(), r.broken())
    r = people['viewer'].get('presets.php', {'fromexperiment': d['finished']})
    checks.that('the library with an experiment to take from', r.status == 200 and not r.broken())

    r = p.act('classicref.php', 'assign', experimentid=d['planned'], sourceid=d['planned'])
    checks.that('no experiment is its own reference', r.said() != '' and site.one(
        'SELECT COUNT(1) AS n FROM {local_catquizlab_classicref} WHERE targetexperimentid = sourceexperimentid') == 0, r.said())
    for source in (d['finished'], d['results'], d['modes'], 999999):
        r = p.act('classicref.php', 'assign', experimentid=d['planned'], sourceid=source, note='a note')
        checks.that(f'reference from {source}: assigned or said why not', r.status in (200, 404) and r.said() != '', r.said())
    for row in site.rows('SELECT id FROM {local_catquizlab_classicref} WHERE status = 1'):
        p.act('classicref.php', 'revoke', experimentid=d['planned'], id=row['id'], reason='no longer')
        checks.that('the reference of another experiment is not taken back here', site.one(
            'SELECT status FROM {local_catquizlab_classicref} WHERE id = ?', row['id']) == 1)
    r = p.act('classicref.php', 'revoke', experimentid=d['planned'], id=999999)
    checks.that('a reference that is not there', r.said() != '')

    before = site.one('SELECT MAX(id) AS n FROM {local_catquizlab_experiment}')
    r = p.act('experiment.php', 'duplicate', id=d['finished'])
    copy = site.one('SELECT MAX(id) AS n FROM {local_catquizlab_experiment}')
    checks.that('a copy is an experiment of its own', copy > before, r.said())
    checks.that('without runs', site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_run} WHERE experimentid = ?', copy) == 0)
    r = p.act('experiment.php', 'createsweep', id=copy)
    runs = site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_run} WHERE experimentid = ?', copy)
    checks.that('its runs are planned', runs > 0, r.said())
    r = p.act('experiment.php', 'createsweep', id=copy)
    checks.that('planned once', site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_run} WHERE experimentid = ?', copy) == runs, r.said())
    r = p.act('experiment.php', 'archive', id=copy)
    checks.that('archived or said why not', r.status == 200 and not r.broken(), r.broken())


@part
def deletion(checks, site, people, d):
    """Nothing goes without its name; what goes, goes whole; what stays is untouched."""
    d = ids(site, d)
    m = people['manager']
    m.act('experiment.php', 'duplicate', id=d['finished'])
    copy = site.rows('SELECT id, name FROM {local_catquizlab_experiment} ORDER BY id DESC')[0]
    m.act('experiment.php', 'createsweep', id=copy['id'])
    run = site.one('SELECT MIN(id) AS n FROM {local_catquizlab_run} WHERE experimentid = ?', copy['id'])
    r = m.get('experiment.php', {'action': 'delete', 'id': copy['id']})
    checks.that('the preview of a deletion', 'confirmname' in r.text and not r.broken(), r.broken())
    r = m.act('experiment.php', 'delete', id=copy['id'], confirmname='another name')
    checks.that('another name deletes nothing', site.one(
        'SELECT timedeleting FROM {local_catquizlab_experiment} WHERE id = ?', copy['id']) == 0 and r.said() != '')
    r = m.get('runs.php', {'action': 'delete', 'runid': run, 'sesskey': m.key})
    checks.that('a run is asked for before it goes', site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_run} WHERE id = ?', run) == 1)
    others = site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_run} WHERE experimentid <> ?', copy['id'])
    m.act('runs.php', 'delete', runid=run, confirm=1)
    checks.that('and goes', site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_run} WHERE id = ?', run) == 0)
    r = m.act('runs.php', 'delete', runid=run, confirm=1)
    checks.that('once', r.status == 404 or r.said() != '')
    live = site.one('SELECT MIN(r.id) AS n FROM {local_catquizlab_run} r JOIN {local_catquizlab_attempt} a ON a.runid = r.id'
                    ' WHERE r.status = 20 AND a.status = 10')
    if live:
        r = m.act('runs.php', 'delete', runid=live, confirm=1)
        checks.that('not while it is played', site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_run} WHERE id = ?', live) == 1, r.said())
    m.act('experiment.php', 'delete', id=copy['id'], confirmname=copy['name'], deep=1)
    checks.that('an experiment is on its way out', site.one(
        'SELECT COUNT(1) AS n FROM {local_catquizlab_experiment} WHERE id = ? AND timedeleting = 0', copy['id']) == 0)
    r = m.act('runs.php', 'startexperiment', experimentid=copy['id'])
    checks.that('and is not started any more', r.status == 200 and not r.broken(), r.said())
    site.run('tasks.php')
    checks.that('and gone after its task', site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_experiment} WHERE id = ?', copy['id']) == 0)
    checks.that('the others are all there', site.one(
        'SELECT COUNT(1) AS n FROM {local_catquizlab_run} WHERE experimentid <> ?', copy['id']) == others)
    checks.that('said in the site\'s log, once each', site.one(
        "SELECT COUNT(1) AS n FROM {logstore_standard_log} WHERE eventname LIKE '%experiment_deleted' AND objectid = ?", copy['id']) == 1
        and site.one("SELECT COUNT(1) AS n FROM {logstore_standard_log} WHERE eventname LIKE '%run_deleted' AND objectid = ?", run) == 1)


@part
def control(checks, site, people, d):
    """Running, holding, stopping, going on: through the buttons of the page, with the state they leave."""
    d = ids(site, d)
    m = people['manager']
    mode = lambda: site.one("SELECT value FROM {config_plugins} WHERE plugin = 'local_catquizlab' AND name = 'globalcontrol'")  # noqa: E731
    for action, word in (('globalpause', 'pause'), ('globalresume', ''), ('globalstop', 'stop'), ('globalresume', '')):
        if action == 'globalresume' and '"stopped"' in str(mode()):
            r = m.act('runs.php', action, confirm=1, reason='check')
            checks.that('not resumed while interrupted executions may still end', '"stopped"' in str(mode()) and r.said() != '')
            site.run('gone.php')
        if action != 'globalpause':
            r = m.act('runs.php', action, reason='check')
            checks.that(f'{action} says first what it does', 'confirm' in r.text and not r.broken(), r.broken())
        r = m.act('runs.php', action, confirm=1, reason='check')
        checks.that(f'{action} answers', r.status == 200 and r.said() != '' and not r.broken(), r.broken())
        site.run('tasks.php')
        r = m.get('runs.php')
        checks.that(f'the page after {action}', r.status == 200 and not r.broken(), r.broken())
        if word:
            r = m.act('runs.php', 'startexperiment', experimentid=d['planned'])
            checks.that(f'a start during {word} is accepted for later or refused, and said', r.said() != '')
    checks.that('all execution goes on', '"running"' in str(mode()), str(mode()))
    operations = [row['kind'] for row in site.rows('SELECT id, kind FROM {local_catquizlab_globalop} ORDER BY id')]
    checks.that('all of it on record', {'pause', 'stop', 'resume'} <= set(operations), str(operations))

    p = people['operator']
    for e in (d['planned'], d['running'], d['stopped'], d['finished'], d['rows'], d['provisioned']):
        for action in ('resumeexperiment', 'continueexperiment', 'stopexperiment', 'restartstopped'):
            r = p.get('runs.php', {'action': action, 'experimentid': e, 'sesskey': p.key})
            checks.that(f'{action} of {e}: shown or said why not', r.status == 200 and not r.broken(), r.broken())
    p.act('runs.php', 'stopexperiment', experimentid=d['running'], confirm=1)
    checks.that('stopped: nothing of it is handed out', site.one(
        'SELECT COUNT(1) AS n FROM {local_catquizlab_attempt} a JOIN {local_catquizlab_run} r ON r.id = a.runid'
        ' WHERE r.experimentid = ? AND a.status IN (0, 10)', d['running']) == 0)
    kept = site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_attempt} a JOIN {local_catquizlab_run} r ON r.id = a.runid'
                    ' WHERE r.experimentid = ? AND a.status IN (20, 30)', d['running'])
    r = p.act('runs.php', 'resumeexperiment', experimentid=d['running'], confirm=1)
    checks.that('resumed or said why not', r.said() != '' and not r.broken(), r.said())
    checks.that('what was collected is kept', site.one(
        'SELECT COUNT(1) AS n FROM {local_catquizlab_attempt} a JOIN {local_catquizlab_run} r ON r.id = a.runid'
        ' WHERE r.experimentid = ? AND a.status IN (20, 30)', d['running']) == kept)
    r = p.act('runs.php', 'continueexperiment', experimentid=d['rows'], confirm=1)
    checks.that('continued or said why not', r.said() != '' and not r.broken(), r.broken())
    for e in (d['planned'], d['finished'], 999999):
        for action in ('prepareexperiment', 'startexperiment', 'startruns'):
            r = p.act('runs.php', action, experimentid=e)
            checks.that(f'{action} of {e} is answered', r.said() != '' and not r.broken(), f'{r.status} {r.broken()}')
    r = p.act('runs.php', 'restartstopped', experimentid=d['stopped'], confirm=1, understood=1)
    checks.that('stopped runs begin again', site.one(
        'SELECT COUNT(1) AS n FROM {local_catquizlab_attempt} a JOIN {local_catquizlab_run} r ON r.id = a.runid'
        ' WHERE r.experimentid = ? AND r.status <> 30 AND a.status IN (20, 30)', d['stopped']) == 0, r.said())


@part
def rows(checks, site, people, d):
    """One run, one sitting: each recovery, on a run it is for and on one it is not for."""
    d = ids(site, d)
    p, m = people['operator'], people['manager']
    states = dict(pair.split(':')[::-1] for pair in d['ROWS__ROWS_RUNS'].split(','))
    runs = [int(states[k]) for k in ('held', 'failed', 'complete', 'stopped', 'aggregating')] + [d['provisionedrun']]
    for action in ('resetcircuit', 'requeueincomplete', 'requeuefailed', 'repairaccess', 'recheck', 'provision', 'start',
                   'resumerun', 'reproduce', 'resetrerun', 'reset', 'cancel', 'queueexport', 'unknownaction'):
        for run in runs:
            if action in ('resumerun', 'resetrerun'):
                r = p.get('runs.php', {'action': action, 'runid': run, 'sesskey': p.key})
                checks.that(f'{action} of run {run} shown first', r.status == 200 and not r.broken(), r.broken())
            r = p.carry('runs.php', action, runid=run, confirm=1)
            checks.that(f'{action} of run {run} is answered', r.status in (200, 404) and not r.broken(), f'{r.status} {r.broken()}')
    r = m.carry('runs.php', 'cleanscales', runid=d['provisionedrun'])
    checks.that('scales left over: cleaned or said why not', answered(r) and not r.broken(), r.broken())
    r = p.carry('runs.php', 'resetallheld')
    checks.that('all held runs', answered(r))
    failed = site.one('SELECT MAX(id) AS n FROM {local_catquizlab_attempt} WHERE status = 40')
    if failed:
        r = p.get('runs.php', {'action': 'restartattempt', 'attemptid': failed, 'sesskey': p.key})
        checks.that('a sitting to discard is shown first', r.status == 200 and not r.broken(), r.broken())
        r = p.act('runs.php', 'restartattempt', attemptid=failed, confirm=1)
        checks.that('discarded or said why not', r.said() != '')
    failed = site.one('SELECT MAX(id) AS n FROM {local_catquizlab_attempt} WHERE status = 40')
    if checks.that('there is another failed sitting', bool(failed)):
        p.act('runs.php', 'requeueattempt', attemptid=failed)
        checks.that('a repair not shown before is shown, not done', site.one(
            'SELECT status FROM {local_catquizlab_attempt} WHERE id = ?', failed) == 40)
        p.carry('runs.php', 'requeueattempt', attemptid=failed)
        checks.that('a failed sitting waits again', site.one(
            'SELECT status FROM {local_catquizlab_attempt} WHERE id = ?', failed) == 0)
        others = site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_attempt} WHERE status = 0')
        r = p.carry('runs.php', 'stopattempt', attemptid=failed)
        checks.that('one sitting is stopped, no other', not r.broken() and site.one(
            'SELECT COUNT(1) AS n FROM {local_catquizlab_attempt} WHERE status = 0') == others - 1, r.said())
    r = p.act('runs.php', 'requeueattempt', attemptid=99999999)
    checks.that('a sitting that is not there', r.status in (200, 404) and r.said() != '' and not r.broken(), f'{r.status} {r.broken()}')
    foreign = site.one("SELECT MIN(id) AS n FROM {task_adhoc} WHERE classname NOT LIKE '%catquizlab%'") or 99999999
    r = p.act('runs.php', 'requeuetask', taskid=foreign)
    checks.that('a task of somebody else is left alone', r.said() != '')
    mine = site.one("SELECT MIN(id) AS n FROM {task_adhoc} WHERE classname LIKE '%catquizlab%'")
    if mine:
        p.act('runs.php', 'requeuetask', taskid=mine)
        checks.that('an own task is due now', site.one('SELECT faildelay FROM {task_adhoc} WHERE id = ?', mine) in (0, None))


@part
def operations(checks, site, people, d):
    """The operations page: what an operator may, what only the administrator may, and that the setup says what it did."""
    d = ids(site, d)
    p, m, a = people['operator'], people['manager'], people['admin']
    for action, params in (('selftest', {}), ('reap', {}), ('releaseorphans', {}), ('startworkers', {}),
                           ('pauserun', {'runid': d['provisionedrun']}), ('resumerun', {'runid': d['provisionedrun']}),
                           ('pauserun', {'runid': 999999}), ('unknownaction', {})):
        r = p.carry('operations.php', action, returnurl='/local/catquizlab/runs.php', **params)
        checks.that(f'{action} is answered', r.status in (200, 404) and answered(r) and not r.broken(),
                    f'{r.status} {r.broken()}')
    for action, params in (('releaseguard', {}), ('releaseguard', {'reason': 'x', 'checked': 1}),
                           ('releaseguard', {'reason': 'x', 'checked': 1, 'returnurl': '/local/catquizlab/runs.php'}),
                           ('killtasks', {}), ('killworkers', {}), ('cleardebug', {})):
        r = m.act('operations.php', action, **params)
        checks.that(f'{action} is answered', r.status in (200, 404) and r.said() != '' and not r.broken(),
                    f'{r.status} {r.broken()}')
    r = m.act('operations.php', 'killpipeline')
    checks.that('stopping the pipeline is the global stop, asked for first', 'globalstop' in r.text and not r.broken(), r.broken())
    for path in ('/bin/true', '/nowhere/php', '', '/etc/passwd'):
        before = site.one("SELECT value FROM {config} WHERE name = 'pathtophp'")
        r = a.act('operations.php', 'setphpcli', phpclipath=path)
        checks.that(f'php at "{path}"', r.status == 200 and not r.broken(), r.broken())
        if path in ('/nowhere/php', '/etc/passwd'):
            checks.that(f'"{path}" is no program and is not stored',
                        site.one("SELECT value FROM {config} WHERE name = 'pathtophp'") == before)
    r = a.act('operations.php', 'purgeempty')
    checks.that('purging empty engine attempts is switched off', r.said() != '')
    r = a.act('operations.php', 'setupaccess')
    checks.that('the access is set up', site.one(
        "SELECT COUNT(1) AS n FROM {external_tokens} t JOIN {user} u ON u.id = t.userid WHERE u.username = 'catquizlab_worker'") == 1,
        r.said())
    for name in ('pipeline_tick', 'nothing_like_it'):
        r = p.act('tasks.php', 'runscheduled', classname='\\local_catquizlab\\task\\' + name)
        checks.that(f'the task {name} by hand', r.status == 200 and r.said() != '' and not r.broken(), r.broken())
    r = p.act('tasks.php', 'runscheduled', classname='\\core\\task\\delete_unconfirmed_users_task')
    checks.that('no task of somebody else', r.said() != '')
    r = a.get('enginediagnosis.php', {'cmid': site.one('SELECT MAX(id) AS n FROM {course_modules}') or 1})
    checks.that('the engine\'s diagnosis of an activity', r.status == 200 or r.said() != '', f'{r.status} {r.broken()}')


@part
def measured_again(checks, site, people, d):
    """Sittings without a result, chosen, seen and confirmed: exactly those, once, and never one with a result."""
    d = ids(site, d)
    p = people['operator']
    e = int(d['REMEASURE__REMEASURE_EXPERIMENTID'])
    confirm = lambda f: any(n == 'fingerprint' for n, v in f['fields'])  # noqa: E731
    waiting = lambda: site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_remeasure} WHERE experimentid = ?', e)  # noqa: E731
    page = p.get('remeasure.php', {'experimentid': e, 'lang': 'en'})
    checks.that('what can be measured again', any(confirm(f) for f in Forms(page.text).forms) and not page.broken(), page.broken())
    checks.that('seeing it approves nothing', waiting() == 0)
    r = p.send(page, {'note': ''}, which=confirm)
    checks.that('not without a reason', waiting() == 0 and r.said() != '', r.said())
    r = p.send(page, {'note': 'x', 'fingerprint': 'somethingelse'}, which=confirm)
    checks.that('not what was not shown', waiting() == 0 and r.said() != '', r.said())
    regular = site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_attempt} a JOIN {local_catquizlab_run} r ON r.id = a.runid'
                       ' WHERE r.experimentid = ? AND a.status = 30', e)
    r = p.send(page, {'note': 'after the check'}, which=confirm)
    approved = waiting()
    checks.that('confirmed', approved > 0 and r.said() != '' and not r.broken(), r.said())
    p.send(page, {'note': 'after the check'}, which=confirm)
    checks.that('sent twice, taken once', waiting() == approved)
    site.run('tasks.php')
    checks.that('and every result is still there', site.one(
        'SELECT COUNT(1) AS n FROM {local_catquizlab_attempt} a JOIN {local_catquizlab_run} r ON r.id = a.runid'
        ' WHERE r.experimentid = ? AND a.status = 30', e) == regular)
    r = p.get('remeasure.php', {'experimentid': e, 'lang': 'en'})
    checks.that('what is under way or refused is said', r.status == 200 and not r.broken(), r.broken())


@part
def log_entries(checks, site, people, d):
    """Log entries of the simulation before a moment: counted first, deleted after a confirmation, no others."""
    a = people['admin']
    r = people['manager'].get('logcleanup.php')
    checks.that('for administrators only', r.status in (403, 404, 500) or 'permission' in r.text.lower(), str(r.status))
    form = lambda f: any(n == 'before[year]' for n, v in f['fields'])  # noqa: E731
    sure = lambda f: ('delete', '1') in f['fields']  # noqa: E731
    page = a.get('logcleanup.php', {'lang': 'en'})
    r = a.send(page, {'before[year]': '2037'}, 'submitbutton', form)
    checks.that('a moment to come is refused', not any(sure(f) for f in Forms(r.text).forms) and not r.broken(), r.broken())
    entries = lambda: site.one("SELECT COUNT(1) AS n FROM {logstore_standard_log}")  # noqa: E731
    r = a.send(page, {'before[year]': '2001'}, 'submitbutton', form)
    checks.that('nothing is that old', not any(sure(f) for f in Forms(r.text).forms) and r.said() != '', r.said())
    now = time.localtime()
    moment = {'before[day]': now.tm_mday, 'before[month]': now.tm_mon, 'before[year]': now.tm_year,
              'before[hour]': now.tm_hour, 'before[minute]': now.tm_min}
    r = a.send(page, moment, 'submitbutton', form)
    offered = any(sure(f) for f in Forms(r.text).forms)
    checks.that('counted, and nothing deleted yet', offered and not r.broken(), r.said())
    if offered:
        own = "SELECT COUNT(1) AS n FROM {task_log} WHERE component <> 'local_catquizlab'"
        kept = site.one(own)
        r = a.send(r, which=sure)
        checks.that('on its way', r.said() != '' and not r.broken(), r.broken())
        site.run('tasks.php')
        checks.that('the log of the site\'s other tasks is untouched', site.one(own) >= kept)
        checks.that('on record, with who and how many', 'Admin' in a.get('logcleanup.php', {'lang': 'en'}).text and site.one(
            "SELECT COUNT(1) AS n FROM {local_catquizlab_chain} WHERE phase = 'logcleanup' AND state = 'done'") >= 1,
            str(site.rows("SELECT phase, state FROM {local_catquizlab_chain}")))


@part
def settings(checks, site, people, d):
    """What is wrong is refused at its field and not stored; what is right is stored, and the site's log says who."""
    p, a = people['operator'], people['admin']
    stored = lambda name: site.one(  # noqa: E731
        "SELECT value FROM {config_plugins} WHERE plugin = 'local_catquizlab' AND name = ?", name)
    ours = lambda f: any(n == 'worker_concurrency' for n, v in f['fields'])  # noqa: E731
    page = p.get('index.php', {'tab': 'settings', 'lang': 'en'})
    checks.that('an operator sees the programs and addresses, without a field for them',
                'name="worker_node_path"' not in page.text and 'name="worker_base_url"' not in page.text)
    before = {n: stored(n) for n in ('worker_concurrency', 'worker_safety_cap', 'worker_max_jobs', 'worker_node_path', 'worker_base_url')}
    for name, wrong in (('worker_concurrency', '0'), ('worker_concurrency', 'abc'), ('worker_concurrency', '5.5'),
                        ('worker_safety_cap', '-1'), ('worker_max_jobs', '-3'), ('worker_max_jobs', '9999999')):
        r = p.send(page, {name: wrong}, 'submitbutton', ours)
        checks.that(f'{name} = {wrong} is refused at the field', 'was not saved' in r.text or 'whole number' in r.text, r.said())
        checks.that(f'{name} = {wrong} is not stored', stored(name) == before[name])
    r = p.send(page, {'worker_concurrency': '3', 'worker_node_path': '/bin/false', 'worker_base_url': 'https://evil.example'},
               'submitbutton', ours)
    checks.that('a good value is stored', stored('worker_concurrency') == 3, r.said())
    checks.that('fields nobody offered are not taken', stored('worker_node_path') == before['worker_node_path']
                and stored('worker_base_url') == before['worker_base_url'])
    checks.that('who changed it is on record', site.one(
        "SELECT COUNT(1) AS n FROM {config_log} WHERE name = 'worker_concurrency' AND userid = ?",
        site.one("SELECT id FROM {user} WHERE username = 'cover_operator'")) >= 1)
    page = a.get('index.php', {'tab': 'settings', 'lang': 'en'})
    r = a.send(page, {'worker_base_url': 'https://evil.example'}, 'submitbutton', ours)
    checks.that('the service key goes to no other site', stored('worker_base_url') == before['worker_base_url']
                and 'evil.example' in r.text)
    r = a.send(page, {'worker_node_path': '/etc/passwd'}, 'submitbutton', ours)
    checks.that('a file that is no program', stored('worker_node_path') == before['worker_node_path'], r.said())
    r = people['viewer'].get('index.php', {'tab': 'settings'})
    if any(ours(f) for f in Forms(r.text).forms):
        people['viewer'].send(r, {'worker_concurrency': '9'}, 'submitbutton', ours)
        checks.that('a viewer stores nothing', stored('worker_concurrency') == 3)


@part
def editor(checks, site, people, d):
    """The editor: a new experiment as entered, a wrong one refused where it is wrong, a frozen one kept as it is."""
    d = ids(site, d)
    p = people['operator']
    ours = lambda f: any(n == 'name' for n, v in f['fields'])  # noqa: E731
    page = p.get('experiment.php', {'lang': 'en'})
    count = lambda: site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_experiment}')  # noqa: E731
    before = count()
    r = p.send(page, {'name': ''}, 'submitbutton', ours)
    checks.that('no experiment without a name', count() == before and not r.broken(), r.broken())
    r = p.send(page, {'name': 'Checked <b>experiment</b> & more', 'description': 'As entered: ä € 日本'}, 'submitbutton', ours)
    new = site.rows('SELECT id, name, configjson FROM {local_catquizlab_experiment} ORDER BY id DESC')[0]
    checks.that('a new experiment is stored', count() == before + 1 and new['name'].startswith('Checked'), r.said())
    checks.that('with a definition that is whole', isinstance(json.loads(new['configjson'] or 'null'), dict))
    r = p.get('experiment.php', {'id': new['id'], 'lang': 'en'})
    checks.that('its name is text on every page', '<b>experiment</b>' not in r.text)
    for changes in ({'replications': '0'}, {'replications': '-1'}, {'seed': 'x'}, {'personsn': '0'}, {'maxquestions': '-1'}):
        if any(n == list(changes)[0] for f in Forms(r.text).forms for n, v in f['fields']):
            s = p.send(r, changes, 'submitbutton', ours)
            checks.that(f'{changes} is answered', s.status == 200 and not s.broken(), s.broken())
    for button in ('previewbutton', 'saveandcreate', 'createsweepbutton'):
        s = p.send(r, {}, button, ours)
        checks.that(f'the button {button}', s.status == 200 and not s.broken(), s.broken())
    r = p.get('experiment.php', {'id': d['finished'], 'lang': 'en'})
    definition = site.one('SELECT configjson FROM {local_catquizlab_experiment} WHERE id = ?', d['finished'])
    forms = [f for f in Forms(r.text).forms if ours(f)]
    if forms:
        s = p.send(r, {'name': 'Renamed after its runs'}, 'submitbutton', ours)
        checks.that('an experiment with runs can be renamed', site.one(
            'SELECT name FROM {local_catquizlab_experiment} WHERE id = ?', d['finished']) == 'Renamed after its runs', s.said())
        checks.that('and keeps its definition', json.loads(site.one(
            'SELECT configjson FROM {local_catquizlab_experiment} WHERE id = ?', d['finished']))['seed'] == json.loads(definition)['seed'])
    v = people['viewer'].get('experiment.php', {'id': d['finished'], 'lang': 'en'})
    checks.that('a viewer reads it', v.status == 200 and not v.broken(), v.broken())
    r = p.get('experiment.php', {'id': 999999})
    checks.that('an experiment that is not there', r.status == 404 or r.said() != '', str(r.status))


@part
def elsewhere(checks, site, people, d):
    """Whatever else lies in the plugin's directory does nothing for somebody who asks for it over the web."""
    root = pathlib.Path(d['config']).parent
    root = next(p for p in (root / 'public/local/catquizlab', root / 'local/catquizlab') if (p / 'version.php').is_file())
    before = site.state()
    asked = 0
    for path in sorted(root.rglob('*.php')):
        name = str(path.relative_to(root))
        if '/' not in name or name.startswith(('classes/', 'lang/')) or 'node_modules/' in name or name.endswith('_test.php'):
            continue
        asked += 1
        started = time.monotonic()
        r = people['guest'].get(name, follow=False)
        took = time.monotonic() - started
        text = re.sub(r'<[^>]+>', ' ', r.text).strip()
        checks.that(f'{name} asked over the web', took < 5 and len(text) < 600, f'{r.status}, {took:.1f} s: {text[:200]}')
    checks.that('they were asked', asked > 60, str(asked))
    after = site.state()
    checks.that('and changed nothing', after == before, ', '.join(t for t in after if after[t] != before.get(t)))


@part
def imports(checks, site, people, d):
    """A definition and an archive of several: seen first, stored as chosen, once, and nothing of a broken one."""
    d = ids(site, d)
    p = people['operator']
    picker = site.one("SELECT i.id FROM {repository_instances} i JOIN {repository} r ON r.id = i.typeid WHERE r.type = 'upload'")
    ours = lambda f: any(n == 'definitionfile' for n, v in f['fields'])  # noqa: E731
    count = lambda: site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_experiment}')  # noqa: E731
    definition = p.get('experiment.php', {'action': 'export', 'id': d['planned'], 'sesskey': p.key})
    checks.that('a definition is exported', definition.text.lstrip().startswith('{'), definition.said())
    page = p.get('import.php', {'lang': 'en'})
    before = count()
    for name, content in (('broken.json', b'{"name": '), ('empty.json', b' '), ('other.json', b'{"a": 1}'), ('broken.zip', b'PK no')):
        r = p.send(page, {'definitionfile': p.upload(picker, name, content), 'confirmimport': '1'}, 'submitbutton', ours)
        checks.that(f'{name} is refused with a word', r.status == 200 and r.said() != '' and not r.broken(), r.broken())
    checks.that('and nothing of them is stored', count() == before)
    whole = json.loads(definition.text)
    taken = definition.raw
    r = p.send(page, {'definitionfile': p.upload(picker, 'one.json', taken)}, 'submitbutton', ours)
    checks.that('seen first: nothing stored, the name that is taken said', count() == before and not r.broken()
                and r.said() != '', r.said())
    r = p.send(page, {'definitionfile': p.upload(picker, 'one.json', taken), 'confirmimport': '1', 'conflictmode': 'version'},
               'submitbutton', ours)
    checks.that('stored beside the other', count() == before + 1, r.said())

    def named(name):
        text = definition.text
        old = site.one('SELECT name FROM {local_catquizlab_experiment} WHERE id = ?', d['planned'])
        return text.replace(json.dumps(old)[1:-1], name).replace(json.dumps(old, ensure_ascii=False)[1:-1], name)

    checks.that('the definition is a whole one', isinstance(whole, dict))
    archive = io.BytesIO()
    with zipfile.ZipFile(archive, 'w') as z:
        z.writestr('a.json', named('From an archive A'))
        z.writestr('b.json', named('From an archive B'))
        z.writestr('c.json', '{"broken"')
    draft = p.upload(picker, 'several.zip', archive.getvalue())
    before = count()
    r = p.send(page, {'definitionfile': draft}, 'submitbutton', ours)
    chosen = lambda f: any(n == 'preview' for n, v in f['fields'])  # noqa: E731
    checks.that('an archive is seen first', count() == before and any(chosen(f) for f in Forms(r.text).forms), r.said())
    entries = [n for f in Forms(r.text).forms if chosen(f) for n, v in f['fields'] if n.startswith('entry[')]
    checks.that('two of three can be chosen', len(entries) == 2, str(entries))
    s = p.send(r, {entries[1]: ''}, None, chosen)
    checks.that('a part of it only when that is said', count() == before and s.said() != '', s.said())
    s = p.send(r, {n: '' for n in entries}, None, chosen)
    checks.that('none chosen', count() == before and s.said() != '')
    s = p.send(r, {'preview': 'x' * 40, 'confirmpartial': '1'}, None, chosen)
    checks.that('another preview than the one shown stores nothing', count() == before and s.said() != '', s.said())
    s = p.send(r, {'confirmpartial': '1'}, None, chosen)
    checks.that('both are stored', count() == before + 2 and not s.broken(), s.said())
    s = p.send(r, {'confirmpartial': '1'}, None, chosen)
    checks.that('once, also when sent twice', count() == before + 2, s.said())
    r = people['viewer'].get('import.php')
    checks.that('not for a viewer', r.status in (403, 404, 500) or 'definitionfile' not in r.text)
    # A name somebody wrote into a file is text on every page that shows it (#223).
    mark = '</option></select><b data-mark="1">'
    draft = p.upload(picker, 'marked.json', named(json.dumps('Marked ' + mark)[1:-1]).encode())
    r = p.send(page, {'definitionfile': draft, 'confirmimport': '1'}, 'submitbutton', ours)
    stored = site.rows('SELECT id, name FROM {local_catquizlab_experiment} ORDER BY id DESC')[0]
    checks.that('a name with markup is stored as it is, or as text', stored['name'].startswith('Marked'), r.said())
    for where, params in (('index.php', {'tab': 'experiments', 'q': 'Marked'}), ('experiment.php', {'id': stored['id']}), ('presets.php', {}),
                          ('logs.php', {}), ('runs.php', {}), ('batch.php', {'ids[]': [stored['id']]}), ('results.php', {}),
                          ('results.php', {'experimentid': stored['id']}), ('compare.php', {'experimentid': stored['id']}),
                          ('classicref.php', {'experimentid': stored['id']}), ('report.php', {'experimentid': stored['id']}), ('operations.php', {})):
        r = people['manager'].get(where, params)
        checks.that(f'{where} shows a name with markup as text', '<b data-mark' not in r.text and not r.broken(), r.broken())


def results_pages(checks, site, people, d):
    """Report, comparison and references with figures in them, and the lists taken from them."""
    d = ids(site, d)
    v, p = people['viewer'], people['operator']
    withfigures = site.rows('SELECT r.experimentid, MIN(r.id) AS runid FROM {local_catquizlab_result} f'
                            ' JOIN {local_catquizlab_run} r ON r.id = f.runid GROUP BY r.experimentid')
    checks.that('there are results', withfigures != [])
    for row in withfigures:
        for params in ({'experimentid': row['experimentid']}, {'runid': row['runid']}):
            r = v.get('report.php', params)
            checks.that(f'report of {params}', '<table' in r.text and not r.broken(), r.broken())
            checks.that('the steps of the process stand there once', r.text.count('5. Logs') + r.text.count('5. Protokolle') == 1)
        for group in ('strategy', 'model', 'variant', 'stratum', 'severity', 'nonsense'):
            for metric in ('rmse', 'bias', 'mae', 'correlation', 'testlength', 'se', 'nonsense'):
                r = v.get('compare.php', {'experimentid': row['experimentid'], 'groupby': group, 'metric': metric})
                checks.that(f'comparison by {group} of {metric}', r.status == 200 and not r.broken(), r.broken())
        r = p.get('compare.php', {'experimentid': row['experimentid'], 'action': 'export'})
        table = list(csv.reader(io.StringIO(r.text)))
        checks.that('the figures as a list', len(table) > 1 and all(len(line) == len(table[0]) for line in table), r.said())
        r = v.get('compare.php', {'experimentid': row['experimentid'], 'action': 'export'})
        checks.that('not for a viewer', 'text/csv' not in (r.headers.get('Content-Type') or ''))
    target = site.one("SELECT MAX(targetexperimentid) AS n FROM {local_catquizlab_classicref} WHERE status = 1")
    for name in [k for k in d if k.startswith('REFERENCE__')]:
        if target is None and str(d[name]).isdigit():
            target = int(d[name])
    if target:
        sources = [row['id'] for row in site.rows('SELECT id FROM {local_catquizlab_experiment} WHERE id <> ?', target)]
        r = p.get('classicref.php', {'experimentid': target})
        checks.that('the page of a reference', r.status == 200 and not r.broken(), r.broken())
        for source in sources[:6]:
            r = p.get('classicref.php', {'experimentid': target, 'sourceid': source})
            checks.that(f'{source} compared as a reference', r.status == 200 and not r.broken(), r.broken())
        r = p.get('classicref.php', {'experimentid': target, 'action': 'export'})
        checks.that('the pairs as a list', len(list(csv.reader(io.StringIO(r.text)))) >= 1 and '<html' not in r.text, r.said())
    cm = site.one('SELECT MAX(testcmid) AS n FROM {local_catquizlab_run} WHERE id = ?', d['provisionedrun'])
    if cm:
        r = people['admin'].get('enginediagnosis.php', {'cmid': cm})
        checks.that('the engine\'s last words on an activity', json.loads(r.text)['cmid'] == cm, r.text[:200])
        r = people['guest'].get('enginediagnosis.php', {'cmid': cm}, follow=False)
        checks.that('not for a guest', r.status in (302, 303))


@part
def batch(checks, site, people, d):
    """Several at once: accepted together or not, each refusal with its reason, held while the site holds."""
    d = ids(site, d)
    p, m = people['operator'], people['manager']
    chosen = [int(i) for i in d['BATCH__BATCH_IDS'].split(',')]
    r = p.get('batch.php')
    checks.that('none chosen', r.status == 200 and r.said() != '' and not r.broken(), r.broken())
    r = p.get('batch.php', {'ids[]': chosen + [d['finished'], d['stopped'], 999999]})
    checks.that('who can and who cannot', r.status == 200 and not r.broken() and 'text-danger' in r.text, r.broken())
    orders = lambda: site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_execqueue} WHERE experimentid IN (?, ?)'  # noqa: E731
                              " AND state IN ('waiting', 'running')", *chosen)
    before = orders()
    r = p.get('batch.php', {'ids[]': chosen, 'confirm': 1, 'sesskey': p.key})
    checks.that('not by a link', orders() == before)
    r = people['viewer'].post('batch.php', [('ids[]', i) for i in chosen] + [('confirm', 1), ('sesskey', people['viewer'].key)])
    checks.that('not by a viewer', orders() == before, r.said())
    m.act('runs.php', 'globalpause', confirm=1, reason='batch')
    r = p.get('batch.php', {'ids[]': chosen})
    checks.that('while the site holds: said', r.said() != '' and not r.broken(), r.broken())
    r = p.post('batch.php', [('ids[]', i) for i in chosen + [d['finished']]] + [('confirm', 1), ('sesskey', p.key)])
    checks.that('accepted together, for later', orders() == 2, r.said())
    checks.that('and the one that cannot is named', str(d['finished']) in r.said(), r.said())
    r = p.post('batch.php', [('ids[]', i) for i in chosen] + [('confirm', 1), ('sesskey', p.key)])
    checks.that('not twice', orders() == 2, r.said())
    m.act('runs.php', 'globalresume', confirm=1, reason='batch')
    r = p.post('batch.php', [('confirm', 1), ('sesskey', p.key)])
    checks.that('nothing chosen, nothing done', r.said() != '' and not r.broken(), r.broken())


@part
def names(checks, site, people, d):
    """The name and description of an experiment with runs: changed as entered, not over somebody else's change."""
    d = ids(site, d)
    p = people['operator']
    ours = lambda f: any(n == 'metadataname' for n, v in f['fields'])  # noqa: E731
    name = lambda: site.one('SELECT name FROM {local_catquizlab_experiment} WHERE id = ?', d['modes'])  # noqa: E731
    page = p.get('experiment.php', {'id': d['modes'], 'lang': 'en'})
    checks.that('there is a form for it', any(ours(f) for f in Forms(page.text).forms))
    old = name()
    r = p.send(page, {'metadataname': ''}, 'submitbutton', ours)
    checks.that('not without a name', name() == old, r.said())
    r = p.send(page, {'metadataname': 'Modes, renamed', 'metadatadescription': 'Why & what'}, 'submitbutton', ours)
    checks.that('as entered', name() == 'Modes, renamed', r.said())
    r = p.send(page, {'metadataname': 'From an old page'}, 'submitbutton', ours)
    checks.that('an old page does not write over a newer change, or the change is on record', name() in (
        'Modes, renamed', 'From an old page') and not r.broken(), r.said())
    for e in (d['planned'], d['running'], d['provisioned'], d['stopped']):
        r = people['manager'].get('experiment.php', {'action': 'delete', 'id': e})
        checks.that(f'what deleting {e} would take along', 'confirmname' in r.text and not r.broken(), r.broken())
    for e in (d['finished'], d['planned']):
        r = p.act('experiment.php', 'startdrafts', id=e)
        checks.that(f'starting the drafts of {e} is answered', r.said() != '' and not r.broken(), r.broken())
    r = p.act('tasks.php', 'runscheduled', classname='\\nowhere\\task')
    checks.that('a task that is not there', r.said() != '')


@part
def references(checks, site, people, d):
    """A CLASSIC reference that is in use: read, handed out, taken back with a reason, and kept on record."""
    d = ids(site, d)
    p, v = people['operator'], people['viewer']
    row = site.rows('SELECT id, targetexperimentid AS target, sourceexperimentid AS source FROM {local_catquizlab_classicref}'
                    ' WHERE status = 1 ORDER BY id')[0]
    active = lambda: site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_classicref} WHERE status = 1 AND id = ?', row['id'])  # noqa: E731
    for person, may in ((p, True), (v, False)):
        r = person.get('classicref.php', {'experimentid': row['target'], 'lang': 'en'})
        checks.that('the reference in use', 'catquizlab-classicref-active' in r.text and not r.broken(), r.broken())
        checks.that('taken back only by whoever may change it', ('classicref-reason' in r.text) == may)
        r = person.get('classicref.php', {'experimentid': row['target'], 'action': 'export'})
        checks.that('the pairs only for whoever may export', ('text/csv' in r.headers.get('Content-Type', '')) == may, r.said()[:200])
        if may:
            lines = [line for line in csv.reader(io.StringIO(r.text.lstrip('\ufeff'))) if line]
            checks.that('every pair with all its columns', len(lines) > 1 and len({len(line) for line in lines}) == 1, str(len(lines)))
    v.act('classicref.php', 'revoke', experimentid=row['target'], id=row['id'], reason='x')
    checks.that('not taken back by a viewer', active() == 1)
    r = p.act('classicref.php', 'revoke', experimentid=row['target'], id=row['id'], reason='<b>checked</b>', lang='en')
    checks.that('taken back', active() == 0, r.said())
    r = p.get('classicref.php', {'experimentid': row['target'], 'lang': 'en'})
    checks.that('and on record, its reason as text', '&lt;b&gt;checked' in r.text or ('checked' in r.text and '<b>checked' not in r.text))
    r = p.get('classicref.php', {'experimentid': row['target'], 'sourceid': row['source'], 'lang': 'en'})
    checks.that('offered again after a look at every cell', 'catquizlab-classicref-check' in r.text and not r.broken(), r.broken())
    p.act('classicref.php', 'assign', experimentid=row['target'], sourceid=row['source'], note='=1+1')
    checks.that('in use again', site.one(
        'SELECT COUNT(1) AS n FROM {local_catquizlab_classicref} WHERE status = 1 AND targetexperimentid = ?', row['target']) == 1)


@part
def small_things(checks, site, people, d):
    """What a page says when there is nothing to do, and what an entry in a form that is right leads to."""
    a, p = people['admin'], people['operator']
    d = ids(site, d)
    php = shutil.which('php')
    r = a.act('operations.php', 'setphpcli', phpclipath=php, lang='en')
    checks.that('the PHP of the commands is stored once it has answered', site.one(
        "SELECT value FROM {config} WHERE name = 'pathtophp'") == php, r.said())
    r = a.act('operations.php', 'setupaccess', lang='en')
    checks.that('an access that is there is left as it is', r.said() != '' and not r.broken(), r.broken())
    states = dict(pair.split(':')[::-1] for pair in d['ROWS__ROWS_RUNS'].split(','))
    r = p.act('operations.php', 'resumerun', runid=int(states['held']), lang='en')
    checks.that('a held run is not simply let go', r.said() != '' and not r.broken(), r.broken())
    ours = lambda f: any(n == 'name' for n, v in f['fields'])  # noqa: E731
    page = p.get('experiment.php', {'lang': 'en'})
    before = site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_experiment}')
    r = p.send(page, {'name': 'never'}, 'cancel', ours)
    checks.that('cancelled: nothing stored', site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_experiment}') == before, r.said())
    for params in ({'tab': 'nowhere'}, {'tab': 'overview', 'strategy': 'fastest', 'budget': '20-40', 'cellkey': 'x'}):
        r = p.get('results.php', {'experimentid': d['results'], 'lang': 'en', **params})
        checks.that(f'results with {params}', r.status == 200 and not r.broken(), r.broken())


def setup(checks, site, people, d):
    """The preparation by its button, on a site whose programs are there: done, and nothing to do the second time.

    Not among the others: it installs what is missing. run.sh asks for it once the worker's packages are in place.
    """
    a = people['admin']
    for action in ('wizard', 'setupruntime', 'wizard'):
        r = a.act('operations.php', action)
        checks.that(f'{action} says what it did', r.status == 200 and r.said() != '' and not r.broken(), f'{r.status} {r.broken()}')
    r = a.get('index.php', {'tab': 'setup'})
    checks.that('the preparation afterwards', r.status == 200 and not r.broken(), r.broken())
    r = a.act('operations.php', 'selftest')
    checks.that('the worker\'s own test', r.said() != '' and not r.broken(), r.said())


def whole_life(checks, site, people, d):
    """One experiment that can really be played, held in every way there is and brought back each time: a copy of what the
    worker has just played, set up, stopped, resumed as a whole and run by run, continued, begun again, deleted.
    """
    p, m, a = people['operator'], people['manager'], people['admin']
    ours = lambda f: any(n == 'name' for n, v in f['fields'])  # noqa: E731
    played = int(d['PLAYED_EXPERIMENTID'])
    newest = lambda: site.one('SELECT MAX(id) AS n FROM {local_catquizlab_experiment}')  # noqa: E731

    def runs(e):
        return site.rows('SELECT id, status FROM {local_catquizlab_run} WHERE experimentid = ? ORDER BY id', e)

    def sittings(e, *states):
        marks = ', '.join('?' for _ in states)
        return site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_attempt} a JOIN {local_catquizlab_run} r ON r.id = a.runid'
                        f' WHERE r.experimentid = ? AND a.status IN ({marks})', e, *states)

    def first(person, action, what, **params):
        """Seen first, and nothing done; then confirmed."""
        before = [r['status'] for r in runs(e)]
        r = person.get('runs.php', {'action': action, 'sesskey': person.key, 'lang': 'en', **params})
        checks.that(f'{what}: shown first', 'name="confirm"' in r.text and not r.broken(), r.broken() or r.said())
        checks.that(f'{what}: seeing it does nothing', [r['status'] for r in runs(e)] == before)
        if 'dbrefresh=1' in r.text:
            r = person.get('runs.php', {'action': action, 'sesskey': person.key, 'dbrefresh': 1, **params})
            checks.that(f'{what}: the database looked at again', r.status == 200 and not r.broken(), r.broken())
        r = person.act('runs.php', action, confirm=1, lang='en', **params)
        checks.that(f'{what}: answered', r.said() != '' and not r.broken(), r.broken())
        return r

    r = p.act('experiment.php', 'duplicate', id=played)
    e = newest()
    checks.that('the copy', e > played and not r.broken(), r.said())
    page = p.get('experiment.php', {'id': e, 'lang': 'en'})
    r = p.send(page, {'name': 'A whole life'}, 'previewbutton', ours)
    checks.that('previewed as entered, not stored', runs(e) == [] and not r.broken() and site.one(
        'SELECT name FROM {local_catquizlab_experiment} WHERE id = ?', e) != 'A whole life', r.broken())
    r = p.send(page, {'name': 'A whole life'}, 'saveandsweep', ours)
    checks.that('saved with its runs', len(runs(e)) == 2, r.said())
    r = p.act('experiment.php', 'startdrafts', id=e)
    checks.that('its drafts started', all(x['status'] != 0 for x in runs(e)), r.said())
    site.run('tasks.php')
    waiting = sittings(e, 0)
    checks.that('set up: its sittings wait', waiting > 0, str(runs(e)))
    r = p.get('runs.php', {'experimentid': e, 'lang': 'en'})
    checks.that('the page of it', r.status == 200 and not r.broken(), r.broken())

    first(p, 'stopexperiment', 'the stop', experimentid=e)
    checks.that('stopped: none is handed out', sittings(e, 0, 10) == 0, str(runs(e)))
    r = first(p, 'resumeexperiment', 'the resumption', experimentid=e)
    checks.that('resumed: they wait again, each once', sittings(e, 0) == waiting, r.said())
    first(p, 'stopexperiment', 'the second stop', experimentid=e)
    run = runs(e)[0]['id']
    r = first(p, 'resumerun', 'one run resumed', runid=run)
    checks.that('only that run goes on', 0 < sittings(e, 0) < waiting, r.said())
    r = first(p, 'continueexperiment', 'going on with all of it', experimentid=e)
    checks.that('everything waits again', sittings(e, 0) == waiting, r.said())
    r = p.act('operations.php', 'pauserun', runid=run)
    r = first(p, 'continueexperiment', 'going on after a pause', experimentid=e)
    checks.that('nothing is doubled by it', sittings(e, 0) == waiting, r.said())
    first(p, 'stopexperiment', 'the last stop', experimentid=e)
    r = p.get('runs.php', {'action': 'restartstopped', 'experimentid': e, 'sesskey': p.key})
    checks.that('what a new beginning deletes', not r.broken() and 'understood' in r.text, r.broken())
    p.act('runs.php', 'restartstopped', experimentid=e, confirm=1)
    checks.that('not without having said so', sittings(e, 0) == 0)
    r = p.act('runs.php', 'restartstopped', experimentid=e, confirm=1, understood=1)
    site.run('tasks.php')
    checks.that('begun again', sittings(e, 0) == waiting, f'{r.said()} {runs(e)}')
    r = first(p, 'resetrerun', 'a run set up again and played again', runid=run)
    site.run('tasks.php')
    checks.that('it waits', sittings(e, 0) == waiting, r.said())
    r = m.carry('runs.php', 'cleanscales', runid=run, lang='en')
    checks.that('no scales of it left over, or gone', answered(r) and not r.broken(), r.broken())

    # Two people at once, and what comes too late.
    r = p.act('experiment.php', 'createsweepandstart', id=e, lang='en')
    checks.that('no second set of the same runs', r.said() != '' and not r.broken(), r.broken())
    p.act('experiment.php', 'duplicate', id=played)
    copy = newest()
    page = p.get('experiment.php', {'id': copy, 'lang': 'en'})
    r = p.send(page, {'name': ''}, 'previewbutton', ours)
    checks.that('a preview with a mistake says so at once', not r.broken() and 'required' in r.text
                and 'catquizlab-preview' not in r.text, r.said())
    r = p.act('experiment.php', 'createsweepandstart', id=copy, lang='en')
    checks.that('made and started in one', len(runs(copy)) == 2 and all(x['status'] != 0 for x in runs(copy)), r.said())
    for source in (played, e):
        r = p.get('classicref.php', {'experimentid': copy, 'sourceid': source, 'lang': 'en'})
        checks.that(f'{source} as the classic reference of {copy}, cell by cell',
                    'catquizlab-classicref-check' in r.text and not r.broken(), r.broken())
        forms = [f for f in Forms(r.text).forms if ('action', 'assign') in f['fields']]
        r = p.act('classicref.php', 'assign', experimentid=copy, sourceid=source, note='=1+1', lang='en')
        used = site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_classicref} WHERE targetexperimentid = ?', copy)
        checks.that('assigned exactly where the page offers it', (used > 0) == (forms != []), r.said())
        if used:
            break
    # One run of a set started by itself, then the others.
    p.act('experiment.php', 'duplicate', id=played)
    single = newest()
    p.act('experiment.php', 'createsweep', id=single)
    r = p.act('runs.php', 'start', runid=runs(single)[0]['id'], lang='en')
    checks.that('one run started, the other a draft', [x['status'] != 0 for x in runs(single)] == [True, False], r.said())
    r = p.act('runs.php', 'startruns', experimentid=single, lang='en')
    checks.that('and the rest', all(x['status'] != 0 for x in runs(single)), r.said())
    r = p.get('logs.php', {'hours': 1, 'experimentid': 999999, 'lang': 'en'})
    checks.that('a log with nothing in it says where something is', r.status == 200 and not r.broken(), r.broken())
    # Deleted with everything of it, while it is waiting to be played: stopped first, then gone from the engine too.
    r = m.get('experiment.php', {'action': 'delete', 'id': e, 'lang': 'en'})
    checks.that('what is deleted, and that it is stopped first', 'confirmname' in r.text and not r.broken(), r.broken())
    r = m.act('experiment.php', 'delete', id=e, confirmname='A whole life', deep=1)
    for _ in range(3):
        site.run('gone.php')
        site.run('tasks.php')
    checks.that('gone', site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_experiment} WHERE id = ?', e) == 0
                and runs(e) == [], r.said())

    # Maintenance, which works only while all of it is stopped.
    for action in ('killtasks', 'killworkers'):
        r = m.act('operations.php', action, lang='en')
        checks.that(f'{action} is refused while anything may run', r.said() != '' and not r.broken(), r.broken())
    m.act('runs.php', 'globalstop', confirm=1, reason='check')
    site.run('gone.php')
    for action in ('killworkers', 'killtasks', 'killtasks'):
        r = m.act('operations.php', action, lang='en')
        checks.that(f'{action} while all is stopped', r.said() != '' and not r.broken(), r.broken())
    checks.that('the stop\'s own task is no stuck work and stays, a stuck one is gone', site.one(
        "SELECT COUNT(1) AS n FROM {task_adhoc} WHERE classname LIKE '%global_operation'") > 0 and site.one(
        "SELECT COUNT(1) AS n FROM {task_adhoc} WHERE classname LIKE '%orchestrate_run' AND faildelay > 0") == 0)
    m.act('runs.php', 'globalresume', confirm=1, reason='check')
    for params in ({}, {'checked': 1}, {'checked': 1, 'reason': 'seen to'}):
        r = a.act('operations.php', 'releaseguard', lang='en', **params)
        checks.that(f'the load guard with {params}', r.said() != '' and not r.broken(), r.broken())


# Asked for by name once their time has come: run.sh, part "runs".
EXTRA = [setup, results_pages, whole_life]
