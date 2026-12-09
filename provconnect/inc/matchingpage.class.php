<?php

use Psr\SimpleCache\CacheInterface;

/** Reuse the full matching plan for browsing, while loading row details only as needed. */
final class PluginProvconnectMatchingpage
{
    private const PAGE_SIZE = 50;
    private const CACHE_TTL = 120;
    private CacheInterface $cache;

    public function __construct(CacheInterface $cache)
    {
        $this->cache = $cache;
    }

    public function load(string $key, array $query, callable $build, bool $refresh): array
    {
        $snapshot = $refresh ? null : $this->cache->get($key);
        if ($snapshot !== null) {
            $page = $this->read($snapshot, $query);
            if ($page !== null) {
                return $page;
            }
        }

        [$devices, $computers] = $build();
        $devices = PluginProvconnectDeviceview::rows($devices, '', '', 'name');
        usort($computers, static function (array $left, array $right): int {
            return strnatcasecmp($left['name'], $right['name']) ?: ((int) $left['id'] <=> (int) $right['id']);
        });
        $snapshot = [
            'generation' => bin2hex(random_bytes(16)),
            'devices' => array_map(static fn(array $row): array => [
                'text' => PluginProvconnectDeviceview::searchText($row),
                'status' => $row['status'],
            ], $devices),
            'computers' => array_map(static fn(array $computer): array => [
                'name' => $computer['name'],
                'id' => $computer['id'],
            ], $computers),
        ];
        $blocks = [];
        foreach (array_chunk($devices, self::PAGE_SIZE, true) as $block => $rows) {
            $blocks[self::blockKey($snapshot, $block)] = $rows;
        }
        if ($this->cache->setMultiple($blocks, self::CACHE_TTL)) {
            $this->cache->set($key, $snapshot, self::CACHE_TTL);
        }
        return $this->read($snapshot, $query, $blocks);
    }

    private function read(array $snapshot, array $query, array $blocks = []): ?array
    {
        $deviceIds = self::deviceIds($snapshot['devices'], $query);
        $devices = self::slice($deviceIds, $query['page']);
        $computers = array_values(array_filter($snapshot['computers'], static function (array $computer) use ($query): bool {
            return PluginProvconnectDeviceview::contains($computer['name'], $query['computer_search']);
        }));
        $computerPage = self::slice($computers, $query['computer_page']);

        $rows = [];
        foreach ($devices['items'] as $id) {
            $blockKey = self::blockKey($snapshot, intdiv($id, self::PAGE_SIZE));
            $blocks[$blockKey] = $blocks[$blockKey] ?? $this->cache->get($blockKey);
            if (!isset($blocks[$blockKey][$id])) {
                return null;
            }
            $rows[] = $blocks[$blockKey][$id];
        }
        $devices['items'] = $rows;

        return ['devices' => $devices, 'computers' => $computerPage];
    }

    private static function deviceIds(array $index, array $query): array
    {
        $idsByStatus = array_fill_keys(PluginProvconnectDeviceview::STATUSES, []);
        $idsByName = [];
        foreach ($index as $id => $entry) {
            if (!PluginProvconnectDeviceview::matches($entry['text'], $entry['status'], $query['search'], $query['status'])) {
                continue;
            }
            $idsByName[] = $id;
            $idsByStatus[$entry['status']][] = $id;
        }
        return $query['sort'] === 'name' ? $idsByName : array_merge(...array_values($idsByStatus));
    }

    private static function slice(array $items, int $page): array
    {
        $total = count($items);
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max($page, 1), $pages);
        $offset = ($page - 1) * self::PAGE_SIZE;
        return [
            'items' => array_slice($items, $offset, self::PAGE_SIZE),
            'current' => $page,
            'pages' => $pages,
            'first' => $total === 0 ? 0 : $offset + 1,
            'last' => min($offset + self::PAGE_SIZE, $total),
            'total' => $total,
        ];
    }

    private static function blockKey(array $snapshot, int $block): string
    {
        return 'rows.' . $snapshot['generation'] . '.' . $block;
    }
}
