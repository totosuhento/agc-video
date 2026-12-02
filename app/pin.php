<?php
declare(strict_types=1);

/* ================= Gambar pin vertikal 1000×1500 (Pinterest) =================
 * Dibuat sekali per artikel/video saat pertama diminta, lalu disimpan di storage/sites/<host>/pins/.
 * Isi: latar blur dari gambar, gambar utama, judul besar, tombol ajakan + nama domain.
 * Butuh ekstensi GD dengan FreeType (ada di hampir semua hosting). Bila tidak ada → feed memakai thumbnail biasa.
 */

const PIN_W = 1000;
const PIN_H = 1500;

function pin_font(): string
{
    return ROOT . '/app/fonts/Anton-Regular.ttf';
}

function pin_supported(): bool
{
    static $ok = null;
    return $ok ??= function_exists('imagettftext') && function_exists('imagecreatefromstring') && function_exists('imagejpeg') && is_file(pin_font());
}

function pin_enabled(): bool
{
    return (bool)cfg('social.pin_images', true) && pin_supported();
}

/** Judul tanpa emoji/hashtag/【】, dan hanya bila hurufnya bisa ditulis font Latin. Kosong → tidak dibuat. */
function pin_title(string $title): string
{
    $t = (string)preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}\x{200D}\x{2B00}-\x{2BFF}]/u', '', $title);
    $t = (string)preg_replace('/[【\[][^】\]]{0,30}[】\]]|#[\p{L}\p{N}_]+/u', '', $t);
    $t = trim((string)preg_replace('/\s+/u', ' ', $t), " \t-–—|:·");
    if ($t === '' || preg_match('/[^\p{Latin}\p{Common}\p{Inherited}]/u', $t)) {
        return '';
    }
    return $t;
}

/** Kata penting (≥3 huruf, bukan kata umum) untuk mencocokkan judul. */
function title_words(string $text): array
{
    static $stop = ['the', 'and', 'for', 'with', 'who', 'that', 'this', 'from', 'after', 'about', 'what', 'watch', 'short', 'drama', 'dramas',
        'full', 'movie', 'episode', 'episodes', 'guide', 'best', 'free', 'online', 'story', 'how', 'why', 'der', 'die', 'das', 'und', 'mit',
        'für', 'von', 'wie', 'ein', 'eine', 'yang', 'dan', 'untuk', 'dengan', 'los', 'las', 'una', 'des', 'les', 'pour', 'een', 'het', 'van'];
    preg_match_all('/[\p{L}\p{N}]{3,}/u', mb_strtolower($text), $m);
    return array_values(array_diff(array_unique($m[0]), $stop));
}

/**
 * Video yang paling cocok dengan artikel: kandidat dari kata kunci + judul, diberi skor kecocokan kata dengan judul artikel.
 * (Pencarian biasa diurutkan menurut views sehingga bisa memilih drama lain yang kebetulan memuat kata yang sama.)
 */
function article_videos(array $a, int $limit = 8): array
{
    $kw = trim((string)($a['keyword'] ?? ''));
    $words = title_words((string)$a['title'] . ' ' . $kw);
    $cands = [];
    foreach (array_filter([$kw, implode(' ', array_slice(title_words((string)$a['title']), 0, 3)), implode(' ', array_slice(title_words($kw), 0, 3))]) as $term) {
        foreach (videos_search($term, 1, 30)[0] as $v) {
            $cands[$v['id']] = $v;
        }
    }
    if (!$cands || !$words) {
        return array_slice(array_values($cands), 0, $limit);
    }
    $score = [];
    foreach ($cands as $id => $v) {
        $vw = title_words((string)$v['title']);
        $score[$id] = count(array_intersect($words, $vw)) * 1000000 + min(999999, (int)($v['views'] / 1000));
    }
    arsort($score);
    return array_slice(array_map(fn($id) => $cands[$id], array_keys($score)), 0, $limit);
}

/**
 * Video utama artikel: video terkait yang judulnya benar-benar cocok (≥2 kata penting sama, atau 1 bila judul artikel pendek).
 * Ditampilkan besar di atas artikel agar pengunjung dari Pinterest/sosial langsung bisa menonton.
 */
function article_featured_video(array $a, array $related): ?array
{
    $words = title_words((string)$a['title'] . ' ' . (string)($a['keyword'] ?? ''));
    $need = count($words) <= 3 ? 1 : 2;
    foreach (array_slice($related, 0, 3) as $v) {
        if (count(array_intersect($words, title_words((string)$v['title']))) >= $need) {
            return $v;
        }
    }
    return null;
}

/** Gambar sumber artikel: sampul, atau thumbnail video yang paling cocok. */
function article_source_image(array $a): string
{
    $img = (string)($a['cover'] ?? '');
    if ($img === '' && ($rv = article_videos($a, 1))) {
        $img = (string)($rv[0]['thumb'] ?: video_thumb($rv[0], 'hqdefault'));
    }
    return $img;
}

/** Teks tombol di gambar pin: isian admin, atau otomatis sesuai niche (preset) situs. */
function pin_cta_text(): string
{
    $custom = trim((string)cfg('social.pin_cta', ''));
    return $custom !== '' ? $custom : pin_cta_text_auto();
}

function pin_cta_text_auto(): string
{
    return t(match ((string)cfg('site.preset', '')) {
        'short_drama', 'kdrama', 'anime', 'horror' => 'pin_cta',
        'software_tutorial' => 'pin_cta_tutorial',
        'cooking' => 'pin_cta_recipe',
        default => 'pin_cta_doc',
    });
}

/** URL gambar pin untuk feed / tombol share. Kosong bila fitur mati atau judul tidak bisa ditulis. */
function pin_url(string $kind, string $slug, string $title): string
{
    if (!pin_enabled() || pin_title($title) === '') {
        return '';
    }
    $k = $kind === 'video' ? 'v' : 'a';
    $src = pin_source($k, $slug);
    // Versi di nama file: bila judul/gambar/warna berubah, URL ikut berubah → CDN hosting & Pinterest tidak memakai gambar lama.
    return $src ? url('pin/' . $k . '/' . $slug . '.' . substr(pin_hash(...$src), 0, 8) . '.jpg') : '';
}

/** [baris data, URL gambar sumber] untuk artikel/video yang sudah terbit. */
function pin_source(string $k, string $slug): ?array
{
    static $memo = [];
    if (array_key_exists($k . $slug, $memo)) {
        return $memo[$k . $slug];
    }
    if ($k === 'a') {
        $row = q("SELECT id, slug, title, cover, keyword FROM articles WHERE slug = ? AND status = 'published' AND published_at <= ?", [$slug, now()])->fetch();
        $img = $row ? article_source_image($row) : '';
    } else {
        $row = q('SELECT ' . VIDEO_COLS . ' FROM videos v WHERE v.slug = ? AND v.is_active = 1', [$slug])->fetch();
        $img = $row ? (video_source($row) === 'youtube' ? yt_thumb((string)$row['id'], 'maxresdefault') : (string)$row['thumb']) : '';
    }
    return $memo[$k . $slug] = $row ? [$row, $img] : null;
}

function pin_hash(array $row, string $img): string
{
    return md5($row['title'] . '|' . $img . '|' . cfg('site.accent') . '|' . cfg('site.url') . '|' . pin_cta_text() . '|' . cfg('social.pin_kicker', '') . '|4');
}

/** Route /pin/(a|v)/<slug>[.<versi>].jpg — selalu menyajikan gambar terbaru. */
function pin_image(string $k, string $slug): array
{
    if (!pin_enabled()) {
        return not_found();
    }
    [$row, $img] = pin_source($k, $slug) ?? [null, ''];
    if (!$row || pin_title((string)$row['title']) === '') {
        return not_found();
    }
    $id = (string)$row['id'];
    $dir = current_site()->dir('pins');
    $hash = substr(pin_hash($row, $img), 0, 10);
    $file = $dir . '/' . $k . '-' . preg_replace('/[^\w-]/', '', $id) . '-' . $hash . '.jpg';
    if (!is_file($file)) {
        $jpg = pin_render(pin_title((string)$row['title']), pin_fetch_image($img));
        foreach (glob($dir . '/' . $k . '-' . preg_replace('/[^\w-]/', '', $id) . '-*.jpg') ?: [] as $old) {
            @unlink($old);
        }
        @file_put_contents($file . '.tmp', $jpg);
        @rename($file . '.tmp', $file);
    }
    header('Content-Type: image/jpeg');
    header('Cache-Control: public, max-age=604800');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}

/** Unduh gambar sumber. Thumbnail YouTube maxres yang tidak ada → coba hqdefault. Return GdImage|null. */
function pin_fetch_image(string $url): ?GdImage
{
    $tries = [$url];
    if (str_contains($url, 'i.ytimg.com') && str_contains($url, 'maxresdefault')) {
        $tries[] = str_replace('maxresdefault', 'hqdefault', $url);
    } elseif (str_contains($url, 'i.ytimg.com') && !str_contains($url, 'maxresdefault')) {
        array_unshift($tries, (string)preg_replace('#/[a-z]+default\.jpg#', '/maxresdefault.jpg', $url));
    }
    foreach (array_unique($tries) as $u) {
        if (!preg_match('~^https?://~i', $u)) {
            continue;
        }
        if (function_exists('pin_http_hook')) {
            $bytes = pin_http_hook($u);   // pengujian
        } else {
            $ch = curl_init($u);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3]);
            $bytes = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code !== 200) {
                continue;
            }
        }
        if (!is_string($bytes) || $bytes === '' || strlen($bytes) > 8000000) {
            continue;
        }
        $im = @imagecreatefromstring($bytes);
        if ($im instanceof GdImage && imagesx($im) >= 200) {
            return pin_trim_bars($im);
        }
    }
    return null;
}

/** hqdefault YouTube berbentuk 4:3 dengan pita hitam atas-bawah → ambil bagian 16:9 di tengah. */
function pin_trim_bars(GdImage $im): GdImage
{
    $w = imagesx($im);
    $h = imagesy($im);
    if (abs($w / $h - 4 / 3) > 0.02) {
        return $im;
    }
    $top = imagecolorat($im, (int)($w / 2), 4);
    $dark = (($top >> 16) & 255) + (($top >> 8) & 255) + ($top & 255) < 40;
    if (!$dark) {
        return $im;
    }
    $nh = (int)round($w * 9 / 16);
    return imagecrop($im, ['x' => 0, 'y' => (int)(($h - $nh) / 2), 'width' => $w, 'height' => $nh]) ?: $im;
}

function pin_rgb(string $hex): array
{
    $hex = preg_match('/^#[0-9a-f]{6}$/i', $hex) ? $hex : '#ff4d6d';
    return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
}

/** Gambar "cover": isi kotak w×h penuh, potong bagian yang berlebih. */
function pin_cover(GdImage $dst, GdImage $src, int $x, int $y, int $w, int $h): void
{
    $sw = imagesx($src);
    $sh = imagesy($src);
    $scale = max($w / $sw, $h / $sh);
    $cw = (int)round($w / $scale);
    $ch = (int)round($h / $scale);
    imagecopyresampled($dst, $src, $x, $y, (int)(($sw - $cw) / 2), (int)(($sh - $ch) / 2), $w, $h, $cw, $ch);
}

function pin_round_rect(GdImage $im, int $x1, int $y1, int $x2, int $y2, int $r, int $color): void
{
    imagefilledrectangle($im, $x1 + $r, $y1, $x2 - $r, $y2, $color);
    imagefilledrectangle($im, $x1, $y1 + $r, $x2, $y2 - $r, $color);
    foreach ([[$x1 + $r, $y1 + $r], [$x2 - $r, $y1 + $r], [$x1 + $r, $y2 - $r], [$x2 - $r, $y2 - $r]] as [$cx, $cy]) {
        imagefilledellipse($im, $cx, $cy, $r * 2, $r * 2, $color);
    }
}

/** Pecah teks jadi baris yang muat di lebar $max. */
function pin_wrap(string $text, float $size, int $max): array
{
    $lines = [];
    $cur = '';
    foreach (explode(' ', $text) as $word) {
        $try = $cur === '' ? $word : $cur . ' ' . $word;
        $b = imagettfbbox($size, 0, pin_font(), $try);
        if ($cur !== '' && $b[2] - $b[0] > $max) {
            $lines[] = $cur;
            $cur = $word;
        } else {
            $cur = $try;
        }
    }
    if ($cur !== '') {
        $lines[] = $cur;
    }
    return $lines;
}

function pin_text_w(string $text, float $size): int
{
    $b = imagettfbbox($size, 0, pin_font(), $text);
    return $b[2] - $b[0];
}

/** Gambar pin → isi file JPEG. */
function pin_render(string $title, ?GdImage $src): string
{
    $W = PIN_W;
    $H = PIN_H;
    $im = imagecreatetruecolor($W, $H);
    [$ar, $ag, $ab] = pin_rgb((string)cfg('site.accent', '#ff4d6d'));
    $accent = imagecolorallocate($im, $ar, $ag, $ab);
    $onAccent = (0.299 * $ar + 0.587 * $ag + 0.114 * $ab) > 160 ? imagecolorallocate($im, 17, 17, 17) : imagecolorallocate($im, 255, 255, 255);
    $white = imagecolorallocate($im, 255, 255, 255);
    $muted = imagecolorallocate($im, 225, 225, 230);

    // Latar: gambar diperbesar & diblur, lalu digelapkan. Tanpa gambar → gradasi gelap dengan sentuhan warna aksen.
    if ($src) {
        // blur bertahap (kecil → sedang → penuh) agar halus tanpa kotak-kotak dan tetap ringan untuk shared hosting
        $small = imagecreatetruecolor(60, 90);
        pin_cover($small, $src, 0, 0, 60, 90);
        for ($i = 0; $i < 8; $i++) {
            imagefilter($small, IMG_FILTER_GAUSSIAN_BLUR);
        }
        $mid = imagecreatetruecolor(250, 375);
        imagecopyresampled($mid, $small, 0, 0, 0, 0, 250, 375, 60, 90);
        for ($i = 0; $i < 6; $i++) {
            imagefilter($mid, IMG_FILTER_GAUSSIAN_BLUR);
        }
        imagecopyresampled($im, $mid, 0, 0, 0, 0, $W, $H, 250, 375);
        imagefilledrectangle($im, 0, 0, $W, $H, imagecolorallocatealpha($im, 8, 8, 14, 38));
    } else {
        for ($y = 0; $y < $H; $y++) {
            $f = $y / $H;
            $c = imagecolorallocate($im, (int)(14 + $ar * 0.18 * (1 - $f)), (int)(14 + $ag * 0.18 * (1 - $f)), (int)(22 + $ab * 0.18 * (1 - $f)));
            imageline($im, 0, $y, $W, $y, $c);
        }
    }

    // Nama situs di atas
    $site = mb_strtoupper(pin_title((string)cfg('site.name', '')) ?: (string)parse_url((string)cfg('site.url'), PHP_URL_HOST));
    $y = 70;
    if ($site !== '') {
        $tw = pin_text_w($site, 30);
        pin_round_rect($im, (int)(($W - $tw) / 2) - 26, $y, (int)(($W + $tw) / 2) + 26, $y + 64, 32, $accent);
        imagettftext($im, 30, 0, (int)(($W - $tw) / 2), $y + 48, $onAccent, pin_font(), $site);
    }

    // Gambar utama
    $y = 170;
    if ($src) {
        $sw = imagesx($src);
        $sh = imagesy($src);
        if ($sw / $sh >= 1.1) {          // mendatar → 16:9 selebar kartu
            $bw = 920;
            $bh = 518;
        } else {                         // poster tegak/persegi
            $bh = 640;
            $bw = (int)min(920, round($bh * $sw / $sh));
        }
        $bx = (int)(($W - $bw) / 2);
        pin_round_rect($im, $bx - 6, $y - 6, $bx + $bw + 6, $y + $bh + 6, 22, $white);
        pin_cover($im, $src, $bx, $y, $bw, $bh);
        // tombol play kecil di tengah gambar
        $cx = (int)($W / 2);
        $cy = $y + (int)($bh / 2);
        imagefilledellipse($im, $cx, $cy, 120, 120, imagecolorallocatealpha($im, 0, 0, 0, 50));
        imagefilledpolygon($im, [$cx - 18, $cy - 30, $cx - 18, $cy + 30, $cx + 32, $cy], $white);
        $y += $bh + 40;
    } else {
        $y += 120;
    }

    // Label kecil di atas judul (opsional), mis. "STEP-BY-STEP GUIDE" / "EASY RECIPE" — warna aksen yang dicerahkan agar terbaca
    $kicker = mb_strtoupper(rtrim(pin_title(trim((string)cfg('social.pin_kicker', ''))), '.!'));
    if ($kicker !== '') {
        $light = imagecolorallocate($im, (int)(($ar + 255 * 1.4) / 2.4), (int)(($ag + 255 * 1.4) / 2.4), (int)(($ab + 255 * 1.4) / 2.4));
        $kw = pin_text_w($kicker, 32);
        $kx = (int)(($W - $kw) / 2);
        imagefilledrectangle($im, $kx, $y + 52, $kx + $kw, $y + 57, $accent);
        imagettftext($im, 32, 0, $kx, $y + 40, $light, pin_font(), $kicker);
        $y += 80;
    }

    // Judul: ukuran huruf menyesuaikan agar muat (maks. 5 baris) di ruang yang tersisa
    $ctaTop = $H - 210;
    $room = $ctaTop - $y - 40;
    $size = 92;
    do {
        $lines = pin_wrap($title, $size, 900);
        $lh = (int)round($size * 1.5);   // ukuran GD dalam poin (×1,33 = piksel)
        $fits = count($lines) <= 5 && count($lines) * $lh <= $room;
        if (!$fits) {
            $size -= 4;
        }
    } while (!$fits && $size > 40);
    if (!$fits) {
        $lines = array_slice($lines, 0, 5);
        $lines[4] = rtrim(mb_substr($lines[4], 0, max(1, mb_strlen($lines[4]) - 2))) . '…';
    }
    $ty = $y + (int)(($room - count($lines) * $lh) / 2) + (int)round($size * 1.25);
    $barY = $ty - (int)round($size * 1.33) - 28;
    if ($kicker === '' && $barY >= $y + 4) {
        imagefilledrectangle($im, (int)($W / 2) - 50, $barY, (int)($W / 2) + 50, $barY + 8, $accent);
    }
    foreach ($lines as $line) {
        $lw = pin_text_w($line, $size);
        $lx = (int)(($W - $lw) / 2);
        imagettftext($im, $size, 0, $lx + 3, $ty + 4, imagecolorallocatealpha($im, 0, 0, 0, 60), pin_font(), $line);   // bayangan
        imagettftext($im, $size, 0, $lx, $ty, $white, pin_font(), $line);
        $ty += $lh;
    }

    // Tombol ajakan + domain
    $cta = mb_strtoupper(pin_title(pin_cta_text()) ?: 'Watch now');   // bahasa non-Latin → teks Inggris (font Latin)
    $cw = pin_text_w($cta, 40) + 120;
    $cx1 = (int)(($W - $cw) / 2);
    pin_round_rect($im, $cx1, $ctaTop, $cx1 + $cw, $ctaTop + 96, 48, $accent);
    imagefilledpolygon($im, [$cx1 + 44, $ctaTop + 30, $cx1 + 44, $ctaTop + 66, $cx1 + 74, $ctaTop + 48], $onAccent);
    imagettftext($im, 40, 0, $cx1 + 92, $ctaTop + 68, $onAccent, pin_font(), $cta);
    $host = (string)parse_url((string)cfg('site.url'), PHP_URL_HOST);
    if ($host !== '') {
        $hw = pin_text_w($host, 28);
        imagettftext($im, 28, 0, (int)(($W - $hw) / 2), $ctaTop + 156, $muted, pin_font(), $host);
    }

    ob_start();
    imageinterlace($im, true);
    imagejpeg($im, null, 86);
    return (string)ob_get_clean();
}
