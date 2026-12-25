<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

final class PropertyOfferSource
{
    public const VALUES = 'string|in:contractor,intermediary,realtor,owner';
    public const MESSAGES = [
        'offer_source.required' => 'Выберите вариант в поле «Предложение».',
        'offer_source.in' => 'Выберите предложение из списка.',
    ];

    public static function creationRule(Request $request, User $user): string
    {
        if (! $user->hasPermission('properties.list.internal') || ClientPresentation::enabled($request)) {
            abort_if($request->has('offer_source'), 403, 'Нет доступа к внутренним данным владельца.');

            return 'exclude';
        }

        // The web wizard sends __request_id. Older native apps have no source picker.
        $required = $request->headers->has('Origin') || $request->has('__request_id') || $request->has('offer_source');

        return ($required ? 'required|' : 'sometimes|').self::VALUES;
    }
}
