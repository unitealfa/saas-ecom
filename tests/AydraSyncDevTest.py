"""Tests sans Docker ni donnees Aydra pour le synchroniseur DEV."""
import importlib.util
import contextlib
import io
import json
import tarfile
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch


MODULE = Path(__file__).resolve().parents[1] / 'deployment/docker/AydraSyncDev.py'
spec = importlib.util.spec_from_file_location('aydra_sync_dev', MODULE)
sync = importlib.util.module_from_spec(spec)
spec.loader.exec_module(sync)


class AydraSyncDevTest(unittest.TestCase):
    def test_worker_health_uses_verified_identity_and_requires_horizon_healthcheck(self):
        containers = {'horizon': ('id', 'image')}
        with patch.object(sync, 'inspect_service', return_value=('id', 'image', {'Health': {'Status': 'healthy'}})) as inspect:
            sync.wait_workers(containers, ['horizon'])
        inspect.assert_called_once_with('horizon', 'id', include_state=True)
        with patch.object(sync, 'inspect_service', return_value=('id', 'image', {})):
            with self.assertRaises(sync.SyncError):
                sync.wait_workers(containers, ['horizon'])

    def test_recovery_archives_only_after_confirmation_and_recheck(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            marker = root / 'dev-sync-incomplete.json'
            marker.write_text('{}', encoding='utf-8')
            data = {'batch_id': 'a' * 32}
            snapshot = (data, {'app/A.php': ('stamp', 'hash')}, {'php-fpm': ('id', 'image')})
            with patch.object(sync, 'exclusive_lock', side_effect=lambda _: contextlib.nullcontext()), \
                 patch.object(sync, 'recovery_snapshot', return_value=snapshot) as verify, \
                 patch('builtins.input', return_value='RECOVER'):
                sync.recover_dev(root, root)
            self.assertEqual(verify.call_count, 2)
            self.assertFalse(marker.exists())
            self.assertTrue((root / ('dev-sync-recovered-' + data['batch_id'] + '.json')).exists())

    def test_recovery_refuses_changed_snapshot(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            marker = root / 'dev-sync-incomplete.json'
            marker.write_text('{}', encoding='utf-8')
            data = {'batch_id': 'a' * 32}
            with patch.object(sync, 'exclusive_lock', side_effect=lambda _: contextlib.nullcontext()), \
                 patch.object(sync, 'recovery_snapshot', side_effect=[(data, {'a': 1}, {}), (data, {'a': 2}, {})]), \
                 patch('builtins.input', return_value='RECOVER'):
                with self.assertRaises(sync.SyncError):
                    sync.recover_dev(root, root)
            self.assertTrue(marker.exists())

    def test_recovery_rejects_invalid_marker(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            marker = root / 'dev-sync-incomplete.json'
            marker.write_text('{"mode":"stable"}', encoding='utf-8')
            with self.assertRaises(sync.SyncError):
                sync.recovery_snapshot(root, root, marker)
            self.assertTrue(marker.exists())

    def test_recovery_refuses_busy_lock(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            marker = root / 'dev-sync-incomplete.json'
            marker.write_text('{}', encoding='utf-8')
            with patch.object(sync, 'exclusive_lock', side_effect=sync.SyncError('locked')):
                with self.assertRaises(sync.SyncError):
                    sync.recover_dev(root, root)
            self.assertTrue(marker.exists())

    def test_recovery_rejects_extra_remote_file(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            marker = root / 'dev-sync-incomplete.json'
            marker.write_text(json.dumps({'mode': 'dev', 'pid': 1, 'started_at': 1,
                                         'batch_id': 'a' * 32, 'phase': 'copie', 'services': []}), encoding='utf-8')
            record = root / 'record'
            expected = ':'.join(sync.hashlib.sha256(b'content').hexdigest().upper() for _ in sync.BUILD_RECORD_INPUTS)
            record.write_text(expected, encoding='utf-8')
            source = root / 'source'
            source.write_bytes(b'content')
            with patch.object(sync, 'safe_local', side_effect=lambda base, rel: record if base == root and rel == 'dev/build-fingerprint.txt' else source), \
                 patch.object(sync, 'source_manifest', return_value={'app/Expected.php': ('stamp', 'hash')}), \
                 patch.object(sync, 'inspect_service', return_value=('id', 'image')), \
                 patch.object(sync, 'docker', return_value=b'app/Unexpected.php\x00'):
                with self.assertRaises(sync.SyncError):
                    sync.recovery_snapshot(root, root, marker)
            self.assertTrue(marker.exists())

    def test_recovery_ignores_files_outside_managed_scope(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            marker = root / 'dev-sync-incomplete.json'
            marker.write_text(json.dumps({'mode': 'dev', 'pid': 1, 'started_at': 1,
                                         'batch_id': 'a' * 32, 'phase': 'copie', 'services': []}), encoding='utf-8')
            record = root / 'record'
            expected = ':'.join(sync.hashlib.sha256(b'content').hexdigest().upper() for _ in sync.BUILD_RECORD_INPUTS)
            record.write_text(expected, encoding='utf-8')
            source = root / 'source'
            source.write_bytes(b'content')
            response = unittest.mock.MagicMock()
            response.__enter__.return_value.status = 200
            opener = unittest.mock.Mock()
            opener.open.return_value = response
            with patch.object(sync, 'safe_local', side_effect=lambda base, rel: record if base == root and rel == 'dev/build-fingerprint.txt' else source), \
                 patch.object(sync, 'source_manifest', return_value={'app/Expected.php': ('stamp', 'hash')}), \
                 patch.object(sync, 'inspect_service', return_value=('id', 'image')), \
                 patch.object(sync, 'docker', return_value=b'app/Expected.php\x00resources/.excluded.txt\x00'), \
                 patch.object(sync, 'hashes', return_value={'app/Expected.php': 'hash'}), \
                 patch.object(sync, 'wait_workers'), patch.object(sync.urllib.request, 'build_opener', return_value=opener):
                data, _, _ = sync.recovery_snapshot(root, root, marker)
            self.assertEqual(data['mode'], 'dev')
            self.assertTrue(marker.exists())

    def test_settle_groups_consecutive_saves(self):
        first = {'app/Example.php': ('first', 'one')}
        second = {'app/Example.php': ('second', 'two')}
        with patch.object(sync.time, 'sleep'), patch.object(sync.time, 'monotonic', side_effect=[0, 0, 1]):
            scan = unittest.mock.Mock(side_effect=[second, second])
            self.assertEqual(sync.settle_manifest(scan, first), second)
            self.assertEqual(scan.call_count, 2)

    def test_settle_rejects_continuously_changing_sources(self):
        with patch.object(sync.time, 'sleep'), patch.object(sync.time, 'monotonic', side_effect=[0, 0, 6]):
            with self.assertRaises(sync.SyncError):
                sync.settle_manifest(lambda _: {'new': ('stamp', 'digest')}, {})

    def test_excluded_sources_and_invalid_paths_are_rejected(self):
        for name in ('app/.env.php', 'app/private/token.php', 'resources/vendor/x.js'):
            self.assertFalse(sync.allowed(name))
        for name in ('app/../secret.php', 'app/name:stream.php', 'app/CON.php'):
            with self.assertRaises(sync.SyncError):
                sync.validate_rel(name)

    def test_frontend_does_not_require_worker_reload(self):
        self.assertFalse(sync.worker_path('resources/css/app.css'))
        self.assertFalse(sync.worker_path('resources/js/app.js'))
        self.assertFalse(sync.worker_path('resources/views/central/pages/auth/login.blade.php'))
        self.assertFalse(sync.worker_path('resources/views/tenant/pages/auth/login.blade.php'))
        self.assertFalse(sync.worker_path('resources/views/central/pages/admin/countries/index.blade.php'))
        self.assertFalse(sync.worker_path('resources/views/central/pages/admin/geography/index.blade.php'))
        self.assertTrue(sync.worker_path('resources/views/mail.blade.php'))
        self.assertTrue(sync.worker_path('resources/views/central/documents/saas-invoice.blade.php'))
        self.assertTrue(sync.worker_path('app/Jobs/SendDocument.php'))

    def test_archive_contains_only_regular_authorized_sources(self):
        archive = sync.make_archive({'app/Example.php': b'content'}, ['app/New'])
        with tarfile.open(fileobj=io.BytesIO(archive)) as reader:
            member = reader.getmember('app/Example.php')
            self.assertTrue(member.isfile())
            self.assertEqual(reader.extractfile(member).read(), b'content')
        with self.assertRaises(sync.SyncError):
            sync.make_archive({'app/../secret.php': b'content'}, [])

    def test_completed_batch_removes_marker(self):
        with tempfile.TemporaryDirectory() as directory:
            marker = Path(directory) / 'marker.json'
            manifest = {'app/Example.php': ((0, 1, 0), 'digest')}
            with patch.object(sync, 'sync_batch') as batch:
                sync.sync_with_marker(Path(directory), {'php-fpm': ('id', 'image')},
                                      {'php-fpm': {}}, manifest, False, marker)
            batch.assert_called_once()
            self.assertFalse(marker.exists())

    def test_failed_batch_preserves_marker_and_blocks_next_batch(self):
        with tempfile.TemporaryDirectory() as directory:
            marker = Path(directory) / 'marker.json'
            manifest = {'app/Example.php': ((0, 1, 0), 'digest')}
            arguments = (Path(directory), {'php-fpm': ('id', 'image')},
                         {'php-fpm': {}}, manifest, False, marker)
            with patch.object(sync, 'sync_batch', side_effect=sync.SyncError('failed')):
                with self.assertRaises(sync.SyncError):
                    sync.sync_with_marker(*arguments)
            self.assertTrue(marker.is_file())
            self.assertEqual(json.loads(marker.read_text(encoding='utf-8'))['last_error'], 'SyncError')
            with patch.object(sync, 'sync_batch') as batch:
                with self.assertRaises(sync.SyncError):
                    sync.sync_with_marker(*arguments)
            batch.assert_not_called()

    def test_worker_receives_sigterm_without_docker_stop(self):
        manifest = {'app/Example.php': ((0, 1, 0), 'digest')}
        containers = {'horizon': ('container-id', 'image-id')}
        def docker(*arguments, **kwargs):
            if arguments[0] == 'inspect':
                return b'[{"State":{"Running":false,"ExitCode":0,"OOMKilled":false}}]'
            return b''
        with patch.object(sync, 'read_payload', return_value=b'content'), \
             patch.object(sync, 'inspect_service', return_value=('container-id', 'image-id')), \
             patch.object(sync, 'hashes'), patch.object(sync, 'missing_parents', return_value=[]), \
             patch.object(sync, 'verify_stopped_file'), patch.object(sync, 'wait_workers'), \
             patch.object(sync, 'docker', side_effect=docker) as docker_mock:
            sync.sync_batch(Path('.'), containers, {'horizon': {}}, manifest, True)
        calls = [call.args for call in docker_mock.call_args_list]
        self.assertIn(('kill', '--signal', 'SIGTERM', 'container-id'), calls)
        self.assertFalse(any(call[0] == 'stop' for call in calls))

    def test_private_log_records_phase_and_rotates(self):
        with tempfile.TemporaryDirectory() as directory:
            original = list(sync.LOGGER.handlers)
            try:
                sync.configure_logging(Path(directory))
                handler = sync.LOGGER.handlers[-1]
                handler.maxBytes = 128
                sync.LOGGER.info('phase=verification duree_ms=1')
                sync.LOGGER.info('phase=copie duree_ms=2 ' + 'x' * 128)
                handler.flush()
                self.assertTrue((Path(directory) / 'dev-sync.log.1').is_file())
                self.assertIn('phase=copie', (Path(directory) / 'dev-sync.log').read_text(encoding='utf-8'))
            finally:
                for handler in sync.LOGGER.handlers[:]:
                    if handler not in original:
                        sync.LOGGER.removeHandler(handler)
                        handler.close()

    def test_worker_timeout_does_not_force_stop_or_copy(self):
        manifest = {'app/Example.php': ((0, 1, 0), 'digest')}
        containers = {'horizon': ('container-id', 'image-id')}
        def docker(*arguments, **kwargs):
            if arguments[0] == 'inspect':
                return b'[{"State":{"Running":true}}]'
            return b''
        with patch.object(sync, 'read_payload', return_value=b'content'), \
             patch.object(sync, 'inspect_service', return_value=('container-id', 'image-id')), \
             patch.object(sync, 'hashes'), patch.object(sync, 'missing_parents', return_value=[]), \
             patch.object(sync.time, 'monotonic', side_effect=[0, 331]), \
             patch.object(sync, 'docker', side_effect=docker) as docker_mock:
            with self.assertRaises(sync.SyncError):
                sync.sync_batch(Path('.'), containers, {'horizon': {}}, manifest, True)
        calls = [call.args for call in docker_mock.call_args_list]
        self.assertIn(('kill', '--signal', 'SIGTERM', 'container-id'), calls)
        self.assertFalse(any(call[0] in ('stop', 'cp', 'start') for call in calls))


if __name__ == '__main__':
    unittest.main()
