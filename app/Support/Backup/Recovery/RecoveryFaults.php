<?php

namespace App\Support\Backup\Recovery;

/**
 * Failure injection for the recovery's failure-path tests (docs/09 §12, FT-RECOVERY-02). The recovery
 * calls check() at its critical points; nothing is ever armed outside the test suite, where check() is
 * an array lookup. arm() refuses to run unless the app runs its unit tests, so a production process can
 * never inject a fault, whatever its configuration says.
 *
 * A fault either fails the operation (a RuntimeException, as a refused rename or a lost connection
 * would) or simulates the worker dying at that point (SimulatedCrash): the recovery then neither undoes
 * nor finishes anything, exactly as a killed process would leave it, and the next worker must cope.
 */
final class RecoveryFaults
{
    /** @var array<string, array{mode: string, skip: int, times: int}> */
    private static array $armed = [];

    /** @var array<string, \Closure(): void> */
    private static array $hooks = [];

    /**
     * Runs $hook once, the first time the recovery reaches $point: what another process would do at that
     * moment (end a session, change the live database).
     */
    public static function on(string $point, \Closure $hook): void
    {
        if (! app()->runningUnitTests()) {
            throw new \LogicException('Recovery hooks can only be set by the test suite.');
        }
        self::$hooks[$point] = $hook;
    }

    /**
     * @param  string  $point  e.g. `switch.rename_temp`, `files.move`, `undo.rename_prev`
     * @param  int  $skip  calls that pass before the fault fires
     * @param  int  $times  how many calls fail once it fires (PHP_INT_MAX: every one)
     */
    public static function arm(string $point, string $mode = 'fail', int $skip = 0, int $times = 1): void
    {
        if (! app()->runningUnitTests()) {
            throw new \LogicException('Recovery faults can only be armed by the test suite.');
        }
        if (! in_array($mode, ['fail', 'crash'], true)) {
            throw new \InvalidArgumentException("Unknown fault mode {$mode}.");
        }
        self::$armed[$point] = ['mode' => $mode, 'skip' => $skip, 'times' => $times];
    }

    public static function disarm(?string $point = null): void
    {
        if ($point === null) {
            self::$armed = [];
            self::$hooks = [];
        } else {
            unset(self::$armed[$point], self::$hooks[$point]);
        }
    }

    public static function check(string $point): void
    {
        if (isset(self::$hooks[$point])) {
            $hook = self::$hooks[$point];
            unset(self::$hooks[$point]);
            $hook();
        }
        if (! isset(self::$armed[$point])) {
            return;
        }
        $fault = &self::$armed[$point];
        if ($fault['skip'] > 0) {
            $fault['skip']--;

            return;
        }
        if ($fault['times'] <= 0) {
            return;
        }
        $fault['times']--;
        if ($fault['mode'] === 'crash') {
            throw new SimulatedCrash("simulated worker crash at {$point}");
        }

        throw new \RuntimeException("injected fault at {$point}");
    }
}
