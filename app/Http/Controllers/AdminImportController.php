<?php

namespace App\Http\Controllers;

use App\Models\ReservationImport;
use App\Models\User;
use App\Services\ReservationImport\ReservationCsvParser;
use App\Services\ReservationImport\ReservationImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;

class AdminImportController extends Controller
{
    public function __construct(private readonly ReservationImporter $importer) {}

    public function index(Request $request): View
    {
        $user = $this->tenantUser($request);
        $imports = ReservationImport::query()
            ->with('user')
            ->where('tenant_id', $user->tenant_id)
            ->when($user->isHost(), fn ($query) => $query->where('user_id', $user->id))
            ->latest('id')
            ->limit(20)
            ->get();

        return view('admin.imports.index', compact('imports'));
    }

    public function upload(Request $request, ReservationCsvParser $parser): RedirectResponse
    {
        $this->tenantUser($request);
        $validated = $request->validate([
            'source' => ['required', Rule::in(['booking', 'airbnb'])],
            'file' => ['required', 'file', 'extensions:csv,txt,xls,xlsx', 'max:2048'],
        ]);
        $file = $request->file('file');

        try {
            $extension = strtolower($file->getClientOriginalExtension());
            $rows = in_array($extension, ['xls', 'xlsx'], true)
                ? $parser->parseSpreadsheet($file->getRealPath(), $extension, $validated['source'])
                : $parser->parse($file->get(), $validated['source']);
        } catch (InvalidArgumentException $exception) {
            return back()->withInput()->withErrors(['file' => __($exception->getMessage())]);
        }

        $token = Str::random(40);
        // Only the parsed rows are kept, briefly; the uploaded file is discarded with the request.
        Cache::put($this->key($request, $token), [
            'source' => $validated['source'],
            'filename' => $file->getClientOriginalName(),
            'rows' => $rows,
        ], now()->addHour());

        return redirect()->route('admin.imports.preview', $token);
    }

    public function preview(Request $request, string $token): View|RedirectResponse
    {
        $user = $this->tenantUser($request);
        $pending = Cache::get($this->key($request, $token));
        if (! $pending) {
            return $this->expired();
        }

        return view('admin.imports.preview', [
            'token' => $token,
            'pending' => $pending,
            'items' => $this->importer->preview($pending['rows'], $pending['source'], $user),
            'properties' => $this->importer->properties($user),
            'mappings' => $this->importer->mappings($pending['source'], $user),
            'listings' => collect($pending['rows'])->pluck('listing')->filter()->unique()->values(),
        ]);
    }

    public function map(Request $request, string $token): RedirectResponse
    {
        $user = $this->tenantUser($request);
        $pending = Cache::get($this->key($request, $token));
        if (! $pending) {
            return $this->expired();
        }
        $validated = $request->validate([
            'mappings' => ['required', 'array'],
            'mappings.*.listing' => ['required', 'string', 'max:191'],
            'mappings.*.property_id' => ['nullable', 'integer'],
        ]);
        $this->importer->saveMappings(
            array_column($validated['mappings'], 'property_id', 'listing'),
            $pending['source'],
            $user,
        );

        return redirect()->route('admin.imports.preview', $token)->with('status', __('messages.imports.mappings_saved'));
    }

    public function apply(Request $request, string $token): RedirectResponse
    {
        $user = $this->tenantUser($request);
        $validated = $request->validate(['choices' => ['nullable', 'array'], 'choices.*' => ['nullable', 'string', 'max:20']]);
        // Pulled rather than read, so a double submit cannot apply the same upload twice.
        $pending = Cache::pull($this->key($request, $token));
        if (! $pending) {
            return $this->expired();
        }

        $import = $this->importer->apply(
            $pending['rows'],
            $pending['source'],
            $user,
            $pending['filename'],
            $validated['choices'] ?? [],
        );

        return redirect()->route('admin.imports.index')->with('status', __('messages.imports.applied', [
            'created' => $import->summary['created'],
            'updated' => $import->summary['updated'],
            'linked' => $import->summary['linked'],
            'unchanged' => $import->summary['unchanged'],
            'held' => count($import->summary['held']),
        ]));
    }

    private function tenantUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user->tenant_id, 403, __('messages.imports.tenant_required'));

        return $user;
    }

    private function key(Request $request, string $token): string
    {
        return 'reservation-import:'.$request->user()->id.':'.$token;
    }

    private function expired(): RedirectResponse
    {
        return redirect()->route('admin.imports.index')->withErrors(['file' => __('messages.imports.expired')]);
    }
}
