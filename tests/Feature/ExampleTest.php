<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_the_application_returns_a_successful_response(): void
    {
        $this->get('/')->assertOk();
    }

    public function test_the_health_endpoints_respond(): void
    {
        $this->get('/up')->assertOk();
        $this->get('/health')->assertOk();
    }
}
