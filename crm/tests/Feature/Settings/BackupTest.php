<?php

namespace Tests\Feature\Settings;

use App\Jobs\CreateBackup;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Backup\Backups;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BackupTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/crm-backups-'.uniqid();
        File::makeDirectory($this->dir);
        config(['crm.backups.path' => $this->dir, 'crm.backups.keep_days' => 14]);

        Role::findOrCreate(Roles::ADMIN);
        $this->admin = User::factory()->create()->assignRole(Roles::ADMIN);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function copyFrom(int $daysAgo): string
    {
        $at = now()->subDays($daysAgo);
        $name = 'crm-'.$at->format('Y-m-d-His').'.tar.gz';
        File::put("{$this->dir}/{$name}", 'copia');
        touch("{$this->dir}/{$name}", $at->timestamp);

        return $name;
    }

    public function test_old_copies_are_removed_but_the_last_three_always_stay(): void
    {
        $names = array_map($this->copyFrom(...), [0, 5, 13, 20, 40]);
        app(Backups::class)->prune();
        $this->assertSame(array_slice($names, 0, 3), array_column(app(Backups::class)->all(), 'name'));

        File::cleanDirectory($this->dir);
        array_map($this->copyFrom(...), [30, 31, 32, 33]);
        app(Backups::class)->prune();
        $this->assertCount(3, app(Backups::class)->all());
        $this->assertTrue(app(Backups::class)->status()['stale']);
    }

    public function test_downloading_asks_for_the_password_again(): void
    {
        $name = $this->copyFrom(0);
        $this->actingAs($this->admin);

        $this->get("/settings/backups/{$name}")->assertRedirect('/settings/backups');
        $this->post('/settings/backups/unlock', ['password' => 'mala'])->assertSessionHasErrors('password');
        $this->post('/settings/backups/unlock', ['password' => 'password']);
        $this->get("/settings/backups/{$name}")->assertOk()->assertDownload($name);
        $this->assertTrue(AuditLog::where('action', 'backup.downloaded')->exists());
        $this->get('/settings/backups/.env')->assertNotFound();

        $this->travel(11)->minutes();
        $this->get("/settings/backups/{$name}")->assertRedirect('/settings/backups');
    }

    public function test_only_admins_see_them_and_a_new_one_goes_to_the_queue(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create())->get('/settings/backups')->assertForbidden();

        $this->actingAs($this->admin)->post('/settings/backups')->assertSessionHas('success');
        Queue::assertPushed(CreateBackup::class);
    }

    public function test_a_failed_copy_is_shown_and_leaves_nothing_behind(): void
    {
        config(['crm.backups.dump_binary' => '/bin/false']);
        $service = new class extends Backups
        {
            protected function databaseConfig(): array
            {
                return config('database.connections.mariadb');
            }
        };

        try {
            $service->create();
            $this->fail('The copy should fail');
        } catch (\RuntimeException) {
        }

        $this->assertSame([], File::directories($this->dir));
        $this->actingAs($this->admin)->get('/settings/backups')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('status.ok', false)
            ->where('backups', []));
    }
}
