<!doctype html>
<html lang="{{ $locale }}">
<body style="margin:0;padding:24px;background:#f6f3ec;color:#1d2a2d;font-family:Arial,sans-serif">
    <main style="max-width:640px;margin:auto;padding:28px;border-radius:16px;background:#fff">
        <h1 style="margin:0 0 8px;color:#0a3f35">{{ __('messages.operations.digest_heading') }}</h1>
        <p>{{ __('messages.operations.digest_greeting', ['name' => $recipient_name]) }}</p>
        @foreach (['arrivals' => $arrivals, 'departures' => $departures, 'payments' => $payments, 'cleanings' => $cleanings] as $section => $items)
            @if ($items !== [])
                <section style="margin-top:24px">
                    <h2 style="margin-bottom:8px;font-size:18px">{{ __('messages.operations.digest_' . $section, ['count' => count($items)]) }}</h2>
                    <ul style="margin:0;padding-left:20px">
                        @foreach ($items as $item)
                            <li style="margin:8px 0">
                                @if ($section === 'cleanings')
                                    <strong>{{ $item['time'] }}</strong> · {{ $item['property'] }} · {{ $item['assignee'] }}
                                @else
                                    <strong>{{ $item['property'] }}</strong> · {{ $item['guest'] }} · {{ $item['reference'] }}@if($section === 'payments') · {{ $item['due_at'] }}@endif
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        @endforeach
        <p style="margin-top:28px"><a href="{{ $dashboard_url }}" style="display:inline-block;padding:12px 18px;border-radius:8px;background:#0f5b4c;color:#fff;text-decoration:none">{{ __('messages.operations.open_dashboard') }}</a></p>
    </main>
</body>
</html>
