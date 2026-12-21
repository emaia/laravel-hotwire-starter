<?php

use App\Actions\Fortify\DisableTwoFactorAuthentication;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;

uses(LazilyRefreshDatabase::class);

/**
 * Reload guards and sessions between requests as independent browser requests do.
 *
 * @param  array<string, mixed>  $data
 */
function requestWithPersistedAuthSession(string $method, string $url, array $data = []): TestResponse
{
    Auth::forgetGuards();
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
    test()->withCredentials();
    $response = test()->{$method}($url, $data);
    if ($cookie = $response->getCookie(config('session.cookie'))) {
        test()->withCookie(config('session.cookie'), $cookie->getValue());
    }

    return $response;
}

test('public authentication forms include a csrf token', function (string $route): void {
    $this->get(route($route))->assertOk()->assertSee('name="_token"', false);
})->with(['login', 'register', 'password.request']);

test('authentication submit buttons use the package busy state', function (): void {
    $response = $this->get(route('login'))->assertOk();

    $document = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR);
    $button = $document->querySelector('form button[type="submit"]');

    expect($button?->getAttribute('data-busy-layout'))->toBe('auto');
    expect($button?->querySelector('[data-button-spinner]'))->not->toBeNull();
    $response->assertDontSee('form-busy', false);
});

test('every layout reports submissions Turbo cannot complete through the toaster', function (string $route, bool $authenticated): void {
    if ($authenticated) {
        $this->actingAs(User::factory()->create());
    }

    $response = $this->get(route($route))->assertOk();

    $document = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR);
    $toaster = $document->querySelector('[data-controller="toaster"]');

    expect($toaster?->getAttribute('data-toaster-submit-failures-value'))->toBe('true');
    expect($toaster?->getAttribute('data-toaster-submit-failure-title-value'))->toBe('Could not send');
    expect($toaster?->getAttribute('data-toaster-submit-failure-message-value'))->toBe('Check your connection and try again.');
    $response->assertDontSee('data-controller="submit-failure"', false);
})->with([
    'auth layout' => ['login', false],
    'app layout' => ['home', true],
    'dashboard layout' => ['dashboard', true],
    'settings layout' => ['account.profile.edit', true],
]);

test('invalid credentials appear once and are associated with the email field', function (): void {
    $response = $this->followingRedirects()->from(route('login'))->post(route('login.store'), [
        'email' => 'unknown@example.test',
        'password' => 'incorrect',
    ])->assertOk();

    $document = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR);
    $email = $document->querySelector('input[name="email"]');
    $message = __('auth.failed');

    expect($email?->getAttribute('aria-invalid'))->toBe('true');
    expect($document->getElementById($email->getAttribute('aria-describedby'))?->textContent)->toContain($message);
    expect(substr_count($document->body->textContent, $message))->toBe(1);
});

test('password reset shows an error for a missing hidden token without repeating the email error', function (): void {
    app()->setLocale('en');
    $reset = route('password.reset', ['token' => 'reset-token']);

    $response = $this->followingRedirects()->from($reset)->post(route('password.update'), [
        'password' => 'Password-123!',
    ])->assertOk();

    $document = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR);
    $alert = $document->querySelector('[role="alert"]:not([id])');

    expect($alert?->textContent)->toContain('The token field is required.')->not->toContain('The email field is required.');
    expect(substr_count($document->body->textContent, 'The email field is required.'))->toBe(1);
});

test('account screens require authentication', function (string $route): void {
    $this->get(route($route))->assertRedirectToRoute('login');
})->with(['dashboard', 'account.password.edit', 'two-factor.settings', 'two-factor.recovery']);

test('password settings are unavailable when password updates are disabled', function (): void {
    config(['fortify.features' => array_diff(config('fortify.features'), [Features::updatePasswords()])]);
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('account.password.edit'))->assertNotFound();

    $this->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('two-factor.settings'))->assertOk()->assertDontSee(route('account.password.edit'), false);
});

test('settings navigation only links to enabled account features', function (): void {
    config(['fortify.features' => []]);
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('dashboard'))->assertOk()
        ->assertDontSee(route('account.profile.edit'), false)
        ->assertDontSee(route('account.password.edit'), false)
        ->assertDontSee(route('two-factor.settings'), false);

    config(['fortify.features' => [Features::updatePasswords()]]);
    $this->get(route('account.password.edit'))->assertOk()
        ->assertDontSee(route('account.profile.edit'), false)
        ->assertDontSee(route('two-factor.settings'), false);

    config(['fortify.features' => [Features::updateProfileInformation()]]);
    $this->get(route('account.profile.edit'))->assertOk()
        ->assertDontSee(route('account.password.edit'), false)
        ->assertDontSee(route('two-factor.settings'), false);
});

test('the verification notice does not link to a disabled profile page', function (): void {
    config(['fortify.features' => array_diff(config('fortify.features'), [Features::updateProfileInformation()])]);
    $user = User::factory()->unverified()->create();

    $this->actingAs($user)->get(route('verification.notice'))->assertOk()
        ->assertDontSee(route('account.profile.edit'), false);
});

test('the login form only links to password reset when it is enabled', function (): void {
    config(['fortify.features' => array_diff(config('fortify.features'), [Features::resetPasswords()])]);

    $this->get(route('login'))->assertOk()->assertDontSee(route('password.request'), false);
});

test('secret material is visible only during pending setup', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
    $this->postJson(route('two-factor.enable'));

    $this->get(route('two-factor.settings'))->assertOk()
        ->assertSee('data-two-factor-secret', false)->assertSee('<svg', false)
        ->assertHeader('Cache-Control', 'no-store, private');
});

test('confirmed accounts cannot retrieve setup secrets or qr codes', function (string $route): void {
    $user = User::factory()->withTwoFactorAuthentication()->create();

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
        ->getJson(route($route))->assertNotFound()
        ->assertHeader('Cache-Control', 'no-store, private');
})->with(['two-factor.qr-code', 'two-factor.secret-key']);

test('recovery codes are available only after confirmation and are never cached', function (): void {
    $user = User::factory()->withTwoFactorAuthentication()->create();

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('two-factor.recovery'))->assertOk()
        ->assertSee('test-recovery-one')->assertHeader('Cache-Control', 'no-store, private');
});

test('an absent challenge returns to login instead of rendering a broken form', function (): void {
    $this->get(route('two-factor.login'))->assertRedirectToRoute('login');
});

test('activation retains the initiating database session while deleting other sessions', function (): void {
    config(['session.driver' => 'database']);
    $user = User::factory()->create();
    requestWithPersistedAuthSession('post', route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect('/dashboard');
    requestWithPersistedAuthSession('post', route('password.confirm.store'), ['password' => 'password'])->assertRedirect();
    requestWithPersistedAuthSession('post', route('two-factor.enable'))->assertRedirect();
    $code = app(Google2FA::class)->getCurrentOtp(Fortify::currentEncrypter()->decrypt($user->fresh()->two_factor_secret));
    DB::table('sessions')->insert(['id' => 'other-device', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
    $oldSessionId = session()->getId();

    requestWithPersistedAuthSession('post', route('two-factor.confirm'), ['code' => $code])->assertRedirectToRoute('two-factor.recovery');

    $this->assertDatabaseMissing('sessions', ['id' => 'other-device']);
    $this->assertDatabaseMissing('sessions', ['id' => $oldSessionId]);
    requestWithPersistedAuthSession('get', route('two-factor.recovery'))->assertOk();
    $this->assertAuthenticatedAs($user);
});

test('a restored remember cookie does not count as recent password confirmation', function (): void {
    config(['session.driver' => 'database']);
    $user = User::factory()->create();
    $guard = Auth::guard();
    $this->withCookie($guard->getRecallerName(), implode('|', [
        $user->id, $user->getRememberToken(), $guard->hashPasswordForCookie($user->password),
    ]));

    requestWithPersistedAuthSession('get', route('two-factor.settings'))->assertRedirectToRoute('password.confirm');

    $this->assertAuthenticatedAs($user);
    expect(session('auth.password_confirmed_at'))->toBeNull();
});

test('stale credential mutations cannot overwrite a newer generation', function (): void {
    $user = User::factory()->withTwoFactorAuthentication()->create();
    User::query()->whereKey($user->id)->increment('auth_version');

    expect(fn () => app(DisableTwoFactorAuthentication::class)($user))->toThrow(ValidationException::class);

    expect($user->fresh()->two_factor_secret)->toBe($user->two_factor_secret);
});
