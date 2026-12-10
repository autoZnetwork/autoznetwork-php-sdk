<?php

use Autoznetwork\AutozNetwork\Requests\Valuations\EstimateVehicleValueRequest;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

it('estimates a vehicle value from its VIN and mileage', function () {
    $mock = new MockClient([EstimateVehicleValueRequest::class => MockResponse::make([
        'estimate' => ['book' => 'MMR', 'trade_in' => 31000, 'retail' => 36500, 'source' => 'book'],
        'reason' => null,
    ])]);

    $answer = fakeAutozNetwork($mock, 7)->valuations()->estimate('1C4HJXFG5MW123456', 42000, trim: 'Rubicon');

    expect($answer['estimate']['trade_in'])->toBe(31000)
        ->and($mock->getLastPendingRequest()->getMethod()->value)->toBe('POST')
        ->and($mock->getLastPendingRequest()->getUrl())->toBe('https://api.autoznetwork.test/v1/valuations/estimate')
        ->and($mock->getLastPendingRequest()->body()->all())->toBe([
            'vin' => '1C4HJXFG5MW123456',
            'mileage' => 42000,
            'trim' => 'Rubicon',
        ]);
});

it('sends the location when one is named', function () {
    $mock = new MockClient([EstimateVehicleValueRequest::class => MockResponse::make(['estimate' => null, 'reason' => 'not_priced'])]);

    fakeAutozNetwork($mock, 7)->valuations()->estimate('1C4HJXFG5MW123456', 42000, locationId: 12);

    expect($mock->getLastPendingRequest()->body()->all())->toBe([
        'vin' => '1C4HJXFG5MW123456',
        'mileage' => 42000,
        'location_id' => 12,
    ]);
});
