<?php

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(LazilyRefreshDatabase::class);

test('visitors can register with only generic account fields', function (): void {
    $this->post(route('register.store'), [
        'name' => 'Starter User',
        'email' => 'starter@example.com',
        'password' => 'Starter-password-123',
        'password_confirmation' => 'Starter-password-123',
        'auth_version' => 99,
        'two_factor_secret' => 'untrusted',
    ])->assertRedirect('/dashboard');

    $user = User::query()->where('email', 'starter@example.com')->sole();
    $this->assertAuthenticatedAs($user);
    expect(Hash::check('Starter-password-123', $user->password))->toBeTrue();
    expect($user->auth_version)->toBe(0);
    expect($user->two_factor_secret)->toBeNull();
});

test('registration rejects invalid account data', function (array $input, string $field): void {
    $this->postJson(route('register.store'), array_replace([
        'name' => 'Starter User',
        'email' => 'starter@example.com',
        'password' => 'Starter-password-123',
        'password_confirmation' => 'Starter-password-123',
    ], $input))->assertUnprocessable()->assertJsonValidationErrors($field);

    $this->assertDatabaseCount('users', 0);
})->with([
    'missing name' => [['name' => ''], 'name'],
    'invalid email' => [['email' => 'invalid'], 'email'],
    'short password' => [['password' => '123', 'password_confirmation' => '123'], 'password'],
    'weak password' => [['password' => 'alllowercase', 'password_confirmation' => 'alllowercase'], 'password'],
    'unconfirmed password' => [['password_confirmation' => 'different'], 'password'],
]);

test('registration rejects an existing email without changing that account', function (): void {
    $user = User::factory()->create();

    $this->postJson(route('register.store'), [
        'name' => 'Another User', 'email' => $user->email,
        'password' => 'Starter-password-123', 'password_confirmation' => 'Starter-password-123',
    ])->assertUnprocessable()->assertJsonValidationErrors('email');

    $this->assertDatabaseCount('users', 1);
    expect($user->fresh()->name)->toBe($user->name);
});

test('malformed registration email is rejected before username canonicalization', function (): void {
    $this->postJson(route('register.store'), [
        'name' => 'New User', 'email' => ['invalid'],
        'password' => 'Starter-password-123', 'password_confirmation' => 'Starter-password-123',
    ])->assertUnprocessable()->assertJsonValidationErrors('email');

    $this->assertDatabaseCount('users', 0);
});

test('login authenticates a regular account without confirming password freshness', function (): void {
    $user = User::factory()->create();

    $this->withSession(['url.intended' => url('/account/password')])
        ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(url('/account/password'));

    $this->assertAuthenticatedAs($user);
    expect(session('auth.password_confirmed_at'))->toBeNull();
});

test('a prefetched link does not replace the page that required sign-in', function (string $header): void {
    $user = User::factory()->create();

    $this->get(route('account.profile.edit'))->assertRedirectToRoute('login');
    $this->get(route('dashboard'), [$header => 'prefetch'])->assertRedirectToRoute('login');

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('account.profile.edit'));
})->with([
    'Turbo' => 'X-Sec-Purpose',
    'browser' => 'Sec-Purpose',
    'Purpose' => 'Purpose',
    'Firefox' => 'X-Moz',
]);

test('a prefetched link does not choose the destination after signing in', function (): void {
    $user = User::factory()->create();

    $this->get(route('account.profile.edit'), ['X-Sec-Purpose' => 'prefetch'])->assertRedirectToRoute('login');
    expect(session()->has('url.intended'))->toBeFalse();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect('/dashboard');
});

test('a prefetched security link does not choose the destination after password confirmation', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->withSession(['auth_version' => $user->auth_version])
        ->get(route('two-factor.settings'), ['X-Sec-Purpose' => 'prefetch'])
        ->assertRedirectToRoute('password.confirm');

    expect(session()->has('url.intended'))->toBeFalse();
});

test('a browser prefetch does not create an intended URL', function (string $header): void {
    $this->get(route('account.profile.edit'), [$header => 'prefetch'])
        ->assertRedirectToRoute('login')
        ->assertSessionMissing('url.intended');
})->with(['Purpose' => 'Purpose', 'Firefox' => 'X-Moz']);

test('prefetch headers with mixed case or parameters preserve the intended URL', function (string $header, string $value): void {
    $this->withSession(['url.intended' => route('account.profile.edit')])
        ->get(route('dashboard'), [$header => $value])
        ->assertRedirectToRoute('login')
        ->assertSessionHas('url.intended', route('account.profile.edit'));
})->with([
    'Turbo mixed case' => ['X-Sec-Purpose', 'Prefetch'],
    'browser prerender' => ['Sec-Purpose', 'prefetch;prerender'],
]);

test('a prefetched security link preserves the destination awaiting password confirmation', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->withSession([
        'auth_version' => $user->auth_version,
        'url.intended' => route('two-factor.recovery'),
    ])->get(route('two-factor.settings'), ['X-Sec-Purpose' => 'prefetch'])
        ->assertRedirectToRoute('password.confirm')
        ->assertSessionHas('url.intended', route('two-factor.recovery'));
});

test('ordinary navigation still records the intended URL', function (array $headers): void {
    $this->withSession(['url.intended' => route('account.profile.edit')])
        ->get(route('dashboard'), $headers)
        ->assertRedirectToRoute('login')
        ->assertSessionHas('url.intended', route('dashboard'));
})->with([
    'no purpose header' => [[]],
    'non-prefetch purpose' => [['Sec-Purpose' => 'navigate']],
]);

test('invalid credentials do not authenticate an account', function (): void {
    $user = User::factory()->create();

    $this->postJson(route('login.store'), ['email' => $user->email, 'password' => 'incorrect'])
        ->assertUnprocessable()->assertJsonValidationErrors('email');

    $this->assertGuest();
});

test('malformed login fields are rejected without server errors', function (): void {
    $this->postJson(route('login.store'), ['email' => ['invalid'], 'password' => 'password'])
        ->assertUnprocessable()->assertJsonValidationErrors('email');

    $this->assertGuest();
});

test('login attempts are rate limited', function (): void {
    $user = User::factory()->create();
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->postJson(route('login.store'), ['email' => $user->email, 'password' => 'incorrect'])
            ->assertUnprocessable();
    }

    $this->postJson(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertTooManyRequests();

    $this->assertGuest();
});

test('logout ends the authenticated session', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('logout'))->assertRedirect('/');

    $this->assertGuest();
});

test('a revoked session generation cannot access the dashboard', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user)->withSession(['auth_version' => $user->auth_version]);
    User::query()->whereKey($user->id)->increment('auth_version');

    $this->get(route('dashboard'))->assertRedirectToRoute('login');

    $this->assertGuest();
});
