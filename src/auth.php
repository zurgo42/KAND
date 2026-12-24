<?php
declare(strict_types=1);

/** Prüft, ob das Schema da ist; sonst Hinweis auf die Einrichtung. */
function ka_require_schema(): void
{
    try {
        $ok = KA_DB_DRIVER === 'sqlite'
            ? ka_one("SELECT 1 AS x FROM sqlite_master WHERE type = 'table' AND name = 'ka_elections'")
            : ka_one("SHOW TABLES LIKE 'ka_elections'");
    } catch (Throwable $e) {
        http_response_code(503);
        exit('Keine Datenbankverbindung: ' . h($e->getMessage()));
    }
    if (!$ok) {
        http_response_code(503);
        exit('Die Datenbank von KAND ist noch nicht eingerichtet. Bitte "php tools/install.php" ausführen (Demo: php tools/demo_setup.php).');
    }
}

/** Testsystem für externe Tester (KA_TEST_INSTANCE, nicht die lokale Demo): hier darf man ohne Passwort zwischen Demo-Personen wechseln. */
function ka_test_instance(): bool
{
    return !KA_DEMO_MODE && defined('KA_TEST_INSTANCE') && KA_TEST_INSTANCE;
}

/** Was steht in der Sitzungsvariable: die member_id (Standard, wie bei MISS) oder die Mitgliedsnummer (wie die Variable MNr bei KONA im Adapterbetrieb, KA_SESSION_BY 'number')? */
function ka_session_by(): string
{
    return defined('KA_SESSION_BY') && KA_SESSION_BY === 'number' ? 'number' : 'id';
}

function ka_session_key(): string
{
    return KA_DEMO_MODE ? 'ka_member_id' : KA_SESSION_KEY;
}

/** Wie kommt die angemeldete Person zu KAND? 'session' (Sitzung von MISS/Sitzungsverwaltung, Standard) oder 'remote_user' (Mitgliedsnummer vom Webserver, nur mit LDAP). */
function ka_login_mode(): string
{
    return KA_MEMBERS !== 'svmembers' && defined('KA_LOGIN_MODE') && KA_LOGIN_MODE === 'remote_user' ? 'remote_user' : 'session';
}

/** Mitgliedsnummer vom Webserver (Basic-Auth/SSO); auf localhost zur Entwicklung die Testnummer KA_TEST_MNR. */
function ka_remote_user_number(): ?string
{
    $u = (string)($_SERVER['REMOTE_USER'] ?? $_SERVER['REDIRECT_REMOTE_USER'] ?? '');
    if (preg_match('/^[0-9]{7,8}$/', $u)) return $u;
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if (defined('KA_TEST_MNR') && (strpos($host, 'localhost') === 0 || strpos($host, '127.0.0.1') === 0)) return (string)KA_TEST_MNR;
    return null;
}

/** Angemeldetes Mitglied (Zeile aus svmembers bzw. ka_members) oder null. */
function ka_current_member(bool $refresh = false): ?array
{
    static $m = false;
    if ($refresh) $m = false;
    if ($m !== false) return $m;
    if (ka_login_mode() === 'remote_user') {
        $nr = ka_remote_user_number();
        $m = $nr ? ka_member_by_number($nr) : null;
    } else {
        $v = $_SESSION[ka_session_key()] ?? null;
        if ($v === null || $v === '' || $v === 0) $m = null;
        elseif (ka_session_by() === 'number') $m = ka_member_by_number((string)$v);
        else $m = ka_one('SELECT * FROM svmembers WHERE member_id = ?', [(int)$v]);
    }
    if ($m && (int)($m['is_active'] ?? 1) === 0) $m = null;
    return $m;
}

/** Angemeldetes Mitglied oder Weiterleitung zur Anmeldung. Alle Mitglieder dürfen herein, auch nicht aktive und ohne Zustimmung zu den Nutzungsbedingungen. */
function ka_require_login(): array
{
    ka_require_schema();
    $m = ka_current_member();
    if (!$m && ka_login_mode() === 'remote_user') {
        http_response_code(401);
        exit('Anmeldung nicht möglich: Der Webserver hat keine gültige Mitgliedsnummer übergeben (REMOTE_USER) oder das Mitglied wurde im LDAP nicht gefunden.');
    }
    if (!$m) {
        header('Location: ' . (KA_DEMO_MODE || KA_LOGIN_URL === '' ? ka_url('login.php') : KA_LOGIN_URL));
        exit;
    }
    return $m;
}

function ka_member_name(array $m): string
{
    return trim(($m['first_name'] ?? '') . ' ' . ($m['last_name'] ?? ''));
}

function ka_member_by_id(int $id): ?array
{
    static $cache = [];
    if (!array_key_exists($id, $cache)) $cache[$id] = ka_one('SELECT * FROM svmembers WHERE member_id = ?', [$id]);
    return $cache[$id];
}

/** Gehört die Person zum Adminteam der Wahlen (Eintrag in ka_admins oder Mitgliedsnummer in KA_ADMINS)? */
function ka_is_admin(array $m): bool
{
    if (in_array((string)($m['membership_number'] ?? ''), defined('KA_ADMINS') ? (array)KA_ADMINS : [], true)) return true;
    return (bool)ka_one('SELECT 1 FROM ka_admins WHERE member_id = ?', [(int)$m['member_id']]);
}

function ka_require_admin(): array
{
    $m = ka_require_login();
    if (!ka_is_admin($m)) {
        http_response_code(403);
        exit('Dieser Bereich ist dem Adminteam der Wahl vorbehalten.');
    }
    return $m;
}

function ka_login_start(int $member): void
{
    if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
    if (ka_session_by() === 'number') {
        $m = ka_member_by_id($member);
        $_SESSION[ka_session_key()] = $m ? (string)$m['membership_number'] : null;
    } else {
        $_SESSION[ka_session_key()] = $member;
    }
}

function ka_logout(): void
{
    unset($_SESSION[ka_session_key()], $_SESSION['ka_csrf']);   // bei remote_user bleibt die Anmeldung beim Webserver
    if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
}

function ka_csrf_token(): string
{
    if (empty($_SESSION['ka_csrf'])) $_SESSION['ka_csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['ka_csrf'];
}

function ka_csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(ka_csrf_token()) . '">';
}

/** System-Passwort (config.php: KA_SYSTEM_PASSWORD). In der Demo sind Änderungen in der Verwaltung ohne Passwort nie möglich. */
function ka_syspw_ok(): bool
{
    return !empty($_SESSION['ka_syspw_at']) && time() - (int)$_SESSION['ka_syspw_at'] <= 1800;
}

/** Braucht diese Admin-Seite das System-Passwort? Demo: jede Admin-Seite; sonst nur das Adminteam (team.php), wenn ein Passwort gesetzt ist. */
function ka_syspw_needed(): bool
{
    $path = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if (strpos($path, '/admin/') === false) return false;
    if (defined('KA_DEMO_MODE') && KA_DEMO_MODE) return true;
    if (!defined('KA_SYSTEM_PASSWORD') || KA_SYSTEM_PASSWORD === '') return false;
    return basename($path) === 'team.php';
}

function ka_syspw_form(): string
{
    if (!defined('KA_SYSTEM_PASSWORD') || KA_SYSTEM_PASSWORD === '') return '<br>Es ist kein System-Passwort eingerichtet (KA_SYSTEM_PASSWORD in der config.php).';
    return '<form method="post" style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px;">' . ka_csrf_field() . '<input type="hidden" name="syspw_unlock" value="1">'
        . '<input type="password" name="syspw" placeholder="System-Passwort" autocomplete="off" required style="flex:1;min-width:200px;"><button class="btn">🔓 Freischalten</button></form>';
}

/** Leiste für gesperrte Seiten (nur Ansicht). */
function ka_syspw_bar(): string
{
    if (!ka_syspw_needed() || ka_syspw_ok()) return '';
    return '<div class="demo"><strong>🔒 Nur Ansicht.</strong> Zum Ändern bitte das System-Passwort eingeben (danach 30 Minuten ohne erneute Eingabe).' . ka_syspw_form() . '</div>';
}

function ka_csrf_check(): void
{
    if (isset($_POST['syspw_unlock']) && hash_equals($_SESSION['ka_csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) {
        if (defined('KA_SYSTEM_PASSWORD') && KA_SYSTEM_PASSWORD !== '' && hash_equals((string)KA_SYSTEM_PASSWORD, (string)($_POST['syspw'] ?? ''))) {
            $_SESSION['ka_syspw_at'] = time();
            ka_flash('Freigeschaltet für 30 Minuten.');
        } else {
            ka_flash('System-Passwort falsch.', 'err');
        }
        header('Location: ' . (string)($_SERVER['REQUEST_URI'] ?? ''));
        exit;
    }
    if (!hash_equals($_SESSION['ka_csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Ungültiges Formular (CSRF). Bitte Seite neu laden.');
    }
    if (ka_syspw_needed() && !ka_syspw_ok()) {
        http_response_code(403);
        exit('<!DOCTYPE html><meta charset="utf-8"><body style="font-family:sans-serif;max-width:560px;margin:40px auto;"><h2>🔒 Änderung nicht möglich</h2><p>Für Änderungen in der Verwaltung ist das System-Passwort nötig. Es wurde nichts gespeichert.</p>'
            . ka_syspw_form() . '<p><a href="javascript:history.back()">Zurück</a></p></body>');
    }
}

function ka_flash(string $msg, string $kind = 'ok'): void
{
    $_SESSION['ka_flash'][] = [$kind, $msg];
}

function ka_show_flash(): void
{
    foreach ($_SESSION['ka_flash'] ?? [] as [$kind, $msg]) echo '<div class="flash ' . h($kind) . '">' . h($msg) . '</div>';
    unset($_SESSION['ka_flash']);
}

function ka_redirect(string $path): never
{
    header('Location: ' . ka_url($path));
    exit;
}
