<?php

namespace App\Models;

use App\Concerns\ReadsCentralIdentity;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A user account from the company's central identity database (central_id.users), read only.
 * The person's name, department and phone come from their employee record.
 *
 * @property int $id
 * @property string $uuid
 * @property string $username
 * @property string|null $email
 * @property string $password
 * @property string $status
 * @property bool $is_admin
 * @property bool $must_change_password
 * @property Carbon|null $locked_until
 * @property Carbon|null $last_login_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read string $name
 * @property-read Employee|null $employee
 */
#[Hidden(['password', 'two_factor_secret'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, ReadsCentralIdentity, SoftDeletes;

    /**
     * A name given before the account is saved (only used when tests create accounts).
     */
    public ?string $pendingName = null;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_admin' => 'boolean',
            'must_change_password' => 'boolean',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'password_expires_at' => 'datetime',
        ];
    }

    /**
     * @return HasOne<Employee, $this>
     */
    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    /**
     * The person's name from their employee record, else the given name, else the username.
     */
    public function getNameAttribute(): string
    {
        $fullName = $this->employee?->fullName();

        return filled($fullName) ? $fullName : ($this->pendingName ?? (string) $this->username);
    }

    /**
     * Accounts have no name column; keep the name aside so tests can create the employee record.
     */
    public function setNameAttribute(?string $name): void
    {
        $this->pendingName = $name;
    }

    /**
     * Whether the account may sign in: active, not deleted and not locked right now.
     */
    public function canSignIn(): bool
    {
        return $this->status === 'active'
            && $this->deleted_at === null
            && ($this->locked_until === null || $this->locked_until->isPast());
    }

    /**
     * Remember-me tokens would have to be written to central_id, so they are not used.
     */
    public function getRememberTokenName(): string
    {
        return '';
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }
}
