<?php

namespace App\Support\Reports;

/** A CSV cell written as is: a formatted number that the formula guard of ReportCsv must not prefix. */
final readonly class Plain
{
    public function __construct(public string $text) {}
}
