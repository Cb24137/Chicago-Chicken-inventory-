<?php

namespace Tests\Feature\Deployment;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Railway ends HTTPS at its proxy and passes plain HTTP to the app with
 * X-Forwarded-* headers. The app must trust those headers, so that route(),
 * asset() and redirect() build https:// links on the Railway domain.
 */
class HttpsProxyTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'chicago-chicken.up.railway.app';

    /** Headers Railway's proxy adds to a request the browser made over HTTPS */
    private function railwayHeaders(): array
    {
        return [
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => self::HOST,
            'X-Forwarded-Port' => '443',
            'X-Forwarded-For' => '203.0.113.10',
        ];
    }

    public function test_a_request_forwarded_over_https_is_treated_as_secure(): void
    {
        $this->withHeaders($this->railwayHeaders())->get('/login')->assertOk();

        $this->assertTrue(request()->isSecure());
        $this->assertSame('https://' . self::HOST, request()->getSchemeAndHttpHost());
        $this->assertSame('203.0.113.10', request()->ip());
    }

    public function test_redirects_use_https_behind_the_proxy(): void
    {
        $this->withHeaders($this->railwayHeaders())
            ->get('/dashboard')
            ->assertRedirect('https://' . self::HOST . '/login');
    }

    public function test_the_login_page_builds_https_form_and_asset_links(): void
    {
        $this->withHeaders($this->railwayHeaders())
            ->get('/login')
            ->assertOk()
            ->assertSee('action="https://' . self::HOST . '/login"', false)
            ->assertSee('https://' . self::HOST . '/images/chicago-logo-transparent.png', false)
            ->assertDontSee('http://' . self::HOST, false);
    }

    public function test_route_and_asset_helpers_use_https_behind_the_proxy(): void
    {
        $this->withHeaders($this->railwayHeaders())->get('/login');

        $this->assertSame('https://' . self::HOST . '/login', route('login'));
        $this->assertSame('https://' . self::HOST . '/css/app.css', asset('css/app.css'));
    }

    public function test_signing_in_behind_the_proxy_redirects_to_an_https_dashboard(): void
    {
        $user = User::factory()->create(['email' => 'proxy.staff@example.com', 'password' => 'Secret-pass-123']);
        $user->forceFill(['role' => 'staff', 'is_active' => true])->save();

        $this->withHeaders($this->railwayHeaders())
            ->post('/login', ['email' => 'proxy.staff@example.com', 'password' => 'Secret-pass-123'])
            ->assertRedirect('https://' . self::HOST . '/dashboard');

        $this->assertAuthenticatedAs($user);
    }

    public function test_local_requests_without_proxy_headers_still_use_http(): void
    {
        $location = $this->get('/dashboard')->assertRedirect()->headers->get('Location');

        $this->assertFalse(request()->isSecure());
        $this->assertSame('http://' . request()->getHttpHost() . '/login', $location);
        $this->assertStringStartsWith('http://', route('login'));
    }

    public function test_the_session_cookie_is_secure_when_secure_cookies_are_enabled(): void
    {
        config(['session.secure' => true]);

        $cookie = collect($this->withHeaders($this->railwayHeaders())->get('/login')->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === config('session.cookie'));

        $this->assertNotNull($cookie, 'The session cookie should be sent.');
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
    }

    public function test_the_session_cookie_is_not_forced_secure_locally(): void
    {
        $cookie = collect($this->get('/login')->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === config('session.cookie'));

        $this->assertNotNull($cookie);
        $this->assertFalse($cookie->isSecure());
    }

    public function test_session_secure_cookie_is_read_from_the_environment(): void
    {
        $this->assertTrue($this->sessionConfigWith('SESSION_SECURE_COOKIE', 'true')['secure']);
        $this->assertFalse($this->sessionConfigWith('SESSION_SECURE_COOKIE', 'false')['secure']);
        $this->assertNull($this->sessionConfigWith('SESSION_SECURE_COOKIE', null)['secure']);
    }

    // config/session.php as it would load with one environment variable set
    private function sessionConfigWith(string $key, ?string $value): array
    {
        $previous = $_SERVER[$key] ?? null;
        unset($_SERVER[$key], $_ENV[$key]);

        if ($value !== null) {
            $_SERVER[$key] = $value;
        }

        try {
            return require config_path('session.php');
        } finally {
            unset($_SERVER[$key]);

            if ($previous !== null) {
                $_SERVER[$key] = $previous;
            }
        }
    }
}
