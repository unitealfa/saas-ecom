#!/usr/bin/env python3
"""Fingerprint reviewed DEV database inputs; not execution history."""
import argparse
import hashlib
import json
from pathlib import Path
from AydraSyncDev import fingerprint

ROOTS = ('database/migrations/', 'database/seeders/', 'database/data/')

def data_fingerprint(repo):
    entries = [item for item in fingerprint(repo) if item[0].startswith(ROOTS)]
    if not any(p.startswith('database/migrations/central/') for p, _ in entries):
        raise ValueError('Central migration sources absent')
    if not any(p.startswith('database/migrations/tenant/') for p, _ in entries):
        raise ValueError('Tenant migration sources absent')
    return hashlib.sha256(json.dumps(entries, ensure_ascii=True, separators=(',', ':')).encode('ascii')).hexdigest().upper()

if __name__ == '__main__':
    p = argparse.ArgumentParser()
    p.add_argument('--repo', required=True, type=Path)
    print(data_fingerprint(p.parse_args().repo.resolve(strict=True)))
