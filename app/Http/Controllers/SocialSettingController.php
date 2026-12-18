<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Models\SocialSetting;
use App\Services\Social\InstagramFeed;
use App\Services\Social\MetaGraphService;
use App\Support\QueueMode;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Spatie\Permission\Middleware\PermissionMiddleware;

/**
 * Connects OPUS to the Facebook Page + Instagram account. The user pastes a
 * short-lived token from Graph API Explorer once; OPUS swaps it for a
 * non-expiring Page token and stores it encrypted. Tokens are never sent
 * back to the browser.
 */
class SocialSettingController extends Controller implements HasMiddleware
{
    public static function middleware()
    {
        return [
            new Middleware(PermissionMiddleware::using(['social-setting|social-menu']), only: ['show']),
            new Middleware(PermissionMiddleware::using(['social-setting']), except: ['show']),
        ];
    }

    public function show()
    {
        return ResponseHelper::jsonResponse(true, 'Social Settings Retrieved Successfully', $this->payload(SocialSetting::current()), 200);
    }

    /**
     * Swap the user token and save the chosen Page. With several Pages and
     * no page_id yet, answers 422 with the Pages to choose from.
     */
    public function connect(Request $request, MetaGraphService $meta)
    {
        $data = $request->validate([
            'meta_app_id' => ['nullable', 'string', 'regex:/^\d{5,30}$/'],
            'meta_app_secret' => ['nullable', 'string', 'min:16', 'max:100'],
            'user_token' => ['required', 'string', 'min:20', 'max:2000'],
            'page_id' => ['nullable', 'string', 'max:50'],
        ], [
            'meta_app_id.regex' => 'App ID berisi angka saja (lihat App settings → Basic).',
        ]);

        $setting = SocialSetting::current();
        $appId = filled($data['meta_app_id'] ?? null) ? $data['meta_app_id'] : $setting->appId();
        $appSecret = filled($data['meta_app_secret'] ?? null) ? trim($data['meta_app_secret']) : $setting->appSecret();
        if (! $appId || ! $appSecret) {
            return $this->invalid('meta_app_secret', 'Isi App ID dan App Secret aplikasi Meta (App settings → Basic).');
        }

        try {
            $longToken = $meta->exchangeLongLivedToken($appId, $appSecret, trim($data['user_token']));
            $pages = $meta->pages($longToken);
        } catch (RuntimeException $e) {
            return $this->invalid('user_token', $e->getMessage());
        }

        if (empty($pages)) {
            return $this->invalid('user_token', 'Tidak ada Facebook Page yang bisa diakses token ini. Saat Generate Access Token, centang Page Anda dan izin pages_show_list.');
        }

        $page = filled($data['page_id'] ?? null)
            ? collect($pages)->firstWhere('id', $data['page_id'])
            : (count($pages) === 1 ? $pages[0] : null);

        if (! $page) {
            return response()->json([
                'success' => false,
                'message' => 'Pilih Facebook Page yang akan dipakai.',
                'errors' => ['page_id' => ['Pilih Facebook Page yang akan dipakai.']],
                'data' => ['pages' => collect($pages)->map(fn ($p) => collect($p)->only(['id', 'name', 'ig_username']))->values()],
            ], 422);
        }
        if (! $page['access_token']) {
            return $this->invalid('user_token', 'Token tidak punya akses kelola Page ini. Pastikan izin pages_manage_posts dicentang.');
        }

        $setting->fill([
            'meta_app_id' => $appId,
            'page_id' => $page['id'],
            'page_name' => $page['name'],
            'page_access_token' => $page['access_token'],
            'ig_user_id' => $page['ig_user_id'],
            'ig_username' => $page['ig_username'],
            'connected_at' => now(),
            'updated_by' => $request->user()?->id,
        ]);
        if (filled($data['meta_app_secret'] ?? null)) {
            $setting->meta_app_secret = trim($data['meta_app_secret']);
        }
        $setting->save();

        InstagramFeed::forget();
        activity('Social')->causedBy($request->user())->withProperties(['page' => $page['name'], 'instagram' => $page['ig_username']])->event('social_connected')->log('Facebook Page terhubung ke Konten Sosial');

        return ResponseHelper::jsonResponse(true, 'Facebook Page terhubung', $this->payload($setting), 200);
    }

    /** Live check that the saved token still works, with follower counts. */
    public function test(MetaGraphService $meta)
    {
        $setting = SocialSetting::current();
        if (! $setting->isConnected()) {
            return ResponseHelper::jsonResponse(false, 'Facebook Page belum terhubung.', null, 422);
        }

        try {
            $summary = $meta->accountSummary($setting->page_id, $setting->pageToken(), $setting->ig_user_id);
        } catch (RuntimeException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, 422);
        }

        return ResponseHelper::jsonResponse(true, 'Koneksi berhasil', $summary, 200);
    }

    /** Forget the Page token (App ID/secret stay, to reconnect quickly). */
    public function disconnect(Request $request)
    {
        $setting = SocialSetting::current();
        if ($setting->exists) {
            $setting->fill([
                'page_id' => null, 'page_name' => null, 'page_access_token' => null,
                'ig_user_id' => null, 'ig_username' => null, 'connected_at' => null,
                'updated_by' => $request->user()?->id,
            ])->save();
            InstagramFeed::forget();
            activity('Social')->causedBy($request->user())->event('social_disconnected')->log('Facebook Page diputus dari Konten Sosial');
        }

        return ResponseHelper::jsonResponse(true, 'Koneksi diputus', $this->payload($setting), 200);
    }

    /** Save (verified with a tiny Drive call) or clear the Google API key. */
    public function updateGoogle(Request $request)
    {
        $data = $request->validate(['google_api_key' => ['required', 'string', 'min:20', 'max:200']]);
        $key = trim($data['google_api_key']);

        $response = Http::acceptJson()->timeout(20)->get('https://www.googleapis.com/drive/v3/about', ['fields' => 'kind', 'key' => $key]);
        // "about" needs OAuth, so 401 = key accepted; 400/403 = bad key or Drive API not enabled.
        if (in_array($response->status(), [400, 403], true)) {
            $message = $response->json('error.message') ?? 'API key ditolak Google.';
            $hint = str_contains($message, 'has not been used') || str_contains($message, 'disabled')
                ? 'Aktifkan Google Drive API dan Google Sheets API di project Google Cloud ini.'
                : 'API key tidak valid atau dibatasi untuk API lain.';

            return $this->invalid('google_api_key', "{$hint} (Google: {$message})");
        }

        $setting = SocialSetting::current();
        $setting->fill(['google_api_key' => $key, 'updated_by' => $request->user()?->id])->save();

        return ResponseHelper::jsonResponse(true, 'API key Google disimpan', $this->payload($setting), 200);
    }

    public function clearGoogle(Request $request)
    {
        $setting = SocialSetting::current();
        if ($setting->exists) {
            $setting->fill(['google_api_key' => null, 'updated_by' => $request->user()?->id])->save();
        }

        return ResponseHelper::jsonResponse(true, 'API key Google dihapus', $this->payload($setting), 200);
    }

    private function payload(SocialSetting $setting): array
    {
        $googleKey = $setting->googleApiKey();

        $secret = $setting->appSecret();

        return [
            'connected' => $setting->isConnected(),
            'queue_sync' => QueueMode::isSync(),
            'meta_app_id' => $setting->appId(),
            'app_secret_configured' => filled($secret),
            'app_source' => $setting->meta_app_id ? 'backoffice' : (config('services.meta.app_id') ? 'env' : null),
            'page_id' => $setting->page_id,
            'page_name' => $setting->page_name,
            'ig_user_id' => $setting->ig_user_id,
            'ig_username' => $setting->ig_username,
            'connected_at' => $setting->connected_at,
            'graph_version' => config('services.meta.graph_version'),
            'google_configured' => filled($googleKey),
            'google_source' => rescue(fn () => $setting->google_api_key, null, false) ? 'backoffice' : (config('services.google_drive.api_key') ? 'env' : null),
            'google_key_hint' => $googleKey ? '••••'.substr($googleKey, -4) : null,
        ];
    }

    private function invalid(string $field, string $message)
    {
        return response()->json(['success' => false, 'message' => $message, 'errors' => [$field => [$message]], 'data' => null], 422);
    }
}
