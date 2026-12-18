<?php

namespace App\Services\PropertyDuplicate;

use App\Models\Property;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class CandidateFinder
{
    public function __construct(private PropertySimilarityScorer $scorer, private PhotoComparisonService $comparison) {}

    public function find(Property $source, array $known = [], array $photos = []): Collection
    {
        $samePhotos = $this->sharedPhotos($source->id, $photos);
        $matches = collect();
        Property::query()->whereKeyNot($source->id)
            ->whereNotIn('properties.id', PriorDuplicateDecisions::cleared($source->id))
            ->where('offer_type', $source->offer_type)
            ->where(fn ($query) => $query->where(fn ($active) => $active->publicSearchable())->orWhere('publication_status', 'pending'))
            ->whereNull('duplicate_of_property_id')
            ->whereNotIn('moderation_status', ['sold', 'deleted', 'archived', 'sold_by_owner', 'rented', 'draft', 'rejected', 'denied'])
            ->where(function ($q) use ($source, $known, $samePhotos) {
                $q->whereIn('id', [...$known, ...$samePhotos]);
                if ($source->total_area) {
                    $q->orWhereBetween('total_area', [$source->total_area - 2, $source->total_area + 2]);
                }
                if ($source->owner_client_id) {
                    $q->orWhere('owner_client_id', $source->owner_client_id);
                }
                if ($source->address) {
                    $q->orWhere('address', $source->address);
                }
                if ($source->residential_unit_id) {
                    $q->orWhere('residential_unit_id', $source->residential_unit_id);
                }
                if (app(AddressNormalizer::class)->parse($source->address)['unit']) {
                    $q->orWhere('type_id', $source->type_id);
                }
            })
            ->chunkById(200, function ($rows) use ($source, $matches, $known, $samePhotos) {
                foreach ($rows as $other) {
                    if ($other->publication_status === 'pending' && $other->hasClosedDealState()) {
                        continue;
                    }
                    $e = $this->scorer->compare($source->getAttributes(), $other->getAttributes());
                    $legacy = in_array($other->id, $known);
                    $photo = in_array($other->id, $samePhotos);
                    if (! $legacy && ! $photo && ! ($e['owner'] && $e['physical']) && (! $e['candidate'] || array_intersect(['house', 'location_id', 'type_id', 'residential_complex_id'], $e['conflicts']))) {
                        continue;
                    }
                    $matches->put($other->id, ['id' => $other->id, 'legacy' => $legacy, 'shared_photos' => $photo] + $e);
                }
            });

        return $matches->sortByDesc('score');
    }

    // For a pHash distance <= 6, one of four 16-bit bands must differ by at most
    // one bit. Use indexed lookups before checking both full hashes one-to-one.
    private function sharedPhotos(int $id, array $images): array
    {
        if (count($images) < 2) {
            return [];
        }
        $bands = [];
        foreach ($images as $image) {
            foreach (str_split($image['phash'], 4) as $i => $part) {
                $v = hexdec($part);
                $bands[$i][$v] = true;
                for ($bit = 0; $bit < 16; $bit++) {
                    $bands[$i][$v ^ (1 << $bit)] = true;
                }
            }
        }
        $matches = [];
        foreach ($bands as $i => $values) {
            $rows = DB::table('property_photo_fingerprints')->where('property_id', '!=', $id)
                ->where('is_common_image', false)->whereIn('image_type', ['unknown', 'interior'])
                ->whereIntegerInRaw('band_'.$i, array_keys($values))->get(['property_id', 'property_photo_id', 'phash', 'dhash', 'sha256', 'image_type', 'is_common_image']);
            foreach ($rows as $row) {
                $matches[$row->property_id][$row->property_photo_id] = (array) $row;
            }
        }

        return array_keys(array_filter($matches, fn ($rows) => count($rows) >= 2 && $this->comparison->compare($images,$rows)['similar'] >= 2));
    }
}
