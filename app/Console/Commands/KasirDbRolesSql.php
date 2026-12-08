<?php

namespace App\Console\Commands;

use App\Support\Ops\DatabaseRoles;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * kasir:db-roles-sql (docs/09 §2): prints the bootstrap SQL and the grants SQL for the operator to pipe
 * into psql as the PostgreSQL superuser. It connects to nothing, accepts no password and prints none.
 */
class KasirDbRolesSql extends Command
{
    protected $signature = 'kasir:db-roles-sql {--database=kasir : Name of the application database}';

    protected $description = 'Print the SQL that creates the database roles and their grants (run it as the superuser)';

    public function handle(): int
    {
        try {
            $roles = DatabaseRoles::fromConfig();
            $sql = $roles->bootstrapSql((string) $this->option('database'))."\n".$roles->grantsSql();
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }
        $this->output->write($sql, false, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
