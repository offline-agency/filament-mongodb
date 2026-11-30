<?php

use Tests\Concerns\SeedsBlog;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(SeedsBlog::class)->in('Feature/Filament', 'Browser', 'FilamentBenchmark', 'Telemetry');
