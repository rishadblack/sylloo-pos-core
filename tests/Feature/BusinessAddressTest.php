<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Rishadblack\SyllooAppBase\Device\DeviceState as BaseDeviceState;
use Rishadblack\SyllooAppBase\Erp\ApiService as BaseApiService;
use Rishadblack\SyllooAppBase\Erp\DeviceApi;
use Rishadblack\SyllooPosCore\Services\ErpApiService;
use Rishadblack\SyllooPosCore\Support\BusinessAddress;
use Rishadblack\SyllooPosCore\Support\TerminalDeviceState;

/*
 * Decentralised tenant (regional-servers-plan.md D8): activation at the portal's door, every later call on the
 * business's own address, a "wrong server" answer followed once.
 */

beforeEach(function () {
    config([
        'erp.base_url' => 'https://sylloo.app',
        'sylloo-pos-core.addresses.portal_url' => 'https://sylloo.eu',
    ]);

    $this->device = app(BaseDeviceState::class);
});

function activateTill(TerminalDeviceState $device, array $business = []): void
{
    $device->rememberActivation([
        'device_key' => 'device-key-1',
        'device_id' => 7,
        'mode' => 'live',
        'device' => ['id' => 7, 'name' => 'Counter 1', 'kind' => 'pos', 'mode' => 'live'],
        'business' => ['name' => 'XYZ Trading', ...$business],
        'blocked' => null,
    ], '1111222233334444', 'Counter 1');
    $device->store()->set('desktop_pos_id', '01k2h2x7ty0qqebevg8m5gda4y');
}

function deviceCalls(?TerminalDeviceState $device = null): DeviceApi
{
    return new DeviceApi(new BaseApiService($device));
}

it('activates at the portal door and keeps its answer', function () {
    Http::fake([
        'https://sylloo.eu/device/v1/activate' => Http::response(['device_key' => 'k', 'mode' => 'live'], 201),
        '*' => Http::response([], 500),
    ]);

    $response = deviceCalls()->activateDevice(['code' => '1111222233334444']);

    expect($response->status())->toBe(201);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://sylloo.eu/device/v1/activate' && $request['code'] === '1111222233334444');
});

it('asks the central ERP when the portal has no door yet', function () {
    Http::fake([
        'https://sylloo.eu/device/v1/activate' => Http::response(['message' => 'Not Found'], 404),
        'https://sylloo.app/device/api/v1/activate' => Http::response(['device_key' => 'k', 'mode' => 'live'], 201),
    ]);

    $response = deviceCalls()->activateDevice(['code' => '1111222233334444']);

    expect($response->status())->toBe(201);
    Http::assertSentInOrder([
        fn (Request $request) => $request->url() === 'https://sylloo.eu/device/v1/activate',
        fn (Request $request) => $request->url() === 'https://sylloo.app/device/api/v1/activate' && $request['code'] === '1111222233334444',
    ]);
});

it('does not fall back on a refusal of the portal', function () {
    Http::fake(['https://sylloo.eu/*' => Http::response(['code' => 'invalid_code', 'message' => 'Wrong code'], 422)]);

    expect(deviceCalls()->activateDevice(['code' => '1111222233334444'])->status())->toBe(422);
    Http::assertSentCount(1);
});

it('moves a till that knew only the central address to its business host, keeping its key', function () {
    activateTill($this->device);
    Http::fake([
        'https://sylloo.app/device/api/v1/state' => Http::response(['blocked' => null, 'business' => ['host_url' => 'https://xyz.sylloo.app']]),
        'https://xyz.sylloo.app/*' => Http::response(['status' => 'success']),
    ]);

    expect(BusinessAddress::erp())->toBe('https://sylloo.app');

    $this->device->remember(deviceCalls($this->device)->deviceState()->json());
    (new ErpApiService)->ping();
    deviceCalls($this->device)->me();

    expect(BusinessAddress::erp())->toBe('https://xyz.sylloo.app')
        ->and($this->device->deviceKey())->toBe('device-key-1');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://xyz.sylloo.app/pos/api/v1/ping' && $request->header('X-Device-Key') === ['device-key-1']);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://xyz.sylloo.app/device/api/v1/me');
    Http::assertSentCount(3);
});

it('follows a wrong-server answer once and keeps the new host', function () {
    activateTill($this->device, ['host_url' => 'https://xyz.sylloo.app']);
    Http::fake([
        'https://xyz.sylloo.app/*' => Http::response(['code' => 'wrong_server', 'host_url' => 'https://xyz.as1.sylloo.app'], 421),
        'https://xyz.as1.sylloo.app/*' => Http::response(['status' => 'success']),
    ]);

    $response = (new ErpApiService)->sync('pull', 'Product');

    expect($response->successful())->toBeTrue()
        ->and(BusinessAddress::business())->toBe('https://xyz.as1.sylloo.app');
    Http::assertSentCount(2);
});

it('follows a wrong-server answer only once', function () {
    activateTill($this->device, ['host_url' => 'https://xyz.sylloo.app']);
    Http::fake([
        'https://xyz.sylloo.app/*' => Http::response(['host_url' => 'https://xyz.as1.sylloo.app'], 421),
        'https://xyz.as1.sylloo.app/*' => Http::response(['host_url' => 'https://xyz.sylloo.app'], 421),
    ]);

    expect((new ErpApiService)->ping()->status())->toBe(421)
        ->and(BusinessAddress::business())->toBe('https://xyz.sylloo.app');
    Http::assertSentCount(2);
});

it('never sends the device key to a redirect off the Sylloo domains in production', function () {
    app()['env'] = 'production';
    activateTill($this->device, ['host_url' => 'https://xyz.sylloo.app']);
    Http::fake([
        'https://xyz.sylloo.app/*' => Http::response('', 307, ['Location' => 'https://evil.example.com/pos/api/v1/ping']),
        '*' => Http::response(['status' => 'success']),
    ]);

    expect((new ErpApiService)->ping()->json('code'))->toBe('wrong_server');
    Http::assertSentCount(1);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'evil.example.com'));
});

it('follows a 308 to the business address once, with the same call', function () {
    activateTill($this->device, ['host_url' => 'https://xyz.sylloo.app']);
    Http::fake([
        'https://xyz.sylloo.app/*' => Http::response('', 308, ['Location' => 'https://xyz2.sylloo.app/pos/api/v1/register/open']),
        'https://xyz2.sylloo.app/*' => Http::response(['data' => ['id' => 1]]),
    ]);

    expect((new ErpApiService)->registerOpen(['opening_float' => 10])->json('data.id'))->toBe(1);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://xyz2.sylloo.app/pos/api/v1/register/open' && $request->method() === 'POST' && $request['opening_float'] === 10);
});

it('stays on the central address when production names a host off the Sylloo domains', function () {
    app()['env'] = 'production';
    activateTill($this->device, ['host_url' => 'https://xyz.example.com']);

    expect(BusinessAddress::erp())->toBe('https://sylloo.app');
});

it('finds the production portal only for the production ERP', function () {
    config(['sylloo-pos-core.addresses.portal_url' => null]);
    expect(BusinessAddress::portal())->toBe('https://sylloo.eu');

    config(['erp.base_url' => 'https://sylloo-erp.test']);
    expect(BusinessAddress::portal())->toBeNull();

    config(['sylloo-pos-core.addresses.portal_url' => 'https://sylloo-erp-portal.test/']);
    expect(BusinessAddress::portal())->toBe('https://sylloo-erp-portal.test');

    config(['sylloo-pos-core.addresses.portal_url' => '']);
    expect(BusinessAddress::portal())->toBeNull();
});

it('keeps the business socket from the answers and forgets it with the activation', function () {
    activateTill($this->device);
    $fallback = ['key' => 'build-key', 'host' => 'ws.sylloo.app', 'port' => 443, 'scheme' => 'https'];

    expect($this->device->socket($fallback))->toBe($fallback);

    $this->device->remember(['business' => ['socket' => 'wss://ws-as1.sylloo.app']]);
    expect($this->device->socket($fallback))->toBe(['key' => 'build-key', 'host' => 'ws-as1.sylloo.app', 'port' => 443, 'scheme' => 'https']);

    $this->device->remember(['socket' => ['host' => 'ws-eu1.sylloo.app', 'port' => 6001, 'scheme' => 'https', 'key' => 'eu1key']]);
    $this->device->remember(['blocked' => null]);
    expect($this->device->socket($fallback))->toBe(['key' => 'eu1key', 'host' => 'ws-eu1.sylloo.app', 'port' => 6001, 'scheme' => 'https']);

    $this->device->forgetActivation();
    expect($this->device->socket($fallback))->toBe($fallback);
});

it('runs code that reads the ERP address on the business host and puts the central one back', function () {
    activateTill($this->device, ['host_url' => 'https://xyz.sylloo.app']);

    expect(BusinessAddress::whileOnBusiness(fn () => config('erp.base_url')))->toBe('https://xyz.sylloo.app')
        ->and(config('erp.base_url'))->toBe('https://sylloo.app');
});

/*
 * A business host that gives no answer at all (bad DNS, dead server): after a few calls in a row the till asks the
 * central address it was activated against where its business lives now, never another one.
 */

function activateOn(TerminalDeviceState $device, string $central, string $hostUrl): void
{
    config(['erp.base_url' => $central, 'sylloo-pos-core.addresses.portal_url' => '']);
    Http::fake(["{$central}/device/api/v1/activate" => Http::response(['device_key' => 'device-key-1', 'mode' => 'live'], 201)]);
    deviceCalls($device)->activateDevice(['code' => '1111222233334444']);
    activateTill($device, ['host_url' => $hostUrl]);
}

function failTimes(int $times): void
{
    foreach (range(1, $times) as $try) {
        rescue(fn () => (new ErpApiService)->ping(), report: false);
    }
}

it('asks the central address it was activated against after the business host gave no answer three times', function () {
    activateOn($this->device, 'https://erp.sylloo.dev', 'https://dead.sylloo.dev');
    Http::fake([
        'https://dead.sylloo.dev/*' => Http::failedConnection(),
        'https://erp.sylloo.dev/device/api/v1/state' => Http::response(['blocked' => null, 'business' => ['host_url' => 'https://xyz.sylloo.dev']]),
        'https://xyz.sylloo.dev/*' => Http::response(['status' => 'success']),
    ]);

    expect((new ErpApiService)->ping()->json('status'))->toBe('success')
        ->and(BusinessAddress::business())->toBe('https://xyz.sylloo.dev')
        ->and($this->device->get(BusinessAddress::HOST_FAILURES_SETTING))->toBeNull();
    Http::assertSent(fn (Request $request) => $request->url() === 'https://erp.sylloo.dev/device/api/v1/state' && $request->header('X-Device-Key') === ['device-key-1']);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://xyz.sylloo.dev/pos/api/v1/ping');
    expect(Http::recorded(fn (Request $request) => str_starts_with($request->url(), 'https://erp.sylloo.dev'))->count())->toBe(1);
});

it('follows the central 421 answer of a moved business to its new host', function () {
    activateOn($this->device, 'https://erp.sylloo.dev', 'https://dead.sylloo.dev');
    Http::fake([
        'https://dead.sylloo.dev/*' => Http::failedConnection(),
        'https://erp.sylloo.dev/device/api/v1/state' => Http::response(['code' => 'wrong_server', 'host_url' => 'https://xyz.as1.sylloo.dev'], 421),
        'https://xyz.as1.sylloo.dev/*' => Http::response(['status' => 'success']),
    ]);

    expect((new ErpApiService)->ping()->json('status'))->toBe('success')
        ->and(BusinessAddress::business())->toBe('https://xyz.as1.sylloo.dev');
});

it('goes back to the central address when it names no business host', function () {
    activateOn($this->device, 'https://erp.sylloo.dev', 'https://dead.sylloo.dev');
    Http::fake([
        'https://dead.sylloo.dev/*' => Http::failedConnection(),
        'https://erp.sylloo.dev/*' => Http::response(['blocked' => null, 'business' => ['name' => 'XYZ Trading', 'host_url' => null], 'status' => 'success']),
    ]);

    failTimes(3);

    expect(BusinessAddress::business())->toBeNull()
        ->and(BusinessAddress::erp())->toBe('https://erp.sylloo.dev');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://erp.sylloo.dev/pos/api/v1/ping');
});

it('does not leave the business host over an HTTP refusal', function () {
    activateOn($this->device, 'https://erp.sylloo.dev', 'https://xyz.sylloo.dev');
    Http::fake(['https://xyz.sylloo.dev/*' => Http::response(['message' => 'Server Error'], 503)]);

    failTimes(5);

    expect(BusinessAddress::business())->toBe('https://xyz.sylloo.dev');
    Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), 'https://erp.sylloo.dev'));
});

it('keeps the till offline when the central address gives no answer either', function () {
    activateOn($this->device, 'https://erp.sylloo.dev', 'https://dead.sylloo.dev');
    Http::fake(['*' => Http::failedConnection()]);

    failTimes(3);

    expect(BusinessAddress::business())->toBe('https://dead.sylloo.dev')
        ->and($this->device->deviceKey())->toBe('device-key-1');
});

it('never falls back from a test build to the production ERP default', function () {
    activateOn($this->device, 'https://sylloo.app', 'https://dead.sylloo.app');
    Http::fake(['*' => Http::failedConnection()]);

    failTimes(6);

    expect(BusinessAddress::fallbackCentral())->toBeNull();
    Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), 'https://sylloo.app'));
});

it('never falls back to a central address the till was not activated against', function () {
    activateOn($this->device, 'https://erp.sylloo.dev', 'https://dead.sylloo.dev');
    config(['erp.base_url' => 'https://other.sylloo.dev']);
    Http::fake(['*' => Http::failedConnection()]);

    failTimes(6);

    expect(BusinessAddress::fallbackCentral())->toBeNull();
    Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), 'https://other.sylloo.dev'));
});

it('lets a till activated before this version fall back only on a production build to the production ERP', function () {
    activateTill($this->device, ['host_url' => 'https://dead.sylloo.app']);

    expect(BusinessAddress::fallbackCentral())->toBeNull();

    config(['erp.base_url' => 'https://erp.sylloo.dev']);
    expect(BusinessAddress::fallbackCentral())->toBeNull();

    app()['env'] = 'production';
    expect(BusinessAddress::fallbackCentral())->toBeNull();

    config(['erp.base_url' => 'https://sylloo.app']);
    expect(BusinessAddress::fallbackCentral())->toBe('https://sylloo.app');
});

it('keeps the central address of an activation at the portal door', function () {
    config(['erp.base_url' => 'https://erp.sylloo.dev', 'sylloo-pos-core.addresses.portal_url' => 'https://portal.sylloo.dev']);
    Http::fake(['https://portal.sylloo.dev/device/v1/activate' => Http::response(['device_key' => 'k', 'mode' => 'live'], 201)]);

    deviceCalls()->activateDevice(['code' => '1111222233334444']);

    expect($this->device->get(BusinessAddress::ACTIVATED_CENTRAL_SETTING))->toBe('https://erp.sylloo.dev');
});
