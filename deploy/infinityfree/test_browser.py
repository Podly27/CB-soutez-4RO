"""Loopback only. Exercise the generated page with Chrome, no FTPS or production credentials."""
import hashlib
import json
from pathlib import Path
import socket
import subprocess
import tempfile
import time
import unittest
import zlib

from release import ENTRY, controller, make_page, start_browser, stop_browser
from test_release import NEW, OLD, HEALTH, fixture_release

PAGE = 'unpack-' + 'a' * 40 + '.php'
NONCE = 'b' * 48


class BrowserTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        root = self.root = Path(tmp.name)
        (root / 'public').mkdir()
        (root / ENTRY).write_bytes(controller(OLD))
        fixture_release(root, OLD)
        folder = fixture_release(root, NEW)
        (folder / '.4ro-healthy').unlink()
        # More than one extraction batch. Use the same raw streams as the ZIP reader.
        raw = b'fixture'
        data = zlib.compress(raw)[2:-4]
        rows = [[f'app/file{i}', 0, len(data), len(raw), hashlib.sha256(raw).hexdigest()]
                for i in range(501)]
        manifest = json.dumps(rows).encode()
        digest = hashlib.sha256(data).hexdigest()
        self.ready = 'ready-' + digest
        (folder / 'application.zip').write_bytes(data)
        (folder / 'manifest.json').write_bytes(manifest)
        self.state = folder / 'progress.txt'
        self.state.write_text('0')
        page = make_page(NEW, digest, manifest, int(time.time()) + 120, OLD, NONCE)
        (root / PAGE).write_bytes(page.replace(HEALTH, HEALTH + b' return true;'))
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            addr = sock.getsockname()
        self.origin = 'http://127.0.0.1:' + str(addr[1])
        server = subprocess.Popen(['php', '-S', self.origin[7:], '-t', str(root)],
                                  stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        self.addCleanup(server.wait, timeout=5)
        self.addCleanup(server.terminate)
        for _ in range(100):
            try:
                socket.create_connection(addr, timeout=1).close()
                return
            except OSError:
                time.sleep(.05)
        self.fail('PHP fixture unavailable')

    def launch(self, nonce):
        self.child = start_browser(PAGE, NEW, nonce, self.origin)
        self.addCleanup(stop_browser, self.child)

    def wait_for(self, expected):
        for _ in range(300):
            if self.state.read_text() == expected:
                return
            self.assertIsNone(self.child.poll(), 'Browser stopped unexpectedly')
            time.sleep(.1)
        self.fail('Unexpected progress: ' + self.state.read_text())

    def test_confirm_and_wait_for_switch(self):
        self.launch(NONCE)
        self.wait_for(self.ready)
        self.assertEqual((self.root / ENTRY).read_bytes(), controller(OLD))
        (self.root / ENTRY).write_bytes(controller(NEW))
        (self.root / NEW / 'switched.txt').write_text(NONCE)
        self.wait_for('done-0-0')
        self.assertEqual((self.root / NEW / '.4ro-healthy').read_text(), NEW)
        self.assertTrue((self.root / OLD).is_dir())

    def test_wrong_nonce_never_submits(self):
        self.launch('c' * 48)
        self.assertNotEqual(self.child.wait(timeout=45), 0)
        self.assertFalse((self.root / NEW / 'unpack.lock').exists())
        self.assertEqual(self.state.read_text(), '0')


if __name__ == '__main__':
    unittest.main()
