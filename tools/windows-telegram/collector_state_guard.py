"""Read-only checks of the existing inbox. Snapshots contain hashes, never message text."""
import argparse
import hashlib
import json
from pathlib import Path

def snapshot(path):
    value=json.loads(path.read_text(encoding='utf-8-sig'))
    if type(value.get('chat_id')) is not int or type(value.get('offset')) is not int or not isinstance(value.get('messages'),list):
        raise ValueError('Invalid existing collector state')
    return {'chat_id':value['chat_id'],'offset':value['offset'],'rows':{str(r['update_id']):hashlib.sha256(json.dumps(r,sort_keys=True,ensure_ascii=False).encode()).hexdigest() for r in value['messages']}}

def compare(before,after):
    return {'group_preserved':before['chat_id']==after['chat_id'],'offset_monotonic':after['offset']>=before['offset'],
        'old_rows_preserved':all(after['rows'].get(k)==v for k,v in before['rows'].items()),'before_rows':len(before['rows']),'after_rows':len(after['rows'])}

def main():
    parser=argparse.ArgumentParser(description=__doc__);parser.add_argument('mode',choices=['capture','compare'])
    parser.add_argument('--inbox',type=Path,required=True);parser.add_argument('--snapshot',type=Path,required=True);args=parser.parse_args()
    after=snapshot(args.inbox)
    if args.mode=='capture':
        with args.snapshot.open('x',encoding='utf-8') as file:json.dump(after,file)
        print(json.dumps({'captured':True,'offset':after['offset'],'rows':len(after['rows'])}));return
    before=json.loads(args.snapshot.read_text(encoding='utf-8-sig'));result=compare(before,after);print(json.dumps(result))
    if not all(result[k] for k in ('group_preserved','offset_monotonic','old_rows_preserved')):raise SystemExit(2)
if __name__=='__main__':main()
