<?php

namespace App\Http\Controllers\LeakShield;

use App\Models\LeakShield\AlertRecipient;
use App\Models\LeakShield\Policy;
use App\Models\LeakShield\Setting;
use App\Models\User;
use App\Services\Email\EmailService;
use App\Services\LeakShield\AuditLogger;
use App\Support\EmailAddress;
use App\Support\LeakShield\LeakShieldDb;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Who receives LeakShield alert emails (Administrator). */
class RecipientController extends LeakShieldController
{
    public function __construct(protected AuditLogger $audit) {}

    public function index(EmailService $email): Response
    {
        return Inertia::render('leakshield/recipients/Index', [
            'recipients' => AlertRecipient::with('creator')->orderBy('name')->get()->map(fn (AlertRecipient $r) => [
                'id'           => $r->id,
                'name'         => $r->name,
                'email'        => $r->email,
                'min_severity' => $r->min_severity,
                'is_active'    => $r->is_active,
                'created_by'   => $r->creator?->name,
            ])->values(),
            'severities'   => collect(Policy::SEVERITIES)->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
            // DPO and analyst accounts, offered as quick picks
            'staff'        => User::with('role')->where('is_active', true)
                ->whereHas('role', fn ($q) => $q->whereIn('role_name', [config('leakshield.roles.dpo'), config('leakshield.roles.analyst'), 'Admin']))
                ->orderBy('first_name')->get()->map(fn (User $u) => ['name' => $u->name, 'email' => $u->email, 'role' => $u->role?->role_name])->values(),
            'emailStatus'  => [
                'leakshield_enabled' => Setting::flag('email_alerts_enabled'),
                'trackngo_enabled'   => $email->enabled(),
                'configured'         => $email->mailerConfigured(),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $recipient = AlertRecipient::create($this->validated($request) + ['created_by' => $request->user()->id]);
        $this->audit->log('recipient_added', "Alert recipient {$recipient->name} added (" . ucfirst($recipient->min_severity) . ' and above)');

        return back()->with('success', "{$recipient->name} will receive LeakShield alert emails.");
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $recipient = AlertRecipient::findOrFail($id);
        $recipient->update($this->validated($request, $recipient));
        $this->audit->log('recipient_updated', "Alert recipient {$recipient->name} updated (" . ucfirst($recipient->min_severity) . ' and above, ' . ($recipient->is_active ? 'active' : 'paused') . ')');

        return back()->with('success', "Recipient {$recipient->name} saved.");
    }

    public function destroy(int $id): RedirectResponse
    {
        $recipient = AlertRecipient::findOrFail($id);
        $name = $recipient->name;
        $recipient->delete();
        $this->audit->log('recipient_removed', "Alert recipient {$name} removed");

        return back()->with('success', "{$name} will no longer receive alert emails.");
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?AlertRecipient $recipient = null): array
    {
        $request->merge(['email' => EmailAddress::normalizeInput($request->input('email'))]);
        $data = $request->validate([
            'name'         => 'required|string|max:100',
            'email'        => 'required|string|' . EmailAddress::RULE . '|max:100|unique:' . LeakShieldDb::table('leakshield_alert_recipients') . ',email' . ($recipient ? ",{$recipient->id}" : ''),
            'min_severity' => 'required|in:' . implode(',', array_keys(Policy::SEVERITIES)),
            'is_active'    => 'required|boolean',
        ], [
            'email.unique' => 'This address is already a recipient.',
        ]);

        return $data;
    }
}
