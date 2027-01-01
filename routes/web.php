<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AdAccountController;
use App\Http\Controllers\Admin\AdminAlertController;
use App\Http\Controllers\Admin\AdminHealthController;
use App\Http\Controllers\Admin\AdminLogController;
use App\Http\Controllers\Admin\AdminLoginController;
use App\Http\Controllers\Admin\AdminOverviewController;
use App\Http\Controllers\Admin\AdminPaymentController;
use App\Http\Controllers\Admin\AdminSecurityController;
use App\Http\Controllers\Admin\AdminShopController;
use App\Http\Controllers\Admin\AdminSupportController;
use App\Http\Controllers\AiSettingsController;
use App\Http\Controllers\AppAssistantController;
use App\Http\Controllers\AppPagesController;
use App\Http\Controllers\AssistantQuestionController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\InviteAcceptanceController;
use App\Http\Controllers\Auth\LoginCodeController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\CatalogTranslationController;
use App\Http\Controllers\ChannelConnectionController;
use App\Http\Controllers\ChatImportController;
use App\Http\Controllers\ChatInboxController;
use App\Http\Controllers\ChatPhotoController;
use App\Http\Controllers\Clinic\AppointmentController;
use App\Http\Controllers\Clinic\BookingChatController;
use App\Http\Controllers\Clinic\BookingSettingsController;
use App\Http\Controllers\Clinic\CalendarController;
use App\Http\Controllers\Clinic\ClinicWebsiteController;
use App\Http\Controllers\Clinic\ClosedDayController;
use App\Http\Controllers\Clinic\DoctorController;
use App\Http\Controllers\Clinic\FirstMessageController;
use App\Http\Controllers\Clinic\MyScheduleController;
use App\Http\Controllers\Clinic\PatientController;
use App\Http\Controllers\Clinic\ReassignmentController;
use App\Http\Controllers\Clinic\SlotHoldController;
use App\Http\Controllers\Clinic\TimeOffController;
use App\Http\Controllers\CommentReplyController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\GreetingController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\InsightsController;
use App\Http\Controllers\KnowledgeEntryController;
use App\Http\Controllers\LeadListController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\ManageBookingController;
use App\Http\Controllers\MarketingAdvisorController;
use App\Http\Controllers\MoneyController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OnwaySettingsController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderOnwayController;
use App\Http\Controllers\OrderStatusController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\PostController;
use App\Http\Controllers\PostEngagementController;
use App\Http\Controllers\PostMediaController;
use App\Http\Controllers\PostProductScanController;
use App\Http\Controllers\PreferencesController;
use App\Http\Controllers\ProductCategoryController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductImportController;
use App\Http\Controllers\ProfileImportController;
use App\Http\Controllers\PromotionController;
use App\Http\Controllers\PublicBookingController;
use App\Http\Controllers\SavedReplyController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\SetupGuideController;
use App\Http\Controllers\ShopAutofillController;
use App\Http\Controllers\ShopifyStoreController;
use App\Http\Controllers\ShopSettingsController;
use App\Http\Controllers\StockRequestController;
use App\Http\Controllers\StockRequestListController;
use App\Http\Controllers\SupportRequestController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\TestBotController;
use App\Http\Controllers\UnansweredTopicController;
use App\Http\Controllers\WebsiteController;
use App\Http\Middleware\EnsureDeliveryServicesEnabled;
use App\Http\Middleware\PrivatePublicPage;
use App\Http\Middleware\UseConsoleLocale;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Guests
|--------------------------------------------------------------------------
*/
Route::middleware('guest')->group(function (): void {
    Route::get('/register', [RegisterController::class, 'create'])->name('register');
    Route::post('/register', [RegisterController::class, 'store'])->middleware('throttle:register');

    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store']);

    Route::get('/login/code', [LoginCodeController::class, 'create'])->name('login.code');
    Route::post('/login/code', [LoginCodeController::class, 'store'])->middleware('throttle:20,1');
    Route::post('/login/code/resend', [LoginCodeController::class, 'resend'])->middleware('throttle:6,1')->name('login.code.resend');

    Route::get('/forgot-password', [PasswordResetController::class, 'create'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'store'])->middleware('throttle:10,1')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/reset-password/{token}', [PasswordResetController::class, 'update'])->middleware('throttle:10,1')->name('password.update');
});

/* Invites work for guests (create an account) and signed-in users (join with one tap). */
Route::get('/invite/{token}', [InviteAcceptanceController::class, 'show'])->middleware('throttle:60,1')->name('invites.show');
Route::post('/invite/{token}', [InviteAcceptanceController::class, 'store'])->middleware('throttle:10,1')->name('invites.accept');
Route::post('/invite/{token}/switch', [InviteAcceptanceController::class, 'switchAccount'])->middleware('throttle:10,1')->name('invites.switch');

Route::patch('/preferences', [PreferencesController::class, 'update'])->middleware('throttle:30,1')->name('preferences.update');

/* Legal pages: public for everyone, signed in or not (Meta and the law require them to be reachable). */
Route::get('/privacy', [LegalController::class, 'privacy'])->name('legal.privacy');
Route::get('/terms', [LegalController::class, 'terms'])->name('legal.terms');
Route::get('/dpa', [LegalController::class, 'dpa'])->name('legal.dpa');
Route::get('/ai-chat/{shop}/{key}', [LegalController::class, 'aiChat'])->whereNumber('shop')->where('key', '[a-f0-9]{10}')->middleware('throttle:60,1')->name('legal.ai-chat');
Route::get('/data-deletion', [LegalController::class, 'dataDeletion'])->middleware('throttle:30,1')->name('legal.data-deletion');

/* The short link in a text message: see one booking and cancel it. Unguessable token, rate limited, never cached. */
Route::prefix('c/{token}')->where(['token' => '[a-f0-9]{10}[a-z0-9]{1,10}'])->middleware(['throttle:30,1,sms-manage', PrivatePublicPage::class])->controller(ManageBookingController::class)->name('sms.manage')->group(function (): void {
    Route::get('/', 'show');
    Route::post('/cancel', 'cancel')->middleware('throttle:10,1,sms-manage-cancel')->name('.cancel');
    Route::post('/verify', 'verify')->middleware('throttle:15,1,sms-manage-verify')->name('.verify');
    Route::post('/resend', 'resend')->middleware('throttle:6,1,sms-manage-resend')->name('.resend');
});

/* A clinic's public booking page: no sign-in; the clinic is found by its address. */
Route::prefix('book/{slug}')->where(['slug' => '[a-z0-9-]+', 'token' => '[A-Za-z0-9]{40}', 'doctor' => '[0-9]+'])->name('book.')->controller(PublicBookingController::class)->group(function (): void {
    Route::get('/', 'show')->middleware('throttle:120,1,book-page')->name('show');
    Route::get('/availability', 'availability')->middleware('throttle:60,1,book-times')->name('availability');
    Route::get('/next-free', 'nextFree')->middleware('throttle:60,1,book-next')->name('next-free');
    Route::post('/appointments', 'store')->middleware('throttle:10,60,book-store')->name('store');
    Route::get('/doctors/{doctor}/photo', 'photo')->middleware('throttle:120,1,book-photo')->name('photo');

    Route::prefix('visit/{token}')->middleware(['throttle:60,1,book-visit', PrivatePublicPage::class])->name('visit')->group(function (): void {
        Route::get('/', 'visit');
        Route::get('/availability', 'visitAvailability')->middleware('throttle:60,1,book-visit-times')->name('.availability');
        Route::post('/cancel', 'cancel')->middleware('throttle:20,1,book-visit-change')->name('.cancel');
        Route::post('/reschedule', 'reschedule')->middleware('throttle:20,1,book-visit-change')->name('.reschedule');
        Route::post('/verify', 'verify')->middleware('throttle:15,1,book-visit-verify')->name('.verify');
        Route::post('/resend', 'resend')->middleware('throttle:6,1,book-visit-resend')->name('.resend');
        Route::get('/calendar.ics', 'ics')->name('.ics');
    });
});

/*
|--------------------------------------------------------------------------
| Admin console
|--------------------------------------------------------------------------
| BusinessOS operators only. Its own sign-in and session (the "admin" guard: password + emailed code every time),
| independent of being signed in to a shop.
*/
Route::prefix('admin')->name('admin.')->middleware(UseConsoleLocale::class)->group(function (): void {
    Route::get('/login', [AdminLoginController::class, 'create'])->name('login');
    Route::post('/login', [AdminLoginController::class, 'store'])->middleware('throttle:admin-login');
    Route::get('/login/code', [AdminLoginController::class, 'code'])->name('login.code');
    Route::post('/login/code', [AdminLoginController::class, 'verify'])->middleware('throttle:admin-code');
    Route::post('/login/code/resend', [AdminLoginController::class, 'resend'])->middleware(['throttle:6,1', 'throttle:admin-code'])->name('login.code.resend');

    Route::middleware('admin')->group(function (): void {
        Route::post('/logout', [AdminLoginController::class, 'destroy'])->name('logout');
        Route::get('/', AdminOverviewController::class)->name('overview');
        Route::get('/shops', [AdminShopController::class, 'index'])->name('shops.index');
        Route::get('/shops/{shop}', [AdminShopController::class, 'show'])->name('shops.show');
        Route::post('/shops/{shop}/extend', [AdminShopController::class, 'extend'])->name('shops.extend');
        Route::post('/shops/{shop}/credits', [AdminShopController::class, 'credits'])->name('shops.credits');
        Route::get('/payments', [AdminPaymentController::class, 'index'])->name('payments.index');
        Route::get('/health', [AdminHealthController::class, 'index'])->name('health');
        Route::get('/health/errors/{error}', [AdminHealthController::class, 'showError'])->name('health.errors.show');
        Route::patch('/health/errors/{error}', [AdminHealthController::class, 'resolve'])->name('health.errors.resolve');
        Route::get('/logs', [AdminLogController::class, 'index'])->name('logs');
        Route::get('/alerts', [AdminAlertController::class, 'index'])->name('alerts');
        Route::patch('/alerts/{alert}', [AdminAlertController::class, 'resolve'])->name('alerts.resolve');
        Route::post('/alerts/test', [AdminAlertController::class, 'test'])->middleware('throttle:5,1')->name('alerts.test');
        Route::get('/security', [AdminSecurityController::class, 'index'])->name('security');
        Route::get('/requests', [AdminSupportController::class, 'index'])->name('requests');
        Route::get('/requests/{support}', [AdminSupportController::class, 'show'])->whereNumber('support')->name('requests.show');
        Route::put('/requests/{support}', [AdminSupportController::class, 'update'])->whereNumber('support')->name('requests.update');
        Route::post('/requests/{support}/decide', [AdminSupportController::class, 'decide'])->whereNumber('support')->name('requests.decide');
    });
});

/*
 * A post's photo for Instagram and Facebook to download when publishing (and for thumbnails): signed, short-lived,
 * no sign-in (Meta's servers fetch it).
 */
Route::get('/post-media/{post}/{index}', [PostMediaController::class, 'show'])->whereNumber(['post', 'index'])->middleware('signed:relative')->name('posts.media');

/*
 * A product's photo the AI assistant sends to a buyer: signed, valid for an hour, no sign-in (Meta's servers fetch it).
 */
Route::get('/chat-photos/{product}', [ChatPhotoController::class, 'show'])->whereNumber('product')->middleware('signed:relative')->name('chat.photo');

/*
|--------------------------------------------------------------------------
| Signed in
|--------------------------------------------------------------------------
*/
Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
    Route::post('/logout/all', [LoginController::class, 'destroyAll'])->middleware('throttle:5,1')->name('logout.all');
    Route::delete('/account', [AccountController::class, 'destroy'])->middleware('throttle:5,1')->name('account.destroy');

    Route::get('/verify-email', [EmailVerificationController::class, 'show'])->name('verification.notice');
    Route::post('/verify-email', [EmailVerificationController::class, 'store'])->middleware('throttle:20,1')->name('verification.verify');
    Route::post('/verify-email/resend', [EmailVerificationController::class, 'resend'])->middleware('throttle:6,1')->name('verification.resend');

    Route::middleware('verified.email')->group(function (): void {
        Route::get('/no-shop', [AppPagesController::class, 'noShop'])->name('no-shop');

        Route::middleware('shop')->group(function (): void {
            Route::get('/', HomeController::class)->name('home');
            // An online shop only: a clinic has no orders, catalog, website or marketing screens (404 there).
            Route::middleware('business:shop')->group(function (): void {
                Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
                Route::get('/orders/new', [OrderController::class, 'create'])->name('orders.create');
                Route::get('/orders/export', [ExportController::class, 'orders'])->middleware('throttle:10,1')->name('orders.export');
                Route::post('/orders', [OrderController::class, 'store'])->middleware('throttle:60,1')->name('orders.store');
                Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
                Route::get('/orders/{order}/edit', [OrderController::class, 'edit'])->name('orders.edit');
                Route::put('/orders/{order}', [OrderController::class, 'update'])->name('orders.update');
                Route::delete('/orders/{order}', [OrderController::class, 'destroy'])->name('orders.destroy');
                Route::patch('/orders/{order}/status', [OrderStatusController::class, 'update'])->name('orders.status');
                Route::patch('/orders/{order}/payment', [OrderStatusController::class, 'payment'])->name('orders.payment');
                Route::patch('/orders/{order}/tracking', [OrderStatusController::class, 'tracking'])->name('orders.tracking');
                // Delivery services are switched off with config/features.php; these answer 404 until they are on.
                Route::middleware(EnsureDeliveryServicesEnabled::class)->group(function (): void {
                    Route::post('/orders/{order}/onway', [OrderOnwayController::class, 'send'])->middleware('throttle:20,1')->name('orders.onway.send');
                    Route::delete('/orders/{order}/onway', [OrderOnwayController::class, 'cancel'])->middleware('throttle:20,1')->name('orders.onway.cancel');
                });
            });

            Route::get('/inbox', [ChatInboxController::class, 'index'])->name('inbox.index');
            Route::post('/inbox', [ChatInboxController::class, 'store'])->middleware('throttle:30,1')->name('inbox.store');
            // Import a chat from a connected Instagram / Facebook account (listed live from Meta, then read like any chat).
            Route::get('/inbox/import', [ChatImportController::class, 'index'])->middleware('throttle:20,1')->name('inbox.import.index');
            Route::post('/inbox/import', [ChatImportController::class, 'store'])->middleware('throttle:20,1')->name('inbox.import.store');
            Route::get('/inbox/{conversation}', [ChatInboxController::class, 'show'])->name('inbox.show');
            Route::patch('/inbox/{conversation}', [ChatInboxController::class, 'update'])->name('inbox.update');
            Route::post('/inbox/{conversation}/customer', [ChatInboxController::class, 'saveCustomer'])->name('inbox.customer');
            Route::post('/inbox/{conversation}/lead', [ChatInboxController::class, 'lead'])->name('inbox.lead');
            Route::post('/inbox/{conversation}/reply', [ChatInboxController::class, 'reply'])->middleware('throttle:30,1')->name('inbox.reply');
            Route::post('/inbox/{conversation}/suggest', [ChatInboxController::class, 'suggest'])->middleware(['throttle:20,1', 'throttle:ai-hourly'])->name('inbox.suggest');
            Route::get('/inbox/{conversation}/media/{media}', [ChatInboxController::class, 'media'])->middleware('signed')->name('inbox.media');
            Route::post('/inbox/{conversation}/take-over', [ChatInboxController::class, 'takeOver'])->name('inbox.take-over');
            Route::post('/inbox/{conversation}/release', [ChatInboxController::class, 'release'])->name('inbox.release');
            Route::post('/inbox/{conversation}/resume-ai', [ChatInboxController::class, 'resumeAi'])->name('inbox.resume-ai');
            Route::post('/inbox/{conversation}/looks-fine', [ChatInboxController::class, 'looksFine'])->name('inbox.looks-fine');
            Route::post('/inbox/{conversation}/block', [ChatInboxController::class, 'block'])->name('inbox.block');
            Route::delete('/inbox/{conversation}/block', [ChatInboxController::class, 'unblock'])->name('inbox.unblock');
            Route::delete('/inbox/{conversation}', [ChatInboxController::class, 'destroy'])->name('inbox.destroy');
            Route::post('/saved-replies', [SavedReplyController::class, 'store'])->name('saved-replies.store');
            Route::put('/saved-replies/{savedReply}', [SavedReplyController::class, 'update'])->name('saved-replies.update');
            Route::delete('/saved-replies/{savedReply}', [SavedReplyController::class, 'destroy'])->name('saved-replies.destroy');

            // A clinic or an appointments business only: its calendar, doctors, services and what its AI assistant should know.
            // A clinic's patients and the record of what each answered about the AI assistant. The owner deletes them.
            Route::middleware('business:clinic')->controller(PatientController::class)->prefix('patients')->name('patients.')->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::get('/{person}', 'show')->where('person', '[crp]\d{1,18}')->name('show');
                Route::patch('/{person}/notes', 'notes')->where('person', '[crp]\d{1,18}')->name('notes');
                Route::delete('/{person}/records', 'destroyRecords')->where('person', '[crp]\d{1,18}')->name('records.destroy');
                Route::delete('/{person}', 'destroy')->where('person', '[crp]\d{1,18}')->name('destroy');
            });
            Route::middleware('business:clinic,appointments')->group(function (): void {
                Route::get('/calendar', [CalendarController::class, 'index'])->name('calendar.index');
                // One specialist's finances, and the signed-in specialist's own.
                Route::get('/money/doctors/{doctor}', [MoneyController::class, 'doctor'])->whereNumber('doctor')->name('money.doctor');
                Route::get('/my-money', [MoneyController::class, 'mine'])->name('money.mine');
                Route::get('/booking-chats', [BookingChatController::class, 'index'])->name('booking-chats.index');
                Route::get('/services', [ServiceController::class, 'index'])->name('services.index');
                Route::post('/services', [ServiceController::class, 'store'])->name('services.store');
                Route::put('/services/{service}', [ServiceController::class, 'update'])->whereNumber('service')->name('services.update');
                Route::patch('/services/{service}/active', [ServiceController::class, 'toggle'])->whereNumber('service')->name('services.toggle');
                Route::delete('/services/{service}', [ServiceController::class, 'destroy'])->whereNumber('service')->name('services.destroy');
                Route::get('/services/{service}/calendar', [CalendarController::class, 'service'])->whereNumber('service')->name('services.calendar');

                Route::post('/appointments/holds', [SlotHoldController::class, 'store'])->middleware('throttle:90,1')->name('appointments.holds.store');
                Route::post('/appointments/holds/reserve', [SlotHoldController::class, 'reserve'])->middleware('throttle:30,1')->name('appointments.holds.reserve');
                Route::post('/appointments/holds/release', [SlotHoldController::class, 'destroy'])->middleware('throttle:90,1')->name('appointments.holds.destroy');

                Route::controller(AppointmentController::class)->prefix('appointments')->name('appointments.')->group(function (): void {
                    Route::get('/slots', 'slots')->middleware('throttle:120,1')->name('slots');
                    Route::get('/patients', 'patients')->middleware('throttle:120,1')->name('patients');
                    Route::post('/', 'store')->middleware('throttle:60,1')->name('store');
                    Route::get('/{appointment}', 'show')->whereNumber('appointment')->name('show');
                    Route::put('/{appointment}', 'update')->whereNumber('appointment')->name('update');
                    Route::patch('/{appointment}/status', 'status')->whereNumber('appointment')->name('status');
                    Route::patch('/{appointment}/note', 'note')->whereNumber('appointment')->name('note');
                    Route::patch('/{appointment}/price', 'price')->whereNumber('appointment')->name('price');
                    Route::post('/{appointment}/cancel', 'cancel')->whereNumber('appointment')->name('cancel');
                    Route::post('/{appointment}/message', 'message')->whereNumber('appointment')->middleware('throttle:30,1')->name('message');
                });
                Route::get('/appointments/reassignment', [ReassignmentController::class, 'preview'])->middleware('throttle:30,1')->name('appointments.reassignment.preview');
                Route::get('/appointments/reassignment/availability', [ReassignmentController::class, 'availability'])->middleware('throttle:120,1')->name('appointments.reassignment.availability');
                Route::post('/appointments/reassignment', [ReassignmentController::class, 'apply'])->middleware('throttle:30,1')->name('appointments.reassignment.apply');

                Route::get('/closed-days', [ClosedDayController::class, 'index'])->middleware('throttle:60,1')->name('closed-days.index');
                Route::post('/closed-days', [ClosedDayController::class, 'store'])->middleware('throttle:30,1')->name('closed-days.store');
                Route::post('/time-off', [TimeOffController::class, 'store'])->middleware('throttle:30,1')->name('time-off.store');
                Route::delete('/time-off/{timeOff}', [TimeOffController::class, 'destroy'])->whereNumber('timeOff')->name('time-off.destroy');

                Route::controller(DoctorController::class)->prefix('doctors')->name('doctors.')->group(function (): void {
                    Route::get('/', 'index')->name('index');
                    Route::post('/invite', 'inviteSpecialist')->middleware('throttle:20,1')->name('invite');
                    Route::post('/me', 'me')->name('me');
                    Route::put('/{doctor}', 'update')->whereNumber('doctor')->name('update');
                    Route::patch('/{doctor}/active', 'active')->whereNumber('doctor')->name('active');
                    Route::delete('/{doctor}', 'destroy')->whereNumber('doctor')->name('destroy');
                    Route::put('/{doctor}/schedule', [MyScheduleController::class, 'update'])->whereNumber('doctor')->name('schedule');
                    Route::post('/{doctor}/profile', 'profile')->whereNumber('doctor')->middleware('throttle:20,1')->name('profile');
                    Route::get('/{doctor}/photo', 'photo')->whereNumber('doctor')->name('photo');
                    Route::put('/{doctor}/services', [MyScheduleController::class, 'services'])->whereNumber('doctor')->name('services');
                    Route::patch('/{doctor}/bookings', [MyScheduleController::class, 'bookings'])->whereNumber('doctor')->name('bookings');
                    Route::post('/{doctor}/exceptions', [MyScheduleController::class, 'storeException'])->whereNumber('doctor')->name('exceptions.store');
                    Route::put('/{doctor}/hours', 'hours')->whereNumber('doctor')->name('hours');
                    Route::post('/{doctor}/dates', 'storeDateHours')->whereNumber('doctor')->name('dates.store');
                    Route::post('/{doctor}/login', 'invite')->whereNumber('doctor')->middleware('throttle:20,1')->name('login.invite');
                    Route::delete('/{doctor}/login', 'unlink')->whereNumber('doctor')->name('login.unlink');
                });

                Route::get('/my-schedule', [MyScheduleController::class, 'edit'])->name('my-schedule');

                Route::get('/booking/settings', [BookingSettingsController::class, 'edit'])->name('booking.settings');
                Route::put('/booking/settings', [BookingSettingsController::class, 'update'])->name('booking.settings.update');
                Route::post('/booking/publish', [BookingSettingsController::class, 'publish'])->name('booking.publish');
                Route::get('/booking/slug', [BookingSettingsController::class, 'slug'])->middleware('throttle:60,1')->name('booking.slug');

                Route::get('/clinic-website', [ClinicWebsiteController::class, 'index'])->name('clinic-website.index');
                Route::put('/clinic-website', [ClinicWebsiteController::class, 'update'])->name('clinic-website.update');
                Route::post('/clinic-website/publish', [ClinicWebsiteController::class, 'publish'])->middleware('throttle:10,1')->name('clinic-website.publish');
                Route::put('/clinic-website/template', [ClinicWebsiteController::class, 'saveTemplate'])->name('clinic-website.template');
                Route::get('/clinic-website/studio', [ClinicWebsiteController::class, 'studio'])->name('clinic-website.studio');
                Route::put('/clinic-website/studio', [ClinicWebsiteController::class, 'saveStudio'])->name('clinic-website.studio.save');
                Route::post('/clinic-website/draft', [ClinicWebsiteController::class, 'saveDraft'])->name('clinic-website.draft.save');
                Route::delete('/clinic-website/draft', [ClinicWebsiteController::class, 'discardDraft'])->name('clinic-website.draft.discard');
                Route::get('/clinic-website/preview/{template?}', [ClinicWebsiteController::class, 'preview'])->name('clinic-website.preview');
                Route::post('/clinic-website/offline', [ClinicWebsiteController::class, 'takeOffline'])->name('clinic-website.offline');
                Route::get('/clinic-website/address/check', [ClinicWebsiteController::class, 'checkAddress'])->middleware('throttle:120,1')->name('clinic-website.address.check');
            });

            // Clinics, appointments businesses and AI responders: what their AI assistant should know.
            Route::middleware('business:clinic,appointments,responder')->group(function (): void {
                Route::get('/knowledge', [KnowledgeEntryController::class, 'index'])->name('knowledge.index');
                Route::post('/knowledge', [KnowledgeEntryController::class, 'store'])->name('knowledge.store');
                Route::put('/knowledge/{entry}', [KnowledgeEntryController::class, 'update'])->whereNumber('entry')->name('knowledge.update');
                Route::patch('/knowledge/{entry}/active', [KnowledgeEntryController::class, 'toggle'])->whereNumber('entry')->name('knowledge.toggle');
                Route::delete('/knowledge/{entry}', [KnowledgeEntryController::class, 'destroy'])->whereNumber('entry')->name('knowledge.destroy');
                Route::get('/knowledge/questions', [UnansweredTopicController::class, 'index'])->name('knowledge.questions.index');
                Route::post('/knowledge/questions/{topic}', [UnansweredTopicController::class, 'answer'])->whereNumber('topic')->name('knowledge.questions.answer');
                Route::delete('/knowledge/questions/{topic}', [UnansweredTopicController::class, 'destroy'])->whereNumber('topic')->name('knowledge.questions.destroy');

                // The AI's draft of the business's details, read from its Instagram, Facebook and website, for the owner to review.
                Route::get('/setup/profile', [ProfileImportController::class, 'show'])->name('profile-import.show');
                Route::get('/setup/profile/status', [ProfileImportController::class, 'status'])->middleware('throttle:60,1')->name('profile-import.status');
                Route::post('/setup/profile/start', [ProfileImportController::class, 'start'])->middleware(['throttle:5,1', 'throttle:ai-hourly'])->name('profile-import.start');
                Route::put('/setup/profile/website', [ProfileImportController::class, 'website'])->middleware('throttle:10,1')->name('profile-import.website');
                Route::post('/setup/profile', [ProfileImportController::class, 'apply'])->middleware('throttle:10,1')->name('profile-import.apply');
                Route::delete('/setup/profile', [ProfileImportController::class, 'dismiss'])->name('profile-import.dismiss');
            });

            // Posts to Instagram and Facebook with their insights: shops and AI responders (the product links stay with shops).
            Route::middleware('business:shop,responder')->group(function (): void {
                Route::get('/posts', [PostController::class, 'index'])->name('posts.index');
                Route::get('/posts/new', [PostController::class, 'create'])->name('posts.create');
                Route::get('/posts/feed', [PostController::class, 'feed'])->middleware('throttle:60,1')->name('posts.feed');
                Route::get('/posts/feed/stats', [PostController::class, 'stats'])->middleware('throttle:60,1')->name('posts.stats');
                Route::middleware('throttle:60,1')->group(function (): void {
                    Route::get('/posts/feed/post', [PostEngagementController::class, 'show'])->name('posts.open');
                    Route::patch('/posts/feed/post', [PostEngagementController::class, 'update'])->name('posts.change');
                    Route::delete('/posts/feed/post', [PostEngagementController::class, 'destroy'])->name('posts.remove');
                    Route::post('/posts/feed/comments', [PostEngagementController::class, 'storeComment'])->name('posts.comments.store');
                    Route::post('/posts/feed/comments/message', [PostEngagementController::class, 'messageCommenter'])->middleware('throttle:30,1')->name('posts.comments.message');
                    Route::patch('/posts/feed/comments', [PostEngagementController::class, 'updateComment'])->name('posts.comments.update');
                    Route::delete('/posts/feed/comments', [PostEngagementController::class, 'destroyComment'])->name('posts.comments.destroy');
                });
                Route::post('/posts', [PostController::class, 'store'])->middleware('throttle:20,1')->name('posts.store');
                Route::post('/posts/translate', [PostController::class, 'translate'])->middleware(['throttle:20,1', 'throttle:ai-hourly'])->name('posts.translate');
                Route::post('/posts/{post}/retry', [PostController::class, 'retry'])->middleware('throttle:20,1')->name('posts.retry');
                Route::delete('/posts/{post}', [PostController::class, 'destroy'])->name('posts.destroy');
            });

            // The people who wrote in: a shop's buyers and an AI responder's leads and clients. Numeric ids only, so the
            // shop's own pages under /customers (analytics, waiting for restock) are not read as a person.
            Route::middleware('business:shop,responder')->group(function (): void {
                Route::patch('/customers/{customer}/stage', [CustomerController::class, 'updateStage'])->whereNumber('customer')->name('customers.stage');
                Route::patch('/customers/{customer}/lead', [CustomerController::class, 'updateLead'])->whereNumber('customer')->name('customers.lead');
                Route::post('/customers/{customer}/blacklist', [CustomerController::class, 'blacklist'])->whereNumber('customer')->name('customers.blacklist');
                Route::delete('/customers/{customer}/blacklist', [CustomerController::class, 'removeFromBlacklist'])->whereNumber('customer')->name('customers.blacklist.destroy');
                Route::resource('customers', CustomerController::class)->where(['customer' => '[0-9]+']);
            });

            Route::middleware('business:shop')->group(function (): void {
                Route::get('/products/import', [ProductImportController::class, 'create'])->name('products.import.create');
                Route::post('/products/import', [ProductImportController::class, 'store'])->middleware('throttle:10,1')->name('products.import.store');
                Route::get('/products/import/{import}', [ProductImportController::class, 'show'])->name('products.import.show');
                Route::put('/products/import/{import}', [ProductImportController::class, 'update'])->middleware('throttle:10,1')->name('products.import.update');
                Route::delete('/products/import/{import}', [ProductImportController::class, 'destroy'])->name('products.import.destroy');
                Route::get('/products/from-posts', [PostProductScanController::class, 'create'])->name('products.from-posts.create');
                Route::post('/products/from-posts', [PostProductScanController::class, 'store'])->middleware(['throttle:5,1', 'throttle:ai-hourly'])->name('products.from-posts.store');
                Route::get('/products/from-posts/{scan}', [PostProductScanController::class, 'show'])->name('products.from-posts.show');
                Route::get('/products/from-posts/{scan}/photo/{key}/{index}', [PostProductScanController::class, 'photo'])->middleware('signed:relative')->name('products.from-posts.photo');
                Route::post('/products/from-posts/{scan}/add', [PostProductScanController::class, 'add'])->middleware('throttle:10,1')->name('products.from-posts.add');
                Route::get('/products/{product}/image', [ProductController::class, 'image'])->middleware('signed')->name('products.image');
                Route::get('/products/{product}/photos/{photo}', [ProductController::class, 'photo'])->middleware('signed')->name('products.photo');
                Route::post('/products/shopify-sync', [ShopifyStoreController::class, 'syncNow'])->middleware('throttle:6,1')->name('products.shopify-sync');
                Route::post('/products/translate', [CatalogTranslationController::class, 'translate'])->middleware(['throttle:30,1', 'throttle:ai-hourly'])->name('products.translate');
                Route::post('/products/translate-missing', [CatalogTranslationController::class, 'fillMissing'])->middleware(['throttle:5,1', 'throttle:ai-hourly'])->name('products.translate-missing');
                Route::get('/products/categories', [ProductCategoryController::class, 'index'])->name('products.categories.index');
                Route::post('/products/categories', [ProductCategoryController::class, 'store'])->name('products.categories.store');
                Route::get('/products/category-photos/{photo}', [ProductCategoryController::class, 'photo'])->whereUuid('photo')->name('products.categories.photo');
                Route::put('/products/categories', [ProductCategoryController::class, 'update'])->name('products.categories.update');
                Route::delete('/products/categories', [ProductCategoryController::class, 'destroy'])->name('products.categories.destroy');
                Route::put('/products/categories/order', [ProductCategoryController::class, 'order'])->name('products.categories.order');
                Route::put('/products/categories/assign', [ProductCategoryController::class, 'assign'])->name('products.categories.assign');
                Route::post('/products/categories/sort', [ProductCategoryController::class, 'sort'])->middleware('throttle:10,1')->name('products.categories.sort');
                Route::put('/posts/feed/product', [PostController::class, 'product'])->middleware('throttle:60,1')->name('posts.product');
                Route::post('/posts/caption', [PostController::class, 'caption'])->middleware(['throttle:20,1', 'throttle:ai-hourly'])->name('posts.caption');
                Route::post('/stock-requests/{stockRequest}/tell', [StockRequestController::class, 'tell'])->middleware('throttle:30,1')->name('stock-requests.tell');
                Route::delete('/stock-requests/{stockRequest}', [StockRequestController::class, 'destroy'])->name('stock-requests.destroy');
                Route::get('/products/analytics', [InsightsController::class, 'products'])->name('products.analytics');
                Route::resource('products', ProductController::class)->except('show');

                Route::get('/website', [WebsiteController::class, 'index'])->name('website.index');
                Route::put('/website', [WebsiteController::class, 'update'])->middleware('website.unlocked')->name('website.update');
                Route::get('/website/studio', [WebsiteController::class, 'studio'])->middleware('website.unlocked')->name('website.studio');
                Route::post('/website/draft', [WebsiteController::class, 'saveDraft'])->middleware(['throttle:120,1', 'website.unlocked'])->name('website.draft.save');
                Route::post('/website/hero-photos', [WebsiteController::class, 'uploadHeroPhoto'])->middleware(['throttle:30,1', 'website.unlocked'])->name('website.hero.store');
                Route::get('/website/hero-photos/{photo}', [WebsiteController::class, 'heroImage'])->whereUuid('photo')->name('website.hero.image');
                Route::post('/website/logo', [WebsiteController::class, 'uploadLogo'])->middleware(['throttle:30,1', 'website.unlocked'])->name('website.logo.store');
                Route::get('/website/logo/{logo}', [WebsiteController::class, 'logoImage'])->whereUuid('logo')->name('website.logo.image');
                Route::delete('/website/draft', [WebsiteController::class, 'discardDraft'])->middleware('website.unlocked')->name('website.draft.discard');
                Route::post('/website/publish', [WebsiteController::class, 'publish'])->middleware(['throttle:10,1', 'website.unlocked'])->name('website.publish');
                Route::post('/website/offline', [WebsiteController::class, 'takeOffline'])->name('website.offline');
                Route::get('/website/address', [WebsiteController::class, 'address'])->middleware('website.unlocked')->name('website.address');
                Route::put('/website/address', [WebsiteController::class, 'saveAddress'])->middleware(['throttle:20,1', 'website.unlocked'])->name('website.address.update');
                Route::get('/website/address/check', [WebsiteController::class, 'checkAddress'])->middleware(['throttle:120,1', 'website.unlocked'])->name('website.address.check');
                Route::get('/website/preview/{path?}', [WebsiteController::class, 'preview'])->where('path', '.*')->name('website.preview');

                Route::get('/sales', [PromotionController::class, 'index'])->name('sales.index');
                Route::get('/sales/new', [PromotionController::class, 'create'])->name('sales.create');
                Route::post('/sales/draft', [PromotionController::class, 'draft'])->middleware(['throttle:20,1', 'throttle:ai-hourly'])->name('sales.draft');
                Route::post('/sales', [PromotionController::class, 'store'])->name('sales.store');
                Route::get('/sales/{promotion}/edit', [PromotionController::class, 'edit'])->name('sales.edit');
                Route::put('/sales/{promotion}', [PromotionController::class, 'update'])->name('sales.update');
                Route::patch('/sales/{promotion}/active', [PromotionController::class, 'toggle'])->name('sales.toggle');
                Route::delete('/sales/{promotion}', [PromotionController::class, 'destroy'])->name('sales.destroy');

                Route::get('/customers/lookup', [CustomerController::class, 'lookup'])->middleware('throttle:120,1')->name('customers.lookup');
                Route::get('/customers/analytics', [InsightsController::class, 'customers'])->name('customers.analytics');
                Route::get('/customers/leads', LeadListController::class)->name('customers.leads');
                Route::get('/customers/waiting', StockRequestListController::class)->name('customers.waiting');

                // Marketing: posts, promotions, ads with the AI's advice, and the website, under one section.
                Route::get('/marketing', fn (CurrentShop $currentShop) => redirect()->route($currentShop->marketingRoute()))->name('marketing');
                Route::get('/marketing/ads', [InsightsController::class, 'ads'])->name('marketing.ads');
                Route::post('/marketing/ads/connect', [AdAccountController::class, 'connect'])->name('marketing.ads.connect');
                Route::get('/marketing/ads/callback', [AdAccountController::class, 'callback'])->name('marketing.ads.callback');
                Route::post('/marketing/ads/choose', [AdAccountController::class, 'choose'])->name('marketing.ads.choose');
                Route::post('/marketing/ads/demo', [AdAccountController::class, 'demo'])->middleware('throttle:10,1')->name('marketing.ads.demo');
                Route::post('/marketing/ads/sync', [AdAccountController::class, 'sync'])->middleware('throttle:10,1')->name('marketing.ads.sync');
                Route::delete('/marketing/ads', [AdAccountController::class, 'destroy'])->name('marketing.ads.destroy');
                Route::post('/marketing/advice', [AdAccountController::class, 'advice'])->middleware(['throttle:10,1', 'throttle:ai-hourly'])->name('marketing.advice');
                Route::put('/marketing/advisor', [MarketingAdvisorController::class, 'update'])->name('marketing.advisor.update');
                Route::post('/marketing/plan', [MarketingAdvisorController::class, 'plan'])->middleware(['throttle:10,1', 'throttle:ai-hourly'])->name('marketing.plan');

                // Analytics moved into its section (products, customers, marketing): old links and bookmarks still work.
                Route::get('/insights', fn () => redirect()->route('products.analytics'));
                Route::get('/insights/products', fn (Request $request) => redirect()->route('products.analytics', $request->query()));
                Route::get('/insights/customers', fn (Request $request) => redirect()->route('customers.analytics', $request->query()));
                Route::get('/insights/ads', fn (Request $request) => redirect()->route('marketing.ads', $request->query()));
                Route::get('/products/waiting', fn (Request $request) => redirect()->route('customers.waiting', $request->query()));
                Route::get('/money/export', [ExportController::class, 'money'])->middleware('throttle:10,1')->name('money.export');
            });

            // Money: a shop's and a booking business's. The export is the shop's only (above).
            Route::middleware('business:shop,clinic,appointments')->group(function (): void {
                Route::get('/money', [MoneyController::class, 'index'])->name('money.index');
                Route::get('/money/expenses', [ExpenseController::class, 'index'])->name('money.expenses');
                Route::post('/money/expenses', [ExpenseController::class, 'store'])->name('money.expenses.store');
                Route::put('/money/expenses/{expense}', [ExpenseController::class, 'update'])->name('money.expenses.update');
                Route::delete('/money/expenses/{expense}', [ExpenseController::class, 'destroy'])->name('money.expenses.destroy');
                Route::post('/money/recurring', [ExpenseController::class, 'storeRecurring'])->name('money.recurring.store');
                Route::put('/money/recurring/{recurringExpense}', [ExpenseController::class, 'updateRecurring'])->name('money.recurring.update');
                Route::delete('/money/recurring/{recurringExpense}', [ExpenseController::class, 'destroyRecurring'])->name('money.recurring.destroy');
                Route::post('/money/recurring/{recurringExpense}/paid', [ExpenseController::class, 'markPaid'])->name('money.recurring.paid');
                Route::post('/money/recurring/{recurringExpense}/skip', [ExpenseController::class, 'skip'])->name('money.recurring.skip');
            });
            Route::post('/greeting/seen', [GreetingController::class, 'seen'])->name('greeting.seen');
            Route::get('/notifications/{notification}', [NotificationController::class, 'open'])->whereUuid('notification')->name('notifications.open');
            Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
            Route::post('/notifications/test-alert', [NotificationController::class, 'testAlert'])->middleware('throttle:10,1')->name('notifications.test-alert');

            Route::get('/more', [AppPagesController::class, 'more'])->name('more');
            Route::get('/guide', [AppPagesController::class, 'guide'])->name('guide');
            Route::get('/help', [AppPagesController::class, 'help'])->name('help.index');
            Route::post('/help/search', [AppPagesController::class, 'helpSearch'])->middleware(['throttle:10,1', 'throttle:ai-hourly'])->name('help.search');
            Route::controller(AppAssistantController::class)->prefix('help/assistant')->name('help.assistant.')->group(function (): void {
                Route::get('/', 'index')->middleware('throttle:60,1')->name('index');
                Route::post('/', 'store')->middleware(['throttle:12,1', 'throttle:ai-hourly'])->name('store');
                Route::get('/{chat}', 'show')->whereNumber('chat')->middleware('throttle:60,1')->name('show');
                Route::post('/{chat}/sent', 'sent')->whereNumber('chat')->middleware('throttle:30,1')->name('sent');
                Route::delete('/{chat}', 'destroy')->whereNumber('chat')->middleware('throttle:30,1')->name('destroy');
            });
            Route::get('/help/{section}', [AppPagesController::class, 'helpSection'])->whereIn('section', AppPagesController::HELP_SECTIONS)->name('help.show');
            Route::get('/start', [SetupGuideController::class, 'show'])->name('start');
            Route::post('/start/hide', [SetupGuideController::class, 'hide'])->name('start.hide');
            Route::post('/start/restart', [SetupGuideController::class, 'restart'])->name('start.restart');
            Route::get('/support', [SupportRequestController::class, 'index'])->name('support.index');
            Route::post('/support', [SupportRequestController::class, 'store'])->middleware('throttle:10,60')->name('support.store');
            Route::get('/support/{support}', [SupportRequestController::class, 'show'])->whereNumber('support')->name('support.show');
            Route::post('/support/{support}/messages', [SupportRequestController::class, 'reply'])->whereNumber('support')->middleware('throttle:30,10')->name('support.reply');
            Route::post('/support/{support}/close', [SupportRequestController::class, 'close'])->whereNumber('support')->name('support.close');
            Route::get('/account', [AppPagesController::class, 'account'])->name('account');

            Route::get('/team', [TeamController::class, 'index'])->name('team.index');
            Route::post('/team/invites', [TeamController::class, 'storeInvite'])->middleware('throttle:20,1')->name('team.invites.store');
            Route::delete('/team/invites/{invite}', [TeamController::class, 'destroyInvite'])->name('team.invites.destroy');
            Route::put('/team/members/{member}/permissions', [TeamController::class, 'updatePermissions'])->name('team.members.permissions');
            Route::delete('/team/members/{member}', [TeamController::class, 'destroyMember'])->name('team.members.destroy');

            Route::get('/settings/shop', [ShopSettingsController::class, 'edit'])->name('settings.shop');
            Route::put('/settings/shop', [ShopSettingsController::class, 'update'])->name('settings.shop.update');
            Route::post('/settings/shop/first-message', [FirstMessageController::class, 'store'])->middleware(['business:clinic', 'throttle:10,60'])->name('settings.shop.first-message');
            Route::get('/settings/shop/export', [ShopSettingsController::class, 'export'])->middleware('throttle:6,1')->name('settings.shop.export');
            Route::delete('/settings/shop', [ShopSettingsController::class, 'destroy'])->middleware('throttle:6,1')->name('settings.shop.destroy');
            Route::post('/settings/shop/autofill', [ShopAutofillController::class, 'start'])->middleware(['throttle:5,1', 'throttle:ai-hourly'])->name('settings.shop.autofill.start');
            Route::delete('/settings/shop/autofill', [ShopAutofillController::class, 'dismiss'])->name('settings.shop.autofill.dismiss');
            Route::middleware('business:shop')->group(function (): void {
                Route::post('/settings/shop/questions/{assistantQuestion}', [AssistantQuestionController::class, 'answer'])->name('settings.shop.questions.answer');
                Route::delete('/settings/shop/questions/{assistantQuestion}', [AssistantQuestionController::class, 'destroy'])->name('settings.shop.questions.destroy');
            });

            Route::get('/settings/ai', [AiSettingsController::class, 'show'])->name('settings.ai');
            Route::put('/settings/ai/assistant', [AiSettingsController::class, 'assistant'])->name('settings.ai.assistant');
            Route::get('/settings/ai/test', [TestBotController::class, 'show'])->name('settings.ai.test');
            Route::post('/settings/ai/test', [TestBotController::class, 'store'])->middleware(['throttle:20,1', 'throttle:ai-hourly'])->name('settings.ai.test.store');
            Route::delete('/settings/ai/test', [TestBotController::class, 'destroy'])->name('settings.ai.test.destroy');
            Route::get('/settings/ai/test/photo/{file}', [TestBotController::class, 'photo'])->where('file', '[0-9a-f-]+\.jpg')->name('settings.ai.test.photo');

            Route::middleware('business:shop')->group(function (): void {
                Route::put('/settings/ai/follow-up', [AiSettingsController::class, 'followUp'])->name('settings.ai.follow-up');
                Route::get('/settings/ai/comments', [CommentReplyController::class, 'show'])->name('settings.ai.comments');
                Route::put('/settings/ai/comments', [CommentReplyController::class, 'update'])->name('settings.ai.comments.update');
                Route::post('/settings/ai/comments/try', [CommentReplyController::class, 'try'])->middleware('throttle:30,1')->name('settings.ai.comments.try');
                Route::post('/settings/ai/comments/ready', [CommentReplyController::class, 'addReady'])->middleware('throttle:20,1')->name('settings.ai.comments.ready');
                Route::post('/settings/ai/comments/templates', [CommentReplyController::class, 'store'])->middleware('throttle:60,1')->name('settings.ai.comments.templates.store');
                Route::put('/settings/ai/comments/templates/{commentTemplate}', [CommentReplyController::class, 'updateTemplate'])->name('settings.ai.comments.templates.update');
                Route::delete('/settings/ai/comments/templates/{commentTemplate}', [CommentReplyController::class, 'destroy'])->name('settings.ai.comments.templates.destroy');
            });

            Route::get('/settings/plan', [PlanController::class, 'show'])->name('settings.plan');
            Route::put('/settings/plan', [PlanController::class, 'update'])->middleware('throttle:10,1')->name('settings.plan.update');
            Route::post('/settings/plan/top-up', [PlanController::class, 'topUp'])->middleware('throttle:10,1')->name('settings.plan.top-up');
            Route::delete('/settings/plan/subscription', [PlanController::class, 'cancel'])->name('settings.plan.cancel');
            Route::post('/settings/plan/subscription/resume', [PlanController::class, 'resume'])->name('settings.plan.resume');
            Route::post('/settings/plan/card', [PlanController::class, 'addCard'])->middleware('throttle:10,1')->name('settings.plan.card.store');
            Route::delete('/settings/plan/card', [PlanController::class, 'removeCard'])->name('settings.plan.card.destroy');
            Route::post('/settings/plan/refund', [PlanController::class, 'refund'])->middleware('throttle:6,1')->name('settings.plan.refund');

            Route::get('/settings/channels', [ChannelConnectionController::class, 'index'])->name('settings.channels');
            Route::middleware('business:shop')->group(function (): void {
                Route::post('/settings/channels/shopify/connect', [ShopifyStoreController::class, 'connect'])->middleware('throttle:20,1')->name('settings.shopify.connect');
                Route::get('/settings/channels/shopify/callback', [ShopifyStoreController::class, 'callback'])->name('settings.shopify.callback');
                Route::post('/settings/channels/shopify/import', [ShopifyStoreController::class, 'import'])->middleware('throttle:6,1')->name('settings.shopify.import');
                Route::post('/settings/channels/shopify/push-all', [ShopifyStoreController::class, 'pushAll'])->middleware('throttle:6,1')->name('settings.shopify.push-all');
                Route::delete('/settings/channels/shopify', [ShopifyStoreController::class, 'destroy'])->name('settings.shopify.destroy');
            });
            Route::middleware(['business:shop', EnsureDeliveryServicesEnabled::class])->group(function (): void {
                Route::get('/settings/delivery', [OnwaySettingsController::class, 'edit'])->name('settings.delivery');
                Route::put('/settings/delivery', [OnwaySettingsController::class, 'update'])->middleware('throttle:20,1')->name('settings.delivery.update');
                Route::post('/settings/delivery/test', [OnwaySettingsController::class, 'test'])->middleware('throttle:10,1')->name('settings.delivery.test');
                Route::delete('/settings/delivery', [OnwaySettingsController::class, 'destroy'])->name('settings.delivery.destroy');
            });
            Route::post('/settings/channels/{provider}/connect', [ChannelConnectionController::class, 'connect'])->middleware('throttle:20,1')->name('settings.channels.connect');
            Route::get('/settings/channels/{provider}/callback', [ChannelConnectionController::class, 'callback'])->name('settings.channels.callback');
            Route::delete('/settings/channels/{connection}', [ChannelConnectionController::class, 'destroy'])->name('settings.channels.destroy');
        });
    });
});
