<?php
declare(strict_types=1);

/** Pembuat deskripsi unik (opsional). Mendukung Anthropic & semua API OpenAI-compatible. */
final class AI
{
    /** Untuk pengujian: fungsi pengganti panggilan API (prompt => teks). */
    public static ?Closure $fake = null;

    public static function describe(string $type, string $title, string $description, string $channel): string
    {
        $lang = [
            'id' => 'Indonesian', 'en' => 'English', 'de' => 'German (natural, fluent, informal "du")',
            'es' => 'Spanish', 'fr' => 'French', 'nl' => 'Dutch', 'zh' => 'Simplified Chinese',
            'ko' => 'Korean', 'ja' => 'Japanese', 'hi' => 'Hindi',
        ][site_lang()] ?? 'English';
        $country = strtoupper((string)cfg('site.country', ''));
        if (preg_match('/^[A-Z]{2}$/', $country)) {
            $lang .= " for readers in country code $country (use local spelling and conventions)";
        }
        $niche = trim((string)cfg('site.niche', '')) ?: t('_niche');
        $kind = $type === 'series' ? "a playlist of videos about $niche" : "a video about $niche";
        $desc = mb_substr(clean_description($description), 0, 2500);
        $focus = preg_match('/drama/i', $niche)
            ? 'Describe the premise, the mood and the kind of viewer who will enjoy it. No spoilers.'
            : 'Explain what the viewer will learn or see, the main steps or topics covered, and who it is useful for.';
        $prompt = <<<P
        Write an original page description in $lang for $kind on a website that embeds official YouTube videos.

        Title: $title
        Official channel: $channel
        Original description from the channel:
        """
        $desc
        """

        Rules:
        - 120 to 180 words, 2 short paragraphs, plain text only.
        - Use only facts implied by the title and description. Do not invent names, features, numbers or steps.
        - $focus
        - No hashtags, no links, no emojis, no "download the app" calls to action.
        - Output only the description.
        P;
        return trim(self::complete($prompt));
    }

    /** Draf artikel (Markdown) dalam bahasa situs. Wajib dibaca & disunting manusia sebelum terbit. */
    public static function article(string $title, string $keyword, array $videoTitles, string $notes): string
    {
        $lang = self::language();
        $niche = trim((string)cfg('site.niche', '')) ?: t('_niche');
        $list = implode("\n", array_map(fn($t) => '- ' . $t, array_slice($videoTitles, 0, 15)));
        $prompt = <<<P
        Write a helpful, original blog article in $lang for a website about $niche.

        Article title: $title
        Main keyword: $keyword
        Videos available on the site that you may refer to by their exact titles:
        $list

        Notes from the editor:
        $notes

        Rules:
        - 700 to 1000 words. Use Markdown: "## " for section headings, short paragraphs, bullet lists where useful.
        - Be genuinely useful: explain, compare, give tips or a watching order. Natural tone, no keyword stuffing.
        - Do NOT invent facts (release dates, cast, numbers, awards, prices). If unsure, stay general.
        - No links, no emojis, no "click here", no calls to install apps.
        - Do not repeat the title as a heading at the top. Output only the article body.
        P;
        return trim(self::complete($prompt, 2500));
    }

    /**
     * Tulis cepat: topik (boleh bahasa Indonesia) → artikel lengkap dalam bahasa situs.
     * @return array{title:string, excerpt:string, summary_id:string, body:string}
     */
    public static function articleFull(string $topic, string $keyword, array $videos, string $notes): array
    {
        $lang = self::language();
        $niche = trim((string)cfg('site.niche', '')) ?: t('_niche');
        $videos = array_slice(array_values(array_filter($videos, fn($v) => !empty($v['slug']))), 0, 12);
        $list = implode("\n", array_map(fn($v) => '- [video:' . $v['slug'] . '] ' . $v['title'], $videos)) ?: '(none)';
        $prompt = <<<P
        You write for a website about $niche. Write ONE original, genuinely helpful blog article in $lang.
        The editor described the topic (possibly in Indonesian; translate the idea, do not copy Indonesian words):
        "$topic"
        Main keyword (use naturally): $keyword
        Videos on the site (marker + title):
        $list
        Extra notes from the editor: $notes

        Rules:
        - If the topic contains [target: ...], that is the search query to rank for: answer it directly in the first paragraph and use it
          (or a natural variant) in the title and in one "## " heading. Search intent first: give the reader the answer quickly.
        - 700 to 1000 words, Markdown body: "## " section headings, short paragraphs, bullet lists where useful.
        - Explain, compare, give tips or a watching/learning order. Natural tone, no keyword stuffing.
        - Do NOT invent facts (release dates, cast, numbers, awards, prices). If unsure, stay general.
        - No links, no emojis, no "click here", no calls to install apps.
        - If videos are listed: embed the 1 to 3 most relevant ones by putting their marker (e.g. [video:some-slug]) alone on its own line
          right after the paragraph that talks about them. Copy markers exactly; never invent one. Skip this if none fits.
        - End with a short concluding section that helps the reader decide what to watch or do next.

        Answer EXACTLY in this format:
        TITLE: <catchy, accurate title in $lang, max 70 characters>
        EXCERPT: <meta description in $lang, max 155 characters>
        SUMMARY_ID: <3-5 sentences in Indonesian summarising what the article says, for the editor to review>
        ---
        <article body in Markdown, in $lang, without repeating the title>
        P;
        $raw = str_replace("\r", '', trim(self::complete($prompt, 3000)));
        $out = ['title' => '', 'excerpt' => '', 'summary_id' => '', 'body' => ''];
        $parts = preg_split('/^\s*---\s*$/m', $raw, 2) ?: [$raw];
        $head = $parts[0];
        $out['body'] = trim($parts[1] ?? '');
        foreach (['title' => 'TITLE', 'excerpt' => 'EXCERPT', 'summary_id' => 'SUMMARY_ID'] as $k => $label) {
            if (preg_match('/^\s*' . $label . ':\s*(.+?)\s*(?=^\s*(?:TITLE|EXCERPT|SUMMARY_ID):|\z)/ms', $head, $m)) {
                $out[$k] = trim((string)preg_replace('/\s+/u', ' ', $m[1]), " \"'*");
            }
        }
        if ($out['body'] === '' || $out['title'] === '') {
            throw new RuntimeException('format jawaban AI tidak sesuai, coba lagi');
        }
        // hanya izinkan penanda video yang memang ada, maksimal 3
        $ok = array_column($videos, 'slug');
        $used = 0;
        $out['body'] = (string)preg_replace_callback('/^[ \t]*\[video:\s*([a-z0-9-]+)\s*\][ \t]*$/mi', function ($m) use ($ok, &$used) {
            return in_array(strtolower($m[1]), $ok, true) && ++$used <= 3 ? '[video:' . strtolower($m[1]) . ']' : '';
        }, $out['body']);
        $out['body'] = trim((string)preg_replace("/\n{3,}/", "\n\n", $out['body']));
        return $out;
    }

    /**
     * Riset cepat: ide topik long-tail yang dicari orang di negara target dan bisa didukung video di situs.
     * @return string[] baris siap tempel ke antrian: "topik (ID) [target: kueri] | kata kunci video"
     */
    public static function topicIdeas(int $n, array $videoTitles, array $existing, string $focus = ''): array
    {
        $lang = self::language();
        $niche = trim((string)cfg('site.niche', '')) ?: t('_niche');
        $country = strtoupper((string)cfg('site.country', '')) ?: 'worldwide';
        $vids = implode("\n", array_map(fn($t) => '- ' . $t, array_slice($videoTitles, 0, 40))) ?: '(none yet)';
        $done = implode("\n", array_map(fn($t) => '- ' . $t, array_slice($existing, 0, 60))) ?: '(none)';
        $prompt = <<<P
        You are an SEO strategist for a new, low-authority website about $niche for readers in $country, written in $lang.
        Suggest $n article ideas that can bring search traffic QUICKLY: long-tail, specific, low-competition queries that real people
        in $country type into Google (questions, "best ... for ...", "... vs ...", "how to ...", "... explained", watch order, beginner guides,
        problems/errors and fixes). Avoid broad head terms and avoid news that needs facts you do not know.
        Prefer topics that can be illustrated with these videos available on the site:
        $vids
        Do NOT repeat these existing articles:
        $done
        Editor's focus (optional): $focus

        Output exactly $n lines, no numbering, no extra text, each line in this format:
        <short description of the article in Indonesian> [target: <the exact search query in $lang>] | <1-2 words that appear literally in some of the video titles above, or empty>
        P;
        $lines = preg_split('/\R/u', trim(self::complete($prompt, 1500))) ?: [];
        $out = [];
        foreach ($lines as $l) {
            $l = trim((string)preg_replace('/^\s*(?:[-*•]|\d+[.)])\s*/u', '', $l));
            if ($l !== '' && mb_strlen($l) <= 400 && str_contains($l, '[target:')) {
                $out[] = $l;
            }
        }
        if (!$out) {
            throw new RuntimeException('AI tidak mengembalikan ide dengan format yang benar, coba lagi');
        }
        return array_slice($out, 0, $n);
    }

    /** Terjemahkan teks ke bahasa Indonesia agar editor bisa mengecek isi artikel berbahasa asing. */
    public static function toIndonesian(string $text): string
    {
        $text = mb_substr($text, 0, 12000);
        $prompt = "Translate the following Markdown article into natural Indonesian. Keep the Markdown structure. Output only the translation.\n\n" . $text;
        return trim(self::complete($prompt, 3500));
    }

    private static function language(): string
    {
        $lang = [
            'id' => 'Indonesian', 'en' => 'English', 'de' => 'German (natural, fluent, informal "du")',
            'es' => 'Spanish', 'fr' => 'French', 'nl' => 'Dutch', 'zh' => 'Simplified Chinese',
            'ko' => 'Korean', 'ja' => 'Japanese', 'hi' => 'Hindi',
        ][site_lang()] ?? 'English';
        $country = strtoupper((string)cfg('site.country', ''));
        return preg_match('/^[A-Z]{2}$/', $country) ? "$lang for readers in country code $country (use local spelling and conventions)" : $lang;
    }

    /** Rapikan nama model yang ditempel: kutip, spasi, "GPT-6 Luna" → "gpt-6-luna" (khusus OpenAI resmi). */
    public static function normalizeModel(string $model, string $provider = '', string $endpoint = ''): string
    {
        $m = trim($model, " \t\n\r\0\x0B\"'`");
        $m = (string)preg_replace('/\s+/', ' ', $m);
        if ($provider !== 'anthropic' && ($endpoint === '' || str_contains($endpoint, 'api.openai.com'))) {
            $m = strtolower(str_replace(' ', '-', $m));
        }
        return $m;
    }

    private static function isOpenAiOfficial(): bool
    {
        $ep = (string)cfg('ai.endpoint', '');
        return cfg('ai.provider') !== 'anthropic' && ($ep === '' || str_contains($ep, 'api.openai.com'));
    }

    /** Pesan error API → penjelasan singkat untuk admin. */
    public static function explain(string $msg): string
    {
        $hint = '';
        if (preg_match('/invalid model id|model_not_found|does not exist|not_found_error.*model/i', $msg)) {
            $hint = 'Nama model salah/tidak tersedia untuk akun ini. Klik tombol "Simpan & tes AI" di menu Global lalu pilih salah satu model dari daftar.';
        } elseif (preg_match('/\b401\b|invalid_api_key|token_invalidated|authentication/i', $msg)) {
            $hint = 'API key salah/dicabut. Buat key baru, tempel di Global, dan kosongkan kolom key di Pengaturan situs.';
        } elseif (preg_match('/insufficient_quota|credit balance|billing/i', $msg)) {
            $hint = 'Saldo API habis. Isi saldo di halaman Billing penyedia AI.';
        } elseif (preg_match('/\b429\b|rate.?limit/i', $msg)) {
            $hint = 'Terlalu banyak permintaan. Tunggu beberapa menit lalu coba lagi.';
        }
        return $hint !== '' ? "$msg → $hint" : $msg;
    }

    private static function complete(string $prompt, int $maxTokens = 700): string
    {
        if (self::$fake) {
            return (string)(self::$fake)($prompt);
        }
        $key = trim((string)cfg('ai.api_key', ''));
        $model = self::normalizeModel((string)cfg('ai.model', ''), (string)cfg('ai.provider', ''), (string)cfg('ai.endpoint', ''));
        if ($key === '' || $model === '') {
            throw new RuntimeException('ai.api_key / ai.model belum diisi');
        }
        $messages = [['role' => 'user', 'content' => $prompt]];
        try {
            if (cfg('ai.provider') === 'anthropic') {
                $res = self::post(cfg('ai.endpoint') ?: 'https://api.anthropic.com/v1/messages', [
                    'x-api-key: ' . $key, 'anthropic-version: 2023-06-01',
                ], ['model' => $model, 'max_tokens' => $maxTokens, 'messages' => $messages]);
                return (string)($res['content'][0]['text'] ?? '');
            }
            $url = cfg('ai.endpoint') ?: 'https://api.openai.com/v1/chat/completions';
            $auth = ['Authorization: Bearer ' . $key];
            if (!self::isOpenAiOfficial()) {
                $res = self::post($url, $auth, ['model' => $model, 'max_tokens' => $maxTokens, 'messages' => $messages]);
                return (string)($res['choices'][0]['message']['content'] ?? '');
            }
            // OpenAI resmi: model baru memakai max_completion_tokens; model "reasoning" butuh ruang ekstra untuk berpikir.
            $body = ['model' => $model, 'max_completion_tokens' => $maxTokens + 4000, 'messages' => $messages];
            try {
                $res = self::post($url, $auth, $body);
            } catch (RuntimeException $e) {
                if (!preg_match('/max_completion_tokens/', $e->getMessage())) {
                    throw $e;
                }
                unset($body['max_completion_tokens']);
                $body['max_tokens'] = $maxTokens;   // model lama
                $res = self::post($url, $auth, $body);
            }
            return (string)($res['choices'][0]['message']['content'] ?? '');
        } catch (RuntimeException $e) {
            throw new RuntimeException(self::explain($e->getMessage()), 0, $e);
        }
    }

    /** Untuk tombol "Tes AI": daftar model yang bisa dipakai key ini + uji tulis 1 kalimat. */
    public static function diagnose(): array
    {
        $key = trim((string)cfg('ai.api_key', ''));
        $provider = (string)cfg('ai.provider', '');
        $out = ['models' => [], 'ok' => false, 'msg' => ''];
        if ($key === '') {
            $out['msg'] = 'API key belum diisi.';
            return $out;
        }
        $ep = (string)cfg('ai.endpoint', '');
        if ($provider === 'anthropic') {
            $url = $ep !== '' ? (string)preg_replace('#/messages/?$#', '/models', $ep) : 'https://api.anthropic.com/v1/models';
            $headers = ['x-api-key: ' . $key, 'anthropic-version: 2023-06-01'];
        } else {
            $url = $ep !== '' ? (string)preg_replace('#/chat/completions/?$#', '/models', $ep) : 'https://api.openai.com/v1/models';
            $headers = ['Authorization: Bearer ' . $key];
        }
        try {
            $res = self::get($url . (str_contains($url, '?') ? '&' : '?') . 'limit=1000', $headers);
            $ids = array_values(array_filter(array_map(fn($m) => (string)($m['id'] ?? ''), (array)($res['data'] ?? []))));
            if ($provider !== 'anthropic' && self::isOpenAiOfficial()) {
                // hanya model teks/chat
                $ids = array_values(array_filter($ids, fn($id) => preg_match('/^(gpt-|o\d|chatgpt-)/', $id)
                    && !preg_match('/(audio|realtime|transcribe|tts|image|search|embedding|moderation|instruct|codex)/', $id)));
            }
            rsort($ids, SORT_NATURAL);
            $out['models'] = $ids;
        } catch (RuntimeException $e) {
            $out['msg'] = 'Gagal mengambil daftar model: ' . self::explain($e->getMessage());
            return $out;
        }
        if (trim((string)cfg('ai.model', '')) === '') {
            $out['msg'] = 'Koneksi & API key OK, tapi nama model belum diisi. Klik salah satu model di bawah, lalu klik "Simpan & tes AI" lagi.';
            return $out;
        }
        try {
            $txt = trim(self::complete('Reply with exactly: OK', 50));
            $out['ok'] = true;
            $out['msg'] = 'Tes berhasil — model "' . self::normalizeModel((string)cfg('ai.model', ''), $provider, $ep) . '" menjawab: ' . mb_substr($txt, 0, 40);
        } catch (RuntimeException $e) {
            $out['msg'] = 'Tes tulis gagal: ' . $e->getMessage();
        }
        return $out;
    }

    private static function get(string $url, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $headers]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new RuntimeException('cURL: ' . $err);
        }
        $json = json_decode((string)$raw, true);
        if ($code >= 400 || !is_array($json)) {
            throw new RuntimeException("AI API $code: " . substr((string)$raw, 0, 300));
        }
        return $json;
    }

    private static function post(string $url, array $headers, array $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 150,
            CURLOPT_HTTPHEADER     => [...$headers, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => json_encode($body),
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new RuntimeException('cURL: ' . $err);
        }
        $json = json_decode((string)$raw, true);
        if ($code >= 400 || !is_array($json)) {
            throw new RuntimeException("AI API $code: " . substr((string)$raw, 0, 300));
        }
        return $json;
    }
}
