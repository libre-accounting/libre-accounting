<?php

namespace App\Jobs\Middleware;

use App\Models\Auth\User;
use Closure;
use Illuminate\Support\Traits\Localizable;

/**
 * Runs a job in the name and language of the user who asked for it. Nobody is signed in on a worker.
 */
class ActAsUser
{
    use Localizable;

    public function __construct(protected User $user)
    {
        //
    }

    public function handle($job, Closure $next)
    {
        auth()->setUser($this->user);

        try {
            return $this->withLocale($this->user->locale, fn () => $next($job));
        } finally {
            auth()->forgetUser();
        }
    }
}
