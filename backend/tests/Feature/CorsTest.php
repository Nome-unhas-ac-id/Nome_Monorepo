<?php

namespace Tests\Feature;

use Tests\TestCase;

class CorsTest extends TestCase
{
    public function test_preflight_from_an_allowed_origin_is_accepted(): void
    {
        config(['cors.allowed_origins' => ['http://localhost:8080']]);

        $this->call('OPTIONS', '/api/memos', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:8080',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,content-type',
        ])
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:8080');
    }

    public function test_unknown_origin_is_not_echoed_back(): void
    {
        config(['cors.allowed_origins' => ['http://localhost:8080']]);

        $response = $this->getJson('/api/auth/me', ['Origin' => 'https://evil.example'])
            ->assertUnauthorized();

        $this->assertNotSame('https://evil.example', $response->headers->get('Access-Control-Allow-Origin'));
    }
}
