<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\PropertyModeration\PropertyModerationAccess;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ClassifyPropertyPhoto extends Command
{
    protected $signature = 'properties:duplicate-photo {id} {type} {--admin=} {--allow-external} {--sha256=}';

    protected $description = 'Отметить проверенное фото. По умолчанию внешний анализ запрещён';

    public function handle(PropertyModerationAccess $access): int
    {
        $admin = User::where('status', User::STATUS_ACTIVE)->find($this->option('admin'));
        if (! $admin || ! $access->duplicateAdmin($admin, 'manage_settings')) {
            return self::FAILURE;
        }
        $type = $this->argument('type');
        if (! in_array($type, ['unknown', 'interior', 'facade', 'yard', 'plan', 'render', 'document', 'excluded'], true)) {
            return self::INVALID;
        }
        $query = DB::table('property_photo_fingerprints')->where('property_photo_id', $this->argument('id'));
        $row = $query->first();
        if (! $row) {
            return self::FAILURE;
        }
        $external = $this->option('allow-external');
        if ($external && ($type !== 'interior' || $row->is_common_image || ! hash_equals($row->sha256, (string) $this->option('sha256'))
            || ! $this->input->isInteractive() || ! $this->confirm('Есть разрешение на внешний анализ и проверено отсутствие людей, документов, контактов и персональных данных?'))) {
            return self::INVALID;
        }
        $changed = $query->where('source_key', $row->source_key)->update(['image_type' => $type, 'verified_by' => $admin->id,
            'external_review_allowed_at' => $external ? now() : null]);
        if ($changed) {
            logger()->notice('Property photo classification', ['photo' => $row->property_photo_id, 'admin' => $admin->id, 'external' => $external, 'type' => $type]);
        }

        return self::SUCCESS;
    }
}
