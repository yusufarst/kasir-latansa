<?php

namespace App\Support\Ops;

use PhpToken;

/**
 * Destructive migration scanner (docs/09 §5.1). Reads a migration file as PHP tokens, skips comments
 * and every `down()` method (a rollback never runs in production), and reports what the rest of the
 * class does that could lose data:
 *
 * - Schema builder calls: `drop*` (dropIfExists, dropColumn, dropColumns, dropConstrainedForeignId,
 *   dropAllTables…), `renameColumn`, `rename`, `truncate`, `delete`, `forceDelete` and `change`
 *   (a column change is an ALTER … TYPE).
 * - SQL text in any string: DROP, TRUNCATE, DELETE FROM, ALTER … TYPE, RENAME TO and RENAME COLUMN.
 *
 * Allowed on purpose, because they remove no data and the previous image keeps working: dropping an
 * index, a unique, a foreign key or a primary key (`dropIndex`, `dropUnique`, `dropForeign`,
 * `dropPrimary`, `dropSpatialIndex`, `dropFullText`), `renameIndex`, and `DROP INDEX`, `DROP CONSTRAINT`,
 * `DROP DEFAULT` and `DROP NOT NULL` in SQL. UPDATE is not flagged: a backfill is part of an additive
 * migration. Scanning every method except down() also covers helpers that up() calls.
 */
final class MigrationGuard
{
    /** Schema builder methods that remove no data. */
    private const ALLOWED_DROPS = ['dropindex', 'dropunique', 'dropforeign', 'dropprimary', 'dropspatialindex', 'dropfulltext'];

    private const FORBIDDEN_METHODS = ['rename', 'renamecolumn', 'truncate', 'delete', 'forcedelete', 'change'];

    /** @var array<string, string> rule => regex over the text of one string */
    private const SQL_RULES = [
        'DROP' => '/\bDROP\b(?!\s+(?:INDEX|CONSTRAINT|DEFAULT|NOT\s+NULL)\b)/i',
        'DELETE FROM' => '/\bDELETE\s+FROM\b/i',
        'ALTER … TYPE' => '/\bALTER\s+(?:COLUMN\s+)?(?:"[^"]+"|\w+)\s+(?:SET\s+DATA\s+)?TYPE\b/i',
        'RENAME' => '/\bRENAME\s+(?:TO|COLUMN)\b/i',
    ];

    /**
     * @param  iterable<string>  $paths  migration files
     * @return list<array{file: string, line: int, rule: string, detail: string}>
     */
    public function scan(iterable $paths): array
    {
        $findings = [];
        foreach ($paths as $path) {
            $code = @file_get_contents($path);
            if ($code === false) {
                $findings[] = ['file' => $path, 'line' => 0, 'rule' => 'UNREADABLE', 'detail' => 'The migration file cannot be read.'];

                continue;
            }
            array_push($findings, ...$this->scanSource($code, $path));
        }

        return $findings;
    }

    /** @return list<array{file: string, line: int, rule: string, detail: string}> */
    public function scanSource(string $code, string $file = ''): array
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize($code),
            fn (PhpToken $t) => ! $t->isIgnorable(),
        ));
        $skip = $this->downRanges($tokens);
        $findings = [];

        foreach ($tokens as $i => $token) {
            if ($this->inRanges($i, $skip)) {
                continue;
            }
            if ($token->is(T_STRING) && $this->isCall($tokens, $i)) {
                $name = strtolower($token->text);
                $forbidden = in_array($name, self::FORBIDDEN_METHODS, true)
                    || (str_starts_with($name, 'drop') && ! in_array($name, self::ALLOWED_DROPS, true));
                if ($forbidden) {
                    $findings[] = ['file' => $file, 'line' => $token->line, 'rule' => $token->text.'()', 'detail' => "The schema call {$token->text}() can lose data."];
                }
            } elseif ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                $rules = array_keys(array_filter(self::SQL_RULES, fn (string $regex) => preg_match($regex, $token->text) === 1));
                if ($this->hasTruncateStatement($token->text)) {
                    $rules[] = 'TRUNCATE';
                }
                foreach ($rules as $rule) {
                    $findings[] = ['file' => $file, 'line' => $token->line, 'rule' => $rule, 'detail' => 'SQL text contains '.$rule.': '.$this->excerpt($token->text)];
                }
            }
        }

        return $findings;
    }

    /**
     * TRUNCATE as a statement. The word also appears in a trigger definition (`BEFORE TRUNCATE ON …`, the
     * append-only guards) and as a quoted value (`TG_OP = 'TRUNCATE'`), which truncate nothing.
     */
    private function hasTruncateStatement(string $sql): bool
    {
        if (preg_match_all('/\bTRUNCATE\b/i', $sql, $matches, PREG_OFFSET_CAPTURE) === 0) {
            return false;
        }
        foreach ($matches[0] as [, $offset]) {
            $before = substr($sql, 0, $offset);
            $after = substr($sql, $offset + strlen('TRUNCATE'), 1);
            if (preg_match('/[\'"]$/', $before) === 1 && ($after === "'" || $after === '"')) {
                continue;
            }
            if (preg_match('/\b(\w+)\s*$/', $before, $word) === 1 && in_array(strtolower($word[1]), ['before', 'after', 'or'], true)) {
                continue;
            }

            return true;
        }

        return false;
    }

    /** A method call or static call: `->name(` or `::name(`. */
    private function isCall(array $tokens, int $i): bool
    {
        $before = $tokens[$i - 1] ?? null;
        $after = $tokens[$i + 1] ?? null;

        return $before !== null && $after !== null
            && $before->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])
            && $after->text === '(';
    }

    /**
     * Token index ranges of every `function down` body.
     *
     * @param  list<PhpToken>  $tokens
     * @return list<array{int, int}>
     */
    private function downRanges(array $tokens): array
    {
        $ranges = [];
        foreach ($tokens as $i => $token) {
            if (! $token->is(T_FUNCTION) || strtolower($tokens[$i + 1]->text ?? '') !== 'down') {
                continue;
            }
            $depth = 0;
            $started = false;
            for ($j = $i + 2; $j < count($tokens); $j++) {
                $t = $tokens[$j];
                if ($t->text === '{' || $t->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                    $depth++;
                    $started = true;
                } elseif ($t->text === '}') {
                    $depth--;
                }
                if ($started && $depth === 0) {
                    $ranges[] = [$i, $j];
                    break;
                }
            }
        }

        return $ranges;
    }

    /** @param  list<array{int, int}>  $ranges */
    private function inRanges(int $i, array $ranges): bool
    {
        foreach ($ranges as [$from, $to]) {
            if ($i >= $from && $i <= $to) {
                return true;
            }
        }

        return false;
    }

    private function excerpt(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $text));

        return mb_strlen($text) > 80 ? mb_substr($text, 0, 77).'...' : $text;
    }
}
