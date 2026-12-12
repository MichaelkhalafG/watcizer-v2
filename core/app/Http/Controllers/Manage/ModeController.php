<?php

declare(strict_types=1);

namespace App\Http\Controllers\Manage;

use App\Domain\Modes\Modes;
use App\Models\User;
use App\Support\CairoTime;
use App\Support\Coerce;
use App\Support\ManageText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * /manage/modes — THE MODES PAGE (2026-12-04). DEVELOPER ONLY (`manage-modes`, which no administrator holds): every
 * route here answers anybody else 403.
 *
 * Three cards: Testing, Emergency, Lock. Each is on or off; switching one ON needs a reason. The page shows who
 * switched it, when and why. Every switch is logged and e-mailed to the developer accounts ({@see Modes::switch()}).
 * The same switch exists on the server: `php artisan mode:on|off <name>`, `mode:status`.
 */
final class ModeController
{
    public function index(): Response
    {
        $modes = [];
        foreach (Modes::state() as $name => $row) {
            $modes[] = [
                'name' => $name,
                'on' => $row['on'],
                'reason' => $row['reason'],
                'by' => $row['by'],
                'at' => $row['at'] === '' ? '' : (CairoTime::show($row['at'], 'Y-m-d H:i') ?? $row['at']),   // Cairo (B4)
                'paused' => Modes::PAUSED[$name],
            ];
        }

        return Inertia::render('Manage/Modes/Index', ['modes' => $modes]);
    }

    public function update(Request $request, string $mode): RedirectResponse
    {
        if (! in_array($mode, Modes::NAMES, true)) {
            abort(404);
        }
        $data = Coerce::arr($request->validate([
            'on' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]));
        $on = filter_var($data['on'], FILTER_VALIDATE_BOOLEAN);
        $user = $request->user();

        try {
            $result = Modes::switch($mode, $on, Coerce::nstr($data['reason'] ?? null), $user instanceof User ? $user : null);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([
                'reason' => ManageText::t('modes.reason_required', 'اكتب السبب قبل تفعيل الوضع.'),
            ]);
        }

        if (! $result['changed']) {
            return back()->with('warning', ManageText::t('modes.unchanged', 'الوضع على هذه الحال بالفعل، ولم يتغيّر شيء.'));
        }
        $status = $on
            ? ManageText::t('modes.switched_on', 'تم تفعيل الوضع.')
            : ManageText::t('modes.switched_off', 'تم إيقاف الوضع.');

        return $result['mail_failed'] === []
            ? back()->with('status', $status)
            : back()->with('status', $status)->with('warning', ManageText::t('modes.mail_failed', 'تعذّر إرسال بريد الإشعار. التبديل تمّ ومسجّل في سجل النشاط.'));
    }
}
