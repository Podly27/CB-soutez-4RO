"""Local opt-in helper. Watches one existing run and opens only the fixed 4RO origin."""
import json
import re
import subprocess
import sys
import time
import webbrowser

from google_check import WAIT_STEP, link, release_name


def target(run, run_id):
    if (run['workflowName'] != 'InfinityFree' or run['headBranch'] != 'main'
            or run['event'] != 'workflow_dispatch' or run['status'] == 'completed'):
        raise SystemExit('Not an active InfinityFree deployment on main.')
    for job in run['jobs']:
        published = re.fullmatch(r'Google login \(release attempt ([1-9][0-9]*)\)', job['name'])
        if published and job['status'] == 'in_progress':
            if any(step['name'] == WAIT_STEP and step['status'] == 'in_progress' for step in job['steps']):
                return link(release_name(run['headSha'], run_id, published[1]))


if __name__ == '__main__':
    if len(sys.argv) != 2 or not sys.argv[1].isdigit():
        raise SystemExit('Usage: python3 deploy/infinityfree/open_google_check.py RUN_ID')
    for _ in range(240):
        info = subprocess.check_output([
            'gh', 'run', 'view', sys.argv[1], '--repo', 'Podly27/CB-soutez-4RO',
            '--json', 'workflowName,headBranch,headSha,event,attempt,jobs,status',
        ])
        url = target(json.loads(info), sys.argv[1])
        if url:
            if not webbrowser.open_new_tab(url):
                raise SystemExit('Open manually: ' + url)
            print('Browser opened. Check the result in GitHub Actions.')
            break
        time.sleep(10)
    else:
        raise SystemExit('Timed out waiting for the login step.')
