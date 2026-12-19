"""Build two InfinityFree archives. Only the explicit publish command uses FTPS."""
import argparse
import ftplib
import io
import json
import os
from pathlib import Path
import re
import ssl
import subprocess
import time
from zipfile import ZipFile, ZIP_DEFLATED

ENTRY = 'public/index.php'
DENY = b'Deny from all\n'
TEMPLATE = Path(__file__).with_name('index.php.in').read_bytes()
RELEASE = r'release[0-9a-f]{7,40}(?:-[0-9]+-[0-9]+)?'


def require(ok, message):
    if not ok:
        raise RuntimeError(message)


def controller(name):
    require(re.fullmatch(RELEASE, name), 'Invalid release name')
    return TEMPLATE.replace(b'@RELEASE@', name.encode())


def build(out, name):
    entry = controller(name)
    vendor = Path('vendor')
    installed = json.loads((vendor / 'composer/installed.json').read_text())
    require(installed['dev'] is False, 'Install dependencies with --no-dev first')
    tracked = subprocess.check_output([
        'git', 'ls-files', '-z', '--', 'app', 'bootstrap', 'config', 'database',
        'resources', 'routes', 'composer.json', 'composer.lock'
    ]).decode().split('\0')
    files = [Path(n) for n in tracked if n]
    files.extend(p for p in vendor.rglob('*') if p.is_file())
    out.mkdir(parents=True, exist_ok=True)
    with ZipFile(out / 'application.zip', 'x', ZIP_DEFLATED) as z:
        z.writestr(name + '/.htaccess', DENY)
        for path in sorted(files):
            require(path.resolve() == Path.cwd() / path and path.is_file(), 'Unexpected link or missing file')
            require(not path.name.startswith('.env') and path.suffix not in ('.sql', '.sqlite', '.log'),
                    'Unexpected runtime file')
            z.write(path, name + '/' + str(path))
    with ZipFile(out / 'entry.zip', 'x') as z:
        z.writestr(ENTRY, entry)
    subprocess.run(['php', '-l'], input=entry, check=True)


def read_remote(ftp, path):
    data = io.BytesIO()
    ftp.retrbinary('RETR ' + path, data.write)
    return data.getvalue()


class SizeMismatch(RuntimeError):
    pass


class Transfer:
    def __init__(self, connect, sleep):
        self.connect = connect
        self.sleep = sleep
        self.ftp = None

    def close(self):
        if self.ftp is not None:
            self.ftp.close()
            self.ftp = None

    def run(self, operation):
        delays = (2, 4, 8, 16, 32)
        for attempt in range(len(delays) + 1):
            try:
                if self.ftp is None:
                    self.ftp = self.connect()
                return operation(self.ftp)
            except (ConnectionError, TimeoutError, EOFError, ssl.SSLEOFError,
                    ssl.SSLZeroReturnError, ftplib.error_temp, SizeMismatch) as error:
                self.close()
                if attempt == len(delays):
                    raise
                delay = delays[attempt]
                print(f'{type(error).__name__}: reconnecting in {delay}s '
                      f'({attempt + 1}/{len(delays)})', flush=True)
                self.sleep(delay)

    def upload(self, path, data):
        def send(ftp):
            ftp.storbinary('STOR ' + path, io.BytesIO(data))
            if ftp.size(path) != len(data):
                raise SizeMismatch('Size mismatch: ' + path)
        self.run(send)


def stage(connect, out, name, before_switch=lambda: None, sleep=time.sleep):
    transfer = Transfer(connect, sleep)
    try:
        _stage(transfer, out, name, before_switch)
    finally:
        transfer.close()


def _stage(transfer, out, name, before_switch):
    entry = controller(name)
    with ZipFile(out / 'entry.zip') as z:
        require(z.namelist() == [ENTRY] and z.read(ENTRY) == entry, 'Wrong entry archive')
    previous = transfer.run(lambda ftp: read_remote(ftp, ENTRY))
    active = re.search(rb"/(release[0-9a-f-]+)/bootstrap/app.php", previous)
    require(active and controller(active[1].decode()) == previous, 'Unexpected live controller')
    require(previous != entry, 'Already active')
    with ZipFile(out / 'application.zip') as z:
        paths = z.namelist()
        guard = name + '/.htaccess'
        require(paths[0] == guard and z.read(guard) == DENY, 'Missing access protection')
        for path in paths:
            require(path.startswith(name + '/') and '..' not in path.split('/')
                    and not re.search(r'[\\\r\n]', path), 'Unsafe archive path')
        for part in ('bootstrap/app.php', 'bootstrap/cache/.gitignore', 'vendor/autoload.php',
                     'vendor/laravel/framework/src/Illuminate/Foundation/Application.php', 'routes/web.php'):
            require(name + '/' + part in paths, 'Incomplete build: ' + part)
        require(z.testzip() is None, 'Corrupt archive')
        # Never reuse a directory, even on a retry after an interrupted upload.
        transfer.run(lambda ftp: ftp.mkd(name))
        created = {name}
        for count, path in enumerate(paths, 1):
            for parent in reversed(Path(path).parents):
                if str(parent) not in created and str(parent) != '.':
                    transfer.run(lambda ftp: ftp.mkd(str(parent)))
                    created.add(str(parent))
            transfer.upload(path, z.read(path))
            if path == guard:
                require(transfer.run(lambda ftp: read_remote(ftp, guard)) == DENY,
                        'Protection not verified')
            if count % 100 == 0 or count == len(paths):
                print(f'Uploaded {count}/{len(paths)} files', flush=True)
    candidate = name + '/next.php'
    transfer.upload(candidate, entry)
    attempted = False

    def switch(ftp):
        nonlocal attempted
        # A lost RNTO reply can mean the switch already succeeded.
        if attempted and read_remote(ftp, ENTRY) == entry:
            return
        require(read_remote(ftp, candidate) == entry, 'Controller upload failed')
        before_switch()
        require(read_remote(ftp, ENTRY) == previous, 'Live version changed during upload')
        print('Previous release:', active[1].decode(), 'Next release:', name, flush=True)
        attempted = True
        ftp.rename(candidate, ENTRY)
        require(read_remote(ftp, ENTRY) == entry, 'Verify live controller manually')

    transfer.run(switch)


def connect_ftps(env):
    ftp = ftplib.FTP_TLS(context=ssl.create_default_context(), timeout=60)
    try:
        ftp.connect(env['FTP_HOST'], int(env['FTP_PORT']))
        ftp.login(env['FTP_USERNAME'], env['FTP_PASSWORD'])
        ftp.prot_p()
        ftp.cwd('/htdocs')
        return ftp
    except Exception:
        ftp.close()
        raise


def publish(out, name):
    env = os.environ
    require(env['FTP_SERVER_DIR'].strip('/') == 'htdocs',
            'Unexpected web root')
    def check_main():
        current = subprocess.check_output(
            ['gh', 'api', 'repos/' + env['GITHUB_REPOSITORY'] + '/commits/main', '--jq', '.sha'],
            text=True, env={'PATH': env['PATH'], 'GH_TOKEN': env['GH_TOKEN'], 'HOME': env['HOME']})
        require(current.strip() == env['GITHUB_SHA'], 'main moved during deployment')

    check_main()
    stage(lambda: connect_ftps(env), out, name, check_main)


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('command', choices=['build', 'publish'])
    parser.add_argument('output', type=Path)
    args = parser.parse_args()
    sha = subprocess.check_output(['git', 'rev-parse', 'HEAD'], text=True).strip()
    release = 'release' + sha[:7]
    if 'GITHUB_RUN_ID' in os.environ:
        release += '-' + os.environ['GITHUB_RUN_ID'] + '-' + os.environ['GITHUB_RUN_ATTEMPT']
    (build if args.command == 'build' else publish)(args.output, release)
