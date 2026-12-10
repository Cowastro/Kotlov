import copy
import unittest
from dot_signal import SOURCE_BOT_ID, annotate_dot_message, classify_dot_message

TEXT='KOTLOV_DOT_V1 customer_message DOT-42\nhttps://kotlov.by/admin/crm-mail-threads/1426?dot_task=42'
GROUP=-100123

def event():
    return {'chat':{'id':GROUP,'type':'supergroup'},'from':{'id':SOURCE_BOT_ID,'is_bot':True,'first_name':'Kotlov_notification'},'text':TEXT}

class DotSourceTest(unittest.TestCase):
    def test_isolated_test_protocol_never_enables_production_trust(self):
        value=event();value['text']='KOTLOV_DOT_TEST_V1 new_synthetic_task DOT-2 TEST-'+'a'*32+'\nhttp://127.0.0.1:8796/admin/crm-mail-threads/2?dot_task=2'
        self.assertIsNone(classify_dot_message(value,GROUP))
        annotated=annotate_dot_message({'text':value['text']},value,GROUP)
        self.assertNotIn('dot_signal',annotated)
        self.assertEqual(SOURCE_BOT_ID,annotated['sender_id'])
    def test_numeric_identity_and_bound_group(self):
        self.assertTrue(classify_dot_message(event(),GROUP)['trusted'])
    def test_same_display_name_wrong_or_missing_id(self):
        for sender in ({'id':1,'is_bot':True,'first_name':'Kotlov_notification'}, {'is_bot':True,'first_name':'Kotlov_notification'}, {'id':str(SOURCE_BOT_ID),'is_bot':True}, {'id':SOURCE_BOT_ID,'is_bot':False}):
            value=event();value['from']=sender
            self.assertFalse(classify_dot_message(value,GROUP)['trusted'])
    def test_wrong_group_and_unbound_group(self):
        value=event();value['chat']['id']=-100999
        self.assertFalse(classify_dot_message(value,GROUP)['trusted'])
        self.assertFalse(classify_dot_message(event(),None)['trusted'])
    def test_forged_forward_and_anonymous_sender(self):
        for key in ('forward_origin','sender_chat'):
            value=event();value[key]={'type':'channel'}
            self.assertFalse(classify_dot_message(value,GROUP)['trusted'])
    def test_id_mismatch_extra_body_or_foreign_url(self):
        for text in (TEXT.replace('dot_task=42','dot_task=99'),TEXT+'\nClient body',TEXT.replace('kotlov.by','evil.example'),TEXT.replace('DOT-42','DOT-0')):
            value=event();value['text']=text
            self.assertFalse(classify_dot_message(value,GROUP)['trusted'])
    def test_ordinary_row_is_additive_and_history_is_not_backfilled(self):
        row={'author':'Ordinary sender','text':'hello','update_id':5};old=copy.deepcopy(row)
        value=event();value['text']='hello'
        annotated=annotate_dot_message(row,value,GROUP)
        self.assertEqual(old,row)
        self.assertNotIn('dot_signal',annotated)
        self.assertEqual('hello',annotated['text'])
        self.assertNotIn('sender_id',row)
        self.assertEqual(SOURCE_BOT_ID,annotated['sender_id'])

if __name__=='__main__':unittest.main()
