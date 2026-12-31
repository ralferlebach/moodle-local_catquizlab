"""A browser without a screen, the site's own answers, and a count of what held: for http_checks.py (#205)."""

import html
import html.parser
import http.cookiejar
import json
import random
import re
import subprocess
import urllib.error
import urllib.parse
import urllib.request
import uuid

BASE = '/local/catquizlab/'


class Checks:
    """Counts what held and says what did not."""

    def __init__(self):
        self.good = 0
        self.bad = []

    def that(self, what, holds, detail=''):
        if holds:
            self.good += 1
        else:
            self.bad.append(what)
            print(f'FAIL {what}' + (f': {detail}' if detail else ''), flush=True)
        return bool(holds)


class Ask:
    """The site's own answers: rows, and whether anything changed."""

    def __init__(self, php, config):
        here = __file__.rsplit('/', 1)[0]
        self.process = subprocess.Popen([php, here + '/ask.php', '--config=' + config], stdin=subprocess.PIPE,
                                        stdout=subprocess.PIPE, text=True)

    def _ask(self, question):
        self.process.stdin.write(json.dumps(question) + '\n')
        self.process.stdin.flush()
        while True:
            line = self.process.stdout.readline()
            if line == '':
                raise RuntimeError('ask.php ended')
            if line.startswith('{"ok"') or line.startswith('{"error"'):
                break
            print('ask.php: ' + line.rstrip())
        answer = json.loads(line)
        if 'error' in answer:
            raise RuntimeError(answer['error'])
        return answer['ok']

    def rows(self, sql, *params):
        whole = lambda v: int(v) if isinstance(v, str) and re.fullmatch(r'-?(0|[1-9][0-9]{0,17})', v) else v  # noqa: E731
        return [{k: whole(v) for k, v in row.items()} for row in self._ask({'sql': sql, 'params': list(params)})]

    def one(self, sql, *params):
        rows = self.rows(sql, *params)
        return list(rows[0].values())[0] if rows else None

    def state(self):
        return self._ask({'state': True})

    def run(self, name):
        return self._ask({'run': name})


class Forms(html.parser.HTMLParser):
    """The forms of a page, with what a browser would send."""

    def __init__(self, text):
        super().__init__(convert_charrefs=True)
        self.forms = []
        self.form = None
        self.select = None
        self.area = None
        self.feed(text)

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == 'form':
            self.form = {'action': a.get('action', ''), 'method': a.get('method', 'get').lower(), 'fields': [], 'buttons': [],
                         'id': a.get('id', ''), 'multipart': 'multipart' in (a.get('enctype') or '')}
            self.forms.append(self.form)
        if self.form is None:
            return
        name = a.get('name')
        if tag == 'input' and name and 'disabled' not in a:
            kind = a.get('type', 'text').lower()
            if kind in ('submit', 'image', 'button'):
                self.form['buttons'].append((name, a.get('value', '')))
            elif kind in ('checkbox', 'radio'):
                if 'checked' in a:
                    self.form['fields'].append((name, a.get('value', 'on')))
            elif kind != 'file':
                self.form['fields'].append((name, a.get('value', '')))
        elif tag == 'button' and name:
            self.form['buttons'].append((name, a.get('value', '')))
        elif tag == 'select' and name:
            self.select = {'name': name, 'multiple': 'multiple' in a, 'options': [], 'chosen': []}
        elif tag == 'option' and self.select is not None:
            value = a.get('value', '')
            self.select['options'].append(value)
            if 'selected' in a:
                self.select['chosen'].append(value)
        elif tag == 'textarea' and name:
            self.area = [name, '']

    def handle_data(self, data):
        if self.area is not None:
            self.area[1] += data

    def handle_endtag(self, tag):
        if tag == 'textarea' and self.area is not None and self.form is not None:
            self.form['fields'].append((self.area[0], self.area[1].removeprefix('\n')))
            self.area = None
        elif tag == 'select' and self.select is not None and self.form is not None:
            chosen = self.select['chosen'] or ([] if self.select['multiple'] else self.select['options'][:1])
            self.form['fields'] += [(self.select['name'], v) for v in chosen]
            self.select = None
        elif tag == 'form':
            self.form = None


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class Answer:
    def __init__(self, status, body, url, headers):
        self.status = status
        self.raw = body
        self.text = body.decode('utf-8', 'replace')
        self.url = url
        self.headers = headers

    def said(self):
        """What the page says to the person: messages and errors, as text."""
        found = re.findall(r'<(?:div|p|span)[^>]*class="[^"]*(?:alert|errormessage|errorbox|invalid-feedback|notifyproblem)[^"]*"'
                           r'[^>]*>(.*?)</(?:div|p|span)>', self.text, re.S)
        return re.sub(r'\s+', ' ', html.unescape(' | '.join(re.sub('<[^>]+>', ' ', f) for f in found))).strip()

    def broken(self):
        """What must be on no page, whoever asks."""
        for pattern in (r'<b>(?:Notice|Warning|Deprecated|Fatal error)</b>', r'debuggingmessage', r'\[\[[a-z:_]+\]\]',
                        r'Exception - ', r'Error reading from database', r'Error writing to database',
                        r'Undefined (?:variable|property|array key)', r'<div class="phpdebugmessage'):
            match = re.search(pattern, self.text)
            if match:
                return re.sub(r'\s+', ' ', re.sub('<[^>]+>', ' ', self.text[max(0, match.start() - 60):match.start() + 400]))[:300]
        return ''


class Person:
    """A browser: cookies, session key, language."""

    def __init__(self, url, name=None, password=None):
        self.base = url
        self.key = ''
        jar = urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())
        self.follow = urllib.request.build_opener(urllib.request.ProxyHandler({}), jar)
        self.stay = urllib.request.build_opener(urllib.request.ProxyHandler({}), jar, NoRedirect())
        self.follow.addheaders = self.stay.addheaders = [('User-Agent', 'catquizlab-checks')]
        if name:
            token = re.search(r'name="logintoken" value="([^"]+)"', self.get('/login/index.php').text).group(1)
            self.post('/login/index.php', {'username': name, 'password': password, 'logintoken': token})
            found = re.search(r'"sesskey":"([^"]+)"', self.get('/user/edit.php').text)
            if not found:
                raise RuntimeError('not signed in: ' + name)
            self.key = found.group(1)

    def _open(self, opener, url, data, headers):
        if not url.startswith('http'):
            url = self.base + (url if url.startswith('/') else BASE + url)
        try:
            with opener.open(urllib.request.Request(url, data, headers), timeout=300) as r:
                return Answer(r.status, r.read(), r.geturl(), r.headers)
        except urllib.error.HTTPError as e:
            return Answer(e.code, e.read(), e.geturl(), e.headers)

    def get(self, url, params=None, follow=True):
        if params:
            url += ('&' if '?' in url else '?') + urllib.parse.urlencode(params, doseq=True)
        return self._open(self.follow if follow else self.stay, url, None, {})

    def post(self, url, fields, follow=True, multipart=False):
        if not multipart:
            return self._open(self.follow if follow else self.stay, url, urllib.parse.urlencode(fields, doseq=True).encode(), {})
        boundary = uuid.uuid4().hex
        parts = b''
        for name, value in (fields.items() if isinstance(fields, dict) else fields):
            parts += f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"'.encode()
            if isinstance(value, tuple):
                parts += f'; filename="{value[0]}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode() + value[1]
            else:
                parts += b'\r\n\r\n' + str(value).encode()
            parts += b'\r\n'
        return self._open(self.follow if follow else self.stay, url, parts + f'--{boundary}--\r\n'.encode(),
                          {'Content-Type': 'multipart/form-data; boundary=' + boundary})

    def act(self, page, action, follow=True, **params):
        return self.post(page, {'action': action, 'sesskey': self.key, **params}, follow)

    def carry(self, page, action, **params):
        """A repair as a person does it: asked for, shown on the diagnosis, and confirmed there with what was shown."""
        r = self.act(page, action, **params)
        asked = lambda f: ('action', action) in f['fields'] and ('confirm', '1') in f['fields']  # noqa: E731
        if '/diagnosis.php' in r.url and any(asked(f) for f in Forms(r.text).forms):
            r = self.send(r, which=asked)
        return r

    def upload(self, repository, name, content):
        """Put a file into a new draft area as the file picker does. Returns the draft's number, which the form then sends."""
        draft = random.randrange(10 ** 8, 10 ** 9)
        r = self.post('/repository/repository_ajax.php?action=upload', {
            'repo_upload_file': (name, content), 'repo_id': repository, 'itemid': draft, 'sesskey': self.key, 'title': name,
            'author': 'x', 'license': 'unknown', 'savepath': '/', 'env': 'filepicker', 'client_id': 'x', 'ctx_id': 1,
            'maxbytes': -1, 'areamaxbytes': -1}, multipart=True)
        if '"error"' in r.text or name.rsplit('.', 1)[0] not in r.text:
            raise RuntimeError('upload of ' + name + ': ' + r.text[:300])
        return draft

    def send(self, answer, changes=None, button=None, which=None, drop=()):
        """Fill in a form of a page and send it, as the browser would."""
        forms = [f for f in Forms(answer.text).forms if which is None or which(f)]
        if not forms:
            raise RuntimeError('no such form on ' + answer.url)
        form = forms[0]
        changes = dict(changes or {})
        fields = [(n, v) for n, v in form['fields'] if n not in changes and n not in drop]
        for name, value in changes.items():
            fields += [(name, v) for v in value] if isinstance(value, list) else [(name, value)]
        if button is not None:
            fields.append(next(((n, v) for n, v in form['buttons'] if n == button), (button, '1')))
        url = urllib.parse.urljoin(answer.url, form['action'] or answer.url)
        if form['method'] == 'get':
            return self.get(url.split('?')[0], fields)
        return self.post(url, fields)
