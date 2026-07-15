<?php

use App\Support\OutboundUrl;
use Illuminate\Support\Facades\Http;
use Vctrs\Plugins\VbWarrantyRecall\Services\NhtsaClient;

require_once __DIR__.'/wr_bootstrap.php';

/**
 * NhtsaClient (PRESERVED verbatim on extraction) — vPIC decode + api.nhtsa.gov recalls/products,
 * the HIGH/MEDIUM keyword severity classifier + per-tenant custom-keyword merge, the Ford heavy-duty
 * alias fallback, and the OutboundUrl SSRF guard on every outbound URL. All HTTP is Http::fake()d so
 * the harness is deterministic (no network).
 *
 * @param  array<string, string|null>  $pairs
 * @return array<string, mixed>
 */
function nhtsaVinBody(array $pairs): array
{
    $results = [];
    $id = 1;
    foreach ($pairs as $variable => $value) {
        $results[] = [
            'Variable' => $variable,
            'VariableId' => $id++,
            'Value' => $value,
            'ValueId' => null,
        ];
    }

    return ['Count' => count($results), 'Message' => 'ok', 'SearchCriteria' => '', 'Results' => $results];
}

it('decodes a VIN and maps vPIC Results[0] fields (null-safe, trimmed, upper VIN)', function () {
    Http::fake([
        'vpic.nhtsa.dot.gov/*' => Http::response(nhtsaVinBody([
            'Make' => ' FORD ',
            'Model' => 'F-250',
            'Model Year' => '2021',
            'Vehicle Type' => 'TRUCK',
            'Body Class' => 'Pickup',
            'Engine Number of Cylinders' => '8',
            'Displacement (L)' => '6.7',
            'Fuel Type - Primary' => 'Diesel',
            'Drive Type' => '4WD',
            'Plant Country' => 'UNITED STATES (USA)',
            'Error Code' => '0',
            'Error Text' => null,
        ])),
    ]);

    $client = new NhtsaClient;
    $vehicle = $client->decodeVin(' 1ftfw1e85mfb77001 ');

    expect($vehicle['vin'])->toBe('1FTFW1E85MFB77001')
        ->and($vehicle['make'])->toBe('FORD')
        ->and($vehicle['model'])->toBe('F-250')
        ->and($vehicle['modelYear'])->toBe('2021')
        ->and($vehicle['vehicleType'])->toBe('TRUCK')
        ->and($vehicle['bodyClass'])->toBe('Pickup')
        ->and($vehicle['engineCylinders'])->toBe('8')
        ->and($vehicle['displacementL'])->toBe('6.7')
        ->and($vehicle['fuelTypePrimary'])->toBe('Diesel')
        ->and($vehicle['driveType'])->toBe('4WD')
        ->and($vehicle['plantCountry'])->toBe('UNITED STATES (USA)')
        ->and($vehicle['errorCode'])->toBe('0')
        ->and($vehicle['errorText'])->toBe('');

    Http::assertSent(fn ($request) => $request->url() ===
        'https://vpic.nhtsa.dot.gov/api/vehicles/DecodeVin/1FTFW1E85MFB77001?format=json');
});

it('returns empty strings for missing vPIC fields', function () {
    Http::fake([
        'vpic.nhtsa.dot.gov/*' => Http::response(nhtsaVinBody(['Make' => 'HONDA'])),
    ]);

    $vehicle = (new NhtsaClient)->decodeVin('1HGCV1F34LA999888');

    expect($vehicle['make'])->toBe('HONDA')
        ->and($vehicle['model'])->toBe('')
        ->and($vehicle['modelYear'])->toBe('');
});

it('fetches recalls by vehicle and parses Results', function () {
    Http::fake([
        'api.nhtsa.gov/recalls/*' => Http::response([
            'Count' => 1,
            'Message' => 'ok',
            'Results' => [[
                'NHTSACampaignNumber' => '21V001000',
                'Manufacturer' => 'Honda',
                'Component' => 'AIR BAGS',
                'Summary' => 'Airbag inflator may rupture.',
                'Consequence' => 'Injury or death.',
                'Remedy' => 'Replace inflator.',
                'ReportReceivedDate' => '2021-01-05',
                'PotentialNumberOfUnitsAffected' => 1234,
            ]],
        ]),
    ]);

    $recalls = (new NhtsaClient)->getRecallsByVehicle('Honda', 'Civic', 2021);

    expect($recalls)->toHaveCount(1)
        ->and($recalls[0]['NHTSACampaignNumber'])->toBe('21V001000')
        ->and($recalls[0]['Component'])->toBe('AIR BAGS');

    Http::assertSent(fn ($request) => str_starts_with(
        $request->url(),
        'https://api.nhtsa.gov/recalls/recallsByVehicle?'
    ) && str_contains($request->url(), 'make=Honda')
        && str_contains($request->url(), 'model=Civic')
        && str_contains($request->url(), 'modelYear=2021'));
});

it('also reads a lowercase results key from the recalls response', function () {
    Http::fake([
        'api.nhtsa.gov/recalls/*' => Http::response([
            'Count' => 1,
            'Message' => 'ok',
            'results' => [['NHTSACampaignNumber' => '22V999000']],
        ]),
    ]);

    $recalls = (new NhtsaClient)->getRecallsByVehicle('Toyota', 'Camry', 2020);

    expect($recalls)->toHaveCount(1)
        ->and($recalls[0]['NHTSACampaignNumber'])->toBe('22V999000');
});

it('returns [] when make/model/year are blank without hitting the network', function () {
    Http::fake();

    expect((new NhtsaClient)->getRecallsByVehicle('', 'Civic', 2021))->toBe([])
        ->and((new NhtsaClient)->getRecallsByVehicle('Honda', '  ', 2021))->toBe([]);

    Http::assertNothingSent();
});

it('applies the Ford heavy-duty alias fallback across candidate model queries', function () {
    Http::fake([
        'api.nhtsa.gov/recalls/recallsByVehicle?make=Ford&model=F-250&*' => Http::response(['Count' => 0, 'Results' => []]),
        'api.nhtsa.gov/recalls/recallsByVehicle?make=Ford&model=F-250%20SD&*' => Http::response(['Count' => 0, 'Results' => []]),
        'api.nhtsa.gov/recalls/recallsByVehicle?make=Ford&model=F-250%20SUPER%20DUTY&*' => Http::response([
            'Count' => 1,
            'Results' => [['NHTSACampaignNumber' => 'FORD-SD-1']],
        ]),
    ]);

    $recalls = (new NhtsaClient)->getRecallsByVehicle('Ford', 'F-250', 2021);

    expect($recalls)->toHaveCount(1)
        ->and($recalls[0]['NHTSACampaignNumber'])->toBe('FORD-SD-1');

    Http::assertSentCount(3);
    Http::assertSent(fn ($r) => str_contains($r->url(), 'model=F-250&'));
    Http::assertSent(fn ($r) => str_contains($r->url(), 'model=F-250%20SD&'));
    Http::assertSent(fn ($r) => str_contains($r->url(), 'model=F-250%20SUPER%20DUTY&'));
});

it('treats a 400/404 as "try the next alias" rather than an error', function () {
    Http::fake([
        'api.nhtsa.gov/recalls/recallsByVehicle?make=Ford&model=F-350&*' => Http::response('', 404),
        'api.nhtsa.gov/recalls/recallsByVehicle?make=Ford&model=F-350%20SD&*' => Http::response('', 400),
        'api.nhtsa.gov/recalls/recallsByVehicle?make=Ford&model=F-350%20SUPER%20DUTY&*' => Http::response([
            'Count' => 1,
            'Results' => [['NHTSACampaignNumber' => 'FORD-350-SD']],
        ]),
    ]);

    $recalls = (new NhtsaClient)->getRecallsByVehicle('Ford', 'F-350', 2022);

    expect($recalls)->toHaveCount(1)
        ->and($recalls[0]['NHTSACampaignNumber'])->toBe('FORD-350-SD');
});

it('does not add SD aliases for a non-heavy-duty Ford model', function () {
    Http::fake([
        'api.nhtsa.gov/recalls/*' => Http::response(['Count' => 0, 'Results' => []]),
    ]);

    (new NhtsaClient)->getRecallsByVehicle('Ford', 'F-150', 2021);

    Http::assertSentCount(1);
    Http::assertSent(fn ($r) => str_contains($r->url(), 'model=F-150&'));
});

it('lists model years (deduped, numeric-desc), makes and models (deduped, sorted)', function () {
    Http::fake([
        'api.nhtsa.gov/products/vehicle/modelYears*' => Http::response([
            'results' => [
                ['modelYear' => '2021'],
                ['modelYear' => '2023'],
                ['modelYear' => '2021'],
                ['modelYear' => ' '],
                ['modelYear' => null],
            ],
        ]),
        'api.nhtsa.gov/products/vehicle/makes*' => Http::response([
            'results' => [
                ['make' => 'FORD'],
                ['make' => 'acura'],
                ['make' => 'FORD'],
                ['make' => null],
            ],
        ]),
        'api.nhtsa.gov/products/vehicle/models*' => Http::response([
            'results' => [
                ['model' => 'F-150'],
                ['model' => 'Bronco'],
                ['model' => 'F-150'],
            ],
        ]),
    ]);

    $client = new NhtsaClient;

    expect($client->listModelYears())->toBe(['2023', '2021'])
        ->and($client->listMakes(2021))->toBe(['FORD', 'acura'])
        ->and($client->listModels('Ford', 2021))->toBe(['Bronco', 'F-150']);

    Http::assertSent(fn ($r) => str_contains($r->url(), 'products/vehicle/modelYears') && str_contains($r->url(), 'issueType=r'));
    Http::assertSent(fn ($r) => str_contains($r->url(), 'products/vehicle/makes') && str_contains($r->url(), 'modelYear=2021'));
    Http::assertSent(fn ($r) => str_contains($r->url(), 'products/vehicle/models')
        && str_contains($r->url(), 'make=Ford') && str_contains($r->url(), 'modelYear=2021'));
});

it('classifies severity by keyword (built-in high, custom high, medium, low)', function () {
    $client = new NhtsaClient;
    $custom = ['sudden', 'wheel'];

    expect($client->classifySeverity('Vehicle may catch FIRE while driving', []))->toBe('high')
        ->and($client->classifySeverity('brake hazard', []))->toBe('high')
        ->and($client->classifySeverity('the wheel may loosen', $custom))->toBe('high')
        ->and($client->classifySeverity('engine may stall', []))->toBe('medium')
        ->and($client->classifySeverity('a corrosion issue', []))->toBe('medium')
        ->and($client->classifySeverity('minor cosmetic label defect', []))->toBe('low');
});

it('guards every outbound URL through OutboundUrl (rejects a private/loopback host)', function () {
    expect(OutboundUrl::assertSafe('https://vpic.nhtsa.dot.gov/api/vehicles/DecodeVin/X?format=json'))
        ->toBeString()
        ->and(OutboundUrl::assertSafe('https://api.nhtsa.gov/recalls/recallsByVehicle?make=A'))
        ->toBeString();

    expect(fn () => OutboundUrl::assertSafe('https://127.0.0.1/api'))
        ->toThrow(InvalidArgumentException::class);
});
