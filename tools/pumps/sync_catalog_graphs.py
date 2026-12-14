"""Bounded automatic worker. Reads only exported public identities and own published images.
No prices, customer data, credentials, partner APIs or extrapolation are involved.
"""
import argparse
import hashlib
import json
import os
import re
import subprocess
import sys
import urllib.request
from pathlib import Path
from urllib.parse import urlparse

os.environ.setdefault('OPENCV_IO_MAX_IMAGE_PIXELS', '4000000')

import digitize_catalog_graphs as parser
from build_graph_manifest import build


class OwnHostRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        checked_url(newurl)
        return super().redirect_request(req, fp, code, msg, headers, newurl)


def checked_url(url):
    if url.startswith('/') and not url.startswith('//'):
        url = 'https://kotlov.by' + url
    parsed = urlparse(url)
    if parsed.scheme != 'https' or parsed.netloc != 'kotlov.by' or re.search(r'[\x00-\x20\\]', url):
        raise ValueError('own_public_host_only')
    if not re.fullmatch(r'/(?:img|images|storage)/.+\.(?:png|jpe?g|webp)', parsed.path, re.I):
        raise ValueError('unsupported_source_path')
    return url


def download(url, sha, folder):
    if not re.fullmatch('[a-f0-9]{64}', sha):
        raise ValueError('invalid_checksum')
    opener = urllib.request.build_opener(OwnHostRedirect())
    request = urllib.request.Request(checked_url(url), headers={'User-Agent': 'KOTLOV automatic graph refresh'})
    chunks = []
    size = 0
    with opener.open(request, timeout=30) as response:
        while chunk := response.read(64 * 1024):
            size += len(chunk)
            if size > 20 * 1024 * 1024:
                raise ValueError('image_too_large')
            chunks.append(chunk)
    data = b''.join(chunks)
    if hashlib.sha256(data).hexdigest() != sha:
        raise ValueError('source_changed_during_download')
    path = folder / (sha + '.png')
    path.write_bytes(data)
    return path


def run(catalog, output, workspace, known_manifest):
    rows = json.loads(Path(catalog).read_text(encoding='utf-8'))
    if not isinstance(rows, list) or len(rows) > 100:
        raise ValueError('bounded_batch_required')
    work = Path(workspace)
    images, results, labels = [work / name for name in ['images', 'results', 'labels']]
    for folder in [images, results, labels, results / 'ocr-cache']:
        folder.mkdir(parents=True, exist_ok=True)
    parser._CACHE = results / 'ocr-cache'
    known = {}
    with open(known_manifest, encoding='utf-8') as stream:
        for line in stream:
            row = json.loads(line)
            if row['status'] == 'ready':
                known.setdefault(row['source_sha256'], row)
    completed, fresh = [], []
    for row in rows:
        image = row['graphs'][0]
        sha = image['sha256']
        checked_url(image['url'])
        if not re.fullmatch('[a-f0-9]{64}', sha):
            raise ValueError('invalid_checksum')
        if sha in known:
            source = known[sha]
            # Reuse only image geometry and labels, never a neighbour's Hz, rpm or installation.
            completed.append(dict(product_id=row['product_id'], sku=row['sku'], brand=row['brand'],
                expected_product_name=row['name'], identity_hash=row['identity_hash'], pump_type=row['pump_type'],
                source_url=image['url'], source_sha256=sha, status='ready', reason=None, frequency_hz=None,
                speed_rpm=None, lines=source['lines'], calibration=source['calibration'], installation={}, auto_token=row['auto_token']))
            continue
        try:
            path = download(image['url'], sha, images)
        except Exception:
            # Network failures are retried next run; never persisted as a bad graph.
            continue
        try:
            data = parser.digitize(path)
        except Exception as error:
            reason = str(error).split(':')[0]
            data = {'status': 'review', 'reason': reason if re.fullmatch('[a-z_]+', reason) else 'unrecognized_graph', 'lines': []}
        data['source_sha256'] = sha
        (results / (sha + '.json')).write_text(json.dumps(data, ensure_ascii=False), encoding='utf-8')
        fresh.append(row)
    if fresh:
        subprocess.run([sys.executable, str(Path(__file__).with_name('label_catalog_graphs.py')), str(results), str(images), str(labels)], check=True)
        batch = work / 'fresh.json'
        batch.write_text(json.dumps(fresh, ensure_ascii=False), encoding='utf-8')
        records = build(batch, results, labels, work / 'fresh.jsonl')
        tokens = {row['product_id']: row['auto_token'] for row in fresh}
        completed.extend(dict(row, auto_token=tokens[row['product_id']]) for row in records)
    with open(output, 'w', encoding='utf-8', newline='\n') as stream:
        for row in completed:
            stream.write(json.dumps(row, ensure_ascii=False, separators=(',', ':')) + '\n')
    print('graph_worker_completed=' + str(len(completed)), flush=True)
    print('graph_worker_retry=' + str(len(rows) - len(completed)), flush=True)


if __name__ == '__main__':
    arguments = argparse.ArgumentParser()
    arguments.add_argument('catalog')
    arguments.add_argument('output')
    arguments.add_argument('workspace')
    arguments.add_argument('--known', default='database/data/pump-catalog-graphs-2026-12-14.jsonl')
    args = arguments.parse_args()
    run(args.catalog, args.output, args.workspace, args.known)
