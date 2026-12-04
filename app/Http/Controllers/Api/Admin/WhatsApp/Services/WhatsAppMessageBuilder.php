<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\WhatsApp\Services;

use Illuminate\Validation\ValidationException;

class WhatsAppMessageBuilder
{
    public function normalizePhone(?string $raw, string $defaultCountryCode = '52'): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw);

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        // 10 dígitos = número local, se antepone el código de país.
        if (strlen($digits) === 10) {
            $digits = $defaultCountryCode . $digits;
        }

        return strlen($digits) >= 11 && strlen($digits) <= 15 ? $digits : null;
    }

    /** Reemplaza {{variables}}; si queda alguna sin valor, falla con 422. */
    public function render(string $body, array $vars): string
    {
        $pairs = [];
        foreach ($vars as $key => $value) {
            $pairs['{{' . $key . '}}'] = (string) $value;
        }

        $message = strtr($body, $pairs);

        if (preg_match_all('/\{\{(\w+)\}\}/', $message, $m)) {
            throw ValidationException::withMessages([
                'template_id' => [
                    'Esta plantilla requiere datos que no están disponibles: ' . implode(', ', array_unique($m[1])) . '.',
                ],
            ]);
        }

        return trim($message);
    }

    public function url(string $phone, ?string $message = null): string
    {
        $url = 'https://wa.me/' . $phone;

        return $message !== null && $message !== ''
            ? $url . '?text=' . rawurlencode($message)
            : $url;
    }
}