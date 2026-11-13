<?php

namespace Tests\Unit\Api;

use App\Traits\ApiResponses;
use Tests\TestCase;

class ApiResponsesTest extends TestCase
{
    private object $responder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->responder = new class
        {
            use ApiResponses {
                ok as public;
                success as public;
                error as public;
            }
        };
    }

    public function test_ok_returns_data_message_and_status()
    {
        $response = $this->responder->ok('API is working', ['id' => 1]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['data' => ['id' => 1], 'message' => 'API is working', 'status' => 200], $response->getData(true));
    }

    public function test_success_uses_the_given_status_code()
    {
        $response = $this->responder->success('Created', null, 201);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(201, $response->getData(true)['status']);
    }

    public function test_error_uses_the_standard_error_format()
    {
        $response = $this->responder->error('Invalid credentials', 401);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(['errors' => [['status' => 401, 'message' => 'Invalid credentials', 'source' => '']]], $response->getData(true));
    }
}
