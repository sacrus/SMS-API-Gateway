<?php

declare(strict_types=1);

namespace SmsApi;

use RuntimeException;

/**
 * Exportação e restauro completo da base de dados do gateway (.smsbak).
 *
 * O formato .smsbak é agnóstico ao motor SQL (permite migrar de SQLite para
 * MySQL ou vice-versa) e totalmente encriptado em disco com AES-256-GCM:
 *
 *  1. Na exportação, os campos sensíveis são desencriptados em memória com a
 *     chave atual, serializados em JSON canónico, comprimidos com gzip e
 *     cifrados num único contentor autenticado AES-256-GCM ("SMSBAK1" +
 *     impressão digital de 16 hex + IV de 12 bytes + etiqueta GCM de 16 bytes).
 *  2. No restauro, o contentor é autenticado e desencriptado com a chave do
 *     backup e os registos são re-encriptados ao nível de campo com a chave de
 *     destino — suportando tanto restauro com a mesma chave como rotação de
 *     chave durante o restauro.
 */
final class Backup
{
    public const FORMAT_NAME = 'smsapi-gateway-backup';
    public const FORMAT_VERSION = 1;

    /** Tabelas exportadas e restauradas (na ordem segura de inserção). */
    private const TABLES = [
        'devices',
        'queue_keys',
        'sms_queue',
        'nonces',
        'api_log',
        'admin_users',
        'password_resets',
    ];

    /** Tabelas com chave primária inteira auto-incrementada. */
    private const SEQUENCE_TABLES = [
        'devices',
        'queue_keys',
        'sms_queue',
        'api_log',
        'admin_users',
        'password_resets',
    ];

    /**
     * Gera o conteúdo binário encriptado (.smsbak) com todas as tabelas do gateway.
     *
     * @param array<string,mixed> $meta metadados opcionais (ex.: motivo do backup)
     */
    public static function export(Database $db, Crypto $crypto, array $meta = []): string
    {
        $db->migrate($crypto);

        $devices = array_map(static function (array $row) use ($crypto): array {
            if (array_key_exists('notes', $row) && $row['notes'] !== null) {
                $row['notes'] = $crypto->decrypt((string) $row['notes']);
            }
            return $row;
        }, $db->all('SELECT * FROM devices ORDER BY id ASC'));

        $queueKeys = $db->all('SELECT * FROM queue_keys ORDER BY id ASC');

        $smsQueue = array_map(static function (array $row) use ($crypto): array {
            $row['phone'] = (string) $crypto->decrypt((string) ($row['phone'] ?? ''));
            $row['body'] = (string) $crypto->decrypt((string) ($row['body'] ?? ''));
            $row['last_error'] = isset($row['last_error']) && $row['last_error'] !== null
                ? $crypto->decrypt((string) $row['last_error'])
                : null;
            $row['external_ref'] = isset($row['external_ref']) && $row['external_ref'] !== null
                ? $crypto->decrypt((string) $row['external_ref'])
                : null;
            unset($row['external_ref_hash']);
            return $row;
        }, $db->all('SELECT * FROM sms_queue ORDER BY id ASC'));

        $nonces = $db->all('SELECT * FROM nonces ORDER BY created_at ASC, nonce ASC');
        $apiLog = $db->all('SELECT * FROM api_log ORDER BY id ASC');

        $adminUsers = array_map(static function (array $row) use ($crypto): array {
            $row['display_name'] = (string) $crypto->decrypt((string) ($row['display_name'] ?? ''));
            $row['email'] = isset($row['email']) && $row['email'] !== null
                ? $crypto->decrypt((string) $row['email'])
                : null;
            $row['phone'] = isset($row['phone']) && $row['phone'] !== null
                ? $crypto->decrypt((string) $row['phone'])
                : null;
            return $row;
        }, $db->all('SELECT * FROM admin_users ORDER BY id ASC'));

        $passwordResets = $db->all('SELECT * FROM password_resets ORDER BY id ASC');

        $structure = [
            'format' => self::FORMAT_NAME,
            'format_version' => self::FORMAT_VERSION,
            'gateway_version' => defined('SMSAPI_VERSION') ? SMSAPI_VERSION : '1.0.0',
            'exported_at' => gmdate('c'),
            'source_driver' => $db->driver,
            'key_fingerprint' => $crypto->fingerprint(),
            'meta' => $meta,
            'tables' => [
                'devices' => $devices,
                'queue_keys' => $queueKeys,
                'sms_queue' => $smsQueue,
                'nonces' => $nonces,
                'api_log' => $apiLog,
                'admin_users' => $adminUsers,
                'password_resets' => $passwordResets,
            ],
        ];

        $json = json_encode($structure, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $compressed = function_exists('gzencode') ? gzencode($json, 6) : false;
        if ($compressed === false) {
            throw new RuntimeException('Não foi possível comprimir o ficheiro de backup (extensão zlib indisponível).');
        }

        return $crypto->encryptBackupContainer($compressed);
    }

    /**
     * Desencripta e valida integralmente a estrutura de um ficheiro .smsbak sem tocar na base de dados.
     *
     * @return array{
     *   format:string,
     *   format_version:int,
     *   gateway_version:string,
     *   exported_at:string,
     *   source_driver:string,
     *   key_fingerprint:string,
     *   tables:array<string,list<array<string,mixed>>>,
     *   counts:array<string,int>
     * }
     */
    public static function decryptAndValidate(string $rawBytes, Crypto $backupCrypto): array
    {
        if ($rawBytes === '') {
            throw new RuntimeException('O ficheiro de backup está vazio.');
        }

        $compressed = $backupCrypto->decryptBackupContainer($rawBytes);

        if (!function_exists('gzdecode')) {
            throw new RuntimeException('A extensão zlib é necessária para descomprimir ficheiros .smsbak.');
        }
        $json = @gzdecode($compressed);
        if ($json === false || $json === '') {
            throw new RuntimeException('Ficheiro de backup inválido ou adulterado.');
        }

        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Ficheiro de backup inválido: conteúdo JSON malformado.');
        }

        if (($decoded['format'] ?? '') !== self::FORMAT_NAME) {
            throw new RuntimeException('Este ficheiro não é um backup válido do SMSAPI Gateway.');
        }

        $version = (int) ($decoded['format_version'] ?? 0);
        if ($version < 1 || $version > self::FORMAT_VERSION) {
            throw new RuntimeException("Versão de formato de backup não suportada ({$version}).");
        }

        if (!isset($decoded['tables']) || !is_array($decoded['tables'])) {
            throw new RuntimeException('Estrutura de tabelas em falta no ficheiro de backup.');
        }

        $requiredColumns = [
            'devices' => ['id', 'token_hash', 'created_at'],
            'queue_keys' => ['id', 'key_hash', 'created_at'],
            'sms_queue' => ['id', 'phone', 'body', 'status', 'created_at'],
            'nonces' => ['nonce', 'created_at'],
            'api_log' => ['id', 'created_at', 'endpoint'],
            'admin_users' => ['id', 'username', 'password_hash', 'created_at'],
            'password_resets' => ['id', 'user_id', 'channel', 'code_hash', 'expires_at', 'created_at'],
        ];

        $normalizedTables = [];
        $counts = [];

        foreach (self::TABLES as $table) {
            $rows = $decoded['tables'][$table] ?? [];
            if (!is_array($rows) || !array_is_list($rows)) {
                throw new RuntimeException("Tabela '{$table}' inválida no ficheiro de backup.");
            }
            foreach ($rows as $idx => $row) {
                if (!is_array($row)) {
                    throw new RuntimeException("Registo #{$idx} inválido na tabela '{$table}' do backup.");
                }
                foreach ($requiredColumns[$table] as $col) {
                    if (!array_key_exists($col, $row)) {
                        throw new RuntimeException("Coluna obrigatória '{$col}' em falta na tabela '{$table}' do backup.");
                    }
                }
            }
            $normalizedTables[$table] = $rows;
            $counts[$table] = count($rows);
        }

        return [
            'format' => self::FORMAT_NAME,
            'format_version' => $version,
            'gateway_version' => (string) ($decoded['gateway_version'] ?? ''),
            'exported_at' => (string) ($decoded['exported_at'] ?? ''),
            'source_driver' => (string) ($decoded['source_driver'] ?? ''),
            'key_fingerprint' => (string) ($decoded['key_fingerprint'] ?? ''),
            'tables' => $normalizedTables,
            'counts' => $counts,
        ];
    }

    /**
     * Guarda uma cópia de segurança preventiva em storage/ antes de um restauro destrutivo.
     *
     * @return string nome do ficheiro criado (ex.: pre-restore-20261228-170000.smsbak)
     */
    public static function saveSafetyBackup(Database $db, Crypto $crypto, string $storageDir): string
    {
        if (!is_dir($storageDir) && !mkdir($storageDir, 0775, true) && !is_dir($storageDir)) {
            throw new RuntimeException("Não foi possível criar a pasta de armazenamento para o backup preventivo: {$storageDir}");
        }

        $bytes = self::export($db, $crypto, ['reason' => 'pre-restore']);
        $filename = 'pre-restore-' . date('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6) . '.smsbak';
        $fullPath = rtrim($storageDir, '/\\') . DIRECTORY_SEPARATOR . $filename;

        if (file_put_contents($fullPath, $bytes, LOCK_EX) === false) {
            throw new RuntimeException('Não foi possível gravar a cópia de segurança preventiva antes do restauro.');
        }
        @chmod($fullPath, 0640);

        return $filename;
    }

    /**
     * Restaura um ficheiro .smsbak para a base de dados indicada, encriptando os
     * campos sensíveis com $targetCrypto.
     *
     * @return array{counts:array<string,int>, exported_at:string, source_driver:string}
     */
    public static function restore(
        Database $db,
        Crypto $targetCrypto,
        string $rawBytes,
        ?string $backupKeyString = null
    ): array {
        $backupCrypto = ($backupKeyString !== null && trim($backupKeyString) !== '')
            ? Crypto::fromKey($backupKeyString)
            : $targetCrypto;

        // 1. Validar e desencriptar tudo ANTES de tocar na base de dados atual.
        $validated = self::decryptAndValidate($rawBytes, $backupCrypto);
        $tables = $validated['tables'];

        // 2. Garantir esquema atualizado ANTES da transação (DDL faz auto-commit em MySQL).
        $db->migrate($targetCrypto);

        // 3. Substituir dados atomicamente dentro de uma transação.
        $db->transaction(static function (Database $tx) use ($tables, $targetCrypto, $backupCrypto): void {
            // Ordem inversa para respeitar relações lógicas / chaves estrangeiras.
            foreach (array_reverse(self::TABLES) as $table) {
                $tx->exec("DELETE FROM {$table}");
            }

            foreach ($tables['devices'] as $row) {
                $notes = isset($row['notes']) && $row['notes'] !== null
                    ? $backupCrypto->decrypt((string) $row['notes'])
                    : null;

                $tx->run(
                    'INSERT INTO devices
                        (id, token_hash, token_prefix, device_name, manufacturer, model, os_version,
                         app_version, install_id_hash, sim_label, is_active, notes, created_at, last_seen_at, last_ip)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        (int) $row['id'],
                        (string) $row['token_hash'],
                        (string) ($row['token_prefix'] ?? ''),
                        (string) ($row['device_name'] ?? ''),
                        (string) ($row['manufacturer'] ?? ''),
                        (string) ($row['model'] ?? ''),
                        (string) ($row['os_version'] ?? ''),
                        (string) ($row['app_version'] ?? ''),
                        $row['install_id_hash'] ?? null,
                        $row['sim_label'] ?? null,
                        (int) ($row['is_active'] ?? 1),
                        $targetCrypto->encrypt($notes),
                        (int) $row['created_at'],
                        isset($row['last_seen_at']) && $row['last_seen_at'] !== null ? (int) $row['last_seen_at'] : null,
                        $row['last_ip'] ?? null,
                    ]
                );
            }

            foreach ($tables['queue_keys'] as $row) {
                $tx->run(
                    'INSERT INTO queue_keys
                        (id, name, key_hash, key_prefix, ip_allowlist, rate_per_min, max_per_day,
                         wait_seconds, is_active, total_sent, created_at, last_used_at, last_used_ip)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        (int) $row['id'],
                        (string) ($row['name'] ?? ''),
                        (string) $row['key_hash'],
                        (string) ($row['key_prefix'] ?? ''),
                        $row['ip_allowlist'] ?? null,
                        (int) ($row['rate_per_min'] ?? 60),
                        (int) ($row['max_per_day'] ?? 0),
                        (int) ($row['wait_seconds'] ?? 0),
                        (int) ($row['is_active'] ?? 1),
                        (int) ($row['total_sent'] ?? 0),
                        (int) $row['created_at'],
                        isset($row['last_used_at']) && $row['last_used_at'] !== null ? (int) $row['last_used_at'] : null,
                        $row['last_used_ip'] ?? null,
                    ]
                );
            }

            foreach ($tables['sms_queue'] as $row) {
                $plainPhone = (string) $backupCrypto->decrypt((string) $row['phone']);
                $plainBody = (string) $backupCrypto->decrypt((string) $row['body']);
                $plainError = isset($row['last_error']) && $row['last_error'] !== null
                    ? $backupCrypto->decrypt((string) $row['last_error'])
                    : null;
                $plainRef = isset($row['external_ref']) && $row['external_ref'] !== null
                    ? $backupCrypto->decrypt((string) $row['external_ref'])
                    : null;
                if ($plainRef !== null && trim($plainRef) === '') {
                    $plainRef = null;
                }

                $tx->run(
                    'INSERT INTO sms_queue
                        (id, device_id, phone, body, status, attempts, max_attempts, claimed_at, claimed_by,
                         created_at, sent_at, last_error, external_ref, external_ref_hash, encoding, segments, queue_key_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        (int) $row['id'],
                        isset($row['device_id']) && $row['device_id'] !== null ? (int) $row['device_id'] : null,
                        (string) $targetCrypto->encrypt($plainPhone),
                        (string) $targetCrypto->encrypt($plainBody),
                        (string) ($row['status'] ?? Queue::STATUS_PENDING),
                        (int) ($row['attempts'] ?? 0),
                        (int) ($row['max_attempts'] ?? 3),
                        isset($row['claimed_at']) && $row['claimed_at'] !== null ? (int) $row['claimed_at'] : null,
                        isset($row['claimed_by']) && $row['claimed_by'] !== null ? (int) $row['claimed_by'] : null,
                        (int) $row['created_at'],
                        isset($row['sent_at']) && $row['sent_at'] !== null ? (int) $row['sent_at'] : null,
                        $targetCrypto->encrypt($plainError),
                        $targetCrypto->encrypt($plainRef),
                        $targetCrypto->blindIndex($plainRef),
                        (string) ($row['encoding'] ?? 'gsm7'),
                        (int) ($row['segments'] ?? 1),
                        isset($row['queue_key_id']) && $row['queue_key_id'] !== null ? (int) $row['queue_key_id'] : null,
                    ]
                );
            }

            foreach ($tables['nonces'] as $row) {
                $tx->run(
                    'INSERT INTO nonces (nonce, created_at) VALUES (?, ?)',
                    [(string) $row['nonce'], (int) $row['created_at']]
                );
            }

            foreach ($tables['api_log'] as $row) {
                $tx->run(
                    'INSERT INTO api_log (id, created_at, endpoint, device_id, ip, code, message, key_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        (int) $row['id'],
                        (int) $row['created_at'],
                        (string) ($row['endpoint'] ?? ''),
                        isset($row['device_id']) && $row['device_id'] !== null ? (int) $row['device_id'] : null,
                        (string) ($row['ip'] ?? ''),
                        (int) ($row['code'] ?? 0),
                        $row['message'] ?? null,
                        isset($row['key_id']) && $row['key_id'] !== null ? (int) $row['key_id'] : null,
                    ]
                );
            }

            foreach ($tables['admin_users'] as $row) {
                $plainDisplay = (string) $backupCrypto->decrypt((string) ($row['display_name'] ?? $row['username']));
                $plainEmail = isset($row['email']) && $row['email'] !== null && (string) $row['email'] !== ''
                    ? $backupCrypto->decrypt((string) $row['email'])
                    : null;
                $plainPhone = isset($row['phone']) && $row['phone'] !== null && (string) $row['phone'] !== ''
                    ? $backupCrypto->decrypt((string) $row['phone'])
                    : null;

                $tx->run(
                    'INSERT INTO admin_users
                        (id, username, password_hash, display_name, email, phone, is_active,
                         failed_attempts, locked_until, last_login_at, last_login_ip, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        (int) $row['id'],
                        (string) $row['username'],
                        (string) $row['password_hash'],
                        (string) $targetCrypto->encrypt($plainDisplay !== '' ? $plainDisplay : (string) $row['username']),
                        $targetCrypto->encrypt($plainEmail),
                        $targetCrypto->encrypt($plainPhone),
                        (int) ($row['is_active'] ?? 1),
                        (int) ($row['failed_attempts'] ?? 0),
                        isset($row['locked_until']) && $row['locked_until'] !== null ? (int) $row['locked_until'] : null,
                        isset($row['last_login_at']) && $row['last_login_at'] !== null ? (int) $row['last_login_at'] : null,
                        $row['last_login_ip'] ?? null,
                        (int) $row['created_at'],
                    ]
                );
            }

            foreach ($tables['password_resets'] as $row) {
                $tx->run(
                    'INSERT INTO password_resets
                        (id, user_id, channel, code_hash, expires_at, used_at, attempts, created_at, ip)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        (int) $row['id'],
                        (int) $row['user_id'],
                        (string) $row['channel'],
                        (string) $row['code_hash'],
                        (int) $row['expires_at'],
                        isset($row['used_at']) && $row['used_at'] !== null ? (int) $row['used_at'] : null,
                        (int) ($row['attempts'] ?? 0),
                        (int) $row['created_at'],
                        $row['ip'] ?? null,
                    ]
                );
            }
        });

        // 4. Ajustar contadores de auto-incremento para MAX(id) + 1 (fora da transação).
        self::resetSequences($db);

        return [
            'counts' => $validated['counts'],
            'exported_at' => $validated['exported_at'],
            'source_driver' => $validated['source_driver'],
        ];
    }

    /**
     * Valida um ficheiro recebido via $_FILES e devolve os bytes brutos.
     *
     * @param array<string,mixed>|null $upload
     */
    public static function readUploadedBytes(?array $upload, int $maxBytes = 67108864): string
    {
        if ($upload === null || !isset($upload['error'])) {
            throw new RuntimeException('Selecione um ficheiro de backup (.smsbak).');
        }

        $err = (int) $upload['error'];
        if ($err !== UPLOAD_ERR_OK) {
            $msg = match ($err) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'O ficheiro de backup excede o limite de tamanho permitido pelo servidor PHP.',
                UPLOAD_ERR_PARTIAL => 'O envio do ficheiro de backup ficou incompleto. Tente novamente.',
                UPLOAD_ERR_NO_FILE => 'Selecione um ficheiro de backup (.smsbak).',
                default => 'Falha no carregamento do ficheiro de backup (código ' . $err . ').',
            };
            throw new RuntimeException($msg);
        }

        $tmpName = (string) ($upload['tmp_name'] ?? '');
        if ($tmpName === '' || !is_file($tmpName)) {
            throw new RuntimeException('O ficheiro temporário do backup não foi encontrado.');
        }

        $size = filesize($tmpName);
        if ($size === false || $size <= 0) {
            throw new RuntimeException('O ficheiro de backup está vazio.');
        }
        if ($size > $maxBytes) {
            throw new RuntimeException('O ficheiro de backup excede o tamanho máximo suportado (64 MB).');
        }

        $bytes = file_get_contents($tmpName);
        if ($bytes === false || $bytes === '') {
            throw new RuntimeException('Não foi possível ler o ficheiro de backup enviado.');
        }

        return $bytes;
    }

    private static function resetSequences(Database $db): void
    {
        if ($db->driver === 'sqlite') {
            $hasSeq = (int) ($db->value(
                "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_sequence'"
            ) ?? 0) > 0;
            if (!$hasSeq) {
                return;
            }
            foreach (self::SEQUENCE_TABLES as $table) {
                $maxId = (int) ($db->value("SELECT COALESCE(MAX(id), 0) FROM {$table}") ?? 0);
                $db->run('DELETE FROM sqlite_sequence WHERE name = ?', [$table]);
                if ($maxId > 0) {
                    $db->run('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', [$table, $maxId]);
                }
            }
            return;
        }

        foreach (self::SEQUENCE_TABLES as $table) {
            $next = ((int) ($db->value("SELECT COALESCE(MAX(id), 0) FROM {$table}") ?? 0)) + 1;
            $db->exec("ALTER TABLE {$table} AUTO_INCREMENT = {$next}");
        }
    }
}
