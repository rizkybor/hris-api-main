<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Models\LeadCategory;
use App\Models\LeadLocation;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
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
        ], 200);
    }

    public function storeCategory(Request $request)
    {
        $data = $request->validate([
            'keyword' => 'required|string|max:255',
            'label' => 'required|string|max:255',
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
            'is_active' => 'sometimes|boolean',
        ]));

        return ResponseHelper::jsonResponse(true, 'Kategori diperbarui', $category, 200);
    }

    public function destroyCategory(string $id)
    {
        $deleted = LeadCategory::whereKey($id)->delete();

        return $deleted
            ? ResponseHelper::jsonResponse(true, 'Kategori dihapus', null, 200)
            : ResponseHelper::jsonResponse(false, 'Kategori tidak ditemukan', null, 404);
    }

    public function storeLocation(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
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
}
