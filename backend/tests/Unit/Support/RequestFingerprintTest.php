<?php

use App\Support\RequestFingerprint;

it('returns a 64 character sha256 hex digest', function () {
    $fingerprint = RequestFingerprint::make(['a' => 1]);

    expect($fingerprint)->toHaveLength(64)
        ->and(ctype_xdigit($fingerprint))->toBeTrue();
});

it('is stable regardless of key order', function () {
    $first = RequestFingerprint::make([
        'movement_type' => 'PURCHASE_IN',
        'input_qty' => '10',
        'nested' => ['b' => '2', 'a' => '1'],
    ]);

    $second = RequestFingerprint::make([
        'nested' => ['a' => '1', 'b' => '2'],
        'input_qty' => '10',
        'movement_type' => 'PURCHASE_IN',
    ]);

    expect($first)->toBe($second);
});

it('changes when a value changes', function () {
    $first = RequestFingerprint::make(['input_qty' => '10']);
    $second = RequestFingerprint::make(['input_qty' => '11']);

    expect($first)->not->toBe($second);
});

it('distinguishes a null from a missing value only through the payload shape', function () {
    expect(RequestFingerprint::make(['a' => null]))
        ->not->toBe(RequestFingerprint::make([]));
});
