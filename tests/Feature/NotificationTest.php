<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Admin;
use App\Models\AdminNotification;
use App\Models\Article;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use DatabaseTransactions;

    private Admin $boss;

    private Admin $admin;

    private Article $article;

    protected function setUp(): void
    {
        parent::setUp();
        $this->boss = Admin::factory()->withRole(RoleName::SuperAdmin)->create()->fresh();
        $this->admin = Admin::factory()->withRole(RoleName::Admin)->create()->fresh();
        $this->article = Article::factory()->for($this->admin, 'author')->create(['title' => 'Naps']);
        $this->article->sources()->create(['title' => 'S', 'url' => 'https://example.org', 'position' => 1]);
    }

    private function submit(): void
    {
        $this->actingAs($this->admin)->post("/articles/{$this->article->id}/submit");
    }

    private function review(string $decision): void
    {
        $this->actingAs($this->boss)->post("/reviews/{$this->article->id}/$decision", ['note' => 'Fix it', 'submission' => $this->article->latestSubmissionId()]);
    }

    public function test_every_step_informs_the_right_people(): void
    {
        $second = Admin::factory()->for($this->boss->role, 'role')->create();
        Admin::factory()->for($this->boss->role, 'role')->blocked()->create();
        Admin::factory()->withRole(RoleName::Moderator)->create();

        $sent = function (): array {
            $list = AdminNotification::orderBy('id')->get()->map(fn ($n) => [$n->admin_id, $n->type->value])->all();
            AdminNotification::query()->delete();

            return $list;
        };
        $received = [[$this->admin->id, 'submission_received'], [$this->boss->id, 'review_needed'], [$second->id, 'review_needed']];

        $this->submit();
        $this->assertSame($received, $sent());
        $this->review('return');
        $this->assertSame([[$this->admin->id, 'returned']], $sent());
        $this->submit();
        $this->assertStringContainsString('again after corrections', AdminNotification::where('admin_id', $this->boss->id)->value('message'));
        $this->assertSame($received, $sent());
        $this->review('approve');
        $this->assertSame([[$this->admin->id, 'approved']], $sent());
        $this->review('approve');
        $this->assertSame([], $sent(), 'a refused step sends nothing');
    }

    public function test_the_list_the_indicator_and_the_links(): void
    {
        $this->submit();
        $this->actingAs($this->boss)->get('/dashboard')->assertSee('Notifications, 1 unread');
        $note = $this->boss->notifications()->sole();
        $this->get('/notifications')->assertOk()->assertSee('submitted &quot;Naps&quot; for review', false);
        $this->patch("/notifications/$note->id/open")->assertRedirect("/reviews/{$this->article->id}");
        $this->assertNotNull($note->fresh()->read_at);
        $this->get('/dashboard')->assertSee('Notifications, 0 unread');

        $this->review('return');
        $this->patch("/notifications/$note->id/open")->assertRedirect("/articles/{$this->article->id}");

        $this->actingAs($this->admin);
        [$first, $last] = $this->admin->notifications()->orderBy('id')->get()->all();
        $this->from('/notifications')->patch("/notifications/$first->id/read")->assertRedirect('/notifications');
        $this->assertSame([false, true], [$first->fresh()->read_at === null, $last->fresh()->read_at === null]);
        $this->patch('/notifications/read');
        $this->assertSame(0, $this->admin->notifications()->whereNull('read_at')->count());

        $this->article->delete();
        $this->get('/notifications')->assertOk()->assertDontSee('Open article');
        $this->patch("/notifications/$last->id/open")->assertRedirect('/notifications')->assertSessionHas('error');
    }

    public function test_nobody_reaches_the_notifications_of_others(): void
    {
        $this->submit();
        $note = $this->boss->notifications()->sole();
        $this->actingAs($this->admin)->get('/notifications')->assertDontSee($note->message);
        $this->patch("/notifications/$note->id/open")->assertNotFound();
        $this->patch("/notifications/$note->id/read")->assertNotFound();
        $this->patch('/notifications/read');
        $this->assertNull($note->fresh()->read_at);
        $this->post('/logout');
        $this->get('/notifications')->assertRedirect('/login');
        $this->patch("/notifications/$note->id/read")->assertRedirect('/login');
    }
}
