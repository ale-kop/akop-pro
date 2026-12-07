<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Auth\RevokeSessions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

class ResetPasswordController extends Controller
{
    public function create(string $token)
    {
        return view('auth.reset-password', [
            'token' => $token,
            'email' => request()->query('email', ''),
        ]);
    }

    public function store(ResetPasswordRequest $request, RevokeSessions $revokeSessions)
    {
        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) use ($revokeSessions) {
                $user->forceFill(['password' => $password])->save();

                // A reset is a change of password like the one on the profile,
                // and is more often the one made out of suspicion. Every session
                // goes, since this page is `guest` and keeps none.
                $revokeSessions->handle($user);

                event(new PasswordReset($user));
            }
        );

        // One answer for a bad token and for an address with no account, for
        // the reason `ForgotPasswordController` gives: the broker's own
        // `passwords.user` would tell a stranger who is a customer here.
        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => __(Password::INVALID_TOKEN),
            ]);
        }

        return response()->json([
            'message' => 'Senha redefinida com sucesso!',
            'type' => 'success',
            'redirect' => route('login.create'),
        ]);
    }
}
