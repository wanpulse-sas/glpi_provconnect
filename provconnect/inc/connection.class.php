<?php

/** Only controlled, credential-free messages from this exception reach the UI. */
class PluginProvconnectException extends RuntimeException {}

/** Server-side ProvConnect API client. Credentials never enter URLs or diagnostics. */
final class PluginProvconnectConnection
{
    private const WEBHOOK_ROUTE = '/api/v1/glpi/webhook';

    public static function configureWebhook(array $settings, array $payload): void
    {
        self::integrationRequest($settings, self::WEBHOOK_ROUTE, $payload);
    }

    public static function updateMonitoringRule(array $settings, array $actions): void
    {
        $response = self::request($settings, '/api/v1/glpi/monitoring-rule', false, 10, $actions);
        if ($response['error'] !== 0) {
            throw new PluginProvconnectException(self::transportError($response['error']));
        }
        if ($response['status'] === 409) {
            throw new PluginProvconnectException(__('The rule changed in ProvConnect. Reload the page and review the current actions.', 'provconnect'));
        }
        if (in_array($response['status'], [404, 405], true)) {
            throw new PluginProvconnectException(__('Update ProvConnect Manager to edit shared monitoring actions.', 'provconnect'));
        }
        if (!in_array($response['status'], [200, 201, 204], true)) {
            throw new PluginProvconnectException(self::statusResult($response['status'])['message']);
        }
    }

    private static function integrationRequest(array $settings, string $path, ?array $payload = null): array
    {
        $response = self::request($settings, $path, false, 10, $payload);
        $accepted = $payload === null ? [200, 204] : [200, 201, 204];
        if ($response['error'] !== 0) {
            throw new PluginProvconnectException(self::transportError($response['error']));
        }
        if (!in_array($response['status'], $accepted, true)) {
            $result = self::statusResult($response['status'], isWebhookRequest: $path === self::WEBHOOK_ROUTE);
            throw new PluginProvconnectException($result['message']);
        }
        return $response['body'] === '' ? [] : json_decode($response['body'], true, 24, JSON_THROW_ON_ERROR);
    }

    public static function inventory(array $settings, string $guid): ?array
    {
        if (!self::validGuid($guid)) {
            throw new InvalidArgumentException('Invalid inventory device identifier.');
        }
        $response = self::request($settings, '/api/v1/glpi/inventory/' . $guid, false, 10);
        if ($response['error'] === 0 && $response['status'] === 404) {
            return null;
        }
        if ($response['error'] !== 0 || $response['status'] !== 200) {
            throw new PluginProvconnectException(__('Unable to retrieve the device inventory.', 'provconnect'));
        }
        $device = json_decode($response['body'], true, 24, JSON_THROW_ON_ERROR);
        self::validateInventory($device);
        if (strcasecmp($guid, $device['AgentIdentifier']) !== 0) {
            throw new PluginProvconnectException('Inventory identifier mismatch.');
        }
        return $device;
    }

    public static function inventoryPage(array $settings, int $after): array
    {
        $page = self::integrationRequest($settings, '/api/v1/glpi/inventory?after=' . $after);
        if (!is_array($page['Items'] ?? null) || count($page['Items']) > 100 || !is_bool($page['HasMore'] ?? null)
            || !is_int($page['After'] ?? null) || $page['After'] < $after || ($page['HasMore'] && $page['After'] <= $after)) {
            throw new PluginProvconnectException('Invalid inventory pagination.');
        }
        $previous = $after;
        foreach ($page['Items'] as $device) {
            if (!is_array($device) || !self::validGuid($device['AgentIdentifier'] ?? null)
                || !is_int($device['Id'] ?? null) || $device['Id'] <= $previous || $device['Id'] > $page['After']) {
                throw new PluginProvconnectException('Invalid inventory page order.');
            }
            $previous = $device['Id'];
        }
        return $page;
    }

    public static function validateInventory($device): void
    {
        if (!is_array($device) || !self::validGuid($device['AgentIdentifier'] ?? null) || !is_string($device['Hostname'] ?? null)
            || strlen($device['Hostname']) > 255) {
            throw new PluginProvconnectException('Invalid device inventory.');
        }
        foreach (['Serial', 'Manufacturer', 'Model', 'MacAddress', 'IpAddress', 'OperatingSystem', 'OsVersion', 'OsArchitecture'] as $field) {
            if (!is_string($device[$field] ?? null) || strlen($device[$field]) > 255) {
                throw new PluginProvconnectException('Invalid inventory field.');
            }
        }
        foreach (['Processors', 'Memories', 'Disks'] as $kind) {
            if (!isset($device[$kind])) {
                continue;
            }
            if (!is_array($device[$kind]) || count($device[$kind]) > 128) {
                throw new PluginProvconnectException('Invalid inventory components.');
            }
            foreach ($device[$kind] as $component) {
                if (!is_array($component) || !is_string($component['Name'] ?? null) || strlen($component['Name']) > 255) {
                    throw new PluginProvconnectException('Invalid inventory component name.');
                }
                $numbers = $kind === 'Processors' ? ['Frequency', 'Cores'] : ['SizeBytes'];
                foreach ($numbers as $field) {
                    if (!is_int($component[$field] ?? null) || $component[$field] < 0) {
                        throw new PluginProvconnectException('Invalid inventory component size.');
                    }
                }
                if ($kind !== 'Processors' && (!is_string($component['Serial'] ?? null) || strlen($component['Serial']) > 255)) {
                    throw new PluginProvconnectException('Invalid inventory component serial.');
                }
            }
        }
    }
    public static function validate(array $settings): array
    {
        $url = rtrim(trim($settings['server_url']), '/');
        $parts = parse_url($url);
        if (!filter_var($url, FILTER_VALIDATE_URL) || !is_array($parts)
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $url)) {
            throw new InvalidArgumentException(__('Enter a server base URL without credentials, query parameters or a fragment.', 'provconnect'));
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        if ($scheme !== 'https') {
            throw new InvalidArgumentException(__('A valid HTTPS Manager URL is required.', 'provconnect'));
        }
        $username = trim($settings['username']);
        $key = trim($settings['api_key']);
        if ($username === '' || strpos($username, ':') !== false
            || preg_match('/[\x00-\x1f\x7f]/', $username)) {
            throw new InvalidArgumentException(__('Enter the ProvConnect username that owns the API key (without a colon).', 'provconnect'));
        }
        if ($key === '' || preg_match('/[\x00-\x1f\x7f]/', $key)) {
            throw new InvalidArgumentException(__('Enter a valid ProvConnect user API key.', 'provconnect'));
        }
        return [
            'server_url' => $url,
            'username' => $username,
            'api_key' => $key,
        ];
    }

    public static function test(array $settings): array
    {
        $response = self::request($settings, '/api', true);
        if ($response['error'] !== 0) {
            return ['ok' => false, 'message' => self::transportError($response['error'])];
        }
        return self::statusResult($response['status']);
    }

    public static function devices(array $settings): array
    {
        $devices = [];
        $deadline = microtime(true) + 20;
        $expectedRecords = null;
        $expectedPages = null;
        $useLegacyEndpoint = false;
        for ($page = 1; $page <= 100; $page++) {
            $response = self::requestDevicePage($settings, $page, $deadline, $useLegacyEndpoint);
            if ($response['error'] !== 0) {
                throw new PluginProvconnectException(self::transportError($response['error']));
            }
            if ($response['status'] !== 200) {
                throw new PluginProvconnectException(self::statusResult($response['status'])['message']);
            }
            $grid = json_decode($response['body'], true);
            self::validateGrid($grid, $page);
            if ($grid['total'] > 100 || $grid['records'] > 10000) {
                throw new PluginProvconnectException(__('This device list exceeds the interactive limit. No associations were changed.', 'provconnect'));
            }
            if ($expectedRecords === null) {
                $expectedRecords = $grid['records'];
                $expectedPages = $grid['total'];
            }
            if ($grid['records'] !== $expectedRecords || $grid['total'] !== $expectedPages) {
                throw new PluginProvconnectException(__('The device list changed during retrieval. Refresh and try again.', 'provconnect'));
            }
            foreach ($grid['rows'] as $row) {
                $device = self::normalizeDevice($row);
                if (isset($devices[$device['guid']])) {
                    throw new PluginProvconnectException(__('The API returned duplicate device identifiers. No associations were changed.', 'provconnect'));
                }
                $devices[$device['guid']] = $device;
            }
            if ($page === $expectedPages) {
                if (count($devices) !== $expectedRecords) {
                    throw new PluginProvconnectException(__('The API returned an incomplete device list. No associations were changed.', 'provconnect'));
                }
                return array_values($devices);
            }
        }
        throw new PluginProvconnectException(__('This device list exceeds the 10,000-device interactive limit. No associations were changed.', 'provconnect'));
    }

    private static function requestDevicePage(array $settings, int $page, float $deadline, bool &$useLegacyEndpoint): array
    {
        if (!$useLegacyEndpoint) {
            $path = '/api/v1/glpi/devices?' . http_build_query(['page' => $page]);
            $response = self::request($settings, $path, false, self::deviceListTimeout($deadline));
            if ($page !== 1 || $response['error'] !== 0 || $response['status'] !== 404) {
                return $response;
            }
            $useLegacyEndpoint = true;
        }

        $path = '/api/devices?' . http_build_query([
            'rows' => 100, 'page' => $page, 'groupId' => 1,
            'sidx' => 'AgentIdentifier', 'sord' => 'asc',
        ]);
        return self::request($settings, $path, false, self::deviceListTimeout($deadline));
    }

    private static function deviceListTimeout(float $deadline): int
    {
        $remaining = (int) floor($deadline - microtime(true));
        if ($remaining < 1) {
            throw new PluginProvconnectException(__('Device retrieval timed out. No associations were changed.', 'provconnect'));
        }

        return min(15, $remaining);
    }

    public static function monitoringRules(array $settings): array
    {
        return self::monitoringCollection($settings, 'rules');
    }

    public static function monitoringIncidents(array $settings): array
    {
        return self::monitoringCollection($settings, 'incidents');
    }

    private static function monitoringCollection(array $settings, string $kind): array
    {
        $items = [];
        $count = null;
        $deadline = microtime(true) + 20;
        for ($page = 1; $page <= 100; $page++) {
            $remaining = (int) floor($deadline - microtime(true));
            if ($remaining < 1) {
                throw new PluginProvconnectException(__('Monitoring retrieval timed out. No tickets were changed.', 'provconnect'));
            }
            $response = self::request($settings, '/api/v1/monitoring/' . $kind . '?page=' . $page . '&pageSize=50', false, min(15, $remaining));
            if ($response['status'] === 404) {
                throw new PluginProvconnectException(__('This manager needs the monitoring integration API update before ticket automation can run.', 'provconnect'));
            }
            if ($response['error'] !== 0 || $response['status'] !== 200) {
                throw new PluginProvconnectException($response['error'] !== 0 ? self::transportError($response['error']) : self::statusResult($response['status'])['message']);
            }
            $data = json_decode($response['body'], true);
            if (!is_array($data) || ($data['Page'] ?? null) !== $page || !is_int($data['PageSize'] ?? null)
                || $data['PageSize'] < 1 || !is_int($data['TotalCount'] ?? null)
                || $data['TotalCount'] < 0 || $data['TotalCount'] > 5000 || !is_array($data['Data'] ?? null)) {
                throw new PluginProvconnectException(__('Unsupported or oversized monitoring response. No tickets were changed.', 'provconnect'));
            }
            $count = $count ?? $data['TotalCount'];
            if ($count !== $data['TotalCount']) {
                throw new PluginProvconnectException(__('Monitoring changed during retrieval. Try again.', 'provconnect'));
            }
            foreach ($data['Data'] as $item) {
                self::validateMonitoringItem($item, $kind);
                $key = $kind === 'rules' ? strtolower($item['Guid']) : $item['Id'];
                if (isset($items[$key])) {
                    throw new PluginProvconnectException(__('Duplicate monitoring identifiers. No tickets were changed.', 'provconnect'));
                }
                $items[$key] = $item;
            }
            if ($page * $data['PageSize'] >= $count) {
                if (count($items) !== $count) {
                    throw new PluginProvconnectException(__('Incomplete monitoring response. No tickets were changed.', 'provconnect'));
                }
                return array_values($items);
            }
        }
        throw new PluginProvconnectException(__('Monitoring exceeds the interactive retrieval limit.', 'provconnect'));
    }

    private static function validateMonitoringItem($item, string $kind): void
    {
        $valid = is_array($item);
        $guids = $kind === 'rules' ? ['Guid'] : ['RuleGuid', 'AgentIdentifier'];
        foreach ($guids as $field) {
            $value = $item[$field] ?? null;
            $valid = $valid && is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value)
                && $value !== '00000000-0000-0000-0000-000000000000';
        }
        if ($kind === 'rules') {
            $valid = $valid && is_string($item['Name'] ?? null) && is_bool($item['Enabled'] ?? null)
                && is_bool($item['GlpiOnOpening'] ?? null) && is_bool($item['GlpiOnClosing'] ?? null)
                && (!array_key_exists('GlpiActionsConfigured', $item) || is_bool($item['GlpiActionsConfigured']));
        } else {
            $valid = $valid && is_int($item['Id'] ?? null) && $item['Id'] > 0
                && in_array($item['Status'] ?? '', ['Open', 'Closed', 'Unknown'], true)
                && is_string($item['RuleName'] ?? null) && is_string($item['Hostname'] ?? null)
                && is_string($item['StartDate'] ?? null) && strtotime($item['StartDate']) !== false
                && is_int($item['GlpiTicketId'] ?? null) && $item['GlpiTicketId'] >= 0;
        }
        if (!$valid) {
            throw new PluginProvconnectException(__('The manager monitoring API is missing stable rule/device identifiers or returned invalid data. Update the manager before enabling automation.', 'provconnect'));
        }
    }

    private static function validateGrid($grid, int $page): void
    {
        if (!is_array($grid) || !isset($grid['page'], $grid['total'], $grid['records'], $grid['rows'])
            || $grid['page'] !== $page || !is_int($grid['total']) || $grid['total'] < 1
            || !is_int($grid['records']) || $grid['records'] < 0 || !is_array($grid['rows'])) {
            throw new PluginProvconnectException(__('The API returned an unsupported device-list response.', 'provconnect'));
        }
    }

    private static function normalizeDevice($row): array
    {
        if (!is_array($row) || !is_string($row['AgentIdentifier'] ?? null)
            || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $row['AgentIdentifier'])
            || !is_string($row['MachineName'] ?? null) || !is_string($row['IpAddress'] ?? '')) {
            throw new PluginProvconnectException(__('The API returned a device without a valid identifier or hostname.', 'provconnect'));
        }
        foreach (['MacAddress', 'BiosSerialNumber'] as $field) {
            if (isset($row[$field]) && !is_string($row[$field])) {
                throw new PluginProvconnectException(__('The API returned invalid device identification fields.', 'provconnect'));
            }
        }
        return ['guid' => strtolower($row['AgentIdentifier']), 'hostname' => trim($row['MachineName']), 'ip' => $row['IpAddress'] ?? '',
            'mac' => $row['MacAddress'] ?? '', 'serial' => $row['BiosSerialNumber'] ?? ''];
    }

    public static function changes(array $settings, array $request, int $timeout = 10): array
    {
        $response = self::request($settings, '/api/v1/glpi/changes', false, $timeout, $request);
        if ($response['error'] !== 0 || !in_array($response['status'], [200, 201], true)) {
            throw new PluginProvconnectException(__('Unable to retrieve incremental changes. Check the manager version, API permissions and connectivity.', 'provconnect'));
        }
        $page = json_decode($response['body'], true, 24, JSON_THROW_ON_ERROR);
        if (!is_array($page) || !is_string($page['AccessScope'] ?? null) || preg_match('/^[0-9a-f]{64}$/', $page['AccessScope']) !== 1
            || !is_string($page['Cursor'] ?? null)
            || preg_match('/^[0-9a-f-]{36}:[0-9]{1,19}$/i', $page['Cursor']) !== 1
            || !is_bool($page['Reset'] ?? null) || !is_bool($page['HasMore'] ?? null)
            || (array_key_exists('LegacyGlpiEnabled', $page) && !is_bool($page['LegacyGlpiEnabled']))
            || !is_bool($page['BootstrapComplete'] ?? null) || !is_int($page['BootstrapAfter'] ?? null)
            || $page['BootstrapAfter'] < 0 || !is_array($page['Items'] ?? null)
            || array_values($page['Items']) !== $page['Items'] || count($page['Items']) > 100) {
            throw new PluginProvconnectException(__('Invalid incremental response. The synchronization checkpoint was preserved.', 'provconnect'));
        }
        foreach ($page['Items'] as $event) {
            self::validateChange($event);
        }
        self::validateProgress($request, $page);
        return $page;
    }

    private static function validateProgress(array $request, array $page): void
    {
        $next = explode(':', $page['Cursor']);
        if (!self::validGuid($next[0])) {
            throw new PluginProvconnectException(__('Invalid incremental response. The synchronization checkpoint was preserved.', 'provconnect'));
        }
        if ($page['Reset'] || empty($request['Cursor'])) {
            return;
        }
        $previous = explode(':', $request['Cursor']);
        $comparison = strlen($next[1]) <=> strlen($previous[1]);
        if ($comparison === 0) {
            $comparison = strcmp($next[1], $previous[1]);
        }
        if ($next[0] !== $previous[0] || $comparison < 0
            || (($request['BootstrapAfter'] ?? null) === null && $page['HasMore'] && $comparison === 0)
            || (($request['BootstrapAfter'] ?? null) !== null
                && ($page['Cursor'] !== $request['Cursor'] || (!$page['BootstrapComplete'] && $page['BootstrapAfter'] <= $request['BootstrapAfter'])))) {
            throw new PluginProvconnectException(__('Invalid incremental progress. The synchronization checkpoint was preserved.', 'provconnect'));
        }
    }

    private static function validateChange($event): void
    {
        if (!is_array($event) || !is_string($event['EventId'] ?? null)
            || preg_match('/^(?:[0-9]{1,19}|snapshot:[0-9]{1,10})$/', $event['EventId']) !== 1) {
            throw new PluginProvconnectException(__('Invalid incremental event. The synchronization checkpoint was preserved.', 'provconnect'));
        }
        if (($event['Type'] ?? '') === 'DeviceInventoryChanged' && self::validGuid($event['AgentIdentifier'] ?? null)) {
            return;
        }
        if (!in_array($event['Type'] ?? '', ['IncidentOpened', 'IncidentClosed', 'IncidentState'], true)) {
            throw new PluginProvconnectException(__('Unsupported incremental event. Update the plugin before retrying.', 'provconnect'));
        }
        self::validateMonitoringItem($event['Incident'] ?? null, 'incidents');
        self::validateMonitoringItem($event['Rule'] ?? null, 'rules');
        $status = $event['Incident']['Status'];
        if (($event['Type'] === 'IncidentOpened' && $status !== 'Open')
            || ($event['Type'] === 'IncidentClosed' && $status !== 'Closed')
            || strcasecmp($event['Incident']['RuleGuid'], $event['Rule']['Guid']) !== 0) {
            throw new PluginProvconnectException(__('Invalid incremental event. The synchronization checkpoint was preserved.', 'provconnect'));
        }
    }

    private static function validGuid($value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1;
    }

    private static function request(array $settings, string $path, bool $head, int $timeout = 15, ?array $payload = null): array
    {
        $settings = self::validate($settings);
        $handle = curl_init($settings['server_url'] . $path);
        if ($handle === false) {
            throw new PluginProvconnectException(__('Unable to initialize the HTTP client.', 'provconnect'));
        }
        $body = '';
        try {
            curl_setopt_array($handle, [
                CURLOPT_NOBODY => $head,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
                CURLOPT_USERNAME => $settings['username'],
                CURLOPT_PASSWORD => $settings['api_key'],
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
                CURLOPT_USERAGENT => 'GLPI-proVconnect',
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > 2097152) {
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ]);
            if ($payload !== null) {
                curl_setopt_array($handle, [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
                    CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
                ]);
            }
            if (defined('CURLOPT_PROTOCOLS_STR')) {
                curl_setopt($handle, CURLOPT_PROTOCOLS_STR, 'https');
            } else {
                curl_setopt($handle, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
            }
            curl_exec($handle);
            $error = curl_errno($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        } finally {
            // Releasing the handle also supports PHP versions where curl_close is deprecated.
            unset($handle);
        }
        return ['error' => $error, 'status' => $status, 'body' => $body];
    }

    private static function transportError(int $error): string
    {
        switch ($error) {
            case CURLE_OPERATION_TIMEDOUT:
                return __('Connection timed out. Check the server address and network access.', 'provconnect');
            case CURLE_COULDNT_RESOLVE_HOST:
                return __('The server hostname could not be resolved from the GLPI server.', 'provconnect');
            case CURLE_SSL_CONNECT_ERROR:
            case CURLE_SSL_PEER_CERTIFICATE:
                return __('TLS verification failed. Check the server certificate and GLPI trust store.', 'provconnect');
            default:
                return sprintf(__('Unable to contact the API. Check connectivity from the GLPI server (transport code %d).', 'provconnect'), $error);
        }
    }

    private static function statusResult(int $status, bool $isWebhookRequest = false): array
    {
        if ($status === 200 || $status === 204) {
            return ['ok' => true, 'message' => __('The API endpoint accepted the connection. This does not verify device or monitoring permissions.', 'provconnect')];
        }
        switch ($status) {
            case 401:
                $message = __('Authentication failed. Check the username and its user API key.', 'provconnect');
                break;
            case 403:
                $message = $isWebhookRequest
                    ? __('Webhook access denied. Use a ProVConnect Manager superadmin account. If the account already has that profile, check the Manager API access policy.', 'provconnect')
                    : __('Access denied. Check the account permissions and API access policy.', 'provconnect');
                break;
            case 404:
                $message = __('API endpoint not found. Enter the manager base URL without /api.', 'provconnect');
                break;
            case 429:
                $message = __('The API rate limit was reached. Try again later.', 'provconnect');
                break;
            default:
                $message = sprintf(__('Unexpected API response (HTTP %d). Redirects are not followed; check the base URL.', 'provconnect'), $status);
        }
        return ['ok' => false, 'message' => $message];
    }
}
