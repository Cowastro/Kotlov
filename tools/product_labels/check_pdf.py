"""Local acceptance: pip install pymupdf Pillow zxing-cpp (Windows/Python 3.10: zxing-cpp==2.2.0)."""
import sys
from pathlib import Path
import fitz
from PIL import Image
import zxingcpp

for name in sys.argv[1:]:
    pdf = fitz.open(name)
    expected_size = (40, 42) if '40x42' in name else (70, 100)
    actual = tuple(v * 25.4 / 72 for v in pdf[0].rect[2:])
    assert all(abs(a - b) < .01 for a, b in zip(actual, expected_size)), actual
    assert len(pdf) == 5
    decoded = []
    for i, page in enumerate(pdf):
        pix = page.get_pixmap(dpi=300 if expected_size[0] == 40 else 203)
        im = Image.frombytes('RGB', [pix.width, pix.height], pix.samples)
        codes = zxingcpp.read_barcodes(im)
        assert len(codes) == 1, (name, i, codes)
        decoded.append(codes[0].text)
        bars = [d['rect'] for d in page.get_drawings() if d['fill'] == (0, 0, 0)]
        assert bars, 'Barcode drawing is absent'
        top = min(b.y0 for b in bars)
        for block in page.get_text('dict')['blocks']:
            for line in block.get('lines', []):
                for span in line['spans']:
                    if span['text'] != codes[0].text:
                        assert span['bbox'][3] + 1 <= top, ('Text overlaps protected barcode area', name, i, span)
                        assert span['bbox'][0] >= 0 and span['bbox'][2] <= page.rect.width, span
        if i in (0, 3):
            pix = page.get_pixmap(dpi=300)
            Image.frombytes('RGB', [pix.width, pix.height], pix.samples).save(str(Path(name).with_suffix('')) + '-' + str(i+1) + '.png')
    assert decoded == ['4680205441370'] * 3 + ['2000000000015'] * 2, decoded
    print(Path(name).name, '5 pages', expected_size, 'all codes decoded; text stays outside barcode')
