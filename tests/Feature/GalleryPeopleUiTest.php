<?php

use App\Models\Customer;
use App\Models\Gallery;
use App\Models\GalleryPerson;
use App\Models\Photo;
use App\Models\PhotoFace;
use App\Models\PhotoFaceScan;
use App\Models\User;
use App\Services\GalleryFaceScanService;
use App\Services\GalleryPeopleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

use function Pest\Laravel\withoutDefer;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['picstome.faces_feature_admin_only' => false]);

    withoutDefer();

    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;
    $this->gallery = Gallery::factory()->for($this->team)->create();
});

function addPersonFace(Gallery $gallery, Photo $photo, ?GalleryPerson $person = null, bool $ignored = false): PhotoFace
{
    return PhotoFace::factory()->for($photo)->create([
        'gallery_id' => $gallery->id,
        'person_id' => $person?->id,
        'is_ignored' => $ignored,
        'width' => $ignored ? 0.1 : 0.25,
        'quality' => $ignored ? 0.1 : 0.9,
    ]);
}

it('opens the People filter panel from the tab shortcut', function () {
    $photoA = Photo::factory()->for($this->gallery)->create(['name' => 'a.jpg']);
    $photoB = Photo::factory()->for($this->gallery)->create(['name' => 'b.jpg']);
    $ana = GalleryPerson::factory()->for($this->gallery)->create(['name' => 'Ana', 'position' => 1]);
    $bob = GalleryPerson::factory()->for($this->gallery)->create(['name' => null, 'position' => 2]);
    addPersonFace($this->gallery, $photoA, $ana);
    addPersonFace($this->gallery, $photoB, $ana);
    addPersonFace($this->gallery, $photoB, $bob);

    $component = Livewire::actingAs($this->user)
        ->test('pages::galleries.show', ['gallery' => $this->gallery])
        ->assertSeeHtml('data-people-tab')
        ->assertDontSeeHtml('data-people-strip');

    $component->call('showTab', 'people')
        ->assertSet('activeTab', 'all')
        ->assertSet('peoplePanelOpen', true)
        ->assertSee('People')
        ->assertSee('Ana')
        ->assertSee('Person 2')
        ->assertSeeHtml('data-people-strip')
        ->assertSeeHtml('data-person-filter="'.$ana->id.'"')
        ->assertSeeHtml('data-person-edit="'.$ana->id.'"')
        ->assertSee('2 photos')
        ->assertSee('1 photo');

    // A finished gallery with no pending work hides the scan button.
    expect($component->instance()->filteredPhotoIds->all())->toBe([$photoA->id, $photoB->id]);
});

it('shows the scan button only while there are photos left to analyze', function () {
    Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $this->gallery])
        ->call('showTab', 'people')
        ->assertDontSeeHtml('data-test="detect-people-button"');

    $photo = Photo::factory()->for($this->gallery)->create(['name' => 'new.jpg', 'status' => 'processed']);

    $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $this->gallery])
        ->call('showTab', 'people')
        ->assertSeeHtml('data-test="detect-people-button"');

    expect($component->instance()->facesNeedWork)->toBeTrue();

    // Once the photo is analyzed and clustered, the button disappears again.
    addPersonFace($this->gallery, $photo, GalleryPerson::factory()->for($this->gallery)->create(['position' => 1]));
    PhotoFaceScan::factory()->create([
        'gallery_id' => $this->gallery->id,
        'photo_id' => $photo->id,
        'version_key' => app(GalleryFaceScanService::class)->versionKey($photo->fresh()),
        'status' => 'done',
    ]);

    Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $this->gallery])
        ->call('showTab', 'people')
        ->assertDontSeeHtml('data-test="detect-people-button"');
});

it('multi-selects faces in the People tab and shows photos containing all of them', function () {
    $photoA = Photo::factory()->for($this->gallery)->favorited()->rated(5)->create(['name' => 'a.jpg']);
    $photoB = Photo::factory()->for($this->gallery)->create(['name' => 'b.jpg']);
    $photoC = Photo::factory()->for($this->gallery)->create(['name' => 'c.jpg']);
    $ana = GalleryPerson::factory()->for($this->gallery)->create(['name' => 'Ana']);
    $bob = GalleryPerson::factory()->for($this->gallery)->create(['name' => 'Bob', 'position' => 2]);
    addPersonFace($this->gallery, $photoA, $ana);
    addPersonFace($this->gallery, $photoC, $ana);
    addPersonFace($this->gallery, $photoB, $bob);
    addPersonFace($this->gallery, $photoC, $bob);

    $component = Livewire::actingAs($this->user)
        ->test('pages::galleries.show', ['gallery' => $this->gallery])
        ->call('showTab', 'people')
        ->assertSet('personIds', []);

    expect($component->instance()->filteredPhotoCount)->toBe(3);

    $component->call('filterByPerson', $ana->id)
        ->assertSet('personIds', [$ana->id]);

    expect($component->instance()->filteredPhotoIds->all())->toBe([$photoA->id, $photoC->id]);

    $component->call('filterByPerson', $bob->id)
        ->assertSet('personIds', [$ana->id, $bob->id]);

    // Two faces mean photos containing both people.
    expect($component->instance()->filteredPhotoIds->all())->toBe([$photoC->id]);

    $component->call('filterByPerson', $ana->id)
        ->assertSet('personIds', [$bob->id]);

    expect($component->instance()->filteredPhotoIds->all())->toBe([$photoB->id, $photoC->id]);

    $component->call('clearPersonFilter')
        ->assertSet('personIds', []);

    expect($component->instance()->filteredPhotoCount)->toBe(3);
});

it('shows how many photos match while filtering by people', function () {
    $photoA = Photo::factory()->for($this->gallery)->create();
    $photoB = Photo::factory()->for($this->gallery)->create();
    $ana = GalleryPerson::factory()->for($this->gallery)->create(['name' => 'Ana']);
    $bob = GalleryPerson::factory()->for($this->gallery)->create(['name' => 'Bob', 'position' => 2]);
    addPersonFace($this->gallery, $photoA, $ana);
    addPersonFace($this->gallery, $photoB, $ana);
    addPersonFace($this->gallery, $photoB, $bob);

    $component = Livewire::actingAs($this->user)
        ->test('pages::galleries.show', ['gallery' => $this->gallery])
        ->call('showTab', 'people')
        ->call('filterByPerson', $ana->id)
        ->assertSee('2 photos found with: Ana')
        ->assertSeeHtml('data-people-result-count="2"');

    $component->call('filterByPerson', $bob->id)
        ->assertSee('1 photo found with: Ana, Bob')
        ->assertSeeHtml('data-people-result-count="1"');

    $gallery = Gallery::factory()->for($this->team)->shared()->create();
    $sharedPhoto = Photo::factory()->for($gallery)->create(['status' => 'processed']);
    $sharedAna = GalleryPerson::factory()->for($gallery)->create(['name' => 'Ana']);
    addPersonFace($gallery, $sharedPhoto, $sharedAna);

    Livewire::withQueryParams(['activeTab' => 'people', 'people' => [$sharedAna->id]])
        ->test('pages::shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug])
        ->assertSee('1 photo found with: Ana')
        ->assertSeeHtml('data-people-result-count="1"');
});

it('gates the People feature to admins until the rollout flag is opened', function () {
    config([
        'picstome.admin_emails' => [],
        'picstome.faces_feature_admin_only' => true,
        'picstome.faces_feature_enabled' => true,
    ]);

    $photo = Photo::factory()->for($this->gallery)->create(['status' => 'processed']);
    $ana = GalleryPerson::factory()->for($this->gallery)->create(['name' => 'Ana']);
    addPersonFace($this->gallery, $photo, $ana);

    $sharedGallery = Gallery::factory()->for($this->team)->shared()->create([
        'share_clients_can_rename_people' => true,
    ]);
    $sharedPhoto = Photo::factory()->for($sharedGallery)->create(['status' => 'processed']);
    $sharedAna = GalleryPerson::factory()->for($sharedGallery)->create(['name' => 'Ana']);
    addPersonFace($sharedGallery, $sharedPhoto, $sharedAna);

    // Non-admin owner: no People tab, scan JS/dock/modal or share switch.
    Livewire::actingAs($this->user)
        ->test('pages::galleries.show', ['gallery' => $this->gallery])
        ->assertDontSeeHtml('data-people-tab')
        ->assertDontSee('PicstomeFacesConfig', false)
        ->assertDontSeeHtml('face-scan-dock-template')
        ->call('openManage', 'gallery')
        ->assertDontSeeHtml('data-detect-people-action')
        ->call('openManage', 'share')
        ->assertDontSee('Visitors can rename people')
        ->call('showTab', 'people')
        ->assertSet('activeTab', 'all');

    Livewire::actingAs($this->user)
        ->test('pages::galleries.show', ['gallery' => $this->gallery])
        ->call('filterByPerson', $ana->id)
        ->assertStatus(403);

    $this->actingAs($this->user)
        ->getJson(route('galleries.faces.state', $this->gallery))
        ->assertForbidden();

    // Non-admin shared gallery: People tab and client rename are hidden too.
    Livewire::withQueryParams(['activeTab' => 'people', 'people' => [$sharedAna->id]])
        ->test('pages::shares.show', ['gallery' => $sharedGallery, 'slug' => $sharedGallery->slug])
        ->assertSet('activeTab', 'all')
        ->assertSet('personIds', [])
        ->assertDontSeeHtml('data-people-tab')
        ->assertDontSeeHtml('data-client-rename-form');

    Livewire::withQueryParams(['activeTab' => 'people'])
        ->test('pages::shares.show', ['gallery' => $sharedGallery, 'slug' => $sharedGallery->slug])
        ->call('openPersonRenamer', $sharedAna->id)
        ->assertStatus(403);

    // Viewer URLs carrying People navigation fall back to the full gallery.
    Livewire::actingAs($this->user)
        ->withQueryParams(['navigatePeople' => 1, 'people' => [$ana->id]])
        ->test('pages::galleries.photos.show', ['photo' => $photo])
        ->assertSet('navigatePeople', false)
        ->assertSet('personIds', []);

    Livewire::withQueryParams(['navigatePeople' => 1, 'people' => [$sharedAna->id]])
        ->test('pages::shares.photos.show', ['gallery' => $sharedGallery, 'photo' => $sharedPhoto])
        ->assertSet('navigatePeople', false)
        ->assertSet('personIds', []);

    // Admin owner sees the feature and can test the shared client view.
    config(['picstome.admin_emails' => [$this->user->email]]);

    Livewire::actingAs($this->user)
        ->withQueryParams(['activeTab' => 'people'])
        ->test('pages::galleries.show', ['gallery' => $this->gallery])
        ->assertSeeHtml('data-people-tab')
        ->assertSeeHtml('face-scan-dock-template')
        ->call('openManage', 'share')
        ->assertSee('Visitors can rename people')
        ->call('openManage', 'gallery')
        ->assertSeeHtml('data-detect-people-action');

    $this->actingAs($this->user)
        ->getJson(route('galleries.faces.state', $this->gallery))
        ->assertOk();

    Livewire::withQueryParams(['activeTab' => 'people'])
        ->test('pages::shares.show', ['gallery' => $sharedGallery, 'slug' => $sharedGallery->slug])
        ->assertSeeHtml('data-people-tab')
        ->assertSeeHtml('data-client-rename-form');

    // Operational kill switch hides it even for admins.
    config(['picstome.faces_feature_enabled' => false]);

    Livewire::actingAs($this->user)
        ->test('pages::galleries.show', ['gallery' => $this->gallery])
        ->assertDontSeeHtml('data-people-tab');

    $this->actingAs($this->user)
        ->getJson(route('galleries.faces.state', $this->gallery))
        ->assertForbidden();
});

it('renders the People tab without a query per person', function () {
    $gallery = Gallery::factory()->for($this->team)->shared()->create();

    foreach (range(1, 20) as $index) {
        $photo = Photo::factory()->for($gallery)->create(['status' => 'processed']);
        $person = GalleryPerson::factory()->for($gallery)->create(['position' => $index]);
        addPersonFace($gallery, $photo, $person);
    }

    Cache::flush();
    DB::flushQueryLog();
    DB::enableQueryLog();

    Livewire::actingAs($this->user)
        ->withQueryParams(['activeTab' => 'people'])
        ->test('pages::galleries.show', ['gallery' => $gallery])
        ->assertSee('Person 20');

    $ownerQueries = count(DB::getQueryLog());
    DB::disableQueryLog();

    Cache::flush();
    DB::flushQueryLog();
    DB::enableQueryLog();

    Livewire::withQueryParams(['activeTab' => 'people'])
        ->test('pages::shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug])
        ->assertSee('Person 20');

    $sharedQueries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($ownerQueries)->toBeLessThan(40)
        ->and($sharedQueries)->toBeLessThan(20);
});

it('restores valid selected people from the url and drops unknown ids', function () {
    $photo = Photo::factory()->for($this->gallery)->create();
    $ana = GalleryPerson::factory()->for($this->gallery)->create();
    $bob = GalleryPerson::factory()->for($this->gallery)->create(['position' => 2]);
    addPersonFace($this->gallery, $photo, $ana);
    addPersonFace($this->gallery, $photo, $bob);

    Livewire::actingAs($this->user)
        ->withQueryParams(['activeTab' => 'people', 'people' => [$ana->id, $bob->id, 9999]])
        ->test('pages::galleries.show', ['gallery' => $this->gallery])
        ->assertSet('activeTab', 'all')
        ->assertSet('personIds', [$ana->id, $bob->id]);
});

it('lets the owner rename, merge and remove faces through the editor', function () {
    $photoA = Photo::factory()->for($this->gallery)->create(['name' => 'a.jpg']);
    $photoB = Photo::factory()->for($this->gallery)->create(['name' => 'b.jpg']);
    $photoC = Photo::factory()->for($this->gallery)->create(['name' => 'c.jpg']);
    $ana = GalleryPerson::factory()->for($this->gallery)->create(['position' => 1]);
    $bob = GalleryPerson::factory()->for($this->gallery)->create(['position' => 2]);
    $faceA = addPersonFace($this->gallery, $photoA, $ana);
    $faceB = addPersonFace($this->gallery, $photoB, $ana);
    $faceC = addPersonFace($this->gallery, $photoC, $bob);

    $component = Livewire::actingAs($this->user)
        ->test('pages::galleries.show', ['gallery' => $this->gallery])
        ->call('openPersonEditor', $ana->id)
        ->assertSet('editingPersonId', $ana->id)
        ->set('personName', 'Ana María')
        ->call('savePerson')
        ->assertHasNoErrors();

    expect($ana->fresh()->name)->toBe('Ana María');

    $component->call('openPersonEditor', $bob->id)
        ->assertSeeHtml('data-merge-search')
        ->set('mergeSearch', 'no-existe')
        ->assertSee('No people match your search.')
        ->set('mergeSearch', '')
        ->assertSeeHtml('data-merge-target="'.$ana->id.'"')
        ->call('chooseMergeTarget', $ana->id)
        ->assertSet('mergePersonInto', $ana->id)
        ->assertSee('All faces and photos from')
        ->assertSeeHtml('data-merge-confirm')
        ->assertSeeHtml('wire:confirm')
        ->call('mergePerson')
        ->assertHasNoErrors();

    expect(GalleryPerson::where('gallery_id', $this->gallery->id)->count())->toBe(1)
        ->and($faceC->fresh()->person_id)->toBe($ana->id)
        ->and($ana->fresh()->name)->toBe('Ana María');

    $component->call('openPersonEditor', $ana->id)
        ->call('removePersonFace', $faceB->id);

    expect($faceB->fresh()->person_id)->toBeNull()
        ->and($faceB->fresh()->is_ignored)->toBeTrue()
        ->and($ana->faces()->count())->toBe(2);
});

it('lets the owner link a person to a client and keeps a custom name fallback', function () {
    $photo = Photo::factory()->for($this->gallery)->create(['name' => 'ana.jpg']);
    $person = GalleryPerson::factory()->for($this->gallery)->create(['name' => 'Ana', 'position' => 1]);
    addPersonFace($this->gallery, $photo, $person);
    $client = Customer::factory()->for($this->team)->create([
        'name' => 'Ana García',
        'email' => 'ana@example.com',
    ]);
    $foreignClient = Customer::factory()->create(['name' => 'Cliente ajeno']);

    $component = Livewire::actingAs($this->user)
        ->test('pages::galleries.show', ['gallery' => $this->gallery])
        ->call('showTab', 'people')
        ->call('openPersonEditor', $person->id)
        ->assertSet('personCustomerId', '')
        ->assertSeeHtml('data-person-client-field')
        ->set('personCustomerId', $client->id)
        ->call('savePerson')
        ->assertHasNoErrors();

    expect($component->instance()->customers->pluck('name')->all())->toContain('Ana García')
        ->and($person->fresh()->customer_id)->toBe($client->id)
        ->and($person->fresh()->name)->toBe('Ana')
        ->and($person->fresh()->displayName())->toBe('Ana García')
        ->and($client->people()->whereKey($person->id)->exists())->toBeTrue();
    $component->assertSee('Ana García');

    // Another team's client is rejected and does not overwrite the link.
    $component->call('openPersonEditor', $person->id)
        ->assertSet('personCustomerId', $client->id)
        ->set('personCustomerId', $foreignClient->id)
        ->call('savePerson')
        ->assertHasErrors('personCustomerId');

    expect($person->fresh()->customer_id)->toBe($client->id);

    // Unlink and save a custom name instead.
    $component->set('personCustomerId', '')
        ->set('personName', 'Ana María')
        ->call('savePerson')
        ->assertHasNoErrors();

    expect($person->fresh()->customer_id)->toBeNull()
        ->and($person->fresh()->name)->toBe('Ana María')
        ->and($person->fresh()->displayName())->toBe('Ana María');
    $component->assertSee('Ana María');

    // Deleting the client unlinks the person and falls back to the custom name.
    $component->call('openPersonEditor', $person->id)
        ->set('personCustomerId', $client->id)
        ->call('savePerson')
        ->assertHasNoErrors();

    $client->delete();

    expect($person->fresh()->customer_id)->toBeNull()
        ->and($person->fresh()->displayName())->toBe('Ana María');
});

it('keeps client assignment owner-only on the shared gallery', function () {
    $gallery = Gallery::factory()->for($this->team)->shared()->create([
        'share_clients_can_rename_people' => true,
    ]);
    $photo = Photo::factory()->for($gallery)->create(['status' => 'processed']);
    $client = Customer::factory()->for($this->team)->create(['name' => 'Ana García']);
    $linked = GalleryPerson::factory()->for($gallery)->create([
        'name' => null,
        'customer_id' => $client->id,
        'position' => 1,
    ]);
    $other = GalleryPerson::factory()->for($gallery)->create(['name' => 'Bob', 'position' => 2]);
    addPersonFace($gallery, $photo, $linked);
    addPersonFace($gallery, $photo, $other);

    $component = Livewire::withQueryParams(['activeTab' => 'people'])
        ->test('pages::shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug])
        ->assertSee('Ana García')
        ->assertDontSeeHtml('data-person-client-field')
        ->assertDontSeeHtml('data-person-edit="'.$linked->id.'"')
        ->assertSeeHtml('data-person-edit="'.$other->id.'"')
        ->call('openPersonRenamer', $linked->id)
        ->assertSet('renamingPersonId', null);

    $component->set('renamingPersonId', $linked->id)
        ->set('renamingPersonName', 'Nombre nuevo')
        ->call('saveClientPersonName')
        ->assertHasErrors('renamingPersonName');

    expect($linked->fresh()->customer_id)->toBe($client->id)
        ->and($linked->fresh()->name)->toBeNull()
        ->and($linked->fresh()->displayName())->toBe('Ana García');
});

it('keeps the next and previous photos inside the selected people set for the owner viewer', function () {
    $photoA = Photo::factory()->for($this->gallery)->create(['name' => 'a.jpg']);
    $photoB = Photo::factory()->for($this->gallery)->create(['name' => 'b.jpg']);
    $photoC = Photo::factory()->for($this->gallery)->create(['name' => 'c.jpg']);
    $ana = GalleryPerson::factory()->for($this->gallery)->create(['name' => 'Ana']);
    $bob = GalleryPerson::factory()->for($this->gallery)->create(['name' => 'Bob', 'position' => 2]);
    addPersonFace($this->gallery, $photoA, $ana);
    addPersonFace($this->gallery, $photoA, $bob);
    addPersonFace($this->gallery, $photoB, $ana);
    addPersonFace($this->gallery, $photoC, $ana);
    addPersonFace($this->gallery, $photoC, $bob);

    // With two selected faces, only photos containing both are neighbours.
    $component = Livewire::actingAs($this->user)
        ->withQueryParams(['navigatePeople' => 1, 'people' => [$ana->id, $bob->id]])
        ->test('pages::galleries.photos.show', ['photo' => $photoA])
        ->assertSet('next.id', $photoC->id)
        ->assertSet('previous', null);

    expect($component->instance()->currentIds->all())->toBe([$photoA->id, $photoC->id])
        ->and($component->instance()->galleryUrl)
        ->not->toContain('activeTab=people')
        ->toContain('people%5B0%5D='.$ana->id)
        ->toContain('people%5B1%5D='.$bob->id)
        ->toContain('#photo-'.$photoA->id);

    // The dock links are rendered as HTML: query separators must be escaped
    // exactly once, otherwise Livewire navigation breaks the second parameter.
    $component->assertSeeHtml(
        'people%5B0%5D='.$ana->id.'&amp;people%5B1%5D='.$bob->id
    )->assertDontSeeHtml('&amp;amp;');

    // A photo that does not contain every selected person has no neighbours
    // inside the filtered set.
    Livewire::actingAs($this->user)
        ->withQueryParams(['navigatePeople' => 1, 'people' => [$ana->id, $bob->id]])
        ->test('pages::galleries.photos.show', ['photo' => $photoB])
        ->assertSet('next', null)
        ->assertSet('previous', null);
});

it('lets clients rename people only when the share setting is enabled', function () {
    $gallery = Gallery::factory()->for($this->team)->shared()->create();
    $photo = Photo::factory()->for($gallery)->create(['status' => 'processed']);
    $ana = GalleryPerson::factory()->for($gallery)->create(['name' => 'Ana']);
    addPersonFace($gallery, $photo, $ana);

    // Off by default: no edit control and the server rejects the action.
    Livewire::withQueryParams(['activeTab' => 'people'])
        ->test('pages::shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug])
        ->assertDontSeeHtml('data-person-edit')
        ->call('openPersonRenamer', $ana->id)
        ->assertStatus(403);

    $gallery->update(['share_clients_can_rename_people' => true]);

    $component = Livewire::withQueryParams(['activeTab' => 'people'])
        ->test('pages::shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug])
        ->assertSeeHtml('data-person-edit="'.$ana->id.'"')
        ->assertSee('Rename person')
        ->call('openPersonRenamer', $ana->id)
        ->assertSet('renamingPersonId', $ana->id)
        ->assertSet('renamingPersonName', 'Ana')
        ->assertDispatched('modal:rename-person-open')
        ->set('renamingPersonName', '  María  ')
        ->call('saveClientPersonName')
        ->assertHasNoErrors()
        ->assertSet('renamingPersonId', null);

    expect($ana->fresh()->name)->toBe('María');

    // Clients can only rename: merge and face removal do not exist here.
    expect(method_exists($component->instance(), 'mergePerson'))->toBeFalse()
        ->and(method_exists($component->instance(), 'removePersonFace'))->toBeFalse();

    // Blank names are rejected and the persisted name stays unchanged.
    $component->call('openPersonRenamer', $ana->id)
        ->set('renamingPersonName', '   ')
        ->call('saveClientPersonName')
        ->assertHasErrors('renamingPersonName');

    expect($ana->fresh()->name)->toBe('María');

    // Turning the setting off immediately blocks client renames again.
    $gallery->update(['share_clients_can_rename_people' => false]);

    Livewire::withQueryParams(['activeTab' => 'people'])
        ->test('pages::shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug])
        ->assertDontSeeHtml('data-person-edit')
        ->call('saveClientPersonName')
        ->assertStatus(403);

    expect($ana->fresh()->name)->toBe('María');
});

it('rate limits repeated client renames in a shared gallery', function () {
    $gallery = Gallery::factory()->for($this->team)->shared()->create([
        'share_clients_can_rename_people' => true,
    ]);
    $photo = Photo::factory()->for($gallery)->create(['status' => 'processed']);
    $ana = GalleryPerson::factory()->for($gallery)->create(['name' => 'Ana']);
    addPersonFace($gallery, $photo, $ana);

    $key = 'share-person-rename:'.$gallery->id.':'.request()->ip();

    for ($attempt = 0; $attempt < 10; $attempt++) {
        RateLimiter::hit($key, 60);
    }

    Livewire::withQueryParams(['activeTab' => 'people'])
        ->test('pages::shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug])
        ->call('openPersonRenamer', $ana->id)
        ->set('renamingPersonName', 'Otra')
        ->call('saveClientPersonName')
        ->assertHasErrors('renamingPersonName');

    RateLimiter::clear($key);

    expect($ana->fresh()->name)->toBe('Ana');
});

it('shows the People tab and multi-selects faces in the shared client gallery', function () {
    $gallery = Gallery::factory()->for($this->team)->shared()->create();
    $photoA = Photo::factory()->for($gallery)->create(['name' => 'a.jpg']);
    $photoB = Photo::factory()->for($gallery)->create(['name' => 'b.jpg']);
    $photoC = Photo::factory()->for($gallery)->create(['name' => 'c.jpg']);
    $ana = GalleryPerson::factory()->for($gallery)->create(['name' => 'Ana']);
    $bob = GalleryPerson::factory()->for($gallery)->create(['name' => 'Bob', 'position' => 2]);
    addPersonFace($gallery, $photoA, $ana);
    addPersonFace($gallery, $photoB, $ana);
    addPersonFace($gallery, $photoC, $bob);

    $component = Livewire::test('pages::shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug])
        ->assertSeeHtml('data-people-tab')
        ->assertDontSeeHtml('data-people-strip')
        ->set('activeTab', 'people')
        ->assertSee('People')
        ->assertSee('Ana')
        ->assertSeeHtml('data-person-filter="'.$ana->id.'"')
        ->assertDontSeeHtml('data-person-edit')
        ->call('filterByPerson', $ana->id)
        ->assertSet('personIds', [$ana->id])
        ->assertSet('activeTab', 'all')
        ->assertSet('peoplePanelOpen', true);

    expect($component->instance()->filteredPhotoIds->all())->toBe([$photoA->id, $photoB->id]);
    expect($component->instance()->filteredPhotoCount)->toBe(2);
    expect(method_exists($component->instance(), 'openPersonEditor'))->toBeFalse();

    $component->call('filterByPerson', $bob->id);
    expect($component->instance()->filteredPhotoIds)->toBeEmpty();

    $component->call('clearPersonFilter');
    expect($component->instance()->filteredPhotoIds->count())->toBe(3);
});

it('orders people from most to fewest photo occurrences', function () {
    $one = GalleryPerson::factory()->for($this->gallery)->create(['name' => 'One', 'position' => 1]);
    $three = GalleryPerson::factory()->for($this->gallery)->create(['name' => 'Three', 'position' => 2]);
    $two = GalleryPerson::factory()->for($this->gallery)->create(['name' => 'Two', 'position' => 3]);

    foreach (range(1, 3) as $index) {
        $photo = Photo::factory()->for($this->gallery)->create(['name' => "three-{$index}.jpg"]);
        addPersonFace($this->gallery, $photo, $three);

        if ($index <= 2) {
            addPersonFace($this->gallery, $photo, $two);
        }

        if ($index === 1) {
            addPersonFace($this->gallery, $photo, $one);
        }
    }

    $ordered = app(GalleryPeopleService::class)
        ->peopleForGallery($this->gallery)
        ->map(fn (GalleryPerson $person) => $person->name)
        ->all();

    expect($ordered)->toBe(['Three', 'Two', 'One']);
});

it('hides the client People tab while the gallery has no people', function () {
    $gallery = Gallery::factory()->for($this->team)->shared()->create();
    Photo::factory()->for($gallery)->create(['status' => 'processed']);

    Livewire::test('pages::shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug])
        ->assertDontSeeHtml('data-people-tab')
        ->assertDontSeeHtml('data-people-strip');
});

it('keeps shared viewer navigation inside the selected people and returns to the People tab', function () {
    $gallery = Gallery::factory()->for($this->team)->shared()->create();
    $photoA = Photo::factory()->for($gallery)->create(['name' => 'a.jpg']);
    $photoB = Photo::factory()->for($gallery)->create(['name' => 'b.jpg']);
    $photoC = Photo::factory()->for($gallery)->create(['name' => 'c.jpg']);
    $ana = GalleryPerson::factory()->for($gallery)->create(['name' => 'Ana']);
    $bob = GalleryPerson::factory()->for($gallery)->create(['name' => 'Bob', 'position' => 2]);
    addPersonFace($gallery, $photoA, $ana);
    addPersonFace($gallery, $photoA, $bob);
    addPersonFace($gallery, $photoB, $ana);
    addPersonFace($gallery, $photoC, $ana);
    addPersonFace($gallery, $photoC, $bob);

    $component = Livewire::withQueryParams(['navigatePeople' => 1, 'people' => [$ana->id, $bob->id]])
        ->test('pages::shares.photos.show', ['gallery' => $gallery, 'photo' => $photoA])
        ->assertSet('navigatePeople', false)
        ->assertSet('personIds', [$ana->id, $bob->id])
        ->assertSet('next.id', $photoC->id)
        ->assertSet('previous', null);

    expect($component->instance()->currentIds->all())->toBe([$photoA->id, $photoC->id])
        ->and($component->instance()->galleryUrl)
        ->not->toContain('activeTab=people')
        ->toContain('people%5B0%5D='.$ana->id)
        ->toContain('people%5B1%5D='.$bob->id)
        ->toContain('#photo-'.$photoA->id);

    Livewire::withQueryParams(['navigatePeople' => 1, 'people' => [$ana->id, $bob->id]])
        ->test('pages::shares.photos.show', ['gallery' => $gallery, 'photo' => $photoB])
        ->assertSet('next', null)
        ->assertSet('previous', null);
});
