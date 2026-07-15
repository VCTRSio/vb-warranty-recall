<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;

require_once __DIR__.'/wr_bootstrap.php';

/**
 * NHTSA lookup proxies (/api/v1/recall/lookup/*), session-authed (NOT public) and returning the
 * ApiResponse envelope. Ports core lookupVin / lookupByVehicle / listRecallModelYears /
 * listRecallMakes / listRecallModels; NHTSA is Http::fake()d. The inventory-match assertion on
 * lookupVin stays in the CORE suite — here the InventoryResolver degrades to a null inventoryVehicle
 * (inventory-hub absent from the standalone harness).
 */

beforeEach(function () {
    wrInstallSignedAndBoot(wrBindTenant(pluginTestUser('rooftop_owner')->id));
});

/** @param array<string, string|null> $pairs @return array<string, mixed> */
function recallVinBody(array $pairs): array
{
    $results = [];
    $id = 1;
    foreach ($pairs as $variable => $value) {
        $results[] = ['Variable' => $variable, 'VariableId' => $id++, 'Value' => $value, 'ValueId' => null];
    }

    return ['Count' => count($results), 'Message' => 'ok', 'SearchCriteria' => '', 'Results' => $results];
}

it('lookupVin decodes the VIN, lists recalls with severity, and degrades inventory to null (no inventory-hub)', function () {
    Http::fake([
        'vpic.nhtsa.dot.gov/*' => Http::response(recallVinBody(['Make' => 'HONDA', 'Model' => 'Civic', 'Model Year' => '2021'])),
        'api.nhtsa.gov/recalls/*' => Http::response([
            'Count' => 1,
            'Results' => [['NHTSACampaignNumber' => '21V001000', 'Component' => 'AIR BAGS', 'Consequence' => 'Airbag inflator may rupture causing injury or death.']],
        ]),
    ]);

    $res = $this->actingAs(pluginTestUser('rooftop_owner'))
        ->getJson('/api/v1/recall/lookup/vin?vin=1hgcv1f34la999888')
        ->assertOk()
        ->assertJsonPath('status', 'success');

    expect($res->json('data.vehicle.make'))->toBe('HONDA')
        ->and($res->json('data.vehicle.vin'))->toBe('1HGCV1F34LA999888')
        ->and($res->json('data.recalls'))->toHaveCount(1)
        ->and($res->json('data.recalls.0.NHTSACampaignNumber'))->toBe('21V001000')
        ->and($res->json('data.recalls.0.severity'))->toBe('high')
        ->and($res->json('data.inventoryVehicle'))->toBeNull();
});

it('lookupVin returns empty recalls when the vehicle has none', function () {
    Http::fake([
        'vpic.nhtsa.dot.gov/*' => Http::response(recallVinBody(['Make' => 'HONDA', 'Model' => 'Civic', 'Model Year' => '2021'])),
        'api.nhtsa.gov/recalls/*' => Http::response(['Count' => 0, 'Results' => []]),
    ]);

    $res = $this->actingAs(pluginTestUser('rooftop_owner'))
        ->getJson('/api/v1/recall/lookup/vin?vin=1HGCV1F34LA000000')->assertOk();

    expect($res->json('data.inventoryVehicle'))->toBeNull()->and($res->json('data.recalls'))->toBe([]);
});

it('lookupVin denies a user lacking recall.lookup.rooftop', function () {
    Http::fake();
    $this->actingAs(pluginTestUser('vendor'))
        ->getJson('/api/v1/recall/lookup/vin?vin=1HGCV1F34LA999888')->assertForbidden();
    Http::assertNothingSent();
});

it('lookupVin rejects a too-short VIN with 422', function () {
    Http::fake();
    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->getJson('/api/v1/recall/lookup/vin?vin=SHORT')->assertStatus(422);
});

it('lookupByVehicle lists recalls with severity for a make/model/year', function () {
    Http::fake([
        'api.nhtsa.gov/recalls/*' => Http::response([
            'Count' => 1,
            'Results' => [['NHTSACampaignNumber' => '22V999000', 'Component' => 'ENGINE', 'Consequence' => 'Engine may stall.']],
        ]),
    ]);

    $res = $this->actingAs(pluginTestUser('rooftop_owner'))
        ->getJson('/api/v1/recall/lookup/vehicle?make=Toyota&model=Camry&modelYear=2020')->assertOk();

    expect($res->json('data.recalls'))->toHaveCount(1)
        ->and($res->json('data.recalls.0.NHTSACampaignNumber'))->toBe('22V999000')
        ->and($res->json('data.recalls.0.severity'))->toBe('medium');
});

it('lookupByVehicle denies a user lacking recall.lookup.rooftop', function () {
    Http::fake();
    $this->actingAs(pluginTestUser('vendor'))
        ->getJson('/api/v1/recall/lookup/vehicle?make=Toyota&model=Camry&modelYear=2020')->assertForbidden();
});

it('listRecallModelYears returns deduped, numeric-desc years', function () {
    Http::fake([
        'api.nhtsa.gov/products/vehicle/modelYears*' => Http::response(['results' => [['modelYear' => '2021'], ['modelYear' => '2023'], ['modelYear' => '2021']]]),
    ]);

    $res = $this->actingAs(pluginTestUser('rooftop_owner'))
        ->getJson('/api/v1/recall/lookup/model-years')->assertOk();
    expect($res->json('data.years'))->toBe(['2023', '2021']);
});

it('listRecallMakes returns deduped, sorted makes for a model year', function () {
    Http::fake([
        'api.nhtsa.gov/products/vehicle/makes*' => Http::response(['results' => [['make' => 'FORD'], ['make' => 'acura'], ['make' => 'FORD']]]),
    ]);

    $res = $this->actingAs(pluginTestUser('rooftop_owner'))
        ->getJson('/api/v1/recall/lookup/makes?modelYear=2021')->assertOk();
    expect($res->json('data.makes'))->toBe(['FORD', 'acura']);
});

it('listRecallModels returns deduped, sorted models for a make + model year', function () {
    Http::fake([
        'api.nhtsa.gov/products/vehicle/models*' => Http::response(['results' => [['model' => 'F-150'], ['model' => 'Bronco'], ['model' => 'F-150']]]),
    ]);

    $res = $this->actingAs(pluginTestUser('rooftop_owner'))
        ->getJson('/api/v1/recall/lookup/models?modelYear=2021&make=Ford')->assertOk();
    expect($res->json('data.models'))->toBe(['Bronco', 'F-150']);
});

it('the products dropdown endpoints deny a user lacking recall.lookup.rooftop', function () {
    Http::fake();
    $vendor = pluginTestUser('vendor');
    $this->actingAs($vendor)->getJson('/api/v1/recall/lookup/model-years')->assertForbidden();
    $this->actingAs($vendor)->getJson('/api/v1/recall/lookup/makes?modelYear=2021')->assertForbidden();
    $this->actingAs($vendor)->getJson('/api/v1/recall/lookup/models?modelYear=2021&make=Ford')->assertForbidden();
});
