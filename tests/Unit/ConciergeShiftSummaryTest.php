<?php

namespace Tests\Unit;

use App\Support\ConciergeShiftSummary;
use Illuminate\Support\Collection;
use Tests\TestCase;

class ConciergeShiftSummaryTest extends TestCase
{
    public function test_summary_contains_metrics_attention_and_private_note(): void
    {
        app()->setLocale('en');
        $text = ConciergeShiftSummary::make(
            [['label' => 'Check-ins complete', 'completed' => 3, 'total' => 4]],
            collect([['title' => 'Payment overdue', 'detail' => 'Apartment 402']]),
            'Tuesday 2 Jan',
            'Keys for 401 are at reception.',
        );

        $this->assertStringContainsString('Shift handoff', $text);
        $this->assertStringContainsString('Check-ins complete: 3/4', $text);
        $this->assertStringContainsString('Payment overdue', $text);
        $this->assertStringContainsString('Keys for 401', $text);
    }
}
