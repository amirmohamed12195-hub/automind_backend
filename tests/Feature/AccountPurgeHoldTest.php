<?php

namespace Tests\Feature;

use App\Jobs\PurgeExpiredData;
use App\Models\User;
use App\Services\AccountDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AccountPurgeHoldTest extends TestCase
{
    use RefreshDatabase;

    public function test_hold_blocks_scheduled_manual_and_direct_purges(): void
    {
        $user = User::factory()->create(['deletion_requested_at' => now()->subYears(5)]);
        $user->delete();
        $original = storage_path();
        $temp = sys_get_temp_dir().'/automind-review-'.Str::uuid();
        File::ensureDirectoryExists($temp.'/app/private', 0700);
        File::ensureDirectoryExists($temp.'/logs', 0700);
        try {
            $this->app->useStoragePath($temp);
            touch(storage_path('app/private/account-purge.hold'));
            $this->assertTrue(AccountDeletionService::purgePaused());
            (new PurgeExpiredData)->handle();
            $snapshot = File::json(storage_path('logs/retention-review.json'));
            $this->assertSame('review-only', $snapshot['mode']);
            $this->assertTrue($snapshot['account_hold']);
            $this->assertSame(1, $snapshot['eligible_accounts']);
            $this->withSession([config('admin.session_key') => true])
                ->delete(route('admin.users.destroy', $user->id), ['confirmation' => $user->email])
                ->assertStatus(423);
            try {
                app(AccountDeletionService::class)->purge($user);
                $this->fail('Direct purge was allowed');
            } catch (HttpException $e) {
                $this->assertSame(423, $e->getStatusCode());
            }
            $this->assertTrue(User::onlyTrashed()->whereKey($user->id)->exists());
            $this->assertDatabaseMissing('audit_logs', ['action' => 'admin.web.user.permanently_deleted', 'target_id' => $user->id]);
        } finally {
            $this->app->useStoragePath($original);
            File::deleteDirectory($temp);
        }
    }

    public function test_late_tick_queues_once_and_next_window_runs_without_deleting_anything(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-16 23:40:00 UTC'));
        $user = User::factory()->create(['deletion_requested_at' => now()->subYears(5)]);
        $user->delete();
        $original = storage_path();
        $temp = sys_get_temp_dir().'/automind-review-'.Str::uuid();
        File::ensureDirectoryExists($temp.'/logs', 0700);
        try {
            $this->app->useStoragePath($temp);
            \Illuminate\Support\Facades\Queue::fake();
            $this->artisan('automind:retention-review')->assertSuccessful();
            $this->artisan('automind:retention-review')->assertSuccessful();
            \Illuminate\Support\Facades\Queue::assertPushed(PurgeExpiredData::class, 1);
            \Illuminate\Support\Facades\Queue::assertPushed(PurgeExpiredData::class, function ($job) {
                $this->assertTrue($job->reviewOnly);
                $this->assertSame('maintenance-reminders', $job->queue);
                $job->handle();

                return true;
            });
            $this->assertTrue(User::onlyTrashed()->whereKey($user->id)->exists());
            $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-17 01:59:00 UTC'));
            $this->artisan('automind:retention-review')->assertSuccessful();
            \Illuminate\Support\Facades\Queue::assertPushed(PurgeExpiredData::class, 1);
            $this->travel(2)->minutes();
            $this->artisan('automind:retention-review')->assertSuccessful();
            \Illuminate\Support\Facades\Queue::assertPushed(PurgeExpiredData::class, 2);
        } finally {
            $this->app->useStoragePath($original);
            File::deleteDirectory($temp);
            $this->travelBack();
        }
    }
}
