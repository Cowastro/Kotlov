"""Apply the proposed patch ONLY to a temporary copy; never run setup/watch."""
import argparse
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

parser=argparse.ArgumentParser()
parser.add_argument('--collector',required=True,type=Path)
args=parser.parse_args()
root=Path(__file__).resolve().parent
if args.collector.name!='kotlov_telegram.py':
    parser.error('Expected the existing kotlov_telegram.py source (not its token or inbox).')
with tempfile.TemporaryDirectory(prefix='kotlov-collector-review-') as name:
    temp=Path(name)
    shutil.copy2(args.collector,temp/'kotlov_telegram.py')
    for file in ('dot_signal.py','test_dot_signal.py','test_collector_flow.py'):
        shutil.copy2(root/file,temp/file)
    original_tests=args.collector.with_name('test_bridge.py')
    if original_tests.exists():shutil.copy2(original_tests,temp/'test_bridge.py')
    subprocess.run(['git','apply','--no-index','--ignore-space-change','--check',str(root/'collector-dot-identity.patch')],cwd=temp,check=True)
    subprocess.run(['git','apply','--no-index','--ignore-space-change',str(root/'collector-dot-identity.patch')],cwd=temp,check=True)
    subprocess.run([sys.executable,'-m','unittest','discover','-v'],cwd=temp,check=True)
