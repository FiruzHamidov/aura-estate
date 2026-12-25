<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const BEFORE = 'Сравните объекты в карточке. Укажите отличия или подтвердите совпадение. Спорные случаи проверит администратор.';
    private const AFTER = '«Открыть» → вверху карточки выберите ответ → «Отправить на проверку».';

    public function up(): void
    {
        $this->route('property', 'workflow', self::BEFORE, self::AFTER);
    }

    public function down(): void
    {
        $this->route('workflow', 'property', self::AFTER, self::BEFORE);
    }

    private function route(string $from, string $to, string $before, string $after): void
    {
        // Only actionable requests. Keep notification IDs, timestamps, links and read state intact.
        DB::table('notifications')->where('category', $from)->where('type', 'PROPERTY_MODERATION_EVENT')
            ->where('dedupe_key', 'like', '%:duplicate_clarification_required:%:evidence')
            ->select(['id', 'body', 'dedupe_key'])->chunkById(200, function ($rows) use ($from, $to, $before, $after) {
                foreach ($rows as $row) {
                    if (!str_contains($row->dedupe_key, ':duplicate_clarification_required:')) continue;
                    DB::table('notifications')->where('id', $row->id)->where('category', $from)
                        ->update(['category' => $to, 'body' => str_replace($before, $after, $row->body)]);
                }
            });
    }
};
