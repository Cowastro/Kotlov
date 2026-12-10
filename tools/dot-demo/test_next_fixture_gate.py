"""Synthetic next-task gate only. No Telegram, CRM, filesystem mutation or execution."""
import copy
import hashlib
import unittest
from telegram_acceptance import BOT_ID,fixture_text,match_receipt

class NextFixtureGateTest(unittest.TestCase):
    def setUp(self):
        self.fixture={'test_id':'c'*32,'task_id':8,'thread_id':8,'url':'http://127.0.0.1:8796/admin/crm-mail-threads/8?dot_task=8'}
        self.plan={'test_id':'c'*32,'chat_id':-100123,'issued_at':100,'expires_at':1000,'url':self.fixture['url']}
        payload=fixture_text(self.fixture);digest=hashlib.sha256(payload.encode()).hexdigest()
        self.receipt=dict(self.plan,status='accepted_verified',source_bot_id=BOT_ID,message_id=1234,telegram_date=150,text_sha256=digest)
        self.row={'update_id':12,'message_id':22,'date':150,'text':payload,'telegram_source':{'version':1,'sender_id':BOT_ID,'sender_is_bot':True,'chat_id':-100123,'chat_type':'group','forwarded':False,'sender_chat':False,'message_id':22,'date':150,'text_sha256':digest}}
    def gate(self):return match_receipt(self.plan,self.receipt,{'chat_id':-100123,'messages':[self.row]},200,fixture=self.fixture)
    def test_exact_new_task_has_separate_ids_and_does_not_mutate_source(self):
        original=copy.deepcopy(self.row);r=self.gate();self.assertTrue(r['matched']);self.assertEqual(self.fixture['url'],r['url']);self.assertEqual(original,self.row)
    def test_old_dot2_nonce_or_other_task_cannot_be_substituted(self):
        self.plan['test_id']='a'*32;self.assertEqual('fixture_plan_mismatch',self.gate()['reason'])
        self.setUp();self.row['text']=self.row['text'].replace('DOT-8','DOT-2');self.assertFalse(self.gate()['matched'])
    def test_external_url_extra_query_and_invalid_ids_fail(self):
        for change in ({'url':'https://kotlov.by/admin/crm-mail-threads/8?dot_task=8'},{'url':self.fixture['url']+'&other=1'},{'task_id':True},{'thread_id':0}):
            value=dict(self.fixture,**change)
            with self.assertRaises(ValueError):fixture_text(value)
    def test_missing_source_and_expiry_still_fail(self):
        del self.row['telegram_source'];self.assertFalse(self.gate()['matched'])
        self.setUp();self.assertFalse(match_receipt(self.plan,self.receipt,{'chat_id':-100123,'messages':[self.row]},1001,fixture=self.fixture)['matched'])
if __name__=='__main__':unittest.main()
