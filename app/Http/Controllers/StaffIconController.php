<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Support\CompanySettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The staff app's home-screen icon: the restaurant's own logo.
 *
 * The sidebar shows the Company Icon from Settings > Logos & Images (or, failing
 * that, the Site Logo). A home-screen icon is a square, so that same artwork is
 * placed on a white square, as large as it can be without being cut off, and
 * cached by the browser. A wide wordmark keeps its proportions; a square mark
 * fills the tile. With `?m=1` the artwork is scaled into the central 70%, which is
 * the part of an icon an Android launcher never crops (the "maskable" variant).
 *
 * No logo uploaded, no GD, or a file GD cannot read (SVG): the static orange
 * icon is sent instead, so an install never ends up with a broken picture.
 */
class StaffIconController extends Controller
{
    public const SIZES = [180, 192, 512];

    public function __invoke(Request $request, int $size): Response
    {
        abort_unless(in_array($size, self::SIZES, true), 404);

        $path = $this->sourcePath();
        $static = public_path('assets/img/'.($size === 180 ? 'apple-touch-icon' : 'icon-'.$size).'.png');

        if ($path === null || ! function_exists('imagecreatefromstring')) {
            return $this->file($static);
        }

        $disk = Storage::disk('public');
        $etag = md5($path.'|'.$disk->lastModified($path).'|'.$size.'|'.($request->boolean('m') ? 'm' : 'a'));

        if ($request->headers->get('If-None-Match') === '"'.$etag.'"') {
            return response('', 304)->setEtag($etag)->setPublic();
        }

        $png = $this->compose($disk->get($path), $size, $request->boolean('m'));

        if ($png === null) {
            return $this->file($static);
        }

        return response($png, 200, ['Content-Type' => 'image/png'])
            ->setEtag($etag)->setPublic()->setMaxAge(86400);
    }

    /** The stored path of the artwork the sidebar shows, or null. */
    private function sourcePath(): ?string
    {
        foreach (['company_icon', 'site_logo'] as $key) {
            $path = CompanySettings::isFile($key) ? (Setting::map()[$key] ?? null) : null;

            if (filled($path) && Storage::disk('public')->exists($path)
                && ! str_ends_with(strtolower($path), '.svg')) {
                return $path;
            }
        }

        return null;
    }

    private function compose(string $bytes, int $size, bool $maskable): ?string
    {
        $src = @imagecreatefromstring($bytes);

        if ($src === false) {
            return null;
        }

        $sw = imagesx($src);
        $sh = imagesy($src);

        if ($sw < 8 || $sh < 8) {
            return null;
        }

        $canvas = imagecreatetruecolor($size, $size);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagealphablending($canvas, true);

        $box = (int) round($size * ($maskable ? 0.70 : 0.88));
        $scale = min($box / $sw, $box / $sh);
        $dw = max(1, (int) round($sw * $scale));
        $dh = max(1, (int) round($sh * $scale));

        imagecopyresampled($canvas, $src, intdiv($size - $dw, 2), intdiv($size - $dh, 2), 0, 0, $dw, $dh, $sw, $sh);

        ob_start();
        imagepng($canvas, null, 6);
        $png = (string) ob_get_clean();

        imagedestroy($src);
        imagedestroy($canvas);

        return $png === '' ? null : $png;
    }

    private function file(string $path): BinaryFileResponse
    {
        return response()->file($path, ['Content-Type' => 'image/png', 'Cache-Control' => 'public, max-age=3600']);
    }
}
