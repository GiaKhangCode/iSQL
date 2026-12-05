<?php

namespace Tests;

use App\Services\Auth\AuthTokenService;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Token đăng nhập nằm trong cookie HttpOnly (không còn trong JSON): `$response->authToken()` đọc nó.
        if (!TestResponse::hasMacro('authToken')) {
            TestResponse::macro('authToken', function (): ?string {
                /** @var TestResponse $this */
                return $this->getCookie(AuthTokenService::COOKIE, false)?->getValue();
            });
        }
    }
}
