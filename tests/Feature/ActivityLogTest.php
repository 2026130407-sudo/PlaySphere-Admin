<?php

namespace Tests\Feature;

use App\Enums\ActivityAction;
use App\Enums\RoleName;
use App\Models\Admin;
use App\Models\AdminActivityLog;
use App\Models\Article;
use App\Models\ArticleCategory;
use App\Services\ActivityLogger;
use Database\Factories\AdminFactory;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Route;
use LogicException;
use Tests\TestCase;

class ActivityLogTest extends TestCase
{
    use DatabaseTransactions;

    private function admin(RoleName $role): Admin
    {
        return Admin::factory()->withRole($role)->create()->fresh();
    }

    public function test_every_action_is_recorded_once_with_person_record_and_time(): void
    {
        $this->travelTo('2026-12-28 10:00:00');
        $this->seed(RoleSeeder::class);
        $boss = $this->admin(RoleName::SuperAdmin);
        $password = ['password' => 'Another-password-2', 'password_confirmation' => 'Another-password-2'];
        $this->post('/login', ['email' => $boss->email, 'password' => AdminFactory::PASSWORD]);

        $this->post('/categories', ['name' => 'Rest']);
        $category = ArticleCategory::sole();
        $this->put("/categories/$category->id", ['name' => 'Sleep']);
        $article = ['title' => 'Naps', 'category_id' => $category->id, 'intro' => 'Short.', 'content' => 'Text.', 'sources' => [['title' => 'S', 'url' => 'https://example.org']]];
        $this->post('/articles', $article);
        $id = Article::sole()->id;
        $this->put("/articles/$id", $article);
        $this->post("/articles/$id/submit");
        $review = fn (string $decision, array $input = []) => $this->post("/reviews/$id/$decision", $input + ['submission' => Article::sole()->latestSubmissionId()]);
        $review('return', ['note' => 'Secret remark']);
        $this->post("/articles/$id/submit");
        $review('approve');
        $this->patch("/articles/$id/unpublish");
        $this->get("/articles/$id/pdf")->assertOk();
        $this->get('/articles/pdf?status=draft')->assertOk();
        $this->get('/reports/pdf?report=categories')->assertOk();
        $this->delete("/articles/$id");
        $this->patch("/articles/$id/restore");
        Article::sole()->category()->associate(ArticleCategory::factory()->create())->save();
        $this->delete("/categories/$category->id");
        $this->post('/admins', ['name' => 'Mo', 'email' => 'mo@example.test', 'role' => 'Moderator', 'status' => 'active'] + $password);
        $mo = Admin::where('email', 'mo@example.test')->sole();
        $this->put("/admins/$mo->id", ['name' => 'Mo', 'email' => 'mo@example.test', 'role' => 'Admin']);
        $this->patch("/admins/$mo->id/block");
        $this->patch("/admins/$mo->id/unblock");
        $this->put("/admins/$mo->id/password", ['current_password' => AdminFactory::PASSWORD, 'password' => 'Third-password-3', 'password_confirmation' => 'Third-password-3']);
        $this->put('/password', ['current_password' => AdminFactory::PASSWORD] + $password);
        $this->post('/logout');

        $a = 'article';
        $c = 'article_category';
        $this->assertSame([
            ['admin.login', 'admin', $boss->id], ['category.create', $c, $category->id], ['category.update', $c, $category->id],
            ['article.create', $a, $id], ['article.update', $a, $id], ['article.submit', $a, $id], ['article.return', $a, $id], ['article.resubmit', $a, $id],
            ['article.approve', $a, $id], ['article.publish', $a, $id], ['article.unpublish', $a, $id],
            ['article.pdf', $a, $id], ['article.list-pdf', $a, null], ['report.pdf', 'report', null], ['article.delete', $a, $id], ['article.restore', $a, $id],
            ['category.delete', $c, $category->id], ['admin.create', 'admin', $mo->id], ['admin.update', 'admin', $mo->id],
            ['admin.block', 'admin', $mo->id], ['admin.unblock', 'admin', $mo->id], ['admin.password-reset', 'admin', $mo->id],
            ['admin.password-change', 'admin', $boss->id], ['admin.logout', 'admin', $boss->id],
        ], AdminActivityLog::orderBy('id')->get()->map(fn ($log) => [$log->action, $log->subject_type, $log->subject_id])->all());

        $this->assertSame([$boss->id], AdminActivityLog::distinct()->pluck('admin_id')->all());
        $this->assertTrue(AdminActivityLog::get()->every(fn ($log) => $log->created_at->toDateTimeString() === '2026-12-28 10:00:00'));
        $this->assertSame('Exported the article list to PDF (1 article; Status: Draft)', AdminActivityLog::where('action', 'article.list-pdf')->value('description'));
        $this->assertSame('Changed the account of Mo: role (Moderator to Admin)', AdminActivityLog::where('action', 'admin.update')->value('description'));
        // the test above covers every kind of action there is
        $this->assertEqualsCanonicalizing(array_column(ActivityAction::cases(), 'value'), AdminActivityLog::pluck('action')->all());
    }

    public function test_refused_actions_are_not_recorded(): void
    {
        $this->actingAs($this->admin(RoleName::Moderator));
        $article = Article::factory()->create();
        $this->delete("/articles/$article->id")->assertForbidden();
        $this->post('/categories', ['name' => 'X y'])->assertForbidden();
        $this->get('/articles/0/pdf')->assertNotFound();
        $this->assertSame(0, AdminActivityLog::count());
    }

    public function test_only_a_super_admin_sees_the_actions_of_others(): void
    {
        $people = array_map($this->admin(...), RoleName::cases());
        foreach ($people as $person) {
            app(ActivityLogger::class)->log($person, ActivityAction::Login, $person, 'Entry of '.$person->id);
        }
        [$boss, $admin, $moderator] = $people;
        $seen = fn (Admin $as, string $query = '') => $this->actingAs($as)->get('/activity-log'.$query)->assertOk()->viewData('logs')->pluck('admin_id')->all();

        $this->assertSame([$moderator->id, $admin->id, $boss->id], $seen($boss));
        $this->assertSame([$admin->id], $seen($boss, "?admin=$admin->id"));
        foreach ([$admin, $moderator] as $person) {
            $this->assertSame([$person->id], $seen($person));
            $this->assertSame([$person->id], $seen($person, "?admin=$boss->id"), 'the address must not open entries of others');
            $this->get('/activity-log')->assertDontSee($boss->name)->assertDontSee('name="admin"', false);
        }
        $this->post('/logout');
        $this->get('/activity-log')->assertRedirect('/login');
    }

    public function test_filters_by_action_and_malaysian_day_and_pages(): void
    {
        $boss = $this->admin(RoleName::SuperAdmin);
        $log = function (string $time, ActivityAction $action) use ($boss) {
            $this->travelTo($time);
            app(ActivityLogger::class)->log($boss, $action, $boss, $time);
        };
        // midnight in Malaysia is 16:00 UTC
        $log('2026-12-27 15:59:59', ActivityAction::Login);
        $log('2026-12-27 16:00:00', ActivityAction::Logout);
        $log('2026-12-28 15:59:59', ActivityAction::Login);
        $log('2026-12-28 16:00:00', ActivityAction::Login);
        $this->travelTo('2026-12-28 17:00:00');
        $this->actingAs($boss);
        $count = fn (string $query) => $this->get('/activity-log?'.$query)->assertOk()->viewData('logs')->total();

        $this->assertSame(2, $count('from=2026-12-28&to=2026-12-28'));
        $this->assertSame(1, $count('from=2026-12-28&to=2026-12-28&action=admin.login'));
        $this->assertSame(3, $count('from=2026-12-28'));
        $this->assertSame(1, $count('to=2026-12-27'));
        $this->assertSame(4, $count('action=x&from=2026-02-31&to[]=1&admin=x'));

        for ($i = 0; $i < 20; $i++) {
            $log('2026-12-28 16:30:00', ActivityAction::Login);
        }
        $first = $this->get('/activity-log?action=admin.login')->viewData('logs');
        $second = $this->get($first->nextPageUrl())->viewData('logs');
        $this->assertSame([20, 3, 23], [$first->count(), $second->count(), $second->total()]);
        $this->assertEmpty($first->pluck('id')->intersect($second->pluck('id')));
    }

    public function test_the_log_is_read_only(): void
    {
        $routes = collect(Route::getRoutes())->filter(fn ($route) => str_contains($route->uri(), 'log') && ! in_array($route->uri(), ['login', 'logout']));
        $this->assertSame([['activity-log', ['GET', 'HEAD']]], $routes->map(fn ($route) => [$route->uri(), $route->methods()])->values()->all());

        $boss = $this->admin(RoleName::SuperAdmin);
        app(ActivityLogger::class)->log($boss, ActivityAction::Login, $boss, 'Original');
        $this->actingAs($boss)->get('/activity-log')->assertOk()->assertDontSee('data-action=', false);
        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            $this->$method('/activity-log')->assertStatus(405);
        }
        $entry = AdminActivityLog::sole();
        $this->assertThrows(fn () => $entry->update(['description' => 'Changed']), LogicException::class);
        $this->assertThrows(fn () => $entry->delete(), LogicException::class);
        $this->assertSame('Original', AdminActivityLog::sole()->description);
    }

    public function test_text_in_the_log_is_shown_as_text(): void
    {
        $boss = $this->admin(RoleName::SuperAdmin);
        app(ActivityLogger::class)->log($boss, ActivityAction::Login, $boss, '<script>alert(1)</script>');
        foreach (['/activity-log', '/dashboard', "/admins/$boss->id"] as $url) {
            $this->actingAs($boss)->get($url)->assertOk()->assertDontSee('<script>alert(1)', false)->assertSee('<script>alert(1)');
        }
    }
}
