<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Mail\RecuperarClaveCliente;
use App\Models\Customer;
use App\Models\CustomerSession;
use App\Services\Site\CustomerAuth;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * Cuentas de clientes del sitio. Solo las llama el servidor del sitio (SITE_API_TOKEN); la sesión del
 * cliente viaja en `X-Customer-Token` y la IP real del visitante en `X-Client-Ip` (para los límites).
 */
class CustomerController extends Controller
{
    public function __construct(protected CustomerAuth $auth)
    {
    }

    public function register(Request $request): JsonResponse
    {
        $this->normalizeEmail($request);
        $this->throttle('register:' . $this->clientIp($request), 10, 3600);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email', 'max:190'],
            'password' => ['required', 'string', Password::min(8), 'max:72'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+() -]+$/'],
            'accept_terms' => ['accepted'],
        ], $this->messages());

        if (Customer::where('email', $data['email'])->exists()) {
            return $this->invalid('email', 'Ya existe una cuenta con ese correo. Inicia sesión o recupera tu contraseña.');
        }

        RateLimiter::hit('register:' . $this->clientIp($request), 3600);
        $customer = Customer::create([
            'name' => trim(strip_tags($data['name'])), 'email' => $data['email'], 'password' => $data['password'],
            'phone' => $data['phone'] ?? null, 'accepted_terms_at' => now(),
        ]);

        return $this->json(['data' => $this->auth->startSession($customer)], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $this->normalizeEmail($request);
        $data = $request->validate(['email' => ['required', 'string', 'max:190'], 'password' => ['required', 'string', 'max:200']], $this->messages());

        // Tres límites sobre intentos fallidos: la pareja correo+visitante, el correo y el visitante.
        $ip = $this->clientIp($request);
        $limits = ["login:{$data['email']}|{$ip}" => 5, "login:{$data['email']}" => 20, "login-ip:{$ip}" => 30];
        foreach ($limits as $key => $max) {
            $this->throttle($key, $max, 900);
        }

        $customer = Customer::where('email', $data['email'])->first();
        // Se compara siempre contra un hash para que el tiempo de respuesta no revele si el correo existe.
        $ok = Hash::check($data['password'], $customer?->password ?? $this->dummyHash());

        if (!$customer || !$ok) {
            foreach (array_keys($limits) as $key) {
                RateLimiter::hit($key, 900);
            }

            return $this->json(['message' => 'Correo o contraseña incorrectos.'], 401);
        }

        RateLimiter::clear("login:{$data['email']}|{$ip}");
        RateLimiter::clear("login:{$data['email']}");

        return $this->json(['data' => $this->auth->startSession($customer)]);
    }

    public function me(Request $request): JsonResponse
    {
        return $this->json(['data' => $this->current($request)->customer->present()]);
    }

    public function update(Request $request): JsonResponse
    {
        $customer = $this->current($request)->customer;
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[0-9+() -]+$/'],
        ], $this->messages());
        if (isset($data['name'])) {
            $data['name'] = trim(strip_tags($data['name']));
        }
        $customer->update($data);

        return $this->json(['data' => $customer->present()]);
    }

    public function password(Request $request): JsonResponse
    {
        $session = $this->current($request);
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:200'],
            'password' => ['required', 'string', Password::min(8), 'max:72'],
        ], $this->messages());
        $this->confirmPassword($session->customer, $data['current_password'], 'current_password');

        $session->customer->update(['password' => $data['password']]);
        $session->customer->sessions()->where('id', '!=', $session->id)->delete();

        return $this->json(['data' => $session->customer->present()]);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->auth->session($request->header('X-Customer-Token'))?->delete();

        return $this->json(['message' => 'Sesión cerrada.']);
    }

    public function destroy(Request $request): JsonResponse
    {
        $session = $this->current($request);
        $data = $request->validate(['password' => ['required', 'string', 'max:200']], $this->messages());
        $this->confirmPassword($session->customer, $data['password'], 'password');
        $session->customer->delete();

        return $this->json(['message' => 'Cuenta eliminada.']);
    }

    /** Responde siempre lo mismo, exista o no la cuenta. */
    public function forgot(Request $request): JsonResponse
    {
        $this->normalizeEmail($request);
        $email = $request->validate(['email' => ['required', 'string', 'email', 'max:190']], $this->messages())['email'];

        $this->throttle("forgot:{$email}", 3, 3600);
        $this->throttle('forgot-ip:' . $this->clientIp($request), 10, 3600);
        RateLimiter::hit("forgot:{$email}", 3600);
        RateLimiter::hit('forgot-ip:' . $this->clientIp($request), 3600);

        // Después de responder: así la demora del correo no delata si la cuenta existe.
        defer(function () use ($email) {
            $customer = Customer::where('email', $email)->first();
            if (!$customer) {
                return;
            }
            $base = config('site.public_url');
            if (!$base) {
                Log::warning('No se envió el correo de recuperación: falta SITE_PUBLIC_URL.');

                return;
            }
            try {
                $url = $base . str_replace('{token}', $this->auth->createResetToken($customer), config('site.password_reset_path'));
                Mail::to($customer->email)->send(new RecuperarClaveCliente($customer->name, $url, (int) config('site.password_reset_minutes')));
            } catch (\Throwable $e) {
                Log::error('No se pudo enviar el correo de recuperación de clave.', ['customer_id' => $customer->id, 'error' => $e->getMessage()]);
            }
        });

        return $this->json(['message' => 'Si el correo tiene una cuenta, te enviamos las instrucciones.'], 202);
    }

    public function reset(Request $request): JsonResponse
    {
        $this->throttle('reset-ip:' . $this->clientIp($request), 10, 900);
        $data = $request->validate([
            'token' => ['required', 'string', 'max:200'],
            'password' => ['required', 'string', Password::min(8), 'max:72'],
        ], $this->messages());

        $customer = $this->auth->resetPassword($data['token'], $data['password']);
        if (!$customer) {
            RateLimiter::hit('reset-ip:' . $this->clientIp($request), 900);

            return $this->invalid('token', 'El enlace no es válido o ya venció. Pide uno nuevo.');
        }
        RateLimiter::clear("login:{$customer->email}");

        return $this->json(['data' => $this->auth->startSession($customer)]);
    }

    protected function current(Request $request): CustomerSession
    {
        return $this->auth->session($request->header('X-Customer-Token'))
            ?? throw new HttpResponseException($this->json(['message' => 'La sesión no es válida o venció.', 'code' => 'session_expired'], 401));
    }

    protected function confirmPassword(Customer $customer, string $password, string $field): void
    {
        $key = "confirm:{$customer->id}";
        $this->throttle($key, 5, 900);
        if (!Hash::check($password, $customer->password)) {
            RateLimiter::hit($key, 900);
            throw new HttpResponseException($this->invalid($field, 'La contraseña no es correcta.'));
        }
        RateLimiter::clear($key);
    }

    protected function throttle(string $key, int $max, int $seconds): void
    {
        if (RateLimiter::tooManyAttempts($key, $max)) {
            $wait = RateLimiter::availableIn($key);
            throw new HttpResponseException($this->json(
                ['message' => 'Demasiados intentos. Espera ' . max(1, (int) ceil($wait / 60)) . ' minuto(s) e inténtalo de nuevo.', 'retry_after' => $wait], 429
            )->header('Retry-After', (string) $wait));
        }
    }

    protected function clientIp(Request $request): string
    {
        $ip = (string) $request->header('X-Client-Ip');

        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : (string) $request->ip();
    }

    protected function normalizeEmail(Request $request): void
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => Str::lower(trim($request->input('email')))]);
        }
    }

    protected function dummyHash(): string
    {
        static $hash;

        return $hash ??= Hash::make('sin-cuenta');
    }

    protected function messages(): array
    {
        return [
            'required' => 'Este campo es obligatorio.',
            'email' => 'Escribe un correo válido.',
            'max' => 'Es demasiado largo.',
            'min' => 'La contraseña debe tener al menos 8 caracteres.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
            'phone.regex' => 'El teléfono solo puede tener números, espacios, +, ( ) y -.',
            'accept_terms.accepted' => 'Debes aceptar los términos y la política de privacidad.',
        ];
    }

    protected function invalid(string $field, string $message): JsonResponse
    {
        return $this->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
    }

    protected function json(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store']);
    }
}
