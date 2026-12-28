<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Admin;
use App\Models\AdminActivityLog;
use App\Models\Article;
use App\Services\AdminAccounts;
use Database\Factories\AdminFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminAccountTest extends TestCase
{
    use DatabaseTransactions;

    private const NEW_PASSWORD = 'Another-password-2';

    private function account(RoleName $role): Admin
    {
        // read again, so every column is present like in a real request
        return Admin::factory()->withRole($role)->create()->fresh();
    }

    private function superAdmin(): Admin
    {
        $admin = $this->account(RoleName::SuperAdmin);
        $this->actingAs($admin);

        return $admin;
    }

    private function form(array $changes = []): array
    {
        return $changes + ['name' => 'New Person', 'email' => 'New.Person@example.test', 'role' => 'Moderator', 'status' => 'active',
            'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD];
    }

    private function openSession(Admin $admin, string $id): void
    {
        DB::table('sessions')->insert(['id' => $id, 'user_id' => $admin->id, 'payload' => '', 'last_activity' => time()]);
    }

    public function test_a_super_admin_can_create_view_and_edit_an_account_that_can_log_in(): void
    {
        $this->account(RoleName::Admin);
        $this->superAdmin();
        $this->account(RoleName::Moderator);
        $this->get('/admins/create')->assertOk()->assertDontSee('value="Super Admin"', false);
        $this->post('/admins', $this->form())->assertSessionHasNoErrors();
        $new = Admin::where('email', 'new.person@example.test')->firstOrFail();
        $this->assertTrue($new->is_active && $new->hasRole(RoleName::Moderator) && Hash::check(self::NEW_PASSWORD, $new->password));

        $this->get('/admins')->assertOk()->assertSee('New Person');
        $this->get("/admins/$new->id")->assertOk()->assertSee('new.person@example.test');
        $this->get("/admins/$new->id/edit")->assertOk()->assertSee('value="New Person"', false);
        $this->put("/admins/$new->id", ['name' => 'Changed', 'email' => $new->email, 'role' => 'Admin'])->assertRedirect("/admins/$new->id");
        $this->assertTrue($new->fresh()->name === 'Changed' && $new->fresh()->hasRole(RoleName::Admin));

        // saving without a change is not an account change
        $this->put("/admins/$new->id", ['name' => 'Changed', 'email' => $new->email, 'role' => 'Admin']);
        $this->assertSame(['admin.create', 'admin.update'], AdminActivityLog::orderBy('id')->pluck('action')->all());

        $this->post('/logout');
        $this->post('/login', ['email' => 'new.person@example.test', 'password' => self::NEW_PASSWORD])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($new);
    }

    public static function invalid(): array
    {
        return [
            'no name' => [['name' => ''], 'name'],
            'no email' => [['email' => ''], 'email'],
            'wrong email' => [['email' => 'x'], 'email'],
            'used email, other letters' => [['email' => 'TAKEN@example.test'], 'email'],
            'no role' => [['role' => ''], 'role'],
            'super admin role' => [['role' => 'Super Admin'], 'role'],
            'unknown status' => [['status' => 'pending'], 'status'],
            'no status' => [['status' => ''], 'status'],
            'short password' => [['password' => 'abc123', 'password_confirmation' => 'abc123'], 'password'],
            'password without numbers' => [['password' => 'only-letters', 'password_confirmation' => 'only-letters'], 'password'],
            'different repeat' => [['password_confirmation' => 'x'], 'password'],
        ];
    }

    #[DataProvider('invalid')]
    public function test_invalid_accounts_are_refused(array $changes, string $field): void
    {
        $this->superAdmin();
        Admin::factory()->create(['email' => 'taken@example.test']);
        $count = Admin::count();
        $this->from('/admins/create')->post('/admins', $this->form($changes))->assertSessionHasErrors($field)
            ->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input.password_confirmation');
        $this->assertSame($count, Admin::count());
    }

    public function test_password_hashes_are_never_shown(): void
    {
        $me = $this->superAdmin();
        $other = $this->account(RoleName::Admin);
        foreach (['/dashboard', '/admins', "/admins/$other->id", "/admins/$other->id/edit", "/admins/$other->id/password", '/password', '/activity-log'] as $url) {
            $this->get($url)->assertOk()->assertDontSee($me->password, false)->assertDontSee($other->password, false)->assertDontSee('$2y$', false);
        }
        $this->assertArrayNotHasKey('password', $other->toArray());
    }

    public function test_a_blocked_account_is_logged_out_and_cannot_log_in_until_it_is_unblocked(): void
    {
        $this->superAdmin();
        $account = $this->account(RoleName::Admin);
        $token = $account->remember_token;
        $this->openSession($account, 'device');
        $this->patch("/admins/$account->id/block")->assertSessionHas('status');
        $this->patch("/admins/$account->id/block");
        $this->assertFalse($account->refresh()->is_active);
        $this->assertNotSame($token, $account->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'device']);
        $this->get("/admins/$account->id")->assertSee('Unblock');

        $login = fn () => $this->post('/login', ['email' => $account->email, 'password' => AdminFactory::PASSWORD]);
        $boss = auth()->user();
        $this->post('/logout');
        $login()->assertSessionHasErrors('email');
        $this->assertGuest();
        // a session that is still open somewhere is refused too
        $this->actingAs($account)->get('/articles')->assertRedirect('/login');

        $this->actingAs($boss)->patch("/admins/$account->id/unblock")->assertSessionHas('status');
        $this->post('/logout');
        $login()->assertRedirect('/dashboard');
        $this->assertSame(1, AdminActivityLog::where('action', 'admin.block')->count());
        $this->assertSame(1, AdminActivityLog::where('action', 'admin.unblock')->count());
    }

    public function test_one_active_super_admin_always_remains(): void
    {
        $first = $this->superAdmin();
        $this->get("/admins/$first->id")->assertDontSee('Block this account?');
        $this->patch("/admins/$first->id/block")->assertForbidden();
        $this->put("/admins/$first->id", ['name' => 'Me', 'email' => $first->email, 'role' => 'Moderator'])->assertSessionHasErrors('role');
        $this->assertTrue($first->fresh()->is_active && $first->fresh()->hasRole(RoleName::SuperAdmin));

        // the service itself refuses the last one, whoever asks
        $accounts = app(AdminAccounts::class);
        $this->assertFalse($accounts->block($first, $first));

        // two Super Admins block each other: the second request comes from an account that was just blocked
        $second = $this->account(RoleName::SuperAdmin);
        $this->assertTrue($accounts->block($first, $second->fresh()));
        $this->assertFalse($accounts->block($second, $first->fresh()));
        $this->assertTrue($first->fresh()->is_active);
        $this->assertFalse($second->fresh()->is_active);
    }

    public function test_a_super_admin_can_edit_their_own_name_but_other_super_admins_keep_role_and_password(): void
    {
        $me = $this->superAdmin();
        $this->put("/admins/$me->id", ['name' => 'My new name', 'email' => $me->email])->assertSessionHasNoErrors();
        $this->assertSame('My new name', $me->fresh()->name);
        $other = $this->account(RoleName::SuperAdmin);
        foreach ([$me, $other] as $account) {
            $this->get("/admins/$account->id/password")->assertForbidden();
            $this->put("/admins/$account->id/password", ['current_password' => AdminFactory::PASSWORD, 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD])->assertForbidden();
        }
    }

    public function test_a_password_can_be_reset_only_with_the_own_password(): void
    {
        $this->superAdmin();
        $account = $this->account(RoleName::Moderator);
        $this->openSession($account, 'device');
        $url = "/admins/$account->id/password";
        $input = ['current_password' => 'wrong', 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD];
        $this->put($url, $input)->assertSessionHasErrors('current_password');
        $this->assertTrue(Hash::check(AdminFactory::PASSWORD, $account->fresh()->password));

        $this->put($url, ['current_password' => AdminFactory::PASSWORD] + $input)->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $account->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['id' => 'device']);
        $this->assertStringNotContainsString(self::NEW_PASSWORD, AdminActivityLog::pluck('description')->implode(' '));
    }

    #[DataProvider('allRoles')]
    public function test_everyone_can_change_their_own_password_and_stays_logged_in(RoleName $role): void
    {
        $me = $this->account($role);
        $this->actingAs($me);
        $this->openSession($me, 'other-device');
        $this->get('/password')->assertOk();
        $input = ['current_password' => AdminFactory::PASSWORD, 'password' => AdminFactory::PASSWORD, 'password_confirmation' => AdminFactory::PASSWORD];
        $this->put('/password', $input)->assertSessionHasErrors('password');
        $this->put('/password', ['password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD] + $input)->assertRedirect('/dashboard');
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $me->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['id' => 'other-device']);
        $this->get('/dashboard')->assertOk();
        $this->assertSame('admin.password-change', AdminActivityLog::sole()->action);
    }

    public static function allRoles(): array
    {
        return array_map(fn (RoleName $role) => [$role], RoleName::cases());
    }

    public function test_other_roles_and_guests_cannot_reach_accounts(): void
    {
        $target = $this->account(RoleName::Moderator);
        $url = "/admins/$target->id";
        $calls = [['get', '/admins'], ['get', '/admins/create'], ['post', '/admins'], ['get', $url], ['get', "$url/edit"], ['put', $url],
            ['patch', "$url/block"], ['patch', "$url/unblock"], ['get', "$url/password"], ['put', "$url/password"]];

        foreach ($calls as [$method, $address]) {
            $this->$method($address, $this->form())->assertRedirect('/login');
        }
        foreach ([RoleName::Admin, RoleName::Moderator] as $role) {
            $this->actingAs($this->account($role))->get('/dashboard')->assertDontSee('href="'.route('admins.index').'"', false);
            foreach ($calls as [$method, $address]) {
                $this->$method($address, $this->form())->assertForbidden();
            }
        }
        $this->assertTrue($target->fresh()->is_active);
        $this->assertFalse(Admin::where('email', 'new.person@example.test')->exists());
    }

    public function test_there_is_no_registration_and_no_deletion(): void
    {
        $this->get('/register')->assertNotFound();
        $me = $this->superAdmin();
        $this->delete("/admins/$me->id")->assertStatus(405);
        Article::factory()->for($me, 'author')->create();
        $this->get("/admins/$me->id")->assertOk()->assertSeeInOrder(['Articles written', '1']);
    }
}
