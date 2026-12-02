<?php

namespace App\Services\Bigu;

use App\Models\Property;
use Illuminate\Database\Eloquent\Builder;

class Catalog
{
    public function query(): Builder
    {
        // Explicit output fields: never serialize the internal property model.
        return Property::query()->publicSearchable()->select([
            'id', 'title', 'type_id', 'location_id', 'district', 'offer_type', 'rooms',
            'total_area', 'price', 'discount_price', 'currency', 'updated_at',
        ])->with(['type:id,name', 'location:id,city']);
    }

    public function project(Property $property): array
    {
        return [
            'id' => $property->id,
            'title' => $property->title,
            'type' => ['id' => $property->type_id, 'name' => $property->type?->name],
            'location' => ['id' => $property->location_id, 'city' => $property->location?->city, 'district' => $property->district],
            'offer_type' => $property->offer_type,
            'rooms' => $property->rooms,
            'total_area' => $property->total_area,
            'price' => (string) $property->price,
            'effective_price' => (string) (($property->discount_price ?? 0) > 0 ? $property->discount_price : $property->price),
            'currency' => $property->currency,
            'url' => rtrim(config('app.front_url', 'https://aura.tj'), '/').'/apartment/'.$property->id,
            'updated_at' => $property->updated_at?->toIso8601String(),
        ];
    }
}
