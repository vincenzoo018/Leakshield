<?php

namespace App\Http\Controllers\LeakShield;

use App\Models\LeakShield\Folder;
use App\Services\LeakShield\AuditLogger;
use App\Services\LeakShield\FolderGuard;
use App\Services\LeakShield\LeakShieldPresenter;
use App\Services\LeakShield\LeakShieldSamples;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/** Approved scan folders and their allowed file types (Administrator). */
class FolderController extends LeakShieldController
{
    public function __construct(protected AuditLogger $audit, protected FolderGuard $guard) {}

    public function index(): Response
    {
        return Inertia::render('leakshield/folders/Index', [
            'folders'    => Folder::with('creator')->withCount('scanFiles')->orderBy('id')->get()
                ->map(fn (Folder $f) => LeakShieldPresenter::folder($f) + ['files_scanned' => $f->scan_files_count])->values(),
            'roots'      => $this->guard->roots(),
            'sampleRoot' => (string) config('leakshield.sample_root'),
            'kinds'      => collect(Folder::KINDS)->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
            'schedules'  => collect(Folder::SCHEDULES)->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
            'extensions' => array_values((array) config('leakshield.supported_extensions')),
            'defaults'   => array_values((array) config('leakshield.default_extensions')),
            'maxFileMb'  => (int) config('leakshield.max_file_mb'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $folder = Folder::create($data + ['created_by' => $request->user()->id]);
        $this->audit->log('folder_added', "Approved folder \"{$folder->name}\" ({$folder->kind}; " . implode(', ', $folder->allowed_extensions) . ')', ['file_path' => $folder->path]);

        return back()->with('success', "Folder \"{$folder->name}\" approved for scanning.");
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $folder = Folder::findOrFail($id);
        $folder->fill($this->validated($request, $folder));
        $changed = array_keys($folder->getDirty());
        $folder->save();
        if ($changed) {
            $this->audit->log('folder_updated', "Approved folder \"{$folder->name}\" updated (" . implode(', ', $changed) . ')', ['file_path' => $folder->path]);
        }

        return back()->with('success', "Folder \"{$folder->name}\" saved.");
    }

    /** Removes the approval only: LeakShield never deletes or moves files. Scan history and alerts are kept. */
    public function destroy(int $id): RedirectResponse
    {
        $folder = Folder::findOrFail($id);
        $name = $folder->name;
        $this->audit->log('folder_removed', "Folder \"{$name}\" is no longer approved for scanning (its files were not touched)", ['file_path' => $folder->path]);
        $folder->delete();

        return back()->with('success', "Folder \"{$name}\" removed from the approved list. Its files were not touched.");
    }

    /** Synthetic (Faker) test files for the demo folders */
    public function samples(Request $request, LeakShieldSamples $samples): RedirectResponse
    {
        try {
            $result = $samples->generate($request->user(), $request->boolean('force'));
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        $written = count($result['written']);

        return back()->with('success', $written
            ? "{$written} synthetic test file(s) written to the demo folders."
            : 'The synthetic test files are already there (use "Regenerate" to replace them).');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Folder $folder = null): array
    {
        $data = $request->validate([
            'name'                 => 'required|string|max:100',
            'path'                 => 'required|string|max:500',
            'kind'                 => 'required|in:' . implode(',', array_keys(Folder::KINDS)),
            'allowed_extensions'   => 'required|array|min:1',
            'allowed_extensions.*' => 'in:' . implode(',', (array) config('leakshield.supported_extensions')),
            'recursive'            => 'required|boolean',
            'schedule'             => 'required|in:' . implode(',', array_keys(Folder::SCHEDULES)),
            'is_active'            => 'required|boolean',
            'description'          => 'nullable|string|max:255',
        ], [
            'allowed_extensions.required' => 'Allow at least one file type.',
        ]);

        [$real, $error] = $this->guard->resolve($data['path']);
        if ($error) {
            throw ValidationException::withMessages(['path' => $error]);
        }
        $duplicate = Folder::where('path', $real)->when($folder, fn ($q) => $q->where('id', '!=', $folder->id))->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['path' => 'This folder is already approved.']);
        }

        $data['path'] = $real;
        $data['allowed_extensions'] = array_values(array_unique($data['allowed_extensions']));

        return $data;
    }
}
