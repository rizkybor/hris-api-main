<?php

namespace App\Http\Controllers;

use App\Services\Social\InstagramFeed;

/**
 * Latest Instagram posts for the company website (no login). Only public
 * post data leaves OPUS; the Meta token never does.
 */
class PublicInstagramController extends Controller
{
    public function __construct(private InstagramFeed $feed) {}

    public function latest()
    {
        $feed = $this->feed->latest();
        $username = $feed['username'];

        return response()->json([
            'username' => $username,
            'profile_url' => $username ? "https://www.instagram.com/{$username}/" : null,
            'posts' => array_map(fn ($p) => [
                'id' => $p['id'],
                'caption' => $p['caption'],
                'permalink' => $p['permalink'],
                'timestamp' => $p['timestamp'],
                'type' => $p['type'],
                'image' => route('public.instagram.image', ['id' => $p['id']]),
            ], $feed['posts']),
        ])->header('Cache-Control', 'public, max-age=600');
    }

    public function image(string $id)
    {
        $path = $this->feed->imagePath($id);
        abort_unless($path, 404);

        return response()->file($path, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }
}
