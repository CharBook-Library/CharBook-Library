<?php

namespace Tests\Feature;

use Tests\TestCase;

class ProductionDiagnosticRoutesTest extends TestCase
{
    public function test_monitoring_diagnostic_routes_are_not_publicly_registered(): void
    {
        $this->get('/monitor-test')->assertNotFound();
        $this->get('/monitor-error')->assertNotFound();
    }
}
