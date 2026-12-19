<?php

declare(strict_types=1);

use App\Http\Middleware\CheckRole;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

uses(TestCase::class);

it('denies access when the raw role is malformed', function () {
    $user = new User;
    $user->setRawAttributes(['role' => 'SUPERADMIN'], true);

    $request = Request::create('/backoffice/users', 'GET');
    $request->setUserResolver(fn () => $user);

    $response = (new CheckRole)->handle(
        $request,
        fn () => response()->json(['ok' => true]),
        'admin',
        'manager',
    );

    expect($user->roleValue())->toBeNull()
        ->and($response->getStatusCode())->toBe(Response::HTTP_FORBIDDEN);
});

it('allows access when the role is one of the required roles', function () {
    $user = new User;
    $user->setRawAttributes(['role' => 'admin'], true);

    $request = Request::create('/backoffice/users', 'GET');
    $request->setUserResolver(fn () => $user);

    $response = (new CheckRole)->handle(
        $request,
        fn () => response()->json(['ok' => true]),
        'admin',
        'manager',
    );

    expect($response->getStatusCode())->toBe(Response::HTTP_OK);
});

it('denies access when the role is valid but not allowed', function () {
    $user = new User;
    $user->setRawAttributes(['role' => 'cashier'], true);

    $request = Request::create('/backoffice/users', 'GET');
    $request->setUserResolver(fn () => $user);

    $response = (new CheckRole)->handle(
        $request,
        fn () => response()->json(['ok' => true]),
        'admin',
        'manager',
    );

    expect($response->getStatusCode())->toBe(Response::HTTP_FORBIDDEN);
});
