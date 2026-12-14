import json,urllib.request,urllib.parse,hashlib,time,concurrent.futures,collections,argparse,re
from pathlib import Path
p=argparse.ArgumentParser();p.add_argument('catalog');p.add_argument('images');a=p.parse_args()
rows=json.load(open(a.catalog,encoding='utf-8'));folder=Path(a.images);folder.mkdir(exist_ok=True,parents=True)
unique={g['sha256']:g['url'] for r in rows for g in r['graphs']}
def get(kv):
 sha,url=kv;p=folder/(sha+'.png')
 if not re.fullmatch('[a-f0-9]{64}',sha) or not url.startswith('/img/products/') or '..' in urllib.parse.unquote(urllib.parse.unquote(url)):return 'unsafe_url'
 if p.exists() and hashlib.sha256(p.read_bytes()).hexdigest()==sha:return 'cached'
 for attempt in range(3):
  try:
   req=urllib.request.Request('https://kotlov.by'+url,headers={'User-Agent':'KOTLOV catalogue graph review'})
   with urllib.request.urlopen(req,timeout=40) as r:b=r.read(8*1024*1024)
   if hashlib.sha256(b).hexdigest()!=sha:return 'hash_mismatch'
   p.write_bytes(b);time.sleep(.15);return 'downloaded'
  except Exception:time.sleep(1+attempt)
 return 'failed'
c=collections.Counter();t=time.time()
with concurrent.futures.ThreadPoolExecutor(max_workers=4) as pool:
 for i,status in enumerate(pool.map(get,unique.items()),1):
  c[status]+=1
  if i%100==0:print(i,len(unique),dict(c),'seconds',round(time.time()-t),flush=True)
print('complete',dict(c),flush=True)

if any(c[k] for k in ["failed","hash_mismatch","unsafe_url"]):raise SystemExit(1)
