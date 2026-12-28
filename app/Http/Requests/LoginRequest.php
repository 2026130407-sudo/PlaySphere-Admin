<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    private const MAX_PER_ACCOUNT = 5;

    private const MAX_PER_ADDRESS = 30;

    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:190'],
            'password' => ['required', 'string', 'max:72'],
        ];
    }

    /** Logs the administrator in, or stops with one message that is the same for every reason. */
    public function authenticate(): void
    {
        $limits = [$this->accountKey() => self::MAX_PER_ACCOUNT, 'login-ip|'.$this->ip() => self::MAX_PER_ADDRESS];

        foreach ($limits as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw ValidationException::withMessages([
                    'email' => 'Too many login attempts. Please try again in '.RateLimiter::availableIn($key).' seconds.',
                ]);
            }
        }

        $credentials = $this->only('email', 'password') + ['is_active' => true];

        if (! Auth::attempt($credentials, $this->boolean('remember'))) {
            array_map(fn (string $key) => RateLimiter::hit($key), array_keys($limits));

            throw ValidationException::withMessages(['email' => 'The email or password is not correct.']);
        }

        RateLimiter::clear($this->accountKey());
    }

    private function accountKey(): string
    {
        return 'login|'.Str::lower($this->string('email')).'|'.$this->ip();
    }
}
