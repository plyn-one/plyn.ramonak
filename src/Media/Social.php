<?php
declare(strict_types=1);

namespace Ramonak\Media;

use Ramonak\Http\Response;
use Ramonak\Site;

/**
 * The picture social networks and messengers show with a link to a page (og:image): the page's own social_image, else its
 * image when it is wide enough for a preview (a portrait would be cut), else the site's (site.json social_image, or image).
 * Many of them read no AVIF or WebP, so a picture of those formats is given as a JPEG, /social-image<its path>.jpg, made
 * on the first request and never enlarged. A picture the engine cannot measure is named as it is.
 */
final class Social
{
    public const PREFIX = '/social-image/';
    private const MIN_WIDTH = 600;
    private const MIN_RATIO = 1.2;
    private const MAX_WIDTH = 1200;

    public function __construct(private string $publicDir, private string $varDir) {}

    /** @return ?array{url:string,width:?int,height:?int} */
    public function of(Site $site, array $fields): ?array
    {
        $own = is_string($fields['image'] ?? null) ? $fields['image'] : '';
        $size = $own === '' ? null : $this->size(self::path($own));
        $fits = $own !== '' && ($size === null || ($size[0] >= self::MIN_WIDTH && $size[0] >= $size[1] * self::MIN_RATIO));
        $chosen = null;
        foreach ([$fields['social_image'] ?? null, $fits ? $own : null, $site->declaration['social_image'] ?? null, $site->declaration['image'] ?? null, $own] as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                $chosen = self::path($candidate);
                break;
            }
        }
        if ($chosen === null) {
            return null;
        }
        $size = $this->size($chosen);
        if ($size !== null && preg_match('/\.(avif|webp)$/i', $chosen) && extension_loaded('imagick')) {
            $scale = min(1, self::MAX_WIDTH / $size[0]);
            return ['url' => $site->url(rtrim(self::PREFIX, '/') . $chosen . '.jpg'), 'width' => (int) round($size[0] * $scale), 'height' => (int) round($size[1] * $scale)];
        }
        return ['url' => $site->url($chosen), 'width' => $size[0] ?? null, 'height' => $size[1] ?? null];
    }

    /** The JPEG of a picture at /social-image<its path>.jpg, or null when there is no such picture. */
    public function serve(string $path): ?Response
    {
        if (!str_starts_with($path, self::PREFIX) || !preg_match('/\.(avif|webp)\.jpg$/i', $path) || !extension_loaded('imagick')) {
            return null;
        }
        $source = $this->file(substr($path, strlen(self::PREFIX) - 1, -4));
        if ($source === null) {
            return null;
        }
        $kept = $this->varDir . '/social/' . hash('sha256', $source . "\n" . filemtime($source) . "\n" . filesize($source)) . '.jpg';
        if (!is_file($kept)) {
            $im = new \Imagick($source);
            $im->setImageBackgroundColor(new \ImagickPixel('white'));
            $im = $im->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
            if ($im->getImageWidth() > self::MAX_WIDTH) {
                $im->resizeImage(self::MAX_WIDTH, 0, \Imagick::FILTER_LANCZOS, 1);
            }
            $im->setImageFormat('jpeg');
            $im->setImageCompressionQuality(85);
            $im->stripImage();
            @mkdir(dirname($kept), 0755, true);
            $tmp = $kept . '.' . bin2hex(random_bytes(4));
            file_put_contents($tmp, $im->getImageBlob());
            rename($tmp, $kept);
        }
        return new Response(200, (string) file_get_contents($kept), ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'public, max-age=604800']);
    }

    private static function path(string $path): string
    {
        return '/' . ltrim($path, '/');
    }

    /** The file of a picture among the site's assets or media, which the web server itself sends; null for any other. */
    private function file(string $path): ?string
    {
        $file = $this->publicDir . $path;
        return preg_match('~^/(assets|media)/[A-Za-z0-9._/-]+\.(jpe?g|png|webp|avif)$~iD', $path) && !str_contains($path, '..') && is_file($file) ? $file : null;
    }

    /** @return ?array{0:int,1:int} */
    private function size(string $path): ?array
    {
        $file = $this->file($path);
        $size = $file === null ? false : @getimagesize($file);
        return $size !== false && $size[0] > 0 && $size[1] > 0 ? [$size[0], $size[1]] : null;
    }
}
