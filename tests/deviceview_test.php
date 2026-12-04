<?php

require_once __DIR__ . '/bootstrap.php';

require __DIR__ . '/../provconnect/inc/deviceview.class.php';
$base = ['ip' => '192.0.2.12', 'mac' => 'aa:bb:cc:dd:ee:11', 'serial' => 'BIOS-123', 'computer' => ['name' => 'GLPI workstation']];
$rows = [];
foreach ([['zulu', 'Linked'], ['beta', 'Ready'], ['Alpha', 'Ready'], ['other', 'Unmatched'], ['duplicate', 'Ambiguous']] as $id => [$name, $status]) {
    $rows[] = array_merge($base, ['guid' => 'device-' . $id, 'hostname' => $name, 'status' => $status]);
}
$checks = 0;
$expect = static function ($condition) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('Device filtering or ordering regression');
    }
    $checks++;
};
$sorted = PluginProvconnectDeviceview::rows($rows, '', '', 'potential');
$expect(array_column($sorted, 'hostname') === ['Alpha', 'beta', 'duplicate', 'other', 'zulu']);
$expect(array_column(PluginProvconnectDeviceview::rows($rows, '', '', 'name'), 'hostname') === ['Alpha', 'beta', 'duplicate', 'other', 'zulu']);
$expect(count(PluginProvconnectDeviceview::rows($rows, 'ALPHA', 'Ready', 'potential')) === 1);
$expect(PluginProvconnectDeviceview::rows($rows, 'ALPHA', 'Linked', 'potential') === []);
foreach (['192.0.2', 'aa:bb', 'bios-123', 'GLPI WORKSTATION'] as $search) {
    $expect(count(PluginProvconnectDeviceview::rows($rows, $search, '', 'potential')) === 5);
}
$expect(count(PluginProvconnectDeviceview::rows($rows, 'device-4', '', 'potential')) === 1);
$expect(count($rows) === 5 && $rows[0]['hostname'] === 'zulu');
$expect(PluginProvconnectDeviceview::contains('Équipement', 'éQUI'));
$expect(PluginProvconnectDeviceview::rows([], '', '', 'potential') === []);
// Name-only order must override status priority.
$expect(PluginProvconnectDeviceview::rows([array_replace($rows[0], ['hostname' => 'Aardvark']), $rows[1]], '', '', 'name')[0]['status'] === 'Linked');
echo $checks . " device search and ordering checks passed.\n";
