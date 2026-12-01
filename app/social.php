<?php
declare(strict_types=1);

/* ================= Tombol share (tanpa script pihak ketiga, tidak memperlambat halaman) ================= */

const SHARE_NETWORKS = [
    'whatsapp' => ['WhatsApp', 'https://wa.me/?text={text}%20{url}'],
    'telegram' => ['Telegram', 'https://t.me/share/url?url={url}&text={text}'],
    'facebook' => ['Facebook', 'https://www.facebook.com/sharer/sharer.php?u={url}'],
    'x' => ['X', 'https://x.com/intent/post?url={url}&text={text}'],
    'pinterest' => ['Pinterest', 'https://pinterest.com/pin/create/button/?url={url}&media={image}&description={text}'],
    'reddit' => ['Reddit', 'https://www.reddit.com/submit?url={url}&title={text}'],
    'linkedin' => ['LinkedIn', 'https://www.linkedin.com/sharing/share-offsite/?url={url}'],
    'line' => ['LINE', 'https://social-plugins.line.me/lineit/share?url={url}'],
    'vk' => ['VK', 'https://vk.com/share.php?url={url}&title={text}'],
    'email' => ['Email', 'mailto:?subject={text}&body={url}'],
];

function share_buttons(string $pageUrl, string $title, string $image = ''): string
{
    if (!cfg('share.enabled', true)) {
        return '';
    }
    $rep = ['{url}' => rawurlencode($pageUrl), '{text}' => rawurlencode($title), '{image}' => rawurlencode($image)];
    $out = '<div class="share" aria-label="' . e(t('share')) . '"><span class="share-label">' . e(t('share')) . ':</span>';
    $out .= '<button type="button" class="share-btn" data-native-share data-url="' . e($pageUrl) . '" data-title="' . e($title) . '">↗ ' . e(t('share')) . '</button>';
    foreach ((array)cfg('share.networks', []) as $n) {
        if (!isset(SHARE_NETWORKS[$n]) || ($n === 'pinterest' && $image === '')) {
            continue;
        }
        [$label, $tpl] = SHARE_NETWORKS[$n];
        $out .= '<a class="share-btn share-' . e($n) . '" href="' . e(strtr($tpl, $rep)) . '" target="_blank" rel="noopener nofollow">' . e($label) . '</a>';
    }
    $out .= '<button type="button" class="share-btn" data-copy="' . e($pageUrl) . '" data-done="' . e(t('link_copied')) . '">' . e(t('copy_link')) . '</button>';
    return $out . '</div>';
}

/* ================= Auto-post Telegram ================= */

function telegram_api(string $method, array $params): array
{
    $token = trim((string)cfg('social.telegram_token', ''));
    if (!preg_match('/^\d+:[\w-]{20,}$/', $token)) {
        throw new RuntimeException('Token bot Telegram tidak valid');
    }
    $ch = curl_init('https://api.telegram.org/bot' . $token . '/' . $method);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_POSTFIELDS => http_build_query($params),
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        throw new RuntimeException('cURL: ' . $err);
    }
    $res = json_decode((string)$raw, true);
    if (!is_array($res) || empty($res['ok'])) {
        throw new RuntimeException('Telegram: ' . ($res['description'] ?? substr((string)$raw, 0, 200)));
    }
    return $res;
}

/** Kirim video & artikel baru ke channel Telegram (hanya yang muncul setelah fitur diaktifkan). */
function social_autopost(): void
{
    if (!cfg('social.telegram_enabled') || trim((string)cfg('social.telegram_chat', '')) === '') {
        return;
    }
    $since = meta_get('tg_since');
    if ($since === null) {
        meta_set('tg_since', now());
        return;
    }
    $limit = max(1, min(30, (int)cfg('social.telegram_per_run', 5)));
    $chat = trim((string)cfg('social.telegram_chat'));
    $sent = 0;
    try {
        $arts = q("SELECT id, slug, title, excerpt, cover FROM articles WHERE status = 'published' AND posted_at IS NULL
                   AND published_at >= ? AND published_at <= ? ORDER BY published_at ASC LIMIT ?", [$since, now(), $limit])->fetchAll();
        foreach ($arts as $a) {
            $link = url('article/' . $a['slug']);
            telegram_api('sendMessage', ['chat_id' => $chat, 'parse_mode' => 'HTML',
                'text' => '<b>' . e($a['title']) . "</b>\n\n" . e(excerpt((string)$a['excerpt'], 300)) . "\n\n" . $link]);
            q('UPDATE articles SET posted_at = ? WHERE id = ?', [now(), $a['id']]);
            $sent++;
        }
        $vids = q('SELECT ' . VIDEO_COLS . " FROM videos v WHERE v.is_active = 1 AND v.posted_at IS NULL AND v.created_at >= ?
                   ORDER BY v.published_at ASC LIMIT ?", [$since, max(0, $limit - $sent)])->fetchAll();
        foreach ($vids as $v) {
            $link = url('video/' . $v['slug']);
            $caption = '<b>' . e($v['title']) . '</b>' . "\n" . e((string)$v['channel_title']) . "\n\n" . $link;
            $thumb = video_thumb($v, 'hqdefault');
            if ($thumb !== '') {
                telegram_api('sendPhoto', ['chat_id' => $chat, 'photo' => $thumb, 'caption' => $caption, 'parse_mode' => 'HTML']);
            } else {
                telegram_api('sendMessage', ['chat_id' => $chat, 'text' => $caption, 'parse_mode' => 'HTML']);
            }
            q('UPDATE videos SET posted_at = ? WHERE id = ?', [now(), $v['id']]);
            $sent++;
        }
    } catch (Throwable $e) {
        logmsg('Telegram gagal: ' . $e->getMessage());
    }
    if ($sent) {
        logmsg("Telegram: $sent posting terkirim");
    }
}

/* ================= Auto-post Bluesky & Mastodon ================= */

const FED_NETWORKS = ['bsky' => 'Bluesky', 'masto' => 'Mastodon'];

function fed_enabled(string $net): bool
{
    return $net === 'bsky'
        ? cfg('social.bsky_enabled') && trim((string)cfg('social.bsky_handle', '')) !== '' && trim((string)cfg('social.bsky_password', '')) !== ''
        : cfg('social.masto_enabled') && fed_masto_base() !== '' && trim((string)cfg('social.masto_token', '')) !== '';
}

/** Permintaan HTTP JSON sederhana. Return [kode HTTP, array JSON]. */
function fed_http(string $method, string $url, array $headers = [], string|array|null $body = null, string $contentType = 'application/json'): array
{
    if (function_exists('fed_http_hook')) {
        return fed_http_hook($method, $url, $headers, $body);   // pengujian
    }
    $ch = curl_init($url);
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers];
    if ($body !== null) {
        $opt[CURLOPT_POSTFIELDS] = is_array($body) ? json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $body;
        $opt[CURLOPT_HTTPHEADER][] = 'Content-Type: ' . $contentType;
    }
    curl_setopt_array($ch, $opt);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        throw new RuntimeException('cURL: ' . $err);
    }
    return [$code, json_decode((string)$raw, true) ?: ['raw' => substr((string)$raw, 0, 200)]];
}

function fed_hashtags(): array
{
    preg_match_all('/#?([\p{L}\p{N}_]{2,40})/u', (string)cfg('social.fed_hashtags', ''), $m);
    return array_slice(array_values(array_unique($m[1])), 0, 5);
}

/** Konten baru yang belum dikirim ke jaringan ini. $backfill: abaikan batas waktu (untuk tombol "kirim artikel terbaru"). */
function fed_pending(string $net, int $limit, bool $backfill = false): array
{
    $since = $backfill ? '0000' : (string)meta_get($net . '_since', now());
    $items = [];
    $arts = q("SELECT a.id, a.slug, a.title, a.excerpt, a.cover, a.keyword FROM articles a
               WHERE a.status = 'published' AND a.published_at >= ? AND a.published_at <= ?
               AND NOT EXISTS (SELECT 1 FROM social_posts p WHERE p.network = ? AND p.kind = 'article' AND p.ref_id = a.id)
               ORDER BY a.published_at " . ($backfill ? 'DESC' : 'ASC') . ' LIMIT ?', [$since, now(), $net, $limit])->fetchAll();
    foreach ($arts as $a) {
        $img = article_source_image($a);
        $items[] = ['kind' => 'article', 'id' => (int)$a['id'], 'title' => (string)$a['title'], 'url' => url('article/' . $a['slug']),
            'desc' => excerpt((string)$a['excerpt'], 200), 'img' => $img];
    }
    if (!$backfill && cfg('social.fed_videos') && count($items) < $limit) {
        $vids = q('SELECT ' . VIDEO_COLS . ', v.ai_summary FROM videos v WHERE v.is_active = 1 AND v.created_at >= ? AND ' . video_index_sql('v') . "
                   AND NOT EXISTS (SELECT 1 FROM social_posts p WHERE p.network = ? AND p.kind = 'video' AND p.ref_id = v.id)
                   ORDER BY v.created_at ASC LIMIT ?", [$since, $net, $limit - count($items)])->fetchAll();
        foreach ($vids as $v) {
            $items[] = ['kind' => 'video', 'id' => (int)$v['id'], 'title' => (string)$v['title'], 'url' => url('video/' . $v['slug']),
                'desc' => excerpt((string)($v['ai_summary'] ?? ''), 200), 'img' => video_thumb($v, 'hqdefault')];
        }
    }
    return $items;
}

function fed_mark(string $net, array $it): void
{
    q('INSERT OR IGNORE INTO social_posts (network, kind, ref_id, posted_at) VALUES (?, ?, ?, ?)', [$net, $it['kind'], $it['id'], now()]);
}

/* ---------- Bluesky ---------- */

function fed_bsky_base(): string
{
    $pds = rtrim(trim((string)cfg('social.bsky_pds', '')), '/');
    return preg_match('~^https://[\w.-]+(:\d+)?$~', $pds) ? $pds : 'https://bsky.social';
}

/** Login dengan App Password. Return [accessJwt, did, handle]. */
function fed_bsky_login(): array
{
    $handle = ltrim(trim((string)cfg('social.bsky_handle', '')), '@');
    [$code, $res] = fed_http('POST', fed_bsky_base() . '/xrpc/com.atproto.server.createSession', [],
        ['identifier' => $handle, 'password' => trim((string)cfg('social.bsky_password', ''))]);
    if ($code !== 200 || empty($res['accessJwt'])) {
        throw new RuntimeException('Bluesky login gagal (' . $code . '): ' . ($res['message'] ?? $res['error'] ?? 'periksa handle & App Password'));
    }
    return [(string)$res['accessJwt'], (string)$res['did'], (string)($res['handle'] ?? $handle)];
}

/** Teks + facets (link & hashtag yang bisa diklik). Bluesky menghitung posisi dalam byte UTF-8. */
function fed_bsky_record(array $it): array
{
    $tags = fed_hashtags();
    $tagText = $tags ? ' ' . implode(' ', array_map(fn($t) => '#' . $t, $tags)) : '';
    $title = $it['title'];
    $room = 290 - mb_strlen($it['url']) - mb_strlen($tagText) - 2;
    if (mb_strlen($title) > $room) {
        $title = rtrim(mb_substr($title, 0, max(20, $room - 1))) . '…';
    }
    $text = $title . "\n\n" . $it['url'] . $tagText;
    $facets = [];
    $start = strlen($title . "\n\n");
    $facets[] = ['index' => ['byteStart' => $start, 'byteEnd' => $start + strlen($it['url'])],
        'features' => [['$type' => 'app.bsky.richtext.facet#link', 'uri' => $it['url']]]];
    $pos = $start + strlen($it['url']);
    foreach ($tags as $t) {
        $b = strpos($text, '#' . $t, $pos);
        if ($b === false) {
            continue;
        }
        $facets[] = ['index' => ['byteStart' => $b, 'byteEnd' => $b + strlen('#' . $t)],
            'features' => [['$type' => 'app.bsky.richtext.facet#tag', 'tag' => $t]]];
        $pos = $b + strlen('#' . $t);
    }
    $lang = site_lang();
    return ['$type' => 'app.bsky.feed.post', 'text' => $text, 'facets' => $facets, 'langs' => [$lang],
        'createdAt' => gmdate('Y-m-d\TH:i:s.000\Z')];
}

/** Gambar kartu link (maks. ±1 MB). Gagal → kartu tanpa gambar. */
function fed_bsky_thumb(string $jwt, string $img): ?array
{
    if (!preg_match('~^https?://~i', $img)) {
        return null;
    }
    $ch = curl_init($img);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3]);
    $bytes = function_exists('fed_http_hook') ? 'IMG' : curl_exec($ch);
    $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: 'image/jpeg';
    curl_close($ch);
    if (!is_string($bytes) || $bytes === '' || strlen($bytes) > 950000 || (!function_exists('fed_http_hook') && !str_starts_with($type, 'image/'))) {
        return null;
    }
    [$code, $res] = fed_http('POST', fed_bsky_base() . '/xrpc/com.atproto.repo.uploadBlob', ['Authorization: Bearer ' . $jwt], $bytes, explode(';', $type)[0]);
    return $code === 200 && isset($res['blob']) ? $res['blob'] : null;
}

function fed_bsky_post(array $session, array $it): void
{
    [$jwt, $did] = $session;
    $rec = fed_bsky_record($it);
    $ext = ['uri' => $it['url'], 'title' => mb_substr($it['title'], 0, 300), 'description' => mb_substr($it['desc'], 0, 300)];
    if ($blob = fed_bsky_thumb($jwt, (string)$it['img'])) {
        $ext['thumb'] = $blob;
    }
    $rec['embed'] = ['$type' => 'app.bsky.embed.external', 'external' => $ext];
    [$code, $res] = fed_http('POST', fed_bsky_base() . '/xrpc/com.atproto.repo.createRecord', ['Authorization: Bearer ' . $jwt],
        ['repo' => $did, 'collection' => 'app.bsky.feed.post', 'record' => $rec]);
    if ($code !== 200) {
        throw new RuntimeException('Bluesky (' . $code . '): ' . ($res['message'] ?? $res['error'] ?? 'gagal'));
    }
}

/* ---------- Mastodon ---------- */

function fed_masto_base(): string
{
    $u = trim((string)cfg('social.masto_instance', ''));
    if ($u !== '' && !str_contains($u, '://')) {
        $u = 'https://' . $u;
    }
    $u = rtrim($u, '/');
    return preg_match('~^https://[\w.-]+(:\d+)?$~', $u) ? $u : '';
}

function fed_masto_auth(): array
{
    return ['Authorization: Bearer ' . trim((string)cfg('social.masto_token', ''))];
}

function fed_masto_verify(): string
{
    [$code, $res] = fed_http('GET', fed_masto_base() . '/api/v1/accounts/verify_credentials', fed_masto_auth());
    if ($code === 403) {
        return '(token valid; centang juga izin "profile" agar nama akun tampil di sini)';   // token hanya punya write:statuses
    }
    if ($code !== 200 || empty($res['acct'])) {
        throw new RuntimeException('Mastodon login gagal (' . $code . '): ' . ($res['error'] ?? 'periksa alamat server & access token'));
    }
    return '@' . $res['acct'];
}

function fed_masto_post(array $it): void
{
    $tags = fed_hashtags();
    $text = $it['title'] . ($it['desc'] !== '' ? "\n\n" . $it['desc'] : '') . "\n\n" . $it['url']
        . ($tags ? "\n\n" . implode(' ', array_map(fn($t) => '#' . $t, $tags)) : '');
    if (mb_strlen($text) > 490) {
        $text = $it['title'] . "\n\n" . $it['url'] . ($tags ? "\n\n" . implode(' ', array_map(fn($t) => '#' . $t, $tags)) : '');
    }
    [$code, $res] = fed_http('POST', fed_masto_base() . '/api/v1/statuses',
        [...fed_masto_auth(), 'Idempotency-Key: ' . md5(cfg('site.url') . $it['kind'] . $it['id'])],
        ['status' => $text, 'visibility' => 'public', 'language' => site_lang()]);
    if ($code !== 200) {
        throw new RuntimeException('Mastodon (' . $code . '): ' . ($res['error'] ?? 'gagal'));
    }
}

/* ---------- Jalankan ---------- */

/** Kirim ke satu jaringan. Return jumlah posting terkirim. */
function fed_run(string $net, bool $backfill = false, int $limit = 0): int
{
    if (!fed_enabled($net)) {
        return 0;
    }
    if (!$backfill && meta_get($net . '_since') === null) {
        meta_set($net . '_since', now());   // jalan pertama: mulai mencatat, tidak membanjiri
        return 0;
    }
    $limit = $limit ?: max(1, min(10, (int)cfg('social.fed_per_run', 3)));
    $items = fed_pending($net, $limit, $backfill);
    if (!$items) {
        return 0;
    }
    $sent = 0;
    try {
        $session = $net === 'bsky' ? fed_bsky_login() : [];
        foreach ($items as $it) {
            $net === 'bsky' ? fed_bsky_post($session, $it) : fed_masto_post($it);
            fed_mark($net, $it);
            $sent++;
        }
    } catch (Throwable $e) {
        logmsg(FED_NETWORKS[$net] . ' gagal: ' . $e->getMessage());
        if ($backfill) {
            throw $e;
        }
    }
    if ($sent) {
        logmsg(FED_NETWORKS[$net] . ": $sent posting terkirim");
    }
    return $sent;
}

/**
 * Auto-post tanpa menunggu cron fetch: dicek paling sering tiap 10 menit, dijalankan SETELAH halaman terkirim ke pengunjung
 * (pengunjung tidak menunggu). Artikel terjadwal jadi langsung terkirim ke Telegram/Bluesky/Mastodon & IndexNow saat jam terbitnya.
 */
function social_tick(bool $force = false): void
{
    $last = (string)meta_get('social_tick', '');
    if (!$force && $last !== '' && strtotime($last . ' UTC') > time() - 600) {
        return;
    }
    meta_set('social_tick', now());
    $lock = @fopen(current_site()->dir() . '/social.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return;
    }
    try {
        social_autopost();
        fed_autopost();
        indexnow_ping_new();
    } catch (Throwable $e) {
        logmsg('Auto-post: ' . $e->getMessage());
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Selesaikan respons ke pengunjung dulu, lalu jalankan social_tick(). Tanpa dukungan server → dilewati (cron yang menangani). */
function social_tick_after_response(): void
{
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    } else {
        return;
    }
    ignore_user_abort(true);
    @set_time_limit(90);
    try {
        social_tick();
    } catch (Throwable $e) {
        error_log('[agc] social_tick: ' . $e->getMessage());
    }
}

function fed_autopost(): void
{
    foreach (array_keys(FED_NETWORKS) as $net) {
        fed_run($net);
    }
}

/* ================= Push notification (service worker) ================= */

/** Nama file service worker yang diizinkan, mis. sw.js atau OneSignalSDKWorker.js */
function push_sw_name(): string
{
    $n = trim((string)cfg('push.sw_name', ''));
    return preg_match('/^[A-Za-z0-9_.-]{1,60}\.js$/', $n) ? $n : '';
}
