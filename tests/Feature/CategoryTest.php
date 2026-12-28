<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Admin;
use App\Models\AdminActivityLog;
use App\Models\Article;
use App\Models\ArticleCategory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CategoryTest extends TestCase
{
    use DatabaseTransactions;

    private function as(RoleName $role): static
    {
        return $this->actingAs(Admin::factory()->withRole($role)->create());
    }

    public static function managers(): array
    {
        return [[RoleName::SuperAdmin], [RoleName::Admin]];
    }

    #[DataProvider('managers')]
    public function test_a_category_can_be_created_viewed_renamed_and_deleted(RoleName $role): void
    {
        $this->as($role);
        $this->get('/categories/create')->assertOk();
        $this->post('/categories', ['name' => '  Better Sleep  '])->assertRedirect('/categories')->assertSessionHas('status');
        $category = ArticleCategory::sole();
        $this->assertSame(['Better Sleep', 'better-sleep'], [$category->name, $category->slug]);

        $this->get('/categories')->assertOk()->assertSee('Better Sleep');
        $this->get("/categories/$category->id")->assertOk()->assertSee('better-sleep');
        $this->get("/categories/$category->id/edit")->assertOk()->assertSee('value="Better Sleep"', false);

        $this->put("/categories/$category->id", ['name' => 'Rest'])->assertRedirect('/categories');
        $this->assertSame(['Rest', 'better-sleep'], [$category->fresh()->name, $category->fresh()->slug]);

        $this->delete("/categories/$category->id")->assertSessionHas('status');
        $this->assertModelMissing($category);
        $this->assertSame(['category.create', 'category.update', 'category.delete'], AdminActivityLog::orderBy('id')->pluck('action')->all());
    }

    public function test_the_name_is_checked(): void
    {
        $this->as(RoleName::Admin);
        $taken = ArticleCategory::factory()->create(['name' => 'Stress']);
        $other = ArticleCategory::factory()->create();

        foreach (['', 'x', str_repeat('a', 61), 'stress', ['array']] as $name) {
            $this->post('/categories', ['name' => $name])->assertSessionHasErrors('name');
            $this->put("/categories/$other->id", ['name' => $name])->assertSessionHasErrors('name');
        }

        $this->put("/categories/$taken->id", ['name' => 'Stress'])->assertSessionHasNoErrors();
        $this->assertSame(2, ArticleCategory::count());
    }

    public function test_names_that_give_the_same_slug_both_work(): void
    {
        $this->as(RoleName::Admin);
        foreach (['Mind Body', 'Mind-Body', '健康'] as $name) {
            $this->post('/categories', ['name' => $name])->assertSessionHasNoErrors();
        }
        $slugs = ArticleCategory::orderBy('id')->pluck('slug');
        $this->assertSame(['mind-body', 'mind-body-2'], $slugs->take(2)->all());
        $this->assertNotEmpty($slugs[2]);
    }

    public function test_a_category_with_articles_is_not_deleted_even_if_they_are_in_the_bin(): void
    {
        $this->as(RoleName::SuperAdmin);
        $article = Article::factory()->create();
        $url = "/categories/$article->category_id";

        $this->delete($url)->assertSessionHas('error');
        $article->delete();
        $this->delete($url)->assertSessionHas('error');
        $this->assertModelExists($article->category);
        $this->get('/categories')->assertSee('1 in bin')->assertDontSee('Delete this category?');
    }

    public function test_moderators_and_guests_are_refused(): void
    {
        $category = ArticleCategory::factory()->create();
        $calls = [['get', '/categories'], ['get', '/categories/create'], ['post', '/categories'], ['get', "/categories/$category->id"],
            ['get', "/categories/$category->id/edit"], ['put', "/categories/$category->id"], ['delete', "/categories/$category->id"]];

        foreach ($calls as [$method, $url]) {
            $this->$method($url)->assertRedirect('/login');
        }
        $this->as(RoleName::Moderator)->get('/dashboard')->assertDontSee('href="'.route('categories.index').'"', false);
        foreach ($calls as [$method, $url]) {
            $this->$method($url)->assertForbidden();
        }
        $this->assertModelExists($category);
    }

    public function test_the_list_has_pages(): void
    {
        ArticleCategory::factory(11)->create();
        $this->as(RoleName::Admin)->get('/categories')->assertViewHas('categories', fn ($page) => $page->count() === 10 && $page->total() === 11);
        $this->get('/categories?page=2')->assertViewHas('categories', fn ($page) => $page->count() === 1);
    }
}
