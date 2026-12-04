<?php

use Glpi\Http\Firewall;
use Glpi\Http\SessionManager;

define('PROVCONNECT_VERSION', '1.0.0');

function plugin_provconnect_boot()
{
    if (method_exists(SessionManager::class, 'registerPluginStatelessPath')) {
        SessionManager::registerPluginStatelessPath('provconnect', '#^/front/webhook\.php$#');
    }
    if (method_exists(Firewall::class, 'addPluginStrategyForLegacyScripts')) {
        Firewall::addPluginStrategyForLegacyScripts('provconnect', '#^/front/webhook\.php$#', Firewall::STRATEGY_NO_CHECK);
    }
}

function plugin_init_provconnect()
{
    global $PLUGIN_HOOKS;

    require_once __DIR__ . '/inc/association.class.php';
    require_once __DIR__ . '/inc/monitoring.class.php';
    require_once __DIR__ . '/inc/incremental.class.php';

    $PLUGIN_HOOKS['csrf_compliant']['provconnect'] = true;
    $PLUGIN_HOOKS['secured_configs']['provconnect'] = ['api_key', 'webhook_secret'];
    $PLUGIN_HOOKS['post_item_form']['provconnect'] = [PluginProvconnectAssociation::class, 'showForComputer'];
    $PLUGIN_HOOKS['item_purge']['provconnect'] = ['Computer' => 'plugin_provconnect_purgeComputer'];
    if (Session::haveRight('config', UPDATE)) {
        $PLUGIN_HOOKS['config_page']['provconnect'] = 'front/config.php';
    }
}

function plugin_version_provconnect()
{
    return [
        'name' => 'proVconnect',
        'version' => PROVCONNECT_VERSION,
        'author' => 'Wanpulse SAS',
        'license' => 'MIT',
        'homepage' => 'https://github.com/wanpulse-sas/glpi_provconnect',
        'requirements' => [
            'glpi' => ['min' => '10.0.28', 'max' => '13.0.0', 'dev' => false],
            'php' => ['min' => '7.4', 'exts' => [
                'curl' => ['required' => true], 'mbstring' => ['required' => true],
            ]],
        ],
    ];
}

function plugin_provconnect_check_prerequisites()
{
    if (!class_exists('GLPIKey')) {
        Plugin::messageMissingRequirement('provconnect', __('GLPI encryption key support', 'provconnect'));
        return false;
    }
    return true;
}

function plugin_provconnect_check_config($verbose = false)
{
    // Keep the plugin usable before a connection has been configured.
    return true;
}

function plugin_provconnect_options()
{
    return [Plugin::OPTION_AUTOINSTALL_DISABLED => false];
}
