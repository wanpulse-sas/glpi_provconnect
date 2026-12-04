<?php

if (!defined('GLPI_ROOT')) {
    require __DIR__ . '/../../../inc/includes.php';
}
Session::checkRight('config', UPDATE);
Plugin::load('provconnect');

// Use GLPI's real encrypted configuration and transactions with a simulated Manager transport.
final class PluginProvconnectConnection
{
    public static array $calls = [];
    public static bool $failRegistration = false;
    public static ?string $failRemoval = null;

    public static function validate(array $settings): array
    {
        return $settings;
    }

    public static function configureWebhook(array $settings, array $payload): void
    {
        $local = PluginProvconnectConfig::load();
        self::$calls[] = [$payload['Enabled'], $payload['InstanceId'], $settings['server_url'], $local['server_url']];
        if ($payload['Enabled'] && self::$failRegistration) {
            throw new RuntimeException('Manager refused the replacement.');
        }
        if (!$payload['Enabled'] && $payload['InstanceId'] === self::$failRemoval) {
            throw new RuntimeException('Manager refused removal.');
        }
    }
}

$directory = Plugin::getPhpDir('provconnect');
require_once $directory . '/inc/config.class.php';
require_once $directory . '/inc/inventory.class.php';
require_once $directory . '/inc/webhook.class.php';

global $DB;
$expect = static function (bool $result, string $message): void {
    if (!$result) {
        throw new RuntimeException($message);
    }
};

$old = ['server_url' => 'https://previous.example.test', 'username' => 'integration', 'api_key' => 'old-key'];
$new = ['server_url' => 'https://replacement.example.test', 'username' => 'integration', 'api_key' => 'new-key'];
$callback = 'https://glpi.example.test/plugins/provconnect/front/webhook.php';
$cursor = '8d74af2a-0465-4c6e-8253-ed0e65779346:42';
$receiver = PluginProvconnectWebhook::signal();
$context = PluginProvconnectConfig::CONTEXT;

try {
    $expect(PluginProvconnectWebhook::connect($callback, $old), 'Initial connection failed.');
    $first = PluginProvconnectWebhook::settings();
    $instance = $first['webhook_instance'];
    $expect(PluginProvconnectWebhook::deliveryStatus($old['server_url']) === ['state' => 'registered', 'last_received' => null], 'First registration must show pending delivery.');
    Config::setConfigurationValues($context, ['webhook_url' => 'http://glpi.example.test/callback']);
    $expect(PluginProvconnectWebhook::deliveryStatus($old['server_url'])['state'] === 'invalid_url', 'An old HTTP callback must request HTTPS.');
    Config::setConfigurationValues($context, ['webhook_url' => $callback]);
    PluginProvconnectConnection::$calls = [];
    $expect($DB->update(PluginProvconnectWebhook::TABLE, ['last_cursor' => $cursor, 'last_received' => date('Y-m-d H:i:s')], ['id' => 1]), 'Could not seed the checkpoint.');
    $expect(PluginProvconnectWebhook::deliveryStatus($old['server_url'])['last_received'] !== null, 'The saved delivery time must appear for the active subscription.');

    PluginProvconnectConnection::$failRegistration = true;
    try {
        PluginProvconnectWebhook::connect($callback, $new);
        $expect(false, 'Failed Manager registration was accepted.');
    } catch (RuntimeException $exception) {
        $expect($exception->getMessage() === 'Manager refused the replacement.', 'Unexpected registration error.');
    }
    [$register, $cancel] = PluginProvconnectConnection::$calls;
    $expect($register[0] && !$cancel[0] && $register[1] !== $instance && $cancel[1] === $register[1], 'Only the attempted replacement can be removed.');
    $expect(PluginProvconnectConfig::credentials() === $old && PluginProvconnectWebhook::settings() === $first, 'A remote failure changed the working connection.');
    $expect(PluginProvconnectWebhook::signal()['last_cursor'] === $cursor, 'A remote failure changed the checkpoint.');

    PluginProvconnectConnection::$failRegistration = false;
    PluginProvconnectConnection::$calls = [];
    $activeReceiver = PluginProvconnectWebhook::signal();
    $expect($DB->delete(PluginProvconnectWebhook::TABLE, ['id' => 1]), 'Could not simulate missing local storage.');
    try {
        PluginProvconnectWebhook::connect($callback, $new);
        $expect(false, 'Missing receiver storage was accepted.');
    } catch (RuntimeException $exception) {
        $expect(strpos($exception->getMessage(), 'Webhook receiver requires') === 0, 'Unexpected receiver activation error.');
    } finally {
        $expect($DB->insert(PluginProvconnectWebhook::TABLE, $activeReceiver), 'Could not restore the test receiver.');
    }
    $expect(PluginProvconnectConfig::credentials() === $old && PluginProvconnectWebhook::settings() === $first, 'Local activation failure was not rolled back.');
    [$register, $cancel] = PluginProvconnectConnection::$calls;
    $expect($register[0] && !$cancel[0] && $cancel[1] === $register[1], 'The Manager replacement was not cleaned up after rollback.');

    PluginProvconnectConnection::$calls = [];
    $expect(PluginProvconnectWebhook::connect($callback, $old), 'Resaving the existing endpoint failed.');
    $expect(PluginProvconnectConnection::$calls === [[true, $instance, $old['server_url'], $old['server_url']]], 'Resaving should reuse the subscription.');

    PluginProvconnectConnection::$calls = [];
    PluginProvconnectConnection::$failRemoval = $instance;
    $expect(!PluginProvconnectWebhook::connect($callback, $new), 'Previous subscription removal failure was not reported.');
    [$register, $remove] = PluginProvconnectConnection::$calls;
    $expect($register[0] && $register[1] !== $instance && $register[3] === $old['server_url'], 'Replacement was not registered before switching.');
    $expect(!$remove[0] && $remove[1] === $instance && $remove[2] === $old['server_url'] && $remove[3] === $new['server_url'], 'Previous subscription was removed before activation.');
    $expect(PluginProvconnectConfig::credentials() === $new, 'The replacement must remain active after a cleanup failure.');
    $expect(PluginProvconnectWebhook::signal()['last_cursor'] === null, 'The replacement inherited the previous webhook checkpoint.');
    $expect(PluginProvconnectWebhook::deliveryStatus($new['server_url'])['last_received'] === null, 'An old delivery must never be shown for a new registration.');
} finally {
    PluginProvconnectConnection::$failRemoval = null;
    PluginProvconnectConnection::$failRegistration = false;
    PluginProvconnectWebhook::disconnect();
    Config::deleteConfigurationValues($context, ['webhook_instance', 'webhook_url', 'inventory_create', 'inventory_entity', 'inventory_source', 'inventory_revision']);
    $DB->update(PluginProvconnectWebhook::TABLE, ['last_cursor' => $receiver['last_cursor'], 'last_received' => $receiver['last_received']], ['id' => 1]);
}

echo 'Webhook replacement checks passed: registration failure, transactional rollback, resave and cleanup failure.';
