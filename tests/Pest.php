<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
 * Feature tests run against PostgreSQL 18 (docs/06 §2): the same engine, locks and constraints as
 * production. Unit tests boot the framework but touch no database.
 */
pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');
pest()->extend(TestCase::class)->in('Unit');
