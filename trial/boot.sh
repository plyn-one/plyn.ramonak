# boot.sh <base> <php> <dsn> : an empty installation of the engine at commit C
set -eu; umask 077
C=${C:-72be79a9c3bd80241b76965c84971339690b992d}; B=$1; P=$2; DSN=$3; N=$(printf %s "$C" | cut -c1-12)
test ! -e "$B"; mkdir -p "$B/releases/$N" "$B/shared" "$B/var" "$B/sites" "$B/public"; chmod 755 "$B/public"
curl -sfL "https://codeload.github.com/plyn-one/plyn.ramonak/tar.gz/$C" | tar xz --strip-components=1 -C "$B/releases/$N"
rm -rf "$B/releases/$N/tests"; echo "$C" > "$B/releases/$N/RELEASE"
"$P" "$(command -v composer)" install --no-dev --no-interaction --no-progress --quiet -d "$B/releases/$N"
ln -s "releases/$N" "$B/current"
cat > "$B/shared/config.php" <<CFG
<?php
\$b = '$B';
\$my = @parse_ini_file(getenv('HOME') . '/.my.cnf', true, INI_SCANNER_RAW)['client'] ?? [];
return ['database' => ['dsn' => '$DSN'] + (str_starts_with('$DSN', 'mysql:') ? ['user' => trim(\$my['user'] ?? '', '"\\''), 'password' => trim(\$my['password'] ?? '', '"\\'')] : []),
  'var_dir' => \$b . '/var', 'sites_dir' => \$b . '/sites', 'cache_dir' => \$b . '/public/_cache', 'media_dir' => \$b . '/public/media', 'public_dir' => \$b . '/public',
  'experimental' => getenv('TRIAL_OPEN') !== '1', 'forms_salt' => 'made-up-salt-of-the-trial', 'releases_keep' => 3];
CFG
printf '<?php\nputenv("RAMONAK_CONFIG=%s/shared/config.php");\nrequire "%s/current/public/index.php";\n' "$B" "$B" > "$B/public/index.php"
"$P" "$B/current/bin/ramonak" migrate | tail -2
"$P" "$B/current/bin/ramonak" htaccess > /dev/null; cp "$B/current/public/.htaccess" "$B/public/.htaccess"
chmod 755 "$B/public"; chmod 644 "$B/public/.htaccess" "$B/public/index.php"; echo installed
