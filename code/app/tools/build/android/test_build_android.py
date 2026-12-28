#!/usr/bin/env python3
"""Unit tests for the Android release pipeline script."""

import importlib.util
import json
from pathlib import Path
import tempfile
import unittest

MODULE_PATH = Path(__file__).with_name('build-android.py')
SPEC = importlib.util.spec_from_file_location('build_android', MODULE_PATH)
assert SPEC is not None and SPEC.loader is not None
build_android = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(build_android)


SAMPLE_BADGING = """package: name='justweird.trackingplatform' versionCode='1' versionName='0.0.1' platformBuildVersionName='16' platformBuildVersionCode='36' compileSdkVersion='36' compileSdkVersionCodename='16'
sdkVersion:'24'
targetSdkVersion:'35'
application-label:'Tracking Platform'
"""


class BuildAndroidTests(unittest.TestCase):
    def test_default_releases_dir_targets_android_subdirectory(self) -> None:
        self.assertEqual(
            build_android.DEFAULT_RELEASES_DIR,
            build_android.REPO_ROOT / 'releases' / 'app' / 'android',
        )

    def test_parse_android_release_marker_valid_and_invalid(self) -> None:
        valid_json = json.dumps({
            'schema': 1,
            'component': 'app',
            'platform': 'android',
            'version': '0.0.1',
            'build_number': 1,
        })
        version, code = build_android.parse_android_release_marker(valid_json)
        self.assertEqual(version, '0.0.1')
        self.assertEqual(code, 1)

        with self.assertRaises(ValueError):
            build_android.parse_android_release_marker(json.dumps({
                'schema': 1,
                'component': 'app',
                'platform': 'ios',
                'version': '0.0.1',
                'build_number': 1,
            }))

        with self.assertRaises(ValueError):
            build_android.parse_android_release_marker(json.dumps({
                'schema': 1,
                'component': 'app',
                'platform': 'android',
                'version': '0.0.1',
                'build_number': 0,
            }))

        with self.assertRaises(ValueError):
            build_android.parse_android_release_marker('{invalid')

    def test_parse_aapt2_badging_checks_identity_and_version(self) -> None:
        sdk = build_android.parse_aapt2_badging(
            SAMPLE_BADGING,
            expected_package='justweird.trackingplatform',
            expected_version='0.0.1',
            expected_build_number=1,
            expected_label='Tracking Platform',
        )
        self.assertEqual(sdk, {'min': 24, 'target': 35, 'compile': 36})

        with self.assertRaises(ValueError):
            build_android.parse_aapt2_badging(
                SAMPLE_BADGING.replace('justweird.trackingplatform', 'com.wrong.id'),
                expected_package='justweird.trackingplatform',
                expected_version='0.0.1',
                expected_build_number=1,
                expected_label='Tracking Platform',
            )

        with self.assertRaises(ValueError):
            build_android.parse_aapt2_badging(
                SAMPLE_BADGING,
                expected_package='justweird.trackingplatform',
                expected_version='0.0.2',
                expected_build_number=2,
                expected_label='Tracking Platform',
            )

    def test_ensure_release_version_is_available_blocks_existing(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            build_android.ensure_release_version_is_available(root, '0.0.1')
            (root / 'v0.0.1').mkdir()
            with self.assertRaises(ValueError):
                build_android.ensure_release_version_is_available(root, '0.0.1')

    def test_detect_release_signing_with_properties(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            empty_repo = root / 'empty-repo'
            empty_repo.mkdir()
            self.assertEqual(build_android.detect_release_signing(env={}, repo_root=empty_repo), 'debug-fallback')

            repo_signing_dir = root / 'repo' / 'private(no-git)' / 'android-signing'
            repo_signing_dir.mkdir(parents=True)
            (repo_signing_dir / 'android-release.keystore').write_bytes(b'dummy')
            (repo_signing_dir / 'android-keystore.properties').write_text(
                'storeFile=android-release.keystore\nstorePassword=secret\nkeyAlias=release\nkeyPassword=secret\n',
                encoding='utf-8',
            )
            self.assertEqual(
                build_android.detect_release_signing(env={}, repo_root=root / 'repo'),
                'release-keystore',
            )

            override_dir = root / 'override'
            override_dir.mkdir()
            (override_dir / 'upload.jks').write_bytes(b'dummy')
            override_props = override_dir / 'android-keystore.properties'
            override_props.write_text(
                'storeFile=upload.jks\nstorePassword=secret\nkeyAlias=release\nkeyPassword=secret\n',
                encoding='utf-8',
            )
            mode = build_android.detect_release_signing(
                env={'TRACKING_ANDROID_KEYSTORE_PROPERTIES': str(override_props)},
                repo_root=empty_repo,
            )
            self.assertEqual(mode, 'release-keystore')

    def test_write_release_manifest_and_sums(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            stage = Path(tmp)
            apk = stage / 'app-android-v0.0.1.apk'
            apk.write_bytes(b'apk-payload')
            apk_sha = build_android.sha256_file(apk)

            manifest_path, sums_path = build_android.write_release_manifest_and_sums(
                stage,
                version='0.0.1',
                build_number=1,
                commit='deadbeef',
                working_tree=False,
                signing_mode='debug-fallback',
                sdk_info={'min': 24, 'target': 35, 'compile': 36},
                assets=[
                    {
                        'kind': 'android-apk',
                        'file': 'app-android-v0.0.1.apk',
                        'size': apk.stat().st_size,
                        'sha256': apk_sha,
                    }
                ],
                created_at_utc='2026-12-10T22:00:00Z',
            )
            manifest = json.loads(manifest_path.read_text(encoding='utf-8'))
            self.assertEqual(manifest['component'], 'app')
            self.assertEqual(manifest['platform'], 'android')
            self.assertEqual(manifest['tag'], 'app-android-v0.0.1')
            self.assertEqual(manifest['application_id'], 'justweird.trackingplatform')
            self.assertFalse(manifest['working_tree'])

            sums_lines = sums_path.read_text(encoding='utf-8').splitlines()
            self.assertEqual(len(sums_lines), 2)
            self.assertTrue(sums_lines[0].endswith('  app-android-v0.0.1.apk'))
            self.assertTrue(sums_lines[1].endswith('  release.json'))


if __name__ == '__main__':
    unittest.main()
