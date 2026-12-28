<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminActivityLog;
use Database\Factories\AdminFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use DatabaseTransactions;

    private function login(string $email, string $password = AdminFactory::PASSWORD)
    {
        return $this->from('/login')->post('/login', ['email' => $email, 'password' => $password]);
    }

    public function test_guests_are_sent_to_the_login_page(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
        $this->post('/logout')->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertSee('For administrators only');
    }

    public function test_an_admin_can_log_in_and_out(): void
    {
        $admin = Admin::factory()->create();
        $this->get('/login');
        $before = session()->getId();

        $this->login($admin->email)->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($admin);
        $this->assertNotSame($before, session()->getId(), 'the session number must change at login');
        $this->assertNotNull($admin->fresh()->last_login_at);
        $this->get('/login')->assertRedirect('/dashboard');

        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
        $this->assertSame(['admin.login', 'admin.logout'], AdminActivityLog::orderBy('id')->pluck('action')->all());
    }

    public function test_every_failed_login_gives_the_same_message(): void
    {
        $admin = Admin::factory()->create();
        $blocked = Admin::factory()->blocked()->create();

        foreach ([[$admin->email, 'wrong'], ['nobody@example.test', 'wrong'], [$blocked->email, AdminFactory::PASSWORD]] as [$email, $password]) {
            $this->login($email, $password)->assertRedirect('/login')
                ->assertSessionHasErrors(['email' => 'The email or password is not correct.'])
                ->assertSessionHasInput('email', $email)->assertSessionMissing('_old_input.password');
            $this->assertGuest();
        }
    }

    public function test_the_fields_are_required(): void
    {
        $this->login('', '')->assertSessionHasErrors(['email', 'password']);
        $this->login('not-an-email')->assertSessionHasErrors('email');
        $this->post('/login', ['email' => ['x'], 'password' => ['y']])->assertSessionHasErrors(['email', 'password']);
    }

    public function test_repeated_failures_are_stopped(): void
    {
        $admin = Admin::factory()->create();
        for ($i = 0; $i < 5; $i++) {
            $this->login($admin->email, 'wrong');
        }

        $this->login($admin->email)->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertStringContainsString('Too many login attempts', session('errors')->first('email'));

        $this->travel(61)->seconds();
        $this->login($admin->email)->assertRedirect('/dashboard');
    }

    public function test_an_admin_who_is_blocked_while_logged_in_is_logged_out(): void
    {
        $admin = Admin::factory()->create();
        $this->login($admin->email);
        $admin->forceFill(['is_active' => false])->save();
        $this->app['auth']->forgetGuards();

        $this->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_forms_without_a_csrf_token_are_refused(): void
    {
        // Laravel skips this check in tests, so it is switched on here
        $this->app['env'] = 'local';
        $this->post('/login', ['email' => 'a@example.test', 'password' => 'x'])->assertStatus(419);
    }
}
