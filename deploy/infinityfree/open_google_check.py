"""Local opt-in helper. Watches one existing run and opens only the fixed 4RO origin."""
import json
import re
import subprocess
import sys
import time
import webbrowser

from google_check import CAPTCHA_STEP, WAIT_STEP, link, release_name


def targets(run, run_id):
    if (run['workflowName'] != 'InfinityFree' or run['headBranch'] != 'main'
            or run['event'] != 'workflow_dispatch'):
        raise SystemExit('Not an InfinityFree deployment on main.')
    for job in run['jobs']:
        published = re.fullmatch(r'(Google login|reCAPTCHA) \(release attempt ([1-9][0-9]*)\)', job['name'])
        if not published or job['status'] != 'in_progress':
            continue
        captcha = published[1] == 'reCAPTCHA'
        expected = CAPTCHA_STEP if captcha else WAIT_STEP
        if any(step['name'] == expected and step['status'] == 'in_progress' for step in job['steps']):
            yield link(release_name(run['headSha'], run_id, published[2]), captcha)


def watch(run_id):
    opened = set()
    for _ in range(420):
        info = json.loads(subprocess.check_output([
            'gh', 'run', 'view', run_id, '--repo', 'Podly27/CB-soutez-4RO',
            '--json', 'workflowName,headBranch,headSha,event,attempt,jobs,status',
        ]))
        if info['status'] == 'completed':
            print('Workflow finished. Check results in GitHub Actions.')
            return
        for url in targets(info, run_id):
            if url not in opened:
                if not webbrowser.open_new_tab(url):
                    raise SystemExit('Open manually: ' + url)
                opened.add(url)
                print('Opened browser check. Watching for the other independent check.', flush=True)
        time.sleep(10)
    raise SystemExit('Timed out watching workflow.')


if __name__ == '__main__':
    if len(sys.argv) != 2 or not sys.argv[1].isdigit():
        raise SystemExit('Usage: python3 deploy/infinityfree/open_google_check.py RUN_ID')
    watch(sys.argv[1])
