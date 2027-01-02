<?php

declare(strict_types=1);

namespace SmsApi;

use PDO;
use PDOException;

/**
 * All installation logic, shared by the browser wizard (install.php) and the
 * command line installer (tests/install-cli.php). Keeping it in one place means
 * both paths validate and persist exactly the same configuration.
 */
final class Installer
{
    /**
     * @return list<array{label:string, value:string, ok:bool, fatal:bool}>
     */
    public static function requirements(string $root): array
    {
        $storage = $root . '/storage';
        $storageWritable = is_dir($storage) && is_writable($storage);
        $drivers = class_exists('PDO') ? PDO::getAvailableDrivers() : [];

        return [
            [
                'label' => 'PHP 8.1 ou superior',
                'value' => PHP_VERSION,
                'ok' => version_compare(PHP_VERSION, '8.1.0', '>='),
                'fatal' => true,
            ],
            [
                'label' => 'Extensão mbstring',
                'value' => extension_loaded('mbstring') ? 'carregada' : 'em falta',
                'ok' => extension_loaded('mbstring'),
                'fatal' => true,
            ],
            [
                'label' => 'Extensão OpenSSL (AES-256)',
                'value' => extension_loaded('openssl') ? ('carregada · ' . Crypto::activeCipher()) : 'em falta',
                'ok' => extension_loaded('openssl'),
                'fatal' => true,
            ],
            [
                'label' => 'Extensão PDO',
                'value' => extension_loaded('pdo') ? 'carregada' : 'em falta',
                'ok' => extension_loaded('pdo'),
                'fatal' => true,
            ],
            [
                'label' => 'Driver PDO SQLite',
                'value' => in_array('sqlite', $drivers, true) ? 'disponível' : 'em falta',
                'ok' => in_array('sqlite', $drivers, true),
                'fatal' => false,
            ],
            [
                'label' => 'Driver PDO MySQL',
                'value' => in_array('mysql', $drivers, true) ? 'disponível' : 'em falta',
                'ok' => in_array('mysql', $drivers, true),
                'fatal' => false,
            ],
            [
                'label' => 'Pasta storage/ gravável',
                'value' => $storageWritable ? 'sim' : 'não',
                'ok' => $storageWritable,
                'fatal' => true,
            ],
            [
                'label' => 'Raiz do gateway gravável',
                'value' => is_writable($root) ? 'sim' : 'não',
                'ok' => is_writable($root),
                'fatal' => true,
            ],
            [
                'label' => 'config.php já existe',
                'value' => Config::exists() ? 'sim (será substituído)' : 'não',
                'ok' => true,
                'fatal' => false,
            ],
        ];
    }

    /**
     * A pasta de dados está acessível pela web?
     *
     * O ficheiro SQLite tem dentro os hashes das palavras-passe, a chave da
     * API, os números de telefone e o texto das mensagens. Se alguém o
     * conseguir descarregar, o sistema está perdido — não há nada a fazer do
     * lado do PHP, porque quem serve o ficheiro é o servidor web, não nós.
     *
     * Esta verificação é feita sem rede e sem pedido ao próprio site, por duas
     * razões. Primeiro, o PHP não sabe se o .htaccess está a ser respeitado:
     * em Apache com AllowOverride None o ficheiro é servido na mesma, e um
     * pedido de teste dariia uma falsa segurança. Segundo, pedir o ficheiro ao
     * próprio servidor a partir de um pedido que ele está a atender trava o
     * pedido até ao timeout em servidores de um só processo, e ainda dava a
     * quem_controls o Host a escolher o endereço do pedido.
     *
     * Decide-se pela configuração visível: o ficheiro está dentro da pasta
     * pública, existe um .htaccess que nega o acesso e o servidor é Apache?
     *
     * `exposed` true é nunca um palpite: só acontece quando se vê que o ficheiro
     * está na pasta pública e não há nada que o negue. O caso Apache com
     * .htaccess devolve `exposed` false mas `unconfirmed` true, porque o PHP não
     * lê o AllowOverride e não quer dar um falso silêncio justamente onde o
     * ficheiro costuma estar exposto.
     *
     * @return array{checked:bool, exposed:bool, unconfirmed:bool, url:string, note:?string}
     */
    public static function storageExposed(string $root, array $dbConfig, ?string $baseUrl = null): array
    {
        $result = [
            'checked' => false,
            'exposed' => false,
            'unconfirmed' => false,
            'url' => '',
            'note' => null,
        ];

        if (($dbConfig['driver'] ?? '') !== 'sqlite') {
            // Em MySQL o ficheiro não está na pasta pública.
            return $result;
        }

        $path = (string) ($dbConfig['sqlite_path'] ?? '');
        if ($path === '') {
            return $result;
        }

        // O caminho pode estar guardado como relativo ao gateway. Resolve-se
        // contra a pasta do gateway, que é como a aplicação o abre quando o
        // servidor web executa o pedido — resolver contra o directório de
        // trabalho daria um caminho diferente.
        if (!self::isAbsolutePath($path)) {
            $path = rtrim(str_replace('\\', '/', $root), '/') . '/' . ltrim(str_replace('\\', '/', $path), '/');
        }

        $real = realpath($path);
        if ($real === false || !is_file($real)) {
            return $result;
        }
        $path = $real;

        $rel = self::relativeToRoot($path, $root);
        if ($rel === null) {
            $result['note'] = 'O ficheiro da base de dados está fora da pasta do gateway.';
            return $result;
        }

        // O endereço só serve para mostrar ao administrador qual é o caminho
        // perigoso. Não é pedido a ninguém: vem da configuração, nunca do exterior.
        if ($baseUrl !== null && $baseUrl !== '') {
            $result['url'] = rtrim($baseUrl, '/') . '/' . str_replace('\\', '/', $rel);
        }

        $pasta = dirname($path);
        $temHtaccess = self::htaccessNegaAcesso($pasta, $root);
        $servidor = (string) ($_SERVER['SERVER_SOFTWARE'] ?? '');
        $apache = $servidor !== '' && preg_match('#apache#i', $servidor) === 1;

        $result['checked'] = true;
        $relLimpo = str_replace('\\', '/', $rel);

        if (!$apache) {
            // Sem Apache não há .htaccess que valha. Nginx, LiteSpeed e o
            // servidor embutido do PHP sirve o ficheiro se o pedirem.
            $result['exposed'] = true;
            $result['note'] = sprintf(
                'O ficheiro %s está dentro da pasta pública e o servidor (%s) não é Apache: '
                . 'o .htaccess não é lido e o ficheiro fica disponível para download.',
                $relLimpo,
                $servidor !== '' ? $servidor : 'desconhecido'
            );
            return $result;
        }

        if (!$temHtaccess) {
            $result['exposed'] = true;
            $result['note'] = sprintf(
                'O ficheiro %s está dentro da pasta pública e a pasta não tem .htaccess a negar o acesso.',
                $relLimpo
            );
            return $result;
        }

        // O .htaccess existe, mas o PHP não tem forma de saber se o AllowOverride
        // está ligado. Em alojamento partilhado é frequente não estar, e aí o
        // ficheiro é servido na mesma. Não se pode chamar isto "protegido":
        // diz-se que não se consegue confirmar, para não haver um falso silêncio
        // justo no caso em que o ficheiro está mesmo exposto.
        $result['exposed'] = false;
        $result['unconfirmed'] = true;
        $result['note'] = sprintf(
            'O servidor é Apache e %s tem um .htaccess a negar o acesso, mas o PHP não consegue '
            . 'ver se o AllowOverride está ligado — em alojamento partilhado muitas vezes não está. '
            . 'Abre %s numa janela anónima: tem de dar 403 ou 404. Se der 200 e descarregar, '
            . 'mete o ficheiro fora da pasta web.',
            $relLimpo,
            $result['url'] !== '' ? $result['url'] : $relLimpo
        );

        return $result;
    }

    /**
     * A pasta tem um .htaccess que nega o acesso a quem não é o servidor?
     *
     * Vale tanto para o "Require all denied" do Apache 2.4 como para o
     * "Deny from all" do 2.2, com as duas directivas de AllowOverride.
     */
    /**
     * A pasta tem um .htaccess que nega o acesso a quem não é o servidor?
     *
     * Vale tanto para o "Require all denied" do Apache 2.4 como para o
     * "Deny from all" do 2.2.
     *
     * Sobe-se até à raiz do gateway: um "Require all denied" numa pasta vale
     * para tudo o que está dentro dela. O que não conta é o `.htaccess` da
     * gateway, porque o deny que lá está está dentro de um <FilesMatch> e
     * apenas abrange os ficheiros nomeados — proteger um subdirectório com ele
     * seria dar como seguro um ficheiro que ninguém está a proteger.
     */
    private static function htaccessNegaAcesso(string $pasta, string $root): bool
    {
        $pasta = rtrim(str_replace('\\', '/', (string) realpath($pasta)), '/');
        $root = rtrim(str_replace('\\', '/', (string) realpath($root)), '/');

        if ($pasta === '' || $root === '') {
            return false;
        }

        // Não se olha para o .htaccess da raiz do gateway: o deny que lá está está
        // dentro de um <FilesMatch> e só abrange os ficheiros nomeados. Um
        // ficheiro da storage/ que não esteja nessa lista não fica protegido
        // por ele, e dar como seguro seria um falso negativo.
        while ($pasta !== $root && str_starts_with($pasta . '/', $root . '/')) {
            $ficheiro = $pasta . '/.htaccess';
            if (is_file($ficheiro)) {
                $conteudo = (string) @file_get_contents($ficheiro);
                if (preg_match('#^\s*Require\s+all\s+denied#im', $conteudo) === 1
                    || preg_match('#^\s*Deny\s+from\s+all#im', $conteudo) === 1) {
                    return true;
                }
            }
            $pasta = dirname($pasta);
        }

        return false;
    }

    private static function isAbsolutePath(string $path): bool
    {
        $path = str_replace('\\', '/', $path);
        return str_starts_with($path, '/')
            || (bool) preg_match('#^[A-Za-z]:/#', $path);
    }

    private static function relativeToRoot(string $path, string $root): ?string
    {
        $path = str_replace('\\', '/', (string) realpath($path));
        $root = rtrim(str_replace('\\', '/', (string) realpath($root)), '/');

        if ($path === '' || $root === '') {
            return null;
        }

        return str_starts_with($path, $root . '/') ? substr($path, strlen($root) + 1) : null;
    }

    public static function blockers(string $root): array
    {
        return array_values(array_filter(
            self::requirements($root),
            static fn (array $r): bool => !$r['ok'] && $r['fatal']
        ));
    }

    /**
     * @return array normalised database configuration
     */
    public static function normalizeDatabase(string $driver, array $input): array
    {
        $driver = $driver === 'mysql' ? 'mysql' : 'sqlite';

        if ($driver === 'sqlite') {
            $path = trim((string) ($input['sqlite_path'] ?? ''));
            if ($path === '') {
                throw new \RuntimeException('Indique o caminho do ficheiro SQLite.');
            }
            if (!str_ends_with($path, '.sqlite') && !str_ends_with($path, '.db') && !str_ends_with($path, '.sqlite3')) {
                $path .= '.sqlite';
            }
            return ['driver' => 'sqlite', 'sqlite_path' => $path];
        }

        $name = trim((string) ($input['name'] ?? ''));
        $user = trim((string) ($input['user'] ?? ''));

        if ($name === '' || $user === '') {
            throw new \RuntimeException('No MySQL, o nome da base de dados e o utilizador são obrigatórios.');
        }
        if (!preg_match('/^[A-Za-z0-9_$-]+$/', $name)) {
            throw new \RuntimeException('Nome de base de dados inválido.');
        }

        return [
            'driver' => 'mysql',
            'host' => trim((string) ($input['host'] ?? 'localhost')) ?: 'localhost',
            'port' => max(1, min(65535, (int) ($input['port'] ?? 3306))),
            'name' => $name,
            'user' => $user,
            'pass' => (string) ($input['pass'] ?? ''),
            'charset' => 'utf8mb4',
        ];
    }

    /** Connects, creates the schema and throws a readable error on failure. */
    public static function testDatabase(array $dbConfig, ?Crypto $crypto = null): void
    {
        try {
            $handle = Database::connect($dbConfig, $crypto);
            $handle->migrate($crypto);
            $handle->run('SELECT 1');
        } catch (\PDOException $e) {
            if ($dbConfig['driver'] === 'mysql') {
                throw new \RuntimeException('MySQL: ' . $e->getMessage() . ' — confirme o nome da base de dados e as permissões do utilizador.', 0, $e);
            }
            throw new \RuntimeException('SQLite: ' . $e->getMessage() . ' — confirme que a pasta storage/ é gravável.', 0, $e);
        }
    }

    /**
     * @return array{user:string, hash:string}
     */
    public static function normalizeAdmin(string $user, string $password, string $confirm): array
    {
        $user = trim($user);
        if (!preg_match('/^[A-Za-z0-9._-]{3,60}$/', $user)) {
            throw new \RuntimeException('Utilizador inválido: use 3 a 60 letras, números, ponto, traço ou underscore.');
        }
        if (strlen($password) < 10) {
            throw new \RuntimeException('A palavra-passe do administrador tem de ter pelo menos 10 caracteres.');
        }
        if ($password !== $confirm) {
            throw new \RuntimeException('As palavras-passe não coincidem.');
        }

        return ['user' => $user, 'hash' => password_hash($password, PASSWORD_DEFAULT)];
    }

    public static function normalizeApiKey(string $mode, string $custom = ''): string
    {
        if ($mode !== 'custom') {
            return Config::generateApiKey();
        }

        $key = preg_replace('/\s+/', '', $custom) ?? '';
        if (strlen($key) < Config::MIN_KEY_LENGTH) {
            throw new \RuntimeException('A chave personalizada tem de ter pelo menos ' . Config::MIN_KEY_LENGTH . ' caracteres.');
        }
        if (!preg_match('/^[A-Za-z0-9._\-]+$/', $key)) {
            throw new \RuntimeException('A chave só pode conter letras, números, ponto, traço e underscore (é digitada no teclado do telefone).');
        }

        return $key;
    }

    public static function normalizeDbKey(string $mode, string $custom = ''): string
    {
        if ($mode !== 'custom') {
            return Crypto::generateKey();
        }

        return Crypto::formatKey($custom);
    }

    public static function buildConfig(
        array $dbConfig,
        string $adminUser,
        string $adminHash,
        string $apiKey,
        string $baseUrl,
        string $timezone = 'Europe/Lisbon',
        ?string $dbKey = null
    ): array {
        if (!in_array($timezone, timezone_identifiers_list(), true)) {
            $timezone = 'Europe/Lisbon';
        }

        $resolvedDbKey = ($dbKey !== null && trim($dbKey) !== '')
            ? Crypto::formatKey($dbKey)
            : Crypto::generateKey();

        return [
            'app' => [
                'version' => SMSAPI_VERSION,
                'installed_at' => date('c'),
            ],
            'timezone' => $timezone,
            'db' => $dbConfig,
            'db_key' => $resolvedDbKey,
            'api_key' => $apiKey,
            'admin_user' => $adminUser,
            'admin_hash' => $adminHash,
            'public_base_url' => rtrim($baseUrl, '/') . '/public',
            'settings' => [
                'forced_poll_interval' => 0,
                'max_per_poll' => 25,
                'max_segments' => 3,
                'max_attempts' => 3,
                'clock_skew' => 300,
                'rate_limit' => 120,
                'claim_timeout' => 300,
                'online_threshold' => 300,
                'log_retention' => 604800,
                'cron_url' => rtrim($baseUrl, '/') . '/cron/maintain.php',

                // Verificação automática de novas releases no GitHub oficial.
                'update_checks_enabled' => true,
                'update_dismissed_version' => '',

                // Email. Vazio por omissão: o gateway funciona sem email, e a
                // recuperação de palavra-passe fica só por SMS até alguém
                // preencher isto nas Definições.
                'mail_transport' => '',
                'smtp_host' => '',
                'smtp_port' => '587',
                'smtp_username' => '',
                'smtp_password' => '',
                'smtp_encryption' => 'tls',
                'mail_from_email' => '',
                'mail_from_name' => 'SMSAPI Gateway',
                'mail_sendmail' => '/usr/sbin/sendmail -bs',
            ],
        ];
    }

    /**
     * Dicionários nativos para o resumo confidencial (.txt).
     *
     * Os valores técnicos e sensíveis (api_key, db_key, fingerprint, URLs,
     * utilizador, caminhos) nunca entram nos rótulos nem passam por tradução.
     *
     * @return array<string, array<string, string>>
     */
    public static function keySummaryDictionaries(): array
    {
        return [
            'pt' => [
                'title' => 'SMSAPI GATEWAY — RESUMO CONFIDENCIAL DE CHAVES E INSTALAÇÃO',
                'generated_at' => 'Gerado em',
                'version' => 'Versão do gateway',
                'installed_at' => 'Data de instalação',
                'timezone' => 'Fuso horário',
                'sec_urls' => 'ENDEREÇOS',
                'admin_url' => 'Painel administração',
                'api_url' => 'API pública (Android)',
                'cron_url' => 'Cron de manutenção',
                'sec_admin' => 'CONTA DE ADMINISTRADOR',
                'admin_user' => 'Utilizador inicial',
                'admin_pass_label' => 'Palavra-passe',
                'admin_pass_note' => '(a que definiu na instalação; guardada apenas como hash)',
                'sec_api_key' => 'CHAVE MESTRA DA API (TELEMÓVEL ANDROID)',
                'sec_db_key' => 'CHAVE DE ENCRIPTAÇÃO DA BASE DE DADOS (AES-256)',
                'cipher_label' => 'Cifra ativa',
                'hkdf_suffix' => '(subchaves HKDF-SHA256)',
                'fingerprint_label' => 'Impressão digital',
                'fingerprint_invalid' => 'inválida',
                'sec_db' => 'BASE DE DADOS',
                'db_driver' => 'Motor',
                'db_target' => 'Destino',
                'warn_title' => 'AVISO IMPORTANTE DE SEGURANÇA:',
                'warn_1' => 'Guarde este ficheiro num cofre de palavras-passe ou suporte seguro fora do servidor web.',
                'warn_2' => 'Sem a chave "db_key" acima NÃO é possível desencriptar os dados sensíveis da base de dados nem restaurar backups (.smsbak).',
                'warn_3' => 'Apague o ficheiro install.php do servidor imediatamente.',
                'copied_feedback' => 'Resumo copiado!',
            ],
            'en' => [
                'title' => 'SMSAPI GATEWAY — CONFIDENTIAL KEYS AND INSTALLATION SUMMARY',
                'generated_at' => 'Generated at',
                'version' => 'Gateway version',
                'installed_at' => 'Installation date',
                'timezone' => 'Time zone',
                'sec_urls' => 'ENDPOINTS / URLS',
                'admin_url' => 'Admin panel',
                'api_url' => 'Public API (Android)',
                'cron_url' => 'Maintenance cron',
                'sec_admin' => 'ADMINISTRATOR ACCOUNT',
                'admin_user' => 'Initial username',
                'admin_pass_label' => 'Password',
                'admin_pass_note' => '(set during installation; stored only as a hash)',
                'sec_api_key' => 'MASTER API KEY (ANDROID PHONE)',
                'sec_db_key' => 'DATABASE ENCRYPTION KEY (AES-256)',
                'cipher_label' => 'Active cipher',
                'hkdf_suffix' => '(HKDF-SHA256 subkeys)',
                'fingerprint_label' => 'Fingerprint',
                'fingerprint_invalid' => 'invalid',
                'sec_db' => 'DATABASE',
                'db_driver' => 'Engine',
                'db_target' => 'Target',
                'warn_title' => 'IMPORTANT SECURITY NOTICE:',
                'warn_1' => 'Store this file in a password manager or secure offline medium outside the web server.',
                'warn_2' => 'Without the "db_key" key above it is NOT possible to decrypt sensitive database fields or restore backups (.smsbak).',
                'warn_3' => 'Delete the install.php file from the server immediately.',
                'copied_feedback' => 'Summary copied!',
            ],
            'es' => [
                'title' => 'SMSAPI GATEWAY — RESUMEN CONFIDENCIAL DE CLAVES E INSTALACIÓN',
                'generated_at' => 'Generado el',
                'version' => 'Versión del gateway',
                'installed_at' => 'Fecha de instalación',
                'timezone' => 'Zona horaria',
                'sec_urls' => 'DIRECCIONES',
                'admin_url' => 'Panel administración',
                'api_url' => 'API pública (Android)',
                'cron_url' => 'Cron de mantenimiento',
                'sec_admin' => 'CUENTA DE ADMINISTRADOR',
                'admin_user' => 'Usuario inicial',
                'admin_pass_label' => 'Contraseña',
                'admin_pass_note' => '(la definida en la instalación; guardada solo como hash)',
                'sec_api_key' => 'CLAVE MAESTRA DE LA API (TELÉFONO ANDROID)',
                'sec_db_key' => 'CLAVE DE CIFRADO DE LA BASE DE DATOS (AES-256)',
                'cipher_label' => 'Cifrado activo',
                'hkdf_suffix' => '(subclaves HKDF-SHA256)',
                'fingerprint_label' => 'Huella digital',
                'fingerprint_invalid' => 'inválida',
                'sec_db' => 'BASE DE DATOS',
                'db_driver' => 'Motor',
                'db_target' => 'Destino',
                'warn_title' => 'AVISO IMPORTANTE DE SEGURIDAD:',
                'warn_1' => 'Guarde este archivo en un gestor de contraseñas o soporte seguro fuera del servidor web.',
                'warn_2' => 'Sin la clave "db_key" anterior NO es posible descifrar los datos sensibles de la base de datos ni restaurar copias (.smsbak).',
                'warn_3' => 'Elimine el archivo install.php del servidor inmediatamente.',
                'copied_feedback' => '¡Resumen copiado!',
            ],
            'fr' => [
                'title' => 'SMSAPI GATEWAY — RÉSUMÉ CONFIDENTIEL DES CLÉS ET DE L\'INSTALLATION',
                'generated_at' => 'Généré le',
                'version' => 'Version passerelle',
                'installed_at' => 'Date d\'installation',
                'timezone' => 'Fuseau horaire',
                'sec_urls' => 'ADRESSES',
                'admin_url' => 'Panneau d\'admin',
                'api_url' => 'API publique (Android)',
                'cron_url' => 'Cron de maintenance',
                'sec_admin' => 'COMPTE ADMINISTRATEUR',
                'admin_user' => 'Utilisateur initial',
                'admin_pass_label' => 'Mot de passe',
                'admin_pass_note' => '(défini lors de l\'installation ; stocké uniquement comme hachage)',
                'sec_api_key' => 'CLÉ API PRINCIPALE (TÉLÉPHONE ANDROID)',
                'sec_db_key' => 'CLÉ DE CHIFFREMENT DE LA BASE DE DONNÉES (AES-256)',
                'cipher_label' => 'Chiffrement actif',
                'hkdf_suffix' => '(sous-clés HKDF-SHA256)',
                'fingerprint_label' => 'Empreinte numérique',
                'fingerprint_invalid' => 'invalide',
                'sec_db' => 'BASE DE DONNÉES',
                'db_driver' => 'Moteur',
                'db_target' => 'Cible',
                'warn_title' => 'AVIS DE SÉCURITÉ IMPORTANT :',
                'warn_1' => 'Conservez ce fichier dans un gestionnaire de mots de passe ou un support sécurisé hors du serveur web.',
                'warn_2' => 'Sans la clé "db_key" ci-dessus, il est IMPOSSIBLE de déchiffrer les données sensibles de la base de données ni de restaurer des sauvegardes (.smsbak).',
                'warn_3' => 'Supprimez immédiatement le fichier install.php du serveur.',
                'copied_feedback' => 'Résumé copié !',
            ],
            'de' => [
                'title' => 'SMSAPI GATEWAY — VERTRAULICHE ÜBERSICHT DER SCHLÜSSEL UND INSTALLATION',
                'generated_at' => 'Erstellt am',
                'version' => 'Gateway-Version',
                'installed_at' => 'Installationsdatum',
                'timezone' => 'Zeitzone',
                'sec_urls' => 'ADRESSEN',
                'admin_url' => 'Admin-Panel',
                'api_url' => 'Öffentliche API (Android)',
                'cron_url' => 'Wartungs-Cron',
                'sec_admin' => 'ADMINISTRATORKONTO',
                'admin_user' => 'Initialer Benutzer',
                'admin_pass_label' => 'Passwort',
                'admin_pass_note' => '(bei der Installation festgelegt; nur als Hash gespeichert)',
                'sec_api_key' => 'MASTER-API-SCHLÜSSEL (ANDROID-TELEFON)',
                'sec_db_key' => 'DATENBANK-VERSCHLÜSSELUNGSSCHLÜSSEL (AES-256)',
                'cipher_label' => 'Aktive Chiffre',
                'hkdf_suffix' => '(HKDF-SHA256-Unterschlüssel)',
                'fingerprint_label' => 'Fingerabdruck',
                'fingerprint_invalid' => 'ungültig',
                'sec_db' => 'DATENBANK',
                'db_driver' => 'Engine',
                'db_target' => 'Ziel',
                'warn_title' => 'WICHTIGER SICHERHEITSHINWEIS:',
                'warn_1' => 'Bewahren Sie diese Datei in einem Passwort-Manager oder auf einem sicheren Medium außerhalb des Webservers auf.',
                'warn_2' => 'Ohne den obigen Schlüssel "db_key" ist es NICHT möglich, sensible Datenbankdaten zu entschlüsseln oder Backups (.smsbak) wiederherzustellen.',
                'warn_3' => 'Löschen Sie die Datei install.php sofort vom Server.',
                'copied_feedback' => 'Übersicht kopiert!',
            ],
            'it' => [
                'title' => 'SMSAPI GATEWAY — RIEPILOGO RISERVATO DELLE CHIAVI E DELL\'INSTALLAZIONE',
                'generated_at' => 'Generato il',
                'version' => 'Versione gateway',
                'installed_at' => 'Data di installazione',
                'timezone' => 'Fuso orario',
                'sec_urls' => 'INDIRIZZI',
                'admin_url' => 'Pannello admin',
                'api_url' => 'API pubblica (Android)',
                'cron_url' => 'Cron di manutenzione',
                'sec_admin' => 'ACCOUNT AMMINISTRATORE',
                'admin_user' => 'Utente iniziale',
                'admin_pass_label' => 'Password',
                'admin_pass_note' => '(impostata durante l\'installazione; salvata solo come hash)',
                'sec_api_key' => 'CHIAVE PRINCIPALE API (TELEFONO ANDROID)',
                'sec_db_key' => 'CHIAVE DI CRITTOGRAFIA DEL DATABASE (AES-256)',
                'cipher_label' => 'Cifrario attivo',
                'hkdf_suffix' => '(sottochiavi HKDF-SHA256)',
                'fingerprint_label' => 'Impronta digitale',
                'fingerprint_invalid' => 'non valida',
                'sec_db' => 'DATABASE',
                'db_driver' => 'Motore',
                'db_target' => 'Destinazione',
                'warn_title' => 'AVVISO IMPORTANTE DI SICUREZZA:',
                'warn_1' => 'Conserva questo file in un gestore di password o su un supporto sicuro fuori dal server web.',
                'warn_2' => 'Senza la chiave "db_key" sopra indicata NON è possibile decifrare i dati sensibili del database né ripristinare i backup (.smsbak).',
                'warn_3' => 'Elimina immediatamente il file install.php dal server.',
                'copied_feedback' => 'Riepilogo copiato!',
            ],
        ];
    }

    /**
     * Deteta o idioma ativo na instalação/painel (parâmetro explícito ou cookie
     * googtrans do Google Translate, com fallback para 'pt').
     */
    public static function detectLanguage(?string $explicit = null): string
    {
        if ($explicit !== null) {
            $clean = trim($explicit);
            if ($clean !== '' && $clean !== 'auto' && preg_match('/^[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,4})?$/', $clean) === 1) {
                return strtolower($clean);
            }
        }

        $cookie = rawurldecode((string) ($_COOKIE['googtrans'] ?? ''));
        if ($cookie !== '' && preg_match('#^/[a-zA-Z-]+/([a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,4})?)$#', $cookie, $matches) === 1) {
            return strtolower($matches[1]);
        }

        return 'pt';
    }

    /**
     * Sanitiza rótulos traduzidos enviados pelo browser para idiomas fora do
     * dicionário nativo (apenas texto simples de uma linha, chaves conhecidas).
     *
     * @return array<string, string>
     */
    public static function parsePostedLabels(mixed $raw): array
    {
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $allowedKeys = array_keys(self::keySummaryDictionaries()['pt']);
        $clean = [];
        foreach ($allowedKeys as $key) {
            if (!isset($decoded[$key]) || !is_string($decoded[$key])) {
                continue;
            }
            $val = preg_replace('/[\r\n\x00-\x1F\x7F]+/u', ' ', trim($decoded[$key])) ?? '';
            $val = trim((string) preg_replace('/\s+/u', ' ', $val));
            if ($val !== '') {
                $clean[$key] = mb_substr($val, 0, 240, 'UTF-8');
            }
        }

        return $clean;
    }

    /**
     * Extrai exclusivamente os dados técnicos e chaves (nunca traduzíveis)
     * para construção segura do resumo .txt em PHP ou JavaScript.
     *
     * @return array{
     *   generated_at:string, version:string, installed_at:string, timezone:string,
     *   admin_url:string, api_url:string, cron_url:string, admin_user:string,
     *   api_key:string, cipher:string, fingerprint:string, fingerprint_valid:bool,
     *   db_key:string, driver:string, db_target:string
     * }
     */
    public static function keySummaryData(array $config, ?string $gatewayBaseUrl = null): array
    {
        $publicUrl = rtrim((string) ($config['public_base_url'] ?? ''), '/');
        if ($gatewayBaseUrl === null || $gatewayBaseUrl === '') {
            $gatewayBaseUrl = str_ends_with($publicUrl, '/public')
                ? substr($publicUrl, 0, -strlen('/public'))
                : $publicUrl;
        }
        $gatewayBaseUrl = rtrim($gatewayBaseUrl, '/');

        $adminUrl = $gatewayBaseUrl !== '' ? ($gatewayBaseUrl . '/admin/') : 'admin/';
        $apiUrl = $publicUrl !== '' ? ($publicUrl . '/') : 'public/';
        $cronUrl = (string) ($config['settings']['cron_url'] ?? ($gatewayBaseUrl !== '' ? $gatewayBaseUrl . '/cron/maintain.php' : 'cron/maintain.php'));

        $dbConfig = (array) ($config['db'] ?? []);
        $driver = (string) ($dbConfig['driver'] ?? 'sqlite');
        $dbTarget = $driver === 'sqlite'
            ? (string) ($dbConfig['sqlite_path'] ?? '')
            : sprintf(
                '%s@%s:%d/%s',
                (string) ($dbConfig['user'] ?? ''),
                (string) ($dbConfig['host'] ?? 'localhost'),
                (int) ($dbConfig['port'] ?? 3306),
                (string) ($dbConfig['name'] ?? '')
            );

        $dbKey = (string) ($config['db_key'] ?? '');
        $fingerprint = '—';
        $fingerprintValid = true;
        if ($dbKey !== '') {
            try {
                $fingerprint = Crypto::fromKey($dbKey)->fingerprint();
            } catch (\Throwable) {
                $fingerprint = '';
                $fingerprintValid = false;
            }
        }

        return [
            'generated_at' => date('Y-m-d H:i:s T'),
            'version' => (string) ($config['app']['version'] ?? SMSAPI_VERSION),
            'installed_at' => (string) ($config['app']['installed_at'] ?? date('c')),
            'timezone' => (string) ($config['timezone'] ?? 'Europe/Lisbon'),
            'admin_url' => $adminUrl,
            'api_url' => $apiUrl,
            'cron_url' => $cronUrl,
            'admin_user' => (string) ($config['admin_user'] ?? 'admin'),
            'api_key' => (string) ($config['api_key'] ?? ''),
            'cipher' => Crypto::activeCipher(),
            'fingerprint' => $fingerprint,
            'fingerprint_valid' => $fingerprintValid,
            'db_key' => $dbKey,
            'driver' => $driver,
            'db_target' => $dbTarget,
        ];
    }

    /**
     * Formata o resumo completo das chaves do gateway para exportação (.txt)
     * no idioma selecionado, mantendo chaves e URLs 100% intocáveis e colunas
     * alinhadas dinamicamente.
     *
     * @param array<string, string>|null $customLabels
     */
    public static function formatKeySummary(
        array $config,
        ?string $gatewayBaseUrl = null,
        ?string $lang = null,
        ?array $customLabels = null
    ): string {
        $data = self::keySummaryData($config, $gatewayBaseUrl);
        $dicts = self::keySummaryDictionaries();

        $resolvedLang = self::detectLanguage($lang);
        $baseLang = substr($resolvedLang, 0, 2);

        if (isset($dicts[$baseLang])) {
            $t = $dicts[$baseLang];
        } else {
            $t = $dicts['pt'];
            if (is_array($customLabels) && $customLabels !== []) {
                foreach ($t as $k => $defaultVal) {
                    if (isset($customLabels[$k]) && is_string($customLabels[$k]) && trim($customLabels[$k]) !== '') {
                        $t[$k] = trim($customLabels[$k]);
                    }
                }
            }
        }

        $rowLabels = [
            $t['generated_at'],
            $t['version'],
            $t['installed_at'],
            $t['timezone'],
            $t['admin_url'],
            $t['api_url'],
            $t['cron_url'],
            $t['admin_user'],
            $t['admin_pass_label'],
            'api_key',
            $t['cipher_label'],
            $t['fingerprint_label'],
            'db_key',
            $t['db_driver'],
            $t['db_target'],
        ];

        $maxLabelWidth = 0;
        foreach ($rowLabels as $lbl) {
            $w = self::displayWidth($lbl);
            if ($w > $maxLabelWidth) {
                $maxLabelWidth = $w;
            }
        }
        $colWidth = min(36, max(22, $maxLabelWidth + 1));

        $row = static fn (string $label, string $value): string => self::padDisplay($label, $colWidth) . ': ' . $value;
        $sec = static function (string $heading): string {
            $dashes = max(3, 72 - 5 - self::displayWidth($heading));
            return '--- ' . $heading . ' ' . str_repeat('-', $dashes);
        };

        $fpText = $data['fingerprint_valid'] ? $data['fingerprint'] : $t['fingerprint_invalid'];
        $border = str_repeat('=', 72);

        $lines = [
            $border,
            $t['title'],
            $border,
            $row($t['generated_at'], $data['generated_at']),
            $row($t['version'], $data['version']),
            $row($t['installed_at'], $data['installed_at']),
            $row($t['timezone'], $data['timezone']),
            '',
            $sec($t['sec_urls']),
            $row($t['admin_url'], $data['admin_url']),
            $row($t['api_url'], $data['api_url']),
            $row($t['cron_url'], $data['cron_url']),
            '',
            $sec($t['sec_admin']),
            $row($t['admin_user'], $data['admin_user']),
            $row($t['admin_pass_label'], $t['admin_pass_note']),
            '',
            $sec($t['sec_api_key']),
            $row('api_key', $data['api_key']),
            '',
            $sec($t['sec_db_key']),
            $row($t['cipher_label'], $data['cipher'] . ' ' . $t['hkdf_suffix']),
            $row($t['fingerprint_label'], $fpText),
            $row('db_key', $data['db_key']),
            '',
            $sec($t['sec_db']),
            $row($t['db_driver'], $data['driver']),
            $row($t['db_target'], $data['db_target']),
            '',
            $border,
            $t['warn_title'],
            ...self::wrapNumberedItem(1, $t['warn_1'], 72),
            ...self::wrapNumberedItem(2, $t['warn_2'], 72),
            ...self::wrapNumberedItem(3, $t['warn_3'], 72),
            $border,
            '',
        ];

        return implode("\r\n", $lines);
    }

    private static function displayWidth(string $text): int
    {
        return function_exists('mb_strwidth')
            ? mb_strwidth($text, 'UTF-8')
            : strlen($text);
    }

    private static function padDisplay(string $text, int $targetWidth): string
    {
        $pad = max(1, $targetWidth - self::displayWidth($text));
        return $text . str_repeat(' ', $pad);
    }

    /**
     * @return list<string>
     */
    private static function wrapNumberedItem(int $number, string $text, int $maxWidth = 72): array
    {
        $firstPrefix = $number . '. ';
        $nextPrefix = '   ';
        $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return [$firstPrefix];
        }

        $lines = [];
        $current = $firstPrefix;

        foreach ($words as $word) {
            if ($current === $firstPrefix || $current === $nextPrefix) {
                $current .= $word;
                continue;
            }
            if (self::displayWidth($current . ' ' . $word) <= $maxWidth) {
                $current .= ' ' . $word;
            } else {
                $lines[] = $current;
                $current = $nextPrefix . $word;
            }
        }

        $lines[] = $current;
        return $lines;
    }

    public static function write(array $config, bool $resetApp = true): string
    {
        $path = Config::path();
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));

        if (file_put_contents($tmp, Config::export($config), LOCK_EX) === false) {
            throw new \RuntimeException("Não foi possível escrever {$path}. Verifique as permissões da pasta.");
        }
        if (!@rename($tmp, $path)) {
            if (!@copy($tmp, $path)) {
                @unlink($tmp);
                throw new \RuntimeException("Não foi possível substituir {$path}.");
            }
            @unlink($tmp);
        }
        @chmod($path, 0640);

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
        if ($resetApp) {
            App::reset();
        }

        return $path;
    }
}
