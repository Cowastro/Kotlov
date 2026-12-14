import sys,json,re,time,collections,argparse
from pathlib import Path

import cv2,numpy as np
import digitize_catalog_graphs as mod
p=argparse.ArgumentParser();p.add_argument('results');p.add_argument('images');p.add_argument('output');a=p.parse_args()
mod._CACHE=Path(a.results)/'ocr-cache'
out=Path(a.output);out.mkdir(exist_ok=True)
t=time.time();counts=collections.Counter()
for i,p in enumerate(Path(a.results).glob('*.json')):
 sha=p.stem;target=out/p.name
 if target.exists():continue
 data=json.loads(p.read_text(encoding='utf-8'))
 if data['status']!='ready':continue
 im=cv2.imread(str(Path(a.images)/(sha+'.png')));rgb=cv2.cvtColor(im,cv2.COLOR_BGR2RGB).astype(np.int16);mask=(rgb.min(axis=2)>130)&(rgb.min(axis=2)<250)&((rgb.max(axis=2)-rgb.min(axis=2))<35);ys=mod.groups(np.where(mask.sum(axis=1)>im.shape[1]*.55)[0]);bottom=ys[-1]
 entries=[]
 for line in data['lines']:
  ink=next(x[2] for x in mod.PALETTE if x[0]==line['color']);m=(np.max(np.abs(rgb[bottom+60:]-np.array(ink)),axis=2)<14).astype(np.uint8)
  _,_,stats,_=cv2.connectedComponentsWithStats(m,8);boxes=[s for s in stats[1:] if s[2]>25 and s[3]<14]
  if boxes:
   x,y,w,h,area=max(boxes,key=lambda s:s[4]);entries.append((line,int(x+w+8),int(bottom+60+y+h/2),int(x)))
 labels={l['color']:('Кривая из карточки' if len(data['lines'])==1 else l['label']) for l in data['lines']}
 crops=[];items=[]
 for line,x,y,sx in entries:
  others=[other[3] for other in entries if other[3]>sx];end=min(others+[x+350])-8;crops.append(im[max(0,y-24):y+25,x:end]);items.append(line)
 if crops:
  for line,(txt,score) in zip(items,mod.recognize(crops)):
   norm=re.sub(r'[^a-zа-я0-9]','',txt.lower()).translate(str.maketrans({'с':'c','к':'k','о':'o','р':'p','т':'t','ь':'b'}));m=re.fullmatch(r'ckopoct[bь]?([1-6])',norm)
   if m and score>.75:labels[line['color']]='Скорость '+m.group(1)+' · '+line['label'].lower();counts['speed']+=1
 target.write_text(json.dumps(labels,ensure_ascii=False),encoding='utf-8');counts['graphs']+=1
 if counts['graphs']%100==0:print(dict(counts),'seconds',round(time.time()-t),flush=True)
print('labels_complete',dict(counts),flush=True)
