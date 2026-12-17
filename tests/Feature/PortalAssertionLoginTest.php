<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\UserLoggedIn;
use App\Http\Middleware\PortalAssertionLogin;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Unit\PortalAssertionVerifyTest;

final class PortalAssertionLoginTest extends TestCase
{
    private const KEY = '0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'testing']);
        Schema::dropIfExists('settings');
        Schema::create('settings', function (Blueprint $table): void {
            $table->string('name')->primary();
            $table->text('value')->nullable();
        });
        DB::table('settings')->insert([
            ['name' => 'categorizeforeign', 'value' => '0'],
            ['name' => 'catwebdl', 'value' => '0'],
        ]);

        Schema::dropIfExists('users');
        Schema::create('users', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('username');
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->string('session_token')->nullable();
            $table->string('remember_token')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        config([
            'portal_sso.key' => rtrim(strtr(base64_encode(self::KEY), '+/', '-_'), '='),
            'portal_sso.app' => 'nntmux',
            'portal_sso.users' => 'portal-user:admin',
            'portal_sso.leeway' => 30,
        ]);

        Event::fake([UserLoggedIn::class]);

        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32)), 'session.driver' => 'array']);

        Route::middleware([StartSession::class, PortalAssertionLogin::class])->get('/__portal-sso-probe', function () {
            return response()->json([
                'user' => Auth::user()?->username,
                'token' => session('session_token_web'),
            ]);
        });
    }

    #[Test]
    public function the_assertion_logs_in_before_auth_middleware_redirects_a_guest(): void
    {
        $this->user();
        Route::middleware(['web', 'auth'])->get('/__portal-sso-auth-probe', fn () => response()->json([
            'user' => Auth::user()?->username,
        ]));

        $this->withHeader('X-Portal-Assertion', $this->assertion())
            ->getJson('/__portal-sso-auth-probe')
            ->assertOk()
            ->assertJson(['user' => 'admin']);

        $this->getJson('/__portal-sso-auth-probe')->assertOk();
    }

    private function user(string $username = 'admin'): User
    {
        $user = new User;
        $user->forceFill(['username' => $username, 'email' => "{$username}@example.test", 'session_token' => 'gen-1']);
        $user->saveQuietly();

        return $user;
    }

    private function assertion(array $override = []): string
    {
        return PortalAssertionVerifyTest::mint(array_merge(
            ['sub' => 'portal-user', 'adm' => true, 'app' => 'nntmux', 'iat' => time(), 'exp' => time() + 60],
            $override,
        ), self::KEY);
    }

    #[Test]
    public function a_valid_assertion_logs_the_mapped_user_in_without_rotating_the_session_token(): void
    {
        $this->user();

        $this->withHeader('X-Portal-Assertion', $this->assertion())
            ->getJson('/__portal-sso-probe')
            ->assertOk()
            ->assertJson(['user' => 'admin', 'token' => 'gen-1']);

        $this->assertSame('gen-1', User::query()->where('username', 'admin')->value('session_token'));
        Event::assertDispatched(UserLoggedIn::class);
    }

    #[Test]
    public function an_unmapped_portal_user_stays_a_guest(): void
    {
        $this->user();

        $this->withHeader('X-Portal-Assertion', $this->assertion(['sub' => 'stranger']))
            ->getJson('/__portal-sso-probe')
            ->assertJson(['user' => null]);
    }

    #[Test]
    public function a_bad_signature_stays_a_guest(): void
    {
        $this->user();
        $assertion = PortalAssertionVerifyTest::mint(
            ['sub' => 'portal-user', 'adm' => true, 'app' => 'nntmux', 'iat' => time(), 'exp' => time() + 60],
            str_repeat('z', 32),
        );

        $this->withHeader('X-Portal-Assertion', $assertion)
            ->getJson('/__portal-sso-probe')
            ->assertJson(['user' => null]);
    }

    #[Test]
    public function sso_is_off_without_a_key(): void
    {
        $this->user();
        config(['portal_sso.key' => '']);

        $this->withHeader('X-Portal-Assertion', $this->assertion())
            ->getJson('/__portal-sso-probe')
            ->assertJson(['user' => null]);
    }

    #[Test]
    public function an_already_authenticated_session_is_left_alone(): void
    {
        $this->user();
        $other = $this->user('bob');

        $this->actingAs($other)
            ->withHeader('X-Portal-Assertion', $this->assertion())
            ->getJson('/__portal-sso-probe')
            ->assertJson(['user' => 'bob']);
    }
}
