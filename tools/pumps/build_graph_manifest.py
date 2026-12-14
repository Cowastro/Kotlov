import argparse,json,re,math,bisect,collections
from pathlib import Path
TYPES={'tsirkulyatsionnyie':'circulation','mnogostupenchatye-nasosy':'multistage','konsolnye-i-monoblochnye-nasosy':'monoblock','in-lain-nasosy':'monoblock','skvajinnye-nasosy':'borehole','drenajnyie':'drainage','nasosnyie-stantsii':'stations','poverhnostnyie':'surface','kanalizatsionnye-nasosy-sukhoy-ustanovki':'sewage'}

def numeric(value):
 return [float(x.replace(',','.')) for x in re.findall(r'(?<!\d)\d+(?:[.,]\d+)?',str(value))]

def build(catalog,results,labels,output,allow_incomplete=False):
 rows=json.loads(Path(catalog).read_text(encoding='utf-8'));counts=collections.Counter();records=[]
 for row in rows:
  image=row['graphs'][0];sha=image['sha256'];p=Path(results)/(sha+'.json')
  if not p.exists() and not allow_incomplete:raise ValueError('Missing digitization '+sha)
  d=json.loads(p.read_text(encoding='utf-8')) if p.exists() else {'status':'review','reason':'pending_digitization','lines':[]}
  if d.get('source_sha256',sha)!=sha:raise ValueError('Checksum mismatch')
  p=Path(labels)/(sha+'.json');names=json.loads(p.read_text(encoding='utf-8')) if p.exists() else {}
  lines=[];seen=set()
  for line in d.get('lines',[]):
   if line['color'] in seen:d={'status':'review','reason':'ambiguous_same_color','lines':[]};lines=[];break
   seen.add(line['color']);old=line['points'];indices=sorted(set(list(range(0,len(old),2))+[len(old)-1]));new=[old[i] for i in indices];xs=[x[0] for x in new];extra=0
   for q,h in old:
    j=min(len(new)-1,max(1,bisect.bisect_left(xs,q)));a,b=new[j-1],new[j];estimated=a[1]+(b[1]-a[1])*(q-a[0])/(b[0]-a[0]);extra=max(extra,abs(h-estimated))
   lines.append(dict(line,label=names.get(line['color'],line['label']),points=new,head_uncertainty_m=math.ceil((line['head_uncertainty_m']+extra)*1000)/1000))
  hz=set();rpm=set()
  for fact in row['facts']:
   key=fact['key'].lower();value=fact['value'];unit=(fact.get('unit') or '').lower();nums=numeric(value)
   if re.search('частот|frequency',key) and not re.search('вращ|оборот|скорост',key):
    if nums and all(n in [50,60] for n in nums):hz.update(int(n) for n in nums)
   if re.search('вращ|оборот|rpm',key) and (re.search('об.?/мин|rpm',key+' '+unit) or 'вращения' in key):
    if len(nums)==1 and nums[0]>0:rpm.add(int(nums[0]))
  kind=row.get('pump_type') or TYPES.get(row['category'])
  if not kind:raise ValueError('Unmapped pump category '+row['category'])
  if kind=='circulation' and re.search(r'\bin[- ]?line\b|ин[- ]?лайн',row['name'],re.I):kind='monoblock'
  installation={};power=re.findall(r'(?<!\d)(\d+(?:[.,]\d+)?)\s*(?:кВт|kW)(?![a-zа-я])',row['name'],re.I)
  if len(set(power))==1 and float(power[0].replace(',','.'))>0:installation['power_kw']=float(power[0].replace(',','.'))
  if re.search('горизонталь',row['name'],re.I):installation['orientation']='horizontal'
  elif re.search('вертикаль',row['name'],re.I):installation['orientation']='vertical'
  record={'product_id':row['product_id'],'sku':row['sku'],'brand':row['brand'],'expected_product_name':row['name'],'identity_hash':row['identity_hash'],'pump_type':kind,'source_url':image['url'],'source_sha256':sha,'status':d['status'],'reason':d.get('reason'),'frequency_hz':next(iter(hz)) if len(hz)==1 else None,'speed_rpm':next(iter(rpm)) if len(rpm)==1 and len(lines)==1 else None,'lines':lines,'calibration':{'algorithm':'catalog-solid-lines-v1','axes':d.get('axes'),'image_size':d.get('image_size'),'units_ocr':d.get('units_ocr'),'point_reduction':'alternate samples, conservative interpolation residual added'},'installation':installation}
  records.append(record);counts[d['status']]+=1;counts['lines']+=len(lines);counts['known_frequency']+=record['frequency_hz'] is not None
 Path(output).parent.mkdir(exist_ok=True,parents=True)
 with open(output,'w',encoding='utf-8',newline='\n') as f:
  for record in records:f.write(json.dumps(record,ensure_ascii=False,separators=(',',':'))+'\n')
 print('manifest',len(records),dict(counts),'bytes',Path(output).stat().st_size,flush=True)
 return records
if __name__=='__main__':
 p=argparse.ArgumentParser();p.add_argument('catalog');p.add_argument('results');p.add_argument('labels');p.add_argument('output');p.add_argument('--allow-incomplete',action='store_true');a=p.parse_args();build(a.catalog,a.results,a.labels,a.output,a.allow_incomplete)
