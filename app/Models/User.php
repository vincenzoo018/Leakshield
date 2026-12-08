<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Concerns\HasTeams;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property int|null $current_team_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team|null $currentTeam
 * @property-read Collection<int, Team> $ownedTeams
 * @property-read Collection<int, Membership> $teamMemberships
 * @property-read Collection<int, Team> $teams
 */
#[Fillable(['first_name', 'middle_name', 'last_name', 'email', 'password', 'current_team_id', 'avatar', 'role_id', 'department_id', 'mobile_number', 'is_active', 'signature'])]
#[Hidden(['password', 'document_pin', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'signature'])]
class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasTeams, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /** LeakShield roles: they monitor files for data leaks and never receive or hold documents */
    public const NON_DOCUMENT_ROLES = ['Data Protection Officer', 'Security Analyst'];

    /** Accounts that may receive documents (everyone except the LeakShield roles) */
    public function scopeHandlesDocuments($query)
    {
        return $query->whereDoesntHave('role', fn ($q) => $q->whereIn('role_name', self::NON_DOCUMENT_ROLES));
    }

    /**
     * The attributes that should be appended to the model's array form.
     *
     * @var array<int, string>
     */
    protected $appends = [
        'name',
        'has_signature',
        'has_document_pin',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'document_pin_updated_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    protected function name(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            // Collapse spaces so an empty middle name doesn't produce "Ana  Gonzales"
            get: fn (mixed $value, array $attributes) => trim(preg_replace('/\s+/', ' ', ($attributes['first_name'] ?? '') . ' ' . ($attributes['middle_name'] ?? '') . ' ' . ($attributes['last_name'] ?? ''))),
        );
    }

    /** Whether HR registered a signature for this account (the image itself stays hidden from serialization). */
    protected function hasSignature(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: fn (mixed $value, array $attributes) => !empty($attributes['signature']),
        );
    }

    /** Whether the account has a document PIN (asked before downloads; the PIN itself stays hidden). */
    protected function hasDocumentPin(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: fn (mixed $value, array $attributes) => !empty($attributes['document_pin']),
        );
    }

    public function role() { return $this->belongsTo(Role::class, 'role_id', 'role_id'); }
    public function department() { return $this->belongsTo(Department::class, 'department_id', 'department_id'); }
    public function submittedDocuments() { return $this->hasMany(Document::class, 'submitted_by', 'id'); }
    public function receivedSlips() { return $this->hasMany(RoutingSlip::class, 'received_by', 'id'); }
    public function signatures() { return $this->hasMany(DigitalSignature::class, 'signed_by_user_id', 'id'); }
    public function hasRole(string $roleName): bool
    {
        return $this->role && $this->role->role_name === $roleName;
    }

    /** e.g. "documents.edit_metadata" (config/document_permissions.php) */
    public function hasDocumentPermission(string $permission): bool
    {
        $roles = config('document_permissions.roles', []);

        return in_array($permission, $roles[$this->role?->role_name] ?? [], true);
    }

    /** Admin and CART see system-wide data; every other role is scoped to its own documents and department. */
    public function hasFullAccess(): bool
    {
        return in_array(strtolower($this->role->role_name ?? ''), ['admin', 'cart'], true);
    }

    /** URL prefix of the user's role area (/admin, /receiving, /department-head, ...) for page links. */
    public function roleSlug(string $default = 'receiving'): string
    {
        return match (strtolower($this->role->role_name ?? '')) {
            'admin'           => 'admin',
            'cart'            => 'cart',
            'receiving clerk' => 'receiving',
            'department head' => 'department-head',
            'mayor'           => 'mayor',
            'hr'              => 'hr',
            'data protection officer', 'security analyst' => 'leakshield',
            default           => $default,
        };
    }

}
