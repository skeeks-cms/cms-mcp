function Get-SkeeksRestProfilePath([string]$HostName) {
    if ($HostName -notmatch '^[a-zA-Z0-9.-]+$') {
        throw 'Site must be a plain DNS host.'
    }
    $file = $HostName.ToLowerInvariant() + '-rest-api.json'
    $directory = Join-Path $env:USERPROFILE '.skeeks\oauth\rest'
    $current = Join-Path $directory $file
    $legacy = Join-Path $env:USERPROFILE ('.codex\oauth\' + $file)
    if ((Test-Path -LiteralPath $current -PathType Leaf) -or
        ((Test-Path -LiteralPath $directory -PathType Container) -and
         !(Test-Path -LiteralPath $legacy -PathType Leaf))) {
        return $current
    }
    return $legacy
}
