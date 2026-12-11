import copy
import hashlib
import unittest
from telegram_acceptance import BOT_ID,URL,match_receipt,text

class ManualReceiptTest(unittest.TestCase):
    def setUp(self):
        self.plan={'test_id':'a'*32,'chat_id':-100123,'issued_at':100,'expires_at':1000,'url':URL}
        digest=hashlib.sha256(text(self.plan).encode()).hexdigest()
        self.receipt={'status':'accepted_verified','test_id':'a'*32,'chat_id':-100123,'source_bot_id':BOT_ID,'message_id':3382,'telegram_date':150,'issued_at':100,'expires_at':1000,'text_sha256':digest,'url':URL}
        self.inbox={'chat_id':-100123,'messages':[{'message_id':402,'date':150,'update_id':12,'text':text(self.plan),'author':'Kotlov_notification','telegram_source':{'version':1,'sender_id':BOT_ID,'sender_is_bot':True,'chat_id':-100123,'chat_type':'group','forwarded':False,'sender_chat':False,'message_id':402,'date':150,'text_sha256':digest}}]}
    def check(self):return match_receipt(self.plan,self.receipt,self.inbox,200)
    def test_basic_group_two_account_ids_require_raw_source_and_never_renumber(self):
        old=copy.deepcopy(self.inbox);result=self.check()
        self.assertTrue(result['matched']);self.assertEqual(3382,result['sender_message_id']);self.assertEqual(402,result['receiver_message_id']);self.assertFalse(result['production_trust_enabled']);self.assertEqual(old,self.inbox)
    def test_old_buffer_without_source_fails_even_with_same_id_text_name_nonce_and_date(self):
        row=self.inbox['messages'][0];del row['telegram_source'];row['message_id']=3382
        self.assertEqual('raw_source_metadata_missing',self.check()['reason'])
    def test_same_name_missing_string_boolean_or_wrong_numeric_sender_fails(self):
        for value in (None,str(BOT_ID),True,1):
            self.inbox['messages'][0]['telegram_source']['sender_id']=value
            self.assertFalse(self.check()['matched'])
    def test_wrong_group_in_raw_event_or_root_is_rejected(self):
        self.inbox['messages'][0]['telegram_source']['chat_id']=-100999
        self.assertFalse(self.check()['matched'])
        self.setUp();self.inbox['chat_id']=-100999;self.assertFalse(self.check()['matched'])
    def test_supergroup_requires_shared_id_as_well_as_source(self):
        self.inbox['messages'][0]['telegram_source']['chat_type']='supergroup'
        self.assertEqual('supergroup_message_id_mismatch',self.check()['reason'])
        self.inbox['messages'][0]['message_id']=3382;self.inbox['messages'][0]['telegram_source']['message_id']=3382
        self.assertTrue(self.check()['matched'])
    def test_duplicate_nonce_event_changed_text_time_and_expired_window_fail(self):
        self.inbox['messages'].append(copy.deepcopy(self.inbox['messages'][0]));self.assertFalse(self.check()['matched'])
        self.setUp();self.inbox['messages'][0]['text']+=' injected';self.assertFalse(self.check()['matched'])
        self.setUp();self.inbox['messages'][0]['date']=151;self.assertFalse(self.check()['matched'])
        self.setUp();self.assertFalse(match_receipt(self.plan,self.receipt,self.inbox,1001)['matched'])
    def test_forward_or_anonymous_sender_or_modified_raw_evidence_fails(self):
        for field,value in [('forwarded',True),('sender_chat',True),('sender_is_bot',False),('message_id',9),('text_sha256','bad')]:
            self.setUp();self.inbox['messages'][0]['telegram_source'][field]=value;self.assertFalse(self.check()['matched'])
    def test_missing_receipt_and_mismatched_sender_receipt_fail(self):
        self.assertFalse(match_receipt(self.plan,{},self.inbox,200)['matched'])
        self.receipt['source_bot_id']=1;self.assertFalse(self.check()['matched'])

if __name__=='__main__':unittest.main()
