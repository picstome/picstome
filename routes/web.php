<?php

use App\Http\Controllers\BookingCalendarController;
use App\Http\Controllers\ContractPdfController;
use App\Http\Controllers\ExternalAuthorizationController;
use App\Http\Controllers\GalleryDownloadController;
use App\Http\Controllers\GalleryFaceScanController;
use App\Http\Controllers\GalleryUploadController;
use App\Http\Controllers\InvoicePdfController;
use App\Http\Controllers\InvoicePreviewController;
use App\Http\Controllers\MagicLoginController;
use App\Http\Controllers\MetaConsentController;
use App\Http\Controllers\PublicInvoicePdfController;
use App\Http\Controllers\SharedGalleryDownloadController;
use App\Http\Controllers\SignatureImageController;
use App\Http\Controllers\Webhooks\SftpgoWebhookController;
use App\Http\Controllers\Webhooks\StripeConnectWebhookController;
use App\Http\Controllers\YearInReviewPhotoController;
use App\Http\Middleware\EnsureGalleryPeopleFeature;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\NoIndex;
use App\Http\Middleware\PasswordProtectGallery;
use App\Http\Middleware\RedirectToCanonicalSharedGallerySlug;
use App\Models\Gallery;
use App\Models\Photo;
use App\Models\PhotoVersion;
use App\Models\User;
use App\Services\EmailVerificationService;
use App\Services\PhotoDownloadService;
use App\Support\SafeRedirect;
use Facades\App\Services\StripeConnectService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Laravel\Nightwatch\Http\Middleware\Sample;

Route::livewire('/@{handle}', 'pages::handle.show')->where('handle', '[a-zA-Z0-9_]+')->name('handle.show');

Route::livewire('/@{handle}/pay/{amount}/{description}', 'pages::pay.show')
    ->where('handle', '[a-zA-Z0-9_]+')
    ->where('amount', '[0-9]+')
    ->name('handle.pay');

Route::get('/@{handle}/pay/', function ($handle) {
    return redirect()->route('handle.show', ['handle' => $handle, 'pay' => 1]);
})->where('handle', '[a-zA-Z0-9_]+');
Route::livewire('/@{handle}/pay/success', 'pages::pay.success')->where('handle', '[a-zA-Z0-9_]+')->name('handle.pay.success');
Route::livewire('/@{handle}/pay/cancel', 'pages::pay.cancel')->where('handle', '[a-zA-Z0-9_]+')->name('handle.pay.cancel');
Route::livewire('/@{handle}/pay/request/{reference}', 'pages::pay.request')
    ->where('handle', '[a-zA-Z0-9_]+')
    ->where('reference', '[A-Za-z0-9-]+')
    ->name('handle.pay.request');

Route::livewire('/@{handle}/book/success', 'pages::handle.book-success')
    ->where('handle', '[a-zA-Z0-9_]+')
    ->name('handle.book.success');

Route::livewire('/@{handle}/products', 'pages::handle.products')
    ->where('handle', '[a-zA-Z0-9_]+')
    ->name('handle.products');

Route::livewire('/@{handle}/book/{productUlid?}', 'pages::handle.book')
    ->where('handle', '[a-zA-Z0-9_]+')
    ->where('productUlid', '[0-9A-Za-z]{26}')
    ->name('handle.book');

Route::get('/@{handle}/book/{booking:ulid}/calendar.ics', BookingCalendarController::class)
    ->where('handle', '[a-zA-Z0-9_]+')
    ->name('handle.book.ics');

Route::livewire('/@{handle}/portfolio', 'pages::portfolio.index')->where('handle', '[a-zA-Z0-9_]+')->name('portfolio.index');
Route::livewire('/@{handle}/portfolio/{gallery:ulid}', 'pages::portfolio.show')->where('handle', '[a-zA-Z0-9_]+')->name('portfolio.show');
Route::livewire('/@{handle}/portfolio/{gallery:ulid}/photos/{photo}', 'pages::portfolio.photos.show')->name('portfolio.photos.show');

Route::livewire('/shares/{gallery:ulid}/unlock', 'pages::shares.unlock')->name('shares.unlock');

Route::get('/shares/{gallery:ulid}/download', SharedGalleryDownloadController::class)
    ->name('shares.download')
    ->middleware(['throttle:30,1', PasswordProtectGallery::class]);

Route::get('/shares/{gallery:ulid}/download/{archive:ulid}', [SharedGalleryDownloadController::class, 'archive'])
    ->name('shares.archives.download')
    ->middleware(['throttle:30,1', PasswordProtectGallery::class]);

Route::livewire('/shares/{gallery:ulid}/photos/{photo}', 'pages::shares.photos.show')->name('shares.photos.show')->middleware([PasswordProtectGallery::class]);

Route::get('/shares/{gallery:ulid}/photos/{photo}/download', function (Gallery $gallery, Photo $photo) {
    abort_unless($gallery->is_shared, 404);

    abort_unless($photo->gallery_id === $gallery->id, 404);

    // Archived photos are part of the photographer's private selection.
    abort_if($photo->isArchived(), 404);

    abort_unless($gallery->is_share_downloadable, 401);

    $type = request()->input('type') === 'raw' ? 'raw' : 'processed';

    return app(PhotoDownloadService::class)->download($photo, $type);
})->name('shares.photos.download')->middleware([PasswordProtectGallery::class]);

Route::get('/shares/{gallery:ulid}/photos/{photo}/pdf', function (Gallery $gallery, Photo $photo) {
    abort_unless($gallery->is_shared, 404);

    abort_unless($photo->gallery_id === $gallery->id, 404);

    abort_if($photo->isArchived(), 404);

    abort_unless($photo->isPdf(), 404);

    return $photo->inline();
})->name('shares.photos.inline')->middleware([PasswordProtectGallery::class]);

Route::get('/shares/{gallery:ulid}', function (Gallery $gallery) {
    return redirect('/shares/'.$gallery->ulid.'/'.$gallery->slug);
})->name('shares.redirect');

Route::livewire('/shares/{gallery:ulid}/{slug}', 'pages::shares.show')->name('shares.show')->middleware([PasswordProtectGallery::class, RedirectToCanonicalSharedGallerySlug::class]);

Route::livewire('/clients/{customer:ulid}', 'pages::clients.show')->name('clients.show');

Route::livewire('/contract-templates', 'pages::contract-templates')->name('contract-templates')->middleware(['auth', 'verified']);

Route::livewire('/contract-templates/{contractTemplate}', 'pages::contract-templates.show')->name('contract-templates.show')->middleware(['auth', 'verified']);

Route::livewire('/contracts', 'pages::contracts')->name('contracts')->middleware(['auth', 'verified']);

Route::livewire('/contracts/{contract}', 'pages::contracts.show')->name('contracts.show')->middleware(['auth', 'verified']);

Route::get('/contracts/{contract}/download', ContractPdfController::class)
    ->name('contracts.download')
    ->middleware(['auth', 'verified']);

Route::redirect('/branding', '/branding/general')->name('branding')->middleware('auth');

Route::livewire('/branding/general', 'pages::branding.general')->name('branding.general')->middleware('auth');

Route::livewire('/branding/logos', 'pages::branding.logos')->name('branding.logos')->middleware('auth');

Route::livewire('/branding/payments', 'pages::branding.payments')->name('branding.payments')->middleware(['auth', 'verified']);

Route::livewire('/branding/styling', 'pages::branding.styling')->name('branding.styling')->middleware('auth');

Route::livewire('/branding/watermark', 'pages::branding.watermark')->name('branding.watermark')->middleware('auth');

Route::livewire('/customers', 'pages::customers')->name('customers')->middleware(['auth', 'verified']);

Route::livewire('/customers/{customer}', 'pages::customers.show')->name('customers.show')->middleware(['auth', 'verified']);

Route::livewire('/invoices', 'pages::invoices')->name('invoices')->middleware(['auth', 'verified']);

Route::livewire('/invoices/create', 'pages::invoices.create')->name('invoices.create')->middleware(['auth', 'verified']);

Route::livewire('/invoices/settings', 'pages::invoices.settings')->name('invoices.settings')->middleware(['auth', 'verified']);

Route::livewire('/invoices/{invoice:ulid}', 'pages::invoices.show')->name('invoices.show')->middleware(['auth', 'verified']);

Route::get('/invoices/{invoice:ulid}/preview', InvoicePreviewController::class)
    ->name('invoices.preview')
    ->middleware(['auth', 'verified']);

Route::get('/invoices/{invoice:ulid}/pdf', InvoicePdfController::class)
    ->name('invoices.pdf')
    ->middleware(['auth', 'verified']);

Route::livewire('/i/{token}', 'pages::invoices.public.show')
    ->name('invoices.public.show')
    ->where('token', '[A-Za-z0-9]{40}')
    ->middleware([NoIndex::class, 'throttle:60,1']);

Route::get('/i/{token}/pdf', PublicInvoicePdfController::class)
    ->name('invoices.public.pdf')
    ->where('token', '[A-Za-z0-9]{40}')
    ->middleware([NoIndex::class, 'throttle:60,1']);

Route::livewire('/galleries', 'pages::galleries')->name('galleries')->middleware(['auth', 'verified']);
Route::livewire('/galleries/{gallery}', 'pages::galleries.show')->name('galleries.show')->middleware(['auth', 'verified']);

Route::post('/galleries/{gallery}/uploads/check', [GalleryUploadController::class, 'check'])
    ->name('galleries.uploads.check')
    ->middleware(['auth', 'verified']);
Route::post('/galleries/{gallery}/uploads', [GalleryUploadController::class, 'store'])
    ->name('galleries.uploads.store')
    ->middleware(['auth', 'verified', 'throttle:300,1']);
Route::post('/galleries/{gallery}/uploads/sign', [GalleryUploadController::class, 'sign'])
    ->name('galleries.uploads.sign')
    ->middleware(['auth', 'verified', 'throttle:300,1']);
Route::post('/galleries/{gallery}/uploads/complete', [GalleryUploadController::class, 'complete'])
    ->name('galleries.uploads.complete')
    ->middleware(['auth', 'verified', 'throttle:300,1']);
Route::get('/galleries/{gallery}/uploads/status', [GalleryUploadController::class, 'statuses'])
    ->name('galleries.uploads.status')
    ->middleware(['auth', 'verified', Sample::rate(0.01)]);

Route::middleware(['auth', 'verified', EnsureGalleryPeopleFeature::class, 'can:update,gallery'])->prefix('/galleries/{gallery}/faces')->group(function () {
    Route::get('/state', [GalleryFaceScanController::class, 'state'])->name('galleries.faces.state');
    Route::post('/claim', [GalleryFaceScanController::class, 'claim'])
        ->name('galleries.faces.claim')
        ->middleware('throttle:600,1');
    Route::post('/results', [GalleryFaceScanController::class, 'results'])
        ->name('galleries.faces.results')
        ->middleware('throttle:600,1');
    Route::post('/retry-failed', [GalleryFaceScanController::class, 'retryFailed'])
        ->name('galleries.faces.retry-failed')
        ->middleware('throttle:60,1');
    Route::get('/cluster-data', [GalleryFaceScanController::class, 'clusterData'])->name('galleries.faces.cluster-data');
    Route::get('/photos/{photo}', [GalleryFaceScanController::class, 'photoFaces'])->name('galleries.faces.photo');
    Route::post('/clusters', [GalleryFaceScanController::class, 'clusters'])
        ->name('galleries.faces.clusters')
        ->middleware('throttle:60,1');
});

Route::get('/galleries/{gallery}/download', GalleryDownloadController::class)
    ->name('galleries.download')
    ->middleware(['auth', 'verified', 'can:view,gallery']);

Route::get('/galleries/{gallery}/download/{archive:ulid}', [GalleryDownloadController::class, 'archive'])
    ->name('galleries.archives.download')
    ->middleware(['auth', 'verified', 'can:view,gallery']);
Route::livewire('/galleries/{gallery}/photos/{photo}', 'pages::galleries.photos.show')->name('galleries.photos.show')->middleware(['auth', 'verified']);

Route::get('/galleries/{gallery}/photos/{photo}/versions/{version}/download', function (Gallery $gallery, Photo $photo, PhotoVersion $version) {
    abort_unless($photo->gallery_id === $gallery->id, 404);
    abort_unless($version->photo_id === $photo->id, 404);
    abort_unless($gallery->team->is(Auth::user()->currentTeam), 403);

    $type = request()->query('type') === 'raw' ? 'raw' : 'processed';

    return app(PhotoDownloadService::class)->download($version, $type);
})->name('galleries.photos.versions.download')->middleware(['auth', 'verified']);

Route::livewire('/photoshoots', 'pages::photoshoots')->name('photoshoots')->middleware(['auth', 'verified']);
Route::livewire('/photoshoots/{photoshoot}', 'pages::photoshoots.show')->name('photoshoots.show')->middleware(['auth', 'verified']);

Route::livewire('/signatures/{signature:ulid}/sign', 'pages::signatures.sign')->name('signatures.sign');

Route::get('/signatures/{signature:ulid}/image', SignatureImageController::class)
    ->name('signatures.image')
    ->middleware(['auth', 'verified']);

Route::livewire('/settings/appearance', 'pages::settings.appearance')->name('settings.appearance')->middleware('auth');

Route::redirect('/settings/apps', '/settings/password')->name('settings.apps')->middleware('auth');

Route::livewire('/settings/password', 'pages::settings.password')->name('settings.password')->middleware('auth');

Route::livewire('/settings/profile', 'pages::settings.profile')->name('settings.profile')->middleware('auth');

Route::livewire('/tools/black-screen', 'pages::tools.black-screen')->name('tools.black-screen')->middleware(['auth', 'verified']);

Route::livewire('/tools/calculator', 'pages::tools.calculator')->name('tools.calculator')->middleware(['auth', 'verified']);

Route::livewire('/stripe-connect', 'pages::stripe-connect.index')->name('stripe.connect')->middleware(['auth', 'verified']);

Route::livewire('/stripe-connect/return', 'pages::stripe-connect.return')->name('stripe.connect.return')->middleware(['auth', 'verified']);

Route::get('/stripe-connect/refresh', function () {
    $team = Auth::user()->currentTeam;
    $onboardingUrl = StripeConnectService::createOnboardingLink($team);

    return redirect($onboardingUrl);
})->name('stripe.connect.refresh')->middleware(['auth', 'verified']);

Route::livewire('/reset-password/{token}', 'pages::reset-password.token')->name('password.reset')->middleware('guest');

Route::get('/verify-email/{id}/{hash}', function (Request $request) {
    $user = User::query()->findOrFail($request->route('id'));

    abort_unless(hash_equals(sha1($user->getEmailForVerification()), (string) $request->route('hash')), 403);

    $fallback = route('dashboard', absolute: false);
    $redirect = SafeRedirect::sanitize($request->string('redirect')->toString());

    // The signed link is proof that the address belongs to this account, so
    // guests can verify without being logged in first. Verifying does not
    // authenticate them; they still go through the login screen.
    app(EmailVerificationService::class)->markVerified($user);

    session()->forget('verification.redirect');

    $target = $redirect ?? $fallback;

    if ($request->user() === null) {
        return redirect()->route('login', ['redirect' => $target]);
    }

    return $redirect !== null
        ? redirect($redirect)
        : redirect()->intended($fallback);
})->name('verification.verify')->middleware(['signed', 'throttle:6,1']);

Route::livewire('/dashboard', 'pages::dashboard')->name('dashboard')->middleware(['auth', 'verified']);

Route::livewire('/year-in-review', 'pages::year-in-review')->name('year-in-review')->middleware(['auth', 'verified']);

Route::get('/year-in-review/photos/{photo}', YearInReviewPhotoController::class)
    ->name('year-in-review.photo')
    ->middleware(['auth', 'verified']);

Route::livewire('/finance', 'pages::finance')->name('finance')->middleware(['auth', 'verified']);
Route::livewire('/forgot-password', 'pages::forgot-password')->name('password.request')->middleware('guest');
Route::livewire('/login', 'pages::login')->name('login')->middleware('guest');
Route::get('/auth/magic/{token}', MagicLoginController::class)->name('login.magic')->middleware('throttle:20,1');

Route::get('/authorize', [ExternalAuthorizationController::class, 'show'])
    ->name('external.authorize')
    ->middleware('auth');

Route::post('/authorize', [ExternalAuthorizationController::class, 'store'])
    ->name('external.authorize.store')
    ->middleware('auth');

Route::get('/authorize/cancel', [ExternalAuthorizationController::class, 'cancel'])
    ->name('external.authorize.cancel')
    ->middleware('auth');

Route::livewire('/payments', 'pages::payments')->name('payments')->middleware(['auth', 'verified']);

Route::livewire('/bookings', 'pages::bookings.index')
    ->name('bookings')
    ->middleware(['auth', 'verified']);

Route::livewire('/bookings/settings', 'pages::bookings.settings')
    ->name('bookings.settings')
    ->middleware(['auth', 'verified']);
Route::livewire('/portfolio', 'pages::portfolio')->name('portfolio')->middleware(['auth', 'verified']);
Route::livewire('/public-profile', 'pages::public-profile')->name('public-profile')->middleware('auth');
Route::livewire('/register', 'pages::register')->name('register')->middleware('guest');
Route::post('/consent/meta', MetaConsentController::class)->name('consent.meta');
Route::livewire('/subscribe', 'pages::subscribe')->name('subscribe');
Route::livewire('/users', 'pages::users')->name('users')->middleware(['auth', 'verified', EnsureUserIsAdmin::class]);
Route::livewire('/admin/stats', 'pages::admin.stats')->name('admin.stats')->middleware(['auth', 'verified', EnsureUserIsAdmin::class]);
Route::livewire('/admin/translations', 'pages::admin.translations')->name('admin.translations')->middleware(['auth', 'verified', EnsureUserIsAdmin::class]);
Route::livewire('/admin/emails', 'pages::admin.emails')->name('admin.emails')->middleware(['auth', 'verified', EnsureUserIsAdmin::class]);

Route::livewire('/admin/queue', 'pages::admin.queue')->name('admin.queue')->middleware(['auth', 'verified', EnsureUserIsAdmin::class]);
Route::livewire('/admin/system', 'pages::admin.system')->name('admin.system')->middleware(['auth', 'verified', EnsureUserIsAdmin::class]);
Route::livewire('/verify-email', 'pages::verify-email')->name('verification.notice')->middleware('auth');

Route::get('/billing-portal', function (Request $request) {
    $team = $request->user()->currentTeam;

    // A failed renewal is `past_due`, which Cashier does not consider a valid
    // subscription. The portal is exactly where the card is fixed, so it must
    // stay reachable for any team that already has a Stripe customer with a
    // subscription, not only for active ones.
    if (! $team->stripe_id || ! $team->subscriptions()->exists()) {
        return redirect()->route('subscribe');
    }

    return $team->redirectToBillingPortal(route('dashboard'));
})->name('billing-portal')->middleware(['auth', 'verified']);

Route::get('/', function () {
    return to_route('dashboard');
})->name('home');

Route::get('/settings', function () {
    return to_route('settings.profile');
})->name('settings')->middleware('auth');

Route::get('/galleries/{gallery}/photos/{photo}/download', function (Gallery $gallery, Photo $photo) {
    $type = request()->input('type') === 'raw' ? 'raw' : 'processed';

    return app(PhotoDownloadService::class)->download($photo, $type);
})->name('galleries.photos.download')->middleware(['auth', 'verified', 'can:view,photo']);

Route::get('/galleries/{gallery}/photos/{photo}/pdf', function (Gallery $gallery, Photo $photo) {
    abort_unless($photo->isPdf(), 404);

    return $photo->inline();
})->name('galleries.photos.inline')->middleware(['auth', 'verified', 'can:view,photo']);

Route::post('/webhooks/sftpgo', SftpgoWebhookController::class)
    ->name('webhooks.sftpgo');

// Booking payments are direct charges on each photographer's connected
// account, so Stripe signs them with the Connect endpoint secret. Cashier keeps
// `/stripe/webhook` (platform subscriptions) untouched.
Route::post('/stripe/connect/webhook', StripeConnectWebhookController::class)
    ->name('webhooks.stripe.connect');
