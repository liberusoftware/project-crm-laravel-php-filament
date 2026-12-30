<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\ModulePackageTestCase;

pest()->extend(ModulePackageTestCase::class)->use(RefreshDatabase::class)->in('Feature');
