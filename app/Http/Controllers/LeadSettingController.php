<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Models\LeadCategory;
use App\Models\LeadFinderSetting;
use App\Models\LeadLocation;
use App\Services\Leads\ApifyService;
use App\Services\Leads\LeadMessageTemplates;
use App\Services\Leads\SalesRhythm;
use App\Services\Leads\SerperService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Spatie\Permission\Middleware\PermissionMiddleware;

/**
 * Search targets for the Leads Finder: categories ("klinik gigi") and
 * locations ("Jakarta Selatan"). Every active pair becomes one query.
 */
class LeadSettingController extends Controller implements HasMiddleware
{
    public static function middleware()
    {
        return [
            new Middleware(PermissionMiddleware::using(['leads-setting|leads-search']), only: ['index']),
            new Middleware(PermissionMiddleware::using(['leads-setting']), except: ['index']),
        ];
    }

    public function index()
    {
        return ResponseHelper::jsonResponse(true, 'Lead Settings Retrieved Successfully', [
            'categories' => LeadCategory::orderBy('label')->get(),
            'locations' => LeadLocation::orderBy('name')->get(),
            'message_templates' => $this->templatesPayload(),
            'priority' => LeadFinderSetting::priorityRule(),
            'rhythm' => SalesRhythm::settings(),
        ], 200);
    }

    /** Which leads count as priority in the report and the list's default order. */
    public function updatePriority(Request $request)
    {
        $data = $request->validate([
            'website' => ['required', Rule::in(LeadFinderSetting::PRIORITY_WEBSITE)],
            'contact' => ['required', Rule::in(LeadFinderSetting::PRIORITY_CONTACT)],
        ]);

        $setting = LeadFinderSetting::current();
        $setting->priority_website = $data['website'];
        $setting->priority_contact = $data['contact'];
        $setting->updated_by = $request->user()?->id;
        $setting->save();

        return ResponseHelper::jsonResponse(true, 'Prioritas leads disimpan', LeadFinderSetting::priorityRule(), 200);
    }

    /** Follow-up sequence and weekly targets (SalesRhythm). */
    public function updateRhythm(Request $request)
    {
        SalesRhythm::save($request->validate(SalesRhythm::rules(), [
            'cadence.*.day.distinct' => 'Hari tiap langkah follow-up harus berbeda.',
        ]), $request->user()?->id);

        return ResponseHelper::jsonResponse(true, 'Ritme follow-up disimpan', SalesRhythm::settings(), 200);
    }

    public function storeCategory(Request $request)
    {
        $data = $request->validate([
            'keyword' => 'required|string|max:255',
            'label' => 'required|string|max:255',
            'niche' => 'nullable|string|in:sme,b2b',
            'is_active' => 'boolean',
        ]);

        return ResponseHelper::jsonResponse(true, 'Kategori ditambahkan', LeadCategory::create($data), 201);
    }

    public function updateCategory(Request $request, string $id)
    {
        $category = LeadCategory::find($id);
        if (! $category) {
            return ResponseHelper::jsonResponse(false, 'Kategori tidak ditemukan', null, 404);
        }
        $category->update($request->validate([
            'keyword' => 'sometimes|required|string|max:255',
            'label' => 'sometimes|required|string|max:255',
            'niche' => 'sometimes|nullable|string|in:sme,b2b',
            'is_active' => 'sometimes|boolean',
        ] + LeadMessageTemplates::rules()));

        return ResponseHelper::jsonResponse(true, 'Kategori diperbarui', $category, 200);
    }

    public function destroyCategory(string $id)
    {
        $deleted = LeadCategory::whereKey($id)->delete();

        return $deleted
            ? ResponseHelper::jsonResponse(true, 'Kategori dihapus', null, 200)
            : ResponseHelper::jsonResponse(false, 'Kategori tidak ditemukan', null, 404);
    }

    /**
     * Default WhatsApp/email text for categories without their own. Empty
     * fields go back to the built-in text.
     */
    public function updateMessageTemplates(Request $request)
    {
        $data = $request->validate(LeadMessageTemplates::rules());

        $setting = LeadFinderSetting::current();
        foreach ($data as $field => $value) {
            $value = is_string($value) ? trim($value) : $value;
            // Saving the built-in text as-is keeps following future updates of it.
            $setting->{$field} = filled($value) && $value !== LeadMessageTemplates::BUILT_IN[$field] ? $value : null;
        }
        $setting->updated_by = $request->user()?->id;
        $setting->save();

        return ResponseHelper::jsonResponse(true, 'Template pesan disimpan', $this->templatesPayload(), 200);
    }

    private function templatesPayload(): array
    {
        return [
            'defaults' => LeadMessageTemplates::defaults(),
            'built_in' => LeadMessageTemplates::BUILT_IN,
            'presets' => LeadMessageTemplates::presets(),
            'placeholders' => LeadMessageTemplates::PLACEHOLDERS,
            'company' => LeadMessageTemplates::companyName(),
            'company_website' => LeadMessageTemplates::COMPANY_WEBSITE,
        ];
    }

    /** Apify account status; the token itself is never returned, only its last 4 chars. */
    public function apify(ApifyService $apify)
    {
        $setting = LeadFinderSetting::current();
        $dbToken = $setting->apify_token;
        $envToken = config('services.apify.token');
        $token = $dbToken ?: $envToken;

        return ResponseHelper::jsonResponse(true, 'Apify Settings Retrieved Successfully', [
            'configured' => filled($token),
            'source' => $dbToken ? 'backoffice' : ($envToken ? 'env' : null),
            'token_hint' => $token ? '••••'.substr($token, -4) : null,
            'username' => $dbToken ? $setting->apify_username : null,
            'max_places_per_search' => LeadFinderSetting::maxPlacesPerSearch(),
            'updated_at' => $setting->exists ? $setting->updated_at : null,
            'credit' => filled($token) ? $apify->credit() : null,
        ], 200);
    }

    /**
     * Save a new Apify token (verified with Apify first) and/or the number
     * of places per search. Leave apify_token out to keep the current one.
     */
    public function updateApify(Request $request, ApifyService $apify)
    {
        $data = $request->validate([
            'apify_token' => ['nullable', 'string', 'min:10', 'max:255'],
            'max_places_per_search' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $setting = LeadFinderSetting::current();
        if (filled($data['apify_token'] ?? null)) {
            $token = trim($data['apify_token']);
            try {
                $account = $apify->verifyToken($token);
            } catch (\Throwable $e) {
                return ResponseHelper::jsonResponse(false, 'Tidak bisa menghubungi Apify untuk mengecek token. Coba lagi.', null, 422);
            }
            if (! $account) {
                return ResponseHelper::jsonResponse(false, 'Token Apify tidak valid. Periksa lagi di console.apify.com → Settings → API & Integrations.', ['errors' => ['apify_token' => ['Token tidak valid']]], 422);
            }
            $setting->apify_token = $token;
            $setting->apify_username = $account['username'];
        }
        if (array_key_exists('max_places_per_search', $data)) {
            $setting->max_places_per_search = $data['max_places_per_search'];
        }
        $setting->updated_by = $request->user()?->id;
        $setting->save();

        return $this->apify($apify);
    }

    /** Remove the backoffice token: searches fall back to APIFY_TOKEN in .env (if any). */
    public function clearApify(ApifyService $apify)
    {
        $setting = LeadFinderSetting::current();
        if ($setting->exists) {
            $setting->update(['apify_token' => null, 'apify_username' => null]);
        }

        return $this->apify($apify);
    }

    public function storeLocation(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'niche' => 'nullable|string|in:sme,b2b',
            'is_active' => 'boolean',
        ]);

        return ResponseHelper::jsonResponse(true, 'Area ditambahkan', LeadLocation::create($data), 201);
    }

    public function updateLocation(Request $request, string $id)
    {
        $location = LeadLocation::find($id);
        if (! $location) {
            return ResponseHelper::jsonResponse(false, 'Area tidak ditemukan', null, 404);
        }
        $location->update($request->validate([
            'name' => 'sometimes|required|string|max:255',
            'niche' => 'sometimes|nullable|string|in:sme,b2b',
            'is_active' => 'sometimes|boolean',
        ]));

        return ResponseHelper::jsonResponse(true, 'Area diperbarui', $location, 200);
    }

    public function destroyLocation(string $id)
    {
        $deleted = LeadLocation::whereKey($id)->delete();

        return $deleted
            ? ResponseHelper::jsonResponse(true, 'Area dihapus', null, 200)
            : ResponseHelper::jsonResponse(false, 'Area tidak ditemukan', null, 404);
    }

    /** Serper.dev account status; the key itself is never returned, only its last 4 chars. */
    public function serper(SerperService $serper)
    {
        $setting = LeadFinderSetting::current();
        $dbKey = $setting->serper_api_key;
        $envKey = config('services.serper.api_key');
        $key = $dbKey ?: $envKey;

        return ResponseHelper::jsonResponse(true, 'Serper Settings Retrieved Successfully', [
            'configured' => filled($key),
            'source' => $dbKey ? 'backoffice' : ($envKey ? 'env' : null),
            'key_hint' => $key ? '••••'.substr($key, -4) : null,
            'updated_at' => $setting->exists ? $setting->updated_at : null,
            'usage' => filled($key) ? $serper->usageSummary() : null,
        ], 200);
    }

    /**
     * Save a new Serper API key. Leave it out to keep the current one.
     *
     * Swapping to a different key (e.g. a new free Serper account after the
     * first one's one-time 2,500-query quota runs out) resets the usage
     * counter, since the new key has its own separate quota.
     */
    public function updateSerper(Request $request)
    {
        $data = $request->validate([
            'serper_api_key' => ['nullable', 'string', 'min:10', 'max:255'],
        ]);

        $setting = LeadFinderSetting::current();
        if (filled($data['serper_api_key'] ?? null)) {
            $newKey = trim($data['serper_api_key']);
            if ($newKey !== $setting->serper_api_key) {
                $setting->serper_usage_count = 0;
            }
            $setting->serper_api_key = $newKey;
        }
        $setting->updated_by = $request->user()?->id;
        $setting->save();

        return $this->serper(app(SerperService::class));
    }

    /** Remove the backoffice key: searches fall back to SERPER_API_KEY in .env (if any). */
    public function clearSerper()
    {
        $setting = LeadFinderSetting::current();
        if ($setting->exists) {
            $setting->update(['serper_api_key' => null, 'serper_usage_count' => 0]);
        }

        return $this->serper(app(SerperService::class));
    }
}
