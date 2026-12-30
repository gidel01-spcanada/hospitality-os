@props([
    'text' => '',
    'class' => 'review-quote',
    'quoted' => false,
])

@php
    $paragraphs = preg_split('/(?:\r?\n){2,}/', trim((string) $text)) ?: [];
@endphp

<p class="{{ $class }}">
    @if ($quoted)“@endif
    @foreach ($paragraphs as $index => $paragraph)
        @if ($index > 0)<br><br>@endif
        @if (preg_match('/^(Pros|Cons):\s*(.*)$/si', $paragraph, $matches))
            <strong>{{ $matches[1] }}:</strong>
            @if (trim($matches[2]) !== '') {!! nl2br(e(trim($matches[2]))) !!} @endif
        @else
            {!! nl2br(e($paragraph)) !!}
        @endif
    @endforeach
    @if ($quoted)”@endif
</p>
