<?php

declare(strict_types=1);

namespace App\Domain\Modes;

use App\Domain\Access\Preferences;
use App\Support\Coerce;
use App\Support\ManageText;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * WHAT THE MODES DO TO A DASHBOARD REQUEST (2026-12-04). Asked by EnsureDashboardAccess for every signed-in request
 * under /manage, after the role check. THE DEVELOPER IS NEVER REFUSED: whoever can switch a mode off can always reach
 * the page that does it.
 *
 *   LOCK       everybody else is signed out, now, and told why on the sign-in page (which refuses them too).
 *   EMERGENCY  a session that signed in before the switch is signed out once; signing in again is allowed.
 *   TESTING    reads work; anything that would write is refused and the page says the dashboard is read-only.
 */
final class DashboardGate
{
    public static function refusal(Request $request, bool $developer): ?Response
    {
        if ($developer) {
            return null;
        }
        if (Modes::on(Modes::LOCK)) {
            return self::signOut($request, fn (): string => self::lockedMessage());
        }
        $cut = Modes::sessionsCutAt();
        if ($cut > 0 && Coerce::int($request->session()->get(Modes::SESSION_LOGIN_AT, 0)) < $cut) {
            return self::signOut($request, fn (): string => ManageText::t('modes.signed_out_emergency', 'تم تفعيل وضع الطوارئ فأُنهيت كل الجلسات. سجّل الدخول من جديد للمتابعة.'));
        }
        if (Modes::on(Modes::TESTING) && ! in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $message = ManageText::t('modes.read_only', 'وضع الاختبار مفعّل: لوحة التحكم للقراءة فقط الآن، ولم يُحفظ أي تغيير. حاول بعد انتهاء التحديث.');

            return $request->expectsJson() && ! $request->header('X-Inertia')
                ? response()->json(['message' => $message, 'code' => Modes::TESTING_CODE], 503, ['Cache-Control' => 'no-store, private'])
                : back()->with('error', $message);
        }

        return null;
    }

    public static function lockedMessage(): string
    {
        return ManageText::t('modes.locked', 'لوحة التحكم مغلقة مؤقتًا (وضع القفل). تواصل مع المطوّر.');
    }

    /** @param  callable(): string  $words  asked AFTER the locale is the sign-in page's */
    private static function signOut(Request $request, callable $words): Response
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        // the sign-in page is a guest page: its words are in the guest locale, like the farewell of a normal sign-out
        app()->setLocale(Preferences::localeFor(null));
        $message = $words();

        return $request->expectsJson() && ! $request->header('X-Inertia')
            ? response()->json(['message' => $message], 401)
            : redirect()->route('manage.login')->with('status', $message);
    }
}
