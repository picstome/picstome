<?php

use App\Models\Gallery;
use App\Models\GalleryPerson;
use App\Models\Photo;
use App\Models\PhotoFace;
use App\Models\Photoshoot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

use function Pest\Laravel\withoutDefer;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['picstome.faces_feature_admin_only' => false]);

    withoutDefer();

    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;
});

test('the photographer gallery refreshes when the watcher detects a new photo', function () {
    $gallery = Gallery::factory()->for($this->team)->create();

    $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery]);

    expect($component->html())->toContain('wire:poll.5s');

    $photo = Photo::factory()->for($gallery)->create();

    $component->call('refreshPhotos');

    expect($component->allPhotos->contains($photo))->toBeTrue();
});

test('owner gallery renders a bounded page and loads more photos on demand', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    Photo::factory()->count(65)->for($gallery)->create(['status' => 'processed']);

    $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery]);

    expect($component->allPhotos)->toHaveCount(36)
        ->and(substr_count($component->html(), 'data-photo-id='))->toBe(36)
        ->and($component->html())->toContain('x-on:scroll.window.throttle.150ms')
        ->and($component->html())->not->toContain('wire:name="photo-item"');

    $component->call('loadMore', 'all');

    expect($component->allPhotos)->toHaveCount(65);
});

test('owner gallery reveals the photo referenced by the viewer back link', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    Photo::factory()->count(65)->for($gallery)->sequence(fn ($sequence) => [
        'name' => 'photo-'.($sequence->index + 1).'.jpg',
    ])->create(['status' => 'processed']);

    $target = $gallery->photos()->where('name', 'photo-65.jpg')->firstOrFail();

    $component = Livewire::actingAs($this->user)
        ->withQueryParams(['photo' => $target->id])
        ->test('pages::galleries.show', ['gallery' => $gallery]);

    expect($component->allPhotos)->toHaveCount(65)
        ->and($component->allPhotos->contains($target))->toBeTrue()
        ->and($component->get('allPhotoLimit'))->toBe(72);
});

test('owner gallery reveals a favorited photo referenced by the viewer back link', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    Photo::factory()->count(65)->for($gallery)->favorited()->sequence(fn ($sequence) => [
        'name' => 'photo-'.($sequence->index + 1).'.jpg',
    ])->create(['status' => 'processed']);

    $target = $gallery->photos()->where('name', 'photo-65.jpg')->firstOrFail();

    $component = Livewire::actingAs($this->user)
        ->withQueryParams(['activeTab' => 'favorited', 'photo' => $target->id])
        ->test('pages::galleries.show', ['gallery' => $gallery]);

    expect($component->get('activeTab'))->toBe('all')
        ->and($component->get('favoritesOnly'))->toBeTrue()
        ->and($component->allPhotos)->toHaveCount(65)
        ->and($component->allPhotos->contains($target))->toBeTrue()
        ->and($component->get('allPhotoLimit'))->toBe(72);
});

test('going back from a photo beyond the first page scrolls to it', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    Photo::factory()->count(65)->for($gallery)->sequence(fn ($sequence) => [
        'name' => 'photo-'.($sequence->index + 1).'.jpg',
    ])->create(['status' => 'processed']);

    $target = $gallery->photos()->where('name', 'photo-65.jpg')->firstOrFail();

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id.'/photos/'.$target->id);

    waitForBrowserValue($page, <<<'JS'
        return document.querySelector('[data-photo-back]') ? 1 : null;
    JS, 10000);

    $page->click('[data-photo-back]');
    waitForPhotoCardCount($page, 65);

    $scrolled = waitForBrowserValue($page, <<<JS
        const el = document.querySelector('#photo-{$target->id}');
        if (! el) return null;
        const rect = el.getBoundingClientRect();

        return rect.top >= 0 && rect.top < window.innerHeight && window.scrollY > 0 ? 1 : null;
    JS, 10000);

    expect($scrolled)->toBe(1);

    $page->assertNoJavaScriptErrors();

    expect($page->script('window.location.hash'))->toBe('#photo-'.$target->id)
        ->and($page->script("document.querySelectorAll('[data-photo-card]').length"))->toBe(65)
        ->and($page->script("(() => { const el = document.querySelector('#photo-{$target->id}'); if (! el) return false; const rect = el.getBoundingClientRect(); return rect.top >= 0 && rect.top < window.innerHeight; })()"))->toBeTrue()
        ->and($page->script('window.scrollY'))->toBeGreaterThan(0);
})->group('browser');

test('owner gallery loads the next batch automatically near the bottom', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    Photo::factory()->count(65)->for($gallery)->create(['status' => 'processed']);

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);
    waitForAlpine($page, '[role=tablist] button');

    $page->assertNoJavaScriptErrors();

    $initial = waitForBrowserValue($page, <<<'JS'
        return document.querySelectorAll('[data-photo-card]').length === 36 ? 1 : null;
    JS, 15000);

    expect($initial)->toBe(1);

    $page->script('window.scrollTo(0, document.body.scrollHeight)');

    $loaded = waitForBrowserValue($page, <<<'JS'
        return document.querySelectorAll('[data-photo-card]').length === 65 ? 1 : null;
    JS, 20000);

    expect($loaded)->toBe(1);
})->group('browser');

test('owner gallery loads the next batch inside the People tab', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    Photo::factory()->count(40)->for($gallery)->create(['status' => 'processed']);

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id.'?activeTab=people');
    waitForAlpine($page, '[data-people-tab]');

    $initial = waitForBrowserValue($page, <<<'JS'
        const panel = Array.from(document.querySelectorAll('[data-gallery-panel]'))
            .find((element) => getComputedStyle(element).display !== 'none');

        return panel?.querySelectorAll('[data-photo-card]').length === 36 ? 1 : null;
    JS, 15000);

    expect($initial)->toBe(1);

    $page->script('window.scrollTo(0, document.body.scrollHeight)');

    $loaded = waitForBrowserValue($page, <<<'JS'
        const panel = Array.from(document.querySelectorAll('[data-gallery-panel]'))
            .find((element) => getComputedStyle(element).display !== 'none');
        const count = panel?.querySelectorAll('[data-photo-card]').length ?? 0;

        return count === 40 ? 1 : null;
    JS, 20000);

    expect($loaded)->toBe(1);

    $page->assertNoJavaScriptErrors();
})->group('browser');

test('scrolling up while the next photo batch loads is not undone', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    Photo::factory()->count(65)->for($gallery)->create(['status' => 'processed']);

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);
    waitForAlpine($page, '[role=tablist] button');

    $ready = waitForBrowserValue($page, <<<'JS'
        return document.querySelectorAll('[data-photo-card]').length === 36
            && document.querySelector('[data-auto-load-more]') ? 1 : null;
    JS, 15000);

    expect($ready)->toBe(1);

    $result = $page->script(<<<'JS'
        (() => {
            const loader = document.querySelector('[data-auto-load-more]');
            const maxScroll = document.documentElement.scrollHeight - window.innerHeight;
            const scrollPosition = Math.min(maxScroll, 600);
            window.scrollTo(0, scrollPosition);

            window.Alpine.$data(loader).load();

            // Scroll partway back up while the request is still in flight.
            const target = Math.max(0, scrollPosition - 200);
            window.scrollTo(0, target);

            return { scrollPosition, target };
        })()
    JS);

    waitForPhotoCardCount($page, 65);
    $page->wait(0.5);

    $finalScroll = $page->script('window.scrollY');

    expect($result['scrollPosition'])->toBeGreaterThan(250)
        ->and($finalScroll)->toBeLessThanOrEqual($result['target'] + 5)
        ->and($finalScroll)->toBeGreaterThanOrEqual($result['target'] - 5);

    $page->assertNoJavaScriptErrors();
})->group('browser');

test('owner can switch between photos and download tabs', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    Photo::factory()->for($gallery)->create(['status' => 'processed']);

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);
    waitForAlpine($page, '[role=tablist] button');

    $page->click('[data-download-tab]');

    $downloaded = waitForBrowserValue($page, <<<'JS'
        return document.body.innerText.includes('Download gallery') ? 1 : null;
    JS, 30000);

    expect($downloaded)->toBe(1);

    $page->click('[role=tablist] button[aria-label="Photos"]');

    $photos = waitForBrowserValue($page, <<<'JS'
        return document.querySelectorAll('[data-photo-card]').length === 1 ? 1 : null;
    JS, 30000);

    expect($photos)->toBe(1);
})->group('browser');

it('moves files selected in the add files modal to the upload dock', function () {
    Storage::fake('s3');

    $gallery = Gallery::factory()->for($this->team)->create();

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);

    waitForAlpineRoot($page, '[x-data="galleryDrop"]');

    waitForBrowserValue($page, <<<'JS'
        return window.PicstomeUploads ? 1 : null;
    JS, 10000);

    $page->click('[data-test="open-add-files"]');

    // The browser runs on a remote Playwright server, so local file paths
    // cannot be attached. Dispatch a real File through the input instead.
    $page->script(<<<'JS'
        const input = document.querySelector('#add-photos-uploader input[type=file]');
        const file = new File([new Uint8Array(200 * 1024)], 'modal.jpg', { type: 'image/jpeg' });
        const data = new DataTransfer();
        data.items.add(file);
        input.files = data.files;
        input.dispatchEvent(new Event('change', { bubbles: true }));
    JS);

    waitForBrowserValue($page, <<<'JS'
        return window.PicstomeUploads.entries.length > 0 ? 1 : null;
    JS, 10000);

    $page->assertVisible('@upload-dock')
        ->assertSee('modal.jpg')
        ->assertNoJavascriptErrors();
})->group('browser');

it('shows files dropped anywhere in the gallery in the upload dock', function () {
    Storage::fake('s3');

    $gallery = Gallery::factory()->for($this->team)->create();

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);

    waitForAlpineRoot($page, '[x-data="galleryDrop"]');

    $page->script(<<<'JS'
        const file = new File([new Uint8Array(64 * 1024)], 'drop.jpg', { type: 'image/jpeg' });
        const data = new DataTransfer();
        data.items.add(file);
        const event = new Event('drop', { bubbles: true, cancelable: true });
        Object.defineProperty(event, 'dataTransfer', { value: data });
        window.dispatchEvent(event);
    JS);

    waitForBrowserValue($page, <<<'JS'
        return window.PicstomeUploads.entries.length === 1 ? 1 : null;
    JS, 10000);

    $page->assertVisible('@upload-dock')
        ->assertSee('drop.jpg')
        ->assertNoJavascriptErrors();

    $page->click('@upload-dock-minimize');

    waitForBrowserValue($page, <<<'JS'
        const chip = document.querySelector('[data-test=upload-dock-chip]');

        return chip && getComputedStyle(chip).display !== 'none' ? 1 : null;
    JS, 10000);

    $page->assertVisible('@upload-dock-chip')->assertNoJavascriptErrors();

    $page->click('@upload-dock-chip');

    waitForBrowserValue($page, <<<'JS'
        const dock = document.querySelector('[data-test=upload-dock]');

        return dock && getComputedStyle(dock).display !== 'none' ? 1 : null;
    JS, 10000);

    $page->assertVisible('@upload-dock')->assertNoJavascriptErrors();
})->group('browser');

it('keeps the upload dock alive across in-app navigation', function () {
    Storage::fake('s3');

    $gallery = Gallery::factory()->for($this->team)->create();

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);

    waitForAlpineRoot($page, '[x-data="galleryDrop"]');

    $page->script(<<<'JS'
        const file = new File([new Uint8Array(2 * 1024 * 1024)], 'navigation.jpg', { type: 'image/jpeg' });
        const data = new DataTransfer();
        data.items.add(file);
        const event = new Event('drop', { bubbles: true, cancelable: true });
        Object.defineProperty(event, 'dataTransfer', { value: data });
        window.dispatchEvent(event);
    JS);

    waitForBrowserValue($page, <<<'JS'
        return window.PicstomeUploads.entries.length === 1 ? 1 : null;
    JS, 10000);

    $page->click('nav[aria-label="Sidebar"] a[href="'.route('dashboard').'"]');

    $entryCount = waitForBrowserValue($page, <<<'JS'
        return window.PicstomeUploads.entries.length === 1 ? 1 : null;
    JS, 15000);

    $dockVisible = waitForBrowserValue($page, <<<'JS'
        const dock = document.querySelector('[data-test=upload-dock]');

        return dock && getComputedStyle(dock).display !== 'none' ? 1 : null;
    JS, 15000);

    expect($entryCount)->toBe(1)
        ->and($dockVisible)->toBe(1);

    $page->assertSee('navigation.jpg')
        ->assertNoJavascriptErrors();
})->group('browser');

it('asks before closing the dock while files are still pending', function () {
    Storage::fake('s3');

    $gallery = Gallery::factory()->for($this->team)->create(['name' => 'Just a Gallery']);

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);

    waitForAlpineRoot($page, '[x-data="galleryDrop"]');

    $page->script(<<<'JS'
        const store = window.PicstomeUploads;
        const galleryId = String(document.querySelector('[data-gallery-id]').dataset.galleryId);

        store.entries.push({
            id: 8001,
            name: 'pending.jpg',
            size: 1024,
            galleryId,
            progress: 40,
            status: 'uploading',
            error: null,
            photoId: null,
            photoStatus: null,
            conflictAction: null,
            previewUrl: null,
        });
        store.open = true;
        store.collapsed = false;
    JS);

    $page->click('@upload-dock-close');

    $prompt = waitForBrowserValue($page, <<<'JS'
        const prompt = document.querySelector('[data-test=upload-close-prompt]');

        return prompt && getComputedStyle(prompt).display !== 'none' ? 1 : null;
    JS, 10000);

    expect($prompt)->toBe(1);

    $page->assertVisible('@upload-close-prompt')
        ->assertSee('1 photo left, if you close it will stop uploading')
        ->assertSee('Stop and close')
        ->assertNoJavascriptErrors();

    $page->click('Stop and close');

    $closed = waitForBrowserValue($page, <<<'JS'
        const dock = document.querySelector('[data-test=upload-dock]');
        const prompt = document.querySelector('[data-test=upload-close-prompt]');

        return window.PicstomeUploads.entries.length === 0
            && dock && getComputedStyle(dock).display === 'none'
            && prompt && getComputedStyle(prompt).display === 'none'
            ? 1
            : null;
    JS, 10000);

    expect($closed)->toBe(1);

    $page->assertNoJavascriptErrors();
})->group('browser');

it('retries every failed upload from the dock', function () {
    Storage::fake('s3');

    expect(config('picstome.upload_extensions'))->toContain('jpg');

    $gallery = Gallery::factory()->for($this->team)->create();

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);

    waitForAlpineRoot($page, '[x-data="galleryDrop"]');

    // Uploading to a gallery that does not exist fails both files, so the dock
    // can offer a single "Retry all" for the whole batch.
    $page->script(<<<'JS'
        const canvas = document.createElement('canvas');
        canvas.width = 4;
        canvas.height = 4;

        const context = canvas.getContext('2d');
        context.fillStyle = '#c00';
        context.fillRect(0, 0, 4, 4);

        canvas.toBlob((blob) => {
            window.PicstomeUploads.enqueue(
                [
                    new File([blob], 'one.jpg', { type: 'image/jpeg' }),
                    new File([blob], 'two.jpg', { type: 'image/jpeg' }),
                ],
                { galleryId: '999999999', galleryName: 'Missing' },
            );
        }, 'image/jpeg');
    JS);

    $retryable = waitForBrowserValue($page, <<<'JS'
        return window.PicstomeUploads.retryableCount === 2 ? 1 : null;
    JS, 15000);

    expect($retryable)->toBe(1);

    $page->assertVisible('@upload-dock-failed')
        ->assertSee('2 files could not be uploaded.')
        ->assertSee('Retry all');

    // The Pest Browser HTTP server does not parse multipart bodies
    // (`LaravelHttpServer` has `@TODO files...`), so a real upload can never
    // complete from the browser. Stub the network to exercise the retry path.
    $page->script(<<<'JS'
        if (! window.__xhrStubbed) {
            window.__xhrStubbed = true;

            let nextPhotoId = 0;

            window.XMLHttpRequest = class {
                constructor() {
                    this.upload = { addEventListener() {} };
                    this.listeners = {};
                    this.status = 0;
                    this.responseText = '';
                    this.url = '';
                }

                open(method, url) {
                    this.url = String(url);
                }

                setRequestHeader() {}

                getResponseHeader() {
                    return null;
                }

                addEventListener(type, callback) {
                    (this.listeners[type] ||= []).push(callback);
                }

                abort() {}

                send() {
                    const sign = this.url.endsWith('/uploads/sign');

                    window.setTimeout(() => {
                        this.status = 200;
                        this.responseText = JSON.stringify(
                            sign ? { direct: false } : { photo_id: ++nextPhotoId, status: 'processed' },
                        );

                        (this.listeners.load || []).forEach((callback) => callback());
                    }, 0);
                }
            };
        }
    JS);

    $page->click('@upload-dock-retry-all');

    $retried = waitForBrowserValue($page, <<<'JS'
        return window.PicstomeUploads.entries.every((entry) => entry.photoId !== null)
            && window.PicstomeUploads.retryableCount === 0
            ? 1
            : null;
    JS, 15000);

    expect($retried)->toBe(1);

    $page->assertNoJavascriptErrors();
})->group('browser');

it('retries the sign request after a transient server error', function () {
    Storage::fake('s3');

    $gallery = Gallery::factory()->for($this->team)->create();

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);

    waitForAlpineRoot($page, '[x-data="galleryDrop"]');

    // The real check request fails because the gallery does not exist, so the
    // dock can offer "Retry all" for the batch.
    $page->script(<<<'JS'
        const canvas = document.createElement('canvas');
        canvas.width = 4;
        canvas.height = 4;

        const context = canvas.getContext('2d');
        context.fillStyle = '#c00';
        context.fillRect(0, 0, 4, 4);

        canvas.toBlob((blob) => {
            window.PicstomeUploads.enqueue(
                [new File([blob], 'one.jpg', { type: 'image/jpeg' })],
                { galleryId: '999999999', galleryName: 'Missing' },
            );
        }, 'image/jpeg');
    JS);

    $retryable = waitForBrowserValue($page, <<<'JS'
        return window.PicstomeUploads.retryableCount === 1 ? 1 : null;
    JS, 15000);

    expect($retryable)->toBe(1);

    // A 500 on the first sign is what a transient database deadlock produced
    // in production. The uploader must retry it instead of failing the file.
    $page->script(<<<'JS'
        (() => {
            window.__signCalls = 0;
            window.__signUploadIds = [];

            window.XMLHttpRequest = class {
                constructor() {
                    this.upload = { addEventListener() {} };
                    this.listeners = {};
                    this.status = 0;
                    this.responseText = '';
                    this.url = '';
                }

                open(method, url) {
                    this.url = String(url);
                }

                setRequestHeader() {}

                getResponseHeader() {
                    return null;
                }

                addEventListener(type, callback) {
                    (this.listeners[type] ||= []).push(callback);
                }

                abort() {}

                send(body) {
                    const sign = this.url.endsWith('/uploads/sign');

                    window.setTimeout(() => {
                        if (sign) {
                            window.__signCalls++;

                            try {
                                window.__signUploadIds.push(JSON.parse(body).upload_id ?? null);
                            } catch (error) {
                                window.__signUploadIds.push(null);
                            }
                        }

                        if (sign && window.__signCalls === 1) {
                            this.status = 500;
                            this.responseText = JSON.stringify({ message: 'Server Error' });
                        } else {
                            this.status = 200;
                            this.responseText = JSON.stringify(
                                sign ? { direct: false } : { photo_id: 1, status: 'processed' },
                            );
                        }

                        (this.listeners.load || []).forEach((callback) => callback());
                    }, 0);
                }
            };

            return true;
        })();
    JS);

    $page->click('@upload-dock-retry-all');

    $completed = waitForBrowserValue($page, <<<'JS'
        return window.__signCalls >= 2
            && window.PicstomeUploads.entries.every((entry) => entry.photoId !== null)
            && window.PicstomeUploads.retryableCount === 0
            ? 1
            : null;
    JS, 15000);

    expect($completed)->toBe(1);

    $uploadIds = $page->script('window.__signUploadIds');

    expect($uploadIds)->toHaveCount(2)
        ->and($uploadIds[0])->not->toBeNull()
        ->and($uploadIds[0])->toBe($uploadIds[1]);

    $page->assertNoJavascriptErrors();
})->group('browser');

/**
 * A photo that already reached the server is only failed in processing. The
 * dock must not offer to send the same bytes again, or the user ends up with
 * two copies of every photo after pressing "Retry all".
 */
it('does not offer to retry photos that already reached the server', function () {
    Storage::fake('s3');

    $gallery = Gallery::factory()->for($this->team)->create();

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);

    waitForAlpineRoot($page, '[x-data="galleryDrop"]');

    $page->script(<<<'JS'
        const store = window.PicstomeUploads;
        const galleryId = String(document.querySelector('[data-gallery-id]').dataset.galleryId);

        store.entries.push({
            id: 8101,
            name: 'stored.jpg',
            size: 1024,
            galleryId,
            progress: 100,
            status: 'failed',
            error: 'Processing failed',
            photoId: 4242,
            photoStatus: 'failed',
            conflictAction: null,
            previewUrl: null,
            autoRetries: 0,
        });
        store.open = true;
        store.collapsed = false;
    JS);

    $ready = waitForBrowserValue($page, <<<'JS'
        return document.body.innerText.includes('Processing failed') ? 1 : null;
    JS, 10000);

    expect($ready)->toBe(1);

    expect($page->script('window.PicstomeUploads.retryableCount'))->toBe(0);

    $page->assertDontSee('Retry all')
        ->assertNoJavascriptErrors();
})->group('browser');

it('shows the uploaded summary with a link to the gallery', function () {
    Storage::fake('s3');

    $gallery = Gallery::factory()->for($this->team)->create(['name' => 'Just a Gallery']);

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);

    waitForAlpineRoot($page, '[x-data="galleryDrop"]');

    $page->script(<<<'JS'
        const store = window.PicstomeUploads;
        const galleryId = String(document.querySelector('[data-gallery-id]').dataset.galleryId);

        store.galleries[galleryId] = { name: 'Just a Gallery', url: '/galleries/' + galleryId };
        store.entries.push({
            id: 8002,
            name: 'ready.jpg',
            size: 1024,
            galleryId,
            progress: 100,
            status: 'processed',
            error: null,
            photoId: 123,
            photoStatus: 'processed',
            conflictAction: null,
            previewUrl: null,
        });
        store.completedAt = Date.now();
        store.open = true;
        store.collapsed = false;
    JS);

    $summary = waitForBrowserValue($page, <<<'JS'
        const dock = document.querySelector('[data-test=upload-dock]');

        return dock
            && getComputedStyle(dock).display !== 'none'
            && document.body.innerText.includes('View gallery')
            ? 1
            : null;
    JS, 10000);

    expect($summary)->toBe(1);

    $page->assertVisible('@upload-dock')
        ->assertSee('1 photo uploaded to the gallery Just a Gallery')
        ->assertSee('View gallery')
        ->assertNoJavascriptErrors();

    $page->click('@upload-dock-dismiss');

    $dismissed = waitForBrowserValue($page, <<<'JS'
        const dock = document.querySelector('[data-test=upload-dock]');

        return dock && getComputedStyle(dock).display === 'none' ? 1 : null;
    JS, 10000);

    expect($dismissed)->toBe(1);

    $page->assertNoJavascriptErrors();
})->group('browser');

test('editing a gallery searches the photoshoot list instead of scrolling it', function () {
    Photoshoot::factory()->for($this->team)->count(6)->create();
    Photoshoot::factory()->for($this->team)->create(['name' => 'Boda de Ana y Luis']);

    $gallery = Gallery::factory()->for($this->team)->create();

    // The tab bar only renders when the gallery has photos, and it is the
    // readiness signal used to wait for Alpine.
    Photo::factory()->for($gallery)->create(['status' => 'processed']);

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);

    waitForAlpine($page, '[role=tablist] button');

    $page->click('[data-test="open-manage"]');

    waitForBrowserValue($page, <<<'JS'
        const button = document.querySelector('#gallery-edit-form [dusk="tallstackui_select_open_close"]');

        return button && button.offsetParent !== null ? 1 : null;
    JS, 15000);

    $page->click('[dusk="tallstackui_select_open_close"]:visible')
        ->fill('[dusk="tallstackui_select_search_input"]:visible', 'boda')
        ->wait(0.6);

    $matches = waitForBrowserValue($page, <<<'JS'
        const items = Array.from(document.querySelectorAll('[dusk="tallstackui_select_options"] li'))
            .map((item) => item.innerText.trim())
            .filter((text) => text !== '');

        return items.length === 1 && items[0].includes('Boda de Ana y Luis') ? items : null;
    JS, 10000);

    expect($matches)->toHaveCount(1);

    $page->assertNoJavascriptErrors();
})->group('browser');

test('the gallery header starts directly inside the app padding and only shows the back link on mobile', function () {
    $gallery = Gallery::factory()->for($this->team)->create();

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);
    $page->resize(1280, 800);

    $offset = waitForBrowserValue($page, <<<'JS'
        const main = document.querySelector('main')
        const header = main?.querySelector('header')

        if (! main || ! header) return null

        return {
            top: Math.round(header.getBoundingClientRect().top - main.getBoundingClientRect().top),
            padding: parseFloat(getComputedStyle(main).paddingTop),
        }
    JS, 10000);

    expect($offset['top'])->toEqual((int) $offset['padding']);

    // On desktop the sidebar already marks the current section, so the back
    // link would only repeat the same destination.
    $desktopBackHidden = waitForBrowserValue($page, <<<'JS'
        const back = document.querySelector('[data-page-header-back]')

        return back && back.offsetParent === null ? 1 : null;
    JS, 10000);

    expect($desktopBackHidden)->toBe(1);

    $page->resize(375, 800);

    $mobileBackVisible = waitForBrowserValue($page, <<<'JS'
        const back = document.querySelector('[data-page-header-back]')

        return back && back.offsetParent !== null ? 1 : null;
    JS, 10000);

    expect($mobileBackVisible)->toBe(1);
})->group('browser');

test('face analysis assets stay lazy and uploads are blocked while a scan is unfinished', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    Photo::factory()->for($gallery)->create(['status' => 'processed']);

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);

    $initial = waitForBrowserValue($page, <<<'JS'
        if (! window.PicstomeUploadsConfig || ! window.PicstomeFacesConfig) return null;
        if (! window.PicstomeUploads) return null;

        return {
            facesLoaded: Boolean(window.PicstomeFaces),
            loader: typeof window.loadPicstomeFaces,
            scanImageSize: window.PicstomeFacesConfig.scanImageSize ?? null,
            mountChildren: document.querySelector('#face-scan-mount')?.children.length ?? -1,
            dock: document.querySelectorAll('[data-test="face-scan-dock"]').length,
            strip: document.querySelectorAll('[data-people-strip]').length,
        };
    JS, 10000);

    expect($initial['facesLoaded'])->toBeFalse()
        ->and($initial['loader'])->toBe('function')
        ->and($initial['scanImageSize'])->toBe(1600)
        ->and($initial['mountChildren'])->toBe(0)
        ->and($initial['dock'])->toBe(0)
        ->and($initial['strip'])->toBe(0);

    // The detection strip only exists inside the People tab.
    $page->click('[data-people-tab]');

    $tab = waitForBrowserValue($page, <<<'JS'
        if (! document.querySelector('[data-gallery-people]')?.offsetParent) return null;
        if (! document.querySelector('[data-test="detect-people-button"]')) return null;

        return { ready: true };
    JS, 10000);

    expect($tab['ready'])->toBeTrue();

    $blocked = waitForBrowserValue($page, <<<JS
        const uploads = window.Alpine.store('uploads');
        uploads.faceScanBusy = true;
        uploads.faceScanGalleryId = '{$gallery->id}';

        const transfer = new DataTransfer();
        transfer.items.add(new File(['x'], 'blocked.jpg', { type: 'image/jpeg' }));
        const before = window.PicstomeUploads.entries.length;
        window.PicstomeUploads.enqueue(transfer.files, { galleryId: '{$gallery->id}', galleryName: 'Test' });

        return { before, after: window.PicstomeUploads.entries.length };
    JS, 10000);

    expect($blocked['after'])->toBe($blocked['before']);

    // Conversely, an active upload disables the People tab scan button.
    $disabled = waitForBrowserValue($page, <<<JS
        window.Alpine.store('uploads').faceScanBusy = false;
        window.Alpine.store('uploads').entries.push({ id: 9001, status: 'uploading', progress: 10, size: 100, galleryId: {$gallery->id}, name: 'x.jpg' });

        return new Promise((resolve) => {
            queueMicrotask(() => resolve({
                disabled: document.querySelector('[data-test="detect-people-button"]')?.disabled === true,
            }));
        });
    JS, 10000);

    expect($disabled['disabled'])->toBeTrue();

    $page->assertNoJavascriptErrors();
})->group('browser');

test('face scan ETA uses recent progress instead of total scan time', function () {
    $gallery = Gallery::factory()->for($this->team)->create();

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);

    $result = waitForBrowserValue($page, <<<'JS'
        return (async () => {
            const manifest = await fetch('/build/manifest.json').then((response) => response.json());
            const entry = manifest['resources/js/faces.js'];
            if (! entry) return null;

            const path = typeof entry === 'string' ? entry : entry.file;
            await import('/build/' + path);

            const store = window.Alpine.store('facescan');
            const now = performance.now();

            store.phase = 'analyzing';
            store.serverState = { total: 200, resolved: 150, failed: 0, unassigned_faces: 0, people_count: 0, has_faces: false };
            store.localProcessed = 0;
            store.rateSamples = [
                { at: now - 50000, resolved: 100 },
                { at: now - 25000, resolved: 150 },
            ];

            const eta = store.etaLabel;
            const percent = store.percent;

            store.rateSamples = [{ at: now - 120000, resolved: 100 }];
            store.serverState = { ...store.serverState, resolved: 160 };
            store.recordProgress();

            return {
                eta,
                percent,
                samplesAfterGap: store.rateSamples.length,
                etaAfterGap: store.etaLabel,
            };
        })();
    JS, 10000);

    expect($result['percent'])->toBe(75)
        ->and($result['eta'])->toBe('~25s remaining')
        ->and($result['samplesAfterGap'])->toBe(1)
        ->and($result['etaAfterGap'])->toBe('');

    $page->assertNoJavascriptErrors();
})->group('browser');

test('the owner multi-selects faces in the People tab and filters the photo grid', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    $photoA = Photo::factory()->for($gallery)->create(['name' => 'ana.jpg', 'status' => 'processed']);
    $photoB = Photo::factory()->for($gallery)->create(['name' => 'other.jpg', 'status' => 'processed']);
    $photoBoth = Photo::factory()->for($gallery)->create(['name' => 'both.jpg', 'status' => 'processed']);
    $ana = GalleryPerson::factory()->for($gallery)->create(['name' => 'Ana']);
    $bob = GalleryPerson::factory()->for($gallery)->create(['name' => 'Bob', 'position' => 2]);
    PhotoFace::factory()->for($photoA)->create(['gallery_id' => $gallery->id, 'person_id' => $ana->id]);
    PhotoFace::factory()->for($photoB)->create(['gallery_id' => $gallery->id, 'person_id' => $bob->id]);
    PhotoFace::factory()->for($photoBoth)->create(['gallery_id' => $gallery->id, 'person_id' => $ana->id]);
    PhotoFace::factory()->for($photoBoth)->create(['gallery_id' => $gallery->id, 'person_id' => $bob->id]);

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);

    $page->click('[data-people-tab]');

    $page->assertSee('Ana')
        ->assertSee('Bob');

    $page->click('[data-person-filter="'.$ana->id.'"]');

    $first = waitForBrowserValue($page, <<<JS
        const raw = document.querySelector('[data-people-strip]')?.closest('[data-gallery-panel]');
        const cards = raw ? raw.querySelectorAll('[data-photo-card]') : [];

        if (cards.length !== 2) return null;

        return {
            cards: cards.length,
            url: decodeURIComponent(window.location.search),
            ana: document.querySelector('[data-person-filter="{$ana->id}"]')?.getAttribute('aria-pressed'),
            summary: document.querySelector('[data-people-summary]')?.textContent.replace(/\s+/g, ' ').trim(),
        };
    JS, 10000);

    expect($first['cards'])->toBe(2)
        ->and($first['url'])->toContain('people[0]='.$ana->id)
        ->and($first['ana'])->toBe('true')
        ->and($first['summary'])->toContain('2 photos found with: Ana');

    $page->click('[data-person-filter="'.$bob->id.'"]');

    $both = waitForBrowserValue($page, <<<JS
        const raw = document.querySelector('[data-people-strip]')?.closest('[data-gallery-panel]');
        const cards = raw ? raw.querySelectorAll('[data-photo-card]') : [];

        if (cards.length !== 1) return null;

        return {
            cards: cards.length,
            url: decodeURIComponent(window.location.search),
            bob: document.querySelector('[data-person-filter="{$bob->id}"]')?.getAttribute('aria-pressed'),
            summary: document.querySelector('[data-people-summary]')?.textContent.replace(/\s+/g, ' ').trim(),
        };
    JS, 10000);

    expect($both['cards'])->toBe(1)
        ->and($both['url'])->toContain('people[0]='.$ana->id)
        ->and($both['url'])->toContain('people[1]='.$bob->id)
        ->and($both['bob'])->toBe('true')
        ->and($both['summary'])->toContain('1 photo found with: Ana, Bob');

    $page->click('[data-person-filter="all"]');

    $cleared = waitForBrowserValue($page, <<<'JS'
        const raw = document.querySelector('[data-people-strip]')?.closest('[data-gallery-panel]');
        const cards = raw ? raw.querySelectorAll('[data-photo-card]') : [];

        if (cards.length !== 3) return null;

        return { cards: cards.length, url: decodeURIComponent(window.location.search) };
    JS, 10000);

    expect($cleared['cards'])->toBe(3)
        ->and($cleared['url'])->not->toContain('people[');

    $page->assertNoJavascriptErrors();
})->group('browser');

test('switching from a People photo anchor to Photos clears the stale target', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    $photo = Photo::factory()->for($gallery)->create(['name' => 'ana.jpg', 'status' => 'processed']);
    $ana = GalleryPerson::factory()->for($gallery)->create(['name' => 'Ana']);
    PhotoFace::factory()->for($photo)->create(['gallery_id' => $gallery->id, 'person_id' => $ana->id]);

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id.'?activeTab=people&photo='.$photo->id);

    $ready = waitForBrowserValue($page, <<<JS
        return document.querySelector('#photo-{$photo->id}')
            && document.querySelector('[data-gallery-people]')
            && decodeURIComponent(window.location.search).includes('photo={$photo->id}') ? 1 : null;
    JS, 10000);

    expect($ready)->toBe(1);

    $page->script("window.location.hash = '#photo-{$photo->id}'");

    $anchored = waitForBrowserValue($page, <<<JS
        return window.location.hash === '#photo-{$photo->id}' ? 1 : null;
    JS, 10000);

    expect($anchored)->toBe(1);

    $page->click('[role=tablist] button[aria-label="Photos"]');

    $cleaned = waitForBrowserValue($page, <<<'JS'
        const url = new URL(window.location.href);

        const activeTab = url.searchParams.get('activeTab');

        return (activeTab === 'all' || activeTab === null)
            && ! url.searchParams.has('photo')
            && ! url.searchParams.has('people')
            && url.hash === ''
            ? { search: decodeURIComponent(url.search), hash: url.hash }
            : null;
    JS, 15000);

    expect($cleaned['search'])->not->toContain('people')
        ->and($cleaned['hash'])->toBe('');

    $page->assertNoJavaScriptErrors();
})->group('browser');

test('the owner pages inside a multi-person selection and returns to the same People filter', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    $photoA = Photo::factory()->for($gallery)->create(['name' => 'a.jpg', 'status' => 'processed']);
    $photoB = Photo::factory()->for($gallery)->create(['name' => 'b.jpg', 'status' => 'processed']);
    $photoC = Photo::factory()->for($gallery)->create(['name' => 'c.jpg', 'status' => 'processed']);
    $ana = GalleryPerson::factory()->for($gallery)->create(['name' => 'Ana']);
    $bob = GalleryPerson::factory()->for($gallery)->create(['name' => 'Bob', 'position' => 2]);

    foreach ([[$photoA, [$ana, $bob]], [$photoB, [$ana, $bob]], [$photoC, [$ana]]] as [$photo, $people]) {
        foreach ($people as $person) {
            PhotoFace::factory()->for($photo)->create([
                'gallery_id' => $gallery->id,
                'person_id' => $person->id,
            ]);
        }
    }

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);
    $page->click('[data-people-tab]');
    $page->click('[data-person-filter="'.$ana->id.'"]');

    waitForBrowserValue($page, <<<'JS'
        const panel = document.querySelector('[data-people-strip]')?.closest('[data-gallery-panel]');

        return panel?.querySelectorAll('[data-photo-card]').length === 3 ? 1 : null;
    JS, 10000);

    $page->click('[data-person-filter="'.$bob->id.'"]');

    $both = waitForBrowserValue($page, <<<'JS'
        const panel = document.querySelector('[data-people-strip]')?.closest('[data-gallery-panel]');
        const cards = panel?.querySelectorAll('[data-photo-card]') ?? [];

        if (cards.length !== 2) return null;

        return {
            url: decodeURIComponent(window.location.search),
            ids: Array.from(cards).map((card) => Number(card.dataset.photoId)).sort((a, b) => a - b),
        };
    JS, 10000);

    expect($both['url'])->toContain('people[0]='.$ana->id)
        ->and($both['url'])->toContain('people[1]='.$bob->id)
        ->and($both['ids'])->toBe([$photoA->id, $photoB->id]);

    // Open the first filtered photo from the People grid.
    $page->script(<<<'JS'
        document
            .querySelector('[data-people-strip]')
            .closest('[data-gallery-panel]')
            .querySelector('[data-photo-card] a')
            .click();
    JS);

    $viewer = waitForBrowserValue($page, <<<'JS'
        const back = document.querySelector('[data-photo-back]');
        const next = document.querySelector('[x-ref="next"]');
        const position = document.querySelector('[data-photo-position]');

        if (! back || ! next || ! position || ! window.location.pathname.includes('/photos/')) return null;

        return {
            position: position.textContent.trim(),
            next: next.getAttribute('href'),
            back: back.getAttribute('href'),
        };
    JS, 10000);

    expect($viewer['position'])->toBe('1 / 2')
        ->and($viewer['next'])->toContain('people%5B0%5D='.$ana->id.'&people%5B1%5D='.$bob->id)
        ->and($viewer['next'])->not->toContain('navigatePeople')
        ->and($viewer['next'])->not->toContain('&amp;');

    // Paging next must stay inside the two-photo selection.
    $page->script("document.querySelector('[x-ref=\"next\"]').click()");

    $nextViewer = waitForBrowserValue($page, <<<'JS'
        const position = document.querySelector('[data-photo-position]');
        const back = document.querySelector('[data-photo-back]');

        if (! position || ! back || position.textContent.trim() !== '2 / 2') return null;

        return { back: back.getAttribute('href') };
    JS, 10000);

    expect($nextViewer['back'])->not->toContain('activeTab=people')
        ->and($nextViewer['back'])->toContain('people%5B0%5D='.$ana->id)
        ->and($nextViewer['back'])->toContain('people%5B1%5D='.$bob->id)
        ->and($nextViewer['back'])->toContain('photo='.$photoB->id);

    // The Gallery button returns to the same tab and multi-face selection.
    $page->click('[data-photo-back]');

    $returned = waitForBrowserValue($page, <<<JS
        const panel = document.querySelector('[data-people-strip]')?.closest('[data-gallery-panel]');
        const cards = panel?.querySelectorAll('[data-photo-card]') ?? [];

        if (! panel || cards.length !== 2) return null;

        return {
            url: decodeURIComponent(window.location.search),
            ids: Array.from(cards).map((card) => Number(card.dataset.photoId)).sort((a, b) => a - b),
            ana: document.querySelector('[data-person-filter="{$ana->id}"]')?.getAttribute('aria-pressed'),
            bob: document.querySelector('[data-person-filter="{$bob->id}"]')?.getAttribute('aria-pressed'),
        };
    JS, 10000);

    expect($returned['url'])->toContain('people[0]='.$ana->id)
        ->and($returned['url'])->toContain('people[1]='.$bob->id)
        ->and($returned['ids'])->toBe([$photoA->id, $photoB->id])
        ->and($returned['ana'])->toBe('true')
        ->and($returned['bob'])->toBe('true');

    $page->assertNoJavascriptErrors();
})->group('browser');

test('the People panel searches by name, loads more people and does not overflow horizontally', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    $photo = Photo::factory()->for($gallery)->create(['name' => 'group.jpg', 'status' => 'processed']);

    foreach (range(1, 15) as $index) {
        $person = GalleryPerson::factory()->for($gallery)->create([
            'name' => 'Face '.$index,
            'position' => $index,
        ]);
        PhotoFace::factory()->for($photo)->create([
            'gallery_id' => $gallery->id,
            'person_id' => $person->id,
        ]);
    }

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);
    waitForAlpine($page, '[role=tablist] button');

    $page->click('[data-people-tab]');

    $initial = waitForBrowserValue($page, <<<'JS'
        const section = document.querySelector('[data-gallery-people]');
        const tiles = Array.from(document.querySelectorAll('[data-person-tile]'));

        if (! section || tiles.length !== 15) return null;

        return {
            visible: tiles.filter((tile) => tile.offsetParent !== null).length,
            overflow: section.scrollWidth > section.clientWidth + 1,
            loadMore: Boolean(document.querySelector('[data-people-load-more]')?.offsetParent),
        };
    JS, 10000);

    expect($initial['visible'])->toBe(12)
        ->and($initial['overflow'])->toBeFalse()
        ->and($initial['loadMore'])->toBeTrue();

    $page->click('[data-people-load-more]');

    $expanded = waitForBrowserValue($page, <<<'JS'
        const tiles = Array.from(document.querySelectorAll('[data-person-tile]'));

        if (tiles.filter((tile) => tile.offsetParent !== null).length !== 15) return null;

        return {
            visible: 15,
            loadMore: Boolean(document.querySelector('[data-people-load-more]')?.offsetParent),
        };
    JS, 10000);

    expect($expanded['visible'])->toBe(15)
        ->and($expanded['loadMore'])->toBeFalse();

    $page->fill('[data-people-search]', 'Face 15');

    $searched = waitForBrowserValue($page, <<<'JS'
        const tiles = Array.from(document.querySelectorAll('[data-person-tile]'));
        const visible = tiles.filter((tile) => tile.offsetParent !== null);

        if (visible.length !== 1) return null;

        return {
            id: visible[0].dataset.personTile,
            everyoneVisible: document.querySelector('[data-person-filter="all"]')?.offsetParent !== null,
        };
    JS, 10000);

    expect($searched['id'])->not->toBeNull()
        ->and($searched['everyoneVisible'])->toBeFalse();

    $page->assertNoJavaScriptErrors();
})->group('browser');

test('the owner downloads only the photos matching the active filters', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    $match = Photo::factory()->for($gallery)->create([
        'name' => 'boda.jpg',
        'status' => 'processed',
        'rating' => 5,
        'favorited_at' => now(),
    ]);
    Photo::factory()->for($gallery)->create(['name' => 'otra.jpg', 'status' => 'processed']);

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);
    waitForAlpine($page, '[role=tablist] button');

    $page->click('[data-favorites-tab]');

    $filtered = waitForBrowserValue($page, <<<'JS'
        const cards = document.querySelectorAll('[data-photo-card]');

        if (cards.length !== 1) return null;

        const tabs = document.querySelector('[role=tablist]');
        const buttons = Array.from(tabs?.querySelectorAll('button') ?? []);

        return {
            cards: cards.length,
            downloadFiltered: Boolean(document.querySelector('[data-download-filtered]')),
            tabsOverflow: tabs ? tabs.scrollWidth > tabs.clientWidth + 1 : false,
            wrappedTabs: buttons.some((button) => button.getBoundingClientRect().height > 48),
        };
    JS, 15000);

    expect($filtered['cards'])->toBe(1)
        ->and($filtered['downloadFiltered'])->toBeFalse()
        ->and($filtered['tabsOverflow'])->toBeFalse()
        ->and($filtered['wrappedTabs'])->toBeFalse();

    // The Download tab in the main bar opens the chooser: whole gallery or
    // the active selection preserved from the Photos filter.
    $page->click('[data-download-tab]');

    $chooser = waitForBrowserValue($page, <<<'JS'
        const chooser = document.querySelector('[data-download-scope-chooser]');
        const summary = document.querySelector('[data-download-selection]');

        if (! chooser || chooser.offsetParent === null) return null;
        if (! summary || summary.offsetParent === null) return null;

        return {
            all: chooser.querySelector('[data-download-scope="all"]')?.textContent.replace(/\s+/g, ' ').trim(),
            selection: chooser.querySelector('[data-download-scope="selection"]')?.textContent.replace(/\s+/g, ' ').trim(),
            summary: summary.textContent.replace(/\s+/g, ' ').trim(),
        };
    JS, 15000);

    expect($chooser['all'])->toContain('Whole gallery')
        ->and($chooser['selection'])->toContain('Filtered selection (1 photo)')
        ->and($chooser['selection'])->toContain('Favorites')
        ->and($chooser['summary'])->toContain('1 photo matches your filters');

    $page->click('[data-download-scope="all"]');

    $allScope = waitForBrowserValue($page, <<<'JS'
        const summary = document.querySelector('[data-download-selection]');
        const pressed = document.querySelector('[data-download-scope="all"]')?.getAttribute('aria-pressed');

        return pressed === 'true' && (! summary || summary.offsetParent === null) ? 1 : null;
    JS, 15000);

    expect($allScope)->toBe(1);

    $page->assertNoJavaScriptErrors();
})->group('browser');

test('the header opens manage sections with share link and no modal overflow', function () {
    $gallery = Gallery::factory()->for($this->team)->shared()->create(['name' => 'Cumpleaños']);
    Photo::factory()->for($gallery)->create(['status' => 'processed']);

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);
    waitForAlpine($page, '[role=tablist] button');

    $headerButtons = waitForBrowserValue($page, <<<'JS'
        const buttons = Array.from(document.querySelectorAll('header [data-test^="open-"]'))
            .filter((button) => button.offsetParent !== null)
            .map((button) => button.innerText.trim());

        return buttons.length === 3 ? buttons : null;
    JS, 10000);

    expect($headerButtons)->toBe(['Manage', 'Share', 'Add files']);

    $page->click('[data-test="open-share-modal"]');

    $share = waitForBrowserValue($page, <<<'JS'
        const manage = document.querySelector('[data-gallery-manage]');
        const form = document.querySelector('#gallery-share-form');
        const link = form?.querySelector('input[readonly]')?.value ?? '';
        const stop = form?.querySelector('[data-test="stop-sharing"]');

        return manage && link.includes('/shares/') && stop
            ? { link, stop: stop.innerText.trim() }
            : null;
    JS, 15000);

    expect($share['link'])->toContain('/shares/')
        ->and($share['stop'])->toBe('Stop sharing');

    $page->click('[data-manage-section="gallery"]');

    $galleryForm = waitForBrowserValue($page, <<<'JS'
        const form = document.querySelector('#gallery-edit-form');
        const publicToggle = form?.querySelector('[data-test="gallery-public-toggle"]');
        const deleteButton = document.querySelector('[data-test="delete-gallery"]');

        return form && publicToggle && deleteButton && deleteButton.offsetParent !== null ? 1 : null;
    JS, 15000);

    expect($galleryForm)->toBe(1);

    $galleryCameraShortcut = waitForBrowserValue($page, <<<'JS'
        const shortcut = document.querySelector('#gallery-edit-form [data-camera-shortcut] button');
        return shortcut && shortcut.offsetParent !== null ? 1 : null;
    JS, 10000);

    expect($galleryCameraShortcut)->toBe(1);

    $page->click('[data-camera-shortcut-button]');

    $camera = waitForBrowserValue($page, <<<'JS'
        const panel = document.querySelector('[data-camera-upload]');
        const inline = panel?.innerText.includes('Receive photos in this gallery');
        const keepsOriginalSize = panel?.innerText.includes('Keep photos at their original size');
        const modal = document.querySelector('#live-upload');

        return panel && inline && ! keepsOriginalSize && ! modal ? 1 : null;
    JS, 15000);

    expect($camera)->toBe(1);
    $page->assertNoJavascriptErrors();
})->group('browser');

test('clearing the gallery expiration date saves immediately', function () {
    config(['picstome.admin_emails' => [$this->user->email]]);

    $gallery = Gallery::factory()->for($this->team)->create([
        'expiration_date' => now()->addMonth(),
    ]);

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);
    $page->click('[data-test="open-manage"]');

    $date = waitForBrowserValue($page, <<<'JS'
        const input = document.querySelector('[data-test="gallery-expiration-date"]');
        const clear = document.querySelector('#gallery-edit-form [dusk="tallstackui_form_input_clearable"]');

        return input && input.value !== '' && clear && clear.offsetParent !== null ? input.value : null;
    JS, 15000);

    expect($date)->not->toBeNull();

    $page->click('#gallery-edit-form [dusk="tallstackui_form_input_clearable"]');

    $saved = waitForBrowserValue($page, <<<'JS'
        const input = document.querySelector('[data-test="gallery-expiration-date"]');
        const feedback = document.querySelector('[data-test="gallery-saved-feedback"]');

        if (! input || input.value !== '' || ! feedback) return null;

        const style = getComputedStyle(feedback);

        return style.display !== 'none' && style.visibility !== 'hidden' && Number(style.opacity) > 0 ? 1 : null;
    JS, 15000);

    expect($saved)->toBe(1)
        ->and($gallery->fresh()->expiration_date)->toBeNull();

    $page->assertNoJavascriptErrors();
})->group('browser');

test('the gallery details form saves from the manage section', function () {
    $gallery = Gallery::factory()->for($this->team)->create([
        'name' => 'Old name',
        'expiration_date' => now()->addMonth(),
    ]);
    Photo::factory()->for($gallery)->create(['status' => 'processed']);

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);
    waitForAlpine($page, '[role=tablist] button');

    $page->click('[data-test="open-manage"]');

    waitForBrowserValue($page, <<<'JS'
        return document.querySelector('#gallery-edit-form input[type="text"]') ? 1 : null;
    JS, 15000);

    $page->type('#gallery-edit-form input[type="text"]', 'New name')
        ->keys('#gallery-edit-form input[type="text"]', 'Tab');

    $saved = waitForBrowserValue($page, <<<'JS'
        const heading = document.querySelector('main h1')?.innerText.includes('New name');
        const saveButton = document.querySelector('[data-test="save-gallery-details"]');
        const feedback = document.querySelector('[data-test="gallery-saved-feedback"]');
        const style = feedback ? getComputedStyle(feedback) : null;

        return heading && ! saveButton && feedback && style.display !== 'none' && style.visibility !== 'hidden' && Number(style.opacity) > 0 ? 1 : null;
    JS, 15000);

    expect($saved)->toBe(1);
    expect($gallery->fresh()->name)->toBe('New name');

    $page->assertNoJavascriptErrors();
})->group('browser');
