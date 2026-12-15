<?php

use App\Http\Middleware\SampleNoisyNightwatchRequests;
use App\Support\NightwatchPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Nightwatch\Core;
use Laravel\Nightwatch\Facades\Nightwatch;
use Laravel\Nightwatch\Http\Middleware\Sample;
use Laravel\Nightwatch\QueryConnectionType;
use Laravel\Nightwatch\Records\Query;
use Laravel\Nightwatch\Records\Request as NightwatchRequest;
use Symfony\Component\HttpFoundation\FileBag;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\InputBag;

it('redacts token paths and referers before Nightwatch stores them', function () {
    $token = str_repeat('A', 40);

    expect(NightwatchPolicy::redactUrl("https://picstome.com/i/{$token}"))
        ->toBe('https://picstome.com/i/[redacted]')
        ->and(NightwatchPolicy::redactUrl("https://picstome.com/i/{$token}/pdf?download=1"))
        ->toBe('https://picstome.com/i/[redacted]/pdf?download=1')
        ->and(NightwatchPolicy::redactUrl('https://picstome.com/auth/magic/secret-token'))
        ->toBe('https://picstome.com/auth/magic/[redacted]')
        ->and(NightwatchPolicy::redactUrl('https://picstome.com/reset-password/secret-token'))
        ->toBe('https://picstome.com/reset-password/[redacted]')
        ->and(NightwatchPolicy::redactUrl('https://picstome.com/galleries/34'))
        ->toBe('https://picstome.com/galleries/34');
});

it('ignores cache, session and queue infrastructure queries', function () {
    expect(NightwatchPolicy::shouldIgnoreQuery('select * from `cache` where `key` in (?)'))->toBeTrue()
        ->and(NightwatchPolicy::shouldIgnoreQuery('insert into `cache_locks` (`key`, `owner`) values (?, ?)'))->toBeTrue()
        ->and(NightwatchPolicy::shouldIgnoreQuery('delete from `cache_locks` where `key` = ?'))->toBeTrue()
        ->and(NightwatchPolicy::shouldIgnoreQuery('update "sessions" set `payload` = ?'))->toBeTrue()
        ->and(NightwatchPolicy::shouldIgnoreQuery('select * from `jobs` where `queue` = ?'))->toBeTrue()
        ->and(NightwatchPolicy::shouldIgnoreQuery('select * from `photos` where `gallery_id` = ?'))->toBeFalse()
        ->and(NightwatchPolicy::shouldIgnoreQuery('select * from `galleries` where `id` = ?'))->toBeFalse();
});

it('registers the Nightwatch redaction and query filtering callbacks', function () {
    $core = app(Core::class);

    $redactRequestCallbacks = (new ReflectionProperty($core, 'redactRequestCallbacks'))->getValue($core);
    $rejectQueryCallbacks = (new ReflectionProperty($core, 'rejectQueryCallbacks'))->getValue($core);

    expect($redactRequestCallbacks)->not->toBeEmpty()
        ->and($rejectQueryCallbacks)->not->toBeEmpty();

    $record = new NightwatchRequest(
        method: 'GET',
        url: 'https://picstome.com/i/'.str_repeat('A', 40).'/pdf',
        routeName: 'invoices.public.pdf',
        routeMethods: ['GET'],
        routeDomain: 'picstome.com',
        routePath: '/i/{token}/pdf',
        routeAction: 'PublicInvoicePdfController',
        ip: '127.0.0.1',
        duration: 10,
        statusCode: 200,
        requestSize: 0,
        responseSize: 0,
        headers: new HeaderBag(['referer' => 'https://picstome.com/auth/magic/secret-token']),
        payload: new InputBag,
        files: new FileBag,
    );

    foreach ($redactRequestCallbacks as $callback) {
        $callback($record);
    }

    expect($record->url)->toBe('https://picstome.com/i/[redacted]/pdf')
        ->and($record->headers->get('referer'))->toBe('https://picstome.com/auth/magic/[redacted]');

    $query = new Query(
        sql: 'select * from `cache` where `key` = ?',
        file: '/app.php',
        line: 1,
        duration: 100,
        connection: 'mysql',
        connectionType: QueryConnectionType::Read,
    );

    $ignored = collect($rejectQueryCallbacks)->contains(fn (callable $callback): bool => $callback($query));

    expect($ignored)->toBeTrue();
});

it('samples upload status polls and livewire updates sparsely', function () {
    expect(Route::getRoutes()->getByName('galleries.uploads.status')->gatherMiddleware())
        ->toContain(Sample::rate(0.01));

    $fake = new class
    {
        /** @var list<float> */
        public array $rates = [];

        public function sample(float $rate = 1.0): void
        {
            $this->rates[] = $rate;
        }
    };

    Nightwatch::swap($fake);

    $route = new Illuminate\Routing\Route('POST', 'livewire/update', fn () => null);
    $route->name('livewire.update');

    $request = Request::create('/livewire/update', 'POST');
    $request->setRouteResolver(fn () => $route);

    $response = (new SampleNoisyNightwatchRequests)->handle($request, fn () => response('ok'));

    expect($response->getContent())->toBe('ok')
        ->and($fake->rates)->toBe([0.05]);
});
