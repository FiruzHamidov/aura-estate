<?php

namespace App\Jobs;

use App\Models\Property;
use App\Services\PropertyDuplicate\DuplicateProgress;
use App\Services\PropertyDuplicate\PropertyDuplicateAIService;

final class ReviewPropertyDuplicateWithAI
{
    public function __construct(private PropertyDuplicateAIService $service) {}

    public function handle(Property $source, Property $other, array $left, array $right, int &$calls, ?int $checkId = null): ?array
    {
        if (! config('property-duplicates.ai.enabled')) {
            return null;
        }

        $onRequest = $checkId ? fn (string $stage) => DuplicateProgress::stage($checkId, $stage) : null;
        $before = $calls;
        $vision = $this->service->review($source, $other, $left, $right, $calls, applyPublished: false, onRequest: $onRequest);
        if ($vision || $calls !== $before) {
            return $vision;
        }

        return $this->service->review($source, $other, $left, $right, $calls, true, onRequest: $onRequest);
    }
}
