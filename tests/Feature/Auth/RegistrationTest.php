<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;
use Tests\MemoryDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use MemoryDatabase;

    public function test_registration_provisions_private_free_workspace(): void
    {
        Notification::fake();
        $this->withoutVite()->get('/register')->assertOk();
        $this->post('/register', ['name' => 'Tim', 'email' => 'tim@example.org', 'password' => 'long-test-password', 'password_confirmation' => 'long-test-password', 'super_admin' => true])->assertRedirect('/verify-email');
        $user = User::sole();
        Notification::assertSentTo($user, VerifyEmail::class);
        $this->assertFalse($user->super_admin);
        $this->assertDatabaseHas('workspace_users', ['user_id' => $user->id, 'role' => 'owner']);
        $this->assertDatabaseHas('workspace_subscriptions', ['plan_id' => 1]);
        $this->get('/dashboard')->assertRedirect('/verify-email');
        $user->markEmailAsVerified();
        $this->actingAs($user)->get('/dashboard')->assertOk();
        $this->postJson('/linked-devices', ['name' => 'bad'])->assertForbidden();
    }
}
