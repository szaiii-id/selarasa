<?php

it('adds baseline security headers to api responses', function () {
    $this->getJson('/api/v1/auth/me')
        ->assertStatus(401)
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
});

it('adds baseline security headers to successful responses', function () {
    $this->get('/up')
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
});

it('only sends HSTS over https', function () {
    $this->get('/up')->assertHeaderMissing('Strict-Transport-Security');

    $this->get('https://localhost/up')
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
});
