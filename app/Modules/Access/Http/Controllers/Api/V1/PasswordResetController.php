<?php

namespace App\Modules\Access\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Access\Notifications\ResetPasswordLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class PasswordResetController extends Controller
{
    /**
     * Emails a reset link, and says plainly when there is nothing to send.
     */
    public function send(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email']]);
        $user = $this->account($data['email']);

        if ($user === null) {
            $this->rejectEmail(User::where('email', $data['email'])->exists()
                ? 'This invitation has not been accepted yet. Please use the link in your invitation email.'
                : 'No account exists with this email.');
        }

        if ($user->is_active === false) {
            $this->rejectEmail('Your account has been deactivated.');
        }

        try {
            $status = Password::sendResetLink(
                ['email' => $user->email],
                fn (User $user, string $token) => $user->notify(new ResetPasswordLink($token)),
            );
        } catch (TransportExceptionInterface $exception) {
            report($exception);
            $this->rejectEmail('The email could not be sent. Please try again.');
        }

        // The broker allows one link per minute for each account.
        if ($status === Password::RESET_THROTTLED) {
            $this->rejectEmail('A link was just sent. Please wait a minute before asking again.');
        }

        return response()->json(['message' => 'A reset link has been sent to your email.']);
    }

    public function check(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string'], 'email' => ['required', 'email']]);
        $user = $this->account($data['email']);

        if ($user === null || ! Password::tokenExists($user, $data['token'])) {
            $this->rejectLink();
        }

        return response()->json(['valid' => true]);
    }

    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::min(8)->letters()->numbers()],
        ]);

        if ($this->account($data['email']) === null) {
            $this->rejectLink();
        }

        // The broker deletes the token on success, so a link works only once.
        $status = Password::reset($data, function (User $user, string $password): void {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
        });

        if ($status !== Password::PASSWORD_RESET) {
            $this->rejectLink();
        }

        return response()->json(['message' => 'Password reset.']);
    }

    /**
     * People who haven't accepted their invitation yet have no password to reset.
     */
    private function account(string $email): ?User
    {
        return User::where('email', $email)->whereNull('invited_at')->first();
    }

    private function rejectEmail(string $message): never
    {
        throw ValidationException::withMessages(['email' => $message]);
    }

    private function rejectLink(): never
    {
        throw ValidationException::withMessages([
            'token' => 'This reset link is invalid or has expired.',
        ]);
    }
}
