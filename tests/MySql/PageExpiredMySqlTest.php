<?php

namespace Tests\MySql;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\MySql\Support\ParsesInlineScripts;
use Tests\MySql\Support\TenantFixtures;

/**
 * PAGE-EXPIRED-1, through the real HTTP stack with the CSRF check really ON.
 *
 * Laravel skips the CSRF check while unit tests run, so a stale token can never 419 in an ordinary test. This test binds
 * the same middleware with that skip turned off; everything else (tenant host, database sessions on the tenant
 * connection, session cookie carried between requests) is the production path.
 *
 * Prod 10–11 Dec: 25 of 133 sign-ins answered "Page Expired", 17 of them a second press after the first had signed in.
 */
class PageExpiredMySqlTest extends MySqlTenantTestCase
{
    use ParsesInlineScripts;
    use TenantFixtures;

    /** The restaurant's own website domain (kind "website"): its checkout route has its own name. */
    private const SITE = 'pagexp-site.test';

    private string $host;

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database', 'session.connection' => 'tenant', 'auth.defaults.guard' => 'tenant']);
        $this->app->forgetInstance('session');
        $this->app->forgetInstance('session.store');

        // The CSRF check as production runs it (Laravel's own class, only the "running unit tests" skip removed).
        $this->app->bind(ValidateCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends ValidateCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });

        $this->host = 'pagexp.'.config('tenancy.tenant_base_domain');
        $this->seedTenantAndOwner();
    }

    protected function tearDown(): void
    {
        try {
            $m = DB::connection('master');
            $m->table('tenant_domains')->whereIn('domain', [$this->host, self::SITE])->delete();
            $m->table('tenant_databases')->where('db_database', $this->tenantDb)->delete();
            $m->table('tenants')->where('tenant_code', 'pagexp')->delete();
        } catch (\Throwable) {
            // best-effort
        }
        parent::tearDown();
    }

    public function test_the_check_is_really_on_a_wrong_token_is_refused(): void
    {
        // Without this the other tests could pass with no CSRF check at all.
        [, $cookie] = $this->openLoginPage();
        $this->carry($cookie)->post($this->url('/forgot-password'), ['_token' => 'not-the-token', 'email' => 'owner@pagexp.test'])
            ->assertStatus(419);
    }

    public function test_a_second_press_after_signing_in_opens_the_dashboard(): void
    {
        [$token, $cookie] = $this->openLoginPage();

        $first = $this->carry($cookie)->post($this->url('/login'), $this->credentials($token));
        $first->assertRedirect($this->url('/dashboard'));
        $signedIn = $this->sessionCookie($first);
        $this->assertNotSame($cookie, $signedIn, 'Signing in starts a new session (and a new token).');

        // The same form pressed again while the dashboard loads: old token, the signed-in session's cookie.
        $second = $this->carry($signedIn)->post($this->url('/login'), $this->credentials($token));

        $this->assertNotSame(419, $second->getStatusCode(), 'The second press must not show "Page Expired".');
        $second->assertRedirect($this->url('/dashboard'));
    }

    public function test_a_login_page_left_open_too_long_goes_back_to_sign_in_with_a_message(): void
    {
        [$token, $cookie] = $this->openLoginPage();
        // The session ran out while the page stayed open (what the 2-hour lifetime clean-up does).
        DB::connection('tenant')->table('sessions')->delete();

        $res = $this->carry($cookie)->post($this->url('/login'), $this->credentials($token));

        $res->assertRedirect($this->url('/login'));
        $page = $this->carry($this->sessionCookie($res))->get($this->url('/login'))->assertOk();
        $page->assertSee(__('auth.page_expired'));
        $page->assertSee('value="owner@pagexp.test"', false);
    }

    public function test_the_login_page_ignores_a_second_press_and_its_script_parses(): void
    {
        $html = $this->get($this->url('/login'))->assertOk()->getContent();

        $this->assertStringContainsString('id="loginForm"', $html);
        $this->assertStringContainsString(json_encode(__('auth.signing_in')), $html);
        $this->assertInlineScriptsParse($html, 'login page', "getAttribute('data-sent')");
    }

    public function test_a_stale_website_checkout_gets_a_fresh_token_that_works(): void
    {
        [, $cookie] = $this->openLoginPage();

        // (a) The page's token is stale, the browser's cookie is fine. (A browser's fetch() sends the site's cookies;
        // Laravel's test client sends them with JSON only after withCredentials().)
        $this->sendsTheSameOrderAgainWithTheTokenItGets($cookie);

        // (b) The browser lost its cookie (the 11 Dec customer: five 419s, 13 minutes after opening the page): the 419
        // starts a new session, hands its token and cookie, and the second try passes.
        $this->sendsTheSameOrderAgainWithTheTokenItGets(null);

        // (c) The restaurant's own domain — where that customer was, and nearly every real order comes from.
        $this->sendsTheSameOrderAgainWithTheTokenItGets(null, self::SITE);
    }

    private function sendsTheSameOrderAgainWithTheTokenItGets(?string $cookie, ?string $host = null): void
    {
        $stale = $this->carry($cookie, $host)->withCredentials()->withHeaders(['X-CSRF-TOKEN' => 'stale-token'])
            ->postJson($this->url('/order/checkout', $host), ['type' => 'delivery']);

        $stale->assertStatus(419);
        $fresh = (string) $stale->json('token');
        $this->assertNotSame('', $fresh, 'The 419 must carry the token to send the order with.');
        $this->assertStringContainsString('Place order again', (string) $stale->json('message'));

        // The page sends the same order again with that token: the security check lets it through (this test tenant has
        // no website module, so the order itself is then refused with 404 — the point is that it is no longer 419).
        $again = $this->carry($this->sessionCookie($stale) ?? $cookie, $host)->withCredentials()->withHeaders(['X-CSRF-TOKEN' => $fresh])
            ->postJson($this->url('/order/checkout', $host), ['type' => 'delivery']);

        $this->assertNotSame(419, $again->getStatusCode(), 'The fresh token must pass the security check.');
        $again->assertNotFound();
    }

    /** @return array{0: string, 1: string} the token on the page and the session cookie */
    private function openLoginPage(): array
    {
        $res = $this->get($this->url('/login'))->assertOk();
        $this->assertSame(1, preg_match('/name="_token" value="([^"]+)"/', (string) $res->getContent(), $m), 'Login page token.');

        return [$m[1], (string) $this->sessionCookie($res)];
    }

    private function sessionCookie(TestResponse $res): ?string
    {
        return $res->getCookie(config('session.cookie'))?->getValue();
    }

    private function carry(?string $sessionId, ?string $host = null): static
    {
        // Every request a fresh process, as in production: the test app would otherwise keep the previous request's
        // session data (and its token) in memory and the signed-in user in the guard, so an expired page would "match".
        // StartSession is a singleton holding its own session manager: renew it too, or it and the guard use two stores.
        $this->app->forgetInstance(\Illuminate\Session\Middleware\StartSession::class);
        $this->app->forgetInstance('session');
        $this->app->forgetInstance('session.store');
        $this->app['auth']->forgetGuards();

        return $this->withServerVariables(['HTTP_HOST' => $host ?? $this->host])->withCookie(config('session.cookie'), (string) $sessionId);
    }

    private function credentials(string $token): array
    {
        return ['_token' => $token, 'email' => 'owner@pagexp.test', 'password' => 'correct-horse'];
    }

    private function url(string $path, ?string $host = null): string
    {
        return 'http://'.($host ?? $this->host).$path;
    }

    private function seedTenantAndOwner(): void
    {
        DB::setDefaultConnection(config('tenancy.master_connection', 'master'));
        $master = DB::connection('master');
        $master->table('tenant_domains')->whereIn('domain', [$this->host, self::SITE])->delete();
        $master->table('tenant_databases')->where('db_database', $this->tenantDb)->delete();
        $master->table('tenants')->where('tenant_code', 'pagexp')->delete();

        $tenantId = $master->table('tenants')->insertGetId([
            'tenant_code' => 'pagexp', 'business_name' => 'Page Expired Test', 'owner_name' => 'Owner',
            'owner_email' => 'owner@pagexp.test', 'currency_code' => 'PKR', 'status' => 'active',
            'is_demo' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $master->table('tenant_databases')->insert([
            'tenant_id' => $tenantId, 'db_connection' => 'tenant',
            'db_host' => config('database.connections.tenant.host'),
            'db_port' => (int) config('database.connections.tenant.port'),
            'db_database' => $this->tenantDb,
            'db_username' => config('database.connections.tenant.username'),
            'db_password' => null,
            'migration_status' => 'completed', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $master->table('tenant_domains')->insert([
            'tenant_id' => $tenantId, 'domain' => $this->host, 'is_primary' => 1, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $master->table('tenant_domains')->insert([
            'tenant_id' => $tenantId, 'domain' => self::SITE, 'kind' => 'website', 'is_primary' => 0, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->cleanTenant(['sessions', 'users']);
        DB::setDefaultConnection('tenant');
        DB::connection('tenant')->table('users')->insert([
            'name' => 'Owner', 'email' => 'owner@pagexp.test',
            'password' => Hash::make('correct-horse'), 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
