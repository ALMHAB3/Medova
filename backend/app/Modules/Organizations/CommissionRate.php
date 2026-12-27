<?php

namespace App\Modules\Organizations;

/** The agreed rates of one contract: a map from service to whole basis points. No rate exists that was not agreed. */
final class CommissionRate
{
    private const ALL = ['consultation', 'laboratory', 'pharmacy', 'follow_up'];

    /** The database has the same rule. */
    public const SERVICES = [
        'hospital' => self::ALL,
        'clinic' => self::ALL,
        'dental_clinic' => self::ALL,
        'laboratory' => ['laboratory'],
        'pharmacy' => ['pharmacy'],
    ];

    /**
     * Nothing is converted: a number that came as a text or a decimal may not be what was agreed.
     *
     * @param  ?string  $type  null if it is not known, which is an error of its own
     * @return array<string, string> field and message
     */
    public static function errors(mixed $rates, ?string $type): array
    {
        if (! is_array($rates) || array_diff(array_keys($rates), self::ALL) !== []) {
            return ['rates' => 'اكتب النسب لخدمات معروفة فقط، ولكل خدمة نسبتها.'];
        }
        $errors = [];

        foreach ($rates as $service => $rate) {
            $name = __("validation.attributes.services.$service");

            if (! in_array($service, self::SERVICES[$type] ?? self::ALL, true)) {
                $errors["rates.$service"] = "لا يقدم هذا النوع من المؤسسات خدمة $name.";
            } elseif (! is_int($rate) || $rate < 1 || $rate > 10000) {
                $errors["rates.$service"] = "اكتب النسبة المتفق عليها لخدمة $name عددًا صحيحًا من 1 إلى 10000، وهي أجزاء من عشرة آلاف.";
            }
        }

        return $errors;
    }
}
