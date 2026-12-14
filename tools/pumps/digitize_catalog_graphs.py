"""Digitize only solid lines of the existing standard KOTLOV catalogue chart.
No external API, no curve extrapolation, no model/frequency inference.
Requires rapidocr-onnxruntime==1.4.4, opencv-python, numpy; run offline on SHA-pinned images.
"""
import argparse,hashlib,json,math,os,re,time,collections
from pathlib import Path
import cv2
import numpy as np
from rapidocr_onnxruntime import RapidOCR

PALETTE=[('blue','Синяя линия',(31,119,180)),('orange','Оранжевая линия',(255,127,14)),('green','Зелёная линия',(44,160,44)),('red','Красная линия',(214,39,40)),('purple','Фиолетовая линия',(148,103,189)),('brown','Коричневая линия',(140,86,75)),('pink','Розовая линия',(227,119,194)),('olive','Оливковая линия',(188,189,34)),('cyan','Голубая линия',(23,190,207))]
_ENGINE=None
_CACHE=None

def groups(values,gap=2):
 out=[]
 for value in values:
  if not out or value-out[-1][-1]>gap:out.append([int(value)])
  else:out[-1].append(int(value))
 return [int(round(float(np.mean(g)))) for g in out]

def normalize(im):
 gray=cv2.cvtColor(im,cv2.COLOR_BGR2GRAY) if im.ndim==3 else im
 mask=gray<190
 yy,xx=np.where(mask)
 if len(xx)<4:return np.full((32,32,3),255,np.uint8)
 b=(~mask[yy.min():yy.max()+1,xx.min():xx.max()+1]).astype(np.uint8)*255
 b=cv2.copyMakeBorder(b,6,6,6,6,cv2.BORDER_CONSTANT,value=255)
 return cv2.cvtColor(b,cv2.COLOR_GRAY2BGR)

def recognize(crops):
 global _ENGINE
 if _ENGINE is None:_ENGINE=RapidOCR(intra_op_num_threads=1,inter_op_num_threads=1,use_cls=False)
 norms=[normalize(c) for c in crops];keys=[hashlib.sha256(n.tobytes()+str(n.shape).encode()).hexdigest() for n in norms];known={};pending={}
 for k,n in zip(keys,norms):
  p=_CACHE/(k+'.json')
  if p.exists():known[k]=json.loads(p.read_text())
  else:pending[k]=n
 if pending:
  result,_=_ENGINE.text_rec(list(pending.values()))
  for k,res in zip(pending,result):
   known[k]=[res[0],float(res[1])];p=_CACHE/(k+'.json');tmp=p.with_suffix('.'+str(os.getpid())+'.tmp');tmp.write_text(json.dumps(known[k]));tmp.replace(p)
 return [known[k] for k in keys]

def number(text,score):
 text=text.strip().replace(',','.').replace(' ','')
 if score<.78 or not re.fullmatch(r'\d+(?:\.\d+)?',text):return None
 value=float(text)
 return value if math.isfinite(value) else None

def calibration(grid,crops,recognized):
 ticks=[]
 for px,(text,score) in zip(grid,recognized):
  n=number(text,score)
  if n is not None:ticks.append([px,n,round(score,4)])
 if len(ticks)<3:raise ValueError('axis_too_few_ticks')
 pp=np.array([t[0] for t in ticks],float);vv=np.array([t[1] for t in ticks],float)
 slope,offset=np.polyfit(pp,vv,1);residual=np.max(np.abs((slope*pp+offset)-vv))
 if abs(slope)<1e-10 or len(set(vv))!=len(vv) or residual>max(.0001,np.ptp(vv)*.0015) or np.ptp(pp)<np.ptp(grid)*.4:raise ValueError('axis_inconsistent_ticks')
 return dict(slope=float(slope),offset=float(offset),ticks=ticks,residual=float(residual))

def digitize(path):
 im=cv2.imread(str(path));h,w=im.shape[:2]
 if w!=1800 or h not in [1040,1094,1148,1202]:raise ValueError('unsupported_layout')
 rgb=cv2.cvtColor(im,cv2.COLOR_BGR2RGB).astype(np.int16)
 grid=(rgb.min(axis=2)>130)&(rgb.min(axis=2)<250)&((rgb.max(axis=2)-rgb.min(axis=2))<35)
 xs=groups(np.where(grid.sum(axis=0)>h*.5)[0]);ys=groups(np.where(grid.sum(axis=1)>w*.55)[0])
 if len(xs)<4 or len(ys)<4:raise ValueError('grid_not_found')
 left,right=xs[0],xs[-1];top,bottom=ys[0],ys[-1]
 if left>240 or left<80 or right<1600 or top>120 or bottom<h*.7:raise ValueError('grid_bounds')
 crops=[]
 for y in ys:
  strip=im[max(0,y-24):y+25,:left-7];gray=cv2.cvtColor(strip,cv2.COLOR_BGR2GRAY);n,lab,stats,_=cv2.connectedComponentsWithStats((gray<190).astype(np.uint8),8)
  boxes=sorted([s for s in stats[1:] if s[4]>3 and s[2]>1 and s[3]>2],key=lambda s:s[0]);sets=[]
  for b in boxes:
   if not sets or b[0]-max(v[0]+v[2] for v in sets[-1])>10:sets.append([b])
   else:sets[-1].append(b)
  target=max(sets,key=lambda g:max(v[0]+v[2] for v in g)) if sets else []
  x0=min((b[0] for b in target),default=0);x1=max((b[0]+b[2] for b in target),default=1)
  crops.append(strip[:,max(0,x0-3):x1+3])
 for i,x in enumerate(xs):
  half=int(min(np.diff(xs))/2)-5;crops.append(im[bottom+8:bottom+61,max(0,x-half):min(w,x+half)])
 crops.extend([im[bottom+60:min(h,bottom+116),right-190:min(w,right+30)],cv2.rotate(im[max(0,top-12):top+85,:46],cv2.ROTATE_90_CLOCKWISE)])
 text=recognize(crops);hc=calibration(ys,crops[:len(ys)],text[:len(ys)]);qc=calibration(xs,crops[len(ys):-2],text[len(ys):-2])
 if hc['slope']>=0 or qc['slope']<=0:raise ValueError('axis_direction')
 qunit=re.sub(r'\s','',text[-2][0]).lower();hunit=re.sub(r'\s','',text[-1][0]).lower()
 if not re.fullmatch(r'q[,.;:]?[mм][3³]/[yуhч4]\.?',qunit) or not re.fullmatch(r'h[,.;:]?[mм]\.?',hunit):raise ValueError('units_unconfirmed:'+qunit+':'+hunit)
 plot=rgb[top+3:bottom-2,left+3:right-2];lines=[]
 for color,label,ink in PALETTE:
  mask=(np.max(np.abs(plot-np.array(ink)),axis=2)<14).astype(np.uint8)
  # Closing only tiny antialias/crossing gaps; extrapolation dashes remain disconnected.
  mask=cv2.morphologyEx(mask,cv2.MORPH_CLOSE,np.ones((3,3),np.uint8))
  count,component,stats,_=cv2.connectedComponentsWithStats(mask,8)
  valid=[(i,s) for i,s in enumerate(stats[1:],1) if s[2]>(right-left)*.14 and s[4]>s[2]*1.3]
  if len(valid)>1:raise ValueError('ambiguous_same_color')
  for idx,stat in valid:
   x0=int(stat[0])+5;x1=int(stat[0]+stat[2])-6
   if x1<=x0:continue
   coords=[]
   for x in range(x0,x1+1):
    yy=np.where(component[:,x]==idx)[0]
    if len(yy):coords.append([x+left+3,float(np.median(yy))+top+3])
   if len(coords)<50 or len(coords)<(x1-x0)*.985:raise ValueError('curve_discontinuous')
   arr=np.array(coords);samples=np.linspace(arr[0,0],arr[-1,0],min(81,len(arr)));yy=np.interp(samples,arr[:,0],arr[:,1]);points=[[round(float(qc['slope']*x+qc['offset']),6),round(float(hc['slope']*y+hc['offset']),6)] for x,y in zip(samples,yy)]
   # Pixel reading uncertainty includes line thickness, axis fitting and interpolation residual.
   residual=float(np.max(np.abs(arr[:,1]-np.interp(arr[:,0],samples,yy))))
   error=math.ceil((abs(hc['slope'])*(5+residual)+hc['residual'])*1000)/1000
   if any(q<0 or v<0 for q,v in points):raise ValueError('negative_points')
   lines.append(dict(color=color,label=label,points=points,head_uncertainty_m=error,flow_uncertainty_m3h=round(abs(qc['slope'])*5,6),pixel_domain=[int(arr[0,0]),int(arr[-1,0])]))
 if not lines:raise ValueError('no_solid_curve')
 if len(lines)>9:raise ValueError('ambiguous_lines')
 return dict(status='ready',algorithm='catalog-solid-lines-v1',image_size=[w,h],axes=dict(q=qc,h=hc),units_ocr=text[-2:],lines=lines)

def process(args):
 sha,folder,output,cache=args
 global _CACHE;_CACHE=Path(cache);out=Path(output)/(sha+'.json')
 if out.exists():return json.loads(out.read_text())['status']
 try:
  p=Path(folder)/(sha+'.png')
  if hashlib.sha256(p.read_bytes()).hexdigest()!=sha:raise ValueError('hash_mismatch')
  result=digitize(p)
 except Exception as e:result=dict(status='review',reason=str(e)[:180])
 result['source_sha256']=sha;out.write_text(json.dumps(result,ensure_ascii=False,separators=(',',':')),encoding='utf-8');return result['status']

def main():
 p=argparse.ArgumentParser();p.add_argument('catalog');p.add_argument('images');p.add_argument('output');p.add_argument('--workers',type=int,default=2);p.add_argument('--limit',type=int,default=0);a=p.parse_args()
 rows=json.loads(Path(a.catalog).read_text(encoding='utf-8'));shas=list(dict.fromkeys(g['sha256'] for r in rows for g in r['graphs']));shas=shas[:a.limit] if a.limit else shas
 
 if not all(re.fullmatch('[a-f0-9]{64}',sha) for sha in shas):raise ValueError('Invalid source checksum')
 Path(a.output).mkdir(parents=True,exist_ok=True);cache=Path(a.output)/'ocr-cache';cache.mkdir(exist_ok=True)
 from concurrent.futures import ProcessPoolExecutor
 counts=collections.Counter();t=time.time()
 with ProcessPoolExecutor(max_workers=a.workers) as pool:
  for i,s in enumerate(pool.map(process,[(sha,a.images,a.output,str(cache)) for sha in shas]),1):
   counts[s]+=1
   if i%50==0:print(i,len(shas),dict(counts),'seconds',round(time.time()-t),flush=True)
 print('complete',dict(counts),'seconds',round(time.time()-t),flush=True)
if __name__=='__main__':main()
