<?php

namespace App\Services\Vehicles;

use App\Models\DiagnosticReport;
use App\Models\Vehicle;

/**
 * Keeps vehicles.health_score in step with the evidence the app has: the
 * latest diagnostic report and overdue maintenance. A report stops counting
 * after REPORT_RELEVANCE_DAYS, or once a maintenance record is dated after it
 * and none of the steps it asked for is still open: finishing one step of a
 * "tow the car" report must not turn the score back to 100.
 */
class VehicleHealthScore
{
    private const REPORT_RELEVANCE_DAYS = 120;

    private const SEVERITY_SCORE = ['critical' => 25, 'high' => 50, 'medium' => 70, 'low' => 85, 'unknown' => 80];

    private const DRIVING_CAP = ['towRequired' => 30, 'stopImmediately' => 30, 'stopSoon' => 55, 'driveWithCaution' => 75];

    public function calculate(Vehicle $vehicle): int
    {
        $score = 100;
        $report = DiagnosticReport::query()->where('vehicle_id', $vehicle->id)
            ->where('generated_at', '>=', now()->subDays(self::REPORT_RELEVANCE_DAYS))
            ->latest('generated_at')->first();
        if ($report !== null) {
            $serviced = $vehicle->maintenanceRecords()->whereDate('service_date', '>=', $report->generated_at->toDateString())->exists();
            $stepsLeft = $vehicle->reminders()->where('source_report_id', $report->id)->whereIn('status', ['pending', 'snoozed'])->exists();
            if (! $serviced || $stepsLeft) {
                $score = min(self::SEVERITY_SCORE[$report->severity] ?? 80, self::DRIVING_CAP[$report->driving_recommendation] ?? 100);
            }
        }
        $overdue = $vehicle->reminders()->where('status', 'pending')->where(function ($q) use ($vehicle) {
            $q->whereDate('due_date', '<', today());
            if ($vehicle->mileage_km !== null) {
                $q->orWhere('due_km', '<=', $vehicle->mileage_km);
            }
        })->count();

        return max(0, $score - min(20, $overdue * 5));
    }

    public function refresh(Vehicle $vehicle): int
    {
        $score = $this->calculate($vehicle);
        if ((int) $vehicle->health_score !== $score) {
            $vehicle->forceFill(['health_score' => $score])->saveQuietly();
        }

        return $score;
    }
}
