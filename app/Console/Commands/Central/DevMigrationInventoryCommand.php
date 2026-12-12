<?php

namespace App\Console\Commands\Central;

use App\Services\Central\Deployments\DevMigrationInventory;
use Illuminate\Console\Command;
use Throwable;

final class DevMigrationInventoryCommand extends Command
{
    protected $signature = 'aydra:dev-migration-inventory';

    protected $description = 'Inventorier les migrations DEV en lecture seule.';

    public function handle(DevMigrationInventory $inventory): int
    {
        try {
            $this->line(json_encode($inventory->inspect(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Inventaire DEV impossible à vérifier.');

            return self::FAILURE;
        }
    }
}
