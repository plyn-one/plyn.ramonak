<?php
declare(strict_types=1);

namespace Ramonak;

/**
 * The .htaccess of the document root: built pages are sent by the web server (LiteSpeed or Apache) without PHP; the rest
 * goes to index.php. Written by bin/ramonak htaccess from the configuration, as noindex depends on it.
 *
 * A host where every domain shares one document root (Uberspace 8) can still give another application, such as the
 * statistics of a site, a host of its own: host_folders in the configuration names each such host and the folder of
 * the document root it is answered from. The folder holds its own .htaccess with RewriteEngine On, so these rules stop
 * at it; through the site's own hosts the folder is not found.
 */
final class Htaccess
{
    /**
     * @param array<string,string> $hostFolders host => folder of the document root
     * @param ?array<string,string> $headers the headers of safety (Config::securityHeaders()), else those of a configuration that sets none
     */
    public static function render(bool $experimental, string $cacheDir = '_cache', array $hostFolders = [], ?array $headers = null): string
    {
        $headers ??= (new Config(['experimental' => $experimental]))->securityHeaders();
        $safety = '';
        foreach ($headers as $name => $value) {
            $safety .= "  Header always set {$name} \"{$value}\"\n";
        }
        $hosts = '';
        foreach ($hostFolders as $host => $folder) {
            if (!preg_match('/^(?=.{1,253}$)[a-z0-9-]+(\.[a-z0-9-]+)+$/', (string) $host) || !preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', (string) $folder) || $folder === $cacheDir) {
                throw new \InvalidArgumentException("host_folders: {$host} => {$folder} is not a host and a folder of the document root");
            }
            $h = str_replace('.', '\\.', (string) $host);
            $hosts .= "\n  # {$host}: another application, answered from the folder {$folder}/\n"
                . "  RewriteCond %{HTTP_HOST} ^{$h}\$ [NC]\n  RewriteCond %{REQUEST_URI} !^/{$folder}/\n  RewriteRule ^(.*)\$ {$folder}/\$1 [L]\n"
                . "  RewriteCond %{ENV:REDIRECT_STATUS} ^\$\n  RewriteCond %{HTTP_HOST} !^{$h}\$ [NC]\n  RewriteRule ^{$folder}(/|\$) - [R=404,L]\n";
        }
        $robots = $experimental ? "\n<IfModule mod_headers.c>\n  Header always set X-Robots-Tag \"noindex, nofollow\"\n</IfModule>\n" : '';
        return <<<HT
# Written by bin/ramonak htaccess; change the configuration and write it again instead of editing it.
Options -Indexes -MultiViews
DirectoryIndex index.php
AddDefaultCharset utf-8
# a 404 of the web server itself (an address its rules refuse) gets the site's own not-found page
ErrorDocument 404 /index.php
{$robots}
<IfModule mod_rewrite.c>
  RewriteEngine On

  # one scheme: https
  RewriteCond %{HTTPS} !=on
  RewriteCond %{HTTP:X-Forwarded-Proto} !=https
  RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]
{$hosts}
  # the built pages are reached only through their addresses (not again for the not-found page that answers it)
  RewriteCond %{ENV:REDIRECT_STATUS} ^\$
  RewriteCond %{THE_REQUEST} \\s/{$cacheDir}/ [NC]
  RewriteRule ^ - [R=404,L]

  # a built page, for GET and HEAD without a query
  RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$
  RewriteCond %{QUERY_STRING} ^$
  RewriteCond %{REQUEST_URI} ^/$
  RewriteCond %{DOCUMENT_ROOT}/{$cacheDir}/%{HTTP_HOST}/index.html -f
  RewriteRule ^ {$cacheDir}/%{HTTP_HOST}/index.html [L]

  RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$
  RewriteCond %{QUERY_STRING} ^$
  RewriteCond %{REQUEST_URI} ^(/.*[^/])$
  RewriteCond %{DOCUMENT_ROOT}/{$cacheDir}/%{HTTP_HOST}%1/index.html -f
  RewriteRule ^ {$cacheDir}/%{HTTP_HOST}%1/index.html [L]

  # everything else: a file that exists, or the front controller
  RewriteCond %{REQUEST_FILENAME} !-f
  RewriteRule ^ index.php [L]
</IfModule>

<IfModule mod_headers.c>
{$safety}</IfModule>

<IfModule mod_deflate.c>
  AddOutputFilterByType DEFLATE text/html text/css text/plain text/xml application/xml application/javascript application/json image/svg+xml
</IfModule>

<FilesMatch "\\.(css|js|webp|avif|png|jpe?g|svg|woff2)$">
  <IfModule mod_headers.c>
    Header set Cache-Control "public, max-age=31536000, immutable"
  </IfModule>
</FilesMatch>

<FilesMatch "\\.html$">
  <IfModule mod_headers.c>
    Header set Cache-Control "public, max-age=0, must-revalidate"
  </IfModule>
</FilesMatch>

HT;
    }
}
