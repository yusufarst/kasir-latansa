<?php

namespace App\Support\Ops;

use InvalidArgumentException;

/**
 * The database identities of docs/09 §2 as idempotent SQL. Two parts:
 *
 * - bootstrapSql(): run once by the PostgreSQL superuser (the operator, never an agent) on the
 *   application database. It creates the roles that are missing, re-applies their attributes and
 *   memberships, hands the schema to kasir_owner and the database to kasir_recovery, and closes
 *   PUBLIC's access. It sets no password: the operator sets each one with `\password`.
 * - grantsSql(): run as kasir_owner after every migration (kasir:migrate does). It moves strays
 *   under kasir_owner and re-applies the exact rights of kasir_app and kasir_ops, including the
 *   DELETE allowlist of docs/09 §2.1, so a new table is never reachable beyond SELECT, INSERT and
 *   UPDATE and never deletable until it is added to config('kasir.db.app_delete_tables').
 *
 * Role and table names are validated as plain identifiers and quoted; tests that share a cluster pass
 * names with a unique suffix, because roles are cluster-wide.
 */
final class DatabaseRoles
{
    private const IDENTIFIER = '/^[a-z_][a-z0-9_]{0,62}$/';

    /**
     * @param  list<string>  $appDeleteTables  tables kasir_app may DELETE from (docs/09 §2.1)
     * @param  list<string>  $appSequenceUpdate  sequences kasir_app may also setval
     * @param  list<string>  $opsWriteTables  tables kasir_ops may INSERT into and UPDATE
     */
    public function __construct(
        public readonly string $owner = 'kasir_owner',
        public readonly string $migrator = 'kasir_migrator',
        public readonly string $app = 'kasir_app',
        public readonly string $ops = 'kasir_ops',
        public readonly string $recovery = 'kasir_recovery',
        public readonly array $appDeleteTables = [],
        public readonly array $appSequenceUpdate = [],
        public readonly array $opsWriteTables = [],
    ) {
        foreach ([$owner, $migrator, $app, $ops, $recovery, ...$appDeleteTables, ...$appSequenceUpdate, ...$opsWriteTables] as $name) {
            self::assertIdentifier($name);
        }
    }

    public static function fromConfig(): self
    {
        $c = config('kasir.db');

        return new self(
            owner: $c['owner_role'],
            migrator: $c['migrator_username'],
            app: $c['app_role'],
            ops: $c['ops_role'],
            recovery: $c['recovery_role'],
            appDeleteTables: array_values($c['app_delete_tables']),
            appSequenceUpdate: array_values($c['app_sequence_update']),
            opsWriteTables: array_values($c['ops_write_tables']),
        );
    }

    /** The roles that can log in. */
    public function logins(): array
    {
        return [$this->migrator, $this->app, $this->ops, $this->recovery];
    }

    public function bootstrapSql(string $database): string
    {
        self::assertIdentifier($database);
        [$owner, $migrator, $app, $ops, $recovery] = array_map(self::quote(...), [$this->owner, $this->migrator, $this->app, $this->ops, $this->recovery]);
        $db = self::quote($database);
        $pub = 'public';
        $create = fn (string $name, string $attributes) => "        IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '{$name}') THEN\n            CREATE ROLE ".self::quote($name)." {$attributes};\n        END IF;";
        $roleCreation = implode("\n", [
            $create($this->owner, 'NOLOGIN'),
            $create($this->migrator, 'LOGIN'),
            $create($this->app, 'LOGIN'),
            $create($this->ops, 'LOGIN'),
            $create($this->recovery, 'LOGIN CREATEDB'),
        ]);
        $default = 'NOSUPERUSER NOREPLICATION NOBYPASSRLS';

        return <<<SQL
            -- Kasir Latansa database bootstrap (docs/09 §2). Run ONCE by the PostgreSQL superuser, connected to
            -- the application database {$db}: psql -d <database> -v ON_ERROR_STOP=1 -f <this file>.
            -- Idempotent. It creates no password; set each login role's password yourself (see the end).
            DO \$kasir\$
            BEGIN
            {$roleCreation}
            END
            \$kasir\$;

            ALTER ROLE {$owner} NOLOGIN {$default} NOCREATEDB NOCREATEROLE;
            ALTER ROLE {$migrator} LOGIN {$default} NOCREATEDB NOCREATEROLE;
            ALTER ROLE {$app} LOGIN {$default} NOCREATEDB NOCREATEROLE;
            ALTER ROLE {$ops} LOGIN {$default} NOCREATEDB NOCREATEROLE;
            ALTER ROLE {$recovery} LOGIN {$default} CREATEDB NOCREATEROLE;

            GRANT {$owner} TO {$migrator};
            GRANT {$owner} TO {$recovery};
            GRANT pg_signal_backend TO {$recovery};
            GRANT pg_read_all_data TO {$ops};

            -- A migration may run long, but never wait forever on a lock the live app holds.
            ALTER ROLE {$migrator} SET statement_timeout = '15min';
            ALTER ROLE {$migrator} SET lock_timeout = '30s';

            -- The schema belongs to kasir_owner; nobody else may create objects in it.
            ALTER SCHEMA {$pub} OWNER TO {$owner};
            REVOKE ALL ON SCHEMA {$pub} FROM PUBLIC;
            GRANT USAGE ON SCHEMA {$pub} TO {$app}, {$ops}, {$recovery};

            -- The database belongs to kasir_recovery (so it can rename it, docs/09 §9); PUBLIC gets no CONNECT or TEMP.
            ALTER DATABASE {$db} OWNER TO {$recovery};
            REVOKE ALL ON DATABASE {$db} FROM PUBLIC;
            GRANT CONNECT ON DATABASE {$db} TO {$migrator}, {$app}, {$ops}, {$recovery};
            -- Safety net of docs/03 §10 (the first migration sets it only when its role owns the database).
            ALTER DATABASE {$db} SET statement_timeout = '30s';
            ALTER DATABASE {$db} SET idle_in_transaction_session_timeout = '60s';

            {$this->defaultPrivilegesSql()}

            -- Now set each password interactively, so it never appears in a file or a shell history:
            --   \\password {$this->migrator}
            --   \\password {$this->app}
            --   \\password {$this->ops}
            --   \\password {$this->recovery}
            -- The migrator's password is held only by the owner; the others go to the Coolify variables of the
            -- container that uses them (docs/09 §2.2). Then run the grants below (and after every migration).

            SQL;
    }

    public function grantsSql(): string
    {
        [$owner, $app, $ops] = array_map(self::quote(...), [$this->owner, $this->app, $this->ops]);
        $ownerName = self::literal($this->owner);
        $appName = self::literal($this->app);
        $opsName = self::literal($this->ops);
        $deleteTables = self::textArray($this->appDeleteTables);
        $sequenceUpdate = self::textArray($this->appSequenceUpdate);
        $opsTables = self::textArray($this->opsWriteTables);

        return <<<SQL
            -- Kasir Latansa grants (docs/09 §2, §2.1). Run as {$this->owner} (or the superuser) after every
            -- migration. Idempotent: it states the exact rights, so a removed allowance is revoked.
            GRANT USAGE ON SCHEMA public TO {$app}, {$ops};

            -- Objects another member of {$this->owner} created move under it, so only it can alter or drop them.
            DO \$kasir\$
            DECLARE
                r record;
                owner_oid oid := (SELECT oid FROM pg_roles WHERE rolname = {$ownerName});
            BEGIN
                IF NOT pg_has_role(current_user, {$ownerName}, 'MEMBER') THEN
                    RETURN;
                END IF;
                FOR r IN
                    SELECT format('%I.%I', n.nspname, c.relname) AS name,
                           CASE c.relkind WHEN 'S' THEN 'SEQUENCE' WHEN 'v' THEN 'VIEW' WHEN 'm' THEN 'MATERIALIZED VIEW' ELSE 'TABLE' END AS kind
                    FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                    WHERE n.nspname = 'public' AND c.relowner <> owner_oid AND c.relkind IN ('r', 'p', 'v', 'm', 'S')
                      AND pg_has_role(current_user, c.relowner, 'MEMBER')
                      AND NOT (c.relkind = 'S' AND EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype IN ('a', 'i')))
                LOOP
                    EXECUTE format('ALTER %s %s OWNER TO %I', r.kind, r.name, {$ownerName});
                END LOOP;
                FOR r IN
                    SELECT p.oid::regprocedure::text AS name
                    FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
                    WHERE n.nspname = 'public' AND p.proowner <> owner_oid AND p.prokind IN ('f', 'p')
                      AND pg_has_role(current_user, p.proowner, 'MEMBER')
                LOOP
                    EXECUTE format('ALTER ROUTINE %s OWNER TO %I', r.name, {$ownerName});
                END LOOP;
            END
            \$kasir\$;

            -- {$this->app}: SELECT, INSERT and UPDATE on every table; never TRUNCATE, REFERENCES or TRIGGER.
            REVOKE DELETE, TRUNCATE, REFERENCES, TRIGGER ON ALL TABLES IN SCHEMA public FROM {$app};
            GRANT SELECT, INSERT, UPDATE ON ALL TABLES IN SCHEMA public TO {$app};
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO {$app};
            REVOKE UPDATE ON ALL SEQUENCES IN SCHEMA public FROM {$app};
            GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA public TO {$app};
            DO \$kasir\$
            DECLARE
                t text;
            BEGIN
                -- DELETE only on the working tables of docs/09 §2.1 (config kasir.db.app_delete_tables).
                FOREACH t IN ARRAY {$deleteTables} LOOP
                    IF to_regclass(format('public.%I', t)) IS NOT NULL THEN
                        EXECUTE format('GRANT DELETE ON TABLE public.%I TO %I', t, {$appName});
                    END IF;
                END LOOP;
                -- setval needs UPDATE on the sequence (kasir:numbering-floor product-code).
                FOREACH t IN ARRAY {$sequenceUpdate} LOOP
                    IF to_regclass(format('public.%I', t)) IS NOT NULL THEN
                        EXECUTE format('GRANT UPDATE ON SEQUENCE public.%I TO %I', t, {$appName});
                    END IF;
                END LOOP;
                -- The migration history and the identity are not the app's to rewrite.
                IF to_regclass('public.migrations') IS NOT NULL THEN
                    EXECUTE format('REVOKE INSERT, UPDATE ON TABLE public.migrations FROM %I', {$appName});
                END IF;
                IF to_regclass('public.system_identity') IS NOT NULL THEN
                    EXECUTE format('REVOKE UPDATE ON TABLE public.system_identity FROM %I', {$appName});
                    EXECUTE format('GRANT UPDATE (numbering_blocked) ON TABLE public.system_identity TO %I', {$appName});
                END IF;
            END
            \$kasir\$;

            -- {$this->ops}: reads everything (pg_read_all_data); writes only its own bookkeeping tables.
            REVOKE INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER ON ALL TABLES IN SCHEMA public FROM {$ops};
            REVOKE USAGE, UPDATE ON ALL SEQUENCES IN SCHEMA public FROM {$ops};
            DO \$kasir\$
            DECLARE
                t text;
                s text;
            BEGIN
                FOREACH t IN ARRAY {$opsTables} LOOP
                    IF to_regclass(format('public.%I', t)) IS NOT NULL THEN
                        EXECUTE format('GRANT INSERT, UPDATE ON TABLE public.%I TO %I', t, {$opsName});
                        FOR s IN SELECT pg_get_serial_sequence(format('public.%I', t), a.attname)
                                 FROM pg_attribute a WHERE a.attrelid = format('public.%I', t)::regclass AND a.attnum > 0 AND NOT a.attisdropped
                        LOOP
                            IF s IS NOT NULL THEN
                                EXECUTE format('GRANT USAGE, SELECT ON SEQUENCE %s TO %I', s, {$opsName});
                            END IF;
                        END LOOP;
                    END IF;
                END LOOP;
            END
            \$kasir\$;

            {$this->defaultPrivilegesSql()}

            SQL;
    }

    /** What objects {$owner} creates later carry for kasir_app, matching the grants above (never DELETE). */
    private function defaultPrivilegesSql(): string
    {
        [$owner, $app] = array_map(self::quote(...), [$this->owner, $this->app]);

        return <<<SQL
            ALTER DEFAULT PRIVILEGES FOR ROLE {$owner} IN SCHEMA public GRANT SELECT, INSERT, UPDATE ON TABLES TO {$app};
            ALTER DEFAULT PRIVILEGES FOR ROLE {$owner} IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO {$app};
            ALTER DEFAULT PRIVILEGES FOR ROLE {$owner} IN SCHEMA public GRANT EXECUTE ON FUNCTIONS TO {$app};
            SQL;
    }

    public static function assertIdentifier(string $name): void
    {
        if (preg_match(self::IDENTIFIER, $name) !== 1) {
            throw new InvalidArgumentException("'{$name}' is not a plain lowercase identifier.");
        }
    }

    private static function quote(string $name): string
    {
        self::assertIdentifier($name);

        return '"'.$name.'"';
    }

    private static function literal(string $name): string
    {
        self::assertIdentifier($name);

        return "'".$name."'";
    }

    /** @param  list<string>  $names */
    private static function textArray(array $names): string
    {
        return $names === [] ? 'ARRAY[]::text[]' : 'ARRAY['.implode(', ', array_map(self::literal(...), $names)).']::text[]';
    }
}
