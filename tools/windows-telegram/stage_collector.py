"""Prepare code for a later controlled switch; never stop/start or modify the live collector."""
import argparse
import hashlib
import json
from pathlib import Path
import shutil
import subprocess

EXPECTED='2cef8a90d803faa2683263bd0dbf7e6540b7368a2fd42936efc9fc339061a646'
def digest(data):return hashlib.sha256(data).hexdigest()

def observation(path):
    value=json.loads(path.read_text(encoding='utf-8-sig'))
    return {'group_sha256':digest(str(value['chat_id']).encode()),'offset':value['offset'],
        'rows':len(value['messages']), 'row_hashes':{str(r['update_id']):digest(json.dumps(r,sort_keys=True,ensure_ascii=False).encode()) for r in value['messages']}}

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--collector',type=Path,required=True);parser.add_argument('--inbox',type=Path,required=True);parser.add_argument('--output',type=Path,required=True)
    args=parser.parse_args();root=Path(__file__).resolve().parent
    source=args.collector.resolve();output=args.output.resolve()
    if source.name!='kotlov_telegram.py' or output.exists() or output==source.parent or source.parent in output.parents:
        parser.error('Use a NEW isolated staging directory outside the collector directory')
    original=source.read_bytes()
    if digest(original)!=EXPECTED:parser.error('Live source changed; review before staging')
    before=observation(args.inbox)
    output.mkdir(parents=True)
    (output/'kotlov_telegram.original.py').write_bytes(original)
    (output/'kotlov_telegram.py').write_bytes(original)
    shutil.copy2(root/'dot_signal.py',output/'dot_signal.py')
    subprocess.run(['git','apply','--no-index','--ignore-space-change','--check',str(root/'collector-dot-identity.patch')],cwd=output,check=True)
    subprocess.run(['git','apply','--no-index','--ignore-space-change',str(root/'collector-dot-identity.patch')],cwd=output,check=True)
    after=observation(args.inbox)
    if digest(source.read_bytes())!=EXPECTED:raise RuntimeError('Live source changed during staging')
    manifest={'prepared_only':True,'live_source_sha256':EXPECTED,'staged_source_sha256':digest((output/'kotlov_telegram.py').read_bytes()),
        'module_sha256':digest((output/'dot_signal.py').read_bytes()),'before':before,'after':after,
        'offset_monotonic':after['offset']>=before['offset'],'old_rows_still_present':all(after['row_hashes'].get(k)==v for k,v in before['row_hashes'].items()),
        'never_restore_buffer':True,'processes_changed':False}
    (output/'manifest.json').write_text(json.dumps(manifest,indent=2),encoding='utf-8')
    print(json.dumps({k:v for k,v in manifest.items() if k not in ('before','after')},indent=2))
if __name__=='__main__':main()
