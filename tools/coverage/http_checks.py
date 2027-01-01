#!/usr/bin/env python3
"""The plugin's pages asked over HTTP, by people of different rights, and what the site was afterwards (#205 AK01/AK02).

    http_checks.py --url=http://127.0.0.1:PORT --config=…/config.php --people=people.json --data=data.env --php=php

Four questions, on a site of its own that tools/coverage/run.sh made:

1. Refused is refused before anything happens: every action of every page, by somebody without the right, without the
   session key, and as a link (GET) — the answer says so and no row of the site is another one.
2. Every page and tab answers whoever may see it: status 200, no notice, no missing text, in both languages.
3. An action does what it says: the rows that have to change do, for one that is not there it says that.
4. Forms: what is wrong is refused with a word at the field and stored nowhere; what is right is stored as entered.

A failed check is a line "FAIL …" and exit code 1.
"""

import argparse
import json
import sys
import traceback

from http_client import Ask, Checks, Person
from http_parts import EXTRA, PARTS


def read_data(path):
    out = {}
    with open(path, encoding='utf-8') as handle:
        for line in handle:
            name, _, value = line.strip().partition('=')
            out[name] = value
    return out


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    for name in ('url', 'config', 'people', 'data'):
        parser.add_argument('--' + name, required=True)
    parser.add_argument('--php', default='php')
    parser.add_argument('--only', default='')
    args = parser.parse_args()
    with open(args.people, encoding='utf-8') as handle:
        accounts = json.load(handle)
    checks = Checks()
    site = Ask(args.php, args.config)
    people = {'guest': Person(args.url)}
    for name, account in accounts.items():
        people[name] = Person(args.url, account['name'], account['password'])
    chosen = args.only.split(',') if args.only else [part.__name__ for part in PARTS]
    for part in PARTS + EXTRA:
        if part.__name__ not in chosen:
            continue
        before = (checks.good, len(checks.bad))
        try:
            part(checks, site, people, {**read_data(args.data), 'config': args.config})
        except Exception as e:  # noqa: BLE001  (a part that breaks off is a failure like any other, and the next one runs)
            traceback.print_exc()
            checks.that(part.__name__ + ' ran to its end', False, repr(e))
        print(f'{part.__name__}: {checks.good - before[0]} hold, {len(checks.bad) - before[1]} do not', flush=True)
    print(f'HTTP: {checks.good} checks hold, {len(checks.bad)} do not')
    return 1 if checks.bad else 0


if __name__ == '__main__':
    sys.exit(main())
