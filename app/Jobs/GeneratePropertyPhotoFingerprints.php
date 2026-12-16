<?php

namespace App\Jobs;

use App\Models\Property;
use App\Services\PropertyDuplicate\PhotoFingerprintService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class GeneratePropertyPhotoFingerprints implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $propertyId) {}

    public function handle(PhotoFingerprintService $photos): array
    {
        $property = Property::find($this->propertyId);

        return $property ? $photos->forProperty($property) : [];
    }
}
