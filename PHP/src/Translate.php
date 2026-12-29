<?php

declare(strict_types=1);

namespace SmsApi;

/**
 * Selector de idioma para as páginas do gateway.
 *
 * Renderiza a marcação e devolve o caminho correcto do script, que difere
 * entre o instalador (na raiz) e o painel (dentro de admin/).
 */
final class Translate
{
    /** Prefixo relativo à página actual. */
    public static function assetsPrefix(): string
    {
        return basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'admin/index.php')) === 'install.php'
            ? 'admin/'
            : '';
    }

    /** Contentor onde o JavaScript vai construir o selector. */
    public static function slot(): string
    {
        return '<div class="smsapi-t-slot" id="smsapi-translate"></div>';
    }

    /**
     * O tradutor fica ao lado do CSS, em admin/assets/. O instalador está na
     * raiz do gateway e por isso precisa do prefixo admin/.
     */
    public static function script(): string
    {
        return sprintf(
            '<script src="%sassets/translate.js"></script>',
            htmlspecialchars(self::assetsPrefix(), ENT_QUOTES, 'UTF-8')
        );
    }

    /**
     * Tag <meta> opcional. Basta acrescentar ao <head> para fixar uma versão,
     * alojar o ficheiro localmente, ou apontar para um espelho:
     *
     *   <meta name="smsapi-translate-src" content="https://cdn.exemplo/element.js">
     */
    public static function overrideMeta(): string
    {
        $configured = Config::load()['settings']['translate_src'] ?? null;
        if (!is_string($configured) || $configured === '') {
            return '';
        }

        return sprintf(
            '<meta name="smsapi-translate-src" content="%s">',
            htmlspecialchars($configured, ENT_QUOTES, 'UTF-8')
        );
    }

    /**
     * Renderiza apenas os rótulos estáticos do resumo .txt num contentor
     * invisível (mas presente no layout/viewport, sem display:none) para que o
     * Google Translate os traduza em qualquer dos ~249 idiomas disponíveis,
     * sem nunca incluir chaves ou URLs.
     */
    public static function keySummaryLabelsHtml(string $containerId): string
    {
        $pt = Installer::keySummaryDictionaries()['pt'];
        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $spans = [];
        foreach ($pt as $key => $text) {
            $safeKey = $esc($key);
            if ($key === 'warn_2') {
                $html = 'Sem a chave <span class="notranslate" translate="no">&quot;db_key&quot;</span> acima NÃO é possível desencriptar os dados sensíveis da base de dados nem restaurar backups (<span class="notranslate" translate="no">.smsbak</span>).';
            } elseif ($key === 'warn_3') {
                $html = 'Apague o ficheiro <span class="notranslate" translate="no">install.php</span> do servidor imediatamente.';
            } elseif ($key === 'hkdf_suffix') {
                $html = '(subchaves <span class="notranslate" translate="no">HKDF-SHA256</span>)';
            } else {
                $html = $esc($text);
            }
            $spans[] = sprintf('<span data-k="%s">%s</span>', $safeKey, $html);
        }

        return sprintf(
            '<div id="%s" class="smsapi-summary-i18n" aria-hidden="true">%s</div>',
            $esc($containerId),
            implode(' ', $spans)
        );
    }

    /**
     * Renderiza o objeto JSON notranslate com os valores técnicos intocáveis
     * + o contentor invisível de rótulos traduzíveis para o resumo .txt.
     */
    public static function keySummaryPayload(
        array $config,
        ?string $gatewayBaseUrl = null,
        string $idPrefix = 'installSummary'
    ): string {
        return self::keySummaryPayloadFromData(
            Installer::keySummaryData($config, $gatewayBaseUrl),
            $idPrefix
        );
    }

    /**
     * Variante que recebe diretamente o array devolvido por Installer::keySummaryData().
     *
     * @param array<string, mixed> $data
     */
    public static function keySummaryPayloadFromData(array $data, string $idPrefix = 'adminKeySummary'): string
    {
        if ($data === []) {
            return '';
        }

        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $json = json_encode(
            $data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        return sprintf(
            '<script type="application/json" id="%sData" class="notranslate" translate="no">%s</script>%s',
            $esc($idPrefix),
            $json !== false ? $json : '{}',
            self::keySummaryLabelsHtml($idPrefix . 'Labels')
        );
    }
}