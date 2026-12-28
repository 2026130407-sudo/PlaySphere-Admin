<?php

namespace App\Http\Controllers;

use App\Enums\ArticleStatus;
use App\Enums\SubmissionAction;
use App\Models\Admin;
use App\Models\AdminActivityLog;
use App\Models\Article;
use App\Models\ArticleCategory;
use App\Models\ArticleSubmissionHistory;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * First page after login. Every figure is counted at that moment; articles in the bin are left out.
 * A Super Admin gets all articles, an Admin their own, a Moderator all but drafts (Article::countedFor).
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request): View
    {
        $admin = $request->user();
        $byStatus = Article::countedFor($admin)->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $statuses = ArticleStatus::casesFor($admin);
        $seesAll = $admin->can('view-submissions');
        $steps = fn () => ArticleSubmissionHistory::with(['article', 'admin'])
            ->whereHas('article', fn ($query) => $query->countedFor($admin))->latest('id')->limit(5);

        return view('dashboard', [
            'role' => $admin->role->name,
            'seesAll' => $seesAll,
            'total' => $byStatus->sum(),
            'statuses' => array_map(fn (ArticleStatus $status) => [$status, $byStatus->get($status->value, 0)], $statuses),
            'statusNames' => $statuses,
            'categories' => ArticleCategory::withCount([
                'articles' => fn ($query) => $query->countedFor($admin),
                ...collect($statuses)->mapWithKeys(fn (ArticleStatus $status) => [
                    'articles as '.$status->value.'_count' => fn ($query) => $query->countedFor($admin)->where('status', $status),
                ]),
            ])->orderByDesc('articles_count')->orderBy('name')->get(),
            // only counted for those who may see accounts
            'accounts' => $admin->can('manage-admins')
                ? ['total' => Admin::count(), 'blocked' => Admin::where('is_active', false)->count()]
                : null,
            // everyone's submissions and reviews, or for an author the changes to their own articles
            'submissions' => $seesAll ? $steps()->whereIn('action', SubmissionAction::SUBMISSIONS)->get() : null,
            'reviews' => $seesAll ? $steps()->whereIn('action', SubmissionAction::REVIEWS)->get() : null,
            'changes' => $seesAll ? null : $steps()->get(),
            // what the author has to correct first, then what is waiting
            'open' => $seesAll ? null : Article::countedFor($admin)->whereIn('status', [ArticleStatus::Returned, ArticleStatus::Pending])
                ->orderByRaw("status = 'returned' desc")->latest('updated_at')->limit(5)->get(),
            'logs' => AdminActivityLog::with('admin')->visibleTo($admin)->latest('id')->limit(6)->get(),
        ]);
    }
}
