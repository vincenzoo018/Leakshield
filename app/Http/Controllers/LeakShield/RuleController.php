<?php

namespace App\Http\Controllers\LeakShield;

use App\Models\LeakShield\Detector;
use App\Models\LeakShield\Folder;
use App\Models\LeakShield\Policy;
use App\Services\LeakShield\AuditLogger;
use App\Services\LeakShield\LeakShieldPresenter;
use App\Support\LeakShield\LeakShieldDb;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Detection Rules (what the engine detects, how confident it must be, which context words raise a score) and
 * Policies (thresholds and severity). Defined and approved by the Data Protection Officer.
 */
class RuleController extends LeakShieldController
{
    public function __construct(protected AuditLogger $audit) {}

    // ── Detection Rules ────────────────────────────────────────────────────────────────────────────────────────

    public function detectors(): Response
    {
        return Inertia::render('leakshield/rules/Detectors', [
            'detectors'  => Detector::with('editor')->orderByRaw("CASE category WHEN 'identifier' THEN 1 WHEN 'contact' THEN 2 WHEN 'personal' THEN 3 WHEN 'financial' THEN 4 WHEN 'secret' THEN 5 ELSE 6 END")
                ->orderBy('label')->get()->map(fn (Detector $d) => LeakShieldPresenter::detector($d))->values(),
            'categories' => Detector::CATEGORIES,
            'methods'    => Detector::METHODS,
            'maskStyles' => Detector::MASK_STYLES,
            // Data types used by policies (a custom rule in use cannot be deleted)
            'inUse'      => Policy::pluck('entity_types')->flatten()->unique()->values(),
        ]);
    }

    /** A new custom pattern rule: a new sensitive-data format, configured without changing the engine */
    public function storeDetector(Request $request): RedirectResponse
    {
        $data = $this->validateCustom($request);
        $detector = Detector::create($data + [
            'method'           => 'pattern',
            'is_custom'        => true,
            'supports_context' => true,
            'created_by'       => $request->user()->id,
            'updated_by'       => $request->user()->id,
        ]);
        $this->audit->log('detector_created', "Custom detection rule {$detector->label} ({$detector->entity_type}) created" . ($detector->is_enabled ? '' : ' (off)'), ['rule' => $detector->entity_type]);

        return back()->with('success', "Custom rule \"{$detector->label}\" saved. Add {$detector->entity_type} to a policy for it to raise alerts.");
    }

    public function updateDetector(Request $request, int $id): RedirectResponse
    {
        $detector = Detector::findOrFail($id);

        if ($detector->is_custom) {
            $data = $this->validateCustom($request, $detector);
            $detector->fill($data + ['updated_by' => $request->user()->id]);
            $changed = array_diff(array_keys($detector->getDirty()), ['updated_by']);
            $detector->save();
            if ($changed) {
                $this->audit->log('detector_updated', "Custom detection rule {$detector->label} ({$detector->entity_type}) updated (" . implode(', ', $changed) . ')', ['rule' => $detector->entity_type]);
            }

            return back()->with('success', "Custom rule \"{$detector->label}\" saved.");
        }

        $data = $request->validate([
            'is_enabled'      => 'required|boolean',
            'min_score'       => 'required|numeric|min:0.1|max:1',
            'context_words'   => 'nullable|array|max:15',
            'context_words.*' => ['string', 'max:30', 'regex:/^[a-z0-9][a-z0-9-]*$/'],
        ], [
            'context_words.*.regex' => 'Context words are single lower-case words (letters, digits, hyphen).',
        ]);

        $before = $detector->only(['is_enabled', 'min_score', 'context_words']);
        $detector->update([
            'is_enabled'    => $data['is_enabled'],
            'min_score'     => round((float) $data['min_score'], 2),
            'context_words' => $detector->supports_context ? array_values(array_unique($data['context_words'] ?? [])) : null,
            'updated_by'    => $request->user()->id,
        ]);

        $changes = [];
        if ($before['is_enabled'] !== $detector->is_enabled) {
            $changes[] = $detector->is_enabled ? 'enabled' : 'disabled';
        }
        if ((float) $before['min_score'] !== (float) $detector->min_score) {
            $changes[] = "minimum confidence {$before['min_score']} → {$detector->min_score}";
        }
        if ($before['context_words'] !== $detector->context_words) {
            $changes[] = 'context words changed (' . count((array) $detector->context_words) . ')';
        }
        if ($changes) {
            $this->audit->log('detector_updated', "Detection rule {$detector->label} ({$detector->entity_type}): " . implode(', ', $changes), ['rule' => $detector->entity_type]);
        }

        return back()->with('success', "Detection rule \"{$detector->label}\" saved.");
    }

    /** Only custom rules can be deleted, and only while no policy uses them; built-in rules are switched off instead */
    public function destroyDetector(int $id): RedirectResponse
    {
        $detector = Detector::findOrFail($id);
        if (!$detector->is_custom) {
            return back()->with('error', 'Built-in detection rules cannot be deleted. Switch it off instead.');
        }
        $usedBy = Policy::get()->filter(fn (Policy $p) => in_array($detector->entity_type, (array) $p->entity_types, true))->pluck('name');
        if ($usedBy->isNotEmpty()) {
            return back()->with('error', "{$detector->entity_type} is used by: " . $usedBy->join(', ') . '. Remove it from those policies first.');
        }
        $label = $detector->label;
        $type = $detector->entity_type;
        $detector->delete();
        $this->audit->log('detector_deleted', "Custom detection rule {$label} ({$type}) deleted", ['rule' => $type]);

        return back()->with('success', "Custom rule \"{$label}\" deleted.");
    }

    /** @return array<string, mixed> */
    private function validateCustom(Request $request, ?Detector $detector = null): array
    {
        $request->merge(['entity_type' => strtoupper(trim((string) $request->input('entity_type')))]);
        $data = $request->validate([
            'entity_type'     => $detector
                ? ['required', Rule::in([$detector->entity_type])]
                : ['required', 'string', 'max:40', 'regex:/^[A-Z][A-Z0-9_]{2,39}$/', Rule::unique(LeakShieldDb::table('leakshield_detectors'), 'entity_type')],
            'label'           => 'required|string|max:80',
            'description'     => 'nullable|string|max:255',
            'category'        => 'required|in:' . implode(',', array_keys(Detector::CATEGORIES)),
            'pattern'         => 'required|string|min:3|max:300',
            'base_score'      => 'required|numeric|min:0.1|max:1',
            'min_score'       => 'required|numeric|min:0.1|max:1',
            'mask_style'      => 'required|in:' . implode(',', array_keys(Detector::MASK_STYLES)),
            'context_words'   => 'nullable|array|max:15',
            'context_words.*' => ['string', 'max:30', 'regex:/^[a-z0-9][a-z0-9-]*$/'],
            'is_enabled'      => 'required|boolean',
        ], [
            'entity_type.regex'     => 'Use capital letters, digits and underscores, e.g. EMPLOYEE_NUMBER.',
            'entity_type.unique'    => 'A detection rule with this code already exists.',
            'context_words.*.regex' => 'Context words are single lower-case words (letters, digits, hyphen).',
        ]);

        // The engine runs Python regular expressions; this PCRE check catches the syntax errors both share
        $compiled = @preg_match('~' . str_replace('~', '\~', $data['pattern']) . '~u', '');
        if ($compiled === false) {
            throw ValidationException::withMessages(['pattern' => 'This is not a valid regular expression.']);
        }
        if (@preg_match('~' . str_replace('~', '\~', $data['pattern']) . '~u', '') === 1 && @preg_match('~^(?:' . str_replace('~', '\~', $data['pattern']) . ')$~u', '') === 1) {
            throw ValidationException::withMessages(['pattern' => 'The pattern matches empty text; it must match something.']);
        }

        $data['min_score'] = round((float) $data['min_score'], 2);
        $data['base_score'] = round((float) $data['base_score'], 2);
        $data['context_words'] = array_values(array_unique($data['context_words'] ?? []));

        return $data;
    }

    // ── Policies ───────────────────────────────────────────────────────────────────────────────────────────────

    public function policies(): Response
    {
        $labels = Detector::labels();

        return Inertia::render('leakshield/rules/Policies', [
            'policies'   => Policy::with('approver')->withCount('alerts')
                ->orderByRaw("CASE severity WHEN 'high' THEN 3 WHEN 'medium' THEN 2 ELSE 1 END DESC")->orderBy('name')
                ->get()->map(fn (Policy $p) => LeakShieldPresenter::policy($p, $labels))->values(),
            'entities'   => Detector::orderBy('label')->get(['entity_type', 'label', 'category', 'is_enabled'])
                ->map(fn ($d) => ['value' => $d->entity_type, 'label' => $d->label, 'category' => $d->category, 'enabled' => $d->is_enabled])->values(),
            'matchTypes' => collect(Policy::MATCH_TYPES)->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
            'severities' => collect(Policy::SEVERITIES)->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
            'kinds'      => collect(Folder::KINDS)->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
        ]);
    }

    public function storePolicy(Request $request): RedirectResponse
    {
        $data = $this->validatePolicy($request);
        $policy = Policy::create($data + [
            'approval_status' => 'draft',
            'created_by'      => $request->user()->id,
            'updated_by'      => $request->user()->id,
        ]);
        $this->audit->log('policy_created', "Policy \"{$policy->name}\" created as a draft: {$policy->conditionText()}, " . ucfirst($policy->severity) . ' severity', ['rule' => $policy->name]);

        return back()->with('success', "Policy \"{$policy->name}\" saved as a draft. Approve it to start raising alerts.");
    }

    public function updatePolicy(Request $request, int $id): RedirectResponse
    {
        $policy = Policy::findOrFail($id);
        $data = $this->validatePolicy($request, $policy);
        $policy->fill($data + ['updated_by' => $request->user()->id]);

        // A changed condition, severity or scope must be approved again before it is enforced
        $material = $policy->isDirty(['match_type', 'entity_types', 'threshold', 'severity', 'folder_kinds']);
        if ($material) {
            $policy->approval_status = 'draft';
            $policy->approved_by = null;
            $policy->approved_at = null;
        }
        $changed = array_keys($policy->getDirty());
        $policy->save();

        if ($changed) {
            $this->audit->log('policy_updated', "Policy \"{$policy->name}\" updated (" . implode(', ', array_diff($changed, ['updated_by', 'approved_by', 'approved_at'])) . ')' . ($material ? '; awaiting approval' : ''), ['rule' => $policy->name]);
        }

        return back()->with('success', $material
            ? "Policy \"{$policy->name}\" saved. It is a draft again until it is approved."
            : "Policy \"{$policy->name}\" saved.");
    }

    public function approvePolicy(Request $request, int $id): RedirectResponse
    {
        $policy = Policy::findOrFail($id);
        if ($policy->approval_status === 'approved') {
            return back()->with('success', "Policy \"{$policy->name}\" is already approved.");
        }
        $policy->update(['approval_status' => 'approved', 'approved_by' => $request->user()->id, 'approved_at' => now()]);
        $this->audit->log('policy_approved', "Policy \"{$policy->name}\" approved: {$policy->conditionText()}, " . ucfirst($policy->severity) . ' severity', ['rule' => $policy->name]);

        return back()->with('success', "Policy \"{$policy->name}\" approved" . ($policy->is_enabled ? ' and enforced from the next scan.' : '. Enable it to enforce it.'));
    }

    public function togglePolicy(Request $request, int $id): RedirectResponse
    {
        $policy = Policy::findOrFail($id);
        $policy->update(['is_enabled' => !$policy->is_enabled, 'updated_by' => $request->user()->id]);
        $this->audit->log('policy_toggled', "Policy \"{$policy->name}\" " . ($policy->is_enabled ? 'enabled' : 'disabled'), ['rule' => $policy->name]);

        return back()->with('success', "Policy \"{$policy->name}\" " . ($policy->is_enabled ? 'enabled' : 'disabled') . '.');
    }

    /** Only a draft that never raised an alert can be deleted; an approved policy is disabled instead */
    public function destroyPolicy(int $id): RedirectResponse
    {
        $policy = Policy::withCount('alerts')->findOrFail($id);
        if ($policy->approval_status === 'approved' || $policy->alerts_count > 0) {
            return back()->with('error', 'Approved policies and policies with alerts are kept for the record. Disable it instead.');
        }
        $name = $policy->name;
        $policy->delete();
        $this->audit->log('policy_updated', "Draft policy \"{$name}\" deleted", ['rule' => $name]);

        return back()->with('success', "Draft policy \"{$name}\" deleted.");
    }

    /** @return array<string, mixed> */
    private function validatePolicy(Request $request, ?Policy $policy = null): array
    {
        $data = $request->validate([
            'name'           => ['required', 'string', 'max:100', Rule::unique(LeakShieldDb::table('leakshield_policies'), 'name')->ignore($policy?->id)],
            'description'    => 'nullable|string|max:255',
            'match_type'     => 'required|in:' . implode(',', array_keys(Policy::MATCH_TYPES)),
            'entity_types'   => 'required|array|min:1',
            'entity_types.*' => 'string|exists:' . LeakShieldDb::table('leakshield_detectors') . ',entity_type',
            'threshold'      => 'required|integer|min:1|max:100000',
            'severity'       => 'required|in:' . implode(',', array_keys(Policy::SEVERITIES)),
            'folder_kinds'   => 'nullable|array',
            'folder_kinds.*' => 'in:' . implode(',', array_keys(Folder::KINDS)),
            'is_enabled'     => 'required|boolean',
        ], [
            'entity_types.required' => 'Choose at least one data type.',
        ]);
        $data['entity_types'] = array_values(array_unique($data['entity_types']));
        $data['folder_kinds'] = empty($data['folder_kinds']) ? null : array_values(array_unique($data['folder_kinds']));

        return $data;
    }
}
