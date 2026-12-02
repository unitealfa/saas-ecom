<?php

namespace App\Services;

use Illuminate\Database\Connectors\ConnectionFactory;
use LogicException;

final class ExperimentalMySqlConnectionFactory extends ConnectionFactory
{
    public function make(array $config, $name = null)
    {
        $this->assertIsolated($config);

        return parent::make($config, $name);
    }

    private function assertIsolated(array $config): void
    {
        if (isset($config['driver']) && ! in_array($config['driver'], ['mysql', 'mariadb'], true)) {
            throw new LogicException('MySQL expérimental : pilote interdit.');
        }

        if (($config['host'] ?? null) !== 'mysql'
            || ($config['username'] ?? null) !== 'aydra_experiment'
            || (array_key_exists('port', $config) && (string) $config['port'] !== '3306')
            || ! empty($config['unix_socket']) || ! empty($config['url']) || ! empty($config['options'])) {
            throw new LogicException('MySQL expérimental : destination externe interdite.');
        }

        foreach (['read', 'write', 'direct'] as $key) {
            if (! isset($config[$key])) {
                continue;
            }
            $items = array_is_list($config[$key]) ? $config[$key] : [$config[$key]];
            foreach ($items as $item) {
                if (! is_array($item)) {
                    throw new LogicException('MySQL expérimental : configuration invalide.');
                }
                $this->assertIsolated(array_replace($config, $item, ['read' => null, 'write' => null, 'direct' => null]));
            }
        }
    }
}
