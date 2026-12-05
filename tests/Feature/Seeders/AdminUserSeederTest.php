<?php

namespace Tests\Feature\Seeders;

use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class AdminUserSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_configured_admin_account(): void
    {
        config()->set('hive.admin.name', 'Hive Admin');
        config()->set('hive.admin.email', 'admin@hive.test');
        config()->set('hive.admin.password', 'admin-test-password');
        app(AdminUserSeeder::class)->run();

        $admin = User::query()->where('email', 'admin@hive.test')->firstOrFail();
        $this->assertSame('Hive Admin', $admin->name);
        $this->assertSame(User::ROLE_ADMIN, $admin->role);
        $this->assertTrue(password_verify('admin-test-password', $admin->password));
    }

    public function test_seeder_promotes_existing_account_without_changing_password(): void
    {
        config()->set('hive.admin.name', 'Hive Admin');
        config()->set('hive.admin.email', 'admin@hive.test');
        config()->set('hive.admin.password', 'new-admin-password');
        $user = User::factory()->create([
            'email' => 'admin@hive.test',
            'password' => 'original-password',
            'role' => User::ROLE_OPERATOR,
        ]);

        app(AdminUserSeeder::class)->run();

        $this->assertSame(User::ROLE_ADMIN, $user->fresh()->role);
        $this->assertTrue(password_verify('original-password', $user->fresh()->password));
    }

    public function test_seeder_rejects_missing_or_invalid_admin_email(): void
    {
        config()->set('hive.admin.email', 'not-an-email');
        $this->expectException(RuntimeException::class);

        app(AdminUserSeeder::class)->run();
    }
}
