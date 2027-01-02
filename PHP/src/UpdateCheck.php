<?php

declare(strict_types=1);

namespace SmsApi;

use Throwable;

/**
 * Verificação de novas releases oficiais do SMSAPI Gateway no GitHub.
 *
 * Consulta o repositório oficial (sacrus/SMS-API-Gateway) com cache em disco
 * para nunca atrasar o painel nem esgotar o limite da API pública do GitHub.
 * Se a rede ou o GitHub falharem, o painel continua a abrir normalmente.
 */
final class UpdateCheck
{
    public const GITHUB_REPO = 'sacrus/SMS-API-Gateway';
    public const GITHUB_URL = 'https://github.com/sacrus/SMS-API-Gateway';
    public const GITHUB_RELEASES_URL = 'https://github.com/sacrus/SMS-API-Gateway/releases';
    public const GITHUB_API_URL = 'https://api.github.com/repos/sacrus/SMS-API-Gateway/releases?per_page=5';
    public const OFFICIAL_SITE_URL = 'https://smsgateway.lplogic.net';

    /** Intervalo entre verificações automáticas bem-sucedidas (6 horas). */
    public const CACHE_TTL_OK = 21600;

    /** Intervalo mínimo após falha de rede/API (30 minutos). */
    public const CACHE_TTL_ERROR = 1800;

    public static function isEnabled(?array $config = null): bool
    {
        $cfg = $config ?? self::safeConfig();
        $raw = $cfg['settings']['update_checks_enabled'] ?? true;

        if (is_bool($raw)) {
            return $raw;
        }
        if (is_int($raw) || is_float($raw)) {
            return (int) $raw !== 0;
        }
        if (is_string($raw)) {
            $norm = strtolower(trim($raw));
            return !in_array($norm, ['0', 'false', 'off', 'no'], true);
        }

        return true;
    }

    public static function dismissedVersion(?array $config = null): string
    {
        $cfg = $config ?? self::safeConfig();
        return trim((string) ($cfg['settings']['update_dismissed_version'] ?? ''));
    }

    /**
     * Devolve o estado atual das atualizações para o painel.
     *
     * Por omissão ($allowNetwork = false) lê apenas a cache em disco para não
     * bloquear o carregamento HTML do painel; quando $needs_probe é true, o
     * navegador dispara uma sonda assíncrona em segundo plano.
     *
     * @return array{
     *   enabled:bool,
     *   current_version:string,
     *   needs_probe:bool,
     *   checked_at:?int,
     *   ok:bool,
     *   error:?string,
     *   latest_version:?string,
     *   tag_name:?string,
     *   release_url:string,
     *   github_url:string,
     *   official_url:string,
     *   published_at:?string,
     *   notes_raw:string,
     *   notes_html:string,
     *   update_available:bool,
     *   dismissed:bool,
     *   show_banner:bool
     * }
     */
    public static function status(bool $allowNetwork = false, bool $forceRefresh = false): array
    {
        $config = self::safeConfig();
        $enabled = self::isEnabled($config);
        $dismissedVer = self::dismissedVersion($config);
        $currentVer = defined('SMSAPI_VERSION') ? (string) SMSAPI_VERSION : '0.1';

        $base = [
            'enabled' => $enabled,
            'current_version' => $currentVer,
            'needs_probe' => false,
            'checked_at' => null,
            'ok' => false,
            'error' => null,
            'latest_version' => null,
            'tag_name' => null,
            'release_url' => self::GITHUB_RELEASES_URL,
            'github_url' => self::GITHUB_URL,
            'official_url' => self::OFFICIAL_SITE_URL,
            'published_at' => null,
            'notes_raw' => '',
            'notes_html' => '',
            'update_available' => false,
            'dismissed' => false,
            'show_banner' => false,
        ];

        if (!$enabled && !$forceRefresh) {
            $cached = self::readCache();
            if ($cached !== null) {
                $base['checked_at'] = (int) ($cached['checked_at'] ?? 0) ?: null;
            }
            return $base;
        }

        $cached = $forceRefresh ? null : self::readCache();
        $expired = true;

        if ($cached !== null) {
            $age = max(0, time() - (int) ($cached['checked_at'] ?? 0));
            $ttl = !empty($cached['ok']) ? self::CACHE_TTL_OK : self::CACHE_TTL_ERROR;
            $expired = $age >= $ttl;
        }

        if ($cached === null || $expired) {
            if ($allowNetwork || $forceRefresh) {
                $cached = self::refreshCache($config);
            } else {
                $base['needs_probe'] = true;
                if ($cached === null) {
                    return $base;
                }
            }
        }

        if ($cached === null) {
            return $base;
        }

        $base['checked_at'] = (int) ($cached['checked_at'] ?? 0) ?: null;
        $base['ok'] = !empty($cached['ok']);
        $base['error'] = isset($cached['error']) && is_string($cached['error']) && $cached['error'] !== ''
            ? $cached['error']
            : null;

        $releaseName = trim((string) ($cached['release_name'] ?? ''));
        $tagName = trim((string) ($cached['tag_name'] ?? ''));
        $effectiveVersion = $releaseName !== '' ? $releaseName : $tagName;

        if ($effectiveVersion !== '') {
            $base['latest_version'] = $effectiveVersion;
            $base['tag_name'] = $tagName !== '' ? $tagName : $effectiveVersion;
            $base['release_url'] = self::sanitizeGithubUrl((string) ($cached['release_url'] ?? ''));
            $base['published_at'] = trim((string) ($cached['published_at'] ?? '')) ?: null;
            $base['notes_raw'] = (string) ($cached['body'] ?? '');
            $base['notes_html'] = self::renderReleaseNotesHtml($base['notes_raw']);
            $base['update_available'] = self::isUpdateAvailable($releaseName, $tagName, $currentVer);
            $base['dismissed'] = $dismissedVer !== ''
                && self::normalizeVersionToken($dismissedVer) === self::normalizeVersionToken($effectiveVersion);
            $base['show_banner'] = $enabled && $base['update_available'] && !$base['dismissed'];
        }

        return $base;
    }

    /**
     * Força uma verificação imediata no GitHub e atualiza a cache em disco.
     */
    public static function checkNow(): array
    {
        return self::status(true, true);
    }

    public static function clearCache(): void
    {
        $path = self::cachePath();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * Determina se a release remota representa uma atualização face à versão local.
     *
     * - Se o nome/tag normalizado coincidir com a versão instalada (ex.: "0.1" ou "v0.1"),
     *   não há atualização.
     * - Se ambas forem versões numéricas pontuadas (ex.: "0.2" vs "0.1"), usa
     *   version_compare() para nunca sugerir downgrade durante desenvolvimento.
     * - Se figurar outro nome de release distinto da versão instalada, sinaliza update.
     */
    public static function isUpdateAvailable(
        string $releaseName,
        string $tagName = '',
        ?string $currentVersion = null
    ): bool {
        $current = $currentVersion ?? (defined('SMSAPI_VERSION') ? (string) SMSAPI_VERSION : '0.1');
        $effective = trim($releaseName) !== '' ? trim($releaseName) : trim($tagName);
        if ($effective === '') {
            return false;
        }

        $remNorm = self::normalizeVersionToken($effective);
        $tagNorm = self::normalizeVersionToken($tagName);
        $curNorm = self::normalizeVersionToken($current);

        if (strcasecmp($remNorm, $curNorm) === 0) {
            return false;
        }
        if (trim($releaseName) === '' && $tagNorm !== '' && strcasecmp($tagNorm, $curNorm) === 0) {
            return false;
        }

        $remNumeric = self::extractPureNumericVersion($remNorm);
        $curNumeric = self::extractPureNumericVersion($curNorm);

        if ($remNumeric !== null && $curNumeric !== null) {
            return version_compare($remNumeric, $curNumeric, '>');
        }

        return true;
    }

    public static function normalizeVersionToken(string $version): string
    {
        $v = trim($version);
        $v = preg_replace('/^(?:smsapi(?:\s+gateway)?\s*)/i', '', $v) ?? $v;
        $v = preg_replace('/^[vV](?=\d)/', '', trim($v)) ?? $v;
        return trim($v);
    }

    private static function extractPureNumericVersion(string $normalized): ?string
    {
        if (preg_match('/^\d+(?:\.\d+)*$/', $normalized) === 1) {
            return $normalized;
        }
        return null;
    }

    /**
     * Converte o Markdown das Release Notes do GitHub em HTML limpo e 100% seguro
     * (sem permitir HTML cru nem URLs fora de https://).
     */
    public static function renderReleaseNotesHtml(string $markdown): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $markdown));
        if ($text === '') {
            return '<p class="muted" style="margin:0">Esta release não inclui notas detalhadas no GitHub.</p>';
        }

        $text = mb_substr($text, 0, 32000, 'UTF-8');
        $lines = explode("\n", $text);
        $html = [];
        $inCode = false;
        $codeBuf = [];
        $listType = null; // 'ul' | 'ol' | null

        $closeList = static function () use (&$html, &$listType): void {
            if ($listType !== null) {
                $html[] = "</{$listType}>";
                $listType = null;
            }
        };

        foreach ($lines as $rawLine) {
            $trimmed = trim($rawLine);

            if (str_starts_with($trimmed, '```')) {
                $closeList();
                if (!$inCode) {
                    $inCode = true;
                    $codeBuf = [];
                } else {
                    $escapedCode = htmlspecialchars(implode("\n", $codeBuf), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $html[] = '<pre class="rn-pre"><code class="notranslate" translate="no">' . $escapedCode . '</code></pre>';
                    $inCode = false;
                    $codeBuf = [];
                }
                continue;
            }

            if ($inCode) {
                $codeBuf[] = $rawLine;
                continue;
            }

            if ($trimmed === '') {
                $closeList();
                continue;
            }

            if (preg_match('/^(?:-{3,}|\*{3,}|_{3,})$/', $trimmed) === 1) {
                $closeList();
                $html[] = '<hr class="rn-hr">';
                continue;
            }

            if (preg_match('/^(#{1,4})\s+(.+)$/u', $trimmed, $m) === 1) {
                $closeList();
                $level = strlen($m[1]) <= 2 ? 'h3' : 'h4';
                $html[] = "<{$level} class=\"rn-heading\">" . self::formatInlineMarkdown($m[2]) . "</{$level}>";
                continue;
            }

            if (preg_match('/^[-*+]\s+(.+)$/u', $trimmed, $m) === 1) {
                if ($listType !== 'ul') {
                    $closeList();
                    $listType = 'ul';
                    $html[] = '<ul class="rn-list">';
                }
                $html[] = '<li>' . self::formatInlineMarkdown($m[1]) . '</li>';
                continue;
            }

            if (preg_match('/^\d+\.\s+(.+)$/u', $trimmed, $m) === 1) {
                if ($listType !== 'ol') {
                    $closeList();
                    $listType = 'ol';
                    $html[] = '<ol class="rn-list">';
                }
                $html[] = '<li>' . self::formatInlineMarkdown($m[1]) . '</li>';
                continue;
            }

            $closeList();
            $html[] = '<p class="rn-p">' . self::formatInlineMarkdown($trimmed) . '</p>';
        }

        if ($inCode && $codeBuf !== []) {
            $escapedCode = htmlspecialchars(implode("\n", $codeBuf), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $html[] = '<pre class="rn-pre"><code class="notranslate" translate="no">' . $escapedCode . '</code></pre>';
        }
        $closeList();

        return implode("\n", $html);
    }

    private static function formatInlineMarkdown(string $line): string
    {
        // 1. Isolar segmentos de código inline antes de escapar/formatar o resto.
        $tokens = [];
        $working = preg_replace_callback('/`([^`]+)`/u', static function (array $m) use (&$tokens): string {
            $key = "\x02CODE" . count($tokens) . "\x03";
            $tokens[$key] = '<code class="notranslate" translate="no">'
                . htmlspecialchars($m[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</code>';
            return $key;
        }, $line) ?? $line;

        // 2. Isolar links Markdown seguros [texto](https://...)
        $working = preg_replace_callback(
            '/\[([^\]]+)\]\((https:\/\/[^\s\)<>"\']+)\)/u',
            static function (array $m) use (&$tokens): string {
                $key = "\x02LINK" . count($tokens) . "\x03";
                $safeLabel = htmlspecialchars($m[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $safeHref = htmlspecialchars($m[2], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $tokens[$key] = '<a href="' . $safeHref . '" target="_blank" rel="noopener noreferrer">' . $safeLabel . '</a>';
                return $key;
            },
            $working
        ) ?? $working;

        // 3. Escapar todo o restante texto HTML.
        $escaped = htmlspecialchars($working, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        // 4. Negrito e itálico simples.
        $escaped = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $escaped) ?? $escaped;
        $escaped = preg_replace('/(?<!\*)\*([^*]+)\*(?!\*)/u', '<em>$1</em>', $escaped) ?? $escaped;

        // 5. Repor tokens seguros de código e links.
        if ($tokens !== []) {
            $escaped = strtr($escaped, $tokens);
        }

        return $escaped;
    }

    /**
     * @return array<string, mixed>
     */
    private static function refreshCache(array $config): array
    {
        $apiUrl = trim((string) ($config['settings']['update_check_url'] ?? ''));
        if ($apiUrl === '') {
            $apiUrl = self::GITHUB_API_URL;
        }

        try {
            $raw = self::httpGetJson($apiUrl);
            $release = self::pickLatestRelease($raw);

            if ($release === null) {
                $payload = [
                    'checked_at' => time(),
                    'ok' => true,
                    'error' => null,
                    'release_name' => '',
                    'tag_name' => '',
                    'release_url' => self::GITHUB_RELEASES_URL,
                    'published_at' => '',
                    'body' => '',
                ];
            } else {
                $payload = [
                    'checked_at' => time(),
                    'ok' => true,
                    'error' => null,
                    'release_name' => trim((string) ($release['name'] ?? '')),
                    'tag_name' => trim((string) ($release['tag_name'] ?? '')),
                    'release_url' => self::sanitizeGithubUrl((string) ($release['html_url'] ?? '')),
                    'published_at' => trim((string) ($release['published_at'] ?? '')),
                    'body' => mb_substr((string) ($release['body'] ?? ''), 0, 32000, 'UTF-8'),
                ];
            }
        } catch (Throwable $e) {
            error_log('SMSAPI: falha ao verificar atualizações no GitHub: ' . $e->getMessage());
            $previous = self::readCache();
            $payload = [
                'checked_at' => time(),
                'ok' => false,
                'error' => $e->getMessage(),
                'release_name' => (string) ($previous['release_name'] ?? ''),
                'tag_name' => (string) ($previous['tag_name'] ?? ''),
                'release_url' => self::sanitizeGithubUrl((string) ($previous['release_url'] ?? '')),
                'published_at' => (string) ($previous['published_at'] ?? ''),
                'body' => (string) ($previous['body'] ?? ''),
            ];
        }

        self::writeCache($payload);
        return $payload;
    }

    /**
     * @param mixed $decoded
     * @return array<string, mixed>|null
     */
    private static function pickLatestRelease(mixed $decoded): ?array
    {
        if (!is_array($decoded) || $decoded === []) {
            return null;
        }

        // Caso o endpoint devolva um único objeto de release (/releases/latest).
        if (isset($decoded['tag_name']) || isset($decoded['name'])) {
            return !empty($decoded['draft']) ? null : $decoded;
        }

        // Lista de releases (/releases?per_page=5): prefere a primeira estável
        // (não draft e não pre-release), caindo para a primeira não draft.
        $firstNonDraft = null;
        foreach ($decoded as $item) {
            if (!is_array($item) || !empty($item['draft'])) {
                continue;
            }
            if ($firstNonDraft === null) {
                $firstNonDraft = $item;
            }
            if (empty($item['prerelease'])) {
                return $item;
            }
        }

        return $firstNonDraft;
    }

    private static function httpGetJson(string $url): mixed
    {
        $version = defined('SMSAPI_VERSION') ? (string) SMSAPI_VERSION : '0.1';
        $headers = [
            'Accept: application/vnd.github+json',
            'User-Agent: SMSAPI-Gateway/' . $version . ' (+https://smsgateway.lplogic.net)',
            'X-GitHub-Api-Version: 2022-11-28',
        ];

        $body = null;
        $status = 0;

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                throw new \RuntimeException('Não foi possível inicializar o cliente HTTP (cURL).');
            }
            $curlOpts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 4,
                CURLOPT_HTTPHEADER => $headers,
            ];
            if (str_starts_with(strtolower($url), 'https://')) {
                $curlOpts[CURLOPT_SSL_VERIFYPEER] = true;
                $curlOpts[CURLOPT_SSL_VERIFYHOST] = 2;
                // Em Windows (WAMP/XAMPP) o php.ini frequentemente não define curl.cainfo;
                // CURLSSLOPT_NATIVE_CA usa o repositório oficial de certificados do sistema operativo.
                if (defined('CURLOPT_SSL_OPTIONS') && defined('CURLSSLOPT_NATIVE_CA')) {
                    $curlOpts[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
                }
            }
            curl_setopt_array($ch, $curlOpts);
            $res = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errno = curl_errno($ch);
            $err = curl_error($ch);
            curl_close($ch);

            if (is_string($res)) {
                $body = $res;
            } elseif (!in_array($errno, [60, 77], true) || !ini_get('allow_url_fopen')) {
                throw new \RuntimeException('Falha de ligação ao GitHub' . ($err !== '' ? ': ' . $err : '.'));
            }
        }

        if ($body === null) {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => implode("\r\n", $headers) . "\r\n",
                    'timeout' => 4,
                    'ignore_errors' => true,
                ],
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ],
            ]);
            $res = @file_get_contents($url, false, $context);
            if (!is_string($res)) {
                throw new \RuntimeException('Não foi possível contactar a API do GitHub.');
            }
            $body = $res;
            $status = 200;
            foreach ($http_response_header ?? [] as $hdr) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $hdr, $m) === 1) {
                    $status = (int) $m[1];
                }
            }
        }

        if ($status === 404) {
            return [];
        }
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException('GitHub respondeu com HTTP ' . $status . '.');
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Resposta inválida da API de releases do GitHub.');
        }

        return $decoded;
    }

    private static function sanitizeGithubUrl(string $url): string
    {
        $trimmed = trim($url);
        if ($trimmed !== '' && str_starts_with($trimmed, self::GITHUB_URL)) {
            return $trimmed;
        }
        return self::GITHUB_RELEASES_URL;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function readCache(): ?array
    {
        $path = self::cachePath();
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) && isset($decoded['checked_at']) ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function writeCache(array $payload): void
    {
        $dir = SMSAPI_ROOT . '/storage';
        if (!is_dir($dir) || !is_writable($dir)) {
            return;
        }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($json)) {
            @file_put_contents(self::cachePath(), $json, LOCK_EX);
        }
    }

    private static function cachePath(): string
    {
        return SMSAPI_ROOT . '/storage/.update-check.json';
    }

    /**
     * @return array<string, mixed>
     */
    private static function safeConfig(): array
    {
        try {
            return App::config();
        } catch (Throwable) {
            return Config::load() ?? [];
        }
    }
}
