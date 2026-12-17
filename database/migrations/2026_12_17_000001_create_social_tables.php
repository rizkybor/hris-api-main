<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Konten Sosial: the connected Facebook Page + Instagram account (single
     * row, secrets encrypted at rest), the content calendar (posts in Feed /
     * Reels / Story format) and each post's media (uploaded, or referenced
     * from a Google Drive folder and copied in before publishing). Only the
     * free Graph API is used: organic posts, no ads.
     */
    public function up(): void
    {
        Schema::create('social_settings', function (Blueprint $table) {
            $table->id();
            $table->string('meta_app_id')->nullable();
            $table->text('meta_app_secret')->nullable();
            $table->string('page_id')->nullable();
            $table->string('page_name')->nullable();
            $table->text('page_access_token')->nullable();
            $table->string('ig_user_id')->nullable();
            $table->string('ig_username')->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->text('google_api_key')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('social_posts', function (Blueprint $table) {
            $table->id();
            $table->string('format', 10)->default('feed'); // feed | reels | story
            $table->string('title')->nullable();
            $table->text('notes')->nullable();
            $table->text('caption')->nullable();
            $table->string('link', 500)->nullable();
            $table->json('targets');
            $table->string('drive_folder_url', 500)->nullable();
            $table->boolean('share_to_feed')->default(true);
            $table->unsignedInteger('cover_offset_ms')->nullable();
            $table->string('status', 20)->default('draft')->index();
            $table->timestamp('scheduled_at')->nullable()->index();
            $table->timestamp('published_at')->nullable();
            $table->string('fb_post_id')->nullable();
            $table->string('fb_permalink', 500)->nullable();
            $table->string('ig_media_id')->nullable();
            $table->string('ig_permalink', 500)->nullable();
            $table->json('progress')->nullable();
            $table->json('errors')->nullable();
            $table->string('source', 10)->default('opus'); // opus | sheet
            $table->string('import_key', 64)->nullable()->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('social_post_media', function (Blueprint $table) {
            $table->id();
            $table->foreignId('social_post_id')->constrained('social_posts')->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->string('role', 10)->default('item'); // item | cover
            $table->string('type', 10); // image | video
            $table->string('name')->nullable();
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('drive_file_id')->nullable();
            $table->string('path')->nullable(); // public disk, null until copied from Drive
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_post_media');
        Schema::dropIfExists('social_posts');
        Schema::dropIfExists('social_settings');
    }
};
