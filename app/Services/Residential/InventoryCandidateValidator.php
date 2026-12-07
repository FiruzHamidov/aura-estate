<?php

namespace App\Services\Residential;

use App\Models\DeveloperUnit;
use App\Models\NewBuilding;
use App\Models\NewBuildingEntrance;
use App\Models\UnitLayout;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class InventoryCandidateValidator
{
    public function candidate(NewBuilding $building, array $input): array
    {
        $rules = InventoryRules::unit(false);
        $rules['rooms'] = 'required|integer|between:0,20';
        $rules['area'] = 'required|numeric|gt:0|max:99999999.99';
        $data = Validator::make($input, $rules)->validate();
        $unit = new DeveloperUnit($data);
        $this->links($unit, $building);
        foreach (['living_area', 'kitchen_area'] as $field) {
            if ($unit->$field !== null && (float) $unit->$field > (float) $unit->area) {
                throw ValidationException::withMessages([$field => 'Значение превышает общую площадь.']);
            }
        }

        return array_replace($data, app(UnitPrice::class)->calculate($data));
    }

    public function links(DeveloperUnit $unit, NewBuilding $building): void
    {
        if ($unit->block_id && ! $building->blocks()->whereNull('archived_at')->whereKey($unit->block_id)->exists()) {
            throw ValidationException::withMessages(['block_id' => 'Корпус не принадлежит ЖК или архивирован.']);
        }
        if ($unit->layout_id && ! UnitLayout::query()->where('new_building_id', $building->id)->whereKey($unit->layout_id)->exists()) {
            throw ValidationException::withMessages(['layout_id' => 'Планировка не принадлежит ЖК.']);
        }
        if ($unit->entrance_id) {
            $entrance = NewBuildingEntrance::query()->where('new_building_id', $building->id)->where('block_id', $unit->block_id)->find($unit->entrance_id);
            if (! $entrance) {
                throw ValidationException::withMessages(['entrance_id' => 'Подъезд не принадлежит выбранному корпусу.']);
            }
            if ($unit->floor !== null && ($unit->floor < $entrance->residential_floor_from || $unit->floor > $entrance->residential_floor_to || in_array((int) $unit->floor, $entrance->technical_floors ?? [], true))) {
                throw ValidationException::withMessages(['floor' => 'Укажите жилой этаж этого подъезда.']);
            }
            $siblings = $building->units()->where('entrance_id', $entrance->id)->when($unit->exists, fn ($q) => $q->whereKeyNot($unit->id));
            if ($unit->number !== null && $unit->number !== '' && (clone $siblings)->where('number', $unit->number)->exists()) {
                throw ValidationException::withMessages(['number' => 'Номер уже занят в этом подъезде.']);
            }
            if ($unit->position_on_floor !== null && ($unit->floor === null || (clone $siblings)->where('floor', $unit->floor)->where('position_on_floor', $unit->position_on_floor)->exists())) {
                throw ValidationException::withMessages(['position_on_floor' => 'Укажите свободную позицию на жилом этаже.']);
            }
        } elseif ($unit->position_on_floor !== null || $unit->number !== null) {
            throw ValidationException::withMessages(['entrance_id' => 'Для номера и позиции выберите подъезд.']);
        }
        if ($unit->external_id !== null && $unit->external_id !== '' && $building->units()->where('external_id', $unit->external_id)->when($unit->exists, fn ($q) => $q->whereKeyNot($unit->id))->exists()) {
            throw ValidationException::withMessages(['external_id' => 'Внешний ID уже используется в этом ЖК.']);
        }
    }
}
