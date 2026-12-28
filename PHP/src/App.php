<?php

declare(strict_types=1);

namespace SmsApi;

/**
 * Lazily-built container so every entry point shares the same config,
 * database connection, encryption engine and queue instance.
 */
final class App
{
    private static ?array $config = null;
    private static ?Database $db = null;
    private static ?Crypto $crypto = null;
    private static ?string $cryptoKeySource = null;
    private static ?Database $servicesDb = null;
    private static ?Queue $queue = null;
    private static ?Auth $auth = null;
    private static ?QueueKeys $queueKeys = null;
    private static ?Users $users = null;
    private static ?Mailer $mailer = null;

    public static function reset(): void
    {
        self::$config = null;
        self::$db = null;
        self::$crypto = null;
        self::$cryptoKeySource = null;
        self::$servicesDb = null;
        self::$queue = null;
        self::$auth = null;
        self::$queueKeys = null;
        self::$users = null;
        self::$mailer = null;
    }

    public static function config(): array
    {
        if (self::$config === null) {
            $config = Config::load();
            if ($config === null) {
                throw new \RuntimeException('config.php em falta. Execute install.php para instalar o gateway.');
            }
            if (empty($config['db_key']) || !is_string($config['db_key'])) {
                $config = self::upgradeMissingDbKey($config);
            }
            date_default_timezone_set((string) ($config['timezone'] ?? 'Europe/Lisbon'));
            self::$config = $config;
        } elseif (empty(self::$config['db_key']) || !is_string(self::$config['db_key'])) {
            self::$config['db_key'] = Crypto::generateKey();
        }
        return self::$config;
    }

    /**
     * Migração automática para instalações anteriores sem db_key no config.php.
     *
     * Usa bloqueio exclusivo em disco para que dois pedidos simultâneos nunca
     * gerem duas chaves diferentes na transição.
     */
    private static function upgradeMissingDbKey(array $loaded): array
    {
        $configPath = Config::path();
        $lockPath = $configPath . '.keylock';
        $lockHandle = @fopen($lockPath, 'c+');

        try {
            if ($lockHandle !== false) {
                @flock($lockHandle, LOCK_EX);
            }

            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($configPath, true);
            }
            $fresh = Config::load();
            if (is_array($fresh) && !empty($fresh['db_key']) && is_string($fresh['db_key'])) {
                return $fresh;
            }

            $base = is_array($fresh) ? $fresh : $loaded;
            $base['db_key'] = Crypto::generateKey();
            if (!isset($base['app']) || !is_array($base['app'])) {
                $base['app'] = [];
            }
            $base['app']['db_key_autogen_notice'] = true;
            $base['app']['db_key_generated_at'] = date('c');

            Installer::write($base, false);
            return $base;
        } finally {
            if ($lockHandle !== false) {
                @flock($lockHandle, LOCK_UN);
                @fclose($lockHandle);
                @unlink($lockPath);
            }
        }
    }

    public static function isInstalled(): bool
    {
        return Config::exists();
    }

    public static function crypto(): Crypto
    {
        $key = (string) (self::config()['db_key'] ?? '');
        if (self::$crypto === null || self::$cryptoKeySource !== $key) {
            self::$crypto = Crypto::fromKey($key);
            self::$cryptoKeySource = $key;
        }
        return self::$crypto;
    }

    /**
     * Obtém a instância de Crypto se o gateway já estiver configurado, ou null
     * em testes isolados que instanciem serviços sem config.php.
     */
    public static function tryCrypto(): ?Crypto
    {
        try {
            if (self::$config !== null && !empty(self::$config['db_key'])) {
                return self::crypto();
            }
            if (!Config::exists()) {
                return null;
            }
            $loaded = Config::load();
            if (!is_array($loaded)) {
                return null;
            }
            if (empty($loaded['db_key'])) {
                return self::crypto();
            }
            return Crypto::fromKey((string) $loaded['db_key']);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function db(): Database
    {
        if (self::$db === null) {
            self::$db = Database::connect(self::config()['db'], self::crypto());
        }
        return self::$db;
    }

    private static function syncServicesDb(): Database
    {
        $db = self::db();
        if (self::$servicesDb !== $db) {
            self::$servicesDb = $db;
            self::$queue = null;
            self::$auth = null;
            self::$queueKeys = null;
            self::$users = null;
        }
        return $db;
    }

    public static function queue(): Queue
    {
        $db = self::syncServicesDb();
        return self::$queue ??= new Queue($db, self::config(), self::crypto());
    }

    public static function auth(): Auth
    {
        $db = self::syncServicesDb();
        return self::$auth ??= new Auth($db, self::config(), self::crypto());
    }

    public static function queueKeys(): QueueKeys
    {
        $db = self::syncServicesDb();
        return self::$queueKeys ??= new QueueKeys($db, self::config());
    }

    public static function users(): Users
    {
        $db = self::syncServicesDb();
        return self::$users ??= new Users($db, self::crypto());
    }

    public static function mailer(): Mailer
    {
        return self::$mailer ??= new Mailer(self::config());
    }

    /**
     * Desencripta campos sensíveis de uma linha da tabela devices.
     *
     * @param array<string,mixed> $device
     * @return array<string,mixed>
     */
    public static function decryptDevice(array $device, ?Crypto $crypto = null): array
    {
        $engine = $crypto ?? self::tryCrypto();
        if ($engine !== null && isset($device['notes']) && $device['notes'] !== null) {
            $device['notes'] = $engine->decrypt((string) $device['notes']);
        }
        return $device;
    }

    /**
     * Cria a primeira conta a partir do config.php, se ainda não existir nenhuma.
     *
     * Corre a cada utilização: é o que permite a uma instalação anterior, com
     * um único administrador no config.php, continuar a funcionar sem ser
     * reinstalada.
     */
    public static function ensureUsers(): Users
    {
        $users = self::users();
        $users->ensureBootstrap(self::config());
        return $users;
    }

    public static function setting(string $key, mixed $default = null): mixed
    {
        return self::config()['settings'][$key] ?? $default;
    }

    /**
     * @param int|null $keyId which external integration made the request, so
     *        the per-key rate limit can count it
     */
    public static function logRequest(
        string $endpoint,
        ?int $deviceId,
        string $ip,
        int $code,
        ?string $message = null,
        ?int $keyId = null
    ): void {
        try {
            self::db()->run(
                'INSERT INTO api_log (created_at, endpoint, device_id, ip, code, message, key_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                [
                    time(),
                    substr($endpoint, 0, 40),
                    $deviceId,
                    $ip,
                    $code,
                    $message === null ? null : substr($message, 0, 255),
                    $keyId,
                ]
            );
        } catch (\Throwable) {
            // Logging must never break the request.
        }
    }
}
