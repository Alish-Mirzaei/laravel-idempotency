<?php

declare(strict_types=1);

namespace AliMirzaei\Idempotency;

use Illuminate\Console\Command;

class PruneCommand extends Command
{
    protected $signature = 'idempotency:prune';

    protected $description = 'Delete expired idempotency keys';

    public function handle(KeyStore $keys): int
    {
        $this->info("Deleted {$keys->prune()} key(s).");

        return self::SUCCESS;
    }
}
