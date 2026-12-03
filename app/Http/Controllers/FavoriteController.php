<?php

namespace App\Http\Controllers;

use App\Models\Favorite;
use App\Models\Property;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\PublicPropertyPresenter;
use App\Support\RopGroupAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FavoriteController extends Controller
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly PublicPropertyPresenter $publicProperties,
    ) {}

    // Получить список избранных текущего пользователя
    public function index()
    {
        $propertyRelations = array_map(
            fn (string $relation): string => 'property.'.$relation,
            $this->publicProperties->relations()
        );
        $favorites = Favorite::where('user_id', auth()->id())
            ->where('entity_type', 'property')
            ->whereHas('property', function ($properties) {
                $properties->publicSearchable();
                if (auth()->user()?->usesAssignedGroupScope()) {
                    app(RopGroupAccess::class)->scope($properties, auth()->user(), 'properties.branch_group_id', 'properties.branch_id');
                }
            })
            ->with($propertyRelations)
            ->get();

        $controls = app(\App\Services\Crm\OwnerCallService::class)->forProperties(
            new \Illuminate\Database\Eloquent\Collection($favorites->pluck('property')->all()), auth()->user());

        return response()->json($favorites->map(function (Favorite $favorite) use ($controls): array {
            $payload = $favorite->only([
                'id', 'user_id', 'property_id', 'entity_type', 'entity_id', 'created_at', 'updated_at',
            ]);
            $payload['property'] = $this->publicProperties->presentCard($favorite->property);
            if (isset($controls[$favorite->property_id])) {
                $payload['property']['owner_call_control'] = $controls[$favorite->property_id];
            }
            // Preserve the legacy mobile key with the same minimal, assigned-agent projection.
            $payload['property']['agent'] = $payload['property']['responsible_agent'];

            return $payload;
        })->values())->header('Cache-Control', 'private, no-store');
    }

    // Добавить объект в избранное
    public function store(Request $request)
    {
        $data = $request->validate(['property_id' => 'required|integer']);

        return DB::transaction(function () use ($data) {
            $actor = User::query()->lockForUpdate()->findOrFail(auth()->id());
            auth()->setUser($actor);
            $property = Property::query()->publicSearchable()->lockForUpdate()->findOrFail($data['property_id']);
            app(RopGroupAccess::class)->ensureVisible($actor, $property);

            $favorite = Favorite::firstOrCreate([
                'user_id' => auth()->id(),
                'property_id' => $data['property_id'],
            ]);

            if ($favorite->wasRecentlyCreated) {
                $this->notifications->handleFavoriteAdded($favorite->fresh(['property.agent.role', 'property.creator.role', 'user.role']));
            }

            return response()->json($favorite, 201);
        });
    }

    // Удалить объект из избранного
    public function destroy($id)
    {
        return DB::transaction(function () use ($id) {
            $actor = User::query()->lockForUpdate()->findOrFail(auth()->id());
            auth()->setUser($actor);
            if ($actor->usesAssignedGroupScope()) {
                $property = Property::query()->lockForUpdate()->findOrFail($id);
                app(RopGroupAccess::class)->ensureVisible($actor, $property);
            }
            $favorite = Favorite::where('user_id', auth()->id())
                ->where('property_id', $id)
                ->first();

            if (! $favorite) {
                return response()->json(['message' => 'Не найдено'], 404);
            }

            $favorite->delete();

            return response()->json(['message' => 'Удалено из избранного']);
        });
    }
}
