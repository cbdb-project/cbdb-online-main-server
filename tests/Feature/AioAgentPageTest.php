<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 專家工具「CBDB AIO Agent」入口頁（docs/CBDB_AIO_AGENT_ENTRY_PLAN.md D-2／D-3）。
 */
class AioAgentPageTest extends TestCase {
    use RefreshDatabase;

    private function activeUser(): User {
        return User::factory()->create(['is_active' => User::STATUS_ACTIVE, 'is_admin' => User::ROLE_REGULAR]);
    }

    #[Test]
    public function guests_are_redirected_to_login(): void {
        $this->get('/app/aio-agent')->assertRedirect(route('login'));
    }

    #[Test]
    public function inactive_users_are_forbidden(): void {
        $user = User::factory()->create(['is_active' => User::STATUS_INACTIVE, 'is_admin' => User::ROLE_REGULAR]);

        $this->actingAs($user)->get(route('app.aio-agent.index'))->assertForbidden();
    }

    #[Test]
    public function active_users_get_the_page_with_the_agent_url(): void {
        // 明確設定而非依賴 config 預設：開發者本機 .env 若設了 CBDB_AIO_AGENT_URL，測試不該因此變紅。
        config(['services.cbdb_aio_agent.url' => 'https://54-249-85-91.sslip.io/']);

        $this->actingAs($this->activeUser())
            ->get(route('app.aio-agent.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('AioAgent/Index')
                ->where('agentUrl', 'https://54-249-85-91.sslip.io/'));
    }

    #[Test]
    public function a_configured_url_is_passed_through(): void {
        config(['services.cbdb_aio_agent.url' => '  https://agent.example.org/chat  ']);
        Log::spy();

        $this->actingAs($this->activeUser())
            ->get(route('app.aio-agent.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('agentUrl', 'https://agent.example.org/chat'));

        $this->assertNoAgentUrlWarning();
    }

    /** 只看本功能的 warning，其他程式碼碰巧寫的 warning 不影響斷言。 */
    private function assertNoAgentUrlWarning(): void {
        Log::shouldNotHaveReceived('warning', [
            \Mockery::on(fn ($message) => is_string($message) && str_contains($message, 'CBDB AIO Agent URL')),
            \Mockery::andAnyOthers(),
        ]);
    }

    /**
     * 不是 http／https 絕對網址的設定一律視為未設定，不渲染成連結；
     * 有設定值卻無效時寫 warning（只記原因、不記網址），讓維運端看得到設定錯了。
     */
    #[Test]
    #[DataProvider('invalidUrls')]
    public function invalid_urls_are_treated_as_not_configured(mixed $url, ?string $reason): void {
        config(['services.cbdb_aio_agent.url' => $url]);
        Log::spy();

        $this->actingAs($this->activeUser())
            ->get(route('app.aio-agent.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('AioAgent/Index')
                ->where('agentUrl', null));

        if ($reason === null) {
            $this->assertNoAgentUrlWarning();

            return;
        }

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context) => str_contains($message, 'CBDB AIO Agent URL')
                && $context === ['reason' => $reason]
                && (!is_string($url) || trim($url) === '' || !str_contains($message, trim($url)))
                // 連部分內容（host）也不能出現在訊息裡。
                && (!is_string($url) || !is_string($host = parse_url(trim($url), PHP_URL_HOST)) || $host === '' || !str_contains($message, $host)));

        // 不只上面那一筆：這次請求的**任何** warning（訊息或 context）都不能帶網址內容。
        if (is_string($url) && trim($url) !== '') {
            $leaks = fn ($value) => str_contains((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), trim($url));
            Log::shouldNotHaveReceived('warning', [\Mockery::on($leaks), \Mockery::andAnyOthers()]);
            Log::shouldNotHaveReceived('warning', [\Mockery::any(), \Mockery::on($leaks), \Mockery::andAnyOthers()]);
        }
    }

    public static function invalidUrls(): array {
        return [
            'null（未設定，不記 log）' => [null, null],
            'empty' => ['', 'blank'],
            'whitespace' => ['   ', 'blank'],
            'javascript scheme' => ['javascript:alert(1)', 'malformed'],
            'data scheme' => ['data:text/html,<script>alert(1)</script>', 'malformed'],
            'ftp scheme' => ['ftp://example.org/', 'unsupported_scheme'],
            'relative path' => ['/app/aio-agent', 'malformed'],
            'protocol relative' => ['//example.org/', 'malformed'],
            'not a string' => [['https://example.org/'], 'not_a_string'],
        ];
    }
}
