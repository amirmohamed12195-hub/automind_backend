<?php

use App\Jobs\PurgeExpiredData;
use App\Jobs\ReleaseStaleReportReservations;
use App\Jobs\SendMaintenanceReminders;
use App\Models\DeviceToken;
use App\Services\Auth\AppleAuthorizationService;
use Illuminate\Support\Facades\Schedule;

Schedule::job(new SendMaintenanceReminders, 'maintenance-reminders')->dailyAt('08:00')->withoutOverlapping()->onOneServer();
Schedule::job(new PurgeExpiredData, 'maintenance-reminders')->dailyAt('02:00')->withoutOverlapping()->onOneServer();
Schedule::command('automind:billing-sweep')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::job(new ReleaseStaleReportReservations, 'maintenance-reminders')->hourly()->withoutOverlapping()->onOneServer();
// Vehicle pictures now come only from reviewed transparent cutouts (automind:import-vehicle-png).
// automind:sync-vehicle-images stays available for manual runs; its Commons photos keep their backgrounds.
Schedule::call(function (): void {
    DeviceToken::query()
        ->where('enabled', true)
        ->where('last_seen_at', '<', now()->subDays(max(1, (int) config('services.fcm.stale_token_days', 90))))
        ->update(['enabled' => false, 'updated_at' => now()]);
})->name('prune-stale-device-tokens')->dailyAt('02:30')->withoutOverlapping()->onOneServer();

Schedule::call(fn () => app(AppleAuthorizationService::class)->revokePending())
    ->name('revoke-apple-authorizations')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();

Schedule::command('automind:reconcile-kashier')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
