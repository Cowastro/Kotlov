param([string]$StateFile='', [string]$TaskFile='', [string]$ResultFile='')
$ErrorActionPreference='Stop'
$repo=Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
$tokens=$null;$errors=$null
$ast=[Management.Automation.Language.Parser]::ParseFile((Join-Path $repo 'public/downloads/onec-agent/agent.ps1'),[ref]$tokens,[ref]$errors)
if($errors.Count){throw ($errors|Out-String)}
foreach($f in $ast.FindAll({param($n) $n -is [Management.Automation.Language.FunctionDefinitionAst]},$false)){Invoke-Expression $f.Extent.Text}
$Utf8=New-Object Text.UTF8Encoding($false);$OData='http://one-c-fixture.invalid/odata/';$ODataUser='fixture-only';$Out=Join-Path $env:TEMP ('labels-out-'+[guid]::NewGuid()+'.json');$Body=Join-Path $env:TEMP ('labels-body-'+[guid]::NewGuid()+'.json')
$script:patches=0;$script:readbacks=0;$script:deny='';$script:lost=$false;$script:lastHeaders=@();$script:lastBody=$null;$script:upload=$null
function Invoke-Curl($url,$method,$headers,$user,$body,$extra,$outFile,$headFile=''){
 if($script:singleRun){$script:singleOutput=$outFile}
 $decoded=[Uri]::UnescapeDataString($url)
 if($method -eq 'GET'){
  if($decoded -match 'Catalog_Номенклатура'){[IO.File]::WriteAllText($outFile,(New-SupplyJson).Serialize($script:item),$Utf8);return '200'}
  if($decoded -match "guid'([0-9a-f-]+)'" -and $script:refs.ContainsKey($matches[1])){[IO.File]::WriteAllText($outFile,(New-SupplyJson).Serialize($script:refs[$matches[1]]),$Utf8);return '200'}
  [IO.File]::WriteAllText($outFile,'{}',$Utf8);return '404'
 }
 if($method -ne 'PATCH' -or $decoded -notmatch 'Catalog_Номенклатура'){throw 'Unexpected fixture request'}
 $script:patches++;$script:lastHeaders=$headers;$patch=(New-SupplyJson).DeserializeObject([IO.File]::ReadAllText($body,$Utf8));$script:lastBody=$patch
 if($script:deny){[IO.File]::WriteAllText($outFile,$script:errorBody,$Utf8);return $script:deny}
 if($headers -notcontains ('If-Match: '+$script:item['DataVersion'])){return '412'}
 foreach($k in $patch.Keys){$script:item[$k]=$patch[$k]};$script:item['DataVersion']='AAAAAAAC'
 if($script:lost){$script:lost=$false;throw 'Transport outcome unknown after fixture apply'}
 return '204'
}
function Do-ODataRead($id,$lines){$script:readbacks++;$script:upload=@{value=@((New-SupplyJson).DeserializeObject((New-SupplyJson).Serialize($script:item)))};return @('read=1')}
function Plan($key,$version,$changes){return @('label_contract|1',('label_item|'+$key),('label_version|'+[Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($version))),('label_changes|'+[Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes((New-SupplyJson).Serialize(@($changes))))))}
$key='bbbbbbbb-0000-0000-0000-000000000001';$property='ffffffff-0000-0000-0000-000000000001';$ref='eeeeeeee-0000-0000-0000-000000000001'
function Reset-Fixture {
 $script:patches=0;$script:readbacks=0;$script:deny='';$script:lost=$false;$script:upload=$null
 $script:item=@{Ref_Key=$key;DataVersion='AAAAAAAB';IsFolder=$false;DeletionMark=$false;Description='DEMO pipe';'Артикул'='TS.FIXTURE';'Цена'=100;'Остаток'=17;'Производитель_Key'='00000000-0000-0000-0000-000000000000';'ДополнительныеРеквизиты'=@(@{'Свойство_Key'=$property;'Значение_Type'='Edm.String';'Значение'='';'ТекстоваяСтрока'='';'LineNumber'=1})}
 $script:refs=@{};$script:refs[$ref]=@{Ref_Key=$ref;DeletionMark=$false;Description='DEMO maker'}
}
$DoneDir=Join-Path $env:TEMP ('labels-diag-'+[guid]::NewGuid());[void][IO.Directory]::CreateDirectory($DoneDir);$script:errorBody='{"odata.error":{"message":{"value":"1C validation: required manufacturer"}}}';
if($StateFile -and $TaskFile -and $ResultFile){
 # This mode is only a local fixture transport, never an actual 1C connection.
 $state=(New-SupplyJson).DeserializeObject([IO.File]::ReadAllText($StateFile,$Utf8));$script:item=$state['item'];$script:refs=$state['refs'];if(-not $script:refs){$script:refs=@{}}
 try{$data=Do-LabelItemUpdate '1' ([IO.File]::ReadAllLines($TaskFile,$Utf8));$result=@{ok=$true;parts=@{label_item_readback=$script:upload};data=$data}}
 catch{$result=@{ok=$false;error=[string]$_;parts=@{}}}
 $state['item']=$script:item;[IO.File]::WriteAllText($StateFile,(New-SupplyJson).Serialize($state),$Utf8);[IO.File]::WriteAllText($ResultFile,(New-SupplyJson).Serialize($result),$Utf8);exit 0
}

$script:checks=0
function Check($condition,$name){$script:checks++;if(-not $condition){throw $name}}
function Fails($action,$match){$script:checks++;try{&$action}catch{if([string]$_ -like ('*'+$match+'*')){return};throw};throw ('Expected failure: '+$match)}
$c=@{kind='additional';field='manufacturer_address';property_key=$property;column='Значение';value='DEMO confirmed address'}
Reset-Fixture;$lines=Plan $key 'AAAAAAAB' @($c);[void](Do-LabelItemUpdate '1' $lines)
Check ($script:patches -eq 1) 'one patch';Check ($script:readbacks -eq 1) 'reverse read';Check ($script:item['ДополнительныеРеквизиты'][0]['Значение'] -eq $c['value']) 'written field';Check ($script:item['Цена'] -eq 100 -and $script:item['Остаток'] -eq 17 -and $script:item['Артикул'] -eq 'TS.FIXTURE') 'unrelated facts preserved';Check ($script:lastBody.Keys.Count -eq 1) 'only extra table';Check (($script:lastHeaders -join '|') -notmatch 'DataLoadMode') 'ordinary write validation';[void](Do-LabelItemUpdate '1' $lines);Check ($script:patches -eq 1) 'repeat does not patch again'
Reset-Fixture;$script:item['DataVersion']='AAAAAAAD';Fails {Do-LabelItemUpdate '1' $lines} 'DataVersion';Check ($script:patches -eq 0) 'version conflict prevents write'
Reset-Fixture;$script:item['ДополнительныеРеквизиты'][0]['Значение']='Another value';Fails {Do-LabelItemUpdate '1' $lines} 'перезапись';Check ($script:patches -eq 0) 'nonempty fact protected'
foreach($code in @('403','412')){Reset-Fixture;$script:deny=$code;Fails {Do-LabelItemUpdate '1' $lines} ('HTTP '+$code);Check ($script:readbacks -eq 0 -and $script:item['ДополнительныеРеквизиты'][0]['Значение'] -eq '') 'denied patch cannot become confirmed'}
Reset-Fixture;$script:lost=$true;Fails {Do-LabelItemUpdate '1' $lines} 'outcome unknown';[void](Do-LabelItemUpdate '1' $lines);Check ($script:patches -eq 1 -and $script:readbacks -eq 1) 'unknown transport outcome is reconciled by read, not second patch'
Reset-Fixture;$bad=@{kind='additional';field='manufacturer_address';property_key=$property;column='Цена';value='900'};Fails {Do-LabelItemUpdate '1' (Plan $key 'AAAAAAAB' @($bad))} 'Недопустимое';Check ($script:patches -eq 0) 'price field rejected'
Reset-Fixture;$native=@{kind='reference';field='manufacturer';target='Производитель_Key';entity='Catalog_Производители';value=$ref};[void](Do-LabelItemUpdate '1' (Plan $key 'AAAAAAAB' @($native)));Check ($script:item['Производитель_Key'] -eq $ref) 'confirmed existing reference assigned';Check ($script:lastBody.Keys.Count -eq 1 -and $script:lastBody.ContainsKey('Производитель_Key')) 'only native reference changed'
Reset-Fixture;$script:refs[$ref]['DeletionMark']=$true;Fails {Do-LabelItemUpdate '1' (Plan $key 'AAAAAAAB' @($native))} 'Не подтверждена';Check ($script:patches -eq 0) 'deleted reference never assigned'
Reset-Fixture;$script:item['ДополнительныеРеквизиты'][0]['Ref_Key']=$key;$script:item['ДополнительныеРеквизиты']+=@{'Свойство_Key'='ffffffff-0000-0000-0000-000000000099';'Значение_Type'='Edm.String';'Значение'='unrelated';'ТекстоваяСтрока'='';LineNumber=2};[void](Do-LabelItemUpdate '1' $lines);Check ($script:lastBody['ДополнительныеРеквизиты'].Count -eq 2 -and $script:item['ДополнительныеРеквизиты'][1]['Значение'] -eq 'unrelated') 'unrelated rows preserved';Check (-not $script:lastBody['ДополнительныеРеквизиты'][0].ContainsKey('Ref_Key')) 'readonly owner key is not patched'
Reset-Fixture;$script:item['ДополнительныеРеквизиты'][0]['Ref_Key']=$ref;Fails {Do-LabelItemUpdate '1' $lines} 'другой';Check ($script:patches -eq 0) 'foreign row owner rejected'
Reset-Fixture;$script:deny='500';Fails {Do-LabelItemUpdate '901' $lines} 'required manufacturer';Check ($script:patches -eq 1 -and $script:readbacks -eq 0) 'failed write never retried or confirmed';$saved=Join-Path $DoneDir 'label-write-error-901.json';Check ([IO.File]::ReadAllText($saved,$Utf8) -eq $script:errorBody) 'raw first 1C response retained';[IO.File]::WriteAllText($Out,'{"later":"response overwritten"}',$Utf8);[void](Save-LabelWriteFailure '901' '500');Check ([IO.File]::ReadAllText($saved,$Utf8) -eq $script:errorBody) 'later response cannot overwrite first failure'
function Get-ItemReference($connection,$catalog,$key) {
 if ($catalog -eq 'Производители') {return $key}
 $reference=New-Object PSObject
 Add-Member -InputObject $reference -MemberType ScriptMethod -Name ПолучитьОбъект -Value {return $script:object}
 return $reference
}
function Invoke-ItemManufacturer($item,$change) {
 $connection=New-Object PSObject
 Add-Member -InputObject $connection -MemberType ScriptMethod -Name XMLString -Value {return $args[0]}
 Add-Member -InputObject $connection -MemberType ScriptMethod -Name GetUserMessages -Value {return ,@(@{Text='Отказ из 1С'})}
 $oldMaker=New-Object PSObject
 Add-Member -InputObject $oldMaker -MemberType ScriptMethod -Name УникальныйИдентификатор -Value {return $script:item['Производитель_Key']}
 $script:object=New-Object PSObject -Property @{Производитель=$oldMaker; Артикул=$item['Артикул']}
 Add-Member -InputObject $script:object -MemberType ScriptMethod -Name Записать -Value {
    $script:writes++
    if($script:reject){throw 'validation'}
    $script:item['Производитель_Key']=$this.Производитель
 }
 Write-ItemManufacturer $connection $item $change
}
$script:writes=0

Reset-Fixture;$previous='dddddddd-0000-0000-0000-000000000001';$script:item['Производитель_Key']=$previous;$casChange=@{kind='reference';field='manufacturer';target='Производитель_Key';entity='Catalog_Производители';value=$ref;expected=$previous};$casLines=Plan $key 'AAAAAAAB' @($casChange);$casLines[0]='label_contract|2';[void](Do-LabelItemUpdate '902' $casLines);Check ($script:item['Производитель_Key'] -eq $ref -and $script:writes -eq 1) 'explicit CAS changes only manufacturer';[void](Do-LabelItemUpdate '902' $casLines);Check ($script:patches -eq 0 -and $script:writes -eq 1) 'repeat CAS only rereads';Check ($script:item['Цена'] -eq 100 -and $script:item['Остаток'] -eq 17) 'CAS cannot change prices or stock'
Reset-Fixture;$script:item['Производитель_Key']=$previous;$script:reject=$true
Fails {Do-LabelItemUpdate '906' $casLines} 'Отказ из 1С'
Check ($script:writes -eq 2 -and $script:patches -eq 0 -and $script:item['Производитель_Key'] -eq $previous) 'native denial, no retry'
$script:reject=$false
Reset-Fixture;$script:item['Производитель_Key']=$ref; $badCas=@{};foreach($k in $casChange.Keys){$badCas[$k]=$casChange[$k]};$badCas['value']='eeeeeeee-0000-0000-0000-000000000002';$script:refs[$badCas['value']]=@{Ref_Key=$badCas['value'];DeletionMark=$false};$badLines=Plan $key 'AAAAAAAB' @($badCas);$badLines[0]='label_contract|2';Fails {Do-LabelItemUpdate '903' $badLines} 'CAS conflict';Check ($script:patches -eq 0) 'other current maker blocks CAS'
Reset-Fixture;Fails {Do-LabelItemUpdate '904' (Plan $key 'AAAAAAAB' @($casChange))} 'not allowed';Check ($script:patches -eq 0) 'legacy missing-only contract cannot replace'
Reset-Fixture;$other=Plan $key 'AAAAAAAB' @($c);$other[0]='label_contract|2';Fails {Do-LabelItemUpdate '905' $other} 'cannot write other fields';Check ($script:patches -eq 0) 'manufacturer contract cannot write extra properties'
Reset-Fixture;$script:item['Производитель_Key']=$previous
$Root=$DoneDir;$script:singleRun=$true
Fails {Invoke-SingleManufacturer $key 'TS.FIXTURE' 'aaaaaaab' $previous $ref} 'DataVersion'
Fails {Invoke-SingleManufacturer $key 'OTHER' 'AAAAAAAB' $previous $ref} 'артикул'
$answer=Invoke-SingleManufacturer $key 'TS.FIXTURE' 'AAAAAAAB' $previous $ref
Check ($answer -match '1C OK' -and $script:writes -eq 3 -and $script:patches -eq 0) 'single item verified after write'
Check ((Split-Path -Parent $script:singleOutput) -eq $Root -and (Split-Path -Leaf $script:singleOutput) -like 'item-read-*.json' -and -not (Test-Path -LiteralPath $script:singleOutput)) 'private response under agent root removed after read'
try { throw 'Внешнее соединение запрещено. Srvr=private;Usr=test;Pwd=hidden' }
catch { $safe = Format-ItemConnectionError $_ 'hidden' 'Srvr=private;' }
Check ($safe -match 'Внешнее соединение запрещено' -and $safe -notmatch 'private|hidden|test') 'COM reason retained without credentials'
try { throw 'failed a""b and a"b' }
catch { $safe = Format-ItemConnectionError $_ 'a"b' '' }
Check ($safe -notmatch 'a"+b') 'raw and escaped password redacted'
Write-Output ('PASS: '+$script:checks+' isolated label-agent checks; no network or production 1C')
