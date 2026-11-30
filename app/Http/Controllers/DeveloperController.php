<?php

namespace App\Http\Controllers;

use App\Models\Developer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DeveloperController extends Controller
{
    /**
     * GET /developers
     * Параметры: search, status, sort (name|created_at), dir (asc|desc), per_page
     */
    public function index(Request $request)
    {
        return $this->listing($request, false);
    }

    public function adminIndex(Request $request)
    {
        $this->authorizeCatalogRead($request);

        return $this->listing($request, true);
    }

    private function listing(Request $request, bool $internal)
    {
        $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        $q = Developer::query()
            ->when(! $internal, fn ($query) => $query->where('moderation_status', 'approved'))
            ->when($request->filled('search'), function ($qq) use ($request) {
                $s = trim($request->string('search'));
                $qq->where(function ($w) use ($s) {
                    $w->where('name', 'like', "%{$s}%")
                        ->orWhere('phone', 'like', "%{$s}%")
                        ->orWhere('website', 'like', "%{$s}%");
                });
            })
            ->when($request->filled('status'), function ($qq) use ($request) {
                $qq->where('moderation_status', $request->string('status'));
            });

        $sort = $request->get('sort', 'created_at');
        $dir = $request->get('dir', 'desc');
        if (! in_array($sort, ['name', 'created_at'])) {
            $sort = 'created_at';
        }
        if (! in_array(strtolower($dir), ['asc', 'desc'])) {
            $dir = 'desc';
        }

        $q->orderBy($sort, $dir)->orderBy('id', $dir);

        $perPage = (int) $request->get('per_page', 15);

        return response()->json($q->paginate($perPage));
    }

    /**
     * POST /developers
     * Поддерживает загрузку файла 'logo' (multipart/form-data)
     */
    public function store(Request $request)
    {
        $nowYear = (int) date('Y');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => [new \App\Rules\InternationalPhoneNumber, 'nullable', 'string', 'max:50'],
            'under_construction_count' => ['nullable', 'integer', 'min:0'],
            'built_count' => ['nullable', 'integer', 'min:0'],
            'founded_year' => ['nullable', 'integer', 'min:1800', "max:{$nowYear}"],
            'total_projects' => ['nullable', 'integer', 'min:0'],
            'moderation_status' => ['nullable', Rule::in(['pending', 'approved', 'rejected', 'draft', 'deleted'])],
            'website' => ['nullable', 'string', 'max:255'],
            'facebook' => ['nullable', 'string', 'max:255'],
            'instagram' => ['nullable', 'string', 'max:255'],
            'telegram' => ['nullable', 'string', 'max:255'],
            // логотип как строковый путь, но можно принять файл:
            'logo_path' => ['nullable', 'string', 'max:255'],
            'logo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,svg', 'max:5120'],
            'description' => ['nullable', 'string'],
        ]);

        $this->validateProjectCounts($data);

        // загрузка файла логотипа, если пришел
        if ($request->hasFile('logo')) {
            $data['logo_path'] = $this->storeLogo($request);
        }

        // дефолты счётчиков
        $data['under_construction_count'] = $data['under_construction_count'] ?? 0;
        $data['built_count'] = $data['built_count'] ?? 0;
        $data['total_projects'] = $data['total_projects'] ?? 0;
        $data['moderation_status'] = $data['moderation_status'] ?? 'pending';

        try {
            $dev = Developer::create($data);
        } catch (\Throwable $exception) {
            if ($request->hasFile('logo')) $this->deleteLogo($data['logo_path']);
            throw $exception;
        }

        return response()->json($dev, 201);
    }

    /**
     * GET /developers/{developer}
     */
    public function show(Developer $developer)
    {
        abort_unless($developer->moderation_status === 'approved', 404);

        return response()->json($developer);
    }

    public function adminShow(Request $request, Developer $developer)
    {
        $this->authorizeCatalogRead($request);

        return response()->json($developer);
    }

    private function authorizeCatalogRead(Request $request): void
    {
        $user = $request->user();
        abort_unless($user && $user->status === 'active', 403);
        foreach (['catalogs.details.view', 'catalogs.entries.developers.manage', 'properties.create', 'properties.edit', 'new_buildings.manage'] as $permission) {
            if ($user->hasPermission($permission)) return;
        }
        abort(403);
    }

    /**
     * PUT/PATCH /developers/{developer}
     * Поддерживает замену логотипа через поле 'logo'
     */
    public function update(Request $request, Developer $developer)
    {
        $nowYear = (int) date('Y');

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'phone' => [new \App\Rules\InternationalPhoneNumber, 'nullable', 'string', 'max:50'],
            'under_construction_count' => ['nullable', 'integer', 'min:0'],
            'built_count' => ['nullable', 'integer', 'min:0'],
            'founded_year' => ['nullable', 'integer', 'min:1800', "max:{$nowYear}"],
            'total_projects' => ['nullable', 'integer', 'min:0'],
            'moderation_status' => ['nullable', Rule::in(['pending', 'approved', 'rejected', 'draft', 'deleted'])],
            'website' => ['nullable', 'string', 'max:255'],
            'facebook' => ['nullable', 'string', 'max:255'],
            'instagram' => ['nullable', 'string', 'max:255'],
            'telegram' => ['nullable', 'string', 'max:255'],
            'logo_path' => ['nullable', 'string', 'max:255'],
            'logo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,svg', 'max:5120'],
            'description' => ['nullable', 'string'],
        ]);

        $this->validateProjectCounts($data, $developer);

        $previousLogo = $developer->logo_path;
        if ($request->hasFile('logo')) {
            $data['logo_path'] = $this->storeLogo($request);
        }

        try {
            $developer->update($data);
        } catch (\Throwable $exception) {
            if ($request->hasFile('logo')) $this->deleteLogo($data['logo_path']);
            throw $exception;
        }
        if ($request->hasFile('logo') && $previousLogo && $previousLogo !== $developer->logo_path) {
            $this->deleteLogo($previousLogo);
        }

        return response()->json($developer->refresh());
    }

    private function storeLogo(Request $request): string
    {
        try {
            $path = $request->file('logo')->store('developers', 'public');
        } catch (\Throwable $exception) {
            report($exception);
            $path = false;
        }
        if (! $path) {
            throw ValidationException::withMessages(['logo' => 'Не удалось сохранить логотип. Попробуйте ещё раз.']);
        }

        return $path;
    }

    private function deleteLogo(string $path): void
    {
        // Cleanup must not turn a successful save into a failed response.
        try {
            if (! Developer::where('logo_path', $path)->exists()) Storage::disk('public')->delete($path);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    private function validateProjectCounts(array $data, ?Developer $developer = null): void
    {
        $fields = ['total_projects', 'under_construction_count', 'built_count'];
        if (! array_intersect($fields, array_keys($data))) {
            return;
        }
        $counts = array_replace($developer?->only($fields) ?? [], $data);
        $total = $counts['total_projects'] ?? 0;
        if (($counts['under_construction_count'] ?? 0) + ($counts['built_count'] ?? 0) > $total) {
            throw ValidationException::withMessages([
                'total_projects' => 'Всего проектов не может быть меньше суммы строящихся и завершённых проектов.',
            ]);
        }
    }

    /**
     * DELETE /developers/{developer}
     */
    public function destroy(Developer $developer, \App\Services\ReferenceCatalogService $catalogs)
    {
        $catalogs->deleteUnused('developers', $developer->id);

        return response()->noContent();
    }
}
