<?php

use App\Models\FtpAccount;
use App\Models\Gallery;
use App\Models\Photo;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Cashier\Subscription;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;
});

test('users can view their team galleries galleries', function () {
    $galleryA = Gallery::factory()->for($this->team)->create();
    $galleryB = Gallery::factory()->for(Team::factory())->create();
    $galleryC = Gallery::factory()->for($this->team)->create();

    $response = actingAs($this->user)->get('/galleries');
    $component = Livewire::test('pages::galleries');

    $response->assertStatus(200);
    expect($component->galleries->count())->toBe(2);
    expect($component->galleries->contains($galleryA))->toBeTrue();
    expect($component->galleries->contains($galleryB))->toBeFalse();
    expect($component->galleries->contains($galleryC))->toBeTrue();
});

test('shows the first steps guide when the user has no galleries', function () {
    Livewire::actingAs($this->user)
        ->test('pages::galleries')
        ->assertSee(__('Welcome to Picstome'))
        ->assertSee(__('Create your first gallery'))
        ->assertSee(__('Connect your camera to upload photos directly'))
        ->assertSee(__('Set up your online bookings'))
        ->assertSee(route('bookings.settings'), false);
});

test('hides the first steps guide when the user has galleries', function () {
    Gallery::factory()->for($this->team)->create();

    Livewire::actingAs($this->user)
        ->test('pages::galleries')
        ->assertDontSee(__('Welcome to Picstome'));
});

test('opens the create gallery modal from a query parameter', function () {
    Livewire::actingAs($this->user)
        ->withQueryParams(['create' => 1])
        ->test('pages::galleries')
        ->assertDispatched('modal:create-gallery-open');
});

test('can create a team gallery', function () {
    $component = Livewire::actingAs($this->user)->test('pages::galleries')
        ->submit([
            'form.name' => 'Just a Photo Gallery',
        ], 'save');

    $component->assertRedirect('/galleries/1');
    expect($this->team->galleries()->count())->toBe(1);
    expect($this->team->galleries()->first()->name)->toBe('Just a Photo Gallery');
    expect($this->team->galleries()->first()->keep_original_size)->toBeTrue();
});

test('can create a team gallery that does not keep photos at their original size', function () {
    $component = Livewire::actingAs($this->user)->test('pages::galleries')
        ->submit([
            'form.name' => 'Just a Photo Gallery',
            'form.keepOriginalSize' => false,
        ], 'save');

    expect(Gallery::count())->toBe(1);
    expect(Gallery::first()->name)->toBe('Just a Photo Gallery');
    expect(Gallery::first()->keep_original_size)->toBeFalse();
});

test('remembers the keep original size option for new galleries', function () {
    Livewire::actingAs($this->user)->test('pages::galleries')
        ->submit([
            'form.name' => 'First Gallery',
            'form.keepOriginalSize' => true,
        ], 'save');

    $component = Livewire::actingAs($this->user)->test('pages::galleries');

    expect($component->get('form.keepOriginalSize'))->toBeTrue();
});

test('can create a team gallery with no expiration date when subscribed', function () {
    Subscription::factory()->for($this->user->currentTeam, 'owner')->create();

    $component = Livewire::actingAs($this->user)->test('pages::galleries')
        ->submit([
            'form.name' => 'No Expiration Gallery',
            'form.expirationDate' => '',
        ], 'save');

    $gallery = $this->team->galleries()->first();

    expect($gallery)->not->toBeNull();
    expect($gallery->name)->toBe('No Expiration Gallery');
    expect($gallery->expiration_date)->toBeNull();
});

test('cannot create a team gallery with no expiration date when not subscribed', function () {
    $component = Livewire::actingAs($this->user)->test('pages::galleries')
        ->submit([
            'form.name' => 'No Expiration Gallery',
            'form.expirationDate' => '',
        ], 'save');

    $component->assertHasErrors(['form.expirationDate' => 'required']);
    expect($this->team->galleries()->count())->toBe(0);
});

test('can create a team gallery with an expiration date', function () {
    $expiration = now()->addDays(7)->toDateString();

    $component = Livewire::actingAs($this->user)->test('pages::galleries')
        ->submit([
            'form.name' => 'Expiring Gallery',
            'form.expirationDate' => $expiration,
        ], 'save');

    $gallery = $this->team->galleries()->first();

    expect($gallery)->not->toBeNull();
    expect($gallery->name)->toBe('Expiring Gallery');
    expect($gallery->expiration_date->toDateString())->toBe($expiration);
});

test('cannot create a gallery with an invalid expiration date', function () {
    $component = Livewire::actingAs($this->user)->test('pages::galleries')
        ->submit([
            'form.name' => 'Invalid Expiration Gallery',
            'form.expirationDate' => 'not-a-date',
        ], 'save');

    $component->assertHasErrors(['form.expirationDate' => 'date']);
    expect($this->team->galleries()->count())->toBe(0);

    $pastDate = now()->subDay()->toDateString();
    $component = Livewire::actingAs($this->user)->test('pages::galleries')
        ->submit([
            'form.name' => 'Past Expiration Gallery',
            'form.expirationDate' => $pastDate,
        ], 'save');

    $component->assertHasErrors(['form.expirationDate' => 'after_or_equal']);
    expect($this->team->galleries()->count())->toBe(0);

    $futureDateOverOneYear = now()->addYear()->addDay()->toDateString();
    $component = Livewire::actingAs($this->user)->test('pages::galleries')
        ->submit([
            'form.name' => 'Too Far Future Gallery',
            'form.expirationDate' => $futureDateOverOneYear,
        ], 'save');

    $component->assertHasErrors(['form.expirationDate' => 'before_or_equal']);
    expect($this->team->galleries()->count())->toBe(0);
});

test('free users can start a live shoot', function () {
    config(['picstome.ftp_uploads.sftpgo_url' => null]);

    $component = Livewire::actingAs($this->user)->test('pages::galleries')
        ->call('startLiveShoot');

    $component->assertRedirect('/galleries/1?live=1');

    $gallery = $this->team->galleries()->first();
    expect($gallery->name)->toBe('Shoot '.now()->format('Y-m-d'));

    $account = $this->team->ftpAccount;
    expect($account)->not->toBeNull();
    expect($account->routesTo($gallery))->toBeTrue();
    expect($account->password)->toMatch('/^\d{8}$/');
});

test('live shoot galleries keep the original size preference', function () {
    config(['picstome.ftp_uploads.sftpgo_url' => null]);
    Subscription::factory()->for($this->user->currentTeam, 'owner')->create();

    $this->user->rememberGalleryDefaults(['keep_original_size' => true]);

    Livewire::actingAs($this->user)->test('pages::galleries')->call('startLiveShoot');

    expect($this->team->galleries()->first()->keep_original_size)->toBeTrue();
});

test('camera galleries keep the original size by default', function () {
    config(['picstome.ftp_uploads.sftpgo_url' => null]);
    Subscription::factory()->for($this->user->currentTeam, 'owner')->create();

    Livewire::actingAs($this->user)->test('pages::galleries')->call('startLiveShoot');

    expect($this->team->galleries()->first()->keep_original_size)->toBeTrue();
});

test('live shoot galleries follow the last chosen original size preference', function () {
    config(['picstome.ftp_uploads.sftpgo_url' => null]);
    Subscription::factory()->for($this->user->currentTeam, 'owner')->create();

    $this->user->rememberGalleryDefaults(['keep_original_size' => false]);

    Livewire::actingAs($this->user)->test('pages::galleries')->call('startLiveShoot');

    expect($this->team->galleries()->first()->keep_original_size)->toBeFalse();
});

test('live shoot reuses the empty gallery until it receives photos', function () {
    config(['picstome.ftp_uploads.sftpgo_url' => null]);
    Subscription::factory()->for($this->user->currentTeam, 'owner')->create();

    Livewire::actingAs($this->user)->test('pages::galleries')->call('startLiveShoot');
    Livewire::actingAs($this->user)->test('pages::galleries')->call('startLiveShoot');

    expect($this->team->galleries()->count())->toBe(1);
    expect($this->team->galleries()->first()->name)->toBe('Shoot '.now()->format('Y-m-d'));

    // One stable team account, still routing to the same shoot.
    expect(FtpAccount::count())->toBe(1);
    expect($this->team->ftpAccount->activeGallery->name)->toBe('Shoot '.now()->format('Y-m-d'));
});

test('live shoot creates a numbered gallery after the current one has photos', function () {
    config(['picstome.ftp_uploads.sftpgo_url' => null]);
    Subscription::factory()->for($this->user->currentTeam, 'owner')->create();

    Livewire::actingAs($this->user)->test('pages::galleries')->call('startLiveShoot');

    $first = $this->team->galleries()->first();

    Photo::factory()->for($first)->create();

    Livewire::actingAs($this->user)->test('pages::galleries')->call('startLiveShoot');

    expect($this->team->galleries()->count())->toBe(2);
    expect($first->fresh()->name)->toBe('Shoot '.now()->format('Y-m-d'));
    expect($this->team->ftpAccount->activeGallery->name)->toBe('Shoot '.now()->format('Y-m-d').' (2)');
});

test('live shoot adopts the empty daily gallery created by FTP ingest', function () {
    config(['picstome.ftp_uploads.sftpgo_url' => null]);
    Subscription::factory()->for($this->user->currentTeam, 'owner')->create();

    $daily = $this->team->galleries()->create([
        'name' => 'Shoot '.now()->format('Y-m-d'),
        'is_public' => false,
        'daily_shoot_date' => today()->toDateString(),
    ]);

    Livewire::actingAs($this->user)->test('pages::galleries')->call('startLiveShoot');

    expect($this->team->galleries()->count())->toBe(1);
    expect($this->team->ftpAccount->activeGallery->id)->toBe($daily->id);
    expect($daily->fresh()->daily_shoot_date)->toBeNull();
});

test('starting a live shoot requires available storage', function () {
    $this->team->update(['custom_storage_limit' => 0]);

    $component = Livewire::actingAs($this->user)->test('pages::galleries')
        ->call('startLiveShoot');

    expect($this->team->galleries()->count())->toBe(0);
    expect(FtpAccount::count())->toBe(0);
});

test('starting a live shoot keeps the gallery when the upload server is unreachable', function () {
    config([
        'picstome.ftp_uploads.sftpgo_url' => 'https://sftpgo.test',
        'picstome.ftp_uploads.sftpgo_api_key' => 'secret-key',
    ]);

    Http::fake([
        'sftpgo.test/*' => Http::response('boom', 500),
    ]);

    Subscription::factory()->for($this->user->currentTeam, 'owner')->create();

    Livewire::actingAs($this->user)->test('pages::galleries')->call('startLiveShoot');

    expect($this->team->galleries()->count())->toBe(1);
    expect(FtpAccount::count())->toBe(0);
});

test('shows a wider pagination window with first and last controls', function () {
    Gallery::factory()->for($this->team)->count(150)->create();

    $component = Livewire::actingAs($this->user)->test('pages::galleries')
        ->call('gotoPage', 4);

    $component
        ->assertSeeHtml('data-pagination-first')
        ->assertSeeHtml('data-pagination-last')
        ->assertSeeHtml('data-pagination-page="2"')
        ->assertSeeHtml('data-pagination-page="6"');
});

test('scrolls to the top after changing gallery pages', function () {
    Gallery::factory()->for($this->team)->count(30)->create();

    $this->actingAs($this->user);

    $page = visit('/galleries');
    $page->script("document.querySelector('[data-gallery-card]').__staleCard = true");
    expect(scrollPageToBottom($page))->toBeGreaterThan(0);

    $page->click('[data-pagination-page="2"]');
    waitForPageScrollTop($page);

    expect($page->script('window.scrollY'))->toBeLessThan(2)
        ->and($page->script("document.querySelector('[data-gallery-card]')?.__staleCard ?? null"))->toBeNull();
})->group('browser');
