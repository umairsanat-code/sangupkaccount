<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * The app is for signed-in members only: a visitor opening the home page is sent to the login page.
     *
     * @return void
     */
    public function testBasicTest()
    {
        $this->get('/')->assertRedirect(route('login'));
        $this->get('/login')->assertOk();
    }
}
