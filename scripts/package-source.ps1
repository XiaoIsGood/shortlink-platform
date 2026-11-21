param(
    [Parameter(Mandatory = $true)]
    [string]$OutputPath
)

$ErrorActionPreference = 'Stop'
$projectRoot = Split-Path -Parent $PSScriptRoot
$archivePath = [IO.Path]::GetFullPath($OutputPath)
if ([IO.Path]::GetExtension($archivePath) -ne '.zip') {
    throw '源码归档输出必须使用 .zip 扩展名。'
}

Push-Location -LiteralPath $projectRoot
try {
    $changes = @(& git status --porcelain)
    if ($LASTEXITCODE -ne 0) { throw '读取 Git 状态失败。' }
    if ($changes.Count -gt 0) { throw '请先审查并提交全部源码变更，再生成对应提交的源码包。' }

    $trackedPaths = @(& git -c core.quotePath=false ls-files)
    if ($LASTEXITCODE -ne 0) { throw '读取源码清单失败。' }
    $forbidden = $trackedPaths | Where-Object {
        $_ -match '(^|/)(node_modules|vendor|dist|work|storage|outputs|coverage|\.git)(/|$)' -or
        $_ -match '(\.(pem|key|p12|pfx|sqlite|sqlite3|db|log|psd|ai|zip)$|(^|/)config\.local\.php$|\.env\.local$)'
    }
    if ($forbidden) { throw '源码清单中含运行秘密、依赖、测试产物或未核对素材，请先审查。' }

    [IO.Directory]::CreateDirectory([IO.Path]::GetDirectoryName($archivePath)) | Out-Null
    & git archive --format=zip --prefix=shortlink-platform/ --output=$archivePath HEAD
    if ($LASTEXITCODE -ne 0) { throw '生成源码 ZIP 失败。' }

    $archive = [IO.Compression.ZipFile]::OpenRead($archivePath)
    try {
        $entryNames = @($archive.Entries | Where-Object { $_.Name } | ForEach-Object { $_.FullName })
        if ($entryNames.Count -ne $trackedPaths.Count) { throw 'ZIP 文件数量与 Git 源码清单不一致。' }
        foreach ($requiredPath in @('package.json', 'pnpm-lock.yaml', 'server/composer.lock', 'src/main.ts', 'server/public/index.php', 'README.md')) {
            if ("shortlink-platform/$requiredPath" -notin $entryNames) { throw "源码包缺少必需文件：$requiredPath" }
        }
    } finally {
        $archive.Dispose()
    }

    [pscustomobject]@{
        文件 = $archivePath
        提交 = (& git rev-parse HEAD)
        文件数 = $trackedPaths.Count
        SHA256 = (Get-FileHash -LiteralPath $archivePath -Algorithm SHA256).Hash
    }
} finally {
    Pop-Location
}
