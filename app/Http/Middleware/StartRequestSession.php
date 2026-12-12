<?php

namespace App\Http\Middleware;

use Illuminate\Session\Middleware\StartSession;

class StartRequestSession extends StartSession
{
    protected function saveSession($request): void
    {
        if (! $request->isPrecognitive()) {
            $request->session()->save();
        }
    }
}
