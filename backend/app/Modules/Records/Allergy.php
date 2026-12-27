<?php

namespace App\Modules\Records;

use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use App\Modules\Shared\PlainText;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

/**
 * One allergy, or the statement that none is known, by the patient or by a doctor inside RecordAccess::open. The database
 * decides who sees and writes what, and fills in who wrote it and when. An entry never changes; its author withdraws it.
 */
class Allergy extends Model
{
    private const WITHDRAWN_SHOWN = 50;

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /**
     * "not_recorded" means that nobody has said anything, never that there is no allergy.
     *
     * @return array{status: string, allergies: list<array<string, mixed>>, none_known: list<array<string, mixed>>}
     */
    public static function overview(string $patientId): array
    {
        $entries = self::query()->where('patient_id', $patientId)->whereNull('withdrawn_at')->orderByDesc('id')->get()->groupBy('kind');

        return [
            'status' => $entries->has('allergy') ? 'listed' : ($entries->has('none_known') ? 'none_known' : 'not_recorded'),
            'allergies' => self::shown($entries->get('allergy')),
            'none_known' => self::shown($entries->get('none_known')),
        ];
    }

    /** @return list<array<string, mixed>> for the patient, the latest first */
    public static function withdrawn(string $patientId): array
    {
        return self::shown(self::query()->where('patient_id', $patientId)->whereNotNull('withdrawn_at')->orderByDesc('withdrawn_at')->orderByDesc('id')->limit(self::WITHDRAWN_SHOWN)->get());
    }

    /**
     * With "replaces" it corrects an entry of the same author: that one is withdrawn, or nothing happens at all.
     *
     * @param  Closure(): void  $withdrawn  called if it did
     */
    public static function add(string $patientId, Request $request, Closure $withdrawn): string
    {
        PlainText::normalizeInput($request, 'substance', 'reaction');
        $data = $request->validate([
            'substance' => PlainText::nameRules(120),
            'reaction' => ['bail', 'nullable', ...PlainText::rules(300)],
            'replaces' => ['bail', 'nullable', 'string', 'uuid'],
        ]);

        if (isset($data['replaces'])) {
            self::withdraw($patientId, $data['replaces'])
                ? $withdrawn()
                : throw new ApiError('already_withdrawn', 'سُحب هذا التسجيل من قبل. حدّث القائمة ثم حاول مرة أخرى.', 422);
        }

        return self::insert(['patient_id' => $patientId, 'kind' => 'allergy', 'substance' => $data['substance'], 'reaction' => ($data['reaction'] ?? '') ?: null]);
    }

    public static function stateNoneKnown(string $patientId): string
    {
        return self::insert(['patient_id' => $patientId, 'kind' => 'none_known']);
    }

    /** False if it was withdrawn already. The first answer may have been lost on the way, so that is no error by itself. */
    public static function withdraw(string $patientId, string $id): bool
    {
        $entry = self::query()->where('patient_id', $patientId)->findOrFail($id);

        if ($entry->recorded_by !== Actor::userId()) {
            throw new ApiError('not_your_entry', $entry->source === 'patient'
                ? 'سجل المريض هذه الحساسية، ولا يسحبها غيره. أضف تسجيلًا جديدًا بما تعرفه.'
                : 'كتب هذا التسجيل طبيب، ولا يسحبه غيره. إن كان فيه خطأ فيصححه من كتبه، أو يضيف طبيب آخر تسجيلًا جديدًا.', 422);
        }

        return self::query()->whereKey($id)->whereNull('withdrawn_at')->update(['withdrawn_at' => CarbonImmutable::now()]) === 1;
    }

    /** @param  array<string, ?string>  $entry */
    private static function insert(array $entry): string
    {
        try {
            return self::query()->toBase()->insertGetId($entry);
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                '23505' => new ApiError('already_recorded', 'هذا مسجل من قبل.', 422),
                'AL001' => new ApiError('allergies_recorded', 'توجد حساسية مسجلة، فلا يمكن تسجيل أنه لا توجد حساسية معروفة.', 422),
                'AL002' => new ApiError('too_many_allergies', 'وصلت إلى أكبر عدد من التسجيلات. اسحب ما لا تحتاجه أولًا.', 422),
                default => $e,
            };
        }
    }

    /** @return list<array<string, mixed>> */
    private static function shown(?Collection $entries): array
    {
        $time = fn (?string $time) => $time === null ? null : CarbonImmutable::parse($time)->toIso8601ZuluString();

        return ($entries ?? new Collection)->toBase()->map(fn (self $entry) => ['id' => $entry->id]
            + ($entry->kind === 'allergy' ? ['substance' => $entry->substance, 'reaction' => $entry->reaction] : [])
            + ['source' => $entry->source, 'author' => $entry->author_name, 'organization' => $entry->organization_name, 'recorded_at' => $time($entry->recorded_at)]
            + ($entry->withdrawn_at === null ? [] : ['kind' => $entry->kind, 'withdrawn_at' => $time($entry->withdrawn_at)])
            + ['can_withdraw' => $entry->withdrawn_at === null && $entry->recorded_by === Actor::userId()])->values()->all();
    }
}
