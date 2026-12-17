$ErrorActionPreference='Stop'
$repo=Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
$tokens=$null;$errors=$null
$ast=[Management.Automation.Language.Parser]::ParseFile((Join-Path $repo 'public/downloads/onec-agent/agent.ps1'),[ref]$tokens,[ref]$errors)
if($errors.Count){throw ($errors|Out-String)}
foreach($f in $ast.FindAll({param($n) $n -is [Management.Automation.Language.FunctionDefinitionAst]},$false)){Invoke-Expression $f.Extent.Text}
$Utf8=New-Object Text.UTF8Encoding($false);$OData='http://one-c-fixture.invalid/odata/';$ODataUser='fixture-only';$Out=Join-Path $env:TEMP ('labels-out-'+[guid]::NewGuid()+'.json');$Body=Join-Path $env:TEMP ('labels-body-'+[guid]::NewGuid()+'.json')

$entity='Document_ПриобретениеТоваровУслуг'
$script:writes=0
$script:found=$false
function Invoke-Curl($url,$method){
    if($method -eq 'GET'){return '200'}
    if($method -ne 'POST' -or $url -notlike '*format=json'){throw 'unexpected request'}
    $script:writes++
    return '201'
}
function Read-Answer($file){
    if($script:found -or $script:writes){return '{"Ref_Key":"aaaaaaaa-0000-0000-0000-000000000001","Number":"1"}'}
    return '{"value":[]}'
}
function Fixture-Lines($posted) {
 $json=(New-SupplyJson).Serialize(@{Posted=$posted;НомерВходящегоДокумента='TEST1'})
 return @('find|Document_Test?$format=json',('body|'+[Convert]::ToBase64String($Utf8.GetBytes($json))))
}
try{
 $blocked=$false
 try{Do-Create (Fixture-Lines $true) $entity}catch{$blocked=$_.Exception.Message -like '*черновик*'}
 if(-not $blocked -or $script:writes){throw 'posting not blocked'}
 $script:found=$true
 $result=Do-Create (Fixture-Lines $false) $entity
 if($script:writes -or $result -notcontains 'existed=1'){throw 'duplicate purchase'}
 $script:found=$false
 $result=Do-Create (Fixture-Lines $false) $entity
 if($script:writes -ne 1 -or $result -notcontains 'existed=0'){throw 'draft missing'}
 Write-Output 'PASS: purchase draft and duplicate control'
} finally {if(Test-Path -LiteralPath $Body){Remove-Item -LiteralPath $Body}}
