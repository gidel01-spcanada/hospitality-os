<?php

namespace App\Http\Controllers;

use App\Models\AdminAvailabilityBlock;
use App\Models\Amenity;
use App\Models\Property;
use App\Models\PropertyFeature;
use App\Models\PropertyImage;
use App\Models\Establishment;
use App\Services\AvailabilityService;
use App\Services\PropertyCopyImprover;
use App\Services\AuditRecorder;
use App\Support\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Models\ExternalCalendarFeed;

class AdminPropertyController extends Controller
{
    private const MAX_PROPERTY_PHOTO_UPLOAD_BYTES = 3 * 1024 * 1024;

    public function create(): View
    {
        return view('admin.properties.create', [
            'establishments' => $this->manageableEstablishments(),
            'amenities' => Amenity::query()->with('category')->ordered()->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'establishment_id' => ['required', 'integer', $this->establishmentExistsRule()],
            'name' => ['required', 'string', 'max:255'],
            'property_type' => ['required', 'in:apartment,house,villa,studio,room,other'],
            'slug' => ['required', 'string', 'max:255', 'unique:properties,slug'],
            'nightly_rate_xof' => ['required', 'numeric', 'min:0'],
            'video_urls' => ['nullable', 'string', 'max:10000'],
            'minimum_stay' => ['required', 'integer', 'min:1'],
            'max_guests' => ['required', 'integer', 'min:1'],
            'bedrooms' => ['required', 'integer', 'min:0'],
            'bathrooms' => ['required', 'integer', 'min:0'],
            'beds' => ['required', 'integer', 'min:0'],
            'area' => ['nullable', 'numeric', 'min:0'],
            'area_unit' => ['nullable', 'in:m2,ft2'],
            'floor' => ['nullable', 'integer', 'min:0', 'max:200'],
            'wifi_ssid' => ['nullable', 'string', 'max:255'],
            'wifi_password' => ['nullable', 'string', 'max:500'],
            'wifi_notes' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', 'in:draft,published,archived'],
            'is_active' => ['sometimes', 'boolean'],
            'amenity_ids' => ['nullable', 'array'],
            'amenity_ids.*' => ['integer', $this->amenityExistsRule()],
        ]);

        $amenityIds = $validated['amenity_ids'] ?? [];
        unset($validated['amenity_ids']);
        $validated['video_urls'] = $this->normalizeVideoUrls($validated['video_urls'] ?? null);
        abort_unless(auth()->user()?->managesEstablishment((int) $validated['establishment_id']), 403, __('messages.errors.establishment_manager_required'));
        $validated['currency'] = Establishment::query()->findOrFail($validated['establishment_id'])->currency;
        $property = Property::query()->create($validated + [
            'is_published' => $validated['status'] === 'published',
        ]);
        $property->amenities()->sync($amenityIds);
        app(AuditRecorder::class)->action('amenities_synced', $property, ['amenity_ids' => $amenityIds]);

        return redirect()->route('admin.properties.edit', $property)->with('success', 'Property created successfully.');
    }

    public function index(Request $request): View
    {
        $establishments = $this->manageableEstablishments();
        $filters = $request->validate([
            'establishment' => ['nullable', 'integer', $this->establishmentExistsRule()],
            'status' => ['nullable', 'in:draft,published,archived'],
        ]);
        $establishmentId = $filters['establishment'] ?? null;
        $user = auth()->user();

        // Property has no tenant_id of its own, so it's scoped here through its establishment.
        $properties = Property::query()
            ->when($user && ! $user->isPlatformAdmin(), fn ($query) => $query->whereHas('establishment', fn ($query) => $query->where('tenant_id', $user->tenant_id)))
            ->when($user && $user->isHost(), fn ($query) => $query->whereIn('establishment_id', $establishments->pluck('id')))
            ->when($establishmentId, fn ($query) => $query->where('establishment_id', $establishmentId))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->with('establishment')
            ->latest()
            ->get();

        return view('admin.properties.index', compact('properties', 'establishments', 'establishmentId'));
    }

    public function edit(Property $property): View
    {
        $this->authorizeProperty($property);

        $property->load(['images', 'amenities', 'features', 'translations', 'rateRules', 'availabilityBlocks', 'calendarFeeds.events', 'reservations']);

        $establishments = $this->manageableEstablishments();
        $amenities = Amenity::query()->with('category')->ordered()->get();
        return view('admin.properties.edit', compact('property', 'establishments', 'amenities'));
    }

    public function update(Request $request, Property $property): RedirectResponse
    {
        $this->authorizeProperty($property);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'property_type' => ['sometimes', 'in:apartment,house,villa,studio,room,other'],
            'slug' => ['required', 'string', 'max:255', 'unique:properties,slug,' . $property->id],
            'nightly_rate_xof' => ['required', 'numeric', 'min:0'],
            'video_urls' => ['nullable', 'string', 'max:10000'],
            'minimum_stay' => ['required', 'integer', 'min:1'],
            'max_guests' => ['required', 'integer', 'min:1'],
            'bedrooms' => ['sometimes', 'integer', 'min:0'],
            'bathrooms' => ['sometimes', 'integer', 'min:0'],
            'beds' => ['sometimes', 'integer', 'min:0'],
            'area' => ['nullable', 'numeric', 'min:0'],
            'area_unit' => ['nullable', 'in:m2,ft2'],
            'floor' => ['nullable', 'integer', 'min:0', 'max:200'],
            'wifi_ssid' => ['nullable', 'string', 'max:255'],
            'wifi_password' => ['nullable', 'string', 'max:500'],
            'wifi_notes' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', 'in:draft,published,archived'],
            'is_active' => ['sometimes', 'boolean'],
            'establishment_id' => ['sometimes', 'integer', $this->establishmentExistsRule()],
            'amenity_ids' => ['nullable', 'array'],
            'amenity_ids.*' => ['integer', $this->amenityExistsRule()],
            'translations' => ['nullable', 'array'],
            'translations.fr.name' => ['nullable', 'string', 'max:255'],
            'translations.en.name' => ['nullable', 'string', 'max:255'],
            'translations.fr.summary' => ['nullable', 'string'],
            'translations.en.summary' => ['nullable', 'string'],
            'translations.fr.description' => ['nullable', 'string'],
            'translations.en.description' => ['nullable', 'string'],
        ]);

        $validated['slug'] = $validated['slug'] ?: Str::slug($validated['name']);
        if (isset($validated['establishment_id'])) {
            abort_unless(auth()->user()?->managesEstablishment((int) $validated['establishment_id']), 403, __('messages.errors.establishment_manager_required'));
        }
        $amenityIds = $validated['amenity_ids'] ?? [];
        unset($validated['amenity_ids']);
        if ($request->has('is_active')) {
            $validated['is_active'] = $request->boolean('is_active');
        }
        $validated['video_urls'] = $this->normalizeVideoUrls($validated['video_urls'] ?? null);
        $property->fill($validated);
        $property->save();

        if ($request->has('amenity_ids')) {
            $property->amenities()->sync($amenityIds);
            app(AuditRecorder::class)->action('amenities_synced', $property, ['amenity_ids' => $amenityIds]);
        }

        foreach (['fr', 'en'] as $locale) {
            $content = $validated['translations'][$locale] ?? [];
            if (array_filter($content, fn ($value) => filled($value))) {
                $property->translations()->updateOrCreate(['locale' => $locale], $content);
            }
        }

        return $this->editorRedirect($property, $request, __('messages.flash.property_updated'));
    }

    public function improveCopy(Request $request, Property $property, PropertyCopyImprover $improver): JsonResponse
    {
        $this->authorizeProperty($property);
        $copy = $request->validate([
            'summary_fr' => ['nullable', 'string', 'max:2000'],
            'description_fr' => ['nullable', 'string', 'max:10000'],
            'summary_en' => ['nullable', 'string', 'max:2000'],
            'description_en' => ['nullable', 'string', 'max:10000'],
        ]);
        if (! collect($copy)->contains(fn ($value) => filled($value))) {
            throw ValidationException::withMessages(['copy' => __('messages.ai_copy.source_required')]);
        }

        $key = 'property-copy:'.auth()->id().':'.now()->toDateString();
        $limit = (int) config('services.property_copy.daily_limit', 10);
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            return response()->json(['message' => __('messages.ai_copy.limit_reached')], 429);
        }

        try {
            $suggestion = $improver->improve($property, array_merge([
                'summary_fr' => '',
                'description_fr' => '',
                'summary_en' => '',
                'description_en' => '',
            ], $copy));
            RateLimiter::hit($key, max(1, (int) now()->diffInSeconds(now()->endOfDay())));

            return response()->json(['suggestion' => $suggestion]);
        } catch (\Throwable $exception) {
            Log::warning('Property copy improvement failed.', [
                'property_id' => $property->id,
                'user_id' => auth()->id(),
                'exception' => $exception::class,
                'reason' => $exception->getMessage(),
            ]);

            $message = $exception instanceof \RuntimeException
                ? $exception->getMessage()
                : __('messages.ai_copy.provider_unavailable');

            return response()->json(['message' => $message], 503);
        }
    }

    public function updateAmenities(Request $request, Property $property): RedirectResponse
    {
        $this->authorizeProperty($property);
        $user = $request->user();

        $validated = $request->validate([
            'amenity_ids' => ['nullable', 'array'],
            'amenity_ids.*' => ['integer', Rule::exists('amenities', 'id')->when(
                ! $user?->isPlatformAdmin(),
                fn ($rule) => $rule->where(fn ($query) => $query->where('tenant_id', $user?->tenant_id)),
            )],
        ]);

        $property->amenities()->sync($validated['amenity_ids'] ?? []);

        return $this->editorRedirect($property, $request, __('messages.flash.property_updated'), 'amenities');
    }

    public function updateImages(Request $request, Property $property): RedirectResponse
    {
        $this->authorizeProperty($property);

        if ($request->filled('remove_image_id')) {
            $image = $property->images()->findOrFail((int) $request->input('remove_image_id'));
            $wasCover = $image->is_cover;
            if (str_starts_with($image->file_path, 'uploads/') && File::exists(public_path($image->file_path))) {
                File::delete(public_path($image->file_path));
            }
            $image->delete();

            if ($wasCover || ! $property->images()->where('is_cover', true)->exists()) {
                $replacement = $property->images()->orderBy('sort_order')->first();
                $property->images()->update(['is_cover' => false]);
                if ($replacement) {
                    $replacement->forceFill(['is_cover' => true])->save();
                    $property->forceFill(['cover_image' => $replacement->file_path])->save();
                } else {
                    $property->forceFill(['cover_image' => null])->save();
                }
            }

            return $this->editorRedirect($property, $request, __('messages.flash.photo_removed'), 'photos');
        }

        $validated = $request->validate([
            'image_order' => ['required', 'array'],
            'image_order.*' => ['required', 'integer', 'distinct', 'min:1'],
            'image_tags' => ['nullable', 'array'],
            'image_tags.*' => ['nullable', 'string', 'max:100'],
            'cover_image_id' => ['required', 'integer'],
        ]);

        asort($validated['image_order'], SORT_NUMERIC);
        $imageIds = array_map('intval', array_keys($validated['image_order']));
        $images = $property->images()->whereIn('id', $imageIds)->get()->keyBy('id');

        if (count($imageIds) !== $images->count() || ! $images->has((int) $validated['cover_image_id'])) {
            return back()->withErrors(['image_order' => __('messages.errors.property_image_ownership')]);
        }

        foreach ($imageIds as $position => $imageId) {
            $images->get($imageId)->forceFill([
                'sort_order' => $position + 1,
                'is_cover' => $imageId === (int) $validated['cover_image_id'],
                'room_tag' => $validated['image_tags'][$imageId] ?? null,
            ])->save();
        }

        $cover = $images->get((int) $validated['cover_image_id']);
        $property->forceFill(['cover_image' => $cover->file_path])->save();

        return $this->editorRedirect($property, $request, __('messages.flash.photos_updated'), 'photos');
    }

    public function uploadImages(Request $request, Property $property): RedirectResponse
    {
        $this->authorizeProperty($property);

        $validated = $request->validate([
            'photos' => ['required', 'array', 'min:1'],
            'photos.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp'],
        ], [
            'photos.*.uploaded' => __('messages.errors.image_upload_failed'),
        ]);

        $acceptedPhotos = [];
        $rejectedPhotoNames = [];
        $uploadedBytes = 0;
        $hasIndividuallyOversizedPhoto = false;

        foreach ($validated['photos'] as $photo) {
            $photoBytes = (int) $photo->getSize();

            if ($photoBytes > self::MAX_PROPERTY_PHOTO_UPLOAD_BYTES) {
                $rejectedPhotoNames[] = $photo->getClientOriginalName();
                $hasIndividuallyOversizedPhoto = true;

                continue;
            }

            if ($uploadedBytes + $photoBytes > self::MAX_PROPERTY_PHOTO_UPLOAD_BYTES) {
                $rejectedPhotoNames[] = $photo->getClientOriginalName();

                continue;
            }

            $acceptedPhotos[] = $photo;
            $uploadedBytes += $photoBytes;
        }

        if ($acceptedPhotos === []) {
            if (count($rejectedPhotoNames) === 1 && $hasIndividuallyOversizedPhoto) {
                return back()->withErrors(['photos.0' => __('messages.errors.image_file_too_large')]);
            }

            return back()->withErrors([
                'photos' => __('messages.errors.photos_upload_limit', ['files' => implode(', ', $rejectedPhotoNames)]),
            ]);
        }

        $directory = rtrim(config('filesystems.public_upload_path'), '/\\') . DIRECTORY_SEPARATOR . 'properties' . DIRECTORY_SEPARATOR . $property->slug;
        File::ensureDirectoryExists($directory);
        $nextOrder = ((int) $property->images()->max('sort_order')) + 1;
        $hasCover = $property->images()->where('is_cover', true)->exists();
        $hadCover = $hasCover;
        $firstUploadedPath = null;

        foreach ($acceptedPhotos as $file) {
            $filename = now()->format('YmdHisv') . '-' . Str::lower(Str::random(12)) . '.' . pathinfo($file->hashName(), PATHINFO_EXTENSION);
            $mimeType = $file->getMimeType();
            $file->move($directory, $filename);
            $dimensions = @getimagesize($directory . DIRECTORY_SEPARATOR . $filename) ?: [];
            $path = 'uploads/properties/' . $property->slug . '/' . $filename;
            $property->images()->create([
                'file_path' => $path,
                'file_name' => $filename,
                'mime_type' => $mimeType,
                'width' => $dimensions[0] ?? null,
                'height' => $dimensions[1] ?? null,
                'sort_order' => $nextOrder++,
                'is_cover' => ! $hasCover,
            ]);
            $firstUploadedPath ??= $path;
            $hasCover = true;
        }

        if (! $hadCover && $firstUploadedPath) {
            $property->images()->where('file_path', $firstUploadedPath)->update(['is_cover' => true]);
            $property->forceFill(['cover_image' => $firstUploadedPath])->save();
        }

        $response = $this->editorRedirect($property, $request, __('messages.flash.photos_uploaded'), 'photos');

        if ($rejectedPhotoNames !== []) {
            $response->withErrors([
                'photos' => __('messages.errors.photos_upload_limit', ['files' => implode(', ', $rejectedPhotoNames)]),
            ]);
        }

        return $response;
    }

    public function createPriceRule(Property $property): View
    {
        $this->authorizeProperty($property);

        return view('admin.properties.price-rule-create', ['property' => $property]);
    }

    public function storePriceRule(Request $request, Property $property): RedirectResponse
    {
        $this->authorizeProperty($property);

        $validated = $request->validate([
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'nightly_rate_xof' => ['required', 'numeric', 'min:0'],
            'minimum_stay' => ['required', 'integer', 'min:1'],
            'rule_type' => ['required', 'string', 'max:50'],
        ]);

        $property->rateRules()->create($validated);

        return $this->editorRedirect($property, $request, __('messages.flash.price_rule_saved'), 'rules');
    }

    public function createAvailabilityBlock(Property $property): View
    {
        $this->authorizeProperty($property);

        return view('admin.properties.availability-block-create', ['property' => $property]);
    }

    public function storeAvailabilityBlock(Request $request, Property $property): RedirectResponse
    {
        $this->authorizeProperty($property);

        $validated = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        AdminAvailabilityBlock::create([
            'property_id' => $property->id,
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'],
            'reason' => $validated['reason'],
        ]);

        return $this->editorRedirect($property, $request, __('messages.flash.availability_saved'), 'availability');
    }

    public function deleteAvailabilityBlock(Request $request, Property $property, AdminAvailabilityBlock $block): RedirectResponse
    {
        $this->authorizeProperty($property);
        abort_unless($block->property_id === $property->id, 404);
        $block->delete();

        return $this->editorRedirect($property, $request, __('messages.flash.availability_deleted'), 'availability');
    }

    public function createPropertyFeature(Property $property): View
    {
        $this->authorizeProperty($property);

        return view('admin.properties.feature-create', ['property' => $property]);
    }

    public function storePropertyFeature(Request $request, Property $property): RedirectResponse
    {
        $this->authorizeProperty($property);

        $validated = $this->validatePropertyFeature($request);

        $property->features()->create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'cost_xof' => $validated['cost_xof'],
            'is_active' => $request->boolean('is_active'),
        ]);

        return $this->editorRedirect($property, $request, __('messages.flash.feature_saved'), 'features');
    }

    public function updatePropertyFeature(Request $request, Property $property, PropertyFeature $feature): RedirectResponse
    {
        $this->authorizeProperty($property);
        abort_unless($feature->property_id === $property->id, 404);
        $validated = $this->validatePropertyFeature($request);

        $feature->update([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'cost_xof' => $validated['cost_xof'],
            'is_active' => $request->boolean('is_active'),
        ]);

        return $this->editorRedirect($property, $request, __('messages.flash.feature_updated'), 'features');
    }

    public function deletePropertyFeature(Request $request, Property $property, PropertyFeature $feature): RedirectResponse
    {
        $this->authorizeProperty($property);
        abort_unless($feature->property_id === $property->id, 404);
        $feature->delete();

        return $this->editorRedirect($property, $request, __('messages.flash.feature_deleted'), 'features');
    }

    private function validatePropertyFeature(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'cost_xof' => ['required', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    public function availabilityCheck(Property $property, Request $request, AvailabilityService $availabilityService): RedirectResponse|View
    {
        $this->authorizeProperty($property);

        $request->validate([
            'check_in' => ['required', 'date'],
            'check_out' => ['required', 'date', 'after:check_in'],
        ]);

        $checkIn = \Carbon\Carbon::parse($request->input('check_in'));
        $checkOut = \Carbon\Carbon::parse($request->input('check_out'));
        $available = $availabilityService->isAvailable($property, $checkIn, $checkOut);

        return view('admin.properties.availability', compact('property', 'available', 'checkIn', 'checkOut'));
    }

    private function editorRedirect(Property $property, Request $request, string $message, string $fallbackTab = 'general'): RedirectResponse
    {
        $tab = in_array($request->input('active_tab'), ['general', 'copy', 'photos', 'amenities', 'rules', 'features', 'availability', 'calendars'], true)
            ? $request->input('active_tab')
            : $fallbackTab;

        return redirect()->to(route('admin.properties.edit', $property) . '#' . $tab)->with('success', $message);
    }

    private function normalizeVideoUrls(?string $value): array
    {
        $urls = collect(preg_split('/\r\n|\r|\n|,/', (string) $value))
            ->map(fn (string $url) => trim($url))
            ->filter()
            ->values();

        $invalidUrls = $urls->filter(function (string $url): bool {
            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

            return ! filter_var($url, FILTER_VALIDATE_URL) || ! in_array($scheme, ['http', 'https'], true);
        });

        if ($invalidUrls->isNotEmpty()) {
            throw ValidationException::withMessages([
                'video_urls' => __('messages.errors.invalid_video_urls', ['urls' => $invalidUrls->implode(', ')]),
            ]);
        }

        return $urls
            ->unique()
            ->all();
    }

    /**
     * Rule::exists() doesn't respect Eloquent global scopes, so without this an admin could
     * attach a property to another tenant's establishment by guessing its id.
     */
    private function establishmentExistsRule(): \Illuminate\Validation\Rules\Exists
    {
        $user = auth()->user();

        return Rule::exists('establishments', 'id')->when(
            $user && ! $user->isPlatformAdmin(),
            fn ($rule) => $rule->where('tenant_id', $user->tenant_id),
        );
    }

    private function amenityExistsRule(): \Illuminate\Validation\Rules\Exists
    {
        $user = auth()->user();

        return Rule::exists('amenities', 'id')->when(
            $user && ! $user->isPlatformAdmin(),
            fn ($rule) => $rule->where('tenant_id', $user->tenant_id),
        );
    }

    private function authorizeProperty(Property $property): void
    {
        abort_unless(auth()->user()?->managesEstablishment($property->establishment_id), 403, __('messages.errors.establishment_manager_required'));
    }

    /** Admins see every establishment in the tenant; hosts only the ones assigned to them. */
    private function manageableEstablishments(): \Illuminate\Support\Collection
    {
        $user = auth()->user();

        return $user && $user->isHost()
            ? $user->establishments()->orderBy('name')->get()
            : Establishment::query()
                ->when($user && ! $user->isPlatformAdmin(), fn ($query) => $query->where('tenant_id', $user->tenant_id))
                ->orderBy('name')->get();
    }
}
