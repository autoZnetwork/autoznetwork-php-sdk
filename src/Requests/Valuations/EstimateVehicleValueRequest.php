<?php

namespace Autoznetwork\AutozNetwork\Requests\Valuations;

use Autoznetwork\AutozNetwork\Traits\RequiresEntityId;
use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Body\HasJsonBody;

/**
 * What a vehicle that is not in the organization's stock is worth today,
 * from its VIN and an estimated mileage. Needs the Appraisals add-on: without
 * it the API answers 403 with `code: addon_not_enabled`.
 */
class EstimateVehicleValueRequest extends Request implements HasBody
{
    use HasJsonBody;
    use RequiresEntityId;

    protected Method $method = Method::POST;

    public function __construct(
        protected readonly string $vin,
        protected readonly int $mileage,
        protected readonly ?string $trim = null,
        protected readonly ?int $locationId = null,
    ) {}

    public function resolveEndpoint(): string
    {
        return '/valuations/estimate';
    }

    /**
     * @return array<string, mixed>
     */
    protected function defaultBody(): array
    {
        return array_filter([
            'vin' => $this->vin,
            'mileage' => $this->mileage,
            'trim' => $this->trim,
            'location_id' => $this->locationId,
        ], fn (mixed $value): bool => $value !== null);
    }
}
