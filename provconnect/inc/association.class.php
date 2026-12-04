<?php

use Glpi\Application\View\TemplateRenderer;

final class PluginProvconnectAssociation
{
    public const SEARCH_OPTION_ID = 99401;
    public const TABLE = 'glpi_plugin_provconnect_links';

    public static function settings(): array
    {
        static $settings = null;
        // Viewing an association never loads or decrypts the API credential.
        // Share the non-secret Manager URL across all search cells in this request.
        if ($settings === null) {
            $settings = array_merge(['server_url' => ''], Config::getConfigurationValues(
                'plugin:provconnect',
                ['server_url'],
            ));
        }
        return $settings;
    }

    public static function deviceUrl(string $server, string $guid, string $source): ?string
    {
        $server = rtrim(trim($server), '/');
        $parts = parse_url($server);
        if (!filter_var($server, FILTER_VALIDATE_URL) || !is_array($parts)
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $server)) {
            return null;
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        if ($scheme !== 'https'
            || !hash_equals(hash('sha256', $server), $source)
            || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $guid)) {
            return null;
        }
        return $server . '/Device/' . strtolower($guid) . '#/Monitor/SystemInformations';
    }

    public static function render(?array $link, array $settings, bool $html = true): string
    {
        if ($link === null || empty($link['agent_identifier'])) {
            return __('Not linked', 'provconnect');
        }
        $url = self::deviceUrl($settings['server_url'], $link['agent_identifier'], $link['source_hash']);
        if ($url === null) {
            return __('Association unavailable for the configured manager', 'provconnect');
        }
        if (!$html) {
            return $link['agent_identifier'];
        }
        return TemplateRenderer::getInstance()->render('@provconnect/association_link.html.twig', ['url' => $url]);
    }

    public static function showForComputer(array $parameters): void
    {
        global $DB;
        $computer = $parameters['item'] ?? null;
        if (!$computer instanceof Computer || $computer->getID() <= 0 || !$computer->can($computer->getID(), READ)) {
            return;
        }
        $link = null;
        if ($DB->tableExists(self::TABLE)) {
            foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['computers_id' => (int) $computer->getID()]]) as $row) {
                $link = $row;
                break;
            }
        }
        $legacy = false;
        if ($DB->tableExists('glpi_plugin_provconnect_legacyidentifiers')) {
            $legacy = count($DB->request(['FROM' => 'glpi_plugin_provconnect_legacyidentifiers',
                'WHERE' => ['computers_id' => (int) $computer->getID()]])) !== 0;
        }
        TemplateRenderer::getInstance()->display('@provconnect/association.html.twig', [
            'link' => $link, 'message' => self::render($link, self::settings(), false),
            'url' => $link === null ? null : self::deviceUrl(self::settings()['server_url'], $link['agent_identifier'], $link['source_hash']),
            'has_legacy' => $legacy,
        ]);
    }
}
