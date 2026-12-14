<?php

use App\Models\User;

test('browser documents receive a fresh nonce and use report-only CSP by default', function () {
    config(['security.csp_enforce' => false]);

    $url = route('login', absolute: false);
    $response = $this->get($url)
        ->assertOk()
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeaderMissing('Content-Security-Policy');

    $policy = $response->headers->get('Content-Security-Policy-Report-Only');
    expect($policy)->toContain("frame-ancestors 'none'", "object-src 'none'");
    preg_match("/script-src [^;]*'nonce-([a-zA-Z0-9]+)'/", $policy, $matches);
    $nonce = $matches[1];

    $response->assertSee('<script data-guest-appearance nonce="'.$nonce.'"', false)
        ->assertSee('<style nonce="'.$nonce.'"', false)
        ->assertSee('<script type="module"', false);

    expect($response->getContent())->toMatch('/<script\b(?=[^>]*type="module")(?=[^>]*nonce="'.$nonce.'")[^>]*>/');

    $nextResponse = $this->get($url)->assertOk();
    expect($nextResponse->headers->get('Content-Security-Policy-Report-Only'))->not->toContain($nonce);
});

test('enforced CSP permits configured asset origins and the branch map without allowing inline scripts', function () {
    config([
        'security.csp_enforce' => true,
        'app.asset_url' => 'https://assets.example.test/vite',
        'filesystems.disks.public.url' => 'https://images.example.test/catalog',
    ]);

    $response = $this->get(route('login', absolute: false))
        ->assertOk()
        ->assertHeaderMissing('Content-Security-Policy-Report-Only');

    $policy = $response->headers->get('Content-Security-Policy');
    expect($policy)->toContain(
        "script-src 'self' https://assets.example.test 'nonce-",
        "img-src 'self' https://assets.example.test https://images.example.test data: blob: https://tile.openstreetmap.org",
    );
    expect($policy)->not->toMatch("/script-src [^;]*'unsafe-(inline|eval)'/");
});

test('HTTPS protects the session cookie and keeps the CSRF cookie readable', function () {
    config(['session.domain' => null, 'session.secure' => true]);

    $response = $this->get('https://localhost/login')
        ->assertOk()
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000');

    $session = $response->getCookie(config('session.cookie'), false);
    expect($session->getDomain())->toBeNull()
        ->and($session->isSecure())->toBeTrue()
        ->and($session->isHttpOnly())->toBeTrue()
        ->and($session->getSameSite())->toBe('lax');

    $csrf = $response->getCookie('XSRF-TOKEN', false);
    expect($csrf->isSecure())->toBeTrue()
        ->and($csrf->isHttpOnly())->toBeFalse()
        ->and($csrf->getSameSite())->toBe('lax');
});

test('session-bound Inertia JSON varies by Inertia and cannot be stored', function () {
    $this->actingAs(User::factory()->create());
    $url = route('dashboard', absolute: false);
    $initial = $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    $response = $this->get($url, [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $initial->viewData('page')['version'],
    ])
        ->assertOk()
        ->assertHeader('X-Inertia', 'true')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeaderMissing('Content-Security-Policy')
        ->assertHeaderMissing('Content-Security-Policy-Report-Only');

    expect($response->headers->all('Vary'))->toContain('X-Inertia');
});

test('private API responses cannot be stored and public API responses retain their cache policy', function () {
    $user = User::factory()->create();

    $public = $this->getJson(route('api.v1.health', absolute: false))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeaderMissing('X-Frame-Options')
        ->assertHeaderMissing('Content-Security-Policy-Report-Only')
        ->assertHeaderMissing('Strict-Transport-Security');
    expect($public->headers->hasCacheControlDirective('no-store'))->toBeFalse();

    $token = $user->createToken('mobile')->plainTextToken;
    $this->getJson(route('api.v1.profile.show', absolute: false), ['Authorization' => 'Bearer '.$token])
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private');
});

test('HTML errors and browser redirects are covered by response hardening', function () {
    $this->get('/missing-security-test-page')
        ->assertNotFound()
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Cache-Control', 'no-store, private');

    $this->get(route('dashboard', absolute: false))
        ->assertRedirect(route('login'))
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Cache-Control', 'no-store, private');
});
