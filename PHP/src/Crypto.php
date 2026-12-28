<?php

declare(strict_types=1);

namespace SmsApi;

use RuntimeException;

/**
 * Encriptação autenticada AES-256 ao nível de campo e para contentores de backup.
 *
 * Porque é que a encriptação da base de dados no gateway é feita coluna a coluna
 * (e não desencriptando o ficheiro SQLite inteiro para um ficheiro temporário a
 * cada pedido)? Porque vários telemóveis Android em simultâneo (/poll, /ack) e
 * integrações externas (/send) escrevem ao mesmo tempo em SQLite WAL ou MySQL:
 * copiar e voltar a gravar o ficheiro inteiro por pedido perderia escritas
 * concorrentes.
 *
 * Primitivas criptográficas:
 *  - Cifra primária: AES-256-GCM (IV aleatório de 96 bits + etiqueta de 128 bits + AAD)
 *  - Alternativa caso o OpenSSL não disponibilize GCM: AES-256-CBC + HMAC-SHA256 (Encrypt-then-MAC)
 *  - Derivação de subchaves independentes por domínio: HKDF-SHA256 (RFC 5869)
 */
final class Crypto
{
    public const KEY_PREFIX = 'smsdbk_';
    public const PREFIX_GCM = 'ENC1:';
    public const PREFIX_CBC = 'ENCC1:';

    public const BACKUP_MAGIC_GCM = 'SMSBAK1';
    public const BACKUP_MAGIC_CBC = 'SMSBAKC';

    private readonly string $masterKey;
    private readonly string $fieldKey;
    private readonly string $blindKey;
    private readonly string $backupKey;
    private readonly string $fingerprint;

    private function __construct(string $masterKey)
    {
        if (strlen($masterKey) !== 32) {
            throw new RuntimeException('A chave mestra AES-256 tem de ter exatamente 32 bytes (256 bits).');
        }

        $this->masterKey = $masterKey;
        $this->fieldKey = hash_hkdf('sha256', $masterKey, 32, 'smsapi-field-enc-v1');
        $this->blindKey = hash_hkdf('sha256', $masterKey, 32, 'smsapi-blind-idx-v1');
        $this->backupKey = hash_hkdf('sha256', $masterKey, 32, 'smsapi-backup-enc-v1');

        $fpBytes = hash_hkdf('sha256', $masterKey, 32, 'smsapi-key-fp-v1');
        $this->fingerprint = substr(bin2hex($fpBytes), 0, 16);
    }

    /** Gera uma nova chave de 256 bits legível e sem caracteres ambíguos (+/=). */
    public static function generateKey(): string
    {
        return self::KEY_PREFIX . bin2hex(random_bytes(32));
    }

    /** Constrói uma instância a partir de uma chave formatada (smsdbk_ + 64 hex, 64 hex puro ou Base64 de 32 bytes). */
    public static function fromKey(string $keyString): self
    {
        return new self(self::parseKey($keyString));
    }

    /** Normaliza qualquer representação aceite para o formato canónico smsdbk_<64 hex>. */
    public static function formatKey(string $keyString): string
    {
        return self::KEY_PREFIX . bin2hex(self::parseKey($keyString));
    }

    /**
     * Valida estritamente e converte a chave textual nos 32 bytes binários.
     */
    public static function parseKey(string $keyString): string
    {
        $clean = trim($keyString);
        if ($clean === '') {
            throw new RuntimeException('A chave de encriptação da base de dados (db_key) está em falta.');
        }

        if (strncasecmp($clean, self::KEY_PREFIX, strlen(self::KEY_PREFIX)) === 0) {
            $hex = substr($clean, strlen(self::KEY_PREFIX));
            if (preg_match('/^[0-9a-fA-F]{64}$/', $hex) !== 1) {
                throw new RuntimeException(
                    'Chave db_key inválida: após o prefixo "' . self::KEY_PREFIX . '" são esperados exatamente 64 caracteres hexadecimais (256 bits).'
                );
            }
            $bin = hex2bin($hex);
            if ($bin === false || strlen($bin) !== 32) {
                throw new RuntimeException('Não foi possível descodificar a chave hexadecimal db_key.');
            }
            return $bin;
        }

        if (preg_match('/^[0-9a-fA-F]{64}$/', $clean) === 1) {
            $bin = hex2bin($clean);
            if ($bin !== false && strlen($bin) === 32) {
                return $bin;
            }
        }

        // Suporte adicional para chaves de 32 bytes codificadas em Base64 ou Base64URL.
        if (preg_match('/^[A-Za-z0-9+\/_=-]{43,44}$/', $clean) === 1) {
            $b64 = strtr($clean, '-_', '+/');
            $pad = strlen($b64) % 4;
            if ($pad > 0) {
                $b64 .= str_repeat('=', 4 - $pad);
            }
            $decoded = base64_decode($b64, true);
            if ($decoded !== false && strlen($decoded) === 32) {
                return $decoded;
            }
        }

        throw new RuntimeException(
            'Chave de encriptação AES-256 inválida. Utilize o formato "' . self::KEY_PREFIX . '" seguido de 64 caracteres hexadecimais (ou 32 bytes em hexadecimal/Base64).'
        );
    }

    public static function supportsGcm(): bool
    {
        static $supported = null;
        if ($supported === null) {
            $methods = array_map('strtolower', openssl_get_cipher_methods());
            $supported = in_array('aes-256-gcm', $methods, true);
        }
        return $supported;
    }

    public static function activeCipher(): string
    {
        return self::supportsGcm() ? 'AES-256-GCM' : 'AES-256-CBC + HMAC-SHA256';
    }

    public static function isEncrypted(?string $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }
        return str_starts_with($value, self::PREFIX_GCM) || str_starts_with($value, self::PREFIX_CBC);
    }

    /** Chave no formato canónico smsdbk_<64 hex>. */
    public function exportKey(): string
    {
        return self::KEY_PREFIX . bin2hex($this->masterKey);
    }

    /** Impressão digital pública de 16 caracteres hexadecimais (derivada via HKDF, não expõe a chave). */
    public function fingerprint(): string
    {
        return $this->fingerprint;
    }

    /**
     * Encripta um valor textual para armazenamento em coluna SQL.
     *
     * Idempotente: valores já encriptados (ENC1:/ENCC1:), null ou string vazia
     * são devolvidos sem dupla encriptação.
     */
    public function encrypt(?string $plaintext): ?string
    {
        if ($plaintext === null) {
            return null;
        }
        if ($plaintext === '') {
            return '';
        }
        if (self::isEncrypted($plaintext)) {
            return $plaintext;
        }

        if (self::supportsGcm()) {
            $iv = random_bytes(12);
            $tag = '';
            $ciphertext = openssl_encrypt(
                $plaintext,
                'aes-256-gcm',
                $this->fieldKey,
                OPENSSL_RAW_DATA,
                $iv,
                $tag,
                'ENC1',
                16
            );
            if ($ciphertext === false || strlen($tag) !== 16) {
                throw new RuntimeException('Falha ao encriptar campo da base de dados (AES-256-GCM).');
            }
            return self::PREFIX_GCM . base64_encode($iv . $tag . $ciphertext);
        }

        $encKey = hash_hkdf('sha256', $this->fieldKey, 32, 'cbc-enc');
        $macKey = hash_hkdf('sha256', $this->fieldKey, 32, 'cbc-mac');
        $iv = random_bytes(16);
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-cbc', $encKey, OPENSSL_RAW_DATA, $iv);
        if ($ciphertext === false) {
            throw new RuntimeException('Falha ao encriptar campo da base de dados (AES-256-CBC).');
        }
        $hmac = hash_hmac('sha256', 'ENCC1' . $iv . $ciphertext, $macKey, true);

        return self::PREFIX_CBC . base64_encode($iv . $hmac . $ciphertext);
    }

    /**
     * Autentica e desencripta um valor lido da base de dados.
     *
     * Valores legados em texto simples (sem prefixo ENC1:/ENCC1:) são devolvidos
     * tal como estão para permitir migração transparente sem interrupção.
     */
    public function decrypt(?string $stored): ?string
    {
        if ($stored === null) {
            return null;
        }
        if ($stored === '') {
            return '';
        }

        if (str_starts_with($stored, self::PREFIX_GCM)) {
            $raw = base64_decode(substr($stored, strlen(self::PREFIX_GCM)), true);
            if ($raw === false || strlen($raw) < 28) {
                throw new RuntimeException('Registo encriptado inválido ou truncado na base de dados.');
            }
            $iv = substr($raw, 0, 12);
            $tag = substr($raw, 12, 16);
            $ciphertext = substr($raw, 28);

            $plain = openssl_decrypt(
                $ciphertext,
                'aes-256-gcm',
                $this->fieldKey,
                OPENSSL_RAW_DATA,
                $iv,
                $tag,
                'ENC1'
            );
            if ($plain === false) {
                throw new RuntimeException(
                    'Não foi possível desencriptar os dados da base de dados (chave db_key incorreta ou registo adulterado).'
                );
            }
            return $plain;
        }

        if (str_starts_with($stored, self::PREFIX_CBC)) {
            $raw = base64_decode(substr($stored, strlen(self::PREFIX_CBC)), true);
            if ($raw === false || strlen($raw) < 48) {
                throw new RuntimeException('Registo encriptado inválido ou truncado na base de dados.');
            }
            $iv = substr($raw, 0, 16);
            $hmac = substr($raw, 16, 32);
            $ciphertext = substr($raw, 48);

            $encKey = hash_hkdf('sha256', $this->fieldKey, 32, 'cbc-enc');
            $macKey = hash_hkdf('sha256', $this->fieldKey, 32, 'cbc-mac');
            $expected = hash_hmac('sha256', 'ENCC1' . $iv . $ciphertext, $macKey, true);
            if (!hash_equals($expected, $hmac)) {
                throw new RuntimeException(
                    'Falha de integridade HMAC ao desencriptar a base de dados (chave db_key incorreta ou registo adulterado).'
                );
            }

            $plain = openssl_decrypt($ciphertext, 'aes-256-cbc', $encKey, OPENSSL_RAW_DATA, $iv);
            if ($plain === false) {
                throw new RuntimeException('Não foi possível desencriptar os dados da base de dados (AES-256-CBC).');
            }
            return $plain;
        }

        return $stored;
    }

    /**
     * Índice cego determinístico (HMAC-SHA256 de 64 caracteres hexadecimais)
     * para pesquisas exatas em colunas encriptadas (ex.: external_ref).
     */
    public function blindIndex(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $normalized = trim($value);
        if ($normalized === '') {
            return null;
        }
        return hash_hmac('sha256', $normalized, $this->blindKey);
    }

    /**
     * Encripta um ficheiro de backup comprimido (.smsbak) com a subchave de backup.
     *
     * Formato binário (AES-256-GCM):
     *   "SMSBAK1" (7 bytes) || fingerprint (16 hex ASCII) || IV (12 bytes) || Tag (16 bytes) || Ciphertext
     *   AAD = "SMSBAK1" || fingerprint
     */
    public function encryptBackupContainer(string $payload): string
    {
        if (self::supportsGcm()) {
            $header = self::BACKUP_MAGIC_GCM . $this->fingerprint;
            $iv = random_bytes(12);
            $tag = '';
            $ciphertext = openssl_encrypt(
                $payload,
                'aes-256-gcm',
                $this->backupKey,
                OPENSSL_RAW_DATA,
                $iv,
                $tag,
                $header,
                16
            );
            if ($ciphertext === false || strlen($tag) !== 16) {
                throw new RuntimeException('Falha ao encriptar o ficheiro de backup (AES-256-GCM).');
            }
            return $header . $iv . $tag . $ciphertext;
        }

        $header = self::BACKUP_MAGIC_CBC . $this->fingerprint;
        $encKey = hash_hkdf('sha256', $this->backupKey, 32, 'cbc-enc');
        $macKey = hash_hkdf('sha256', $this->backupKey, 32, 'cbc-mac');
        $iv = random_bytes(16);
        $ciphertext = openssl_encrypt($payload, 'aes-256-cbc', $encKey, OPENSSL_RAW_DATA, $iv);
        if ($ciphertext === false) {
            throw new RuntimeException('Falha ao encriptar o ficheiro de backup (AES-256-CBC).');
        }
        $hmac = hash_hmac('sha256', $header . $iv . $ciphertext, $macKey, true);

        return $header . $iv . $hmac . $ciphertext;
    }

    /**
     * Verifica a impressão digital da chave, autentica a etiqueta GCM/HMAC e
     * desencripta o conteúdo binário de um ficheiro .smsbak.
     */
    public function decryptBackupContainer(string $rawBytes): string
    {
        if (strlen($rawBytes) < 23) {
            throw new RuntimeException('Ficheiro de backup inválido ou adulterado.');
        }

        $magic = substr($rawBytes, 0, 7);
        if ($magic !== self::BACKUP_MAGIC_GCM && $magic !== self::BACKUP_MAGIC_CBC) {
            throw new RuntimeException('Ficheiro de backup inválido ou adulterado.');
        }

        $fileFp = strtolower(substr($rawBytes, 7, 16));
        if (preg_match('/^[0-9a-f]{16}$/', $fileFp) !== 1) {
            throw new RuntimeException('Ficheiro de backup inválido ou adulterado.');
        }

        if (!hash_equals($this->fingerprint, $fileFp)) {
            throw new RuntimeException('Chave de desencriptação incorreta para este backup.');
        }

        $header = substr($rawBytes, 0, 23);

        if ($magic === self::BACKUP_MAGIC_GCM) {
            if (strlen($rawBytes) < 51) {
                throw new RuntimeException('Ficheiro de backup inválido ou adulterado.');
            }
            $iv = substr($rawBytes, 23, 12);
            $tag = substr($rawBytes, 35, 16);
            $ciphertext = substr($rawBytes, 51);

            $plain = openssl_decrypt(
                $ciphertext,
                'aes-256-gcm',
                $this->backupKey,
                OPENSSL_RAW_DATA,
                $iv,
                $tag,
                $header
            );
            if ($plain === false) {
                throw new RuntimeException('Ficheiro de backup inválido ou adulterado.');
            }
            return $plain;
        }

        if (strlen($rawBytes) < 71) {
            throw new RuntimeException('Ficheiro de backup inválido ou adulterado.');
        }
        $iv = substr($rawBytes, 23, 16);
        $hmac = substr($rawBytes, 39, 32);
        $ciphertext = substr($rawBytes, 71);

        $encKey = hash_hkdf('sha256', $this->backupKey, 32, 'cbc-enc');
        $macKey = hash_hkdf('sha256', $this->backupKey, 32, 'cbc-mac');
        $expected = hash_hmac('sha256', $header . $iv . $ciphertext, $macKey, true);
        if (!hash_equals($expected, $hmac)) {
            throw new RuntimeException('Ficheiro de backup inválido ou adulterado.');
        }

        $plain = openssl_decrypt($ciphertext, 'aes-256-cbc', $encKey, OPENSSL_RAW_DATA, $iv);
        if ($plain === false) {
            throw new RuntimeException('Ficheiro de backup inválido ou adulterado.');
        }

        return $plain;
    }
}
