<?php

namespace Autoznetwork\AutozNetwork\Resources;

use Autoznetwork\AutozNetwork\Requests\Valuations\EstimateVehicleValueRequest;

/**
 * Vehicle values from the organization's valuation books.
 */
class ValuationResource extends BaseResource
{
    /**
     * What a vehicle not in stock is worth today: `estimate` holds the book,
     * trade-in and retail values and where they came from (`book`, `cache`
     * or `inventory`), or is null with a `reason` (`no_valuation_book`,
     * `not_priced`). Throws on a 403 when the organization does not have
     * the Appraisals add-on.
     *
     * @return array{estimate: array<string, mixed>|null, reason: string|null}
     */
    public function estimate(string $vin, int $mileage, ?string $trim = null, ?int $locationId = null): array
    {
        return $this->connector->send(new EstimateVehicleValueRequest($vin, $mileage, $trim, $locationId))->json();
    }
}
