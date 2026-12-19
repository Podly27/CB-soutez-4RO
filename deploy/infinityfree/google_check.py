"""One short-lived challenge inside the protected release, never Google credentials."""
import argparse
import hashlib
import os
import re
import secrets
import time
from pathlib import Path

from release import DENY, ENTRY, Transfer, connect_ftps, controller, read_remote, require

WAIT_STEP = 'Wait for read-only Google login'


def release_name(sha, run, attempt):
    require(re.fullmatch('[a-f0-9]{40}', sha) and re.fullmatch('[1-9][0-9]*', str(run))
            and re.fullmatch('[1-9][0-9]*', str(attempt)), 'Invalid deployment ID')
    return f'release{sha[:7]}-{run}-{attempt}'


def link(name):
    return 'https://4ro.infinityfreeapp.com/auth/google/check/' + name


def verify_live(transfer, name):
    def check(ftp):
        require(read_remote(ftp, ENTRY) == controller(name), 'Active release changed')
        require(read_remote(ftp, name + '/.htaccess') == DENY, 'Release not protected')
        require(read_remote(ftp, name + '/.4ro-healthy') == name.encode(), 'Release not healthy')
    transfer.run(check)


def prepare(transfer, name):
    verify_live(transfer, name)
    ticket = f'{name}:{int(time.time()) + 600}:{secrets.token_hex(32)}'.encode()
    path = name + '/.4ro-google-check'
    transfer.upload(path, ticket)
    require(transfer.run(lambda ftp: read_remote(ftp, path)) == ticket, 'Challenge upload failed')
    print('Open in a browser signed into Google as a 4RO admin within ten minutes:', link(name))
    return hashlib.sha256(ticket).hexdigest()


def wait(transfer, name, digest):
    path = name + '/.4ro-google-check'
    try:
        verify_live(transfer, name)
        while True:
            data = transfer.run(lambda ftp: read_remote(ftp, path))
            ticket = data.removeprefix(b'ok:')
            require(hashlib.sha256(ticket).hexdigest() == digest and ticket.startswith(name.encode() + b':'),
                    'Unexpected Google check result')
            require(time.time() < int(ticket.split(b':')[1]), 'Google login not confirmed before timeout')
            if data == b'ok:' + ticket:
                verify_live(transfer, name)
                print('Google OAuth callback, read-only database and admin session verified.')
                return
            transfer.sleep(10)
    finally:
        transfer.run(lambda ftp: ftp.delete(path))


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('mode', choices=['prepare', 'wait'])
    mode = parser.parse_args().mode
    env = os.environ
    require(env['FTP_SERVER_DIR'].strip('/') == 'htdocs', 'Unexpected web root')
    # Retrying a check increments GITHUB_RUN_ATTEMPT without publishing a ZIP.
    release = release_name(env['GITHUB_SHA'], env['GITHUB_RUN_ID'], env['PUBLISHED_ATTEMPT'])
    client = Transfer(lambda: connect_ftps(env), time.sleep)
    try:
        if mode == 'prepare':
            result = prepare(client, release)
            Path(env['GITHUB_OUTPUT']).write_text('digest=' + result + '\n')
        else:
            wait(client, release, env['CHECK_DIGEST'])
    finally:
        client.close()
