<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Modules\Access\Notifications\ResetPasswordLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_an_existing_account_is_emailed_and_an_unknown_one_is_told(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->postJson('/api/v1/password/forgot', ['email' => $user->email])->assertOk();
        $this->postJson('/api/v1/password/forgot', ['email' => 'nobody@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => 'No account exists with this email.']);

        Notification::assertSentToTimes($user, ResetPasswordLink::class, 1);
        Notification::assertCount(1);
    }

    public function test_the_link_resets_the_password_only_once_and_expires(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $this->postJson('/api/v1/password/forgot', ['email' => $user->email]);
        $token = Notification::sent($user, ResetPasswordLink::class)->first()->token;
        $link = ['email' => $user->email, 'token' => $token];
        $data = [...$link, 'password' => 'NewSecret123', 'password_confirmation' => 'NewSecret123'];

        $this->postJson('/api/v1/password/check', $link)->assertOk();
        $this->travel(61)->minutes();
        $this->postJson('/api/v1/password/check', $link)->assertUnprocessable();
        $this->travelBack();

        $this->postJson('/api/v1/password/reset', $data)->assertOk();
        $this->assertTrue(password_verify('NewSecret123', $user->fresh()->password));

        $this->postJson('/api/v1/password/reset', $data)->assertUnprocessable();
        $this->postJson('/api/v1/password/check', $link)->assertUnprocessable();
    }
}
