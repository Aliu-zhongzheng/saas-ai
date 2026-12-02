param([Parameter(Mandatory=$true)][string]$Script)
$env:APP_ENV = 'testing'
& "D:\phpstudy_pro\Extensions\php\php8.2.9nts\php.exe" $Script
exit $LASTEXITCODE
