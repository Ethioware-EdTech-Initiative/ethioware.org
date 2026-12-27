#!/usr/bin/env python3
"""Publish two versions of a made-up paper to sandbox.zenodo.org with the real publisher.

Proves that scripts/journal-worker.php and Zenodo agree before a permanent DOI is at stake.
It uses a throwaway database and folder on this computer, reads no config.php, and never
touches ethioware.org or production Zenodo. Needs MariaDB and PHP (curl, mysqli).

    python3 scripts/journal-zenodo-rehearsal.py

It asks for a sandbox token (scopes deposit:write and deposit:actions). The token is not
shown, saved or printed. ZENODO_SANDBOX_TOKEN can supply it instead.
"""
import getpass, hashlib, json, os, shutil, subprocess, sys, tempfile, time, uuid
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
HINTS = {
    'remote_http_401': 'Zenodo rejected the token. Create a new sandbox token (not a zenodo.org one).',
    'remote_http_403': 'Zenodo refused the token. Use a sandbox.zenodo.org token with deposit:write and deposit:actions.',
    'remote_checksum': 'Zenodo holds different file bytes, or changed how it reports checksums.',
    'remote_metadata': 'Zenodo stored the title, authors or licence differently from what was sent.',
    'publication_unconfirmed': 'Zenodo did not report the record as published with a sandbox DOI.',
}


def pdf(label):
    """A small valid one-page PDF."""
    text = f'BT /F1 14 Tf 60 720 Td (Ethioware rehearsal {label}. Not a real paper.) Tj ET'
    objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
        f'<< /Length {len(text)} >>\nstream\n{text}\nendstream',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
    ]
    out, offsets = '%PDF-1.4\n', []
    for number, body in enumerate(objects, 1):
        offsets.append(len(out))
        out += f'{number} 0 obj\n{body}\nendobj\n'
    start = len(out)
    out += f'xref\n0 {len(objects) + 1}\n0000000000 65535 f \n' + ''.join(f'{o:010} 00000 n \n' for o in offsets)
    return (out + f'trailer\n<< /Size {len(objects) + 1} /Root 1 0 R >>\nstartxref\n{start}\n%%EOF\n').encode()


def main():
    for tool in ('php', 'mariadbd', 'mariadb-install-db', 'mariadb'):
        if not shutil.which(tool):
            sys.exit(f'{tool} is not installed.')
    token = os.environ.get('ZENODO_SANDBOX_TOKEN') or getpass.getpass('Sandbox token (hidden): ')
    if not token.strip():
        sys.exit('No token given.')
    server = None
    with tempfile.TemporaryDirectory(prefix='ejr-') as folder:
        tmp = Path(folder)
        sock, data = tmp / 's.sock', tmp / 'db'
        try:
            subprocess.run(['mariadb-install-db', '--no-defaults', f'--datadir={data}',
                            '--auth-root-authentication-method=normal'], check=True, capture_output=True)
            server = subprocess.Popen(['mariadbd', '--no-defaults', f'--datadir={data}', f'--socket={sock}',
                                       '--skip-networking', f'--log-error={tmp / "db.log"}'],
                                      stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            client = ['mariadb', '--no-defaults', f'--socket={sock}', '-u', 'root', '--batch', '--skip-column-names']

            def sql(query, database='rehearsal'):
                return subprocess.run(client + ([database] if database else []), input=query.encode(),
                                      check=True, capture_output=True).stdout.decode().strip()

            for _ in range(100):
                if subprocess.run(client, input=b'SELECT 1', capture_output=True).returncode == 0:
                    break
                time.sleep(0.2)
            sql('CREATE DATABASE rehearsal CHARACTER SET utf8mb4', database=None)
            for name in ('reliability-auth', 'journal'):
                sql((ROOT / 'db' / f'{name}.sql').read_text())

            site, store = tmp / 'site', tmp / 'files'
            for part in ('api', 'scripts'):
                shutil.copytree(ROOT / part, site / part, ignore=shutil.ignore_patterns('config.php'))
            (site / 'research-scholars').mkdir()
            (site / 'research-scholars' / 'config.php').write_text(
                "<?php function rsp_get_connection(): mysqli { return new mysqli('localhost','root','','rehearsal',0,"
                f"'{sock}'); }}")
            store.mkdir(mode=0o700)
            # A clean environment: nothing from the shell can point the publisher at production.
            env = {'PATH': os.environ['PATH'], 'ETHIOWARE_SITE_ROOT': str(site), 'JOURNAL_PUBLISH_ENABLED': 'true',
                   'JOURNAL_ZENODO_SANDBOX_TOKEN': token.strip(), 'JOURNAL_PRIVATE_STORAGE': str(store)}
            manuscript = uuid.uuid4().hex[:24]
            sql(f"INSERT INTO journal_manuscripts (id,account_id,draft,state) VALUES ('{manuscript}',1,'{{}}','publishing')")

            for number, title in ((1, 'Ethioware rehearsal: students’ “quoted” ﬁgures (not a real paper)'),
                                  (2, 'Ethioware rehearsal, second version (not a real paper)')):
                content, file_id = pdf(f'version {number}'), uuid.uuid4().hex
                (store / file_id).write_bytes(content)
                snapshot = json.dumps({
                    'title': title, 'abstract': 'Synthetic record used to rehearse publication.',
                    'keywords': 'rehearsal, synthetic', 'license': 'cc-by-4.0',
                    # Zenodo rewrites curly quotes, ligatures and a comma with no space after it.
                    'authors': [{'name': 'Rehearsal Author', 'affiliation': 'Ethioware'},
                                {'name': 'Second,Author', 'affiliation': 'Ethioware'}],
                    'files': [{'id': file_id, 'filename': f'manuscript-{file_id[:12]}.pdf',
                               'sha256': hashlib.sha256(content).hexdigest(), 'mime': 'application/pdf'}],
                })
                raw, checksum = snapshot.encode().hex(), hashlib.sha256(snapshot.encode()).hexdigest()
                sql(f"INSERT INTO journal_versions (manuscript_id,number,snapshot,checksum,state) "
                    f"VALUES ('{manuscript}',{number},X'{raw}','{checksum}','approved');"
                    f"INSERT INTO journal_jobs (manuscript_id,version,checksum,environment) "
                    f"VALUES ('{manuscript}',{number},'{checksum}','sandbox')")
                print(f'Version {number}: sending to sandbox.zenodo.org ...', flush=True)
                run = subprocess.run(['php', str(site / 'scripts' / 'journal-worker.php')], env=env,
                                     capture_output=True, text=True, timeout=600)
                job = sql(f"SELECT state,IFNULL(last_error,'') FROM journal_jobs WHERE version={number}").split('\t')
                if job[0] != 'done':
                    error = job[1] if len(job) > 1 else ''
                    print(f'FAILED on version {number}: {error or run.stderr.strip() or "no job was processed"}')
                    print(HINTS.get(error, 'Check the sandbox upload list before running again.'))
                    return 1
                doi, record = sql(f"SELECT doi,record_id FROM journal_versions WHERE number={number}").split('\t')
                copy = store / f'{file_id}.{record}'
                if not copy.is_file() or f'https://doi.org/{doi}'.encode() not in copy.read_bytes():
                    print(f'FAILED: version {number} was published without its DOI on the pages.')
                    return 1
                print(f'  published: {doi}  https://sandbox.zenodo.org/records/{record}')
            print('PASSED: the publisher and Zenodo agree, for a first release and a new version.')
            return 0
        finally:
            if server:
                server.terminate()
                server.wait(timeout=60)


if __name__ == '__main__':
    sys.exit(main())
