import copy
import hashlib
import unittest
from telegram_acceptance import BOT_ID,URL,match_receipt,text

class ManualReceiptTest(unittest.TestCase):
    def setUp(self):
        self.plan={'test_id':'a'*32,'chat_id':-100123,'issued_at':100,'expires_at':1000,'url':URL}
        self.receipt={'status':'accepted_verified','test_id':'a'*32,'chat_id':-100123,'source_bot_id':BOT_ID,'message_id':42,'telegram_date':150,'issued_at':100,'expires_at':1000,'text_sha256':hashlib.sha256(text(self.plan).encode()).hexdigest(),'url':URL}
        self.inbox={'chat_id':-100123,'messages':[{'message_id':42,'date':150,'update_id':12,'text':text(self.plan),'author':'Kotlov_notification'}]}
    def test_exact_api_message_and_existing_buffer_match_without_mutation(self):
        old=copy.deepcopy(self.inbox)
        result=match_receipt(self.plan,self.receipt,self.inbox,200)
        self.assertTrue(result['matched']);self.assertFalse(result['production_trust_enabled']);self.assertEqual(old,self.inbox)
    def test_same_name_other_message_id_or_missing_receipt_fails(self):
        self.inbox['messages'][0]['message_id']=43
        self.assertFalse(match_receipt(self.plan,self.receipt,self.inbox,200)['matched'])
        self.assertFalse(match_receipt(self.plan,{},self.inbox,200)['matched'])
    def test_wrong_group_wrong_sender_and_expiry_fail(self):
        for key,value in [('chat_id',-100999),('source_bot_id',1),('source_bot_id',None)]:
            receipt=dict(self.receipt);receipt[key]=value
            self.assertFalse(match_receipt(self.plan,receipt,self.inbox,200)['matched'])
        self.assertFalse(match_receipt(self.plan,self.receipt,self.inbox,1001)['matched'])
    def test_duplicate_rows_or_changed_payload_fail(self):
        self.inbox['messages'].append(copy.deepcopy(self.inbox['messages'][0]))
        self.assertFalse(match_receipt(self.plan,self.receipt,self.inbox,200)['matched'])
        self.inbox['messages'].pop();self.inbox['messages'][0]['text']+=' injected'
        self.assertFalse(match_receipt(self.plan,self.receipt,self.inbox,200)['matched'])

if __name__=='__main__':unittest.main()
