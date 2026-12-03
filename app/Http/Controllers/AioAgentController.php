<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * 專家工具「CBDB AIO Agent」入口頁：說明外部服務並提供跳轉按鈕。
 *
 * 設計見 docs/CBDB_AIO_AGENT_ENTRY_PLAN.md：
 *  - D-2：需登入且帳號已啟用（與「專家工具」側邊欄閘門一致，後端獨立把關）。
 *  - D-3：跳轉網址由 `services.cbdb_aio_agent.url` 提供，只放行 http／https 絕對網址。
 */
class AioAgentController extends Controller {
    public function __construct() {
        $this->middleware('auth');
    }

    public function appIndex(): InertiaResponse {
        if (!Auth::user()->isActive()) {
            abort(403, __('nav.aio_agent_inactive'));
        }

        return Inertia::render('AioAgent/Index', [
            'agentUrl' => self::agentUrl(),
        ]);
    }

    /**
     * 讀取並驗證跳轉網址；不是 http／https 絕對網址（含空值、`javascript:`、相對路徑）一律回 null，
     * 讓頁面顯示「尚未設定」而不是渲染一條可能執行腳本的連結。
     */
    public static function agentUrl(): ?string {
        $url = config('services.cbdb_aio_agent.url');
        if (!is_string($url)) {
            return null;
        }

        $url = trim($url);
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = parse_url($url, PHP_URL_HOST);
        if (!in_array($scheme, ['http', 'https'], true) || !is_string($host) || $host === '') {
            return null;
        }

        return $url;
    }
}
