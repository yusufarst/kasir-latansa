<?php

namespace App\Support\Backup\Recovery;

/**
 * Thrown by RecoveryFaults to stand for the worker process dying (test suite only). The recovery lets
 * it through untouched: no undo, no cleanup, no state change, as a killed process would.
 */
final class SimulatedCrash extends \RuntimeException {}
