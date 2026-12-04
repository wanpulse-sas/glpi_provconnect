<?php

/** Authenticate Manager notifications and acknowledge them after local processing. */
final class PluginProvconnectWebhook
{
    public const TABLE = 'glpi_plugin_provconnect_webhook';
    private const LOCK = 'pcwebhook-receive';
    private const REMOVAL_ERROR = "Remote webhook removal could not be confirmed (%s)\n";

    public static function path(): string
    {
        global $CFG_GLPI;
        if (method_exists(Plugin::class, 'getWebDir')) {
            return Plugin::getWebDir('provconnect') . '/front/webhook.php';
        }
        $directory = basename(dirname(Plugin::getPhpDir('provconnect')));
        return ($CFG_GLPI['root_doc'] ?? '') . '/' . $directory . '/provconnect/front/webhook.php';
    }

    public static function settings(): array
    {
        return Config::getConfigurationValues('plugin:provconnect', ['webhook_enabled', 'webhook_instance',
            'webhook_secret', 'webhook_source', 'webhook_url']);
    }

    public static function deliveryStatus(string $managerUrl): array
    {
        global $DB;
        $stored = self::settings();
        $status = ['state' => 'not_registered', 'last_received' => null];
        if (($stored['webhook_enabled'] ?? '0') !== '1') {
            return $status;
        }

        try {
            self::validateUrl($stored['webhook_url'] ?? '');
        } catch (InvalidArgumentException $exception) {
            $status['state'] = 'invalid_url';
            return $status;
        }

        if ($managerUrl === '' || empty($stored['webhook_secret']) || empty($stored['webhook_instance'])
            || ($stored['webhook_source'] ?? '') !== hash('sha256', $managerUrl)) {
            return $status;
        }
        $signal = $DB->tableExists(self::TABLE) ? self::findSignal() : null;
        if ($signal !== null) {
            $status['state'] = 'registered';
            if (!empty($signal['last_cursor'])) {
                $status['last_received'] = $signal['last_received'];
            }
        }
        return $status;
    }

    public static function connect(string $url, array $credentials): bool
    {
        global $DB;
        self::validateUrl($url);
        $credentials = PluginProvconnectConnection::validate($credentials);
        self::lock();
        try {
            $stored = PluginProvconnectConfig::load();
            $previous = self::settings();
            $source = hash('sha256', $credentials['server_url']);
            $reuse = ($previous['webhook_enabled'] ?? '0') === '1' && !empty($previous['webhook_instance'])
                && !empty($previous['webhook_secret']) && ($previous['webhook_source'] ?? '') === $source
                && ($previous['webhook_url'] ?? '') === $url
                && $stored['server_url'] === $credentials['server_url'] && $stored['username'] === $credentials['username'];
            $instance = $reuse ? $previous['webhook_instance'] : self::uuid();
            $secret = $reuse ? (new GLPIKey())->decrypt($previous['webhook_secret']) : bin2hex(random_bytes(32));

            try {
                // Stage a replacement under a new ID so the old Manager can still deliver if registration fails.
                PluginProvconnectConnection::configureWebhook($credentials, [
                    'InstanceId' => $instance, 'CallbackUrl' => $url, 'Secret' => $secret, 'Enabled' => true,
                ]);
                self::activate($credentials, $instance, $url, $secret);
            } catch (Throwable $exception) {
                if (!$reuse) {
                    // A timed-out registration may have reached the Manager.
                    self::removeRegistration($credentials, $instance);
                }
                throw $exception;
            }

            return $reuse || self::retire($stored, $previous);
        } finally {
            $DB->releaseLock(self::LOCK);
        }
    }

    private static function activate(array $credentials, string $instance, string $url, string $secret): void
    {
        global $DB;
        $receiver = ['webhook_instance' => $instance, 'webhook_source' => hash('sha256', $credentials['server_url']),
            'webhook_url' => $url, 'webhook_enabled' => '1'];
        $DB->beginTransaction();
        try {
            PluginProvconnectConfig::save($credentials);
            Config::setConfigurationValues('plugin:provconnect', $receiver + ['webhook_secret' => $secret]);
            $saved = self::settings();
            if (array_diff_assoc($receiver, $saved) !== [] || empty($saved['webhook_secret'])
                || !hash_equals($secret, (new GLPIKey())->decrypt($saved['webhook_secret']))
                || PluginProvconnectConfig::credentials() !== $credentials
                || !$DB->update(self::TABLE, ['last_cursor' => null], ['id' => 1])) {
                throw new RuntimeException('Unable to activate the webhook receiver.');
            }
            self::signal();
            PluginProvconnectInventory::initialize($credentials['server_url']);
            $DB->commit();
        } catch (Throwable $exception) {
            $DB->rollBack();
            throw $exception;
        }
    }

    public static function disconnect(): bool
    {
        global $DB;
        self::lock();
        try {
            $removed = self::retire(PluginProvconnectConfig::load(), self::settings());
            PluginProvconnectConfig::disconnect();
            return $removed;
        } finally {
            $DB->releaseLock(self::LOCK);
        }
    }

    private static function retire(array $stored, array $subscription): bool
    {
        if (($subscription['webhook_enabled'] ?? '0') !== '1' || empty($subscription['webhook_instance'])) {
            return true;
        }
        try {
            $credentials = PluginProvconnectConfig::fromInput([
                'server_url' => $stored['server_url'], 'username' => $stored['username'],
            ], $stored);
            return self::removeRegistration($credentials, $subscription['webhook_instance']);
        } catch (Throwable $exception) {
            Toolbox::logInFile('provconnect', sprintf(self::REMOVAL_ERROR, get_class($exception)));
            return false;
        }
    }

    private static function removeRegistration(array $credentials, string $instance): bool
    {
        try {
            PluginProvconnectConnection::configureWebhook($credentials, ['InstanceId' => $instance, 'Enabled' => false]);
            return true;
        } catch (Throwable $exception) {
            Toolbox::logInFile('provconnect', sprintf(self::REMOVAL_ERROR, get_class($exception)));
            return false;
        }
    }

    private static function lock(): void
    {
        global $DB;
        if (!$DB->getLock(self::LOCK)) {
            throw new PluginProvconnectException(__('A webhook operation is already running. Try again shortly.', 'provconnect'));
        }
    }

    public static function validateUrl(string $url): void
    {
        $parts = parse_url($url);
        if (!filter_var($url, FILTER_VALIDATE_URL) || !is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException(__('Enter an HTTPS webhook URL reachable from the Manager.', 'provconnect'));
        }
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
        $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    public static function receive(string $body, string $timestamp, string $signature, ?int $now = null): int
    {
        global $DB;
        $stored = self::settings();
        $now = $now ?? time();
        if (strlen($body) > 1024 || !ctype_digit($timestamp) || strlen($timestamp) > 12 || abs($now - (int) $timestamp) > 300
            || preg_match('/^[a-f0-9]{64}$/', $signature) !== 1 || empty($stored['webhook_secret'])) {
            return 401;
        }
        $secret = (new GLPIKey())->decrypt($stored['webhook_secret']);
        if (!hash_equals(hash_hmac('sha256', $timestamp . '.' . $body, $secret), $signature)) {
            return 401;
        }
        $payload = json_decode($body, true);
        if (!is_array($payload) || ($payload['InstanceId'] ?? '') !== ($stored['webhook_instance'] ?? '')
            || !is_string($payload['Cursor'] ?? null) || preg_match('/^[a-f0-9-]{36}:[0-9]{1,19}$/', $payload['Cursor']) !== 1) {
            return 400;
        }
        if (!$DB->getLock(self::LOCK)) {
            return 503;
        }
        try {
            $active = self::settings();
            if (empty($active['webhook_secret']) || ($active['webhook_instance'] ?? '') !== $payload['InstanceId']) {
                return 401;
            }
            $row = self::signal();
            if (!self::newer($payload['Cursor'], $row['last_cursor'] ?? '')) {
                return 202;
            }
            require_once __DIR__ . '/incremental.class.php';
            PluginProvconnectIncremental::dependencies();
            $credentials = PluginProvconnectConfig::credentials();
            if (!self::active(hash('sha256', $credentials['server_url']))) {
                return 503;
            }
            $result = PluginProvconnectIncremental::run(null, $credentials, true);
            if ($result['pending']) {
                return 503;
            }
            if (!$DB->update(self::TABLE, ['last_cursor' => $payload['Cursor'],
                'last_received' => date('Y-m-d H:i:s', $now), 'last_sync' => date('Y-m-d H:i:s')], ['id' => 1])) {
                return 503;
            }
        } finally {
            $DB->releaseLock(self::LOCK);
        }
        return 202;
    }

    private static function newer(string $cursor, string $previous): bool
    {
        if ($previous === '') {
            return true;
        }
        [$epoch, $sequence] = explode(':', $cursor, 2);
        [$oldEpoch, $oldSequence] = explode(':', $previous, 2);
        if ($epoch !== $oldEpoch) {
            return true;
        }
        $sequence = ltrim($sequence, '0') ?: '0';
        $oldSequence = ltrim($oldSequence, '0') ?: '0';
        return strlen($sequence) > strlen($oldSequence)
            || (strlen($sequence) === strlen($oldSequence) && strcmp($sequence, $oldSequence) > 0);
    }

    public static function signal(): array
    {
        $signal = self::findSignal();
        if ($signal === null) {
            throw new RuntimeException('Webhook receiver requires the plugin database upgrade.');
        }
        return $signal;
    }

    private static function findSignal(): ?array
    {
        global $DB;
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => 1]]) as $row) {
            return $row;
        }
        return null;
    }

    public static function active(string $source): bool
    {
        $stored = self::settings();
        return ($stored['webhook_enabled'] ?? '0') === '1' && ($stored['webhook_source'] ?? '') === $source;
    }

}
