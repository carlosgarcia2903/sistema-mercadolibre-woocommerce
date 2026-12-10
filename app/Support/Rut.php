<?php

namespace App\Support;

/** RUT chileno: limpieza, dígito verificador (módulo 11) y formato 76.123.456-7. */
class Rut
{
    /** Devuelve «76123456-7» (sin puntos, DV en mayúscula) o null si no tiene forma de RUT. */
    public static function normalize(?string $value): ?string
    {
        $v = strtoupper(preg_replace('/[^0-9kK]/', '', (string) $value));
        if (strlen($v) < 2 || !preg_match('/^[0-9]+[0-9K]$/', $v)) {
            return null;
        }

        return substr($v, 0, -1) . '-' . substr($v, -1);
    }

    public static function dv(string $body): string
    {
        $sum = 0;
        $factor = 2;
        foreach (array_reverse(str_split($body)) as $digit) {
            $sum += (int) $digit * $factor;
            $factor = $factor === 7 ? 2 : $factor + 1;
        }
        $r = 11 - ($sum % 11);

        return $r === 11 ? '0' : ($r === 10 ? 'K' : (string) $r);
    }

    public static function isValid(?string $value): bool
    {
        $n = self::normalize($value);
        if ($n === null) {
            return false;
        }
        [$body, $dv] = explode('-', $n);

        return strlen($body) >= 7 && strlen($body) <= 8 && self::dv($body) === $dv;
    }

    /** «76.123.456-7»; si no es un RUT válido devuelve null. */
    public static function format(?string $value): ?string
    {
        if (!self::isValid($value)) {
            return null;
        }
        [$body, $dv] = explode('-', self::normalize($value));

        return number_format((int) $body, 0, '', '.') . '-' . $dv;
    }
}
