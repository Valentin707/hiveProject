<?php

namespace Tests\Feature\Config;

use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

class SessionSecurityTest extends TestCase
{
    public function test_session_cookie_defaults_are_secure_host_only_and_lax(): void
    {
        $this->assertSame(true, config('session.secure'));
        $this->assertSame(true, config('session.http_only'));
        $this->assertSame('lax', config('session.same_site'));
        $this->assertNull(config('session.domain'));

        $response = $this->get(route('login'));
        $sessionCookie = collect($response->headers->getCookies())
            ->first(fn (Cookie $cookie): bool => $cookie->getName() === config('session.cookie'));

        $this->assertNotNull($sessionCookie);
        $this->assertTrue($sessionCookie->isSecure());
        $this->assertTrue($sessionCookie->isHttpOnly());
        $this->assertSame('lax', $sessionCookie->getSameSite());
        $this->assertNull($sessionCookie->getDomain());
    }
}
