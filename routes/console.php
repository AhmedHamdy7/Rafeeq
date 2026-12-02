<?php

use App\Domains\Admin\Models\AdminAction;
use App\Domains\Identity\Models\OtpChallenge;
use App\Domains\Identity\Models\SecurityEvent;
use App\Domains\Matching\Models\SearchHistory;
use App\Domains\Notification\Models\Message;
use App\Domains\Notification\Models\Notification;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\Payment\Models\PaymentWebhook;
use App\Domains\Shared\Models\IdempotencyKey;
use App\Domains\Shared\Support\SystemHealth;
use App\Domains\Trip\Models\LiveActivity;
use App\Domains\Undo\Models\UndoToken;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Scheduled work
|--------------------------------------------------------------------------
|
| Every recurring job the platform depends on. A job listed here needs a cron
| entry running `php artisan schedule:run` every minute on the server, or none
| of it happens — which is worth stating because a commute that stops being
| bookable a month after it was created is a silent failure nobody notices
| until a passenger cannot book next month.
|
*/

/*
 * Rolls the scheduled-trip horizon forward and archives commutes whose end date
 * has passed. Early morning, in Cairo time, so a day's trips exist before anyone
 * is awake to look for them.
 *
 * `withoutOverlapping` because a slow run must not be joined by the next one:
 * generation is idempotent, but two passes over the same offers is wasted work.
 */
Schedule::command('commutes:generate-trips')
    ->dailyAt('03:00')
    ->timezone('Africa/Cairo')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('pricing:reprice-future-trips')
    ->dailyAt('03:15')
    ->timezone('Africa/Cairo')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('commutes:refresh-roads')
    ->dailyAt('02:30')
    ->timezone('Africa/Cairo')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('places:refresh-coordinates')
    ->dailyAt('02:45')
    ->timezone('Africa/Cairo')
    ->withoutOverlapping()
    ->onOneServer();

/*
 * The membership side of the same daily roll: stale requests expired, leave
 * notices completed, and committed members seated on the days the generator has
 * just created.
 *
 * Deliberately AFTER trip generation. Reversed, it would seat members on
 * yesterday's horizon and the newest day would stay empty until tomorrow — which
 * is the failure it exists to prevent, one day later.
 */
Schedule::command('memberships:roll-forward')
    ->dailyAt('03:30')
    ->timezone('Africa/Cairo')
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Writes the buffered GPS points down (pitfall #46).
 *
 * Every thirty seconds, because that is the interval the Bible names and because the window
 * is also the exposure: whatever is buffered when the process dies is lost, and a trail with
 * a thirty-second hole in it is still evidence while a trail with a ten-minute hole is not.
 *
 * `withoutOverlapping` because two flushes racing over the same buffer would each take half
 * of it — `Cache::pull` is read-and-clear, so the loser writes nothing and reports success.
 */
/*
 * Reveals one-sided ratings whose window has run out (Bible §9).
 *
 * 🔴 The half that stops silence from being a veto: without it, a passenger who never rates keeps
 * her driver's rating hidden for ever, and not writing a review becomes the quietest way to
 * suppress one.
 *
 * Hourly rather than daily, because the window is measured in days and a daily pass would make the
 * reveal land up to 24 hours late — long enough for somebody watching for it to notice the pattern
 * of WHEN things appear, which is a weaker version of the leak the design closes.
 */
Schedule::command('ratings:reveal-due')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * "Last day to rate your trip" — one reminder per person per booking (per run for a driver), in
 * the final 24 hours of the window. Hourly so the reminder lands near the start of that last day
 * for everybody, whatever time their trip left; idempotent, so running it again sends nothing new.
 *
 * If it does not run: nobody is reminded, and somebody who never rates keeps the other side's
 * rating hidden until the window closes — the quiet veto the reminder exists to discourage.
 */
Schedule::command('ratings:send-reminders')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Saved ride requests past their expiry become `expired`. Matching already ignores them by date, so
 * nobody is matched to a stale request either way — what this fixes is the passenger's own list,
 * which otherwise shows a request as active for ever and never tells them to save a new one.
 */
Schedule::command('demands:expire')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * 🔴 The safety net under "PAID on drop-off" (PAY-07): any travelled cash seat the drop-off did not
 * settle is settled here, its commission written to the driver's debt. Idempotent — one charge per
 * booking by key.
 *
 * If it does not run: a seat whose drop-off failed half-way stays unpaid and its commission is never
 * recorded.
 */
Schedule::command('payments:settle-cash')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * 🔴 The weekly debt cycle (PAY-11 → PAY-17, PAY-45): last week's late fee once its Friday has
 * passed, the day's reminder from `debt.reminder_hour`, and suspension for debt — a driver after
 * the second missed Friday, a passenger after 14 days unpaid. Hourly, and safe to repeat.
 *
 * If it does not run: nobody is reminded, no late fee is added and nobody is ever suspended for
 * debt — the Friday deadline becomes a suggestion.
 */
Schedule::command('payments:sweep-debts')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('earnings:rebuild-day', ['--since' => now('Africa/Cairo')->subDays(3)->toDateString()])
    ->dailyAt('03:45')
    ->timezone('Africa/Cairo')
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Pitfall #39: every debt account (driver and passenger side) against the sum of its ledger.
 * Reports drift to the critical log and fails; never repairs it (see ReconcileDebtAccountsAction).
 */
Schedule::command('payments:reconcile-balances')
    ->dailyAt('03:30')
    ->timezone('Africa/Cairo')
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Night escort (Master Plan: 9 PM–5 AM). Shortly before the window opens, so the live board shows
 * every corridor armed by the time the first night run starts; idempotent, so a second run (or a
 * retry after a failed deploy) arms nothing new. Off when `safety.night_escort_enabled` is 0.
 *
 * If it does not run: no corridor is under escort tonight unless somebody on the desk arms it by
 * hand — and the dashboard tile reads "0 corridors armed", which is how that gets noticed.
 */
Schedule::command('escort:arm-tonight')
    ->dailyAt('20:45')
    ->timezone('Africa/Cairo')
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Announcements staff scheduled for later (Z01). Every minute, so "Sat 18:00" means 18:00.
 * Idempotent: each one is claimed before it is queued.
 */
Schedule::command('announcements:send-due')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('attendance:evening-check')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('trips:flush-locations')
    ->everyThirtySeconds()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Sends the outbox events that have not gone out yet (Feature 03 v5).
 *
 * 🔴 Every minute, because what it carries is a seat race: a client told thirty seconds late that a
 * seat opened has already lost it to whoever was told on time. The row is written in the same
 * transaction as the fact, so nothing is ever lost — this is what makes it timely as well as
 * certain.
 *
 * `withoutOverlapping`, so two passes cannot both pick up the same pending row and deliver it
 * twice. A consumer must deduplicate anyway (v5 requires it), but there is no reason to generate
 * the duplicates ourselves.
 */
Schedule::command('outbox:publish')
    ->everyThirtySeconds()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Closes runs long past their promised arrival that the driver never closed (Feature 03 v5).
 *
 * 🔴 Only when nobody is aboard and nobody is still awaiting a decision — see
 * `AutoFinishTripsAction` on why those two conditions are the whole safety of it. A driver still on
 * the road taps "Still driving" and buys another fifteen minutes, as often as she needs.
 *
 * Every five minutes rather than hourly: the window this closes is one where a passenger's app
 * still says she is in a moving car and the driver's still offers to collect people she has already
 * dropped. An hour of that is an hour of three screens disagreeing with the street.
 */
Schedule::command('trips:auto-finish')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * The other end of the same problem: mornings that never STARTED (Feature 03 v5 §240).
 *
 * 🔴 Every minute, and it has to be: the first rung is at +1 and the warning to the people waiting
 * is at +5. On a five-minute cadence the warning would land anywhere between five and ten minutes
 * late, and the whole point of it is the woman standing on a kerb deciding whether to keep waiting.
 *
 * If it does not run: nobody is told their driver never set off, seats stay `confirmed` on mornings
 * that never happened — so a trip list claims journeys nobody took — and no driver's record shows
 * any of it.
 */
Schedule::command('trips:sweep-delays')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Closes seat requests whose window has run out (Feature 03 v5 §416), and one-day requests whose day
 * has passed (Feature 03 R-4). Nothing else expires: requests stay open until answered.
 *
 * 🔴 Every minute because of the three-minute one. The same sweep already ran with the daily
 * membership roll, which was right while every window was forty-eight hours — a request sitting
 * `pending` a few hours past expiry was invisible, since nothing could be done with it. A request to
 * join a moving run expires in three minutes and the driver is looking at it on a sheet now; a
 * status that caught up tomorrow would show her a live question that had already timed out.
 *
 * ⚠️ Display truth, not the rule: approval reads `expires_at` itself, so a sweep that failed to run
 * could make the sheet wrong but never make a timed-out request approvable.
 */
Schedule::command('requests:expire')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('swaps:widen-offers')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('requests:refresh-route-impacts')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('swaps:apply-due')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('commutes:apply-pauses')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('proposals:remind-and-close')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('demand:build-trips')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('places:build-popular')
    ->dailyAt('02:30')
    ->withoutOverlapping()
    ->onOneServer();

/*
 * "Your commute leaves in an hour" / "…in 10 minutes", to the driver and every confirmed passenger
 * (Feature 03 files §8). Every minute, because the ten-minute one is useless five minutes late.
 * Each is sent once per day, stamped on the day, so overlapping or repeated runs cannot repeat it.
 *
 * If it does not run: nobody is reminded. The commute still happens.
 */
Schedule::command('trips:send-reminders')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * "Your driving licence expires soon" (Feature 03 files §8), once per expiry date, starting the
 * same day the driver card starts saying "Expiring". Mid-morning Cairo time, not at night.
 *
 * If it does not run: the card still warns her, but nothing reaches her phone.
 */
Schedule::command('licences:warn-expiring')
    ->dailyAt('10:15')
    ->timezone('Africa/Cairo')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('registrations:warn-expiring')
    ->dailyAt('10:20')
    ->timezone('Africa/Cairo')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('registrations:stop-expired')
    ->dailyAt('00:15')
    ->timezone('UTC')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('licences:stop-expired')
    ->dailyAt('00:10')
    ->timezone('UTC')
    ->withoutOverlapping()
    ->onOneServer();

/*
 * 🔒 Deletes GPS trails past their retention date (ERD §23.4: 90 days).
 *
 * Not housekeeping. `trip_locations` is a record of where real people were, kept for one
 * purpose — a dispute with no other evidence — and past ninety days that purpose is gone.
 * A record with no purpose left is something to be subpoenaed, breached or repurposed, and
 * none of those were consented to. Keeping this running is part of what makes collecting
 * the data defensible at all.
 *
 * Early morning, when the tables are quiet: the delete walks tens of millions of rows.
 */
Schedule::command('trips:purge-locations')
    ->dailyAt('04:00')
    ->timezone('Africa/Cairo')
    ->withoutOverlapping()
    ->onOneServer();

/*
 * 🔒 Destroys private files past their `purge_after` date — identity documents, vehicle documents
 * and report evidence (ERD §18). The same kind of promise as the GPS purge above, and one the member
 * is shown: a report's evidence carries its destruction date in the app.
 *
 * Files under review and evidence on open cases are held (see PurgeExpiredFilesAction). If it does
 * not run: national IDs and photographs of bad moments are kept indefinitely, past a date the
 * member was told.
 */
Schedule::command('files:purge-expired')
    ->dailyAt('04:30')
    ->timezone('Africa/Cairo')
    ->withoutOverlapping()
    ->onOneServer();

/*
 * 🔒 Retention for the rows ERD §18 gives a lifetime: login codes (7 days), the inbox and push log
 * (90 days), trip chat (90 days), payment webhooks (90 days), the security log and the admin audit log (24 months each). The
 * models are listed by name because `model:prune` only looks in app/Models on its own, and every
 * model here lives under app/Domains — without the list it would run, find nothing, and succeed.
 *
 * If it does not run: everybody's trip chat is kept for ever, past a period the platform declared.
 */
Schedule::command('model:prune', ['--model' => [
    LiveActivity::class,
    OtpChallenge::class,
    Notification::class,
    Message::class,
    PaymentWebhook::class,
    SecurityEvent::class,
    AdminAction::class,
    /*
     * 🔒 Recent searches (90 days). On this list for a privacy reason rather than a storage one: a
     * search history is a record of where somebody lives and works, kept only to save her typing.
     * Measured from when a search was first made, so a route she re-runs weekly still ages out.
     */
    SearchHistory::class,
    /*
     * Delivered outbox events, on the same clock as the push log (14 days). Unlike every other
     * model on this list, its `prunable()` is keyed on `published_at` rather than age — an
     * UNDELIVERED row is kept for ever, because it is the only evidence the mechanism failed.
     */
    OutboxEvent::class,
    IdempotencyKey::class,
    UndoToken::class,
]])
    ->dailyAt('04:45')
    ->timezone('Africa/Cairo')
    ->withoutOverlapping()
    ->onOneServer();

/*
 * The nightly backup (database + uploaded files, last 7 days kept). See config/rafeeq.php →
 * backup, and BackupNow. Infrastructure only: it reads, it never changes anything.
 *
 * If it does not run: the System page shows the last backup getting older, in red after a day.
 */
Schedule::command('rafeeq:backup')
    ->dailyAt('23:55')
    ->timezone('Africa/Cairo')
    ->when(fn (): bool => (bool) config('rafeeq.backup.enabled'))
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Notification campaigns (the dashboard's Campaigns page): one-offs at their time, recurring ones
 * on their days, trigger ones to members who newly match — 09:00–21:00 Cairo for the automatic
 * kinds. Every send is claimed once, so overlapping or retried runs cannot double-send.
 */
Schedule::command('campaigns:run')
    ->everyFiveMinutes()
    ->withoutOverlapping();

/*
 * The scheduler's own heartbeat: a file touched every minute, which the System page reads to
 * show whether the scheduler is running at all. A file rather than the cache, so clearing the
 * cache cannot make a healthy scheduler look stopped.
 */
Schedule::call(fn () => @touch(SystemHealth::heartbeatFile()))
    ->name('ops:scheduler-heartbeat')
    ->everyMinute();
