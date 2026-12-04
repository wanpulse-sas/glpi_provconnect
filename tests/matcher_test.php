<?php

require_once __DIR__ . '/bootstrap.php';

require __DIR__ . '/../provconnect/inc/matcher.class.php';
$checks = 0;
function expectStatus($actual, $expected, $description)
{
    global $checks;
    if ($actual !== $expected) {
        throw new RuntimeException($description . ': expected ' . $expected . ', got ' . $actual);
    }
    $checks++;
}
function matchRows($devices, $computers, $links = [])
{
    return PluginProvconnectMatcher::plan($devices, $computers, $links, 'manager-a');
}
$device = ['guid' => '11111111-1111-1111-1111-111111111111', 'hostname' => 'PC01', 'ip' => '10.0.0.1'];
$computer = ['id' => 1, 'name' => 'pc01', 'provconnect' => '', 'entities_id' => 0];
expectStatus(matchRows([$device], [$computer])[0]['status'], 'Ready', 'Case-insensitive exact hostname');
expectStatus(matchRows([$device], [])[0]['status'], 'Unmatched', 'No matching computer');
expectStatus(matchRows([$device], [array_replace($computer, ['name' => 'pc01.example.test'])])[0]['status'], 'Unmatched', 'Do not strip DNS domains');
expectStatus(matchRows([array_replace($device, ['hostname' => ''])], [$computer])[0]['status'], 'Unmatched', 'Do not match blank names');
expectStatus(matchRows([$device], [$computer, array_replace($computer, ['id' => 2])])[0]['status'], 'Ambiguous', 'Duplicate GLPI hostname');
$other = array_replace($device, ['guid' => '22222222-2222-2222-2222-222222222222']);
foreach (matchRows([$device, $other], [$computer]) as $row) {
    expectStatus($row['status'], 'Ambiguous', 'Duplicate remote hostname blocks both assignments');
}
$filtered = PluginProvconnectMatcher::plan([$device, $other], [$computer], [], 'manager-a', ['hostname'], [$device['guid'] => true]);
expectStatus($filtered[0]['status'], 'Excluded', 'An excluded agent stays unlinked');
expectStatus($filtered[1]['status'], 'Ready', 'An excluded record does not prevent a replacement agent from matching');
expectStatus(matchRows([$device], [array_replace($computer, ['provconnect' => $other['guid']])])[0]['status'], 'Conflict', 'Do not overwrite another agent');
$link = ['source_hash' => 'manager-a', 'agent_identifier' => $device['guid'], 'computers_id' => 1];
$excludedLink = PluginProvconnectMatcher::plan([$device], [$computer], [$link], 'manager-a', ['hostname'], [$device['guid'] => true])[0];
expectStatus($excludedLink['status'], 'Linked', 'An explicit association stays linked when excluded from matching');
expectStatus($excludedLink['linked_computer_id'], 1, 'The edit form receives the actual associated computer ID');
expectStatus($excludedLink['matching_excluded'], true, 'An explicit link retains its matching preference');
expectStatus(matchRows([$device], [array_replace($computer, ['name' => 'renamed'])], [$link])[0]['status'], 'Linked', 'Preserve existing association after rename');
expectStatus(matchRows([$device], [], [$link])[0]['status'], 'Conflict', 'Do not rematch an unavailable or out-of-entity computer');
expectStatus(matchRows([$device], [$computer], [array_replace($link, ['source_hash' => 'manager-b'])])[0]['status'], 'Conflict', 'Prevent cross-server computer reuse');
expectStatus(matchRows([$other], [$computer], [$link])[0]['status'], 'Conflict', 'Prevent replacing a stored agent');
$legacy = array_replace($computer, ['name' => 'renamed', 'provconnect' => $device['guid']]);
expectStatus(matchRows([$device], [$legacy])[0]['method'], 'guid', 'Prefer legacy GUID over hostname');
expectStatus(matchRows([$device], [$legacy, array_replace($legacy, ['id' => 2])])[0]['status'], 'Conflict', 'Duplicate legacy GUID');
expectStatus(matchRows([$device], [$computer], [$link])[0]['status'], 'Linked', 'Repeated sync keeps the same association');
$richDevice = array_replace($device, ['mac' => 'AA-BB-CC-DD-EE-01', 'serial' => ' Bios-123 ']);
$richComputer = array_replace($computer, ['mac' => ['aa:bb:cc:dd:ee:01', 'aa:bb:cc:dd:ee:02'], 'serial' => 'BIOS-123']);
$all = ['hostname', 'mac', 'serial'];
$richPlan = static function ($devices, $computers) use ($all) {
    return PluginProvconnectMatcher::plan($devices, $computers, [], 'manager-a', $all);
};
expectStatus($richPlan([$richDevice], [$richComputer])[0]['status'], 'Ready', 'All three criteria agree with normalized MAC and serial');
foreach (['hostname' => 'different', 'mac' => 'AA:BB:CC:DD:EE:99', 'serial' => 'different'] as $field => $value) {
    expectStatus($richPlan([array_replace($richDevice, [$field => $value])], [$richComputer])[0]['status'], 'Unmatched', 'Every selected criterion is required');
}
expectStatus($richPlan([array_replace($richDevice, ['serial' => ''])], [$richComputer])[0]['status'], 'Unmatched', 'Missing required serial blocks automatic linking');
expectStatus($richPlan([$richDevice], [array_replace($richComputer, ['mac' => []])])[0]['status'], 'Unmatched', 'Missing GLPI MAC is not a wildcard');
expectStatus($richPlan([$richDevice], [$richComputer, array_replace($richComputer, ['id' => 2])])[0]['status'], 'Ambiguous', 'Duplicate combined identity remains ambiguous');
$otherDevice = array_replace($richDevice, ['guid' => $other['guid'], 'mac' => 'AA:BB:CC:DD:EE:03', 'serial' => 'BIOS-456']);
$otherComputer = array_replace($richComputer, ['id' => 2, 'mac' => ['AA:BB:CC:DD:EE:03'], 'serial' => 'BIOS-456']);
foreach ($richPlan([$richDevice, $otherDevice], [$richComputer, $otherComputer]) as $row) {
    expectStatus($row['status'], 'Ready', 'Combined criteria disambiguate identical machine names');
}
expectStatus($richPlan([$richDevice, array_replace($richDevice, ['guid' => $other['guid']])], [$richComputer])[0]['status'], 'Ambiguous', 'Duplicate remote combined identity blocks linking');
foreach (['Unknown', 'To be filled by O.E.M.', '0000000'] as $placeholder) {
    expectStatus($richPlan([array_replace($richDevice, ['serial' => $placeholder])], [array_replace($richComputer, ['serial' => $placeholder])])[0]['status'], 'Unmatched', 'Placeholder serial must not identify a computer');
}
expectStatus(implode(',', PluginProvconnectIdentification::values(['mac' => 'aabb.ccdd.ee01'], 'mac')), 'aabbccddee01', 'Normalize Cisco-style MAC');
expectStatus((string) count(PluginProvconnectIdentification::values(['mac' => [null, '', '00:00:00:00:00:00', 'ff:ff:ff:ff:ff:ff']], 'mac')), '0', 'Ignore null and placeholder MAC addresses');
foreach ([[], ['invalid'], ['hostname', ['mac']]] as $criteria) {
    $rejected = false;
    try {
        PluginProvconnectIdentification::criteria($criteria);
    } catch (InvalidArgumentException $exception) {
        $rejected = true;
    }
    expectStatus($rejected ? 'rejected' : 'accepted', 'rejected', 'Reject empty or invalid identification policies');
}
expectStatus(PluginProvconnectMatcher::plan([$richDevice], [$richComputer], [array_replace($link, ['match_method' => 'manual'])], 'manager-a', $all)[0]['reason'], 'Manual association.', 'Retain and identify manual associations');
echo $checks . " matching regression checks passed.\n";
