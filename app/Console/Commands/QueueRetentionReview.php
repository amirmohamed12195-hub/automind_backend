<?php

namespace App\Console\Commands;

use App\Jobs\PurgeExpiredData;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Throwable;

class QueueRetentionReview extends Command
{
    protected $signature = 'automind:retention-review';

    protected $description = 'Queue the latest daily read-only retention review, including after missed cron ticks';

    public function handle(): int
    {
        // At 02:00 UTC a new window opens. The first successful tick wins.
        $window = now('UTC')->subHours(2)->toDateString();
        $path = storage_path('logs/retention-review.json');
        if (is_file($path) && (File::json($path)['window'] ?? '') === $window) {
            return self::SUCCESS;
        }

        $key = 'retention:review:'.$window;
        if (! Cache::add($key, true, now()->addMinutes(15))) {
            return self::SUCCESS;
        }

        try {
            $review = new PurgeExpiredData;
            $review->reviewOnly = true;
            dispatch($review->onQueue('maintenance-reminders'));
        } catch (Throwable $error) {
            Cache::forget($key);
            throw $error;
        }

        return self::SUCCESS;
    }
}
