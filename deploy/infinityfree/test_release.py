"""Offline checks with the real production dependencies and an in-memory FTP server."""
import ftplib
from pathlib import Path
import ssl
import subprocess
import tempfile
import unittest
from unittest.mock import Mock
from zipfile import ZipFile

from release import ENTRY, build, controller, stage

NEW = 'releaseabcdef0-123-1'
OLD = 'release4c8a0121'


class Server:
    def __init__(self):
        self.files = {ENTRY: controller(OLD), '.env': b'keep', 'storage/app/file': b'keep'}
        self.dirs = set()
        self.close = Mock()
        self.connect = Mock(return_value=self)
        self.delays = []

    def deploy(self, out, before_switch=lambda: None):
        stage(self.connect, out, NEW, before_switch, sleep=self.delays.append)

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

    def rename(self, source, target):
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
        with ZipFile(self.out / 'application.zip') as archive:
            paths = archive.namelist()
            self.assertEqual(commands[:3], ['STOR ' + p for p in (paths[0], paths[1], paths[1])])
            self.assertEqual(server.files[paths[1]], archive.read(paths[1]))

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
        rename = server.rename

        def lost_reply(source, target):
            rename(source, target)
            raise EOFError()

        server.rename = Mock(side_effect=lost_reply)
        server.deploy(self.out)
        server.rename.assert_called_once()
        self.assertEqual(server.files[ENTRY], controller(NEW))

    def test_recheck_main_after_failed_rename(self):
        server = Server()
        server.rename = Mock(side_effect=TimeoutError())
        check = Mock(side_effect=[None, RuntimeError('main moved')])
        with self.assertRaisesRegex(RuntimeError, 'main moved'):
            server.deploy(self.out, check)
        server.rename.assert_called_once()
        self.assertEqual(server.files[ENTRY], controller(OLD))

    def test_refused_switch(self):
        server = Server()
        def deny(*args):
            raise OSError('rename refused')
        server.rename = deny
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
