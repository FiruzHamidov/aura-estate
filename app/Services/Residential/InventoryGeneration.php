<?php

namespace App\Services\Residential;

use App\Models\NewBuilding;
use App\Models\ResidentialFloorTemplate;
use App\Models\ResidentialGenerationBatch;
use App\Models\User;
use App\Services\Crm\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class InventoryGeneration
{
    public const FIELDS = ['layout_id', 'rooms', 'area', 'living_area', 'kitchen_area', 'ceiling_height', 'bathrooms', 'pricing_basis', 'price_per_sqm', 'total_price', 'price_on_request', 'availability_status', 'finishing', 'window_view'];

    public function __construct(private ResidentialAccess $access, private InventoryCandidateValidator $validator, private InventoryWriter $writer, private AuditLogger $audit) {}

    public function positions(array $positions, NewBuilding $building): array
    {
        $rules = ['positions' => 'required|array|min:1|max:500', 'positions.*' => 'array:position_on_floor,'.implode(',', self::FIELDS), 'positions.*.position_on_floor' => 'required|integer|between:1,500|distinct'];
        $data = Validator::make(['positions' => $positions], $rules)->validate()['positions'];
        foreach ($data as &$position) {
            // Templates have no physical floor yet. Validate their values without a position.
            $this->validator->candidate($building, array_diff_key($position, ['position_on_floor' => true]) + ['new_building_id' => $building->id]);
        }
        unset($position);
        usort($data, fn ($a, $b) => $a['position_on_floor'] <=> $b['position_on_floor']);

        return $data;
    }

    public function preview(User $actor, NewBuilding $building, array $input): ResidentialGenerationBatch
    {
        abort_unless(config('residential.generation_enabled', true), 503, 'Массовое создание временно отключено. Существующие квартиры сохранены.');
        $this->access->ensureManage($actor, $building);
        $data = Validator::make($input, [
            'request_key' => 'required|uuid', 'building_version' => 'required|integer|min:1', 'inventory_revision' => 'required|integer|min:1',
            'block_id' => 'required|integer|min:1', 'entrance_id' => 'required|integer|min:1', 'entrance_version' => 'required|integer|min:1',
            'floors' => 'required|array|min:1|max:201', 'floors.*' => 'integer|between:0,200|distinct',
            'positions' => 'required_without:template_id|prohibits:template_id|array|min:1|max:500',
            'template_id' => 'nullable|integer|min:1', 'template_version' => 'required_with:template_id|integer|min:1',
            'numbering' => 'required|array:mode,first_number,step,prefix,pad', 'numbering.mode' => 'required|in:sequential,single_position,floor_prefix,manual',
            'numbering.first_number' => 'required_if:numbering.mode,sequential,single_position|integer|min:0|max:999999999',
            'numbering.step' => 'required_if:numbering.mode,single_position|integer|min:1|max:1000000', 'numbering.prefix' => 'nullable|string|max:30', 'numbering.pad' => 'sometimes|integer|between:1,4',
            'defaults' => 'sometimes|array:availability_status', 'defaults.availability_status' => 'sometimes|in:available,reserved,sold,withdrawn',
            'overrides' => 'sometimes|array|max:1000', 'overrides.*' => 'array:row_key,skip,number,'.implode(',', self::FIELDS),
            'overrides.*.row_key' => 'required|string|distinct', 'overrides.*.skip' => 'sometimes|boolean', 'overrides.*.number' => 'sometimes|string|max:50',
        ])->validate();

        return DB::transaction(function () use ($actor, $building, $data) {
            $parent = NewBuilding::query()->lockForUpdate()->findOrFail($building->id);
            $this->access->ensureManage($actor, $parent);
            abort_if($parent->publication_status === 'archived', 409, 'Сначала восстановите ЖК из архива.');
            $hash = hash('sha256', json_encode($this->canonical($data), JSON_THROW_ON_ERROR));
            $existing = ResidentialGenerationBatch::where('new_building_id', $parent->id)->where('actor_id', $actor->id)->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless(hash_equals($existing->request_hash, $hash), 409, 'REQUEST_KEY_REUSED: изменённый пакет требует нового ключа.');

                return $existing;
            }
            abort_unless((int) $parent->version === $data['building_version'] && (int) $parent->inventory_revision === $data['inventory_revision'], 409, 'INVENTORY_CHANGED: обновите ЖК перед проверкой.');
            $entrance = $parent->entrances()->where('block_id', $data['block_id'])->findOrFail($data['entrance_id']);
            abort_unless((int) $entrance->version === $data['entrance_version'], 409, 'STRUCTURE_CHANGED: обновите подъезд.');
            $template = isset($data['template_id']) ? ResidentialFloorTemplate::where('new_building_id', $parent->id)->findOrFail($data['template_id']) : null;
            if ($template) {
                abort_unless($template->version === $data['template_version'], 409, 'Шаблон изменился. Обновите его.');
            }
            $positions = $this->positions($template?->positions ?? $data['positions'], $parent);
            if ($data['numbering']['mode'] === 'single_position' && count($positions) !== 1) {
                throw ValidationException::withMessages(['positions' => 'Для серии выберите одну позицию.']);
            }
            $floors = $data['floors'];
            sort($floors);
            if (count($positions) * count($floors) > 1000) {
                throw ValidationException::withMessages(['floors' => 'Не более 1000 квартир за операцию.']);
            }
            foreach ($floors as $floor) {
                if ($floor < $entrance->residential_floor_from || $floor > $entrance->residential_floor_to || in_array($floor, $entrance->technical_floors ?? [], true)) {
                    throw ValidationException::withMessages(['floors' => 'Выберите только жилые этажи этого подъезда.']);
                }
            }
            $overrides = collect($data['overrides'] ?? [])->keyBy('row_key')->all();
            $known = [];
            $numbers = [];
            $rows = [];
            $report = [];
            $counts = ['candidates' => 0, 'create' => 0, 'skip' => 0, 'conflict' => 0, 'error' => 0];
            foreach ($floors as $fi => $floor) {
                foreach ($positions as $pi => $position) {
                    $key = $entrance->id.':'.$floor.':'.$position['position_on_floor'];
                    $known[$key] = true;
                    $override = $overrides[$key] ?? [];
                    $skip = $override['skip'] ?? false;
                    $mode = $data['numbering']['mode'];
                    $number = match ($mode) {
                        'sequential' => (string) ($data['numbering']['first_number'] + $fi * count($positions) + $pi),
                        'single_position' => (string) ($data['numbering']['first_number'] + $fi * $data['numbering']['step']),
                        'floor_prefix' => ($data['numbering']['prefix'] ?? '').$floor.str_pad((string) $position['position_on_floor'], $data['numbering']['pad'] ?? 2, '0', STR_PAD_LEFT),
                        default => '',
                    };
                    $values = array_replace($data['defaults'] ?? [], $position, array_diff_key($override, ['row_key' => true, 'skip' => true]));
                    $values = array_replace($values, ['new_building_id' => $parent->id, 'block_id' => $data['block_id'], 'entrance_id' => $entrance->id, 'floor' => $floor, 'number' => trim((string) ($override['number'] ?? $number)), 'publication_status' => 'draft']);
                    $values['availability_status'] ??= 'available';
                    $values['name'] = 'Квартира №'.$values['number'];
                    $action = $skip ? 'skip' : 'create';
                    $errors = [];
                    try {
                        // Skip permits an occupied slot, but never a foreign layout or invalid data.
                        $check = $skip ? array_diff_key($values, ['number' => true, 'position_on_floor' => true]) : $values;
                        if (! $skip && $values['number'] === '') {
                            throw ValidationException::withMessages(['number' => 'Укажите номер квартиры.']);
                        }
                        $validated = $this->validator->candidate($parent, $check);
                        $values = array_replace($values, $validated);
                        if (! $skip && isset($numbers[$values['number']])) {
                            throw ValidationException::withMessages(['number' => 'Номер повторяется внутри пакета.']);
                        }
                        if (! $skip) {
                            $numbers[$values['number']] = true;
                        }
                    } catch (ValidationException $e) {
                        $errors = $e->errors();
                        $action = isset($errors['number']) || isset($errors['position_on_floor']) ? 'conflict' : 'error';
                    }
                    $counts['candidates']++;
                    $counts[$action]++;
                    $rows[] = ['row_key' => $key, 'action' => $action, 'data' => $values];
                    $report[] = ['row_key' => $key, 'action' => $action, 'errors' => $errors] + $values;
                }
            }
            if (array_diff_key($overrides, $known)) {
                throw ValidationException::withMessages(['overrides' => 'Исключение ссылается на невыбранную позицию.']);
            }

            return ResidentialGenerationBatch::create([
                'new_building_id' => $parent->id, 'actor_id' => $actor->id, 'request_key' => $data['request_key'], 'request_hash' => $hash,
                'status' => $counts['error'] + $counts['conflict'] ? 'invalid' : 'preview', 'source' => $data,
                'resolved_rows' => $rows, 'report' => $report, 'counts' => $counts,
                'dependency_versions' => ['building' => (int) $parent->version, 'inventory' => (int) $parent->inventory_revision, 'template' => $template?->version],
                'expires_at' => now()->addMinutes(15),
            ]);
        }, 3);
    }

    public function apply(User $actor, NewBuilding $building, int $id, string $hash): ResidentialGenerationBatch
    {
        abort_unless(config('residential.generation_enabled', true), 503, 'Массовое создание временно отключено. Существующие квартиры сохранены.');
        $this->access->ensureManage($actor, $building);

        return DB::transaction(function () use ($actor, $building, $id, $hash) {
            $parent = NewBuilding::query()->lockForUpdate()->findOrFail($building->id);
            $this->access->ensureManage($actor, $parent);
            $batch = ResidentialGenerationBatch::where('new_building_id', $parent->id)->where('actor_id', $actor->id)->lockForUpdate()->findOrFail($id);
            abort_unless(hash_equals($batch->request_hash, $hash), 409, 'Предпросмотр не соответствует подтверждению.');
            if ($batch->status === 'applied') {
                return $batch;
            }
            abort_if($parent->publication_status === 'archived', 409, 'ЖК архивирован.');
            abort_unless($batch->status === 'preview' && $batch->expires_at->isFuture(), 409, 'PREVIEW_EXPIRED: исправьте ошибки или создайте новый предпросмотр.');
            $versions = $batch->dependency_versions;
            abort_unless($versions['building'] === (int) $parent->version && $versions['inventory'] === (int) $parent->inventory_revision, 409, 'INVENTORY_CHANGED: ничего не создано. Проверьте заново.');
            if (isset($batch->source['template_id'])) {
                $t = ResidentialFloorTemplate::where('new_building_id', $parent->id)->find($batch->source['template_id']);
                abort_unless($t && $t->version === $versions['template'], 409, 'Шаблон изменён или удалён.');
            }
            try {
                foreach ($batch->resolved_rows as $row) {
                    if ($row['action'] === 'create') {
                        $this->validator->candidate($parent, $row['data']);
                    }
                }
            } catch (ValidationException) {
                abort(409, 'INVENTORY_CHANGED: номер или позиция уже заняты. Ничего не создано.');
            }
            $ids = [];
            foreach ($batch->resolved_rows as $row) {
                if ($row['action'] !== 'create') {
                    continue;
                }
                $unit = $this->writer->unit($actor, $parent, $row['data'] + ['change_reason' => 'Массовое создание #'.$batch->id]);
                $ids[$row['row_key']] = $unit->id;
            }
            $batch->update(['status' => 'applied', 'applied_at' => now(), 'result' => ['counts' => $batch->counts, 'unit_ids' => $ids, 'inventory_revision' => $parent->fresh()->inventory_revision]]);
            $this->audit->log($batch, $actor, 'residential.generation.applied', [], $batch->counts, 'Подтверждённое массовое создание', ['new_building_id' => $parent->id]);

            return $batch->refresh();
        }, 3);
    }

    private function canonical(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as &$child) {
            if (is_array($child)) {
                $child = $this->canonical($child);
            }
        }

        return $value;
    }
}
