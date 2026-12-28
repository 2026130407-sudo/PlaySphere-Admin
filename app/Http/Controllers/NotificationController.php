<?php

namespace App\Http\Controllers;

use App\Enums\ArticleStatus;
use App\Enums\NotificationType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Always searches in the notifications of the logged-in administrator, so nobody reaches those of others. */
class NotificationController extends Controller
{
    public function index(Request $request): View
    {
        return view('notifications.index', [
            'notifications' => $request->user()->notifications()->with('article')->latest('id')->paginate(15),
        ]);
    }

    /** Marks it as read and goes to the article, or to its review when that is still waiting. */
    public function open(Request $request, int $notification): RedirectResponse
    {
        $notification = $request->user()->notifications()->with('article')->findOrFail($notification);
        $notification->markAsRead();
        $article = $notification->article;

        if (! $article || $request->user()->cannot('view', $article)) {
            return redirect()->route('notifications.index')->with('error', 'This article is not available any more.');
        }

        $review = $notification->type === NotificationType::ReviewNeeded && $article->status === ArticleStatus::Pending && $request->user()->can('review-articles');

        return redirect()->route($review ? 'reviews.show' : 'articles.show', $article);
    }

    public function read(Request $request, int $notification): RedirectResponse
    {
        $request->user()->notifications()->findOrFail($notification)->markAsRead();

        return back();
    }

    public function readAll(Request $request): RedirectResponse
    {
        $request->user()->notifications()->whereNull('read_at')->update(['read_at' => now()]);

        return redirect()->route('notifications.index')->with('status', 'All notifications are marked as read.');
    }
}
