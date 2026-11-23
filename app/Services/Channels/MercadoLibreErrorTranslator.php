<?php

namespace App\Services\Channels;

/**
 * Convierte la lista `cause` que devuelve Mercado Libre (en inglés, técnica) en
 * mensajes en español por campo. Los mensajes que no se reconocen pasan tal cual
 * (con el código) para no esconder información.
 */
class MercadoLibreErrorTranslator
{
    /**
     * @return array{errors: array, warnings: array}
     */
    public function translate(?array $body): array
    {
        $errors = [];
        $warnings = [];

        foreach ((array) ($body['cause'] ?? []) as $cause) {
            $entry = $this->one($cause);
            if (($cause['type'] ?? 'error') === 'warning') {
                $warnings[] = $entry;
            } else {
                $errors[] = $entry;
            }
        }

        if (!$errors && !$warnings && !empty($body['message'])) {
            $errors[] = ['code' => (string) ($body['error'] ?? 'error'), 'message' => $this->genericHttp($body), 'field' => null];
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    protected function one(array $cause): array
    {
        $code = (string) ($cause['code'] ?? 'unknown');
        $msg = (string) ($cause['message'] ?? '');
        $field = $cause['references'][0] ?? null;

        if (preg_match('/variations is invalid with family name/i', $msg)) {
            return $this->entry($code, 'En este sitio no se usan variaciones: publica un ítem por cada talla/color (todos con el mismo nombre de familia).', 'variations');
        }

        if (preg_match('/does not contains? .*\[([^\]]+)\]/i', $msg, $m)) {
            $names = array_map('trim', explode(',', $m[1]));
            $labels = array_map(fn ($n) => $this->fieldLabel($n), $names);

            return $this->entry($code, 'Falta: ' . implode(', ', $labels) . '.', $names[0] ?? null);
        }

        if (preg_match('/Attribute \[([A-Z0-9_]+)\] is not valid, item values \[(.*)\]/s', $msg, $m)) {
            return $this->entry($code, "El valor del atributo {$m[1]} no es válido ({$this->clean($m[2])}). Debe ser uno de los valores permitidos de la categoría.", $m[1]);
        }

        if (preg_match('/Value of attribute ([A-Z0-9_]+) was dropped by category fixed-value/i', $msg, $m)) {
            return $this->entry($code, "El atributo {$m[1]} lo fija la categoría; el valor enviado se descartó.", $m[1]);
        }

        if (preg_match('/price.*(minimum|lower|less)/i', $msg)) {
            return $this->entry($code, 'El precio está bajo el mínimo permitido para la categoría.', 'price');
        }

        if (preg_match('/title.*(length|long|max)/i', $msg)) {
            return $this->entry($code, 'El título supera el largo máximo de la categoría.', 'title');
        }

        if (preg_match('/picture|image/i', $msg)) {
            return $this->entry($code, 'Hay un problema con las fotos: ' . $msg, 'pictures');
        }

        return $this->entry($code, $msg !== '' ? $msg : "Error de Mercado Libre ({$code}).", is_string($field) ? $field : null);
    }

    protected function genericHttp(array $body): string
    {
        return match ((int) ($body['status'] ?? 0)) {
            401 => 'Mercado Libre rechazó el acceso (token vencido o sin permisos).',
            403 => 'Mercado Libre denegó la operación: la aplicación no tiene permiso.',
            429 => 'Mercado Libre pidió bajar la velocidad (demasiadas solicitudes). Reintenta en unos minutos.',
            default => (string) $body['message'],
        };
    }

    protected function fieldLabel(string $name): string
    {
        return match ($name) {
            'family_name' => 'el nombre de familia (family_name)',
            'category_id' => 'la categoría',
            'price' => 'el precio',
            'pictures' => 'las fotos',
            'available_quantity' => 'el stock',
            default => $name,
        };
    }

    protected function clean(string $values): string
    {
        return trim(preg_replace('/\(null:([^)]*)\)/', '«$1»', $values));
    }

    protected function entry(string $code, string $message, ?string $field): array
    {
        return ['code' => $code, 'message' => $message, 'field' => $field];
    }
}
