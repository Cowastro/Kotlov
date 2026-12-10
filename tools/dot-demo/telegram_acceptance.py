"""One manual test receipt joined with the EXISTING inbox. No polling and no writes to inbox."""
import argparse
import hashlib
import json
from pathlib import Path
import time

URL='http://127.0.0.1:8796/admin/crm-mail-threads/2?dot_task=2'
BOT_ID=8923779519

def text(plan):
    return 'KOTLOV_DOT_TEST_V1 new_synthetic_task DOT-2 TEST-'+plan['test_id']+'\n'+URL

def match_receipt(plan,receipt,inbox,now):
    if receipt.get('status')!='accepted_verified' or receipt.get('test_id')!=plan.get('test_id') or receipt.get('source_bot_id')!=BOT_ID:
        return {'matched':False,'reason':'verified_sender_receipt_required'}
    if type(plan.get('chat_id')) is not int or receipt.get('chat_id')!=plan['chat_id'] or inbox.get('chat_id')!=plan['chat_id']:
        return {'matched':False,'reason':'group_mismatch'}
    if plan.get('url')!=URL or not plan.get('issued_at',0)<=now<=plan.get('expires_at',0) or plan['expires_at']-plan['issued_at']>900:
        return {'matched':False,'reason':'invalid_or_expired_plan'}
    if type(receipt.get('message_id')) is not int or receipt['message_id'] <= 0 or type(receipt.get('telegram_date')) is not int or receipt.get('issued_at') != plan['issued_at'] or receipt.get('expires_at') != plan['expires_at']:
        return {'matched':False,'reason':'invalid_receipt_identity_or_window'}
    expected=text(plan)
    if receipt.get('text_sha256')!=hashlib.sha256(expected.encode()).hexdigest() or receipt.get('url')!=URL:
        return {'matched':False,'reason':'receipt_payload_mismatch'}
    rows=[row for row in inbox.get('messages',[]) if row.get('message_id')==receipt.get('message_id')]
    if len(rows)!=1:return {'matched':False,'reason':'one_real_buffer_row_required'}
    row=rows[0]
    if row.get('text')!=expected or row.get('date')!=receipt.get('telegram_date') or not plan['issued_at']<=row.get('date',0)<=plan['expires_at']:
        return {'matched':False,'reason':'buffer_payload_or_date_mismatch'}
    if 'sender_id' in row and row['sender_id']!=BOT_ID:return {'matched':False,'reason':'sender_id_mismatch'}
    return {'matched':True,'manual_test_only':True,'message_id':row['message_id'],'update_id':row.get('update_id'),'test_id':plan['test_id'],'url':URL,'production_trust_enabled':False}

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    sub=parser.add_subparsers(dest='mode',required=True)
    prepare=sub.add_parser('prepare');prepare.add_argument('--inbox',type=Path,required=True);prepare.add_argument('--plan',type=Path,required=True);prepare.add_argument('--fixture',type=Path,required=True)
    verify=sub.add_parser('verify');verify.add_argument('--inbox',type=Path,required=True);verify.add_argument('--plan',type=Path,required=True);verify.add_argument('--receipt',type=Path,required=True)
    args=parser.parse_args();inbox=json.loads(args.inbox.read_text(encoding='utf-8-sig'))
    if args.mode=='prepare':
        fixture=json.loads(args.fixture.read_text(encoding='utf-8-sig'))
        if fixture.get('task_id')!=2 or fixture.get('thread_id')!=2 or fixture.get('url')!=URL:
            raise ValueError('Only the prepared second isolated fixture is permitted')
        now=int(time.time());plan={'test_id':fixture['test_id'],'chat_id':inbox['chat_id'],'issued_at':now,'expires_at':now+900,'url':URL}
        with args.plan.open('x',encoding='utf-8') as file:json.dump(plan,file,ensure_ascii=False)
        print(json.dumps({'prepared_only':True,'expires_at':plan['expires_at'],'text':text(plan)},ensure_ascii=False));return
    plan=json.loads(args.plan.read_text(encoding='utf-8-sig'));receipt=json.loads(args.receipt.read_text(encoding='utf-8-sig'))
    print(json.dumps(match_receipt(plan,receipt,inbox,int(time.time())),ensure_ascii=False))

if __name__=='__main__':main()
