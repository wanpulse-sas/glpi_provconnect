<?php

require_once __DIR__ . '/bootstrap.php';

final class Config
{
    public static function getConfigurationValues($context, $names)
    {
        if ($names !== ['server_url']) {
            throw new RuntimeException('Association rendering must not request the API key.');
        }
        return ['server_url' => 'https://manager.example.test/root'];
    }
}
require __DIR__ . '/template_renderer_stub.php';
require __DIR__ . '/../provconnect/inc/association.class.php';
$checks = 0;
function verify($condition, $description)
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException($description);
    }
    $checks++;
}
$server = 'https://manager.example.test/root';
$guid = '11111111-1111-1111-1111-111111111111';
$source = hash('sha256', $server);
$link = ['agent_identifier' => $guid, 'source_hash' => $source];
$settings = PluginProvconnectAssociation::settings();
verify(PluginProvconnectAssociation::deviceUrl($server, $guid, $source) === $server . '/Device/' . $guid . '#/Monitor/SystemInformations', 'Preserve manager base path and existing device route');
verify(PluginProvconnectAssociation::deviceUrl($server . '/', strtoupper($guid), $source) !== null, 'Normalize trailing slash and GUID case');
verify(PluginProvconnectAssociation::deviceUrl($server, $guid, hash('sha256', 'another manager')) === null, 'Reject associations from another manager');
verify(PluginProvconnectAssociation::deviceUrl($server, '"><script>alert(1)</script>', $source) === null, 'Reject malformed identifiers');
foreach (['javascript:alert(1)', 'https://user:secret@example.test', 'https://example.test/?key=secret', 'https://example.test/#fragment', 'file:///etc/passwd'] as $unsafe) {
    verify(PluginProvconnectAssociation::deviceUrl($unsafe, $guid, hash('sha256', $unsafe)) === null, 'Reject unsafe manager URL');
}
$http = 'http://host.docker.internal:8081';
verify(PluginProvconnectAssociation::deviceUrl($http, $guid, hash('sha256', $http)) === null, 'Reject HTTP manager URLs');
$html = PluginProvconnectAssociation::render($link, $settings);
verify(strpos($html, 'rel="noopener noreferrer"') !== false && strpos($html, 'Open in ProvConnect') !== false, 'Render accessible external device link');
verify(PluginProvconnectAssociation::render($link, $settings, false) === $guid, 'Export a plain GUID rather than HTML');
verify(PluginProvconnectAssociation::render(null, $settings) === 'Not linked', 'Show an unlinked computer clearly');
verify(strpos(PluginProvconnectAssociation::render(array_replace($link, ['source_hash' => 'wrong']), $settings), '<a') === false, 'Do not link another managers association');
echo $checks . " association display checks passed.\n";
