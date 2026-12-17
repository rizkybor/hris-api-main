<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Services\Social\SheetCalendarImporter;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\Permission\Middleware\PermissionMiddleware;

/** One-time import of the old Content Calendar Google Sheet into Konten Sosial. */
class SocialImportController extends Controller implements HasMiddleware
{
    public static function middleware()
    {
        return [new Middleware(PermissionMiddleware::using(['social-create']))];
    }

    public function preview(Request $request, SheetCalendarImporter $importer)
    {
        $url = $request->validate(['url' => 'required|string|max:500'])['url'];

        try {
            $preview = $importer->preview($url);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['url' => $e->getMessage()]);
        }

        $rows = collect($preview['rows']);

        return ResponseHelper::jsonResponse(true, 'Sheet Preview Retrieved Successfully', [
            'rows' => $rows->map(fn ($r) => collect($r)->except(['notes', 'caption'])->put('caption_excerpt', mb_substr((string) $r['caption'], 0, 140)))->values(),
            'summary' => [
                'total' => $rows->count(),
                'new' => $rows->where('exists', false)->count(),
                'published' => $rows->where('exists', false)->where('status', 'published')->count(),
                'cancelled' => $rows->where('exists', false)->where('status', 'cancelled')->count(),
                'draft' => $rows->where('exists', false)->where('status', 'draft')->count(),
            ],
        ], 200);
    }

    public function store(Request $request, SheetCalendarImporter $importer)
    {
        $data = $request->validate([
            'url' => 'required|string|max:500',
            // The rows picked in the preview (their keys); omitted = every new row.
            'keys' => 'sometimes|array|min:1|max:1000',
            'keys.*' => 'string|size:40',
        ], ['keys.min' => 'Pilih minimal satu baris untuk diimport.']);

        try {
            $result = $importer->import($data['url'], $request->user()?->id, $data['keys'] ?? null);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['url' => $e->getMessage()]);
        }

        activity('Social')->causedBy($request->user())->withProperties($result)->event('social_imported')->log('Import Content Calendar ke Konten Sosial');

        return ResponseHelper::jsonResponse(true, "{$result['created']} posting diimport", $result, 200);
    }
}
