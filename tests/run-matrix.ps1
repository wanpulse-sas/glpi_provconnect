$ErrorActionPreference = 'Stop'
$pluginRoot = Join-Path (Split-Path $PSScriptRoot -Parent) 'provconnect'
$testsRoot = $PSScriptRoot
$fixtures = @('marketplace_glpi_test.php','ui_glpi_test.php','v1_inventory_glpi_test.php','legacy_glpi_test.php','webhook_reconnect_glpi_test.php')
try {
    foreach ($fixture in $fixtures) { Copy-Item (Join-Path $testsRoot $fixture) (Join-Path $pluginRoot "front/$fixture") -Force }
    foreach ($version in @('10','11','12')) {
        $container = "glpi-provconnect-validation-glpi$version-1"
        $port = 8081 + ([int] $version - 10)
        $base = "http://localhost:$port"
        $ready = $false
        for ($attempt = 0; $attempt -lt 60; $attempt++) {
            try {
                $check = Invoke-WebRequest $base -SkipHttpErrorCheck -TimeoutSec 5
                if ($check.StatusCode -eq 200 -and $check.Content.Contains('id="login_name"')) { $ready = $true; break }
            } catch {
                Write-Verbose "Waiting for GLPI $version HTTP initialization."
            }
            Start-Sleep -Seconds 2
        }
        if (!$ready) { throw "GLPI $version did not finish initializing" }
        docker exec $container php /var/www/glpi/bin/console plugin:install provconnect --username=glpi --force --no-interaction
        if ($LASTEXITCODE -ne 0) { throw "GLPI $version installation failed" }
        docker exec $container php /var/www/glpi/bin/console plugin:activate provconnect --no-interaction
        if ($LASTEXITCODE -ne 0) { throw "GLPI $version activation failed" }
        $session = New-Object Microsoft.PowerShell.Commands.WebRequestSession
        $initial = Invoke-WebRequest $base -WebSession $session
        $body = @{login_name='glpi';login_password='glpi';auth='local';noAUTO='1';submit='Sign in'}
        foreach ($field in @('login_name','login_password')) {
            $input = [regex]::Match($initial.Content, '<input\b[^>]*id="' + $field + '"[^>]*>').Value
            $name = [regex]::Match($input, 'name="([^"]+)"').Groups[1].Value
            if ($name) { $body[$name] = 'glpi' }
        }
        $token = [regex]::Match($initial.Content, 'name=["'']_glpi_csrf_token["''][^>]*value=["'']([^"'']+)').Groups[1].Value
        if ($token) { $body['_glpi_csrf_token'] = $token }
        $null = Invoke-WebRequest "$base/front/login.php" -Method Post -WebSession $session -Body $body
        $asset = if ($version -eq '10') { 'public/js/device-matching.js' } else { 'js/device-matching.js' }
        $script = Invoke-WebRequest "$base/marketplace/provconnect/$asset" -WebSession $session -SkipHttpErrorCheck
        if ($script.StatusCode -ne 200 -or !$script.Content.Contains('showSelectedDevice')) {
            throw "GLPI $version did not serve the Device Matching script"
        }
        foreach ($fixture in $fixtures) {
            $r = Invoke-WebRequest "$base/marketplace/provconnect/front/$fixture" -WebSession $session -SkipHttpErrorCheck
            $text = [regex]::Replace($r.Content, '<[^>]+>', ' ') -replace '\s+', ' '
            [pscustomobject]@{Version=$version;Check=$fixture;Status=$r.StatusCode;Result=$text.Substring(0,[Math]::Min(220,$text.Length))} | ConvertTo-Json -Compress
            if ($r.StatusCode -ne 200 -or $text -notmatch 'checks passed|checks_passed|Legacy migration preserves') { throw "GLPI $version failed $fixture" }
        }

    }
} finally {
    foreach ($fixture in $fixtures) { Remove-Item -LiteralPath (Join-Path $pluginRoot "front/$fixture") -ErrorAction SilentlyContinue }
}
