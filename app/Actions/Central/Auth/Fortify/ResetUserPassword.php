<?php

namespace App\Actions\Central\Auth\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Models\Central\Audit\Activity;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        $user->getConnection()->transaction(function () use ($user, $input): void {
            $current = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $email = strtolower(trim($input['email'] ?? ''));
            $ownsEmail = $current->email === $email;
            $broker = Password::broker('central');
            if (! $ownsEmail || ! $broker instanceof PasswordBroker || ! $broker->tokenExists($current, $input['token'] ?? '')) {
                throw ValidationException::withMessages(['email' => 'Ce lien est invalide ou a expiré.']);
            }
            $invited = $email === $current->email && ! $current->hasVerifiedEmail() && Activity::forSubject($current)
                ->whereIn('event', ['account_invited', 'account_invitation_requested'])->exists();
            $current->forceFill(['password' => $input['password']]);
            if ($invited) {
                $current->email_verified_at = now();
            }
            $current->save();
            $broker->deleteToken($current);
            $user->setRawAttributes($current->getAttributes(), true);
            if ($invited) {
                activity()->performedOn($current)->event('account_invitation_accepted')
                    ->log('Invitation acceptée et adresse e-mail confirmée par le lien sécurisé.');
                $current->getConnection()->afterCommit(fn () => event(new Verified($current)));
            }
        }, 3);
    }
}
