<?php

declare(strict_types=1);

namespace App\Domain\Pickup;

use App\Support\CairoTime;
use App\Support\ManageText;
use Illuminate\Support\Carbon;

/**
 * WHY A PICKUP LOOKS SUSPICIOUS (release 29 Dec 2026, part D). Marks for the team's list only: none of them refuses an
 * order or cancels one. Stored as codes with the reservation; the words are here.
 */
final class PickupSuspicion
{
    public const SAME_IP = 'same_ip';

    public const SAME_DEVICE = 'same_device';

    public const MANY_FROM_IP = 'many_from_ip';

    public const NAME = 'name';

    public const PHONE = 'phone';

    public const FAST = 'fast';

    public const NO_STAMP = 'no_stamp';

    public const NIGHT = 'night';

    /**
     * What the order itself says (the shared address and device are {@see PickupChecks}'s to count).
     *
     * @return list<string>
     */
    public static function of(?string $name, string $phone, ?int $fillSeconds, ?Carbon $at = null): array
    {
        $out = [];
        if (self::weakName($name)) {
            $out[] = self::NAME;
        }
        if (self::patternPhone($phone)) {
            $out[] = self::PHONE;
        }
        if ($fillSeconds === null) {
            $out[] = self::NO_STAMP;
        } elseif ($fillSeconds < PickupFormStamp::FAST_SECONDS) {
            $out[] = self::FAST;
        }
        $hour = (int) ($at ?? now())->copy()->setTimezone(CairoTime::ZONE)->format('G');
        if ($hour >= 1 && $hour < 6) {
            $out[] = self::NIGHT;
        }

        return $out;
    }

    /** One word, or fewer than five letters in all. */
    public static function weakName(?string $name): bool
    {
        $name = trim((string) $name);

        return count(preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: []) < 2 || preg_match_all('/\p{L}/u', $name) < 5;
    }

    /** Four equal digits in a row, or four going up or down by one (0000, 1234, 9876), after the 01 every mobile has. */
    public static function patternPhone(string $phone): bool
    {
        $d = substr(preg_replace('/\D+/', '', $phone) ?? '', 2);
        for ($i = 0; $i + 3 < strlen($d); $i++) {
            $step = (int) $d[$i + 1] - (int) $d[$i];
            if (abs($step) <= 1 && (int) $d[$i + 2] - (int) $d[$i + 1] === $step && (int) $d[$i + 3] - (int) $d[$i + 2] === $step) {
                return true;
            }
        }

        return false;
    }

    public static function label(string $code): string
    {
        return match ($code) {
            self::SAME_IP => ManageText::t('pickup_checks.reason_same_ip', 'نفس عنوان الإنترنت لحجز آخر مفتوح'),
            self::SAME_DEVICE => ManageText::t('pickup_checks.reason_same_device', 'نفس الجهاز لحجز آخر مفتوح'),
            self::MANY_FROM_IP => ManageText::t('pickup_checks.reason_many_from_ip', 'حجوزات كثيرة من نفس عنوان الإنترنت خلال ٢٤ ساعة'),
            self::NAME => ManageText::t('pickup_checks.reason_name', 'الاسم كلمة واحدة أو أقل من ٥ حروف'),
            self::PHONE => ManageText::t('pickup_checks.reason_phone', 'أرقام الهاتف متكررة أو متسلسلة'),
            self::FAST => ManageText::t('pickup_checks.reason_fast', 'عُبئ النموذج أسرع من اللازم'),
            self::NO_STAMP => ManageText::t('pickup_checks.reason_no_stamp', 'لم يصل وقت فتح صفحة الدفع'),
            self::NIGHT => ManageText::t('pickup_checks.reason_night', 'طُلب بين ١ و٦ صباحًا'),
            default => $code,
        };
    }
}
