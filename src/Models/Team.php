<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A counting team of one organization.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $name
 * @property-read \Illuminate\Database\Eloquent\Collection<int, User> $members
 */
final class Team extends Model
{
    protected $table = 'plg_cycle_counts_teams';

    protected $fillable = ['organization_id', 'name'];

    protected function casts(): array
    {
        return ['organization_id' => 'integer'];
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'plg_cycle_counts_team_members', 'team_id', 'user_id')
            ->withPivot('organization_id')
            ->withTimestamps();
    }

    /**
     * The ids of the teams a user belongs to.
     *
     * @return array<int, int>
     */
    public static function idsFor(User $user): array
    {
        return \Illuminate\Support\Facades\DB::table('plg_cycle_counts_team_members')
            ->where('organization_id', $user->organization_id)
            ->where('user_id', $user->id)
            ->pluck('team_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
