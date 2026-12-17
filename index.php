<?php
// ── Error reporting ───────────────────────────────────────────
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/tawqit_errors.log');

set_exception_handler(function($e) {
    $action = $_GET['action'] ?? '';
    if ($action) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'error'  => 'server_error',
            'detail' => 'internal error'
        ], JSON_UNESCAPED_UNICODE);
    } else {
        http_response_code(500);
        echo '<div style="font-family:Cairo,sans-serif;direction:rtl;padding:30px;background:#fee2e2;color:#991b1b;border-radius:12px;max-width:600px;margin:40px auto;">';
        echo '<h2>❌ خطأ في السيرفر</h2>';
        echo '<p>حدث خطأ داخلي، حاول لاحقاً.</p>';
        echo '</div>';
    }
    exit;
});

// ============================================================
// config & DB (environment variables)
// ============================================================
define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_NAME', getenv('DB_NAME') ?: 'tawqit');
define('DB_USER', getenv('DB_USER') ?: 'tawqit_user');
define('DB_PASS', getenv('DB_PASS') ?: '');

// Google OAuth — اضف بيانات مشروعك من console.cloud.google.com
define('GOOGLE_CLIENT_ID',     getenv('GOOGLE_CLIENT_ID') ?: '');
define('GOOGLE_CLIENT_SECRET', getenv('GOOGLE_CLIENT_SECRET') ?: '');
define('GOOGLE_REDIRECT_URI',  'https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $_SERVER['PHP_SELF'] . '?action=google_callback');

session_set_cookie_params(['httponly'=>true,'samesite'=>'Lax','secure'=>(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off')]);
session_start();
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
function csrf_ok() {
    return isset($_SERVER['HTTP_X_CSRF_TOKEN']) && hash_equals($_SESSION['csrf_token'] ?? '', $_SERVER['HTTP_X_CSRF_TOKEN']);
}

// ── PDO ──────────────────────────────────────────────────────
function db() {
    static $pdo = null;
    if (!$pdo) {
        try {
            $pdo = new PDO(
                'mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset=utf8mb4;port=3306',
                DB_USER, DB_PASS,
                [PDO::ATTR_ERRMODE           => PDO::ERRMODE_EXCEPTION,
                 PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                 PDO::ATTR_TIMEOUT            => 10]
            );
        } catch (PDOException $e) {
            // رسالة خطأ واضحة بدل صفحة بيضاء
            $req = $_GET['action'] ?? '';
            if ($req) {
                http_response_code(500);
                header('Content-Type: application/json');
                echo json_encode(['error' => 'DB_CONNECTION_FAILED']);
                exit;
            }
            die('<div style="font-family:Cairo,sans-serif;direction:rtl;padding:30px;background:#fee2e2;color:#dc2626;border-radius:12px;max-width:500px;margin:40px auto;">'
              . '<h2>❌ خطأ في الاتصال بقاعدة البيانات</h2>' . '<p>تحقق من إعدادات قاعدة البيانات في متغيرات البيئة.</p>'
              . '<hr><p>تأكد من:<br>'              . '</div>');
        }
    }
    return $pdo;
}

// ── Helpers ──────────────────────────────────────────────────
function json_out($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
function current_user() {
    if (empty($_SESSION['user_id'])) return null;
    $st = db()->prepare('SELECT * FROM users WHERE id=?');
    $st->execute([$_SESSION['user_id']]);
    return $st->fetch() ?: null;
}
function require_auth() {
    $u = current_user();
    if (!$u) json_out(['error' => 'unauthenticated'], 401);
    return $u;
}

// ── Google Calendar API ───────────────────────────────────────
function google_request($method, $url, $body, $token) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => $body ? json_encode($body) : null,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_TIMEOUT        => 15,
    ]);
    $res  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => json_decode($res, true)];
}

function get_google_token($user_id) {
    $st = db()->prepare('SELECT * FROM google_oauth WHERE user_id=?');
    $st->execute([$user_id]);
    $row = $st->fetch();
    if (!$row) return null;

    // تحديث التوكن إذا انتهت صلاحيته
    if ($row['refresh_token'] && (!$row['expires_at'] || strtotime($row['expires_at']) < time() + 60)) {
        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query([
                'client_id'     => GOOGLE_CLIENT_ID,
                'client_secret' => GOOGLE_CLIENT_SECRET,
                'refresh_token' => $row['refresh_token'],
                'grant_type'    => 'refresh_token',
            ]),
        ]);
        $res = json_decode(curl_exec($ch), true);
        curl_close($ch);
        if (!empty($res['access_token'])) {
            $exp = date('Y-m-d H:i:s', time() + ($res['expires_in'] ?? 3600));
            db()->prepare('UPDATE google_oauth SET access_token=?, expires_at=? WHERE user_id=?')
               ->execute([$res['access_token'], $exp, $user_id]);
            return $res['access_token'];
        }
    }
    return $row['access_token'];
}

// day_index (0=Sun) → nearest future date string for Google Calendar
function next_weekday_date($day_idx) {
    $today = (int) date('w');
    $diff  = ($day_idx - $today + 7) % 7;
    if ($diff === 0) $diff = 7;
    return date('Y-m-d', strtotime("+{$diff} days"));
}

function sync_task_to_google($task, $user_id) {
    $token = get_google_token($user_id);
    if (!$token) return null;

    $days = array_filter(array_map('trim', explode(',', $task['days'])), 'is_numeric');
    if (empty($days)) return null;

    $gcal_day_map = ['SU','MO','TU','WE','TH','FR','SA'];
    $byday = implode(',', array_map(function($d) use ($gcal_day_map) { return $gcal_day_map[(int)$d]; }, $days));

    $first_day  = next_weekday_date((int) reset($days));
    $start_dt   = $first_day . 'T' . $task['start_time'];
    $end_dt     = $first_day . 'T' . $task['end_time'];
    $tz         = 'Asia/Riyadh';

    $body = [
        'summary'     => $task['title'],
        'description' => '📅 مهمة من جدول توقيت | Category: ' . $task['category'],
        'colorId'     => match($task['category']) {
            'lecture'  => '1',
            'work'     => '11',
            'activity' => '2',
            'daily'    => '5',
            default    => '8',
        },
        'start'       => ['dateTime' => $start_dt, 'timeZone' => $tz],
        'end'         => ['dateTime' => $end_dt,   'timeZone' => $tz],
        'recurrence'  => ["RRULE:FREQ=WEEKLY;BYDAY={$byday}"],
        'reminders'   => [
            'useDefault' => false,
            'overrides'  => [
                ['method' => 'popup',  'minutes' => 10],
                ['method' => 'email',  'minutes' => 30],
            ],
        ],
    ];

    if (!empty($task['google_event_id'])) {
        $r = google_request('PUT', "https://www.googleapis.com/calendar/v3/calendars/primary/events/{$task['google_event_id']}", $body, $token);
        if ($r['code'] === 200) return $task['google_event_id'];
    }

    $r = google_request('POST', 'https://www.googleapis.com/calendar/v3/calendars/primary/events', $body, $token);
    return $r['body']['id'] ?? null;
}

function delete_google_event($event_id, $user_id) {
    $token = get_google_token($user_id);
    if ($token) google_request('DELETE', "https://www.googleapis.com/calendar/v3/calendars/primary/events/{$event_id}", null, $token);
}

// ─────────────────────────────────────────────────────────────
// API ROUTER
// ─────────────────────────────────────────────────────────────
$action = $_GET['action'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action && !csrf_ok()) json_out(['error'=>'csrf'], 403);

// ── Google OAuth callback ─────────────────────────────────────
if ($action === 'google_callback') {
    $u = require_auth();
    $code = $_GET['code'] ?? '';
    if (!$code) { header('Location: ?msg=google_error'); exit; }

    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'code'          => $code,
            'client_id'     => GOOGLE_CLIENT_ID,
            'client_secret' => GOOGLE_CLIENT_SECRET,
            'redirect_uri'  => GOOGLE_REDIRECT_URI,
            'grant_type'    => 'authorization_code',
        ]),
    ]);
    $res = json_decode(curl_exec($ch), true);
    curl_close($ch);

    if (!empty($res['access_token'])) {
        $exp = date('Y-m-d H:i:s', time() + ($res['expires_in'] ?? 3600));
        $st  = db()->prepare('INSERT INTO google_oauth (user_id, access_token, refresh_token, expires_at, scope)
                              VALUES (?,?,?,?,?)
                              ON DUPLICATE KEY UPDATE access_token=VALUES(access_token), refresh_token=COALESCE(VALUES(refresh_token),refresh_token), expires_at=VALUES(expires_at), scope=VALUES(scope)');
        $st->execute([$u['id'], $res['access_token'], $res['refresh_token'] ?? null, $exp, $res['scope'] ?? null]);
        header('Location: ?msg=google_ok'); exit;
    }
    header('Location: ?msg=google_error'); exit;
}

// ── Google disconnect ─────────────────────────────────────────
if ($action === 'google_disconnect' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $u = require_auth();
    db()->prepare('DELETE FROM google_oauth WHERE user_id=?')->execute([$u['id']]);
    json_out(['ok' => true]);
}

// ── Register ──────────────────────────────────────────────────
if ($action === 'register' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);
    $username = trim($data['username'] ?? '');
    $email    = trim($data['email']    ?? '');
    $pass     = $data['password']      ?? '';
    $display  = trim($data['display_name'] ?? $username);

    if (!$username || !$email || strlen($pass) < 10)
        json_out(['error' => 'بيانات ناقصة أو كلمة المرور أقل من 10 أحرف'], 422);

    if (!filter_var($email, FILTER_VALIDATE_EMAIL))
        json_out(['error' => 'البريد الإلكتروني غير صحيح'], 422);

    try {
        $st = db()->prepare('INSERT INTO users (username, email, password_hash, display_name) VALUES (?,?,?,?)');
        $st->execute([$username, $email, password_hash($pass, PASSWORD_BCRYPT), $display]);
        $uid = (int) db()->lastInsertId();
        session_regenerate_id(true); $_SESSION['csrf_token']=bin2hex(random_bytes(32)); $_SESSION['user_id'] = $uid;
        json_out(['ok' => true, 'csrf_token' => $_SESSION['csrf_token'], 'user' => ['id' => $uid, 'username' => $username, 'display_name' => $display]]);
    } catch (PDOException $e) {
        $dup = str_contains($e->getMessage(), 'Duplicate');
        json_out(['error' => $dup ? 'اسم المستخدم أو البريد مستخدم مسبقاً' : 'خطأ في قاعدة البيانات'], 409);
    }
}

// ── Login ─────────────────────────────────────────────────────
if ($action === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $data   = json_decode(file_get_contents('php://input'), true);
    $login  = trim($data['login']    ?? '');
    $pass   = $data['password']      ?? '';

    $st = db()->prepare('SELECT * FROM users WHERE username=? OR email=? LIMIT 1');
    $st->execute([$login, $login]);
    $user = $st->fetch();

    if (!$user || !password_verify($pass, $user['password_hash']))
        json_out(['error' => 'بيانات الدخول غير صحيحة'], 401);

    session_regenerate_id(true); $_SESSION['csrf_token']=bin2hex(random_bytes(32)); $_SESSION['user_id'] = $user['id'];
    json_out(['ok' => true, 'csrf_token' => $_SESSION['csrf_token'], 'user' => [
        'id'           => $user['id'],
        'username'     => $user['username'],
        'display_name' => $user['display_name'],
        'lang'         => $user['lang'],
        'dark_mode'    => (bool)$user['dark_mode'],
        'start_hour'   => (int)$user['start_hour'],
        'end_hour'     => (int)$user['end_hour'],
        'avatar_color' => $user['avatar_color'],
    ]]);
}

// ── Logout ────────────────────────────────────────────────────
if ($action === 'logout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    session_destroy();
    json_out(['ok' => true]);
}

// ── Get tasks ─────────────────────────────────────────────────
// ── Schedules CRUD ───────────────────────────────────────────

if ($action === 'get_tasks') {
    $u  = require_auth();
    $st = db()->prepare('SELECT * FROM tasks WHERE user_id=? ORDER BY start_time ASC');
    $st->execute([$u['id']]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $r['id']       = (int) $r['id'];
        $r['title']    = $r['title']    ?? '';
        $r['category'] = $r['category'] ?? 'lecture';
        $r['color']    = $r['color']    ?? '#3b82f6';
        $r['days']     = isset($r['days']) && $r['days'] !== ''
                         ? array_map('intval', explode(',', $r['days']))
                         : [];
        $r['start']           = substr($r['start_time'], 0, 5);
        $r['end']             = substr($r['end_time'],   0, 5);
        $r['google_event_id'] = $r['google_event_id'] ?? null;
        // day_times: JSON مخزن في العمود
        $r['dayTimes'] = isset($r['day_times']) && $r['day_times']
                         ? json_decode($r['day_times'], true)
                         : null;
    }
    json_out(['tasks' => $rows]);
}

// ── Save task ─────────────────────────────────────────────────
if ($action === 'save_task' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $u    = require_auth();
    $data = json_decode(file_get_contents('php://input'), true);

    $title     = trim($data['title']    ?? '');
    $category  = $data['category']      ?? 'lecture';
    $color     = preg_match('/^#[0-9a-fA-F]{6}$/', $data['color'] ?? '') ? $data['color'] : '#3b82f6';
    // قبول days كـ array أو integer واحد
    $raw_days = $data['days'] ?? [];
    if (!is_array($raw_days)) $raw_days = [$raw_days];
    $days_arr = array_map('intval', $raw_days);
    $days     = implode(',', array_filter($days_arr, function($d) { return $d >= 0 && $d <= 6; }));
    $task_id   = (int)($data['id'] ?? 0);

    // dayTimes map: { "0":{"start":"09:00","end":"10:00"}, ... }
    $day_times_raw  = $data['dayTimes'] ?? null;
    $day_times_json = $day_times_raw ? json_encode($day_times_raw) : null;

    // وقت أول يوم كـ start/end رئيسي
    $start = '08:00';
    $end   = '09:00';
    if (!empty($day_times_raw) && is_array($day_times_raw)) {
        $first  = reset($day_times_raw);
        $start  = substr($first['start'] ?? '08:00', 0, 5);
        $end    = substr($first['end']   ?? '09:00', 0, 5);
    } elseif (!empty($data['start'])) {
        $start  = substr($data['start'], 0, 5);
        $end    = substr($data['end'] ?? '09:00', 0, 5);
    }

    // ── تحقق
    if (!$title) json_out(['error' => 'العنوان مطلوب - title is required', 'received' => $data], 422);

    // تحقق من منطقية أوقات كل يوم
    $day_times_raw = $data['dayTimes'] ?? [];
    if (is_array($day_times_raw)) {
        foreach ($day_times_raw as $dk => $dt) {
            if (!is_array($dt)) continue;
            $s = substr(isset($dt['start']) ? $dt['start'] : '00:00', 0, 5);
            $e = substr(isset($dt['end'])   ? $dt['end']   : '00:00', 0, 5);
            $sParts = explode(':', $s);
            $eParts = explode(':', $e);
            $sh = intval($sParts[0]); $sm = intval(isset($sParts[1]) ? $sParts[1] : 0);
            $eh = intval($eParts[0]); $em = intval(isset($eParts[1]) ? $eParts[1] : 0);
            if (($eh*60+$em) <= ($sh*60+$sm)) {
                $names = array('الأحد','الاثنين','الثلاثاء','الأربعاء','الخميس','الجمعة','السبت');
                $dayName = isset($names[(int)$dk]) ? $names[(int)$dk] : "اليوم $dk";
                json_out(array('error' => "⚠️ $dayName: وقت النهاية ($e) يجب أن يكون بعد البداية ($s)"), 422);
            }
        }
    }
    if (!$days)  json_out(['error' => 'يجب اختيار يوم - days required', 'received_days' => ($data['days'] ?? null)], 422);

    // ── تأكد من عمود day_times
    try { db()->query("ALTER TABLE tasks ADD COLUMN day_times TEXT NULL DEFAULT NULL");
    } catch (Exception $e) { /* موجود */ }

    // ── save/update
    $task_row = ['title'=>$title,'category'=>$category,'color'=>$color,
                 'start_time'=>$start,'end_time'=>$end,'days'=>$days];

    if ($task_id) {
        $old = db()->prepare('SELECT * FROM tasks WHERE id=? AND user_id=?');
        $old->execute([$task_id, $u['id']]);
        $old_row = $old->fetch();
        if (!$old_row) json_out(['error' => 'غير مصرح'], 403);

        db()->prepare('UPDATE tasks SET title=?,category=?,color=?,start_time=?,end_time=?,days=?,day_times=? WHERE id=?')
           ->execute([$title,$category,$color,$start,$end,$days,$day_times_json,$task_id]);

        $task_row['google_event_id'] = $old_row['google_event_id'] ?? null;
        $gid = sync_task_to_google(array_merge($task_row,['id'=>$task_id]),$u['id']);
        if ($gid) db()->prepare('UPDATE tasks SET google_event_id=? WHERE id=?')->execute([$gid,$task_id]);
        json_out(['ok'=>true,'id'=>$task_id,'google_event_id'=>$gid]);
    } else {
        db()->prepare('INSERT INTO tasks (user_id,title,category,color,start_time,end_time,days,day_times) VALUES (?,?,?,?,?,?,?,?)')
           ->execute([$u['id'],$title,$category,$color,$start,$end,$days,$day_times_json]);
        $new_id = (int) db()->lastInsertId();
        $task_row['google_event_id'] = null;
        $gid = sync_task_to_google(array_merge($task_row,['id'=>$new_id]),$u['id']);
        if ($gid) db()->prepare('UPDATE tasks SET google_event_id=? WHERE id=?')->execute([$gid,$new_id]);
        json_out(['ok'=>true,'id'=>$new_id,'google_event_id'=>$gid]);
    }
}

// ── Delete task ───────────────────────────────────────────────
if ($action === 'delete_task' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $u    = require_auth();
    $data = json_decode(file_get_contents('php://input'), true);
    $id   = (int)($data['id'] ?? 0);

    $st = db()->prepare('SELECT id, google_event_id FROM tasks WHERE id=? AND user_id=?');
    $st->execute([$id, $u['id']]);
    $row = $st->fetch();
    if (!$row) json_out(['error' => 'غير موجود'], 404);

    if (!empty($row['google_event_id'])) delete_google_event($row['google_event_id'], $u['id']);

    db()->prepare('DELETE FROM tasks WHERE id=? AND user_id=?')->execute([$id, $u['id']]);
    json_out(['ok' => true]);
}

// ── Save settings ─────────────────────────────────────────────
if ($action === 'save_settings' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $u    = require_auth();
    $data = json_decode(file_get_contents('php://input'), true);
    db()->prepare('UPDATE users SET lang=?, dark_mode=?, start_hour=?, end_hour=? WHERE id=?')
       ->execute([$data['lang'] ?? 'ar', $data['dark_mode'] ? 1 : 0,
                  (int)($data['start_hour'] ?? 4), (int)($data['end_hour'] ?? 22), $u['id']]);
    json_out(['ok' => true]);
}

// ── Google auth status ────────────────────────────────────────
if ($action === 'google_status') {
    $u  = require_auth();
    $st = db()->prepare('SELECT id FROM google_oauth WHERE user_id=?');
    $st->execute([$u['id']]);
    json_out(['connected' => (bool)$st->fetch()]);
}

// ── Check session ─────────────────────────────────────────────
if ($action === 'whoami') {
    $u = current_user();
    if (!$u) json_out(['logged_in' => false]);
    $st = db()->prepare('SELECT id FROM google_oauth WHERE user_id=?');
    $st->execute([$u['id']]);
    $g = (bool)$st->fetch();
    json_out(['logged_in' => true, 'user' => [
        'id'           => (int)$u['id'],
        'username'     => $u['username'],
        'display_name' => $u['display_name'],
        'lang'         => $u['lang'],
        'dark_mode'    => (bool)$u['dark_mode'],
        'start_hour'   => (int)$u['start_hour'],
        'end_hour'     => (int)$u['end_hour'],
        'avatar_color' => $u['avatar_color'],
        'google_connected' => $g,
    ]]);
}

// ─────────────────────────────────────────────────────────────
// HTML OUTPUT (only for non-API requests)
// ─────────────────────────────────────────────────────────────
$msg = $_GET['msg'] ?? '';
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=yes">
    <title>توقيت - Tawqit</title>
    <link rel="apple-touch-icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'%3E%3Crect width='100' height='100' rx='20' fill='%231a202c'/%3E%3Cpath d='M25 30H75V40H25V30Z' fill='%233b82f6'/%3E%3Ccircle cx='50' cy='60' r='15' fill='%233b82f6'/%3E%3C/svg%3E">
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'%3E%3Crect width='100' height='100' rx='20' fill='%231a202c'/%3E%3Cpath d='M25 30H75V40H25V30Z' fill='%233b82f6'/%3E%3Ccircle cx='50' cy='60' r='15' fill='%233b82f6'/%3E%3C/svg%3E">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="Tawqit">
    <script src="https://html2canvas.hertzen.com/dist/html2canvas.min.js"></script>
    <style>
        /* ── Google Font ── */
        @import url('https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700;900&display=swap');

        :root, .light-mode {
            /* ── خلفيات هادئة (warm sage) ── */
            --bg:              #eef1f5;
            --surface:         #ffffff;
            --border:          #dde3ec;
            --text-primary:    #2d3a4a;
            --text-secondary:  #6b7a8d;

            /* ── هيدر وخلايا الجدول ── */
            --header-bg:       #f4f7fb;
            --cell-bg:         #fafbfd;
            --cell-alt:        #f7f9fc;   /* للساعات الفردية */

            /* ── ألوان الأيام (هادئة ومتناسقة) ── */
            --day-0: #e8f4fd;   /* أحد   — أزرق فاتح جداً  */
            --day-1: #fef3e8;   /* اثنين — برتقالي كريمي   */
            --day-2: #edfbf2;   /* ثلاثاء— أخضر نعناعي    */
            --day-3: #f3eeff;   /* أربعاء— بنفسجي خفيف    */
            --day-4: #fef9e8;   /* خميس  — ذهبي فاتح      */
            --day-5: #fdeef2;   /* جمعة  — وردي خفيف      */
            --day-6: #eafaf8;   /* سبت   — فيروزي فاتح    */

            --day-0-h: #c5e4f9; --day-1-h: #fcd9a8;
            --day-2-h: #b8f2cc; --day-3-h: #d9c8fa;
            --day-4-h: #faedb0; --day-5-h: #f9c4d2;
            --day-6-h: #b8ede8;

            /* ── ألوان الوقت (تدرج حسب الفترة) ── */
            --time-morning:   #fff8ed;   /* صباح 6–11  */
            --time-noon:      #edfbf4;   /* ظهر  12–14 */
            --time-afternoon: #f0f4ff;   /* عصر  15–17 */
            --time-evening:   #f5eeff;   /* مساء 18–20 */
            --time-night:     #f0f3f8;   /* ليل  21+   */

            /* ── أزرار ── */
            --btn-primary-bg:   #3d5a80;
            --btn-primary-text: #ffffff;
            --btn-export-bg:    #52909a;
            --btn-lang-bg:      #7a8fa6;
            --shadow:           rgba(45,58,74,0.10);
            --task-card-border: rgba(0,0,0,0.18);

            --export-header-bg:  #f4f7fb;
            --time-adjust-bg:    #e8edf5;
            --tutorial-bg:       rgba(20,30,45,0.75);
            --tutorial-content-bg: #ffffff;
            --logo-fill:         #2d3a4a;
            --logo-accent:       #3d5a80;
            --auth-bg: linear-gradient(135deg,#1e2d40 0%,#2d4a6a 50%,#1a3350 100%);
            --google-btn:        #ffffff;
            --google-btn-border: #dde3ec;
        }

        .dark-mode {
            --bg:              #0f1620;
            --surface:         #18212e;
            --border:          #2a3545;
            --text-primary:    #d8e3f0;
            --text-secondary:  #7a90a8;

            --header-bg:       #1e2d3d;
            --cell-bg:         #18212e;
            --cell-alt:        #1c2838;

            --day-0: #1a2d3f; --day-1: #2a2010;
            --day-2: #142a1e; --day-3: #1e1830;
            --day-4: #2a2410; --day-5: #2a1520;
            --day-6: #102a28;

            --day-0-h: #1e3a52; --day-1-h: #3a2c14;
            --day-2-h: #1c3828; --day-3-h: #2a2040;
            --day-4-h: #3a3214; --day-5-h: #3a1c2c;
            --day-6-h: #14383a;

            --time-morning:   #1e2a18;
            --time-noon:      #162a20;
            --time-afternoon: #16203a;
            --time-evening:   #201630;
            --time-night:     #151e2a;

            --btn-primary-bg:   #4a7aa0;
            --btn-primary-text: #ffffff;
            --btn-export-bg:    #3a7080;
            --btn-lang-bg:      #4a5e72;
            --shadow:           rgba(0,0,0,0.35);
            --task-card-border: rgba(255,255,255,0.15);

            --export-header-bg:  #1e2d3d;
            --time-adjust-bg:    #2a3a4a;
            --tutorial-bg:       rgba(0,0,0,0.88);
            --tutorial-content-bg: #1e2d3d;
            --logo-fill:         #d8e3f0;
            --logo-accent:       #5a9fd4;
            --auth-bg: linear-gradient(135deg,#080e18 0%,#0f1e30 50%,#08141e 100%);
            --google-btn:        #1e2d3d;
            --google-btn-border: #2a3a4a;
        }

        /* ══════════════════════════════════════════
           RESET & BASE
        ══════════════════════════════════════════ */
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        html {
            height: 100%;
            font-size: 16px;
        }

        body {
            font-family: 'Cairo', -apple-system, system-ui, sans-serif;
            background-color: var(--bg);
            color: var(--text-primary);
            transition: background-color 0.35s cubic-bezier(.4,0,.2,1), color 0.35s cubic-bezier(.4,0,.2,1);
            min-height: 100vh;
            overflow-x: hidden;
        }

        /* ══ Global Animation System ════════════════════════════ */

        /* ── Keyframes ── */
        @keyframes fadeInUp {
            from { opacity:0; transform:translateY(20px) scale(0.97); }
            to   { opacity:1; transform:translateY(0)    scale(1); }
        }
        @keyframes fadeInDown {
            from { opacity:0; transform:translateY(-14px) scale(0.97); }
            to   { opacity:1; transform:translateY(0)     scale(1); }
        }
        @keyframes fadeIn {
            from { opacity:0; }
            to   { opacity:1; }
        }
        @keyframes scaleIn {
            0%   { opacity:0; transform:scale(.7); }
            70%  { transform:scale(1.08); }
            100% { opacity:1; transform:scale(1); }
        }
        @keyframes slideInRight {
            from { opacity:0; transform:translateX(24px); }
            to   { opacity:1; transform:translateX(0); }
        }
        @keyframes slideInLeft {
            from { opacity:0; transform:translateX(-24px); }
            to   { opacity:1; transform:translateX(0); }
        }
        @keyframes slideUp {
            from { opacity:0; transform:translateY(40px) scale(0.96); }
            to   { opacity:1; transform:translateY(0)    scale(1); }
        }
        @keyframes slideDown {
            from { opacity:0; transform:translateY(-40px) scale(0.96); }
            to   { opacity:1; transform:translateY(0)     scale(1); }
        }
        @keyframes ripple {
            from { transform:scale(0); opacity:0.55; }
            to   { transform:scale(4.5); opacity:0; }
        }
        @keyframes taskPop {
            0%   { transform:scale(0.5) translateY(8px); opacity:0; }
            60%  { transform:scale(1.06); opacity:1; }
            80%  { transform:scale(0.97); }
            100% { transform:scale(1) translateY(0); opacity:1; }
        }
        @keyframes taskDelete {
            0%   { transform:scale(1); opacity:1; max-height:200px; }
            40%  { transform:scale(1.04) translateX(4px); opacity:0.7; }
            100% { transform:scale(0.7) translateX(30px); opacity:0; max-height:0; }
        }
        @keyframes shimmer {
            0%   { background-position:-200% 0; }
            100% { background-position:200% 0; }
        }
        @keyframes pulse {
            0%,100% { transform:scale(1);    opacity:1; }
            50%     { transform:scale(1.12); opacity:0.75; }
        }
        @keyframes spin {
            to { transform:rotate(360deg); }
        }
        @keyframes bounceIn {
            0%   { transform:scale(0.3); opacity:0; }
            50%  { transform:scale(1.08); opacity:1; }
            70%  { transform:scale(0.95); }
            100% { transform:scale(1); }
        }
        @keyframes toastSlideUp {
            from { opacity:0; transform:translateY(20px) scale(0.94); }
            to   { opacity:1; transform:translateY(0)    scale(1); }
        }
        @keyframes toastSlideDown {
            from { opacity:1; transform:translateY(0)    scale(1); }
            to   { opacity:0; transform:translateY(16px) scale(0.94); }
        }
        @keyframes modalOverlayIn {
            from { opacity:0; backdrop-filter:blur(0px); }
            to   { opacity:1; backdrop-filter:blur(8px); }
        }
        @keyframes popupBounce {
            0%   { opacity:0; transform:scale(0.75) translateY(8px); }
            65%  { transform:scale(1.04); }
            100% { opacity:1; transform:scale(1) translateY(0); }
        }
        @keyframes headerSlide {
            from { opacity:0; transform:translateY(-100%); }
            to   { opacity:1; transform:translateY(0); }
        }
        @keyframes stagger {
            from { opacity:0; transform:translateY(12px) scale(0.95); }
            to   { opacity:1; transform:translateY(0)    scale(1); }
        }
        @keyframes colorPulse {
            0%,100% { filter:brightness(1); }
            50%     { filter:brightness(1.15); }
        }
        @keyframes floatY {
            0%,100% { transform:translateY(0px); }
            50%     { transform:translateY(-5px); }
        }
        @keyframes darkToggle {
            0%   { transform:rotate(0deg)   scale(1); }
            30%  { transform:rotate(-20deg) scale(1.25); }
            60%  { transform:rotate(15deg)  scale(0.9); }
            100% { transform:rotate(0deg)   scale(1); }
        }

        /* ══ Smooth global transitions ══════════════════════════ */
        *, *::before, *::after {
            transition-property: background-color, border-color, color, box-shadow, opacity;
            transition-duration: 0.22s;
            transition-timing-function: cubic-bezier(.4,0,.2,1);
        }
        /* reset للعناصر التي لها animation خاص */
        [class*="task-card"], [class*="btn-"], .day-toggle-btn,
        .tp-arr, .ob-dot, .modal, header {
            transition: none;
        }
        /* ── App Screen entrance */
        #appScreen.visible {
            animation: fadeIn 0.4s cubic-bezier(.4,0,.2,1) both;
        }

        /* ── Header */
        header {
            animation: fadeInDown 0.45s cubic-bezier(.16,1,.3,1) both;
        }

        /* ── Header buttons — smooth lift on hover */
        .btn-add, .btn-export, .btn-lang, .btn-darkmode,
        .btn-timeline, .btn-tasks-list, .btn-help {
            transition: transform 0.18s cubic-bezier(.34,1.56,.64,1),
                        box-shadow 0.18s ease,
                        background-color 0.2s ease,
                        opacity 0.15s ease;
            position: relative;
            overflow: hidden;
        }
        .btn-add:hover, .btn-export:hover, .btn-lang:hover,
        .btn-darkmode:hover, .btn-timeline:hover, .btn-tasks-list:hover {
            transform: translateY(-2px) scale(1.04);
            box-shadow: 0 6px 16px rgba(0,0,0,0.18);
        }
        .btn-add:active, .btn-export:active, .btn-lang:active,
        .btn-darkmode:active, .btn-timeline:active, .btn-tasks-list:active {
            transform: translateY(0) scale(0.95) !important;
            box-shadow: none !important;
            transition-duration: 0.08s !important;
        }

        /* ── Ripple effect على الأزرار */
        .btn-ripple {
            position: absolute;
            border-radius: 50%;
            width: 40px; height: 40px;
            margin-top: -20px; margin-left: -20px;
            background: rgba(255,255,255,0.35);
            pointer-events: none;
            animation: ripple 0.55s cubic-bezier(.4,0,.2,1) forwards;
        }

        /* ── Grid entrance — stagger على الأعمدة */
        .grid-header {
            animation: fadeInDown 0.4s cubic-bezier(.16,1,.3,1) both;
        }
        .grid-header:nth-child(1) { animation-delay: 0.04s; }
        .grid-header:nth-child(2) { animation-delay: 0.08s; }
        .grid-header:nth-child(3) { animation-delay: 0.12s; }
        .grid-header:nth-child(4) { animation-delay: 0.16s; }
        .grid-header:nth-child(5) { animation-delay: 0.20s; }
        .grid-header:nth-child(6) { animation-delay: 0.24s; }
        .grid-header:nth-child(7) { animation-delay: 0.28s; }
        .grid-header:nth-child(8) { animation-delay: 0.32s; }

        /* ── Task cards */
        .task-card {
            transition: transform 0.2s cubic-bezier(.34,1.56,.64,1),
                        box-shadow 0.2s ease,
                        opacity 0.15s ease,
                        filter 0.2s ease;
            will-change: transform;
        }
        .task-card:hover {
            transform: scale(1.03) translateY(-1px) !important;
            box-shadow: 0 4px 14px rgba(0,0,0,0.28) !important;
            z-index: 20 !important;
            opacity: 1 !important;
            filter: brightness(1.08);
        }
        .task-card:active {
            transform: scale(0.96) !important;
            transition-duration: 0.08s !important;
        }
        .task-card.new-task {
            animation: taskPop 0.4s cubic-bezier(.34,1.56,.64,1) both;
        }

        /* ── Grid cells */
        .grid-cell {
            transition: background-color 0.18s ease;
        }
        .grid-cell:hover {
            transition: background-color 0.1s ease;
        }

        /* ── Modal */
        .modal {
            transition: background-color 0.25s ease, backdrop-filter 0.25s ease;
        }
        .modal[style*="flex"] .modal-content {
            animation: slideUp 0.38s cubic-bezier(.16,1,.3,1) both;
        }
        .modal-content {
            transition: transform 0.25s cubic-bezier(.4,0,.2,1);
        }

        /* ── Day toggle buttons */
        .day-toggle-btn {
            transition: all 0.2s cubic-bezier(.34,1.56,.64,1) !important;
        }
        .day-toggle-btn:hover {
            transform: translateY(-2px) scale(1.06);
        }
        .day-toggle-btn:active {
            transform: scale(0.92) !important;
            transition-duration: 0.08s !important;
        }
        .day-toggle-btn.active {
            animation: scaleIn 0.25s cubic-bezier(.34,1.56,.64,1);
        }

        /* ── Day-time rows entrance */
        .day-time-row {
            animation: fadeInUp 0.3s cubic-bezier(.16,1,.3,1) both;
        }

        /* ── Range controls */
        .range-item select {
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }
        .range-item select:focus {
            border-color: var(--btn-primary-bg);
            box-shadow: 0 0 0 3px rgba(61,90,128,0.15);
            outline: none;
        }

        /* ── User bar */
        .user-bar {
            animation: fadeInDown 0.4s cubic-bezier(.16,1,.3,1) 0.05s both;
        }

        /* ── Tasks panel */
        .tasks-panel {
            transition: transform 0.38s cubic-bezier(.16,1,.3,1),
                        opacity 0.3s ease;
        }

        /* ── Toast upgrade */
        #toast {
            transition: transform 0.38s cubic-bezier(.16,1,.3,1),
                        opacity 0.3s ease;
            border-radius: 16px !important;
        }
        #toast.show {
            animation: none;
        }

        /* ── Dark mode toggle */
        #darkModeToggle {
            transition: transform 0.4s cubic-bezier(.34,1.56,.64,1),
                        background 0.3s ease !important;
        }
        #darkModeToggle:hover {
            transform: rotate(20deg) scale(1.1) !important;
        }
        #darkModeToggle:active {
            transform: rotate(-10deg) scale(0.9) !important;
        }

        /* ── Form inputs focus */
        .form-group input, .form-group select {
            transition: border-color 0.2s ease,
                        box-shadow 0.2s ease,
                        background 0.2s ease;
        }
        .form-group input:focus, .form-group select:focus {
            border-color: var(--btn-primary-bg) !important;
            box-shadow: 0 0 0 3px rgba(61,90,128,0.15);
            outline: none;
        }

        /* ── Auth inputs focus */
        .auth-input-group input:focus {
            box-shadow: 0 0 0 3px rgba(59,130,246,0.2);
        }

        /* ── Time picker arrows */
        .tp-arr {
            transition: transform 0.15s cubic-bezier(.34,1.56,.64,1),
                        background 0.15s ease,
                        box-shadow 0.15s ease !important;
        }
        .tp-arr:hover {
            transform: scale(1.22);
            box-shadow: 0 2px 8px rgba(0,0,0,0.15);
        }
        .tp-arr:active {
            transform: scale(0.88) !important;
            transition-duration: 0.07s !important;
        }

        /* ══ Header — احترافي ════════════════════════════════ */
        header {
            animation: headerSlide 0.5s cubic-bezier(.16,1,.3,1) both;
        }

        /* ══ App Screen ══════════════════════════════════════ */
        #appScreen.visible {
            animation: fadeIn 0.45s cubic-bezier(.4,0,.2,1) both;
        }

        /* ══ Header Buttons ══════════════════════════════════ */
        .btn-add, .btn-export, .btn-lang, .btn-darkmode,
        .btn-timeline, .btn-tasks-list, .btn-help {
            transition: transform 0.2s cubic-bezier(.34,1.56,.64,1),
                        box-shadow 0.2s ease,
                        background-color 0.22s ease,
                        filter 0.2s ease !important;
            position: relative;
            overflow: hidden;
        }
        .btn-add:hover, .btn-export:hover, .btn-lang:hover,
        .btn-darkmode:hover, .btn-timeline:hover,
        .btn-tasks-list:hover, .btn-help:hover {
            transform: translateY(-3px) scale(1.07);
            box-shadow: 0 8px 20px rgba(0,0,0,0.22);
            filter: brightness(1.1);
        }
        .btn-add:active, .btn-export:active, .btn-lang:active,
        .btn-darkmode:active, .btn-timeline:active,
        .btn-tasks-list:active, .btn-help:active {
            transform: translateY(1px) scale(0.92) !important;
            box-shadow: 0 1px 4px rgba(0,0,0,0.12) !important;
            transition-duration: 0.07s !important;
        }

        /* ══ Ripple ══════════════════════════════════════════ */
        .btn-ripple {
            position: absolute;
            border-radius: 50%;
            width: 44px; height: 44px;
            margin-top: -22px; margin-left: -22px;
            background: rgba(255,255,255,0.38);
            pointer-events: none;
            animation: ripple 0.6s cubic-bezier(.4,0,.2,1) forwards;
        }

        /* ══ Dark mode toggle ════════════════════════════════ */
        #darkModeToggle {
            transition: transform 0.45s cubic-bezier(.34,1.56,.64,1),
                        background 0.3s ease !important;
        }
        #darkModeToggle:hover {
            transform: rotate(22deg) scale(1.15) !important;
        }
        #darkModeToggle.toggling {
            animation: darkToggle 0.5s cubic-bezier(.34,1.56,.64,1);
        }

        /* ══ Grid headers stagger ════════════════════════════ */
        .grid-header {
            animation: stagger 0.42s cubic-bezier(.16,1,.3,1) both;
        }
        .grid-header:nth-child(1)  { animation-delay:0.03s; }
        .grid-header:nth-child(2)  { animation-delay:0.07s; }
        .grid-header:nth-child(3)  { animation-delay:0.11s; }
        .grid-header:nth-child(4)  { animation-delay:0.15s; }
        .grid-header:nth-child(5)  { animation-delay:0.19s; }
        .grid-header:nth-child(6)  { animation-delay:0.23s; }
        .grid-header:nth-child(7)  { animation-delay:0.27s; }
        .grid-header:nth-child(8)  { animation-delay:0.31s; }

        /* ══ Task cards ══════════════════════════════════════ */
        .task-card {
            transition: transform 0.22s cubic-bezier(.34,1.56,.64,1),
                        box-shadow 0.22s ease,
                        opacity 0.18s ease,
                        filter 0.22s ease !important;
            will-change: transform;
            cursor: pointer;
        }
        .task-card:hover {
            transform: scale(1.05) translateY(-2px) !important;
            box-shadow: 0 8px 24px rgba(0,0,0,0.3) !important;
            z-index: 25 !important;
            filter: brightness(1.1) saturate(1.15);
        }
        .task-card:active {
            transform: scale(0.94) !important;
            transition-duration: 0.08s !important;
        }
        .task-card.new-task {
            animation: taskPop 0.45s cubic-bezier(.34,1.56,.64,1) both;
        }
        .task-card.deleting {
            animation: taskDelete 0.35s cubic-bezier(.4,0,.2,1) forwards;
            pointer-events: none;
        }

        /* ══ Grid cells ══════════════════════════════════════ */
        .grid-cell {
            transition: background-color 0.2s ease;
        }
        .grid-cell:hover {
            background-color: rgba(61,90,128,0.04) !important;
        }

        /* ══ Modal ═══════════════════════════════════════════ */
        .modal {
            transition: background-color 0.3s ease;
        }
        .modal[style*="flex"] .modal-content {
            animation: slideUp 0.4s cubic-bezier(.16,1,.3,1) both;
        }

        /* ══ Task Popup ══════════════════════════════════════ */
        .task-popup {
            animation: popupBounce 0.28s cubic-bezier(.34,1.56,.64,1) both !important;
        }
        .task-popup-btn {
            transition: transform 0.18s cubic-bezier(.34,1.56,.64,1),
                        box-shadow 0.18s ease,
                        filter 0.18s ease !important;
        }
        .task-popup-btn:hover {
            transform: translateY(-2px) scale(1.04);
            box-shadow: 0 5px 14px rgba(0,0,0,0.2);
        }
        .task-popup-btn:active {
            transform: scale(0.92) !important;
            transition-duration: 0.07s !important;
        }

        /* ══ Day toggle buttons ══════════════════════════════ */
        .day-toggle-btn {
            transition: all 0.22s cubic-bezier(.34,1.56,.64,1) !important;
            position: relative;
            overflow: hidden;
        }
        .day-toggle-btn:hover {
            transform: translateY(-3px) scale(1.08);
            box-shadow: 0 6px 16px rgba(0,0,0,0.15);
        }
        .day-toggle-btn:active {
            transform: scale(0.88) !important;
            transition-duration: 0.07s !important;
        }
        .day-toggle-btn.active {
            animation: scaleIn 0.28s cubic-bezier(.34,1.56,.64,1);
        }

        /* ══ Day-time rows ═══════════════════════════════════ */
        .day-time-row {
            animation: fadeInUp 0.32s cubic-bezier(.16,1,.3,1) both;
        }
        .day-time-row:nth-child(1) { animation-delay:0.04s; }
        .day-time-row:nth-child(2) { animation-delay:0.09s; }
        .day-time-row:nth-child(3) { animation-delay:0.14s; }
        .day-time-row:nth-child(4) { animation-delay:0.19s; }
        .day-time-row:nth-child(5) { animation-delay:0.24s; }
        .day-time-row:nth-child(6) { animation-delay:0.29s; }
        .day-time-row:nth-child(7) { animation-delay:0.34s; }

        /* ══ Form inputs ══════════════════════════════════════ */
        .form-group input,
        .form-group select,
        .form-group textarea {
            transition: border-color 0.22s ease,
                        box-shadow 0.22s ease,
                        background 0.22s ease,
                        transform 0.18s cubic-bezier(.34,1.56,.64,1) !important;
        }
        .form-group input:focus,
        .form-group select:focus {
            border-color: var(--btn-primary-bg) !important;
            box-shadow: 0 0 0 4px rgba(61,90,128,0.18) !important;
            transform: translateY(-1px);
            outline: none;
        }

        /* ══ Range selects ═══════════════════════════════════ */
        .range-item select {
            transition: border-color 0.2s ease, box-shadow 0.2s ease,
                        transform 0.18s ease !important;
        }
        .range-item select:focus {
            border-color: var(--btn-primary-bg);
            box-shadow: 0 0 0 3px rgba(61,90,128,0.15);
            outline: none;
        }

        /* ══ Toast ═══════════════════════════════════════════ */
        #toast {
            border-radius: 18px !important;
            transition: none !important;
        }
        #toast.show {
            animation: toastSlideUp 0.38s cubic-bezier(.16,1,.3,1) both !important;
        }
        #toast.hide {
            animation: toastSlideDown 0.3s cubic-bezier(.4,0,.2,1) forwards !important;
        }

        /* ══ Tasks panel slide ════════════════════════════════ */
        .tasks-panel {
            transition: transform 0.4s cubic-bezier(.16,1,.3,1),
                        opacity 0.32s ease !important;
        }
        .tasks-panel.open {
            transform: translateX(0) !important;
            opacity: 1 !important;
        }

        /* ══ Timeline bottom sheet ═══════════════════════════ */
        .timeline-sheet {
            transition: transform 0.42s cubic-bezier(.16,1,.3,1),
                        opacity 0.35s ease !important;
        }

        /* ══ Onboarding dots ══════════════════════════════════ */
        .ob-dot {
            transition: all 0.3s cubic-bezier(.34,1.56,.64,1) !important;
        }
        .ob-dot:hover {
            transform: scale(1.3);
        }
        .ob-dot.active {
            transform: scaleX(1);
        }

        /* ══ Auth inputs ════════════════════════════════════ */
        .auth-input-group input {
            transition: border-color 0.22s ease,
                        box-shadow 0.22s ease,
                        transform 0.18s ease !important;
        }
        .auth-input-group input:focus {
            box-shadow: 0 0 0 4px rgba(59,130,246,0.22);
            transform: translateY(-1px);
        }

        /* ══ Auth tabs ══════════════════════════════════════ */
        .auth-tab {
            transition: all 0.24s cubic-bezier(.34,1.56,.64,1) !important;
        }
        .auth-tab:hover {
            transform: translateY(-1px);
        }
        .auth-tab.active {
            animation: scaleIn 0.25s cubic-bezier(.34,1.56,.64,1);
        }

        /* ══ Welcome message moon ═══════════════════════════ */
        .welcome-moon {
            animation: floatY 3.5s ease-in-out infinite;
        }

        /* ══ Schedule title input ══════════════════════════ */
        .schedule-title-input {
            transition: border-color 0.22s ease, opacity 0.22s ease !important;
        }
        .schedule-title-input:focus {
            border-color: var(--btn-primary-bg) !important;
            opacity: 1 !important;
        }

        /* ══ Copy time btn ═════════════════════════════════ */
        .copy-time-btn {
            transition: all 0.2s cubic-bezier(.34,1.56,.64,1) !important;
        }
        .copy-time-btn:hover {
            transform: scale(1.08) translateY(-1px);
            color: var(--btn-primary-bg) !important;
        }
        .copy-time-btn:active {
            transform: scale(0.92) !important;
        }

        /* ══ ampm buttons ══════════════════════════════════ */
        .tp-ampm-btn {
            transition: all 0.2s cubic-bezier(.34,1.56,.64,1) !important;
        }
        .tp-ampm-btn:hover {
            transform: scale(1.1);
        }
        .tp-ampm-btn.active {
            animation: scaleIn 0.22s cubic-bezier(.34,1.56,.64,1);
        }

        /* ══ @media reduce motion ══════════════════════════ */
        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after {
                animation-duration: 0.01ms !important;
                animation-iteration-count: 1 !important;
                transition-duration: 0.01ms !important;
            }
        }

        /* ── Color input */
        #taskColor {
            transition: box-shadow 0.2s ease, transform 0.15s ease;
            cursor: pointer;
        }
        #taskColor:hover {
            transform: scale(1.05);
            box-shadow: 0 2px 8px rgba(0,0,0,0.2);
        }

        /* ── Scrollbar styling */
        .grid-wrapper::-webkit-scrollbar { width:5px; height:5px; }
        .grid-wrapper::-webkit-scrollbar-track { background:transparent; }
        .grid-wrapper::-webkit-scrollbar-thumb {
            background: var(--border);
            border-radius: 99px;
            transition: background 0.2s;
        }
        .grid-wrapper::-webkit-scrollbar-thumb:hover { background: var(--text-secondary); }

        /* ── Loading skeleton for tasks */
        .task-skeleton {
            background: linear-gradient(90deg,
                var(--cell-bg) 25%,
                var(--border) 50%,
                var(--cell-bg) 75%
            );
            background-size: 200% 100%;
            animation: shimmer 1.2s infinite;
            border-radius: 3px;
        }

        /* ── Avatar pulse when online */
        .avatar {
            transition: transform 0.2s cubic-bezier(.34,1.56,.64,1),
                        box-shadow 0.2s ease;
        }
        .avatar:hover {
            transform: scale(1.12);
            box-shadow: 0 2px 10px rgba(0,0,0,0.2);
        }

        /* ── Schedule title input */
        .schedule-title-input {
            transition: border-bottom-color 0.25s ease,
                        letter-spacing 0.2s ease;
        }
        .schedule-title-input:focus {
            letter-spacing: 0.3px;
        }

        /* ── Popup card */
        .task-popup {
            transition: opacity 0.2s ease, transform 0.2s cubic-bezier(.16,1,.3,1);
        }

        /* ── Copy time button */
        .copy-time-btn {
            transition: all 0.18s cubic-bezier(.34,1.56,.64,1) !important;
        }
        .copy-time-btn:hover {
            transform: scale(1.08) !important;
        }
        .copy-time-btn:active {
            transform: scale(0.92) !important;
        }

        /* ── Google calendar button */
        .btn-google-connect {
            transition: all 0.2s cubic-bezier(.34,1.56,.64,1) !important;
        }
        .btn-google-connect:hover {
            transform: translateY(-1px) scale(1.03) !important;
            box-shadow: 0 4px 12px rgba(0,0,0,0.15) !important;
        }

        /* ── Logout button */
        .btn-logout {
            transition: all 0.18s ease !important;
        }
        .btn-logout:hover {
            transform: scale(1.05) !important;
            box-shadow: 0 3px 10px rgba(220,38,38,0.25) !important;
        }

        /* ── Badge */
        .badge {
            animation: scaleIn 0.25s cubic-bezier(.34,1.56,.64,1);
        }

        /* ── Onboarding dots */
        .ob-dot {
            transition: all 0.3s cubic-bezier(.34,1.56,.64,1) !important;
        }

        /* Reduce motion for accessibility */
        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after {
                animation-duration: 0.01ms !important;
                transition-duration: 0.01ms !important;
            }
        }

        /* ══════════════════════════════════════════
           AUTH SCREEN
        ══════════════════════════════════════════ */
        #authScreen {
            display: none;
            position: fixed; inset: 0;
            background: var(--auth-bg);
            z-index: 9999;
            justify-content: center;
            align-items: center;
            padding: 16px;
            overflow-y: auto;
        }
        #authScreen.visible { display: flex; }

        .auth-card {
            background: rgba(255,255,255,0.07);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            border: 1px solid rgba(255,255,255,0.15);
            border-radius: 24px;
            padding: 28px 24px;
            width: 100%;
            max-width: 420px;
            box-shadow: 0 25px 60px rgba(0,0,0,0.5);
            animation: authSlideIn 0.5s cubic-bezier(.16,1,.3,1);
        }
        @keyframes authSlideIn {
            from { opacity:0; transform:translateY(30px) scale(.96); }
            to   { opacity:1; transform:translateY(0) scale(1); }
        }
        .auth-logo { text-align: center; margin-bottom: 20px; }
        .auth-logo svg { height: 52px; width: auto; margin-bottom: 8px; }
        .auth-logo h2 { color:#fff; font-size:1.5rem; font-weight:900; letter-spacing:-0.5px; }
        .auth-logo p { color:rgba(255,255,255,0.55); font-size:0.8rem; margin-top:4px; }

        .auth-tabs { display:flex; background:rgba(0,0,0,0.25); border-radius:10px; padding:3px; margin-bottom:18px; }
        .auth-tab { flex:1; padding:8px; border:none; background:transparent; color:rgba(255,255,255,0.55); font-family:'Cairo',sans-serif; font-size:13px; font-weight:700; border-radius:8px; cursor:pointer; transition:all 0.25s; }
        .auth-tab.active { background:rgba(59,130,246,0.85); color:#fff; box-shadow:0 3px 12px rgba(59,130,246,0.5); }

        .auth-form { display:flex; flex-direction:column; gap:10px; }
        .auth-input-group label { display:block; font-size:11px; font-weight:700; color:rgba(255,255,255,0.6); margin-bottom:4px; }
        .auth-input-group input { width:100%; padding:10px 14px; background:rgba(255,255,255,0.08); border:1px solid rgba(255,255,255,0.15); border-radius:10px; color:#fff; font-family:'Cairo',sans-serif; font-size:14px; outline:none; transition:border-color 0.2s,background 0.2s; }
        .auth-input-group input::placeholder { color:rgba(255,255,255,0.3); }
        .auth-input-group input:focus { border-color:#3b82f6; background:rgba(59,130,246,0.1); }

        .auth-submit-btn { padding:12px; border:none; border-radius:12px; background:linear-gradient(135deg,#3b82f6,#1d4ed8); color:#fff; font-family:'Cairo',sans-serif; font-size:14px; font-weight:700; cursor:pointer; box-shadow:0 4px 15px rgba(59,130,246,0.4); transition:transform 0.15s,box-shadow 0.15s; margin-top:4px; }
        .auth-submit-btn:hover { transform:translateY(-1px); box-shadow:0 6px 20px rgba(59,130,246,0.5); }
        .auth-submit-btn:active { transform:translateY(0); }
        .auth-submit-btn:disabled { opacity:0.6; cursor:not-allowed; transform:none; }

        .auth-error { background:rgba(239,68,68,0.2); border:1px solid rgba(239,68,68,0.4); color:#fca5a5; padding:8px 12px; border-radius:8px; font-size:12px; text-align:center; display:none; }
        .auth-error.visible { display:block; }

        /* ── زر اللغة في صفحة Auth ── */
        .auth-lang-btn {
            position: absolute;
            top: 16px;
            left: 16px;
            padding: 6px 14px;
            border-radius: 20px;
            border: 1.5px solid rgba(255,255,255,0.25);
            background: rgba(255,255,255,0.1);
            color: rgba(255,255,255,0.85);
            font-family: 'Cairo', sans-serif;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            backdrop-filter: blur(8px);
            transition: all 0.2s;
            z-index: 10;
            letter-spacing: 0.5px;
        }
        .auth-lang-btn:hover {
            background: rgba(255,255,255,0.2);
            border-color: rgba(255,255,255,0.4);
            transform: scale(1.05);
        }

        /* ── Features panel (تظهر في Register فقط) ── */
        .auth-features {
            margin-top: 14px;
            display: none;
        }
        .auth-features.visible { display: block; }
        .auth-features-title {
            font-size: 11px;
            font-weight: 700;
            color: rgba(255,255,255,0.45);
            text-align: center;
            letter-spacing: 1px;
            text-transform: uppercase;
            margin-bottom: 10px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .auth-features-title::before,
        .auth-features-title::after {
            content: '';
            flex: 1;
            height: 1px;
            background: rgba(255,255,255,0.12);
        }
        .auth-features-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 6px;
        }
        .auth-feature-item {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 9px 10px;
            background: rgba(255,255,255,0.05);
            border-radius: 11px;
            border: 1px solid rgba(255,255,255,0.09);
            transition: background 0.2s;
        }
        .auth-feature-item:hover { background: rgba(255,255,255,0.09); }
        .auth-feature-ico {
            font-size: 20px;
            flex-shrink: 0;
            width: 28px;
            text-align: center;
        }
        .auth-feature-text {
            font-size: 10.5px;
            font-weight: 700;
            color: rgba(255,255,255,0.82);
            line-height: 1.3;
        }
        .auth-feature-text small {
            display: block;
            font-weight: 400;
            color: rgba(255,255,255,0.4);
            font-size: 9px;
            margin-top: 2px;
        }

        /* ── Footer — سلطان الحجري ── */
        .app-footer {
            text-align: center;
            padding: 10px 16px 14px;
            color: rgba(255,255,255,0.3);
            font-size: 10px;
            line-height: 1.7;
            flex-shrink: 0;
        }
        .app-footer a {
            color: rgba(255,255,255,0.5);
            text-decoration: none;
            font-weight: 700;
            transition: color 0.2s;
        }
        .app-footer a:hover { color: rgba(255,255,255,0.9); }
        .app-footer-dev {
            font-weight: 700;
            color: rgba(255,255,255,0.45);
            font-size: 10.5px;
        }

        /* Footer للـ App Screen */
        .main-footer {
            text-align: center;
            padding: 6px 12px 8px;
            border-top: 1px solid var(--border);
            background: var(--surface);
            flex-shrink: 0;
            font-size: 10px;
            color: var(--text-secondary);
            line-height: 1.6;
        }
        .main-footer a {
            color: var(--btn-primary-bg);
            text-decoration: none;
            font-weight: 700;
        }
        .main-footer a:hover { text-decoration: underline; }

        /* ══════════════════════════════════════════
           APP SCREEN — FULL VIEWPORT LAYOUT
        ══════════════════════════════════════════ */
        #appScreen { display: none; }
        #appScreen.visible {
            display: flex;
            flex-direction: column;
            height: 100vh;
            overflow: hidden;
        }

        /* شريط المستخدم */
        .user-bar {
            display: flex;
            align-items: center;
            gap: 6px;
            padding: 5px 10px;
            background: var(--surface);
            border-bottom: 1px solid var(--border);
            justify-content: space-between;
            flex-shrink: 0;
            flex-wrap: wrap;
            min-height: 44px;
        }
        .user-info { display:flex; align-items:center; gap:8px; min-width:0; }
        .avatar { width:30px; height:30px; border-radius:50%; display:flex; align-items:center; justify-content:center; color:#fff; font-size:13px; font-weight:700; flex-shrink:0; }
        .user-name { font-size:12px; font-weight:700; color:var(--text-primary); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; max-width:120px; }
        .user-actions { display:flex; gap:4px; flex-wrap:wrap; }

        .btn-google-connect { padding:5px 8px; border-radius:7px; border:1px solid var(--google-btn-border); background:var(--google-btn); color:var(--text-primary); font-family:'Cairo',sans-serif; font-size:10px; font-weight:700; cursor:pointer; display:flex; align-items:center; gap:4px; transition:all 0.2s; white-space:nowrap; }
        .btn-google-connect:hover { box-shadow:0 2px 8px var(--shadow); }
        .btn-google-connect.connected { background:#dcfce7; border-color:#16a34a; color:#15803d; }

        .btn-logout { padding:5px 8px; border-radius:7px; border:none; background:#fee2e2; color:#dc2626; font-family:'Cairo',sans-serif; font-size:10px; font-weight:700; cursor:pointer; transition:all 0.2s; white-space:nowrap; }
        .btn-logout:hover { background:#fecaca; }

        .google-sync-badge { display:inline-flex; align-items:center; gap:3px; background:#dcfce7; color:#15803d; border-radius:999px; padding:2px 6px; font-size:9px; font-weight:700; }

        /* الحاوية الرئيسية */
        .container {
            flex: 1;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            background: var(--surface);
        }

        /* الهيدر */
        header {
            padding: 8px 12px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            border-bottom: 2px solid var(--border);
            background: var(--surface);
            flex-shrink: 0;
            gap: 8px;
            flex-wrap: wrap;
        }
        .brand { display:flex; align-items:center; gap:8px; min-width:0; }
        .brand-top { display:flex; align-items:center; gap:8px; }
        .logo-svg { height:30px; width:auto; flex-shrink:0; }
        .brand h3 { font-size:1rem; font-weight:900; white-space:nowrap; }
        .brand-meta { display:flex; flex-direction:column; }
        .brand-meta small { color:var(--text-secondary); font-size:0.7rem; line-height:1.3; }

        .btn-group { display:flex; gap:4px; flex-wrap:nowrap; }

        /* ══ Customizer Panel ══════════════════════════════════ */
        .customizer-overlay {
            display: none;
            position: fixed; inset: 0;
            z-index: 8000;
            background: rgba(10,18,30,0.65);
            backdrop-filter: blur(6px);
            -webkit-backdrop-filter: blur(6px);
        }
        .customizer-overlay.open { display: flex; animation: fadeIn 0.2s ease both; }

        .customizer-panel {
            position: fixed;
            top: 0; left: 0; bottom: 0;
            width: min(360px, 92vw);
            background: var(--surface);
            box-shadow: 4px 0 40px rgba(0,0,0,0.35);
            display: flex;
            flex-direction: column;
            overflow: hidden;
            animation: slideInLeft 0.35s cubic-bezier(.16,1,.3,1) both;
            z-index: 8001;
        }

        .cust-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 18px 18px 14px;
            border-bottom: 1px solid var(--border);
            flex-shrink: 0;
        }
        .cust-header h2 {
            font-size: 16px;
            font-weight: 900;
            color: var(--text-primary);
            margin: 0;
        }
        .cust-close {
            width: 32px; height: 32px;
            border-radius: 50%;
            border: none;
            background: var(--cell-bg);
            color: var(--text-secondary);
            font-size: 16px;
            cursor: pointer;
            display: flex; align-items: center; justify-content: center;
            transition: all 0.18s;
        }
        .cust-close:hover { background: var(--border); color: var(--text-primary); }

        .cust-body {
            flex: 1;
            overflow-y: auto;
            padding: 14px 16px;
            display: flex;
            flex-direction: column;
            gap: 18px;
        }
        .cust-body::-webkit-scrollbar { width: 4px; }
        .cust-body::-webkit-scrollbar-thumb { background: var(--border); border-radius: 99px; }

        /* Section */
        .cust-section { display: flex; flex-direction: column; gap: 10px; }
        .cust-section-title {
            font-size: 10px;
            font-weight: 800;
            color: var(--text-secondary);
            text-transform: uppercase;
            letter-spacing: 1.2px;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .cust-section-title::after {
            content: '';
            flex: 1;
            height: 1px;
            background: var(--border);
        }

        /* Themes row */
        .cust-themes {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 7px;
        }
        .cust-theme-btn {
            border: 2px solid var(--border);
            border-radius: 12px;
            padding: 8px 6px;
            cursor: pointer;
            background: var(--cell-bg);
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 5px;
            transition: all 0.2s;
            font-family: 'Cairo', sans-serif;
            font-size: 10px;
            font-weight: 700;
            color: var(--text-secondary);
        }
        .cust-theme-btn:hover { border-color: var(--btn-primary-bg); color: var(--text-primary); transform: translateY(-1px); }
        .cust-theme-btn.active { border-color: var(--btn-primary-bg); background: rgba(61,90,128,0.1); color: var(--btn-primary-bg); }
        .cust-theme-preview {
            width: 42px; height: 28px;
            border-radius: 6px;
            overflow: hidden;
            display: flex;
            gap: 2px;
            padding: 3px;
            box-sizing: border-box;
        }
        .cust-theme-bar { flex: 1; border-radius: 2px; }

        /* Color row */
        .cust-color-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 10px 12px;
            background: var(--cell-bg);
            border-radius: 11px;
            border: 1px solid var(--border);
        }
        .cust-color-label {
            font-size: 12px;
            font-weight: 700;
            color: var(--text-primary);
            flex: 1;
            min-width: 0;
        }
        .cust-color-label small {
            display: block;
            font-size: 9px;
            font-weight: 400;
            color: var(--text-secondary);
            margin-top: 1px;
        }
        .cust-color-input {
            width: 36px; height: 36px;
            border-radius: 8px;
            border: 2px solid var(--border);
            cursor: pointer;
            padding: 2px;
            background: var(--surface);
            flex-shrink: 0;
        }
        .cust-color-input:hover { border-color: var(--btn-primary-bg); transform: scale(1.08); }

        /* Days grid */
        .cust-days-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 6px;
        }
        .cust-day-item {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 4px;
        }
        .cust-day-label {
            font-size: 9px;
            font-weight: 700;
            color: var(--text-secondary);
            text-align: center;
        }
        .cust-day-swatch {
            width: 32px; height: 32px;
            border-radius: 8px;
            border: 2px solid var(--border);
            cursor: pointer;
            padding: 1px;
            background: var(--surface);
            transition: transform 0.15s;
        }
        .cust-day-swatch:hover { transform: scale(1.12); border-color: var(--btn-primary-bg); }

        /* Slider */
        .cust-slider-row {
            display: flex;
            flex-direction: column;
            gap: 6px;
            padding: 10px 12px;
            background: var(--cell-bg);
            border-radius: 11px;
            border: 1px solid var(--border);
        }
        .cust-slider-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .cust-slider-label {
            font-size: 12px;
            font-weight: 700;
            color: var(--text-primary);
        }
        .cust-slider-val {
            font-size: 11px;
            font-weight: 700;
            color: var(--btn-primary-bg);
            min-width: 28px;
            text-align: end;
        }
        .cust-slider {
            width: 100%;
            accent-color: var(--btn-primary-bg);
            cursor: pointer;
        }

        /* Reset & footer */
        .cust-footer {
            padding: 12px 16px 16px;
            border-top: 1px solid var(--border);
            display: flex;
            gap: 8px;
            flex-shrink: 0;
        }
        .cust-reset-btn {
            flex: 1;
            padding: 11px;
            border-radius: 11px;
            border: 1.5px solid var(--border);
            background: transparent;
            color: var(--text-secondary);
            font-family: 'Cairo', sans-serif;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.18s;
        }
        .cust-reset-btn:hover { border-color: #ef4444; color: #ef4444; }
        .cust-apply-btn {
            flex: 2;
            padding: 11px;
            border-radius: 11px;
            border: none;
            background: var(--btn-primary-bg);
            color: white;
            font-family: 'Cairo', sans-serif;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.18s;
        }
        .cust-apply-btn:hover { filter: brightness(1.1); transform: translateY(-1px); }

        /* زر التخصيص في الهيدر */
        .btn-customize {
            padding: 7px 10px;
            border-radius: 8px;
            font-weight: 700;
            font-size: 13px;
            border: none;
            cursor: pointer;
            background: var(--cell-bg);
            color: var(--text-primary);
            border: 1px solid var(--border);
            font-family: 'Cairo', sans-serif;
            transition: all 0.18s cubic-bezier(.34,1.56,.64,1);
        }
        .btn-customize:hover { border-color: var(--btn-primary-bg); color: var(--btn-primary-bg); transform: translateY(-2px); }
        .btn-add, .btn-export, .btn-lang, .btn-darkmode {
            padding: 7px 10px;
            border-radius: 8px;
            font-weight: 700;
            font-size: 11px;
            border: none;
            cursor: pointer;
            white-space: nowrap;
            font-family: 'Cairo',sans-serif;
            transition: opacity 0.15s, transform 0.1s;
        }
        .btn-add:active, .btn-export:active, .btn-lang:active, .btn-darkmode:active { transform: scale(0.96); }
        .btn-add { background:var(--btn-primary-bg); color:var(--btn-primary-text); }
        .btn-export { background:var(--btn-export-bg); color:white; }
        .btn-lang { background:var(--btn-lang-bg); color:white; }
        .btn-darkmode { background:#4f46e5; color:white; }

        /* ضوابط النطاق الزمني */
        /* ── عنوان الجدول الاختياري ── */
        .schedule-title-bar {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 0 4px 10px;
        }
        .schedule-title-input {
            flex: 1;
            background: transparent;
            border: none;
            border-bottom: 2px dashed var(--border);
            font-family: 'Cairo', sans-serif;
            font-size: 18px;
            font-weight: 700;
            color: var(--text-primary);
            text-align: center;
            padding: 4px 8px;
            outline: none;
            transition: border-color 0.2s;
            direction: inherit;
        }
        .schedule-title-input:focus {
            border-bottom-color: var(--btn-primary-bg);
        }
        .schedule-title-input::placeholder {
            color: var(--text-secondary);
            font-weight: 400;
            font-size: 14px;
        }
        /* العنوان في الجدول المرئي فوق الجدول */
        .schedule-title-display {
            text-align: center;
            font-size: 17px;
            font-weight: 800;
            color: var(--text-primary);
            padding: 6px 0 2px;
            display: none;
            letter-spacing: 0.3px;
        }
        .schedule-title-display.has-title { display: block; }

        /* في صورة التصدير */
        #export-area .export-custom-title {
            font-size: 36px;
            font-weight: 900;
            color: var(--text-primary);
            text-align: center;
            margin: 0 0 16px;
        }


        /* ══ DateTime Bar ══════════════════════════════════════ */
        .datetime-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 6px 14px;
            background: var(--surface);
            border-bottom: 1px solid var(--border);
            flex-shrink: 0;
            direction: rtl;
        }
        .datetime-left {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        /* ── الساعة ── */
        .dt-lcd-wrap {
            display: flex;
            align-items: center;
            gap: 3px;
            direction: ltr;
        }
        .dt-time-group {
            display: flex;
            align-items: center;
            gap: 1px;
        }
        .dt-digits {
            font-size: 22px;
            font-weight: 800;
            color: var(--text-primary);
            font-variant-numeric: tabular-nums;
            min-width: 2ch;
            text-align: center;
            line-height: 1;
            letter-spacing: 0;
        }
        .dt-digits.dt-seconds {
            font-size: 13px;
            font-weight: 600;
            color: var(--text-secondary);
            align-self: flex-end;
            margin-bottom: 1px;
        }
        .dt-colon {
            font-size: 20px;
            font-weight: 700;
            color: var(--text-primary);
            line-height: 1;
            animation: colonBlink 1s step-start infinite;
            padding: 0 1px;
        }
        .dt-colon.dim {
            font-size: 13px;
            color: var(--text-secondary);
            align-self: flex-end;
            margin-bottom: 1px;
        }
        @keyframes colonBlink {
            0%,49%  { opacity: 1; }
            50%,100%{ opacity: 0.2; }
        }
        .dt-ampm {
            font-size: 11px;
            font-weight: 700;
            color: var(--btn-primary-bg);
            align-self: flex-start;
            margin-top: 2px;
            margin-right: 2px;
        }

        /* ── التاريخ والمنطقة ── */
        .datetime-dates {
            display: flex;
            flex-direction: column;
            gap: 1px;
        }
        .datetime-miladi {
            font-size: 10.5px;
            font-weight: 700;
            color: var(--text-primary);
            line-height: 1.4;
            white-space: nowrap;
        }
        .datetime-day {
            font-size: 10px;
            font-weight: 700;
            color: var(--text-secondary);
            background: var(--cell-bg);
            padding: 1px 7px;
            border-radius: 20px;
            border: 1px solid var(--border);
            white-space: nowrap;
            display: inline-block;
        }
        .datetime-tz-btn {
            display: flex;
            align-items: center;
            gap: 5px;
            padding: 4px 10px;
            border-radius: 8px;
            border: 1px solid var(--border);
            background: var(--cell-bg);
            color: var(--text-secondary);
            font-family: 'Cairo', sans-serif;
            font-size: 10px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.18s;
            white-space: nowrap;
        }
        .datetime-tz-btn:hover {
            border-color: var(--btn-primary-bg);
            color: var(--btn-primary-bg);
            background: var(--surface);
        }

        /* TZ Modal */
        .tz-modal-overlay {
            display: none;
            position: fixed; inset: 0;
            z-index: 8500;
            background: rgba(10,18,30,0.7);
            backdrop-filter: blur(6px);
            justify-content: center;
            align-items: center;
            padding: 20px;
        }
        .tz-modal-overlay.open { display: flex; animation: overlayFadeIn 0.22s ease both; }
        .tz-modal {
            background: var(--surface);
            border-radius: 20px;
            padding: 24px 20px;
            width: 100%;
            max-width: 380px;
            box-shadow: 0 24px 60px rgba(0,0,0,0.4);
            animation: popupSpring 0.35s cubic-bezier(.34,1.56,.64,1) both;
        }
        .tz-modal h3 {
            font-size: 16px;
            font-weight: 900;
            color: var(--text-primary);
            margin: 0 0 6px;
            text-align: center;
        }
        .tz-modal p {
            font-size: 11px;
            color: var(--text-secondary);
            text-align: center;
            margin: 0 0 16px;
        }
        .tz-detect-btn {
            width: 100%;
            padding: 11px;
            border-radius: 12px;
            border: none;
            background: var(--btn-primary-bg);
            color: white;
            font-family: 'Cairo', sans-serif;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            margin-bottom: 10px;
            transition: all 0.18s;
        }
        .tz-detect-btn:hover { filter: brightness(1.1); transform: translateY(-1px); }
        .tz-search-input {
            width: 100%;
            padding: 9px 12px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: var(--cell-bg);
            color: var(--text-primary);
            font-family: 'Cairo', sans-serif;
            font-size: 13px;
            outline: none;
            box-sizing: border-box;
            margin-bottom: 8px;
            transition: border-color 0.2s;
            direction: ltr;
        }
        .tz-search-input:focus { border-color: var(--btn-primary-bg); }
        .tz-list {
            max-height: 220px;
            overflow-y: auto;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: var(--cell-bg);
        }
        .tz-item {
            padding: 9px 14px;
            font-size: 12px;
            color: var(--text-primary);
            cursor: pointer;
            border-bottom: 1px solid var(--border);
            transition: background 0.12s;
            direction: ltr;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .tz-item:last-child { border-bottom: none; }
        .tz-item:hover { background: var(--surface); }
        .tz-item.active { background: rgba(61,90,128,0.12); font-weight: 700; }
        .tz-item .tz-offset { font-size: 10px; color: var(--btn-primary-bg); font-weight: 700; }
        .tz-cancel-btn {
            width: 100%;
            margin-top: 10px;
            padding: 10px;
            border-radius: 10px;
            border: 1.5px solid var(--border);
            background: transparent;
            color: var(--text-secondary);
            font-family: 'Cairo', sans-serif;
            font-size: 13px;
            cursor: pointer;
        }

        .range-controls {
            display: flex;
            gap: 0;
            background: var(--surface);
            border-bottom: 1px solid var(--border);
            flex-shrink: 0;
        }
        .range-item {
            display: flex;
            align-items: center;
            gap: 6px;
            padding: 6px 10px;
            flex: 1;
            border-left: 1px solid var(--border);
        }
        .range-item:last-child { border-left: none; }
        .range-item label { font-weight:700; font-size:11px; white-space:nowrap; color:var(--text-secondary); }
        .range-item select { flex:1; padding:4px 6px; border-radius:6px; border:1px solid var(--border); background:var(--surface); color:var(--text-primary); font-size:11px; cursor:pointer; font-family:'Cairo',sans-serif; }

        /* ══════════════════════════════════════════
           GRID — يملأ المساحة المتبقية
        ══════════════════════════════════════════ */
        .grid-wrapper {
            flex: 1;
            overflow: auto;
            position: relative;
            -webkit-overflow-scrolling: touch;
            overscroll-behavior: contain;
        }

        .grid-container {
            display: grid;
            grid-template-columns: 52px repeat(7, minmax(0, 1fr));
            min-width: 480px;
            width: 100%;
        }

        /* ── هيدر الوقت (أول عمود) ── */
        .time-cell {
            background: var(--header-bg);
            padding: 6px 3px;
            text-align: center;
            font-size: 9px;
            font-weight: 700;
            border-left: 1px solid var(--border);
            border-bottom: 1px solid var(--border);
            position: sticky;
            top: 0;
            z-index: 10;
            white-space: nowrap;
            line-height: 1.2;
        }
        .time-cell .time-num {
            display: block;
            font-size: 11px;
            font-weight: 900;
            color: var(--text-primary);
            line-height: 1;
        }
        .time-cell .time-ampm {
            display: block;
            font-size: 8px;
            font-weight: 600;
            line-height: 1;
            margin-top: 1px;
        }
        /* ألوان الوقت حسب الفترة */
        .time-cell.morning   { background: var(--time-morning);   }
        .time-cell.morning   .time-ampm { color: #c07830; }
        .time-cell.noon      { background: var(--time-noon);      }
        .time-cell.noon      .time-ampm { color: #2e8a55; }
        .time-cell.afternoon { background: var(--time-afternoon); }
        .time-cell.afternoon .time-ampm { color: #3a5cb0; }
        .time-cell.evening   { background: var(--time-evening);   }
        .time-cell.evening   .time-ampm { color: #7040c0; }
        .time-cell.night     { background: var(--time-night);     }
        .time-cell.night     .time-ampm { color: #5070a0; }

        /* ── هيدر الأيام ── */
        .grid-header {
            padding: 6px 2px;
            text-align: center;
            font-size: 10px;
            font-weight: 700;
            border-left: 1px solid var(--border);
            border-bottom: 2px solid var(--border);
            position: sticky;
            top: 0;
            z-index: 10;
            white-space: nowrap;
            line-height: 1.3;
        }
        /* أول خلية (هيدر الوقت) */
        .grid-header:first-child {
            background: var(--header-bg);
            color: var(--text-secondary);
            font-size: 9px;
        }
        /* ألوان الأيام */
        .grid-header.day-col-0 { background:var(--day-0); color:var(--day-text-0,#1a5c90); border-bottom-color:var(--day-0-h); }
        .grid-header.day-col-1 { background:var(--day-1); color:var(--day-text-1,#8a4a10); border-bottom-color:var(--day-1-h); }
        .grid-header.day-col-2 { background:var(--day-2); color:var(--day-text-2,#1a6a3a); border-bottom-color:var(--day-2-h); }
        .grid-header.day-col-3 { background:var(--day-3); color:var(--day-text-3,#5a30a0); border-bottom-color:var(--day-3-h); }
        .grid-header.day-col-4 { background:var(--day-4); color:var(--day-text-4,#7a6010); border-bottom-color:var(--day-4-h); }
        .grid-header.day-col-5 { background:var(--day-5); color:var(--day-text-5,#a02050); border-bottom-color:var(--day-5-h); }
        .grid-header.day-col-6 { background:var(--day-6); color:var(--day-text-6,#0a6060); border-bottom-color:var(--day-6-h); }

        .grid-header:first-child, .time-cell { position: sticky; top: 0; z-index: 10; }

        /* ── خلايا الجدول ── */
        .grid-cell {
            height: var(--cell-height, 48px);
            border-left: 1px solid var(--border);
            border-bottom: 1px solid var(--border);
            position: relative;
            background-color: var(--cell-bg);
            transition: background-color 0.12s;
        }
        /* تلوين خلايا الأيام بنفس لون هيدرها بشكل خفيف جداً */
        .grid-cell.day-col-0 { background-color: color-mix(in srgb, var(--day-0) 35%, var(--cell-bg)); }
        .grid-cell.day-col-1 { background-color: color-mix(in srgb, var(--day-1) 35%, var(--cell-bg)); }
        .grid-cell.day-col-2 { background-color: color-mix(in srgb, var(--day-2) 35%, var(--cell-bg)); }
        .grid-cell.day-col-3 { background-color: color-mix(in srgb, var(--day-3) 35%, var(--cell-bg)); }
        .grid-cell.day-col-4 { background-color: color-mix(in srgb, var(--day-4) 35%, var(--cell-bg)); }
        .grid-cell.day-col-5 { background-color: color-mix(in srgb, var(--day-5) 35%, var(--cell-bg)); }
        .grid-cell.day-col-6 { background-color: color-mix(in srgb, var(--day-6) 35%, var(--cell-bg)); }

        /* hover يعمّق اللون قليلاً */
        .grid-cell.day-col-0:hover { background-color: var(--day-0); }
        .grid-cell.day-col-1:hover { background-color: var(--day-1); }
        .grid-cell.day-col-2:hover { background-color: var(--day-2); }
        .grid-cell.day-col-3:hover { background-color: var(--day-3); }
        .grid-cell.day-col-4:hover { background-color: var(--day-4); }
        .grid-cell.day-col-5:hover { background-color: var(--day-5); }
        .grid-cell.day-col-6:hover { background-color: var(--day-6); }

        .task-card {
            position: absolute;
            left: 1px; right: 1px;
            box-sizing: border-box;
            color: white;
            font-size: var(--task-font, 8px);
            padding: 2px 3px;
            border-radius: var(--card-radius, 3px);
            box-shadow: 0 1px 3px rgba(0,0,0,0.25);
            z-index: 5;
            font-weight: 600;
            cursor: pointer;
            border-right: 3px solid rgba(0,0,0,0.2);
            overflow: hidden;
            direction: inherit;
            text-align: start;
            line-height: 1.3;
            transition: opacity 0.15s, transform 0.1s;
        }
        .task-card:hover { opacity: 0.9; transform: scaleX(0.98); }
        .task-card b { display:block; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; font-size:8px; }
        .task-card span.time { display:block; font-size:7px; opacity:0.85; }

        /* ══ Task Info Popup ════════════════════════════════════ */
        /* ══ Task Info Popup — وسط الشاشة دائماً ════════════════ */
        .task-popup-overlay {
            display: none;
            position: fixed; inset: 0;
            z-index: 7000;
            background: rgba(10,18,30,0.62);
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
            justify-content: center;
            align-items: center;
            padding: 20px;
            box-sizing: border-box;
        }
        .task-popup-overlay.open {
            display: flex !important;
            animation: overlayFadeIn 0.22s ease both;
        }
        @keyframes overlayFadeIn {
            from { opacity:0; }
            to   { opacity:1; }
        }

        .task-popup {
            background: var(--surface);
            border-radius: 24px;
            padding: 0;
            width: calc(100% - 32px);
            max-width: 380px;
            box-shadow: 0 32px 80px rgba(0,0,0,0.45), 0 0 0 1px var(--border);
            overflow: hidden;
            animation: popupSpring 0.38s cubic-bezier(.34,1.56,.64,1) both;
            position: relative;
            margin: auto;
        }
        @keyframes popupSpring {
            from { opacity:0; transform: scale(.82) translateY(24px); }
            to   { opacity:1; transform: scale(1)   translateY(0); }
        }
        .task-popup.closing {
            animation: popupClose 0.2s cubic-bezier(.4,0,.6,1) both;
        }
        @keyframes popupClose {
            from { opacity:1; transform: scale(1)    translateY(0); }
            to   { opacity:0; transform: scale(.88)  translateY(12px); }
        }

        /* رأس ملون بلون المهمة */
        .task-popup-header {
            padding: 20px 20px 16px;
            position: relative;
        }
        .task-popup-color-strip {
            position: absolute;
            top:0; left:0; right:0;
            height: 4px;
            border-radius: 0;
        }
        .task-popup-icon {
            font-size: 32px;
            margin-bottom: 8px;
            display: block;
            filter: drop-shadow(0 2px 6px rgba(0,0,0,0.15));
        }
        .task-popup-title {
            font-size: 17px;
            font-weight: 900;
            color: var(--text-primary);
            line-height: 1.3;
            margin-bottom: 6px;
            padding-left: 0;
        }
        .task-popup-cat {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 11px;
            font-weight: 700;
            color: var(--text-secondary);
            background: var(--cell-bg);
            padding: 3px 10px;
            border-radius: 20px;
            border: 1px solid var(--border);
        }

        /* جسم المعلومات */
        .task-popup-body {
            padding: 0 20px 16px;
            display: flex;
            flex-direction: column;
            gap: 8px;
        }
        .task-popup-row {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 10px 12px;
            background: var(--cell-bg);
            border-radius: 12px;
            border: 1px solid var(--border);
        }
        .task-popup-row-icon {
            font-size: 18px;
            flex-shrink: 0;
            width: 28px;
            text-align: center;
        }
        .task-popup-row-content {
            flex: 1;
            min-width: 0;
        }
        .task-popup-row-label {
            font-size: 9px;
            font-weight: 700;
            color: var(--text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 2px;
        }
        .task-popup-row-value {
            font-size: 13px;
            font-weight: 700;
            color: var(--text-primary);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .task-popup-row-value.accent {
            color: var(--btn-primary-bg);
            font-size: 14px;
        }

        /* أزرار */
        .task-popup-actions {
            display: flex;
            gap: 8px;
            padding: 0 20px 20px;
        }
        .task-popup-btn {
            flex: 1;
            padding: 12px 8px;
            border-radius: 12px;
            border: none;
            font-family: 'Cairo', sans-serif;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            transition: transform 0.18s cubic-bezier(.34,1.56,.64,1),
                        box-shadow 0.18s ease,
                        filter 0.15s ease;
        }
        .task-popup-btn:hover {
            transform: translateY(-2px) scale(1.03);
            box-shadow: 0 6px 16px rgba(0,0,0,0.18);
        }
        .task-popup-btn:active {
            transform: scale(0.94) !important;
            transition-duration: 0.08s !important;
        }
        .task-popup-btn-edit {
            background: var(--btn-primary-bg);
            color: white;
            box-shadow: 0 4px 12px rgba(61,90,128,0.35);
        }
        .task-popup-btn-edit:hover {
            filter: brightness(1.1);
        }
        .task-popup-btn-close {
            background: var(--cell-bg);
            color: var(--text-secondary);
            border: 1.5px solid var(--border);
        }

        /* ══════════════════════════════════════════
           MODAL
        ══════════════════════════════════════════ */
        .modal { display:none; position:fixed; inset:0; background:rgba(0,0,0,0.7); justify-content:center; align-items:flex-end; z-index:1000; }
        @media (min-width: 600px) {
            .modal { align-items: center; }
        }
        .modal-content {
            background:var(--surface);
            padding:16px;
            border-radius:20px 20px 0 0;
            width:100%;
            max-width:480px;
            max-height:92vh;
            overflow-y:auto;
            color:var(--text-primary);
            animation: slideUp 0.3s cubic-bezier(.16,1,.3,1);
        }
        @media (min-width: 600px) {
            .modal-content { border-radius:16px; max-height:85vh; }
        }
        @keyframes slideUp {
            from { transform: translateY(100%); opacity: 0; }
            to   { transform: translateY(0);    opacity: 1; }
        }

        .form-group { margin-bottom:10px; }
        .form-group label { display:block; margin-bottom:4px; font-size:12px; font-weight:700; color:var(--text-primary); }
        .form-group input, .form-group select { width:100%; padding:9px 10px; border:1px solid var(--border); border-radius:8px; font-size:14px; background:var(--surface); color:var(--text-primary); font-family:'Cairo',sans-serif; outline:none; transition:border-color 0.2s; }
        .form-group input:focus, .form-group select:focus { border-color:#3b82f6; }

        .color-input-wrapper { display:flex; align-items:center; gap:8px; }
        .color-picker { width:40px; height:36px; padding:2px; cursor:pointer; border:1px solid var(--border); border-radius:6px; background:var(--surface); }

        .days-selector { display:flex; gap:3px; flex-wrap:wrap; margin-bottom:10px; }
        .day-btn { flex:1; min-width:34px; padding:7px 0; border:1px solid var(--border); border-radius:6px; background:var(--surface); color:var(--text-primary); font-size:10px; cursor:pointer; font-family:'Cairo',sans-serif; text-align:center; transition:all 0.15s; }
        .day-btn:active { transform:scale(0.94); }
        .day-btn.active { background:var(--btn-primary-bg); color:var(--btn-primary-text); border-color:var(--btn-primary-bg); }

        .time-adjust-wrapper { display:flex; align-items:center; gap:3px; margin-top:4px; }
        .time-adjust-wrapper input { flex:1; text-align:center; font-size:13px; padding:7px; }
        .time-btn { background:var(--time-adjust-bg); border:1px solid var(--border); color:var(--text-primary); font-size:11px; font-weight:700; width:36px; height:36px; border-radius:6px; cursor:pointer; display:flex; align-items:center; justify-content:center; flex-shrink:0; }

        /* Google banner */
        .gcal-banner { background:linear-gradient(135deg,#f0fdf4,#dcfce7); border:1px solid #86efac; border-radius:10px; padding:9px 12px; margin-bottom:10px; display:flex; align-items:center; gap:8px; font-size:11px; color:#15803d; }
        .dark-mode .gcal-banner { background:linear-gradient(135deg,#14532d,#166534); border-color:#16a34a; color:#86efac; }
        .gcal-banner-icon { font-size:16px; flex-shrink:0; }

        /* ══════════════════════════════════════════
           TUTORIAL MODAL
        ══════════════════════════════════════════ */
        /* ══════════════════════════════════════════
           ONBOARDING MODAL
        ══════════════════════════════════════════ */
        .ob-overlay {
            display: none;
            position: fixed; inset: 0;
            background: rgba(10,18,30,0.88);
            z-index: 9000;
            justify-content: center;
            align-items: center;
            padding: 16px;
            backdrop-filter: blur(6px);
            -webkit-backdrop-filter: blur(6px);
        }
        .ob-overlay.open { display: flex; }

        .ob-card {
            background: var(--surface);
            border-radius: 24px;
            width: 100%;
            max-width: 420px;
            max-height: 92vh;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            box-shadow: 0 30px 80px rgba(0,0,0,0.5);
            animation: obIn 0.45s cubic-bezier(.16,1,.3,1);
        }
        @keyframes obIn {
            from { opacity:0; transform: scale(.92) translateY(30px); }
            to   { opacity:1; transform: scale(1)   translateY(0); }
        }

        /* Progress bar */
        .ob-progress {
            height: 4px;
            background: var(--border);
            flex-shrink: 0;
        }
        .ob-progress-fill {
            height: 100%;
            background: linear-gradient(90deg, #3d5a80, #60a5fa);
            border-radius: 4px;
            transition: width 0.4s cubic-bezier(.4,0,.2,1);
        }

        /* Slides container */
        .ob-slides {
            flex: 1;
            overflow: hidden;
            position: relative;
            min-height: 0;
        }
        .ob-slide {
            display: none !important;
            flex-direction: column;
            align-items: center;
            padding: 20px 20px 12px;
            text-align: center;
            overflow-y: auto;
            max-height: calc(92vh - 160px);
        }
        .ob-slide.active {
            display: flex !important;
            animation: slideIn 0.35s cubic-bezier(.16,1,.3,1);
        }
        @keyframes slideIn {
            from { opacity:0; transform: translateX(40px); }
            to   { opacity:1; transform: translateX(0); }
        }
        @keyframes slideInRev {
            from { opacity:0; transform: translateX(-40px); }
            to   { opacity:1; transform: translateX(0); }
        }
        .ob-slide.rev { animation: slideInRev 0.35s cubic-bezier(.16,1,.3,1); }

        /* Illustration */
        .ob-icon {
            font-size: 62px;
            margin-bottom: 12px;
            line-height: 1;
            filter: drop-shadow(0 4px 12px rgba(0,0,0,0.15));
        }
        .ob-badge {
            font-size: 10px;
            font-weight: 700;
            color: #60a5fa;
            letter-spacing: 1px;
            text-transform: uppercase;
            margin-bottom: 6px;
        }
        .ob-title {
            font-size: 1.25rem;
            font-weight: 900;
            color: var(--text-primary);
            margin-bottom: 10px;
            line-height: 1.3;
        }
        .ob-desc {
            font-size: 0.88rem;
            color: var(--text-secondary);
            line-height: 1.75;
            margin-bottom: 16px;
            max-width: 340px;
        }

        /* Feature list */
        .ob-features {
            width: 100%;
            display: flex;
            flex-direction: column;
            gap: 8px;
            text-align: right;
            margin-bottom: 4px;
        }
        .ob-feat {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            background: var(--cell-bg);
            border-radius: 12px;
            padding: 10px 12px;
            border: 1px solid var(--border);
        }
        .ob-feat-icon {
            font-size: 20px;
            flex-shrink: 0;
            margin-top: 1px;
        }
        .ob-feat-text { flex: 1; min-width: 0; }
        .ob-feat-title {
            font-size: 12px;
            font-weight: 700;
            color: var(--text-primary);
            margin-bottom: 2px;
        }
        .ob-feat-sub {
            font-size: 11px;
            color: var(--text-secondary);
            line-height: 1.5;
        }

        /* Steps visual */
        .ob-steps-visual {
            width: 100%;
            display: flex;
            flex-direction: column;
            gap: 6px;
            margin-bottom: 4px;
        }
        .ob-step-item {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 8px 12px;
            background: var(--cell-bg);
            border-radius: 10px;
            border: 1px solid var(--border);
        }
        .ob-step-circle {
            width: 28px; height: 28px;
            border-radius: 50%;
            background: linear-gradient(135deg, #3d5a80, #60a5fa);
            color: white;
            font-size: 12px;
            font-weight: 900;
            display: flex; align-items: center; justify-content: center;
            flex-shrink: 0;
        }
        .ob-step-text {
            font-size: 12px;
            color: var(--text-primary);
            font-weight: 600;
            flex: 1;
            text-align: right;
        }

        /* Dots navigation */
        .ob-dots {
            display: flex;
            justify-content: center;
            gap: 6px;
            padding: 8px 0 4px;
        }
        .ob-dot {
            width: 8px; height: 8px;
            border-radius: 50%;
            background: var(--border);
            transition: all 0.25s;
            cursor: pointer;
        }
        .ob-dot.active {
            background: #3d5a80;
            width: 20px;
            border-radius: 4px;
        }

        /* Footer buttons */
        .ob-footer {
            display: flex;
            gap: 8px;
            padding: 12px 20px 20px;
            flex-shrink: 0;
            border-top: 1px solid var(--border);
        }
        .ob-btn-skip {
            flex: 1;
            padding: 10px;
            border-radius: 10px;
            border: 1.5px solid var(--border);
            background: transparent;
            color: var(--text-secondary);
            font-family: 'Cairo', sans-serif;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.2s;
        }
        .ob-btn-skip:hover { background: var(--cell-bg); }
        .ob-btn-next {
            flex: 2;
            padding: 10px;
            border-radius: 10px;
            border: none;
            background: linear-gradient(135deg, #3d5a80, #2563eb);
            color: white;
            font-family: 'Cairo', sans-serif;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            box-shadow: 0 4px 15px rgba(61,90,128,0.4);
            transition: all 0.2s;
            display: flex; align-items: center; justify-content: center; gap: 6px;
        }
        .ob-btn-next:hover { transform: translateY(-1px); box-shadow: 0 6px 20px rgba(61,90,128,0.5); }
        .ob-btn-next:active { transform: translateY(0); }

        /* input error highlight */
        input.input-error {
            border: 2px solid #ef4444 !important;
            background: #fff5f5 !important;
            animation: shake 0.3s ease;
        }
        @keyframes shake {
            0%,100% { transform: translateX(0); }
            25%      { transform: translateX(-6px); }
            75%      { transform: translateX(6px); }
        }

        /* زر الدليل */
        .btn-help {
            padding: 6px 10px;
            border-radius: 8px;
            border: 1.5px solid var(--border);
            background: var(--surface);
            color: var(--text-primary);
            font-size: 14px;
            cursor: pointer;
            transition: all 0.2s;
        }
        .btn-help:hover { background: var(--cell-bg); transform: scale(1.1); }

        /* ══ رسالة الترحيب ══════════════════════════════════════ */
        .welcome-overlay {
            display: none;
            position: fixed; inset: 0;
            z-index: 8000;
            background: rgba(10,18,30,0.75);
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
            justify-content: center;
            align-items: center;
            padding: 20px;
            cursor: pointer;
        }
        .welcome-overlay.open { display: flex; }

        .welcome-card {
            background: var(--surface);
            border-radius: 28px;
            padding: 36px 28px 32px;
            width: 100%;
            max-width: 360px;
            text-align: center;
            box-shadow: 0 30px 80px rgba(0,0,0,0.4);
            animation: wcIn 0.5s cubic-bezier(.16,1,.3,1);
            pointer-events: none;
            position: relative;
            overflow: hidden;
        }
        @keyframes wcIn {
            from { opacity:0; transform: scale(.88) translateY(24px); }
            to   { opacity:1; transform: scale(1)   translateY(0); }
        }

        /* خلفية زخرفية */
        .welcome-card::before {
            content: '';
            position: absolute;
            top: -60px; right: -60px;
            width: 200px; height: 200px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(96,165,250,0.12) 0%, transparent 70%);
            pointer-events: none;
        }
        .welcome-card::after {
            content: '';
            position: absolute;
            bottom: -40px; left: -40px;
            width: 160px; height: 160px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(167,139,250,0.1) 0%, transparent 70%);
            pointer-events: none;
        }

        .welcome-moon {
            font-size: 52px;
            display: block;
            margin-bottom: 6px;
            filter: drop-shadow(0 4px 16px rgba(96,165,250,0.3));
            animation: floatMoon 3s ease-in-out infinite;
        }
        @keyframes floatMoon {
            0%,100% { transform: translateY(0);    }
            50%      { transform: translateY(-6px); }
        }

        .welcome-greeting {
            font-size: 22px;
            font-weight: 900;
            color: var(--text-primary);
            margin-bottom: 6px;
            line-height: 1.3;
        }

        .welcome-name {
            font-size: 15px;
            color: #60a5fa;
            font-weight: 700;
            margin-bottom: 18px;
        }

        .welcome-divider {
            width: 48px; height: 2px;
            background: linear-gradient(90deg, transparent, var(--btn-primary-bg), transparent);
            margin: 0 auto 18px;
            border-radius: 2px;
        }

        .welcome-dhikr {
            background: linear-gradient(135deg, rgba(61,90,128,0.12), rgba(96,165,250,0.08));
            border: 1px solid rgba(96,165,250,0.2);
            border-radius: 16px;
            padding: 16px 18px;
            margin-bottom: 14px;
        }
        .welcome-dhikr-text {
            font-size: 17px;
            font-weight: 900;
            color: var(--text-primary);
            line-height: 1.7;
            direction: rtl;
        }
        .welcome-dhikr-sub {
            font-size: 11px;
            color: var(--text-secondary);
            margin-top: 6px;
            direction: rtl;
        }

        .welcome-salah {
            background: linear-gradient(135deg, rgba(167,139,250,0.1), rgba(196,181,253,0.06));
            border: 1px solid rgba(167,139,250,0.2);
            border-radius: 16px;
            padding: 14px 18px;
            margin-bottom: 22px;
        }
        .welcome-salah-text {
            font-size: 16px;
            font-weight: 900;
            color: var(--text-primary);
            line-height: 1.7;
            direction: rtl;
        }
        .welcome-salah-sub {
            font-size: 11px;
            color: var(--text-secondary);
            margin-top: 5px;
            direction: rtl;
        }

        .welcome-tap-hint {
            font-size: 11px;
            color: var(--text-secondary);
            opacity: 0.7;
            direction: rtl;
        }
        .welcome-tap-hint span {
            display: inline-block;
            animation: pulse 2s ease-in-out infinite;
        }
        @keyframes pulse {
            0%,100% { opacity:0.5; }
            50%      { opacity:1; }
        }

        /* ══ الخط الزمني ══════════════════════════════════════════ */
        .timeline-overlay {
            display: none;
            position: fixed; inset: 0;
            z-index: 3000;
            background: rgba(10,18,30,0.7);
            backdrop-filter: blur(4px);
            -webkit-backdrop-filter: blur(4px);
            justify-content: center;
            align-items: flex-end;
            padding: 0;
        }
        .timeline-overlay.open { display: flex; }

        .timeline-sheet {
            background: var(--surface);
            width: 100%;
            max-width: 480px;
            max-height: 88vh;
            border-radius: 24px 24px 0 0;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            animation: sheetUp 0.32s cubic-bezier(.16,1,.3,1);
        }
        @keyframes sheetUp {
            from { transform: translateY(100%); opacity: 0; }
            to   { transform: translateY(0);    opacity: 1; }
        }

        .timeline-header {
            padding: 18px 20px 14px;
            border-bottom: 1.5px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-shrink: 0;
        }
        .timeline-header-left { display: flex; flex-direction: column; gap: 2px; }
        .timeline-day-name {
            font-size: 20px; font-weight: 900;
            color: var(--text-primary);
        }
        .timeline-date-str {
            font-size: 12px;
            color: var(--text-secondary);
        }
        .timeline-clock {
            font-size: 28px; font-weight: 900;
            color: var(--btn-primary-bg);
            font-variant-numeric: tabular-nums;
            letter-spacing: -0.5px;
        }
        .timeline-close {
            position: absolute;
            top: 14px; left: 16px;
            width: 32px; height: 32px;
            border-radius: 50%;
            border: none;
            background: var(--cell-bg);
            color: var(--text-secondary);
            font-size: 18px;
            cursor: pointer;
            display: flex; align-items: center; justify-content: center;
        }

        /* شريط التقدم اليومي */
        .timeline-day-progress {
            padding: 10px 20px 0;
            flex-shrink: 0;
        }
        .tdp-labels {
            display: flex; justify-content: space-between;
            font-size: 10px; color: var(--text-secondary);
            margin-bottom: 4px;
        }
        .tdp-bar {
            height: 6px;
            border-radius: 10px;
            background: var(--border);
            overflow: hidden;
        }
        .tdp-fill {
            height: 100%;
            border-radius: 10px;
            background: linear-gradient(90deg, var(--btn-primary-bg), #52a0c8);
            transition: width 1s linear;
        }

        /* الخط الزمني نفسه */
        .timeline-body {
            flex: 1;
            overflow-y: auto;
            padding: 16px 20px 32px;
            position: relative;
        }

        /* الخط العمودي */
        .tl-line {
            position: absolute;
            top: 16px; bottom: 32px;
            width: 2px;
            background: var(--border);
            right: 52px;
        }
        [dir="ltr"] .tl-line { right: auto; left: 52px; }

        .tl-hour {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            min-height: 54px;
            position: relative;
        }

        .tl-hour-label {
            width: 36px;
            text-align: center;
            font-size: 11px;
            font-weight: 700;
            color: var(--text-secondary);
            padding-top: 2px;
            flex-shrink: 0;
        }
        .tl-hour-label.current-hour {
            color: var(--btn-primary-bg);
            font-size: 12px;
        }

        .tl-dot {
            width: 10px; height: 10px;
            border-radius: 50%;
            background: var(--border);
            flex-shrink: 0;
            margin-top: 4px;
            position: relative;
            z-index: 1;
        }
        .tl-dot.current-hour {
            background: var(--btn-primary-bg);
            box-shadow: 0 0 0 4px rgba(61,90,128,0.2);
            width: 14px; height: 14px;
            margin-top: 2px;
        }
        .tl-dot.has-task {
            background: var(--btn-primary-bg);
        }

        .tl-cards {
            flex: 1;
            display: flex;
            flex-direction: column;
            gap: 5px;
            padding-bottom: 8px;
        }

        .tl-card {
            border-radius: 12px;
            padding: 10px 14px;
            display: flex;
            align-items: center;
            gap: 10px;
            cursor: pointer;
            transition: transform 0.15s, box-shadow 0.15s;
            position: relative;
            overflow: hidden;
        }
        .tl-card:active { transform: scale(0.98); }
        .tl-card.current-task {
            box-shadow: 0 4px 20px rgba(0,0,0,0.2);
            transform: scale(1.01);
        }
        .tl-card.current-task::before {
            content: '';
            position: absolute;
            right: 0; top: 0; bottom: 0;
            width: 4px;
            background: rgba(255,255,255,0.6);
            border-radius: 0 12px 12px 0;
        }
        .tl-card-icon { font-size: 18px; }
        .tl-card-body { flex: 1; min-width: 0; }
        .tl-card-title {
            font-size: 13px; font-weight: 700;
            color: white;
            white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
        }
        .tl-card-time {
            font-size: 11px;
            color: rgba(255,255,255,0.8);
            margin-top: 1px;
        }
        .tl-card-badge {
            font-size: 9px;
            font-weight: 800;
            background: rgba(255,255,255,0.3);
            color: white;
            padding: 2px 7px;
            border-radius: 20px;
            white-space: nowrap;
        }

        /* سطر "الآن" الأحمر */
        .tl-now-line {
            display: flex;
            align-items: center;
            gap: 6px;
            margin: 2px 0;
        }
        .tl-now-dot {
            width: 8px; height: 8px;
            border-radius: 50%;
            background: #ef4444;
            flex-shrink: 0;
        }
        .tl-now-bar {
            flex: 1;
            height: 1.5px;
            background: #ef4444;
            opacity: 0.7;
        }
        .tl-now-label {
            font-size: 10px;
            font-weight: 800;
            color: #ef4444;
            flex-shrink: 0;
        }

        /* فارغ */
        .tl-empty {
            text-align: center;
            padding: 40px 20px;
            color: var(--text-secondary);
            font-size: 14px;
        }
        .tl-empty-icon { font-size: 48px; display: block; margin-bottom: 12px; }

        /* ── Task Info inside Timeline ─────────────────── */
        .tl-info-overlay {
            position: absolute;
            inset: 0;
            z-index: 20;
            background: rgba(10,18,30,0.55);
            backdrop-filter: blur(4px);
            -webkit-backdrop-filter: blur(4px);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            animation: fadeIn 0.18s ease both;
        }
        .tl-info-card {
            background: var(--surface);
            border-radius: 20px;
            width: 100%;
            max-width: 320px;
            box-shadow: 0 20px 50px rgba(0,0,0,0.4);
            overflow: hidden;
            animation: popupSpring 0.32s cubic-bezier(.34,1.56,.64,1) both;
        }
        .tl-info-strip { height: 5px; }
        .tl-info-header { padding: 15px 16px 10px; }
        .tl-info-icon { font-size: 26px; display: block; margin-bottom: 5px; }
        .tl-info-title { font-size: 15px; font-weight: 900; color: var(--text-primary); margin-bottom: 4px; line-height: 1.3; }
        .tl-info-cat { font-size: 10px; font-weight: 700; color: var(--text-secondary); background: var(--cell-bg); padding: 2px 8px; border-radius: 20px; border: 1px solid var(--border); display: inline-block; }
        .tl-info-rows { padding: 0 16px 12px; display: flex; flex-direction: column; gap: 6px; }
        .tl-info-row { display: flex; align-items: center; gap: 9px; background: var(--cell-bg); border-radius: 10px; padding: 8px 11px; border: 1px solid var(--border); }
        .tl-info-row-ico { font-size: 15px; flex-shrink: 0; }
        .tl-info-row-lbl { font-size: 9px; font-weight: 700; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.5px; display: block; margin-bottom: 1px; }
        .tl-info-row-val { font-size: 12px; font-weight: 700; color: var(--text-primary); }
        .tl-info-row-val.accent { color: var(--btn-primary-bg); font-size: 13px; }
        .tl-info-actions { display: flex; gap: 7px; padding: 0 16px 16px; }
        .tl-info-btn { flex: 1; padding: 10px 7px; border-radius: 10px; border: none; font-family: 'Cairo', sans-serif; font-size: 12px; font-weight: 700; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 5px; transition: all 0.18s cubic-bezier(.34,1.56,.64,1); }
        .tl-info-btn:hover  { transform: translateY(-2px); box-shadow: 0 5px 14px rgba(0,0,0,0.18); }
        .tl-info-btn:active { transform: scale(0.94); }
        .tl-info-btn-edit   { background: var(--btn-primary-bg); color: white; }
        .tl-info-btn-back   { background: var(--cell-bg); color: var(--text-secondary); border: 1.5px solid var(--border); }

        .btn-timeline {
            padding: 6px 10px;
            border-radius: 8px;
            border: 1.5px solid var(--border);
            background: var(--surface);
            color: var(--text-primary);
            font-size: 16px;
            cursor: pointer;
            transition: all 0.2s;
        }
        .btn-timeline:hover { background: var(--btn-primary-bg); color: white; border-color: var(--btn-primary-bg); }

        /* ══════════════════════════════════════════
           EXPORT (hidden off-screen)
        ══════════════════════════════════════════ */
        #export-area { position:absolute; left:-9999px; top:-9999px; width:1500px; background:var(--bg); display:flex; flex-direction:column; padding:0; box-sizing:border-box; font-family:'Cairo','Segoe UI','Arial',system-ui,sans-serif; direction:inherit; overflow:hidden; }
        .export-logo-svg { height:120px; width:auto; margin-bottom:20px; }
        #export-area .grid-container { min-width:100%; grid-template-columns:140px repeat(7,1fr); background:var(--surface); }
        #export-area .grid-header { font-size:24px; padding:22px 10px; background-color:var(--export-header-bg); color:var(--text-primary); font-weight:900; border:3px solid var(--border); position:static; text-align:center; direction:inherit; line-height:1.4; }
        #export-area .grid-header.day-col-0 { background:var(--day-0); } #export-area .grid-header.day-col-1 { background:var(--day-1); } #export-area .grid-header.day-col-2 { background:var(--day-2); } #export-area .grid-header.day-col-3 { background:var(--day-3); } #export-area .grid-header.day-col-4 { background:var(--day-4); } #export-area .grid-header.day-col-5 { background:var(--day-5); } #export-area .grid-header.day-col-6 { background:var(--day-6); }
        #export-area .time-cell { font-size:20px; padding:18px 6px; background-color:var(--export-header-bg); color:var(--text-primary); font-weight:700; border:3px solid var(--border); position:static; text-align:center; }
        #export-area .time-cell .time-num { font-size:26px; font-weight:900; display:block; }
        #export-area .time-cell .time-ampm { font-size:14px; display:block; }
        #export-area .grid-cell { height:100px; border:3px solid var(--border); background-color:var(--cell-bg); }
        #export-area .task-card { font-size:18px; padding:8px; line-height:1.5; white-space:normal; border-right-width:8px; font-weight:600; left:4px; right:4px; }
        #export-area .task-card b { font-size:20px; margin-bottom:4px; white-space:normal; }
        #export-area .task-card span.time { font-size:16px; }
        #export-header { font-size:52px; margin:20px 0 30px; color:var(--text-primary); text-align:center; font-weight:900; }

        /* ══════════════════════════════════════════
           SPINNER & TOAST
        ══════════════════════════════════════════ */
        .spinner { display:inline-block; width:14px; height:14px; border:2px solid rgba(255,255,255,0.3); border-top-color:#fff; border-radius:50%; animation:spin 0.7s linear infinite; }
        @keyframes spin { to { transform:rotate(360deg); } }

        #toast { position:fixed; bottom:24px; left:50%; transform:translateX(-50%) translateY(100px); background:#1f2937; color:#fff; padding:10px 20px; border-radius:999px; font-size:13px; font-weight:600; z-index:99999; transition:transform 0.3s cubic-bezier(.16,1,.3,1); white-space:nowrap; pointer-events:none; box-shadow:0 4px 20px rgba(0,0,0,0.3); }
        #toast.show { transform:translateX(-50%) translateY(0); }
        #toast.success { background:#16a34a; }
        #toast.error { background:#dc2626; }

        /* زر Google Calendar */
        #gcalAddBtn { transition: all 0.2s; }

        /* ══════════════════════════════════════════
           TASKS PANEL (side drawer)
        ══════════════════════════════════════════ */
        .tasks-panel-overlay {
            display: none;
            position: fixed; inset: 0;
            background: rgba(0,0,0,0.5);
            z-index: 3000;
            backdrop-filter: blur(2px);
            -webkit-backdrop-filter: blur(2px);
        }
        .tasks-panel-overlay.open { display: block; }

        .tasks-panel {
            position: fixed;
            top: 0; right: -100%;
            width: min(380px, 100vw);
            height: 100vh;
            background: var(--surface);
            z-index: 3001;
            display: flex;
            flex-direction: column;
            box-shadow: -8px 0 40px rgba(0,0,0,0.25);
            transition: right 0.35s cubic-bezier(.16,1,.3,1);
            overflow: hidden;
        }
        [dir="rtl"] .tasks-panel { right: auto; left: -100%; transition: left 0.35s cubic-bezier(.16,1,.3,1); }
        .tasks-panel.open { right: 0; }
        [dir="rtl"] .tasks-panel.open { left: 0; right: auto; }

        .tasks-panel-header {
            padding: 14px 16px;
            border-bottom: 2px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: var(--header-bg);
            flex-shrink: 0;
        }
        .tasks-panel-title {
            font-size: 1rem;
            font-weight: 900;
            color: var(--text-primary);
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .tasks-panel-count {
            background: var(--btn-primary-bg);
            color: var(--btn-primary-text);
            border-radius: 999px;
            padding: 2px 8px;
            font-size: 11px;
            font-weight: 700;
        }
        .tasks-panel-close {
            width: 32px; height: 32px;
            border-radius: 8px;
            border: none;
            background: var(--time-adjust-bg);
            color: var(--text-primary);
            font-size: 16px;
            cursor: pointer;
            display: flex; align-items: center; justify-content: center;
            transition: background 0.2s;
        }
        .tasks-panel-close:hover { background: var(--border); }

        /* فلاتر التصنيف */
        .tasks-filter-bar {
            display: flex;
            gap: 5px;
            padding: 10px 14px;
            border-bottom: 1px solid var(--border);
            overflow-x: auto;
            flex-shrink: 0;
            scrollbar-width: none;
        }
        .tasks-filter-bar::-webkit-scrollbar { display: none; }
        .filter-chip {
            padding: 5px 10px;
            border-radius: 999px;
            border: 1px solid var(--border);
            background: var(--surface);
            color: var(--text-secondary);
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            white-space: nowrap;
            transition: all 0.18s;
            font-family: 'Cairo', sans-serif;
        }
        .filter-chip.active {
            background: var(--btn-primary-bg);
            color: var(--btn-primary-text);
            border-color: var(--btn-primary-bg);
        }

        /* البحث */
        .tasks-search-wrap {
            padding: 8px 14px;
            border-bottom: 1px solid var(--border);
            flex-shrink: 0;
        }
        .tasks-search-input {
            width: 100%;
            padding: 8px 12px;
            border-radius: 8px;
            border: 1px solid var(--border);
            background: var(--cell-bg);
            color: var(--text-primary);
            font-size: 13px;
            font-family: 'Cairo', sans-serif;
            outline: none;
            transition: border-color 0.2s;
        }
        .tasks-search-input:focus { border-color: #3b82f6; }

        /* قائمة المهام */
        .tasks-list {
            flex: 1;
            overflow-y: auto;
            padding: 10px 12px;
            display: flex;
            flex-direction: column;
            gap: 8px;
        }
        .tasks-list::-webkit-scrollbar { width: 4px; }
        .tasks-list::-webkit-scrollbar-thumb { background: var(--border); border-radius: 4px; }

        .task-list-item {
            border-radius: 12px;
            border: 1px solid var(--border);
            background: var(--cell-bg);
            overflow: hidden;
            transition: box-shadow 0.2s, transform 0.15s;
            animation: taskItemIn 0.25s ease both;
        }
        @keyframes taskItemIn {
            from { opacity:0; transform:translateY(8px); }
            to   { opacity:1; transform:translateY(0); }
        }
        .task-list-item:hover { box-shadow: 0 4px 16px var(--shadow); transform: translateY(-1px); }

        .task-item-color-bar {
            height: 4px;
            width: 100%;
        }
        .task-item-body {
            padding: 10px 12px;
        }
        .task-item-top {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 6px;
        }
        .task-item-title {
            font-size: 13px;
            font-weight: 700;
            color: var(--text-primary);
            flex: 1;
            line-height: 1.4;
        }
        .task-item-actions {
            display: flex;
            gap: 4px;
            flex-shrink: 0;
        }
        .task-item-btn {
            width: 28px; height: 28px;
            border-radius: 7px;
            border: none;
            cursor: pointer;
            display: flex; align-items: center; justify-content: center;
            font-size: 13px;
            transition: all 0.15s;
        }
        .task-item-btn:active { transform: scale(0.88); }
        .task-item-btn.edit { background: #dbeafe; color: #1d4ed8; }
        .task-item-btn.edit:hover { background: #bfdbfe; }
        .task-item-btn.gcal { background: #dcfce7; color: #15803d; }
        .task-item-btn.gcal:hover { background: #bbf7d0; }
        .task-item-btn.del { background: #fee2e2; color: #dc2626; }
        .task-item-btn.del:hover { background: #fecaca; }
        .dark-mode .task-item-btn.edit { background: #1e3a5f; color: #93c5fd; }
        .dark-mode .task-item-btn.gcal { background: #14532d; color: #86efac; }
        .dark-mode .task-item-btn.del  { background: #450a0a; color: #fca5a5; }

        .task-item-meta {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
        }
        .task-meta-badge {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            padding: 2px 7px;
            border-radius: 999px;
            font-size: 10px;
            font-weight: 700;
            background: var(--time-adjust-bg);
            color: var(--text-secondary);
        }
        .task-meta-time {
            font-size: 11px;
            color: var(--text-secondary);
            font-weight: 600;
        }
        .task-item-days {
            display: flex;
            gap: 3px;
            flex-wrap: wrap;
            margin-top: 6px;
        }
        .day-dot {
            width: 22px; height: 22px;
            border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            font-size: 8px;
            font-weight: 700;
            background: var(--time-adjust-bg);
            color: var(--text-secondary);
        }
        .day-dot.active {
            color: white;
        }

        .tasks-empty {
            text-align: center;
            padding: 40px 20px;
            color: var(--text-secondary);
        }
        .tasks-empty-icon { font-size: 40px; margin-bottom: 10px; }
        .tasks-empty p { font-size: 13px; }

        /* زر فتح اللوحة */
        .btn-tasks-list {
            padding: 7px 10px;
            border-radius: 8px;
            font-weight: 700;
            font-size: 11px;
            border: none;
            cursor: pointer;
            white-space: nowrap;
            font-family: 'Cairo', sans-serif;
            background: linear-gradient(135deg, #8b5cf6, #6d28d9);
            color: white;
            display: flex;
            align-items: center;
            gap: 5px;
            position: relative;
            transition: opacity 0.15s, transform 0.1s;
        }
        .btn-tasks-list:active { transform: scale(0.96); }
        .btn-tasks-list .badge {
            background: #fbbf24;
            color: #1a202c;
            border-radius: 999px;
            padding: 1px 5px;
            font-size: 9px;
            font-weight: 900;
            min-width: 16px;
            text-align: center;
        }
        #gcalAddBtn:hover { background:#f0f7ff !important; box-shadow:0 4px 15px rgba(66,133,244,0.3) !important; transform:translateY(-1px); }
        .dark-mode #gcalAddBtn { background:#1e293b !important; color:#e2e8f0 !important; }
        .dark-mode #gcalAddBtn:hover { background:#1e3a5f !important; }

        /* ══════════════════════════════════════════
           PER-DAY TIME SELECTOR
        ══════════════════════════════════════════ */
        .days-grid {
            display: grid;
            grid-template-columns: repeat(7, 1fr);
            gap: 4px;
            margin-bottom: 10px;
        }
        /* ── أزرار اختيار الأيام ── */
        .days-grid {
            display: grid;
            grid-template-columns: repeat(7, 1fr);
            gap: 5px;
            margin-top: 6px;
        }
        .day-toggle { display: contents; }
        .day-toggle-btn {
            padding: 10px 0;
            border: 2px solid var(--border);
            border-radius: 10px;
            background: var(--surface);
            color: var(--text-secondary);
            font-family: 'Cairo', sans-serif;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.18s;
            text-align: center;
            user-select: none;
            -webkit-user-select: none;
        }
        .day-toggle-btn:active { transform: scale(0.92); }
        .day-toggle-btn.active {
            background: var(--btn-primary-bg);
            color: #fff;
            border-color: var(--btn-primary-bg);
            box-shadow: 0 3px 10px rgba(61,90,128,0.35);
            transform: translateY(-1px);
        }
        /* أزرار الاختصار السريع */
        .days-shortcuts {
            display: flex;
            gap: 5px;
            flex-wrap: wrap;
            margin-top: 6px;
        }
        .shortcut-btn {
            flex: 1;
            min-width: 60px;
            padding: 7px 6px;
            border: 1.5px solid var(--border);
            border-radius: 8px;
            background: var(--cell-bg);
            color: var(--text-secondary);
            font-family: 'Cairo', sans-serif;
            font-size: 10px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.15s;
            text-align: center;
        }
        .shortcut-btn:hover { background: var(--btn-primary-bg); color: #fff; border-color: var(--btn-primary-bg); }
        .shortcut-btn:active { transform: scale(0.95); }

        /* منطقة وقت اليوم — تظهر عند تفعيل اليوم */
        .day-time-rows {
            display: flex;
            flex-direction: column;
            gap: 6px;
            margin-bottom: 10px;
        }
        .day-time-row {
            display: none;
            align-items: center;
            gap: 6px;
            background: var(--cell-bg);
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 8px 10px;
            animation: fadeRow 0.2s ease;
        }
        .day-time-row.visible { display: flex; }
        @keyframes fadeRow {
            from { opacity:0; transform:translateY(-4px); }
            to   { opacity:1; transform:translateY(0); }
        }
        .day-time-label {
            font-size: 11px;
            font-weight: 700;
            color: var(--text-primary);
            min-width: 40px;
            flex-shrink: 0;
        }
        .day-time-dot {
            width: 10px; height: 10px;
            border-radius: 50%;
            flex-shrink: 0;
        }
        .day-time-inputs {
            display: flex;
            align-items: center;
            gap: 4px;
            flex: 1;
        }
        /* ── Time Picker — مرئي بالكامل ── */
        .day-time-inputs {
            display: flex;
            align-items: center;
            gap: 4px;
            flex: 1;
        }
        .tp-field {
            flex: 1;
            display: flex;
            align-items: center;
            gap: 2px;
            background: var(--cell-bg);
            border: 1.5px solid var(--border);
            border-radius: 9px;
            padding: 3px 4px;
            min-width: 0;
            transition: border-color 0.15s;
        }
        .tp-field:focus-within { border-color: #3b82f6; }
        .tp-spin {
            display: flex;
            flex-direction: column;
            align-items: center;
            flex: 1;
            min-width: 0;
        }
        .tp-val {
            font-size: 13px;
            font-weight: 900;
            color: var(--text-primary);
            text-align: center;
            line-height: 1;
            padding: 2px 0;
            min-width: 22px;
            cursor: default;
            user-select: none;
        }
        .tp-arrows {
            display: flex;
            flex-direction: column;
            gap: 1px;
        }
        .tp-arr {
            width: 20px; height: 14px;
            border: none;
            background: var(--time-adjust-bg);
            color: var(--text-primary);
            font-size: 8px;
            cursor: pointer;
            border-radius: 4px;
            display: flex; align-items: center; justify-content: center;
            line-height: 1;
            transition: background 0.1s;
            font-family: 'Cairo', sans-serif;
        }
        .tp-arr:hover  { background: var(--border); }
        .tp-arr:active { transform: scale(0.9); }
        .tp-divider {
            font-size: 14px;
            font-weight: 900;
            color: var(--text-secondary);
            padding: 0 1px;
        }
        .tp-ampm {
            display: flex;
            flex-direction: column;
            gap: 2px;
            padding-right: 1px;
        }
        .tp-ampm-btn {
            padding: 2px 4px;
            font-size: 9px;
            font-weight: 700;
            border-radius: 4px;
            border: 1px solid var(--border);
            background: var(--surface);
            color: var(--text-secondary);
            cursor: pointer;
            font-family: 'Cairo', sans-serif;
            transition: all 0.15s;
        }
        .tp-ampm-btn.active {
            background: #3b82f6;
            color: white;
            border-color: #3b82f6;
        }
        .day-time-sep {
            font-size: 10px;
            color: var(--text-secondary);
            flex-shrink: 0;
        }
        .day-time-adj {
            background: var(--time-adjust-bg);
            border: none;
            color: var(--text-primary);
            font-size: 10px;
            font-weight: 700;
            width: 26px; height: 26px;
            border-radius: 5px;
            cursor: pointer;
            display: flex; align-items: center; justify-content: center;
            flex-shrink: 0;
            transition: background 0.15s;
        }
        .day-time-adj:hover { background: var(--border); }

        /* shortcut: نسخ الوقت لكل الأيام */
        .copy-time-btn {
            font-size: 10px;
            color: #3b82f6;
            background: none;
            border: none;
            cursor: pointer;
            padding: 0;
            font-family: 'Cairo', sans-serif;
            white-space: nowrap;
            text-decoration: underline;
            flex-shrink: 0;
        }

        /* ══════════════════════════════════════════
           RESPONSIVE BREAKPOINTS
        ══════════════════════════════════════════ */

        /* ── موبايل صغير (< 400px) ── */
        @media (max-width: 399px) {
            .user-name { max-width: 80px; }
            .btn-google-connect span#googleConnectText { display: none; }
            .btn-group { gap: 3px; }
            .btn-add, .btn-export, .btn-lang, .btn-darkmode { padding: 6px 7px; font-size: 10px; }
            .brand h3 { font-size: 0.85rem; }
            .grid-container { grid-template-columns: 44px repeat(7, minmax(0,1fr)); min-width: 360px; }
            .grid-header, .time-cell { font-size: 8px; padding: 5px 1px; }
            .grid-cell { height: 40px; }
            .task-card { font-size: 7px; }
            .task-card b { font-size: 7px; }
            .task-card span.time { font-size: 6px; }
        }

        /* ── موبايل عادي (400–599px) ── */
        @media (min-width: 400px) and (max-width: 599px) {
            .grid-container { grid-template-columns: 48px repeat(7, minmax(0,1fr)); min-width: 400px; }
            .grid-header, .time-cell { font-size: 9px; padding: 6px 2px; }
            .grid-cell { height: 44px; }
        }

        /* ── تابلت (600–1023px) ── */
        @media (min-width: 600px) and (max-width: 1023px) {
            .grid-container { grid-template-columns: 55px repeat(7, minmax(0,1fr)); min-width: 0; width: 100%; }
            .grid-header, .time-cell { font-size: 11px; padding: 7px 3px; }
            .grid-cell { height: 52px; }
            .task-card { font-size: 9px; }
            .task-card b { font-size: 9px; }
            .task-card span.time { font-size: 8px; }
            header { flex-wrap: nowrap; }
            .btn-add, .btn-export, .btn-lang, .btn-darkmode { padding: 8px 12px; font-size: 12px; }
        }

        /* ── ديسكتوب (≥ 1024px) ── */
        @media (min-width: 1024px) {
            body { padding: 0; }
            .grid-container { grid-template-columns: 65px repeat(7, minmax(0,1fr)); min-width: 0; width: 100%; }
            .grid-header, .time-cell { font-size: 12px; padding: 8px 4px; }
            .grid-cell { height: 56px; }
            .task-card { font-size: 10px; padding: 3px 4px; }
            .task-card b { font-size: 10px; }
            .task-card span.time { font-size: 9px; }
            .brand h3 { font-size: 1.1rem; }
            .btn-add, .btn-export, .btn-lang, .btn-darkmode { padding: 8px 14px; font-size: 12px; }
            .user-name { max-width: 200px; }
        }

        /* ── شاشات كبيرة جداً (≥ 1440px) ── */
        @media (min-width: 1440px) {
            .grid-cell { height: 60px; }
            .grid-header, .time-cell { font-size: 13px; padding: 10px 6px; }
            .task-card { font-size: 11px; }
            .task-card b { font-size: 11px; }
            .task-card span.time { font-size: 10px; }
        }

        /* ── Landscape موبايل ── */
        @media (max-height: 500px) and (orientation: landscape) {
            .user-bar { min-height: 36px; padding: 3px 8px; }
            header { padding: 5px 10px; }
            .logo-svg { height: 24px; }
            /* ── عنوان الجدول الاختياري ── */
        .schedule-title-bar {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 0 4px 10px;
        }
        .schedule-title-input {
            flex: 1;
            background: transparent;
            border: none;
            border-bottom: 2px dashed var(--border);
            font-family: 'Cairo', sans-serif;
            font-size: 18px;
            font-weight: 700;
            color: var(--text-primary);
            text-align: center;
            padding: 4px 8px;
            outline: none;
            transition: border-color 0.2s;
            direction: inherit;
        }
        .schedule-title-input:focus {
            border-bottom-color: var(--btn-primary-bg);
        }
        .schedule-title-input::placeholder {
            color: var(--text-secondary);
            font-weight: 400;
            font-size: 14px;
        }
        /* العنوان في الجدول المرئي فوق الجدول */
        .schedule-title-display {
            text-align: center;
            font-size: 17px;
            font-weight: 800;
            color: var(--text-primary);
            padding: 6px 0 2px;
            display: none;
            letter-spacing: 0.3px;
        }
        .schedule-title-display.has-title { display: block; }

        /* في صورة التصدير */
        #export-area .export-custom-title {
            font-size: 36px;
            font-weight: 900;
            color: var(--text-primary);
            text-align: center;
            margin: 0 0 16px;
        }


        .range-controls { display: none; }
            .grid-cell { height: 38px; }
        }

        /* ── iPad Pro & Surface (1024x1366) ── */
        @media (min-width: 1024px) and (max-width: 1366px) and (orientation: portrait) {
            .grid-cell { height: 54px; }
        }
    </style>
</head>
<body class="light-mode">

<!-- ══════════════════════════════════════════════════════════
     AUTH SCREEN
══════════════════════════════════════════════════════════ -->
<div id="authScreen">

    <!-- زر اللغة -->
    <button class="auth-lang-btn" id="authLangBtn" onclick="toggleAuthLang()">EN</button>

    <div class="auth-card">
        <div class="auth-logo">
            <svg viewBox="0 0 100 100" fill="none" xmlns="http://www.w3.org/2000/svg">
                <rect width="100" height="100" rx="20" fill="#1a202c"/>
                <path d="M25 30H75V40H25V30Z" fill="#3b82f6"/>
                <circle cx="50" cy="60" r="15" fill="#3b82f6"/>
                <rect x="45" y="55" width="10" height="25" fill="#1a202c"/>
                <path d="M30 70L45 55L55 55L70 70H30Z" fill="#3b82f6"/>
                <text x="50" y="85" font-size="12" text-anchor="middle" fill="#1a202c" font-weight="bold">ت</text>
            </svg>
            <h2 id="authAppTitle">توقيت · Tawqit</h2>
            <p id="authTagline">نظّم وقتك بذكاء وبساطة</p>
        </div>

        <div class="auth-tabs">
            <button class="auth-tab active" id="tabLogin" onclick="switchTab('login')">تسجيل الدخول</button>
            <button class="auth-tab" id="tabRegister" onclick="switchTab('register')">حساب جديد</button>
        </div>

        <!-- Login Form -->
        <div id="loginForm" class="auth-form">
            <div class="auth-error" id="loginError"></div>
            <div class="auth-input-group">
                <label id="loginInputLbl">اسم المستخدم أو البريد الإلكتروني</label>
                <input type="text" id="loginInput" placeholder="أدخل اسم المستخدم أو البريد" autocomplete="username">
            </div>
            <div class="auth-input-group">
                <label id="loginPassLbl">كلمة المرور</label>
                <input type="password" id="loginPass" placeholder="كلمة المرور" autocomplete="current-password">
            </div>
            <button class="auth-submit-btn" id="loginBtn" onclick="doLogin()">دخول →</button>
        </div>

        <!-- Register Form -->
        <div id="registerForm" class="auth-form" style="display:none;">
            <div class="auth-error" id="registerError"></div>
            <div class="auth-input-group">
                <label id="regUserLbl">اسم المستخدم <span style="color:#f87171">*</span></label>
                <input type="text" id="regUsername" placeholder="مثال: ahmed2025" autocomplete="username">
            </div>
            <div class="auth-input-group">
                <label id="regDisplayLbl">الاسم الظاهر</label>
                <input type="text" id="regDisplay" placeholder="مثال: أحمد محمد">
            </div>
            <div class="auth-input-group">
                <label id="regEmailLbl">البريد الإلكتروني <span style="color:#f87171">*</span></label>
                <input type="email" id="regEmail" placeholder="example@mail.com" autocomplete="email">
            </div>
            <div class="auth-input-group">
                <label id="regPassLbl">كلمة المرور <span style="color:#f87171">*</span></label>
                <input type="password" id="regPass" placeholder="كلمة مرور قوية" autocomplete="new-password">
            </div>
            <button class="auth-submit-btn" id="registerBtn" onclick="doRegister()">إنشاء الحساب ✨</button>

            <!-- ميزات البرنامج — تظهر في Register فقط -->
            <div class="auth-features visible" id="authFeatures">
                <div class="auth-features-title" id="featTitle">✨ ماذا ستحصل؟</div>
                <div class="auth-features-grid" id="authFeatGrid">
                    <div class="auth-feature-item"><span class="auth-feature-ico">📅</span><div class="auth-feature-text" id="feat1">جدول أسبوعي<small>شوف أسبوعك كاملاً بلمحة</small></div></div>
                    <div class="auth-feature-item"><span class="auth-feature-ico">⏱️</span><div class="auth-feature-text" id="feat2">خط زمني حي<small>تابع مهامك لحظة بلحظة</small></div></div>
                    <div class="auth-feature-item"><span class="auth-feature-ico">🔁</span><div class="auth-feature-text" id="feat3">وقت مختلف لكل يوم<small>نفس المهمة بأوقات مختلفة</small></div></div>
                    <div class="auth-feature-item"><span class="auth-feature-ico">🎨</span><div class="auth-feature-text" id="feat4">تخصيص كامل<small>ألوان وثيمات وخطوط</small></div></div>
                    <div class="auth-feature-item"><span class="auth-feature-ico">🌙</span><div class="auth-feature-text" id="feat5">وضع ليلي<small>مريح للعيون دائماً</small></div></div>
                    <div class="auth-feature-item"><span class="auth-feature-ico">📸</span><div class="auth-feature-text" id="feat6">تصدير صورة<small>شارك جدولك بجمال</small></div></div>
                    <div class="auth-feature-item"><span class="auth-feature-ico">🕐</span><div class="auth-feature-text" id="feat7">ساعة ذكية<small>وقت دقيق حسب منطقتك</small></div></div>
                    <div class="auth-feature-item"><span class="auth-feature-ico">📅</span><div class="auth-feature-text" id="feat8">Google Calendar<small>مزامنة وتنبيهات تلقائية</small></div></div>
                    <div class="auth-feature-item"><span class="auth-feature-ico">🌍</span><div class="auth-feature-text" id="feat9">عربي وإنجليزي<small>بدّل اللغة بضغطة</small></div></div>
                    <div class="auth-feature-item"><span class="auth-feature-ico">📋</span><div class="auth-feature-text" id="feat10">لوحة المهام<small>بحث وفلتر وتعديل سريع</small></div></div>
                </div>
            </div>
        </div>

        <!-- Footer Auth -->
        <div class="app-footer">
            <div class="app-footer-dev" id="authFooterDev">⚡ تم التطوير بواسطة سلطان الحجري</div>
            <div id="authFooterContact">للتواصل: <a href="#" target="_blank" rel="noopener" style="color:#25d366;font-weight:700;text-decoration:none;">💬 تواصل</a></div>
        </div>
    </div>
</div>

<!-- ══════════════════════════════════════════════════════════
     MAIN APP SCREEN
══════════════════════════════════════════════════════════ -->
<div id="appScreen">

    <!-- User Bar -->
    <div class="user-bar" id="userBar">
        <div class="user-info">
            <div class="avatar" id="userAvatar">؟</div>
            <div>
                <div class="user-name" id="userDisplayName">—</div>
                <small style="color:var(--text-secondary);font-size:10px;" id="taskCountBar">0 مهام</small>
            </div>
        </div>
        <div class="user-actions">
            <button class="btn-logout" onclick="doLogout()" id="logoutBtn">خروج</button>
        </div>
    </div>

    <!-- Main Container -->
    <div class="container">
        <header>
            <div class="brand">
                <div class="brand-top">
                    <svg class="logo-svg" viewBox="0 0 100 100" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <rect width="100" height="100" rx="20" fill="var(--logo-fill)"/>
                        <path d="M25 30H75V40H25V30Z" fill="var(--logo-accent)"/>
                        <circle cx="50" cy="60" r="15" fill="var(--logo-accent)"/>
                        <rect x="45" y="55" width="10" height="25" fill="var(--logo-fill)"/>
                        <path d="M30 70L45 55L55 55L70 70H30Z" fill="var(--logo-accent)"/>
                        <text x="50" y="85" font-size="12" text-anchor="middle" fill="var(--logo-fill)" font-weight="bold">ت</text>
                    </svg>
                    <div class="brand-meta">
                        <h3 id="appTitle">توقيت</h3>
                        <small id="tagline">نظم وقتك بذكاء</small>
                        <small id="taskCount" style="color:var(--text-secondary)">0 مهام</small>
                    </div>
                </div>
            </div>
            <div class="btn-group">
                <button class="btn-customize" onclick="openCustomizer()" id="custBtn" title="تخصيص">🎨</button>
                <button class="btn-timeline" onclick="openTimeline()" id="timelineBtn" title="الخط الزمني">⏱️</button>
                <button class="btn-export" onclick="exportAsImage()" id="exportBtn">📸</button>
                <button class="btn-add" onclick="showModalForAdd()" id="addBtnHeader">+ إضافة</button>
                <button class="btn-help" id="helpBtn" onclick="openOnboarding()" title="دليل الاستخدام">❓</button>
                <button class="btn-tasks-list" onclick="openTasksPanel()" id="tasksListBtn">
                    ☰ <span id="tasksBadge" class="badge">0</span>
                </button>
                <button class="btn-lang" onclick="toggleLanguage()" id="langToggle">EN</button>
                <button class="btn-darkmode" onclick="toggleDarkMode()" id="darkModeToggle">🌙</button>
            </div>
        </header>

        <!-- عنوان الجدول الاختياري -->
        <div class="schedule-title-bar">
            <input
                type="text"
                id="scheduleTitleInput"
                class="schedule-title-input"
                maxlength="60"
                oninput="onScheduleTitleChange()"
            />
        </div>

        <!-- DateTime Bar -->
        <div class="datetime-bar" id="datetimeBar">
            <div class="datetime-left">
                <!-- Casio LCD Display -->
                <div class="dt-lcd-wrap">
                    <span class="dt-ampm" id="dtAmPm">ص</span>
                    <div class="dt-time-group">
                        <span class="dt-digits" id="dtH">12</span>
                        <span class="dt-colon" id="dtColon1">:</span>
                        <span class="dt-digits" id="dtM">00</span>
                        <span class="dt-colon dim" id="dtColon2">:</span>
                        <span class="dt-digits dt-seconds" id="dtS">00</span>
                    </div>
                </div>
                <div class="datetime-dates">
                    <div class="datetime-miladi" id="dtMiladi">—</div>
                    <div class="datetime-day" id="dtDay">—</div>
                </div>
            </div>
            <button class="datetime-tz-btn" onclick="openTzModal()" id="tzBtn">
                🌍 <span id="tzLabel">المنطقة الزمنية</span>
            </button>
        </div>

        <!-- Timezone Modal -->
        <div class="tz-modal-overlay" id="tzModalOverlay" onclick="closeTzModal()">
            <div class="tz-modal" onclick="event.stopPropagation()">
                <h3>🌍 <span id="tzModalTitle">اختر المنطقة الزمنية</span></h3>
                <p id="tzModalDesc">يؤثر على الساعة والتاريخ المعروض</p>
                <button class="tz-detect-btn" onclick="autoDetectTz()">
                    📍 <span id="tzDetectLbl">تحديد تلقائي حسب موقعي</span>
                </button>
                <input class="tz-search-input" id="tzSearch" placeholder="ابحث عن مدينة أو منطقة..." oninput="filterTzList()">
                <div class="tz-list" id="tzList"></div>
                <button class="tz-cancel-btn" onclick="closeTzModal()" id="tzCancelLbl">إلغاء</button>
            </div>
        </div>

        <div class="range-controls">
            <div class="range-item">
                <label id="startHourLabel">بداية اليوم:</label>
                <select id="startHourSelect" onchange="updateHourRange()"></select>
            </div>
            <div class="range-item">
                <label id="endHourLabel">نهاية اليوم:</label>
                <select id="endHourSelect" onchange="updateHourRange()"></select>
            </div>
        </div>

        <div id="scheduleTitleDisplay" class="schedule-title-display"></div>
        <div class="grid-wrapper">
            <div class="grid-container" id="scheduleGrid"></div>
        </div>
    </div>
</div>

<!-- Tasks Panel -->
<div class="tasks-panel-overlay" id="tasksPanelOverlay" onclick="closeTasksPanel()"></div>
<div class="tasks-panel" id="tasksPanel">
    <div class="tasks-panel-header">
        <div class="tasks-panel-title">
            📋 <span id="panelTitle">كل المهام</span>
            <span class="tasks-panel-count" id="panelCount">0</span>
        </div>
        <button class="tasks-panel-close" onclick="closeTasksPanel()">✕</button>
    </div>

    <!-- فلاتر التصنيف -->
    <div class="tasks-filter-bar" id="filterBar">
        <button class="filter-chip active" data-filter="all" onclick="setFilter('all',this)">🔎 الكل</button>
        <button class="filter-chip" data-filter="lecture"  onclick="setFilter('lecture',this)">📖 محاضرة</button>
        <button class="filter-chip" data-filter="work"     onclick="setFilter('work',this)">💼 عمل</button>
        <button class="filter-chip" data-filter="activity" onclick="setFilter('activity',this)">🏀 نشاط</button>
        <button class="filter-chip" data-filter="daily"    onclick="setFilter('daily',this)">🏠 يومية</button>
        <button class="filter-chip" data-filter="custom"   onclick="setFilter('custom',this)">🎨 مخصص</button>
    </div>

    <!-- بحث -->
    <div class="tasks-search-wrap">
        <input type="text" class="tasks-search-input" id="tasksSearchInput"
               placeholder="🔍 ابحث عن مهمة..."
               oninput="renderTasksList()">
    </div>

    <!-- القائمة -->
    <div class="tasks-list" id="tasksList"></div>
    <!-- Main Footer -->
    <div class="main-footer" id="mainFooter">
        <span id="footerDev">⚡ تم التطوير بواسطة <strong>سلطان الحجري</strong></span>
        &nbsp;·&nbsp;
        <span id="footerContact">للتواصل: <a href="#" target="_blank" rel="noopener" style="color:#25d366;font-weight:700;text-decoration:none;">💬 تواصل</a></span>
    </div>
</div>

<!-- ══ Customizer Panel ══════════════════════════════════════ -->
<div class="customizer-overlay" id="custOverlay" onclick="closeCustomizerOutside(event)">
    <div class="customizer-panel" id="custPanel" onclick="event.stopPropagation()">
        <div class="cust-header">
            <h2 id="custTitle">🎨 تخصيص المظهر</h2>
            <button class="cust-close" onclick="closeCustomizer()">✕</button>
        </div>
        <div class="cust-body">

            <!-- الثيمات الجاهزة -->
            <div class="cust-section">
                <div class="cust-section-title" id="custThemeLabel">ثيمات جاهزة</div>
                <div class="cust-themes" id="custThemes">
                    <button class="cust-theme-btn" onclick="applyTheme('ocean')" data-theme="ocean">
                        <div class="cust-theme-preview" style="background:#eef4fd">
                            <div class="cust-theme-bar" style="background:#3d5a80"></div>
                            <div class="cust-theme-bar" style="background:#e8f4fd"></div>
                            <div class="cust-theme-bar" style="background:#c5e4f9"></div>
                        </div>
                        <span id="t_ocean">المحيط</span>
                    </button>
                    <button class="cust-theme-btn" onclick="applyTheme('forest')" data-theme="forest">
                        <div class="cust-theme-preview" style="background:#edfbf2">
                            <div class="cust-theme-bar" style="background:#2d6a4f"></div>
                            <div class="cust-theme-bar" style="background:#d8f3dc"></div>
                            <div class="cust-theme-bar" style="background:#95d5b2"></div>
                        </div>
                        <span id="t_forest">الغابة</span>
                    </button>
                    <button class="cust-theme-btn" onclick="applyTheme('sunset')" data-theme="sunset">
                        <div class="cust-theme-preview" style="background:#fff3e0">
                            <div class="cust-theme-bar" style="background:#e65100"></div>
                            <div class="cust-theme-bar" style="background:#ffe0b2"></div>
                            <div class="cust-theme-bar" style="background:#ffb74d"></div>
                        </div>
                        <span id="t_sunset">الغروب</span>
                    </button>
                    <button class="cust-theme-btn" onclick="applyTheme('lavender')" data-theme="lavender">
                        <div class="cust-theme-preview" style="background:#f3e8ff">
                            <div class="cust-theme-bar" style="background:#7c3aed"></div>
                            <div class="cust-theme-bar" style="background:#ede9fe"></div>
                            <div class="cust-theme-bar" style="background:#c4b5fd"></div>
                        </div>
                        <span id="t_lavender">اللافندر</span>
                    </button>
                    <button class="cust-theme-btn" onclick="applyTheme('rose')" data-theme="rose">
                        <div class="cust-theme-preview" style="background:#fff1f2">
                            <div class="cust-theme-bar" style="background:#be123c"></div>
                            <div class="cust-theme-bar" style="background:#ffe4e6"></div>
                            <div class="cust-theme-bar" style="background:#fda4af"></div>
                        </div>
                        <span id="t_rose">الورد</span>
                    </button>
                    <button class="cust-theme-btn" onclick="applyTheme('midnight')" data-theme="midnight">
                        <div class="cust-theme-preview" style="background:#0f172a">
                            <div class="cust-theme-bar" style="background:#38bdf8"></div>
                            <div class="cust-theme-bar" style="background:#1e293b"></div>
                            <div class="cust-theme-bar" style="background:#0ea5e9"></div>
                        </div>
                        <span id="t_midnight">منتصف الليل</span>
                    </button>
                </div>
            </div>

            <!-- ألوان الأيام -->
            <div class="cust-section">
                <div class="cust-section-title" id="custDaysLabel">ألوان الأيام</div>
                <div class="cust-days-grid" id="custDaysGrid">
                    <!-- يُبنى بـ JS -->
                </div>
            </div>

            <!-- لون خط الأيام -->
            <div class="cust-section">
                <div class="cust-section-title" id="custDayTextLabel">لون خط أيام الأسبوع</div>
                <div class="cust-days-grid" id="custDayTextGrid">
                    <!-- يُبنى بـ JS -->
                </div>
            </div>

            <!-- ألوان الساعات -->
            <div class="cust-section">
                <div class="cust-section-title" id="custTimeLabel">ألوان فترات الوقت</div>
                <div style="display:flex;flex-direction:column;gap:6px" id="custTimeColors">
                    <!-- يُبنى بـ JS -->
                </div>
            </div>

            <!-- الألوان الأساسية -->
            <div class="cust-section">
                <div class="cust-section-title" id="custBaseLabel">الألوان الأساسية</div>
                <div style="display:flex;flex-direction:column;gap:6px">
                    <div class="cust-color-row">
                        <div class="cust-color-label">لون الخلفية<small id="custBgHint">خلفية الصفحة</small></div>
                        <input type="color" class="cust-color-input" id="c_bg" oninput="previewColor('--bg',this.value)">
                    </div>
                    <div class="cust-color-row">
                        <div class="cust-color-label">لون السطح<small id="custSurfHint">الكاردات والجداول</small></div>
                        <input type="color" class="cust-color-input" id="c_surface" oninput="previewColor('--surface',this.value)">
                    </div>
                    <div class="cust-color-row">
                        <div class="cust-color-label" id="custAccentLbl">لون التمييز<small id="custAccentHint">الأزرار والروابط</small></div>
                        <input type="color" class="cust-color-input" id="c_accent" oninput="previewColor('--btn-primary-bg',this.value)">
                    </div>
                    <div class="cust-color-row">
                        <div class="cust-color-label" id="custCellLbl">لون الخلايا<small id="custCellHint">خلفية خلايا الجدول</small></div>
                        <input type="color" class="cust-color-input" id="c_cell" oninput="previewColor('--cell-bg',this.value)">
                    </div>
                    <div class="cust-color-row">
                        <div class="cust-color-label" id="custTextLbl">لون النص<small id="custTextHint">النص الرئيسي</small></div>
                        <input type="color" class="cust-color-input" id="c_text" oninput="previewColor('--text-primary',this.value)">
                    </div>
                </div>
            </div>

            <!-- حجم الخط وارتفاع الخلايا -->
            <div class="cust-section">
                <div class="cust-section-title" id="custLayoutLabel">تخطيط الجدول</div>
                <div class="cust-slider-row">
                    <div class="cust-slider-header">
                        <span class="cust-slider-label" id="custCellHLabel">ارتفاع الخلية</span>
                        <span class="cust-slider-val" id="custCellHVal">48px</span>
                    </div>
                    <input type="range" class="cust-slider" id="sl_cellH" min="32" max="80" value="48"
                           oninput="previewSlider('--cell-height',this.value+'px','custCellHVal',this.value+'px')">
                </div>
                <div class="cust-slider-row">
                    <div class="cust-slider-header">
                        <span class="cust-slider-label" id="custFontLabel">حجم خط المهام</span>
                        <span class="cust-slider-val" id="custFontVal">8px</span>
                    </div>
                    <input type="range" class="cust-slider" id="sl_font" min="7" max="14" value="8"
                           oninput="previewSlider('--task-font',this.value+'px','custFontVal',this.value+'px')">
                </div>
                <div class="cust-slider-row">
                    <div class="cust-slider-header">
                        <span class="cust-slider-label" id="custRadiusLabel">انحناء الكاردات</span>
                        <span class="cust-slider-val" id="custRadiusVal">3px</span>
                    </div>
                    <input type="range" class="cust-slider" id="sl_radius" min="0" max="16" value="3"
                           oninput="previewSlider('--card-radius',this.value+'px','custRadiusVal',this.value+'px')">
                </div>
            </div>

        </div>
        <div class="cust-footer">
            <button class="cust-reset-btn" onclick="resetCustomizer()" id="custResetBtn">↺ إعادة ضبط</button>
            <button class="cust-apply-btn" onclick="saveCustomizer()" id="custSaveBtn">✓ حفظ التخصيص</button>
        </div>
    </div>
</div>

<!-- Export area (hidden) -->
<div id="export-area">
    <!-- Header bar -->
    <div id="export-topbar" style="
        background: var(--btn-primary-bg);
        padding: 28px 48px 24px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        direction: inherit;
    ">
        <!-- يسار: لوجو + اسم -->
        <div style="display:flex;align-items:center;gap:16px;">
            <svg viewBox="0 0 100 100" fill="none" xmlns="http://www.w3.org/2000/svg" style="width:52px;height:52px;border-radius:14px;box-shadow:0 4px 14px rgba(0,0,0,0.25)">
                <rect width="100" height="100" rx="20" fill="rgba(255,255,255,0.15)"/>
                <path d="M25 30H75V40H25V30Z" fill="white"/>
                <circle cx="50" cy="60" r="15" fill="white"/>
                <rect x="45" y="55" width="10" height="25" fill="rgba(255,255,255,0.3)"/>
                <path d="M30 70L45 55L55 55L70 70H30Z" fill="white"/>
                <text x="50" y="85" font-size="12" text-anchor="middle" fill="rgba(255,255,255,0.4)" font-weight="bold">ت</text>
            </svg>
            <div>
                <div style="font-size:28px;font-weight:900;color:white;line-height:1;letter-spacing:-0.5px;" id="export-header">جدول توقيت الأسبوعي</div>
                <div id="export-custom-title" class="export-custom-title" style="display:none;font-size:18px;color:rgba(255,255,255,0.75);margin-top:4px;font-weight:600;"></div>
            </div>
        </div>
        <!-- يمين: تاريخ -->
        <div id="export-date-info" style="text-align:end;color:rgba(255,255,255,0.8);">
            <div id="export-date-miladi" style="font-size:15px;font-weight:700;"></div>
            <div id="export-date-day" style="font-size:12px;opacity:0.7;margin-top:3px;"></div>
        </div>
    </div>
    <!-- Grid -->
    <div style="padding:0;background:var(--bg);">
        <div id="export-grid-clone"></div>
    </div>
    <!-- Footer -->
    <div id="export-footer" style="
        background: var(--surface);
        border-top: 2px solid var(--border);
        padding: 14px 48px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        direction: inherit;
    ">
        <div style="font-size:13px;color:var(--text-secondary);font-weight:600;" id="export-footer-dev">⚡ توقيت · تطوير: سلطان الحجري</div>
        <div style="font-size:13px;color:var(--text-secondary);" id="export-footer-tasks"></div>
    </div>
</div>

<!-- Task Info Popup — Centered Modal -->
<div class="task-popup-overlay" id="taskPopupOverlay" onclick="closeTaskPopup()">
    <div class="task-popup" id="taskPopup" onclick="event.stopPropagation()">
        <!-- رأس ملون -->
        <div class="task-popup-header">
            <div class="task-popup-color-strip" id="popupColorBar"></div>
            <span class="task-popup-icon" id="popupIcon">📌</span>
            <div class="task-popup-title" id="popupTitle"></div>
            <span class="task-popup-cat" id="popupCat"></span>
        </div>
        <!-- معلومات -->
        <div class="task-popup-body">
            <div class="task-popup-row">
                <div class="task-popup-row-icon">⏱</div>
                <div class="task-popup-row-content">
                    <div class="task-popup-row-label" id="popupTimeLbl">الوقت</div>
                    <div class="task-popup-row-value accent" id="popupTime"></div>
                </div>
            </div>
            <div class="task-popup-row">
                <div class="task-popup-row-icon">📅</div>
                <div class="task-popup-row-content">
                    <div class="task-popup-row-label" id="popupDaysLbl">الأيام</div>
                    <div class="task-popup-row-value" id="popupDays"></div>
                </div>
            </div>
        </div>
        <!-- أزرار -->
        <div class="task-popup-actions">
            <button class="task-popup-btn task-popup-btn-edit" onclick="popupGoEdit()">
                ✏️ <span id="popupEditLbl">تعديل</span>
            </button>
            <button class="task-popup-btn task-popup-btn-close" onclick="closeTaskPopup()">
                ✕ <span id="popupCloseLbl">إغلاق</span>
            </button>
        </div>
    </div>
</div>

<!-- Welcome Message -->
<div class="welcome-overlay" id="welcomeOverlay" onclick="closeWelcome()">
    <div class="welcome-card">
        <span class="welcome-moon">🌙</span>
        <div class="welcome-greeting" id="wcGreeting">أهلاً وسهلاً</div>
        <div class="welcome-name" id="wcName"></div>
        <div class="welcome-divider"></div>
        <div class="welcome-dhikr">
            <div class="welcome-dhikr-text">سُبْحَانَ اللهِ وَبِحَمْدِهِ</div>
            <div class="welcome-dhikr-sub">سبحان الله وبحمده مئة مرة — مُحيت خطاياه وإن كانت مثل زبد البحر</div>
        </div>
        <div class="welcome-salah">
            <div class="welcome-salah-text">اللهم صلِّ وسلِّم على نبينا محمد ﷺ</div>
            <div class="welcome-salah-sub">من صلّى عليّ صلاةً واحدة صلّى الله عليه عشراً</div>
        </div>
        <div class="welcome-tap-hint"><span>✦</span> اضغط في أي مكان للمتابعة</div>
    </div>
</div>

<!-- Timeline Overlay -->
<div class="timeline-overlay" id="timelineOverlay" onclick="closeTimelineOutside(event)">
    <div class="timeline-sheet" id="timelineSheet">
        <button class="timeline-close" onclick="closeTimeline()">✕</button>
        <div class="timeline-header">
            <div class="timeline-header-left">
                <span class="timeline-day-name" id="tlDayName">—</span>
                <span class="timeline-date-str" id="tlDateStr">—</span>
            </div>
            <span class="timeline-clock" id="tlClock">—</span>
        </div>
        <div class="timeline-day-progress">
            <div class="tdp-labels">
                <span id="tlProgStart">4ص</span>
                <span id="tlProgNow"></span>
                <span id="tlProgEnd">10م</span>
            </div>
            <div class="tdp-bar">
                <div class="tdp-fill" id="tlProgFill" style="width:0%"></div>
            </div>
        </div>
        <div class="timeline-body" id="timelineBody">
            <div class="tl-line"></div>
        </div>
        <!-- Info panel داخل الـ timeline -->
        <div class="tl-info-overlay" id="tlInfoOverlay" style="display:none" onclick="closeTlInfo(event)">
            <div class="tl-info-card" onclick="event.stopPropagation()">
                <div class="tl-info-strip" id="tlInfoStrip"></div>
                <div class="tl-info-header">
                    <span class="tl-info-icon" id="tlInfoIcon">📌</span>
                    <div class="tl-info-title" id="tlInfoTitle"></div>
                    <span class="tl-info-cat"   id="tlInfoCat"></span>
                </div>
                <div class="tl-info-rows">
                    <div class="tl-info-row">
                        <span class="tl-info-row-ico">⏱</span>
                        <div><span class="tl-info-row-lbl" id="tlInfoTimeLbl">الوقت</span>
                        <div class="tl-info-row-val accent" id="tlInfoTime"></div></div>
                    </div>
                    <div class="tl-info-row">
                        <span class="tl-info-row-ico">⏳</span>
                        <div><span class="tl-info-row-lbl" id="tlInfoDurLbl">المدة</span>
                        <div class="tl-info-row-val" id="tlInfoDur"></div></div>
                    </div>
                    <div class="tl-info-row">
                        <span class="tl-info-row-ico">📅</span>
                        <div><span class="tl-info-row-lbl" id="tlInfoDaysLbl">الأيام</span>
                        <div class="tl-info-row-val" id="tlInfoDays"></div></div>
                    </div>
                </div>
                <div class="tl-info-actions">
                    <button class="tl-info-btn tl-info-btn-edit" onclick="tlInfoGoEdit()">✏️ <span id="tlInfoEditLbl">تعديل</span></button>
                    <button class="tl-info-btn tl-info-btn-back" onclick="closeTlInfo()">← <span id="tlInfoBackLbl">رجوع</span></button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Task Modal -->
<div class="modal" id="taskModal">
    <div class="modal-content">
        <h3 style="margin-top:0;font-size:1.2rem;" id="modalTitle">مهمة جديدة</h3>

        <!-- Google Calendar direct add button -->
        <div id="gcalAddSection" style="display:none; margin-bottom:10px;">
            <button id="gcalAddBtn" onclick="addToGoogleCalendar()" style="
                width:100%; padding:10px 12px; border-radius:10px;
                border:1.5px solid #4285F4; background:#fff;
                color:#1a202c; font-family:'Cairo',sans-serif;
                font-size:12px; font-weight:700; cursor:pointer;
                display:flex; align-items:center; justify-content:center; gap:8px;
                transition:all 0.2s; box-shadow:0 2px 8px rgba(66,133,244,0.15);
            ">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none">
                    <path d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z" fill="#4285F4"/>
                    <path d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z" fill="#34A853"/>
                    <path d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l3.66-2.84z" fill="#FBBC05"/>
                    <path d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z" fill="#EA4335"/>
                </svg>
                📅 أضف إلى Google Calendar مع تنبيه
            </button>
            <p style="font-size:10px;color:var(--text-secondary);text-align:center;margin-top:5px;line-height:1.4;">
                سيفتح Google Calendar مع المهمة جاهزة — فقط اضغط "حفظ" هناك ✓
            </p>
        </div>

        <div class="form-group">
            <label id="titleLabel">العنوان</label>
            <input type="text" id="taskTitle" placeholder="مثلاً: محاضرة" oninput="this.classList.remove('input-error')">
        </div>
        <div class="form-group">
            <label id="categoryLabel">التصنيف</label>
            <select id="taskCategory" onchange="updateDefaultColor()">
                <option value="lecture"  data-color="#3b82f6">📖 محاضرة</option>
                <option value="work"     data-color="#ef4444">💼 عمل</option>
                <option value="activity" data-color="#10b981">🏀 نشاط</option>
                <option value="daily"    data-color="#f59e0b">🏠 يومية</option>
                <option value="custom"   data-color="#6b7280">🎨 لون مخصص</option>
            </select>
        </div>
        <div class="form-group">
            <label id="colorLabel">اللون</label>
            <div class="color-input-wrapper">
                <input type="color" id="taskColor" class="color-picker" value="#3b82f6">
                <span style="font-size:11px;" id="colorHint">تغيير</span>
            </div>
        </div>
        <!-- أزرار الأيام -->
        <div class="form-group">
            <label id="daysLabel" style="margin-bottom:6px;">الأيام</label>

            <!-- الأيام السبعة -->
            <div class="days-grid" id="daysSelectorContainer">
                <div class="day-toggle"><button class="day-toggle-btn" data-day="0" onclick="toggleDayTime(0,this)">أحد</button></div>
                <div class="day-toggle"><button class="day-toggle-btn" data-day="1" onclick="toggleDayTime(1,this)">اثنين</button></div>
                <div class="day-toggle"><button class="day-toggle-btn" data-day="2" onclick="toggleDayTime(2,this)">ثلاثاء</button></div>
                <div class="day-toggle"><button class="day-toggle-btn" data-day="3" onclick="toggleDayTime(3,this)">أربعاء</button></div>
                <div class="day-toggle"><button class="day-toggle-btn" data-day="4" onclick="toggleDayTime(4,this)">خميس</button></div>
                <div class="day-toggle"><button class="day-toggle-btn" data-day="5" onclick="toggleDayTime(5,this)">جمعة</button></div>
                <div class="day-toggle"><button class="day-toggle-btn" data-day="6" onclick="toggleDayTime(6,this)">سبت</button></div>
            </div>

            <!-- اختصارات سريعة -->
            <div class="days-shortcuts" id="daysShortcuts">
                <button type="button" class="shortcut-btn" onclick="selectDays([0,1,2,3,4,5,6])" id="sc-all">الكل</button>
                <button type="button" class="shortcut-btn" onclick="selectDays([0,1,2,3,4])"     id="sc-weekdays">أيام الدراسة</button>
                <button type="button" class="shortcut-btn" onclick="selectDays([5,6])"            id="sc-weekend">عطلة</button>
                <button type="button" class="shortcut-btn" onclick="selectDays([0,2,4])"          id="sc-odd">أحد-ث-خ</button>
                <button type="button" class="shortcut-btn" onclick="selectDays([1,3])"            id="sc-even">اثنين-أربعاء</button>
                <button type="button" class="shortcut-btn" onclick="clearDays()"                  id="sc-clear" style="color:#ef4444;border-color:#ef4444;">مسح</button>
            </div>
        </div>

        <!-- أوقات كل يوم — تظهر تدريجياً -->
        <div class="day-time-rows" id="dayTimeRows">
            <!-- تُنشأ ديناميكياً بـ JS -->
        </div>
        <button class="btn-add" style="width:100%;padding:12px;margin-top:8px;" onclick="saveTask()" id="saveBtnModal">➕ إضافة</button>
        <button onclick="deleteCurrentTask()" id="deleteBtnModal" style="width:100%;padding:12px;margin-top:6px;border-radius:8px;border:none;background:#ef4444;color:white;font-weight:bold;font-size:13px;cursor:pointer;display:none;font-family:'Cairo',sans-serif;">🗑️ حذف</button>
        <button onclick="hideModal()" style="width:100%;border:none;background:none;color:var(--text-secondary);margin-top:8px;cursor:pointer;font-size:14px;font-family:'Cairo',sans-serif;" id="cancelBtn">إلغاء</button>
    </div>
</div>

<!-- Tutorial Modal -->
<!-- ══════════════════════════════════════════════════════════
     ONBOARDING MODAL
══════════════════════════════════════════════════════════ -->
<div class="ob-overlay" id="obOverlay">
    <div class="ob-card">
        <div class="ob-progress"><div class="ob-progress-fill" id="obProgress"></div></div>
        <div class="ob-slides" id="obSlides"></div>
        <div class="ob-dots"   id="obDots"></div>
        <div class="ob-footer">
            <button class="ob-btn-skip" id="obSkipBtn" onclick="closeOnboarding()">تخطي</button>
            <button class="ob-btn-next" id="obNextBtn" onclick="nextSlide()">
                <span id="obNextTxt">التالي</span>
                <span id="obNextArrow">←</span>
            </button>
        </div>
    </div>
</div>

<!-- Toast -->
<div id="toast"></div>

<!-- ══════════════════════════════════════════════════════════
     JAVASCRIPT
══════════════════════════════════════════════════════════ -->
<script>
// ─── Translations ────────────────────────────────────────────
const translations = {
    ar: {
        // عام
        title:"توقيت", taskCountPrefix:"مهام", tagline:"نظم وقتك بذكاء وبساطة",
        // أزرار الهيدر
        exportBtn:"📸 حفظ", addBtn:"+ إضافة", langBtn:"English",
        darkBtn:"🌙", lightBtn:"☀️",
        // User bar
        logoutBtn:"خروج", tasksBadgeTitle:"قائمة المهام",
        // المودال
        modalTitleAdd:"مهمة جديدة", modalTitleEdit:"تعديل مهمة",
        titleLabel:"العنوان", placeholderTitle:"مثلاً: محاضرة",
        categoryLabel:"التصنيف", colorLabel:"اللون", colorHint:"تغيير",
        daysLabel:"الأيام", startLabel:"من", endLabel:"إلى",
        saveBtnAdd:"➕ إضافة", saveBtnEdit:"✅ تحديث",
        cancelBtn:"إلغاء", deleteBtn:"🗑️ حذف",
        gcalBtn:"📅 أضف إلى Google Calendar مع تنبيه",
        gcalHint:'سيفتح Google Calendar مع المهمة جاهزة — فقط اضغط "حفظ" هناك ✓',
        // التصنيفات
        categoryLecture:"📖 محاضرة", categoryWork:"💼 عمل",
        categoryActivity:"🏀 نشاط", categoryDaily:"🏠 يومية", categoryCustom:"🎨 لون مخصص",
        // الأيام
        dayNames:['الأحد','الاثنين','الثلاثاء','الأربعاء','الخميس','الجمعة','السبت'],
        dayShort:['أحد','اثنين','ثلاثاء','أربعاء','خميس','جمعة','سبت'],
        // الجدول
        timeHeader:"الوقت", exportHeader:"جدول توقيت الأسبوعي",
        startHourLabel:"بداية اليوم:", endHourLabel:"نهاية اليوم:",
        // وقت picker
        copyAll:"نسخ للكل", timeCopied:"تم نسخ الوقت لكل الأيام ✓",
        pickDayHint:"اختر يوماً من الأعلى لضبط وقته ⬆️",
        // لوحة المهام
        panelTitle:"كل المهام",
        filterAll:"🔎 الكل", filterLecture:"📖 محاضرة", filterWork:"💼 عمل",
        filterActivity:"🏀 نشاط", filterDaily:"🏠 يومية", filterCustom:"🎨 مخصص",
        searchPlaceholder:"🔍 ابحث عن مهمة...",
        emptySearch:"لا توجد نتائج للبحث", emptyTasks:"لا توجد مهام بعد",
        diffTimes:"أوقات مختلفة",
        // رسائل
        alertMsg:"يرجى إدخال العنوان وتحديد الأيام",
        deleteConfirm:"هل تريد حذف هذه المهمة؟",
        toastAdded:"✅ تمت الإضافة", toastUpdated:"✅ تم التحديث",
        toastDeleted:"🗑️ تم الحذف", toastGcal:"تم فتح Google Calendar 📅",
        errTitle:"أدخل اسم المهمة أولاً", errDay:"اختر يوماً واحداً على الأقل",
        // Auth
        loginTab:"تسجيل الدخول", registerTab:"حساب جديد",
        loginBtn:"دخول →", registerBtn:"إنشاء الحساب ✨",
        userLabel:"اسم المستخدم أو البريد الإلكتروني",
        userPlaceholder:"أدخل اسم المستخدم أو البريد",
        passLabel:"كلمة المرور", passPlaceholder:"كلمة المرور",
        regUserLabel:"اسم المستخدم", regUserPlaceholder:"مثال: ahmed2025",
        regDisplayLabel:"الاسم الظاهر", regDisplayPlaceholder:"مثال: أحمد محمد",
        regEmailLabel:"البريد الإلكتروني", 
        regPassLabel:"كلمة المرور (6 أحرف على الأقل)", regPassPlaceholder:"كلمة مرور قوية",
        errLogin:"أدخل بيانات الدخول", errRegister:"أكمل البيانات المطلوبة",
        errPassLen:"كلمة المرور يجب أن تكون 6 أحرف على الأقل",
        toastRegSuccess:"تم إنشاء الحساب بنجاح! 🎉",
        // Onboarding
        obSkip:"تخطي", obNext:"التالي", obStart:"ابدأ الآن 🚀",
        titlePlaceholder:"✏️ أضف عنواناً للجدول... (اختياري)",
        scAll:"الكل", scWeekdays:"أيام الدراسة", scWeekend:"عطلة",
        scOdd:"أحد-ث-خ", scEven:"اثنين-أربعاء", scClear:"مسح",
        timeSeparator:" - ",
    },
    en: {
        // General
        title:"Tawqit", taskCountPrefix:"tasks", tagline:"Smart & simple planner",
        // Header buttons
        exportBtn:"📸 Save", addBtn:"+ Add", langBtn:"عربي",
        darkBtn:"🌙", lightBtn:"☀️",
        // User bar
        logoutBtn:"Logout", tasksBadgeTitle:"Tasks list",
        // Modal
        modalTitleAdd:"New Task", modalTitleEdit:"Edit Task",
        titleLabel:"Title", placeholderTitle:"e.g., Lecture",
        categoryLabel:"Category", colorLabel:"Color", colorHint:"Change",
        daysLabel:"Days", startLabel:"From", endLabel:"To",
        saveBtnAdd:"➕ Add", saveBtnEdit:"✅ Update",
        cancelBtn:"Cancel", deleteBtn:"🗑️ Delete",
        gcalBtn:"📅 Add to Google Calendar with reminder",
        gcalHint:'Google Calendar will open with the event ready — just press "Save" there ✓',
        // Categories
        categoryLecture:"📖 Lecture", categoryWork:"💼 Work",
        categoryActivity:"🏀 Activity", categoryDaily:"🏠 Daily", categoryCustom:"🎨 Custom color",
        // Days
        dayNames:['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'],
        dayShort:['Sun','Mon','Tue','Wed','Thu','Fri','Sat'],
        // Grid
        timeHeader:"Time", exportHeader:"Tawqit Weekly Schedule",
        startHourLabel:"Day start:", endHourLabel:"Day end:",
        // Time picker
        copyAll:"Copy to all", timeCopied:"Time copied to all days ✓",
        pickDayHint:"Select a day above to set its time ⬆️",
        // Tasks panel
        panelTitle:"All Tasks",
        filterAll:"🔎 All", filterLecture:"📖 Lecture", filterWork:"💼 Work",
        filterActivity:"🏀 Activity", filterDaily:"🏠 Daily", filterCustom:"🎨 Custom",
        searchPlaceholder:"🔍 Search tasks...",
        emptySearch:"No results found", emptyTasks:"No tasks yet",
        diffTimes:"different times",
        // Messages
        alertMsg:"Please enter a title and select days",
        deleteConfirm:"Delete this task?",
        toastAdded:"✅ Task added", toastUpdated:"✅ Task updated",
        toastDeleted:"🗑️ Deleted", toastGcal:"Opened Google Calendar 📅",
        errTitle:"Please enter a task title first", errDay:"Select at least one day",
        // Auth
        loginTab:"Sign In", registerTab:"New Account",
        loginBtn:"Sign In →", registerBtn:"Create Account ✨",
        userLabel:"Username or Email",
        userPlaceholder:"Enter username or email",
        passLabel:"Password", passPlaceholder:"Your password",
        regUserLabel:"Username", regUserPlaceholder:"e.g., ahmed2025",
        regDisplayLabel:"Display Name", regDisplayPlaceholder:"e.g., Ahmed Mohammed",
        regEmailLabel:"Email",
        regPassLabel:"Password (at least 10 characters)", regPassPlaceholder:"Strong password",
        errLogin:"Please enter your credentials", errRegister:"Please complete all required fields",
        errPassLen:"Password must be at least 10 characters",
        toastRegSuccess:"Account created successfully! 🎉",
        // Onboarding
        obSkip:"Skip", obNext:"Next", obStart:"Start Now 🚀",
        titlePlaceholder:"✏️ Add a schedule title... (optional)",
        scAll:"All", scWeekdays:"Weekdays", scWeekend:"Weekend",
        scOdd:"Sun-Tue-Thu", scEven:"Mon-Wed", scClear:"Clear",
        timeSeparator:" - ",
    }
};

// ─── State ───────────────────────────────────────────────────
let currentLang     = 'ar';
let darkMode        = false;
let tasks           = [];
let editId          = null;
let startHour       = 4;
let endHour         = 22;
let currentUser     = null;
let googleConnected = false;

const startHourSelect = document.getElementById('startHourSelect');
const endHourSelect   = document.getElementById('endHourSelect');

// ─── Toast ───────────────────────────────────────────────────
// ── Ripple effect على الأزرار ──────────────────────────────
function addRipple(btn, e) {
    const r    = document.createElement('span');
    r.className = 'btn-ripple';
    const rect  = btn.getBoundingClientRect();
    r.style.left = (e.clientX - rect.left) + 'px';
    r.style.top  = (e.clientY - rect.top)  + 'px';
    btn.appendChild(r);
    setTimeout(() => r.remove(), 600);
}

document.addEventListener('click', function(e) {
    const btn = e.target.closest(
        '.btn-add,.btn-export,.btn-lang,.btn-darkmode,.btn-timeline,.btn-tasks-list,.btn-help,.ob-btn-next,.ob-btn-skip'
    );
    if (btn) addRipple(btn, e);
});

// ── Task card pop animation when rendered ──────────────────
function animateNewCards() {
    document.querySelectorAll('.task-card:not(.animated)').forEach((card, i) => {
        card.classList.add('animated');
        card.style.animationDelay = (i * 30) + 'ms';
        card.classList.add('new-task');
        setTimeout(() => {
            card.style.animationDelay = '';
            card.classList.remove('new-task');
        }, 500 + i * 30);
    });
}

// ── Smooth dark mode toggle ────────────────────────────────
function smoothDarkModeFlash() {
    const flash = document.createElement('div');
    flash.style.cssText = [
        'position:fixed','inset:0','z-index:99998',
        'background:rgba(0,0,0,0.15)',
        'pointer-events:none',
        'transition:opacity 0.35s ease',
        'opacity:1'
    ].join(';');
    document.body.appendChild(flash);
    requestAnimationFrame(() => {
        flash.style.opacity = '0';
        setTimeout(() => flash.remove(), 380);
    });
}

function showToast(msg, type = '') {
    const t = document.getElementById('toast');
    // أوقف أي hide سابق
    clearTimeout(t._hideTimer);
    t.className = '';
    t.textContent = msg;
    void t.offsetWidth; // reflow لإعادة animation
    t.className = 'show ' + type;
    t._hideTimer = setTimeout(() => {
        t.classList.add('hide');
        setTimeout(() => { t.className = ''; }, 320);
    }, 2700);
}

// ─── Auth ─────────────────────────────────────────────────────
function switchTab(tab) {
    document.getElementById('loginForm').style.display    = tab === 'login'    ? 'flex' : 'none';
    document.getElementById('registerForm').style.display = tab === 'register' ? 'flex' : 'none';
    document.getElementById('tabLogin').classList.toggle('active',    tab === 'login');
    document.getElementById('tabRegister').classList.toggle('active', tab === 'register');
}

// ── Auth screen language toggle ──────────────────────────────
let _authLang = localStorage.getItem('tawqit_lang') || 'ar';

function toggleAuthLang() {
    _authLang = _authLang === 'ar' ? 'en' : 'ar';
    localStorage.setItem('tawqit_lang', _authLang);
    applyAuthLang();
}

function applyAuthLang() {
    const AR  = _authLang === 'ar';
    const dir = AR ? 'rtl' : 'ltr';
    document.documentElement.dir  = dir;
    document.documentElement.lang = _authLang;

    const $ = id => document.getElementById(id);
    const set = (id, txt) => { const e = $(id); if(e) e.textContent = txt; };
    const ph  = (id, txt) => { const e = $(id); if(e) e.placeholder  = txt; };

    // زر اللغة
    const btn = $('authLangBtn');
    if (btn) btn.textContent = AR ? 'EN' : 'عربي';

    // العنوان والوصف
    set('authTagline', AR ? 'نظّم وقتك بذكاء وبساطة' : 'Organize your time smartly');

    // التبويبات
    set('tabLogin',    AR ? 'تسجيل الدخول' : 'Login');
    set('tabRegister', AR ? 'حساب جديد'    : 'Register');

    // Login labels
    set('loginInputLbl', AR ? 'اسم المستخدم أو البريد الإلكتروني' : 'Username or Email');
    set('loginPassLbl',  AR ? 'كلمة المرور'                         : 'Password');
    ph('loginInput', AR ? 'أدخل اسم المستخدم أو البريد' : 'Enter username or email');
    ph('loginPass',  AR ? 'كلمة المرور' : 'Password');
    set('loginBtn', AR ? 'دخول →' : 'Login →');

    // Register labels
    set('regUserLbl',    AR ? 'اسم المستخدم'       : 'Username');
    set('regDisplayLbl', AR ? 'الاسم الظاهر'        : 'Display Name');
    set('regEmailLbl',   AR ? 'البريد الإلكتروني'   : 'Email');
    set('regPassLbl',    AR ? 'كلمة المرور'          : 'Password');
    ph('regUsername', AR ? 'مثال: ahmed2025'  : 'e.g. sultan2025');
    ph('regDisplay',  AR ? 'مثال: أحمد محمد' : 'e.g. Sultan Al-Hajri');
    ph('regPass',     AR ? 'كلمة مرور قوية'  : 'Strong password');
    set('registerBtn', AR ? 'إنشاء الحساب ✨' : 'Create Account ✨');

    // Features — 10 ميزات كاملة
    set('featTitle', AR ? '✨ ماذا ستحصل؟' : '✨ What you get');
    const feats = AR ? [
        ['📅','جدول أسبوعي',         'شوف أسبوعك كاملاً بلمحة'],
        ['⏱️','خط زمني حي',          'تابع مهامك لحظة بلحظة'],
        ['🔁','وقت مختلف لكل يوم',   'نفس المهمة بأوقات مختلفة'],
        ['🎨','تخصيص كامل',          'ألوان وثيمات وخطوط'],
        ['🌙','وضع ليلي',            'مريح للعيون دائماً'],
        ['📸','تصدير صورة',          'شارك جدولك بجمال'],
        ['🕐','ساعة ذكية',           'وقت دقيق حسب منطقتك'],
        ['📅','Google Calendar',     'مزامنة وتنبيهات تلقائية'],
        ['🌍','عربي وإنجليزي',       'بدّل اللغة بضغطة'],
        ['📋','لوحة المهام',         'بحث وفلتر وتعديل سريع'],
    ] : [
        ['📅','Weekly Grid',         'See your full week at a glance'],
        ['⏱️','Live Timeline',       'Track tasks moment by moment'],
        ['🔁','Custom Daily Times',  'Same task, different times'],
        ['🎨','Full Customization',  'Colors, themes & fonts'],
        ['🌙','Dark Mode',           'Easy on the eyes always'],
        ['📸','Export Image',        'Share your schedule beautifully'],
        ['🕐','Smart Clock',         'Accurate time by timezone'],
        ['📅','Google Calendar',     'Sync & auto reminders'],
        ['🌍','AR & EN',             'Switch language instantly'],
        ['📋','Tasks Panel',         'Search, filter & edit fast'],
    ];
    ['feat1','feat2','feat3','feat4','feat5','feat6','feat7','feat8','feat9','feat10'].forEach((id,i) => {
        const el = $(id);
        if (!el) return;
        el.innerHTML = feats[i][1] + '<small>' + feats[i][2] + '</small>';
    });

    // Footer
    set('authFooterDev',     AR ? '⚡ تم التطوير بواسطة سلطان الحجري' : '⚡ Developed by Sultan Al-Hajri');
    set('authFooterContact', '');
    const fc = $('authFooterContact');
    if (fc) fc.innerHTML = (AR ? 'للتواصل: ' : 'Contact: ') + '<a href="#" target="_blank" rel="noopener" style="color:#25d366;font-weight:700;text-decoration:none;">💬 تواصل</a>';
}

// تشغيل applyAuthLang عند تحميل الصفحة
document.addEventListener('DOMContentLoaded', () => {
    _authLang = localStorage.getItem('tawqit_lang') || 'ar';
    applyAuthLang();
});

async function doLogin() {
    const btn   = document.getElementById('loginBtn');
    const err   = document.getElementById('loginError');
    const login = document.getElementById('loginInput').value.trim();
    const pass  = document.getElementById('loginPass').value;
    if (!login || !pass) { showAuthError(err, translations[currentLang].errLogin); return; }

    btn.disabled = true;
    btn.innerHTML = '<span class="spinner"></span>';
    err.classList.remove('visible');

    const res = await api('login', { login, password: pass });
    btn.disabled = false;
    btn.textContent = translations[currentLang].loginBtn;

    if (res.ok) {
        initUserSession(res.user);
    } else {
        showAuthError(err, res.error || 'خطأ في الدخول');
    }
}

async function doRegister() {
    const btn      = document.getElementById('registerBtn');
    const err      = document.getElementById('registerError');
    const username = document.getElementById('regUsername').value.trim();
    const display  = document.getElementById('regDisplay').value.trim();
    const email    = document.getElementById('regEmail').value.trim();
    const pass     = document.getElementById('regPass').value;

    if (!username || !email || !pass) { showAuthError(err, translations[currentLang].errRegister); return; }
    if (pass.length < 6) { showAuthError(err, translations[currentLang].errPassLen); return; }

    btn.disabled = true;
    btn.innerHTML = '<span class="spinner"></span>';
    err.classList.remove('visible');

    const res = await api('register', { username, display_name: display || username, email, password: pass });
    btn.disabled = false;
    btn.textContent = translations[currentLang].registerBtn;

    if (res.ok) {
        showToast(translations[currentLang].toastRegSuccess, 'success');
        initUserSession(res.user);
    } else {
        showAuthError(err, res.error || 'خطأ في التسجيل');
    }
}

function showAuthError(el, msg) {
    el.textContent = msg;
    el.classList.add('visible');
}

async function doLogout() {
    await api('logout', {});
    currentUser     = null;
    googleConnected = false;
    tasks           = [];
    document.getElementById('appScreen').classList.remove('visible');
    document.getElementById('authScreen').classList.add('visible');
    showToast('تم تسجيل الخروج');
}

// ─── Google Calendar — Direct URL (no OAuth needed) ──────────
const GCAL_DAY_MAP = ['SU','MO','TU','WE','TH','FR','SA'];

function buildGoogleCalendarURL(title, start, end, days, category) {
    // أقرب يوم من الأيام المختارة
    const today = new Date();
    const todayDay = today.getDay(); // 0=Sun
    let targetDay = days[0];
    let diff = (targetDay - todayDay + 7) % 7;
    if (diff === 0) diff = 7;
    const eventDate = new Date(today);
    eventDate.setDate(today.getDate() + diff);

    // تنسيق التاريخ YYYYMMDD
    const dateStr = eventDate.toISOString().slice(0,10).replace(/-/g,'');

    // تنسيق الوقت HHmmss
    const startStr = start.replace(':','') + '00';
    const endStr   = end.replace(':','')   + '00';

    // تكرار أسبوعي للأيام المختارة
    const byday = days.map(d => GCAL_DAY_MAP[d]).join(',');
    const rrule = `RRULE:FREQ=WEEKLY;BYDAY=${byday}`;

    // وصف المهمة
    const categoryAr = {lecture:'محاضرة',work:'عمل',activity:'نشاط',daily:'يومية',custom:'مخصص'};
    const desc = `📚 التصنيف: ${categoryAr[category]||category}\n⏰ من ${start} إلى ${end}\n\nتمت الإضافة من تطبيق توقيت Tawqit`;

    const params = new URLSearchParams({
        action:   'TEMPLATE',
        text:     title,
        dates:    `${dateStr}T${startStr}/${dateStr}T${endStr}`,
        details:  desc,
        recur:    rrule,
        sf:       'true',
        output:   'xml',
    });

    return 'https://calendar.google.com/calendar/render?' + params.toString();
}

function addToGoogleCalendar() {
    const title    = document.getElementById('taskTitle').value.trim();
    const category = document.getElementById('taskCategory').value;
    const days     = Object.keys(dayTimeMap).map(Number);

    if (!title) { showToast(translations[currentLang].errTitle, 'error'); return; }
    if (days.length === 0) { showToast(translations[currentLang].errDay, 'error'); return; }

    // إذا كل الأيام بنفس الوقت → حدث واحد متكرر
    // إذا أوقات مختلفة → نفتح نافذة لكل يوم
    const times = days.map(d => dayTimeMap[d]);
    const allSame = times.every(t => t.start === times[0].start && t.end === times[0].end);

    if (allSame) {
        const url = buildGoogleCalendarURL(title, times[0].start, times[0].end, days, category);
        window.open(url, '_blank');
        showToast('تم فتح Google Calendar 📅', 'success');
    } else {
        // فتح نافذة لكل يوم بوقته
        days.forEach((d, i) => {
            setTimeout(() => {
                const t = dayTimeMap[d];
                const url = buildGoogleCalendarURL(title, t.start, t.end, [d], category);
                window.open(url, '_blank');
            }, i * 600);
        });
        showToast(`سيتم فتح ${days.length} نوافذ لكل يوم 📅`, 'success');
    }
}

function updateGoogleUI() {
    // الآن لا يوجد OAuth — فقط نظهر قسم الإضافة في المودال عند كتابة العنوان
}

// ─── Init user session after login/register ───────────────────
// ── Ripple effect على الأزرار ──────────────────────────────
function addRipple(e) {
    const btn  = e.currentTarget;
    const rpl  = document.createElement('span');
    rpl.className = 'btn-ripple';
    const rect = btn.getBoundingClientRect();
    rpl.style.left = (e.clientX - rect.left) + 'px';
    rpl.style.top  = (e.clientY - rect.top)  + 'px';
    btn.appendChild(rpl);
    setTimeout(() => rpl.remove(), 620);
}
document.querySelectorAll(
    '.btn-add,.btn-export,.btn-lang,.btn-darkmode,.btn-timeline,.btn-tasks-list,.btn-help'
).forEach(btn => btn.addEventListener('click', addRipple));

function initUserSession(user) {
    currentUser = user;
    currentLang = user.lang || 'ar';
    darkMode    = user.dark_mode || false;
    startHour   = user.start_hour || 4;
    endHour     = user.end_hour   || 22;
    googleConnected = user.google_connected || false;

    // Update UI
    document.getElementById('userDisplayName').textContent = user.display_name || user.username;
    const av = document.getElementById('userAvatar');
    const name = (user.display_name || user.username || '?');
    av.textContent = name.charAt(0).toUpperCase();
    av.style.background = user.avatar_color || '#3b82f6';

    document.body.className = darkMode ? 'dark-mode' : 'light-mode';
    document.documentElement.dir = currentLang === 'ar' ? 'rtl' : 'ltr';
    document.documentElement.lang = currentLang;

    updateGoogleUI();

    document.getElementById('authScreen').classList.remove('visible');
    document.getElementById('appScreen').classList.add('visible');

    populateHourSelects();
    initGrid();
    applyLanguage();
    loadScheduleTitle();

    // Show toast for Google messages
    <?php if ($msg === 'google_ok'): ?>
    showToast('تم ربط Google Calendar بنجاح! 🎉', 'success');
    <?php elseif ($msg === 'google_error'): ?>
    showToast('حدث خطأ في ربط Google Calendar', 'error');
    <?php endif; ?>

    // ── رسالة الترحيب — تظهر في كل دخول
    setTimeout(() => openWelcome(user.username || user.name || ''), 300);

    // ── تطبيق التخصيصات المحفوظة
    applySavedCustomizer();

    // ── تشغيل ساعة التاريخ
    startDatetimeClock();

    // ── Onboarding: يظهر تلقائياً أول مرة بعد تحميل المهام
    if (!localStorage.getItem('tawqit_ob_done')) {
        loadTasks().then(() => setTimeout(openOnboarding, 400));
    } else {
        loadTasks();
    }
}

// ─── API helper ───────────────────────────────────────────────
// API path
const API_URL = window.location.pathname;
let CSRF_TOKEN = <?= json_encode($_SESSION['csrf_token'] ?? '') ?>;

function escHtml(v){return String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));}
async function api(action, body) {
    try {
        const r = await fetch(`${API_URL}?action=${action}`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF_TOKEN },
            body: JSON.stringify(body),
        });
        if (!r.ok) {
            const txt = await r.text();
            console.error('Server error:', r.status, txt);
            // حاول قراءة رسالة الخطأ من JSON
            try {
                const errJson = JSON.parse(txt);
                return { error: errJson.error || `خطأ من السيرفر (${r.status})` };
            } catch(e) {
                return { error: `خطأ من السيرفر (${r.status})` };
            }
        }
        const text = await r.text();
        try {
            const parsed = JSON.parse(text);
            if (parsed.csrf_token) CSRF_TOKEN = parsed.csrf_token;
            return parsed;
        } catch(e) {
            console.error('JSON parse error:', text);
            return { error: 'رد غير صالح من السيرفر' };
        }
    } catch(e) {
        console.error('Fetch error:', e);
        return { error: 'خطأ في الاتصال: ' + e.message };
    }
}

// ─── Load tasks from server ───────────────────────────────────
async function loadTasks() {
    try {
        const r    = await fetch(API_URL + '?action=get_tasks');
        const data = await r.json();
        if (data.tasks) {
            tasks = data.tasks;
            renderTasks();
            updateTaskCount();
        }
    } catch(e) {
        console.error('loadTasks error:', e);
    }
}

// ─── Language & UI ───────────────────────────────────────────
function toggleLanguage() {
    currentLang = currentLang === 'ar' ? 'en' : 'ar';
    document.documentElement.dir  = currentLang === 'ar' ? 'rtl' : 'ltr';
    document.documentElement.lang = currentLang;
    applyLanguage();
    populateHourSelects();
    initGrid();
    renderTasks();
    saveSettings();
}

function applyLanguage() {
    const T  = translations[currentLang];
    const AR = currentLang === 'ar';

    // ── اتجاه الصفحة
    document.documentElement.dir  = AR ? 'rtl' : 'ltr';
    document.documentElement.lang = currentLang;

    // ── هيدر وبراند
    _txt('appTitle',       T.title);
    _txt('tagline',        T.tagline);
    _txt('exportBtn',      T.exportBtn);
    _txt('addBtnHeader',   T.addBtn);
    _txt('langToggle',     T.langBtn);
    _txt('darkModeToggle', darkMode ? T.lightBtn : T.darkBtn);
    _txt('startHourLabel', T.startHourLabel);
    _txt('endHourLabel',   T.endHourLabel);
    _txt('export-header',  T.exportHeader);

    // ── User bar
    _txt('logoutBtn', T.logoutBtn);

    // ── المودال
    _txt('titleLabel',    T.titleLabel);
    _txt('categoryLabel', T.categoryLabel);
    _txt('colorLabel',    T.colorLabel);
    _txt('colorHint',     T.colorHint);
    _txt('daysLabel',     T.daysLabel);
    _txt('startLabel',    T.startLabel);
    _txt('endLabel',      T.endLabel);
    _txt('cancelBtn',     T.cancelBtn);
    _ph ('taskTitle',     T.placeholderTitle);

    // ── تحديث لوحة التخصيص
    translateCustomizer();

    // ── Footer الرئيسي
    const AR2 = currentLang === 'ar';
    const fd  = document.getElementById('footerDev');
    const fc2 = document.getElementById('footerContact');
    if (fd)  fd.innerHTML  = AR2 ? '⚡ تم التطوير بواسطة <strong>سلطان الحجري</strong>' : '⚡ Developed by <strong>Sultan Al-Hajri</strong>';
    if (fc2) fc2.innerHTML = (AR2 ? 'للتواصل: ' : 'Contact: ') + '<a href="#" target="_blank" rel="noopener" style="color:#25d366;font-weight:700;text-decoration:none;">💬 تواصل</a>';

    // Google Calendar زر
    const gcalBtn  = document.getElementById('gcalAddBtn');
    const gcalHint = document.querySelector('#gcalAddSection p');
    if (gcalBtn)  gcalBtn.childNodes[gcalBtn.childNodes.length-1].textContent = ' ' + T.gcalBtn.replace(/^📅 ?/,'');
    if (gcalHint) gcalHint.textContent = T.gcalHint;

    // ── أزرار حذف في المودال
    const delBtn = document.getElementById('deleteBtnModal');
    if (delBtn) delBtn.textContent = T.deleteBtn;

    // ── التصنيفات
    const cat = document.getElementById('taskCategory');
    if (cat) {
        cat.options[0].text = T.categoryLecture;
        cat.options[1].text = T.categoryWork;
        cat.options[2].text = T.categoryActivity;
        cat.options[3].text = T.categoryDaily;
        cat.options[4].text = T.categoryCustom;
    }

    // ── أزرار الأيام في المودال
    document.querySelectorAll('.day-toggle-btn').forEach((btn, i) => {
        btn.textContent = T.dayShort[i];
    });

    // ── شاشة Auth
    _txt('tabLogin',    T.loginTab);
    _txt('tabRegister', T.registerTab);
    _txt('loginBtn',    T.loginBtn);
    _txt('registerBtn', T.registerBtn);
    // labels الـ auth
    const authLabels = [
        ['loginInput',   'placeholder', T.userPlaceholder],
        ['loginPass',    'placeholder', T.passPlaceholder],
        ['regUsername',  'placeholder', T.regUserPlaceholder],
        ['regDisplay',   'placeholder', T.regDisplayPlaceholder],
        ['regEmail',     'placeholder', 'example@mail.com'],
        ['regPass',      'placeholder', T.regPassPlaceholder],
    ];
    authLabels.forEach(([id, attr, val]) => {
        const el = document.getElementById(id);
        if (el) el[attr] = val;
    });
    // auth input labels
    const loginForm   = document.getElementById('loginForm');
    const registerForm= document.getElementById('registerForm');
    if (loginForm) {
        const lbls = loginForm.querySelectorAll('.auth-input-group label');
        if (lbls[0]) lbls[0].childNodes[0].textContent = T.userLabel;
        if (lbls[1]) lbls[1].textContent = T.passLabel;
    }
    if (registerForm) {
        const lbls = registerForm.querySelectorAll('.auth-input-group label');
        if (lbls[0]) lbls[0].childNodes[0].textContent = T.regUserLabel;
        if (lbls[1]) lbls[1].textContent = T.regDisplayLabel;
        if (lbls[2]) lbls[2].childNodes[0].textContent = T.regEmailLabel;
        if (lbls[3]) lbls[3].childNodes[0].textContent = T.regPassLabel;
    }

    // ── لوحة المهام
    _txt('panelTitle', T.panelTitle);
    const filterBar = document.getElementById('filterBar');
    if (filterBar) {
        const chips  = filterBar.querySelectorAll('.filter-chip');
        const labels = [T.filterAll,T.filterLecture,T.filterWork,T.filterActivity,T.filterDaily,T.filterCustom];
        chips.forEach((c,i) => { if (labels[i]) c.textContent = labels[i]; });
    }
    _ph('tasksSearchInput', T.searchPlaceholder);
    _ph('scheduleTitleInput', T.titlePlaceholder);

    // ── أزرار اختصار الأيام
    if(document.getElementById('sc-all')) {
        document.getElementById('sc-all').textContent      = T.scAll;
        document.getElementById('sc-weekdays').textContent = T.scWeekdays;
        document.getElementById('sc-weekend').textContent  = T.scWeekend;
        document.getElementById('sc-odd').textContent      = T.scOdd;
        document.getElementById('sc-even').textContent     = T.scEven;
        document.getElementById('sc-clear').textContent    = T.scClear;
    }

    // ── Onboarding (تحديث اللغة إن كانت مفتوحة)
    if (document.getElementById('obOverlay').classList.contains('open')) renderOb();

    // ── Grid & counts
    updateTaskCount();
    updateModalTitleAndButton();
    populateHourSelects();
    if (document.getElementById('scheduleGrid').innerHTML) {
        initGrid();
        renderTasks();
    }
    if (document.getElementById('tasksPanel')?.classList.contains('open')) {
        renderTasksList();
    }
    if (dayTimeMap && Object.keys(dayTimeMap).length) renderDayTimeRows();
}

// helpers
function _txt(id, v) { const e=document.getElementById(id); if(e&&v!==undefined) e.textContent=v; }
function _ph(id, v)  { const e=document.getElementById(id); if(e&&v!==undefined) e.placeholder=v; }

function updateTaskCount() {
    const txt = `${tasks.length} ${translations[currentLang].taskCountPrefix}`;
    document.getElementById('taskCount').innerText = txt;
    const bar = document.getElementById('taskCountBar');
    if (bar) bar.innerText = txt;
    // تحديث badge زر القائمة
    const badge = document.getElementById('tasksBadge');
    if (badge) badge.textContent = tasks.length;
}

// ─── Tasks Panel ──────────────────────────────────────────────
let currentFilter = 'all';

function openTasksPanel() {
    document.getElementById('tasksPanel').classList.add('open');
    document.getElementById('tasksPanelOverlay').classList.add('open');
    document.body.style.overflow = 'hidden';
    renderTasksList();
}

function closeTasksPanel() {
    document.getElementById('tasksPanel').classList.remove('open');
    document.getElementById('tasksPanelOverlay').classList.remove('open');
    document.body.style.overflow = '';
}

function setFilter(filter, el) {
    currentFilter = filter;
    document.querySelectorAll('.filter-chip').forEach(c => c.classList.remove('active'));
    el.classList.add('active');
    renderTasksList();
}

const catIcons = { lecture:'📖', work:'💼', activity:'🏀', daily:'🏠', custom:'🎨' };
const catNamesAr = { lecture:'محاضرة', work:'عمل', activity:'نشاط', daily:'يومية', custom:'مخصص' };
const catNamesEn = { lecture:'Lecture', work:'Work', activity:'Activity', daily:'Daily', custom:'Custom' };

function getTaskTimeDisplay(task) {
    const rawDT = task.dayTimes || {};
    const keys  = Object.keys(rawDT);
    if (keys.length <= 1) return `${fmt12(task.start)} – ${fmt12(task.end)}`;
    // عدة أوقات مختلفة
    const times = [...new Set(keys.map(k => `${fmt12(rawDT[k].start)}–${fmt12(rawDT[k].end)}`))];
    if (times.length === 1) return times[0];
    const label = translations[currentLang].diffTimes;
    return `${times.length} ${label}`;
}

function renderTasksList() {
    const container   = document.getElementById('tasksList');
    const searchVal   = (document.getElementById('tasksSearchInput')?.value || '').trim().toLowerCase();
    const T           = translations[currentLang];
    const dayShort    = T.dayShort;

    let filtered = tasks.filter(t => {
        const matchFilter = currentFilter === 'all' || t.category === currentFilter;
        const matchSearch = !searchVal || t.title.toLowerCase().includes(searchVal);
        return matchFilter && matchSearch;
    });

    // ترتيب: حسب وقت البداية
    filtered.sort((a,b) => a.start.localeCompare(b.start));

    document.getElementById('panelCount').textContent = filtered.length;

    if (filtered.length === 0) {
        container.innerHTML = `
            <div class="tasks-empty">
                <div class="tasks-empty-icon">${searchVal ? '🔍' : '📭'}</div>
                <p>${searchVal ? translations[currentLang].emptySearch : translations[currentLang].emptyTasks}</p>
            </div>`;
        return;
    }

    container.innerHTML = '';
    filtered.forEach((task, idx) => {
        const catName = currentLang === 'ar'
            ? (catNamesAr[task.category] || task.category)
            : (catNamesEn[task.category] || task.category);
        const icon = catIcons[task.category] || '📌';

        // أوقات كل يوم
        const rawDT = task.dayTimes || {};
        const dayTimes = {};
        Object.keys(rawDT).forEach(k => { dayTimes[parseInt(k)] = rawDT[k]; });

        const daysHtml = (task.days || []).map(d => {
            const label = dayShort[d] || d;
            const dt    = dayTimes[d];
            const tip   = dt ? `${fmt12(dt.start)}–${fmt12(dt.end)}` : `${fmt12(task.start)}–${fmt12(task.end)}`;
            return `<div class="day-dot active" style="background:${task.color};cursor:default;" title="${tip}">${label.charAt(0)}</div>`;
        }).join('');

        const item = document.createElement('div');
        item.className = 'task-list-item';
        item.style.animationDelay = (idx * 0.04) + 's';
        item.innerHTML = `
            <div class="task-item-color-bar" style="background:${task.color}"></div>
            <div class="task-item-body">
                <div class="task-item-top">
                    <div class="task-item-title">${escHtml(task.title)}</div>
                    <div class="task-item-actions">
                        <button class="task-item-btn gcal" title="أضف لـ Google Calendar"
                            onclick="quickAddToGcal(${task.id})">📅</button>
                        <button class="task-item-btn edit" title="تعديل"
                            onclick="editFromPanel(${task.id})">✏️</button>
                        <button class="task-item-btn del" title="حذف"
                            onclick="deleteFromPanel(${task.id})">🗑️</button>
                    </div>
                </div>
                <div class="task-item-meta">
                    <span class="task-meta-badge">${icon} ${catName}</span>
                    <span class="task-meta-time">⏰ ${getTaskTimeDisplay(task)}</span>
                </div>
                <div class="task-item-days">${daysHtml}</div>
            </div>`;
        container.appendChild(item);
    });
}

function editFromPanel(id) {
    closeTasksPanel();
    setTimeout(() => showModalForEdit(id), 200);
}

async function deleteFromPanel(id) {
    const task = tasks.find(t => t.id === id);
    if (!task) return;
    if (!confirm(`${translations[currentLang].deleteConfirm}\n"${escHtml(task.title)}"`)) return;

    const res = await api('delete_task', { id });
    if (res.ok) {
        tasks = tasks.filter(t => t.id !== id);
        renderTasks();
        renderTasksList();
        showToast(translations[currentLang].toastDeleted, 'error');
    } else {
        showToast(res.error || 'حدث خطأ', 'error');
    }
}

function quickAddToGcal(id) {
    const task = tasks.find(t => t.id === id);
    if (!task) return;
    const url = buildGoogleCalendarURL(task.title, task.start, task.end, task.days, task.category);
    window.open(url, '_blank');
    const timeDisplay = getTaskTimeDisplay(task);
    const msg = currentLang === 'ar'
        translations[currentLang].toastGcal + ` (${timeDisplay})`;
    showToast(msg, 'success');
}

function toggleDarkMode() {
    const dmBtn = document.getElementById('darkModeToggle');
    if (dmBtn) {
        dmBtn.classList.remove('toggling');
        void dmBtn.offsetWidth;
        dmBtn.classList.add('toggling');
        setTimeout(() => dmBtn.classList.remove('toggling'), 500);
    }
    smoothDarkModeFlash();
    darkMode = !darkMode;
    document.body.classList.toggle('dark-mode',  darkMode);
    document.body.classList.toggle('light-mode', !darkMode);
    if (dmBtn) dmBtn.textContent = darkMode ? translations[currentLang].lightBtn : translations[currentLang].darkBtn;
    renderTasks();
    saveSettings();
}

function saveSettings() {
    api('save_settings', { lang: currentLang, dark_mode: darkMode, start_hour: startHour, end_hour: endHour });
}

// ─── Grid ─────────────────────────────────────────────────────
function hourLabel12(h) {
    // تحويل رقم ساعة (0-24) لنص 12 ساعة
    if (h === 0)  return currentLang === 'ar' ? '12 ص (منتصف الليل)' : '12 AM (Midnight)';
    if (h === 12) return currentLang === 'ar' ? '12 م (الظهر)'       : '12 PM (Noon)';
    if (h === 24) return currentLang === 'ar' ? '12 ص (منتصف الليل)' : '12 AM (Midnight)';
    if (h < 12)   return currentLang === 'ar' ? `${h} ص`             : `${h} AM`;
    return              currentLang === 'ar' ? `${h-12} م`           : `${h-12} PM`;
}

function populateHourSelects() {
    startHourSelect.innerHTML = '';
    endHourSelect.innerHTML   = '';
    for (let h = 0; h <= 24; h++) {
        const oS = document.createElement('option');
        const oE = document.createElement('option');
        const lbl = hourLabel12(h);
        oS.value = h; oS.textContent = lbl;
        oE.value = h; oE.textContent = lbl;
        startHourSelect.appendChild(oS);
        endHourSelect.appendChild(oE);
    }
    startHourSelect.value = startHour;
    endHourSelect.value   = endHour;
}

function updateHourRange() {
    startHour = parseInt(startHourSelect.value);
    endHour   = parseInt(endHourSelect.value);
    initGrid();
    renderTasks();
    saveSettings();
}

// ── تحويل ساعة لنظام 12 ─────────────────────────────────────
function to12(h) {
    if (h === 0 || h === 24) return { num: '12', ampm: currentLang==='ar'?'ص':'AM', period:'night' };
    if (h === 12)            return { num: '12', ampm: currentLang==='ar'?'م':'PM', period:'noon' };
    if (h < 6)               return { num: String(h),    ampm: currentLang==='ar'?'ص':'AM', period:'night' };
    if (h < 12)              return { num: String(h),    ampm: currentLang==='ar'?'ص':'AM', period:'morning' };
    if (h < 15)              return { num: String(h-12), ampm: currentLang==='ar'?'م':'PM', period:'noon' };
    if (h < 18)              return { num: String(h-12), ampm: currentLang==='ar'?'م':'PM', period:'afternoon' };
    if (h < 21)              return { num: String(h-12), ampm: currentLang==='ar'?'م':'PM', period:'evening' };
    return                          { num: String(h-12), ampm: currentLang==='ar'?'م':'PM', period:'night' };
}

function initGrid() {
    const grid = document.getElementById('scheduleGrid');
    const T    = translations[currentLang];

    // خلية الوقت في الزاوية
    grid.innerHTML = `<div class="grid-header">${T.timeHeader}</div>`;

    // هيدر الأيام مع ألوان
    T.dayNames.forEach((day, idx) => {
        grid.innerHTML += `<div class="grid-header day-col-${idx}">${day}</div>`;
    });

    // صفوف الساعات
    for (let h = startHour; h < endHour; h++) {
        const t = to12(h);
        grid.innerHTML += `
            <div class="time-cell ${t.period}">
                <span class="time-num">${t.num}</span>
                <span class="time-ampm">${t.ampm}</span>
            </div>`;
        for (let d = 0; d < 7; d++) {
            grid.innerHTML += `<div class="grid-cell day-col-${d}" id="cell-${d}-${h}"></div>`;
        }
    }
}

// تنسيق وقت بنظام 12 ساعة للكارد
function fmt12(timeStr) {
    if (!timeStr) return '';
    const [hh, mm] = timeStr.split(':').map(Number);
    const ampm = currentLang === 'ar' ? (hh < 12 ? 'ص' : 'م') : (hh < 12 ? 'AM' : 'PM');
    const h12  = hh === 0 ? 12 : hh > 12 ? hh - 12 : hh;
    return mm === 0 ? `${h12}${ampm}` : `${h12}:${String(mm).padStart(2,'0')}${ampm}`;
}

function getCellHeight() {
    // يقرأ ارتفاع الخلية الفعلي من DOM ليكون متوافقاً مع كل الشاشات
    const sample = document.querySelector('.grid-cell');
    return sample ? sample.offsetHeight : 48;
}

function renderTasks() {
    document.querySelectorAll('.task-card').forEach(el => el.remove());
    updateTaskCount();
    const cellH = getCellHeight();

    // ══ خوارزمية التوزيع الصحيح ══════════════════════════════
    // المبدأ: نجمع كل مهام كل يوم كاملاً، نحسب التعارض على مستوى الدقيقة
    // ثم نرسم كل مهمة على خلية بدايتها مع موضع أفقي صحيح

    // ── خطوة 1: اجمع كل مهام كل يوم
    const dayEntries = {}; // dayIdx → [ {task, dt, startMin, endMin, sH, sM, duration} ]

    tasks.forEach(task => {
        (task.days || []).forEach(dayIdx => {
            const key = String(dayIdx);
            const dt  = (task.dayTimes && (task.dayTimes[key] || task.dayTimes[dayIdx]))
                        ? (task.dayTimes[key] || task.dayTimes[dayIdx])
                        : { start: task.start, end: task.end };

            const [sH, sM] = dt.start.split(':').map(Number);
            const [eH, eM] = dt.end.split(':').map(Number);
            const startMin = sH * 60 + sM;
            const endMin   = eH * 60 + eM;
            const duration = endMin - startMin;
            if (duration <= 0 || sH < startHour || sH >= endHour) return;

            if (!dayEntries[dayIdx]) dayEntries[dayIdx] = [];
            dayEntries[dayIdx].push({ task, dt, startMin, endMin, sH, sM, duration });
        });
    });

    // ── خطوة 2: لكل يوم — احسب مجموعات التعارض وعيّن أعمدة
    Object.entries(dayEntries).forEach(([dayIdxStr, entries]) => {
        const dayIdx = parseInt(dayIdxStr);

        // فرز حسب وقت البداية
        entries.sort((a, b) => a.startMin - b.startMin || a.endMin - b.endMin);

        // ── خوارزمية تعيين الأعمدة (sweep line)
        // cols[i] = وقت انتهاء آخر مهمة في العمود i
        const cols = [];
        entries.forEach(entry => {
            let col = -1;
            for (let i = 0; i < cols.length; i++) {
                if (cols[i] <= entry.startMin) { col = i; break; }
            }
            if (col === -1) { col = cols.length; cols.push(0); }
            cols[col] = entry.endMin;
            entry._col = col;
        });

        // ── احسب totalCols لكل مهمة (عدد الأعمدة في مجموعة تعارضها)
        // لكل مهمة: كم عمود يتداخل معها في نفس الفترة الزمنية؟
        entries.forEach(entry => {
            let maxCol = entry._col;
            entries.forEach(other => {
                // هل يتداخلان زمنياً؟
                if (other.startMin < entry.endMin && other.endMin > entry.startMin) {
                    if (other._col > maxCol) maxCol = other._col;
                }
            });
            entry._totalCols = maxCol + 1;
        });

        // ── خطوة 3: ارسم كل مهمة على خلية بدايتها
        entries.forEach(entry => {
            const { task, dt, sH, sM, duration } = entry;
            const col       = entry._col;
            const totalCols = entry._totalCols;

            const cell = document.getElementById(`cell-${dayIdx}-${sH}`);
            if (!cell) return;

            const cellW  = cell.offsetWidth;
            const gapPx  = 2;
            const totalW = cellW - 2;
            const colW   = (totalW - gapPx * (totalCols - 1)) / totalCols;

            // RTL: العمود 0 = الجانب الأيمن
            const isRTL  = document.dir === 'rtl' || document.documentElement.dir === 'rtl';
            const leftPx = isRTL
                ? 1 + (totalCols - 1 - col) * (colW + gapPx)
                : 1 + col * (colW + gapPx);

            const div = document.createElement('div');
            div.className = 'task-card';
            div.style.backgroundColor = task.color;
            div.style.left   = `${leftPx}px`;
            div.style.width  = `${Math.max(colW, 8)}px`;
            div.style.right  = 'auto';
            div.style.top    = `${(sM / 60) * cellH}px`;
            div.style.height = `${Math.max((duration / 60) * cellH, 18)}px`;

            div.innerHTML = `<b>${escHtml(task.title)}</b><span class="time">${fmt12(dt.start)}–${fmt12(dt.end)}</span>`;
            if (task.google_event_id) {
                div.innerHTML += `<span style="font-size:6px;opacity:0.7;display:block;">📅</span>`;
            }

            div.onclick = e => { e.stopPropagation(); showTaskPopup(task.id, e); };
            cell.appendChild(div);
            // إضافة animation class إذا كانت مهمة جديدة
            if (window._newTaskId && task.id === window._newTaskId) {
                div.classList.add('new-task');
                setTimeout(() => div.classList.remove('new-task'), 500);
            }
        });
    });

    // أنيميشن للكاردات الجديدة
    requestAnimationFrame(animateNewCards);
}

// إعادة رسم المهام عند تغيير حجم الشاشة
let resizeTimer;
window.addEventListener('resize', () => {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(renderTasks, 150);
});

// ─── Time adjust ──────────────────────────────────────────────
function adjustTime(inputId, delta) {
    const input = document.getElementById(inputId);
    let [h, m]  = input.value.split(':').map(Number);
    let total   = h * 60 + m + delta;
    if (total < 0) total = 0;
    if (total > 1439) total = 1439;
    const newVal = `${Math.floor(total/60).toString().padStart(2,'0')}:${(total%60).toString().padStart(2,'0')}`;
    input.value  = newVal;
    // تحديث label المرئي إن وجد
    const lbl = document.getElementById(inputId + '-lbl');
    if (lbl) lbl.textContent = fmt12(newVal);
}

// ─── Modal ────────────────────────────────────────────────────
function showModalForAdd() {
    editId = null;
    dayTimeMap = {};
    document.getElementById('taskTitle').value = '';
    document.getElementById('taskCategory').value = 'lecture';
    updateDefaultColor();
    // إعادة ضبط أزرار الأيام
    document.querySelectorAll('.day-toggle-btn').forEach(b => b.classList.remove('active'));
    renderDayTimeRows();
    const sec = document.getElementById('gcalAddSection');
    if (sec) sec.style.display = 'none';
    updateModalTitleAndButton();
    document.getElementById('taskModal').style.display = 'flex';
}

// ══════════════════════════════════════════════════════════════
// TASK INFO POPUP
// ══════════════════════════════════════════════════════════════

let _popupTaskId = null;

function showTaskPopup(id, e) {
    const task = tasks.find(t => t.id === id);
    if (!task) return;
    _popupTaskId = id;

    const AR       = currentLang === 'ar';
    const catAR    = { lecture:'محاضرة', work:'عمل', activity:'نشاط', daily:'يومية', custom:'مخصص' };
    const catEN    = { lecture:'Lecture', work:'Work', activity:'Activity', daily:'Daily', custom:'Custom' };
    const catIcons = { lecture:'📚', work:'💼', activity:'⚽', daily:'🌙', custom:'🎨' };
    const dayNamesAR = ['الأحد','الاثنين','الثلاثاء','الأربعاء','الخميس','الجمعة','السبت'];
    const dayNamesEN = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
    const dayNames   = AR ? dayNamesAR : dayNamesEN;

    // ── تعبئة المعلومات
    document.getElementById('popupColorBar').style.background = task.color;
    document.getElementById('popupTitle').textContent = task.title;

    const catName = (AR ? catAR : catEN)[task.category] || task.category;
    const catIcon = catIcons[task.category] || '📌';
    document.getElementById('popupCat').textContent = catIcon + ' ' + catName;

    // الأوقات — لو عدة أيام بأوقات مختلفة
    const rawDT = task.dayTimes || {};
    const keys  = Object.keys(rawDT);
    let timeStr = '';
    if (keys.length <= 1) {
        timeStr = `${fmt12(task.start)} ← ${fmt12(task.end)}`;
    } else {
        const unique = [...new Set(keys.map(k => `${fmt12(rawDT[k].start)}–${fmt12(rawDT[k].end)}`))];
        timeStr = unique.slice(0,2).join('  |  ') + (unique.length > 2 ? ' ...' : '');
    }
    document.getElementById('popupTime').textContent = '⏱ ' + timeStr;

    // الأيام
    const daysStr = (task.days || []).map(d => dayNames[d]).join(' · ');
    document.getElementById('popupDays').textContent = '📅 ' + daysStr;

    // نصوص الأزرار
    document.getElementById('popupEditLbl').textContent  = AR ? 'تعديل' : 'Edit';
    document.getElementById('popupCloseLbl').textContent = AR ? 'إغلاق' : 'Close';

    // ── يظهر في المنتصف دائماً عبر الـ overlay flex
    const popup = document.getElementById('taskPopup');
    popup.style.cssText = ''; // أزل أي inline style قديم
    popup.classList.remove('closing');
    document.getElementById('taskPopupOverlay').classList.add('open');
}

function closeTaskPopup() {
    const overlay = document.getElementById('taskPopupOverlay');
    const popup   = document.getElementById('taskPopup');
    popup.classList.add('closing');
    overlay.style.transition = 'opacity 0.22s ease';
    overlay.style.opacity    = '0';
    setTimeout(() => {
        popup.classList.remove('closing');
        overlay.classList.remove('open');
        overlay.style.opacity    = '';
        overlay.style.transition = '';
    }, 230);
    _popupTaskId = null;
}

function popupGoEdit() {
    const id = _popupTaskId;
    closeTaskPopup();
    setTimeout(() => showModalForEdit(id), 80);
}

function showModalForEdit(id) {
    const task = tasks.find(t => t.id === id);
    if (!task) return;
    editId = task.id;
    dayTimeMap = {};
    document.getElementById('taskTitle').value    = task.title;
    document.getElementById('taskCategory').value = task.category || 'lecture';
    document.getElementById('taskColor').value    = task.color;

    document.querySelectorAll('.day-toggle-btn').forEach(b => b.classList.remove('active'));

    // dayTimes يأتي من DB كـ object مفاتيحه strings ("0","4")
    // نحولها لـ int keys
    const rawDayTimes = task.dayTimes || {};
    const dayTimes = {};
    // normalize: كل keys تصبح strings
    Object.keys(rawDayTimes).forEach(k => { dayTimes[String(parseInt(k))] = rawDayTimes[k]; });

    (task.days || []).forEach(d => {
        const dt = dayTimes[d];
        dayTimeMap[d] = {
            start: dt ? dt.start : task.start,
            end:   dt ? dt.end   : task.end
        };
        const btn = document.querySelector(`.day-toggle-btn[data-day="${d}"]`);
        if (btn) btn.classList.add('active');
    });

    renderDayTimeRows();
    const sec = document.getElementById('gcalAddSection');
    if (sec) sec.style.display = Object.keys(dayTimeMap).length > 0 ? 'block' : 'none';
    updateModalTitleAndButton();
    const modal = document.getElementById('taskModal');
    modal.style.display = 'flex';
    modal.style.opacity = '0';
    requestAnimationFrame(() => {
        modal.style.transition = 'opacity 0.25s ease';
        modal.style.opacity    = '1';
    });
    // scroll to top
    document.querySelector('.modal-content').scrollTop = 0;
}

async function saveTask() {
    // ── 1. اقرأ القيم من الـ DOM
    const title    = document.getElementById('taskTitle').value.trim();
    const category = document.getElementById('taskCategory').value;
    const color    = document.getElementById('taskColor').value;

    // ── 2. اقرأ الأيام المحددة من الأزرار مباشرة (أكثر موثوقية من dayTimeMap)
    const activeBtns = document.querySelectorAll('.day-toggle-btn.active');
    const selectedDays = Array.from(activeBtns).map(b => parseInt(b.dataset.day));

    // ── 3. تحقق من العنوان
    if (!title) {
        const inp = document.getElementById('taskTitle');
        inp.style.border = '2px solid #ef4444';
        inp.focus();
        showToast(translations[currentLang].errTitle || 'اكتب عنوان المهمة', 'error');
        setTimeout(() => inp.style.border = '', 3000);
        return;
    }

    // ── 4. تحقق من منطقية الأوقات
    if (!validateAllDayTimes()) {
        const AR = currentLang === 'ar';
        showToast(
            AR ? '⚠️ تحقق من الأوقات — النهاية يجب أن تكون بعد البداية'
               : '⚠️ Check times — end must be after start',
            'error'
        );
        return;
    }

    // ── 5. تحقق من الأيام
    if (selectedDays.length === 0) {
        const cont = document.getElementById('daysSelectorContainer');
        if (cont) { cont.style.outline = '2px solid #ef4444'; setTimeout(() => cont.style.outline='', 3000); }
        showToast(translations[currentLang].errDay || 'اختر يوماً واحداً على الأقل', 'error');
        return;
    }

    // ── 5. اقرأ أوقات كل يوم من dayTimeMap (أو قيمة افتراضية)
    const times = {};
    selectedDays.forEach(d => {
        const k = String(d);
        times[k] = dayTimeMap[k] || dayTimeMap[d] || { start: '08:00', end: '09:00' };
    });

    // ── 6. أول يوم كـ start/end رئيسي
    const firstKey   = String(selectedDays[0]);
    const firstStart = times[firstKey].start;
    const firstEnd   = times[firstKey].end;

    // ── 7. جهّز الـ payload
    const payload = {
        id:          editId || 0,
        title,
        category,
        color,
        start:       firstStart,
        end:         firstEnd,
        days:        selectedDays,
        dayTimes:    times,
    };

    // ── 8. أرسل للسيرفر
    const btn = document.getElementById('saveBtnModal');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner"></span>';

    const res = await api('save_task', payload);

    btn.disabled = false;
    updateModalTitleAndButton();

    if (res.error) {
        showToast(res.error, 'error');
        return;
    }

    if (res.ok) {
        // ── 9. حدّث tasks محلياً
        if (editId) {
            tasks = tasks.filter(t => t.id !== editId && t.groupId !== editId);
        }
        const newTask = {
            id:             res.id,
            title,
            category,
            color,
            days:           selectedDays,
            start:          firstStart,
            end:            firstEnd,
            dayTimes:       { ...times },
            google_event_id: res.google_event_id || null,
            groupId:        res.id,
        };
        tasks.push(newTask);

        // ── 10. أغلق المودال بشكل سلس
        const modal = document.getElementById('taskModal');
        modal.style.transition = 'opacity 0.22s ease';
        modal.style.opacity    = '0';
        setTimeout(() => {
            modal.style.display    = 'none';
            modal.style.opacity    = '';
            modal.style.transition = '';
        }, 220);
        dayTimeMap = {};
        window._newTaskId = res.id || null;
        renderTasks();
        renderTasksList();
        updateTaskCount();
        setTimeout(() => { window._newTaskId = null; }, 600);
        showToast(
            editId ? translations[currentLang].toastUpdated : translations[currentLang].toastAdded,
            'success'
        );
    } else {
        showToast(res.error || 'حدث خطأ', 'error');
    }
}

async function deleteCurrentTask() {
    if (editId === null) return;
    if (!confirm(translations[currentLang].deleteConfirm)) return;

    const res = await api('delete_task', { id: editId });
    if (res.ok) {
        tasks = tasks.filter(t => t.id !== editId);
        const dm = document.getElementById('taskModal');
        dm.style.transition = 'opacity 0.2s ease';
        dm.style.opacity    = '0';
        setTimeout(() => { dm.style.display='none'; dm.style.opacity=''; dm.style.transition=''; }, 200);
        editId = null;
        renderTasks();
        showToast(translations[currentLang].toastDeleted, 'error');
    }
}

function updateDefaultColor() {
    const sel = document.getElementById('taskCategory');
    document.getElementById('taskColor').value = sel.options[sel.selectedIndex].dataset.color;
}

function updateModalTitleAndButton() {
    const T = translations[currentLang];
    document.getElementById('modalTitle').textContent     = editId ? T.modalTitleEdit : T.modalTitleAdd;
    document.getElementById('saveBtnModal').textContent   = editId ? T.saveBtnEdit    : T.saveBtnAdd;
    document.getElementById('deleteBtnModal').style.display = editId ? 'block' : 'none';
}

function hideModal() {
    const m = document.getElementById('taskModal');
    m.style.transition = 'opacity 0.2s ease';
    m.style.opacity    = '0';
    setTimeout(() => {
        m.style.display   = 'none';
        m.style.opacity   = '';
        m.style.transition= '';
    }, 200);
    editId = null;
}

// ══════════════════════════════════════════════════════════
// ONBOARDING — بنية نظيفة بدون تكرار
// ══════════════════════════════════════════════════════════
const OB_TOTAL = 10;
let obCurrent = 0;

// بيانات كل شريحة — عربي وإنجليزي
const OB_SLIDES = {
    ar: [
        {
            icon: '👋',
            badge: 'مرحباً في توقيت',
            title: 'جدولك الأسبوعي الذكي',
            desc: 'صُمِّم توقيت ليكون رفيقك اليومي في تنظيم وقتك — واضح، جميل، وسريع.',
            type: 'cards',
            items: [
                { icon:'🗓️', t:'جدول أسبوعي مرئي',     s:'شوف كل أسبوعك دفعة واحدة بألوان واضحة ومميزة' },
                { icon:'⏰', t:'وقت مختلف لكل يوم',    s:'نفس المهمة بأوقات مختلفة كل يوم — في خانة واحدة' },
                { icon:'🌙', t:'وضع ليلي وإضاءة',      s:'تبديل سلس بين المظهر الفاتح والداكن في أي وقت' },
            ]
        },
        {
            icon: '➕',
            badge: 'ابدأ من هنا',
            title: 'إضافة مهمة جديدة',
            desc: 'اضغط <b style="color:#60a5fa">+ إضافة</b> في أعلى الشاشة وأنهِ الإعداد في ثوانٍ.',
            type: 'steps',
            items: [
                'اضغط <b>+ إضافة</b> في الهيدر لفتح نموذج المهمة',
                'اكتب <b>اسم المهمة</b> — مثال: محاضرة فيزياء، رياضة صباحية',
                'اختر <b>التصنيف</b> (دراسة / عمل / نشاط / روتين) واللون',
                'اختر <b>الأيام</b> من الشريط — أو استخدم اختصار "أيام الدراسة" و"عطلة"',
                'اضبط <b>وقت البداية والنهاية</b> بالأسهم ▲▼ لكل يوم',
                'اضغط <b>➕ إضافة</b> — تظهر في الجدول فوراً ✅',
            ]
        },
        {
            icon: '🕐',
            badge: 'ميزة ذكية',
            title: 'أوقات مختلفة لكل يوم',
            desc: 'مهمة واحدة، أوقات مختلفة — مثال: الرياضيات الأحد 9ص والخميس 12م.',
            type: 'steps',
            items: [
                'اضغط على يوم <b>الأحد</b> ← يظهر ضابط الوقت ← اضبط <b>9:00 ص</b>',
                'اضغط على يوم <b>الخميس</b> ← ضابط مستقل ← اضبط <b>12:00 م</b>',
                'اضغط <b>نسخ للكل</b> لنسخ وقت يوم واحد على بقية الأيام بضغطة',
                'كل يوم يظهر في مكانه الصحيح بالجدول تلقائياً ✅',
            ]
        },
        {
            icon: '⏱️',
            badge: 'جديد',
            title: 'الخط الزمني — أنت الآن',
            desc: 'اضغط <b style="color:#60a5fa">⏱️</b> في الهيدر لترى مهامك اليوم مرتبة حسب الوقت الحالي.',
            type: 'cards',
            items: [
                { icon:'🔴', t:'خط الآن الأحمر',       s:'يحدد موقعك الحالي في اليوم بدقة لحظية' },
                { icon:'▶️', t:'المهمة الحالية مميزة', s:'المهمة التي أنت بها الآن تضيء بلونها الكامل' },
                { icon:'📊', t:'شريط تقدم اليوم',      s:'شريط في الأعلى يوضح كم مضى من يومك وكم تبقّى' },
            ]
        },
        {
            icon: '📋',
            badge: 'إدارة المهام',
            title: 'لوحة كل مهامك',
            desc: 'اضغط <b style="color:#60a5fa">☰</b> في الهيدر لفتح لوحة تجمع كل مهامك في مكان واحد.',
            type: 'cards',
            items: [
                { icon:'🔍', t:'بحث فوري',          s:'اكتب اسم أي مهمة وتجدها في الحال' },
                { icon:'🏷️', t:'فلتر بالتصنيف',     s:'اعرض فقط الدراسة أو العمل أو النشاط' },
                { icon:'✏️', t:'تعديل وحذف سريع',   s:'تعديل · حذف · إضافة لـ Google Calendar' },
            ]
        },
        {
            icon: '✨',
            badge: 'مزايا التخصيص',
            title: 'اجعله جدولك أنت',
            desc: 'توقيت قابل للتخصيص الكامل — يتكيّف مع روتينك اليومي.',
            type: 'cards',
            items: [
                { icon:'🏷️', t:'عنوان الجدول',        s:'أضف عنواناً مميزاً يظهر في الجدول وفي صورة التصدير' },
                { icon:'📅', t:'تخصيص ساعات اليوم',   s:'حدد بداية يومك 4ص أو 6ص ونهايته حسب روتينك' },
                { icon:'🤝', t:'مهام متعارضة جنباً لجنب', s:'إذا تعارضت مهمتان بالوقت تظهران جنب بعض وليس فوق' },
            ]
        },
        {
            icon: '📸',
            badge: 'شارك جدولك',
            title: 'التصدير والتنبيهات',
            desc: 'صدّر جدولك كصورة أو اربطه بـ Google Calendar لتنبيهات تلقائية على هاتفك.',
            type: 'steps',
            items: [
                'اضغط <b>📸</b> في الهيدر لحفظ جدولك الأسبوعي كاملاً كصورة',
                'شارك الصورة مع أصدقائك أو احفظها في هاتفك',
                'افتح أي مهمة ← اضغط <b>📅 أضف لـ Google Calendar</b>',
                'يفتح Google Calendar جاهزاً ← اضغط حفظ ← ستصلك التنبيهات 🔔',
            ]
        },
        {
            icon: '🎨',
            badge: 'مظهرك أنت',
            title: 'تخصيص المظهر الكامل',
            desc: 'اضغط <b style="color:#60a5fa">🎨</b> في الهيدر وغيّر كل شيء — الألوان والثيمات والخطوط.',
            type: 'cards',
            items: [
                { icon:'🖌️', t:'6 ثيمات جاهزة',         s:'المحيط · الغابة · الغروب · اللافندر · الورد · منتصف الليل' },
                { icon:'🗓️', t:'ألوان أيام الأسبوع',     s:'خلفية وخط كل يوم بلونه المستقل' },
                { icon:'📐', t:'حجم الخلايا والخط',      s:'اسحب المنزلق لتكبير أو تصغير الجدول حسب شاشتك' },
            ]
        },
        {
            icon: '🕐',
            badge: 'الوقت والتاريخ',
            title: 'ساعة ذكية حسب منطقتك',
            desc: 'شريط الوقت في الأعلى يعرض الساعة الدقيقة والتاريخ حسب منطقتك الجغرافية.',
            type: 'cards',
            items: [
                { icon:'⏱️', t:'ساعة Casio رقمية',       s:'ساعة:دقيقة:ثانية بتصميم ديجيتال كلاسيك دقيق' },
                { icon:'🌍', t:'35+ منطقة زمنية',        s:'اضغط 🌍 واختر مدينتك أو اكتشفها تلقائياً' },
                { icon:'📅', t:'التاريخ الميلادي',       s:'اليوم والتاريخ يتحدثان تلقائياً بلغتك' },
            ]
        },
        {
            icon: '💡',
            badge: 'نصائح سريعة',
            title: 'أسرع طرق الاستخدام',
            desc: 'اعرف هذه الاختصارات وستصبح محترفاً في توقيت من أول يوم.',
            type: 'steps',
            items: [
                'اضغط على أي <b>مهمة في الجدول</b> لعرض معلوماتها بسرعة',
                'اضغط <b>نسخ للكل</b> في نموذج المهمة لتطبيق وقت يوم على الكل',
                'في <b>الخط الزمني</b> اضغط أي مهمة لعرض تفاصيلها أو تعديلها',
                'اضغط <b>↺ إعادة ضبط</b> في التخصيص لإرجاع المظهر الافتراضي',
                'استخدم <b>☰ لوحة المهام</b> للبحث السريع بين كل مهامك',
            ]
        },
    ],

    en: [
        {
            icon: '👋',
            badge: 'Welcome to Tawqit',
            title: 'Your Smart Weekly Planner',
            desc: 'Tawqit is your daily companion for organizing time — clear, beautiful, and fast.',
            type: 'cards',
            items: [
                { icon:'🗓️', t:'Visual Weekly Grid',      s:'See your entire week at a glance with distinct colors' },
                { icon:'⏰', t:'Custom Time Per Day',     s:'Same task, different times each day — one entry only' },
                { icon:'🌙', t:'Dark & Light Mode',       s:'Smooth toggle between light and dark themes anytime' },
            ]
        },
        {
            icon: '➕',
            badge: 'Start Here',
            title: 'Adding a New Task',
            desc: 'Tap <b style="color:#60a5fa">+ Add</b> at the top and finish setup in seconds.',
            type: 'steps',
            items: [
                'Tap <b>+ Add</b> in the header to open the task form',
                'Type the <b>task name</b> — e.g., Physics Lecture, Morning Gym',
                'Choose a <b>category</b> (Study / Work / Activity / Routine) and color',
                'Select <b>days</b> from the strip — or use "Weekdays" & "Weekend" shortcuts',
                'Set <b>start and end time</b> using ▲▼ arrows for each day',
                'Tap <b>➕ Add</b> — it appears in the grid instantly ✅',
            ]
        },
        {
            icon: '🕐',
            badge: 'Smart Feature',
            title: 'Different Times Per Day',
            desc: 'One task, different times — e.g., Math on Sunday 9AM and Thursday 12PM.',
            type: 'steps',
            items: [
                'Tap <b>Sunday</b> → time picker appears → set <b>9:00 AM</b>',
                'Tap <b>Thursday</b> → independent picker → set <b>12:00 PM</b>',
                'Tap <b>Copy to All</b> to copy one day&#39;s time to all selected days',
                'Each day appears at the correct time in the grid automatically ✅',
            ]
        },
        {
            icon: '⏱️',
            badge: 'New',
            title: 'Timeline — Where You Are Now',
            desc: 'Tap <b style="color:#60a5fa">⏱️</b> in the header to see today&#39;s tasks sorted by the current time.',
            type: 'cards',
            items: [
                { icon:'🔴', t:'Live Red "Now" Line',    s:'Shows exactly where you are in the day in real time' },
                { icon:'▶️', t:'Current Task Highlighted', s:'The task you&#39;re in right now glows with its full color' },
                { icon:'📊', t:'Day Progress Bar',        s:'Bar at the top showing how much of your day has passed' },
            ]
        },
        {
            icon: '📋',
            badge: 'Task Management',
            title: 'All Tasks Panel',
            desc: 'Tap <b style="color:#60a5fa">☰</b> in the header to open a panel with all your tasks.',
            type: 'cards',
            items: [
                { icon:'🔍', t:'Instant Search',       s:'Type any task name and find it immediately' },
                { icon:'🏷️', t:'Filter by Category',   s:'Show only Study, Work, Activity, or Routine' },
                { icon:'✏️', t:'Quick Edit & Delete',  s:'Edit · Delete · Add to Google Calendar' },
            ]
        },
        {
            icon: '✨',
            badge: 'Customization',
            title: 'Make It Yours',
            desc: 'Tawqit is fully customizable — it adapts to your daily routine.',
            type: 'cards',
            items: [
                { icon:'🏷️', t:'Schedule Title',           s:'Add a custom title shown in the grid and exported image' },
                { icon:'📅', t:'Custom Day Hours',          s:'Set your day to start at 4AM or 6AM, end whenever you like' },
                { icon:'🤝', t:'Overlapping Tasks Side-by-Side', s:'Conflicting tasks appear next to each other, never hidden' },
            ]
        },
        {
            icon: '📸',
            badge: 'Share & Notify',
            title: 'Export & Google Calendar',
            desc: 'Export your schedule as an image or connect Google Calendar for automatic reminders.',
            type: 'steps',
            items: [
                'Tap <b>📸</b> in the header to save your full weekly grid as an image',
                'Share it with friends or save it to your phone',
                'Open any task → tap <b>📅 Add to Google Calendar</b>',
                'Google Calendar opens pre-filled → tap Save → reminders arrive 🔔',
            ]
        },
        {
            icon: '🎨',
            badge: 'Your Style',
            title: 'Full Appearance Customization',
            desc: 'Tap <b style="color:#60a5fa">🎨</b> in the header to change colors, themes and fonts.',
            type: 'cards',
            items: [
                { icon:'🖌️', t:'6 Ready Themes',         s:'Ocean · Forest · Sunset · Lavender · Rose · Midnight' },
                { icon:'🗓️', t:'Day Color & Text',       s:'Customize background and text color per day' },
                { icon:'📐', t:'Cell Size & Font',        s:'Drag the slider to resize the grid for your screen' },
            ]
        },
        {
            icon: '🕐',
            badge: 'Clock & Date',
            title: 'Smart Clock by Timezone',
            desc: 'The time bar shows the exact time and date based on your geographic region.',
            type: 'cards',
            items: [
                { icon:'⏱️', t:'Casio Digital Clock',    s:'Hour:Minute:Second with classic digital style' },
                { icon:'🌍', t:'35+ Timezones',          s:'Tap 🌍 to pick your city or auto-detect' },
                { icon:'📅', t:'Gregorian Date',         s:'Day and date auto-update in your language' },
            ]
        },
        {
            icon: '💡',
            badge: 'Quick Tips',
            title: 'Fastest Ways to Use Tawqit',
            desc: 'Learn these shortcuts and you will master Tawqit from day one.',
            type: 'steps',
            items: [
                'Tap any <b>task in the grid</b> to quickly view its details',
                'Use <b>Copy to All</b> to apply one day time to all days at once',
                'In the <b>Timeline</b> tap any task to view or edit it instantly',
                'Press <b>↺ Reset</b> in customization to restore the default theme',
                'Use <b>☰ Tasks Panel</b> to search across all your tasks quickly',
            ]
        },
    ]
};
function buildObSlideHTML(data) {
    const itemsHTML = data.type === 'cards'
        ? data.items.map(it => `
            <div class="ob-feat">
                <div class="ob-feat-icon">${it.icon}</div>
                <div class="ob-feat-text">
                    <div class="ob-feat-title">${it.t}</div>
                    <div class="ob-feat-sub">${it.s}</div>
                </div>
            </div>`).join('')
        : data.items.map((txt, i) => `
            <div class="ob-step-item">
                <div class="ob-step-circle">${i + 1}</div>
                <div class="ob-step-text">${txt}</div>
            </div>`).join('');

    return `
        <div class="ob-icon">${data.icon}</div>
        <div class="ob-badge">${data.badge}</div>
        <div class="ob-title">${data.title}</div>
        <div class="ob-desc">${data.desc}</div>
        <div class="${data.type === 'cards' ? 'ob-features' : 'ob-steps-visual'}">${itemsHTML}</div>`;
}

function renderOb() {
    const T      = translations[currentLang];
    const AR     = currentLang === 'ar';
    const slides = OB_SLIDES[currentLang];

    // ── بناء الشرائح
    const slidesEl = document.getElementById('obSlides');
    slidesEl.innerHTML = '';
    slides.forEach((data, i) => {
        const div = document.createElement('div');
        const isActive = (i === obCurrent);
        div.className = 'ob-slide' + (isActive ? ' active' : '');
        div.id = 'ob-s-' + i;
        div.style.display = isActive ? 'flex' : 'none';
        div.innerHTML = buildObSlideHTML(data);
        slidesEl.appendChild(div);
    });

    // ── dots
    const dotsEl = document.getElementById('obDots');
    dotsEl.innerHTML = '';
    slides.forEach((_, i) => {
        const d = document.createElement('div');
        d.className = 'ob-dot' + (i === obCurrent ? ' active' : '');
        d.onclick = () => goSlide(i);
        dotsEl.appendChild(d);
    });

    // ── progress
    document.getElementById('obProgress').style.width =
        ((obCurrent + 1) / OB_TOTAL * 100) + '%';

    // ── أزرار
    const isLast = obCurrent === OB_TOTAL - 1;
    document.getElementById('obNextTxt').textContent   = isLast ? T.obStart : T.obNext;
    document.getElementById('obNextArrow').textContent = isLast ? '' : (AR ? '←' : '→');
    document.getElementById('obSkipBtn').textContent   = T.obSkip;
}

function openOnboarding() {
    obCurrent = 0;
    const overlay = document.getElementById('obOverlay');
    overlay.style.cssText = 'display:flex !important';
    overlay.classList.add('open');
    renderOb();
}

function closeOnboarding() {
    const overlay = document.getElementById('obOverlay');
    overlay.classList.remove('open');
    overlay.style.display = 'none';
    localStorage.setItem('tawqit_ob_done', '1');
}

function nextSlide() {
    if (obCurrent >= OB_TOTAL - 1) { closeOnboarding(); return; }
    obCurrent++;
    renderOb();
}

function goSlide(n) {
    obCurrent = n;
    renderOb();
}

function closeTutorial() { closeOnboarding(); }

// ══════════════════════════════════════════════════════════════
// DATETIME SYSTEM — ساعة + تقويم ميلادي + هجري + مناطق زمنية
// ══════════════════════════════════════════════════════════════

const TZ_LIST = [
    { id:'Asia/Riyadh',       ar:'الرياض / السعودية',       en:'Riyadh / Saudi Arabia',   offset:'+3' },
    { id:'Asia/Muscat',       ar:'مسقط / عُمان',             en:'Muscat / Oman',           offset:'+4' },
    { id:'Asia/Dubai',        ar:'دبي / الإمارات',           en:'Dubai / UAE',             offset:'+4' },
    { id:'Asia/Kuwait',       ar:'الكويت',                   en:'Kuwait',                  offset:'+3' },
    { id:'Asia/Qatar',        ar:'الدوحة / قطر',             en:'Doha / Qatar',            offset:'+3' },
    { id:'Asia/Bahrain',      ar:'المنامة / البحرين',        en:'Manama / Bahrain',        offset:'+3' },
    { id:'Asia/Baghdad',      ar:'بغداد / العراق',           en:'Baghdad / Iraq',          offset:'+3' },
    { id:'Asia/Aden',         ar:'عدن / اليمن',              en:'Aden / Yemen',            offset:'+3' },
    { id:'Africa/Cairo',      ar:'القاهرة / مصر',            en:'Cairo / Egypt',           offset:'+2' },
    { id:'Africa/Tripoli',    ar:'طرابلس / ليبيا',           en:'Tripoli / Libya',         offset:'+2' },
    { id:'Africa/Tunis',      ar:'تونس',                     en:'Tunis / Tunisia',         offset:'+1' },
    { id:'Africa/Algiers',    ar:'الجزائر',                  en:'Algiers / Algeria',       offset:'+1' },
    { id:'Africa/Casablanca', ar:'الدار البيضاء / المغرب',   en:'Casablanca / Morocco',    offset:'+1' },
    { id:'Asia/Amman',        ar:'عمّان / الأردن',           en:'Amman / Jordan',          offset:'+3' },
    { id:'Asia/Beirut',       ar:'بيروت / لبنان',            en:'Beirut / Lebanon',        offset:'+2' },
    { id:'Asia/Damascus',     ar:'دمشق / سوريا',             en:'Damascus / Syria',        offset:'+3' },
    { id:'Asia/Gaza',         ar:'غزة / فلسطين',             en:'Gaza / Palestine',        offset:'+2' },
    { id:'Asia/Karachi',      ar:'كراتشي / باكستان',         en:'Karachi / Pakistan',      offset:'+5' },
    { id:'Asia/Kolkata',      ar:'نيودلهي / الهند',          en:'New Delhi / India',       offset:'+5:30' },
    { id:'Asia/Jakarta',      ar:'جاكرتا / إندونيسيا',      en:'Jakarta / Indonesia',     offset:'+7' },
    { id:'Asia/Kuala_Lumpur', ar:'كوالالمبور / ماليزيا',     en:'Kuala Lumpur / Malaysia', offset:'+8' },
    { id:'Asia/Istanbul',     ar:'إسطنبول / تركيا',          en:'Istanbul / Turkey',       offset:'+3' },
    { id:'Europe/London',     ar:'لندن / المملكة المتحدة',   en:'London / UK',             offset:'+0/+1' },
    { id:'Europe/Paris',      ar:'باريس / فرنسا',            en:'Paris / France',          offset:'+1/+2' },
    { id:'Europe/Berlin',     ar:'برلين / ألمانيا',          en:'Berlin / Germany',        offset:'+1/+2' },
    { id:'America/New_York',  ar:'نيويورك / أمريكا',         en:'New York / USA',          offset:'-5/-4' },
    { id:'America/Chicago',   ar:'شيكاغو / أمريكا',          en:'Chicago / USA',           offset:'-6/-5' },
    { id:'America/Los_Angeles',ar:'لوس أنجلوس / أمريكا',    en:'Los Angeles / USA',       offset:'-8/-7' },
    { id:'America/Toronto',   ar:'تورنتو / كندا',            en:'Toronto / Canada',        offset:'-5/-4' },
    { id:'Australia/Sydney',  ar:'سيدني / أستراليا',         en:'Sydney / Australia',      offset:'+10/+11' },
    { id:'Asia/Tokyo',        ar:'طوكيو / اليابان',          en:'Tokyo / Japan',           offset:'+9' },
    { id:'Asia/Shanghai',     ar:'شنغهاي / الصين',           en:'Shanghai / China',        offset:'+8' },
    { id:'Africa/Nairobi',    ar:'نيروبي / كينيا',           en:'Nairobi / Kenya',         offset:'+3' },
    { id:'Africa/Lagos',      ar:'لاغوس / نيجيريا',          en:'Lagos / Nigeria',         offset:'+1' },
];

let _dtInterval = null;
let _currentTz  = localStorage.getItem('tawqit_tz') || Intl.DateTimeFormat().resolvedOptions().timeZone;
let _tzFiltered = [...TZ_LIST];

// ── تحديث الساعة كل ثانية
function updateDatetime() {
    try {
        const tz  = _currentTz || 'UTC';
        const now = new Date();
        const AR  = currentLang === 'ar';

        // الوقت الدقيق حسب المنطقة
        const tp = new Intl.DateTimeFormat('en-US', {
            hour:'numeric', minute:'2-digit', second:'2-digit',
            hour12:true, timeZone:tz
        }).formatToParts(now);

        const h    = tp.find(p=>p.type==='hour')?.value    || '12';
        const m    = tp.find(p=>p.type==='minute')?.value  || '00';
        const s    = tp.find(p=>p.type==='second')?.value  || '00';
        const isPM = (tp.find(p=>p.type==='dayPeriod')?.value||'').toUpperCase().includes('PM');

        const hEl  = document.getElementById('dtH');
        const mEl  = document.getElementById('dtM');
        const sEl  = document.getElementById('dtS');
        const apEl = document.getElementById('dtAmPm');
        if (hEl)  hEl.textContent  = h;
        if (mEl)  mEl.textContent  = m;
        if (sEl)  sEl.textContent  = s;
        if (apEl) apEl.textContent = AR ? (isPM?'م':'ص') : (isPM?'PM':'AM');

        // التاريخ الميلادي حسب المنطقة
        const localDateStr = now.toLocaleDateString('en-US', { timeZone:tz });
        const localDate    = new Date(localDateStr);

        const miladiStr = new Intl.DateTimeFormat(AR?'ar-EG':'en-GB', {
            day:'numeric', month:'long', year:'numeric', timeZone:tz
        }).format(now);

        const dayIdx = localDate.getDay();
        const daysAR = ['الأحد','الاثنين','الثلاثاء','الأربعاء','الخميس','الجمعة','السبت'];
        const daysEN = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];

        const miEl = document.getElementById('dtMiladi');
        const dyEl = document.getElementById('dtDay');
        if (miEl) miEl.textContent = miladiStr;
        if (dyEl) dyEl.textContent = AR ? daysAR[dayIdx] : daysEN[dayIdx];

        // label زر المنطقة الزمنية
        const tzLbl = document.getElementById('tzLabel');
        if (tzLbl) {
            const entry   = TZ_LIST.find(t=>t.id===tz);
            const display = entry
                ? (AR ? entry.ar.split('/')[0].trim() : entry.en.split('/')[0].trim())
                : tz.split('/').pop().replace(/_/g,' ');
            tzLbl.textContent = display;
        }
    } catch(err) { console.warn('dt err:', err); }
}

function startDatetimeClock() {
    updateDatetime();
    if (_dtInterval) clearInterval(_dtInterval);
    _dtInterval = setInterval(updateDatetime, 1000);
}

// ── Timezone Modal
function openTzModal() {
    const AR = currentLang === 'ar';
    _tzFiltered = [...TZ_LIST];
    renderTzList(_tzFiltered);

    const s = document.getElementById('tzSearch');
    if (s) { s.value=''; s.placeholder = AR?'ابحث عن مدينة أو منطقة...':'Search city or region...'; }
    const el = id => document.getElementById(id);
    if (el('tzModalTitle'))  el('tzModalTitle').textContent  = AR?'اختر المنطقة الزمنية':'Select Timezone';
    if (el('tzModalDesc'))   el('tzModalDesc').textContent   = AR?'يؤثر على الساعة والتاريخ المعروض':'Affects clock and date display';
    if (el('tzDetectLbl'))   el('tzDetectLbl').textContent   = AR?'تحديد تلقائي حسب جهازي':'Auto-detect from my device';
    if (el('tzCancelLbl'))   el('tzCancelLbl').textContent   = AR?'إلغاء':'Cancel';

    el('tzModalOverlay').classList.add('open');
}

function closeTzModal() {
    const ov = document.getElementById('tzModalOverlay');
    ov.style.transition = 'opacity 0.2s ease';
    ov.style.opacity    = '0';
    setTimeout(() => {
        ov.classList.remove('open');
        ov.style.opacity = ov.style.transition = '';
    }, 220);
}

function autoDetectTz() {
    const detected = Intl.DateTimeFormat().resolvedOptions().timeZone;
    selectTz(detected, true);
}

function selectTz(tzId, fromDetect) {
    _currentTz = tzId;
    localStorage.setItem('tawqit_tz', tzId);
    closeTzModal();
    updateDatetime();
    if (fromDetect) {
        const AR    = currentLang === 'ar';
        const entry = TZ_LIST.find(t=>t.id===tzId);
        const name  = entry ? (AR?entry.ar:entry.en) : tzId;
        showToast((AR?'المنطقة الزمنية: ':'Timezone: ') + name, 'success');
    }
}

function filterTzList() {
    const q = (document.getElementById('tzSearch')?.value || '').toLowerCase().trim();
    _tzFiltered = q ? TZ_LIST.filter(t =>
        t.ar.toLowerCase().includes(q) ||
        t.en.toLowerCase().includes(q) ||
        t.id.toLowerCase().includes(q)
    ) : [...TZ_LIST];
    renderTzList(_tzFiltered);
}

function renderTzList(list) {
    const AR = currentLang === 'ar';
    const el = document.getElementById('tzList');
    if (!el) return;
    el.innerHTML = '';
    if (!list.length) {
        el.innerHTML = '<div style="padding:14px;text-align:center;color:var(--text-secondary);font-size:12px;">'+(AR?'لا نتائج':'No results')+'</div>';
        return;
    }
    list.forEach(tz => {
        const div       = document.createElement('div');
        div.className   = 'tz-item' + (tz.id===_currentTz?' active':'');
        div.innerHTML   = '<span>'+(AR?tz.ar:tz.en)+'</span><span class="tz-offset">UTC'+tz.offset+'</span>';
        div.onclick     = () => selectTz(tz.id, false);
        el.appendChild(div);
    });
}

// ══════════════════════════════════════════════════════════════
// CUSTOMIZER — نظام تخصيص المظهر الكامل
// ══════════════════════════════════════════════════════════════

const CUST_KEY = 'tawqit_custom_v2';

const THEMES = {
    ocean:    { '--btn-primary-bg':'#3d5a80','--bg':'#eef1f5','--surface':'#ffffff','--cell-bg':'#fafbfd','--text-primary':'#2d3a4a',
                days:['#e8f4fd','#fef3e8','#edfbf2','#f3eeff','#fef9e8','#fdeef2','#eafaf8'],
                times:['#fff8ed','#edfbf4','#f0f4ff','#f5eeff','#f0f3f8'] },
    forest:   { '--btn-primary-bg':'#2d6a4f','--bg':'#f0faf2','--surface':'#ffffff','--cell-bg':'#f5fbf6','--text-primary':'#1b3d2a',
                days:['#d8f3dc','#e8f5d0','#d0f0e0','#f0f5d0','#dcf0c8','#e0f5dc','#c8f0e8'],
                times:['#f0fae8','#d8f5e0','#e8f5d0','#e0f0d0','#d0e8e0'] },
    sunset:   { '--btn-primary-bg':'#c2410c','--bg':'#fff7f0','--surface':'#ffffff','--cell-bg':'#fffbf8','--text-primary':'#431407',
                days:['#ffe8d0','#fff3e0','#fde8d0','#ffe0c0','#ffd8b0','#ffe4c8','#ffd0a8'],
                times:['#fff8ed','#fff3e0','#ffe8d0','#ffd8b0','#fff0e0'] },
    lavender: { '--btn-primary-bg':'#7c3aed','--bg':'#f5f0ff','--surface':'#ffffff','--cell-bg':'#faf8ff','--text-primary':'#2e1065',
                days:['#ede9fe','#f3e8ff','#e8d5f5','#f0e0ff','#e8d0ff','#f5e8ff','#ddd0f5'],
                times:['#f5f0ff','#ede8ff','#f0eaff','#e8e0ff','#f0ecff'] },
    rose:     { '--btn-primary-bg':'#be123c','--bg':'#fff5f5','--surface':'#ffffff','--cell-bg':'#fff8f8','--text-primary':'#4c0519',
                days:['#ffe4e6','#ffd0d8','#ffe0e8','#ffc8d4','#ffd8e0','#ffc0cc','#ffd4dc'],
                times:['#fff1f2','#ffe4e6','#ffd0d8','#ffc8d4','#ffe8ec'] },
    midnight: { '--btn-primary-bg':'#0ea5e9','--bg':'#0f172a','--surface':'#1e293b','--cell-bg':'#1e293b','--text-primary':'#e2e8f0',
                days:['#1e3a5f','#2d1f3d','#1f2d3d','#2d1f4d','#3d2d1f','#3d1f2d','#1f3d3a'],
                times:['#1a2433','#182433','#1a1f33','#201833','#181e30'] },
};

const DAY_NAMES_CUST_AR = ['أحد','اثنين','ثلاثاء','أربعاء','خميس','جمعة','سبت'];
const DAY_NAMES_CUST_EN = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
const TIME_PERIODS_AR   = ['صباح','ظهر','عصر','مساء','ليل'];
const TIME_PERIODS_EN   = ['Morning','Noon','Afternoon','Evening','Night'];
const TIME_VARS         = ['--time-morning','--time-noon','--time-afternoon','--time-evening','--time-night'];
const DAY_VARS          = ['--day-0','--day-1','--day-2','--day-3','--day-4','--day-5','--day-6'];

let _custSettings = {};

// ── فتح اللوحة
function openCustomizer() {
    _custSettings = loadCustSettings();
    // حمّل _custLive من المحفوظ إن لم يكن مُحمّلاً
    if (Object.keys(_custLive).length === 0) {
        Object.entries(_custSettings).forEach(([k,v]) => { if (k !== 'theme') _custLive[k] = v; });
    }
    buildCustDaysGrid();
    buildCustDayTextGrid();
    buildCustTimeColors();
    syncCustInputs();
    updateThemeButtons(_custSettings.theme || '');
    translateCustomizer();
    const ov = document.getElementById('custOverlay');
    ov.style.opacity = '0';
    ov.classList.add('open');
    requestAnimationFrame(() => { ov.style.transition='opacity 0.22s ease'; ov.style.opacity='1'; });
}
function closeCustomizer() {
    const ov = document.getElementById('custOverlay');
    ov.style.transition = 'opacity 0.2s ease';
    ov.style.opacity    = '0';
    setTimeout(() => { ov.classList.remove('open'); ov.style.opacity = ov.style.transition = ''; }, 220);
}
function closeCustomizerOutside(e) {
    if (e.target === document.getElementById('custOverlay')) closeCustomizer();
}

// ── بناء grid ألوان الأيام
function buildCustDaysGrid() {
    const AR   = currentLang === 'ar';
    const grid = document.getElementById('custDaysGrid');
    if (!grid) return;
    grid.innerHTML = '';
    DAY_VARS.forEach((v, i) => {
        const cur = _custLive[v] || getCSSVar(v);
        const div = document.createElement('div');
        div.className = 'cust-day-item';
        const hVar = v + '-h';
        div.innerHTML = '<div class="cust-day-label">' + (AR ? DAY_NAMES_CUST_AR[i] : DAY_NAMES_CUST_EN[i]) + '</div>'
            + '<input type="color" class="cust-day-swatch" value="' + rgbToHex(cur) + '"'
            + ' data-var="' + v + '" data-hvar="' + hVar + '" oninput="previewColor(this.dataset.var,this.value);previewColor(this.dataset.hvar,shadeHex(this.value,-20))">';
        grid.appendChild(div);
    });
}

// ── بناء ألوان خط أيام الأسبوع
const DAY_TEXT_VARS     = ['--day-text-0','--day-text-1','--day-text-2','--day-text-3','--day-text-4','--day-text-5','--day-text-6'];
const DAY_TEXT_DEFAULTS = ['#1a5c90','#8a4a10','#1a6a3a','#5a30a0','#7a6010','#a02050','#0a6060'];

function buildCustDayTextGrid() {
    const AR   = currentLang === 'ar';
    const grid = document.getElementById('custDayTextGrid');
    if (!grid) return;
    grid.innerHTML = '';
    DAY_TEXT_VARS.forEach((v, i) => {
        const cur = _custLive[v] || getCSSVar(v) || DAY_TEXT_DEFAULTS[i];
        const div = document.createElement('div');
        div.className = 'cust-day-item';
        const label = AR ? DAY_NAMES_CUST_AR[i] : DAY_NAMES_CUST_EN[i];
        div.innerHTML = '<div class="cust-day-label">' + label + '</div>'
            + '<input type="color" class="cust-day-swatch" value="' + rgbToHex(cur) + '"'
            + ' data-var="' + v + '" oninput="previewColor(this.dataset.var,this.value)">';
        grid.appendChild(div);
    });
}

// ── بناء ألوان فترات الوقت
function buildCustTimeColors() {
    const AR  = currentLang === 'ar';
    const con = document.getElementById('custTimeColors');
    if (!con) return;
    con.innerHTML = '';
    const icons = ['🌅','☀️','🌤️','🌆','🌙'];
    TIME_VARS.forEach((v, i) => {
        const cur = _custLive[v] || getCSSVar(v);
        const row = document.createElement('div');
        row.className = 'cust-color-row';
        row.innerHTML = '<div class="cust-color-label">' + icons[i] + ' ' + (AR ? TIME_PERIODS_AR[i] : TIME_PERIODS_EN[i]) + '</div>'
            + '<input type="color" class="cust-color-input" value="' + rgbToHex(cur) + '"'
            + ' data-var="' + v + '" oninput="previewColor(this.dataset.var,this.value)">';
        con.appendChild(row);
    });
}

// ── مزامنة inputs مع القيم الحالية
function syncCustInputs() {
    // اقرأ من _custLive أولاً وإلا من computed
    const getV = v => _custLive[v] || getCSSVar(v) || '';
    const pairs = [
        ['c_bg','--bg'], ['c_surface','--surface'],
        ['c_accent','--btn-primary-bg'], ['c_cell','--cell-bg'],
        ['c_text','--text-primary'],
    ];
    pairs.forEach(([id, v]) => {
        const el = document.getElementById(id);
        if (el) el.value = rgbToHex(getV(v));
    });
    const cellH  = getV('--cell-height') || '48px';
    const font   = getV('--task-font')   || '8px';
    const radius = getV('--card-radius') || '3px';
    const sh = document.getElementById('sl_cellH');
    const sf = document.getElementById('sl_font');
    const sr = document.getElementById('sl_radius');
    if (sh) { sh.value = parseInt(cellH); document.getElementById('custCellHVal').textContent = cellH; }
    if (sf) { sf.value = parseInt(font);  document.getElementById('custFontVal').textContent  = font;  }
    if (sr) { sr.value = parseInt(radius);document.getElementById('custRadiusVal').textContent= radius;}
}

// ── تطبيق ثيم جاهز
function applyTheme(name) {
    const t = THEMES[name];
    if (!t) return;
    // أضف كل متغيرات الثيم لـ _custLive
    Object.entries(t).forEach(([k, v]) => {
        if (k !== 'days' && k !== 'times') _custLive[k] = v;
    });
    if (t.days) t.days.forEach((col, i) => {
        _custLive[DAY_VARS[i]]       = col;
        _custLive[DAY_VARS[i]+'-h']  = shadeHex(col, -20);
    });
    if (t.times) t.times.forEach((col, i) => { _custLive[TIME_VARS[i]] = col; });
    _injectCustStyle();
    syncCustInputs();
    buildCustDaysGrid();
    buildCustDayTextGrid();
    buildCustTimeColors();
    updateThemeButtons(name);
    _custSettings.theme = name;
}

function updateThemeButtons(active) {
    document.querySelectorAll('.cust-theme-btn').forEach(btn => {
        btn.classList.toggle('active', btn.dataset.theme === active);
    });
}

// ── preview مباشر
// ── الحالة المؤقتة للتخصيص (قبل الحفظ)
let _custLive = {};

function _injectCustStyle() {
    let tag = document.getElementById('cust-override');
    if (!tag) {
        tag = document.createElement('style');
        tag.id = 'cust-override';
        document.head.appendChild(tag);
    }
    const vars = Object.entries(_custLive).map(([k,v]) => `  ${k}: ${v};`).join('\n');
    // نطبق على body مباشرة لتجاوز .light-mode و .dark-mode
    tag.textContent = `body, body.light-mode, body.dark-mode {\n${vars}\n}`;
}

function previewColor(varName, val) {
    _custLive[varName] = val;
    _injectCustStyle();
    // تأثير فوري على الخلايا للـ cell-height
    if (varName === '--cell-height') {
        document.querySelectorAll('.grid-cell').forEach(el => el.style.height = val);
    }
}

function previewSlider(varName, val, labelId, display) {
    _custLive[varName] = val;
    _injectCustStyle();
    const lbl = document.getElementById(labelId);
    if (lbl) lbl.textContent = display;
    if (varName === '--cell-height') {
        document.querySelectorAll('.grid-cell').forEach(el => el.style.height = val);
    }
}

// ── حفظ وتطبيق
function saveCustomizer() {
    const settings = collectCustSettings();
    localStorage.setItem(CUST_KEY, JSON.stringify(settings));
    _custSettings = settings;
    showToast(currentLang === 'ar' ? '✅ تم حفظ التخصيص' : '✅ Theme saved', 'success');
    closeCustomizer();
    renderTasks();
}

function collectCustSettings() {
    const settings = { theme: _custSettings.theme || '' };
    // نجمع من _custLive مباشرة
    Object.entries(_custLive).forEach(([k, v]) => { settings[k] = v; });
    return settings;
}

function loadCustSettings() {
    try { return JSON.parse(localStorage.getItem(CUST_KEY) || '{}'); } catch(e) { return {}; }
}

function applySavedCustomizer() {
    const s = loadCustSettings();
    if (!s || !Object.keys(s).length) return;
    // أعد بناء _custLive من المحفوظ
    _custLive = {};
    Object.entries(s).forEach(([k, v]) => {
        if (k !== 'theme') _custLive[k] = v;
    });
    _injectCustStyle();
    // تأثير فوري على الخلايا
    if (s['--cell-height']) {
        setTimeout(() => {
            document.querySelectorAll('.grid-cell').forEach(el => el.style.height = s['--cell-height']);
        }, 100);
    }
}

function resetCustomizer() {
    if (!confirm(currentLang==='ar' ? 'إعادة ضبط كل التخصيصات؟' : 'Reset all customizations?')) return;
    localStorage.removeItem(CUST_KEY);
    _custLive = {};
    // أزل الـ style tag المُحقون
    const tag = document.getElementById('cust-override');
    if (tag) tag.textContent = '';
    document.querySelectorAll('.grid-cell').forEach(el => el.style.height = '');
    _custSettings = {};
    buildCustDaysGrid();
    buildCustDayTextGrid();
    buildCustTimeColors();
    syncCustInputs();
    updateThemeButtons('');
    showToast(currentLang==='ar' ? '↺ تم إعادة الضبط' : '↺ Reset done', '');
}

// ── ترجمة اللوحة
function translateCustomizer() {
    const AR = currentLang === 'ar';
    const set = (id, txt) => { const e = document.getElementById(id); if(e) e.textContent = txt; };
    set('custTitle',       AR ? '🎨 تخصيص المظهر'       : '🎨 Appearance');
    set('custThemeLabel',  AR ? 'ثيمات جاهزة'           : 'Presets');
    set('custDaysLabel',    AR ? 'ألوان الأيام'              : 'Day Colors');
    set('custDayTextLabel', AR ? 'لون خط أيام الأسبوع'      : 'Day Text Colors');
    set('custTimeLabel',   AR ? 'ألوان فترات الوقت'      : 'Time Periods');
    set('custBaseLabel',   AR ? 'الألوان الأساسية'       : 'Base Colors');
    set('custLayoutLabel', AR ? 'تخطيط الجدول'           : 'Grid Layout');
    set('custBgHint',      AR ? 'خلفية الصفحة'           : 'Page background');
    set('custSurfHint',    AR ? 'الكاردات والجداول'      : 'Cards and tables');
    set('custAccentLbl',   AR ? 'لون التمييز'            : 'Accent color');
    set('custAccentHint',  AR ? 'الأزرار والروابط'       : 'Buttons and links');
    set('custCellLbl',     AR ? 'لون الخلايا'            : 'Cell color');
    set('custCellHint',    AR ? 'خلفية خلايا الجدول'     : 'Grid cell background');
    set('custTextLbl',     AR ? 'لون النص'               : 'Text color');
    set('custTextHint',    AR ? 'النص الرئيسي'           : 'Main text');
    set('custCellHLabel',  AR ? 'ارتفاع الخلية'          : 'Cell height');
    set('custFontLabel',   AR ? 'حجم خط المهام'          : 'Task font size');
    set('custRadiusLabel', AR ? 'انحناء الكاردات'        : 'Card radius');
    set('custResetBtn',    AR ? '↺ إعادة ضبط'           : '↺ Reset');
    set('custSaveBtn',     AR ? '✓ حفظ التخصيص'         : '✓ Save Theme');
    set('t_ocean',         AR ? 'المحيط'                 : 'Ocean');
    set('t_forest',        AR ? 'الغابة'                 : 'Forest');
    set('t_sunset',        AR ? 'الغروب'                 : 'Sunset');
    set('t_lavender',      AR ? 'اللافندر'               : 'Lavender');
    set('t_rose',          AR ? 'الورد'                  : 'Rose');
    set('t_midnight',      AR ? 'منتصف الليل'            : 'Midnight');
}

// ── helpers للألوان
function getCSSVar(v) {
    return getComputedStyle(document.documentElement).getPropertyValue(v).trim();
}
function rgbToHex(rgb) {
    if (!rgb) return '#888888';
    if (rgb.startsWith('#')) return rgb.length === 4
        ? '#' + [...rgb.slice(1)].map(c=>c+c).join('') : rgb;
    const m = rgb.match(/\d+/g);
    if (!m || m.length < 3) return '#888888';
    return '#' + m.slice(0,3).map(x => (+x).toString(16).padStart(2,'0')).join('');
}
function shadeHex(hex, pct) {
    const n = parseInt(hex.replace('#',''), 16);
    const r = Math.min(255,Math.max(0, (n>>16)+pct));
    const g = Math.min(255,Math.max(0, ((n>>8)&0xff)+pct));
    const b = Math.min(255,Math.max(0, (n&0xff)+pct));
    return '#' + [r,g,b].map(x=>x.toString(16).padStart(2,'0')).join('');
}

// ─── Export ───────────────────────────────────────────────────
function resolveCSSVar(v) {
    return getComputedStyle(document.documentElement).getPropertyValue(v).trim();
}

// ── عنوان الجدول الاختياري ──────────────────────────────────
function onScheduleTitleChange() {
    const val = document.getElementById('scheduleTitleInput').value.trim();
    // تحديث العرض المرئي فوق الجدول
    const display = document.getElementById('scheduleTitleDisplay');
    if (display) {
        display.textContent = val;
        display.classList.toggle('has-title', val.length > 0);
    }
    // حفظ في localStorage
    localStorage.setItem('tawqit_schedule_title', val);
}

function loadScheduleTitle() {
    const saved = localStorage.getItem('tawqit_schedule_title') || '';
    const inp = document.getElementById('scheduleTitleInput');
    if (inp) {
        inp.value = saved;
        onScheduleTitleChange();
    }
}

// ══════════════════════════════════════════════════════════════
// WELCOME MESSAGE — رسالة الترحيب
// ══════════════════════════════════════════════════════════════

function openWelcome(userName) {
    const overlay = document.getElementById('welcomeOverlay');
    const greeting = document.getElementById('wcGreeting');
    const nameEl   = document.getElementById('wcName');

    // تحية حسب وقت اليوم
    const h = new Date().getHours();
    let greet;
    if (currentLang === 'ar') {
        greet = h < 12 ? 'صباح الخير' : h < 17 ? 'مرحباً' : h < 21 ? 'مساء الخير' : 'أهلاً بك';
    } else {
        greet = h < 12 ? 'Good Morning' : h < 17 ? 'Hello' : h < 21 ? 'Good Evening' : 'Welcome Back';
    }
    if (greeting) greeting.textContent = greet;
    if (nameEl)   nameEl.textContent   = userName ? (currentLang==='ar' ? `👤 ${userName}` : `👤 ${userName}`) : '';

    overlay.classList.add('open');
}

function closeWelcome() {
    document.getElementById('welcomeOverlay').classList.remove('open');
}

// ══════════════════════════════════════════════════════════════
// TIMELINE — الخط الزمني
// ══════════════════════════════════════════════════════════════

let tlClockTimer = null;
const CAT_ICONS = { lecture:'📚', work:'💼', activity:'⚽', daily:'🌙', custom:'🎨' };

function openTimeline() {
    renderTimeline();
    document.getElementById('timelineOverlay').classList.add('open');
    // ساعة حية
    tlClockTimer = setInterval(() => {
        updateTlClock();
        renderTimeline();
    }, 30000); // كل 30 ثانية
}

function closeTimeline() {
    document.getElementById('timelineOverlay').classList.remove('open');
    if (tlClockTimer) { clearInterval(tlClockTimer); tlClockTimer = null; }
}

function closeTimelineOutside(e) {
    if (e.target === document.getElementById('timelineOverlay')) closeTimeline();
}

function updateTlClock() {
    const now   = new Date();
    const h     = now.getHours();
    const m     = now.getMinutes();
    const AR    = currentLang === 'ar';
    const ampm  = AR ? (h < 12 ? 'ص' : 'م') : (h < 12 ? 'AM' : 'PM');
    const h12   = h === 0 ? 12 : h > 12 ? h - 12 : h;
    const mStr  = String(m).padStart(2,'0');
    const el    = document.getElementById('tlClock');
    if (el) el.textContent = `${h12}:${mStr} ${ampm}`;
}

function renderTimeline() {
    const now     = new Date();
    const todayIdx= now.getDay(); // 0=Sun
    const h       = now.getHours();
    const m       = now.getMinutes();
    const nowMin  = h * 60 + m;
    const AR      = currentLang === 'ar';
    const dayNames= AR ? DAY_NAMES_AR : DAY_NAMES_EN;

    // ── رأس الصفحة
    updateTlClock();
    const dayNameEl = document.getElementById('tlDayName');
    if (dayNameEl) dayNameEl.textContent = AR
        ? ['الأحد','الاثنين','الثلاثاء','الأربعاء','الخميس','الجمعة','السبت'][todayIdx]
        : ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'][todayIdx];

    const dateEl = document.getElementById('tlDateStr');
    if (dateEl) dateEl.textContent = now.toLocaleDateString(AR ? 'ar-SA' : 'en-US', { year:'numeric', month:'long', day:'numeric' });

    // ── شريط التقدم
    const dayStart = startHour * 60;
    const dayEnd   = endHour   * 60;
    const pct      = Math.min(100, Math.max(0, ((nowMin - dayStart) / (dayEnd - dayStart)) * 100));
    const fillEl   = document.getElementById('tlProgFill');
    if (fillEl) fillEl.style.width = pct + '%';
    const ps = document.getElementById('tlProgStart');
    const pe = document.getElementById('tlProgEnd');
    const pn = document.getElementById('tlProgNow');
    if (ps) ps.textContent = fmt12(`${String(startHour).padStart(2,'0')}:00`);
    if (pe) pe.textContent = fmt12(`${String(endHour).padStart(2,'0')}:00`);
    if (pn) pn.textContent = nowMin >= dayStart && nowMin <= dayEnd ? fmt12(`${String(h).padStart(2,'0')}:${String(m).padStart(2,'0')}`) : '';

    // ── مهام اليوم
    const todayTasks = [];
    tasks.forEach(task => {
        const days = task.days || [];
        if (!days.includes(todayIdx)) return;
        const key = String(todayIdx);
        const dt  = (task.dayTimes && (task.dayTimes[key] || task.dayTimes[todayIdx]))
                    || { start: task.start, end: task.end };
        const [sH, sM] = dt.start.split(':').map(Number);
        const [eH, eM] = dt.end.split(':').map(Number);
        const startMin = sH * 60 + sM;
        const endMin   = eH * 60 + eM;
        const isCurrent = nowMin >= startMin && nowMin < endMin;
        todayTasks.push({ task, dt, startMin, endMin, isCurrent, sH, sM });
    });
    todayTasks.sort((a, b) => a.startMin - b.startMin);

    // ── بناء الخط الزمني
    const body = document.getElementById('timelineBody');
    body.innerHTML = '<div class="tl-line"></div>';

    if (todayTasks.length === 0) {
        const empty = document.createElement('div');
        empty.className = 'tl-empty';
        empty.innerHTML = `<span class="tl-empty-icon">🌿</span>${AR ? 'لا توجد مهام اليوم' : 'No tasks today'}`;
        body.appendChild(empty);
        return;
    }

    // اجمع الساعات التي فيها مهام + ساعة قبلها وبعدها
    const hoursSet = new Set();
    todayTasks.forEach(t => {
        for (let hh = t.sH; hh <= Math.min(Math.ceil(t.endMin/60), endHour); hh++) hoursSet.add(hh);
    });
    // أضف الساعة الحالية دائماً
    if (h >= startHour && h < endHour) hoursSet.add(h);
    const hours = [...hoursSet].sort((a,b) => a-b);

    // فصل بين مجموعات متباعدة
    let prevHour = null;
    let nowLineInserted = false;

    hours.forEach(hh => {
        // إذا فجوة كبيرة — أضف فاصل
        if (prevHour !== null && hh - prevHour > 1) {
            const gap = document.createElement('div');
            gap.style.cssText = 'text-align:center;color:var(--text-secondary);font-size:11px;padding:6px 0;opacity:0.6;';
            gap.textContent = '• • •';
            body.appendChild(gap);
        }
        prevHour = hh;

        // ── سطر "الآن" قبل الساعة الحالية
        if (!nowLineInserted && hh === h && m > 0) {
            nowLineInserted = true;
            const nowRow = document.createElement('div');
            nowRow.className = 'tl-now-line';
            const nowLabel = AR ? 'الآن' : 'Now';
            nowRow.innerHTML = `<div class="tl-now-dot"></div><div class="tl-now-bar"></div><span class="tl-now-label">${nowLabel}</span>`;
            body.appendChild(nowRow);
        }
        // إذا الوقت الحالي بين ساعتين
        if (!nowLineInserted && prevHour !== null && hh > h) {
            nowLineInserted = true;
            const nowRow = document.createElement('div');
            nowRow.className = 'tl-now-line';
            const nowLabel = AR ? 'الآن' : 'Now';
            nowRow.innerHTML = `<div class="tl-now-dot"></div><div class="tl-now-bar"></div><span class="tl-now-label">${nowLabel}</span>`;
            body.appendChild(nowRow);
        }

        const hourRow = document.createElement('div');
        hourRow.className = 'tl-hour';

        // label الساعة
        const label = document.createElement('div');
        label.className = 'tl-hour-label' + (hh === h ? ' current-hour' : '');
        label.textContent = fmt12(`${String(hh).padStart(2,'0')}:00`);

        // نقطة الخط
        const dot = document.createElement('div');
        const hasTask = todayTasks.some(t => t.sH === hh);
        dot.className = 'tl-dot' + (hh === h ? ' current-hour' : '') + (hasTask ? ' has-task' : '');

        // مهام هذه الساعة
        const cards = document.createElement('div');
        cards.className = 'tl-cards';

        const hourTasks = todayTasks.filter(t => t.sH === hh);
        if (hourTasks.length === 0) {
            // ساعة فارغة — خط رفيع فقط
            hourRow.style.minHeight = '28px';
        }

        hourTasks.forEach(({ task, dt, isCurrent, startMin, endMin }) => {
            const card = document.createElement('div');
            card.className = 'tl-card' + (isCurrent ? ' current-task' : '');
            card.style.background = isCurrent
                ? task.color
                : task.color + 'cc';

            const icon   = CAT_ICONS[task.category] || '📌';
            const timeStr= `${fmt12(dt.start)} ← ${fmt12(dt.end)}`;
            const dur    = endMin - startMin;
            const durStr = dur >= 60
                ? (AR ? `${Math.floor(dur/60)}س${dur%60?` ${dur%60}د`:''}` : `${Math.floor(dur/60)}h${dur%60?` ${dur%60}m`:''}`)
                : (AR ? `${dur} د` : `${dur}m`);

            const badge = isCurrent
                ? `<span class="tl-card-badge">▶ ${AR?'الآن':'Now'}</span>`
                : `<span class="tl-card-badge">${durStr}</span>`;

            card.innerHTML = `
                <span class="tl-card-icon">${icon}</span>
                <div class="tl-card-body">
                    <div class="tl-card-title">${escHtml(task.title)}</div>
                    <div class="tl-card-time">${timeStr}</div>
                </div>
                ${badge}`;

            card.onclick = (e) => { e.stopPropagation(); showTlInfo(task.id); };
            cards.appendChild(card);
        });

        hourRow.appendChild(label);
        hourRow.appendChild(dot);
        hourRow.appendChild(cards);
        body.appendChild(hourRow);
    });

    // إذا الوقت بعد آخر ساعة
    if (!nowLineInserted && h >= startHour && h < endHour) {
        const nowRow = document.createElement('div');
        nowRow.className = 'tl-now-line';
        const nowLabel = AR ? 'الآن' : 'Now';
        nowRow.innerHTML = `<div class="tl-now-dot"></div><div class="tl-now-bar"></div><span class="tl-now-label">${nowLabel}</span>`;
        body.appendChild(nowRow);
    }

    // scroll للوقت الحالي
    setTimeout(() => {
        const nowLine = body.querySelector('.tl-now-line');
        if (nowLine) nowLine.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }, 100);
}

// ── Timeline task info panel ──────────────────────────────────
let _tlInfoTaskId = null;

function showTlInfo(id) {
    const task = tasks.find(t => t.id === id);
    if (!task) return;
    _tlInfoTaskId = id;

    const AR        = currentLang === 'ar';
    const todayIdx  = new Date().getDay();
    const key       = String(todayIdx);
    const dt        = (task.dayTimes && (task.dayTimes[key] || task.dayTimes[todayIdx]))
                      || { start: task.start, end: task.end };

    const catAR    = { lecture:'محاضرة', work:'عمل', activity:'نشاط', daily:'يومية', custom:'مخصص' };
    const catEN    = { lecture:'Lecture', work:'Work', activity:'Activity', daily:'Daily', custom:'Custom' };
    const catIcons = { lecture:'📚', work:'💼', activity:'⚽', daily:'🌙', custom:'🎨' };
    const daysAR   = ['الأحد','الاثنين','الثلاثاء','الأربعاء','الخميس','الجمعة','السبت'];
    const daysEN   = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];

    const [sH, sM] = dt.start.split(':').map(Number);
    const [eH, eM] = dt.end.split(':').map(Number);
    const dur      = (eH*60+eM) - (sH*60+sM);
    const durStr   = dur >= 60
        ? (AR ? `${Math.floor(dur/60)}س${dur%60?' '+dur%60+'د':''}` : `${Math.floor(dur/60)}h${dur%60?' '+dur%60+'m':''}`)
        : (AR ? `${dur} دقيقة` : `${dur} min`);

    const daysStr  = (task.days||[]).map(d => (AR?daysAR:daysEN)[d]).join(' · ');

    // تعبئة
    document.getElementById('tlInfoStrip').style.background = task.color;
    document.getElementById('tlInfoIcon').textContent  = catIcons[task.category] || '📌';
    document.getElementById('tlInfoTitle').textContent = task.title;
    document.getElementById('tlInfoCat').textContent   = (AR?catAR:catEN)[task.category] || task.category;
    document.getElementById('tlInfoTime').textContent  = fmt12(dt.start) + ' ← ' + fmt12(dt.end);
    document.getElementById('tlInfoDur').textContent   = durStr;
    document.getElementById('tlInfoDays').textContent  = daysStr;

    document.getElementById('tlInfoTimeLbl').textContent = AR ? 'الوقت'  : 'Time';
    document.getElementById('tlInfoDurLbl').textContent  = AR ? 'المدة'  : 'Duration';
    document.getElementById('tlInfoDaysLbl').textContent = AR ? 'الأيام' : 'Days';
    document.getElementById('tlInfoEditLbl').textContent = AR ? 'تعديل'  : 'Edit';
    document.getElementById('tlInfoBackLbl').textContent = AR ? 'رجوع'   : 'Back';

    const overlay = document.getElementById('tlInfoOverlay');
    overlay.style.display = 'flex';
    overlay.style.opacity = '0';
    requestAnimationFrame(() => {
        overlay.style.transition = 'opacity 0.2s ease';
        overlay.style.opacity    = '1';
    });
}

function closeTlInfo(e) {
    // إذا استُدعيت من onclick الـ overlay، تأكد إن الضغط كان على الـ overlay نفسه
    if (e && e.type === 'click' && e.target !== document.getElementById('tlInfoOverlay')) return;
    const overlay = document.getElementById('tlInfoOverlay');
    overlay.style.transition = 'opacity 0.18s ease';
    overlay.style.opacity    = '0';
    setTimeout(() => {
        overlay.style.display    = 'none';
        overlay.style.opacity    = '';
        overlay.style.transition = '';
        _tlInfoTaskId = null;
    }, 190);
}

function tlInfoGoEdit() {
    const id = _tlInfoTaskId;
    // أغلق info panel
    const overlay = document.getElementById('tlInfoOverlay');
    overlay.style.display = 'none';
    _tlInfoTaskId = null;
    // أغلق timeline وافتح modal
    closeTimeline();
    setTimeout(() => showModalForEdit(id), 80);
}

function exportAsImage() {
    const AR  = currentLang === 'ar';
    const now = new Date();
    const btn = document.getElementById('exportBtn');
    if (btn) { btn.disabled = true; btn.textContent = '⏳'; }

    // ── ثوابت الرسم ─────────────────────────────────────────────
    const SCALE     = 2;          // دقة الصورة
    const TIME_W    = 110;        // عرض عمود الوقت
    const CELL_W    = 160;        // عرض كل عمود يوم
    const CELL_H    = 90;         // ارتفاع كل صف ساعة
    const HEADER_H  = 60;         // ارتفاع هيدر الأيام
    const TOP_BAR   = 90;         // شريط العنوان
    const BOT_BAR   = 50;         // شريط التذييل
    const DAYS      = 7;
    const hours     = [];
    for (let h = startHour; h < endHour; h++) hours.push(h);
    const ROWS      = hours.length;
    const W         = TIME_W + CELL_W * DAYS;
    const H         = TOP_BAR + HEADER_H + CELL_H * ROWS + BOT_BAR;

    // ── الألوان ──────────────────────────────────────────────────
    const getV = v => {
        // اقرأ من _custLive أولاً ثم computed
        const live = window._custLive && _custLive[v];
        if (live) return live;
        return getComputedStyle(document.documentElement).getPropertyValue(v).trim()
            || getComputedStyle(document.body).getPropertyValue(v).trim();
    };
    const C = {
        bg:       getV('--bg')              || (darkMode?'#0f1620':'#eef1f5'),
        surface:  getV('--surface')         || (darkMode?'#18212e':'#ffffff'),
        border:   getV('--border')          || (darkMode?'#2a3545':'#dde3ec'),
        text:     getV('--text-primary')    || (darkMode?'#d8e3f0':'#2d3a4a'),
        textSec:  getV('--text-secondary')  || (darkMode?'#7a90a8':'#6b7a8d'),
        accent:   getV('--btn-primary-bg')  || '#3d5a80',
        cellBg:   getV('--cell-bg')         || (darkMode?'#18212e':'#fafbfd'),
        days:     [0,1,2,3,4,5,6].map(i => getV('--day-'+i) || '#eef1f5'),
        dayText:  [0,1,2,3,4,5,6].map(i => getV('--day-text-'+i) || '#2d3a4a'),
        dayH:     [0,1,2,3,4,5,6].map(i => getV('--day-'+i+'-h') || '#dde3ec'),
    };

    // ── Canvas ───────────────────────────────────────────────────
    const canvas  = document.createElement('canvas');
    canvas.width  = W * SCALE;
    canvas.height = H * SCALE;
    const ctx     = canvas.getContext('2d');
    ctx.scale(SCALE, SCALE);

    // خلفية كاملة
    ctx.fillStyle = C.bg;
    ctx.fillRect(0, 0, W, H);

    // ── TOP BAR ──────────────────────────────────────────────────
    ctx.fillStyle = C.accent;
    ctx.fillRect(0, 0, W, TOP_BAR);

    // شريط ديكوراتيف أسفل الـ top bar
    ctx.fillStyle = 'rgba(0,0,0,0.15)';
    ctx.fillRect(0, TOP_BAR - 4, W, 4);

    // لوجو دائرة
    const logoX = AR ? W - 58 : 30;
    ctx.save();
    ctx.beginPath();
    ctx.arc(logoX + 16, TOP_BAR/2, 22, 0, Math.PI*2);
    ctx.fillStyle = 'rgba(255,255,255,0.15)';
    ctx.fill();
    ctx.fillStyle = 'white';
    ctx.font = 'bold 22px Cairo, sans-serif';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText('ت', logoX + 16, TOP_BAR/2 + 1);
    ctx.restore();

    // عنوان الجدول
    const customTitle = localStorage.getItem('tawqit_schedule_title') || '';
    const mainTitle   = customTitle || (AR ? 'جدول توقيت الأسبوعي' : 'Tawqit Weekly Schedule');
    ctx.save();
    ctx.font = 'bold 22px Cairo, sans-serif';
    ctx.fillStyle = 'white';
    ctx.textBaseline = 'middle';
    ctx.direction    = AR ? 'rtl' : 'ltr';
    ctx.textAlign    = AR ? 'right' : 'left';
    const titleX = AR ? W - 95 : 65;
    ctx.fillText(mainTitle, titleX, TOP_BAR/2 - 7);
    ctx.restore();

    // تاريخ
    const dateStr = now.toLocaleDateString(AR?'ar-EG':'en-GB',{day:'numeric',month:'long',year:'numeric'});
    const daysAR  = ['الأحد','الاثنين','الثلاثاء','الأربعاء','الخميس','الجمعة','السبت'];
    const daysEN  = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
    const dayName = AR ? daysAR[now.getDay()] : daysEN[now.getDay()];
    ctx.save();
    ctx.font = '13px Cairo, sans-serif';
    ctx.fillStyle = 'rgba(255,255,255,0.75)';
    ctx.textBaseline = 'middle';
    ctx.direction    = AR ? 'rtl' : 'ltr';
    ctx.textAlign    = AR ? 'right' : 'left';
    ctx.fillText(dateStr + ' — ' + dayName, titleX, TOP_BAR/2 + 14);
    ctx.restore();

    const GRID_Y = TOP_BAR; // بداية الجدول

    // ── HEADER الأيام ────────────────────────────────────────────
    const dayNamesAR = ['الأحد','الاثنين','الثلاثاء','الأربعاء','الخميس','الجمعة','السبت'];
    const dayNamesEN = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];

    // خلية فارغة فوق الوقت
    ctx.fillStyle = C.surface;
    ctx.fillRect(0, GRID_Y, TIME_W, HEADER_H);
    _drawBorder(ctx, 0, GRID_Y, TIME_W, HEADER_H, C.border);

    for (let d = 0; d < DAYS; d++) {
        const x = TIME_W + d * CELL_W;
        // خلفية
        ctx.fillStyle = C.days[d] || C.surface;
        ctx.fillRect(x, GRID_Y, CELL_W, HEADER_H);
        // خط سفلي مميز
        ctx.fillStyle = C.dayH[d] || C.accent;
        ctx.fillRect(x, GRID_Y + HEADER_H - 4, CELL_W, 4);
        // حدود
        _drawBorder(ctx, x, GRID_Y, CELL_W, HEADER_H, C.border);
        // نص اليوم
        ctx.save();
        ctx.font = 'bold 17px Cairo, sans-serif';
        ctx.fillStyle = C.dayText[d] || C.text;
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.direction = 'rtl';
        const label = AR ? dayNamesAR[d] : dayNamesEN[d];
        ctx.fillText(label, x + CELL_W/2, GRID_Y + HEADER_H/2 - 2);
        ctx.restore();
    }

    // ── صفوف الساعات ─────────────────────────────────────────────
    hours.forEach((h, rowIdx) => {
        const y = GRID_Y + HEADER_H + rowIdx * CELL_H;

        // خلية الوقت
        ctx.fillStyle = rowIdx % 2 === 0 ? C.surface : C.cellBg;
        ctx.fillRect(0, y, TIME_W, CELL_H);
        _drawBorder(ctx, 0, y, TIME_W, CELL_H, C.border);

        // شريط accent جانبي
        ctx.fillStyle = C.accent + '33';
        ctx.fillRect(AR ? TIME_W - 3 : 0, y, 3, CELL_H);

        // نص الساعة
        const h12    = h === 0 ? 12 : h > 12 ? h - 12 : h;
        const ampm   = h < 12 ? (AR?'ص':'AM') : (AR?'م':'PM');
        ctx.save();
        ctx.font = 'bold 20px Cairo, sans-serif';
        ctx.fillStyle = C.text;
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(String(h12), TIME_W/2, y + CELL_H/2 - 8);
        ctx.font = '12px Cairo, sans-serif';
        ctx.fillStyle = C.textSec;
        ctx.fillText(ampm, TIME_W/2, y + CELL_H/2 + 10);
        ctx.restore();

        // خلايا الأيام
        for (let d = 0; d < DAYS; d++) {
            const x = TIME_W + d * CELL_W;
            // خلفية مزج خفيف
            const dayBgHex = C.days[d] || C.cellBg;
            ctx.fillStyle = _hexAlpha(dayBgHex, 0.35, C.cellBg);
            ctx.fillRect(x, y, CELL_W, CELL_H);
            _drawBorder(ctx, x, y, CELL_W, CELL_H, C.border);
        }
    });

    // ── رسم المهام ───────────────────────────────────────────────
    const dayEntries = {};
    tasks.forEach(task => {
        (task.days || []).forEach(dayIdx => {
            const key = String(dayIdx);
            const dt  = (task.dayTimes && (task.dayTimes[key] || task.dayTimes[dayIdx]))
                        || { start: task.start, end: task.end };
            const [sH, sM] = dt.start.split(':').map(Number);
            const [eH, eM] = dt.end.split(':').map(Number);
            const startMin = sH*60+sM, endMin = eH*60+eM;
            if (endMin <= startMin || sH < startHour || sH >= endHour) return;
            if (!dayEntries[dayIdx]) dayEntries[dayIdx] = [];
            dayEntries[dayIdx].push({ task, dt, startMin, endMin, sH, sM, dur: endMin-startMin });
        });
    });

    Object.entries(dayEntries).forEach(([dStr, entries]) => {
        const d = parseInt(dStr);
        entries.sort((a,b) => a.startMin - b.startMin);
        const cols = [];
        entries.forEach(e => {
            let col = cols.findIndex(c2 => c2 <= e.startMin);
            if (col < 0) { col = cols.length; cols.push(0); }
            cols[col] = e.endMin;
            e._col = col;
        });
        entries.forEach(e => {
            let maxC = e._col;
            entries.forEach(o => {
                if (o.startMin < e.endMin && o.endMin > e.startMin && o._col > maxC) maxC = o._col;
            });
            e._totalCols = maxC + 1;
        });

        entries.forEach(({ task, dt, sH, sM, dur, _col, _totalCols }) => {
            const rowIdx  = hours.indexOf(sH);
            if (rowIdx < 0) return;
            const baseX   = TIME_W + d * CELL_W;
            const baseY   = GRID_Y + HEADER_H + rowIdx * CELL_H;
            const GAP     = 3;
            const totalW  = CELL_W - 8;
            const colW    = (totalW - GAP * (_totalCols - 1)) / _totalCols;
            const isRTL   = AR;
            const offsetX = isRTL
                ? (_totalCols - 1 - _col) * (colW + GAP)
                : _col * (colW + GAP);
            const cardX   = baseX + 4 + offsetX;
            const cardY   = baseY + (sM / 60) * CELL_H + 2;
            const cardW   = Math.max(colW, 16);
            const cardH   = Math.max((dur / 60) * CELL_H - 4, 20);
            const R       = 6; // border-radius

            // رسم الكارت
            ctx.save();
            _roundRect(ctx, cardX, cardY, cardW, cardH, R);
            ctx.fillStyle = task.color || '#3d5a80';
            ctx.fill();

            // شريط جانبي داكن
            // الشريط الجانبي: عربي = يسار الكارت، إنجليزي = يمين الكارت
            const stripeW = 5;
            const stripeX = isRTL ? cardX : cardX + cardW - stripeW;
            const stripeR = isRTL
                ? [R, 0, 0, R]   // زوايا يسار
                : [0, R, R, 0];  // زوايا يمين
            _roundRect(ctx, stripeX, cardY, stripeW, cardH, stripeR);
            ctx.fillStyle = 'rgba(0,0,0,0.22)';
            ctx.fill();

            // ظل داخلي علوي
            ctx.beginPath();
            ctx.rect(cardX, cardY, cardW, 2);
            ctx.fillStyle = 'rgba(255,255,255,0.18)';
            ctx.fill();

            // نص المهمة — direction حسب اللغة
            const textDir   = AR ? 'rtl' : 'ltr';
            const textAlign = AR ? 'right' : 'left';
            // موضع النص: بعيداً عن الشريط الجانبي
            const textX = AR
                ? cardX + cardW - stripeW - 6   // عربي: من اليمين بعد الشريط
                : cardX + 6;                     // إنجليزي: من اليسار
            const textW = cardW - stripeW - 12;

            ctx.font = 'bold 14px Cairo, sans-serif';
            ctx.fillStyle = 'white';
            ctx.textBaseline = 'top';
            ctx.direction    = textDir;
            ctx.textAlign    = textAlign;
            ctx.fillText(_truncate(ctx, task.title, textW), textX, cardY + 5);

            // وقت المهمة
            if (cardH >= 36) {
                ctx.font = '11px Cairo, sans-serif';
                ctx.fillStyle = 'rgba(255,255,255,0.82)';
                ctx.direction  = 'ltr';   // الوقت دائماً LTR (أرقام)
                ctx.textAlign  = AR ? 'right' : 'left';
                const timeStr  = fmt12(dt.start) + ' – ' + fmt12(dt.end);
                const timeX    = AR ? cardX + cardW - stripeW - 6 : cardX + 6;
                ctx.fillText(_truncate(ctx, timeStr, textW), timeX, cardY + 22);
            }
            ctx.restore();
        });
    });

    // ── BOTTOM BAR ───────────────────────────────────────────────
    const botY = GRID_Y + HEADER_H + ROWS * CELL_H;
    ctx.fillStyle = C.surface;
    ctx.fillRect(0, botY, W, BOT_BAR);
    ctx.fillStyle = C.border;
    ctx.fillRect(0, botY, W, 1);

    ctx.save();
    ctx.font = '13px Cairo, sans-serif';
    ctx.fillStyle = C.textSec;
    ctx.textBaseline = 'middle';

    ctx.direction = 'rtl';
    ctx.textAlign = 'right';
    ctx.fillText(AR ? '⚡ توقيت — تطوير: سلطان الحجري' : '⚡ Tawqit — By Sultan Al-Hajri',
        AR ? W - 20 : W - 20, botY + BOT_BAR/2);

    ctx.direction = 'ltr';
    ctx.textAlign = 'left';
    ctx.fillStyle = C.accent;
    ctx.fillText(AR ? tasks.length + ' مهمة' : tasks.length + ' tasks', 20, botY + BOT_BAR/2);
    ctx.restore();

    // ── تحميل ────────────────────────────────────────────────────
    const link = document.createElement('a');
    link.download = (AR ? 'جدول_توقيت_' : 'Tawqit_') + now.toISOString().slice(0,10) + '.png';
    link.href = canvas.toDataURL('image/png', 1.0);
    link.click();
    if (btn) { btn.disabled = false; btn.textContent = '📸'; }
    showToast(AR ? '✅ تم تصدير الجدول' : '✅ Schedule exported', 'success');
}

// ── Canvas helpers ────────────────────────────────────────────
function _drawBorder(ctx, x, y, w, h, color) {
    ctx.strokeStyle = color;
    ctx.lineWidth   = 0.8;
    ctx.strokeRect(x + 0.5, y + 0.5, w - 1, h - 1);
}
function _roundRect(ctx, x, y, w, h, r) {
    if (typeof r === 'number') r = [r,r,r,r];
    const [tl,tr,br,bl] = r;
    ctx.beginPath();
    ctx.moveTo(x + tl, y);
    ctx.lineTo(x + w - tr, y);
    ctx.quadraticCurveTo(x+w, y, x+w, y+tr);
    ctx.lineTo(x + w, y + h - br);
    ctx.quadraticCurveTo(x+w, y+h, x+w-br, y+h);
    ctx.lineTo(x + bl, y + h);
    ctx.quadraticCurveTo(x, y+h, x, y+h-bl);
    ctx.lineTo(x, y + tl);
    ctx.quadraticCurveTo(x, y, x+tl, y);
    ctx.closePath();
}
function _truncate(ctx, text, maxW) {
    if (ctx.measureText(text).width <= maxW) return text;
    let t = text;
    while (t.length > 1 && ctx.measureText(t + '…').width > maxW) t = t.slice(0,-1);
    return t + '…';
}
function _hexAlpha(hex, alpha, fallback) {
    try {
        const r = parseInt(hex.slice(1,3),16);
        const g = parseInt(hex.slice(3,5),16);
        const b = parseInt(hex.slice(5,7),16);
        return `rgba(${r},${g},${b},${alpha})`;
    } catch(e) { return fallback || hex; }
}


// ─── Per-Day Time System ──────────────────────────────────────
const DAY_NAMES_AR = ['الأحد','الاثنين','الثلاثاء','الأربعاء','الخميس','الجمعة','السبت'];
const DAY_NAMES_EN = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
const DAY_COLORS   = ['#3b82f6','#8b5cf6','#10b981','#f59e0b','#ef4444','#06b6d4','#ec4899'];

// State: { dayIdx: { start:'08:00', end:'09:00' } }
let dayTimeMap = {};

function toggleDayTime(dayIdx, btn) {
    const key = String(parseInt(dayIdx)); // دائماً string key
    // micro animation
    btn.style.transition = 'transform 0.2s cubic-bezier(.34,1.56,.64,1)';
    btn.style.transform  = 'scale(0.88)';
    setTimeout(() => { btn.style.transform = ''; }, 200);
    const isActive = btn.classList.toggle('active');
    if (isActive) {
        const firstDay = Object.values(dayTimeMap)[0];
        dayTimeMap[key] = {
            start: firstDay ? firstDay.start : '08:00',
            end:   firstDay ? firstDay.end   : '09:00'
        };
    } else {
        delete dayTimeMap[key];
    }
    renderDayTimeRows();
    updateGcalSection();
    updateShortcutBtns();
}

// اختيار مجموعة أيام دفعة واحدة
function selectDays(indices) {
    const firstDay = Object.values(dayTimeMap)[0];
    const defStart = firstDay ? firstDay.start : '08:00';
    const defEnd   = firstDay ? firstDay.end   : '09:00';

    // أضف كل يوم في القائمة (بدون toggle — دائماً تفعيل)
    indices.forEach(i => {
        const key = String(i);
        dayTimeMap[key] = { start: dayTimeMap[key] ? dayTimeMap[key].start : defStart,
                            end:   dayTimeMap[key] ? dayTimeMap[key].end   : defEnd };
        const b = document.querySelector('.day-toggle-btn[data-day="' + i + '"]');
        if (b) b.classList.add('active');
    });

    renderDayTimeRows();
    updateGcalSection();
    updateShortcutBtns();
}

// مسح كل الأيام
function clearDays() {
    dayTimeMap = {};
    document.querySelectorAll('.day-toggle-btn').forEach(b => b.classList.remove('active'));
    updateShortcutBtns();
    renderDayTimeRows();
    updateGcalSection();
    updateShortcutBtns();
}

// تحديث ألوان أزرار الاختصار
function updateShortcutBtns() {
    const active = Object.keys(dayTimeMap).map(k => parseInt(k)).filter(n => !isNaN(n));
    const sets = {
        'sc-all':      [0,1,2,3,4,5,6],
        'sc-weekdays': [0,1,2,3,4],
        'sc-weekend':  [5,6],
        'sc-odd':      [0,2,4],
        'sc-even':     [1,3],
    };
    Object.entries(sets).forEach(([id, days]) => {
        const btn = document.getElementById(id);
        if (!btn) return;
        const matched = days.every(d => active.includes(d)) && days.length === active.length;
        btn.style.background    = matched ? 'var(--btn-primary-bg)' : '';
        btn.style.color         = matched ? '#fff' : '';
        btn.style.borderColor   = matched ? 'var(--btn-primary-bg)' : '';
    });
}

// ── Time Picker Helpers ────────────────────────────────────────
// تحليل "HH:MM" → { h24, h12, m, pm }
function parseTime(t) {
    const [h, m] = t.split(':').map(Number);
    return { h24: h, h12: h === 0 ? 12 : h > 12 ? h - 12 : h, m, pm: h >= 12 };
}
// بناء "HH:MM" من مكونات
function buildTime(h12, m, pm) {
    let h24 = h12 % 12;
    if (pm) h24 += 12;
    return `${String(h24).padStart(2,'0')}:${String(m).padStart(2,'0')}`;
}

// بناء widget picker لحقل واحد (start أو end)
function buildTimePicker(dayIdx, field, val24, color) {
    const p   = parseTime(val24);
    const AR  = currentLang === 'ar';
    const amL = AR ? 'ص' : 'AM';
    const pmL = AR ? 'م' : 'PM';
    const id  = `tp-${field}-${dayIdx}`;

    const wrap = document.createElement('div');
    wrap.className = 'tp-field';
    wrap.id = id;
    wrap.innerHTML = `
        <div class="tp-spin" id="${id}-h">
            <div class="tp-arrows">
                <button type="button" class="tp-arr" data-d="1" data-f="h">▲</button>
            </div>
            <div class="tp-val" id="${id}-hv">${p.h12}</div>
            <div class="tp-arrows">
                <button type="button" class="tp-arr" data-d="-1" data-f="h">▼</button>
            </div>
        </div>
        <div class="tp-divider">:</div>
        <div class="tp-spin" id="${id}-m">
            <div class="tp-arrows">
                <button type="button" class="tp-arr" data-d="1" data-f="m">▲</button>
            </div>
            <div class="tp-val" id="${id}-mv">${String(p.m).padStart(2,'0')}</div>
            <div class="tp-arrows">
                <button type="button" class="tp-arr" data-d="-1" data-f="m">▼</button>
            </div>
        </div>
        <div class="tp-ampm">
            <button type="button" class="tp-ampm-btn ${!p.pm?'active':''}" data-pm="0">${amL}</button>
            <button type="button" class="tp-ampm-btn ${p.pm?'active':''}"  data-pm="1">${pmL}</button>
        </div>`;

    // ── تخزين الحالة على العنصر
    wrap._state = { h12: p.h12, m: p.m, pm: p.pm };

    function saveAndUpdate() {
        const s      = wrap._state;
        const key    = String(parseInt(dayIdx));
        const newVal = buildTime(s.h12, s.m, s.pm);
        if (dayTimeMap[key]) dayTimeMap[key][field] = newVal;
        wrap.dataset.val = newVal;

        // ── تحقق فوري: البداية قبل النهاية
        validateDayTime(key);
    }

    // أسهم الساعة والدقيقة — ضغطة واحدة = 1، ضغط مستمر > 0.4ث = يتسارع
    wrap.querySelectorAll('.tp-arr').forEach(btn => {
        let pressTimer  = null;
        let repeatTimer = null;
        let speed       = 120; // ms بين كل خطوة

        function step() {
            const d = parseInt(btn.dataset.d);
            const f = btn.dataset.f;
            const s = wrap._state;
            if (f === 'h') {
                s.h12 = ((s.h12 - 1 + d + 12) % 12) + 1;
                wrap.querySelector('#' + id + '-hv').textContent = s.h12;
            } else {
                s.m = ((s.m + d) % 60 + 60) % 60;
                wrap.querySelector('#' + id + '-mv').textContent = String(s.m).padStart(2,'0');
            }
            saveAndUpdate();
        }

        function startRepeat() {
            step();
            repeatTimer = setInterval(step, speed);
        }

        let longPressed = false;

        btn.addEventListener('pointerdown', e => {
            e.preventDefault();
            e.stopPropagation();
            longPressed = false;
            btn.setPointerCapture(e.pointerId);
            // ضغطة قصيرة = خطوة واحدة فوراً
            step();
            // ضغط مستمر بعد 400ms = تكرار
            pressTimer = setTimeout(() => {
                longPressed = true;
                repeatTimer = setInterval(step, speed);
            }, 400);
        });

        btn.addEventListener('pointerup', e => {
            e.stopPropagation();
            clearTimeout(pressTimer);
            clearInterval(repeatTimer);
            pressTimer = null; repeatTimer = null;
        });

        btn.addEventListener('pointercancel', e => {
            clearTimeout(pressTimer);
            clearInterval(repeatTimer);
            pressTimer = null; repeatTimer = null;
        });

        btn.addEventListener('pointerleave', e => {
            clearTimeout(pressTimer);
            clearInterval(repeatTimer);
            pressTimer = null; repeatTimer = null;
        });

        // منع click من تشغيل step() ثانية
        btn.addEventListener('click', e => { e.preventDefault(); e.stopPropagation(); });
    });

    // أزرار ص/م
    wrap.querySelectorAll('.tp-ampm-btn').forEach(btn => {
        btn.addEventListener('click', e => {
            e.stopPropagation();
            wrap._state.pm = btn.dataset.pm === '1';
            wrap.querySelectorAll('.tp-ampm-btn').forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            saveAndUpdate();
        });
    });

    return wrap;
}

// ── التحقق من منطقية الوقت لكل يوم ──────────────────────────
function validateDayTime(key) {
    const t = dayTimeMap[key];
    if (!t || !t.start || !t.end) return true;

    const [sH, sM] = t.start.split(':').map(Number);
    const [eH, eM] = t.end.split(':').map(Number);
    const startMin = sH * 60 + sM;
    const endMin   = eH * 60 + eM;
    const isValid  = endMin > startMin;

    // لوّن حقلَي الوقت لهذا اليوم
    const dayIdx = parseInt(key);
    const row = document.querySelector(`.day-time-row[data-day="${dayIdx}"]`);
    if (!row) return isValid;

    const endField = row.querySelector('#tp-end-' + dayIdx) || row.querySelectorAll('.tp-field')[1];
    const startField = row.querySelector('#tp-start-' + dayIdx) || row.querySelectorAll('.tp-field')[0];

    if (!isValid) {
        // احمر
        if (endField)   endField.style.outline   = '2px solid #ef4444';
        if (startField) startField.style.outline = '2px solid #ef4444';

        // أضف رسالة تحت الصف إذا لم تكن موجودة
        let errMsg = row.querySelector('.time-err-msg');
        if (!errMsg) {
            errMsg = document.createElement('div');
            errMsg.className = 'time-err-msg';
            errMsg.style.cssText = 'font-size:10px;color:#ef4444;font-weight:700;padding:3px 4px 0;width:100%;text-align:center;animation:fadeIn .2s;';
            row.appendChild(errMsg);
        }
        const AR = currentLang === 'ar';
        const [esH, esM] = t.start.split(':').map(Number);
        const [eeH, eeM] = t.end.split(':').map(Number);
        const startStr = fmt12(t.start);
        const endStr   = fmt12(t.end);
        errMsg.textContent = AR
            ? `⚠️ وقت النهاية (${endStr}) يجب أن يكون بعد البداية (${startStr})`
            : `⚠️ End time (${endStr}) must be after start (${startStr})`;
    } else {
        // أزل الأخطاء
        if (endField)   endField.style.outline   = '';
        if (startField) startField.style.outline = '';
        const errMsg = row.querySelector('.time-err-msg');
        if (errMsg) errMsg.remove();
    }
    return isValid;
}

// تحقق من كل الأيام — تُرجع true إذا كلها صحيحة
function validateAllDayTimes() {
    let allValid = true;
    Object.keys(dayTimeMap).forEach(key => {
        if (!validateDayTime(key)) allValid = false;
    });
    return allValid;
}

function renderDayTimeRows() {
    const container = document.getElementById('dayTimeRows');
    const color    = document.getElementById('taskColor').value || '#3b82f6';
    const dayNames = currentLang === 'ar' ? DAY_NAMES_AR : DAY_NAMES_EN;
    container.innerHTML = '';

    const sorted = Object.keys(dayTimeMap).map(Number).sort((a,b) => a - b);

    sorted.forEach(dayIdx => {
        const t      = dayTimeMap[dayIdx];
        const copyTx = translations[currentLang].copyAll;
        const fromTo = currentLang === 'ar' ? 'من' : 'From';
        const toTx   = currentLang === 'ar' ? 'إلى' : 'To';

        const row = document.createElement('div');
        row.className   = 'day-time-row visible';
        row.dataset.day = dayIdx;

        // نبني الـ row بـ JS خالص — لا innerHTML للـ pickers
        const dot = document.createElement('div');
        dot.className = 'day-time-dot';
        dot.style.background = color;

        const lbl = document.createElement('div');
        lbl.className = 'day-time-label';
        lbl.textContent = dayNames[dayIdx];

        const inputs = document.createElement('div');
        inputs.className = 'day-time-inputs';

        const startPicker = buildTimePicker(dayIdx, 'start', t.start, color);
        const sep  = document.createElement('span');
        sep.className   = 'day-time-sep';
        sep.textContent = '←';
        const endPicker = buildTimePicker(dayIdx, 'end', t.end, color);

        inputs.appendChild(startPicker);
        inputs.appendChild(sep);
        inputs.appendChild(endPicker);

        const copyBtn = document.createElement('button');
        copyBtn.type = 'button';
        copyBtn.className   = 'copy-time-btn';
        copyBtn.textContent = copyTx;
        copyBtn.onclick = () => copyTimeToAll(dayIdx);

        row.appendChild(dot);
        row.appendChild(lbl);
        row.appendChild(inputs);
        row.appendChild(copyBtn);
        // stagger entrance
        const rowIdx = container.children.length;
        row.style.animationDelay = (rowIdx * 60) + 'ms';
        container.appendChild(row);
    });

    if (sorted.length === 0) {
        const msg = currentLang === 'ar'
            translations[currentLang].pickDayHint;
        container.innerHTML = `<p style="font-size:11px;color:var(--text-secondary);text-align:center;padding:10px 8px;">${msg}</p>`;
    }
}

function updateTimeLabel(labelId, val24) { /* legacy — no-op */ }

function updateDayTime(dayIdx, field, value) {
    const key = String(parseInt(dayIdx));
    if (dayTimeMap[key]) dayTimeMap[key][field] = value;
}

function copyTimeToAll(fromDay) {
    const key = String(parseInt(fromDay));
    const t = dayTimeMap[key];
    if (!t) return;
    Object.keys(dayTimeMap).forEach(d => {
        dayTimeMap[d] = { start: t.start, end: t.end };
    });
    renderDayTimeRows();
    const msg = translations[currentLang].timeCopied;
    showToast(msg, 'success');
}

function updateGcalSection() {
    const title = document.getElementById('taskTitle').value.trim();
    const section = document.getElementById('gcalAddSection');
    if (section) {
        section.style.display = (title && Object.keys(dayTimeMap).length > 0) ? 'block' : 'none';
    }
}

// تحديث ألوان النقاط عند تغيير اللون
document.getElementById('taskColor').addEventListener('input', function() {
    document.querySelectorAll('.day-time-dot').forEach(d => d.style.background = this.value);
});

document.getElementById('taskTitle').addEventListener('input', updateGcalSection);

// ─── Keyboard shortcuts ───────────────────────────────────────
document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
        hideModal();
        closeTasksPanel();
    }
    if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
        if (document.getElementById('taskModal').style.display === 'flex') saveTask();
    }
});

// ─── Check session on load ────────────────────────────────────
(async function init() {
    const r = await fetch(API_URL + '?action=whoami');
    const data = await r.json();
    if (data.logged_in) {
        initUserSession(data.user);
    } else {
        document.getElementById('authScreen').classList.add('visible');
    }
})();

// ─── Enter key on auth inputs ─────────────────────────────────
document.getElementById('loginPass').addEventListener('keydown', e => { if(e.key==='Enter') doLogin(); });
document.getElementById('loginInput').addEventListener('keydown', e => { if(e.key==='Enter') doLogin(); });
document.getElementById('regPass').addEventListener('keydown', e => { if(e.key==='Enter') doRegister(); });
</script>
</body>
</html>
