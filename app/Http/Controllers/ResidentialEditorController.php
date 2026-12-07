<?php

namespace App\Http\Controllers;

use App\Models\NewBuilding;
use App\Models\User;
use App\Services\Residential\InventoryStatus;
use App\Services\Residential\InventoryWriter;
use App\Services\Residential\ResidentialAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ResidentialEditorController extends Controller
{
    public function __construct(private ResidentialAccess $access, private InventoryWriter $writer) {}

    public function draft(Request $request)
    {
        abort_unless($this->access->canCreate($request->user()), 403);
        $data = $request->validate(['request_key' => 'required|uuid', 'title' => 'required|string|max:255']);

        return DB::transaction(function () use ($request, $data) {
            $actor = User::lockForUpdate()->findOrFail($request->user()->id);
            abort_unless($this->access->canCreate($actor), 403);
            $record = NewBuilding::where('created_by', $actor->id)->where('draft_request_key', $data['request_key'])->first();
            if ($record) {
                $this->access->ensureManage($actor, $record);

                return response()->json($record);
            }
            $record = $this->writer->building($actor, ['title' => $data['title'], 'publication_status' => 'draft']);
            $record->draft_request_key = $data['request_key'];
            $record->save();

            return response()->json($record, 201);
        });
    }

    public function grid(Request $request, NewBuilding $new_building)
    {
        $this->access->ensureManage($request->user(), $new_building);
        $input = $request->validate(['block_id' => 'required|integer|min:1', 'entrance_id' => 'required|integer|min:1', 'floor_from' => 'required|integer|between:0,200', 'floor_to' => 'required|integer|between:0,200|gte:floor_from', 'rooms' => 'sometimes|array|max:21', 'rooms.*' => 'integer|between:0,20', 'availability_status' => 'sometimes|array|max:4', 'availability_status.*' => 'in:available,reserved,sold,withdrawn']);
        abort_if($input['floor_to'] - $input['floor_from'] >= 20, 422, 'Не более 20 этажей за запрос.');

        // Parent lock provides one revision for geometry, counts and cells.
        return DB::transaction(function () use ($request, $new_building, $input) {
            $parent = NewBuilding::lockForUpdate()->findOrFail($new_building->id);
            $this->access->ensureManage($request->user(), $parent);
            $parent->blocks()->whereNull('archived_at')->findOrFail($input['block_id']);
            $entrance = $parent->entrances()->where('block_id', $input['block_id'])->findOrFail($input['entrance_id']);
            $base = $parent->units()->where('entrance_id', $entrance->id);
            $cells = (clone $base)->whereBetween('floor', [$input['floor_from'], $input['floor_to']])->whereNotNull('position_on_floor')->orderByDesc('floor')->orderBy('position_on_floor')->get()->map(function ($unit) use ($input) {
                [$publication, $availability] = InventoryStatus::unit($unit->getAttributes());
                $rooms = InventoryStatus::rooms($unit->getAttributes());

                return $unit->only(['id', 'version', 'name', 'number', 'block_id', 'entrance_id', 'floor', 'position_on_floor', 'layout_id', 'area', 'total_price', 'price_per_sqm', 'price_on_request', 'currency']) + ['rooms' => $rooms, 'publication_status' => $publication, 'availability_status' => $availability, 'matches_filter' => (! isset($input['rooms']) || in_array($rooms, $input['rooms'], true)) && (! isset($input['availability_status']) || in_array($availability, $input['availability_status'], true))];
            });

            return ['entrance' => $entrance, 'cells' => $cells, 'inventory_revision' => $parent->inventory_revision, 'total' => $base->count(), 'matched_count' => $cells->where('matches_filter', true)->count(), 'incomplete_count' => $parent->units()->where('block_id', $input['block_id'])->where(fn ($q) => $q->whereNull('entrance_id')->orWhereNull('floor')->orWhereNull('position_on_floor'))->count(), 'window' => [$input['floor_from'], $input['floor_to']], 'has_more' => $input['floor_from'] > $entrance->residential_floor_from];
        });
    }

    public function readiness(Request $request, NewBuilding $new_building)
    {
        $this->access->ensureManage($request->user(), $new_building);
        $errors = $this->buildingErrors($new_building);
        $units = $new_building->units()->whereIn('publication_status', ['draft', 'rejected'])->orderBy('id')->limit(1000)->get();
        $unitErrors = [];
        foreach ($units as $unit) {
            if ($unit->rooms === null || (float) $unit->area <= 0) {
                $unitErrors[] = ['id' => $unit->id, 'message' => 'Подтвердите комнатность и площадь.'];
            }
        }

        return ['building_version' => $new_building->version, 'inventory_revision' => $new_building->inventory_revision, 'errors' => $errors, 'unit_errors' => $unitErrors, 'units' => $units->map->only(['id', 'version', 'number', 'floor', 'publication_status']), 'eligible_total' => $new_building->units()->whereIn('publication_status', ['draft', 'rejected'])->count(), 'warnings' => $new_building->photos()->exists() ? [] : ['Добавьте фотографии ЖК.']];
    }

    private function buildingErrors(NewBuilding $building): array
    {
        $errors = [];
        foreach (['title' => 'Название', 'location_id' => 'Город', 'address' => 'Адрес', 'responsible_agent_id' => 'Ответственный', 'data_verified_at' => 'Дата проверки'] as $key => $label) {
            if (empty($building->$key)) {
                $errors[$key] = $label.': заполните перед отправкой.';
            }
        }

        return $errors;
    }

    public function submit(Request $request, NewBuilding $new_building)
    {
        $this->access->ensureManage($request->user(), $new_building);
        $data = $request->validate(['version' => 'required|integer|min:1', 'inventory_revision' => 'required|integer|min:1', 'units' => 'present|array|max:1000', 'units.*.id' => 'required|integer|distinct|min:1', 'units.*.version' => 'required|integer|min:1']);

        return DB::transaction(function () use ($request, $new_building, $data) {
            $parent = NewBuilding::lockForUpdate()->findOrFail($new_building->id);
            $this->access->ensureManage($request->user(), $parent);
            $this->writer->checkVersion($parent, $data);
            abort_unless((int) $parent->inventory_revision === $data['inventory_revision'], 409, 'Фонд изменился. Повторите проверку.');
            abort_if($parent->publication_status === 'archived', 409, 'ЖК архивирован.');
            if ($errors = $this->buildingErrors($parent)) {
                throw \Illuminate\Validation\ValidationException::withMessages($errors);
            }
            foreach ($data['units'] as $target) {
                $unit = $parent->units()->lockForUpdate()->findOrFail($target['id']);
                $this->writer->checkVersion($unit, $target);
                abort_unless(in_array($unit->publication_status, ['draft', 'rejected', 'pending'], true), 409, 'Одна из квартир уже опубликована или архивирована.');
                abort_if($unit->rooms === null || (float) $unit->area <= 0, 422, 'Подтвердите комнатность и площадь квартир.');
                if ($unit->publication_status !== 'pending') {
                    $this->writer->unit($request->user(), $parent, ['version' => $unit->version, 'publication_status' => 'pending'], $unit);
                }
            }
            if (in_array($parent->publication_status, ['draft', 'rejected'], true)) {
                $this->writer->building($request->user(), ['version' => $parent->version, 'publication_status' => 'pending'], $parent);
            }

            return ['data' => $parent->fresh(), 'submitted' => count($data['units'])];
        });
    }
}
