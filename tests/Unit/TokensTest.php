<?php

/*
 * UT-TOKENS-01 (docs/06 §3): resources/css/tokens.css equals the shared token table of
 * COMMON-STANDARD §6.3 and the §7 motion tokens; resources/css/brand.css equals the Kasir Latansa
 * (Warm Bronze) column. Both are parsed from COMMON-STANDARD.md. No other stylesheet or component
 * defines a colour value.
 */

function standardSection(string $start, string $end): string
{
    $md = (string) file_get_contents(base_path('COMMON-STANDARD.md'));
    $from = strpos($md, $start);
    expect($from)->not->toBeFalse("section $start missing");

    return substr($md, $from, strpos($md, $end, $from) - $from);
}

/** @return list<list<string>> table rows (cells) under the bold caption */
function tableAfter(string $section, string $caption): array
{
    $rest = substr($section, (int) strpos($section, $caption));
    $rows = [];
    foreach (explode("\n", $rest) as $i => $line) {
        if (! str_starts_with($line, '|')) {
            if ($rows !== [] || $i > 3) {
                break;
            }

            continue;
        }
        $cells = array_map('trim', explode('|', trim($line, '| ')));
        if (! preg_match('/^-+$/', $cells[0])) {
            $rows[] = $cells;
        }
    }
    array_shift($rows); // header

    return $rows;
}

/** @return array<string, string> custom properties declared in a :root block */
function cssVars(string $file): array
{
    preg_match_all('/(--[a-z0-9-]+)\s*:\s*([^;]+);/', (string) file_get_contents(base_path($file)), $m, PREG_SET_ORDER);

    return collect($m)->mapWithKeys(fn ($x) => [$x[1] => strtolower(trim($x[2]))])->all();
}

/** Map variable groups ("a / b; c / d") positionally onto the hex values of a cell. */
function mapGroups(string $vars, string $values): array
{
    preg_match_all('/`(#[0-9A-Fa-f]{6})`/', $values, $hex);
    $map = [];
    foreach (explode(';', $vars) as $group) {
        $previous = null;
        foreach (explode(' / ', $group) as $i => $part) {
            preg_match_all('/`(--[a-z0-9-]+)`/', $part, $names);
            $names = $names[1];
            if ($names === [] && trim($part) === 'foreground' && $previous) {
                $names = ["$previous-foreground"];
            }
            foreach ($names as $name) {
                $map[$name] = strtolower($hex[1][$i] ?? $hex[1][0]);
            }
            $previous = $names[0] ?? $previous;
        }
    }

    return $map;
}

describe('UT-TOKENS-01', function () {
    it('keeps the shared and brand headers of COMMON-STANDARD 1.4.1', function () {
        expect(strtok((string) file_get_contents(base_path('resources/css/tokens.css')), "\n"))
            ->toBe('/* COMMON-STANDARD 1.4.1 §6.3, §7 (shared) */');
        expect(strtok((string) file_get_contents(base_path('resources/css/brand.css')), "\n"))
            ->toBe('/* COMMON-STANDARD 1.4.1 §6.3 brand: Kasir Latansa (Latansa Warm Bronze) */');
    });

    it('matches the shared token table', function () {
        $section = standardSection('### 6.3 Tokens', '### 6.4');
        $expected = [];
        foreach (tableAfter($section, '**Shared tokens**') as $row) {
            $expected += mapGroups($row[0], $row[1]);
        }
        // "*-foreground of neutral surfaces" in the foreground row.
        $expected['--card-foreground'] = $expected['--popover-foreground'] = $expected['--foreground'];

        $actual = array_filter(cssVars('resources/css/tokens.css'), fn ($v) => str_starts_with($v, '#'));
        expect($expected)->toHaveCount(22);
        ksort($expected);
        ksort($actual);
        expect($actual)->toBe($expected);
    });

    it('matches the Kasir Latansa column of the brand tokens', function () {
        $section = standardSection('### 6.3 Tokens', '### 6.4');
        $expected = [];
        foreach (tableAfter($section, '**Brand tokens**') as $row) {
            $expected += mapGroups($row[0], $row[2]);
        }
        $actual = cssVars('resources/css/brand.css');
        ksort($expected);
        ksort($actual);
        expect($expected['--primary'])->toBe('#714e33');
        expect($actual)->toBe($expected);
    });

    it('matches the motion tokens of §7', function () {
        $section = standardSection('## 7. Motion', '## 8.');
        $expected = [];
        foreach (tableAfter($section, '| Token |') as $row) {
            if (preg_match('/`(--[a-z-]+)`/', $row[0], $name)) {
                $expected[$name[1]] = preg_match('/`([^`]+)`/', $row[1], $v) ? $v[1] : str_replace(' ', '', $row[1]);
            }
        }
        $actual = array_intersect_key(cssVars('resources/css/tokens.css'), $expected);
        expect($expected)->toHaveCount(8);
        expect($actual)->toEqual($expected);
    });

    it('defines no colour value outside tokens.css and brand.css', function () {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('resources'), FilesystemIterator::SKIP_DOTS));
        $offenders = [];
        foreach ($files as $path => $file) {
            if (! preg_match('/\.(css|tsx?)$/', $path) || preg_match('#resources/css/(tokens|brand)\.css$#', $path)) {
                continue;
            }
            $code = preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents($path));
            if (preg_match('/#[0-9a-fA-F]{3,8}\b(?![-\w])|\b(?:rgba?|hsla?|oklch|oklab|lab|lch)\(/', $code, $m)) {
                $offenders[] = str_replace(base_path().'/', '', $path).': '.$m[0];
            }
        }
        expect($offenders)->toBe([]);
    });
});
