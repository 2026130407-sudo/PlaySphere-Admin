<?php

namespace App\Providers;

use App\Enums\RoleName;
use App\Models\Admin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->protectDatabases();

        // one gate per permission, so controllers and views ask the same question
        foreach (array_keys(RoleName::PERMISSIONS) as $permission) {
            Gate::define($permission, fn (Admin $admin) => $admin->role->name->can($permission));
        }

        // one password rule for every place where a password is chosen (bcrypt reads 72 characters)
        Password::defaults(fn () => Password::min(8)->max(72)->letters()->numbers());

        Model::shouldBeStrict(! $this->app->isProduction());
        Paginator::useBootstrapFive();
    }

    /**
     * This project may only ever use its own databases, never the real "playsphere" one.
     * Commands that empty a database are always refused; the tests undo their own changes instead.
     */
    private function protectDatabases(): void
    {
        $name = (string) config('database.connections.'.config('database.default').'.database');

        if (! in_array($name, ['playsphere_admin_dev', 'playsphere_admin_test'], true)) {
            throw new RuntimeException('Stopped for safety: this project may not use the configured database.');
        }

        DB::prohibitDestructiveCommands();
    }
}
