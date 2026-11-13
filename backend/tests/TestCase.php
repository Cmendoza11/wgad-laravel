<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Requests look like they come from the React frontend, so Sanctum gives them a session (SPA auth).
        $this->withHeaders(['Referer' => 'http://localhost', 'Accept' => 'application/json']);
    }
}
