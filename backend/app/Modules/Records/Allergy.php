<?php

namespace App\Modules\Records;

use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use App\Modules\Shared\PlainText;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * One allergy, or the statement that none is known, by the patient or by a doctor inside RecordAccess::open. The database
 * decides who sees and writes what, and fills in who wrote it and when. An entry never changes; its author
 * withdraws it, and an allergy ends the statement that none is known.
 */
class Allergy extends Model
{
    private const WITHDRAWN_SHOWN = 200; // The latest. The total says if there are more.

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /**
     * "not_recorded" means that nobody has said anything, never that there is no allergy. A doctor also sees the allergies that
     * were withdrawn, because "none known" after one of them is a reason to ask. The patient sees all that was withdrawn.
     *
     * @return array{status: string, allergies: list<array<string, mixed>>, none_known: list<array<string, mixed>>, withdrawn: list<array<string, mixed>>, withdrawn_total: int}
     */
    public static function overview(string $patientId, bool $forPatient = false): array
    {
        $entries = self::of($patientId)->whereNull('withdrawn_at')->orderByDesc('id')->get()->groupBy('kind');
        $withdrawn = self::of($patientId)->whereNotNull('withdrawn_at')->when(! $forPatient, fn (Builder $query) => $query->where('kind', 'allergy'));

        return [
            'status' => $entries->has('allergy') ? 'listed' : ($entries->has('none_known') ? 'none_known' : 'not_recorded'),
            'allergies' => self::shown($entries->get('allergy')),
            'none_known' => self::shown($entries->get('none_known')),
            'withdrawn_total' => $withdrawn->count(),
            'withdrawn' => self::shown($withdrawn->orderByDesc('withdrawn_at')->orderByDesc('id')->limit(self::WITHDRAWN_SHOWN)->get()),
        ];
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

        return self::insert($patientId, 'allergy', $data['substance'], ($data['reaction'] ?? '') ?: null);
    }

    public static function stateNoneKnown(string $patientId): string
    {
        return self::insert($patientId, 'none_known');
    }

    /** "allergy" or "none_known", or a 404. */
    public static function kind(string $patientId, string $id): string
    {
        return self::of($patientId)->findOrFail($id)->kind;
    }

    /** False if it was withdrawn already. The first answer may have been lost on the way, so that is no error by itself. */
    public static function withdraw(string $patientId, string $id): bool
    {
        $entry = self::of($patientId)->findOrFail($id);

        if ($entry->recorded_by !== Actor::userId()) {
            throw new ApiError('not_your_entry', $entry->source === 'patient'
                ? 'كتب المريض هذا التسجيل، ولا يسحبه غيره. أضف تسجيلًا جديدًا بما تعرفه.'
                : 'كتب هذا التسجيل طبيب، ولا يسحبه غيره. إن كان فيه خطأ فيصححه من كتبه، أو يضيف طبيب آخر تسجيلًا جديدًا.', 422);
        }

        return DB::scalar('select app.withdraw_allergy(?, ?)', [$patientId, $id]);
    }

    /** The table itself is closed. An error, and never an empty list, if this record is not open (app.require_record). */
    private static function of(string $patientId): Builder
    {
        return self::query()->fromRaw('app.allergies_of(?) as allergies', [$patientId]);
    }

    private static function insert(string $patientId, string $kind, ?string $substance = null, ?string $reaction = null): string
    {
        try {
            return DB::scalar('select app.add_allergy(?, ?, ?, ?)', [$patientId, $kind, $substance, $reaction]);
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
            + ($entry->withdrawn_at === null ? [] : ['kind' => $entry->kind, 'withdrawn_at' => $time($entry->withdrawn_at), 'withdrawn_by' => $entry->withdrawn_source])
            + ['can_withdraw' => $entry->withdrawn_at === null && $entry->recorded_by === Actor::userId()])->values()->all();
    }
}
