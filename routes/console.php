<?php

use Illuminate\Support\Facades\Schedule;

/*
 * The one scheduled task runs schedule:run every minute (COMMON-STANDARD §3.6, §12.5; docs/02 §2).
 * Files are copied after both apps' database backups (Latansa Jogja 03:00, Kasir 03:30 WIB), then pruned.
 */
Schedule::command('app:backup-files')->dailyAt('03:30')->timezone('Asia/Jakarta')->withoutOverlapping(120);
Schedule::command('app:prune')->dailyAt('04:00')->timezone('Asia/Jakarta')->withoutOverlapping();
