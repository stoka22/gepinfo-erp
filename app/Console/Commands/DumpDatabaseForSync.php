<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;

class DumpDatabaseForSync extends Command
{
    protected $signature = 'db:dump-for-sync';

    protected $description = 'Az aktuális adatbázis gzip-pelt mysqldump-ját írja ki stdout-ra (a db:sync-from-production párja, éles szerveren futtatva).';

    public function handle(): int
    {
        $c = config('database.connections.' . config('database.default'));

        $cmd = sprintf(
            'mysqldump --single-transaction --quick --no-tablespaces -h %s -P %s -u %s %s | gzip -c',
            escapeshellarg($c['host']),
            escapeshellarg((string) $c['port']),
            escapeshellarg($c['username']),
            escapeshellarg($c['database']),
        );

        $result = Process::timeout(1800)
            ->env(['MYSQL_PWD' => $c['password']])
            ->run($cmd, function (string $type, string $output) {
                if ($type === 'out') {
                    fwrite(STDOUT, $output);
                }
            });

        if (! $result->successful()) {
            fwrite(STDERR, $result->errorOutput());
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
