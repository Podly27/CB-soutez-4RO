"""Offline checks with the real production dependencies and an in-memory FTP server."""
import ftplib
import hashlib
import json
import re
import time
from pathlib import Path
import ssl
import subprocess
import tempfile
import unittest
from unittest.mock import Mock, patch
from zipfile import ZipFile

from release import DENY, ENTRY, build, controller, make_page, package, stage

NEW = 'releaseabcdef0-123-1'
OLD = 'release4c8a0121'


def fixture_release(root, name):
    folder = root / name
    folder.mkdir()
    (folder / '.htaccess').write_bytes(DENY)
    paths = ['bootstrap/app.php', 'vendor/autoload.php', 'routes/web.php',
             'vendor/laravel/framework/src/Illuminate/Foundation/Application.php',
             'vendor/symfony/Session/Storage/Handler.php']
    for path in paths:
        (folder / path).parent.mkdir(parents=True, exist_ok=True)
        (folder / path).write_text('fixture')
    (folder / '.4ro-release.json').write_text(json.dumps({'release': name, 'files': paths}))
    (folder / '.4ro-healthy').write_text(name)
    return folder

HEALTH = b'function healthyRelease(string $release = LIVE): bool {'


class Server:
    def __init__(self):
        self.files = {ENTRY: controller(OLD), '.env': b'keep', 'storage/app/file': b'keep'}
        self.files[OLD + '/.htaccess'] = DENY
        for path in ('bootstrap/app.php', 'vendor/autoload.php', 'routes/web.php',
                     'vendor/laravel/framework/src/Illuminate/Foundation/Application.php'):
            self.files[OLD + '/' + path] = b'fixture'
        self.dirs = set()
        self.close = Mock()
        self.connect = Mock(return_value=self)
        self.delays = []
        self.status = None
        self.final_status = b"done-1-0"
        self.switch = self.activate

    def deploy(self, out, before_switch=lambda: None):
        stage(self.connect, out, NEW, before_switch, sleep=lambda seconds: self.delays.append(seconds) if seconds != 10 else None)

    def mkd(self, path):
        assert path.startswith(NEW) and path not in self.dirs
        self.dirs.add(path)

    def storbinary(self, command, stream):
        path = command.split(' ', 1)[1]
        assert path.startswith(NEW + '/') and str(Path(path).parent) in self.dirs
        self.files[path] = stream.read()
        if path == NEW + '/switched.txt':
            assert self.files[ENTRY] == controller(NEW)
            if self.final_status is not None:
                self.files[NEW + '/progress.txt'] = self.final_status

    def retrbinary(self, command, write):
        write(self.files[command.split(' ', 1)[1]])

    def size(self, path):
        return len(self.files[path])

    def delete(self, path):
        assert path.startswith(('unpack-', NEW + '/'))
        del self.files[path]

    def rename(self, source, target):
        if target == ENTRY:
            return self.switch(source, target)
        assert source == NEW + '/prepare.php' and re.fullmatch(r'unpack-[a-f0-9]{40}[.]php', target)
        self.files[target] = self.files.pop(source)
        digest = hashlib.sha256(self.files[NEW + '/application.zip']).hexdigest()
        self.files[NEW + '/progress.txt'] = self.status or ('ready-' + digest).encode()
        self.files[NEW + '/unpack.lock'] = b''

    def activate(self, source, target):
        expected = NEW if source == NEW + '/rollback.php' else OLD
        assert target == ENTRY and self.files[target] == controller(expected)
        self.files[target] = self.files.pop(source)


class ReleaseTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        tmp = tempfile.TemporaryDirectory()
        cls.addClassCleanup(tmp.cleanup)
        cls.out = Path(tmp.name)
        build(cls.out, NEW)

    def test_package(self):
        with ZipFile(self.out / 'application.zip') as z:
            for n in z.namelist():
                self.assertIn(n.split('/')[1], {'.htaccess', 'app', 'bootstrap', 'config', 'database',
                                                'resources', 'routes', 'vendor', 'composer.json', 'composer.lock'})
                self.assertNotIn('/.env', n)
            z.extractall(self.out)
        with ZipFile(self.out / 'entry.zip') as z:
            z.extractall(self.out)
        root = self.out
        (root / '.env').write_text('APP_ENV=production\nGOOGLE_REDIRECT_URI=http://example.invalid\n')
        for d in ['storage/framework/views', 'storage/logs']:
            (root / d).mkdir(parents=True)
        # Exercise the packaged bootstrap without making an HTTP request or opening a DB.
        script = (root / ENTRY).read_text().split('$app->handleRequest')[0]
        script += """
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
if (storage_path() !== $root.'/storage' || public_path() !== $root.'/public'
    || $app->environmentPath() !== $root || !str_starts_with($app->version(), '13.')
    || config('services.google.redirect') !== 'https://4ro.infinityfreeapp.com/auth/google/callback') exit(1);
"""
        check = root / 'public/check.php'
        check.write_text(script)
        subprocess.run(['php', str(check)], cwd=root, check=True)

    def test_publish(self):
        server = Server()
        server.deploy(self.out)
        self.assertEqual(server.files[ENTRY], controller(NEW))
        self.assertNotIn(NEW + '/rollback.php', server.files)
        self.assertEqual(server.files['.env'], b'keep')
        self.assertEqual(server.files['storage/app/file'], b'keep')
        with self.assertRaises(RuntimeError):
            server.deploy(self.out)

    def test_browser_lifetime(self):
        for status in (b'done-1-0', b'failed'):
            server = Server()
            server.final_status = status
            child = Mock()
            child.poll.return_value = None
            confirm = Mock(return_value=child)

            def before_switch():
                child.stdin.close.assert_not_called()

            def run():
                stage(server.connect, self.out, NEW, before_switch, sleep=lambda _: None, confirm=confirm)

            if status == b'failed':
                with self.assertRaisesRegex(RuntimeError, 'Restored ' + OLD):
                    run()
            else:
                run()
            confirm.assert_called_once()
            page, release, nonce = confirm.call_args.args
            self.assertRegex(page, r'^unpack-[a-f0-9]{40}[.]php$')
            self.assertEqual(release, NEW)
            self.assertRegex(nonce, r'^[a-f0-9]{48}$')
            child.stdin.close.assert_called_once()
            self.assertNotIn(page, server.files)

    def test_browser_blocked_without_confirmation(self):
        stalled = Mock()
        stalled.poll.return_value = None
        for confirm in (Mock(side_effect=OSError()), Mock(return_value=Mock()), Mock(return_value=stalled)):
            server = Server()
            server.status = b'0'
            with self.assertRaisesRegex(RuntimeError, 'timed out'):
                with patch("builtins.print"):
                    stage(server.connect, self.out, NEW, sleep=lambda _: None, confirm=confirm)
            self.assertEqual(server.files[ENTRY], controller(OLD))
            self.assertNotIn(NEW + '/switched.txt', server.files)
            confirm.assert_called_once()
        stalled.stdin.close.assert_called_once()

    def test_interrupted_upload(self):
        server = Server()
        server.size = lambda path: -1
        with self.assertRaisesRegex(RuntimeError, 'Size mismatch'):
            server.deploy(self.out)
        self.assertEqual(server.files[ENTRY], controller(OLD))
        self.assertEqual(server.delays, [2, 4, 8, 16, 32])
        self.assertEqual(server.connect.call_count, 6)

    def test_reset_mid_file(self):
        server = Server()
        commands = []
        store = server.storbinary

        def interrupt(command, stream):
            commands.append(command)
            if len(commands) == 3:
                server.files[command[5:]] = stream.read(1)
                raise ConnectionResetError()
            store(command, stream)

        server.storbinary = interrupt
        server.deploy(self.out)
        self.assertEqual(server.delays, [2])
        self.assertEqual(server.connect.call_count, 2)
        self.assertEqual(server.close.call_count, 2)
        self.assertEqual(commands[:4], ['STOR ' + NEW + '/' + p for p in
                                       ('.htaccess', '.4ro-release.json', 'application.zip', 'application.zip')])
        self.assertEqual(len(commands), 10)
        self.assertFalse(any(n.endswith('.zip') for n in server.files))

    def test_browser_unpack(self):
        data, manifest = package(self.out / 'application.zip', NEW)
        digest = hashlib.sha256(data).hexdigest()
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp) / NEW
            root.mkdir()
            (root / '.htaccess').write_bytes(DENY)
            (root / 'application.zip').write_bytes(data)
            (root / 'manifest.json').write_bytes(manifest)
            state = root / 'progress.txt'
            state.write_text('0')
            page = Path(tmp) / 'unpack.php'
            page.write_bytes(make_page(NEW, digest, manifest, int(time.time()) + 600, OLD, 'abcdef'))

            def request(method, nonce=''):
                return subprocess.check_output(['php', '-r',
                    "$_SERVER['REQUEST_METHOD']=$argv[1]; $_POST['confirm']=$argv[2]; require 'unpack.php';",
                    method, nonce], cwd=tmp).decode()

            nonce = re.search('name="confirm" value="([a-f0-9]+)"', request('GET'))[1]
            request('POST', 'wrong')
            self.assertEqual(state.read_text(), '0')
            (root / 'application.zip').write_bytes(data[:-1])
            request('POST', nonce)
            self.assertEqual(state.read_text(), 'failed')
            self.assertFalse((root / 'app').exists())
            (root / 'application.zip').write_bytes(data)
            state.write_text('0')
            for _ in range(80):
                request('POST', nonce)
                if not state.read_text().isdigit():
                    break
            # A missing previous release must block the switch.
            self.assertEqual(state.read_text(), 'failed')
            fixture_release(Path(tmp), OLD)
            page.write_bytes(page.read_bytes().replace(HEALTH, HEALTH + b' return $release === PREVIOUS;'))
            state.write_text(str(2 * len(json.loads(manifest))))
            request('POST', nonce)
            self.assertEqual(state.read_text(), 'ready-' + digest)
            with ZipFile(self.out / 'application.zip') as archive:
                for path in archive.namelist():
                    self.assertEqual((Path(tmp) / path).read_bytes(), archive.read(path))
            rows = json.loads(manifest)
            (root / rows[0][0]).write_bytes(b'damaged')
            state.write_text(str(len(rows)))
            request('POST', nonce)
            self.assertEqual(state.read_text(), 'failed')
            self.assertFalse((Path(tmp) / ENTRY).exists())

    def test_no_confirmation(self):
        server = Server()
        server.status = b'0'
        with self.assertRaisesRegex(RuntimeError, 'timed out'):
            server.deploy(self.out)
        self.assertEqual(server.files[ENTRY], controller(OLD))
        self.assertFalse(any(n.startswith('unpack-') for n in server.files))

    def test_failed_verification(self):
        server = Server()
        server.status = b'failed'
        with self.assertRaisesRegex(RuntimeError, 'failed to verify'):
            server.deploy(self.out)
        self.assertEqual(server.files[ENTRY], controller(OLD))

    def test_unsafe_zip(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / 'bad.zip'
            path.write_bytes((self.out / 'application.zip').read_bytes())
            with ZipFile(path, 'a') as z:
                z.writestr(NEW + '/app/../../public/index.php', 'bad')
            with self.assertRaisesRegex(RuntimeError, 'Unsafe archive path'):
                package(path, NEW)

    def test_temporary_login_failure(self):
        server = Server()
        server.connect.side_effect = [ftplib.error_temp('421 unavailable'), server]
        server.deploy(self.out)
        self.assertEqual(server.delays, [2])
        self.assertEqual(server.files[ENTRY], controller(NEW))

    def test_permanent_failure(self):
        for error in (ftplib.error_perm('530 denied'), ssl.SSLCertVerificationError()):
            server = Server()
            server.connect.side_effect = error
            with self.assertRaises(type(error)):
                server.deploy(self.out)
            self.assertEqual(server.delays, [])
            self.assertFalse(server.dirs)

    def test_lost_rename_reply(self):
        server = Server()
        rename = server.switch

        def lost_reply(source, target):
            rename(source, target)
            raise EOFError()

        server.switch = Mock(side_effect=lost_reply)
        server.deploy(self.out)
        server.switch.assert_called_once()
        self.assertEqual(server.files[ENTRY], controller(NEW))

    def test_recheck_main_after_failed_rename(self):
        server = Server()
        server.switch = Mock(side_effect=TimeoutError())
        check = Mock(side_effect=[None, RuntimeError('main moved')])
        with self.assertRaisesRegex(RuntimeError, 'main moved'):
            server.deploy(self.out, check)
        server.switch.assert_called_once()
        self.assertEqual(server.files[ENTRY], controller(OLD))

    def test_post_switch_health_failure(self):
        for status in (b'failed', None, b'unexpected'):
            with self.subTest(status=status):
                server = Server()
                server.final_status = status
                with self.assertRaisesRegex(RuntimeError, 'Restored ' + OLD):
                    server.deploy(self.out)
                self.assertEqual(server.files[ENTRY], controller(OLD))
                self.assertEqual(server.files['.env'], b'keep')
                self.assertEqual(server.files['storage/app/file'], b'keep')
                self.assertFalse(any(n.startswith('unpack-') for n in server.files))

    def test_lost_rollback_reply(self):
        server = Server()
        server.final_status = b'failed'

        def lost_reply(source, target):
            server.activate(source, target)
            if source.endswith('/rollback.php'):
                raise EOFError()

        server.switch = Mock(side_effect=lost_reply)
        with self.assertRaisesRegex(RuntimeError, 'Restored ' + OLD):
            server.deploy(self.out)
        self.assertEqual(server.switch.call_count, 2)
        self.assertEqual(server.files[ENTRY], controller(OLD))

    def test_unsafe_rollback_refused(self):
        for path in (ENTRY, NEW + '/rollback.php', OLD + '/vendor/autoload.php', OLD + '/.htaccess'):
            with self.subTest(path=path):
                server = Server()
                server.final_status = b'failed'

                store = server.storbinary

                def change_after_switch(command, stream):
                    store(command, stream)
                    if command.endswith('/switched.txt'):
                        server.files[path] = controller('release1234567') if path == ENTRY else b''

                server.storbinary = change_after_switch
                server.switch = Mock(wraps=server.activate)
                with self.assertRaisesRegex(RuntimeError, 'unconfirmed'):
                    server.deploy(self.out)
                server.switch.assert_called_once()
                self.assertEqual(server.files[ENTRY], controller('release1234567' if path == ENTRY else NEW))

    def test_cleanup_problems_keep_healthy_release(self):
        for status in (b'healthy', b'skipped', b'cleanup-error'):
            server = Server()
            server.final_status = status
            server.deploy(self.out)
            self.assertEqual(server.files[ENTRY], controller(NEW))

    def test_refused_switch(self):
        server = Server()
        def deny(*args):
            raise OSError('rename refused')
        server.switch = deny
        with self.assertRaises(OSError):
            server.deploy(self.out)
        self.assertNotIn(NEW + '/switched.txt', server.files)
        self.assertEqual(server.files[ENTRY], controller(OLD))

    def test_concurrent_switch(self):
        server = Server()
        def another_deploy():
            server.files[ENTRY] = controller('release1234567')
        with self.assertRaisesRegex(RuntimeError, 'Live version changed'):
            server.deploy(self.out, another_deploy)
        self.assertEqual(server.files[ENTRY], controller('release1234567'))

    def test_unexpected_controller(self):
        server = Server()
        server.files[ENTRY] = b'other site'
        with self.assertRaises(RuntimeError):
            server.deploy(self.out)
        self.assertFalse(server.dirs)



class CleanupTest(unittest.TestCase):
    """Run the exact generated PHP page on isolated synthetic releases."""

    previous = 'releaseab12cde-121-1'
    old = 'release1234567-120-1'

    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        (self.root / 'public').mkdir()
        (self.root / ENTRY).write_bytes(controller(NEW))
        (self.root / '.env').write_text('keep')
        (self.root / 'storage').mkdir()
        (self.root / 'storage/data').write_text('keep')
        self.active = self.release(NEW)
        self.backup = self.release(self.previous)
        self.stale = self.release(self.old)
        self.state = self.active / 'progress.txt'
        self.state.write_text('ready-digest')
        self.signal = self.active / 'switched.txt'
        self.signal.write_text('nonce')

    def release(self, name):
        return fixture_release(self.root, name)

    def request(self, healthy=True):
        page = make_page(NEW, 'digest', b'[]', int(time.time()) + 600, self.previous, 'nonce')
        # Stub the Laravel kernel only. Exercise the real gating and deletion code.
        page = page.replace(HEALTH, HEALTH + b' return ' +
                            (b'true' if healthy else b'false') + b';')
        (self.root / 'unpack.php').write_bytes(page)
        subprocess.check_output(['php', '-r',
            "$_SERVER['REQUEST_METHOD']='POST'; $_POST['confirm']='nonce'; require 'unpack.php';"],
            cwd=self.root)
        self.assertEqual((self.root / '.env').read_text(), 'keep')
        self.assertEqual((self.root / 'storage/data').read_text(), 'keep')
        self.assertTrue(self.active.is_dir())
        self.assertTrue(self.backup.is_dir())
        return self.state.read_text()

    def test_keep_actual_rollback_and_newer_attempts(self):
        newer = self.release('release1234567-123-2')
        interrupted = self.release('releaseabcdef0-122-1')
        (interrupted / '.4ro-healthy').unlink()
        (interrupted / 'bootstrap/app.php').unlink()
        (interrupted / 'application.zip').write_bytes(b'partial')
        self.assertEqual(self.request(), 'done-2-0')
        self.assertFalse(self.stale.exists())
        self.assertFalse(interrupted.exists())
        self.assertTrue(newer.is_dir())
        self.assertTrue((self.backup / 'vendor/autoload.php').is_file())
        self.assertEqual((self.root / ENTRY).read_bytes(), controller(NEW))

    def test_unknown_files_links_and_unmanaged_names_are_untouched(self):
        (self.stale / 'app').mkdir()
        (self.stale / 'app/extra.txt').write_text('keep')
        linked = self.release('release1234567-119-1')
        (linked / 'vendor/data').symlink_to(self.root / 'storage')
        (self.root / 'release1234567-118-1').symlink_to(self.backup)
        unmanaged = self.release('release1234567-117-1')
        (unmanaged / '.4ro-release.json').unlink()
        secret = self.release('release1234567-116-1')
        (secret / '.env').write_text('keep')
        other = self.release('release1234567-115-1-copy')
        self.assertEqual(self.request(), 'done-0-5')
        for folder in [self.stale, linked, unmanaged, secret, other]:
            self.assertTrue((folder / 'bootstrap/app.php').is_file())

    def test_no_switch_confirmation(self):
        self.signal.unlink()
        self.assertEqual(self.request(), 'ready-digest')
        self.assertTrue(self.stale.exists())

    def test_health_failure(self):
        (self.active / '.4ro-healthy').unlink()
        self.assertEqual(self.request(False), 'failed')
        self.assertFalse((self.active / '.4ro-healthy').exists())
        self.assertTrue(self.stale.exists())

    def test_unconfirmed_rollback(self):
        (self.backup / '.4ro-healthy').unlink()
        self.assertEqual(self.request(), 'skipped')
        self.assertTrue(self.stale.exists())

    def test_incomplete_rollback(self):
        (self.backup / 'vendor/autoload.php').unlink()
        self.assertEqual(self.request(), 'skipped')
        self.assertTrue(self.stale.exists())

    def test_live_changed(self):
        (self.root / ENTRY).write_bytes(controller(self.old))
        self.assertEqual(self.request(), 'failed')
        self.assertTrue(self.stale.exists())


if __name__ == '__main__':
    unittest.main()
