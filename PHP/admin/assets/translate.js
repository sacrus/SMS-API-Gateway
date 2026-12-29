// SMSAPI Gateway — TRADUCAO AUTOMATICA
//
// Mesmo mecanismo do site LP Logic: o servico de traducao do Google, com
// deteccao automatica do idioma do navegador.
//
// Ponto que custou uma iteracao: o contentor #google_translate_element NAO
// pode ficar com display:none. Escondido, o Google nao inicializa o widget
// dentro dele, o <select> nunca aparece e o selector nao existe. Por isso o
// contentor fica visivel e e o proprio widget do Google que se ve — apenas
// estilizado para combinar com o painel escuro.
//
// Diferencas em relacao ao LP Logic, deliberadas:
//   - A traducao e conduzida pelo proprio <select> do Google, o que preserva
//     o DOM. Substituir innerHTML destruiria os listeners do painel (CSRF,
//     separadores, accoes) e os valores dos formularios.
//   - A escolha explicita do utilizador gana sempre a deteccao automatica,
//     e o que e detetado nao e gravado — senao "Automatico" deixaria de
//     seguir o navegador.
//   - Sem MutationObserver: custava uma verificacao em cada alteracao de
//     estilo ou classe da pagina, sem necessidade.
//
// Se o script do Google nao carregar (bloqueio, firewall, offline), o
// selector desaparece e a pagina fica intacta em portugues.

(function () {
    'use strict';

    var STORAGE_KEY = 'smsapi_lang';
    var SLOT_ID = 'smsapi-translate';

    var pageLang = (document.documentElement.getAttribute('lang') || 'pt').substring(0, 2).toLowerCase();

    /** O seletor de idiomas que o utilizador pode escolher. */
    var LANGUAGES = [
        { code: 'auto', label: 'Automático' },
        { code: 'pt', label: 'Português' },
        { code: 'es', label: 'Español' },
        { code: 'en', label: 'English' },
        { code: 'fr', label: 'Français' },
        { code: 'de', label: 'Deutsch' },
        { code: 'it', label: 'Italiano' }
    ];

    function slot() {
        return document.getElementById(SLOT_ID);
    }

    function show() {
        var node = slot();
        if (node) { node.style.display = ''; }
    }

    function hide() {
        var node = slot();
        if (node) { node.style.display = 'none'; }
    }

    function stored() {
        try {
            var value = window.localStorage.getItem(STORAGE_KEY);
            if (!value) { return null; }
            if (isSupported(value) || /^[a-z]{2,3}(?:-[a-z0-9]{2,4})?$/i.test(value)) {
                return value;
            }
            return null;
        } catch (e) {
            return null;
        }
    }

    function remember(code) {
        try { window.localStorage.setItem(STORAGE_KEY, code); } catch (e) { /* modo privado */ }
    }

    function isSupported(code) {
        for (var i = 0; i < LANGUAGES.length; i++) {
            if (LANGUAGES[i].code === code) { return true; }
        }
        return false;
    }

    /**
     * Idioma do navegador, se for suportado e diferente do original.
     *
     * Só se olha para navigator.language. As entradas seguintes de
     * navigator.languages sao preferencias de recurso para quando a pagina nao
     * existe noutro idioma: um navegador pt-PT reporta
     * ["pt-PT", "pt", "en-US", "en"] e, se as percorressemos, um portugues
     * veria o painel em ingles.
     */
    function browserLanguage() {
        var code = String(navigator.language || '').substring(0, 2).toLowerCase();
        if (code && code !== pageLang && isSupported(code)) { return code; }
        return null;
    }

    function container() {
        return document.getElementById('google_translate_element');
    }

    /** O <select> que o Google cria dentro do contentor. */
    function widgetSelect() {
        return document.querySelector('#google_translate_element select.goog-te-combo');
    }

/**
     * Marca o div que segura o <select>.
     *
     * O Google cria esse div sem classe nem id, dentro do .goog-te-gadget. Nao
     * da para o escolher por selector de CSS, e esconde-lo leva o selector
     * consigo — que e o que acontecia antes. Marca-se aqui para o CSS poder
     * decir "tudo no gadget menos isto".
     */
    function markSelectHolder() {
        var select = widgetSelect();
        if (!select || !select.parentElement) { return; }

        var holder = select.parentElement;
        if (!holder.classList.contains('smsapi-t-holder')) {
            holder.classList.add('smsapi-t-holder');
        }
    }

    /**
     * Remove a atribuição que o Google deixa dentro do widget.
     *
     * O Google escreve-a como nós de texto crus ("Tecnologia do"), seguidos do
     * <span> com o logótipo. Não existe selector CSS que apanhe um nó de
     * texto: esconder o <span> deixava a palavra pendurada por baixo do
     * selector de idioma. O CSS põe-na a zero para não se ver; aqui remove-se
     * de vez, para também não sobrar espaço.
     *
     * A atribuição que a lei e os termos do Google exigem está no rodapé, em
     * todas as páginas.
     */
    function cleanCredits() {
        var gadget = document.querySelector('#google_translate_element .goog-te-gadget');
        if (!gadget) { return; }

        var children = Array.prototype.slice.call(gadget.childNodes);
        for (var i = 0; i < children.length; i++) {
            var node = children[i];

            if (node.nodeType === 3) {
                // Atribuição e espaços em branco: nós de texto não são
                // alcançáveis por selector CSS.
                gadget.removeChild(node);
                continue;
            }

            if (node.nodeType === 1 && !node.querySelector('select.goog-te-combo')) {
                // O <span> com o logótipo e a barra de crédito. Sai tudo o que
                // não for o selector, senão sobra espaço por baixo dele.
                gadget.removeChild(node);
            }
        }
    }

    /** O <select> ja tem opcoes. */
    function widgetReady() {
        var select = widgetSelect();
        return !!select && select.options.length > 0;
    }

    /**
     * O valor que o Google usa para um idioma.
     *
     * As opcoes sao locales ("pt-PT", "en", "fr-CA"), nao codigos curtos. Por
     * isso "pt" so e encontrado em "pt-PT". A ordem de preferencia e:
     * exacto -> lingua base -> primeiro que comece pelo codigo.
     */
    function optionFor(select, code) {
        var i, opt;

        for (i = 0; i < select.options.length; i++) {
            if (select.options[i].value === code) { return code; }
        }
        for (i = 0; i < select.options.length; i++) {
            opt = select.options[i].value;
            if (opt && opt.substring(0, 2).toLowerCase() === code) { return opt; }
        }
        return null;
    }

    /** Aplica o idioma, se o widget tiver opcoes para o fazer. */
    function applyLanguage(code) {
        var inner = widgetSelect();
        if (!inner || inner.options.length === 0) { return false; }

        var wanted = (code === 'auto' || !code) ? pageLang : code;
        var target = optionFor(inner, wanted);

        // A pagina ja esta no idioma pedido: nao se mexe no widget, salvo se o
        // utilizador tiver escolhido explicitamente o idioma base (pt) por cima
        // de um cookie googtrans anterior.
        if (wanted === pageLang && target && target.substring(0, 2).toLowerCase() === pageLang) {
            if (code === pageLang && inner.value && inner.value.substring(0, 2).toLowerCase() !== pageLang) {
                inner.value = target;
                inner.dispatchEvent(new Event('change', { bubbles: true }));
            }
            return true;
        }

        if (!target) { return false; }
        if (inner.value === target) { return true; }

        inner.value = target;
        inner.dispatchEvent(new Event('change', { bubbles: true }));
        return true;
    }

    function syncLangAttribute() {
        var inner = widgetSelect();
        var value = (inner && inner.value) || '';

        // O Google volta a escrever a atribuicao a cada troca de idioma.
        cleanCredits();

        // Sem isto, um navegador pt-PT ficava com lang="pt-PT": o widget põe
        // por omissao a variante regional da pagina e nao ha traducao nenhuma
        // para registar. O atributo so muda quando o idioma e mesmo outro.
        if (!value || value.substring(0, 2).toLowerCase() === pageLang) {
            document.documentElement.setAttribute('lang', pageLang);
            syncExportForms();
            return;
        }
        document.documentElement.setAttribute('lang', value);
        syncExportForms();
    }

    function buildContainer() {
        if (container()) { return true; }

        // Visivel de proposito: o Google so inicializa o widget num contentor
        // que esteja no layout.
        var host = document.createElement('div');
        host.id = 'google_translate_element';
        // O Google nao deve traduzir o proprio selector de idioma.
        host.className = 'notranslate';
        host.setAttribute('translate', 'no');
        slot().appendChild(host);
        return true;
    }

    function loadScript() {
        if (document.querySelector('script[data-smsapi-translate]')) { return; }

        // Optional escape hatch: <meta name="smsapi-translate-src" content="...">
        var override = document.querySelector('meta[name="smsapi-translate-src"]');
        var src = (override && override.getAttribute('content'))
            || 'https://translate.google.com/translate_a/element.js';

        var script = document.createElement('script');
        script.type = 'text/javascript';
        script.async = true;
        script.setAttribute('data-smsapi-translate', '1');
        script.src = src + (src.indexOf('?') === -1 ? '?' : '&') + 'cb=googleTranslateElementInit';
        script.onerror = hide;
        document.body.appendChild(script);
    }

    /** Espera pelo widget em vez de adivinhar com um tempo fixo. */
    function waitForWidget(attempt) {
        if (widgetReady()) {
            widgetSelectReady();
            return;
        }

        // O Google cria o invólucro logo, mas as ~249 opcoes só chegam uns
        // segundos depois. Julgar que esta pronto pela existencia do invólucro
        // dava um selector vazio — a dropdown que nao faz nada. Espera-se pelas
        // opcoes, ate ~45 s para uma ligacao lenta.
        if (attempt > 180) {
            hide();
            return;
        }
        setTimeout(function () { waitForWidget(attempt + 1); }, 250);
    }

    var wired = false;

    function widgetSelectReady() {
        var inner = widgetSelect();

        markSelectHolder();

        if (inner && !wired) {
            inner.addEventListener('change', function (ev) {
                // Apenas gravamos escolhas explicitas do utilizador (isTrusted).
                // A detecao automatica nunca e gravada, para continuar a seguir
                // o idioma do navegador nas visitas seguintes.
                if (ev && ev.isTrusted) {
                    var chosen = inner.value || pageLang;
                    remember(chosen.substring(0, 2).toLowerCase() === pageLang ? pageLang : chosen);
                }
                syncLangAttribute();
            });
            wired = true;
        }

        cleanCredits();

        var target = stored() || browserLanguage();
        if (!applyLanguage(target || 'auto')) {
            // O widget ainda nao tem a opcao pretendida. Nao se mexe e
            // espera-se que a proxima sondagem resolva; esconder o slot aqui
            // esconderia um selector perfeitamente funcional.
            return;
        }
        syncLangAttribute();
        show();
    }

    // -------------------------------------------------------------------------
    // Construcao segura e localizada do resumo confidencial de chaves (.txt)
    // Os valores tecnicos (api_key, db_key, fingerprint, URLs, utilizador, BD)
    // vem exclusivamente do JSON notranslate e nunca passam pelo tradutor.
    // -------------------------------------------------------------------------

    var SUMMARY_DICTS = {
        pt: {
            title: 'SMSAPI GATEWAY — RESUMO CONFIDENCIAL DE CHAVES E INSTALAÇÃO',
            generated_at: 'Gerado em',
            version: 'Versão do gateway',
            installed_at: 'Data de instalação',
            timezone: 'Fuso horário',
            sec_urls: 'ENDEREÇOS',
            admin_url: 'Painel administração',
            api_url: 'API pública (Android)',
            cron_url: 'Cron de manutenção',
            sec_admin: 'CONTA DE ADMINISTRADOR',
            admin_user: 'Utilizador inicial',
            admin_pass_label: 'Palavra-passe',
            admin_pass_note: '(a que definiu na instalação; guardada apenas como hash)',
            sec_api_key: 'CHAVE MESTRA DA API (TELEMÓVEL ANDROID)',
            sec_db_key: 'CHAVE DE ENCRIPTAÇÃO DA BASE DE DADOS (AES-256)',
            cipher_label: 'Cifra ativa',
            hkdf_suffix: '(subchaves HKDF-SHA256)',
            fingerprint_label: 'Impressão digital',
            fingerprint_invalid: 'inválida',
            sec_db: 'BASE DE DADOS',
            db_driver: 'Motor',
            db_target: 'Destino',
            warn_title: 'AVISO IMPORTANTE DE SEGURANÇA:',
            warn_1: 'Guarde este ficheiro num cofre de palavras-passe ou suporte seguro fora do servidor web.',
            warn_2: 'Sem a chave "db_key" acima NÃO é possível desencriptar os dados sensíveis da base de dados nem restaurar backups (.smsbak).',
            warn_3: 'Apague o ficheiro install.php do servidor imediatamente.',
            copied_feedback: 'Resumo copiado!'
        },
        en: {
            title: 'SMSAPI GATEWAY — CONFIDENTIAL KEYS AND INSTALLATION SUMMARY',
            generated_at: 'Generated at',
            version: 'Gateway version',
            installed_at: 'Installation date',
            timezone: 'Time zone',
            sec_urls: 'ENDPOINTS / URLS',
            admin_url: 'Admin panel',
            api_url: 'Public API (Android)',
            cron_url: 'Maintenance cron',
            sec_admin: 'ADMINISTRATOR ACCOUNT',
            admin_user: 'Initial username',
            admin_pass_label: 'Password',
            admin_pass_note: '(set during installation; stored only as a hash)',
            sec_api_key: 'MASTER API KEY (ANDROID PHONE)',
            sec_db_key: 'DATABASE ENCRYPTION KEY (AES-256)',
            cipher_label: 'Active cipher',
            hkdf_suffix: '(HKDF-SHA256 subkeys)',
            fingerprint_label: 'Fingerprint',
            fingerprint_invalid: 'invalid',
            sec_db: 'DATABASE',
            db_driver: 'Engine',
            db_target: 'Target',
            warn_title: 'IMPORTANT SECURITY NOTICE:',
            warn_1: 'Store this file in a password manager or secure offline medium outside the web server.',
            warn_2: 'Without the "db_key" key above it is NOT possible to decrypt sensitive database fields or restore backups (.smsbak).',
            warn_3: 'Delete the install.php file from the server immediately.',
            copied_feedback: 'Summary copied!'
        },
        es: {
            title: 'SMSAPI GATEWAY — RESUMEN CONFIDENCIAL DE CLAVES E INSTALACIÓN',
            generated_at: 'Generado el',
            version: 'Versión del gateway',
            installed_at: 'Fecha de instalación',
            timezone: 'Zona horaria',
            sec_urls: 'DIRECCIONES',
            admin_url: 'Panel administración',
            api_url: 'API pública (Android)',
            cron_url: 'Cron de mantenimiento',
            sec_admin: 'CUENTA DE ADMINISTRADOR',
            admin_user: 'Usuario inicial',
            admin_pass_label: 'Contraseña',
            admin_pass_note: '(la definida en la instalación; guardada solo como hash)',
            sec_api_key: 'CLAVE MAESTRA DE LA API (TELÉFONO ANDROID)',
            sec_db_key: 'CLAVE DE CIFRADO DE LA BASE DE DATOS (AES-256)',
            cipher_label: 'Cifrado activo',
            hkdf_suffix: '(subclaves HKDF-SHA256)',
            fingerprint_label: 'Huella digital',
            fingerprint_invalid: 'inválida',
            sec_db: 'BASE DE DATOS',
            db_driver: 'Motor',
            db_target: 'Destino',
            warn_title: 'AVISO IMPORTANTE DE SEGURIDAD:',
            warn_1: 'Guarde este archivo en un gestor de contraseñas o soporte seguro fuera del servidor web.',
            warn_2: 'Sin la clave "db_key" anterior NO es posible descifrar los datos sensibles de la base de datos ni restaurar copias (.smsbak).',
            warn_3: 'Elimine el archivo install.php del servidor inmediatamente.',
            copied_feedback: '¡Resumen copiado!'
        },
        fr: {
            title: 'SMSAPI GATEWAY — RÉSUMÉ CONFIDENTIEL DES CLÉS ET DE L\'INSTALLATION',
            generated_at: 'Généré le',
            version: 'Version passerelle',
            installed_at: 'Date d\'installation',
            timezone: 'Fuseau horaire',
            sec_urls: 'ADRESSES',
            admin_url: 'Panneau d\'admin',
            api_url: 'API publique (Android)',
            cron_url: 'Cron de maintenance',
            sec_admin: 'COMPTE ADMINISTRATEUR',
            admin_user: 'Utilisateur initial',
            admin_pass_label: 'Mot de passe',
            admin_pass_note: '(défini lors de l\'installation ; stocké uniquement comme hachage)',
            sec_api_key: 'CLÉ API PRINCIPALE (TÉLÉPHONE ANDROID)',
            sec_db_key: 'CLÉ DE CHIFFREMENT DE LA BASE DE DONNÉES (AES-256)',
            cipher_label: 'Chiffrement actif',
            hkdf_suffix: '(sous-clés HKDF-SHA256)',
            fingerprint_label: 'Empreinte numérique',
            fingerprint_invalid: 'invalide',
            sec_db: 'BASE DE DONNÉES',
            db_driver: 'Moteur',
            db_target: 'Cible',
            warn_title: 'AVIS DE SÉCURITÉ IMPORTANT :',
            warn_1: 'Conservez ce fichier dans un gestionnaire de mots de passe ou un support sécurisé hors du serveur web.',
            warn_2: 'Sans la clé "db_key" ci-dessus, il est IMPOSSIBLE de déchiffrer les données sensibles de la base de données ni de restaurer des sauvegardes (.smsbak).',
            warn_3: 'Supprimez immédiatement le fichier install.php du serveur.',
            copied_feedback: 'Résumé copié !'
        },
        de: {
            title: 'SMSAPI GATEWAY — VERTRAULICHE ÜBERSICHT DER SCHLÜSSEL UND INSTALLATION',
            generated_at: 'Erstellt am',
            version: 'Gateway-Version',
            installed_at: 'Installationsdatum',
            timezone: 'Zeitzone',
            sec_urls: 'ADRESSEN',
            admin_url: 'Admin-Panel',
            api_url: 'Öffentliche API (Android)',
            cron_url: 'Wartungs-Cron',
            sec_admin: 'ADMINISTRATORKONTO',
            admin_user: 'Initialer Benutzer',
            admin_pass_label: 'Passwort',
            admin_pass_note: '(bei der Installation festgelegt; nur als Hash gespeichert)',
            sec_api_key: 'MASTER-API-SCHLÜSSEL (ANDROID-TELEFON)',
            sec_db_key: 'DATENBANK-VERSCHLÜSSELUNGSSCHLÜSSEL (AES-256)',
            cipher_label: 'Aktive Chiffre',
            hkdf_suffix: '(HKDF-SHA256-Unterschlüssel)',
            fingerprint_label: 'Fingerabdruck',
            fingerprint_invalid: 'ungültig',
            sec_db: 'DATENBANK',
            db_driver: 'Engine',
            db_target: 'Ziel',
            warn_title: 'WICHTIGER SICHERHEITSHINWEIS:',
            warn_1: 'Bewahren Sie diese Datei in einem Passwort-Manager oder auf einem sicheren Medium außerhalb des Webservers auf.',
            warn_2: 'Ohne den obigen Schlüssel "db_key" ist es NICHT möglich, sensible Datenbankdaten zu entschlüsseln oder Backups (.smsbak) wiederherzustellen.',
            warn_3: 'Löschen Sie die Datei install.php sofort vom Server.',
            copied_feedback: 'Übersicht kopiert!'
        },
        it: {
            title: 'SMSAPI GATEWAY — RIEPILOGO RISERVATO DELLE CHIAVI E DELL\'INSTALLAZIONE',
            generated_at: 'Generato il',
            version: 'Versione gateway',
            installed_at: 'Data di installazione',
            timezone: 'Fuso orario',
            sec_urls: 'INDIRIZZI',
            admin_url: 'Pannello admin',
            api_url: 'API pubblica (Android)',
            cron_url: 'Cron di manutenzione',
            sec_admin: 'ACCOUNT AMMINISTRATORE',
            admin_user: 'Utente iniziale',
            admin_pass_label: 'Password',
            admin_pass_note: '(impostata durante l\'installazione; salvata solo come hash)',
            sec_api_key: 'CHIAVE PRINCIPALE API (TELEFONO ANDROID)',
            sec_db_key: 'CHIAVE DI CRITTOGRAFIA DEL DATABASE (AES-256)',
            cipher_label: 'Cifrario attivo',
            hkdf_suffix: '(sottochiavi HKDF-SHA256)',
            fingerprint_label: 'Impronta digitale',
            fingerprint_invalid: 'non valida',
            sec_db: 'DATABASE',
            db_driver: 'Motore',
            db_target: 'Destinazione',
            warn_title: 'AVVISO IMPORTANTE DI SICUREZZA:',
            warn_1: 'Conserva questo file in un gestore di password o su un supporto sicuro fuori dal server web.',
            warn_2: 'Senza la chiave "db_key" sopra indicata NON è possibile decifrare i dati sensibili del database né ripristinare i backup (.smsbak).',
            warn_3: 'Elimina immediatamente il file install.php dal server.',
            copied_feedback: 'Riepilogo copiato!'
        }
    };

    function readGoogTransCookie() {
        var match = document.cookie.match(/(?:^|;\s*)googtrans=([^;]+)/);
        if (!match) { return null; }
        var raw = match[1];
        try { raw = decodeURIComponent(raw); } catch (e) { /* manter cru */ }
        var parts = raw.match(/^\/[a-zA-Z-]+\/([a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,4})?)$/);
        return parts ? parts[1].toLowerCase() : null;
    }

    function activeLanguage() {
        var inner = widgetSelect();
        if (inner && inner.value) {
            return inner.value.toLowerCase();
        }
        var htmlLang = String(document.documentElement.getAttribute('lang') || '').trim().toLowerCase();
        if (htmlLang && htmlLang.substring(0, 2) !== pageLang) {
            return htmlLang;
        }
        var isTranslatedDom = document.documentElement.classList.contains('translated-ltr')
            || document.documentElement.classList.contains('translated-rtl');
        if (inner && inner.options.length > 0 && !inner.value && !isTranslatedDom) {
            return pageLang;
        }
        var cookieLang = readGoogTransCookie();
        if (cookieLang) {
            return cookieLang;
        }
        var saved = stored();
        if (saved && saved !== 'auto') {
            return saved.toLowerCase();
        }
        return pageLang;
    }

    function extractDomLabels(containerId) {
        var box = containerId ? document.getElementById(containerId) : null;
        if (!box) { return null; }
        var nodes = box.querySelectorAll('[data-k]');
        if (!nodes || nodes.length === 0) { return null; }
        var out = {};
        var count = 0;
        for (var i = 0; i < nodes.length; i++) {
            var key = nodes[i].getAttribute('data-k');
            var txt = String(nodes[i].textContent || '').replace(/\s+/g, ' ').trim();
            if (key && txt) {
                out[key] = txt;
                count++;
            }
        }
        return count > 0 ? out : null;
    }

    function resolveLabels(lang, labelsContainerId) {
        var base = String(lang || pageLang).substring(0, 2).toLowerCase();
        if (SUMMARY_DICTS[base]) {
            return SUMMARY_DICTS[base];
        }
        var merged = {};
        var fallback = SUMMARY_DICTS.pt;
        for (var k in fallback) {
            if (Object.prototype.hasOwnProperty.call(fallback, k)) {
                merged[k] = fallback[k];
            }
        }
        var dom = extractDomLabels(labelsContainerId);
        if (dom) {
            for (var dk in dom) {
                if (Object.prototype.hasOwnProperty.call(merged, dk) && dom[dk]) {
                    merged[dk] = dom[dk];
                }
            }
        }
        return merged;
    }

    function charDisplayWidth(cp) {
        if (
            (cp >= 0x1100 && cp <= 0x115F) ||
            (cp >= 0x2E80 && cp <= 0x303E) ||
            (cp >= 0x3040 && cp <= 0xA4CF && cp !== 0x303F) ||
            (cp >= 0xAC00 && cp <= 0xD7A3) ||
            (cp >= 0xF900 && cp <= 0xFAFF) ||
            (cp >= 0xFE10 && cp <= 0xFE19) ||
            (cp >= 0xFE30 && cp <= 0xFE6F) ||
            (cp >= 0xFF00 && cp <= 0xFF60) ||
            (cp >= 0xFFE0 && cp <= 0xFFE6) ||
            (cp >= 0x1F300 && cp <= 0x1FAFF) ||
            (cp >= 0x20000 && cp <= 0x3FFFD)
        ) {
            return 2;
        }
        return 1;
    }

    function displayWidth(text) {
        var s = String(text || '');
        var chars = Array.from ? Array.from(s) : s.split('');
        var width = 0;
        for (var i = 0; i < chars.length; i++) {
            var cp = chars[i].codePointAt ? chars[i].codePointAt(0) : chars[i].charCodeAt(0);
            width += charDisplayWidth(cp);
        }
        return width;
    }

    function repeatChar(ch, count) {
        var out = '';
        for (var i = 0; i < count; i++) { out += ch; }
        return out;
    }

    function padDisplay(text, targetWidth) {
        var pad = Math.max(1, targetWidth - displayWidth(text));
        return text + repeatChar(' ', pad);
    }

    function wrapNumberedItem(num, text, maxWidth) {
        var firstPrefix = num + '. ';
        var nextPrefix = '   ';
        var words = String(text || '').trim().split(/\s+/).filter(Boolean);
        if (words.length === 0) { return [firstPrefix]; }

        var lines = [];
        var current = firstPrefix;
        for (var i = 0; i < words.length; i++) {
            var word = words[i];
            if (current === firstPrefix || current === nextPrefix) {
                current += word;
                continue;
            }
            if (displayWidth(current + ' ' + word) <= maxWidth) {
                current += ' ' + word;
            } else {
                lines.push(current);
                current = nextPrefix + word;
            }
        }
        lines.push(current);
        return lines;
    }

    function buildSummaryFromPrefix(idPrefix) {
        var dataEl = document.getElementById(idPrefix + 'Data');
        if (!dataEl) { return null; }

        var data;
        try {
            data = JSON.parse(dataEl.textContent || '{}');
        } catch (e) {
            return null;
        }
        if (!data || typeof data !== 'object') { return null; }

        var lang = activeLanguage();
        var t = resolveLabels(lang, idPrefix + 'Labels');

        var rowLabels = [
            t.generated_at,
            t.version,
            t.installed_at,
            t.timezone,
            t.admin_url,
            t.api_url,
            t.cron_url,
            t.admin_user,
            t.admin_pass_label,
            'api_key',
            t.cipher_label,
            t.fingerprint_label,
            'db_key',
            t.db_driver,
            t.db_target
        ];

        var maxW = 0;
        for (var i = 0; i < rowLabels.length; i++) {
            var w = displayWidth(rowLabels[i]);
            if (w > maxW) { maxW = w; }
        }
        var colWidth = Math.min(36, Math.max(22, maxW + 1));

        function row(label, val) {
            return padDisplay(label, colWidth) + ': ' + String(val != null ? val : '');
        }
        function sec(heading) {
            var dashes = Math.max(3, 72 - 5 - displayWidth(heading));
            return '--- ' + heading + ' ' + repeatChar('-', dashes);
        }

        var fpText = data.fingerprint_valid === false ? t.fingerprint_invalid : String(data.fingerprint || '—');
        var border = repeatChar('=', 72);

        var lines = [
            border,
            t.title,
            border,
            row(t.generated_at, data.generated_at),
            row(t.version, data.version),
            row(t.installed_at, data.installed_at),
            row(t.timezone, data.timezone),
            '',
            sec(t.sec_urls),
            row(t.admin_url, data.admin_url),
            row(t.api_url, data.api_url),
            row(t.cron_url, data.cron_url),
            '',
            sec(t.sec_admin),
            row(t.admin_user, data.admin_user),
            row(t.admin_pass_label, t.admin_pass_note),
            '',
            sec(t.sec_api_key),
            row('api_key', data.api_key),
            '',
            sec(t.sec_db_key),
            row(t.cipher_label, String(data.cipher || '') + ' ' + t.hkdf_suffix),
            row(t.fingerprint_label, fpText),
            row('db_key', data.db_key),
            '',
            sec(t.sec_db),
            row(t.db_driver, data.driver),
            row(t.db_target, data.db_target),
            '',
            border,
            t.warn_title
        ];

        lines = lines
            .concat(wrapNumberedItem(1, t.warn_1, 72))
            .concat(wrapNumberedItem(2, t.warn_2, 72))
            .concat(wrapNumberedItem(3, t.warn_3, 72));
        lines.push(border);
        lines.push('');

        return lines.join('\r\n');
    }

    function copiedFeedbackForPrefix(idPrefix) {
        var t = resolveLabels(activeLanguage(), idPrefix + 'Labels');
        return t.copied_feedback || 'Resumo copiado!';
    }

    function syncExportForms() {
        var lang = activeLanguage();
        var base = String(lang || pageLang).substring(0, 2).toLowerCase();

        var langInputs = document.querySelectorAll('input[data-smsapi-lang-input]');
        for (var i = 0; i < langInputs.length; i++) {
            langInputs[i].value = lang;
        }

        var labelInputs = document.querySelectorAll('input[data-smsapi-labels-input]');
        for (var j = 0; j < labelInputs.length; j++) {
            var sourceId = labelInputs[j].getAttribute('data-smsapi-labels-input');
            if (SUMMARY_DICTS[base]) {
                labelInputs[j].value = '';
            } else {
                var domLabels = extractDomLabels(sourceId);
                labelInputs[j].value = domLabels ? JSON.stringify(domLabels) : '';
            }
        }
    }

    window.SmsApiSummary = {
        activeLanguage: activeLanguage,
        build: buildSummaryFromPrefix,
        copiedLabel: copiedFeedbackForPrefix
    };

    /**
     * someRecurso e howMany (do codigo do Google) sao o gancho documentado
     * para decidir o que fazer mal o widget esteja pronto — e o unico momento
     * em que se sabe que o <select> ja tem opcoes. Sem isto, quem chega
     * primeiro entre o script e a nossa sondagem decide, e a traducao
     * automatica fica ou a nao ser aplicada.
     */
    window.googleTranslateElementInit = function () {
        new google.translate.TranslateElement(
            {
                pageLanguage: pageLang,
                autoDisplay: false
            },
            'google_translate_element',
            function () {
                // Este gancho dispara quando o widget e criado, ainda sem as
                // opcoes. So serve para acelerar a espera; a decisao fica na
                // sondagem, que verifica se ha mesmo opcoes.
                if (widgetReady()) { widgetSelectReady(); }
            }
        );
    };

    function init() {
        syncExportForms();
        document.addEventListener('submit', syncExportForms, true);

        if (!slot()) { return; }

        // O slot fica visivel ANTES de carregar o script. Escondi-lo aqui
        // impedia o Google de construir o widget, porque so inicializa num
        // contentor que esteja no layout — o selector nunca aparecia.
        show();
        if (!buildContainer()) { return; }
        loadScript();
        waitForWidget(0);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();