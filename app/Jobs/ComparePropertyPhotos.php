<?php

namespace App\Jobs;

use App\Models\Property;
use App\Services\PropertyDuplicate\DuplicateDecisionEngine;
use App\Services\PropertyDuplicate\DuplicateProgress;
use App\Services\PropertyDuplicate\DuplicatePublicationGuard;
use App\Services\PropertyDuplicate\PhotoComparisonService;
use App\Services\PropertyDuplicate\PhotoFingerprintService;

final class ComparePropertyPhotos
{
    public function __construct(private PhotoFingerprintService $photos, private PhotoComparisonService $comparison, private DuplicateDecisionEngine $engine, private ReviewPropertyDuplicateWithAI $ai) {}

    public function handle(Property $source, Property $other, array $images, array $pair, int &$calls, bool $external, int $checkId): array
    {
        $pair['input_hash'] = DuplicatePublicationGuard::input($other);
        DuplicateProgress::stage($checkId, 'photos');
        $right = $this->photos->forProperty($other);
        $photo = $this->comparison->compare($images, $right);
        $decision = $this->engine->decide($pair, $photo);
        $ai = null;
        if ($external && $decision === 'clarify' && $calls < 2) {
            $ai = $this->ai->handle($source, $other, $images, $right, $calls, $checkId);
            if ($ai) {
                $decision = $this->engine->decide($pair, $photo, $ai);
            }
        }
        $decision = $this->engine->separateFloors($source, $other, $pair, $photo, $ai, $decision);
        // Never automatically point at a provisional or closed listing.
        if ($decision === 'duplicate' && ($other->publication_status !== 'published' || $other->requiresExplicitReopening() || ($other->deal_status ?? 'available') !== 'available' || $other->moderation_status === 'deposit')) {
            $decision = 'clarify';
        }

        return $pair + ['photos' => $photo, 'ai' => $ai, 'decision' => $decision];
    }
}
