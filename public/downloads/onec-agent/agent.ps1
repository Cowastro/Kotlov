# KOTLOV agent for the 1C server (PowerShell 2.0, curl.exe next to it). Version 28: native invoice order numbering and guarded draft repair.
# Takes tasks from kotlov.by one at a time, does them in 1C through the local OData publication and reports back.
# Task kinds: price_batch — an UNPOSTED «Установка цен номенклатуры»; onec_order — an UNPOSTED «Заказ клиента»;
# onec_item — a new «Номенклатура» (only when 1C has no item with that article); onec_supplier_order — an UNPOSTED «Заказ поставщику»;
# odata_read, doc_status — read-only lists of 1C; onec_order_supply — supply actions of a posted open order.
#   agent.ps1 -Check   read-only check: the site key and the 1C OData user work
#   agent.ps1          one run (the scheduler starts it every 5 minutes): does every task waiting in the queue
param([switch]$Check, [string]$NativeProbe, [switch]$Listen)

$ErrorActionPreference = 'Stop'
$AgentVersion = '28'
$Root = Split-Path -Parent $MyInvocation.MyCommand.Path
$Curl = Join-Path $Root 'curl\bin\curl.exe'
$ConfigPath = Join-Path $Root 'agent.config'
$LogPath = Join-Path $Root 'agent.log'
$DoneDir = Join-Path $Root 'done'
$Utf8 = New-Object System.Text.UTF8Encoding($false)
Add-Type -AssemblyName System.Security

function Log([string]$text) {
    $line = (Get-Date -Format 'yyyy-MM-dd HH:mm:ss') + ' ' + $text
    [IO.File]::AppendAllText($LogPath, $line + "`r`n", $Utf8)
    Write-Host $line
}

function Unprotect([string]$b64) {
    $bytes = [Security.Cryptography.ProtectedData]::Unprotect([Convert]::FromBase64String($b64), $null,
        [Security.Cryptography.DataProtectionScope]::LocalMachine)
    return $Utf8.GetString($bytes)
}

function Read-Config {
    if (-not (Test-Path $ConfigPath)) { throw 'Нет agent.config: сначала запустите setup.ps1' }
    $c = @{}
    foreach ($l in [IO.File]::ReadAllLines($ConfigPath, $Utf8)) {
        $i = $l.IndexOf('=')
        if ($i -gt 0) { $c[$l.Substring(0, $i).Trim()] = $l.Substring($i + 1).Trim() }
    }
    return $c
}

# A value for curl's config file: one line in double quotes, \ and " escaped (a line break would end the value and
# break the config, e.g. a 1C error text of several lines).
function Q([string]$s) { return '"' + ($s -replace '[\r\n\t]+', ' ').Replace('\', '\\').Replace('"', '\"') + '"' }

# A JSON string.
function Js([string]$s) { return '"' + $s.Replace('\', '\\').Replace('"', '\"') + '"' }

# One HTTP call through curl. Secrets go through a temporary config file, never the command line.
# Returns the HTTP status; the answer is in $outFile.
function Invoke-Curl([string]$url, [string]$method, [string[]]$headers, [string]$user, [string]$bodyFile, [string[]]$form, [string]$outFile, [string]$responseHeaders = '') {
    $cfg = [IO.Path]::GetTempFileName()
    $lines = @('silent', 'show-error', 'max-time = 300', ('url = ' + (Q $url)), ('output = ' + (Q $outFile)), ('write-out = "%{http_code}"'))
    if ($method) { $lines += 'request = ' + (Q $method) }
    if ($responseHeaders) { $lines += 'dump-header = ' + (Q $responseHeaders) }
    foreach ($h in $headers) { $lines += 'header = ' + (Q $h) }
    if ($user) { $lines += 'user = ' + (Q $user) }
    if ($bodyFile) { $lines += 'data-binary = ' + (Q ('@' + $bodyFile)) }
    foreach ($f in $form) { $lines += 'data-urlencode = ' + (Q $f) }
    try {
        [IO.File]::WriteAllText($cfg, ($lines -join "`n") + "`n", $Utf8)
        $code = & $Curl -K $cfg
        if ($LASTEXITCODE -ne 0) { throw ('curl ' + $LASTEXITCODE + ' на ' + $url) }
        return [string]$code
    } finally {
        Remove-Item $cfg -Force -ErrorAction SilentlyContinue
    }
}

function Read-Answer([string]$file) {
    if (Test-Path $file) { return [IO.File]::ReadAllText($file, $Utf8) }
    return ''
}

$cfg = Read-Config
$Site = $cfg['site'].TrimEnd('/')
$OData = $cfg['odata'].TrimEnd('/') + '/'
$SiteHeaders = @(('Authorization: Bearer ' + (Unprotect $cfg['site_key'])), ('X-Kotlov-Agent: ' + $AgentVersion))
$ODataUser = $cfg['odata_user'] + ':' + (Unprotect $cfg['odata_password'])
$Out = Join-Path $Root 'last-answer.txt'
$Body = Join-Path $Root 'last-body.json'

if ($Check) {
    Log ('Агент версии ' + $AgentVersion)
    $code = Invoke-Curl ($Site + '/1c/agent/ping') 'GET' $SiteHeaders $null $null @() $Out
    if ($code -eq '200') { Log 'Сайт: ключ агента принят' } else { Log ('Сайт: ошибка ' + $code + ' ' + (Read-Answer $Out)) }

    $types = $OData + [Uri]::EscapeDataString('Catalog_ВидыЦен') + '?$format=json&$select=Description'
    $code = Invoke-Curl $types 'GET' @('Accept: application/json') $ODataUser $null @() $Out
    if ($code -eq '200') { Log ('1С: виды цен прочитаны: ' + ((Read-Answer $Out) -replace '\s+', ' ')) } else { Log ('1С: ошибка ' + $code + ' ' + (Read-Answer $Out)) }
    exit 0
}

# ---- price_batch: «Установка цен номенклатуры» like the ones made by hand, one row per item and price type ----
function Do-PriceBatch([string[]]$lines) {
    $comment = ''; $currency = ''; $types = @(); $rows = @()
    foreach ($l in $lines) {
        $p = $l.Split('|')
        switch ($p[0]) {
            'comment' { $comment = $p[1] }
            'currency' { $currency = $p[1] }
            'type' { $types += $p[1] }
            'row' { $rows += ,$p }
        }
    }
    if ($rows.Count -eq 0) { throw 'В пакете нет строк' }

    $zero = '00000000-0000-0000-0000-000000000000'
    $sb = New-Object System.Text.StringBuilder
    [void]$sb.Append('{"Date":' + (Js (Get-Date -Format 'yyyy-MM-ddTHH:mm:ss')) + ',"Комментарий":' + (Js $comment) + ',"Товары":[')
    $n = 0
    foreach ($r in $rows) {
        $n++
        if ($n -gt 1) { [void]$sb.Append(',') }
        $manual = 'false'
        if ($r[5] -eq '1') { $manual = 'true' }
        $line = '{"LineNumber":"' + $n + '","Номенклатура_Key":' + (Js $r[1]) + ',"Характеристика_Key":' + (Js $r[2])
        $line += ',"Упаковка_Key":' + (Js $zero) + ',"ВидЦены_Key":' + (Js $r[3]) + ',"Цена":' + $r[4]
        $line += ',"ЦенаИзмененаВручную":' + $manual + ',"Формула":' + (Js $r[6]) + ',"Валюта_Key":' + (Js $currency) + '}'
        [void]$sb.Append($line)
    }
    [void]$sb.Append('],"ВидыЦен":[')
    $n = 0
    foreach ($t in $types) {
        $n++
        if ($n -gt 1) { [void]$sb.Append(',') }
        [void]$sb.Append('{"LineNumber":"' + $n + '","ВидЦены_Key":' + (Js $t) + '}')
    }
    [void]$sb.Append(']}')
    [IO.File]::WriteAllText($Body, $sb.ToString(), $Utf8)

    $url = $OData + [Uri]::EscapeDataString('Document_УстановкаЦенНоменклатуры') + '?$format=json'
    $code = Invoke-Curl $url 'POST' @('Content-Type: application/json; charset=utf-8', 'Accept: application/json') $ODataUser $Body @() $Out
    $answer = Read-Answer $Out
    if ($code -ne '201' -and $code -ne '200') { throw ('1С ответила ' + $code + ': ' + $answer) }

    $number = ''; $key = ''
    if ($answer -match '"Number"\s*:\s*"([^"]*)"') { $number = $matches[1] }
    if ($answer -match '"Ref_Key"\s*:\s*"([0-9a-fA-F-]{36})"') { $key = $matches[1] }
    return @(('document_number=' + $number), ('document_key=' + $key))
}

# ---- odata_read: GET the 1C lists the site asked for and upload each answer as it is (read only) ----
# Legacy .NET can leave apostrophes unescaped. Keep the strict GET allowlist.
function Get-LabelItemReadbackPath([string]$key) {
    if ($key -notmatch '^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}\z') { throw 'Invalid readback GUID' }
    return ([Uri]::EscapeDataString('Catalog_Номенклатура') + '?$format=json&$filter=Ref_Key%20eq%20guid%27' + $key + '%27&$top=2')
}

function Do-ODataRead([string]$id, [string[]]$lines) {
    $n = 0
    foreach ($l in $lines) {
        $p = $l.Split('|')
        if ($p[0] -ne 'get') { continue }
        $name = $p[1]; $path = $p[2]
        # Only a path inside the OData publication: no other host, no other folder.
        if ($name -notmatch '^[a-z0-9_]+$' -or $path -notmatch '^[A-Za-z0-9%_.~-]+(/Balance|/SliceLast)?\?[A-Za-z0-9%_.~$=&-]+$') { throw ('Недопустимый запрос: ' + $name) }
        $code = Invoke-Curl ($OData + $path) 'GET' @('Accept: application/json') $ODataUser $null @() $Out
        $up = Join-Path $Root 'last-upload.txt'
        $sent = Invoke-Curl ($Site + '/1c/agent/tasks/' + $id + '/part?name=' + $name + '&code=' + $code) 'POST' ($SiteHeaders + @('Content-Type: application/octet-stream')) $null $Out @() $up
        if ($sent -ne '200') { throw ('Сайт не принял «' + $name + '»: ' + $sent + ' ' + (Read-Answer $up)) }
        Log ('  ' + $name + ': 1С ответила ' + $code)
        if ($code -eq '200') { $n++ }
    }
    return @(('read=' + $n))
}

# What the agent may create in 1C. Nothing else, whatever the site asks.
$CreatableEntities = @('Document_ЗаказКлиента', 'Catalog_Номенклатура', 'Document_ЗаказПоставщику')

# The number (document) or code (catalog item) and the key of the first object in a 1C answer.
function Read-Created([string]$answer, [string]$existed) {
    $number = ''; $code = ''; $key = ''
    if ($answer -match '"Number"\s*:\s*"([^"]*)"') { $number = $matches[1] }
    if ($answer -match '"Code"\s*:\s*"([^"]*)"') { $code = $matches[1] }
    if ($answer -match '"Ref_Key"\s*:\s*"([0-9a-fA-F-]{36})"') { $key = $matches[1] }
    return @(('document_number=' + $number), ('document_code=' + $code), ('document_key=' + $key), ('existed=' + $existed))
}

# ---- label-only update of EXISTING nomenclature; no create, posting, price/stock fields or DataLoadMode ----
function Read-LabelItem([string]$key) {
    $key = Supply-Guid $key
    $url = $OData + [Uri]::EscapeDataString('Catalog_Номенклатура') + "(guid'" + $key + "')?" + '$format=json'
    $item = Read-SupplyJson $url
    if ($item['Ref_Key'] -ne $key -or $item['DeletionMark'] -ne $false -or $item['IsFolder'] -ne $false) { throw 'Не подтверждена существующая номенклатура 1С' }
    return $item
}

function Check-LabelChanges($item, $changes, [bool]$apply, [bool]$cas = $false) {
    $allowed = @('manufacturer_tax_id','importer_tax_id','manufacturer','manufacturer_address','country','importer','importer_address','importer_contacts','purpose','standard','instructions','service_life','warranty','manufactured_at','storage','disposal','conformity','notice')
    $seen = @{}; $different = 0
    if (@($changes).Count -lt 1 -or @($changes).Count -gt 18) { throw 'Некорректный комплект изменений реквизитов' }
    foreach ($c in $changes) {
        foreach ($k in $c.Keys) { if (@('property_key','column','field','value','kind','target','entity','expected') -notcontains $k) { throw 'Лишнее поле в контракте реквизитов' } }
        if ($c.ContainsKey('expected') -and -not $cas) { throw 'CAS is not allowed in missing-only contract' }
        if ($c['kind'] -eq 'reference') {
            $refs = @{ manufacturer = @('Производитель_Key','Catalog_Производители'); country = @('СтранаПроисхождения_Key','Catalog_СтраныМира'); importer = @('ПроизводительИмпортерКонтрагент_Key','Catalog_Контрагенты') }
            $ref = $refs[[string]$c['field']]
            if (-not $ref -or $c['target'] -ne $ref[0] -or $c['entity'] -ne $ref[1] -or -not $item.ContainsKey($ref[0])) { throw 'Недопустимая ссылка реквизитов' }
            $value = Supply-Guid ([string]$c['value']); $target = [string]$ref[0]
            if ($seen.ContainsKey($target)) { throw 'Дублируется поле ссылки' }; $seen[$target] = $true
            $linked = Read-SupplyJson ($OData + [Uri]::EscapeDataString([string]$ref[1]) + "(guid'" + $value + "')?" + '$format=json')
            if ($linked['Ref_Key'] -ne $value -or $linked['DeletionMark'] -ne $false -or $linked['IsFolder'] -eq $true) { throw 'Не подтверждена существующая запись справочника' }
            if ($cas -and ($c['field'] -ne 'manufacturer' -or -not $c.ContainsKey('expected'))) { throw 'Only an explicit manufacturer CAS is allowed' }
            if ($cas) { $old = Supply-Guid ([string]$c['expected']) }
            if ($item[$target] -eq $value) { continue }
            if ($cas -and $item[$target] -ne $old) { throw 'Manufacturer CAS conflict; reread 1C' }
            if (-not $cas -and $item[$target] -and $item[$target] -ne '00000000-0000-0000-0000-000000000000') { throw 'Ссылка уже заполнена другим значением: перезапись запрещена' }
            $different++
            if ($apply) { $item[$target] = $value }
            continue
        }
        if ($c['kind'] -and $c['kind'] -ne 'additional') { throw 'Неизвестный тип изменения реквизита' }
        if ($allowed -notcontains [string]$c['field'] -or @('Значение','ТекстоваяСтрока') -notcontains [string]$c['column']) { throw 'Недопустимое поле реквизитов этикетки' }
        if ($c['value'] -isnot [string] -or -not $c['value'].Trim() -or $c['value'].Length -gt 500) { throw 'Нужно подтверждённое непустое строковое значение' }
        $property = Supply-Guid ([string]$c['property_key'])
        if ($seen.ContainsKey($property)) { throw 'Дублируется реквизит 1С' }; $seen[$property] = $true
        $matches = @($item['ДополнительныеРеквизиты'] | Where-Object { $_['Свойство_Key'] -eq $property })
        if ($matches.Count -ne 1 -or $matches[0]['Значение_Type'] -ne 'Edm.String' -or -not $matches[0].ContainsKey([string]$c['column'])) { throw 'Нет единственного существующего строкового реквизита 1С' }
        $row = $matches[0]; $column = [string]$c['column']; $other = 'ТекстоваяСтрока'; if ($column -eq $other) { $other = 'Значение' }
        if ($row[$column] -isnot [string]) { throw 'Неверный тип значения в 1С' }
        if ($row[$other] -and $row[$other] -ne $row[$column]) { throw 'Неоднозначные значения колонок реквизита 1С' }
        if ($row[$column] -eq $c['value']) { continue }
        if ($row[$column].Trim()) { throw 'Реквизит уже заполнен другим значением: перезапись запрещена' }
        $different++
        if ($apply) { $row[$column] = [string]$c['value'] }
    }
    return $different
}

function Do-LabelItemUpdate([string]$id, [string[]]$lines) {
    if ($id -notmatch '^\d+$') { throw 'Некорректная задача реквизитов' }
    $contract = ''; $key = ''; $expected = ''; $changes = $null
    foreach ($l in $lines) {
        $p = $l.Split('|')
        switch ($p[0]) {
            'label_contract' { $contract = $p[1] }
            'label_item' { $key = Supply-Guid $p[1] }
            'label_version' { $expected = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($p[1])) }
            'label_changes' { $changes = (New-SupplyJson).DeserializeObject([Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($p[1]))) }
        }
    }
    if (@('1','2') -notcontains $contract -or -not $key -or $expected -notmatch '^[A-Za-z0-9+/]+={0,2}$' -or -not $changes) { throw 'Неполный контракт обновления номенклатуры' }
    $cas = ($contract -eq '2')
    if ($cas) { foreach ($c in $changes) { if ($c['kind'] -ne 'reference' -or $c['field'] -ne 'manufacturer') { throw 'Native manufacturer contract cannot write other fields' } } }
    $item = Read-LabelItem $key
    $different = Check-LabelChanges $item $changes $false $cas
    if ($different -gt 0) {
        if ($item['DataVersion'] -ne $expected) { throw 'Конфликт DataVersion: карточка изменилась, перечитайте 1С' }
        [void](Check-LabelChanges $item $changes $true $cas)
                $patch = @{}
        foreach ($c in $changes) {
            if ($c['kind'] -eq 'reference') { $patch[[string]$c['target']] = $item[[string]$c['target']] }
            else {
                $rows = @()
                foreach ($r in $item['ДополнительныеРеквизиты']) {
                    if ($r.ContainsKey('Ref_Key') -and $r['Ref_Key'] -ne $key) { throw 'Строка реквизита принадлежит другой номенклатуре' }
                    $copy = @{}; foreach ($column in $r.Keys) { if ($column -ne 'Ref_Key') { $copy[$column] = $r[$column] } }
                    $rows += $copy
                }
                $patch['ДополнительныеРеквизиты'] = $rows
            }
        }
        $json = (New-SupplyJson).Serialize($patch)
        [IO.File]::WriteAllText($Body, $json, $Utf8)
        $url = $OData + [Uri]::EscapeDataString('Catalog_Номенклатура') + "(guid'" + $key + "')?" + '$format=json'
        $code = Invoke-Curl $url 'PATCH' @('Content-Type: application/json; charset=utf-8','Accept: application/json',('If-Match: ' + $expected)) $ODataUser $Body @() $Out
        if ($code -ne '200' -and $code -ne '204') { throw (Save-LabelWriteFailure $id $code) }
    }
    $readback = Read-LabelItem $key
    if ((Check-LabelChanges $readback $changes $false $cas) -ne 0) { throw 'Обратное чтение не подтвердило запись реквизитов' }
    $path = Get-LabelItemReadbackPath $key
    [void](Do-ODataRead $id @('get|label_item_readback|' + $path))
    return @(('item_key=' + $key), 'label_readback=1')
}

# Standalone label card contract 2. Only explicit CAS references and string label properties;
# no order, posting, barcode-register, price, stock or DataLoadMode writes.
function Label-ObjectUrl([string]$entity, [string]$key) {
    return ($OData + [Uri]::EscapeDataString($entity) + "(guid'" + (Supply-Guid $key) + "')?" + '$format=json')
}
function Save-LabelWriteFailure([string]$id, [string]$code) {
    if ($id -notmatch '^\d+$') { throw 'Invalid label diagnostic task' }
    # Capture BEFORE reporting/uploading, which reuses $Out. Never replace the first failure or retry PATCH.
    $message = Label-WriteError 'Реквизиты не записаны:' $code
    $saved = Join-Path $DoneDir ('label-write-error-' + $id + '.json')
    if (-not (Test-Path $saved)) {
        [IO.File]::WriteAllText($saved, (Read-Answer $Out), $Utf8)
    }
    try {
        $upload = Join-Path $DoneDir ('label-write-error-' + $id + '-upload.txt')
        [void](Invoke-Curl ($Site + '/1c/agent/tasks/' + $id + '/part?name=label_write_error&code=' + $code) 'POST' ($SiteHeaders + @('Content-Type: application/octet-stream')) $null $saved @() $upload)
    } catch { } # Diagnostic delivery cannot hide the original 1C failure.
    return ($message + '; diagnostic=label-write-error-' + $id + '.json; automatic retry disabled')
}
function Label-WriteError([string]$prefix, [string]$code) {
    $detail=''
    try {
        $answer=(New-SupplyJson).DeserializeObject((Read-Answer $Out))
        $message=$answer['odata.error']['message']['value']
        if($message -is [string]){$detail=$message -replace '[\r\n\t]+',' ';if($detail.Length -gt 1000){$detail=$detail.Substring(0,1000)}}
    } catch { $detail='' }
    if($detail){return ($prefix+' HTTP '+$code+': '+$detail+'; stop and reread')}
    return ($prefix+' HTTP '+$code+'; stop and reread')
}
function Label-Patch([string]$entity, $obj, $patch) {
    if ([string]$obj['DataVersion'] -notmatch '^[A-Za-z0-9+/]+={0,2}$') { throw 'No DataVersion for label write' }
    [IO.File]::WriteAllText($Body, (New-SupplyJson).Serialize($patch), $Utf8)
    $code = Invoke-Curl (Label-ObjectUrl $entity $obj['Ref_Key']) 'PATCH' @('Content-Type: application/json; charset=utf-8','Accept: application/json',('If-Match: ' + $obj['DataVersion'])) $ODataUser $Body @() $Out
    if ($code -ne '200' -and $code -ne '204') { throw (Label-WriteError 'Label write' $code) }
}
function Label-CopyRows($rows, [string]$owner) {
    $result = @(); $numbers = @{}
    foreach ($row in $rows) {
        if ($row.ContainsKey('Ref_Key') -and $row['Ref_Key'] -ne $owner) { throw 'Foreign label table owner' }
        $n = [int]$row['LineNumber']; if ($n -lt 1 -or $numbers.ContainsKey($n)) { throw 'Ambiguous label table row number' }; $numbers[$n]=$true
        $copy = @{}; foreach($k in $row.Keys) { if ($k -ne 'Ref_Key' -and $k -notmatch '@navigationLinkUrl$') { $copy[$k] = $row[$k] } }; $result += $copy
    }
    return ,$result
}
function Label-CheckProperty($property, $p, [string]$setKey) {
    if ($property['Ref_Key'] -ne $p['key'] -or $property['DeletionMark'] -ne $false -or $property['Имя'] -ne $p['name'] -or $property['НаборСвойств_Key'] -ne $setKey -or @($property['ValueType']['Types']).Count -ne 1 -or $property['ValueType']['Types'][0] -ne 'String' -or $property['ЭтоДополнительноеСведение'] -ne $false) { throw 'Property schema mismatch; no label values written' }
}
function Do-LabelCardRepair([string]$id, [string[]]$lines) {
    # The normal listener passes the full task envelope, not just handler lines.
    if($lines.Count -eq 3 -and $lines[0] -eq ('task|'+$id+'|onec_label_card_repair') -and $lines[2] -eq 'end') { $lines=@($lines[1]) }
    if($id -notmatch '^\d+$' -or $lines.Count -ne 1 -or -not $lines[0].StartsWith('label_card_plan|')) { throw 'Invalid standalone label contract' }
    $plan = (New-SupplyJson).DeserializeObject([Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($lines[0].Substring(16))))
    foreach($k in $plan.Keys) { if(@('contract','item_key','article','data_version','set_key','references','properties','barcode') -notcontains $k) { throw 'Unexpected label plan field' } }
    if ($plan['contract'] -ne 2 -or [string]$plan['data_version'] -notmatch '^[A-Za-z0-9+/]+={0,2}$' -or -not $plan['article']) { throw 'Incomplete label card contract' }
    $key=Supply-Guid $plan['item_key']; $setKey=Supply-Guid $plan['set_key']; $item=Read-LabelItem $key
    if($item['Артикул'] -ne $plan['article'] -or $item['ИспользоватьУпаковки'] -ne $false -or $item['ИспользованиеХарактеристик'] -ne 'НеИспользовать') { throw 'Wrong item or unverified variant/package' }
    $barcodeFilter="Номенклатура_Key eq guid'"+$key+"'"
    $barcodeList=Read-SupplyJson ($OData+[Uri]::EscapeDataString('InformationRegister_ШтрихкодыНоменклатуры')+'?$format=json&$filter='+[Uri]::EscapeDataString($barcodeFilter)+'&$top=1001')
    $codes=@($barcodeList['value']); $zero='00000000-0000-0000-0000-000000000000'
    if($barcodeList.ContainsKey('odata.nextLink') -or $barcodeList.ContainsKey('@odata.nextLink') -or $codes.Count -ne 1 -or $codes[0]['Номенклатура_Key'] -ne $key -or $codes[0]['Характеристика_Key'] -ne $zero -or $codes[0]['Упаковка_Key'] -ne $zero -or $codes[0]['Штрихкод'] -ne $plan['barcode']){throw 'Exact barcode changed or ambiguous; no label write'}
    $kind=Read-SupplyJson (Label-ObjectUrl 'Catalog_ВидыНоменклатуры' $item['ВидНоменклатуры_Key'])
    if($kind['DeletionMark'] -ne $false -or $kind['НаборСвойств_Key'] -ne $setKey) { throw 'Property set belongs to another kind' }
    $set=Read-SupplyJson (Label-ObjectUrl 'Catalog_НаборыДополнительныхРеквизитовИСведений' $setKey)
    if($set['DeletionMark'] -ne $false -or $set['IsFolder'] -ne $false) { throw 'Invalid property set' }
    $refKinds=@{'Производитель_Key'='Catalog_Производители';'СтранаПроисхождения_Key'='Catalog_СтраныМира';'ПроизводительИмпортерКонтрагент_Key'='Catalog_Контрагенты'}
    $seen=@{}; $patch=@{}
    if(@($plan['references']).Count -ne 3) { throw 'Incomplete label reference plan' }
    foreach($r in $plan['references']) {
        foreach($k in $r.Keys) { if(@('field','entity','key','expected') -notcontains $k){throw 'Unexpected reference field'} }
        $field=[string]$r['field']; if(-not $refKinds.ContainsKey($field) -or $r['entity'] -ne $refKinds[$field] -or $seen.ContainsKey($field)) { throw 'Invalid label reference' };$seen[$field]=$true
        $ref=Supply-Guid $r['key'];$old=Supply-Guid $r['expected'];$linked=Read-SupplyJson (Label-ObjectUrl $r['entity'] $ref)
        if($linked['Ref_Key'] -ne $ref -or $linked['DeletionMark'] -ne $false -or $linked['IsFolder'] -eq $true){throw 'Unconfirmed label reference'}
        if($field -ne 'Производитель_Key' -and $old -ne '00000000-0000-0000-0000-000000000000' -and $old -ne $ref){throw 'Nonempty country/importer protected'}
        if($item[$field] -eq $ref){continue}; if($item[$field] -ne $old){throw 'Reference CAS conflict'};$patch[$field]=$ref
    }
    $allowed=@('manufacturer','manufacturer_address','manufacturer_tax_id','importer_address','importer_tax_id','importer_contacts','purpose','warranty','barcode_type')
    if(@($plan['properties']).Count -ne $allowed.Count){throw 'Incomplete label property plan'}
    $seen=@{};$defs=@{};$itemRows=Label-CopyRows $item['ДополнительныеРеквизиты'] $key;$setRows=Label-CopyRows $set['ДополнительныеРеквизиты'] $setKey
    $itemChanged=$false;$setChanged=$false;$propertyEntity='ChartOfCharacteristicTypes_ДополнительныеРеквизитыИСведения'
    foreach($p in $plan['properties']) {
        foreach($k in $p.Keys){if(@('field','name','key','value','proof') -notcontains $k){throw 'Unexpected property field'}}
        $field=[string]$p['field'];$propKey=Supply-Guid $p['key']
        if($allowed -notcontains $field -or $seen.ContainsKey($field) -or $seen.ContainsKey($propKey) -or $p['name'] -ne ('KOTLOVLabel_'+$field) -or $p['value'] -isnot [string] -or -not $p['value'].Trim() -or $p['value'].Length -gt 500 -or -not $p['proof']){throw 'Invalid confirmed label string'}
        $seen[$field]=$true;$seen[$propKey]=$true
        if($field -eq 'barcode_type' -and @('EAN13','EAN8') -notcontains $p['value']){throw 'Unconfirmed barcode encoding'}
        $matches=@($itemRows | Where-Object {$_['Свойство_Key'] -eq $propKey})
        if($matches.Count -gt 1){throw 'Duplicate nomenclature property'}
        if($matches.Count -eq 1){
            $row=$matches[0];if($row['Значение_Type'] -ne 'Edm.String' -or $row['Значение'] -isnot [string] -or ($row['ТекстоваяСтрока'] -and $row['ТекстоваяСтрока'] -ne $row['Значение'])){throw 'Non-string or ambiguous property'}
            if($row['Значение'] -ne $p['value']){if($row['Значение'].Trim()){throw 'Nonempty property protected'};$row['Значение']=$p['value'];$itemChanged=$true}
        }else{
            $max=0;foreach($r in $itemRows){if([int]$r['LineNumber'] -gt $max){$max=[int]$r['LineNumber']}}
            $itemRows+=@{LineNumber=($max+1);'Свойство_Key'=$propKey;'Значение_Type'='Edm.String';'Значение'=$p['value'];'ТекстоваяСтрока'=''};$itemChanged=$true
        }
        $filter="Имя eq '"+$p['name']+"' or Ref_Key eq guid'"+$propKey+"'"
        $list=Read-SupplyJson ($OData+[Uri]::EscapeDataString($propertyEntity)+'?$format=json&$filter='+[Uri]::EscapeDataString($filter)+'&$top=3')
        if($list.ContainsKey('odata.nextLink') -or $list.ContainsKey('@odata.nextLink') -or @($list['value']).Count -gt 1){throw 'Ambiguous property definition'}
        if(@($list['value']).Count -eq 1){Label-CheckProperty $list['value'][0] $p $setKey;$defs[$propKey]=$true}else{$defs[$propKey]=$false}
        $matches=@($setRows | Where-Object {$_['Свойство_Key'] -eq $propKey})
        if($matches.Count -gt 1 -or ($matches.Count -eq 1 -and $matches[0]['ПометкаУдаления'] -ne $false)){throw 'Invalid property set membership'}
        if($matches.Count -eq 0){$max=0;foreach($r in $setRows){if([int]$r['LineNumber'] -gt $max){$max=[int]$r['LineNumber']}};$setRows+=@{LineNumber=($max+1);'Свойство_Key'=$propKey;'ПометкаУдаления'=$false;'ИмяПредопределенногоНабора'=''};$setChanged=$true}
    }
    # Fail before any metadata writes when a different item revision is pending.
    if(($patch.Count -gt 0 -or $itemChanged) -and $item['DataVersion'] -ne $plan['data_version']){throw 'DataVersion conflict; reread nomenclature'}
    foreach($p in $plan['properties']) {
        if(-not $defs[$p['key']]) {
            $definition=@{Ref_Key=$p['key'];Description=$p['name'];'Заголовок'=$p['name'];'Имя'=$p['name'];'НаборСвойств_Key'=$setKey;'Виден'=$true;'Доступен'=$true;'ЭтоДополнительноеСведение'=$false;ValueType=@{Types=@('String');NumberQualifiers=@{AllowedSign='Any';Digits=0;FractionDigits=0};StringQualifiers=@{AllowedLength='Variable';Length='500'};DateQualifiers=@{DateFractions='DateTime'};BinaryDataQualifiers=@{AllowedLength='Variable';Length='0'}}}
            [IO.File]::WriteAllText($Body,(New-SupplyJson).Serialize($definition),$Utf8)
            $code=Invoke-Curl ($OData+[Uri]::EscapeDataString($propertyEntity)+'?$format=json') 'POST' @('Content-Type: application/json; charset=utf-8','Accept: application/json') $ODataUser $Body @() $Out
            if($code -ne '200' -and $code -ne '201'){throw (Label-WriteError 'Property create' $code)}
            $created=Read-SupplyJson (Label-ObjectUrl $propertyEntity $p['key']);Label-CheckProperty $created $p $setKey
        }
    }
    # Standard 1C property handlers may themselves update the set. Reread and preserve those rows.
    $set=Read-SupplyJson (Label-ObjectUrl 'Catalog_НаборыДополнительныхРеквизитовИСведений' $setKey)
    if($set['DeletionMark'] -ne $false -or $set['IsFolder'] -ne $false){throw 'Property set changed during setup'}
    $setRows=Label-CopyRows $set['ДополнительныеРеквизиты'] $setKey;$setChanged=$false
    foreach($p in $plan['properties']){
        $members=@($setRows|Where-Object {$_['Свойство_Key'] -eq $p['key']})
        if($members.Count -gt 1 -or ($members.Count -eq 1 -and $members[0]['ПометкаУдаления'] -ne $false)){throw 'Property membership changed during setup'}
        if($members.Count -eq 0){$max=0;foreach($r in $setRows){if([int]$r['LineNumber'] -gt $max){$max=[int]$r['LineNumber']}};$setRows+=@{LineNumber=($max+1);'Свойство_Key'=$p['key'];'ПометкаУдаления'=$false;'ИмяПредопределенногоНабора'=''};$setChanged=$true}
    }
    if($setChanged){Label-Patch 'Catalog_НаборыДополнительныхРеквизитовИСведений' $set @{'ДополнительныеРеквизиты'=$setRows}}
    if($itemChanged){$patch['ДополнительныеРеквизиты']=$itemRows}
    if($patch.Count -gt 0){
        $fresh=Read-LabelItem $key;if($fresh['DataVersion'] -ne $item['DataVersion']){throw 'DataVersion changed after schema setup; item untouched'}
        Label-Patch 'Catalog_Номенклатура' $fresh $patch
    }
    $back=Read-LabelItem $key
    foreach($r in $plan['references']){if($back[$r['field']] -ne $r['key']){throw 'Label reference readback mismatch'}}
    foreach($p in $plan['properties']){$m=@($back['ДополнительныеРеквизиты']|Where-Object {$_['Свойство_Key'] -eq $p['key']});if($m.Count -ne 1 -or $m[0]['Значение_Type'] -ne 'Edm.String' -or $m[0]['Значение'] -ne $p['value']){throw 'Label property readback mismatch'}}
    $path = Get-LabelItemReadbackPath $key
    [void](Do-ODataRead $id @('get|label_item_readback|'+$path))
    return @('label_card_readback=1',('item_key='+$key))
}

# ---- onec_order / onec_item: an UNPOSTED «Заказ клиента» or a new «Номенклатура». The site prepared the object,
# the agent first looks for it (the same order number, the same article) and creates it only when 1C has none ----
function Confirm-InvoiceAgreement($expected, [string]$key) {
    $url = Supply-DocumentUrl $key
    $state = Read-SupplyDocument $url
    $d = $state['doc']
    foreach ($field in @('НомерПоДаннымКлиента','Контрагент_Key','Организация_Key','Договор_Key','СуммаДокумента','Статус')) {
        if ($d[$field] -ne $expected[$field]) { throw ('Заказ изменился: ' + $field) }
    }
    if ($d['Ref_Key'] -ne $key -or $d['Posted'] -ne $false -or $d['DeletionMark'] -ne $false -or -not ([string]$d['Number']).Trim()) {
        throw 'Не подтверждён номер черновика 1С'
    }
    if ($d['Согласован'] -eq $true) { return }
    $patch = @{'Согласован'=$true}
    if ($expected['ДатаСогласования']) { $patch['ДатаСогласования']=$expected['ДатаСогласования'] }
    [IO.File]::WriteAllText($Body, (New-SupplyJson).Serialize($patch), $Utf8)
    $headers = @('Content-Type: application/json; charset=utf-8','1C_OData-DataLoadMode: true',('If-Match: ' + $state['etag']))
    $code = Invoke-Curl ($url + '?$format=json') 'PATCH' $headers $ODataUser $Body @() $Out
    if ($code -ne '200' -and $code -ne '204') { throw ('Не удалось подтвердить согласование: ' + $code) }
    $check = (Read-SupplyDocument $url)['doc']
    if ($check['Ref_Key'] -ne $key -or $check['Number'] -ne $d['Number'] -or $check['Posted'] -ne $false -or $check['Согласован'] -ne $true) { throw 'Не подтверждено согласование черновика' }
}

function Set-EmptyInvoiceNumber($connection, $reference, [string]$client, [decimal]$total) {
    [void][Kotlov.NativeCom]::Call($connection,'BeginTransaction',@())
    try {
        $doc = [Kotlov.NativeCom]::Call($reference,'ПолучитьОбъект',@())
        if ([Kotlov.NativeCom]::Get($doc,'Проведен') -ne $false -or [Kotlov.NativeCom]::Get($doc,'ПометкаУдаления') -ne $false -or
            [Kotlov.NativeCom]::Get($doc,'НомерПоДаннымКлиента') -ne $client -or [decimal][Kotlov.NativeCom]::Get($doc,'СуммаДокумента') -ne $total -or
            ([string][Kotlov.NativeCom]::Get($doc,'Номер')).Trim()) { throw 'Черновик изменился' }
        $exchange = [Kotlov.NativeCom]::Get($doc,'ОбменДанными')
        [Kotlov.NativeCom]::Set($exchange,'Загрузка',$true)
        [void][Kotlov.NativeCom]::Call($doc,'УстановитьНовыйНомер',@('00УТ-'))
        $number = ([string][Kotlov.NativeCom]::Get($doc,'Номер')).Trim()
        if ($number -notmatch '^00УТ-[0-9]{6}$') { throw '1С не выдала номер серии 00УТ' }
        $mode = [Kotlov.NativeCom]::Get([Kotlov.NativeCom]::Get($connection,'РежимЗаписиДокумента'),'Запись')
        [void][Kotlov.NativeCom]::Call($doc,'Записать',@($mode))
        $saved = [Kotlov.NativeCom]::Call($reference,'ПолучитьОбъект',@())
        if ([Kotlov.NativeCom]::Get($saved,'Номер') -ne $number -or [Kotlov.NativeCom]::Get($saved,'Проведен') -ne $false -or
            [Kotlov.NativeCom]::Get($saved,'НомерПоДаннымКлиента') -ne $client -or
            [decimal][Kotlov.NativeCom]::Get($saved,'СуммаДокумента') -ne $total) { throw 'Номер черновика не подтверждён' }
        [void][Kotlov.NativeCom]::Call($connection,'CommitTransaction',@())
    } catch {
        [void][Kotlov.NativeCom]::Call($connection,'RollbackTransaction',@())
        throw
    }
}

function Repair-InvoiceNumber([string]$line) {
    $parts = $line.Split('|')
    $key = Supply-Guid $parts[1]
    $client = $parts[2]
    $total = [decimal]::Parse($parts[3],[Globalization.CultureInfo]::InvariantCulture)
    if ($client -notmatch '^kotlov-invoice-[0-9]+$' -or $total -le 0) { throw 'Нет реквизитов счёта' }
    $url = Supply-DocumentUrl $key
    $d = (Read-SupplyDocument $url)['doc']
    if ($d['Ref_Key'] -ne $key -or $d['НомерПоДаннымКлиента'] -ne $client -or $d['СуммаДокумента'] -ne $total -or
        $d['Организация_Key'] -ne 'c5322188-0f48-11e9-bad6-1c1b0d1de7c2' -or $d['Posted'] -ne $false -or $d['DeletionMark'] -ne $false) { throw 'Не совпал черновик 1С' }
    if (-not ([string]$d['Number']).Trim()) {
        $iis = Join-Path $env:windir 'System32/inetsrv/config/applicationHost.config'
        $native = Join-Path $env:windir 'Sysnative/inetsrv/config/applicationHost.config'
        if (Test-Path $native) { $iis = $native }
        $ib = Find-NativeInfobase $OData $iis
        $connector = New-Object -ComObject 'V83.COMConnector'
        $user = ([string]$cfg['odata_user']).Replace('"','""')
        $password = (Unprotect $cfg['odata_password']).Replace('"','""')
        try { $connection = [Kotlov.NativeCom]::Call($connector,'Connect',@($ib + 'Usr="' + $user + '";Pwd="' + $password + '";')) }
        catch { throw 'Нет подключения COM для штатной нумерации заказа' }
        finally { $password = '' }
        $uuid = [Kotlov.NativeCom]::Call($connection,'NewObject',@('УникальныйИдентификатор',$key))
        $manager = [Kotlov.NativeCom]::Get([Kotlov.NativeCom]::Get($connection,'Документы'),'ЗаказКлиента')
        $ref = [Kotlov.NativeCom]::Call($manager,'ПолучитьСсылку',@($uuid))
        Set-EmptyInvoiceNumber $connection $ref $client $total
        $d = (Read-SupplyDocument $url)['doc']
    }
    if ($d['Ref_Key'] -ne $key -or $d['Posted'] -ne $false -or -not ([string]$d['Number']).Trim()) { throw 'Номер черновика не подтверждён' }
    return @(('document_number=' + $d['Number']),('document_key=' + $key),'existed=1')
}

function Do-Create([string[]]$lines, [string]$entity) {
    $agree = $lines -contains 'mode|number-then-agree'
    $requestedEntity = $entity
    $find = ''; $b64 = ''; $load = $false; $supply = $false
    foreach ($l in $lines) {
        $i = $l.IndexOf('|')
        if ($i -lt 0) { continue }
        $k = $l.Substring(0, $i); $v = $l.Substring($i + 1)
        if ($k -eq 'entity') { $entity = $v }
        if ($k -eq 'find') { $find = $v }
        if ($k -eq 'body') { $b64 = $v }
        if ($k -eq 'mode' -and $v -eq 'load') { $load = $true }
        if ($k -eq 'supply' -and $v -eq 'live') { $supply = $true }
    }
    if (-not $b64) { throw 'В задаче нет объекта для 1С' }
    if ($entity -ne $requestedEntity) { throw 'Тип документа не совпадает с заданием' }
    if ($agree -and ($load -or -not $supply -or -not $find -or $entity -ne 'Document_ЗаказКлиента')) { throw 'Некорректный режим нумерации' }
    if ($entity -eq 'Document_ПриобретениеТоваровУслуг') {
        if (-not $find -or $load -or $supply) { throw 'Не задан поиск дубликата поступления' }
        $purchase = (New-SupplyJson).DeserializeObject($Utf8.GetString([Convert]::FromBase64String($b64)))
        if ($purchase['Posted'] -ne $false -or -not $purchase['НомерВходящегоДокумента']) { throw 'Разрешён только черновик с номером накладной' }
    } elseif ($CreatableEntities -notcontains $entity) { throw ('Агент не создаёт «' + $entity + '»') }

    # Already in 1C (made by hand, or an answer to the site was lost): report it instead of a second one.
    if ($find) {
        if ($find -notmatch '^[A-Za-z0-9%_.~-]+\?[A-Za-z0-9%_.~$=&-]+$') { throw 'Недопустимый поиск в 1С' }
        $code = Invoke-Curl ($OData + $find) 'GET' @('Accept: application/json') $ODataUser $null @() $Out
        $answer = Read-Answer $Out
        if ($code -ne '200') { throw ('1С не ответила на поиск: ' + $code + ' ' + $answer) }
        if ($answer -match '"Ref_Key"\s*:\s*"([0-9a-fA-F-]{36})"') { return Read-Created $answer '1' }
    }

    if ($supply -and $entity -eq 'Document_ЗаказКлиента') {
        $json = New-SupplyJson
        $doc = $json.DeserializeObject($Utf8.GetString([Convert]::FromBase64String($b64)))
        if ($agree -and ($doc['Posted'] -ne $false -or $doc['Согласован'] -ne $true -or $doc['НомерПоДаннымКлиента'] -notmatch '^kotlov-invoice-[0-9]+$')) { throw 'Ожидался согласованный черновик' }
        [void](Set-OrderSupply $doc '' $true)
        [IO.File]::WriteAllText($Body, $json.Serialize($doc), $Utf8)
    } else {
        [IO.File]::WriteAllBytes($Body, [Convert]::FromBase64String($b64))
    }
    $url = $OData + [Uri]::EscapeDataString($entity) + '?$format=json'
    # «mode|load»: 1C writes the object as a draft without its write handlers (1C_OData-DataLoadMode); all its
    # logic and checks run when a manager posts it in 1C.
    $headers = @('Content-Type: application/json; charset=utf-8', 'Accept: application/json')
    if ($load) { $headers += '1C_OData-DataLoadMode: true' }
    $code = Invoke-Curl $url 'POST' $headers $ODataUser $Body @() $Out
    $answer = Read-Answer $Out
    if ($code -ne '201' -and $code -ne '200') { throw ('1С ответила ' + $code + ': ' + $answer) }

    if ($agree) {
        $created = $json.DeserializeObject($answer)
        $createdKey = Supply-Guid $created['Ref_Key']
        # Preserve the created GUID even on partial failure. CRM reads back the real agreement state.
        try { Confirm-InvoiceAgreement $doc $createdKey }
        catch { Log ('Проверьте согласование заказа ' + $createdKey + ': ' + $_) }
    }
    return Read-Created $answer '0'
}

# Sends the result; the «done» file (what was already created in 1C) is kept until the site has accepted it.
function Send-Result([string]$id, [string[]]$form, [string]$doneFile) {
    $code = Invoke-Curl ($Site + '/1c/agent/tasks/' + $id + '/result') 'POST' $SiteHeaders $null $null $form $Out
    if ($code -eq '200' -or $code -eq '409' -or $code -eq '404') {
        if ($doneFile -and (Test-Path $doneFile)) { Remove-Item $doneFile -Force }
        if ($code -ne '200') { Log ('Задача №' + $id + ': сайт ответил ' + $code + ' ' + (Read-Answer $Out)) }
        return $true
    }
    Log ('Задача №' + $id + ': сайт не принял ответ (' + $code + '), повторю позже')
    return $false
}

# Supply is checked against live 1C registers, on the line's warehouse and characteristic.
# No supplier feeds, old exchange stock, other orders' reserves, or automatic cancellation of a posting.
function New-SupplyJson {
    Add-Type -AssemblyName System.Web.Extensions
    if (-not ('Kotlov.OneCJson' -as [type])) {
        # PowerShell 2 can leave PSObject wrappers inside dictionaries/arrays. JavaScriptSerializer then sees
        # PowerShell's adapted properties (including indexers) instead of JSON data and reports a circular reference.
        # Unwrap recursively in CLR code, not through the PowerShell pipeline, which can wrap the values again.
        $source = @'
using System;
using System.Collections;
using System.Collections.Generic;
using System.Management.Automation;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Web.Script.Serialization;
namespace Kotlov {
    // 1C exposes late-bound IDispatch members which PowerShell 2's COM adapter may not discover.
    // Invoke them directly through CLR COM dispatch; this changes no 1C user or business-validation mode.
    public static class NativeCom {
        private static object Unwrap(object value) {
            PSObject wrapper = value as PSObject;
            while (wrapper != null) {
                value = wrapper.BaseObject;
                wrapper = value as PSObject;
            }
            return value;
        }
        public static object Call(object value, string name, object[] parameters) {
            PSObject ps = PSObject.AsPSObject(value);
            object target = ps.BaseObject;
            if (Marshal.IsComObject(target)) {
                // PS2 retains PSObject wrappers inside object[]; marshaling those sends IDispatch instead of BSTR/number/1C object.
                object[] arguments = new object[parameters.Length];
                for (int i = 0; i < parameters.Length; i++) arguments[i] = Unwrap(parameters[i]);
                try { return target.GetType().InvokeMember(name, BindingFlags.InvokeMethod, null, target, arguments); }
                catch (Exception error) { throw new InvalidOperationException("COM method " + name + ": " + error.Message, error); }
            }
            PSMethodInfo method = ps.Methods[name];
            if (method == null) throw new MissingMethodException(name);
            return method.Invoke(parameters);
        }
        public static object Get(object value, string name) {
            PSObject ps = PSObject.AsPSObject(value);
            object target = ps.BaseObject;
            if (Marshal.IsComObject(target)) return target.GetType().InvokeMember(name, BindingFlags.GetProperty, null, target, new object[0]);
            IDictionary map = target as IDictionary;
            if (map != null) return map[name];
            PSPropertyInfo property = ps.Properties[name];
            if (property == null) throw new MissingMemberException(name);
            return property.Value;
        }
        public static void Set(object value, string name, object data) {
            PSObject ps = PSObject.AsPSObject(value);
            object target = ps.BaseObject;
            if (Marshal.IsComObject(target)) { target.GetType().InvokeMember(name, BindingFlags.SetProperty, null, target, new object[] { Unwrap(data) }); return; }
            IDictionary map = target as IDictionary;
            if (map != null) { map[name] = data; return; }
            PSPropertyInfo property = ps.Properties[name];
            if (property == null) throw new MissingMemberException(name);
            property.Value = data;
        }
    }
    public sealed class OneCJson {
        private readonly JavaScriptSerializer json = new JavaScriptSerializer();
        public OneCJson() { json.MaxJsonLength = 8388608; }
        public object DeserializeObject(string text) { return json.DeserializeObject(text); }
        public string Serialize(object value) { return json.Serialize(Clean(value, 0)); }
        private static object Clean(object value, int depth) {
            if (depth > 64) throw new InvalidOperationException("JSON nesting exceeds 64 levels");
            PSObject wrapper = value as PSObject;
            if (wrapper != null) return Clean(wrapper.BaseObject, depth + 1);
            if (value == null || value is string || value is decimal || value is DateTime || value.GetType().IsPrimitive) return value;
            IDictionary dictionary = value as IDictionary;
            if (dictionary != null) {
                Dictionary<string, object> clean = new Dictionary<string, object>();
                foreach (DictionaryEntry entry in dictionary) clean.Add(Convert.ToString(entry.Key), Clean(entry.Value, depth + 1));
                return clean;
            }
            IEnumerable sequence = value as IEnumerable;
            if (sequence != null) {
                List<object> clean = new List<object>();
                foreach (object item in sequence) clean.Add(Clean(item, depth + 1));
                return clean;
            }
            throw new InvalidOperationException("Unsupported JSON value: " + value.GetType().FullName);
        }
    }
}
'@
        Add-Type -TypeDefinition $source -ReferencedAssemblies @('System.dll', [System.Management.Automation.PSObject].Assembly.Location, [System.Web.Script.Serialization.JavaScriptSerializer].Assembly.Location)
    }
    return New-Object Kotlov.OneCJson
}

function Supply-Guid([string]$v) {
    if ($v -notmatch '^[0-9a-fA-F]{8}(-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}$') { throw 'Некорректный ключ 1С в обеспечении' }
    return $v.ToLowerInvariant()
}

function Supply-Dimension($row, [string]$warehouse) {
    $zero = '00000000-0000-0000-0000-000000000000'
    if ($row['Склад_Key'] -and $row['Склад_Key'] -ne $zero) { $warehouse = [string]$row['Склад_Key'] }
    if ($warehouse -eq $zero) { throw 'В строке заказа не определён склад 1С' }
    $characteristic = $zero
    if ($row['Характеристика_Key']) { $characteristic = [string]$row['Характеристика_Key'] }
    return (Supply-Guid $warehouse) + '|' + (Supply-Guid ([string]$row['Номенклатура_Key'])) + '|' + (Supply-Guid $characteristic)
}

function Read-SupplyJson([string]$url, [string]$headFile = '') {
    $code = Invoke-Curl $url 'GET' @('Accept: application/json') $ODataUser $null @() $Out $headFile
    if ($code -ne '200') { throw ('Не прочитано обеспечение 1С: ' + $code + ' ' + (Read-Answer $Out)) }
    return (New-SupplyJson).DeserializeObject((Read-Answer $Out))
}

function Get-UnitBarcodeState([string]$url, [string]$key, [string]$ean) {
    $response = Read-SupplyJson $url
    if ($null -eq $response -or $response['value'] -isnot [Array] -or $response['odata.nextLink'] -or $response['@odata.nextLink']) { throw 'Incomplete barcode response' }
    $rows = $response['value']
    if ($rows.Length -eq 0) { return 'empty' }
    $zero = [Guid]::Empty.ToString()
    if ($rows.Length -ne 1 -or $rows[0]['Штрихкод'] -cne $ean -or $rows[0]['Номенклатура_Key'] -ne $key -or
        $rows[0]['Характеристика_Key'] -ne $zero -or $rows[0]['Упаковка_Key'] -ne $zero) { throw 'Конфликт штрихкода, товара или упаковки. Сверьте регистр 1С.' }
    return 'exact'
}

function Do-UnitBarcode([string]$id, [string[]]$lines) {
    if ($lines.Length -ne 3 -or $lines[0] -cne ('task|'+$id+'|onec_unit_barcode') -or $lines[2] -cne 'end') { throw 'Invalid barcode envelope' }
    $v = $lines[1].Split('|')
    if ($v.Length -ne 5 -or $v[0] -cne 'ean13' -or $v[1] -notmatch '^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$' -or
        $v[1] -eq [Guid]::Empty.ToString() -or $v[2] -notmatch '^[0-9]{13}$' -or $v[2] -eq '0000000000000') { throw 'Invalid barcode data' }
    $key=$v[1]; $ean=$v[2]; $sum=0
    for ($i=0;$i -lt 13;$i++) { $sum += [int]$ean.Substring($i,1) * (1+2*($i%2)) }
    if ($sum%10 -ne 0) { throw 'Invalid EAN checksum' }
    $article=$Utf8.GetString([Convert]::FromBase64String($v[3]))
    $item=Read-SupplyJson ($OData+[Uri]::EscapeDataString('Catalog_Номенклатура')+"(guid'$key')?"+'$format=json')
    if (!$article -or !$v[4] -or $item['Ref_Key'] -ne $key -or $item['Артикул'] -cne $article -or $item['DataVersion'] -cne $v[4] -or
        $item['DeletionMark'] -ne $false -or $item['IsFolder'] -ne $false -or $item['ИспользоватьУпаковки'] -ne $false -or
        $item['ИспользованиеХарактеристик'] -ne 'НеИспользовать') { throw 'Карточка изменилась или использует варианты/упаковки' }
    $register=$OData+[Uri]::EscapeDataString('InformationRegister_ШтрихкодыНоменклатуры')
    $filter="Штрихкод eq '$ean' or Номенклатура_Key eq guid'$key'"
    $url=$register+'?$format=json&$top=2&$filter='+[Uri]::EscapeDataString($filter)
    if ((Get-UnitBarcodeState $url $key $ean) -eq 'empty') {
        $zero=[Guid]::Empty.ToString()
        $row=@{'Штрихкод'=$ean;'Номенклатура_Key'=$key;'Характеристика_Key'=$zero;'Упаковка_Key'=$zero}
        [IO.File]::WriteAllText($Body,(New-SupplyJson).Serialize($row),$Utf8)
        $status=Invoke-Curl ($register+'?$format=json') 'POST' @('Content-Type: application/json; charset=utf-8','Accept: application/json') $ODataUser $Body @() $Out
        if (@('200','201','204') -notcontains $status) { throw ('Не удалось зарегистрировать штрихкод, HTTP '+$status) }
        if ((Get-UnitBarcodeState $url $key $ean) -ne 'exact') { throw 'Нет подтверждения записи штрихкода' }
    }
    return @(('item_key='+$key),('barcode='+$ean))
}

function Read-SupplyBalances($doc) {
    $groups = @{}
    foreach ($r in $doc['Товары']) {
        if ($r['Отменено']) { continue }
        $d = (Supply-Dimension $r ([string]$doc['Склад_Key'])).Split('|')
        if (-not $groups.ContainsKey($d[0])) { $groups[$d[0]] = @{} }
        $groups[$d[0]][$d[1]] = $true
    }
    $stock = @(); $holds = @()
    foreach ($warehouse in $groups.Keys) {
        $keys = @($groups[$warehouse].Keys)
        for ($i = 0; $i -lt $keys.Count; $i += 8) {
            $parts = @()
            for ($n = $i; $n -lt [Math]::Min($i + 8, $keys.Count); $n++) { $parts += "Номенклатура_Key eq guid'" + $keys[$n] + "'" }
            $filter = "Склад_Key eq guid'" + $warehouse + "' and (" + ($parts -join ' or ') + ')'
            foreach ($register in @('ТоварыНаСкладах', 'ТоварыКОтгрузке')) {
                $url = $OData + [Uri]::EscapeDataString('AccumulationRegister_' + $register) + '/Balance?$format=json&$top=5001&$filter=' + [Uri]::EscapeDataString($filter)
                $answer = Read-SupplyJson $url
                if (-not $answer.ContainsKey('value') -or $answer['odata.nextLink'] -or $answer['@odata.nextLink'] -or @($answer['value']).Count -gt 5000) { throw 'Неполный ответ регистров 1С: действия строк не изменены' }
                if ($register -eq 'ТоварыНаСкладах') { $stock += @($answer['value']) } else { $holds += @($answer['value']) }
            }
        }
    }
    return @{ stock = $stock; holds = $holds }
}

# Mutates only ВариантОбеспечения. Whole lines wait if they are not fully covered; no partial dispatch is created.
function Set-OrderSupply($doc, [string]$orderKey, [bool]$creating = $false) {
    $balances = Read-SupplyBalances $doc
    return Set-SupplyFromBalances $doc $orderKey $creating $balances['stock'] $balances['holds']
}

function Set-SupplyFromBalances($doc, [string]$orderKey, [bool]$creating, $stock, $holds) {
    $zero = '00000000-0000-0000-0000-000000000000'
    $available = @{}; $shipping = @{}; $held = @{}; $own = @{}
    foreach ($r in $stock) {
        if ($r['Назначение_Key'] -and $r['Назначение_Key'] -ne $zero) { continue }
        $d = Supply-Dimension $r ''
        $available[$d] += [decimal]$r['ВНаличииBalance']
        $shipping[$d] += [decimal]$r['КОтгрузкеBalance']
    }
    foreach ($r in $holds) {
        if ($r['Назначение_Key'] -and $r['Назначение_Key'] -ne $zero) { continue }
        $d = Supply-Dimension $r ''
        $q = [decimal]$r['ВРезервеBalance'] + [decimal]$r['КОтгрузкеBalance']
        $held[$d] += $q
        if ($orderKey -and $r['ДокументОтгрузки'] -eq $orderKey -and $r['ДокументОтгрузки_Type'] -eq 'StandardODATA.Document_ЗаказКлиента') { $own[$d] += $q }
    }
    foreach ($d in @($available.Keys)) {
        $available[$d] = [Math]::Max([decimal]0, [decimal]$available[$d] - [Math]::Max([decimal]0, [Math]::Max([decimal]$held[$d], [decimal]$shipping[$d]) - [decimal]$own[$d]))
    }
    # Existing dispatch decisions consume this order's share before waiting rows are considered.
    if (-not $creating) {
        foreach ($r in $doc['Товары']) {
            if ($r['Обособленно'] -or ($r['Назначение_Key'] -and $r['Назначение_Key'] -ne $zero)) { continue }
            if (-not $r['Отменено'] -and $r['ВариантОбеспечения'] -eq 'Отгрузить') {
                $d = Supply-Dimension $r ([string]$doc['Склад_Key'])
                $available[$d] = [Math]::Max([decimal]0, [decimal]$available[$d] - [decimal]$r['Количество'])
            }
        }
    }
    $changed = 0
    foreach ($r in $doc['Товары']) {
        if ($r['Отменено'] -or [decimal]$r['Количество'] -le 0) { continue }
        if (-not $creating -and @('КОбеспечению', 'РезервироватьПоМереПоступления') -notcontains $r['ВариантОбеспечения']) { continue }
        # Segregated or serial-specific supply needs 1C's own allocation; do not borrow ordinary stock for it.
        if ($r['Обособленно'] -or ($r['Назначение_Key'] -and $r['Назначение_Key'] -ne $zero) -or ($r['Серия_Key'] -and $r['Серия_Key'] -ne $zero)) { continue }
        $d = Supply-Dimension $r ([string]$doc['Склад_Key'])
        $action = 'КОбеспечению'
        if ([decimal]$available[$d] -ge [decimal]$r['Количество']) {
            $action = 'Отгрузить'
            $available[$d] -= [decimal]$r['Количество']
        }
        if ($r['ВариантОбеспечения'] -ne $action) { $r['ВариантОбеспечения'] = $action; $changed++ }
    }
    return $changed
}

function Supply-DocumentUrl([string]$key) {
    return $OData + [Uri]::EscapeDataString('Document_ЗаказКлиента') + "(guid'" + (Supply-Guid $key) + "')"
}

function Read-SupplyDocument([string]$url) {
    $doc = Read-SupplyJson ($url + '?$format=json')
    # 1C's standard OData interface uses the entity's DataVersion directly as If-Match.
    # It need not expose an HTTP ETag. Never replace the token with '*' or omit the condition.
    $version = [string]$doc['DataVersion']
    if (-not $version -or $version -notmatch '^[A-Za-z0-9+/]+={0,2}$') { throw '1С не вернула корректную DataVersion: запись обеспечения остановлена' }
    return @{ doc = $doc; etag = $version }
}

function Write-SupplyRows([string]$url, $rows, [string]$etag) {
    if (-not $etag -or $etag -eq '*') { throw '1С не вернула версию документа: запись обеспечения остановлена' }
    [IO.File]::WriteAllText($Body, (New-SupplyJson).Serialize(@{ 'Товары' = $rows }), $Utf8)
    # This publication refuses ordinary writes of posted customer orders in ПриЗаписи (also why creation needs
    # DataLoadMode). Stage only the goods table as exchange data, then ALWAYS run normal Post below, without this
    # header. Posting validates business rules and updates registers; the original rows are restored if it fails.
    $code = Invoke-Curl ($url + '?$format=json') 'PATCH' @('Content-Type: application/json; charset=utf-8', 'Accept: application/json', '1C_OData-DataLoadMode: true', ('If-Match: ' + $etag)) $ODataUser $Body @() $Out
    if ($code -ne '200' -and $code -ne '204') { throw ('Не записано обеспечение 1С: ' + $code + ' ' + (Read-Answer $Out)) }
}

function Post-SupplyDocument([string]$url) {
    # HTTP.sys/IIS on the 1C server rejects an empty POST without an explicit length (411).
    $code = Invoke-Curl ($url + '/Post?PostingModeOperational=false') 'POST' @('Accept: application/json', 'Content-Length: 0') $ODataUser $null @() $Out
    if ($code -ne '200' -and $code -ne '204') { throw ('Не проведено обеспечение 1С: ' + $code + ' ' + (Read-Answer $Out)) }
}

function Do-OrderSupply([string]$id, [string[]]$lines) {
    if ($id -notmatch '^\d+$') { throw 'Некорректный номер задачи обеспечения' }
    $key = ''; $expected = ''; $preview = $false; $probe = $false; $expectedTotal = ''
    foreach ($l in $lines) {
        if ($l.StartsWith('key|')) { $key = Supply-Guid $l.Substring(4) }
        if ($l.StartsWith('number|')) { $expected = $l.Substring(7) }
        if ($l -eq 'preview|1') { $preview = $true }
        if ($l -eq 'probe|1') { $probe = $true }
        if ($l.StartsWith('expected_total|')) { $expectedTotal = $l.Substring(15) }
    }
    if (-not $key -or -not $expected) { throw 'Нет точной связи заказа для обеспечения' }
    if ($probe) { return Do-NativeSupplyProbe $id $key $expected $expectedTotal }
    $journal = Join-Path $DoneDir ('supply-' + $id + '.json')
    $json = New-SupplyJson
    if (Test-Path $journal) {
        $saved = $json.DeserializeObject((Read-Answer $journal))
        if ($saved['phase'] -eq 'done') { return @(('changed=' + $saved['changed']), ('document_key=' + $key)) }
        if ($saved['phase'] -ne 'restored') { throw 'Предыдущая запись обеспечения прервана: проверьте документ в 1С перед повтором. Исходные строки сохранены в журнале агента.' }
    }
    $url = Supply-DocumentUrl $key
    $before = Read-SupplyDocument $url
    $doc = $before['doc']
    if ($doc['Ref_Key'] -ne $key -or $doc['Number'] -ne $expected) { throw 'Не совпала связь заказа 1С: документ не изменён' }
    if (-not $doc['Posted'] -or $doc['DeletionMark'] -or $doc['Статус'] -eq 'Закрыт') { return @('changed=0', ('document_key=' + $key)) }
    $original = $json.Serialize($doc['Товары'])
    $changed = Set-OrderSupply $doc $key $false
    if ($preview) {
        if (-not $before['etag']) { throw 'Проверка без записи: 1С не вернула DataVersion, автоматическое обновление нельзя включить' }
        $ready = 0; $waiting = 0
        foreach ($r in $doc['Товары']) {
            if ($r['Отменено']) { continue }
            if ($r['ВариантОбеспечения'] -eq 'Отгрузить') { $ready++ }
            if ($r['ВариантОбеспечения'] -eq 'КОбеспечению') { $waiting++ }
        }
        return @(('changed=' + $changed), ('ready_lines=' + $ready), ('waiting_lines=' + $waiting), ('document_key=' + $key))
    }
    if ($changed -eq 0) { return @('changed=0', ('document_key=' + $key)) }
    # Read again after the balance requests; never overwrite an accountant's concurrent edit.
    $current = Read-SupplyDocument $url
    if ($current['doc']['DataVersion'] -ne $before['doc']['DataVersion'] -or $current['etag'] -ne $before['etag']) { throw 'Заказ изменён в 1С во время проверки: обеспечение не записано' }
    $snapshot = @{ phase = 'pending'; key = $key; rows = $json.DeserializeObject($original) }
    [IO.File]::WriteAllText($journal, $json.Serialize($snapshot), $Utf8)
    Write-SupplyRows $url $doc['Товары'] $before['etag']
    $written = Read-SupplyDocument $url
    try {
        Post-SupplyDocument $url
    } catch {
        $failure = [string]$_
        # Capture the FIRST error before any read/write reuses the HTTP response file. A failed recovery must
        # never replace the actual reason why the changed order could not be posted.
        $snapshot['posting_error'] = $failure
        [IO.File]::WriteAllText($journal, $json.Serialize($snapshot), $Utf8)
        try {
            $latest = Read-SupplyDocument $url
            if ($latest['doc']['DataVersion'] -ne $written['doc']['DataVersion']) { throw 'заказ изменён после записи — автоматический откат остановлен' }
            Write-SupplyRows $url $snapshot['rows'] $latest['etag']
            Post-SupplyDocument $url
            $restored = Read-SupplyDocument $url
            if (-not $restored['doc']['Posted'] -or $json.Serialize($restored['doc']['Товары']) -ne $original) { throw '1С не подтвердила восстановление исходных строк' }
        } catch {
            $snapshot['recovery_error'] = [string]$_
            [IO.File]::WriteAllText($journal, $json.Serialize($snapshot), $Utf8)
            throw ($failure + '; восстановление не подтверждено: ' + $snapshot['recovery_error'] + '; требуется проверка документа в 1С')
        }
        $snapshot['phase'] = 'restored'
        [IO.File]::WriteAllText($journal, $json.Serialize($snapshot), $Utf8)
        throw ($failure + '; исходные строки восстановлены, ошибка сохранена в задаче')
    }
    $verified = Read-SupplyDocument $url
    if (-not $verified['doc']['Posted'] -or $json.Serialize($verified['doc']['Товары']) -ne $json.Serialize($doc['Товары'])) { throw '1С не подтвердила записанное обеспечение: требуется проверка документа' }
    [IO.File]::WriteAllText($journal, $json.Serialize(@{ phase = 'done'; changed = $changed }), $Utf8)
    return @(('changed=' + $changed), ('document_key=' + $key))
}

# Find the infobase behind this exact LOCAL IIS publication, never a guessed server/database or another user.
function Find-NativeInfobase([string]$odataUrl, [string]$iisConfig) {
    $uri = New-Object Uri($odataUrl)
    if (@('127.0.0.1', 'localhost', '::1') -notcontains $uri.Host -or $uri.AbsolutePath -notmatch '(?i)^(.*)/odata/standard\.odata/?$') { throw 'Для проверки нужна локальная публикация OData' }
    $publication = [Uri]::UnescapeDataString($matches[1]).TrimEnd('/')
    if ($publication.Contains('..')) { throw 'Недопустимый путь публикации' }
    $paths = @()
    if (Test-Path $iisConfig) {
        $iis = New-Object Xml.XmlDocument; $iis.Load($iisConfig)
        foreach ($vd in $iis.SelectNodes('/configuration/system.applicationHost/sites/site/application/virtualDirectory')) {
            $prefix = ([string]$vd.ParentNode.GetAttribute('path')).TrimEnd('/') + ([string]$vd.GetAttribute('path')).TrimEnd('/')
            if ($publication -ne $prefix -and -not $publication.StartsWith($prefix + '/', [StringComparison]::OrdinalIgnoreCase)) { continue }
            $physical = [Environment]::ExpandEnvironmentVariables($vd.GetAttribute('physicalPath'))
            $suffix = $publication.Substring($prefix.Length).TrimStart('/')
            if ($suffix) { $physical = Join-Path $physical $suffix }
            $paths += Join-Path $physical 'default.vrd'
        }
    }
    $bases = @{}
    foreach ($path in $paths) {
        if (-not (Test-Path $path)) { continue }
        $vrd = New-Object Xml.XmlDocument; $vrd.Load($path)
        $ib = $vrd.DocumentElement.GetAttribute('ib')
        if ($ib) { $bases[$ib] = $true }
    }
    if ($bases.Count -ne 1) { throw 'Не найдена однозначная база локальной публикации IIS; проверка остановлена' }
    $ib = @($bases.Keys)[0]
    if ($ib -match '(?i)(^|;)\s*(Usr|Pwd|UC)\s*=' -or $ib -notmatch '(?i)(^|;)\s*(Srvr|File)\s*=') { throw 'Недопустимая строка базы публикации; проверка остановлена' }
    return $ib.TrimEnd(';') + ';'
}

function Native-ProbeError($record) {
    $messages = @(); $e = $record.Exception
    while ($e) { $messages = @([string]$e.Message) + $messages; $e = $e.InnerException }
    return ($messages -join "`n")
}

function Native-ProbeMessages($connection) {
    $texts = @()
    try {
        $messages = [Kotlov.NativeCom]::Call($connection, 'GetUserMessages', @())
        if ($messages -is [Collections.IList]) {
            foreach ($message in $messages) { $texts += [string][Kotlov.NativeCom]::Get($message, 'Text') }
        } else {
            $count = [int][Kotlov.NativeCom]::Call($messages, 'Count', @())
            for ($i = 0; $i -lt $count; $i++) {
                $message = [Kotlov.NativeCom]::Call($messages, 'Get', @($i))
                $texts += [string][Kotlov.NativeCom]::Get($message, 'Text')
            }
        }
    } catch { } # The exception itself remains available on versions without this method.
    return ,$texts
}

# No field is assigned. Native posting is attempted under the API user inside our own transaction, ALWAYS rolled
# back. This obtains 1C's exception chain and user messages without DataLoadMode or bypassing business validation.
function Invoke-NativePostingProbe($connection, $doc, [string]$expected, [decimal]$total) {
    $report = @{ number = $expected; expected_total = $total.ToString('0.00', [Globalization.CultureInfo]::InvariantCulture); posting_validated = $false; rolled_back = $false; error = ''; messages = @() }
    $started = $false
    try {
        if ([string][Kotlov.NativeCom]::Get($doc, 'Номер') -ne $expected -or [decimal][Kotlov.NativeCom]::Get($doc, 'СуммаДокумента') -ne $total) { throw 'Не совпали номер или сумма контрольного заказа: запись не выполнялась' }
        $status = [Kotlov.NativeCom]::Get($doc, 'Статус')
        if (-not [Kotlov.NativeCom]::Get($doc, 'Проведен') -or [Kotlov.NativeCom]::Get($doc, 'ПометкаУдаления') -or [Kotlov.NativeCom]::Call($connection, 'XMLString', @($status)) -eq 'Закрыт') { throw 'Контрольный документ закрыт, удалён или не проведён: запись не выполнялась' }
        [void][Kotlov.NativeCom]::Call($connection, 'BeginTransaction', @()); $started = $true
        $exchange = [Kotlov.NativeCom]::Get($doc, 'ОбменДанными')
        [Kotlov.NativeCom]::Set($exchange, 'Загрузка', $false)
        $writeMode = [Kotlov.NativeCom]::Get([Kotlov.NativeCom]::Get($connection, 'РежимЗаписиДокумента'), 'Проведение')
        $postingMode = [Kotlov.NativeCom]::Get([Kotlov.NativeCom]::Get($connection, 'РежимПроведенияДокумента'), 'Неоперативный')
        [void][Kotlov.NativeCom]::Call($doc, 'Записать', @($writeMode, $postingMode))
        if (-not [Kotlov.NativeCom]::Call($connection, 'TransactionActive', @())) { throw '1С завершила контрольную транзакцию до отката: требуется проверка документа' }
        $report['posting_validated'] = $true
    } catch {
        $report['error'] = Native-ProbeError $_
        $report['messages'] = Native-ProbeMessages $connection
    } finally {
        if ($started) {
            try {
                if ([Kotlov.NativeCom]::Call($connection, 'TransactionActive', @())) { [void][Kotlov.NativeCom]::Call($connection, 'RollbackTransaction', @()) }
                $report['rolled_back'] = -not [Kotlov.NativeCom]::Call($connection, 'TransactionActive', @())
            } catch { $report['error'] += "`nОшибка отката: " + (Native-ProbeError $_) }
        }
        if ($report['messages'].Count -eq 0) { $report['messages'] = Native-ProbeMessages $connection }
    }
    return $report
}

function Run-NativeProbeWorker([string]$id) {
    if ($id -notmatch '^\d+$') { throw 'Некорректный номер контрольной задачи' }
    $json = New-SupplyJson
    $request = $json.DeserializeObject((Read-Answer (Join-Path $DoneDir ('native-probe-' + $id + '-request.json'))))
    $key = Supply-Guid ([string]$request['key']); $expected = [string]$request['number']
    $total = [decimal]::Parse([string]$request['total'], [Globalization.CultureInfo]::InvariantCulture)
    if (-not $key -or -not $expected -or $total -le 0) { throw 'Нет точных реквизитов контрольного заказа' }
    $report = @{ number = $expected; document_key = $key; posting_validated = $false; rolled_back = $false; error = ''; messages = @() }
    $connector = $null; $connection = $null; $doc = $null; $password = ''; $phase = 'publication'
    try {
        $iisConfig = Join-Path $env:windir 'System32/inetsrv/config/applicationHost.config'
        $nativeIis = Join-Path $env:windir 'Sysnative/inetsrv/config/applicationHost.config'
        if (Test-Path $nativeIis) { $iisConfig = $nativeIis }
        $ib = Find-NativeInfobase $OData $iisConfig
        $password = Unprotect $cfg['odata_password']
        $user = ([string]$cfg['odata_user']).Replace('"', '""')
        $phase = 'connector'
        $connector = New-Object -ComObject 'V83.COMConnector'
        $phase = 'connect'
        $connection = [Kotlov.NativeCom]::Call($connector, 'Connect', @($ib + 'Usr="' + $user + '";Pwd="' + $password.Replace('"', '""') + '";'))
        $phase = 'document_uuid'
        $uuid = [Kotlov.NativeCom]::Call($connection, 'NewObject', @('УникальныйИдентификатор', $key))
        $phase = 'document_manager'
        $manager = [Kotlov.NativeCom]::Get([Kotlov.NativeCom]::Get($connection, 'Документы'), 'ЗаказКлиента')
        $phase = 'document_reference'
        $reference = [Kotlov.NativeCom]::Call($manager, 'ПолучитьСсылку', @($uuid))
        $phase = 'document_object'
        $doc = [Kotlov.NativeCom]::Call($reference, 'ПолучитьОбъект', @())
        $phase = 'native_validation'
        $report = Invoke-NativePostingProbe $connection $doc $expected $total
        $report['document_key'] = $key
    } catch { $report['error'] = Native-ProbeError $_ }
    finally {
        foreach ($o in @($doc, $connection, $connector)) {
            if ($o -and [Runtime.InteropServices.Marshal]::IsComObject($o)) {
                try { [void][Runtime.InteropServices.Marshal]::ReleaseComObject($o) } catch { }
            }
        }
    }
    $report['worker_phase'] = $phase
    $report['process_bits'] = [IntPtr]::Size * 8
    $report['system_account'] = [Security.Principal.WindowsIdentity]::GetCurrent().IsSystem
    if ($password) {
        $report['error'] = ([string]$report['error']).Replace($password.Replace('"', '""'), '[REDACTED]').Replace($password, '[REDACTED]')
        $safeMessages = @()
        foreach ($m in $report['messages']) { $safeMessages += ([string]$m).Replace($password.Replace('"', '""'), '[REDACTED]').Replace($password, '[REDACTED]') }
        $report['messages'] = $safeMessages
    }
    $text = $json.Serialize($report)
    [IO.File]::WriteAllText((Join-Path $DoneDir ('native-probe-' + $id + '-result.json')), $text, $Utf8)
}

function Do-NativeSupplyProbe([string]$id, [string]$key, [string]$expected, [string]$total) {
    if ($id -notmatch '^\d+$' -or $total -notmatch '^\d+\.\d{2}$') { throw 'Некорректные реквизиты контрольной задачи' }
    $json = New-SupplyJson
    $request = Join-Path $DoneDir ('native-probe-' + $id + '-request.json')
    $result = Join-Path $DoneDir ('native-probe-' + $id + '-result.json')
    if ((Test-Path $request) -and -not (Test-Path $result)) { throw 'Контрольная проверка прервана: проверьте документ в 1С перед новым запуском' }
    if (-not (Test-Path $result)) {
        [IO.File]::WriteAllText($request, $json.Serialize(@{ key = $key; number = $expected; total = $total }), $Utf8)
        $hostPath = Join-Path $PSHOME 'powershell.exe'
        if ([IntPtr]::Size -eq 8 -and -not [Type]::GetTypeFromProgID('V83.COMConnector')) {
            $x86 = Join-Path $env:windir 'SysWOW64/WindowsPowerShell/v1.0/powershell.exe'
            if (Test-Path $x86) { $hostPath = $x86 }
        }
        $scriptPath = Join-Path $Root 'agent.ps1'
        $worker = Start-Process -FilePath $hostPath -ArgumentList ('-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' + $scriptPath + '" -NativeProbe ' + $id) -WindowStyle Hidden -PassThru
        if (-not $worker.WaitForExit(120000)) { $worker.Kill(); throw 'Истёк срок контрольной проверки: проверьте документ в 1С, повтор остановлен' }
        if (-not (Test-Path $result)) { throw 'Контрольная проверка не вернула отчёт: повтор остановлен' }
    }
    $up = Join-Path $Root 'last-upload.txt'
    $sent = Invoke-Curl ($Site + '/1c/agent/tasks/' + $id + '/part?name=native_probe&code=200') 'POST' ($SiteHeaders + @('Content-Type: application/octet-stream')) $null $result @() $up
    if ($sent -ne '200') { throw 'Сайт не принял отчёт контрольной проверки; отчёт сохранён у агента' }
    $report = $json.DeserializeObject((Read-Answer $result))
    if ($report['document_key'] -ne $key -or $report['number'] -ne $expected -or ($report['posting_validated'] -and $report['expected_total'] -ne $total)) { throw 'Не совпала связь контрольного отчёта 1С' }
    if (-not $report['posting_validated'] -or -not $report['rolled_back']) { throw (($report['messages'] -join ' ') + ' ' + $report['error']) }
    return @('changed=0', 'posting_validated=1', 'rolled_back=1', ('document_key=' + $key))
}

if (-not (Test-Path $DoneDir)) { [void](New-Item -ItemType Directory -Path $DoneDir) }
if ($NativeProbe) { Run-NativeProbeWorker $NativeProbe; exit 0 }

$agentMutex = New-Object System.Threading.Mutex($false, 'Global\KOTLOV1CAgent')
$ownsMutex = $false
try {
    try { $ownsMutex = $agentMutex.WaitOne(0, $false) }
    catch [System.Threading.AbandonedMutexException] { $ownsMutex = $true }
    if (-not $ownsMutex) { exit 0 }
    if ($Listen) { Log 'Fast listener started: waiting for queue notifications' }
for ($round = 0; $Listen -or $round -lt 20; $round++) {
    $nextUrl = $Site + '/1c/agent/tasks/next'
    if ($Listen) { $nextUrl += '?wait=20' }
    $code = Invoke-Curl $nextUrl 'GET' $SiteHeaders $null $null @() $Out
    if ($code -ne '200') { Log ('Сайт не отдал задачу: ' + $code); exit 1 }
    $lines = [IO.File]::ReadAllLines($Out, $Utf8)
    if ($lines.Length -eq 0 -or $lines[0] -eq 'none') {
        if (-not $Listen) { exit 0 }
        Start-Sleep -Seconds 1
        continue
    }

    $head = $lines[0].Split('|')
    if ($head[0] -ne 'task' -or $lines[$lines.Length - 1] -ne 'end') { Log 'Задача пришла не целиком, попробую в следующий раз'; exit 1 }
    $id = $head[1]; $type = $head[2]
    $doneFile = Join-Path $DoneDir ('task-' + $id + '.txt')

    # Already done in 1C, only the answer to the site was lost: report it again instead of doing it twice.
    if (Test-Path $doneFile) {
        Log ('Задача №' + $id + ': уже выполнена раньше, повторяю ответ сайту')
        if (-not (Send-Result $id ([IO.File]::ReadAllLines($doneFile, $Utf8)) $doneFile)) { exit 1 }
        continue
    }

    Log ('Задача №' + $id + ' (' + $type + '): строк ' + ($lines.Length - 2))
    try {
        switch ($type) {
            'price_batch' { $data = Do-PriceBatch $lines }
            'odata_read' { $data = Do-ODataRead $id $lines }
            'doc_status' { $data = Do-ODataRead $id $lines }
            'onec_order' {
                if ($lines.Length -eq 3 -and $lines[1].StartsWith('number-only|')) { $data = Repair-InvoiceNumber $lines[1] }
                else { $data = Do-Create $lines 'Document_ЗаказКлиента' }
            }
            'onec_order_supply' { $data = Do-OrderSupply $id $lines }
            'onec_item' { $data = Do-Create $lines 'Catalog_Номенклатура' }
            'onec_label_card_repair' { $data = Do-LabelCardRepair $id $lines }
            'onec_unit_barcode' { $data = Do-UnitBarcode $id $lines }
            'onec_label_item_update' { $data = Do-LabelItemUpdate $id $lines }
            'onec_item_requisites' { $data = Do-LabelItemUpdate $id $lines }
            'purchase_draft' { $data = Do-Create $lines 'Document_ПриобретениеТоваровУслуг' }
            'onec_supplier_order' { $data = Do-Create $lines 'Document_ЗаказПоставщику' }
            default { throw ('Агент версии ' + $AgentVersion + ' не умеет задачи «' + $type + '»: обновите agent.ps1 с сайта') }
        }
        $form = @('ok=1') + $data
        [IO.File]::WriteAllLines($doneFile, $form, $Utf8)
        Log ('Задача №' + $id + ': готово ' + ($data -join ' '))
        if (-not (Send-Result $id $form $doneFile)) { exit 1 }
    } catch {
        $err = ([string]$_) -replace '\s+', ' '
        if ($err.Length -gt 1500) { $err = $err.Substring(0, 1500) }
        Log ('Задача №' + $id + ': ошибка ' + $err)
        # The error goes to the site; if even that fails, the run goes on with the next task.
        try { [void](Send-Result $id @('ok=0', ('error=' + $err)) $null) } catch { Log ('Задача №' + $id + ': ошибка не ушла на сайт: ' + [string]$_) }
    }
}
} finally {
    if ($ownsMutex) { $agentMutex.ReleaseMutex() }
    $agentMutex.Close()
}
