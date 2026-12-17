<?php

namespace App\Jobs;

use App\Contracts\ObjectStorageProvider;
use App\Models\AiRun;
use App\Models\AuditLog;
use App\Models\DiagnosticMedia;
use App\Models\User;
use App\Models\WebhookReceipt;
use App\Services\AccountDeletionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

class PurgeExpiredData implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public bool $reviewOnly = false;

    public function handle(): void
    {
        $mediaCutoff = now()->subDays(config('automind.retention.raw_media_days'));
        $media = DiagnosticMedia::query()->whereNull('deleted_at')->where('created_at', '<', $mediaCutoff)
            ->whereHas('session', fn ($q) => $q->whereIn('status', ['completed', 'failed', 'cancelled']));
        $accounts = User::onlyTrashed()->where('deletion_requested_at', '<', now()->subDays(config('automind.retention.deleted_account_grace_days')));
        $paused = AccountDeletionService::purgePaused();
        if ($this->reviewOnly || $paused) {
            $result = [
                'window' => now('UTC')->subHours(2)->toDateString(),
                'completed_at' => now('UTC')->toIso8601String(),
                'mode' => 'review-only',
                'account_hold' => $paused,
                'eligible_accounts' => $accounts->count(),
                'expired_media' => $media->count(),
                'queue' => $this->queue,
            ];
            File::replace(storage_path('logs/retention-review.json'), json_encode($result, JSON_THROW_ON_ERROR));
            Log::info('retention.review.completed', $result);

            return;
        }

        $media->chunkById(100, function ($items): void {
            foreach ($items as $media) {
                app(ObjectStorageProvider::class)->delete($media->storage_disk, $media->storage_path);
                $media->update(['deleted_at' => now(), 'processing_status' => 'retention_deleted']);
            }
        });
        AiRun::query()->where('created_at', '<', now()->subDays(config('automind.retention.ai_metadata_days')))->update(['response_metadata_json' => null, 'raw_usage_json' => null]);
        AuditLog::query()->where('created_at', '<', now()->subDays(config('automind.retention.audit_days')))->delete();
        WebhookReceipt::query()->where('created_at', '<', now()->subDays(90))->delete();
        if (AccountDeletionService::purgePaused()) {
            return;
        }

        $accounts->each(fn (User $user) => app(AccountDeletionService::class)->purge($user));
    }
}
