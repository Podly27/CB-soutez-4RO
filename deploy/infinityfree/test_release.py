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
from unittest.mock import Mock
from zipfile import ZipFile

from release import DENY, ENTRY, build, controller, make_page, package, stage

NEW = 'releaseabcdef0-123-1'
OLD = 'release4c8a0121'


class Server:
    def __init__(self):
        self.files = {ENTRY: controller(OLD), '.env': b'keep', 'storage/app/file': b'keep'}
        self.dirs = set()
        self.close = Mock()
        self.connect = Mock(return_value=self)
        self.delays = []
        self.status = None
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
        assert target == ENTRY and self.files[target] == controller(OLD)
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
        self.assertEqual(server.files['.env'], b'keep')
        self.assertEqual(server.files['storage/app/file'], b'keep')
        with self.assertRaises(RuntimeError):
            server.deploy(self.out)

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
            if len(commands) == 2:
                server.files[command[5:]] = stream.read(1)
                raise ConnectionResetError()
            store(command, stream)

        server.storbinary = interrupt
        server.deploy(self.out)
        self.assertEqual(server.delays, [2])
        self.assertEqual(server.connect.call_count, 2)
        self.assertEqual(server.close.call_count, 2)
        self.assertEqual(commands[:3], ['STOR ' + NEW + '/' + p for p in
                                       ('.htaccess', 'application.zip', 'application.zip')])
        self.assertEqual(len(commands), 7)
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
            page.write_bytes(make_page(NEW, digest, manifest, int(time.time()) + 600))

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

    def test_refused_switch(self):
        server = Server()
        def deny(*args):
            raise OSError('rename refused')
        server.switch = deny
        with self.assertRaises(OSError):
            server.deploy(self.out)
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


if __name__ == '__main__':
    unittest.main()
