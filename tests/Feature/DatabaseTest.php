<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Admin;
use App\Models\Article;
use App\Models\ArticleCategory;
use App\Models\ArticleSource;
use App\Providers\AppServiceProvider;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class DatabaseTest extends TestCase
{
    use DatabaseTransactions;

    public function test_tests_run_on_the_test_database_only(): void
    {
        $this->assertSame('playsphere_admin_test', DB::selectOne('select database() as d')->d);
    }

    public function test_the_application_refuses_the_real_database(): void
    {
        config(['database.connections.mysql.database' => 'playsphere']);
        $this->expectException(RuntimeException::class);
        (new AppServiceProvider($this->app))->boot();
    }

    public function test_the_database_account_cannot_open_the_real_database(): void
    {
        $this->expectException(QueryException::class);
        DB::select('select 1 from playsphere.users limit 1');
    }

    public function test_the_sample_data_is_complete_and_can_be_loaded_twice(): void
    {
        config(['playsphere.sample_admin_password' => 'Sample-password-1']);
        $this->seed();
        $this->seed();

        $this->assertSame([3, 9, 8, 24], [Admin::count(), Article::count(), ArticleCategory::count(), ArticleSource::count()]);
        $this->assertTrue(Admin::where('email', 'moderator@example.test')->firstOrFail()->hasRole(RoleName::Moderator));

        foreach (Article::with(['category', 'sources'])->get() as $article) {
            $this->assertNotEmpty($article->body);
            $this->assertNotEmpty($article->sources);
            $this->assertNotNull($article->published_at);
        }
    }

    public function test_no_sample_accounts_without_a_password_setting(): void
    {
        config(['playsphere.sample_admin_password' => null]);
        $this->seed();
        $this->assertSame(0, Admin::count());
    }

    public function test_a_category_or_role_in_use_cannot_be_deleted(): void
    {
        $this->seed();
        $this->assertThrows(fn () => Article::firstOrFail()->category->delete(), QueryException::class);
        $admin = Admin::factory()->create();
        $this->assertThrows(fn () => $admin->role->delete(), QueryException::class);
    }

    public function test_an_article_stays_when_its_author_is_removed(): void
    {
        $this->seed();
        $admin = Admin::factory()->create();
        $article = Article::firstOrFail();
        $article->author()->associate($admin)->save();
        $admin->delete();

        $this->assertNull($article->fresh()->admin_id);
    }

    public function test_the_first_super_admin_is_created_by_the_command(): void
    {
        $this->seed();
        $ask = fn (string $password, string $repeat) => $this->artisan('admin:create-super')
            ->expectsQuestion('Name', 'First Admin')->expectsQuestion('Email', 'first@example.test')
            ->expectsQuestion('Password (hidden while typing)', $password)->expectsQuestion('Repeat the password', $repeat);

        $ask('short1', 'short1')->assertFailed()->run();
        $ask('Long-enough-1', 'something else')->assertFailed()->run();
        $this->assertFalse(Admin::where('email', 'first@example.test')->exists());

        $ask('Long-enough-1', 'Long-enough-1')->assertSuccessful()->run();
        $admin = Admin::where('email', 'first@example.test')->firstOrFail();
        $this->assertTrue($admin->hasRole(RoleName::SuperAdmin));
        $this->assertTrue(Hash::check('Long-enough-1', $admin->password));
    }
}
