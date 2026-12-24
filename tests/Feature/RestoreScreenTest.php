<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Settings → Backup → Restore (KNOWN_ISSUES D7). DatabaseMigrations for the same reason as BackupTest. */
class RestoreScreenTest extends TestCase
{
    use DatabaseMigrations;

    private string $localDir;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->localDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'aushvan-restore-test-'.getmypid().'-'.bin2hex(random_bytes(3));
        File::ensureDirectoryExists($this->localDir);
        config(['shop.backup.local_dir' => $this->localDir, 'shop.backup.keep_local' => 3]);

        $this->seed(DemoDataSeeder::class);
        $this->owner = User::where('username', 'owner')->sole();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->localDir);
        parent::tearDown();
    }

    private function backup(): Backup
    {
        $id = $this->actingAs($this->owner)->postJson('/api/v1/backups')->assertCreated()->json('id');

        return Backup::findOrFail($id);
    }

    public function test_owner_restores_a_listed_backup_with_password_and_the_typed_word(): void
    {
        $backup = $this->backup();
        $before = Product::count();
        Product::query()->orderBy('id')->first()->delete(); // something to undo
        $this->assertSame($before - 1, Product::count());

        // Another browser's session and a phone's token: both must be gone once the users are the backup's.
        DB::table('sessions')->insert(['id' => str_repeat('s', 40), 'user_id' => $this->owner->id, 'payload' => 'x', 'last_activity' => time()]);
        $this->owner->createToken('phone');

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/backups/{$backup->id}/restore", ['password' => 'demo-pass-123', 'confirm' => 'restore'])
            ->assertOk()->assertJsonPath('restored', true);

        $this->assertSame($before, Product::count());
        $this->assertSame(0, DB::table('sessions')->count(), 'every browser signs in again after a restore');
        $this->assertSame(0, DB::table('personal_access_tokens')->count(), 'every phone signs in again after a restore');
        $this->assertSame($before, $response->json('counts.products'));
        $safety = Backup::where('kind', 'before_restore')->sole();
        $this->assertTrue($safety->isVerified());
        $this->assertSame($safety->file_name, $response->json('safety_backup'));
        $this->assertFileExists($backup->local_path); // the restored file was kept out of retention
        $this->assertTrue(AuditLog::where('action', 'backup.restored')->exists());
    }

    public function test_a_wrong_password_or_word_restores_nothing_and_wrong_passwords_are_counted(): void
    {
        $backup = $this->backup();
        Product::query()->orderBy('id')->first()->delete();
        $count = Product::count();

        $this->actingAs($this->owner)
            ->postJson("/api/v1/backups/{$backup->id}/restore", ['password' => 'nope-nope-1', 'confirm' => 'RESTORE'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->actingAs($this->owner)
            ->postJson("/api/v1/backups/{$backup->id}/restore", ['password' => 'demo-pass-123', 'confirm' => 'yes'])
            ->assertStatus(422)->assertJsonValidationErrors('confirm');
        $this->assertSame($count, Product::count());
        $this->assertFalse(Backup::where('kind', 'before_restore')->exists());

        for ($i = 0; $i < 4; $i++) {
            $this->postJson("/api/v1/backups/{$backup->id}/restore", ['password' => 'nope-nope-1', 'confirm' => 'RESTORE'])->assertStatus(422);
        }
        $this->postJson("/api/v1/backups/{$backup->id}/restore", ['password' => 'demo-pass-123', 'confirm' => 'RESTORE'])
            ->assertStatus(409)->assertJsonPath('code', 'too_many_attempts');
    }

    public function test_only_an_owner_may_restore_and_only_a_backup_whose_file_exists(): void
    {
        $backup = $this->backup();

        $manager = User::where('username', 'manager')->sole();
        $manager->givePermissionTo('backup.manage');
        $this->actingAs($manager)
            ->postJson("/api/v1/backups/{$backup->id}/restore", ['password' => 'demo-pass-123', 'confirm' => 'RESTORE'])
            ->assertForbidden();

        File::delete($backup->local_path);
        $this->actingAs($this->owner)
            ->postJson("/api/v1/backups/{$backup->id}/restore", ['password' => 'demo-pass-123', 'confirm' => 'RESTORE'])
            ->assertStatus(409)->assertJsonPath('code', 'backup_file_gone');

        $this->actingAs($this->userWithRole(RoleName::Cashier))
            ->postJson("/api/v1/backups/{$backup->id}/restore", ['password' => 'x', 'confirm' => 'RESTORE'])
            ->assertForbidden();
    }
}
