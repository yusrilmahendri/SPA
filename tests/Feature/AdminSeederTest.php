<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminSeederTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'sapa.local_admin' => [
                'name' => 'Administrator',
                'email' => 'admin@gmail.com',
                'password' => '123456',
            ],
        ]);
        $this->artisan('migrate', ['--database' => 'sqlite'])->assertSuccessful();
    }

    public function test_local_administrator_is_verified_can_log_in_and_is_not_duplicated(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        $old = User::factory()->create(['email' => 'admin@example.test'])->refresh();
        Permission::create(['name' => 'extra']);
        $this->seed();
        $user = User::whereEmail('admin@gmail.com')->sole();
        $this->seed(AdminSeeder::class);
        $this->assertDatabaseCount('users', 2);
        $this->assertSame($old->getAttributes(), $old->fresh()->getAttributes());
        $this->assertSame($user->password, $user->fresh()->password);
        $this->assertTrue(Hash::check('123456', $user->password));
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame('Administrator', $user->name);
        $this->assertSame('admin', $user->roles()->sole()->name);
        $this->assertEqualsCanonicalizing(['admin', 'send', 'extra'], $user->roles()->sole()->permissions()->pluck('name')->all());

        $this->app->detectEnvironment(fn () => 'testing');
        $this->post('/login', ['email' => $user->email, 'password' => '123456'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
        $this->get('/dashboard')->assertOk();
        $this->get('/users')->assertOk();
    }

    public function test_production_ignores_local_credentials(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['sapa.password' => 'separate-bootstrap-password', 'sapa.admin' => 'owner@example.test']);
        app(AdminSeeder::class)->run();
        $this->assertDatabaseCount('users', 0);
        app(DatabaseSeeder::class)->run();
        $this->assertDatabaseMissing('users', ['email' => 'admin@gmail.com']);
        $this->assertFalse(Hash::check('123456', User::sole()->password));
    }
}
