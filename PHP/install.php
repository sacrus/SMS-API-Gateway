<?php

declare(strict_types=1);

/**
 * Instalador interactivo do SMSAPI Gateway.
 *
 * Suporta instalação nova de raiz e instalação com restauro de um backup
 * encriptado (.smsbak). Apague este ficheiro do servidor depois da instalação.
 */

require_once __DIR__ . '/src/bootstrap.php';

use SmsApi\Backup;
use SmsApi\Config;
use SmsApi\Crypto;
use SmsApi\Database;
use SmsApi\Installer;
use SmsApi\Translate;
use SmsApi\Users;

$alreadyInstalled = Config::exists();
$reinstall = isset($_GET['reinstall']) && $_GET['reinstall'] === '1';

session_name('smsapi_install');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
session_start();

if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

$data = $_SESSION['install'] ?? [];
$justInstalled = isset($data['installed_config']) && (int) ($data['step'] ?? 0) === 6;
$summaryShown = !empty($_SESSION['install_summary_shown']);

// After the final step config.php exists, so this page would otherwise block
// itself before showing the summary. The summary is shown exactly once.
if ($alreadyInstalled && (!$justInstalled || $summaryShown) && !$reinstall) {
    esc_html_and_block();
}

if ($justInstalled && !$summaryShown) {
    $_SESSION['install_summary_shown'] = true;
}

const STEPS = ['Requisitos', 'Base de dados', 'Administrador', 'Chaves', 'Instalar', 'Concluído'];

$requirements = Installer::requirements(__DIR__);
$blockers = Installer::blockers(__DIR__);

$step = (int) ($data['step'] ?? 1);
$errors = [];

function esc_html(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function post(string $key, string $default = ''): string
{
    $value = $_POST[$key] ?? $default;
    return is_string($value) ? trim($value) : $default;
}

function detect_base_url(): string
{
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';

    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $dir = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/install.php')));

    return ($https ? 'https' : 'http') . '://' . $host . rtrim($dir, '/') . '/';
}

function cleanup_restore_temp(array &$state): void
{
    $tmp = (string) ($state['restore_tmp'] ?? '');
    if ($tmp !== '') {
        $storageDir = realpath(__DIR__ . '/storage');
        $realTmp = realpath($tmp);
        if ($storageDir !== false && $realTmp !== false && str_starts_with($realTmp, $storageDir)) {
            @unlink($realTmp);
        }
    }
    unset($state['restore_tmp'], $state['restore_source_key'], $state['restore_summary']);
}

function esc_html_and_block(): never
{
    $base = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/install.php'))), '/') . '/';
    ?>
<!DOCTYPE html>
<html lang="pt">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Instalado · SMSAPI Gateway</title>
<?= SmsApi\Branding::favicon(0) ?>
<link rel="stylesheet" href="admin/assets/app.css">
</head>
<body class="centered">
<main class="card login">
    <h1>SMSAPI Gateway</h1>
    <p class="alert ok">O gateway já está instalado.</p>
    <p class="muted">Por segurança, apague o ficheiro <code>install.php</code> do servidor.</p>
    <p>
        <a class="btn" href="<?= esc_html($base) ?>admin/">Abrir painel</a>
        <a class="btn" href="<?= esc_html($base) ?>admin/login.php">Iniciar sessão</a>
    </p>
    <p class="hint">Precisa de reinstalar ou restaurar um backup? <a href="install.php?reinstall=1">Forçar reinstalação</a>.</p>
    <?= Translate::slot() ?>
</main>
<p class="site-foot">Desenvolvido por <a href="https://lplogic.net" target="_blank" rel="noopener">lplogic.net</a> · Tradução automática pelo Google Tradutor.</p>
<?= Translate::script() ?>
</body>
</html>
    <?php
    exit;
}

// ----------------------------------------------------------------- POST

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post('action');

    try {
        switch ($action) {
            case 'skip':
                if ($blockers !== []) {
                    throw new RuntimeException('Existem requisitos obrigatórios por satisfazer.');
                }

                $mode = post('install_mode', 'fresh') === 'restore' ? 'restore' : 'fresh';
                $data['install_mode'] = $mode;

                if ($mode === 'restore') {
                    $rawBackupKey = post('restore_db_key');
                    if ($rawBackupKey === '') {
                        throw new RuntimeException('Indique a chave de desencriptação AES-256 (db_key) do backup a restaurar.');
                    }
                    $backupCrypto = Crypto::fromKey($rawBackupKey);
                    $rawBytes = Backup::readUploadedBytes($_FILES['backup_file'] ?? null);
                    $validated = Backup::decryptAndValidate($rawBytes, $backupCrypto);

                    cleanup_restore_temp($data);
                    $tmpFile = __DIR__ . '/storage/.install-restore-' . bin2hex(random_bytes(12)) . '.smsbak';
                    if (file_put_contents($tmpFile, $rawBytes, LOCK_EX) === false) {
                        throw new RuntimeException('Não foi possível guardar temporariamente o backup em storage/.');
                    }
                    @chmod($tmpFile, 0600);

                    $data['restore_tmp'] = $tmpFile;
                    $data['restore_source_key'] = $backupCrypto->exportKey();
                    $data['restore_summary'] = [
                        'counts' => $validated['counts'],
                        'exported_at' => $validated['exported_at'],
                        'source_driver' => $validated['source_driver'],
                        'fingerprint' => $backupCrypto->fingerprint(),
                    ];
                } else {
                    cleanup_restore_temp($data);
                }

                $data['step'] = 2;
                break;

            case 'db':
                $dbConfig = Installer::normalizeDatabase(post('driver'), [
                    'sqlite_path' => post('sqlite_path'),
                    'host' => post('mysql_host', 'localhost'),
                    'port' => post('mysql_port') !== '' ? (int) post('mysql_port') : 3306,
                    'name' => post('mysql_name'),
                    'user' => post('mysql_user'),
                    'pass' => (string) ($_POST['mysql_pass'] ?? ''),
                ]);
                Installer::testDatabase($dbConfig);
                $data['db'] = $dbConfig;

                $probeDir = Installer::storageExposed(__DIR__, $dbConfig, detect_base_url());
                $data['db_exposta'] = (bool) ($probeDir['exposed'] ?? false);
                $data['db_probe_url'] = (string) ($probeDir['url'] ?? '');
                $data['db_probe_note'] = (string) ($probeDir['note'] ?? '');

                $data['step'] = 3;
                break;

            case 'admin':
                if (empty($data['db'])) {
                    throw new RuntimeException('Escolha primeiro a base de dados.');
                }
                $admin = Installer::normalizeAdmin(
                    post('admin_user'),
                    (string) ($_POST['admin_pass'] ?? ''),
                    (string) ($_POST['admin_pass2'] ?? '')
                );
                $data['admin_user'] = $admin['user'];
                $data['admin_hash'] = $admin['hash'];
                $data['timezone'] = post('timezone', 'Europe/Lisbon');
                $data['override_restore_admin'] = !empty($_POST['override_restore_admin']);

                $data['admin_email'] = Users::normalizeEmail(post('admin_email'));
                $data['admin_phone'] = Users::normalizePhone(post('admin_phone'));

                $data['mail_transport'] = post('mail_transport');
                if (!in_array($data['mail_transport'], ['smtp', 'tls', 'sendmail'], true)) {
                    $data['mail_transport'] = '';
                }
                if ($data['mail_transport'] !== '') {
                    $data['smtp_host'] = post('smtp_host');
                    if (in_array($data['mail_transport'], ['smtp', 'tls'], true) && $data['smtp_host'] === '') {
                        throw new SmsApi\ApiException('smtp_host', 'Indique o servidor SMTP, ou escolha o transporte sendmail.', 400);
                    }
                    $data['smtp_port'] = (string) max(1, min(65535, (int) post('smtp_port', '587')));
                    $data['smtp_username'] = post('smtp_username');
                    $data['smtp_password'] = (string) ($_POST['smtp_password'] ?? '');
                    $data['smtp_encryption'] = post('smtp_encryption') === 'none' ? 'none' : 'tls';
                    $data['mail_from_email'] = Users::normalizeEmail(post('mail_from_email'));
                    $data['mail_from_name'] = post('mail_from_name', 'SMSAPI Gateway');
                }

                $data['step'] = 4;
                break;

            case 'key':
                $data['api_key'] = Installer::normalizeApiKey(post('key_mode'), post('api_key'));

                $dbKeyMode = post('db_key_mode', ($data['install_mode'] ?? 'fresh') === 'restore' ? 'restore' : 'auto');
                if ($dbKeyMode === 'restore' && !empty($data['restore_source_key'])) {
                    $data['db_key'] = Crypto::formatKey((string) $data['restore_source_key']);
                } elseif ($dbKeyMode === 'custom') {
                    $data['db_key'] = Installer::normalizeDbKey('custom', post('db_key'));
                } else {
                    $data['db_key'] = Installer::normalizeDbKey('auto');
                }

                $data['step'] = 5;
                break;

            case 'install':
                foreach (['db', 'admin_user', 'admin_hash', 'api_key', 'db_key'] as $required) {
                    if (empty($data[$required])) {
                        throw new RuntimeException('Faltam dados dos passos anteriores. Recomece pelo passo 1.');
                    }
                }

                $isRestoreMode = ($data['install_mode'] ?? 'fresh') === 'restore';
                $restoreBytes = '';
                $restoreSourceKey = null;

                if ($isRestoreMode) {
                    $tmpPath = (string) ($data['restore_tmp'] ?? '');
                    $restoreSourceKey = (string) ($data['restore_source_key'] ?? '');
                    if ($tmpPath === '' || !is_file($tmpPath) || $restoreSourceKey === '') {
                        throw new RuntimeException('O ficheiro temporário do backup expirou. Recomece pelo passo 1.');
                    }
                    $raw = file_get_contents($tmpPath);
                    if ($raw === false || $raw === '') {
                        throw new RuntimeException('Não foi possível ler o ficheiro temporário do backup.');
                    }
                    $restoreBytes = $raw;
                }

                $targetCrypto = Crypto::fromKey((string) $data['db_key']);

                $config = Installer::buildConfig(
                    $data['db'],
                    (string) $data['admin_user'],
                    (string) $data['admin_hash'],
                    (string) $data['api_key'],
                    detect_base_url(),
                    (string) ($data['timezone'] ?? 'Europe/Lisbon'),
                    $targetCrypto->exportKey()
                );

                if (($data['mail_transport'] ?? '') !== '') {
                    foreach ([
                        'mail_transport', 'smtp_host', 'smtp_port', 'smtp_username',
                        'smtp_password', 'smtp_encryption', 'mail_from_email',
                        'mail_from_name',
                    ] as $campo) {
                        $config['settings'][$campo] = (string) ($data[$campo] ?? '');
                    }
                }

                Installer::write($config);

                $dbInst = Database::open($config['db'], $targetCrypto);
                $dbInst->migrate($targetCrypto);

                if ($isRestoreMode) {
                    $restoredInfo = Backup::restore($dbInst, $targetCrypto, $restoreBytes, $restoreSourceKey);
                    cleanup_restore_temp($data);

                    $usersRepo = new Users($dbInst, $targetCrypto);
                    $existingCount = (int) $dbInst->value('SELECT COUNT(*) FROM admin_users');
                    if ($existingCount === 0) {
                        $usersRepo->createFromHash(
                            (string) $data['admin_user'],
                            (string) $data['admin_hash'],
                            (string) ($data['admin_email'] ?? ''),
                            (string) ($data['admin_phone'] ?? '')
                        );
                    } elseif (!empty($data['override_restore_admin'])) {
                        $matched = $usersRepo->findByUsername((string) $data['admin_user']);
                        if ($matched !== null) {
                            $dbInst->run(
                                'UPDATE admin_users SET password_hash = ?, is_active = 1, failed_attempts = 0, locked_until = NULL WHERE id = ?',
                                [(string) $data['admin_hash'], (int) $matched['id']]
                            );
                        } else {
                            $usersRepo->createFromHash(
                                (string) $data['admin_user'],
                                (string) $data['admin_hash'],
                                (string) ($data['admin_email'] ?? ''),
                                (string) ($data['admin_phone'] ?? '')
                            );
                        }
                    }

                    $data['restored_counts'] = $restoredInfo['counts'];
                } else {
                    $usersRepo = new Users($dbInst, $targetCrypto);
                    if ($usersRepo->findByUsername((string) $data['admin_user']) === null) {
                        $usersRepo->createFromHash(
                            (string) $data['admin_user'],
                            (string) $data['admin_hash'],
                            (string) ($data['admin_email'] ?? ''),
                            (string) ($data['admin_phone'] ?? '')
                        );
                    }
                }

                $data['installed_config'] = $config;
                unset($data['admin_hash']);
                $data['step'] = 6;
                break;

            case 'restart':
                cleanup_restore_temp($data);
                session_destroy();
                header('Location: install.php');
                exit;

            default:
                throw new RuntimeException('Passo desconhecido.');
        }

        $_SESSION['install'] = $data;
        header('Location: install.php');
        exit;
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
        $_SESSION['install'] = $data;
    }
}

$dbDraft = $data['db'] ?? [];
$isRestore = ($data['install_mode'] ?? 'fresh') === 'restore';
$restoreSummary = $data['restore_summary'] ?? null;

?>
<!DOCTYPE html>
<html lang="pt">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Instalar · SMSAPI Gateway</title>
<?= SmsApi\Branding::favicon(0) ?>
<link rel="stylesheet" href="admin/assets/app.css">
</head>
<body>
<main class="wrap">

    <div class="install-top">
        <div>
            <h1>Instalar SMSAPI Gateway</h1>
            <p class="muted">Configura o servidor que recebe os SMS do website e os entrega ao telefone Android, com encriptação AES-256 da base de dados.</p>
        </div>
        <?= Translate::slot() ?>
    </div>

    <div class="steps">
        <?php foreach (STEPS as $index => $label): ?>
            <?php $number = $index + 1; ?>
            <div class="<?= $number < $step ? 'done' : ($number === $step ? 'current' : '') ?>">
                <?= $number ?>. <?= esc_html($label) ?>
            </div>
        <?php endforeach; ?>
    </div>

    <?php foreach ($errors as $error): ?>
        <p class="alert error"><?= esc_html($error) ?></p>
    <?php endforeach; ?>

    <?php if ($step === 1): ?>
        <section class="card">
            <h2>Requisitos do servidor</h2>
            <table>
                <thead><tr><th>Requisito</th><th>Estado</th><th>Detalhe</th></tr></thead>
                <tbody>
                <?php foreach ($requirements as $requirement): ?>
                    <tr class="<?= $requirement['ok'] ? '' : 'row-bad' ?>">
                        <td>
                            <?= esc_html($requirement['label']) ?>
                            <?php if ($requirement['fatal']): ?><span class="pill failed">obrigatório</span><?php endif; ?>
                        </td>
                        <td><span class="pill <?= $requirement['ok'] ? 'sent' : 'failed' ?>"><?= $requirement['ok'] ? 'OK' : 'Falta' ?></span></td>
                        <td class="muted"><?= esc_html($requirement['value']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <?php if ($blockers !== []): ?>
                <p class="alert error" style="margin-top:16px">Corrija os requisitos obrigatórios em falta e recarregue esta página.</p>
            <?php else: ?>
                <form method="post" enctype="multipart/form-data" style="margin-top:22px">
                    <input type="hidden" name="action" value="skip">

                    <h2>Modo de instalação</h2>

                    <label class="choice">
                        <input type="radio" name="install_mode" value="fresh" id="modeFresh" <?= !$isRestore ? 'checked' : '' ?> onchange="toggleInstallMode()">
                        <strong>Instalação nova (recomendado)</strong>
                        <span class="hint">Configura um gateway novo de raiz com base de dados encriptada em <?= esc_html(Crypto::activeCipher()) ?>.</span>
                    </label>

                    <label class="choice">
                        <input type="radio" name="install_mode" value="restore" id="modeRestore" <?= $isRestore ? 'checked' : '' ?> onchange="toggleInstallMode()">
                        <strong>Restaurar base de dados existente (.smsbak)</strong>
                        <span class="hint">Importa contas, telefones, chaves externas e histórico de SMS a partir de um backup encriptado (também serve para migrar entre SQLite e MySQL).</span>
                    </label>

                    <div id="restoreFields" style="display:<?= $isRestore ? 'block' : 'none' ?>;padding:16px;margin:10px 0 16px;background:var(--panel-2);border:1px solid var(--line);border-radius:10px">
                        <label for="backup_file" style="margin-top:0">Ficheiro de backup (<code>.smsbak</code>)</label>
                        <input type="file" id="backup_file" name="backup_file" accept=".smsbak,application/octet-stream">

                        <label for="restore_db_key">Chave de desencriptação da base de dados (<code>db_key</code>)</label>
                        <input type="text" id="restore_db_key" name="restore_db_key"
                               value="<?= esc_html((string) ($data['restore_source_key'] ?? '')) ?>"
                               placeholder="smsdbk_..." autocomplete="off">
                        <p class="hint">
                            Introduza a chave AES-256 (<code>smsdbk_...</code>) registada no resumo de chaves da instalação onde o backup foi gerado. O ficheiro é validado imediatamente.
                        </p>
                    </div>

                    <?php if ($alreadyInstalled): ?>
                        <p class="alert warn">Isto substitui o ficheiro <code>config.php</code> existente neste servidor.</p>
                    <?php endif; ?>

                    <button type="submit" class="primary">Continuar</button>
                </form>
            <?php endif; ?>
        </section>

    <?php elseif ($step === 2): ?>
        <form method="post" class="card">
            <input type="hidden" name="action" value="db">
            <h2>Motor de base de dados<?= $isRestore ? ' de destino' : '' ?></h2>

            <?php if ($isRestore && is_array($restoreSummary)): ?>
                <div class="alert ok">
                    <strong>Backup válido verificado</strong> (impressão digital <code><?= esc_html((string) $restoreSummary['fingerprint']) ?></code>).<br>
                    Conteúdo a restaurar:
                    <strong><?= (int) ($restoreSummary['counts']['admin_users'] ?? 0) ?></strong> conta(s),
                    <strong><?= (int) ($restoreSummary['counts']['devices'] ?? 0) ?></strong> telefone(s),
                    <strong><?= (int) ($restoreSummary['counts']['queue_keys'] ?? 0) ?></strong> chave(s) externa(s) e
                    <strong><?= (int) ($restoreSummary['counts']['sms_queue'] ?? 0) ?></strong> mensagem(ns) na fila.
                    Escolha abaixo onde pretende gravar a base de dados restaurada.
                </div>
            <?php endif; ?>

            <p class="muted">
                Ambos suportam o mesmo código e encriptação AES-256 ao nível de campo. SQLite é mais simples e funciona bem em XAMPP;
                MySQL é melhor para alojamento partilhado e para tráfego mais elevado.
            </p>

            <label class="choice">
                <input type="radio" name="driver" value="sqlite" <?= (($dbDraft['driver'] ?? 'sqlite') === 'sqlite') ? 'checked' : '' ?>>
                <strong>SQLite</strong>
                <span class="hint">Um único ficheiro dentro de <code>storage/</code>. Sem palavras-passe e sem configuração de servidor.</span>
            </label>
            <label for="sqlite_path">Caminho do ficheiro SQLite</label>
            <input type="text" id="sqlite_path" name="sqlite_path" value="<?= esc_html($dbDraft['sqlite_path'] ?? (__DIR__ . '/storage/database.sqlite')) ?>">
            <p class="hint">
                Pode apontar para fora da pasta servida pela web. É a forma mais
                segura quando não tem acesso à configuração do Apache: um ficheiro
                fora do <code>public_html</code> (ou <code>www</code>) não é
                servido, qualquer que seja a configuração. Exemplo em cPanel:
                <code>/home/SEU_USER/smsapi-data/database.sqlite</code>.
            </p>

            <label class="choice">
                <input type="radio" name="driver" value="mysql" <?= (($dbDraft['driver'] ?? '') === 'mysql') ? 'checked' : '' ?>>
                <strong>MySQL / MariaDB</strong>
                <span class="hint">A base de dados tem de existir, ou o utilizador precisa de permissão para a criar.</span>
            </label>

            <div class="grid-2">
                <div>
                    <label for="mysql_host">Servidor</label>
                    <input type="text" id="mysql_host" name="mysql_host" value="<?= esc_html($dbDraft['host'] ?? 'localhost') ?>">
                </div>
                <div>
                    <label for="mysql_port">Porta</label>
                    <input type="number" id="mysql_port" name="mysql_port" value="<?= esc_html((string) ($dbDraft['port'] ?? 3306)) ?>">
                </div>
                <div>
                    <label for="mysql_name">Nome da base de dados</label>
                    <input type="text" id="mysql_name" name="mysql_name" value="<?= esc_html($dbDraft['name'] ?? '') ?>">
                </div>
                <div>
                    <label for="mysql_user">Utilizador</label>
                    <input type="text" id="mysql_user" name="mysql_user" value="<?= esc_html($dbDraft['user'] ?? '') ?>">
                </div>
                <div>
                    <label for="mysql_pass">Palavra-passe</label>
                    <input type="password" id="mysql_pass" name="mysql_pass" value="">
                </div>
            </div>

            <p class="hint">A ligação é testada e as tabelas são preparadas assim que carregar em continuar.</p>
            <button type="submit" class="primary">Testar e continuar</button>
        </form>

    <?php elseif ($step === 3): ?>
        <form method="post" class="card">
            <input type="hidden" name="action" value="admin">
            <h2>Conta de administrador</h2>

            <?php if ($isRestore && (int) ($restoreSummary['counts']['admin_users'] ?? 0) > 0): ?>
                <div class="alert ok">
                    O backup selecionado já inclui <strong><?= (int) $restoreSummary['counts']['admin_users'] ?> conta(s) de administrador</strong>,
                    que serão restauradas com as respetivas palavras-passe e contactos. Os dados abaixo ficam guardados no <code>config.php</code> como conta de reserva.
                </div>
            <?php else: ?>
                <p class="muted">Conta principal com acesso ao painel. Não confundir com a chave da API.</p>
            <?php endif; ?>

            <?php if (!empty($data['db_exposta'])): ?>
                <div class="alert warn">
                    <strong>A pasta <code>storage/</code> parece acessível pela web.</strong>
                    Embora os números de telefone, mensagens e contactos sejam cifrados com AES-256-GCM,
                    o ficheiro SQLite nunca deve ficar descarregável publicamente. Termine a instalação e
                    bloqueie a pasta no servidor (ou mova o ficheiro para fora da pasta web) antes de entrar em produção.<br>
                    <?= esc_html((string) ($data['db_probe_note'] ?? '')) ?><br>
                    <?php if (!empty($data['db_probe_url'])): ?>
                        Endereço a bloquear: <code><?= esc_html((string) $data['db_probe_url']) ?></code><br>
                    <?php endif; ?>
                    <strong>Nginx:</strong> <code>location ~* ^/storage/ { deny all; }</code> ·
                    <strong>Apache:</strong> confirmar <code>AllowOverride All</code> no virtual host.
                </div>
            <?php endif; ?>

            <label for="admin_user">Utilizador</label>
            <input type="text" id="admin_user" name="admin_user" value="<?= esc_html($data['admin_user'] ?? 'admin') ?>" required>

            <label for="admin_pass">Palavra-passe (mínimo 10 caracteres)</label>
            <input type="password" id="admin_pass" name="admin_pass" required>

            <label for="admin_pass2">Confirmar palavra-passe</label>
            <input type="password" id="admin_pass2" name="admin_pass2" required>

            <?php if ($isRestore && (int) ($restoreSummary['counts']['admin_users'] ?? 0) > 0): ?>
                <label class="checkline" style="margin-top:12px">
                    <input type="checkbox" name="override_restore_admin" value="1" <?= !empty($data['override_restore_admin']) ? 'checked' : '' ?>>
                    <span>Aplicar também este utilizador/palavra-passe sobre as contas restauradas (útil se não se recordar da palavra-passe antiga do backup).</span>
                </label>
            <?php endif; ?>

            <h2 style="margin-top:26px">Recuperação de acesso</h2>
            <p class="hint">
                Se perder a palavra-passe, o painel manda um código de 6 dígitos
                para um destes contactos (guardados encriptados em AES-256 na base de dados).
            </p>

            <label for="admin_email">Email</label>
            <input type="email" id="admin_email" name="admin_email"
                   value="<?= esc_html((string) ($data['admin_email'] ?? '')) ?>" placeholder="o.seu.email@exemplo.com">

            <label for="admin_phone">Telefone</label>
            <input type="text" id="admin_phone" name="admin_phone"
                   value="<?= esc_html((string) ($data['admin_phone'] ?? '')) ?>" placeholder="+351912345678">
            <p class="hint">Com formato internacional, para receber o código por SMS.</p>

            <h2 style="margin-top:26px">Email (opcional)</h2>
            <p class="hint">
                Para enviar emails de aviso e permitir recuperação por email.
                Pode deixar vazio e configurar mais tarde em Definições.
            </p>

            <label for="mail_transport">Envio de email</label>
            <select id="mail_transport" name="mail_transport">
                <?php foreach ([
                    '' => 'Depois, nas Definições',
                    'smtp' => 'SMTP com STARTTLS (porta 587) — o mais comum',
                    'tls' => 'SMTP com TLS já ligado (porta 465)',
                    'sendmail' => 'Programa local de envio (sendmail)',
                ] as $valor => $rotulo): ?>
                    <option value="<?= esc_html($valor) ?>" <?= (($data['mail_transport'] ?? '') === $valor) ? 'selected' : '' ?>>
                        <?= esc_html($rotulo) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <div class="grid-2">
                <div>
                    <label for="smtp_host">Servidor SMTP</label>
                    <input type="text" id="smtp_host" name="smtp_host"
                           value="<?= esc_html((string) ($data['smtp_host'] ?? '')) ?>" placeholder="smtp.gmail.com">
                </div>
                <div>
                    <label for="smtp_port">Porta</label>
                    <input type="number" id="smtp_port" name="smtp_port"
                           value="<?= esc_html((string) ($data['smtp_port'] ?? '587')) ?>">
                </div>
                <div>
                    <label for="smtp_username">Utilizador</label>
                    <input type="text" id="smtp_username" name="smtp_username"
                           value="<?= esc_html((string) ($data['smtp_username'] ?? '')) ?>">
                </div>
                <div>
                    <label for="smtp_password">Palavra-passe</label>
                    <input type="password" id="smtp_password" name="smtp_password">
                </div>
            </div>

            <label for="mail_from_email">Email do remetente</label>
            <input type="email" id="mail_from_email" name="mail_from_email"
                   value="<?= esc_html((string) ($data['mail_from_email'] ?? '')) ?>">

            <label for="mail_from_name">Nome do remetente</label>
            <input type="text" id="mail_from_name" name="mail_from_name"
                   value="<?= esc_html((string) ($data['mail_from_name'] ?? 'SMSAPI Gateway')) ?>">

            <label for="timezone">Fuso horário</label>
            <select id="timezone" name="timezone">
                <?php foreach (['Europe/Lisbon', 'Europe/Madrid', 'Europe/London', 'America/Sao_Paulo', 'UTC'] as $tz): ?>
                    <option value="<?= esc_html($tz) ?>" <?= (($data['timezone'] ?? 'Europe/Lisbon') === $tz) ? 'selected' : '' ?>>
                        <?= esc_html($tz) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <button type="submit" class="primary" style="margin-top:18px">Continuar</button>
        </form>

    <?php elseif ($step === 4): ?>
        <?php $sampleDbKey = Crypto::generateKey(); ?>
        <form method="post" class="card">
            <input type="hidden" name="action" value="key">

            <h2>1. Chave mestra da API (<code>api_key</code>)</h2>
            <p class="muted">
                Segredo partilhado entre o servidor e a app Android para autenticar os telemóveis por HMAC-SHA256.
                <?php if ($isRestore): ?>
                    Se quiser que os telemóveis já registados no backup continuem ligados sem reconfigurar a app, escolha «Definir a minha chave» e cole a <code>api_key</code> anterior.
                <?php endif; ?>
            </p>

            <label class="choice">
                <input type="radio" name="key_mode" value="auto" checked>
                <strong>Gerar automaticamente (recomendado)</strong>
                <span class="hint">48 caracteres aleatórios em hexadecimal, praticamente impossível de adivinhar.</span>
            </label>

            <label class="choice">
                <input type="radio" name="key_mode" value="custom">
                <strong>Definir a minha chave</strong>
                <span class="hint">Só letras, números, ponto, traço e underscore (mínimo <?= Config::MIN_KEY_LENGTH ?> caracteres).</span>
            </label>

            <label for="api_key">Chave personalizada da API (deixe vazio se escolheu gerar)</label>
            <input type="text" id="api_key" name="api_key" placeholder="<?= esc_html(Config::generateApiKey()) ?>" autocomplete="off">

            <hr>

            <h2>2. Chave de encriptação AES-256 da base de dados (<code>db_key</code>)</h2>
            <p class="muted">
                Encripta números de telefone, texto dos SMS, referências externas, notas e contactos de utilizadores em repouso com <strong><?= esc_html(Crypto::activeCipher()) ?></strong>.
            </p>

            <?php if ($isRestore && !empty($data['restore_source_key'])): ?>
                <label class="choice">
                    <input type="radio" name="db_key_mode" value="restore" checked>
                    <strong>Manter a chave AES-256 do backup restaurado (recomendado)</strong>
                    <span class="hint">Usa a mesma chave <code>db_key</code> do ficheiro <code>.smsbak</code> (impressão digital <code><?= esc_html((string) ($restoreSummary['fingerprint'] ?? '')) ?></code>).</span>
                </label>

                <label class="choice">
                    <input type="radio" name="db_key_mode" value="auto">
                    <strong>Rodar chave: gerar nova chave AES-256 automaticamente</strong>
                    <span class="hint">Desencripta o backup com a chave antiga e re-encripta toda a base de dados nova com uma chave fresca de 256 bits.</span>
                </label>

                <label class="choice">
                    <input type="radio" name="db_key_mode" value="custom">
                    <strong>Rodar chave: definir / colar chave AES-256 própria</strong>
                    <span class="hint">Formato <code>smsdbk_</code> + 64 caracteres hexadecimais (ou 64 hex / Base64 de 32 bytes).</span>
                </label>
            <?php else: ?>
                <label class="choice">
                    <input type="radio" name="db_key_mode" value="auto" id="dbKeyAuto" checked>
                    <strong>Gerar automaticamente (recomendado)</strong>
                    <span class="hint">Gera 256 bits criptograficamente seguros no formato <code>smsdbk_</code> + 64 caracteres hexadecimais.</span>
                </label>

                <label class="choice">
                    <input type="radio" name="db_key_mode" value="custom" id="dbKeyCustom">
                    <strong>Definir / colar chave AES-256 própria</strong>
                    <span class="hint">Use uma chave própria de 256 bits (<code>smsdbk_</code> + 64 hex, 64 hex puros ou Base64 de 32 bytes).</span>
                </label>
            <?php endif; ?>

            <label for="db_key">Chave AES-256 personalizada (apenas se escolheu definir chave própria)</label>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                <input type="text" id="db_key" name="db_key" style="flex:1;min-width:260px"
                       placeholder="<?= esc_html($sampleDbKey) ?>" autocomplete="off">
                <button type="button" class="small" onclick="fillRandomDbKey()">Gerar chave no campo</button>
            </div>

            <button type="submit" class="primary" style="margin-top:20px">Continuar</button>
        </form>

    <?php elseif ($step === 5): ?>
        <?php
        $previewFp = '—';
        if (!empty($data['db_key'])) {
            try {
                $previewFp = Crypto::fromKey((string) $data['db_key'])->fingerprint();
            } catch (Throwable) {
                $previewFp = '—';
            }
        }
        ?>
        <form method="post" class="card">
            <input type="hidden" name="action" value="install">
            <h2>Confirmar e instalar</h2>
            <table>
                <tbody>
                <tr>
                    <td>Modo</td>
                    <td>
                        <?php if ($isRestore): ?>
                            <span class="pill pending">Restauro de backup (.smsbak)</span>
                        <?php else: ?>
                            <span class="pill sent">Instalação nova</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr><td>Motor de base de dados</td><td><code><?= esc_html($dbDraft['driver'] ?? '') ?></code></td></tr>
                <tr>
                    <td>Base de dados</td>
                    <td><code><?= esc_html(
                        ($dbDraft['driver'] ?? '') === 'sqlite'
                            ? ($dbDraft['sqlite_path'] ?? '')
                            : (($dbDraft['user'] ?? '') . '@' . ($dbDraft['host'] ?? '') . ':' . ($dbDraft['port'] ?? '') . '/' . ($dbDraft['name'] ?? ''))
                    ) ?></code></td>
                </tr>
                <tr><td>Encriptação em repouso</td><td><code><?= esc_html(Crypto::activeCipher()) ?></code> · impressão digital <code><?= esc_html($previewFp) ?></code></td></tr>
                <tr><td>Administrador</td><td><code><?= esc_html($data['admin_user'] ?? '') ?></code></td></tr>
                <tr><td>Chave da API (<code>api_key</code>)</td><td><code><?= esc_html($data['api_key'] ?? '') ?></code></td></tr>
                <tr><td>Chave da BD (<code>db_key</code>)</td><td><code><?= esc_html($data['db_key'] ?? '') ?></code></td></tr>
                <tr><td>Endereço da API</td><td><code><?= esc_html(detect_base_url() . 'public/') ?></code></td></tr>
                </tbody>
            </table>
            <?php if (($dbDraft['driver'] ?? '') === 'mysql'): ?>
                <p class="alert warn" style="margin-top:16px">A palavra-passe do MySQL não é mostrada aqui. Se a escreveu, guarde-a: só fica registada em <code>config.php</code>.</p>
            <?php endif; ?>
            <p class="hint" style="margin-top:12px">No ecrã seguinte poderá descarregar o ficheiro <code>.txt</code> com o resumo completo de todas as chaves.</p>
            <div style="display:flex;gap:10px;margin-top:16px;flex-wrap:wrap">
                <button type="submit" class="primary"><?= $isRestore ? 'Instalar e restaurar backup agora' : 'Instalar agora' ?></button>
            </div>
        </form>
        <form method="post" style="margin-top:-8px">
            <input type="hidden" name="action" value="restart">
            <button type="submit" class="link">Recomeçar do início</button>
        </form>

    <?php elseif ($step === 6): ?>
        <?php
        $installed = (array) $data['installed_config'];
        $baseUrl = detect_base_url();
        $adminUrl = $baseUrl . 'admin/';
        $apiUrl = $baseUrl . 'public/';
        $dbInfo = (array) ($installed['db'] ?? []);
        $dbDesc = (($dbInfo['driver'] ?? 'sqlite') === 'sqlite')
            ? ('sqlite · ' . (string) ($dbInfo['sqlite_path'] ?? ''))
            : sprintf('mysql · %s@%s:%d/%s', (string) ($dbInfo['user'] ?? ''), (string) ($dbInfo['host'] ?? ''), (int) ($dbInfo['port'] ?? 3306), (string) ($dbInfo['name'] ?? ''));
        $fpFinal = Crypto::fromKey((string) $installed['db_key'])->fingerprint();
        $summaryTxt = Installer::formatKeySummary($installed, $baseUrl, Installer::detectLanguage());
        $restoredCounts = $data['restored_counts'] ?? null;
        ?>
        <section class="card">
            <h2>Instalação concluída</h2>
            <?php if (is_array($restoredCounts)): ?>
                <p class="alert ok">
                    Gateway instalado e backup restaurado com sucesso:
                    <strong><?= (int) ($restoredCounts['admin_users'] ?? 0) ?></strong> conta(s),
                    <strong><?= (int) ($restoredCounts['devices'] ?? 0) ?></strong> telefone(s),
                    <strong><?= (int) ($restoredCounts['queue_keys'] ?? 0) ?></strong> chave(s) externa(s) e
                    <strong><?= (int) ($restoredCounts['sms_queue'] ?? 0) ?></strong> SMS restaurados.
                </p>
            <?php else: ?>
                <p class="alert ok">Tudo pronto. A base de dados está protegida com <?= esc_html(Crypto::activeCipher()) ?> e o telefone já pode registar-se.</p>
            <?php endif; ?>

            <h2 style="margin-top:18px">Resumo das chaves definidas na instalação</h2>
            <p class="muted">Descarregue e guarde este resumo num local seguro antes de fechar esta página.</p>

            <div style="display:flex;gap:10px;flex-wrap:wrap;margin:12px 0 18px">
                <button type="button" class="primary" onclick="downloadSummaryTxt()">Descarregar resumo (.txt)</button>
                <button type="button" id="copySummaryBtn" onclick="copySummaryTxt()">Copiar resumo</button>
            </div>

            <textarea id="installSummaryRaw" hidden><?= esc_html($summaryTxt) ?></textarea>
            <?= Translate::keySummaryPayload($installed, $baseUrl, 'installSummary') ?>

            <p class="muted">1. Endereço do painel de administração</p>
            <code class="block"><?= esc_html($adminUrl) ?></code>

            <p class="muted">2. Endereço público da API (para configurar na app Android)</p>
            <code class="block"><?= esc_html($apiUrl) ?></code>

            <p class="muted">3. Utilizador administrador</p>
            <code class="block"><?= esc_html((string) $installed['admin_user']) ?> (palavra-passe definida na instalação; guardada apenas como hash irreversível)</code>

            <p class="muted">4. Chave mestra da API (<code>api_key</code> — usada na app Android)</p>
            <code class="key-reveal"><?= esc_html((string) $installed['api_key']) ?></code>

            <p class="muted">5. Chave de encriptação AES-256 da base de dados (<code>db_key</code> · impressão digital <code><?= esc_html($fpFinal) ?></code>)</p>
            <code class="key-reveal"><?= esc_html((string) $installed['db_key']) ?></code>

            <p class="muted">6. Base de dados e data de instalação</p>
            <code class="block"><?= esc_html($dbDesc . ' · instalado em ' . (string) ($installed['app']['installed_at'] ?? '')) ?></code>

            <p class="muted">7. Ficheiro do cron de manutenção (agendar a cada 15 minutos)</p>
            <code class="block"><?= esc_html((string) $installed['settings']['cron_url']) ?></code>

            <div class="alert warn">
                <strong>Aviso crítico de segurança — guarde o ficheiro <code>.txt</code> num local seguro:</strong>
                <ol style="margin:8px 0 0 18px;padding:0">
                    <li><strong>Sem a chave <code>db_key</code> acima não é possível desencriptar a base de dados nem restaurar ficheiros de backup (<code>.smsbak</code>)</strong> em caso de perda do ficheiro <code>config.php</code>.</li>
                    <li>Guarde o ficheiro <code>smsapi-gateway-chaves.txt</code> num cofre de palavras-passe (ex.: Bitwarden, 1Password, KeePass) e nunca numa pasta pública.</li>
                    <li><strong>Apague imediatamente o ficheiro <code>install.php</code></strong> do servidor.</li>
                    <li>Confirme que o endereço usa <code>https://</code> antes de usar em produção.</li>
                </ol>
            </div>

            <p>
                <a class="btn primary" href="admin/index.php">Abrir painel</a>
                <a class="btn" href="admin/login.php">Iniciar sessão</a>
            </p>
        </section>
    <?php endif; ?>

</main>
<p class="site-foot">Desenvolvido por <a href="https://lplogic.net" target="_blank" rel="noopener">lplogic.net</a> · Tradução automática pelo Google Tradutor.</p>
<script>
function toggleInstallMode() {
    const restoreRadio = document.getElementById('modeRestore');
    const box = document.getElementById('restoreFields');
    if (!restoreRadio || !box) return;
    box.style.display = restoreRadio.checked ? 'block' : 'none';
}

function fillRandomDbKey() {
    const input = document.getElementById('db_key');
    if (!input) return;
    const bytes = new Uint8Array(32);
    if (window.crypto && window.crypto.getRandomValues) {
        window.crypto.getRandomValues(bytes);
    } else {
        for (let i = 0; i < 32; i++) bytes[i] = Math.floor(Math.random() * 256);
    }
    let hex = '';
    for (let i = 0; i < bytes.length; i++) {
        hex += bytes[i].toString(16).padStart(2, '0');
    }
    input.value = 'smsdbk_' + hex;
    const customRadio = document.querySelector('input[name="db_key_mode"][value="custom"]');
    if (customRadio) customRadio.checked = true;
}

function currentInstallSummaryTxt() {
    if (window.SmsApiSummary && typeof window.SmsApiSummary.build === 'function') {
        const built = window.SmsApiSummary.build('installSummary');
        if (built) return built;
    }
    const el = document.getElementById('installSummaryRaw');
    return el ? el.value : '';
}

function downloadSummaryTxt() {
    const text = currentInstallSummaryTxt();
    if (!text) return;
    const blob = new Blob([text], { type: 'text/plain;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = 'smsapi-gateway-chaves.txt';
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    setTimeout(() => URL.revokeObjectURL(url), 1500);
}

function copySummaryTxt() {
    const text = currentInstallSummaryTxt();
    const el = document.getElementById('installSummaryRaw');
    const btn = document.getElementById('copySummaryBtn');
    if (!text) return;
    const done = () => {
        if (!btn) return;
        const orig = btn.textContent;
        btn.textContent = (window.SmsApiSummary && typeof window.SmsApiSummary.copiedLabel === 'function')
            ? window.SmsApiSummary.copiedLabel('installSummary')
            : 'Resumo copiado!';
        setTimeout(() => { btn.textContent = orig; }, 2200);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done);
    } else if (el) {
        el.value = text;
        el.hidden = false;
        el.select();
        document.execCommand('copy');
        el.hidden = true;
        done();
    }
}
</script>
<?= Translate::script() ?>
</body>
</html>
