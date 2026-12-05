<?php

namespace App\Support\Logging;

use Illuminate\Log\Logger;
use Monolog\LogRecord;

/** Adds the request ID to every log line (COMMON-STANDARD §3.6). */
class RequestIdTap
{
    public function __invoke(Logger $logger): void
    {
        $logger->getLogger()->pushProcessor(function (LogRecord $record): LogRecord {
            $id = app()->bound('request-id') ? app('request-id') : null;

            return $id ? $record->with(extra: [...$record->extra, 'request_id' => $id]) : $record;
        });
    }
}
