<?php

namespace App\Modules\Platform;

use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Someone who opened the records of unusually many patients, or was refused unusually often. Made by audit:flag, and shown by the database to administrators only. */
class SecurityAlert extends Model
{
    /** Of changed_at, which markSeen compares. */
    public const EXACT = 'Y-m-d\TH:i:s.u\Z';

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = ['organizations' => 'array', 'window_start' => 'immutable_datetime', 'last_at' => 'immutable_datetime', 'changed_at' => 'immutable_datetime', 'seen_at' => 'immutable_datetime'];

    /** @return array<string, mixed> without any patient. The institutions have the names of that moment, and the number is the highest in any 60 minutes. */
    public function shown(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'person' => ['id' => $this->actor_user_id, 'name' => $this->actor_name],
            'organization' => match (count($this->organizations)) {
                0 => null,
                1 => ['id' => $this->organization_id, 'name' => current($this->organizations)],
                default => ['id' => null, 'name' => 'عدة مؤسسات'],
            },
            'organizations' => array_map(fn (string $id, string $name) => ['id' => $id, 'name' => $name], array_keys($this->organizations), $this->organizations),
            'count' => $this->count,
            'window_start' => $this->window_start->toIso8601ZuluString(),
            'last_at' => $this->last_at->toIso8601ZuluString(),
            'changed_at' => $this->changed_at->format(self::EXACT),
            'seen_at' => $this->seen_at?->toIso8601ZuluString(),
            'seen_by' => $this->seen_by,
        ];
    }

    /**
     * Once: whoever comes second changes nothing. $changedAt is from the list that the administrator has read: what was added since
     * must be read first. Never by the person whom it is about, even if there is no other administrator.
     */
    public static function markSeen(string $id, string $changedAt): void
    {
        $result = DB::scalar('select app.mark_alert_seen(?, ?)', [$id, $changedAt]);

        if ($result === 'own') {
            throw new ApiError('own_alert', 'هذا التنبيه عن حسابك أنت. يراجعه مدير آخر للمنصة.', 422);
        }
        if ($result === 'changed') {
            throw new ApiError('alert_changed', 'زاد هذا التنبيه بعد أن فتحته. راجعه من جديد أولًا.', 422);
        }
        abort_unless(in_array($result, ['seen', 'before'], true), 404);

        if ($result === 'seen') {
            Audit::allowed('security_alert_seen', null, 'security_alert', $id);
        }
    }
}
