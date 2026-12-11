<?php

require_once __DIR__ . '/bootstrap.php';

// Isolated regression tests. These doubles do not replace testing inside GLPI.
final class Config
{
    public static $values = [];

    public static function getConfigurationValues($context)
    {
        return self::$values[$context] ?? [];
    }

    public static function setConfigurationValues($context, $values)
    {
        if (isset($values['api_key'])) {
            $values['api_key'] = (new GLPIKey())->encrypt($values['api_key']);
        }
        self::$values[$context] = $values;
    }

    public static function deleteConfigurationValues($context, $names)
    {
        foreach ($names as $name) {
            unset(self::$values[$context][$name]);
        }
    }
}

final class GLPIKey
{
    public function encrypt($value)
    {
        return 'test-only:' . base64_encode($value);
    }

    public function decrypt($value)
    {
        return base64_decode(substr($value, strlen('test-only:')));
    }
}

final class DisplayPreference
{
    public static $rows = [];
    public function add($input)
    {
        self::$rows[] = $input;
        return count(self::$rows);
    }
}

final class CronTask
{
    public const MODE_EXTERNAL = 2;
    public const STATE_WAITING = 1;
    public static $registered = [];
    public static function register($type, $name, $frequency, $options)
    {
        self::$registered[$type . ':' . $name] = ['type' => $type, 'frequency' => $frequency];
        return true;
    }
    public function deleteByCriteria($criteria)
    {
        foreach (self::$registered as $key => $row) {
            if (in_array($row['type'], (array) $criteria['itemtype'], true)) {
                unset(self::$registered[$key]);
            }
        }
        return true;
    }
}

require __DIR__ . '/../provconnect/inc/connection.class.php';
require __DIR__ . '/../provconnect/inc/config.class.php';
require __DIR__ . '/../provconnect/hook.php';

final class Migration
{
    private $add = false;
    public function __construct($version) {}
    public function addField($table, $field, $type, $options)
    {
        $this->add = true;
    }
    public function dropField($table, $field)
    {
        $this->add = false;
    }
    public function executeMigration()
    {
        global $DB;
        $DB->queries[] = $this->add ? 'add' : 'drop';
        $DB->exists = $this->add;
    }
}

$checks = 0;
function check($condition, $description)
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException($description);
    }
    $checks++;
}

function rejects(array $settings, $description)
{
    try {
        PluginProvconnectConnection::validate($settings);
    } catch (InvalidArgumentException $exception) {
        check(true, $description);
        return;
    }
    check(false, $description);
}

$settings = ['server_url' => 'https://manager.example.test/root/', 'username' => 'integration', 'api_key' => 'test-key'];
check(PluginProvconnectConnection::validate($settings)['server_url'] === 'https://manager.example.test/root', 'Preserve application base path');
foreach (['http://manager.example.test', 'file:///etc/passwd', 'https://user:pass@manager.example.test', 'https://manager.example.test/?key=secret', 'https://manager.example.test/#fragment', "https://manager.example.test/\r\n"] as $url) {
    // Whitespace around the URL is intentionally trimmed, so embed controls in the path.
    if (strpos($url, "\r") !== false) {
        $url = "https://manager.example.test/a\r\nb";
    }
    rejects(array_replace($settings, ['server_url' => $url]), 'Reject unsafe or unintended URL');
}
rejects(array_replace($settings, ['username' => 'user:name']), 'Reject ambiguous Basic username');
rejects(array_replace($settings, ['api_key' => '']), 'Reject missing credential');
rejects(array_replace($settings, ['api_key' => "key\r\nextra"]), 'Reject credential control characters');
rejects(array_replace($settings, ['server_url' => 'http://host.docker.internal:8081', 'allow_http' => true]), 'Reject HTTP even if a legacy setting requests it');

$statusResult = new ReflectionMethod(PluginProvconnectConnection::class, 'statusResult');
$webhookDenied = $statusResult->invoke(null, 403, true);
check(
    !$webhookDenied['ok'] && str_contains($webhookDenied['message'], 'ProVConnect Manager superadmin'),
    'Explain the superadmin requirement when webhook access is denied',
);
$apiDenied = $statusResult->invoke(null, 403);
check(
    !$apiDenied['ok'] && !str_contains($apiDenied['message'], 'superadmin'),
    'Retain the general permissions message for other API routes',
);

PluginProvconnectConfig::save($settings);
$stored = PluginProvconnectConfig::load();
check($stored['api_key'] !== $settings['api_key'], 'Store encrypted credential');
$input = ['server_url' => $stored['server_url'], 'username' => $stored['username'], 'api_key' => ''];
check(PluginProvconnectConfig::fromInput($input, $stored)['api_key'] === $settings['api_key'], 'Preserve saved key on blank input');
$replacement = PluginProvconnectConfig::fromInput(array_replace($input, ['api_key' => 'replacement']), $stored);
check($replacement['api_key'] === 'replacement', 'Allow credential rotation');
foreach ([['server_url' => 'https://other.example.test'], ['username' => 'other'], ['api_key' => ['invalid']]] as $change) {
    $rejected = false;
    try {
        PluginProvconnectConfig::fromInput(array_replace($input, $change), $stored);
    } catch (InvalidArgumentException $exception) {
        $rejected = true;
    }
    check($rejected, 'Reject secret reuse for another target or malformed input');
}
check(PluginProvconnectConfig::escape('"<script>') === '&quot;&lt;script&gt;', 'Escape HTML attribute values');
PluginProvconnectConfig::disconnect();
check(PluginProvconnectConfig::load()['api_key'] === '', 'Disconnect removes stored credential');

$DB = new class {
    public $exists = true;
    public $queries = [];
    public $hasTable = true;
    public function fieldExists($table, $field)
    {
        return $this->exists;
    }
    public function tableExists($table)
    {
        return $this->hasTable;
    }
    public function doQuery($query)
    {
        $this->hasTable = true;
        return true;
    }
    public function request($query)
    {
        if ($query['FROM'] !== 'glpi_displaypreferences') {
            return new ArrayIterator([]);
        }
        return new ArrayIterator(array_filter(DisplayPreference::$rows, static function ($row) use ($query) {
            return array_intersect_assoc($row, $query['WHERE']) === $query['WHERE'];
        }));
    }
};
CronTask::$registered = [
    'incremental' => ['type' => PluginProvconnectIncremental::class],
    'matching' => ['type' => 'PluginProvconnectMatching'],
    'unrelated' => ['type' => 'AnotherPlugin'],
];
plugin_provconnect_install();
check(count($DB->queries) === 0, 'Upgrade does not change core schema');
$DB->exists = false;
plugin_provconnect_install();
plugin_provconnect_install();
check(count($DB->queries) === 1, 'Repeated installation migrates plugin-owned schema once');
check(count(DisplayPreference::$rows) === 1, 'Repeated installation does not duplicate the default association column');
check(array_keys(CronTask::$registered) === ['unrelated'], 'Remove old ProvConnect automatic actions only');

echo $checks . " regression checks passed.\n";
