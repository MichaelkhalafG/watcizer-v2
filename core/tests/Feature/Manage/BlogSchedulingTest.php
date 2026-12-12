<?php

use App\Domain\Activity\ActivityLog;
use App\Domain\Content\ArticleGate;
use App\Domain\Content\BlogPublisher;
use App\Domain\Content\QualityGate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ViewErrorBag;
use Tests\Support\Props;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;

/*
 * D1 - DASHBOARD ARTICLE SCHEDULING (2026-12-06, Michael's text): a draft is scheduled from the articles screen in CAIRO
 * time (stored UTC), rescheduled, unscheduled, or published now; a past time is refused; the quality gate that
 * blog:import runs also runs on Schedule and Publish now (blog:publish-due checks nothing - CHECKUP L5); every change is
 * in the activity log; the queue alert counts what the screen schedules.
 *
 * The app clock is pinned to UTC as production has it (this machine's .env says Cairo, which would make every
 * conversion a no-op), and "now" is fixed: 6 Dec 2026 10:00 UTC = 12:00 Cairo.
 */

beforeEach(function () {
    $GLOBALS['d1_zone_before'] = config()->string('app.timezone');
    config(['app.timezone' => 'UTC']);
    date_default_timezone_set('UTC');
    Carbon::setTestNow(Carbon::parse('2026-12-06 10:00:00', 'UTC'));
});
afterEach(function () {
    Carbon::setTestNow();
    $zone = $GLOBALS['d1_zone_before'] ?? 'UTC';
    config(['app.timezone' => is_string($zone) && $zone !== '' ? $zone : 'UTC']);
    date_default_timezone_set(is_string($zone) && $zone !== '' ? $zone : 'UTC');
});

/** A gate with a fixed verdict, for the tests about scheduling itself (the real gate is used where it is the subject). */
function d1Gate(bool $passes): void
{
    app()->instance(ArticleGate::class, new class(app(QualityGate::class), $passes) extends ArticleGate
    {
        public function __construct(QualityGate $gate, private readonly bool $passes)
        {
            parent::__construct($gate);
        }

        public function check(int $blogId): array
        {
            return $this->passes ? ['passed' => true, 'reasons' => []] : ['passed' => false, 'reasons' => ['EN: too short (fixture)']];
        }
    });
}

function d1Draft(string $title = 'Scheduling test'): int
{
    actingAs(Staff::admin())->post('/manage/blogs', [
        'storefront_id' => 1,
        'is_published' => false,
        'title' => ['ar' => 'مقال للجدولة', 'en' => $title],
        'body' => ['ar' => 'نص قصير', 'en' => 'A short text'],
    ])->assertSessionHasNoErrors();

    return T::int(DB::table('core_blogs')->orderByDesc('id')->value('id'));
}

/** @return array<mixed> the stored row */
function d1Row(int $id): array
{
    return (array) T::one(DB::table('core_blogs')->where('id', $id));
}

/** @return array<mixed> the list row the screen shows for this article */
function d1ListRow(int $id): array
{
    $props = Props::of(actingAs(Staff::admin())->get('/manage/blogs')->assertOk());
    foreach (T::arr($props['rows'] ?? []) as $row) {
        $row = T::arr($row);
        if (T::int($row['id'] ?? 0) === $id) {
            return $row;
        }
    }

    return [];
}

it('schedules a draft at a Cairo time just after midnight: stored as the evening before in UTC, shown as typed', function () {
    d1Gate(true);
    $id = d1Draft();

    actingAs(Staff::admin())->put("/manage/blogs/{$id}/schedule", ['publish_at' => '2026-12-10T00:30'])->assertSessionHasNoErrors();

    $row = d1Row($id);
    expect(T::str($row['status']))->toBe('scheduled')
        ->and(T::str($row['publish_at']))->toBe('2026-12-09 22:30:00')
        ->and(d1ListRow($id)['publish_at'] ?? null)->toBe('2026-12-10 00:30');
});

it('schedules a July date at +3 (Egypt\'s summer time), never a fixed +2', function () {
    d1Gate(true);
    $id = d1Draft();

    actingAs(Staff::admin())->put("/manage/blogs/{$id}/schedule", ['publish_at' => '2027-07-10T00:30'])->assertSessionHasNoErrors();

    expect(T::str(d1Row($id)['publish_at']))->toBe('2027-07-09 21:30:00')
        ->and(d1ListRow($id)['publish_at'] ?? null)->toBe('2027-07-10 00:30');
});

it('reschedules, and writes an activity entry for each change with the stored times', function () {
    d1Gate(true);
    $id = d1Draft();
    $mark = T::int(DB::table(ActivityLog::TABLE)->max('id') ?? 0);

    actingAs(Staff::admin())->put("/manage/blogs/{$id}/schedule", ['publish_at' => '2026-12-10T09:00'])->assertSessionHasNoErrors();
    actingAs(Staff::admin())->put("/manage/blogs/{$id}/schedule", ['publish_at' => '2026-12-12T09:00'])->assertSessionHasNoErrors();

    expect(T::str(d1Row($id)['publish_at']))->toBe('2026-12-12 07:00:00')
        ->and(T::str(d1Row($id)['status']))->toBe('scheduled');

    $entries = DB::table(ActivityLog::TABLE)->where('id', '>', $mark)
        ->where('subject_type', 'core_blogs')->where('subject_id', $id)->where('action', ActivityLog::UPDATED)
        ->orderBy('id')->get();
    expect($entries)->toHaveCount(2);
    $last = T::one(DB::table(ActivityLog::TABLE)->where('id', T::int(T::arr((array) $entries->last())['id'] ?? 0)));
    $text = json_encode($last, JSON_UNESCAPED_UNICODE) ?: '';
    expect($text)->toContain('2026-12-10 07:00:00')
        ->and($text)->toContain('2026-12-12 07:00:00');
});

it('refuses a time that has passed in CAIRO, even when it would still be ahead on the UTC clock', function () {
    d1Gate(true);
    $id = d1Draft();

    // now is 12:00 Cairo (10:00 UTC): 11:00 Cairo has passed, though "11:00" read as UTC would be an hour ahead
    actingAs(Staff::admin())->put("/manage/blogs/{$id}/schedule", ['publish_at' => '2026-12-06T11:00'])
        ->assertSessionHasErrors('publish_at');
    actingAs(Staff::admin())->put("/manage/blogs/{$id}/schedule", ['publish_at' => 'tomorrow-ish'])
        ->assertSessionHasErrors('publish_at');

    expect(T::str(d1Row($id)['status']))->toBe('draft')
        ->and(d1Row($id)['publish_at'])->toBeNull();

    // 12:30 Cairo is ahead: accepted
    actingAs(Staff::admin())->put("/manage/blogs/{$id}/schedule", ['publish_at' => '2026-12-06T12:30'])->assertSessionHasNoErrors();
    expect(T::str(d1Row($id)['publish_at']))->toBe('2026-12-06 10:30:00');
});

it('runs the REAL quality gate on Schedule and on Publish now: a failing article is neither, and the reasons are shown', function () {
    $id = d1Draft('Too short to pass');

    $scheduled = actingAs(Staff::admin())->put("/manage/blogs/{$id}/schedule", ['publish_at' => '2026-12-10T09:00'])
        ->assertSessionHasErrors('publish_at');
    $published = actingAs(Staff::admin())->put("/manage/blogs/{$id}/publish", ['is_published' => true])
        ->assertSessionHasErrors('is_published');

    $bag = session('errors');
    $errors = $bag instanceof ViewErrorBag ? $bag->getBag('default')->toArray() : [];
    $message = T::str(T::arr($errors['is_published'] ?? [])[0] ?? '');
    expect($message)->toContain('EN: ')
        ->and($message)->toContain('AR: ');

    $row = d1Row($id);
    expect(T::str($row['status']))->toBe('draft')
        ->and($row['publish_at'])->toBeNull()
        ->and($row['published_at'])->toBeNull()
        ->and($row['gate_checked_at'])->not->toBeNull('the verdict is recorded on the row, as blog:import records it');
    unset($scheduled, $published);
});

it('publishes now through the gate: created with "publish" and refused, it is saved as a draft and opens its edit page', function () {
    d1Gate(false);
    $before = T::int(DB::table('core_blogs')->count());

    actingAs(Staff::admin())->post('/manage/blogs', [
        'storefront_id' => 1,
        'is_published' => true,
        'title' => ['ar' => 'مقال لا يجتاز', 'en' => 'Fails the gate'],
        'body' => ['ar' => 'نص', 'en' => 'Text'],
    ])->assertSessionHasErrors('is_published')->assertRedirectContains('/edit');

    $id = T::int(DB::table('core_blogs')->orderByDesc('id')->value('id'));
    expect(T::int(DB::table('core_blogs')->count()))->toBe($before + 1)
        ->and(T::str(d1Row($id)['status']))->toBe('draft')
        ->and(d1Row($id)['published_at'])->toBeNull();

    d1Gate(true);
    actingAs(Staff::admin())->put("/manage/blogs/{$id}/publish", ['is_published' => true])->assertSessionHasNoErrors();
    expect(T::str(d1Row($id)['status']))->toBe('published');
});

it('unschedules back to a draft, and refuses to unschedule what is not scheduled', function () {
    d1Gate(true);
    $id = d1Draft();
    actingAs(Staff::admin())->put("/manage/blogs/{$id}/unschedule")->assertSessionHasErrors('publish_at');

    actingAs(Staff::admin())->put("/manage/blogs/{$id}/schedule", ['publish_at' => '2026-12-10T09:00'])->assertSessionHasNoErrors();
    actingAs(Staff::admin())->put("/manage/blogs/{$id}/unschedule")->assertSessionHasNoErrors();

    expect(T::str(d1Row($id)['status']))->toBe('draft')
        ->and(d1Row($id)['publish_at'])->toBeNull();
});

it('takes a scheduled article back to the drafts when its edited text fails the gate', function () {
    d1Gate(true);
    $id = d1Draft();
    actingAs(Staff::admin())->put("/manage/blogs/{$id}/schedule", ['publish_at' => '2026-12-10T09:00'])->assertSessionHasNoErrors();

    d1Gate(false);
    actingAs(Staff::admin())->put("/manage/blogs/{$id}", [
        '_complete' => 1,
        'storefront_id' => 1,
        'is_published' => false,
        'title' => ['ar' => 'مقال للجدولة', 'en' => 'Scheduling test, edited'],
        'body' => ['ar' => 'نص', 'en' => 'Edited'],
    ])->assertSessionHasErrors('publish_at');

    expect(T::str(d1Row($id)['status']))->toBe('draft')
        ->and(d1Row($id)['publish_at'])->toBeNull();
});

it('feeds what the screen schedules to the queue alert and to blog:publish-due', function () {
    d1Gate(true);
    $id = d1Draft();
    $sf = T::int(d1Row($id)['storefront_id']);
    $daysBefore = BlogPublisher::queueDays()[$sf] ?? 0.0;

    // queueDays() measures from PHP's REAL clock (time()), not the test clock, so the date is 90 days from the real today
    // at noon Cairo (a fixed date decayed: 6 Mar 2027 read 84.8 days on 11 Dec 2026). Later than the test clock's
    // 6 Dec 2026, so the screen takes it as a future time.
    $cairo = new DateTimeZone('Africa/Cairo');
    $at = (new DateTimeImmutable('now', $cairo))->modify('+90 days')->setTime(12, 0);
    actingAs(Staff::admin())->put("/manage/blogs/{$id}/schedule", ['publish_at' => $at->format('Y-m-d\TH:i')])->assertSessionHasNoErrors();
    expect(BlogPublisher::queueDays()[$sf] ?? 0.0)->toBeGreaterThanOrEqual(max(85.0, $daysBefore));

    // only this article is due: the copy's own queue (overdue rows) is set aside inside the test's transaction
    DB::table('core_blogs')->where('status', 'scheduled')->where('id', '<>', $id)->update(['status' => 'held']);
    Carbon::setTestNow(Carbon::instance($at->setTimezone(new DateTimeZone('UTC'))->modify('+1 second')));
    $paused = BlogPublisher::paused($sf);
    app(BlogPublisher::class)->publishDue();

    expect(T::str(d1Row($id)['status']))->toBe($paused ? 'scheduled' : 'published');
});
