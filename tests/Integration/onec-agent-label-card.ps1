param([string]$StateFile='', [string]$TaskFile='', [string]$ResultFile='')
$ErrorActionPreference='Stop'
$repo=Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
$tokens=$null;$errors=$null
$ast=[Management.Automation.Language.Parser]::ParseFile((Join-Path $repo 'public/downloads/onec-agent/agent.ps1'),[ref]$tokens,[ref]$errors)
if($errors.Count){throw ($errors|Out-String)}
foreach($f in $ast.FindAll({param($n) $n -is [Management.Automation.Language.FunctionDefinitionAst]},$false)){Invoke-Expression $f.Extent.Text}
$Utf8=New-Object Text.UTF8Encoding($false);$OData='http://fixture.invalid/';$ODataUser='fixture';$Out=Join-Path $env:TEMP ('card-out-'+[guid]::NewGuid()+'.json');$Body=Join-Path $env:TEMP ('card-body-'+[guid]::NewGuid()+'.json')
$key='bbbbbbbb-0000-0000-0000-000000000001';$setKey='bbbbbbbb-0000-0000-0000-000000000002';$kindKey='bbbbbbbb-0000-0000-0000-000000000003';$zero='00000000-0000-0000-0000-000000000000';$maker='eeeeeeee-0000-0000-0000-000000000001';$country='eeeeeeee-0000-0000-0000-000000000002';$importer='eeeeeeee-0000-0000-0000-000000000003'
function Reset-Fixture {
 $script:objects=@{};$script:writes=@();$script:lost='';$script:deny='';$script:errorMessage='';$script:duplicate=$false;$script:concurrent=$false;$script:reads=0
 $script:item=@{Ref_Key=$key;DataVersion='AAAAAAAB';IsFolder=$false;DeletionMark=$false;'Артикул'='FIXTURE-D150';'ВидНоменклатуры_Key'=$kindKey;'ИспользоватьУпаковки'=$false;'ИспользованиеХарактеристик'='НеИспользовать';'Производитель_Key'=$zero;'СтранаПроисхождения_Key'=$zero;'ПроизводительИмпортерКонтрагент_Key'=$zero;'ДополнительныеРеквизиты'=@();'Цена'=100;'Остаток'=17}
 $script:objects[$key]=$script:item;$script:objects[$setKey]=@{Ref_Key=$setKey;DataVersion='AAAAAAAB';DeletionMark=$false;IsFolder=$false;'ДополнительныеРеквизиты'=@()};$script:objects[$kindKey]=@{Ref_Key=$kindKey;DeletionMark=$false;'НаборСвойств_Key'=$setKey}
 foreach($r in @($maker,$country,$importer)){$script:objects[$r]=@{Ref_Key=$r;DeletionMark=$false;IsFolder=$false}}
 $script:barcode=@{'Номенклатура_Key'=$key;'Характеристика_Key'=$zero;'Упаковка_Key'=$zero;'Штрихкод'='4680205441370'}
 $script:plan=@{contract=2;item_key=$key;article='FIXTURE-D150';data_version='AAAAAAAB';set_key=$setKey;barcode='4680205441370';references=@(@{field='Производитель_Key';entity='Catalog_Производители';key=$maker;expected=$zero},@{field='СтранаПроисхождения_Key';entity='Catalog_СтраныМира';key=$country;expected=$zero},@{field='ПроизводительИмпортерКонтрагент_Key';entity='Catalog_Контрагенты';key=$importer;expected=$zero});properties=@()}
 $n=10;foreach($f in @('manufacturer','manufacturer_address','manufacturer_tax_id','importer_address','importer_tax_id','importer_contacts','purpose','warranty','barcode_type')){$n++;$v='CONFIRMED '+$f;if($f -eq 'barcode_type'){$v='EAN13'};$script:plan['properties']+=@{field=$f;name=('KOTLOVLabel_'+$f);key=('ffffffff-0000-0000-0000-'+$n.ToString('000000000000'));value=$v;proof='synthetic fixture only'}}
}
function Invoke-Curl($url,$method,$headers,$user,$body,$extra,$outFile,$headFile=''){
 $u=[Uri]::UnescapeDataString($url);$result=$null
 if($method -eq 'GET'){
  if($u -match 'InformationRegister_'){ $result=@{value=@($script:barcode)} }
  elseif($u -match '\?\$format=json&\$filter=Имя eq'){
   if($u -notmatch "Ref_Key eq guid'([^']+)'" ){throw 'Malformed property lookup'};$id=$matches[1];$r=@();if($script:objects.ContainsKey($id)){$r=@($script:objects[$id])};if($script:duplicate){$r=@(@{},@{})};$result=@{value=$r}
  }elseif($u -match "\(guid'([^']+)'\)"){
   $id=$matches[1];if(-not $script:objects.ContainsKey($id)){[IO.File]::WriteAllText($outFile,'{}',$Utf8);return '404'}
   if($id -eq $key){$script:reads++;if($script:concurrent -and $script:reads -eq 2){$script:item['DataVersion']='AAAAAAAZ'}}
   $result=$script:objects[$id]
  }else{throw ('Unexpected GET '+$u)}
  [IO.File]::WriteAllText($outFile,(New-SupplyJson).Serialize($result),$Utf8);return '200'
 }
 $b=(New-SupplyJson).DeserializeObject([IO.File]::ReadAllText($body,$Utf8));$script:writes+=@{url=$u;method=$method;body=$b;headers=$headers}
 if($script:deny){[IO.File]::WriteAllText($outFile,(New-SupplyJson).Serialize(@{'odata.error'=@{message=@{value=$script:errorMessage}}}),$Utf8);return $script:deny}
 if($method -eq 'POST' -and $u -match 'ChartOfCharacteristicTypes_'){
  [xml]$schema=Get-Content -LiteralPath (Join-Path $repo 'tests/Fixtures/product-labels/type-description.xml') -Encoding UTF8
  foreach($ct in $schema.SelectNodes('//*[local-name()="ComplexType"]')){
   if($ct.Name -eq 'TypeDescription'){$obj=$b['ValueType']}else{$obj=$b['ValueType'][$ct.Name]}
   foreach($field in $ct.SelectNodes('./*[local-name()="Property" and @Nullable="false"]')){if(-not $obj -or -not $obj.ContainsKey($field.Name)){throw ('Missing required 1C schema member: '+$ct.Name+'.'+$field.Name)}}
  }
  $b['DeletionMark']=$false;$script:objects[$b['Ref_Key']]=$b;return '201'}
 if($method -ne 'PATCH' -or $u -notmatch "\(guid'([^']+)'\)"){throw 'Unexpected write'}
 $id=$matches[1];$obj=$script:objects[$id];if($headers -notcontains ('If-Match: '+$obj['DataVersion'])){return '412'}
 foreach($k in $b.Keys){$obj[$k]=$b[$k]};$obj['DataVersion']='AAAAAAAC'
 if($script:lost -eq $id){$script:lost='';throw 'Outcome unknown after fixture apply'}
 return '204'
}
function Do-ODataRead($id,$lines){$script:upload=(New-SupplyJson).DeserializeObject((New-SupplyJson).Serialize($script:item));return @('read=1')}
function Lines {return ,@('label_card_plan|'+[Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes((New-SupplyJson).Serialize($script:plan))))}
$script:checks=0
function Check($ok,$why){$script:checks++;if(-not $ok){throw $why}}
function Fails($action,$match){$script:checks++;try{&$action}catch{if([string]$_ -like ('*'+$match+'*')){return};throw};throw ('Expected failure '+$match)}
if($StateFile -and $TaskFile -and $ResultFile){
 Reset-Fixture
 $state=(New-SupplyJson).DeserializeObject([IO.File]::ReadAllText($StateFile,$Utf8));$script:objects=$state['objects'];$script:item=$script:objects[$key];$script:barcode=$state['barcode']
 try{$data=Do-LabelCardRepair '5' ([IO.File]::ReadAllLines($TaskFile,$Utf8));$result=@{ok=$true;item=$script:upload;data=$data;writes=$script:writes}}
 catch{$result=@{ok=$false;error=[string]$_;writes=$script:writes}}
 [IO.File]::WriteAllText($StateFile,(New-SupplyJson).Serialize(@{objects=$script:objects;barcode=$script:barcode}),$Utf8)
 [IO.File]::WriteAllText($ResultFile,(New-SupplyJson).Serialize($result),$Utf8);exit 0
}
try {
 Reset-Fixture;[void](Do-LabelCardRepair '1' (Lines));Check ($script:writes.Count -eq 11) 'nine property definitions, set and one item patch';Check ($script:upload['Производитель_Key'] -eq $maker) 'reference readback';Check ($script:upload['ДополнительныеРеквизиты'].Count -eq 9) 'all properties read back';Check ($script:item['Цена'] -eq 100 -and $script:item['Остаток'] -eq 17) 'price and stock untouched';Check (($script:writes|Where-Object {$_.url -match 'Document_|InformationRegister_|AccumulationRegister_'}).Count -eq 0) 'no orders/reserves/barcode writes';Check (($script:writes|Where-Object {($_.headers -join '|') -match 'DataLoadMode'}).Count -eq 0) 'validation never disabled'
 [void](Do-LabelCardRepair '1' (Lines));Check ($script:writes.Count -eq 11) 'repeat is read only'
 Reset-Fixture;$script:item['DataVersion']='AAAAAAAZ';Fails {Do-LabelCardRepair '1' (Lines)} 'DataVersion';Check ($script:writes.Count -eq 0) 'stale version prevents metadata and item writes'
 Reset-Fixture;$script:duplicate=$true;Fails {Do-LabelCardRepair '1' (Lines)} 'Ambiguous';Check ($script:writes.Count -eq 0) 'ambiguous schema fails before any write'
 Reset-Fixture;$script:barcode['Штрихкод']='4680205441363';Fails {Do-LabelCardRepair '1' (Lines)} 'barcode';Check ($script:writes.Count -eq 0) 'changed barcode prevents all writes'
 Reset-Fixture;$script:plan['references'][1]['expected']=$maker;Fails {Do-LabelCardRepair '1' (Lines)} 'Nonempty';Check ($script:writes.Count -eq 0) 'filled country cannot be replaced'
 Reset-Fixture;$script:lost=$key;Fails {Do-LabelCardRepair '1' (Lines)} 'Outcome unknown';[void](Do-LabelCardRepair '1' (Lines));Check ($script:writes.Count -eq 11) 'lost item reply reconciled without second write'
 Reset-Fixture;$script:concurrent=$true;Fails {Do-LabelCardRepair '1' (Lines)} 'DataVersion changed';Check (($script:writes|Where-Object {$_.url -match 'Catalog_Номенклатура'}).Count -eq 0) 'concurrent edit protected'
 Reset-Fixture;$script:deny='403';Fails {Do-LabelCardRepair '1' (Lines)} 'HTTP 403';Check ($script:item['ДополнительныеРеквизиты'].Count -eq 0) 'access denial stops item write'
 Reset-Fixture;$script:plan['properties'][0]['field']='price';Fails {Do-LabelCardRepair '1' (Lines)} 'Invalid confirmed';Check ($script:writes.Count -eq 0) 'unrelated field rejected'
 Reset-Fixture;$script:objects[$kindKey]['НаборСвойств_Key']=$maker;Fails {Do-LabelCardRepair '1' (Lines)} 'another kind';Check ($script:writes.Count -eq 0) 'wrong set protected'
 Reset-Fixture;$script:item['Производитель_Key']=$country;$script:plan['references'][0]['expected']=$country;[void](Do-LabelCardRepair '1' (Lines));Check ($script:item['Производитель_Key'] -eq $maker) 'explicit replacement of wrong manufacturer only on expected old GUID'
 Reset-Fixture;$prop=$script:plan['properties'][0];$script:item['ДополнительныеРеквизиты']=@(@{LineNumber=1;'Свойство_Key'=$prop['key'];'Значение_Type'='Edm.String';'Значение'='already confirmed different';'ТекстоваяСтрока'=''});Fails {Do-LabelCardRepair '1' (Lines)} 'Nonempty property';Check ($script:writes.Count -eq 0) 'nonempty property never overwritten'
 Reset-Fixture;$other='ffffffff-0000-0000-0000-000000000099';$script:objects[$setKey]['ДополнительныеРеквизиты']=@(@{LineNumber=8;'Свойство_Key'=$other;'ПометкаУдаления'=$false;'ИмяПредопределенногоНабора'='original'});$script:item['ДополнительныеРеквизиты']=@(@{LineNumber=8;'Свойство_Key'=$other;'Значение_Type'='Edm.String';'Значение'='original value';'ТекстоваяСтрока'=''});[void](Do-LabelCardRepair '1' (Lines));Check ($script:item['ДополнительныеРеквизиты'][0]['Значение'] -eq 'original value' -and $script:item['ДополнительныеРеквизиты'][0]['LineNumber'] -eq 8) 'existing nomenclature rows and numbers preserved';Check ($script:objects[$setKey]['ДополнительныеРеквизиты'][0]['ИмяПредопределенногоНабора'] -eq 'original') 'existing set membership preserved'
 Reset-Fixture;$script:lost=$setKey;Fails {Do-LabelCardRepair '1' (Lines)} 'Outcome unknown';[void](Do-LabelCardRepair '1' (Lines));Check ($script:writes.Count -eq 11) 'lost set reply reconciles without duplicate schema or set patch'
 Reset-Fixture;$envelopePlanLines=Lines;$framed=@('task|1|onec_label_card_repair')+$envelopePlanLines+@('end');[void](Do-LabelCardRepair '1' $framed);Check ($script:writes.Count -eq 11) 'actual listener envelope accepted';[void](Do-LabelCardRepair '1' $framed);Check ($script:writes.Count -eq 11) 'framed repeat idempotent'
 Reset-Fixture;Fails {Do-LabelCardRepair '1' (@('task|2|onec_label_card_repair')+(Lines)+@('end'))} 'Invalid standalone';Check ($script:writes.Count -eq 0) 'foreign task envelope rejected'
 Reset-Fixture;Fails {Do-LabelCardRepair '1' (@('task|1|onec_item')+(Lines)+@('end'))} 'Invalid standalone';Check ($script:writes.Count -eq 0) 'foreign type envelope rejected'
 Reset-Fixture;$script:deny='500';$script:errorMessage='Fixture precise 1C rejection';Fails {Do-LabelCardRepair '1' (Lines)} 'Fixture precise 1C rejection';Check ($script:item['ДополнительныеРеквизиты'].Count -eq 0) 'structured 1C failure does not become success'
 Write-Output ('PASS: '+$script:checks+' standalone card checks; fixture only, no 1C/network')
} finally {Remove-Item -LiteralPath $Out,$Body -Force -ErrorAction SilentlyContinue}
