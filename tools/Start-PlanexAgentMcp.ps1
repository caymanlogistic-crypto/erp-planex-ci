param(
    [string]$BaseUrl = 'https://plan-ex.ru/erpv2',
    [string]$CredentialPath = 'C:\plan-ex\ERP-PLANEX\local\secrets\erp-visual-review.credential.xml',
    [string]$DownloadDir = 'C:\plan-ex\ERP-PLANEX\local\agent-downloads'
)
$ErrorActionPreference = 'Stop'
if (-not (Test-Path -LiteralPath $CredentialPath -PathType Leaf)) {
    throw 'Защищённые учётные данные gpt не найдены.'
}
$credential = Import-Clixml -LiteralPath $CredentialPath
if ($credential -isnot [pscredential]) { throw 'Файл учётных данных имеет неверный формат.' }
$env:PLANEX_AGENT_BASE_URL = $BaseUrl
$env:PLANEX_AGENT_LOGIN = $credential.UserName
$env:PLANEX_AGENT_PASSWORD = $credential.GetNetworkCredential().Password
$env:PLANEX_AGENT_DOWNLOAD_DIR = $DownloadDir
try {
    & python (Join-Path $PSScriptRoot 'planex_agent_mcp.py')
    exit $LASTEXITCODE
} finally {
    Remove-Item Env:PLANEX_AGENT_PASSWORD,Env:PLANEX_AGENT_LOGIN,Env:PLANEX_AGENT_BASE_URL,Env:PLANEX_AGENT_DOWNLOAD_DIR -ErrorAction SilentlyContinue
}
