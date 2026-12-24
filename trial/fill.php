<?php // fill.php <base>: made-up content, through the engine's own operations
$b = $argv[1]; require $b . '/current/vendor/autoload.php';
use Ramonak\{Config, Kernel}; use Ramonak\Operation\Actor; use Ramonak\Http\Request;
exec('cp -r ' . escapeshellarg($b . '/current/examples/sites/example') . ' ' . escapeshellarg($b . '/sites/example'));
@mkdir($b . '/public/assets', 0755); file_put_contents($b . '/public/assets/trial.css', "main{max-width:60rem;margin:auto}\n");
$k = new Kernel(Config::load($b . '/shared/config.php')); $s = $k->sites->sync('example'); mt_srand(7);
$op = fn ($n, $i) => $k->operations->run($s, new Actor('trial', 'administrator', 'claude'), $n, $i);
$w = ['ru' => explode(' ', 'река лодка причал утро ветер берег мост карта фонарь песок остров весло туман сад окно письмо дорога поле камень огонь'),
      'be' => explode(' ', 'рака лодка прычал раніца вецер бераг мост карта ліхтар пясок востраў вясло туман сад акно ліст дарога поле камень агонь'),
      'en' => explode(' ', 'river boat pier morning wind shore bridge map lantern sand island oar fog garden window letter road field stone fire')];
$text = function ($l, $n) use ($w) { $o = []; for ($i = 0; $i < $n; $i++) $o[] = $w[$l][mt_rand(0, 19)]; return ucfirst(implode(' ', $o)) . '.'; };
$body = fn ($l, $p) => implode("\n", array_map(fn () => '<p>' . $text($l, 60) . '</p>', range(1, $p)));
$media = [];
for ($i = 0; $i < 3; $i++) { $g = imagecreatetruecolor(1600, 1000); for ($y = 0; $y < 50; $y++) for ($x = 0; $x < 80; $x++) imagefilledellipse($g, $x * 20, $y * 20, 34, 34, imagecolorallocate($g, mt_rand(0, 255), mt_rand(60, 200), ($x * 3 + $i * 40) % 255));
  ob_start(); imagejpeg($g, null, 90); $media[] = $op('media.add', ['data_base64' => base64_encode(ob_get_clean()), 'alt' => ['ru' => 'Узор ' . $i, 'en' => 'Pattern ' . $i]])['path']; }
$form = '<form method="post" action="/_ramonak/form/contact"><input name="name"><input name="contact"><textarea name="message"></textarea><input type="text" name="website"><input type="checkbox" name="consent" value="1"><button>OK</button></form>';
$make = function ($key, $kind, $slug, $fields, $langs = ['ru', 'be', 'en']) use ($op, $s) { $op('content.create', ['item' => $key, 'kind' => $kind]); foreach ($langs as $l) { $p = $s->languages[$l]['prefix'];
  $op('content.save', ['item' => $key, 'lang' => $l, 'fields' => $fields($l), 'publish' => false]); $op('route.set', ['item' => $key, 'lang' => $l, 'path' => ($p ? "/$p" : '') . $slug ?: '/']); $op('publication.publish', ['item' => $key, 'lang' => $l]); } };
$make('home', 'home', '', fn ($l) => ['title' => $text($l, 3), 'description' => $text($l, 12), 'body' => $body($l, 3) . '<img src="' . $media[0] . '" alt="">']);
$make('about', 'page', '/about', fn ($l) => ['title' => $text($l, 3), 'description' => $text($l, 12), 'body' => $body($l, 12) . '<img src="' . $media[1] . '" alt="">']);
$make('contact', 'page', '/contact', fn ($l) => ['title' => $text($l, 2), 'description' => $text($l, 12), 'body' => $body($l, 1) . $form]);
for ($i = 1; $i <= 60; $i++) $make("n$i", 'news', "/news/n$i", fn ($l) => ['title' => $text($l, 5), 'description' => $text($l, 12), 'body' => $body($l, 6), 'date' => sprintf('2026-%02d-%02d', 1 + $i % 11, 1 + $i % 27)]);
foreach (range(1, 10) as $i) { $op('content.save', ['item' => "n$i", 'lang' => 'ru', 'fields' => ['title' => $text('ru', 5), 'body' => $body('ru', 7), 'date' => '2026-05-01'], 'publish' => true]); $op('route.set', ['item' => "n$i", 'lang' => 'ru', 'path' => "/news/moved-$i"]); }
$op('redirect.import', ['redirects' => array_map(fn ($i) => ['path' => "/old/$i", 'target' => "/news/n" . (20 + $i), 'status' => 301], range(1, 20))]);
$op('redirect.set', ['path' => '/gone', 'status' => 410]);
$op('publication.rollback', ['item' => 'n3', 'lang' => 'ru']); $op('review.add', ['item' => 'n4', 'lang' => 'ru', 'verdict' => 'ok_for_now', 'note' => 'made up']);
foreach ([1, 2] as $i) $k->handle(new Request('POST', $s->primaryDomain(), '/_ramonak/form/contact', '', ['content-type' => 'application/x-www-form-urlencoded', 'origin' => 'https://' . $s->primaryDomain()], http_build_query(['name' => "Made up $i", 'contact' => 'a@example.test', 'message' => "проба\n$i", 'consent' => '1'])));
$k->search->sync(1000);
foreach (['item', 'item_version', 'publication', 'route', 'media', 'form_entry', 'job', 'event', 'search_doc'] as $t) echo $t, ' ', $k->db->value("SELECT COUNT(*) FROM $t"), "\n";
