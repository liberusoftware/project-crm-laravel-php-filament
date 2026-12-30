<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)->in('Unit');

// The runtime-selection rule reads config('modules.*'), which needs a booted container.
pest()->extend(TestCase::class)->in('Architecture');

// Payment Core's own feature tests, run against this application so its ledger and webhook code is measured here.
pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('../modules/payment-core/tests/Feature');
