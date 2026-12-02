<?php

namespace App\Services\Crm;

use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

final class ClientDeletionService
{
    /** The caller must authorize and lock the client within a transaction. */
    public function deleteLocked(Client $client, User $authUser, array $context = []): void
    {
        $deposits = $client->buyerProperties();
        if (Schema::hasColumn('properties', 'deal_status')) {
            $deposits->where(fn ($query) => $query->where('deal_status', 'deposit')
                ->orWhere(fn ($legacy) => $legacy->where('moderation_status', 'deposit')
                    ->where(fn ($state) => $state->whereNull('deal_status')->orWhere('deal_status', 'available'))));
        } else {
            $deposits->where('moderation_status', 'deposit');
        }
        // Read the current state after acquiring the client lock, including concurrent deal saves.
        if ($deposits->lockForUpdate()->first(['id'])) {
            abort(409, 'Нельзя удалить покупателя, пока с ним связан объект в залоге. Сначала измените покупателя, снимите залог или завершите сделку.');
        }
        $client->delete();
        app(AuditLogger::class)->log($client, $authUser, 'deleted', context: $context);
    }
}
