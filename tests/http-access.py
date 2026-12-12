#!/usr/bin/env python3
"""Real PHP/MySQL regression checks. Uses disposable test databases only."""
import base64
import datetime as dt
import html
import http.cookiejar
import json
import os
from pathlib import Path
import re
import secrets
import socket
import struct
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import zlib

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get('STS_PHP', 'php')
ENV = dict(os.environ, DB_NAME='sts_access_test', STS_TEST_RESET='1', STS_TEST_PASSWORD=secrets.token_urlsafe(24))
checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


def fixture(action, database='sts_access_test'):
    result = subprocess.run([PHP, 'tests/fixture.php', action], cwd=ROOT,
                            env=dict(ENV, DB_NAME=database), capture_output=True, text=True, check=True)
    return json.loads(result.stdout) if result.stdout else None


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class Client:
    def __init__(self, number=None):
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()), NoRedirect())
        self.csrf = ''
        if number is not None:
            code, body, _ = self.request('login.php')
            token = re.search(r'name="_csrf" value="([^"]+)"', body)
            check(code == 200 and token is not None, 'Login form has CSRF protection')
            self.csrf = token.group(1)
            code, body, _ = self.request('login.php', {'email': f'user{number}@access.test', 'password': ENV['STS_TEST_PASSWORD'], '_csrf': self.csrf})
            check(code == 302, f'Account {number} authenticates with real PHP session: {code} {body[:200]}')

    def upload(self, data, files):
        boundary = secrets.token_hex(24)
        parts = []
        for key, value in dict(data, _csrf=self.csrf).items():
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n')
        for name, content in files:
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="attachments[]"; filename="{name}"\r\nContent-Type: application/octet-stream\r\n\r\n{content}\r\n')
        parts.append(f'--{boundary}--\r\n')
        return self.request('submit_application.php?type=BPL', ''.join(parts).encode(),
                            {'Content-Type': 'multipart/form-data; boundary=' + boundary})

    def request(self, path, data=None, headers=None):
        encoded = data if data is None or isinstance(data, bytes) else urllib.parse.urlencode(data, doseq=True).encode()
        request = urllib.request.Request(BASE + path, data=encoded, headers=headers or {})
        try:
            response = self.opener.open(request, timeout=20)
        except urllib.error.HTTPError as error:
            response = error
        return response.code, response.read().decode('utf-8', 'replace'), response.headers

    def post(self, path, data):
        return self.request(path, dict(data, _csrf=self.csrf))


def embedded(body, name):
    match = re.search(r'window\.' + re.escape(name) + r'\s*=\s*', body)
    check(match is not None, f'{name} is present in the PHP response')
    return json.JSONDecoder().raw_decode(body[match.end():])[0]


def review_data(stage, decision='approved'):
    png = b'\x89PNG\r\n\x1a\n'
    def chunk(kind, data):
        return struct.pack('>I', len(data)) + kind + data + struct.pack('>I', zlib.crc32(kind + data))
    png += chunk(b'IHDR', struct.pack('>IIBBBBB', 128, 64, 8, 2, 0, 0, 0))
    png += chunk(b'IDAT', zlib.compress((b'\0' + b'\x10\x20\x30' * 128) * 64)) + chunk(b'IEND', b'')
    signature = 'data:image/png;base64,' + base64.b64encode(png).decode()
    data = {'decision': decision}
    comment, sign = {
        'training': ('ulasan_latihan', 'tt_latihan'), 'hod': ('ulasan_bahagian', 'tt_bahagian'),
        'gm': ('kelulusan_pgs', 'tt_pgs'), 'chairman': ('kelulusan_sedco', 'tt_sedco'),
        'training_final': ('ulasan_final', 'tt_final'),
    }[stage]
    data.update({comment: 'TEST_ACTION_' + stage, sign: signature})
    if decision == 'correction':
        data['correction_fields[]'] = ['tajuk', 'pendahuluan_nyatakan']
    if stage == 'training_final':
        data.update(bayaran_kursus='350.00', pendahuluan_diterima='Tidak', telah_didaftar='Ya')
    return data


def run():
    fixture('setup')
    if os.environ.get('STS_BROWSER_CHECKS') == '1':
        subprocess.run(['node', 'tests/browser-access.cjs'], cwd=ROOT,
                       env=dict(ENV, STS_TEST_BASE=BASE), check=True)
    clients = {number: Client(number) for number in range(1, 12)}
    # Exact page permissions, direct URLs and menus must agree.
    restricted = {
        'admin-users': {1}, 'admin-settings': {1}, 'audit-log': {1}, 'admin-system-health': {1},
        'reports': {1, 4, 5}, 'monthly-report': {1, 4, 5}, 'export_applications': {1, 4, 5},
        'training-operations': {1, 4, 5}, 'submissions': {1, 4, 5, 6, 7, 8, 9, 11},
        'approval-history': {1, 4, 5, 6, 7, 8, 9, 10, 11}, 'tea': {6, 7, 11},
        'task': set(range(1, 12)) - {10}, 'pkk': set(range(1, 12)) - {10},
    }
    for number, client in clients.items():
        code, body, headers = client.request('dashboard.php')
        check(code == 200 and 'Fatal error' not in body, f'Role {number} dashboard renders')
        check('no-store' in headers.get('Cache-Control', ''), 'Authenticated pages are not cached between users')
        pages = json.loads(html.unescape(re.search(r'data-allowed-pages="([^"]*)"', body).group(1)))
        for page, allowed in restricted.items():
            code, page_body, _ = client.request(page + '.php')
            check(code == (200 if number in allowed else 403), f'Role {number}, {page}: got {code}; {page_body[:140] if code >= 500 else ""}')
            if page != 'pkk':
                check((page in pages) == (number in allowed), f'Role {number} menu agrees with {page} server access')
        if number not in {1, 4, 5}:
            check('href="reports.php"' not in body, f'Role {number} dashboard hides reports')

    # Can open only own applications, relevant current stage, or own historical actions.
    matrix = {
        'TRAINING': {1, 2, 4, 5},
        'HOD': {1, 2, 4, 5, 6},
        'GM': {1, 2, 4, 5, 6, 8},
        'CHAIRMAN': {1, 2, 4, 5, 6, 8, 9},
        'TRAINING_FINAL': {1, 2, 4, 5, 6, 8, 9},
        'PRIVATE': {1, 3, 4, 5},
        'OTHER-HOD': {1, 3, 4, 5, 7},
        'UNRELATED-APPROVED': {1, 3, 4, 5},
        'LEGACY': {1, 2, 4, 5, 6, 8, 9, 10},
    }
    for suffix, allowed in matrix.items():
        for number, client in clients.items():
            for endpoint in ['application-detail', 'application-print', 'bpl']:
                code, body, _ = client.request(endpoint + '.php?application=BPL-TEST-' + suffix)
                check(code == (200 if number in allowed else 403), f'{endpoint}/{suffix}/role {number}: got {code}')

    fixture('corrupt_stage')
    for endpoint in ['bpl', 'application-detail', 'application-print', 'attachment']:
        query = '?id=1' if endpoint == 'attachment' else '?application=BPL-TEST-OUT-OF-ORDER'
        check(clients[8].request(endpoint + '.php' + query)[0] == 403, 'Missing prerequisite approvals cannot expose a premature GM stage')
    check(fixture('snapshot')['applications']['BPL-TEST-OUT-OF-ORDER']['current_stage'] == 'gm', 'Unauthorized BPL GET cannot repair or mutate another application')
    for endpoint in ['bpl', 'application-detail', 'application-print']:
        _, body, _ = clients[6].request(endpoint + '.php?application=BPL-TEST-HOD')
        check('PRIVATE_HOD_NOTE' in body, 'HOD sees own section')
        for marker in ['PRIVATE_TRAINING_NOTE', 'PRIVATE_GM_NOTE', 'PRIVATE_CHAIRMAN_NOTE', 'PRIVATE_FINAL_NOTE']:
            check(marker not in body, f'{endpoint} does not leak another reviewer: {marker}')
    _, body, _ = clients[4].request('bpl.php?application=BPL-TEST-TRAINING_FINAL')
    check('value="correction"' in body and 'Approve &amp; Complete' not in body and 'Approve & Complete' in body, 'Training Final has completion and correction actions')
    for number in [2, 3, 6, 7, 8, 9, 10, 11]:
        code, _, _ = clients[number].request('employee-training-history.php?employee=' + ('3' if number == 2 else '2'))
        check(code == 403, f'Role {number} cannot inspect another employee full history')
    for number in [2, 6, 8, 9, 10]:
        _, body, _ = clients[number].request('training-calendar.php?month=' + (dt.date.today() + dt.timedelta(days=10)).strftime('%Y-%m'))
        check('BPL-TEST-UNRELATED-APPROVED' not in body, f'Calendar is scoped for role {number}')
        _, body, _ = clients[number].request('global-search.php?q=UNRELATED-APPROVED')
        check('Course BPL-TEST-UNRELATED-APPROVED' not in body, f'Search is scoped for role {number}')
    check(clients[6].request('attachment.php?id=1')[0] == 200, 'Assigned HOD can download attachment')
    for number in [3, 7, 8, 9, 10]:
        check(clients[number].request('attachment.php?id=1')[0] == 403, 'Direct attachment URL obeys application permissions')
    for number in [1, 2, 4, 5, 8, 9, 10]:
        check(clients[number].post('submit_application.php?type=TEA', {})[0] == 403, 'TEA POST is HOD-only')
        check(clients[number].post('save_draft.php', {'form_type': 'TEA', 'payload': '{}'})[0] == 403, 'TEA draft POST is HOD-only')
    check(clients[2].post('save_draft.php', {'form_type': 'BPL', 'payload': '{"tajuk":"PRIVATE_DRAFT"}'})[0] == 200, 'Own draft can be saved')
    check('PRIVATE_DRAFT' not in clients[3].request('load_draft.php?type=BPL')[1], 'Drafts are isolated by account')

    before = len(fixture('snapshot')['reviews'])
    blocked = [(4, 'TRAINING-SELF'), (4, 'TRAINING-FINAL-SELF'), (1, 'ADMIN-SELF'), (1, 'TRAINING-SELF'), (1, 'TRAINING-FINAL-SELF'), (7, 'HOD'), (8, 'HOD'), (6, 'TRAINING'), (10, 'TRAINING_FINAL'), (2, 'TRAINING')]
    for number, suffix in blocked:
        check(clients[number].post('review_application.php', dict(review_data('training'), application_no='BPL-TEST-' + suffix))[0] == 403, f'Self, cross-role or out-of-order approval blocked: {number}/{suffix}')
    check(len(fixture('snapshot')['reviews']) == before, 'Rejected review attempts do not create audit decisions')
    check(clients[4].request('review_application.php', {'application_no': 'BPL-TEST-TRAINING', 'decision': 'approved'})[0] == 419, 'Missing CSRF token is rejected')

    # Profile edits cannot expand an HOD's department scope.
    check('managed by the administrator' in clients[6].post('profile.php', {'action': 'update_profile', 'fullname': 'Test User 6', 'department': 'Bahagian Sumber Manusia dan Pentadbiran (HRAD)', 'job_title': 'Test Officer'})[1], 'HOD cannot move itself to another department')

    start = (dt.date.today() + dt.timedelta(days=15)).isoformat()
    end = (dt.date.today() + dt.timedelta(days=16)).isoformat()
    submission = {'kursus': 'Kursus', 'kaitan_kursus': 'Related to work', 'tajuk': 'HTTP full workflow', 'penganjur': 'Provider', 'tarikh_mula': start, 'tarikh_tamat': end, 'tempat': 'KK', 'yuran': '350', 'kandungan': 'Skills', 'pendahuluan': 'Tidak', 'nama': 'FORGED_NAME', 'ulasan_final': 'FORGED_APPROVAL', 'tt_sedco': 'FORGED_SIGNATURE', 'current_stage': 'completed'}
    pdf = ('training.pdf', '%PDF-1.4\nTest course\n%%EOF')
    folder = Path(ENV['STS_ATTACHMENT_DIR'])
    before_files = set(folder.iterdir())
    before_apps = fixture('snapshot')['applications']
    code, body, _ = clients[2].upload(submission, [pdf, ('invalid.pdf', 'plain text')])
    check(code == 422 and 'Unsupported attachment' in body, 'Reject invalid file in a batch')
    check(set(folder.iterdir()) == before_files and fixture('snapshot')['applications'] == before_apps,
          'Failed batch leaves no application or files')
    code, body, headers = clients[2].upload(submission, [pdf])
    check(code == 302, f'Applicant submits valid BPL: {code} {body[:160]}')
    reference = urllib.parse.parse_qs(urllib.parse.urlsplit(headers['Location']).query)['application'][0]
    snapshot = fixture('snapshot')
    saved = snapshot['applications'][reference]
    attachment = next(row for row in snapshot['attachments'] if row['application_id'] == saved['id'])
    path = 'attachment.php?id=' + str(attachment['id'])
    check(clients[2].request(path)[1] == pdf[1], 'Owner downloads original file')
    check(clients[3].request(path)[0] == 403, 'Unrelated staff cannot download')
    check(clients[3].request('uploads/applications/' + attachment['stored_name'])[0] == 404, 'Uploaded file outside public web root')
    check(saved['payload']['nama'] == 'Test User 2' and 'ulasan_final' not in saved['payload'] and 'tt_sedco' not in saved['payload'], 'Profile identity is canonical and applicant cannot inject approvals')
    sequence = [('training', 4), ('hod', 6), ('gm', 8), ('chairman', 9)]
    for stage, number in sequence:
        code, body, _ = clients[number].post('review_application.php', dict(review_data(stage), application_no=reference, ulasan_final='FORGED_CROSS_STAGE'))
        check(code == 302, f'{stage} review succeeds: {code} {body[:160]}')
    saved = fixture('snapshot')['applications'][reference]
    check(saved['status'] == 'pending' and saved['current_stage'] == 'training_final', 'Chairman approval routes to Training Final')
    check('ulasan_final' not in saved['payload'], 'Reviewer cannot write another stage fields')
    code, body, _ = clients[5].post('review_application.php', dict(review_data('training_final', 'correction'), application_no=reference))
    check(code == 302, f'Training Final can request correction: {code} {body[:160]}')
    correction = dict(submission, application_no=reference, tajuk='Corrected HTTP title', pendahuluan='Ya', pendahuluan_nyatakan='', bahagian='FORGED_DEPARTMENT', ulasan_latihan='FORGED_TRAINING')
    check(clients[2].post('resubmit_application.php', correction)[0] == 400, 'Correction validates conditional advance details')
    correction['pendahuluan_nyatakan'] = 'Course travel advance'
    code, body, _ = clients[2].post('resubmit_application.php', correction)
    check(code == 302, f'Owner can resubmit correction: {code} {body[:160]}')
    saved = fixture('snapshot')['applications'][reference]
    check(saved['title'] == 'Corrected HTTP title' and saved['current_stage'] == 'training_final' and saved['payload']['bahagian'] != 'FORGED_DEPARTMENT' and saved['payload']['ulasan_latihan'] != 'FORGED_TRAINING', 'Correction updates course while preserving identity, routing and reviewer fields')
    code, body, _ = clients[5].post('review_application.php', dict(review_data('training_final'), application_no=reference))
    check(code == 302, f'Training Final completes application: {code} {body[:160]}')
    state = fixture('snapshot')
    saved = state['applications'][reference]
    check(saved['status'] == 'approved' and saved['current_stage'] == 'completed' and saved['completed_at'], 'End-to-end workflow completes')
    check(saved['payload']['tarikh_didaftar'] == dt.datetime.now(dt.timezone(dt.timedelta(hours=8))).date().isoformat(), 'Registration date uses Malaysia date')
    check(clients[5].post('review_application.php', dict(review_data('training_final'), application_no=reference))[0] == 403, 'Completed application cannot be approved twice')
    signature = review_data('training')['tt_latihan']
    pkk = dict(parent_application_id=saved['id'], objektif='Skills', p1='Trainer', tandatangan=signature)
    pkk.update({f'perkara{i}': 'Useful' for i in range(1, 6)})
    pkk.update({f'cadangan{i}': 'Practice' for i in range(1, 4)})
    pkk.update({f'aspect{i}_p1': 8 for i in range(5)})
    check(clients[2].post('submit_application.php?type=PKK', pkk)[0] == 403, 'PKK waits for course end')
    fixture('end_course')
    check(clients[3].post('submit_application.php?type=PKK', pkk)[0] == 403, 'PKK limited to course owner')
    code, body, _ = clients[2].post('submit_application.php?type=PKK', pkk)
    check(code == 302, f'PKK completes after training: {code} {body[:160]}')
    check(clients[2].post('submit_application.php?type=PKK', pkk)[0] == 403, 'Duplicate PKK denied')
    tea = {'course_parent_id_1': saved['id'], 'score_1[]': [4,4,4,3,4], 'signature': signature}
    check(clients[7].post('submit_application.php?type=TEA', tea)[0] == 403, 'TEA restricted to department')
    code, body, headers = clients[6].post('submit_application.php?type=TEA', tea)
    if dt.datetime.now(dt.timezone(dt.timedelta(hours=8))).month in [1,6,7,12]:
        check(code == 302, f'HOD completes evaluation: {code} {body[:160]}')
        tea_ref = urllib.parse.parse_qs(urllib.parse.urlsplit(headers['Location']).query)['application'][0]
        result = fixture('snapshot')['applications'][tea_ref]['payload']
        check(result['total_score_1'] == '19' and result['competency_level_1'] == 'Merit', 'TEA calculates official score')
        check(clients[6].post('submit_application.php?type=TEA', tea)[0] == 403, 'Duplicate evaluation denied')
    else:
        check(code == 403 and 'January' in body, 'TEA respects evaluation window')
    # Actual role-specific skip paths and cross-approval for Training applicants.
    for owner, route in [
        (4, [('training', 5), ('hod', 6), ('gm', 8), ('chairman', 9), ('training_final', 5)]),
        (6, [('training', 4), ('gm', 8), ('chairman', 9), ('training_final', 5)]),
        (8, [('training', 4), ('chairman', 9), ('training_final', 5)]),
        (9, [('training', 4), ('training_final', 5)]),
    ]:
        code, body, headers = clients[owner].post('submit_application.php?type=BPL', dict(submission, tajuk='Role path ' + str(owner)))
        check(code == 302, f'Role {owner} may submit own BPL: {code} {body[:120]}')
        own_reference = urllib.parse.parse_qs(urllib.parse.urlsplit(headers['Location']).query)['application'][0]
        for stage, actor in route:
            current = fixture('snapshot')['applications'][own_reference]
            check(current['current_stage'] == stage, f'Role {owner} follows the expected {stage} stage')
            if owner == 4 and stage in {'training', 'training_final'}:
                check(clients[owner].post('review_application.php', dict(review_data(stage), application_no=own_reference))[0] == 403, 'Training applicant cannot approve at either own Training stage')
                check(clients[1].post('review_application.php', dict(review_data(stage), application_no=own_reference))[0] == 403, 'Admin cannot bypass independent Training officer')
            code, body, _ = clients[actor].post('review_application.php', dict(review_data(stage), application_no=own_reference))
            check(code == 302, f'Role {owner} independent {stage} review succeeds: {code} {body[:120]}')
        check(fixture('snapshot')['applications'][own_reference]['status'] == 'approved', f'Role {owner} BPL completes')
        if owner == 4:
            notifications = fixture('snapshot')['notifications']
            check(not any(str(row['user_id']) == '4' and own_reference in row['message'] and row['title'] == 'Application ready for review' for row in notifications), 'Training applicant never receives its own reviewer task')
    fixture('deactivate')
    check(clients[3].request('dashboard.php')[0] == 302, 'Deactivated account loses an existing session immediately')
    print(f'PASS: {checks} real HTTP, session, page, visibility, payload and full-workflow checks.')
    result = fixture('migration', 'sts_migration_test')
    print('PASS: legacy migration, repeated import and rollback preserve review history.', result)


if __name__ == '__main__':
    with socket.socket() as listener:
        listener.bind(('127.0.0.1', 0))
        port = listener.getsockname()[1]
    BASE = f'http://127.0.0.1:{port}/'
    with tempfile.TemporaryFile() as log, tempfile.TemporaryDirectory() as private_dir:
        ENV['STS_ATTACHMENT_DIR'] = private_dir
        server = subprocess.Popen([PHP, '-d', 'display_errors=0', '-S', f'127.0.0.1:{port}', '-t', str(ROOT)], env=ENV, stdout=log, stderr=log)
        try:
            for _ in range(100):
                try:
                    with socket.create_connection(('127.0.0.1', port), timeout=1):
                        break
                except OSError:
                    time.sleep(0.05)
            run()
        except Exception:
            log.seek(0)
            lines = log.read().decode('utf-8', 'replace').splitlines()
            print('\n'.join(line for line in lines if 'Fatal' in line or 'Uncaught' in line or 'Warning:' in line)[-4000:])
            raise
        finally:
            server.terminate()
            server.wait(timeout=10)
