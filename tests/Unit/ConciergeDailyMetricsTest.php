<?php

namespace Tests\Unit;

use App\Models\CleaningVisit;
use App\Models\Property;
use App\Models\Reservation;
use App\Support\ConciergeDailyMetrics;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConciergeDailyMetricsTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_metrics_report_operational_completion_without_finance(): void
    {
        $this->seed(DatabaseSeeder::class);
        $property = Property::query()->firstOrFail();
        $arrival = Reservation::query()->create([
            'property_id' => $property->id,
            'reservation_ref' => 'METRIC-ARRIVAL',
            'status' => 'checked_in',
            'check_in' => today(),
            'check_out' => today()->addDay(),
            'arrived_at' => now(),
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'metric-arrival@example.test',
            'total_amount' => 100000,
        ]);
        $arrival->handoverDocuments()->createMany([
            ['stage' => 'arrival', 'category' => 'meter', 'captured_by' => null],
            ['stage' => 'arrival', 'category' => 'signed_contract', 'captured_by' => null],
        ]);
        $cleaning = CleaningVisit::query()->create([
            'property_id' => $property->id,
            'assignee_name' => 'Metrics team',
            'scheduled_at' => today()->setTime(11, 0),
            'duration_minutes' => 90,
            'status' => 'completed',
        ]);

        $metrics = collect(ConciergeDailyMetrics::make(collect([$arrival]), collect([$cleaning]), today(), $property->establishment->tenant_id))->keyBy('key');

        $this->assertSame(1, $metrics['checkins']['completed']);
        $this->assertSame(1, $metrics['cleanings']['completed']);
        $this->assertSame(1, $metrics['evidence']['completed']);
        $this->assertArrayNotHasKey('amount', $metrics['checkins']);
    }
}
