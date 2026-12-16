<?php

namespace App\Modules\Identity\Models;

use App\Modules\AccessControl\Models\Role;
use App\Modules\AccessControl\Services\PermissionResolver;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Identity\Enums\UserStatus;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property Carbon|null $deleted_at
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property UserStatus $status
 * @property bool $must_change_password
 * @property bool $branch_locked
 * @property Carbon|null $password_changed_at
 * @property Carbon|null $locked_until
 * @property Carbon|null $last_login_at
 * @property int $failed_login_attempts
 */
#[UseFactory(UserFactory::class)]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasPublicUlid, Notifiable, SoftDeletes;

    protected $guarded = ['id', 'ulid', 'password', 'remember_token', 'failed_login_attempts', 'locked_until'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'status' => UserStatus::class,
            'must_change_password' => 'boolean',
            'branch_locked' => 'boolean',
            'password_changed_at' => 'datetime',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
            'failed_login_attempts' => 'integer',
        ];
    }

    /** @return BelongsToMany<Role, $this> */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class)->withPivot(['assigned_by', 'created_at']);
    }

    /** @return BelongsTo<Branch, $this> */
    public function defaultBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'default_branch_id');
    }

    public function hasPermission(string $permission): bool
    {
        return app(PermissionResolver::class)->userHasPermission($this, $permission);
    }

    public function isSuperAdministrator(): bool
    {
        return app(PermissionResolver::class)->isSuperAdministrator($this);
    }

    /** A just-created model has not loaded the column default yet, hence the null check. */
    public function isBranchLocked(): bool
    {
        return (bool) ($this->getAttributes()['branch_locked'] ?? false);
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }
}
