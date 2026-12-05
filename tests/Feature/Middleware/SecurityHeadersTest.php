<?php

namespace Tests\Feature\Middleware;

use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    public function test_web_response_contains_security_headers(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'self'")
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
            ->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_session_cookie_defaults_are_httponly_lax_and_match_secure_configuration(): void
    {
        $this->assertTrue(config('session.http_only'));
        $this->assertSame('lax', config('session.same_site'));
        $this->assertSame((bool) env('SESSION_SECURE_COOKIE', true), config('session.secure'));

        $response = $this->get(route('login'));
        $sessionCookie = collect($response->headers->getCookies())
            ->first(fn ($cookie): bool => $cookie->getName() === config('session.cookie'));

        $this->assertNotNull($sessionCookie);
        $this->assertTrue($sessionCookie->isHttpOnly());
        $this->assertSame('lax', $sessionCookie->getSameSite());
        $this->assertSame((bool) config('session.secure'), $sessionCookie->isSecure());
    }

    public function test_hsts_is_enabled_in_production_and_omitted_in_other_environments(): void
    {
        $this->get(route('login'))
            ->assertHeaderMissing('Strict-Transport-Security');

        $this->app['env'] = 'production';

        $this->get(route('login'))
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }
}
