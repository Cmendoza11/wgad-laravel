<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\Assert as PHPUnit;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Requests look like they come from the React frontend, so Sanctum gives them a session (SPA auth).
        $this->withHeaders(['Referer' => 'http://localhost', 'Accept' => 'application/json']);

        // The REST API's standard error format: {"errors": [{"status", "message", "source"}]}. Like
        // assertJsonValidationErrors(): a list of sources, or source => expected part of the message.
        TestResponse::macro('assertApiErrors', function (string|array $expected, int $status = 422) {
            /** @var TestResponse $this */
            $this->assertStatus($status);
            $errors = collect($this->json('errors'));

            foreach ((array) $expected as $key => $value) {
                [$source, $message] = is_int($key) ? [$value, null] : [$key, $value];
                $match = $errors->first(fn (array $e) => $e['source'] === $source && ($message === null || str_contains($e['message'], $message)));
                PHPUnit::assertNotNull($match, "No API error for [{$source}]".($message ? " containing \"{$message}\"" : '').'. Got: '.json_encode($errors));
                PHPUnit::assertSame($status, $match['status']);
            }

            return $this;
        });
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
