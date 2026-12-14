<?php
declare(strict_types=1);

namespace App\Repositories;

final class SettingsRepository extends Repository
{
    private static ?array $cache = null;

    public function allSettings(): array
    {
        if (self::$cache === null) {
            self::$cache = [];
            foreach ($this->all('SELECT name, value FROM settings') as $row) {
                self::$cache[$row['name']] = $row['value'];
            }
        }
        return self::$cache;
    }

    public function get(string $name, string $default = ''): string
    {
        return $this->allSettings()[$name] ?? $default;
    }

    public function flag(string $name): bool
    {
        return $this->get($name) === '1';
    }

    public function set(string $name, string $value, ?int $userId): void
    {
        $this->run(
            'INSERT INTO settings (name, value, updated_by) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by = VALUES(updated_by)',
            [$name, $value, $userId]
        );
        self::$cache = null;
    }
}
