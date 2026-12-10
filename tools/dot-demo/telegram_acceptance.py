"""One manual test receipt joined with the EXISTING inbox. No polling and no writes to inbox."""
import argparse
import hashlib
import json
import re
from pathlib import Path
import time

URL='http://127.0.0.1:8796/admin/crm-mail-threads/2?dot_task=2'
BOT_ID=8923779519

def text(plan):
    return 'KOTLOV_DOT_TEST_V1 new_synthetic_task DOT-2 TEST-'+plan['test_id']+'\n'+URL

def fixture_text(fixture):
    if not isinstance(fixture,dict) or not isinstance(fixture.get('test_id'),str) or not re.fullmatch('[a-f0-9]{32}',fixture['test_id']) or type(fixture.get('task_id')) is not int or type(fixture.get('thread_id')) is not int or fixture['task_id']<1 or fixture['thread_id']<1:
        raise ValueError('Invalid explicit isolated fixture')
    url='http://127.0.0.1:8796/admin/crm-mail-threads/'+str(fixture['thread_id'])+'?dot_task='+str(fixture['task_id'])
    if fixture.get('url')!=url:raise ValueError('Only the exact prepared loopback fixture URL is allowed')
    return 'KOTLOV_DOT_TEST_V1 new_synthetic_task DOT-'+str(fixture['task_id'])+' TEST-'+fixture['test_id']+'\n'+url

def match_receipt(plan,receipt,inbox,now,*,fixture=None):
    expected_url=URL
    if fixture is not None:
        try:fixture_text(fixture)
        except ValueError:return {"matched":False,"reason":"invalid_explicit_fixture"}
        if plan.get("test_id")!=fixture["test_id"] or plan.get("url")!=fixture["url"]:
            return {"matched":False,"reason":"fixture_plan_mismatch"}
        expected_url=fixture["url"]
    if receipt.get('status')!='accepted_verified' or receipt.get('test_id')!=plan.get('test_id') or receipt.get('source_bot_id')!=BOT_ID:
        return {'matched':False,'reason':'verified_sender_receipt_required'}
    if type(plan.get('chat_id')) is not int or plan['chat_id']>=0 or type(receipt.get('chat_id')) is not int or receipt['chat_id']!=plan['chat_id'] or type(inbox.get('chat_id')) is not int or inbox['chat_id']!=plan['chat_id']:
        return {'matched':False,'reason':'group_mismatch'}
    if not isinstance(plan.get('test_id'),str) or not re.fullmatch('[a-f0-9]{32}',plan['test_id']) or plan.get('url')!=expected_url or type(plan.get('issued_at')) is not int or type(plan.get('expires_at')) is not int or not plan['issued_at']<=now<=plan['expires_at'] or not 0<plan['expires_at']-plan['issued_at']<=900:
        return {'matched':False,'reason':'invalid_or_expired_plan'}
    if type(receipt.get('message_id')) is not int or receipt['message_id']<=0 or type(receipt.get('telegram_date')) is not int or receipt.get('issued_at')!=plan['issued_at'] or receipt.get('expires_at')!=plan['expires_at']:
        return {'matched':False,'reason':'invalid_receipt_identity_or_window'}
    expected=fixture_text(fixture) if fixture is not None else text(plan);digest=hashlib.sha256(expected.encode()).hexdigest()
    if receipt.get('text_sha256')!=digest or receipt.get('url')!=expected_url:
        return {'matched':False,'reason':'receipt_payload_mismatch'}
    # Basic-group IDs belong to each account. Find one exact nonce/payload/date first,
    # then require the original numeric source evidence; a display name never suffices.
    rows=[row for row in inbox.get('messages',[]) if row.get('text')==expected and row.get('date')==receipt['telegram_date']]
    if len(rows)!=1:return {'matched':False,'reason':'one_exact_nonce_event_required'}
    row=rows[0];source=row.get('telegram_source')
    if not isinstance(source,dict) or type(source.get('version')) is not int or source['version']!=1:
        return {'matched':False,'reason':'raw_source_metadata_missing','receiver_message_id':row.get('message_id')}
    if type(source.get('sender_id')) is not int or source['sender_id']!=BOT_ID or source.get('sender_is_bot') is not True or source.get('forwarded') is not False or source.get('sender_chat') is not False:
        return {'matched':False,'reason':'raw_sender_not_verified'}
    if type(source.get('chat_id')) is not int or source['chat_id']!=plan['chat_id'] or source.get('chat_type') not in ('group','supergroup'):
        return {'matched':False,'reason':'raw_group_not_verified'}
    if type(row.get('message_id')) is not int or row['message_id']<=0 or type(row.get('update_id')) is not int or type(row.get('date')) is not int or not plan['issued_at']<=row['date']<=plan['expires_at'] or type(source.get('message_id')) is not int or source['message_id']!=row['message_id'] or type(source.get('date')) is not int or source['date']!=row['date'] or source.get('text_sha256')!=digest:
        return {'matched':False,'reason':'raw_payload_mismatch'}
    if source['chat_type']=='supergroup' and row['message_id']!=receipt['message_id']:
        return {'matched':False,'reason':'supergroup_message_id_mismatch'}
    return {'matched':True,'manual_test_only':True,'sender_message_id':receipt['message_id'],'receiver_message_id':row['message_id'],'update_id':row['update_id'],'test_id':plan['test_id'],'url':expected_url,'correlation':'basic_group_nonce_and_raw_source' if source['chat_type']=='group' else 'supergroup_shared_id_and_raw_source','production_trust_enabled':False}

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    sub=parser.add_subparsers(dest='mode',required=True)
    prepare=sub.add_parser('prepare');prepare.add_argument('--inbox',type=Path,required=True);prepare.add_argument('--plan',type=Path,required=True);prepare.add_argument('--fixture',type=Path,required=True)
    verify=sub.add_parser('verify');verify.add_argument('--inbox',type=Path,required=True);verify.add_argument('--plan',type=Path,required=True);verify.add_argument('--receipt',type=Path,required=True);verify.add_argument('--fixture',type=Path)
    args=parser.parse_args();inbox=json.loads(args.inbox.read_text(encoding='utf-8-sig'))
    if args.mode=='prepare':
        fixture=json.loads(args.fixture.read_text(encoding='utf-8-sig'))
        fixture_text(fixture)
        now=int(time.time());plan={'test_id':fixture['test_id'],'chat_id':inbox['chat_id'],'issued_at':now,'expires_at':now+900,'url':fixture['url']}
        with args.plan.open('x',encoding='utf-8') as file:json.dump(plan,file,ensure_ascii=False)
        print(json.dumps({'prepared_only':True,'expires_at':plan['expires_at'],'text':fixture_text(fixture)},ensure_ascii=False));return
    plan=json.loads(args.plan.read_text(encoding='utf-8-sig'));receipt=json.loads(args.receipt.read_text(encoding='utf-8-sig'))
    fixture=json.loads(args.fixture.read_text(encoding='utf-8-sig')) if args.fixture else None
    print(json.dumps(match_receipt(plan,receipt,inbox,int(time.time()),fixture=fixture),ensure_ascii=False))

if __name__=='__main__':main()
