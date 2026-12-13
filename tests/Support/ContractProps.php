<?php

namespace Tests\Support;

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Http\Request;

/**
 * contracts/props/ (COMMON-GAP-002): the props schema of every Inertia page, recorded from real responses on the
 * synthetic preview dataset. One file per page component (contracts/props/<component>.json) holds the shape of the
 * page's own props; the shared props (HandleInertiaRequests::share) sit in contracts/props/_shared.json.
 *
 * A shape is: a type name ("int", "float", "string", "bool", "null", or several joined with "|"), an object
 * ({key: shape}; a key seen in only some responses ends with "?"), a list ([item shape], or [] when every list was
 * empty), or a map {"*": value shape} for objects keyed by ids, dates or codes. FT-CONTRACT-03 regenerates the files
 * and fails when a page's props and its contract differ.
 *
 * Regenerate: KASIR_WRITE_CONTRACTS=1 php artisan test --filter=FT-CONTRACT-03
 */
final class ContractProps
{
    public const DIR = 'contracts/props';

    /** @return list<string> */
    public static function sharedKeys(): array
    {
        $keys = array_keys((new HandleInertiaRequests)->share(Request::create('/')));
        sort($keys);

        return $keys;
    }

    /**
     * The shape of one or more observed values, merged.
     */
    public static function shape(mixed ...$values): mixed
    {
        $shape = '__none';
        foreach ($values as $value) {
            $shape = self::merge($shape, self::of($value));
        }

        return $shape === '__none' ? [] : $shape;
    }

    /**
     * The shape of one page component over several responses: the page's own props. A shared key is left out when
     * its value fits the shared shape; a page that overrides it (admin/outlet's outlet) keeps its own.
     *
     * @param  list<array<string, mixed>>  $responses  the props of each response
     * @param  array<string, mixed>  $shared  the shape of the shared props
     */
    public static function page(array $responses, array $shared): mixed
    {
        return self::shape(...array_map(function (array $props) use ($shared) {
            foreach ($shared as $key => $shape) {
                $key = rtrim($key, '?');
                if (array_key_exists($key, $props) && self::text(self::merge($shape, self::of($props[$key]))) === self::text($shape)) {
                    unset($props[$key]);
                }
            }

            return $props;
        }, $responses));
    }

    public static function path(string $component): string
    {
        return base_path(self::DIR.'/'.$component.'.json');
    }

    public static function text(mixed $shape): string
    {
        return json_encode(self::sorted($shape), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    }

    /** Writes the file when KASIR_WRITE_CONTRACTS is set; returns [committed text, generated text]. */
    public static function compare(string $component, mixed $shape): array
    {
        $text = self::text($shape);
        $file = self::path($component);
        if (env('KASIR_WRITE_CONTRACTS')) {
            if (! is_dir(dirname($file))) {
                mkdir(dirname($file), 0755, true);
            }
            file_put_contents($file, $text);
        }

        return [is_file($file) ? (string) file_get_contents($file) : '', $text];
    }

    private static function of(mixed $value): mixed
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'bool',
            is_int($value) => 'int',
            is_float($value) => 'float',
            is_string($value) => 'string',
            $value instanceof \JsonSerializable => self::of($value->jsonSerialize()),
            is_object($value) => self::of(json_decode((string) json_encode($value), true)),
            $value === [] => [],
            array_is_list($value) => [self::shape(...$value)],
            self::isMap($value) => ['*' => self::shape(...array_values($value))],
            default => array_map(fn ($v) => self::of($v), $value),
        };
    }

    /** Objects keyed by data (ids, dates, codes) rather than by field names. */
    private static function isMap(array $value): bool
    {
        foreach (array_keys($value) as $key) {
            if (! (is_int($key) || preg_match('/^(\d+|\d{4}-\d{2}(-\d{2})?([T ][\d:]+)?|[A-Z0-9_]+-[A-Z0-9_.-]+)$/', $key) === 1)) {
                return false;
            }
        }

        return true;
    }

    private static function merge(mixed $a, mixed $b): mixed
    {
        if ($a === '__none') {
            return $b;
        }
        if (is_array($a) && isset($a['__nullable'])) {
            return $b === 'null' ? $a : self::nullable(self::merge($a['__shape'], $b));
        }
        if (is_array($b) && isset($b['__nullable'])) {
            return $a === 'null' ? $b : self::nullable(self::merge($a, $b['__shape']));
        }
        $aType = self::kind($a);
        $bType = self::kind($b);
        if ($aType === 'empty' && in_array($bType, ['list', 'map', 'object', 'empty'], true)) {
            return $b;
        }
        if ($bType === 'empty' && in_array($aType, ['list', 'map', 'object'], true)) {
            return $a;
        }
        if ($aType === 'list' && $bType === 'list') {
            return [self::merge($a[0], $b[0])];
        }
        if ($aType === 'map' && $bType === 'map') {
            return ['*' => self::merge($a['*'], $b['*'])];
        }
        if ($aType === 'object' && $bType === 'object') {
            $out = [];
            $keys = array_unique([...array_map(fn ($k) => rtrim((string) $k, '?'), array_keys($a)), ...array_map(fn ($k) => rtrim((string) $k, '?'), array_keys($b))]);
            foreach ($keys as $key) {
                [$inA, $va] = self::entry($a, $key);
                [$inB, $vb] = self::entry($b, $key);
                $optional = ! ($inA === 'yes' && $inB === 'yes');
                $merged = $va === '__none' ? $vb : ($vb === '__none' ? $va : self::merge($va, $vb));
                $out[$key.($optional ? '?' : '')] = $merged;
            }

            return $out;
        }
        if (is_string($a) && is_string($b)) {
            $types = array_unique([...explode('|', $a), ...explode('|', $b)]);
            sort($types);

            return implode('|', $types);
        }
        // A value that is sometimes null and sometimes structured: the structure, nullable.
        if (is_string($a) && $a === 'null') {
            return self::nullable($b);
        }
        if (is_string($b) && $b === 'null') {
            return self::nullable($a);
        }

        return ['__oneOf' => [self::sorted($a), self::sorted($b)]];
    }

    private static function nullable(mixed $shape): mixed
    {
        return is_array($shape) && ! isset($shape['__nullable']) ? ['__nullable' => true, '__shape' => $shape] : $shape;
    }

    /** @return array{0: string, 1: mixed} */
    private static function entry(array $object, string $key): array
    {
        if (array_key_exists($key, $object)) {
            return ['yes', $object[$key]];
        }
        if (array_key_exists($key.'?', $object)) {
            return ['optional', $object[$key.'?']];
        }

        return ['no', '__none'];
    }

    private static function kind(mixed $shape): string
    {
        return match (true) {
            is_string($shape) => 'scalar',
            $shape === [] => 'empty',
            isset($shape['__nullable']) || isset($shape['__oneOf']) => 'special',
            array_is_list($shape) => 'list',
            array_keys($shape) === ['*'] => 'map',
            default => 'object',
        };
    }

    private static function sorted(mixed $shape): mixed
    {
        if (! is_array($shape)) {
            return $shape;
        }
        if (! array_is_list($shape)) {
            ksort($shape);
        }

        return $shape === [] ? [] : array_map(fn ($v) => self::sorted($v), $shape);
    }
}
