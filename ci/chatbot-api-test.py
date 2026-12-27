#!/usr/bin/env python3
"""Runs chatbot/api/chat.php against a disposable database and a local stand-in for Gemini.

Requires TEST_MYSQL_HOST/PORT or TEST_MYSQL_SOCKET; NEVER uses production config, and never contacts Google.
"""
import concurrent.futures, http.server, json, os, shutil, socket, subprocess, tempfile, threading, time, urllib.error, urllib.request, uuid
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SOCK = os.environ.get('TEST_MYSQL_SOCKET', '')
HOST = os.environ.get('TEST_MYSQL_HOST', '127.0.0.1')
PORT = int(os.environ.get('TEST_MYSQL_PORT', '3306'))
USER = os.environ.get('TEST_MYSQL_USER', 'root')
PASSWORD = os.environ.get('TEST_MYSQL_PASSWORD', '')
DB = 'ethioware_chat_test_' + uuid.uuid4().hex[:12]
CLIENT = ['mariadb' if shutil.which('mariadb') else 'mysql', '--batch', '--skip-column-names', '-u', USER]
CLIENT += ['--socket', SOCK] if SOCK else ['-h', HOST, '-P', str(PORT)]


def sql(query):
    return subprocess.check_output(CLIENT, input=query.encode(), env={**os.environ, 'MYSQL_PWD': PASSWORD}, stderr=subprocess.PIPE).decode().strip()


def q(query):
    return sql(f'USE {DB}; {query}')


def free_port():
    with socket.socket() as s:
        s.bind(('127.0.0.1', 0))
        return s.getsockname()[1]


passed = 0


def check(label, ok, detail=''):
    global passed
    assert ok, f'{label}: {detail}'
    passed += 1


class Gemini(http.server.BaseHTTPRequestHandler):
    """Replies with whatever the test put in `answer`; remembers every request it was sent."""
    answer = {}
    status = 200
    delay = 0
    seen = []

    def do_POST(self):
        body = self.rfile.read(int(self.headers['Content-Length'])).decode()
        Gemini.seen.append((self.path, json.loads(body)))
        time.sleep(Gemini.delay)
        out = json.dumps({'candidates': [{'finishReason': 'STOP', 'content': {'parts': [{'text': json.dumps(Gemini.answer)}]}}]}).encode()
        self.send_response(Gemini.status)
        self.end_headers()
        self.wfile.write(out)

    def log_message(self, *args):
        pass


def start_php(site, extra=''):
    """A PHP server for one configuration. Several workers, so parallel requests really overlap."""
    port = free_port()
    (site / 'chatbot/config.php').write_text('<?php ' + extra)
    env = {**os.environ, 'PUBLIC_ALLOWED_ORIGINS': f'http://127.0.0.1:{port}', 'PHP_CLI_SERVER_WORKERS': '4'}
    server = subprocess.Popen(['php', '-d', f'sendmail_path={site}/sendmail.sh', '-S', f'127.0.0.1:{port}', '-t', str(site)],
                              stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, env=env, start_new_session=True)
    for _ in range(100):
        try:
            socket.create_connection(('127.0.0.1', port), timeout=.1).close()
            break
        except OSError:
            time.sleep(.05)
    return server, f'http://127.0.0.1:{port}'


def stop(server):
    os.killpg(server.pid, 15)
    server.wait()


def call(base, data=None, origin=None):
    req = urllib.request.Request(base + '/chatbot/api/chat.php', data=None if data is None else (data if isinstance(data, bytes) else json.dumps(data).encode()),
                                 headers={'Content-Type': 'application/json', **({} if data is None else {'Origin': origin or base})})
    try:
        r = urllib.request.urlopen(req)
    except urllib.error.HTTPError as e:
        r = e
    return r.status, json.loads(r.read())


sql(f'CREATE DATABASE {DB} CHARACTER SET utf8mb4;')
gemini = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Gemini)
threading.Thread(target=gemini.serve_forever, daemon=True).start()
servers = []
try:
    with tempfile.TemporaryDirectory(prefix='ethioware-chat-test-') as temp:
        site = Path(temp) / 'site'
        site.mkdir()
        shutil.copytree(ROOT / 'api', site / 'api', ignore=shutil.ignore_patterns('config.php'))
        shutil.copytree(ROOT / 'chatbot/api', site / 'chatbot/api')
        (site / 'chatbot/knowledge').mkdir()
        for f in (ROOT / 'chatbot/knowledge').glob('[0-9][0-9]-*.md'):
            shutil.copy(f, site / 'chatbot/knowledge')
        (site / 'research-scholars').mkdir()
        (site / 'research-scholars/config.php').write_text(
            f"<?php function rsp_get_connection(): mysqli {{ return new mysqli({json.dumps('localhost' if SOCK else HOST)}, {json.dumps(USER)}, "
            f"{json.dumps(PASSWORD)}, '{DB}', {PORT}, {json.dumps(SOCK) if SOCK else 'null'}); }}")
        mailbox = site / 'mail.txt'
        (site / 'sendmail.sh').write_text(f'#!/bin/sh\ncat >> "{mailbox}"\n')
        (site / 'sendmail.sh').chmod(0o755)
        for f in ['db/applications.sql', 'db/chatbot.sql', 'db/reliability-auth.sql']:
            q((ROOT / f).read_text())

        # ---- switched off, and half configured
        server, base = start_php(site)
        servers.append(server)
        check('off unless switched on', call(base)[1].get('enabled') is False, call(base))
        check('refuses messages while off', call(base, {'session_id': str(uuid.uuid4()), 'message': 'hi'})[0] == 503)
        check('writes nothing while off', q('SELECT COUNT(*) FROM chatbot_leads') == '0')
        stop(servers.pop())

        # ---- reviewed answers only (no key)
        server, base = start_php(site, "define('CHATBOT_ENABLED', true); define('GEMINI_API_KEY', 'REPLACE_ME');")
        servers.append(server)
        s = str(uuid.uuid4())
        ask = lambda text, session=None, **more: call(base, {'session_id': session or s, 'message': text, 'page': '/', **more})
        check('switched on', call(base)[1]['enabled'] is True)
        r = ask('How long is a pre-training?')
        check('reviewed answer', r[0] == 200 and r[1]['reply'].startswith('Eight weeks') and r[1]['action'] == 'none', r)
        r = ask('How do I apply?')
        check('application button with a token', r[1]['action'] == 'refer_apply' and r[1]['referral_url'].startswith('/apply?ref='), r)
        token = r[1]['referral_url'].split('=')[1]
        check('token stays the same', ask("I'm interested in Law Basics.")[1]['referral_url'].endswith(token))
        lead = q(f"SELECT status, source, program_interest, intent FROM chatbot_leads WHERE session_id='{s}'")
        check('lead records the referral', lead == 'referred\tchatbot_apply\tLaw Basics\tenrollment', lead)
        r = ask('what is the price in birr')
        check('price handoff', 'Pricing changes each cohort' in r[1]['reply'], r)
        r = ask('is the certificate accepted in Canada')
        check('close questions offered', r[1]['action'] == 'suggest' and 1 <= len(r[1]['chips']) <= 3, r)
        r = ask('What is photosynthesis?')
        check('otherwise a contact form', r[1]['action'] == 'handoff', r)
        r = call(base, {'session_id': s, 'type': 'contact_submit', 'name': 'Hana Bekele', 'email': 'hana@example.com'})
        check('contact saved', r[0] == 200 and q(f"SELECT name FROM chatbot_leads WHERE session_id='{s}'") == 'Hana Bekele', r)
        mail = mailbox.read_text()
        check('team notified with the question', 'admin@ethioware.org' in mail and 'photosynthesis' in mail, mail)
        check('model never called without a key', Gemini.seen == [])

        # ---- the gate
        g = str(uuid.uuid4())
        r = ask('How can my company sponsor a learner?', g)
        check('gate asks for contact first', r[1]['action'] == 'request_gate' and '/support' not in r[1]['reply'] and not r[1]['gate']['passed'], r)
        r = call(base, {'session_id': g, 'type': 'gate_submit', 'name': 'Sam', 'email': 'nope'})
        check('invalid email rejected', r[0] == 422 and q(f"SELECT gate_state FROM chatbot_leads WHERE session_id='{g}'") == 'locked', r)
        r = call(base, {'session_id': g, 'type': 'gate_submit', 'name': 'Sam', 'email': 'sam@example.com', 'organization': 'Acme'})
        check('gate answers the original question', r[1]['gate']['passed'] and '/support' in r[1]['reply'], r)
        r = ask('We would also like to partner on internships', g)
        check('no second form', r[1]['action'] != 'request_gate' and r[1]['gate']['passed'], r)

        # ---- bad input creates no rows
        before = q('SELECT COUNT(*) FROM chatbot_leads')
        for bad in [b'nonsense', b'[1]', {'message': 'x'}, {'session_id': 'x', 'message': 'x'}, {'session_id': str(uuid.uuid4())},
                    {'session_id': str(uuid.uuid4()), 'message': ['x']}, {'session_id': str(uuid.uuid4()), 'type': 'other', 'message': 'x'},
                    {'session_id': str(uuid.uuid4()), 'message': 'x' * 20000}]:
            check('bad input is a 4xx', 400 <= call(base, bad)[0] < 500, bad)
        check('other sites cannot post', call(base, {'session_id': str(uuid.uuid4()), 'message': 'hi'}, 'https://evil.example')[0] == 403)
        check('and none of it was stored', q('SELECT COUNT(*) FROM chatbot_leads') == before)

        # ---- retries, parallel requests, the cap
        n = str(uuid.uuid4())
        rid = str(uuid.uuid4())
        first = ask('How do I apply?', n, request_id=rid)
        again = ask('How do I apply?', n, request_id=rid)
        strip = lambda x: {k: v for k, v in x[1].items() if k != 'request_id'}
        check('a retry repeats the reply', strip(first) == strip(again), (first, again))
        check('without storing it twice', q(f"SELECT message_count FROM chatbot_conversations WHERE session_id='{n}'") == '2')
        c = str(uuid.uuid4())
        with concurrent.futures.ThreadPoolExecutor(8) as pool:
            results = list(pool.map(lambda i: ask('How long is a pre-training?', c), range(8)))
        done = sum(1 for x in results if x[0] == 200)
        check('parallel requests are answered or told to wait', all(x[0] in (200, 409) for x in results) and done >= 1, [x[0] for x in results])
        check('no turn is lost', q(f"SELECT message_count FROM chatbot_conversations WHERE session_id='{c}'") == str(done * 2))
        full = json.dumps([{'role': 'user', 'text': 'x'}, {'role': 'model', 'text': 'y'}] * 40)
        k = str(uuid.uuid4())
        ask('hi', k)
        q(f"UPDATE chatbot_conversations SET messages='{full}', message_count=80 WHERE session_id='{k}'")
        check('capped', ask('hi', k)[1]['action'] == 'capped')
        check('a capped conversation stops growing', q(f"SELECT message_count FROM chatbot_conversations WHERE session_id='{k}'") == '80')
        stop(servers.pop())

        # ---- with Gemini behind the reviewed answers
        q('DELETE FROM request_limits')
        server, base = start_php(site, "define('CHATBOT_ENABLED', true); define('GEMINI_API_KEY', 'test-key'); define('CHATBOT_AI_DAILY_CAP', '9');"
                                       f"define('CHATBOT_GEMINI_BASE_URL', 'http://127.0.0.1:{gemini.server_port}');")
        servers.append(server)
        a = str(uuid.uuid4())
        Gemini.answer = {'reply': 'You learn with expert sessions.', 'intent': 'enrollment', 'program': '', 'action': 'none'}
        ask('How long is a pre-training?', a)
        check('reviewed answers do not use the model', Gemini.seen == [])
        call(base, {'session_id': a, 'type': 'contact_submit', 'name': 'Hana Bekele', 'email': 'hana@example.com', 'organization': 'Sunrise School'})
        r = ask('Hana here from Sunrise School, hana@example.com, +251 911 234 567: can I use ChatGPT for the capstone?', a)
        check('the model answers the rest', r[1]['reply'] == 'You learn with expert sessions.', r)
        path, sent = Gemini.seen[-1]
        check('default model', 'gemini-3.5-flash-lite' in path, path)
        text = json.dumps(sent)
        for secret in ['Hana', 'Bekele', 'hana@example.com', '911', 'Sunrise']:
            check(f'personal detail stays here: {secret}', secret not in text)
        check('the question itself is sent', 'ChatGPT for the capstone' in text)
        check('gated knowledge is withheld', 'Corporate / institutional partnerships' not in text)
        Gemini.answer = {'reply': 'It is only $5!', 'intent': 'general', 'action': 'none'}
        check('a made-up price is replaced', '$' not in ask('can I use ChatGPT for the capstone', a)[1]['reply'])
        Gemini.answer = {'reply': 'I do not know.', 'intent': 'general', 'action': 'handoff'}
        check('no answer leads to the form', ask('What is photosynthesis?', a)[1]['action'] == 'handoff')
        count = len(Gemini.seen)
        m = str(uuid.uuid4())
        check('age is answered here', "can't join yet" in ask('I am 16, can I join?', m)[1]['reply'])
        ask('What is photosynthesis?', m)
        check('and that conversation never reaches the model', len(Gemini.seen) == count)
        Gemini.status = 503
        check('an outage still gives a way forward', ask('What is photosynthesis?', a)[1]['action'] == 'handoff')
        check('after one try on each model', [('flash-lite' in p) for p, _ in Gemini.seen[count:]] == [True, True] and '3.1' in Gemini.seen[-1][0])
        Gemini.status = 200
        for _ in range(8):
            ask('What is photosynthesis?', a)
        check('the daily limit holds, retries included', len(Gemini.seen) == 9, len(Gemini.seen))
        check('reviewed answers continue after it', ask('How long is a pre-training?', a)[1]['reply'].startswith('Eight weeks'))
        check('unanswered questions can be counted', int(q("SELECT COUNT(*) FROM chatbot_events WHERE event='message' AND detail='unanswered'")) > 0)
    print(f'PASS: {passed} chatbot API checks')
finally:
    for server in servers:
        stop(server)
    gemini.shutdown()
    sql(f'DROP DATABASE {DB};')
