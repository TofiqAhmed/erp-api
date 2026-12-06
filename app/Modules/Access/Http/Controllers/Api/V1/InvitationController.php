<?php

namespace App\Modules\Access\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Access\Http\Requests\AcceptInvitationRequest;
use App\Modules\Access\Notifications\WelcomeUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class InvitationController extends Controller
{
    /**
     * Lets the page behind an emailed link tell, before showing the form,
     * whether that link can still be used.
     */
    public function check(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string'], 'email' => ['required', 'email']]);

        $this->invitedUser($data['email'], $data['token']);

        return response()->json(['valid' => true]);
    }

    public function accept(AcceptInvitationRequest $request): JsonResponse
    {
        $data = $request->validated();
        $user = $this->invitedUser($data['email'], $data['token']);

        $user->forceFill([
            'name' => $data['name'],
            'password' => $data['password'],
            'is_active' => true,
            'invited_at' => null,
            'email_verified_at' => now(),
        ])->save();

        Password::broker('invites')->deleteToken($user);

        // The account already exists by now, so a mail problem is only logged.
        try {
            $user->notify(new WelcomeUser);
        } catch (TransportExceptionInterface $exception) {
            report($exception);
        }

        return response()->json(['message' => 'Invitation accepted.']);
    }

    private function invitedUser(string $email, string $token): User
    {
        $user = User::where('email', $email)->whereNotNull('invited_at')->first();

        if ($user === null || ! Password::broker('invites')->tokenExists($user, $token)) {
            throw ValidationException::withMessages([
                'token' => 'This invitation link is invalid or has expired.',
            ]);
        }

        return $user;
    }
}
