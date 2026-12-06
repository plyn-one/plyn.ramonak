<?php
declare(strict_types=1);

namespace Ramonak\Media;

use Ramonak\Http\Response;
use Ramonak\Site;

/**
 * A site's icons, all from its one logo: icon.svg among its templates, found there without a word in site.json (which
 * may name another file and the background: icon: {"svg": "<a file of its templates>", "background": "#rrggbb"}; the
 * background is otherwise the logo's first fill). The same file is the logo of its pages: site.logo, a data URI for an
 * img of the header, so a logo lives in one place. The icons: the browser's tab (favicon.ico of 16, 32 and 48 px, asked for at the root by browsers and crawlers that
 * read no page, and the SVG itself), the home screen of an iPhone (apple-touch-icon.png, 180 px on the background, as iOS
 * draws no transparency) and of Android (icon-192.png, icon-512.png and a maskable icon on the background, in
 * manifest.webmanifest). Each host answers them at its root; the pictures are made with Imagick on the first request and
 * kept under var/icons/<site>/<version>/, the version being the hash of the SVG and the background, which the links of
 * the pages carry so a new icon is fetched at once.
 */
final class Icons
{
    public const PATHS = ['/favicon.ico', '/icon.svg', '/apple-touch-icon.png', '/icon-192.png', '/icon-512.png',
        '/icon-maskable-512.png', '/manifest.webmanifest'];

    public function __construct(private string $varDir) {}

    /** @var array<string,?array{svg:string,background:string}> read once per file and change */
    private static array $read = [];

    /** @return ?array{svg:string,background:string} the site's icon, or null when it has no logo */
    public static function declared(Site $site): ?array
    {
        $icon = $site->declaration['icon'] ?? [];
        $icon = is_array($icon) ? $icon : [];
        $file = $site->dir . '/templates/' . basename(is_string($icon['svg'] ?? null) ? $icon['svg'] : 'icon.svg');
        $stamp = @filemtime($file);
        if ($stamp === false) {
            return null;
        }
        $key = $file . "\n" . $stamp . "\n" . json_encode($icon);
        if (!array_key_exists($key, self::$read)) {
            $svg = (string) file_get_contents($file);
            $background = (string) ($icon['background'] ?? self::firstFill($svg) ?? '#ffffff');
            self::$read[$key] = ['svg' => $svg, 'background' => preg_match('/^#[0-9a-f]{6}$/', $background = strtolower($background)) ? $background : '#ffffff'];
        }
        return self::$read[$key];
    }

    /** The logo of the site's pages, as a data URI for an img; null when it has none. */
    public static function dataUri(Site $site): ?string
    {
        $icon = self::declared($site);
        return $icon === null ? null : 'data:image/svg+xml,' . rawurlencode(trim($icon['svg']));
    }

    /** The first colour an SVG fills with (#rgb or #rrggbb), as #rrggbb. */
    private static function firstFill(string $svg): ?string
    {
        if (!preg_match('~\bfill\s*[=:]\s*["\']?\s*#([0-9a-fA-F]{6}|[0-9a-fA-F]{3})\b~', $svg, $m)) {
            return null;
        }
        $hex = strlen($m[1]) === 3 ? $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2] : $m[1];
        return '#' . strtolower($hex);
    }

    /** The version of a site's icons, for the links of its pages; null when it has none. */
    public static function version(Site $site): ?string
    {
        $icon = self::declared($site);
        return $icon === null ? null : substr(hash('sha256', $icon['svg'] . "\n" . $icon['background']), 0, 10);
    }

    /** The answer to one of PATHS for a site; null when the site has no icon or the path is none of them. */
    public function serve(Site $site, string $path): ?Response
    {
        if (!in_array($path, self::PATHS, true) || ($icon = self::declared($site)) === null) {
            return null;
        }
        $week = ['Cache-Control' => 'public, max-age=604800'];
        $version = (string) self::version($site);
        if ($path === '/icon.svg') {
            return new Response(200, $icon['svg'], ['Content-Type' => 'image/svg+xml'] + $week);
        }
        if ($path === '/manifest.webmanifest') {
            $name = $site->name($site->defaultLanguage);
            $png = fn (string $file, string $size, array $more = []) => ['src' => $file . '?v=' . $version, 'sizes' => $size, 'type' => 'image/png'] + $more;
            return new Response(200, json_encode(['name' => $name, 'short_name' => $name, 'start_url' => $site->home($site->defaultLanguage),
                'display' => 'browser', 'background_color' => $icon['background'], 'icons' => [$png('/icon-192.png', '192x192'),
                $png('/icon-512.png', '512x512'), $png('/icon-maskable-512.png', '512x512', ['purpose' => 'maskable'])]],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), ['Content-Type' => 'application/manifest+json'] + $week);
        }
        $file = $this->varDir . '/icons/' . $site->key . '/' . $version . $path;
        if (is_file($file)) {
            $bytes = (string) file_get_contents($file);
        } else {
            if (!extension_loaded('imagick')) {
                return null;
            }
            $bytes = $this->make($icon, $path);
            @mkdir(dirname($file), 0755, true);
            $tmp = $file . '.' . getmypid();
            if (file_put_contents($tmp, $bytes) !== false) {
                rename($tmp, $file);
            }
        }
        return new Response(200, $bytes, ['Content-Type' => $path === '/favicon.ico' ? 'image/x-icon' : 'image/png'] + $week);
    }

    /** @param array{svg:string,background:string} $icon */
    private function make(array $icon, string $path): string
    {
        return match ($path) {
            '/favicon.ico' => $this->ico($icon['svg'], [16, 32, 48]),
            '/apple-touch-icon.png' => $this->png($icon['svg'], 180, $icon['background'], 1.0),
            '/icon-192.png' => $this->png($icon['svg'], 192, null, 1.0),
            '/icon-512.png' => $this->png($icon['svg'], 512, null, 1.0),
            '/icon-maskable-512.png' => $this->png($icon['svg'], 512, $icon['background'], 0.8),
        };
    }

    /** The SVG drawn large once (1024 px on its longer side), to be scaled down sharply to any size. */
    private function drawn(string $svg): \Imagick
    {
        $probe = new \Imagick();
        $probe->setBackgroundColor(new \ImagickPixel('transparent'));
        $probe->readImageBlob($svg);
        $side = max($probe->getImageWidth(), $probe->getImageHeight(), 1);
        $im = new \Imagick();
        $im->setBackgroundColor(new \ImagickPixel('transparent'));
        $im->setResolution(72 * 1024 / $side, 72 * 1024 / $side);
        $im->readImageBlob($svg);
        $im->setImageFormat('png32');
        return $im;
    }

    private function scaled(string $svg, int $size): \Imagick
    {
        $im = $this->drawn($svg);
        $im->resizeImage($size, $size, \Imagick::FILTER_LANCZOS, 1, true);
        $canvas = new \Imagick();
        $canvas->newImage($size, $size, new \ImagickPixel('transparent'), 'png32');
        $canvas->compositeImage($im, \Imagick::COMPOSITE_OVER, intdiv($size - $im->getImageWidth(), 2), intdiv($size - $im->getImageHeight(), 2));
        return $canvas;
    }

    private function png(string $svg, int $size, ?string $background, float $share): string
    {
        $inner = (int) round($size * $share);
        $art = $this->scaled($svg, $inner);
        $canvas = new \Imagick();
        $canvas->newImage($size, $size, new \ImagickPixel($background ?? 'transparent'), 'png32');
        $canvas->compositeImage($art, \Imagick::COMPOSITE_OVER, intdiv($size - $inner, 2), intdiv($size - $inner, 2));
        $canvas->stripImage();
        return $canvas->getImageBlob();
    }

    /** @param list<int> $sizes */
    private function ico(string $svg, array $sizes): string
    {
        $ico = new \Imagick();
        foreach ($sizes as $size) {
            $frame = $this->scaled($svg, $size);
            $frame->setImageFormat('png32');
            $ico->addImage($frame);
        }
        $ico->setFormat('ico');
        return $ico->getImagesBlob();
    }
}
