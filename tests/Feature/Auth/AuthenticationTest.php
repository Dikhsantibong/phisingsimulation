<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Features;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered()
    {
        $response = $this->get(route('login'));

        $response->assertOk();
    }

    public function test_users_can_authenticate_using_the_login_screen()
    {
        $user = User::factory()->create();

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_users_with_two_factor_enabled_are_redirected_to_two_factor_challenge()
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]);

        $user = User::factory()->withTwoFactor()->create();

        $response = $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response->assertRedirect(route('two-factor.login'));
        $response->assertSessionHas('login.id', $user->id);
        $this->assertGuest();
    }

    public function test_users_can_not_authenticate_with_invalid_password()
    {
        $user = User::factory()->create();

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_a_researcher_with_a_research_key_can_authenticate()
    {
        $user = User::factory()->withResearchKey('kunci-riset')->create();

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
            'research_key' => 'kunci-riset',
        ])->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
    }

    #[DataProvider('failedLogins')]
    public function test_every_failed_login_shows_the_same_message(array $credentials)
    {
        User::factory()->withResearchKey('kunci-riset')->create(['email' => 'peneliti@example.com']);

        $this->post(route('login.store'), $credentials)
            ->assertSessionHasErrors(['email' => 'Email, kata sandi, atau research key salah'])
            ->assertSessionDoesntHaveErrors(['password', 'research_key']);

        $this->assertGuest();
    }

    public static function failedLogins(): array
    {
        $valid = ['email' => 'peneliti@example.com', 'password' => 'password', 'research_key' => 'kunci-riset'];

        return [
            'unknown email' => [[...$valid, 'email' => 'lain@example.com']],
            'wrong password' => [[...$valid, 'password' => 'wrong-password']],
            'wrong research key' => [[...$valid, 'research_key' => 'kunci-salah']],
            'missing research key' => [[...$valid, 'research_key' => '']],
        ];
    }

    public function test_users_can_logout()
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post(route('logout'));

        $response->assertRedirect(route('home'));

        $this->assertGuest();
    }

    public function test_users_are_rate_limited()
    {
        $user = User::factory()->create();

        RateLimiter::increment(md5('login'.implode('|', [$user->email, '127.0.0.1'])), amount: 5);

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $response->assertTooManyRequests();
    }
}
