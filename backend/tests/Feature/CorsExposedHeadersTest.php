<?php

it('exposes Content-Disposition alongside X-Request-Id to allowed browser origins', function () {
    config(['cors.allowed_origins' => ['http://localhost:5174']]);

    $response = $this->getJson('/api/v1/auth/me', ['Origin' => 'http://localhost:5174']);

    $response->assertStatus(401)
        ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5174');

    expect((string) $response->headers->get('Access-Control-Expose-Headers'))
        ->toContain('X-Request-Id')
        ->toContain('Content-Disposition');
});

it('allows the CORS preflight for the inventory report export path', function () {
    config(['cors.allowed_origins' => ['http://localhost:5174']]);

    $response = $this->withHeaders([
        'Origin' => 'http://localhost:5174',
        'Access-Control-Request-Method' => 'GET',
    ])->options('/api/v1/backoffice/reports/inventory/export');

    $response->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5174');
});
