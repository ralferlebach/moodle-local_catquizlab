#!/usr/bin/env python3
"""The operators' commands, run on a measured site (#205 AK01/AK02).

    cli_checks.py --plugin=DIR --config=…/config.php --data=data.env --php=php --work=DIR

Each command with what it needs, without it, and with something that is not there: its exit code, what it prints, and
whether the site is the same afterwards. A command that says it only reads changes nothing; one with a dry run changes
nothing without its switch; one that acts leaves what it promises. A failed check is a line "FAIL …" and exit code 1.
"""

import argparse
import json
import os
import re
import subprocess
import sys
import time

from http_client import Ask, Checks
from http_parts import ids


class Commands:
    def __init__(self, php, plugin, checks, site):
        self.php, self.plugin, self.checks, self.site = php, plugin, checks, site

    def run(self, name, *args, exits=(0,), says='', reads=False, is_json=False, stdin=None):
        what = ' '.join([name, *args])
        before = self.site.state() if reads else None
        done = subprocess.run([self.php, f'{self.plugin}/cli/{name}.php', *args], capture_output=True, text=True, timeout=600,
                              input=stdin)
        out = done.stdout + done.stderr
        self.checks.that(f'{what}: exit {done.returncode}', done.returncode in exits, out[-300:])
        self.checks.that(f'{what}: no fault', not re.search(r'PHP (Warning|Notice|Fatal|Deprecated)|Exception|Stack trace', out)
                         or done.returncode != 0, out[-400:])
        if says:
            self.checks.that(f'{what} says {says}', re.search(says, out, re.I) is not None, out[-300:])
        if reads:
            after = self.site.state()
            changed = [t for t in set(after) | set(before) if after.get(t) != before.get(t)]
            self.checks.that(f'{what} only reads', changed == [], ', '.join(changed))
        if is_json:
            try:
                return json.loads(done.stdout)
            except ValueError as e:
                self.checks.that(f'{what} prints JSON', False, f'{e}: {done.stdout[:200]}')
                return {}
        return out



def real_runs(c, checks, site, experiment, work, hour):
    """The reports on sittings the worker played in the engine, two of them with an answer lost on the way."""
    runs = [row['id'] for row in site.rows('SELECT id FROM {local_catquizlab_run} WHERE experimentid = ? ORDER BY id', experiment)]
    sittings = site.rows('SELECT a.id, a.runid, a.engineattemptid, a.status FROM {local_catquizlab_attempt} a'
                         ' JOIN {local_catquizlab_run} r ON r.id = a.runid WHERE r.experimentid = ? ORDER BY a.id', experiment)
    checks.that('there are played sittings', len(sittings) == 4 and all(s['engineattemptid'] > 0 for s in sittings), str(sittings))
    report = c.run('request_report', '--from=' + hour, '--json', '--raw=' + work + '/requests.csv', '--peak-seconds=5', is_json=True)
    with open(work + '/requests.csv', encoding='utf-8') as handle:
        lines = sum(1 for line in handle) - 1
    checks.that('every request is counted and listed', report['requests'] == lines > 100, f"{report['requests']} and {lines}")
    checks.that('the answers lost in the browser are no error of the server', report['fatals'] == 0 and report['injected'] == 0,
                str({k: report[k] for k in ('fatals', 'injected', 'http5xx')}))
    c.run('request_report', '--from=' + hour, says='attempt.php', reads=True)
    c.run('request_report', '--from=' + hour, '--max-peak-mb=1', exits=(1,))
    c.run('request_report', '--from=' + hour, '--max-5xx=100000', '--max-fatals=100000', '--max-peak-mb=100000')
    traced = c.run('trace_report', '--from=' + hour, '--json', '--spans-ndjson=' + work + '/spans.ndjson', exits=(0, 1), is_json=True)
    checks.that('the engine\'s traces are found', traced.get('traces', 0) > 0, str(traced)[:200])
    if traced.get('traces', 0) > 0:
        with open(work + '/spans.ndjson', encoding='utf-8') as handle:
            checks.that('and written one by one', all(isinstance(json.loads(line), dict) for line in handle))
    c.run('trace_report', '--from=' + hour, exits=(0, 1), reads=True)
    c.run('trace_report', '--querylog=on', says='set')
    c.run('trace_report', '--querylog=off', says='not set')
    c.run('engine_trace_report', '--runid=' + str(runs[0]), exits=(0, 1), reads=True)
    c.run('engine_trace_report', '--runid=' + str(runs[0]), '--json', exits=(0, 1))
    for level in ([], ['--levels=run,attempt,subscale,item,step'], ['--jsonlimitmb=0']):
        said = c.run('provenance_snapshot', '--experimentid=' + str(experiment), '--json', *level, is_json=True)
        checks.that('table, CSV and JSON have the same rows', said.get('problems', []) == [], str(said.get('problems')))
    for run in runs:
        c.run('verify', '--runid=' + str(run), reads=True)
        for name in ('question_progress', 'time_limits', 'resume_integrity', 'reconcile_hosts', 'param_cleanup', 'se_audit', 'recover_traces'):
            c.run(name, '--runid=' + str(run), reads=True)
            c.run(name, '--runid=' + str(run), '--json', is_json=True)
    # The standard error is not compared: the engine's parameters of this sitting were cleaned up after it was first
    # collected, and it is read from them; a sitting that was never collected still has them.
    # A sitting whose end was never collected: assessed, refused without a reason or with another attempt, collected once.
    one = sittings[0]
    fields = 'status, engineattemptid, tracejson'
    figures = lambda row: {k: v for k, v in json.loads(row['tracejson'] or '{}').items() if k in ('finaltheta', 'nitems', 'steps')}  # noqa: E731,E501
    table = '{local_catquizlab_attempt}'
    before = site.rows(f'SELECT {fields} FROM {table} WHERE id = ?', one['id'])[0]
    site.run('lost.php ' + str(one['id']))
    pair = f"{one['id']}:{one['engineattemptid']}"
    c.run('reconcile_hosts', '--runid=' + str(one['runid']), says='To apply', reads=True)
    c.run('reconcile_hosts', '--runid=' + str(one['runid']), '--apply', '--sittings=' + pair, exits=(1,), says='note')
    c.run('reconcile_hosts', '--runid=' + str(one['runid']), '--apply', '--note=x', '--sittings=7', exits=(1,), says='sitting:engineattempt')
    c.run('reconcile_hosts', '--runid=' + str(one['runid']), '--apply', '--note=checked', '--json',
          f"--sittings={one['id']}:{one['engineattemptid'] + 1}", exits=(0, 1))
    checks.that('another attempt than the assessed one is not taken', site.one(f'SELECT status FROM {table} WHERE id = ?', one['id']) == 40)
    c.run('reconcile_hosts', '--runid=' + str(one['runid']), '--apply', '--note=checked', '--sittings=' + pair, exits=(0, 1))
    after = site.rows(f'SELECT {fields} FROM {table} WHERE id = ?', one['id'])[0]
    checks.that('collected from the engine: the same steps and figures as before', after['status'] in (20, 30)
                and figures(after) == figures(before) != {}, str(figures(after))[:200] + ' / ' + str(figures(before))[:200])
    # What a recovery of a played sitting would do, said and not done.
    for decision in ('collect', 'restart'):
        said = c.run('sitting_recovery', '--attemptid=' + str(one['id']), '--decision=' + decision, exits=(0, 1), reads=True)
        checks.that(f'the engine\'s attempt is named before the decision {decision}', str(one['engineattemptid']) in said, said[-300:])
    # Parameters of a finished sitting that were left behind.
    site.run('params.php ' + str(one['id']))
    c.run('param_cleanup', '--runid=' + str(one['runid']), says='parameter rows', reads=True)
    c.run('param_cleanup', '--runid=' + str(one['runid']), '--apply', '--sittings=' + str(one['id']), '--note=checked', says='sitting')
    c.run('param_cleanup', '--runid=' + str(one['runid']), '--json', is_json=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    for name in ('plugin', 'config', 'data', 'work'):
        parser.add_argument('--' + name, required=True)
    parser.add_argument('--php', default='php')
    args = parser.parse_args()
    os.makedirs(args.work, exist_ok=True)
    checks = Checks()
    site = Ask(args.php, args.config)
    with open(args.data, encoding='utf-8') as handle:
        d = ids(site, dict(line.strip().partition('=')[::2] for line in handle))
    c = Commands(args.php, args.plugin, checks, site)
    run, run2, sitting = str(d['provisionedrun']), str(d['finishedrun']), str(d['sitting'])
    experiment, played = str(d['provisioned']), str(d['results'])
    nothing = '99999999'
    withitems = str(site.one('SELECT MAX(runid) AS n FROM {local_catquizlab_item}') or run)
    hour = str(int(time.time()) - 86400)

    # Every one of them explains itself, and refuses an option it does not know or says what it needs.
    for name in sorted(n[:-4] for n in os.listdir(args.plugin + '/cli') if n.endswith('.php')):
        source = open(f'{args.plugin}/cli/{name}.php', encoding='utf-8').read()
        if f'/cli/{name}.php export-ignore' in open(f'{args.plugin}/.gitattributes', encoding='utf-8').read():
            continue
        if "'help'" in source:
            c.run(name, '--help', says='--|usage|php ', reads=True)

    # What only reads.
    c.run('diagnose', exits=(0,), reads=True)
    c.run('diagnose', '--experimentid=' + experiment, reads=True)
    c.run('diagnose', '--experimentid=' + str(d['rows']), '--json', is_json=True)
    c.run('acceptance_inventory', exits=(0, 3), reads=True)
    checks.that('the inventory as JSON', 'summary' in c.run('acceptance_inventory', '--json', exits=(0, 3), is_json=True))
    c.run('acceptance_inventory', '--csv', exits=(0, 3), says=',')
    c.run('capacity_report', reads=True)
    checks.that('the capacity as JSON', c.run('capacity_report', '--json', '--hours=48', is_json=True) != {})
    c.run('cdp_timeline', '--from=' + hour, reads=True)
    c.run('cdp_timeline', '--from=' + hour, '--json', is_json=True)
    c.run('cdp_timeline', '--from=' + hour, '--expect=request_not_received:2', exits=(1,))
    c.run('cdp_timeline', exits=(1, 2))
    snapshot = c.run('db_health', '--snapshot')
    path = args.work + '/before.json'
    with open(path, 'w', encoding='utf-8') as handle:
        handle.write(snapshot)
    c.run('db_health', '--before=' + path, '--from=' + hour, '--until=' + str(int(time.time())), is_json=True)
    c.run('db_health', exits=(2,))
    for option in (['--orphans'], ['--runid=' + run], ['--runs'], ['--runid=' + nothing]):
        c.run('engine_inventory', *option, exits=(0, 1), reads=True)
        c.run('engine_inventory', *option, '--json', exits=(0, 1))
    c.run('engine_inventory')
    c.run('engine_trace_report', exits=(1,), says='required')
    c.run('engine_trace_report', '--runid=' + run, exits=(0, 1), reads=True)
    c.run('engine_trace_report', '--runid=' + run, '--json', exits=(0, 1))
    c.run('provenance_snapshot', exits=(2,))
    c.run('provenance_snapshot', '--experimentid=' + played, exits=(0, 1), reads=True)
    c.run('provenance_snapshot', '--experimentid=' + played, '--json', '--validityrule=engine', exits=(0, 1))
    c.run('provenance_snapshot', '--experimentid=' + played, '--levels=nothing', exits=(1,), says='unknown level')
    for name in ('question_progress', 'time_limits', 'resume_integrity', 'recover_traces', 'reconcile_hosts', 'param_cleanup',
                 'se_audit'):
        for which in (run, run2):
            c.run(name, '--runid=' + which, reads=True)
            c.run(name, '--runid=' + which, '--json', is_json=True)
        c.run(name, '--runid=' + nothing, exits=(0, 1, 2))
        c.run(name, exits=(0, 1, 2))
    c.run('se_audit', '--experimentid=' + played, reads=True)
    c.run('recover_traces', '--attemptid=' + sitting, reads=True)
    c.run('request_report', exits=(1,), says='required')
    c.run('request_report', '--from=' + hour, reads=True)
    c.run('request_report', '--from=' + hour, '--json', '--raw=' + args.work + '/raw.csv', is_json=True)
    c.run('request_report', '--from=' + hour, '--max-5xx=0', '--max-fatals=0', '--max-peak-mb=1', exits=(0, 1))
    c.run('trace_report', '--from=' + hour, exits=(0, 1), reads=True)
    c.run('trace_report', '--from=' + hour, '--json', '--spans-ndjson=' + args.work + '/spans.ndjson', exits=(0, 1))
    c.run('trace_report', exits=(1, 2))
    c.run('verify', '--runid=' + run, exits=(0, 1), reads=True)
    c.run('verify', '--experimentid=' + experiment, exits=(0, 1))
    c.run('verify', '--runid=' + nothing, exits=(0, 1))
    c.run('verify', '--nonsense', exits=(1,))
    c.run('progress_provenance', exits=(0, 1), reads=True)
    c.run('progress_provenance', '--runs=' + run2, '--json', exits=(0, 1), is_json=True)
    c.run('worker_legacy', '--list', reads=True)
    c.run('worker_legacy', '--list', '--json', is_json=True)
    c.run('sitting_recovery', '--attemptid=' + sitting, reads=True)
    c.run('sitting_recovery', '--attemptid=' + sitting, '--json', is_json=True)
    c.run('sitting_recovery', '--attemptid=' + nothing, exits=(1,), says='not found')
    c.run('deletion_report', '--experimentid=' + experiment, reads=True)
    c.run('deletion_report', '--experimentid=' + experiment, '--expect-deleted', exits=(3,))

    # A pool: the questions and their true parameters, as many of each as the run has.
    out = args.work + '/pool'
    os.makedirs(out, exist_ok=True)
    c.run('export_pool', '--runid=' + withitems, '--dir=' + out, reads=True)
    files = sorted(os.listdir(out))
    items = site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_item} WHERE runid = ?', int(withitems))
    xml = [f for f in files if f.endswith('.xml')]
    if checks.that('the pool as Moodle XML and CSV', len(xml) >= 1 and any(f.endswith('.csv') for f in files), str(files)):
        text = open(f'{out}/{xml[0]}', encoding='utf-8').read()
        checks.that('every question of it', len(re.findall(r'<question type="(?!category)', text)) == items, str(items))
    c.run('export_pool', '--runid=' + run2, '--dir=' + out, exits=(1,), says='no items')
    c.run('export_pool', exits=(0, 1))

    # A dry run writes nothing; with its switch and a reason the decision is on record, and only the decision.
    c.run('accept_engine_policy', '--runid=' + run, reads=True)
    c.run('accept_engine_policy', '--runid=' + nothing, exits=(1,), says='does not exist')
    c.run('accept_engine_policy', '--runid=' + run, '--apply', exits=(1,), says='note')
    c.run('accept_engine_policy', '--runid=' + run, '--apply', '--note=checked')
    c.run('param_cleanup', '--apply', '--sittings=' + sitting, exits=(1,), says='note')
    c.run('param_cleanup', '--apply', '--sittings=' + sitting, '--note=checked', exits=(0, 1))
    c.run('reconcile_hosts', '--runid=' + run, '--apply', exits=(1,), says='needs')
    c.run('reconcile_hosts', '--runid=' + run, '--apply', '--note=x', '--sittings=1', exits=(1,), says='sitting:engineattempt')
    c.run('reconcile_hosts', '--runid=' + run, '--apply', '--note=x', '--sittings=' + nothing + ':1', exits=(0, 1))
    c.run('recover_traces', '--attemptid=' + sitting, '--reopen', exits=(0, 1))
    c.run('resume_integrity', '--runid=' + run, '--mark')
    for decision in ('collect', 'restart', 'nothing'):
        c.run('sitting_recovery', '--attemptid=' + sitting, '--decision=' + decision, '--note=checked', '--execute', exits=(0, 1))
    trace = site.one('SELECT tracejson FROM {local_catquizlab_attempt} WHERE id = ?', d['sitting'])
    for option in ('record', 'exclude', 'include', 'rederive', 'revert'):
        c.run('progress_provenance', f'--{option}={sitting}', '--note=checked', exits=(0, 1))
        checks.that(f'after --{option} the trace is the same', site.one(
            'SELECT tracejson FROM {local_catquizlab_attempt} WHERE id = ?', d['sitting']) == trace or option == 'rederive')
    site.run('legacy.php')
    listed = c.run('worker_legacy', '--list', '--json', is_json=True)['rows']
    checks.that('both workers without a process number are listed', {r['workerid']: r['state'] for r in listed} == {
        'checklost': 'lost', 'checkalive': 'draining'}, str(listed))
    c.run('worker_legacy', '--list', says='checklost', reads=True)
    named = {r['workerid']: '--generation=' + r['generation'] for r in listed}
    c.run('worker_legacy', '--drain=checkalive', named.get('checkalive', ''))
    c.run('worker_legacy', '--confirm-ended=checkalive', named.get('checkalive', ''), '--note=checked', '--yes', exits=(1,),
          says='heartbeat')
    c.run('worker_legacy', '--confirm-ended=checklost', named.get('checklost', ''), '--note=checked', stdin='no\n', exits=(1,),
          says='Nothing changed')
    c.run('worker_legacy', '--confirm-ended=checklost', named.get('checklost', ''), '--note=checked', stdin='yes\n', says='slot is free')
    c.run('worker_legacy', '--drain=' + 'nobody', exits=(1,), says='generation')
    c.run('worker_legacy', '--drain=nobody', '--generation=x', '--yes', exits=(1,))
    c.run('worker_legacy', '--confirm-ended=nobody', '--generation=x', exits=(1,), says='note')
    c.run('worker_legacy', '--confirm-ended=nobody', '--generation=x', '--note=checked', '--yes', exits=(1,))

    # A sweep: shown, refused when it is none, stored.
    good, bad = args.work + '/sweep.json', args.work + '/bad.json'
    with open(good, 'w', encoding='utf-8') as handle:
        base = json.loads(site.one('SELECT configjson FROM {local_catquizlab_experiment} WHERE id = ?', d['planned']))
        base.pop('sweep', None)
        json.dump({'base': base, 'factors': {'strategy': ['fastest', 'classic']}, 'replications': 1, 'seed': 7}, handle)
    with open(bad, 'w', encoding='utf-8') as handle:
        handle.write('{')
    before = site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_experiment}')
    c.run('sweep', '--list')
    c.run('sweep', exits=(1,), says='--spec')
    c.run('sweep', '--spec=' + bad, exits=(1,), says='not valid JSON')
    c.run('sweep', '--spec=/nowhere', exits=(1,), says='cannot read')
    c.run('sweep', '--spec=' + good, '--name=By command', '--dry-run', reads=True)
    c.run('sweep', '--spec=' + good, '--name=By command')
    checks.that('a sweep is stored', site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_experiment}') == before + 1)
    c.run('sweep', '--nonsense', exits=(1,))
    new = site.one('SELECT MAX(id) AS n FROM {local_catquizlab_experiment}')
    draft = site.one('SELECT MIN(id) AS n FROM {local_catquizlab_run} WHERE experimentid = ?', new)
    c.run('orchestrate', '--runid=' + str(draft or nothing), exits=(0, 1))
    c.run('orchestrate', '--experimentid=' + nothing, exits=(0, 1))
    c.run('orchestrate', '--runid=' + nothing, exits=(0, 1))

    # What was really played (run.sh, part "runs"): the reports have something to report, and say the same as the tables.
    if 'PLAYED_EXPERIMENTID' in d:
        real_runs(c, checks, site, int(d['PLAYED_EXPERIMENTID']), args.work, hour)

    # What was planned is set up; what cannot be says at which stage and why, and the exit code says it too.
    c.run('orchestrate', '--experimentid=' + str(new), exits=(0, 1), says='Run ')
    states = site.rows('SELECT id, status FROM {local_catquizlab_run} WHERE experimentid = ?', new)
    checks.that('no run is left half-way', all(row['status'] != 5 for row in states), str(states))

    # The central installation: switched off as installed (#203), then a node without one, a hub that has nothing.
    c.run('hub_transfer', exits=(2,))
    for asked in ('--submit=', '--fetch='):
        c.run('hub_transfer', asked + run2, exits=(1,), says='switched off|ausgeschaltet', reads=True)
    offer = [args.php, os.path.dirname(args.config) + '/admin/cli/cfg.php', '--component=local_catquizlab', '--name=hub_offered']
    subprocess.run([*offer, '--set=1'], check=True)
    c.run('hub_transfer', '--submit=' + run2, exits=(1,), says='address|adresse')
    c.run('hub_transfer', '--fetch=' + run2, exits=(1,))
    c.run('hub_transfer', '--list', says='0 received', reads=True)
    c.run('hub_transfer', '--remove=' + nothing, exits=(1,), says='no such')
    subprocess.run([*offer, '--set=0'], check=True)

    # Stopped only when it is said twice; deleted whole, and the record of it outlives it.
    c.run('stop_experiment', exits=(2,))
    c.run('stop_experiment', '--experimentid=' + nothing, exits=(1,))
    c.run('stop_experiment', '--experimentid=' + experiment, reads=True)
    c.run('stop_experiment', '--experimentid=' + experiment, '--yes')
    checks.that('stopped: nothing of it waits', site.one(
        'SELECT COUNT(1) AS n FROM {local_catquizlab_attempt} a JOIN {local_catquizlab_run} r ON r.id = a.runid'
        ' WHERE r.experimentid = ? AND a.status IN (0, 10)', d['provisioned']) == 0)
    others = site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_run} WHERE experimentid <> ?', d['provisioned'])
    c.run('delete_experiment', '--id=' + nothing, exits=(1,), says='no experiment')
    c.run('delete_experiment', '--id=' + experiment)
    checks.that('deleted', site.one('SELECT COUNT(1) AS n FROM {local_catquizlab_experiment} WHERE id = ?', d['provisioned']) == 0)
    checks.that('only this one', site.one(
        'SELECT COUNT(1) AS n FROM {local_catquizlab_run} WHERE experimentid <> ?', d['provisioned']) == others)
    c.run('deletion_report', '--experimentid=' + experiment, '--expect-deleted')
    c.run('deletion_report', '--experimentid=' + experiment, '--json', is_json=True)

    print(f'CLI: {checks.good} checks hold, {len(checks.bad)} do not')
    return 1 if checks.bad else 0


if __name__ == '__main__':
    sys.exit(main())
