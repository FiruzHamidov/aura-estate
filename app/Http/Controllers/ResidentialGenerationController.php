<?php

namespace App\Http\Controllers;

use App\Models\NewBuilding;
use App\Models\ResidentialFloorTemplate;
use App\Models\ResidentialGenerationBatch;
use App\Services\Crm\AuditLogger;
use App\Services\Residential\InventoryGeneration;
use App\Services\Residential\InventoryWriter;
use App\Services\Residential\ResidentialAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ResidentialGenerationController extends Controller
{
    public function __construct(private ResidentialAccess $access, private InventoryGeneration $generation) {}

    public function preview(Request $request, NewBuilding $new_building)
    {
        return response()->json($this->serialize($this->generation->preview($request->user(), $new_building, $request->all()), 1), 201);
    }

    public function apply(Request $request, NewBuilding $new_building, int $batch)
    {
        $data = $request->validate(['confirmed' => 'required|accepted', 'request_hash' => 'required|string|size:64']);

        return $this->serialize($this->generation->apply($request->user(), $new_building, $batch, $data['request_hash']), 1);
    }

    public function show(Request $request, NewBuilding $new_building, int $batch)
    {
        $this->access->ensureManage($request->user(), $new_building);
        $data = $request->validate(['page' => 'sometimes|integer|min:1']);

        return $this->serialize(ResidentialGenerationBatch::where('new_building_id', $new_building->id)->where('actor_id', $request->user()->id)->findOrFail($batch), $data['page'] ?? 1);
    }

    public function index(Request $request, NewBuilding $new_building)
    {
        $this->access->ensureManage($request->user(), $new_building);

        return ResidentialGenerationBatch::where('new_building_id', $new_building->id)->where('actor_id', $request->user()->id)->latest('id')->paginate(20, ['id', 'status', 'counts', 'created_at', 'expires_at', 'applied_at']);
    }

    private function serialize(ResidentialGenerationBatch $batch, int $page): array
    {
        return $batch->only(['id', 'status', 'request_hash', 'counts', 'result', 'expires_at', 'applied_at', 'dependency_versions']) + ['data' => array_slice($batch->report, ($page - 1) * 100, 100), 'current_page' => $page, 'last_page' => max(1, (int) ceil(count($batch->report) / 100)), 'total' => count($batch->report)];
    }

    public function templates(Request $request, NewBuilding $new_building)
    {
        $this->access->ensureManage($request->user(), $new_building);

        return ResidentialFloorTemplate::where('new_building_id', $new_building->id)->orderBy('name')->paginate(100);
    }

    public function template(Request $request, NewBuilding $new_building, int $template)
    {
        $this->access->ensureManage($request->user(), $new_building);

        return ResidentialFloorTemplate::where('new_building_id', $new_building->id)->findOrFail($template);
    }

    public function saveTemplate(Request $request, NewBuilding $new_building, ?int $template = null)
    {
        $this->access->ensureManage($request->user(), $new_building);
        $data = $request->validate(['name' => 'required|string|max:100', 'positions' => 'required|array|min:1|max:500', 'version' => ($template ? 'required' : 'sometimes').'|integer|min:1']);

        return DB::transaction(function () use ($request, $new_building, $template, $data) {
            $parent = NewBuilding::lockForUpdate()->findOrFail($new_building->id);
            $this->access->ensureManage($request->user(), $parent);
            abort_if($parent->publication_status === 'archived', 409, 'ЖК архивирован.');
            $record = $template ? ResidentialFloorTemplate::where('new_building_id', $parent->id)->lockForUpdate()->findOrFail($template) : new ResidentialFloorTemplate;
            if ($template) {
                app(InventoryWriter::class)->checkVersion($record, $data);
            }
            $record->fill(['new_building_id' => $parent->id, 'created_by' => $record->created_by ?? $request->user()->id, 'name' => $data['name'], 'positions' => $this->generation->positions($data['positions'], $parent), 'version' => $template ? $record->version + 1 : 1]);
            $record->save();
            app(AuditLogger::class)->log($record, $request->user(), $template ? 'residential.template.updated' : 'residential.template.created', [], ['version' => $record->version, 'positions_count' => count($record->positions)], null, ['new_building_id' => $parent->id]);

            return response()->json($record, $template ? 200 : 201);
        });
    }

    public function deleteTemplate(Request $request, NewBuilding $new_building, int $template)
    {
        $this->access->ensureManage($request->user(), $new_building);
        $data = $request->validate(['version' => 'required|integer|min:1']);

        return DB::transaction(function () use ($request, $new_building, $template, $data) {
            $parent = NewBuilding::lockForUpdate()->findOrFail($new_building->id);
            $this->access->ensureManage($request->user(), $parent);
            $record = ResidentialFloorTemplate::where('new_building_id', $parent->id)->lockForUpdate()->findOrFail($template);
            app(InventoryWriter::class)->checkVersion($record, $data);
            app(AuditLogger::class)->log($record, $request->user(), 'residential.template.deleted', ['version' => $record->version], [], null, ['new_building_id' => $parent->id]);
            $record->delete();

            return response()->noContent();
        });
    }
}
