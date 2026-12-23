<?php

namespace Tests\Feature\Auth;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Auth\TwoFactor;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private function code(User $user, int $stepsAhead = 0): string
    {
        $engine = new Google2FA;

        return $engine->oathTotp($user->two_factor_secret, $engine->getTimestamp() + $stepsAhead);
    }

    /** @return array{0: User, 1: list<string>} */
    private function protectedUser(): array
    {
        $user = User::factory()->create();
        $service = app(TwoFactor::class);
        $service->start($user);

        return [$user, $service->confirm($user, $this->code($user))];
    }

    private function enterPassword(User $user)
    {
        return $this->post('/login', ['email' => $user->email, 'password' => 'password', 'remember' => true]);
    }

    public function test_a_person_turns_it_on_with_the_password_and_a_first_code(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->post('/settings/two-factor', ['password' => 'mala'])->assertSessionHasErrors('password');
        $this->assertNull($user->refresh()->two_factor_secret);

        $this->post('/settings/two-factor', ['password' => 'password'])->assertSessionHasNoErrors();
        $this->get('/settings/password')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('twoFactor.enabled', false)
            ->where('twoFactor.setup.secret', $user->refresh()->two_factor_secret)
            ->missing('auth.user.two_factor_secret'));

        $this->post('/settings/two-factor/confirm', ['code' => 'abcdef'])->assertSessionHasErrors('code');
        $this->assertFalse($user->refresh()->hasTwoFactor());

        $this->post('/settings/two-factor/confirm', ['code' => $this->code($user)])->assertSessionHas('recoveryCodes', fn ($codes) => count($codes) === 8);
        $this->assertTrue($user->refresh()->hasTwoFactor());
        $this->assertTrue(AuditLog::where('action', 'user.two_factor_enabled')->exists());

        $this->delete('/settings/two-factor', ['password' => 'mala'])->assertSessionHasErrors('password');
        $this->assertTrue($user->refresh()->hasTwoFactor());
        $this->delete('/settings/two-factor', ['password' => 'password']);
        $this->assertFalse($user->refresh()->hasTwoFactor());
    }

    public function test_the_password_alone_does_not_sign_in(): void
    {
        [$user] = $this->protectedUser();

        $this->enterPassword($user)->assertRedirect('/login/codigo');
        $this->assertGuest();
        $this->get('/dashboard')->assertRedirect('/login');
        $this->get('/login/codigo')->assertOk();

        $this->post('/login/codigo', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertGuest();

        $this->post('/login/codigo', ['code' => $this->code($user, 1)])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, AuditLog::where('action', 'auth.login')->count());
    }

    public function test_a_code_and_a_recovery_code_work_only_once(): void
    {
        [$user, $codes] = $this->protectedUser();
        $used = $this->code($user);

        $this->enterPassword($user);
        // The code used to turn it on can't be used again.
        $this->post('/login/codigo', ['code' => $used])->assertSessionHasErrors('code');
        $this->post('/login/codigo', ['code' => strtoupper($codes[0])])->assertRedirect('/dashboard');
        $this->assertCount(7, $user->refresh()->two_factor_recovery_codes);

        $this->post('/logout');
        $this->enterPassword($user);
        $this->post('/login/codigo', ['code' => $codes[0]])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_guessing_codes_is_limited_and_the_wait_expires(): void
    {
        [$user] = $this->protectedUser();
        $this->enterPassword($user);

        foreach (range(1, 5) as $i) {
            $this->post('/login/codigo', ['code' => '000000']);
        }
        $this->post('/login/codigo', ['code' => $this->code($user, 1)])->assertSessionHasErrors('code');
        $this->assertGuest();

        $this->travel(11)->minutes();
        $this->get('/login/codigo')->assertRedirect('/login');
    }

    public function test_the_step_cannot_be_reached_without_the_password(): void
    {
        [$user] = $this->protectedUser();

        $this->get('/login/codigo')->assertRedirect('/login');
        $this->post('/login/codigo', ['code' => $this->code($user, 1)])->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_only_an_admin_resets_it_for_someone_who_lost_the_phone(): void
    {
        [$user] = $this->protectedUser();
        Role::findOrCreate(Roles::ADMIN);

        $this->actingAs(User::factory()->create())->post("/settings/users/{$user->id}/two-factor-reset")->assertForbidden();
        $this->assertTrue($user->refresh()->hasTwoFactor());

        $this->actingAs(User::factory()->create()->assignRole(Roles::ADMIN))->post("/settings/users/{$user->id}/two-factor-reset");
        $this->assertFalse($user->refresh()->hasTwoFactor());
    }
}
