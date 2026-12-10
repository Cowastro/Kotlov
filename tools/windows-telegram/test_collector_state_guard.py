import copy
import json
from pathlib import Path
import tempfile
import unittest
from collector_state_guard import compare,snapshot

class StateGuardTest(unittest.TestCase):
    def test_append_preserves_old_rows_and_offset(self):
        before={'chat_id':-100123,'offset':10,'rows':{'9':'old'}}
        after={'chat_id':-100123,'offset':11,'rows':{'9':'old','10':'new'}}
        result=compare(before,after)
        self.assertTrue(all(result[k] for k in ('group_preserved','offset_monotonic','old_rows_preserved')))
    def test_changed_group_rewound_offset_or_changed_old_row_fail(self):
        before={'chat_id':-100123,'offset':10,'rows':{'9':'old'}}
        for field,value,flag in [('chat_id',-100999,'group_preserved'),('offset',9,'offset_monotonic'),('rows',{'9':'changed'},'old_rows_preserved'),('rows',{},'old_rows_preserved')]:
            after=copy.deepcopy(before);after[field]=value;self.assertFalse(compare(before,after)[flag])
    def test_snapshot_does_not_mutate_inbox_or_keep_message_text(self):
        with tempfile.TemporaryDirectory() as name:
            path=Path(name)/'inbox.json';value={'chat_id':-100123,'offset':10,'messages':[{'update_id':9,'text':'PRIVATE-BODY','message_id':402}]}
            original=json.dumps(value);path.write_text(original,encoding='utf-8')
            result=snapshot(path)
            self.assertNotIn('PRIVATE-BODY',json.dumps(result));self.assertEqual(original,path.read_text(encoding='utf-8'))
if __name__=='__main__':unittest.main()
