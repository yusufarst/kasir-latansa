<?php

use Illuminate\Support\Facades\Schedule;

/*
 * The one scheduled task runs schedule:run every minute (COMMON-STANDARD §3.6, §12.5; docs/02 §2).
 * app:backup-files (03:30 WIB) joins with VS11.
 */
Schedule::command('app:prune')->dailyAt('04:00')->timezone('Asia/Jakarta')->withoutOverlapping();
