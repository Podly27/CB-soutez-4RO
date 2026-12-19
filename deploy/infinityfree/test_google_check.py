"""No hosting, real accounts, browser or secrets required."""
import unittest
from unittest.mock import patch

from google_check import WAIT_STEP, link, prepare, wait
from open_google_check import target
from release import DENY, ENTRY, Transfer, controller
from test_release import NEW, OLD, Server


class CheckTest(unittest.TestCase):
    def setUp(self):
        output = patch('builtins.print')
        output.start()
        self.addCleanup(output.stop)
        self.server = Server()
        self.server.dirs.add(NEW)
        self.files = self.server.files
        self.files[ENTRY] = controller(NEW)
        self.files[NEW + '/.htaccess'] = DENY
        self.files[NEW + '/.4ro-healthy'] = NEW.encode()
        self.path = NEW + '/.4ro-google-check'
        self.client = Transfer(self.server.connect, self.confirm)

    def confirm(self, delay):
        self.files[self.path] = b'ok:' + self.files[self.path]

    def test_confirm_then_cleanup(self):
        before = self.files.copy()
        digest = prepare(self.client, NEW)
        wait(self.client, NEW, digest)
        self.assertEqual(self.files, before)

    def test_timeout_is_not_success(self):
        digest = prepare(self.client, NEW)
        with patch('google_check.time.time', return_value=9999999999), self.assertRaises(RuntimeError):
            wait(self.client, NEW, digest)
        self.assertNotIn(self.path, self.files)

    def test_stale_proof_rejected(self):
        digest = prepare(self.client, NEW)
        self.files[self.path] = b'ok:stale'
        with self.assertRaises(RuntimeError):
            wait(self.client, NEW, digest)
        self.assertNotIn(self.path, self.files)

    def test_rollback_rejected(self):
        digest = prepare(self.client, NEW)
        self.confirm(0)
        self.files[ENTRY] = controller(OLD)
        with self.assertRaises(RuntimeError):
            wait(self.client, NEW, digest)
        self.assertNotIn(self.path, self.files)

    def test_missing_protection(self):
        self.files[NEW + '/.htaccess'] = b''
        with self.assertRaises(RuntimeError):
            prepare(self.client, NEW)
        self.assertNotIn(self.path, self.files)

    def test_local_helper_opens_only_matching_live_step(self):
        step = dict(name=WAIT_STEP, status='pending')
        job = dict(name='Google login (release attempt 1)', status='in_progress', steps=[step])
        run = dict(workflowName='InfinityFree', headBranch='main', event='workflow_dispatch',
                   headSha='abcdef0' + '1'*33, attempt=1, jobs=[job], status='in_progress')
        self.assertIsNone(target(run, '123'))
        step['status'] = 'in_progress'
        self.assertEqual(target(run, '123'), link(NEW))
        # A check-only retry must still open the original publication.
        run['attempt'] = 2
        self.assertEqual(target(run, '123'), link(NEW))
        job['name'] = 'guest'
        self.assertIsNone(target(run, '123'))
        job['name'] = 'Google login (release attempt 2)'
        self.assertEqual(target(run, '123'), link('releaseabcdef0-123-2'))
        run['headBranch'] = 'other'
        with self.assertRaises(SystemExit):
            target(run, '123')


if __name__ == '__main__':
    unittest.main()
