<?php

namespace Tests\Feature;

use App\Mail\RecuperarClaveCliente;
use App\Models\Customer;
use App\Models\CustomerSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CustomerApiTest extends TestCase
{
    use RefreshDatabase;

    const SITE = ['Authorization' => 'Bearer tok-sitio'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['site.api_token' => 'tok-sitio', 'site.public_url' => 'https://gyc.test']);
        Mail::fake();
    }

    protected function api(string $method, string $path, array $data = [], ?string $token = null, string $ip = '10.0.0.1')
    {
        return $this->json($method, "/api/v1/customers{$path}", $data, self::SITE + ['X-Client-Ip' => $ip] + ($token ? ['X-Customer-Token' => $token] : []));
    }

    protected function signUp(array $over = [])
    {
        return $this->api('POST', '/register', $over + ['name' => 'Ana', 'email' => 'ana@correo.cl', 'password' => 'clave-segura-1', 'accept_terms' => true]);
    }

    public function test_every_endpoint_requires_the_site_token(): void
    {
        foreach ([['POST', '/register'], ['POST', '/login'], ['GET', '/me'], ['POST', '/password/forgot'], ['POST', '/password/reset']] as [$m, $p]) {
            $this->json($m, "/api/v1/customers{$p}")->assertStatus(401);
        }
        config(['site.api_token' => null]);
        $this->api('POST', '/login')->assertStatus(503);
    }

    public function test_register_creates_a_customer_and_a_session_without_leaking_secrets(): void
    {
        $r = $this->signUp(['email' => '  ANA@Correo.cl ', 'phone' => '+56 9 1111 2222'])->assertCreated()->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame(['token', 'expires_at', 'customer'], array_keys($r->json('data')));
        $this->assertSame(['id', 'name', 'email', 'phone', 'created_at'], array_keys($r->json('data.customer')));
        $c = Customer::first();
        $this->assertSame('ana@correo.cl', $c->email);
        $this->assertTrue(Hash::check('clave-segura-1', $c->password));
        $this->assertNotNull($c->accepted_terms_at);
        $this->assertSame(hash('sha256', $r->json('data.token')), CustomerSession::value('token_hash'));
        $this->assertDatabaseCount('users', 0);                                   // un cliente no es usuario del panel

        $this->api('GET', '/me', [], $r->json('data.token'))->assertOk()->assertJsonPath('data.email', 'ana@correo.cl');
    }

    public function test_register_validates_input_and_rejects_duplicates(): void
    {
        $this->signUp(['password' => 'corta'])->assertStatus(422)->assertJsonValidationErrors('password');
        $this->signUp(['email' => 'no-es-correo'])->assertJsonValidationErrors('email');
        $this->signUp(['accept_terms' => false])->assertJsonValidationErrors('accept_terms');
        $this->signUp(['phone' => '<script>'])->assertJsonValidationErrors('phone');
        $this->signUp()->assertCreated();
        $this->signUp(['email' => 'ANA@correo.cl'])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->assertDatabaseCount('customers', 1);
    }

    public function test_login_logout_and_generic_errors(): void
    {
        $this->signUp();

        $a = $this->api('POST', '/login', ['email' => 'ana@correo.cl', 'password' => 'mala'])->assertStatus(401)->json('message');
        $b = $this->api('POST', '/login', ['email' => 'nadie@correo.cl', 'password' => 'mala'])->assertStatus(401)->json('message');
        $this->assertSame($a, $b);

        $token = $this->api('POST', '/login', ['email' => 'Ana@correo.cl', 'password' => 'clave-segura-1'])->assertOk()->json('data.token');
        $this->api('POST', '/logout', [], $token)->assertOk();
        $this->api('GET', '/me', [], $token)->assertStatus(401)->assertJsonPath('code', 'session_expired');
        $this->api('GET', '/me')->assertStatus(401);
    }

    public function test_failed_logins_are_limited_per_email_and_visitor(): void
    {
        $this->signUp();
        for ($i = 0; $i < 5; $i++) {
            $this->api('POST', '/login', ['email' => 'ana@correo.cl', 'password' => 'mala'])->assertStatus(401);
        }
        $this->api('POST', '/login', ['email' => 'ana@correo.cl', 'password' => 'clave-segura-1'])->assertStatus(429)->assertHeader('Retry-After');
        // Otro visitante (la dueña desde su casa) no queda bloqueada por esos intentos.
        $this->api('POST', '/login', ['email' => 'ana@correo.cl', 'password' => 'clave-segura-1'], null, '10.0.0.2')->assertOk();
    }

    public function test_sessions_expire_and_renew_with_use(): void
    {
        $token = $this->signUp()->json('data.token');

        $this->travel(20)->days();
        $this->api('GET', '/me', [], $token)->assertOk();
        $this->travel(20)->days();
        $this->api('GET', '/me', [], $token)->assertOk();          // se renovó con el uso
        $this->travel(31)->days();
        $this->api('GET', '/me', [], $token)->assertStatus(401);
    }

    public function test_profile_update_and_password_change_close_other_sessions(): void
    {
        $one = $this->signUp()->json('data.token');
        $two = $this->api('POST', '/login', ['email' => 'ana@correo.cl', 'password' => 'clave-segura-1'])->json('data.token');

        $this->api('PATCH', '/me', ['name' => 'Ana <b>María</b>', 'email' => 'otro@correo.cl'], $one)->assertOk()
            ->assertJsonPath('data.name', 'Ana María')->assertJsonPath('data.email', 'ana@correo.cl');

        $this->api('PUT', '/password', ['current_password' => 'mala', 'password' => 'otra-clave-22'], $one)->assertJsonValidationErrors('current_password');
        $this->api('PUT', '/password', ['current_password' => 'clave-segura-1', 'password' => 'otra-clave-22'], $one)->assertOk();
        $this->api('GET', '/me', [], $one)->assertOk();
        $this->api('GET', '/me', [], $two)->assertStatus(401);
    }

    public function test_forgot_password_sends_a_single_use_link_and_never_reveals_accounts(): void
    {
        $old = $this->signUp()->json('data.token');

        $x = $this->api('POST', '/password/forgot', ['email' => 'ana@correo.cl'])->assertStatus(202)->json();
        $y = $this->api('POST', '/password/forgot', ['email' => 'nadie@correo.cl'])->assertStatus(202)->json();
        $this->assertSame($x, $y);

        $url = null;
        Mail::assertSent(RecuperarClaveCliente::class, function ($m) use (&$url) {
            $url = $m->url;

            return $m->hasTo('ana@correo.cl') && str_contains($m->render(), $m->url);
        });
        Mail::assertSentCount(1);
        $this->assertStringStartsWith('https://gyc.test/cuenta/restablecer?token=', $url);
        $token = substr($url, strpos($url, '=') + 1);

        $this->api('POST', '/password/reset', ['token' => 'inventado', 'password' => 'nueva-clave-33'])->assertJsonValidationErrors('token');
        $new = $this->api('POST', '/password/reset', ['token' => $token, 'password' => 'nueva-clave-33'])->assertOk()->json('data.token');
        $this->api('GET', '/me', [], $old)->assertStatus(401);
        $this->api('GET', '/me', [], $new)->assertOk();
        $this->api('POST', '/password/reset', ['token' => $token, 'password' => 'otra-mas-44444'])->assertStatus(422);
    }

    public function test_reset_links_expire_and_requests_are_limited(): void
    {
        $this->signUp();
        $this->api('POST', '/password/forgot', ['email' => 'ana@correo.cl']);
        $token = null;
        Mail::assertSent(RecuperarClaveCliente::class, function ($m) use (&$token) {
            $token = substr($m->url, strpos($m->url, '=') + 1);

            return true;
        });

        $this->travel(61)->minutes();
        $this->api('POST', '/password/reset', ['token' => $token, 'password' => 'nueva-clave-33'])->assertStatus(422);

        for ($i = 0; $i < 3; $i++) {
            $this->api('POST', '/password/forgot', ['email' => 'b@correo.cl'])->assertStatus(202);
        }
        $this->api('POST', '/password/forgot', ['email' => 'b@correo.cl'])->assertStatus(429);
    }

    public function test_a_customer_can_delete_the_account_with_the_password(): void
    {
        $token = $this->signUp()->json('data.token');

        $this->api('DELETE', '/me', ['password' => 'mala'], $token)->assertStatus(422);
        $this->api('DELETE', '/me', ['password' => 'clave-segura-1'], $token)->assertOk();
        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('customer_sessions', 0);
    }
}
