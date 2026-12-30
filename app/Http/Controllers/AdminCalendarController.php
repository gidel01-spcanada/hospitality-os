<?php

namespace App\Http\Controllers;

use App\Models\ExternalCalendarEvent;
use App\Models\ExternalCalendarFeed;
use App\Models\Property;
use App\Services\CalendarFeedSyncService;
use App\Support\CalendarFeedUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AdminCalendarController extends Controller
{
    public function index(Property $property)
    {
        $this->authorizeProperty($property);

        $feeds = $property->calendarFeeds()->latest()->get();

        return view('admin.properties.calendar', compact('property', 'feeds'));
    }

    public function createFeed(Property $property): \Illuminate\View\View
    {
        $this->authorizeProperty($property);

        return view('admin.properties.calendar-feed-form', ['property' => $property, 'feed' => null]);
    }

    public function storeFeed(Request $request, Property $property, CalendarFeedSyncService $service): RedirectResponse
    {
        $this->authorizeProperty($property);

        $validated = $this->validateFeed($request);

        $feed = $property->calendarFeeds()->create([
            'name' => $validated['name'],
            'provider' => $validated['provider'],
            'url' => $validated['url'],
            'is_enabled' => $request->boolean('is_enabled'),
            'status' => 'stale',
            'sync_interval_minutes' => 15,
        ]);

        $synced = $feed->is_enabled && $service->sync($feed);

        return redirect()->to(route('admin.properties.edit', $property) . '#calendars')->with(
            match (true) {
                $synced => 'success',
                $feed->is_enabled => 'error',
                default => 'success',
            },
            match (true) {
                $synced => __('messages.flash.calendar_saved_and_synced'),
                $feed->is_enabled => __('messages.flash.calendar_saved_sync_failed'),
                default => __('messages.flash.calendar_saved'),
            },
        );
    }

    public function syncFeed(Property $property, ExternalCalendarFeed $feed, CalendarFeedSyncService $service): RedirectResponse
    {
        $this->authorizeProperty($property);
        abort_unless($feed->property_id === $property->id, 404);

        $synced = $service->sync($feed);

        return redirect()->to(route('admin.properties.edit', $property) . '#calendars')->with(
            $synced ? 'success' : 'error',
            $synced ? __('messages.flash.calendar_synced') : __('messages.flash.calendar_sync_failed'),
        );
    }

    public function editFeed(Property $property, ExternalCalendarFeed $feed): \Illuminate\View\View
    {
        $this->authorizeProperty($property);
        abort_unless($feed->property_id === $property->id, 404);

        return view('admin.properties.calendar-feed-form', ['property' => $property, 'feed' => $feed]);
    }

    public function updateFeed(Request $request, Property $property, ExternalCalendarFeed $feed): RedirectResponse
    {
        $this->authorizeProperty($property);
        abort_unless($feed->property_id === $property->id, 404);

        $validated = $this->validateFeed($request);

        $feed->update([
            'name' => $validated['name'],
            'provider' => $validated['provider'],
            'url' => $validated['url'],
            'is_enabled' => $request->boolean('is_enabled'),
            'status' => $feed->url !== $validated['url'] ? 'stale' : $feed->status,
        ]);

        return redirect()->to(route('admin.properties.edit', $property) . '#calendars')->with('success', __('messages.flash.calendar_updated'));
    }

    public function deleteFeed(Property $property, ExternalCalendarFeed $feed): RedirectResponse
    {
        $this->authorizeProperty($property);
        abort_unless($feed->property_id === $property->id, 404);
        $feed->events()->delete();
        $feed->delete();

        return redirect()->to(route('admin.properties.edit', $property) . '#calendars')->with('success', __('messages.flash.calendar_deleted'));
    }

    public function export(Property $property)
    {
        $this->authorizeProperty($property);

        return $this->buildCalendarResponse($property);
    }

    public function rotatePublicExportToken(Property $property): RedirectResponse
    {
        $this->authorizeProperty($property);
        $property->update(['calendar_export_token' => Str::random(64)]);

        return redirect()->route('admin.properties.calendar', $property)
            ->with('success', __('messages.flash.calendar_token_rotated'));
    }

    public function publicExport(Property $property, string $token)
    {
        abort_unless($property->calendar_export_token && hash_equals($property->calendar_export_token, $token), 404);

        return $this->buildCalendarResponse($property);
    }

    private function buildCalendarResponse(Property $property)
    {
        $events = $property->reservations()->native()->whereIn('status', ['confirmed', 'checked_in', 'completed'])->get()->map(function ($reservation) {
            return [
                'uid' => 'reservation-' . $reservation->id,
                'summary' => 'Unavailable',
                'start' => $reservation->check_in->format('Ymd'),
                'end' => $reservation->check_out->format('Ymd'),
            ];
        })->all();

        $blocks = $property->availabilityBlocks()->get()->map(function ($block) {
            return [
                'uid' => 'block-' . $block->id,
                'summary' => 'Unavailable',
                'start' => $block->start_date->format('Ymd'),
                'end' => $block->end_date->format('Ymd'),
            ];
        })->all();

        $calendar = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Afrik Appart//Calendar//EN\r\nCALSCALE:GREGORIAN\r\n";

        foreach (array_merge($events, $blocks) as $event) {
            $calendar .= "BEGIN:VEVENT\r\nUID:" . $event['uid'] . "\r\nDTSTART:" . $event['start'] . "\r\nDTEND:" . $event['end'] . "\r\nSUMMARY:" . str_replace(["\r", "\n"], '', $event['summary']) . "\r\nEND:VEVENT\r\n";
        }

        $calendar .= "END:VCALENDAR\r\n";

        return response($calendar, 200, [
            'Content-Type' => 'text/calendar; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . Str::slug($property->slug) . '-calendar.ics"',
        ]);
    }

    private function authorizeProperty(Property $property): void
    {
        abort_unless(auth()->user()?->managesEstablishment($property->establishment_id), 403, __('messages.errors.establishment_manager_required'));
    }

    private function validateFeed(Request $request): array
    {
        try {
            $validated = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'provider' => ['required', 'in:booking,airbnb,vrbo,other'],
                'url' => ['required', 'url', 'max:2048'],
                'is_enabled' => ['sometimes', 'boolean'],
            ]);
            $this->validateFeedUrl($validated['url']);

            return $validated;
        } catch (ValidationException $exception) {
            // Validation errors flash old input to the session, which may be unencrypted.
            $request->replace($request->except('url'));
            $request->query->remove('url');
            throw $exception;
        }
    }

    private function validateFeedUrl(string $url): void
    {
        try {
            app(CalendarFeedUrl::class)->assertPublic($url);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['url' => $exception->getMessage()]);
        }
    }
}
