<?php

namespace App\Services\Site;

use App\Models\Customer;
use App\Models\CustomerSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Sesiones y recuperación de clave de los clientes del sitio (tokens opacos; solo se guarda su hash). */
class CustomerAuth
{
    /** @return array{token: string, expires_at: string, customer: array} */
    public function startSession(Customer $customer): array
    {
        $customer->sessions()->where('expires_at', '<=', now())->delete();
        $customer->forceFill(['last_login_at' => now()])->save();

        $token = Str::random(64);
        $session = $customer->sessions()->create(['token_hash' => $this->hash($token), 'expires_at' => $this->expiry()]);

        return ['token' => $token, 'expires_at' => $session->expires_at->toIso8601String(), 'customer' => $customer->present()];
    }

    /** Sesión vigente del token. Mientras se usa, se va renovando (como mucho una escritura al día). */
    public function session(?string $token): ?CustomerSession
    {
        if (!$token) {
            return null;
        }
        $session = CustomerSession::with('customer')->where('token_hash', $this->hash($token))->where('expires_at', '>', now())->first();

        if ($session && $session->expires_at->lt($this->expiry()->subDay())) {
            $session->update(['expires_at' => $this->expiry()]);
        }

        return $session;
    }

    public function createResetToken(Customer $customer): string
    {
        $token = Str::random(64);
        DB::table('customer_password_resets')->updateOrInsert(['customer_id' => $customer->id], [
            'token_hash' => $this->hash($token),
            'expires_at' => now()->addMinutes((int) config('site.password_reset_minutes')),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $token;
    }

    /** Cambia la clave con un enlace de un solo uso y cierra todas las sesiones anteriores. */
    public function resetPassword(string $token, string $password): ?Customer
    {
        return DB::transaction(function () use ($token, $password) {
            $row = DB::table('customer_password_resets')->where('token_hash', $this->hash($token))->lockForUpdate()->first();
            if (!$row || now()->gte($row->expires_at)) {
                return null;
            }
            DB::table('customer_password_resets')->where('id', $row->id)->delete();

            $customer = Customer::find($row->customer_id);
            $customer?->update(['password' => $password]);
            $customer?->sessions()->delete();

            return $customer;
        });
    }

    protected function expiry()
    {
        return now()->addDays((int) config('site.customer_session_days'));
    }

    protected function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
