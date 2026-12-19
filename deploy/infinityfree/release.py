"""Build two InfinityFree archives. Only the explicit publish command uses FTPS."""
import argparse
from contextlib import contextmanager
import ftplib
import hashlib
import io
import json
import os
from pathlib import Path
import re
import secrets
import ssl
import stat
import struct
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
    package(out / 'application.zip', name)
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


def package(archive, name):
    """Index the DEFLATE streams written by build, without requiring PHP ZipArchive."""
    require(archive.stat().st_size <= 10_000_000, 'ZIP exceeds InfinityFree file limit')
    data = archive.read_bytes()
    rows = []
    with ZipFile(io.BytesIO(data)) as z:
        paths = z.namelist()
        guard = name + '/.htaccess'
        require(paths and paths[0] == guard and z.read(guard) == DENY, 'Missing access protection')
        require(len(paths) == len(set(paths)), 'Duplicate ZIP member')
        for part in ('bootstrap/app.php', 'bootstrap/cache/.gitignore', 'vendor/autoload.php',
                     'vendor/laravel/framework/src/Illuminate/Foundation/Application.php', 'routes/web.php'):
            require(name + '/' + part in paths, 'Incomplete build: ' + part)
        for item in z.infolist()[1:]:
            path = item.filename
            relative = path.removeprefix(name + '/')
            require(relative != path and not re.search(r'[\\\x00-\x1f]', relative)
                    and not {'', '.', '..'}.intersection(relative.split('/'))
                    and (relative.split('/')[0] in {'app', 'bootstrap', 'config', 'database',
                                                     'resources', 'routes', 'vendor'}
                         or relative in ('composer.json', 'composer.lock'))
                    and not stat.S_ISLNK(item.external_attr >> 16), 'Unsafe archive path')
            limit = 1000 if Path(path).name == '.htaccess' else (
                1_000_000 if Path(path).suffix.lower() in {'.php', '.html', '.htm', '.js', '.css'}
                else 10_000_000)
            require(item.file_size <= limit, 'File exceeds hosting limit: ' + path)
            require(item.compress_type == ZIP_DEFLATED, 'Expected DEFLATE')
            # ZIP local header: 30 fixed bytes followed by filename and extra fields.
            n, extra = struct.unpack_from('<HH', data, item.header_offset + 26)
            offset = item.header_offset + 30 + n + extra
            rows.append([relative, offset, item.compress_size, item.file_size,
                         hashlib.sha256(z.read(item)).hexdigest()])
    return data, json.dumps(rows, separators=(',', ':')).encode()


def make_page(name, digest, manifest, expires, previous, nonce):
    controller(previous)
    cleanup = Path(__file__).with_name('cleanup.php.in').read_text()
    return (Path(__file__).with_name('unpack.php.in').read_text()
            .replace('@CLEANUP@', cleanup).replace('@PREVIOUS@', previous)
            .replace('@CONTROLLER@', hashlib.sha256(controller(name)).hexdigest())
            .replace('@RELEASE@', name).replace('@ZIP@', digest)
            .replace('@MANIFEST@', hashlib.sha256(manifest).hexdigest())
            .replace('@NONCE@', nonce)
            .replace('@EXPIRES@', str(expires)).encode())


def start_browser(page, name, nonce, origin='https://4ro.infinityfreeapp.com'):
    # Do not inherit GitHub/FTP secrets or put the private URL in process arguments.
    env = {k: os.environ[k] for k in ('PATH', 'HOME', 'TMPDIR', 'PLAYWRIGHT_BROWSERS_PATH')
           if k in os.environ}
    child = subprocess.Popen(['node', str(Path(__file__).with_name('confirm.cjs'))],
                             stdin=subprocess.PIPE, stdout=subprocess.DEVNULL,
                             stderr=subprocess.DEVNULL, env=env, text=True)
    try:
        print(json.dumps(dict(origin=origin, page=page, name=name, nonce=nonce)),
              file=child.stdin, flush=True)
    except OSError:
        stop_browser(child)
        raise
    return child


def stop_browser(child):
    if child is None:
        return
    try:
        child.stdin.close()
    except BrokenPipeError:
        pass
    try:
        child.wait(timeout=5)
    except subprocess.TimeoutExpired:
        child.kill()
        child.wait()


def manual_confirmation(name):
    print(f'Open the new unpack-*.php in /htdocs on https://4ro.infinityfreeapp.com/ '
          f'and confirm {name} within the original 20-minute window. Keep the tab open.', flush=True)


@contextmanager
def unpack(transfer, name, data, manifest, previous, confirm):
    digest = hashlib.sha256(data).hexdigest()
    prefix = name + '/'
    guard = prefix + '.htaccess'
    transfer.run(lambda ftp: ftp.mkd(name))
    transfer.upload(guard, DENY)
    require(transfer.run(lambda ftp: read_remote(ftp, guard)) == DENY, 'Protection not verified')
    inventory = {'release': name, 'files': [row[0] for row in json.loads(manifest)]}
    transfer.upload(prefix + '.4ro-release.json', json.dumps(inventory).encode())
    transfer.upload(prefix + 'application.zip', data)
    transfer.upload(prefix + 'manifest.json', manifest)
    transfer.upload(prefix + 'progress.txt', b'0')
    page = 'unpack-' + secrets.token_hex(20) + '.php'
    if os.environ.get('GITHUB_ACTIONS') == 'true':
        print('::add-mask::' + page, flush=True)
    nonce = secrets.token_hex(24)
    script = make_page(name, digest, manifest, int(time.time()) + 1500, previous, nonce)
    staged = prefix + 'prepare.php'
    transfer.upload(staged, script)
    require(transfer.run(lambda ftp: read_remote(ftp, staged)) == script, 'Invalid unpacker')
    # Never print the private URL in public Actions logs.
    transfer.run(lambda ftp: ftp.rename(staged, page))
    browser = None
    try:
        if confirm is not None:
            print('Starting browser confirmation for', name, flush=True)
            try:
                browser = confirm(page, name, nonce)
            except OSError:
                print('::warning::Browser unavailable. Manual confirmation required.')
        if browser is None:
            manual_confirmation(name)
        last_status, stalled = b'0', 0
        for _ in range(120):
            transfer.sleep(10)
            status = transfer.run(lambda ftp: read_remote(ftp, prefix + 'progress.txt'))
            if status == ('ready-' + digest).encode():
                break
            require(status.isdigit(), 'Server failed to verify ZIP contents or previous release')
            stalled = stalled + 1 if status == last_status else 0
            last_status = status
            if browser is not None and (browser.poll() is not None or stalled >= 9):
                stop_browser(browser)
                browser = None
                print('::warning::Browser stopped. Manual confirmation required.')
                manual_confirmation(name)
            if status != b'0':
                print('Extraction and verification steps:', int(status), flush=True)
        else:
            raise RuntimeError('Browser confirmation or extraction timed out')
        require(browser is None or browser.poll() is None, 'Browser closed before switch')
        for temp in ('application.zip', 'manifest.json'):
            transfer.run(lambda ftp: ftp.delete(prefix + temp))
        require(transfer.run(lambda ftp: read_remote(ftp, guard)) == DENY, 'Protection changed')
        backup = prefix + 'rollback.php'
        transfer.upload(backup, controller(previous))
        require(transfer.run(lambda ftp: read_remote(ftp, backup)) == controller(previous),
                'Invalid rollback controller')
        yield  # The runner has verified the switch when execution resumes here.
        print('Checking live release before cleanup. Keeping rollback:', previous, flush=True)
        try:
            transfer.upload(prefix + 'switched.txt', nonce.encode())
            finished = wait_for_health(transfer, prefix, digest)
        except Exception as failure:
            # Never repeat the entire deployment or overwrite an unrelated release.
            try:
                replace_entry(transfer, backup, controller(name), controller(previous),
                              lambda ftp: verify_backup(ftp, previous))
            except Exception as error:
                raise RuntimeError(f'Rollback to {previous} unconfirmed. Check {ENTRY} manually.') from error
            raise RuntimeError(f'{failure}. Restored {previous} and verified {ENTRY}') from failure
        require(transfer.run(lambda ftp: read_remote(ftp, ENTRY)) == controller(name),
                'Live version changed after switch')
        if not finished:
            print('::warning::Health passed. Cleanup completion unknown. Check hosting.')
            return
        for temp in ('switched.txt', 'progress.txt', 'unpack.lock', 'rollback.php'):
            transfer.run(lambda ftp: ftp.delete(prefix + temp))
    finally:
        stop_browser(browser)
        try:
            transfer.run(lambda ftp: ftp.delete(page))
        except ftplib.all_errors:
            print('::warning::Could not remove temporary unpack page. Check hosting.')


def verify_backup(ftp, previous):
    require(read_remote(ftp, previous + '/.htaccess') == DENY, 'Backup protection changed')
    for path in ('bootstrap/app.php', 'vendor/autoload.php', 'routes/web.php',
                 'vendor/laravel/framework/src/Illuminate/Foundation/Application.php'):
        require(ftp.size(previous + '/' + path), 'Incomplete backup: ' + path)


def wait_for_health(transfer, prefix, digest):
    healthy = False
    for _ in range(24):
        transfer.sleep(10)
        try:
            status = transfer.run(lambda ftp: read_remote(ftp, prefix + 'progress.txt'))
        except ftplib.all_errors:
            if not healthy:
                raise
            break
        if status == b'healthy':
            healthy = True
        elif status == ('ready-' + digest).encode() and not healthy:
            continue
        elif result := re.fullmatch(rb'done-([0-9]+)-([0-9]+)', status):
            print('Removed releases:', int(result[1]), 'Unrecognized or protected:', int(result[2]))
            return True
        elif status in (b'skipped', b'cleanup-error'):
            print('::warning::Live check passed but cleanup was skipped or incomplete.')
            return True
        elif healthy:
            break
        elif status == b'failed':
            raise RuntimeError('Health check failed after switch')
        else:
            raise RuntimeError('Unexpected health status after switch')
    if not healthy:
        raise RuntimeError('Health check timed out after switch')
    return False


def stage(connect, out, name, before_switch=lambda: None, sleep=time.sleep, confirm=None):
    transfer = Transfer(connect, sleep)
    try:
        _stage(transfer, out, name, before_switch, confirm)
    finally:
        transfer.close()


def _stage(transfer, out, name, before_switch, confirm):
    entry = controller(name)
    with ZipFile(out / 'entry.zip') as z:
        require(z.namelist() == [ENTRY] and z.read(ENTRY) == entry, 'Wrong entry archive')
    previous = transfer.run(lambda ftp: read_remote(ftp, ENTRY))
    active = re.search(rb"/(release[0-9a-f-]+)/bootstrap/app.php", previous)
    require(active and controller(active[1].decode()) == previous, 'Unexpected live controller')
    require(previous != entry, 'Already active')
    data, manifest = package(out / 'application.zip', name)
    with unpack(transfer, name, data, manifest, active[1].decode(), confirm):
        candidate = name + '/next.php'
        transfer.upload(candidate, entry)
        print('Switching to:', name, flush=True)
        replace_entry(transfer, candidate, previous, entry, lambda ftp: before_switch())


def replace_entry(transfer, candidate, previous, entry, check):
    attempted = False

    def switch(ftp):
        nonlocal attempted
        # A lost RNTO reply can mean the switch already succeeded.
        if attempted and read_remote(ftp, ENTRY) == entry:
            return
        require(read_remote(ftp, candidate) == entry, 'Controller upload failed')
        check(ftp)
        require(read_remote(ftp, ENTRY) == previous, 'Live version changed during upload')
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
    confirm = start_browser if env.get('AUTO_CONFIRM') == 'true' else None
    stage(lambda: connect_ftps(env), out, name, check_main, confirm=confirm)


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
