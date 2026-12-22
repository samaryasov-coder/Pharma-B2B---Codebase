#!/usr/bin/env python3
from pathlib import Path
import argparse
import hashlib
import json
import stat
import paramiko

ROOT = Path(__file__).resolve().parents[1]
LOCAL_PREFIX = ROOT / 'wa-apps/pb2b'
CONFIG_PATH = Path(__file__).with_name('sftp.json')
SKIP_NAMES = {'.DS_Store', '.git', '.vscode', '.cursor', '.agents', 'AGENTS.md'}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--only')
    args = parser.parse_args()
    config = json.loads(CONFIG_PATH.read_text())
    remote = config['remotePath'].rstrip('/')
    if config['host'] != '185.225.201.214' or remote != '/pharmab2b-ivan/wa-apps/pb2b':
        raise RuntimeError('Unexpected deployment target')
    client = paramiko.SSHClient()
    client.load_host_keys(str(Path.home() / "Desktop/доступы/pharma_b2b/known_hosts"))
    client.set_missing_host_key_policy(paramiko.RejectPolicy())
    client.connect(config['host'], port=config['port'], username=config['username'], password=config['password'], look_for_keys=False, allow_agent=False, timeout=20)
    uploaded = 0
    checked = 0
    try:
        with client.open_sftp() as sftp:
            sftp.stat(remote)
            for path in sorted(LOCAL_PREFIX.rglob('*')):
                rel = path.relative_to(LOCAL_PREFIX)
                if any(part in SKIP_NAMES for part in rel.parts) or not path.is_file() or path.is_symlink():
                    continue
                if args.only and rel.as_posix() != args.only:
                    continue
                target = remote + '/' + rel.as_posix()
                content = path.read_bytes()
                expected = hashlib.sha256(content).digest()
                try:
                    with sftp.open(target, 'rb') as handle:
                        actual = hashlib.sha256(handle.read()).digest()
                except FileNotFoundError:
                    actual = None
                if actual != expected:
                    current = ''
                    for part in str(Path(target).parent).strip('/').split('/'):
                        current += '/' + part
                        try:
                            if not stat.S_ISDIR(sftp.stat(current).st_mode):
                                raise RuntimeError('Expected directory: ' + current)
                        except FileNotFoundError:
                            sftp.mkdir(current)
                    sftp.put(str(path), target)
                    with sftp.open(target, 'rb') as handle:
                        if hashlib.sha256(handle.read()).digest() != expected:
                            raise RuntimeError('Verification failed: ' + rel.as_posix())
                    uploaded += 1
                    print('VERIFIED ' + rel.as_posix(), flush=True)
                checked += 1
                if checked % 100 == 0:
                    print(f'Checked {checked}', flush=True)
    finally:
        client.close()
    print(f'OK checked {checked}, uploaded and verified {uploaded}')


if __name__ == '__main__':
    main()
