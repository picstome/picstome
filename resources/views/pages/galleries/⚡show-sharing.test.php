<?php

use App\Models\Gallery;
use App\Models\Photo;
use App\Models\User;
use App\Services\GalleryUnlockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Cashier\Subscription;
use Livewire\Livewire;

use function Pest\Laravel\withoutDefer;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['picstome.faces_feature_admin_only' => false]);

    withoutDefer();

    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;
});

describe('Gallery Sharing', function () {
    it('can be shared with no options enabled', function () {
        $gallery = Gallery::factory()->for($this->team)->create();

        $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->call('share');

        expect($gallery->fresh()->is_shared)->toBeTrue();
    });

    it('can expose versions in shared galleries and remembers the default', function () {
        $gallery = Gallery::factory()->for($this->team)->create();

        Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->submit([
                'shareForm.versionsVisible' => true,
            ], 'share')
            ->assertHasNoErrors();

        expect($gallery->fresh()->is_share_versions_visible)->toBeTrue();
        expect($this->user->fresh()->shareGalleryDefaults()['versions_visible'])->toBeTrue();
    });

    it('prefills new gallery sharing options from the user defaults', function () {
        $this->user->rememberShareGalleryDefaults([
            'selectable' => true,
            'versions_visible' => true,
            'comments_enabled' => false,
        ]);

        $gallery = Gallery::factory()->for($this->team)->create();

        Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->assertSet('shareForm.selectable', true)
            ->assertSet('shareForm.versionsVisible', true)
            ->assertSet('shareForm.commentsEnabled', false);
    });

    it('can be shared with selectable options enabled', function () {
        $gallery = Gallery::factory()->for($this->team)->create();
        Subscription::factory()->for($this->user->currentTeam, 'owner')->create();

        $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->submit([
                'shareForm.selectable' => true,
            ], 'share');

        expect($gallery->fresh()->is_shared)->toBeTrue();
        expect($gallery->fresh()->is_share_selectable)->toBeTrue();
    });

    it('can be shared with downloadable options enabled', function () {
        $gallery = Gallery::factory()->for($this->team)->create();

        $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->submit([
                'shareForm.downloadable' => true,
            ], 'share');

        expect($gallery->fresh()->is_shared)->toBeTrue();
        expect($gallery->fresh()->is_share_downloadable)->toBeTrue();
    });

    it('can be shared with limited selection', function () {
        $gallery = Gallery::factory()->for($this->team)->create();

        $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->submit([
                'shareForm.limitedSelection' => true,
                'shareForm.selectionLimit' => 10,
            ], 'share');

        expect($gallery->fresh()->share_selection_limit)->toBe(10);
    });

    it('can be disabled for sharing', function () {
        $gallery = Gallery::factory()->for($this->team)->shared()->create();

        $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])->call('disableSharing');

        expect($gallery->fresh()->is_shared)->toBeFalse();
    });

    it('can be shared with password protection', function () {
        Subscription::factory()->for($this->user->currentTeam, 'owner')->create();
        $gallery = Gallery::factory()->for($this->team)->create();
        expect($gallery->share_password)->toBeNull();

        $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->submit([
                'shareForm.passwordProtected' => true,
                'shareForm.password' => 'secret',
            ], 'share');

        expect($gallery->fresh()->share_password)->not->toBeNull();
    });

    it('can be shared with watermarked options enabled', function () {
        $gallery = Gallery::factory()->for($this->team)->create();
        expect($gallery->fresh()->is_share_watermarked)->toBeFalse();

        $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->submit([
                'shareForm.watermarked' => true,
            ], 'share');

        expect($gallery->fresh()->is_shared)->toBeTrue();
        expect($gallery->fresh()->is_share_watermarked)->toBeTrue();
    });

    it('can disable password protection', function () {
        $gallery = Gallery::factory()->for($this->team)->protected('password')->create();
        expect($gallery->share_password)->not->toBeNull();

        $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->submit([
                'shareForm.passwordProtected' => false,
            ], 'share');

        expect($gallery->fresh()->share_password)->toBeNull();
    });

    it('can enable and disable clients renaming people and remembers the default', function () {
        $gallery = Gallery::factory()->for($this->team)->create();

        Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->submit([
                'shareForm.peopleNamingEnabled' => true,
            ], 'share')
            ->assertHasNoErrors();

        expect($gallery->fresh()->share_clients_can_rename_people)->toBeTrue()
            ->and($this->user->fresh()->shareGalleryDefaults()['people_naming_enabled'])->toBeTrue();

        Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery->fresh()])
            ->assertSet('shareForm.peopleNamingEnabled', true)
            ->submit([
                'shareForm.peopleNamingEnabled' => false,
            ], 'share')
            ->assertHasNoErrors();

        expect($gallery->fresh()->share_clients_can_rename_people)->toBeFalse()
            ->and($this->user->fresh()->shareGalleryDefaults()['people_naming_enabled'])->toBeFalse();
    });

    it('can enable and disable photo comments for a shared gallery', function () {
        Subscription::factory()->for($this->user->currentTeam, 'owner')->create();
        $gallery = Gallery::factory()->for($this->team)->create();

        $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->submit([
                'shareForm.commentsEnabled' => true,
            ], 'share');

        $gallery->refresh();

        expect($gallery->are_comments_enabled)->toBeTrue();

        $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->submit([
                'shareForm.commentsEnabled' => false,
            ], 'share');

        $gallery->refresh();

        expect($gallery->are_comments_enabled)->toBeFalse();
    });

    it('can enable and disable photo annotations for a shared gallery', function () {
        Subscription::factory()->for($this->user->currentTeam, 'owner')->create();
        $gallery = Gallery::factory()->for($this->team)->create();

        Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->submit([
                'shareForm.annotationsEnabled' => true,
            ], 'share');

        $gallery->refresh();

        expect($gallery->are_annotations_enabled)->toBeTrue();
        expect($gallery->are_comments_enabled)->toBeTrue();

        Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->submit([
                'shareForm.annotationsEnabled' => false,
            ], 'share');

        expect($gallery->fresh()->are_annotations_enabled)->toBeFalse();
    });

    it('enables photo comments when photo annotations are enabled', function () {
        Subscription::factory()->for($this->user->currentTeam, 'owner')->create();
        $gallery = Gallery::factory()->for($this->team)->create();

        Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->set('shareForm.commentsEnabled', false)
            ->set('shareForm.annotationsEnabled', true)
            ->assertSet('shareForm.commentsEnabled', true)
            ->call('share');

        $gallery->refresh();

        expect($gallery->are_comments_enabled)->toBeTrue();
        expect($gallery->are_annotations_enabled)->toBeTrue();
    });

    it('disables photo annotations when photo comments are disabled', function () {
        Subscription::factory()->for($this->user->currentTeam, 'owner')->create();
        $gallery = Gallery::factory()->for($this->team)->create();

        Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->set('shareForm.annotationsEnabled', true)
            ->set('shareForm.commentsEnabled', false)
            ->assertSet('shareForm.annotationsEnabled', false)
            ->call('share');

        $gallery->refresh();

        expect($gallery->are_comments_enabled)->toBeFalse();
        expect($gallery->are_annotations_enabled)->toBeFalse();
    });

    it('does not seed photo annotations when photo comments are disabled', function () {
        Subscription::factory()->for($this->user->currentTeam, 'owner')->create();
        $gallery = Gallery::factory()->for($this->team)->shared()->create([
            'are_comments_enabled' => false,
            'are_annotations_enabled' => true,
        ]);

        Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->assertSet('shareForm.annotationsEnabled', false);
    });

    it('keeps photo annotations enabled for free teams', function () {
        $gallery = Gallery::factory()->for($this->team)->create();

        Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->submit([
                'shareForm.commentsEnabled' => true,
                'shareForm.annotationsEnabled' => true,
            ], 'share');

        expect($gallery->fresh()->are_annotations_enabled)->toBeTrue();
    });

    it('can be shared with a description', function () {
        Subscription::factory()->for($this->user->currentTeam, 'owner')->create();
        $gallery = Gallery::factory()->for($this->team)->create();
        expect($gallery->share_description)->toBeNull();

        $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->submit([
                'shareForm.descriptionEnabled' => true,
                'shareForm.description' => 'This is a beautiful wedding gallery',
            ], 'share');

        expect($gallery->fresh()->is_shared)->toBeTrue();
        expect($gallery->fresh()->share_description)->toBe('This is a beautiful wedding gallery');
    });

    it('can update the share description', function () {
        Subscription::factory()->for($this->user->currentTeam, 'owner')->create();
        $gallery = Gallery::factory()->for($this->team)->shared()->create(['share_description' => 'Old description']);
        expect($gallery->share_description)->toBe('Old description');

        $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->submit([
                'shareForm.descriptionEnabled' => true,
                'shareForm.description' => 'Updated description',
            ], 'share');

        expect($gallery->fresh()->share_description)->toBe('Updated description');
    });

    it('can be shared without a description', function () {
        $gallery = Gallery::factory()->for($this->team)->create();

        $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->submit([
                'shareForm.descriptionEnabled' => false,
            ], 'share');

        expect($gallery->fresh()->is_shared)->toBeTrue();
        expect($gallery->fresh()->share_description)->toBeNull();
    });

    it('can remove the share description', function () {
        $gallery = Gallery::factory()->for($this->team)->shared()->create(['share_description' => 'Some description']);
        expect($gallery->share_description)->toBe('Some description');

        $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->submit([
                'shareForm.descriptionEnabled' => false,
            ], 'share');

        expect($gallery->fresh()->share_description)->toBeNull();
    });

    it('requires description when description is enabled', function () {
        Subscription::factory()->for($this->user->currentTeam, 'owner')->create();
        $gallery = Gallery::factory()->for($this->team)->create();

        $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->submit([
                'shareForm.descriptionEnabled' => true,
                'shareForm.description' => '',
            ], 'share');

        $component->assertHasErrors('shareForm.description');
    });

    it('does not require description when description is disabled', function () {
        $gallery = Gallery::factory()->for($this->team)->create();

        $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->submit([
                'shareForm.descriptionEnabled' => false,
                'shareForm.description' => '',
            ], 'share');

        $component->assertHasNoErrors('shareForm.description');
        expect($gallery->fresh()->share_description)->toBeNull();
    });

    it('can be shared without cover image visible (default)', function () {
        $gallery = Gallery::factory()->for($this->team)->create();

        $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery])
            ->call('share');

        expect($gallery->fresh()->is_shared)->toBeTrue();
    });

    it('shows manage, share and add files actions in the header and keeps stop sharing inside manage', function () {
        $gallery = Gallery::factory()->for($this->team)->shared()->create();

        $component = Livewire::actingAs($this->user)->test('pages::galleries.show', ['gallery' => $gallery]);

        $html = $component->html();
        $managePosition = strpos($html, 'data-test="open-manage"');
        $sharePosition = strpos($html, 'data-test="open-share-modal"');
        $addPosition = strpos($html, 'data-test="open-add-files"');

        expect($managePosition)->not->toBeFalse()
            ->and($sharePosition)->not->toBeFalse()
            ->and($addPosition)->not->toBeFalse()
            ->and($managePosition)->toBeLessThan($sharePosition)
            ->and($sharePosition)->toBeLessThan($addPosition);

        $component->assertSee('Add files')
            ->assertDontSeeHtml('data-gallery-actions')
            ->assertDontSee('Stop sharing')
            ->call('openManage', 'share')
            ->assertSet('activeTab', 'manage')
            ->assertSet('manageSection', 'share')
            ->assertSeeHtml('data-test="stop-sharing"')
            ->assertSeeHtml('data-test="gallery-saved-feedback"')
            ->assertDontSeeHtml('data-test="save-share-settings"')
            ->assertSee(route('shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug]));
    });

    it('opens the share section from the header even before the gallery is shared', function () {
        $gallery = Gallery::factory()->for($this->team)->unshared()->create();

        $component = Livewire::actingAs($this->user)
            ->test('pages::galleries.show', ['gallery' => $gallery])
            ->call('openManage', 'share');

        $component->assertSet('activeTab', 'manage')
            ->assertSet('manageSection', 'share')
            ->assertSee('Share gallery')
            ->assertSeeHtml('data-test="save-share-settings"')
            ->assertDontSeeHtml('data-test="stop-sharing"')
            ->assertDontSee(route('shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug]));
    });

    it('shows gallery details and loads camera upload inline from its manage tab', function () {
        $gallery = Gallery::factory()->for($this->team)->create();
        $photo = Photo::factory()->for($gallery)->favorited()->create(['status' => 'processed']);
        $gallery->setCoverPhoto($photo);
        $gallery->load('coverPhoto');

        $component = Livewire::actingAs($this->user)
            ->test('pages::galleries.show', ['gallery' => $gallery])
            ->call('openManage', 'gallery');

        $component->assertSet('activeTab', 'manage')
            ->assertSet('manageSection', 'gallery')
            ->assertSee('Edit gallery')
            ->assertDontSeeHtml('data-test="save-gallery-details"')
            ->assertSeeHtml('data-test="gallery-public-toggle"')
            ->assertSeeHtml('data-test="gallery-keep-original-toggle"')
            ->assertSeeHtml('data-test="gallery-saved-feedback"')
            ->assertSee('Delete gallery')
            ->assertSee('Adjust cover focus')
            ->assertSeeHtml('data-manage-section="camera"')
            ->assertSeeHtml('data-camera-shortcut')
            ->assertSeeHtml('data-detect-people-action')
            ->assertDontSeeHtml('data-export-favorites-action')
            ->assertDontSee('Receive photos in this gallery')
            ->assertDontSeeHtml('id="gallery-share-form"');

        $component->call('setManageSection', 'camera')
            ->assertSet('activeTab', 'manage')
            ->assertSet('manageSection', 'camera')
            ->assertSee('Receive photos in this gallery')
            ->assertDontSee('Keep photos at their original size')
            ->assertDontSeeHtml('data-test="save-gallery-details"')
            ->assertDontSeeHtml('id="gallery-share-form"');
    });

    it('autosaves shared options without a save button and keeps existing passwords', function () {
        $gallery = Gallery::factory()->for($this->team)->shared()->protected('secret')->create([
            'is_share_downloadable' => false,
            'are_comments_enabled' => true,
        ]);
        $passwordHash = $gallery->share_password;

        $component = Livewire::actingAs($this->user)
            ->test('pages::galleries.show', ['gallery' => $gallery])
            ->call('openManage', 'share')
            ->assertDontSeeHtml('data-test="save-share-settings"')
            ->assertSeeHtml('data-test="gallery-saved-feedback"');

        $component->set('shareForm.downloadable', true)
            ->assertDispatched('gallery-settings-saved');

        expect($gallery->fresh()->is_share_downloadable)->toBeTrue()
            ->and($gallery->fresh()->share_password)->toBe($passwordHash);

        $component->set('shareForm.descriptionEnabled', true)
            ->set('shareForm.description', 'Auto saved description');
        $component->set('shareForm.commentsEnabled', false);

        expect($gallery->fresh()->share_description)->toBe('Auto saved description')
            ->and($gallery->fresh()->are_comments_enabled)->toBeFalse()
            ->and($gallery->fresh()->share_password)->toBe($passwordHash);
    });

    it('requires values for dependent share options when autosaving', function () {
        $gallery = Gallery::factory()->for($this->team)->shared()->unprotected()->create([
            'is_share_selectable' => true,
        ]);

        $component = Livewire::actingAs($this->user)
            ->test('pages::galleries.show', ['gallery' => $gallery])
            ->call('openManage', 'share')
            ->set('shareForm.limitedSelection', true)
            ->assertHasErrors('shareForm.selectionLimit');

        expect($gallery->fresh()->share_selection_limit)->toBeNull();

        $component->set('shareForm.selectionLimit', 15)
            ->assertHasNoErrors();

        expect($gallery->fresh()->share_selection_limit)->toBe(15);

        $component->set('shareForm.passwordProtected', true)
            ->assertHasErrors('shareForm.password');

        expect($gallery->fresh()->share_password)->toBeNull();

        $component->set('shareForm.password', 'secret')
            ->assertHasNoErrors()
            ->assertSet('shareForm.password', 'secret');

        expect($gallery->fresh()->share_password)->toBe('secret');

        $component->set('shareForm.descriptionEnabled', true)
            ->assertHasErrors('shareForm.description');

        expect($gallery->fresh()->share_description)->toBeNull();

        $component->set('shareForm.description', 'A shared description')
            ->assertHasNoErrors();

        expect($gallery->fresh()->share_description)->toBe('A shared description');
    });

    it('waits for the share button before persisting options on an unshared gallery', function () {
        $gallery = Gallery::factory()->for($this->team)->unshared()->create();

        $component = Livewire::actingAs($this->user)
            ->test('pages::galleries.show', ['gallery' => $gallery])
            ->call('openManage', 'share')
            ->set('shareForm.selectable', true);

        expect($gallery->fresh()->is_shared)->toBeFalse()
            ->and($gallery->fresh()->is_share_selectable)->toBeFalse();

        $component->call('share');

        expect($gallery->fresh()->is_shared)->toBeTrue()
            ->and($gallery->fresh()->is_share_selectable)->toBeTrue();
    });

    it('keeps watermark and downloads mutually exclusive in both directions', function () {
        $gallery = Gallery::factory()->for($this->team)->shared()->watermarked()->create([
            'is_share_downloadable' => false,
        ]);

        $component = Livewire::actingAs($this->user)
            ->test('pages::galleries.show', ['gallery' => $gallery])
            ->call('openManage', 'share')
            ->assertSet('shareForm.watermarked', true)
            ->assertSet('shareForm.downloadable', false);

        $component->call('toggleShareDownloads')
            ->assertSet('shareForm.downloadable', true)
            ->assertSet('shareForm.watermarked', false)
            ->assertDispatched('gallery-settings-saved');

        expect($gallery->fresh()->is_share_downloadable)->toBeTrue()
            ->and($gallery->fresh()->is_share_watermarked)->toBeFalse();

        $component->call('toggleShareWatermark')
            ->assertSet('shareForm.watermarked', true)
            ->assertSet('shareForm.downloadable', false);

        expect($gallery->fresh()->is_share_watermarked)->toBeTrue()
            ->and($gallery->fresh()->is_share_downloadable)->toBeFalse();
    });

    it('auto-saves a visible password and keeps it when editing other options', function () {
        $gallery = Gallery::factory()->for($this->team)->shared()->unprotected()->create();

        $component = Livewire::actingAs($this->user)
            ->test('pages::galleries.show', ['gallery' => $gallery])
            ->call('openManage', 'share')
            ->assertSeeHtml('type="text"')
            ->set('shareForm.passwordProtected', true)
            ->set('shareForm.password', 'new-secret')
            ->assertSet('shareForm.password', 'new-secret');

        expect($gallery->fresh()->share_password)->toBe('new-secret');

        $component->set('shareForm.commentsEnabled', false);

        expect($gallery->fresh()->share_password)->toBe('new-secret')
            ->and(app(GalleryUnlockService::class)->passwordMatches($gallery->fresh()->share_password, 'new-secret'))->toBeTrue()
            ->and(app(GalleryUnlockService::class)->passwordMatches($gallery->fresh()->share_password, 'wrong'))->toBeFalse();

        $component->set('shareForm.password', '')
            ->assertHasErrors('shareForm.password')
            ->assertSet('shareForm.password', '');

        expect($gallery->fresh()->share_password)->toBe('new-secret');

        $component->set('shareForm.password', 'newer-secret')
            ->assertHasNoErrors();

        expect($gallery->fresh()->share_password)->toBe('newer-secret');

        Livewire::actingAs($this->user)
            ->test('pages::galleries.show', ['gallery' => $gallery->fresh()])
            ->call('openManage', 'share')
            ->assertSet('shareForm.password', 'newer-secret')
            ->assertSet('shareForm.passwordProtected', true);
    });

    it('stops sharing from the share section and hides the share link', function () {
        $gallery = Gallery::factory()->for($this->team)->shared()->create();

        $component = Livewire::actingAs($this->user)
            ->test('pages::galleries.show', ['gallery' => $gallery])
            ->call('openManage', 'share');

        $component->assertSeeHtml('data-test="stop-sharing"');

        $component->call('disableSharing')
            ->assertSet('activeTab', 'manage')
            ->assertSet('manageSection', 'share')
            ->assertSee('Share gallery')
            ->assertSeeHtml('data-test="save-share-settings"')
            ->assertDontSeeHtml('data-test="stop-sharing"');

        expect($gallery->fresh()->is_shared)->toBeFalse();
    });

    it('renders the share url for shared galleries whose name has no latin characters', function () {
        $gallery = Gallery::factory()->for($this->team)->shared()->create([
            'name' => '日本語ギャラリー',
            'ulid' => 'TESTGALLERY',
        ]);

        $component = Livewire::actingAs($this->user)
            ->test('pages::galleries.show', ['gallery' => $gallery])
            ->call('openManage', 'share');

        $component->assertHasNoErrors();
        $component->assertSee('shares/TESTGALLERY/TESTGALLERY');
    });

    it('falls back to the ulid when the name has no slugifiable characters', function () {
        $gallery = Gallery::factory()->for($this->team)->create([
            'name' => '日本語ギャラリー',
            'ulid' => 'TESTGALLERY',
        ]);

        expect($gallery->slug)->toBe('TESTGALLERY');
        expect(Gallery::factory()->for($this->team)->create()->slug)->toBe('just-a-gallery');
    });
});

it('enables comments when annotations are enabled in the manage share tab', function () {
    Subscription::factory()->for($this->user->currentTeam, 'owner')->create();
    $gallery = Gallery::factory()->for($this->team)->create();

    $this->actingAs($this->user);

    visit('/galleries/'.$gallery->id)
        ->click('@open-share-modal')
        ->click('@share-comments-toggle')
        ->assertNotChecked('@share-comments-toggle')
        ->click('@share-annotations-toggle')
        ->assertChecked('@share-comments-toggle')
        ->assertChecked('@share-annotations-toggle')
        ->assertNoJavascriptErrors();
})->group('browser');

it('shares the gallery from the manage share panel', function () {
    $gallery = Gallery::factory()->for($this->team)->unshared()->create();

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);

    $page->click('@open-share-modal')
        ->click('[data-test="save-share-settings"]')
        ->assertSee('Share link')
        ->assertSee('Stop sharing')
        ->assertNoJavascriptErrors();

    expect($gallery->fresh()->is_shared)->toBeTrue();

    $page->click('[data-test="stop-sharing"]');

    waitForBrowserValue($page, <<<'JS'
        const form = document.querySelector('#gallery-share-form');
        const stop = document.querySelector('[data-test="stop-sharing"]');
        const button = document.querySelector('[data-test="save-share-settings"]');

        return form && ! stop && button?.innerText.includes('Share gallery') ? 1 : null;
    JS, 15000);

    expect($gallery->fresh()->is_shared)->toBeFalse();
    $page->assertNoJavascriptErrors();
})->group('browser');

it('validates dependent share options and saves them on blur', function () {
    $gallery = Gallery::factory()->for($this->team)->shared()->unprotected()->create();

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);
    $page->click('@open-share-modal');

    waitForBrowserValue($page, <<<'JS'
        return document.querySelector('[data-test="share-description-toggle"]') ? 1 : null;
    JS, 10000);

    $page->click('[data-test="share-description-toggle"]');

    $error = waitForBrowserValue($page, <<<'JS'
        return document.body.innerText.includes('Write a description.') ? 1 : null;
    JS, 10000);

    expect($error)->toBe(1)
        ->and($gallery->fresh()->share_description)->toBeNull();

    $page->type('#gallery-share-form textarea', 'A shared description')
        ->keys('#gallery-share-form textarea', 'Tab');

    $saved = waitForBrowserValue($page, <<<'JS'
        const feedback = document.querySelector('[data-test="gallery-saved-feedback"]');

        if (! feedback) return null;

        const style = getComputedStyle(feedback);

        return style.display !== 'none' && Number(style.opacity) > 0 && feedback.innerText.includes('Saved') ? 1 : null;
    JS, 10000);

    expect($saved)->toBe(1)
        ->and($gallery->fresh()->share_description)->toBe('A shared description');

    $page->assertNoJavascriptErrors();
})->group('browser');

it('autosaves share switches while the gallery is shared', function () {
    $gallery = Gallery::factory()->for($this->team)->shared()->protected('secret')->create([
        'are_comments_enabled' => true,
    ]);
    $passwordHash = $gallery->share_password;

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);

    $page->click('@open-share-modal');

    $sharedState = waitForBrowserValue($page, <<<'JS'
        const form = document.querySelector('#gallery-share-form');
        const save = document.querySelector('[data-test="save-share-settings"]');

        return form && ! save ? 1 : null;
    JS, 10000);

    expect($sharedState)->toBe(1);

    $page->click('@share-comments-toggle');

    $savedToast = waitForBrowserValue($page, <<<'JS'
        const feedback = document.querySelector('[data-test="gallery-saved-feedback"]');

        if (! feedback || ! feedback.innerText.includes('Saved')) return null;

        const style = getComputedStyle(feedback);

        return style.display !== 'none' && style.visibility !== 'hidden' && Number(style.opacity) > 0 ? 1 : null;
    JS, 10000);

    expect($savedToast)->toBe(1);

    $deadline = microtime(true) + 10;

    while ($gallery->fresh()->are_comments_enabled && microtime(true) < $deadline) {
        usleep(100_000);
    }

    expect($gallery->fresh()->are_comments_enabled)->toBeFalse()
        ->and($gallery->fresh()->share_password)->toBe($passwordHash);

    $page->assertNoJavascriptErrors();
})->group('browser');

it('shows the shared gallery password in plain text', function () {
    $gallery = Gallery::factory()->for($this->team)->shared()->create([
        'share_password' => 'visible-secret',
    ]);

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);
    $page->click('@open-share-modal');

    $visible = waitForBrowserValue($page, <<<'JS'
        const input = document.querySelector('[data-test="share-password-input"]');

        return input && input.type === 'text' && input.value === 'visible-secret' ? 1 : null;
    JS, 10000);

    expect($visible)->toBe(1);
    $page->assertNoJavascriptErrors();
})->group('browser');

it('lets downloads override watermark and the other way around when shared', function () {
    $gallery = Gallery::factory()->for($this->team)->shared()->create([
        'is_share_watermarked' => false,
        'is_share_downloadable' => false,
    ]);

    $this->actingAs($this->user);

    $page = visit('/galleries/'.$gallery->id);
    $page->click('@open-share-modal');

    waitForBrowserValue($page, <<<'JS'
        const watermark = document.querySelector('[data-test="share-watermark-toggle"]');
        const downloads = document.querySelector('[data-test="share-downloads-toggle"]');
        const manage = document.querySelector('[data-gallery-manage]');

        return watermark && downloads && manage?._x_dataStack && manage._x_dataStack.length > 0 ? 1 : null;
    JS, 10000);

    $waitSaved = function () use ($page): void {
        waitForBrowserValue($page, <<<'JS'
            const feedback = document.querySelector('[data-test="gallery-saved-feedback"]');

            if (! feedback) return null;

            const style = getComputedStyle(feedback);

            return style.display !== 'none' && Number(style.opacity) > 0 && feedback.innerText.includes('Saved') ? 1 : null;
        JS, 10000);
    };

    $waitSavedHidden = function () use ($page): void {
        waitForBrowserValue($page, <<<'JS'
            const feedback = document.querySelector('[data-test="gallery-saved-feedback"]');

            if (! feedback) return 1;

            const style = getComputedStyle(feedback);

            return style.display === 'none' || Number(style.opacity) === 0 ? 1 : null;
        JS, 10000);
    };

    $page->click('[data-test="share-watermark-toggle"]');
    $waitSaved();

    expect($gallery->fresh()->is_share_watermarked)->toBeTrue()
        ->and($gallery->fresh()->is_share_downloadable)->toBeFalse();

    $waitSavedHidden();

    $page->click('[data-test="share-downloads-toggle"]');
    $waitSaved();

    expect($gallery->fresh()->is_share_downloadable)->toBeTrue()
        ->and($gallery->fresh()->is_share_watermarked)->toBeFalse();

    $firstState = waitForBrowserValue($page, <<<'JS'
        const watermark = document.querySelector('[data-test="share-watermark-toggle"]');
        const downloads = document.querySelector('[data-test="share-downloads-toggle"]');

        return watermark && downloads && ! watermark.checked && downloads.checked ? 1 : null;
    JS, 10000);

    expect($firstState)->toBe(1);

    $waitSavedHidden();

    $page->click('[data-test="share-watermark-toggle"]');
    $waitSaved();

    expect($gallery->fresh()->is_share_watermarked)->toBeTrue()
        ->and($gallery->fresh()->is_share_downloadable)->toBeFalse();

    $secondState = waitForBrowserValue($page, <<<'JS'
        const watermark = document.querySelector('[data-test="share-watermark-toggle"]');
        const downloads = document.querySelector('[data-test="share-downloads-toggle"]');

        return watermark && downloads && watermark.checked && ! downloads.checked ? 1 : null;
    JS, 10000);

    expect($secondState)->toBe(1);
    $page->assertNoJavascriptErrors();
})->group('browser');

test('the owner can open their own password-protected shared gallery', function () {
    $gallery = Gallery::factory()->shared()->protected()->for($this->team)->create();

    $this->actingAs($this->user)
        ->get('/galleries/'.$gallery->id)
        ->assertOk();
});
