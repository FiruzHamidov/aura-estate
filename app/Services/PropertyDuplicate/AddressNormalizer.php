<?php

namespace App\Services\PropertyDuplicate;

final class AddressNormalizer
{
    public function parse(?string $address): array
    {
        $text = strtr(mb_strtolower($address ?? ''), ['ӣ' => 'и', 'ӯ' => 'у', 'ё' => 'е', 'қ' => 'к', 'ҳ' => 'х', 'ҷ' => 'ч', 'ғ' => 'г']);
        $text = preg_replace('/\b(?:убайда|убайди|у\.?)\s+зокони\b/u', 'убайда зокони', $text);
        $parts = [];
        foreach (['unit' => 'квартира|кв|хона|хучра', 'block' => 'корпус|корп|блок', 'section' => 'подъезд|подезд|секция'] as $key => $label) {
            $pattern = '/\b(?:'.$label.')\.?\s*№?\s*([0-9]+[а-яa-z]?|[а-яa-z])\b/u';
            $parts[$key] = preg_match($pattern, $text, $matches) ? $matches[1] : null;
            $text = preg_replace($pattern, ' ', $text);
        }
        $text = preg_replace('/\b(ул|улица|кучаи|куча|дом|д)\b\.?|№/u', ' ', $text);
        $text = trim(preg_replace('/[^\pL\d\/]+/u', ' ', $text));
        $parts['house'] = preg_match('/^(.+\pL)\s+(\d+(?:\/\d+)?[а-яa-z]?)$/u', $text, $matches) ? $text : null;

        return $parts;
    }
}
