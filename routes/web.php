<?php

use App\Http\Controllers\AccountDeletionPageController;
use App\Http\Controllers\Admin\HomeController;
use App\Http\Controllers\Admin\LocaleController;
use App\Http\Controllers\Admin\LogoutController;
use App\Http\Controllers\Admin\StaffFileController;
use App\Http\Controllers\Docs\ApiDocsController;
use App\Http\Controllers\LiveShareController;
use App\Http\Middleware\SetAdminLocale;
use App\Livewire\Admin\AcceptInvitation;
use App\Livewire\Admin\Account;
use App\Livewire\Admin\Announcements;
use App\Livewire\Admin\Appeals;
use App\Livewire\Admin\AppVersions;
use App\Livewire\Admin\AuditLog;
use App\Livewire\Admin\Campaigns;
use App\Livewire\Admin\Content;
use App\Livewire\Admin\Coupons;
use App\Livewire\Admin\Dashboard;
use App\Livewire\Admin\Directory\BookingDetail;
use App\Livewire\Admin\Directory\Bookings;
use App\Livewire\Admin\Directory\ChangeProposals;
use App\Livewire\Admin\Directory\CommuteDetail;
use App\Livewire\Admin\Directory\Commutes;
use App\Livewire\Admin\Directory\Demands;
use App\Livewire\Admin\Directory\SeatOffers;
use App\Livewire\Admin\Directory\SeatRequests;
use App\Livewire\Admin\Directory\TripDayDetail;
use App\Livewire\Admin\Directory\TripDays;
use App\Livewire\Admin\Directory\VehicleDetail;
use App\Livewire\Admin\Directory\Vehicles;
use App\Livewire\Admin\DriverApplications;
use App\Livewire\Admin\Escort;
use App\Livewire\Admin\Ledger;
use App\Livewire\Admin\LiveTrips;
use App\Livewire\Admin\Login;
use App\Livewire\Admin\MemberProfile;
use App\Livewire\Admin\Members;
use App\Livewire\Admin\OtpLogs;
use App\Livewire\Admin\PaymentMethods;
use App\Livewire\Admin\Payments;
use App\Livewire\Admin\ProfilePhotos;
use App\Livewire\Admin\ReplacementCars;
use App\Livewire\Admin\ReportDetail;
use App\Livewire\Admin\Reports;
use App\Livewire\Admin\SafeStops;
use App\Livewire\Admin\SafetyCases;
use App\Livewire\Admin\Settings;
use App\Livewire\Admin\Settlements;
use App\Livewire\Admin\SosDetail;
use App\Livewire\Admin\StarterPlaces;
use App\Livewire\Admin\Statistics;
use App\Livewire\Admin\Support;
use App\Livewire\Admin\SupportCase;
use App\Livewire\Admin\SupportChat;
use App\Livewire\Admin\System;
use App\Livewire\Admin\Team;
use App\Livewire\Admin\VerificationQueue;
use Illuminate\Support\Facades\Route;

// The bare domain opens the dashboard: staff land on their home page, and anybody signed
// out lands on the sign-in page (admin.home is behind auth:admin, which sends them there).
Route::redirect('/', '/admin');

/*
|--------------------------------------------------------------------------
| Live trip share (Chapter 10)
|--------------------------------------------------------------------------
|
| 🔴 The only route in the application that serves real data with NO authentication. The token IS
| the credential, so the controller is written as if the URL were public — because for practical
| purposes it is: it gets pasted into WhatsApp, forwarded and screenshotted.
|
| 🔒 Short path on purpose (`/s/`), because the link is read aloud and retyped. And outside `/v1`
| on purpose: this is a web page for a person, not an endpoint for the app, and it must never
| appear in the API contract the mobile team builds against.
|
| Rate-limited by IP: the token is 32 random bytes, so guessing is not a practical attack, but an
| unthrottled public route is a free amplifier for anybody who wants one.
|
*/
Route::get('/s/{token}', [LiveShareController::class, 'show'])
    ->middleware('throttle:60,1')
    ->name('live-share.show');

/*
|--------------------------------------------------------------------------
| Delete your account — the web page Google Play requires (F1-4)
|--------------------------------------------------------------------------
|
| For somebody who can no longer open the app. Outside `/v1` for the same reason as the live share:
| a page for a person, not part of the app's contract. The code it texts is a `high_risk_action`
| code, so it cannot sign anybody in; the OTP rate limits apply as everywhere, and the IP throttle
| is on top of them.
|
*/
Route::prefix('delete-account')->middleware('throttle:20,1')->group(function (): void {
    Route::get('/', [AccountDeletionPageController::class, 'show'])->name('account-deletion.show');
    Route::post('code', [AccountDeletionPageController::class, 'requestCode'])->name('account-deletion.code');
    Route::post('confirm', [AccountDeletionPageController::class, 'confirm'])->name('account-deletion.confirm');
});

/*
|--------------------------------------------------------------------------
| Admin dashboard — decision D4
|--------------------------------------------------------------------------
|
| Livewire on the `web` session, deliberately NOT a JSON API: D4 says "لغة واحدة،
| مفيش API layer للأدمن". `ScreenApiMapTest` enforces the other half of that — no
| admin route may appear under /v1.
|
| 🔒 Three middleware on every page behind sign-in, and each one closes a different
| door:
|
|   auth:admin     — is there an admin session at all
|   admin.mfa      — did THIS session pass the second factor (not just: is the
|                    account enrolled) — covers any future path that logs an admin in
|                    without going through AuthenticateAdminAction
|   admin.fresh    — has the screen been idle past the limit (Chapter 12 §Security)
|
| Permissions are NOT applied here. They are per-page and re-checked inside each
| Livewire action, because a Livewire action is a POST the browser can make directly
| and route middleware does not see it.
|
*/
Route::prefix('admin')->name('admin.')->middleware(SetAdminLocale::class)->group(function (): void {
    // The language switch, for signed-in and signed-out staff alike (the sign-in page gets it in phase 1).
    Route::post('locale/{locale}', LocaleController::class)->name('locale');

    // The first sign-in from an invitation link (S05, S06). Not guest-only: an Admin testing
    // a link in their own browser is signed out when the new person finishes. Throttled, so a
    // link cannot be used to guess the six digits.
    Route::get('invitation/{token}', AcceptInvitation::class)->middleware('throttle:30,1')->name('invitation');

    Route::middleware('guest:admin')->group(function (): void {
        Route::get('login', Login::class)->name('login');
    });

    Route::middleware(['auth:admin', 'admin.mfa', 'admin.fresh'])->group(function (): void {
        Route::get('/', HomeController::class)->name('home');
        Route::get('dashboard', Dashboard::class)->name('dashboard');
        Route::get('statistics', Statistics::class)->name('statistics');
        Route::get('safety', SafetyCases::class)->name('safety');
        Route::get('safety/sos/{sos}', SosDetail::class)->name('safety.sos');
        Route::get('trips', LiveTrips::class)->name('trips');
        Route::get('reports', Reports::class)->name('reports');
        Route::get('reports/{incident}', ReportDetail::class)->name('reports.show');
        Route::get('appeals', Appeals::class)->name('appeals');
        Route::get('support', Support::class)->name('support');
        Route::get('support/{ticket}', SupportCase::class)->name('support.show');
        Route::get('team', Team::class)->name('team');
        Route::get('escort', Escort::class)->name('escort');
        Route::get('verifications', VerificationQueue::class)->name('verifications');
        Route::get('drivers', DriverApplications::class)->name('drivers');
        Route::get('replacement-cars', ReplacementCars::class)->name('replacement-cars');
        Route::get('profile-photos', ProfilePhotos::class)->name('profile-photos');
        Route::get('members', Members::class)->name('members');
        Route::get('members/{user}', MemberProfile::class)->name('members.show');
        Route::get('vehicles', Vehicles::class)->name('vehicles');
        Route::get('vehicles/{vehicle}', VehicleDetail::class)->name('vehicles.show');
        Route::get('commutes', Commutes::class)->name('commutes');
        Route::get('commutes/{commute}', CommuteDetail::class)->name('commutes.show');
        Route::get('trip-days', TripDays::class)->name('trip-days');
        Route::get('trip-days/{trip}', TripDayDetail::class)->name('trip-days.show');
        Route::get('bookings', Bookings::class)->name('bookings');
        Route::get('bookings/{booking}', BookingDetail::class)->name('bookings.show');
        Route::get('seat-requests', SeatRequests::class)->name('seat-requests');
        Route::get('seat-offers', SeatOffers::class)->name('seat-offers');
        Route::get('change-proposals', ChangeProposals::class)->name('change-proposals');
        Route::get('demands', Demands::class)->name('demands');
        Route::get('payments', Payments::class)->name('payments');
        Route::get('payment-methods', PaymentMethods::class)->name('payment-methods');
        Route::get('settlements', Settlements::class)->name('settlements');
        Route::get('ledger', Ledger::class)->name('ledger');
        Route::get('coupons', Coupons::class)->name('coupons');
        Route::get('audit', AuditLog::class)->name('audit');
        Route::get('otp-logs', OtpLogs::class)->name('otp-logs');
        Route::get('settings', Settings::class)->name('settings');
        Route::get('announcements', Announcements::class)->name('announcements');
        Route::get('content', Content::class)->name('content');
        Route::get('system', System::class)->name('system');
        Route::get('app-versions', AppVersions::class)->name('app-versions');
        Route::get('safe-stops', SafeStops::class)->name('safe-stops');
        Route::get('starter-places', StarterPlaces::class)->name('starter-places');
        Route::get('support-chat', SupportChat::class)->name('support-chat');
        Route::get('campaigns', Campaigns::class)->name('campaigns');

        Route::get('account', Account::class)->name('account');

        // "Stay signed in" on the idle warning (S07): any request through admin.fresh resets the clock.
        Route::get('ping', fn () => response()->noContent())->name('ping');

        // Every dashboard component on one page, for checking themes, languages and widths.
        Route::view('_components', 'admin.components')->name('components');

        // Private files, opened through the session — never a link that works elsewhere.
        Route::get('files/documents/{document}', [StaffFileController::class, 'document'])->name('files.document');
        Route::get('files/evidence/{evidence}', [StaffFileController::class, 'evidence'])->name('files.evidence');
        Route::get('files/appeal-evidence/{evidence}', [StaffFileController::class, 'appealEvidence'])->name('files.appeal-evidence');
        Route::get('files/vehicle-documents/{vehicleDocument}', [StaffFileController::class, 'vehicleDocument'])->name('files.vehicle-document');
        Route::get('files/photos/{user}', [StaffFileController::class, 'photo'])->name('files.photo');
        Route::get('files/uploaded-photos/{user}', [StaffFileController::class, 'uploadedPhoto'])->name('files.uploaded-photo');
        Route::get('files/support-images/{message}', [StaffFileController::class, 'supportImage'])->name('files.support-image');

        /*
         * POST, and therefore CSRF-protected. A GET sign-out can be triggered by any
         * page that can make the browser load a URL, which is a nuisance here and a
         * real problem on the actions next door.
         *
         */
        Route::post('logout', LogoutController::class)->name('logout');
    });
});

/*
 * The OpenAPI document for the mobile team, served from a file the container builds at start —
 * see ApiDocsController for why it is not built per request. Same access rule as before.
 */
Route::middleware(config('scramble.middleware'))->group(function () {
    Route::get('docs/api', [ApiDocsController::class, 'ui'])->name('docs.api');
    Route::get('docs/api.json', [ApiDocsController::class, 'spec'])->name('docs.api.json');
});
