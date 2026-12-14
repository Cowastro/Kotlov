import json
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

import cv2
import numpy as np
import digitize_catalog_graphs as parser


class GraphDigitizationTest(unittest.TestCase):
    def chart(self, folder):
        image = np.full((1040, 1800, 3), 255, np.uint8)
        for x in range(116, 1757, 205):
            cv2.line(image, (x, 52), (x, 902), (232, 232, 232), 1)
        for y in range(52, 903, 170):
            cv2.line(image, (116, y), (1756, y), (232, 232, 232), 1)
        blue = (180, 119, 31)
        cv2.line(image, (321, 222), (1346, 392), blue, 6)
        for x in range(120, 300, 32):
            cv2.line(image, (x, 210), (x + 18, 210), blue, 6)
        for x in range(1380, 1650, 32):
            cv2.line(image, (x, 410), (x + 18, 410), blue, 6)
        path = Path(folder) / 'chart.png'
        cv2.imwrite(str(path), image)
        return path

    def ticks(self, crops):
        values = ['25', '20', '15', '10', '5', '0'] + [str(x) for x in range(0, 17, 2)] + ['Q, m3/h', 'H, m']
        self.assertEqual(len(values), len(crops))
        return [[value, .999] for value in values]

    def test_solid_domain_excludes_both_dashed_extrapolations(self):
        with tempfile.TemporaryDirectory() as folder:
            path = self.chart(folder)
            with patch.object(parser, 'recognize', self.ticks):
                result = parser.digitize(path)
            self.assertEqual('ready', result['status'])
            self.assertEqual(1, len(result['lines']))
            points = result['lines'][0]['points']
            self.assertGreater(points[0][0], 1.9)
            self.assertLess(points[-1][0], 12.1)
            self.assertLess(points[0][0], 2.1)
            self.assertGreater(points[-1][0], 11.9)
            q, h = points[len(points) // 2]
            self.assertAlmostEqual(21 - .5 * q, h, delta=.25)

    def test_wrong_units_and_inconsistent_ocr_are_not_accepted(self):
        with tempfile.TemporaryDirectory() as folder:
            path = self.chart(folder)
            def wrong_unit(crops):
                result = self.ticks(crops)
                result[-2] = ['Q, l/min', .999]
                return result
            with patch.object(parser, 'recognize', wrong_unit):
                with self.assertRaisesRegex(ValueError, 'units_unconfirmed'):
                    parser.digitize(path)
            def wrong_head_unit(crops):
                result = self.ticks(crops)
                result[-1] = ['H, MPa', .999]
                return result
            with patch.object(parser, 'recognize', wrong_head_unit):
                with self.assertRaisesRegex(ValueError, 'units_unconfirmed'):
                    parser.digitize(path)
            def wrong_tick(crops):
                result = self.ticks(crops)
                result[1] = ['200', .999]
                return result
            with patch.object(parser, 'recognize', wrong_tick):
                with self.assertRaisesRegex(ValueError, 'axis_inconsistent_ticks'):
                    parser.digitize(path)

    def test_source_checksum_is_checked_before_interpreting_pixels(self):
        with tempfile.TemporaryDirectory() as folder:
            self.chart(folder).rename(Path(folder) / ('0' * 64 + '.png'))
            output = Path(folder) / 'output'
            output.mkdir()
            result = parser.process(('0' * 64, folder, str(output), folder))
            self.assertEqual('review', result)
            record = json.loads((output / ('0' * 64 + '.json')).read_text())
            self.assertEqual('hash_mismatch', record['reason'])


if __name__ == '__main__':
    unittest.main()
