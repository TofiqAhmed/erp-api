<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Modules\Access\Models\LoginEvent;
use App\Modules\Access\Services\LoginRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LoginEventTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'http://localhost:5173';

    private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1';

    private function login(string $email, string $password, array $headers = []): TestResponse
    {
        return $this->withHeaders(['Origin' => self::ORIGIN, 'User-Agent' => self::IPHONE, ...$headers])
            ->postJson('/api/v1/login', ['email' => $email, 'password' => $password]);
    }

    public function test_a_sign_in_is_recorded_with_its_device_ip_and_place(): void
    {
        $user = User::factory()->create(['email' => 'ali@example.test']);

        $this->login('ali@example.test', 'password', [
            'CF-IPCountry' => 'SA', 'CF-IPCity' => 'Jeddah', 'CF-IPLatitude' => '21.4858', 'CF-IPLongitude' => '39.1925',
        ])->assertOk();

        $event = LoginEvent::sole();
        $this->assertSame($user->id, $event->user_id);
        $this->assertSame(LoginEvent::LOGIN, $event->event);
        $this->assertSame('127.0.0.1', $event->ip_address);
        $this->assertSame('Safari 17', $event->browser);
        $this->assertSame('iOS 17.4', $event->platform);
        $this->assertSame('mobile', $event->device_type);
        $this->assertSame('Jeddah', $event->city);
        $this->assertSame('SA', $event->country);
        $this->assertSame(21.4858, $event->latitude);

        $activity = Activity::query()->where('description', 'logged in')->sole();
        $this->assertSame('127.0.0.1', $activity->properties['ip']);
        $this->assertSame('Jeddah, SA', $activity->properties['location']);
    }

    public function test_wrong_passwords_and_deactivated_accounts_are_recorded_too(): void
    {
        $user = User::factory()->create(['email' => 'ali@example.test']);
        User::factory()->create(['email' => 'old@example.test', 'is_active' => false]);

        $this->login('ali@example.test', 'nope')->assertUnprocessable();
        $this->login('nobody@example.test', 'nope')->assertUnprocessable();
        $this->login('old@example.test', 'password')->assertUnprocessable();

        $this->assertSame(
            [[LoginEvent::FAILED, $user->id, 'ali@example.test'], [LoginEvent::FAILED, null, 'nobody@example.test'], [LoginEvent::BLOCKED, User::where('email', 'old@example.test')->value('id'), 'old@example.test']],
            LoginEvent::query()->orderBy('id')->get()->map(fn (LoginEvent $event) => [$event->event, $event->user_id, $event->email])->all(),
        );
        // No location without the headers that carry one.
        $this->assertNull(LoginEvent::first()->country);
    }

    public function test_only_a_super_admin_can_read_the_sign_in_history(): void
    {
        User::factory()->create(['email' => 'ali@example.test']);
        $this->login('ali@example.test', 'password')->assertOk();
        $this->login('ali@example.test', 'nope');
        $this->app['auth']->forgetGuards();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/login-events')->assertForbidden();

        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('Super Admin', 'web'));
        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/login-events?event=failed')->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.email', 'ali@example.test')
            ->assertJsonPath('data.0.device_type', 'mobile');
        $this->getJson('/api/v1/login-events?user=ali')->assertJsonPath('total', 2);
    }

    public function test_the_device_is_read_from_common_browsers(): void
    {
        $recorder = new LoginRecorder;

        $this->assertSame(
            ['browser' => 'Chrome 131', 'platform' => 'Windows 10/11', 'device_type' => 'desktop'],
            $recorder->device('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'),
        );
        $this->assertSame(
            ['browser' => 'Edge 131', 'platform' => 'Windows 10/11', 'device_type' => 'desktop'],
            $recorder->device('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0'),
        );
        $this->assertSame(
            ['browser' => 'Samsung Internet 25', 'platform' => 'Android 14', 'device_type' => 'mobile'],
            $recorder->device('Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/25.0 Chrome/121.0.0.0 Mobile Safari/537.36'),
        );
    }
}
