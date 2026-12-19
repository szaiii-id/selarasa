<?php

use App\Exceptions\DomainException;
use App\Exceptions\LastAdminException;
use App\Exceptions\ShiftAlreadyOpenException;
use App\Exceptions\ShiftNotOwnedException;
use App\Exceptions\UserDeactivatedException;
use Illuminate\Auth\Access\AuthorizationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

it('exposes a 409 status for an already open shift', function () {
    $exception = new ShiftAlreadyOpenException('You already have an active shift session.');

    expect($exception)->toBeInstanceOf(DomainException::class)
        ->toBeInstanceOf(ConflictHttpException::class)
        ->statusCode()->toBe(Response::HTTP_CONFLICT);
});

it('exposes a 403 status for a shift owned by another cashier', function () {
    $exception = new ShiftNotOwnedException('Unauthorized action.');

    expect($exception)->toBeInstanceOf(DomainException::class)
        ->toBeInstanceOf(AuthorizationException::class)
        ->statusCode()->toBe(Response::HTTP_FORBIDDEN);
});

it('exposes a 403 status for a deactivated user', function () {
    $exception = new UserDeactivatedException('Your account has been deactivated.');

    expect($exception)->toBeInstanceOf(DomainException::class)
        ->toBeInstanceOf(AccessDeniedHttpException::class)
        ->statusCode()->toBe(Response::HTTP_FORBIDDEN);
});

it('exposes a 403 status with the right message for last admin guards', function () {
    $deactivate = LastAdminException::cannotDeactivate();
    $delete = LastAdminException::cannotDelete();

    expect($deactivate)->toBeInstanceOf(DomainException::class)
        ->toBeInstanceOf(AuthorizationException::class)
        ->statusCode()->toBe(Response::HTTP_FORBIDDEN)
        ->getMessage()->toBe('Cannot deactivate the last remaining active administrator.');

    expect($delete->getMessage())->toBe('Cannot delete the last remaining active administrator.');
});
