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
        if ($decision === 'clarify' && ! $pair['identity'] && ! $pair['owner'] && ! $pair['legacy']
            && ! $pair['shared_photos'] && ! $photo['similar'] && $pair['conflicts'] === ['floor']
            && isset($pair['signals']['house'],$pair['signals']['total_floors'])
            && $source->floor > 0 && $other->floor > 0 && max($source->floor, $other->floor) <= $source->total_floors
            && ! empty($source->owner_phone) && ! empty($other->owner_phone)
            && $ai && $ai['decision'] !== 'same_property' && ($ai['source'] ?? '') !== 'shared_interiors'
            && (($ai['decision'] === 'different_property' && $ai['confidence'] >= .75)
                || (abs($source->floor - $other->floor) >= 3 && empty($pair['signals']['description'])))) {
            $decision = 'different';
        }
        // Never automatically point at a provisional or closed listing.
        if ($decision === 'duplicate' && ($other->publication_status !== 'published' || $other->requiresExplicitReopening() || ($other->deal_status ?? 'available') !== 'available' || $other->moderation_status === 'deposit')) {
            $decision = 'clarify';
        }

        return $pair + ['photos' => $photo, 'ai' => $ai, 'decision' => $decision];
    }
}
