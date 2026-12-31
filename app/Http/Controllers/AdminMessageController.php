<?php

namespace App\Http\Controllers;

use App\Models\Establishment;
use App\Models\MessageThread;
use App\Models\Reservation;
use App\Services\MessageEmailService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminMessageController extends Controller
{
    public function index(): View
    {
        $threads = $this->tenantThreads()->with(['customer', 'establishment', 'messages' => fn ($query) => $query->latest()->limit(1)])->latest('updated_at')->get();

        return view('messages.index', ['threads' => $threads, 'establishments' => collect(), 'isStaff' => true]);
    }

    public function show(MessageThread $thread): View
    {
        abort_unless($this->belongsToCurrentTenant($thread), 403);

        $thread->load(['customer', 'establishment', 'messages.sender', 'messages.reservation']);
        $reservation = $thread->messages
            ->filter(fn ($message) => $message->reservation !== null)
            ->sortByDesc('created_at')
            ->first()?->reservation;
        $reservation ??= Reservation::query()
            ->where(fn ($query) => $query->where('user_id', $thread->customer_id)->orWhere('email', $thread->customer->email))
            ->whereHas('property', fn ($query) => $query->where('establishment_id', $thread->establishment_id))
            ->latest()
            ->first();

        return view('messages.thread', ['thread' => $thread, 'isStaff' => true, 'reservation' => $reservation]);
    }

    public function reply(Request $request, MessageThread $thread, MessageEmailService $emailService): RedirectResponse
    {
        abort_unless($this->belongsToCurrentTenant($thread), 403);

        $validated = $request->validate([
            'reservation_id' => ['nullable', 'integer', 'exists:reservations,id'],
            'body' => ['required', 'string', 'max:5000'],
        ]);
        $reservation = null;
        if (! empty($validated['reservation_id'])) {
            $reservation = Reservation::query()
                ->whereKey($validated['reservation_id'])
                ->whereHas('property', fn ($query) => $query->where('establishment_id', $thread->establishment_id))
                ->where(fn ($query) => $query
                    ->where('user_id', $thread->customer_id)
                    ->orWhereRaw('LOWER(email) = ?', [strtolower((string) $thread->customer->email)]))
                ->firstOrFail();
        }

        $thread->messages()->create([
            'sender_id' => $request->user()->id,
            'reservation_id' => $reservation?->id,
            'body' => $validated['body'],
        ]);
        $thread->touch();
        $emailService->queueForMessage($thread, $request->user(), $validated['body']);

        return redirect()->route('admin.messages.index')->with('status', __('messages.messages.sent'));
    }

    private function tenantThreads()
    {
        $user = auth()->user();

        return MessageThread::query()
            ->when(! $user?->isPlatformAdmin(), fn ($query) => $query->whereHas(
                'establishment',
                fn ($establishments) => $establishments->where('tenant_id', $user?->tenant_id),
            ))
            ->when($user && $user->isHost(), fn ($query) => $query->whereHas('establishment', fn ($q) => $q->whereIn('establishments.id', $user->establishments()->pluck('establishments.id'))));
    }

    private function belongsToCurrentTenant(MessageThread $thread): bool
    {
        $user = auth()->user();

        if (! $user?->isPlatformAdmin()
            && ! $thread->establishment()->where('tenant_id', $user?->tenant_id)->exists()) {
            return false;
        }

        return ! ($user && $user->isHost()) || $user->managesEstablishment($thread->establishment_id);
    }
}