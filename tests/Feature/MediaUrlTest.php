<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Uploaded photos come from this site unless MEDIA_URL points them at a CDN. */
class MediaUrlTest extends TestCase
{
    public function test_photos_are_served_from_this_site_by_default(): void
    {
        $this->assertSame(rtrim(config('app.url'), '/').'/storage/products/a.jpg', Storage::disk('public')->url('products/a.jpg'));
    }

    public function test_a_media_url_moves_every_photo_to_the_cdn(): void
    {
        $config = require base_path('config/filesystems.php');
        $this->assertStringContainsString('MEDIA_URL', file_get_contents(base_path('config/filesystems.php')));
        $this->assertSame(rtrim(config('app.url'), '/').'/storage', $config['disks']['public']['url']);

        putenv('MEDIA_URL=https://media.example.test/storage/');
        $_ENV['MEDIA_URL'] = $_SERVER['MEDIA_URL'] = 'https://media.example.test/storage/';

        try {
            $moved = require base_path('config/filesystems.php');
            $this->assertSame('https://media.example.test/storage', $moved['disks']['public']['url']);
        } finally {
            putenv('MEDIA_URL');
            unset($_ENV['MEDIA_URL'], $_SERVER['MEDIA_URL']);
        }
    }
}
