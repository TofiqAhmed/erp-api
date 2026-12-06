<?php

namespace Tests\Feature\Access;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Access\Notifications\UserInvitation;
use App\Modules\Access\Notifications\WelcomeUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserInvitationTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsManager(): void
    {
        Role::findOrCreate('Branch Manager', 'web');
        $manager = User::factory()->create();
        $manager->givePermissionTo(Permission::findOrCreate('organization.manage-users', 'web'));
        OrgScopeAssignment::create(['user_id' => $manager->id, 'scope_type' => 'global']);
        Sanctum::actingAs($manager);
    }

    /**
     * @param  array<int, string>  $emails
     * @return array<string, mixed>
     */
    private function payload(array $emails): array
    {
        return ['emails' => $emails, 'role' => 'Branch Manager', 'org_scope' => ['scope_type' => 'global']];
    }

    public function test_every_address_is_emailed_an_invitation_and_can_be_invited_again(): void
    {
        Notification::fake();
        $this->actingAsManager();

        $this->postJson('/api/v1/users/invite', $this->payload(['a@example.com', 'b@example.com']))
            ->assertOk()
            ->assertJsonPath('sent', ['a@example.com', 'b@example.com']);

        Notification::assertSentTo(User::whereIn('email', ['a@example.com', 'b@example.com'])->get(), UserInvitation::class);

        $this->postJson('/api/v1/users/invite', $this->payload(['a@example.com']))->assertOk();
        $this->assertSame(1, User::where('email', 'a@example.com')->count());
    }

    public function test_an_existing_account_cannot_be_invited(): void
    {
        $this->actingAsManager();
        User::factory()->create(['email' => 'a@example.com']);

        $this->postJson('/api/v1/users/invite', $this->payload(['a@example.com']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['emails.0']);
    }

    public function test_the_emailed_token_activates_the_account_only_once(): void
    {
        Notification::fake();
        $this->actingAsManager();
        $this->postJson('/api/v1/users/invite', $this->payload(['a@example.com']));
        $user = User::where('email', 'a@example.com')->firstOrFail();
        $token = Notification::sent($user, UserInvitation::class)->first()->token;
        $data = ['email' => 'a@example.com', 'name' => 'Ali', 'password' => 'Secret123', 'password_confirmation' => 'Secret123'];

        $link = ['email' => 'a@example.com', 'token' => $token];
        $this->postJson('/api/v1/invitations/check', $link)->assertOk();

        $this->postJson('/api/v1/invitations/accept', [...$data, 'token' => 'wrong'])->assertUnprocessable();
        $this->postJson('/api/v1/invitations/accept', [...$data, 'token' => $token])->assertOk();

        Notification::assertSentToTimes($user, WelcomeUser::class, 1);
        $user->refresh();
        $this->assertTrue($user->is_active);
        $this->assertNull($user->invited_at);
        $this->assertTrue(password_verify('Secret123', $user->password));

        $this->postJson('/api/v1/invitations/accept', [...$data, 'token' => $token])->assertUnprocessable();
        $this->postJson('/api/v1/invitations/check', $link)->assertUnprocessable();
    }
}
