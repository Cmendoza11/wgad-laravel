<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Requests look like they come from the React frontend, so Sanctum gives them a session (SPA auth).
        $this->withHeaders(['Referer' => 'http://localhost', 'Accept' => 'application/json']);
    }

    /**
     * Send the next requests as a REST API client of $user: with a real JWT (abilities included) in the
     * Authorization header, the way Postman would after POST /api/v1/auth/login.
     */
    protected function actingAsApi(User $user): static
    {
        $token = $this->app['auth']->guard('api')->login($user);

        // Tests run every request in one PHP process; forget the previous request's user and token.
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();

        return $this->withToken($token);
    }
}
