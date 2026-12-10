<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     *
     * @return void
     */
    public function test_example()
    {
        // El panel exige sesión: un visitante es enviado al login.
        $response = $this->get('/');

        $response->assertRedirect('/login');
    }
}
