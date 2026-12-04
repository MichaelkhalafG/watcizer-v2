import { useForm } from '@inertiajs/react';

import { Badge } from '@/components/ui/badge';
import { Ltr } from '@/components/ui/bidi';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import ManageLayout from '@/layouts/ManageLayout';
import { useT } from '@/lib/i18n';

/**
 * Modes (2026-12-04) — DEVELOPER ONLY.
 *
 * Three switches for bad days and deploys: Testing, Emergency, Lock. Each card says what the mode does and what it
 * leaves alone, whether it is on, and - while on - who switched it, when and why. Switching ON needs a reason.
 * Every switch is logged and e-mailed to the developer accounts. The same switches exist on the server
 * (php artisan mode:on / mode:off / mode:status), which is the way back in if this page cannot be reached.
 */

interface Mode {
    name: string;
    on: boolean;
    reason: string;
    by: string;
    at: string;
    /** the scheduled commands this mode pauses */
    paused: string[];
}

function ModeCard({ mode }: { mode: Mode }) {
    const t = useT();
    const form = useForm({ on: !mode.on, reason: '' });

    const title: Record<string, string> = {
        testing: t('modes.testing', 'وضع الاختبار (للتحديثات)'),
        emergency: t('modes.emergency', 'وضع الطوارئ'),
        lock: t('modes.lock', 'وضع القفل'),
    };
    const does: Record<string, string> = {
        testing: t(
            'modes.testing_does',
            'المتجران يُتصفَّحان كالمعتاد. كل ما يكتب متوقف برسالة قصيرة باللغتين: السلة، إتمام الطلب، الحساب (تسجيل ودخول وتعديل)، التقييمات، العجلة، النماذج. لوحة التحكم للقراءة فقط لغير المطوّر. المهام المجدولة التي تغيّر الطلبات أو المخزون أو ترسل رسائل تتوقف.',
        ),
        emergency: t(
            'modes.emergency_does',
            'لا يبدأ أي دفع أونلاين في المتجرين. إعدادات الدفع لا تُمَس وتعود كما هي عند الإيقاف. الدفع عند الاستلام والاستلام من المتجر يعملان. لا تُلغى الطلبات غير المدفوعة، والرسائل التسويقية تتوقف، وتُنهى كل جلسات لوحة التحكم عدا المطوّر.',
        ),
        lock: t(
            'modes.lock_does',
            'لوحة التحكم مغلقة أمام الجميع عدا المطوّر: تُنهى جلساتهم فورًا ويُرفض دخولهم برسالة واضحة. المتجران لا يتأثران.',
        ),
    };
    const keeps = t('modes.callbacks_always', 'إشعارات مزوّدي الدفع تُستقبل وتُسجَّل في كل الأوضاع.');

    return (
        <form
            className="rounded-md border p-4"
            data-testid={`mode-${mode.name}`}
            onSubmit={(event) => {
                event.preventDefault();
                form.put(`/manage/modes/${mode.name}`, { preserveScroll: true, onSuccess: () => form.reset('reason') });
            }}
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-sm font-semibold">{title[mode.name] ?? mode.name}</h2>
                <Badge variant={mode.on ? 'default' : 'neutral'}>{mode.on ? t('modes.on', 'مفعّل') : t('modes.off', 'متوقف')}</Badge>
            </div>
            <p className="mt-2 text-sm text-muted-foreground">{does[mode.name] ?? ''}</p>
            <p className="mt-1 text-xs text-muted-foreground">{keeps}</p>
            {mode.paused.length > 0 ? (
                <p className="mt-1 text-xs text-muted-foreground">
                    {t('modes.paused_jobs', 'المهام المجدولة المتوقفة أثناءه:')} <Ltr>{mode.paused.join(', ')}</Ltr>
                </p>
            ) : null}

            {mode.on ? (
                <p className="mt-3 text-sm">
                    {t('modes.since', 'منذ')} <Ltr>{mode.at}</Ltr> · <Ltr>{mode.by}</Ltr> · {t('modes.reason', 'السبب')}: <span dir="auto">{mode.reason}</span>
                </p>
            ) : null}

            <div className="mt-4 flex flex-wrap items-end gap-3">
                {!mode.on ? (
                    <label className="grid flex-1 gap-1 text-sm">
                        <span className="font-medium">{t('modes.reason_label', 'السبب (مطلوب للتفعيل)')}</span>
                        <Input value={form.data.reason} maxLength={500} dir="auto" onChange={(event) => form.setData('reason', event.target.value)} />
                        {form.errors.reason ? <span className="text-xs text-destructive">{form.errors.reason}</span> : null}
                    </label>
                ) : null}
                <Button type="submit" size="sm" variant={mode.on ? 'outline' : 'default'} disabled={form.processing || (!mode.on && form.data.reason.trim() === '')}>
                    {mode.on ? t('modes.switch_off', 'إيقاف') : t('modes.switch_on', 'تفعيل')}
                </Button>
            </div>
        </form>
    );
}

export default function ModesIndex({ modes }: { modes: Mode[] }) {
    const t = useT();

    return (
        <ManageLayout title={t('modes.title', 'الأوضاع')}>
            <p className="text-sm text-muted-foreground">
                {t(
                    'modes.intro',
                    'ثلاثة مفاتيح للتحديثات والأيام الصعبة. كل تبديل يُسجَّل في سجل النشاط ويُرسَل بالبريد إلى حسابات المطوّر. من الخادم: php artisan mode:on <الاسم> --reason=السبب و mode:off <الاسم> و mode:status.',
                )}
            </p>
            <div className="mt-4 grid gap-4">
                {modes.map((mode) => (
                    // the key carries the state: after a switch the card is a new form (the button's direction flips)
                    <ModeCard key={`${mode.name}-${mode.on ? 'on' : 'off'}`} mode={mode} />
                ))}
            </div>
        </ManageLayout>
    );
}
