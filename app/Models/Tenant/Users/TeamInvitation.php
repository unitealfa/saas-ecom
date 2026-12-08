<?php

namespace App\Models\Tenant\Users;

use App\Concerns\HasPublicUuid;
use App\Models\Tenant\Roles\Role;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\TenantConnection;

/**
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $accepted_at
 * @property CarbonImmutable|null $revoked_at
 * @property string|null $quota_disabled_at
 */
#[Fillable([])]
final class TeamInvitation extends Model
{
    use HasPublicUuid, TenantConnection;

    protected $table = 'team_invitations';

    protected $hidden = ['id', 'token_hash', 'invited_by_id', 'initial_role_id'];

    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime', 'accepted_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Role, $this> */
    public function initialRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'initial_role_id');
    }

    /** @return BelongsTo<User, $this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_id');
    }
}
