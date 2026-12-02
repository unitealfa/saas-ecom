<?php

namespace App\Services\Experimental;

use Illuminate\Database\Connectors\ConnectionFactory;
use LogicException;

final class ExperimentalMySqlConnectionFactory extends ConnectionFactory
{
    public function make(array $config, $name = null)
    {
        if (getenv('AYDRA_MYSQL_EXPERIMENT') === '1') {
            $this->assertIsolated($config);
        }

        return parent::make($config, $name);
    }

    private function assertIsolated(array $config): void
    {
        if (isset($config['driver']) && ! in_array($config['driver'], ['mysql', 'mariadb'], true)) {
            throw new LogicException('Seul MySQL expérimental est autorisé.');
        }

        foreach (['host', 'port', 'unix_socket', 'url', 'options'] as $field) {
            if (array_key_exists($field, $config)) {
                $this->assertField($field, $config[$field]);
            }
        }

        foreach (['read', 'write', 'direct'] as $mode) {
            if (! isset($config[$mode])) {
                continue;
            }
            $overrides = array_is_list($config[$mode]) ? $config[$mode] : [$config[$mode]];
            foreach ($overrides as $override) {
                if (! is_array($override)) {
                    throw new LogicException('Configuration MySQL expérimentale invalide.');
                }
                $this->assertIsolated(array_replace($config, $override, ['read' => null, 'write' => null, 'direct' => null]));
            }
        }
    }

    private function assertField(string $field, mixed $value): void
    {
        if ($field === 'host' && $value !== 'mysql') {
            throw new LogicException('MySQL expérimental doit utiliser le service Docker mysql.');
        }
        if ($field === 'port' && (string) $value !== '3306') {
            throw new LogicException('Port MySQL expérimental invalide.');
        }
        if (in_array($field, ['unix_socket', 'url', 'options'], true) && ! empty($value)) {
            throw new LogicException('Options MySQL expérimentales non autorisées.');
        }
    }
}
