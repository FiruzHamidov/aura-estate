<?php

namespace Tests\Unit;

use App\Services\PropertyDuplicate\AddressNormalizer;
use App\Services\PropertyDuplicate\DuplicateDecisionEngine;
use App\Services\PropertyDuplicate\PhotoComparisonService;
use App\Services\PropertyDuplicate\PropertySimilarityScorer;
use PHPUnit\Framework\TestCase;

final class DuplicateDecisionEngineTest extends TestCase
{
    public function test_photo_labels_filter_shared_areas_without_upgrading_unknown_images(): void
    {
        $classifier = \App\Services\PropertyDuplicate\PhotoCategories::class;
        $sets = [[['id'=>1],['id'=>2]],[['id'=>3],['id'=>4]]];
        $result = ['types_a'=>['lift','kitchen'],'types_b'=>['stairs','kitchen'],'private_a'=>[1,2],'private_b'=>[1,2]];
        $this->assertTrue($classifier::apply($result,$sets));
        $this->assertSame([2],$result['private_a']);
        $this->assertSame(['common_matches'=>1,'private_matches'=>1],$classifier::summarize([
            'ai'=>$result,'photos'=>['matches'=>[[1,3,0],[2,4,0],[5,6,0]]]]));
        $this->assertFalse($classifier::apply($result,$sets));
    }

    private function pair(string $a, string $b): array
    {
        $data = ['type_id' => 2, 'location_id' => 1, 'floor' => 8, 'total_area' => 78, 'total_floors' => 15, 'rooms' => 3];

        return (new PropertySimilarityScorer(new AddressNormalizer))->compare(['address' => $a] + $data, ['address' => $b] + $data) + ['legacy' => false];
    }

    public function test_distinct_units_and_sections_win_over_address_and_model_confidence(): void
    {
        $ai = ['confidence' => 0.99, 'contradictions' => [], 'matched_rooms' => ['kitchen', 'bathroom'], 'evidence' => ['windows', 'doorways'], 'decision' => 'same_property'];
        $engine = new DuplicateDecisionEngine;
        $photos = ['similar' => 0, 'exact' => 0, 'interiors' => 0];
        $pair = $this->pair('ул. У. Зокони 2', 'Убайди Зоконӣ, д. 2');
        $this->assertTrue($pair['candidate']);
        $this->assertSame('clarify', $engine->decide($pair, $photos));
        $this->assertSame('duplicate', $engine->decide($pair, $photos, $ai));
        $this->assertSame('clarify', $engine->decide($pair, $photos, ['matched_rooms' => ['kitchen', 'kitchen']] + $ai));
        $this->assertSame('clarify', $engine->decide($pair, $photos, ['contradictions' => ['windows']] + $ai));
        foreach (['кв', 'подъезд', 'блок'] as $name) {
            $pair = $this->pair("Рудаки 2 $name 11", "Рудаки 2 $name 12");
            $this->assertSame('different', $engine->decide($pair, $photos, $ai));
            $this->assertSame('clarify', $engine->decide($pair, ['similar' => 3] + $photos, $ai));
        }
    }

    public function test_repeated_unclassified_files_cannot_block_even_for_same_owner_and_unit(): void
    {
        $pair = $this->pair('Рудаки 2 кв 11', 'Рудаки 2 кв 11');
        $pair['owner'] = true;
        $this->assertSame('clarify', (new DuplicateDecisionEngine)->decide($pair, ['exact' => 6, 'similar' => 6, 'interiors' => 0]));
    }

    public function test_near_copies_are_counted_once_and_common_images_are_ignored(): void
    {
        $a = ['property_photo_id' => 1, 'image_type' => 'interior', 'sha256' => 'a', 'phash' => '123456789abcdef0', 'dhash' => '123456789abcdef0', 'is_common_image' => false];
        $b = ['property_photo_id' => 2, 'sha256' => 'b', 'phash' => '123456789abcdef3'] + $a;
        $service = new PhotoComparisonService;
        foreach (['yard', 'entrance', 'common_area', 'facade', 'elevator'] as $type) {
            $this->assertSame(0, $service->compare([$a], [['image_type' => $type] + $b])['similar']);
        }
        $result = $service->compare([$a, $a], [$b, $b]);
        $this->assertSame(1, $result['similar']);
        $this->assertSame(0, $result['exact']);
        $this->assertSame(0, $service->compare([$a], [['is_common_image' => true] + $b])['similar']);
    }
}
