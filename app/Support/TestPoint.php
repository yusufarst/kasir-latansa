<?php

namespace App\Support;

use Closure;
use LogicException;

/**
 * Interleaving points for the concurrency tests (docs/06 §2): code calls reach() at a moment where another
 * transaction committing would matter, and a test runs what that other process would do there. Outside the
 * test suite nothing can be registered, so reach() is an array lookup that finds nothing.
 */
final class TestPoint
{
    /** @var array<string, Closure(): void> */
    private static array $hooks = [];

    /** Runs $hook once, the first time the code reaches $point. */
    public static function on(string $point, Closure $hook): void
    {
        if (! app()->runningUnitTests()) {
            throw new LogicException('Test points can only be set by the test suite.');
        }
        self::$hooks[$point] = $hook;
    }

    public static function reach(string $point): void
    {
        if (! isset(self::$hooks[$point])) {
            return;
        }
        $hook = self::$hooks[$point];
        unset(self::$hooks[$point]);
        $hook();
    }

    public static function clear(): void
    {
        self::$hooks = [];
    }
}
