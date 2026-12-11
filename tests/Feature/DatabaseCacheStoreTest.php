<?php

use App\Cache\RetryingDatabaseStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

it('uses the retrying store for the database cache driver', function () {
    expect(Cache::store('database')->getStore())->toBeInstanceOf(RetryingDatabaseStore::class);
});

it('keeps the database cache store working', function () {
    $store = Cache::store('database');

    expect($store->add('retry-test', 'first', 60))->toBeTrue()
        ->and($store->add('retry-test', 'second', 60))->toBeFalse()
        ->and($store->get('retry-test'))->toBe('first')
        ->and($store->put('retry-put', 'value', 60))->toBeTrue()
        ->and($store->get('retry-put'))->toBe('value');

    $store->add('retry-counter', 0, 60);

    expect($store->increment('retry-counter'))->toBe(1)
        ->and($store->increment('retry-counter'))->toBe(2);
});
