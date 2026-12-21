<?php
declare(strict_types=1);

/* ------------------------------------------------------------------ *
 * Link-Vorschau (Titel, Beschreibung, Bild aus Open-Graph-Daten)
 *
 *  - nur http/https, keine internen Adressen (Schutz vor SSRF),
 *    DNS wird einmal aufgelöst und die Verbindung auf diese IP fest-
 *    gelegt; Weiterleitungen werden einzeln erneut geprüft
 *  - Vorschaubilder werden lokal gespeichert und von hier ausgeliefert,
 *    damit beim Ansehen keine Daten an fremde Server gehen
 *  - Ergebnis wird 7 Tage zwischengespeichert
 * ------------------------------------------------------------------ */

function preview_dir(): string
{
    return APP_ROOT . '/storage/previews';
}

function link_preview(string $url): ?array
{
    if (!setting('link_previews') || !preg_match('~^https?://~i', $url) || strlen($url) > 1000) {
        return null;
    }
    $hash = hash('sha256', $url);
    $c = one('SELECT data, fetched_at FROM link_cache WHERE url_hash = ?', [$hash]);
    if ($c && (int)$c['fetched_at'] > time() - 7 * 86400) {
        $d = json_decode($c['data'], true);
        return $d ?: null;
    }
    try {
        $data = lp_build($url);
    } catch (Throwable $e) {
        $data = null;
    }
    $json = json_encode($data ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($c) {
        q('UPDATE link_cache SET data = ?, fetched_at = ? WHERE url_hash = ?', [$json, time(), $hash]);
    } else {
        q('INSERT INTO link_cache (url_hash, data, fetched_at) VALUES (?, ?, ?)', [$hash, $json, time()]);
    }
    return $data;
}

function lp_youtube_id(string $url): ?string
{
    $p = parse_url($url);
    $host = strtolower($p['host'] ?? '');
    $host = preg_replace('/^(www\.|m\.)/', '', $host);
    if ($host === 'youtu.be') {
        $id = ltrim($p['path'] ?? '', '/');
    } elseif (in_array($host, ['youtube.com', 'youtube-nocookie.com'], true)) {
        parse_str($p['query'] ?? '', $qs);
        $id = $qs['v'] ?? (preg_match('~^/(?:shorts|embed|live)/([^/?#]+)~', $p['path'] ?? '', $m) ? $m[1] : '');
    } else {
        return null;
    }
    return preg_match('/^[A-Za-z0-9_-]{6,20}$/', (string)$id) ? (string)$id : null;
}

function lp_build(string $url): ?array
{
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    $out = ['url' => $url, 'site' => preg_replace('/^www\./', '', $host), 'title' => '', 'description' => '', 'image' => null, 'video' => null];

    if ($yt = lp_youtube_id($url)) {
        $out['video'] = ['provider' => 'youtube', 'id' => $yt];
        $out['site'] = 'youtube.com';
        $img = lp_store_image("https://i.ytimg.com/vi/$yt/hqdefault.jpg");
        $out['image'] = $img;
    }

    $html = lp_fetch($url, 600 * 1024, $ctype, $finalUrl);
    if ($html !== null && str_contains((string)$ctype, 'html')) {
        $m = lp_parse_html($html, (string)$ctype);
        $out['title'] = $m['title'];
        $out['description'] = $m['description'];
        if ($m['site']) {
            $out['site'] = $m['site'];
        }
        if (!$out['image'] && $m['image']) {
            $imgUrl = lp_absolute($m['image'], $finalUrl ?? $url);
            if ($imgUrl) {
                $out['image'] = lp_store_image($imgUrl);
            }
        }
    }
    if ($out['title'] === '' && !$out['video']) {
        return null;
    }
    return $out;
}

function lp_parse_html(string $html, string $ctype): array
{
    $charset = 'UTF-8';
    if (preg_match('/charset=([\w-]+)/i', $ctype, $m) || preg_match('/<meta[^>]+charset=["\']?([\w-]+)/i', $html, $m)) {
        $charset = strtoupper($m[1]);
    }
    if ($charset !== 'UTF-8') {
        $conv = @mb_convert_encoding($html, 'UTF-8', $charset);
        if (is_string($conv)) {
            $html = $conv;
        }
    }
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    $meta = [];
    foreach ($doc->getElementsByTagName('meta') as $el) {
        $k = strtolower($el->getAttribute('property') ?: $el->getAttribute('name'));
        if ($k !== '' && !isset($meta[$k])) {
            $meta[$k] = trim($el->getAttribute('content'));
        }
    }
    $titleEl = $doc->getElementsByTagName('title')->item(0);
    $clean = fn($s, $n) => clean_text(preg_replace('/\s+/u', ' ', html_entity_decode((string)$s, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '', $n, false);
    return [
        'title' => $clean($meta['og:title'] ?? $meta['twitter:title'] ?? ($titleEl ? $titleEl->textContent : ''), 200),
        'description' => $clean($meta['og:description'] ?? $meta['description'] ?? $meta['twitter:description'] ?? '', 300),
        'site' => $clean($meta['og:site_name'] ?? '', 80),
        'image' => $meta['og:image'] ?? $meta['og:image:url'] ?? $meta['twitter:image'] ?? '',
    ];
}

function lp_absolute(string $ref, string $base): ?string
{
    if (preg_match('~^https?://~i', $ref)) {
        return $ref;
    }
    $b = parse_url($base);
    if (!$b || empty($b['host'])) {
        return null;
    }
    $origin = ($b['scheme'] ?? 'https') . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
    if (str_starts_with($ref, '//')) {
        return ($b['scheme'] ?? 'https') . ':' . $ref;
    }
    if (str_starts_with($ref, '/')) {
        return $origin . $ref;
    }
    $dir = preg_replace('~/[^/]*$~', '/', $b['path'] ?? '/');
    return $origin . $dir . $ref;
}

/** Lädt ein Bild, prüft den Typ und speichert es. Rückgabe: Dateiname oder null. */
function lp_store_image(string $url): ?string
{
    $bin = lp_fetch($url, 3 * 1024 * 1024, $ctype, $final);
    if ($bin === null) {
        return null;
    }
    $info = @getimagesizefromstring($bin);
    $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
    if (!$ext) {
        return null;
    }
    $dir = preview_dir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $name = hash('sha256', $url) . '.' . $ext;
    file_put_contents($dir . '/' . $name, $bin);
    return $name;
}

/** Ist die IP öffentlich erreichbar (keine privaten/reservierten Netze)? */
function lp_ip_public(string $ip): bool
{
    return (bool)filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
        && !preg_match('/^(0\.|100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.|169\.254\.|fe80:|fc|fd|::ffff:)/i', $ip);
}

function lp_resolve(string $host): ?string
{
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return lp_ip_public($host) ? $host : null;
    }
    $ips = @gethostbynamel($host) ?: [];
    if (!$ips) {
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $r) {
            $ips[] = $r['ipv6'];
        }
    }
    foreach ($ips as $ip) {
        if (!lp_ip_public($ip)) {
            return null; // irgendeine interne Adresse → ablehnen
        }
    }
    return $ips[0] ?? null;
}

/** HTTP-GET mit Größen- und Zeitlimit; folgt bis zu 3 Weiterleitungen (jeweils neu geprüft). */
function lp_fetch(string $url, int $maxBytes, ?string &$ctype = null, ?string &$finalUrl = null): ?string
{
    for ($hop = 0; $hop < 4; $hop++) {
        $p = parse_url($url);
        $scheme = strtolower($p['scheme'] ?? '');
        $host = strtolower($p['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }
        $port = (int)($p['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (!in_array($port, [80, 443, 8080, 8443], true)) {
            return null;
        }
        $ip = lp_resolve($host);
        if (!$ip) {
            return null;
        }
        $body = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RESOLVE => ["$host:$port:" . (str_contains($ip, ':') ? "[$ip]" : $ip)],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; Kartenwand-Linkvorschau)',
            CURLOPT_HTTPHEADER => ['Accept-Language: de,en;q=0.7'],
            CURLOPT_ENCODING => '',
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$body, $maxBytes) {
                $body .= $chunk;
                return strlen($body) > $maxBytes ? 0 : strlen($chunk);
            },
        ]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $ctype = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $loc = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        curl_close($ch);
        if ($code >= 300 && $code < 400 && $loc !== '') {
            $url = $loc;
            continue;
        }
        if ($code !== 200 || $body === '') {
            return null;
        }
        $finalUrl = $url;
        return $body;
    }
    return null;
}
