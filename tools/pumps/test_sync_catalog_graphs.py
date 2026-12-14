import json
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

import sync_catalog_graphs as worker
import digitize_catalog_graphs as parser
import test_digitize_catalog_graphs as fixtures


class AutomaticGraphRefreshTest(unittest.TestCase):
    def row(self):
        return dict(product_id=42, sku='SYNTHETIC', brand='TEST', name='Synthetic pump',
            identity_hash='b' * 64, category='tsirkulyatsionnyie', pump_type='circulation',
            graphs=[dict(url='/img/graph.png', sha256='a' * 64)], facts=[], auto_token='c' * 64)

    def files(self, root, row, known=[]):
        root = Path(root)
        catalog, manifest, output = [root / name for name in ['pending.json', 'known.jsonl', 'results.jsonl']]
        catalog.write_text(json.dumps([row]), encoding='utf-8')
        manifest.write_text(''.join(json.dumps(item) + '\n' for item in known), encoding='utf-8')
        return catalog, output, root / 'work', manifest

    def test_exact_sha_reuses_only_geometry_and_never_neighbour_execution_or_frequency(self):
        with tempfile.TemporaryDirectory() as root:
            source = dict(source_sha256='a' * 64, status='ready', lines=[{'points': [[1, 10], [3, 6]]}],
                calibration={'algorithm': 'synthetic'}, frequency_hz=60, speed_rpm=3600, installation={'power_kw': 99})
            paths = self.files(root, self.row(), [source])
            with patch.object(worker, 'download', side_effect=AssertionError('No download needed')):
                worker.run(*paths)
            result = json.loads(paths[1].read_text())
            self.assertEqual('SYNTHETIC', result['sku'])
            self.assertIsNone(result['frequency_hz'])
            self.assertIsNone(result['speed_rpm'])
            self.assertEqual({}, result['installation'])
            self.assertEqual('c' * 64, result['auto_token'])

    def test_new_image_goes_through_solid_curve_reader_and_preserves_duty_coordinates(self):
        with tempfile.TemporaryDirectory() as root:
            paths = self.files(root, self.row())
            fixture = fixtures.GraphDigitizationTest()
            image = fixture.chart(root)
            with patch.object(worker, 'download', return_value=image), patch.object(parser, 'recognize', fixture.ticks), patch.object(worker.subprocess, 'run'):
                worker.run(*paths)
            result = json.loads(paths[1].read_text())
            self.assertEqual('ready', result['status'])
            points = result['lines'][0]['points']
            self.assertGreater(points[0][0], 1.9)
            self.assertLess(points[-1][0], 12.1)
            q, h = points[len(points) // 2]
            self.assertAlmostEqual(21 - .5 * q, h, delta=.25)

    def test_network_failure_is_retried_but_unsupported_graph_is_reviewed(self):
        with tempfile.TemporaryDirectory() as root:
            paths = self.files(root, self.row())
            with patch.object(worker, 'download', side_effect=TimeoutError):
                worker.run(*paths)
            self.assertEqual('', paths[1].read_text())
            with patch.object(worker, 'download', return_value='synthetic'), patch.object(parser, 'digitize', side_effect=ValueError('unsupported_layout')), patch.object(worker.subprocess, 'run'):
                worker.run(*paths)
            result = json.loads(paths[1].read_text())
            self.assertEqual('review', result['status'])
            self.assertEqual([], result['lines'])

    def test_sources_and_redirects_cannot_leave_own_public_host(self):
        for url in ['https://evil.test/img/a.png', '//evil.test/img/a.png', 'https://kotlov.by@evil.test/img/a.png', '/admin/private.png']:
            with self.assertRaises(ValueError):
                worker.checked_url(url)
        self.assertEqual('https://kotlov.by/storage/graph.png', worker.checked_url('/storage/graph.png'))


if __name__ == '__main__':
    unittest.main()
