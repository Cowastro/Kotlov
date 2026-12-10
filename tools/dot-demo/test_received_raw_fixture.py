"""OFFLINE FIXTURE ONLY. Not a real Telegram receipt, never written to the Windows buffer."""
import copy
import hashlib
from pathlib import Path
import sys
import unittest
sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'windows-telegram'))
from dot_signal import annotate_dot_message
from telegram_acceptance import BOT_ID,URL,match_receipt,text

class ReceivedFixtureTest(unittest.TestCase):
    def fixture(self):
        plan={'test_id':'b'*32,'chat_id':-100123,'issued_at':100,'expires_at':1000,'url':URL}
        payload=text(plan);digest=hashlib.sha256(payload.encode()).hexdigest()
        receipt={'status':'accepted_verified','test_id':plan['test_id'],'source_bot_id':BOT_ID,'chat_id':-100123,'message_id':3382,'telegram_date':150,'issued_at':100,'expires_at':1000,'url':URL,'text_sha256':digest}
        raw={'chat':{'id':-100123,'type':'group'},'from':{'id':BOT_ID,'is_bot':True},'message_id':402,'date':150,'text':payload}
        row={'update_id':12,'message_id':402,'date':150,'text':payload,'author':'Fixture only','link':None}
        return plan,receipt,raw,row
    def test_fresh_raw_source_passes_fixture_gate_without_renumbering_or_crm_write(self):
        plan,receipt,raw,row=self.fixture();original=copy.deepcopy(raw)
        annotated=annotate_dot_message(row,raw,plan['chat_id'])
        result=match_receipt(plan,receipt,{'chat_id':plan['chat_id'],'messages':[annotated]},200)
        self.assertTrue(result['matched']);self.assertEqual(3382,result['sender_message_id']);self.assertEqual(402,result['receiver_message_id'])
        self.assertEqual(original,raw);self.assertNotIn('telegram_source',row);self.assertNotIn('dot_signal',annotated)
        self.assertFalse(result['production_trust_enabled'])
    def test_same_name_wrong_sender_raw_event_fails_and_old_row_is_not_upgraded(self):
        plan,receipt,raw,row=self.fixture();raw['from']={'id':1,'is_bot':True,'first_name':'Kotlov_notification'}
        self.assertFalse(match_receipt(plan,receipt,{'chat_id':plan['chat_id'],'messages':[annotate_dot_message(row,raw,plan['chat_id'])]},200)['matched'])
        self.assertEqual('raw_source_metadata_missing',match_receipt(plan,receipt,{'chat_id':plan['chat_id'],'messages':[row]},200)['reason'])
if __name__=='__main__':unittest.main()
