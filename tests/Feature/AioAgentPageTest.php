<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

        $this->actingAs($this->activeUser())
            ->get(route('app.aio-agent.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('agentUrl', 'https://agent.example.org/chat'));
    }

    /**
     * 不是 http／https 絕對網址的設定一律視為未設定，不渲染成連結。
     */
    #[Test]
    #[DataProvider('invalidUrls')]
    public function invalid_urls_are_treated_as_not_configured(mixed $url): void {
        config(['services.cbdb_aio_agent.url' => $url]);

        $this->actingAs($this->activeUser())
            ->get(route('app.aio-agent.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('AioAgent/Index')
                ->where('agentUrl', null));
    }

    public static function invalidUrls(): array {
        return [
            'null' => [null],
            'empty' => [''],
            'whitespace' => ['   '],
            'javascript scheme' => ['javascript:alert(1)'],
            'data scheme' => ['data:text/html,<script>alert(1)</script>'],
            'ftp scheme' => ['ftp://example.org/'],
            'relative path' => ['/app/aio-agent'],
            'protocol relative' => ['//example.org/'],
            'not a string' => [['https://example.org/']],
        ];
    }
}
