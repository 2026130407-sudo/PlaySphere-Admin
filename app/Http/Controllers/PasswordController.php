<?php

namespace App\Http\Controllers;

use App\Http\Requests\PasswordRequest;
use App\Models\Admin;
use App\Services\AdminAccounts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Changing the own password, and setting a new one for another administrator. */
class PasswordController extends Controller
{
    public function __construct(private AdminAccounts $accounts) {}

    public function edit(): View
    {
        return view('password.form', ['account' => null]);
    }

    public function update(PasswordRequest $request): RedirectResponse
    {
        $this->accounts->setPassword($request->user(), $request->user(), $request->validated('password'), $request->session()->getId());
        $request->session()->regenerate();

        return redirect()->route('dashboard')->with('status', 'Your password was changed. Other devices were logged out.');
    }

    public function editFor(Admin $admin): View
    {
        Gate::authorize('resetPassword', $admin);

        return view('password.form', ['account' => $admin]);
    }

    public function updateFor(PasswordRequest $request, Admin $admin): RedirectResponse
    {
        $this->accounts->setPassword($request->user(), $admin, $request->validated('password'));

        return redirect()->route('admins.show', $admin)->with('status', 'The password was reset. Give it to its owner privately and ask them to change it.');
    }
}
