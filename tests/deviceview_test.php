<?php

require_once __DIR__ . '/bootstrap.php';

require __DIR__ . '/../provconnect/inc/deviceview.class.php';
$base = ['ip' => '192.0.2.12', 'mac' => 'aa:bb:cc:dd:ee:11', 'serial' => 'BIOS-123', 'computer' => ['name' => 'GLPI workstation']];
$rows = [];
foreach ([['zulu', 'Linked'], ['beta', 'Ready'], ['Alpha', 'Ready'], ['other', 'Unmatched'], ['duplicate', 'Ambiguous'], ['collision', 'Conflict'], ['excluded', 'Excluded']] as $id => [$name, $status]) {
    $rows[] = array_merge($base, ['guid' => 'device-' . $id, 'hostname' => $name, 'status' => $status]);
}
$checks = 0;
$expect = static function ($condition) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('Device filtering or ordering regression');
    }
    $checks++;
};
$all = PluginProvconnectDeviceview::STATUSES;
$default = PluginProvconnectDeviceview::selectedStatuses(null, false);
$sorted = PluginProvconnectDeviceview::rows($rows, '', $all, 'potential');
$expect(array_column($sorted, 'hostname') === ['Alpha', 'beta', 'duplicate', 'collision', 'other', 'excluded', 'zulu']);
$expect(array_column(PluginProvconnectDeviceview::rows($rows, '', $all, 'name'), 'hostname') === ['Alpha', 'beta', 'collision', 'duplicate', 'excluded', 'other', 'zulu']);
$expect(array_column(PluginProvconnectDeviceview::rows($rows, '', $default, 'potential'), 'status') === ['Ready', 'Ready', 'Ambiguous', 'Conflict']);
$expect(PluginProvconnectDeviceview::selectedStatuses(null, true) === []);
$expect(PluginProvconnectDeviceview::selectedStatuses(['Linked', 'invalid', 'Linked', 'Ready'], true) === ['Ready', 'Linked']);
$expect(PluginProvconnectDeviceview::selectedStatuses('Linked', false) === ['Linked']);
$expect(PluginProvconnectDeviceview::rows($rows, '', [], 'name') === []);
$expect(count(PluginProvconnectDeviceview::rows($rows, 'ALPHA', ['Ready'], 'potential')) === 1);
$expect(PluginProvconnectDeviceview::rows($rows, 'ALPHA', ['Linked'], 'potential') === []);
foreach (['192.0.2', 'aa:bb', 'bios-123', 'GLPI WORKSTATION'] as $search) {
    $expect(count(PluginProvconnectDeviceview::rows($rows, $search, $all, 'potential')) === 7);
}
$expect(count(PluginProvconnectDeviceview::rows($rows, 'device-4', $all, 'potential')) === 1);
$expect(count($rows) === 7 && $rows[0]['hostname'] === 'zulu');
$expect(PluginProvconnectDeviceview::contains('Équipement', 'éQUI'));
$expect(PluginProvconnectDeviceview::rows([], '', $all, 'potential') === []);
// Name-only order must override status priority.
$expect(PluginProvconnectDeviceview::rows([array_replace($rows[0], ['hostname' => 'Aardvark']), $rows[1]], '', $all, 'name')[0]['status'] === 'Linked');
foreach (['Ready', 'Ambiguous', 'Conflict', 'Unmatched'] as $status) {
    $expect(PluginProvconnectDeviceview::actions(['status' => $status, 'linked_computer_id' => 0, 'matching_excluded' => false]) === ['exclude']);
}
$expect(PluginProvconnectDeviceview::actions(['status' => 'Excluded', 'linked_computer_id' => 0, 'matching_excluded' => true]) === ['allow_matching']);
$expect(PluginProvconnectDeviceview::actions(['status' => 'Linked', 'linked_computer_id' => 42, 'matching_excluded' => false]) === ['unlink_and_exclude']);
$expect(PluginProvconnectDeviceview::actions(['status' => 'Linked', 'linked_computer_id' => 42, 'matching_excluded' => true]) === ['unlink_and_exclude', 'allow_matching']);
$expect(PluginProvconnectDeviceview::actions(['status' => 'Conflict', 'linked_computer_id' => 42, 'matching_excluded' => false]) === []);
echo $checks . " device search and ordering checks passed.\n";
