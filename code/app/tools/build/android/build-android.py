#!/usr/bin/env python3
"""Build and archive verified Android release artifacts (APK / optional AAB) under releases/app/android/."""

import argparse
from datetime import datetime, timezone
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile

APP_DIR = Path(__file__).resolve().parents[3]
REPO_ROOT = APP_DIR.parents[1]
DEFAULT_RELEASES_DIR = REPO_ROOT / 'releases' / 'app' / 'android'
DEFAULT_KEYSTORE_PROPERTIES = REPO_ROOT / 'private(no-git)' / 'android-signing' / 'android-keystore.properties'

EXPECTED_APPLICATION_ID = 'justweird.trackingplatform'
EXPECTED_APP_LABEL = 'Tracking Platform'

SEMVER_RE = re.compile(r'^[0-9]+\.[0-9]+\.[0-9]+$')
PACKAGE_LINE_RE = re.compile(
    r"package:\s+name='([^']+)'\s+versionCode='([0-9]+)'\s+versionName='([^']+)'(?:\s+.*?compileSdkVersion='([0-9]+)')?"
)
SDK_MIN_RE = re.compile(r"sdkVersion:'([0-9]+)'|minSdkVersion:'([0-9]+)'")
SDK_TARGET_RE = re.compile(r"targetSdkVersion:'([0-9]+)'")
APP_LABEL_RE = re.compile(r"application-label:'([^']*)'")


def sha256_file(path: Path) -> str:
    with path.open('rb') as handle:
        return hashlib.file_digest(handle, 'sha256').hexdigest()


def parse_android_release_marker(marker_text: str) -> tuple[str, int]:
    try:
        data = json.loads(marker_text)
    except json.JSONDecodeError as exc:
        raise ValueError(f'Ungültiges JSON in code/app/android-release.json: {exc}') from exc

    if not isinstance(data, dict):
        raise ValueError('code/app/android-release.json muss ein JSON-Objekt enthalten.')
    if data.get('schema') != 1 or data.get('component') != 'app' or data.get('platform') != 'android':
        raise ValueError('Ungültiger Header in code/app/android-release.json (erwartet: schema=1, component=app, platform=android).')

    version = data.get('version')
    build_number = data.get('build_number')
    if not isinstance(version, str) or not SEMVER_RE.fullmatch(version):
        raise ValueError('Ungültige Version in code/app/android-release.json (erwartet: X.Y.Z).')
    if type(build_number) is not int or build_number < 1:
        raise ValueError('Ungültige build_number in code/app/android-release.json (erwartet: Ganzzahl >= 1).')
    return version, build_number


def ensure_release_version_is_available(releases_dir: Path, version: str) -> None:
    destination = releases_dir / f'v{version}'
    if destination.is_symlink() or destination.exists():
        raise ValueError(
            f'Android-App-Version {version} existiert bereits unter {destination}. '
            'Bestehende Releases dürfen nicht überschrieben werden — bitte neue Version in code/app/android-release.json setzen.'
        )


def detect_release_signing(env: dict[str, str] | None = None, repo_root: Path | None = None) -> str:
    env_map = os.environ if env is None else env
    override = env_map.get('TRACKING_ANDROID_KEYSTORE_PROPERTIES', '').strip()
    if override:
        props_path = Path(override)
    elif repo_root is None:
        props_path = DEFAULT_KEYSTORE_PROPERTIES
    else:
        props_path = repo_root / 'private(no-git)' / 'android-signing' / 'android-keystore.properties'
    if not props_path.is_file():
        return 'debug-fallback'

    parsed: dict[str, str] = {}
    for raw_line in props_path.read_text(encoding='utf-8').splitlines():
        line = raw_line.strip()
        if not line or line.startswith('#') or line.startswith('!'):
            continue
        sep = '=' if '=' in line else (':' if ':' in line else None)
        if sep is None:
            continue
        key, value = line.split(sep, 1)
        parsed[key.strip()] = value.strip()

    store_file_raw = parsed.get('storeFile', '')
    if not store_file_raw:
        return 'debug-fallback'
    store_path = Path(store_file_raw)
    if not store_path.is_absolute():
        store_path = props_path.parent / store_path
    required_ok = (
        store_path.is_file()
        and bool(parsed.get('storePassword'))
        and bool(parsed.get('keyAlias'))
        and bool(parsed.get('keyPassword'))
    )
    return 'release-keystore' if required_ok else 'debug-fallback'


def find_aapt2(env: dict[str, str] | None = None, home_dir: Path | None = None) -> Path:
    env_map = os.environ if env is None else env
    home = Path.home() if home_dir is None else home_dir

    sdk_candidates: list[Path] = []
    for var in ('ANDROID_HOME', 'ANDROID_SDK_ROOT'):
        val = env_map.get(var, '').strip()
        if val:
            sdk_candidates.append(Path(val))
    sdk_candidates.append(home / 'Android' / 'Sdk')

    found_tools: list[tuple[tuple[int, ...], Path]] = []
    for sdk_root in sdk_candidates:
        build_tools = sdk_root / 'build-tools'
        if not build_tools.is_dir():
            continue
        for entry in build_tools.iterdir():
            candidate = entry / 'aapt2'
            if candidate.is_file():
                parts = tuple(int(p) if p.isdigit() else 0 for p in entry.name.split('.'))
                found_tools.append((parts, candidate))

    if found_tools:
        found_tools.sort(key=lambda item: item[0], reverse=True)
        return found_tools[0][1]

    in_path = shutil.which('aapt2')
    if in_path:
        return Path(in_path)
    raise FileNotFoundError('aapt2 nicht gefunden (weder unter ANDROID_HOME/build-tools noch im PATH).')


def parse_aapt2_badging(
    badging_output: str,
    expected_package: str,
    expected_version: str,
    expected_build_number: int,
    expected_label: str,
) -> dict[str, int]:
    pkg_match = PACKAGE_LINE_RE.search(badging_output)
    if not pkg_match:
        raise ValueError('aapt2 badging enthält keine gültige package-Zeile.')

    pkg_name, version_code_str, version_name, compile_sdk_str = pkg_match.groups()
    if pkg_name != expected_package:
        raise ValueError(f'Unerwartete applicationId im APK: {pkg_name!r} (erwartet: {expected_package!r})')
    if version_name != expected_version or int(version_code_str) != expected_build_number:
        raise ValueError(
            f'APK-Version ({version_name}+{version_code_str}) weicht von android-release.json ({expected_version}+{expected_build_number}) ab.'
        )

    label_match = APP_LABEL_RE.search(badging_output)
    if not label_match or label_match.group(1) != expected_label:
        found_label = label_match.group(1) if label_match else None
        raise ValueError(
            f'Unerwartetes App-Label im APK: {found_label!r} (erwartet: {expected_label!r})'
        )

    min_match = SDK_MIN_RE.search(badging_output)
    target_match = SDK_TARGET_RE.search(badging_output)
    if not min_match or not target_match:
        raise ValueError('minSdkVersion oder targetSdkVersion fehlt in aapt2 badging.')

    min_sdk = int(min_match.group(1) or min_match.group(2))
    target_sdk = int(target_match.group(1))
    sdk_info: dict[str, int] = {'min': min_sdk, 'target': target_sdk}
    if compile_sdk_str:
        sdk_info['compile'] = int(compile_sdk_str)
    return sdk_info


def write_release_manifest_and_sums(
    stage_dir: Path,
    *,
    version: str,
    build_number: int,
    commit: str,
    working_tree: bool,
    signing_mode: str,
    sdk_info: dict[str, int],
    assets: list[dict[str, object]],
    created_at_utc: str | None = None,
) -> tuple[Path, Path]:
    created_ts = created_at_utc or datetime.now(timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ')
    manifest = {
        'schema': 1,
        'component': 'app',
        'platform': 'android',
        'application_id': EXPECTED_APPLICATION_ID,
        'version': version,
        'build_number': build_number,
        'tag': f'app-android-v{version}',
        'commit': commit,
        'working_tree': working_tree,
        'created_at': created_ts,
        'signing': signing_mode,
        'sdk': sdk_info,
        'assets': assets,
    }
    manifest_path = stage_dir / 'release.json'
    manifest_path.write_text(json.dumps(manifest, indent=2) + '\n', encoding='utf-8')
    manifest_path.chmod(0o644)

    sum_entries: list[tuple[str, str]] = [
        (str(asset['file']), str(asset['sha256'])) for asset in assets
    ]
    sum_entries.append(('release.json', sha256_file(manifest_path)))
    sum_entries.sort(key=lambda item: item[0])

    sums_path = stage_dir / 'SHA256SUMS'
    sums_path.write_text(
        ''.join(f'{digest}  {name}\n' for name, digest in sum_entries),
        encoding='utf-8',
    )
    sums_path.chmod(0o644)
    return manifest_path, sums_path


def git_commit_and_status() -> tuple[str, bytes]:
    commit = subprocess.check_output(
        ['git', 'rev-parse', 'HEAD'], cwd=APP_DIR, text=True
    ).strip()
    status = subprocess.check_output(
        ['git', 'status', '--porcelain', '--untracked-files=all', '--', '.'],
        cwd=APP_DIR,
    )
    return commit, status


def build(args: argparse.Namespace) -> None:
    releases_dir = Path(args.releases_dir).resolve()
    releases_dir.mkdir(parents=True, exist_ok=True)

    with (releases_dir / '.android.lock').open('a', encoding='utf-8') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)

        marker_text = (APP_DIR / 'android-release.json').read_text(encoding='utf-8')
        version, build_number = parse_android_release_marker(marker_text)
        print(f'App-Zielversion (Android): {version}+{build_number}', flush=True)

        ensure_release_version_is_available(releases_dir, version)

        commit, changes = git_commit_and_status()
        if changes and not args.confirm_working_tree:
            print(
                'Es sind Änderungen am App-Code vorhanden und noch nicht committet. Fortführen (y/n)? ',
                end='',
                flush=True,
            )
            if sys.stdin.readline().strip().lower() != 'y':
                sys.exit('App-Build (Android) abgebrochen.')

        if args.with_tests:
            subprocess.run(
                [str(REPO_ROOT / 'tools' / 'app' / 'android' / 'test.sh')],
                cwd=REPO_ROOT,
                check=True,
            )

        signing_mode = detect_release_signing()

        subprocess.run(['flutter', 'pub', 'get'], cwd=APP_DIR, check=True)
        build_flags = [
            '--release',
            '--build-name',
            version,
            '--build-number',
            str(build_number),
            f'--dart-define=APP_VERSION={version}',
        ]
        subprocess.run(['flutter', 'build', 'apk', *build_flags], cwd=APP_DIR, check=True)
        if args.aab:
            subprocess.run(['flutter', 'build', 'appbundle', *build_flags], cwd=APP_DIR, check=True)

        commit_after, changes_after = git_commit_and_status()
        if commit_after != commit or changes_after != changes:
            raise ValueError('Git-Arbeitszustand von code/app/ hat sich während des Builds verändert.')

        built_apk = APP_DIR / 'build' / 'app' / 'outputs' / 'flutter-apk' / 'app-release.apk'
        if built_apk.is_symlink() or not built_apk.is_file() or built_apk.stat().st_size == 0:
            raise ValueError(f'Fehlendes oder ungültiges Release-APK: {built_apk}')

        aapt2 = find_aapt2()
        badging = subprocess.check_output(
            [str(aapt2), 'dump', 'badging', str(built_apk)],
            text=True,
        )
        sdk_info = parse_aapt2_badging(
            badging,
            expected_package=EXPECTED_APPLICATION_ID,
            expected_version=version,
            expected_build_number=build_number,
            expected_label=EXPECTED_APP_LABEL,
        )

        destination = releases_dir / f'v{version}'
        with tempfile.TemporaryDirectory(dir=releases_dir, prefix='.android-') as tmp:
            stage = Path(tmp) / destination.name
            stage.mkdir(mode=0o755)

            assets: list[dict[str, object]] = []

            apk_name = f'app-android-v{version}.apk'
            apk_dest = stage / apk_name
            shutil.copyfile(built_apk, apk_dest)
            apk_sha = sha256_file(built_apk)
            if sha256_file(apk_dest) != apk_sha:
                raise ValueError(f'APK-Kopie fehlgeschlagen: {apk_dest}')
            apk_dest.chmod(0o644)
            assets.append(
                {
                    'kind': 'android-apk',
                    'file': apk_name,
                    'size': apk_dest.stat().st_size,
                    'sha256': apk_sha,
                }
            )

            if args.aab:
                built_aab = APP_DIR / 'build' / 'app' / 'outputs' / 'bundle' / 'release' / 'app-release.aab'
                if built_aab.is_symlink() or not built_aab.is_file() or built_aab.stat().st_size == 0:
                    raise ValueError(f'Fehlendes oder ungültiges Release-AAB: {built_aab}')
                aab_name = f'app-android-v{version}.aab'
                aab_dest = stage / aab_name
                shutil.copyfile(built_aab, aab_dest)
                aab_sha = sha256_file(built_aab)
                if sha256_file(aab_dest) != aab_sha:
                    raise ValueError(f'AAB-Kopie fehlgeschlagen: {aab_dest}')
                aab_dest.chmod(0o644)
                assets.append(
                    {
                        'kind': 'android-aab',
                        'file': aab_name,
                        'size': aab_dest.stat().st_size,
                        'sha256': aab_sha,
                    }
                )

            write_release_manifest_and_sums(
                stage,
                version=version,
                build_number=build_number,
                commit=commit,
                working_tree=bool(changes),
                signing_mode=signing_mode,
                sdk_info=sdk_info,
                assets=assets,
            )

            ensure_release_version_is_available(releases_dir, version)
            stage.rename(destination)

        subprocess.run(['sha256sum', '-c', 'SHA256SUMS'], cwd=destination, check=True)
        print(
            f'App Android {version}+{build_number}: {destination / f"app-android-v{version}.apk"}\n'
            f'Manifest: {destination / "release.json"}\n'
            f'Signatur: {signing_mode}\n'
            f'SHA256 (APK): {apk_sha}'
        )


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(
        description='Baut das Android-Release-Paket (APK / optional AAB) unter releases/app/android/vVERSION/.'
    )
    parser.add_argument(
        '--confirm-working-tree',
        action='store_true',
        help='Nicht-interaktiv fortfahren, falls unter code/app/ uncommittete Änderungen vorliegen.',
    )
    parser.add_argument(
        '--aab',
        action='store_true',
        help='Zusätzlich Android App Bundle (.aab) bauen und archivieren.',
    )
    parser.add_argument(
        '--with-tests',
        action='store_true',
        help='Vor dem Build automatisch tools/app/android/test.sh ausführen.',
    )
    parser.add_argument(
        '--releases-dir',
        default=str(DEFAULT_RELEASES_DIR),
        help='Zielverzeichnis für Android-App-Releases (Standard: releases/app/android).',
    )
    args = parser.parse_args(argv)
    try:
        build(args)
        return 0
    except (OSError, ValueError, KeyError, subprocess.CalledProcessError) as error:
        print(f'App-Build (Android) fehlgeschlagen: {error}', file=sys.stderr)
        return 1


if __name__ == '__main__':
    raise SystemExit(main())
