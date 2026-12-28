<?php

namespace Tests\Feature;

use App\Enums\ActivityAction;
use App\Enums\RoleName;
use App\Models\Admin;
use App\Models\Article;
use App\Models\ArticleCategory;
use App\Services\ActivityLogger;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_figures_match_the_database(): void
    {
        [$sleep, $food, $empty] = ArticleCategory::factory(3)->create();
        Article::factory(3)->for($sleep, 'category')->published()->create();
        Article::factory(2)->for($sleep, 'category')->create();
        Article::factory()->for($food, 'category')->create();
        Article::factory(4)->for($food, 'category')->published()->create()->each->delete();
        Admin::factory()->blocked()->create();
        $boss = Admin::factory()->withRole(RoleName::SuperAdmin)->create();
        $page = $this->actingAs($boss)->get('/dashboard')->assertOk();

        // counted again with plain SQL
        $prefix = DB::getTablePrefix();
        $sql = fn (string $query) => (int) DB::selectOne("select count(*) as n from {$prefix}$query")->n;
        $this->assertSame($sql('articles where deleted_at is null'), $page->viewData('total'));
        $this->assertSame(6, $page->viewData('total'));
        foreach ($page->viewData('statuses') as [$status, $count]) {
            $this->assertSame($sql("articles where deleted_at is null and status = '$status->value'"), $count);
        }
        $this->assertSame(['total' => $sql('admins'), 'blocked' => 1], $page->viewData('accounts'));
        $categories = $page->viewData('categories');
        $this->assertSame([[$sleep->id, 5, 3], [$food->id, 1, 0], [$empty->id, 0, 0]], $categories->map(fn ($c) => [$c->id, $c->articles_count, $c->published_count])->all());
        $this->assertSame($page->viewData('total'), $categories->sum('articles_count'));
        $page->assertSeeInOrder(['Articles', '6', 'Draft', '3', 'Pending', '0', 'Returned', '0', 'Published', '3', 'Categories', '3', 'Admin accounts', '2', '1 blocked']);
    }

    public function test_an_empty_system_shows_zeros(): void
    {
        $page = $this->actingAs(Admin::factory()->withRole(RoleName::SuperAdmin)->create())->get('/dashboard')->assertOk();
        $this->assertSame(0, $page->viewData('total'));
        $page->assertSee('There are no categories yet.')->assertSee('No activity yet.');
    }

    public function test_each_role_sees_only_what_it_may_see(): void
    {
        $people = array_map(fn (RoleName $role) => Admin::factory()->withRole($role)->create(), RoleName::cases());
        foreach ($people as $person) {
            app(ActivityLogger::class)->log($person, ActivityAction::Login, $person, "Entry-$person->id.");
        }
        [$boss, $admin, $moderator] = $people;
        $open = fn (Admin $as) => $this->actingAs($as)->get('/dashboard')->assertOk();

        $open($boss)->assertSee('Admin accounts')->assertSee('Open review queue')->assertSee("Entry-$admin->id.")->assertSee("Entry-$moderator->id.");
        $open($admin)->assertDontSee('Admin accounts')->assertDontSee('eview queue')->assertSee('My submissions')->assertSee("Entry-$admin->id.")->assertDontSee("Entry-$boss->id.")
            ->assertSee('href="'.route('categories.index').'"', false);
        $open($moderator)->assertDontSee('Admin accounts')->assertDontSee('eview queue')->assertDontSee('My submissions')->assertSee("Entry-$moderator->id.")->assertDontSee("Entry-$boss->id.")
            ->assertDontSee('href="'.route('categories.index').'"', false);
    }

    public function test_the_figures_of_each_role_count_only_its_articles(): void
    {
        [$boss, $admin, $moderator] = array_map(fn (RoleName $role) => Admin::factory()->withRole($role)->create(), RoleName::cases());
        $category = ArticleCategory::factory()->create();
        foreach ([[$admin, ['draft' => 2, 'pending' => 1, 'returned' => 1, 'published' => 1]], [$boss, ['draft' => 3, 'pending' => 2, 'published' => 4]]] as [$author, $numbers]) {
            foreach ($numbers as $status => $count) {
                Article::factory($count)->for($category, 'category')->for($author, 'author')->create(['status' => $status, 'review_note' => $status === 'returned' ? 'Please add a date.' : null]);
            }
        }
        $figures = function (Admin $as) {
            $page = $this->actingAs($as)->get('/dashboard')->assertOk();
            $this->assertSame($page->viewData('total'), $page->viewData('categories')->sum('articles_count'));

            return [$page->viewData('total'), collect($page->viewData('statuses'))->mapWithKeys(fn ($s) => [$s[0]->value => $s[1]])->all()];
        };
        $this->assertSame([14, ['draft' => 5, 'pending' => 3, 'returned' => 1, 'published' => 5]], $figures($boss));
        $this->assertSame([5, ['draft' => 2, 'pending' => 1, 'returned' => 1, 'published' => 1]], $figures($admin));
        $this->assertSame([9, ['pending' => 3, 'returned' => 1, 'published' => 5]], $figures($moderator));
        $this->actingAs($admin)->get('/dashboard')->assertSee('Please add a date.');
    }
}
