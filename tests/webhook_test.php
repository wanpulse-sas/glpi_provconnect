<?php

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../provconnect/inc/webhook.class.php';

final class Config
{
    public static array $values = [];

    public static function getConfigurationValues(string $context, array $keys): array
    {
        return array_intersect_key(self::$values, array_flip($keys));
    }
}

final class GLPIKey
{
    public function decrypt(string $secret): string
    {
        return $secret;
    }
}

$instance = '5453c70f-282f-427c-b095-7ca55737b964';
$cursor = '8d74af2a-0465-4c6e-8253-ed0e65779346:42';
$secret = str_repeat('a', 64);
$time = 1796209200;
Config::$values = ['webhook_secret' => $secret, 'webhook_instance' => $instance];
$DB = new class ($cursor) {
    public bool $busy = false;
    private string $cursor;

    public function __construct(string $cursor)
    {
        $this->cursor = $cursor;
    }

    public function getLock(string $name): bool
    {
        return !$this->busy;
    }

    public function releaseLock(string $name): void {}

    public function request(array $query): array
    {
        return [['last_cursor' => $this->cursor]];
    }
};
$body = json_encode(['InstanceId' => $instance, 'Cursor' => $cursor], JSON_THROW_ON_ERROR);
$signature = hash_hmac('sha256', $time . '.' . $body, $secret);
foreach ([
    [$body, (string) $time, $signature, $time + 301, 401],
    [$body, (string) $time, str_repeat('0', 64), $time, 401],
    [$body . ' ', (string) $time, $signature, $time, 401],
    [$body, (string) $time, $signature, $time, 202],
] as [$value, $timestamp, $mac, $now, $status]) {
    if (PluginProvconnectWebhook::receive($value, $timestamp, $mac, $now) !== $status) {
        throw new RuntimeException('Unexpected webhook response.');
    }
}
$DB->busy = true;
if (PluginProvconnectWebhook::receive($body, (string) $time, $signature, $time) !== 503) {
    throw new RuntimeException('Concurrent delivery must be retryable.');
}

foreach (['http://glpi.example.test/callback', 'https://user:secret@glpi.example.test/callback', 'https://glpi.example.test/callback?token=example'] as $url) {
    try {
        PluginProvconnectWebhook::validateUrl($url);
        throw new RuntimeException('Unsafe webhook accepted.');
    } catch (InvalidArgumentException $expected) {
        // Expected.
    }
}
PluginProvconnectWebhook::validateUrl('https://glpi.example.test/plugins/provconnect/front/webhook.php');
echo "HTTPS, webhook authentication, replay and retry checks passed.\n";
