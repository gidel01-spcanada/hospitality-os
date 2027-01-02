<?php

namespace App\Support;

class ConciergeShiftSummary
{
    public static function make(array $metrics, $attentionItems, string $date, ?string $note = null): string
    {
        $lines = [__('messages.concierge.shift_summary_heading', ['date' => $date])];
        foreach ($metrics as $metric) {
            $lines[] = __('messages.concierge.shift_summary_metric', [
                'label' => $metric['label'],
                'completed' => $metric['completed'],
                'total' => $metric['total'],
            ]);
        }
        if ($attentionItems->isNotEmpty()) {
            $lines[] = '';
            $lines[] = __('messages.concierge.shift_attention_heading');
            foreach ($attentionItems as $item) {
                $lines[] = '- ' . $item['title'] . ' — ' . $item['detail'];
            }
        }
        if (filled($note)) {
            $lines[] = '';
            $lines[] = __('messages.concierge.shift_note_heading');
            $lines[] = trim($note);
        }

        return implode(PHP_EOL, $lines);
    }
}
