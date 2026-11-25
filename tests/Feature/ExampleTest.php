<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_the_health_check_responds(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_root_redirects_to_the_portal(): void
    {
        $this->get('/')->assertRedirect('/dashboard');
    }
}
