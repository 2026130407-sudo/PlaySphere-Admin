<?php

namespace App\Http\Controllers;

use App\Enums\ArticleStatus;
use App\Models\Article;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** "My submissions": the articles of the logged-in author and how far each one is. */
class SubmissionController extends Controller
{
    public function __invoke(Request $request): View
    {
        $status = is_string($request->query('status')) ? ArticleStatus::tryFrom($request->query('status')) : null;
        $mine = fn () => Article::where('admin_id', $request->user()->id);

        return view('submissions.index', [
            'articles' => $mine()->with('category')
                ->when($status, fn ($query) => $query->where('status', $status))
                ->latest('updated_at')->latest('id')->paginate(10)->appends(array_filter(['status' => $status?->value])),
            'status' => $status,
            'counts' => $mine()->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
        ]);
    }
}
