"""No hosting, real accounts, browser or secrets required."""
import json
import unittest
from unittest.mock import patch

from google_check import CAPTCHA_STEP, WAIT_STEP, link, prepare, wait
from open_google_check import targets, watch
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

    def test_browser_proof_is_independent_of_login(self):
        before = self.files.copy()
        google = prepare(self.client, NEW)
        digest = prepare(self.client, NEW, captcha=True)
        path = NEW + '/.4ro-recaptcha-check'
        self.files[path] = b'ok:' + self.files[path]
        wait(self.client, NEW, digest, captcha=True)
        self.assertNotIn(path, self.files)
        self.assertIn(self.path, self.files)
        wait(self.client, NEW, google)
        self.assertEqual(self.files, before)

    def test_failed_or_stale_browser_result_fails_and_is_removed(self):
        path = NEW + '/.4ro-recaptcha-check'
        for status in (b'failed:', b'ok:stale'):
            digest = prepare(self.client, NEW, captcha=True)
            self.files[path] = status + self.files[path]
            with self.assertRaises(RuntimeError):
                wait(self.client, NEW, digest, captcha=True)
            self.assertNotIn(path, self.files)

    def test_browser_check_helper_watches_both_jobs(self):
        login = dict(name='Google login (release attempt 1)', status='in_progress',
                     steps=[dict(name=WAIT_STEP, status='in_progress')])
        captcha = dict(name='reCAPTCHA (release attempt 1)', status='in_progress',
                       steps=[dict(name=CAPTCHA_STEP, status='pending')])
        run = dict(workflowName='InfinityFree', headBranch='main', event='workflow_dispatch',
                   headSha='abcdef0' + '1'*33, attempt=2, jobs=[login, captcha], status='in_progress')
        self.assertEqual(list(targets(run, '123')), [link(NEW)])
        captcha['steps'][0]['status'] = 'in_progress'
        self.assertEqual(list(targets(run, '123')), [link(NEW), link(NEW, True)])
        active = json.dumps(run).encode()
        with patch('open_google_check.subprocess.check_output', side_effect=[
            active, active, json.dumps(dict(run, status='completed')).encode()
        ]), patch('open_google_check.time.sleep'), patch('open_google_check.webbrowser.open_new_tab') as opened:
            watch('123')
            self.assertEqual([call.args[0] for call in opened.call_args_list], [link(NEW), link(NEW, True)])
        login['status'] = 'completed'
        self.assertEqual(list(targets(run, '123')), ['https://4ro.infinityfreeapp.com/message/check/' + NEW])

    def test_local_helper_opens_only_matching_live_step(self):
        step = dict(name=WAIT_STEP, status='pending')
        job = dict(name='Google login (release attempt 1)', status='in_progress', steps=[step])
        run = dict(workflowName='InfinityFree', headBranch='main', event='workflow_dispatch',
                   headSha='abcdef0' + '1'*33, attempt=1, jobs=[job], status='in_progress')
        self.assertIsNone(next(targets(run, '123'), None))
        step['status'] = 'in_progress'
        self.assertEqual(next(targets(run, '123'), None), link(NEW))
        # A check-only retry must still open the original publication.
        run['attempt'] = 2
        self.assertEqual(next(targets(run, '123'), None), link(NEW))
        job['name'] = 'guest'
        self.assertIsNone(next(targets(run, '123'), None))
        job['name'] = 'Google login (release attempt 2)'
        self.assertEqual(next(targets(run, '123'), None), link('releaseabcdef0-123-2'))
        run['headBranch'] = 'other'
        with self.assertRaises(SystemExit):
            next(targets(run, '123'), None)


if __name__ == '__main__':
    unittest.main()
