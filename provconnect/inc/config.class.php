<?php

final class PluginProvconnectConfig
{
    public const CONTEXT = 'plugin:provconnect';

    public static function load(): array
    {
        return array_merge([
            'server_url' => '',
            'username' => '',
            'api_key' => '',
        ], Config::getConfigurationValues(self::CONTEXT, ['server_url', 'username', 'api_key']));
    }

    public static function fromInput(array $input, array $stored): array
    {
        $settings = [];
        foreach (['server_url', 'username', 'api_key'] as $field) {
            if (isset($input[$field]) && !is_string($input[$field])) {
                throw new InvalidArgumentException(__('Invalid connection settings.', 'provconnect'));
            }
            $settings[$field] = trim($input[$field] ?? '');
        }
        if ($settings['api_key'] === '') {
            if (rtrim($settings['server_url'], '/') !== $stored['server_url']
                || $settings['username'] !== $stored['username']) {
                throw new InvalidArgumentException(__('Enter the API key again when changing the server URL or username.', 'provconnect'));
            }
            $settings['api_key'] = $stored['api_key'] === '' ? '' : (new GLPIKey())->decrypt($stored['api_key']);
        }
        return PluginProvconnectConnection::validate($settings);
    }

    public static function save(array $settings): void
    {
        $settings = PluginProvconnectConnection::validate($settings);
        // Config encrypts api_key using the secured_configs hook, also supporting key rotation.
        Config::setConfigurationValues(self::CONTEXT, $settings);
    }

    public static function credentials(): array
    {
        $stored = self::load();
        return self::fromInput([
            'server_url' => $stored['server_url'], 'username' => $stored['username'],
        ], $stored);
    }

    public static function disconnect(): void
    {
        Config::deleteConfigurationValues(self::CONTEXT, ['server_url', 'username', 'api_key',
            'webhook_enabled', 'webhook_secret', 'webhook_source', 'inventory_enabled']);
    }

    public static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
