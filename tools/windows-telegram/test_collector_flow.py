import copy
import importlib.util
import unittest
from pathlib import Path
from unittest.mock import patch
from dot_signal import SOURCE_BOT_ID

# This file runs only in the temporary copy made by check_collector_patch.py.
@unittest.skipUnless(Path(__file__).with_name('kotlov_telegram.py').exists(),'Existing collector is tested separately on a temporary copy')
class ExistingCollectorFlow(unittest.TestCase):
    def test_existing_reducer_preserves_offset_dedup_and_ordinary_messages(self):
        path=Path(__file__).with_name('kotlov_telegram.py')
        spec=importlib.util.spec_from_file_location('collector_review_fixture',path)
        collector=importlib.util.module_from_spec(spec)
        with patch('urllib.request.urlopen',side_effect=AssertionError('Network forbidden')):
            spec.loader.exec_module(collector)
            group=-100123
            state={'chat_id':group,'bound_at':900,'offset':10,'messages':[{'update_id':9,'message_id':9,'date':950,'author':'Old','text':'existing','link':None}]}
            text='KOTLOV_DOT_V1 customer_message DOT-42\nhttps://kotlov.by/admin/crm-mail-threads/1426?dot_task=42'
            def event(n,sender=SOURCE_BOT_ID,chat=group):
                return {'update_id':n,'message':{'chat':{'id':chat,'type':'supergroup'},'message_id':n,'date':1000,'text':text,'from':{'id':sender,'is_bot':True,'first_name':'Kotlov_notification'}}}
            good=event(10);fake=event(11,sender=1);foreign=event(12,chat=-100999)
            missing=event(13);del missing['message']['from']['id']
            ordinary=event(14);ordinary['message']['text']='ordinary message'
            collector.reduce_updates(state,[good,fake,foreign,missing,ordinary],1001)
            self.assertEqual(15,state['offset'])
            self.assertEqual(5,len(state['messages']))
            self.assertNotIn('dot_signal',state['messages'][0])
            self.assertNotIn('telegram_source',state['messages'][0])
            self.assertEqual(SOURCE_BOT_ID,state['messages'][1]['telegram_source']['sender_id'])
            self.assertEqual(group,state['messages'][1]['telegram_source']['chat_id'])
            self.assertEqual(10,state['messages'][1]['telegram_source']['message_id'])
            self.assertEqual(1000,state['messages'][1]['telegram_source']['date'])
            self.assertTrue(state['messages'][1]['dot_signal']['trusted'])
            self.assertFalse(state['messages'][2]['dot_signal']['trusted'])
            self.assertFalse(state['messages'][3]['dot_signal']['trusted'])
            self.assertEqual('ordinary message',state['messages'][4]['text'])
            before=copy.deepcopy(state)
            collector.reduce_updates(state,[good,fake,foreign,missing,ordinary],1001)
            self.assertEqual(before,state)
