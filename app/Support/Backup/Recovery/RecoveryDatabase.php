<?php

namespace App\Support\Backup\Recovery;

use App\Support\Backup\Pg;
use App\Support\Ops\DatabaseRoles;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The database side of a recovery (docs/09 §9 steps 8 and 11), run as kasir_recovery on the maintenance
 * database. It only ever creates and drops the temporary database of a recovery (a name made from the
 * live name, `_r_` and the timestamp) and renames databases; the previous live database is renamed, never
 * dropped. Every name is a plain lowercase identifier and quoted.
 */
final class RecoveryDatabase
{
    /** The Laravel connection pointed at one database of the cluster, acting as the owner role. */
    public const TARGET = 'recovery_target';

    private const IDENTIFIER = '/^[a-z_][a-z0-9_]{0,62}$/';

    public function __construct(
        private readonly DatabaseRoles $roles,
        private readonly string $admin = 'recovery',
        private readonly string $ops = 'ops',
    ) {}

    /** The live database: the one the ops connection is configured for. */
    public function live(): string
    {
        return (string) config('database.connections.'.$this->ops.'.database');
    }

    public function tempName(string $stamp): string
    {
        return $this->name($this->live().'_r_'.$stamp);
    }

    public function prevName(string $stamp): string
    {
        return $this->name($this->live().'_prev_'.$stamp);
    }

    public function exists(string $name): bool
    {
        return $this->adminDb()->selectOne('SELECT 1 AS found FROM pg_database WHERE datname = ?', [$this->name($name)]) !== null;
    }

    /** Creates the empty temporary database, owned by the owner role, with the live database's encoding and locale. */
    public function createTemp(string $name): void
    {
        $this->assertTemp($name);
        $live = DB::connection($this->ops)->selectOne('SELECT to_jsonb(d) AS row FROM pg_database d WHERE datname = current_database()');
        $row = json_decode((string) ($live->row ?? '{}'), true) ?: [];
        $options = ['TEMPLATE template0', 'OWNER '.$this->quote($this->roles->owner), "ENCODING 'UTF8'"];
        $provider = (string) ($row['datlocprovider'] ?? 'c');
        if ($provider === 'i') {
            $options[] = 'LOCALE_PROVIDER icu';
            $options[] = 'ICU_LOCALE '.$this->literal((string) ($row['datlocale'] ?? $row['daticulocale'] ?? 'und'));
        }
        if (isset($row['datcollate'], $row['datctype'])) {
            $options[] = 'LC_COLLATE '.$this->literal((string) $row['datcollate']);
            $options[] = 'LC_CTYPE '.$this->literal((string) $row['datctype']);
        }
        $this->adminDb()->unprepared('CREATE DATABASE '.$this->quote($name).' '.implode(' ', $options));
    }

    /** Gives the restored database the live database's own settings (statement and idle timeouts, docs/03 §10). */
    public function copySettings(string $name): void
    {
        $items = DB::connection($this->ops)->select(<<<'SQL'
            SELECT unnest(setconfig) AS item FROM pg_db_role_setting
            WHERE setrole = 0 AND setdatabase = (SELECT oid FROM pg_database WHERE datname = current_database())
            SQL);
        foreach ($items as $row) {
            [$key, $value] = array_pad(explode('=', (string) $row->item, 2), 2, '');
            if (preg_match('/^[a-z_][a-z0-9_.]*$/', $key) === 1) {
                $this->adminDb()->unprepared('ALTER DATABASE '.$this->quote($name).' SET '.$key.' = '.$this->literal($value));
            }
        }
    }

    /** PUBLIC gets no access; the login roles may connect (DatabaseRoles::bootstrapSql). */
    public function lockDown(string $name): void
    {
        $db = $this->quote($name);
        $logins = implode(', ', array_map($this->quote(...), $this->roles->logins()));
        $this->adminDb()->unprepared("REVOKE ALL ON DATABASE {$db} FROM PUBLIC; GRANT CONNECT ON DATABASE {$db} TO {$logins}");
    }

    public function allowConnections(string $name, bool $allow): void
    {
        $this->adminDb()->unprepared('ALTER DATABASE '.$this->quote($name).' WITH ALLOW_CONNECTIONS '.($allow ? 'true' : 'false'));
    }

    /**
     * The write fence of the drain (VS16-A): whether the web app's role may open sessions on a database. A
     * REVOKE stops new sessions only; the drain then ends the sessions the role still has. GRANT is idempotent,
     * and the app role always holds CONNECT on the live database outside a recovery (docs/09 §2).
     */
    public function appConnect(string $name, bool $allow): void
    {
        $db = $this->quote($name);
        $app = $this->quote($this->roles->app);
        $this->adminDb()->unprepared($allow ? "GRANT CONNECT ON DATABASE {$db} TO {$app}" : "REVOKE CONNECT ON DATABASE {$db} FROM {$app}");
    }

    /** Ends the web app's sessions on a database; returns how many are still there. */
    public function endAppSessions(string $name): int
    {
        $this->adminDb()->select(
            'SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ? AND usename = ? AND pid <> pg_backend_pid()',
            [$this->name($name), $this->name($this->roles->app)],
        );

        return (int) $this->adminDb()->selectOne(
            'SELECT count(*) AS n FROM pg_stat_activity WHERE datname = ? AND usename = ? AND pid <> pg_backend_pid()',
            [$this->name($name), $this->name($this->roles->app)],
        )->n;
    }

    public function rename(string $from, string $to): void
    {
        $this->adminDb()->unprepared('ALTER DATABASE '.$this->quote($from).' RENAME TO '.$this->quote($to));
    }

    /**
     * Ends every other login session on a database, except the given backends (the recovery's own); returns
     * how many were signalled. A superuser's session cannot be ended by this role and is left alone (the
     * caller sees it in sessionCount()); autovacuum has no login and is ended by the rename itself.
     *
     * @param  list<int>  $except
     */
    public function terminateSessions(string $name, array $except = []): int
    {
        return count($this->adminDb()->select(
            'SELECT pg_terminate_backend(a.pid) AS ended FROM pg_stat_activity a JOIN pg_roles r ON r.oid = a.usesysid
             WHERE a.datname = ? AND a.pid <> pg_backend_pid() AND NOT r.rolsuper AND a.pid <> ALL (?::int[])',
            [$this->name($name), self::intArray($except)],
        ));
    }

    /**
     * Login sessions still connected to a database, except the given backends.
     *
     * @param  list<int>  $except
     */
    public function sessionCount(string $name, array $except = []): int
    {
        return (int) $this->adminDb()->selectOne(
            'SELECT count(*) AS n FROM pg_stat_activity WHERE datname = ? AND usesysid IS NOT NULL AND pid <> pg_backend_pid() AND pid <> ALL (?::int[])',
            [$this->name($name), self::intArray($except)],
        )->n;
    }

    /**
     * Transactions open on a database in sessions of the given login roles, except the given backends.
     * A transaction holds the lock on its own virtual transaction id from its first statement to its end,
     * and pg_locks and the database and user of pg_stat_activity are readable by every role, so this sees
     * the app's transactions without the right to read their queries.
     *
     * @param  list<string>  $roles
     * @param  list<int>  $except
     */
    public function openTransactions(string $name, array $roles, array $except = []): int
    {
        return (int) $this->adminDb()->selectOne(<<<'SQL'
            SELECT count(DISTINCT a.pid) AS n FROM pg_stat_activity a
            JOIN pg_locks l ON l.pid = a.pid AND l.locktype = 'virtualxid' AND l.granted
            WHERE a.datname = ? AND a.usename = ANY (?::text[]) AND a.pid <> ALL (?::int[])
            SQL, [$this->name($name), '{'.implode(',', array_map($this->name(...), $roles)).'}', self::intArray($except)])->n;
    }

    /** The oid of a database, which a rename keeps: it tells two databases apart whatever their names are. */
    public function oid(string $name): ?int
    {
        $row = $this->adminDb()->selectOne('SELECT oid::bigint AS oid FROM pg_database WHERE datname = ?', [$this->name($name)]);

        return $row === null ? null : (int) $row->oid;
    }

    /** Drops a temporary database of a recovery, and nothing else. */
    public function dropTemp(string $name): void
    {
        $this->assertTemp($name);
        DB::purge(self::TARGET);
        $this->adminDb()->unprepared('DROP DATABASE IF EXISTS '.$this->quote($name).' WITH (FORCE)');
    }

    /** Whether $name is a temporary database of a recovery of the live database. */
    public function isTemp(string $name): bool
    {
        return preg_match('/^'.preg_quote($this->live(), '/').'_r_\d{14}$/', $name) === 1;
    }

    /** Registers and returns the connection to one database as the recovery login, acting as the owner role. */
    public function target(string $database): string
    {
        $base = (array) config('database.connections.'.$this->admin);
        config(['database.connections.'.self::TARGET => array_merge($base, [
            'database' => $this->name($database),
            'server_options' => [...($base['server_options'] ?? []), 'role' => $this->roles->owner],
        ])]);
        DB::purge(self::TARGET);

        return self::TARGET;
    }

    public function forgetTarget(): void
    {
        DB::purge(self::TARGET);
    }

    /**
     * Statements a dump of this application never holds and which would let a restore act as another role
     * (KASIR-NEW-08, KASIR-F17-102): changing the role or the session user, by command or through set_config,
     * managing roles, granting role membership, ALTER SYSTEM and COPY to or from a program.
     */
    private const FORBIDDEN_SQL = [
        '/\b(?:SET|RESET)\s+(?:SESSION\s+|LOCAL\s+)?ROLE\b/i',
        '/\bSESSION\s+AUTHORIZATION\b/i',
        '/\b(?:CREATE|ALTER|DROP)\s+(?:ROLE|USER|GROUP)\b/i',
        '/^GRANT\b(?!.*\bON\b)/i',
        '/\bALTER\s+SYSTEM\b/i',
        '/\bCOPY\b.*\b(?:FROM|TO)\s+PROGRAM\b/i',
    ];

    /**
     * Renders the dump as the SQL pg_restore would run and refuses it when a statement outside the COPY data matches
     * FORBIDDEN_SQL (KASIR-NEW-08), before anything reaches a database. The script is removed afterwards.
     */
    public function checkScript(string $dump): void
    {
        $script = $dump.'.check.sql';
        try {
            $process = Pg::run([Pg::binary('pg_restore'), '--no-owner', '--file='.$script, $dump]);
            if (! $process->isSuccessful()) {
                throw new RecoveryFailure(RecoveryFailure::RESTORE_FAILED, 'pg_restore script exit '.$process->getExitCode().': '.Pg::sanitize($process->getErrorOutput()));
            }
            $line = self::forbiddenLine($script);
            if ($line !== null) {
                throw new RecoveryFailure(RecoveryFailure::SCRIPT_REFUSED, "script line {$line}");
            }
        } finally {
            if (is_file($script)) {
                unlink($script);
            }
        }
    }

    /**
     * The starting line of the first statement in a restore script, outside COPY data, that violates
     * FORBIDDEN_SQL or restricted set_config targets, or null (KASIR-NEW-08, KASIR-F17-102).
     *
     * Note: dynamic PL/pgSQL EXECUTE inside signed functions is guarded by package HMAC signatures
     * (and owner origin confirmation for unsigned packages).
     */
    public static function forbiddenLine(string $script): ?int
    {
        $in = fopen($script, 'rb');
        if ($in === false) {
            throw new RecoveryFailure(RecoveryFailure::RESTORE_FAILED, 'restore script unreadable');
        }
        try {
            $copying = false;
            $blockCommentDepth = 0;
            $inSingleQuote = false;
            $inEscapeQuote = false;
            $dollarTag = null;
            $stmt = '';
            $stmtLine = null;

            for ($n = 1; ($rawLine = fgets($in)) !== false; $n++) {
                $line = rtrim($rawLine, "\r\n");
                if ($copying) {
                    $copying = $line !== '\\.';

                    continue;
                }

                $pendingCopy = false;
                $len = strlen($line);
                for ($i = 0; $i < $len; $i++) {
                    $ch = $line[$i];

                    if ($blockCommentDepth > 0) {
                        if ($ch === '/' && $i + 1 < $len && $line[$i + 1] === '*') {
                            $blockCommentDepth++;
                            $i++;
                        } elseif ($ch === '*' && $i + 1 < $len && $line[$i + 1] === '/') {
                            $blockCommentDepth--;
                            $i++;
                            if ($blockCommentDepth === 0 && $stmt !== '') {
                                $stmt .= ' ';
                            }
                        }

                        continue;
                    }

                    if ($dollarTag !== null) {
                        $tagLen = strlen($dollarTag);
                        if ($ch === '$' && substr($line, $i, $tagLen) === $dollarTag) {
                            $stmt .= $dollarTag;
                            $i += $tagLen - 1;
                            $dollarTag = null;
                        } else {
                            $stmt .= $ch;
                        }

                        continue;
                    }

                    if ($inSingleQuote) {
                        $stmt .= $ch;
                        if ($inEscapeQuote && $ch === '\\' && $i + 1 < $len) {
                            $stmt .= $line[$i + 1];
                            $i++;
                        } elseif ($ch === "'") {
                            if ($i + 1 < $len && $line[$i + 1] === "'") {
                                $stmt .= "'";
                                $i++;
                            } else {
                                $inSingleQuote = false;
                                $inEscapeQuote = false;
                            }
                        }

                        continue;
                    }

                    if ($ch === '-' && $i + 1 < $len && $line[$i + 1] === '-') {
                        break;
                    }

                    if ($ch === '/' && $i + 1 < $len && $line[$i + 1] === '*') {
                        $blockCommentDepth = 1;
                        $i++;

                        continue;
                    }

                    if ($ch === "'") {
                        if ($stmtLine === null) {
                            $stmtLine = $n;
                        }
                        $prev = $stmt !== '' ? substr($stmt, -1) : '';
                        $beforePrev = strlen($stmt) > 1 ? substr($stmt, -2, 1) : '';
                        $inEscapeQuote = ($prev === 'E' || $prev === 'e') && ($beforePrev === '' || preg_match('/[A-Za-z0-9_]/', $beforePrev) !== 1);
                        $inSingleQuote = true;
                        $stmt .= "'";

                        continue;
                    }

                    if ($ch === '$' && preg_match('/^\$(?:[A-Za-z_][A-Za-z0-9_]*)?\$/', substr($line, $i), $m) === 1) {
                        if ($stmtLine === null) {
                            $stmtLine = $n;
                        }
                        $dollarTag = $m[0];
                        $stmt .= $dollarTag;
                        $i += strlen($dollarTag) - 1;

                        continue;
                    }

                    if ($ch === ';') {
                        if (trim($stmt) !== '') {
                            if (self::isForbiddenStatement($stmt)) {
                                return $stmtLine ?? $n;
                            }
                            if (preg_match('/^\s*COPY\s+.+\s+FROM\s+stdin\s*$/is', $stmt) === 1) {
                                $pendingCopy = true;
                            }
                        }
                        $stmt = '';
                        $stmtLine = null;

                        continue;
                    }

                    if ($stmtLine === null && ! ctype_space($ch)) {
                        $stmtLine = $n;
                    }
                    $stmt .= $ch;
                }

                if ($stmt !== '' && ! $inSingleQuote && $dollarTag === null && $blockCommentDepth === 0) {
                    $stmt .= ' ';
                }
                if ($pendingCopy) {
                    $copying = true;
                }
            }

            if (trim($stmt) !== '' && self::isForbiddenStatement($stmt)) {
                return $stmtLine;
            }

            return null;
        } finally {
            fclose($in);
        }
    }

    private static function isForbiddenStatement(string $stmt): bool
    {
        if (self::hasForbiddenSetConfig($stmt)) {
            return true;
        }

        $kw = trim((string) preg_replace('/\s+/', ' ', self::stripQuotedLiterals($stmt)));
        if ($kw === '') {
            return false;
        }

        foreach (self::FORBIDDEN_SQL as $pattern) {
            if (preg_match($pattern, $kw) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Checks every set_config(...) call in a comment-free statement, resolving concatenated or dollar-quoted literals. */
    private static function hasForbiddenSetConfig(string $stmt): bool
    {
        if (! preg_match_all('/\bset_config\s*\(/i', $stmt, $matches, PREG_OFFSET_CAPTURE)) {
            return false;
        }

        foreach ($matches[0] as $match) {
            $start = $match[1] + strlen($match[0]);
            $arg = self::firstCallArgument($stmt, $start);
            if ($arg === null) {
                return true;
            }
            $name = self::decodeSqlStringExpr($arg);
            if ($name === null || in_array(strtolower($name), ['role', 'session_authorization'], true)) {
                return true;
            }
        }

        return false;
    }

    private static function firstCallArgument(string $sql, int $offset): ?string
    {
        $len = strlen($sql);
        $depth = 1;
        $inSingle = false;
        $inEscape = false;
        $dollarTag = null;
        $buf = '';

        for ($i = $offset; $i < $len; $i++) {
            $ch = $sql[$i];
            if ($dollarTag !== null) {
                $tagLen = strlen($dollarTag);
                if ($ch === '$' && substr($sql, $i, $tagLen) === $dollarTag) {
                    $buf .= $dollarTag;
                    $i += $tagLen - 1;
                    $dollarTag = null;
                } else {
                    $buf .= $ch;
                }

                continue;
            }
            if ($inSingle) {
                $buf .= $ch;
                if ($inEscape && $ch === '\\' && $i + 1 < $len) {
                    $buf .= $sql[$i + 1];
                    $i++;
                } elseif ($ch === "'") {
                    if ($i + 1 < $len && $sql[$i + 1] === "'") {
                        $buf .= "'";
                        $i++;
                    } else {
                        $inSingle = false;
                        $inEscape = false;
                    }
                }

                continue;
            }
            if ($ch === "'") {
                $prev = $buf !== '' ? substr($buf, -1) : '';
                $beforePrev = strlen($buf) > 1 ? substr($buf, -2, 1) : '';
                $inEscape = ($prev === 'E' || $prev === 'e') && ($beforePrev === '' || preg_match('/[A-Za-z0-9_]/', $beforePrev) !== 1);
                $inSingle = true;
                $buf .= "'";

                continue;
            }
            if ($ch === '$' && preg_match('/^\$(?:[A-Za-z_][A-Za-z0-9_]*)?\$/', substr($sql, $i), $m) === 1) {
                $dollarTag = $m[0];
                $buf .= $dollarTag;
                $i += strlen($dollarTag) - 1;

                continue;
            }
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    return null;
                }
            } elseif ($ch === ',' && $depth === 1) {
                return $buf;
            }
            $buf .= $ch;
        }

        return null;
    }

    private static function decodeSqlStringExpr(string $expr): ?string
    {
        $parts = self::splitConcatenation($expr);
        if ($parts === null) {
            return null;
        }

        $out = '';
        foreach ($parts as $part) {
            $part = trim($part);
            if (preg_match('/^E?\'(.*)\'$/is', $part, $m) === 1) {
                $inner = str_replace("''", "'", $m[1]);
                if (str_starts_with(strtoupper($part), 'E')) {
                    $inner = stripcslashes($inner);
                }
                $out .= $inner;
            } elseif (preg_match('/^\$([A-Za-z_][A-Za-z0-9_]*)?\$(.*)\$\1\$$/s', $part, $m) === 1) {
                $out .= $m[2];
            } else {
                return null;
            }
        }

        return $out;
    }

    /** @return list<string>|null */
    private static function splitConcatenation(string $expr): ?array
    {
        $len = strlen($expr);
        $parts = [];
        $buf = '';
        $inSingle = false;
        $inEscape = false;
        $dollarTag = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $expr[$i];
            if ($dollarTag !== null) {
                $tagLen = strlen($dollarTag);
                if ($ch === '$' && substr($expr, $i, $tagLen) === $dollarTag) {
                    $buf .= $dollarTag;
                    $i += $tagLen - 1;
                    $dollarTag = null;
                } else {
                    $buf .= $ch;
                }

                continue;
            }
            if ($inSingle) {
                $buf .= $ch;
                if ($inEscape && $ch === '\\' && $i + 1 < $len) {
                    $buf .= $expr[$i + 1];
                    $i++;
                } elseif ($ch === "'") {
                    if ($i + 1 < $len && $expr[$i + 1] === "'") {
                        $buf .= "'";
                        $i++;
                    } else {
                        $inSingle = false;
                        $inEscape = false;
                    }
                }

                continue;
            }
            if ($ch === "'") {
                $prev = $buf !== '' ? substr($buf, -1) : '';
                $beforePrev = strlen($buf) > 1 ? substr($buf, -2, 1) : '';
                $inEscape = ($prev === 'E' || $prev === 'e') && ($beforePrev === '' || preg_match('/[A-Za-z0-9_]/', $beforePrev) !== 1);
                $inSingle = true;
                $buf .= "'";

                continue;
            }
            if ($ch === '$' && preg_match('/^\$(?:[A-Za-z_][A-Za-z0-9_]*)?\$/', substr($expr, $i), $m) === 1) {
                $dollarTag = $m[0];
                $buf .= $dollarTag;
                $i += strlen($dollarTag) - 1;

                continue;
            }
            if ($ch === '|' && $i + 1 < $len && $expr[$i + 1] === '|') {
                $parts[] = $buf;
                $buf = '';
                $i++;

                continue;
            }
            $buf .= $ch;
        }

        if ($inSingle || $dollarTag !== null) {
            return null;
        }
        $parts[] = $buf;

        return $parts;
    }

    private static function stripQuotedLiterals(string $sql): string
    {
        $len = strlen($sql);
        $out = '';
        $inSingle = false;
        $inDouble = false;
        $inEscape = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            if ($inSingle) {
                if ($inEscape && $ch === '\\' && $i + 1 < $len) {
                    $i++;
                } elseif ($ch === "'") {
                    if ($i + 1 < $len && $sql[$i + 1] === "'") {
                        $i++;
                    } else {
                        $inSingle = false;
                        $inEscape = false;
                        $out .= "''";
                    }
                }

                continue;
            }
            if ($inDouble) {
                if ($ch === '"') {
                    if ($i + 1 < $len && $sql[$i + 1] === '"') {
                        $i++;
                    } else {
                        $inDouble = false;
                        $out .= '""';
                    }
                }

                continue;
            }
            if ($ch === "'") {
                $prev = $out !== '' ? substr($out, -1) : '';
                $beforePrev = strlen($out) > 1 ? substr($out, -2, 1) : '';
                $inEscape = ($prev === 'E' || $prev === 'e') && ($beforePrev === '' || preg_match('/[A-Za-z0-9_]/', $beforePrev) !== 1);
                $inSingle = true;

                continue;
            }
            if ($ch === '"') {
                $inDouble = true;

                continue;
            }
            $out .= $ch;
        }

        return $out;
    }

    /** pg_restore of a custom-format dump into $database; any error stops it (docs/09 §9 step 8). */
    public function restore(string $database, string $dump, ?\Closure $tick = null): void
    {
        $config = Pg::connectionConfig($this->target($database));
        $process = Pg::run([
            Pg::binary('pg_restore'), '--exit-on-error', '--no-owner', '--no-password',
            '--role='.$this->roles->owner, '--dbname='.$this->name($database), $dump,
        ], Pg::environment($config), $tick);
        if (! $process->isSuccessful()) {
            throw new RecoveryFailure(RecoveryFailure::RESTORE_FAILED, 'pg_restore exit '.$process->getExitCode().': '.Pg::sanitize($process->getErrorOutput(), $config));
        }
    }

    /** A database URL for kasir:integrity --db-url, from a connection's login. Never printed or logged. */
    public function url(string $connection): string
    {
        $c = DB::connection($connection)->getConfig();

        return sprintf(
            'pgsql://%s:%s@%s:%s/%s?sslmode=%s',
            rawurlencode((string) ($c['username'] ?? '')), rawurlencode((string) ($c['password'] ?? '')),
            $c['host'], $c['port'] ?? '5432', rawurlencode((string) $c['database']), rawurlencode((string) ($c['sslmode'] ?? 'prefer')),
        );
    }

    private function adminDb(): ConnectionInterface
    {
        return DB::connection($this->admin);
    }

    private function assertTemp(string $name): void
    {
        if (! $this->isTemp($name)) {
            throw new \LogicException("{$name} is not a temporary database of a recovery.");
        }
    }

    private function name(string $name): string
    {
        if (preg_match(self::IDENTIFIER, $name) !== 1) {
            throw new \InvalidArgumentException("'{$name}' is not a plain lowercase identifier.");
        }

        return $name;
    }

    private function quote(string $name): string
    {
        return '"'.$this->name($name).'"';
    }

    /** @param  list<int>  $values */
    private static function intArray(array $values): string
    {
        return '{'.implode(',', array_map('intval', $values)).'}';
    }

    private function literal(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }
}
