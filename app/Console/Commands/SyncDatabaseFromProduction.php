<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;

class SyncDatabaseFromProduction extends Command
{
    protected $signature = 'db:sync-from-production {--force : Megerősítés kihagyása}';

    protected $description = 'Letölti az éles (gepinfo.hu) adatbázis friss mentését ssh-n keresztül, és beimportálja a lokális adatbázisba -- FELÜLÍRJA a lokális tartalmat.';

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('Ezt a parancsot nem szabad az éles szerveren futtatni.');
            return self::FAILURE;
        }

        $local = config('database.connections.' . config('database.default'));

        if (! $this->option('force') && ! $this->confirm(
            "Ez TELJESEN FELÜLÍRJA a lokális \"{$local['database']}\" adatbázis tartalmát az éles (gepinfo.hu) adataival. Folytatod?"
        )) {
            return self::FAILURE;
        }

        $tmpGz = tempnam(sys_get_temp_dir(), 'gepinfo_dump_');
        $tmpSql = $tmpGz . '.sql';

        $this->info('Éles adatbázis mentésének letöltése (ssh)...');
        $out = fopen($tmpGz, 'wb');
        $download = Process::timeout(1800)->run(
            ['ssh', '-C', 'gepinfo', 'cd /home/stoka22wsda/web-server/web2/current && php artisan db:dump-for-sync'],
            function (string $type, string $output) use ($out) {
                if ($type === 'out') {
                    fwrite($out, $output);
                }
            },
        );
        fclose($out);

        if (! $download->successful()) {
            $this->error('A letöltés nem sikerült: ' . $download->errorOutput());
            @unlink($tmpGz);
            return self::FAILURE;
        }

        $this->info('Kicsomagolás...');
        $in = gzopen($tmpGz, 'rb');
        $outFp = fopen($tmpSql, 'wb');
        while (! gzeof($in)) {
            fwrite($outFp, gzread($in, 1024 * 1024));
        }
        gzclose($in);
        fclose($outFp);
        unlink($tmpGz);

        $this->info('Importálás a lokális adatbázisba...');
        $mysqlBinary = env('LOCAL_MYSQL_BINARY', 'mysql');
        $import = Process::timeout(1800)
            ->env(['MYSQL_PWD' => $local['password']])
            ->input(fopen($tmpSql, 'rb'))
            ->run([$mysqlBinary, '-h', $local['host'], '-P', (string) $local['port'], '-u', $local['username'], $local['database']]);
        unlink($tmpSql);

        if (! $import->successful()) {
            $this->error('Az importálás nem sikerült: ' . $import->errorOutput());
            if (str_contains($import->errorOutput(), 'not found') || $import->errorOutput() === '') {
                $this->warn("Lehet, hogy a \"{$mysqlBinary}\" nincs a PATH-ban. Állítsd be a LOCAL_MYSQL_BINARY változót a .env-ben a mysql.exe teljes elérési útjára (pl. \"C:/Program Files/MySQL/MySQL Server 9.4/bin/mysql.exe\").");
            }
            return self::FAILURE;
        }

        $this->info('Kész -- a lokális adatbázis most friss éles másolat.');
        return self::SUCCESS;
    }
}
