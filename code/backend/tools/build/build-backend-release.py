#!/usr/bin/env python3
"""Build local and public backend packages from their last confirmed installations."""
import argparse
import fcntl
import hashlib
import json
import os
import re
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import zipfile

BACKEND = Path(__file__).resolve().parents[2]
ARCHIVE = BACKEND.parents[1] / 'releases/backend'
FIRST = '0.2.0'
RECEIPT = f'confirmed-{FIRST}.json'
VERSION_NAME = re.compile(r'[0-9][A-Za-z0-9.+-]*')


def checksum(path):
    with path.open('rb') as file:
        return hashlib.file_digest(file, 'sha256').hexdigest()


def inventory(package):
    with zipfile.ZipFile(package) as archive:
        build = json.loads(archive.read('BUILD.json'))
        marker = json.loads(archive.read('backend-release.json'))
        if not isinstance(build, dict) or not isinstance(build.get('sha256'), dict):
            raise ValueError(f'Invalid BUILD.json in {package}')
        hashes = build['sha256']
        names = archive.namelist()
        if (not isinstance(marker, dict) or marker.get('schema') != 1 or marker.get('component') != 'backend'
                or not isinstance(marker.get('version'), str) or not VERSION_NAME.fullmatch(marker['version'])):
            raise ValueError('Invalid backend release marker')
        if len(names) != len(hashes) + 1 or set(names) != set(hashes) | {'BUILD.json'}:
            raise ValueError('Invalid distribution inventory')
        for name, digest in hashes.items():
            with archive.open(name) as entry:
                if hashlib.file_digest(entry, 'sha256').hexdigest() != digest:
                    raise ValueError('Distribution checksum mismatch: ' + name)
        if f'database/migrations/{FIRST}.sql.php' not in hashes:
            raise ValueError('Missing initial schema for this release series')
        return marker['version'], {k: v for k, v in hashes.items() if k.startswith('database/')}


def verified_release(directory, version=None, full_only=False):
    record = json.loads((directory / 'release.json').read_text())
    version = directory.name if version is None else version
    full = f'backend-v{version}.zip'
    expected = {full} if full_only or version == FIRST else {full, f'backend-v{version}-update.zip'}
    if not isinstance(record, dict) or set(record) != {'version', 'from', 'files'} or record['version'] != version or not isinstance(record['files'], dict) or set(record['files']) != expected:
        raise ValueError('Incomplete release: ' + version)
    for name, digest in record['files'].items():
        if checksum(directory / name) != digest:
            raise ValueError('Release checksum mismatch: ' + name)
    return record


def write_update(full, update, source_version, source_dir, version, target_db, incremental=False):
    old_version, before = inventory(source_dir / f'backend-v{source_version}.zip')
    if old_version != source_version:
        raise ValueError('Predecessor version mismatch')
    for path, digest in before.items():
        if path.startswith('database/migrations/') and target_db.get(path) != digest:
            raise ValueError('Previously released SQL changed or is missing: ' + path)
    if incremental:
        for path in target_db.keys() - before.keys():
            if path.startswith('database/migrations/') and path != f'database/migrations/{version}.sql.php':
                raise ValueError('New test migration must have the build version as filename: ' + path)
    subprocess.run(['php', 'tools/build/build-backend-update.php', '--input', str(full),
                    '--output', str(update), '--from-version', source_version, '--to-version', version,
                    '--contents', 'code' if target_db == before else 'both'], cwd=BACKEND, check=True)


def build_pair(dest, version, predecessor, archived_full=None, registered_full=None, confirm_worktree=False):
    previous = predecessor.name if predecessor is not None else None
    filename = f'backend-v{version}.zip'
    with tempfile.TemporaryDirectory(dir=dest.parent) as tmp:
        stage = Path(tmp) / 'release'
        stage.mkdir()
        full = stage / filename
        if archived_full is None:
            command = ['php', 'tools/build/build-distribution.php', '--output', str(full)]
            if confirm_worktree:
                command.append('--confirm-working-tree')
            subprocess.run(command, cwd=BACKEND, check=True)
        else:
            shutil.copyfile(archived_full, full)
        actual_version, target = inventory(full)
        if actual_version != version:
            raise ValueError('Target differs from committed/tested backend version: ' + actual_version)
        if registered_full is not None:
            # An already released version keeps its exact ZIP, including the build metadata.
            with zipfile.ZipFile(full) as rebuilt, zipfile.ZipFile(registered_full) as registered:
                if json.loads(rebuilt.read('BUILD.json'))['sha256'] != json.loads(registered.read('BUILD.json'))['sha256']:
                    raise ValueError(f'Geänderter Paketinhalt für bereits registrierte Version {version}. Neue Version wählen.')
            shutil.copyfile(registered_full, full)
        files = {filename: checksum(full)}
        if previous is not None:
            update = stage / f'backend-v{version}-update.zip'
            write_update(full, update, previous, predecessor, version, target, incremental=archived_full is None)
            files[update.name] = checksum(update)
        record = {'version': version, 'from': previous, 'files': files}
        (stage / 'release.json').write_text(json.dumps(record, indent=2) + '\n')
        (stage / 'SHA256SUMS').write_text(''.join(f'{digest}  {name}\n' for name, digest in files.items()))
        sum_file = stage / (filename + '.sha256')
        sum_file.unlink(missing_ok=True)
        stage.rename(dest)
    return record


def build_input(store, version):
    full = store.parent / f'v{version}'
    tested = store / 'test' / version
    if full.is_dir():
        record = verified_release(full, version, full_only=True)
        if tested.is_dir() and verified_release(tested)['files'][f'backend-v{version}.zip'] != record['files'][f'backend-v{version}.zip']:
            raise ValueError(f'Abweichende Vollpakete für dieselbe Version: {version}')
        return full, record
    if tested.is_dir():
        return tested, verified_release(tested)
    raise ValueError(f'Archivierter Build fehlt: {version}')


def build_update(store, source, target):
    predecessor, _ = build_input(store, source)
    target_dir, target_record = build_input(store, target)
    full = f'backend-v{target}.zip'
    dest = store.parent / f'v{target}'
    name = f'backend-v{source}-auf-{target}-update.zip'
    update = dest / name
    sums = dest / (name + '.sha256')
    if dest.is_symlink() or update.is_symlink() or sums.is_symlink():
        raise ValueError(f'Ungültiges Update-Ziel: {update}')
    if update.exists() or sums.exists():
        if (not update.is_file() or not sums.is_file()
                or sums.read_text() != f'{checksum(update)}  {name}\n'):
            raise ValueError(f'Unvollständiges oder beschädigtes Update: {update}')
        with zipfile.ZipFile(update) as archive:
            manifest = json.loads(archive.read('UPDATE.json'))
        if (manifest.get('from_version'), manifest.get('to_version')) != (source, target):
            raise ValueError(f'Falscher Versionssprung: {update}')
    else:
        actual, target_db = inventory(target_dir / full)
        if actual != target:
            raise ValueError('Target version mismatch')
        with tempfile.TemporaryDirectory(dir=store.parent) as tmp:
            stage = Path(tmp) / 'release'
            stage.mkdir()
            write_update(target_dir / full, stage / name, source, predecessor, target, target_db)
            (stage / sums.name).write_text(f'{checksum(stage / name)}  {name}\n')
            if not dest.exists():
                # A pair can also be requested from a confirmed test build without a separate full-build.
                shutil.copyfile(target_dir / full, stage / full)
                digest = checksum(stage / full)
                if digest != target_record['files'][full]:
                    raise ValueError('Full package checksum mismatch')
                record = {'version': target, 'from': None, 'files': {full: digest}}
                (stage / 'release.json').write_text(json.dumps(record, indent=2) + '\n')
                (stage / 'SHA256SUMS').write_text(f'{digest}  {full}\n')
                stage.rename(dest)
            else:
                (stage / name).rename(update)
                try:
                    (stage / sums.name).rename(sums)
                except OSError:
                    update.unlink()
                    raise
    print(f'Vollpaket: {dest / full}\nUpdate: {update}')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['test-build', 'public-build', 'confirm-test', 'confirm-public', 'full-build', 'range-build'])
    parser.add_argument('version', nargs='?', help='Exact backend build version')
    parser.add_argument('--store', type=Path, default=ARCHIVE / 'pipeline')
    parser.add_argument('--from-version', help='Installed version for range-build')
    args = parser.parse_args()
    if args.action == 'full-build':
        if args.version is not None or args.from_version is not None:
            parser.error('full-build reads source/backend-release.json and takes no version arguments')
        args.version = json.loads((BACKEND / 'source/backend-release.json').read_text())['version']
    if not isinstance(args.version, str) or not VERSION_NAME.fullmatch(args.version):
        parser.error('Invalid version')
    store = args.store.resolve()
    if args.action == 'full-build':
        store.mkdir(parents=True, exist_ok=True)
        dest = store.parent / f'v{args.version}'
        dest.parent.mkdir(exist_ok=True)
        with (store / '.lock').open('a') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            if dest.exists() or dest.is_symlink():
                raise ValueError(f'Vollpaket bereits vorhanden: {dest}')
            tested = store / 'test' / args.version
            registered = None
            if tested.exists():
                verified_release(tested)
                registered = tested / f'backend-v{args.version}.zip'
            build_pair(dest, args.version, None, registered_full=registered, confirm_worktree=True)
            print(dest)
        return
    if args.action == 'range-build':
        if not VERSION_NAME.fullmatch(args.from_version or ''):
            parser.error('range-build requires --from-version VERSION')
        if not store.is_dir():
            raise ValueError(f'Missing build archive: {store}')
        with (store / '.lock').open('a') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            build_update(store, args.from_version, args.version)
        return
    if args.from_version is not None:
        parser.error('--from-version is only valid with range-build')
    channel = 'public' if 'public' in args.action else 'test'
    base = store / channel
    base.mkdir(parents=True, exist_ok=True)
    dest = base / args.version
    with (store / '.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        receipt = base / RECEIPT
        history = json.loads(receipt.read_text()) if receipt.exists() else []
        if not isinstance(history, list) or any(not isinstance(item, dict)
                or not isinstance(item.get('version'), str) or not VERSION_NAME.fullmatch(item['version'])
                or item.get('from') != (history[i - 1]['version'] if i else None)
                for i, item in enumerate(history)):
            raise ValueError('Invalid confirmation history')
        previous = history[-1]['version'] if history else None
        if args.action.startswith('confirm-'):
            release = verified_release(dest)
            if history and history[-1] == release:
                return
            if release['from'] != previous or (previous is None and args.version != FIRST):
                raise ValueError('Release does not follow the last confirmed version')
            with tempfile.NamedTemporaryFile(dir=base, mode='w', delete=False) as tmp:
                json.dump([*history, release], tmp, indent=2)
                tmp.write('\n')
            os.replace(tmp.name, receipt)
            print('Confirmed', channel, args.version)
            return
        if dest.exists():
            raise ValueError('Release already built: ' + str(dest))
        if previous is None and args.version != FIRST:
            raise ValueError(f'Confirm the initial full installation {FIRST} first')
        if previous == args.version:
            raise ValueError('Target version already confirmed')
        archived_full = None
        if channel == 'public':
            tested = json.loads((store / 'test' / RECEIPT).read_text())
            src = store / 'test' / args.version
            if verified_release(src) not in tested:
                raise ValueError('This target has not been confirmed in the test channel')
            archived_full = src / f'backend-v{args.version}.zip'
        predecessor = base / previous if previous is not None else None
        if predecessor is not None and verified_release(predecessor) != history[-1]:
            raise ValueError('Confirmed predecessor differs from archived package')
        build_pair(dest, args.version, predecessor, archived_full)
        print(dest)


if __name__ == '__main__':
    try:
        main()
    except subprocess.CalledProcessError as error:
        sys.exit(error.returncode if error.returncode > 0 else 1)
    except (OSError, ValueError, KeyError, TypeError, zipfile.BadZipFile) as error:
        sys.exit('Backend release failed: ' + str(error))
