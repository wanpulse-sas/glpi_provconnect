<?php

require_once __DIR__ . '/identification.class.php';

/** Explicit field choices; native GLPI locks always take precedence. */
final class PluginProvconnectInventoryPriority
{
    private array $refresh;
    private array $values;
    private array $locks;

    public function __construct(CommonDBTM $item, array $refresh)
    {
        $this->refresh = $refresh;
        $this->values = $item->fields;
        $this->locks = (new Lockedfield())->getLockedNames($item->getType(), (int) $item->getID());
    }

    public function allows(string $field, ?string $logical = null): bool
    {
        $logical = $logical ?? $field;
        if (in_array($field, $this->locks, true) || in_array($logical, $this->locks, true)) {
            return false;
        }
        $value = $this->values[$field] ?? null;
        return (substr($field, -3) === '_id' && (int) $value === 0)
            || self::emptyValue($value, $logical) || in_array($logical, $this->refresh, true);
    }

    private static function emptyValue($value, string $logical): bool
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return true;
        }
        if ($logical === 'mac') {
            return PluginProvconnectIdentification::values(['mac' => $value], 'mac') === [];
        }
        if (substr($logical, -3) === '_id' || in_array($logical, ['frequency', 'nbcores', 'memory_size', 'disk_capacity'], true)) {
            return (int) $value === 0;
        }
        return false;
    }

    public function changes(array $input, array $aliases = []): array
    {
        $changes = [];
        foreach ($input as $field => $value) {
            if ($this->allows($field, $aliases[$field] ?? $field) && $value !== null && trim((string) $value) !== ''
                && (string) ($this->values[$field] ?? '') !== (string) $value) {
                $changes[$field] = $value;
            }
        }
        return $changes;
    }
}
