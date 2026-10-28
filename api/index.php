<?php
require_once 'config.php';
require_once 'webpush.php';

// ── Analytics event tracking (埋点) ──
define('TRACK_ALLOWED_EVENTS', [
    'register', 'login', 'add_behavior', 'add_gift', 'redeem',
    'view_poster', 'share_poster', 'create_invite', 'join_family',
    'open_family', 'view_seo_article', 'first_session', 'name_child',
    'growth_add', 'achieve_cert', 'share_wechat', 'share_whatsapp', 'share_pinterest',
    'share_facebook', 'share_x', 'share_email',
    'v2_view', 'add_wish', 'complete_wish', 'add_checkin', 'set_focus', 'growth_indicator_add',
    'push_subscription',
    // 补齐前端实际在打、但此前被后端静默拒绝（400 Invalid event）的事件
    'onboarding_dismiss', 'open_help', 'quick_add_behavior', 'wish_achieved', 'wish_celebrate',
    'push_invite_accept', 'push_invite_dismiss', 'register_with_invite', 'view_landing',
    // 孩子端（kid 页）行为埋点：用来回答「娃会不会自己打开页面」（决定是否做 v2 语音）
    'kid_page_open', 'kid_checkin', 'kid_redeem'
]);

// ── V2 全人版：8 大素养维度（与 behaviors.dimension / wishes.category 共用） ──
define('V2_CATEGORIES', ['self_drive', 'money', 'empathy', 'relationship', 'planning', 'resilience', 'health', 'aesthetics']);
define('V2_EFFORT_TYPES', ['experience', 'persistence', 'challenge']);

header('Content-Type: application/json; charset=utf-8');

$allowedOrigin = getenv('ALLOWED_ORIGIN') ?: '';
if ($allowedOrigin) {
    header('Access-Control-Allow-Origin: ' . $allowedOrigin);
} else {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $requestScheme = $_SERVER['REQUEST_SCHEME'] ?? 'http';
    $requestHost = $_SERVER['HTTP_HOST'] ?? '';
    $sameOrigin = $requestScheme . '://' . $requestHost;
    if ($origin && $origin === $sameOrigin) {
        header('Access-Control-Allow-Origin: ' . $origin);
    }
    // No wildcard fallback — strict origin policy
}
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ── 响应捕获（bootstrap 聚合接口专用）──────────────────────────────
// Hostinger 共享库对「每小时新建连接数」有上限（max_connections_per_hour=500），
// 而每个 HTTP 请求都会新建一条 PDO 连接、没有池化。首屏原本要打 9-10 个接口，
// 于是 40-60 次页面加载就打满配额，之后全站返回 500。
// 这里让 sendJson 支持「捕获模式」：不输出、不 exit，只记下第一个响应，
// 使 handleBootstrap 能在同一条连接里串起多个既有 handler，
// 首屏连接数 9-10 → 1。正常模式下行为完全不变（仍是输出 + exit）。
$GLOBALS['SR_CAPTURE_MODE'] = false;
$GLOBALS['SR_CAPTURED'] = null;

// 捕获模式下跑一个 handler，返回其响应体；非 200 或抛错则返回 null
function srCapture(callable $fn) {
    $GLOBALS['SR_CAPTURE_MODE'] = true;
    $GLOBALS['SR_CAPTURED'] = null;
    try {
        $fn();
    } catch (Throwable $e) {
        error_log('[StarRewards bootstrap] captured handler failed: ' . $e->getMessage());
    }
    $GLOBALS['SR_CAPTURE_MODE'] = false;
    $res = $GLOBALS['SR_CAPTURED'];
    $GLOBALS['SR_CAPTURED'] = null;
    return ($res !== null && (int)$res['code'] === 200) ? $res['data'] : null;
}

function sendJson($data, $code = 200) {
    if ($GLOBALS['SR_CAPTURE_MODE']) {
        // 先到先得：handler 里 sendError 之后可能还有兜底语句，忽略后续响应
        if ($GLOBALS['SR_CAPTURED'] === null) {
            $GLOBALS['SR_CAPTURED'] = ['code' => $code, 'data' => $data];
        }
        return;
    }
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function sendError($message, $code = 400, $logDetail = null) {
    if ($logDetail !== null) {
        error_log('[StarRewards API Error] ' . $message . ' | Detail: ' . $logDetail);
    }
    sendJson(['error' => $message], $code);
}

function base64url_encode($data) {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64url_decode($data) {
    return base64_decode(strtr($data, '-_', '+/'));
}

// $ttl 秒；$extra 附加 claims（孩子端用 kid:1 + profile_id + kid_token_version）。
// 现有调用点全部走默认 TOKEN_TTL，行为不变。
function generateToken($userId, $email, $ttl = null, $extra = []) {
    $header = ['alg' => 'HS256', 'typ' => 'JWT'];
    $payload = [
        'user_id' => (int)$userId,
        'email' => $email,
        'iat' => time(),
        'exp' => time() + (is_null($ttl) ? TOKEN_TTL : (int)$ttl)
    ];
    if (is_array($extra) && $extra) {
        $payload = array_merge($payload, $extra);
    }
    $headerEncoded = base64url_encode(json_encode($header));
    $payloadEncoded = base64url_encode(json_encode($payload));
    $signature = base64url_encode(hash_hmac('sha256', "$headerEncoded.$payloadEncoded", TOKEN_SECRET, true));
    return "$headerEncoded.$payloadEncoded.$signature";
}

function verifyToken($token) {
    if (empty($token)) return null;
    $parts = explode('.', $token);
    if (count($parts) !== 3) return null;
    list($headerEncoded, $payloadEncoded, $signatureProvided) = $parts;

    $expectedSignature = base64url_encode(hash_hmac('sha256', "$headerEncoded.$payloadEncoded", TOKEN_SECRET, true));
    if (!hash_equals($expectedSignature, $signatureProvided)) {
        return null;
    }

    $payload = json_decode(base64url_decode($payloadEncoded), true);
    if (!is_array($payload)) return null;

    if (isset($payload['exp']) && $payload['exp'] < time()) {
        return null;
    }
    // 只校 user_id：孩子端 token 刻意不带家长 email（PII 最小化），
    // 且全站没有任何地方读 payload['email']，放宽后行为不变。
    if (!isset($payload['user_id'])) {
        return null;
    }
    return $payload;
}

// ── 孩子端（kid token）辅助 ──
// 孩子会话 = 独立低权限凭证，不是家长 session 的拷贝（见 discussion.md 11.7）。
// 白名单之外的 action 一律 403，娃连家长设置、月报、成员管理都碰不到。
define('KID_TOKEN_TTL', 10 * 365 * 24 * 3600); // 实质不过期，失效靠家长主动作废旧票
define('PARENT_TOKEN_TTL_LONG', 30 * 24 * 3600); // 家长「记住我」：一个月翻一次月报，别死在登录页
function kidAllowedActions() {
    return ['redeem_kid_link', 'kid_status', 'kid_checkin', 'kid_redeem', 'kid_say', 'kid_add'];
}
function kidTokenVersion($pdo, $userId) {
    $stmt = $pdo->prepare('SELECT kid_token_version FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ? (int)$row['kid_token_version'] : null;
}
// 解析 kid token 并作废旧票校验；返回 ['user_id'=>..,'profile_id'=>..]
// 2026-10-06 起：大花页是「所有人的首页」，家长用自己的登录 token 也进来按花，
// 所以这里除 kid token 外也放行家长 token —— 但只能操作自己家庭的数据（family_id 由
// token 里的 user_id 反查），权限并不比家长在 index.html 上多一分。
// kid 白名单之外的 action 仍然 403：那条限制只针对 kid token（见 dispatch 顶部），
// 家长走 getUserId 常规路径，不受影响。
function requireKid($pdo, $data = []) {
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $authHeader = '';
    foreach ($headers as $key => $value) {
        if (strcasecmp($key, 'Authorization') === 0) { $authHeader = $value; break; }
    }
    if (strpos($authHeader, 'Bearer ') !== 0) sendError('Unauthorized', 401);
    $payload = verifyToken(substr($authHeader, 7));
    if (!$payload) sendError('Invalid or expired token', 401);

    $userId = (int)($payload['user_id'] ?? 0);
    if ($userId <= 0) sendError('Not a kid token', 403);

    if (empty($payload['kid'])) {
        // 家长本人：档案按「当前选中的孩子」解析，多孩家庭跟家长端看到的一致
        $familyId = getFamilyIdOfUser($pdo, $userId);
        if (!$familyId) sendError('Family not found', 403);
        $profileId = resolveProfileId($pdo, $familyId, $userId, is_array($data) ? $data : []);
        if (!$profileId) sendError('Profile not found', 404);
        return [
            'user_id' => $userId,
            'profile_id' => (int)$profileId,
            'family_id' => (int)$familyId,
            'kid_token_version' => null,
            'as_parent' => true,
        ];
    }

    $ver = kidTokenVersion($pdo, $userId);
    if ($ver === null) sendError('Account not found', 403);
    // 家长点「重新生成链接」→ version+1 → 旧平板当场失效
    if ((int)$payload['kid_token_version'] !== $ver) sendError('This device has been reset. Please ask a grown-up to re-open the link.', 403);

    $profileId = (int)$payload['profile_id'];
    $stmt = $pdo->prepare('SELECT id, family_id FROM profiles WHERE id = ? AND user_id = ? LIMIT 1');
    $stmt->execute([$profileId, $userId]);
    $profile = $stmt->fetch();
    if (!$profile) sendError('Profile not found', 404);
    return ['user_id' => $userId, 'profile_id' => $profileId, 'family_id' => (int)$profile['family_id'], 'kid_token_version' => $ver, 'as_parent' => false];
}

function getRequestData() {
    $raw = file_get_contents('php://input');
    if (!$raw) return [];
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

// Resolve the real client IP, accounting for CDN/reverse-proxy headers.
// Hostinger fronts requests with Cloudflare, so REMOTE_ADDR is the edge IP,
// not the visitor — keying rate limits on it would penalize everyone behind
// the same edge. Prefer the forwarded client IP when present.
function getClientIp() {
    $candidates = [
        $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '',
        $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '',
        $_SERVER['HTTP_X_REAL_IP'] ?? '',
        $_SERVER['REMOTE_ADDR'] ?? ''
    ];
    foreach ($candidates as $c) {
        $c = trim($c);
        if ($c === '') continue;
        if (strpos($c, ',') !== false) {
            $c = trim(explode(',', $c)[0]);
        }
        if (filter_var($c, FILTER_VALIDATE_IP)) {
            return $c;
        }
    }
    return 'unknown';
}

// Simple file-based rate limiter
function rateLimit($action, $maxAttempts, $windowSeconds) {
    $ip = getClientIp();
    $key = $action . '_' . $ip;
    $dir = sys_get_temp_dir() . '/star_ratelimit';
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    $file = $dir . '/' . md5($key) . '.json';

    $now = time();
    $data = ['attempts' => [], 'blocked_until' => 0];

    if (file_exists($file)) {
        $content = @file_get_contents($file);
        if ($content) {
            $data = json_decode($content, true) ?: $data;
        }
    }

    // Clean old attempts
    $data['attempts'] = array_filter($data['attempts'], function($ts) use ($now, $windowSeconds) {
        return $ts > ($now - $windowSeconds);
    });

    // Check if blocked
    if ($data['blocked_until'] > $now) {
        sendError('Too many requests. Please try again later.', 429);
    }

    if (count($data['attempts']) >= $maxAttempts) {
        $data['blocked_until'] = $now + $windowSeconds;
        @file_put_contents($file, json_encode($data), LOCK_EX);
        sendError('Too many requests. Please try again in ' . $windowSeconds . ' seconds.', 429);
    }

    $data['attempts'][] = $now;
    @file_put_contents($file, json_encode($data), LOCK_EX);
}

function getUserId() {
    $headers = getallheaders();
    if (!$headers) $headers = [];
    $authHeader = '';
    foreach ($headers as $key => $value) {
        if (strcasecmp($key, 'Authorization') === 0) {
            $authHeader = $value;
            break;
        }
    }
    if (empty($authHeader)) {
        sendError('Unauthorized', 401);
    }
    if (strpos($authHeader, 'Bearer ') !== 0) {
        sendError('Invalid authorization format', 401);
    }
    $token = substr($authHeader, 7);
    $payload = verifyToken($token);
    if (!$payload) {
        sendError('Invalid or expired token', 401);
    }
    return (int)$payload['user_id'];
}

// ── Multi-child profile helpers ──
function getSelectedProfileId($pdo, $userId) {
    $stmt = $pdo->prepare('SELECT selected_profile_id FROM user_configs WHERE user_id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return ($row && $row['selected_profile_id']) ? (int)$row['selected_profile_id'] : null;
}

function firstProfileId($pdo, $userId) {
    $stmt = $pdo->prepare('SELECT id FROM profiles WHERE user_id = ? ORDER BY id ASC LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ? (int)$row['id'] : null;
}

function profileBelongsToUser($pdo, $userId, $profileId) {
    $stmt = $pdo->prepare('SELECT id FROM profiles WHERE id = ? AND user_id = ?');
    $stmt->execute([$profileId, $userId]);
    return (bool)$stmt->fetch();
}

// Resolve which child profile a request targets (family-scoped): explicit profile_id (if in family) → selected → first in family
function resolveProfileId($pdo, $familyId, $userId, $data) {
    $pid = isset($data['profile_id']) ? (int)$data['profile_id'] : 0;
    // 显式传了 profile_id 但不属于当前家庭 → 直接 404（不再静默回退，避免掩盖前端记错孩子的 bug）
    if ($pid > 0 && !profileBelongsToFamily($pdo, $familyId, $pid)) {
        sendError('Profile not found', 404);
    }
    if ($pid > 0) return $pid;
    $sel = getSelectedProfileId($pdo, $userId);
    if ($sel && profileBelongsToFamily($pdo, $familyId, $sel)) return $sel;
    $stmt = $pdo->prepare('SELECT id FROM profiles WHERE family_id = ? ORDER BY id ASC LIMIT 1');
    $stmt->execute([$familyId]);
    $row = $stmt->fetch();
    return $row ? (int)$row['id'] : null;
}

// ── Family sharing helpers ──
define('FAMILY_MAX_MEMBERS', 5);

function getFamilyIdOfUser($pdo, $userId) {
    $stmt = $pdo->prepare('SELECT family_id FROM family_members WHERE user_id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ? (int)$row['family_id'] : null;
}

function requireFamilyMember($pdo, $userId) {
    // 请求内缓存：bootstrap 聚合会在同一请求里串起 8-9 个 handler，
    // 每个都校验一次家庭归属；缓存后查询数从 9 次降到 1 次。
    // static 变量在每个 PHP 请求开始时重置，不存在跨请求串号风险。
    static $familyCache = [];
    if (isset($familyCache[$userId])) return $familyCache[$userId];
    $fid = getFamilyIdOfUser($pdo, $userId);
    if (!$fid) sendError('You are not in a family', 403);
    return $familyCache[$userId] = $fid;
}

function profileBelongsToFamily($pdo, $familyId, $profileId) {
    $stmt = $pdo->prepare('SELECT id FROM profiles WHERE id = ? AND family_id = ?');
    $stmt->execute([$profileId, $familyId]);
    return (bool)$stmt->fetch();
}

function generateInviteCode($pdo) {
    $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ'; // unambiguous: no 0/O/1/I/L
    $len = strlen($alphabet);
    for ($i = 0; $i < 50; $i++) {
        $code = '';
        for ($j = 0; $j < 6; $j++) $code .= $alphabet[random_int(0, $len - 1)];
        $stmt = $pdo->prepare('SELECT 1 FROM families WHERE invite_code = ?');
        $stmt->execute([$code]);
        if (!$stmt->fetch()) return $code;
    }
    sendError('Failed to generate invite code', 500);
}

function getFamilyInfo($pdo, $familyId, $userId) {
    $stmt = $pdo->prepare('SELECT id, name, invite_code, invite_expires_at, created_at FROM families WHERE id = ?');
    $stmt->execute([$familyId]);
    $family = $stmt->fetch();
    if (!$family) return null;
    $stmt = $pdo->prepare('SELECT user_id, role, display_name, joined_at FROM family_members WHERE family_id = ? ORDER BY joined_at ASC');
    $stmt->execute([$familyId]);
    $members = $stmt->fetchAll();
    foreach ($members as &$m) {
        $m['is_self'] = ((int)$m['user_id'] === (int)$userId);
    }
    $family['member_count'] = count($members);
    $family['max_members'] = FAMILY_MAX_MEMBERS;
    // 把 invite_link 一并放进 family 对象，前端统一从 currentFamily.family.invite_link 读取
    $family['invite_link'] = SITE_BASE_URL . '/?invite=' . $family['invite_code'];
    return [
        'family' => $family,
        'members' => $members,
        'invite_link' => $family['invite_link']
    ];
}

function validateEmail($email) {
    $email = trim($email);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
    if (strlen($email) > 255) return false;
    return $email;
}

function validatePassword($password) {
    $len = strlen($password);
    return $len >= 6 && $len <= 255;
}

try {
    $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=utf8mb4";
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false
    ]);
} catch (PDOException $e) {
    sendError('Service unavailable', 500, 'DB connection failed: ' . $e->getMessage());
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$data = getRequestData();

// ── 权限分叉（孩子端白名单）──
// 带 kid:1 的 token 只能打 kid_* / redeem_kid_link 这几个 action，其余一律 403。
// 只读 token 前缀即可，不做完整鉴权，避免把「验签失败」变成 401 覆盖掉真正的 403。
if ($action !== '' && !in_array($action, kidAllowedActions(), true)) {
    $khdr = function_exists('getallheaders') ? getallheaders() : [];
    foreach ($khdr as $k => $v) {
        if (strcasecmp($k, 'Authorization') !== 0) continue;
        if (strpos((string)$v, 'Bearer ') !== 0) break;
        $p = verifyToken(substr((string)$v, 7));
        if ($p && !empty($p['kid'])) {
            sendError('Kid accounts can only access the kid page', 403);
        }
        break;
    }
}

switch ($action) {
    // ── 孩子端一次性长链接（见 discussion.md 11.9）──
    case 'setup_kid_link':
        handleSetupKidLink($pdo, $data);
        break;
    case 'redeem_kid_link':
        handleRedeemKidLink($pdo, $data);
        break;
    // ── 孩子端低权限三接口 ──
    case 'kid_status':
        handleKidStatus($pdo, $data);
        break;
    case 'kid_checkin':
        handleKidCheckin($pdo, $data);
        break;
    case 'kid_redeem':
        handleKidRedeem($pdo, $data);
        break;
    case 'kid_say':
        handleKidSay($pdo, $data);
        break;
    case 'kid_add':
        handleKidAdd($pdo, $data);
        break;
    // ── 家长端月报（v1 的桥）──
    case 'monthly_report':
        handleMonthlyReport($pdo, $data);
        break;
    case 'bootstrap':
        handleBootstrap($pdo, $data);
        break;
    case 'register':
        handleRegister($pdo, $data);
        break;
    case 'login':
        handleLogin($pdo, $data);
        break;
    case 'forgot_password':
        handleForgotPassword($pdo, $data);
        break;
    case 'reset_password':
        handleResetPassword($pdo, $data);
        break;
    case 'verify_email':
        handleVerifyEmail($pdo, $data);
        break;
    case 'resend_verification':
        handleResendVerification($pdo, $data);
        break;
    case 'logout':
        handleLogout();
        break;
    case 'delete_account':
        handleDeleteAccount($pdo, $data);
        break;
    case 'delete_family':
        handleDeleteFamily($pdo, $data);
        break;
    case 'refreshToken':
        handleRefreshToken();
        break;
    case 'getProfile':
        handleGetProfile($pdo);
        break;
    case 'getProfiles':
        handleGetProfiles($pdo);
        break;
    case 'addProfile':
        handleAddProfile($pdo, $data);
        break;
    case 'updateProfile':
        handleUpdateProfile($pdo, $data);
        break;
    case 'deleteProfile':
        handleDeleteProfile($pdo, $data);
        break;
    case 'setSelectedProfile':
        handleSetSelectedProfile($pdo, $data);
        break;
    case 'getBehaviors':
        handleGetBehaviors($pdo, $data);
        break;
    case 'addBehavior':
        handleAddBehavior($pdo, $data);
        break;
    case 'getGifts':
        handleGetGifts($pdo, $data);
        break;
    case 'addGift':
        handleAddGift($pdo, $data);
        break;
    case 'redeemGift':
        handleRedeemGift($pdo, $data);
        break;
    case 'getRedeemedGifts':
        handleGetRedeemedGifts($pdo, $data);
        break;
    case 'updateTheme':
        handleUpdateTheme($pdo, $data);
        break;
    case 'getUserConfig':
        handleGetUserConfig($pdo);
        break;
    case 'getStats':
        handleGetStats($pdo);
        break;
    case 'canViewStats':
        handleCanViewStats($pdo);
        break;
    case 'deleteBehavior':
        handleDeleteBehavior($pdo, $data);
        break;
    case 'deleteGift':
        handleDeleteGift($pdo, $data);
        break;
    case 'fetchProductInfo':
        handleFetchProductInfo($pdo, $data);
        break;
    case 'getFamily':
        handleGetFamily($pdo);
        break;
    case 'inviteMember':
        handleInviteMember($pdo, $data);
        break;
    case 'joinFamily':
        handleJoinFamily($pdo, $data);
        break;
    case 'removeMember':
        handleRemoveMember($pdo, $data);
        break;
    case 'leaveFamily':
        handleLeaveFamily($pdo, $data);
        break;
    case 'updateMemberName':
        handleUpdateMemberName($pdo, $data);
        break;
    case 'track':
        handleTrackEvent($pdo, $data);
        break;
    case 'get_growth_extras':
        handleGetGrowthExtras($pdo, $data);
        break;
    case 'add_milestone':
        handleAddMilestone($pdo, $data);
        break;
    case 'add_growth_note':
        handleAddGrowthNote($pdo, $data);
        break;
    case 'add_child_voice':
        handleAddChildVoice($pdo, $data);
        break;
    // ── V2 全人版愿望清单体系 ──
    case 'get_v2_overview':
        handleGetV2Overview($pdo, $data);
        break;
    case 'add_wish':
        handleAddWish($pdo, $data);
        break;
    case 'update_wish':
        handleUpdateWish($pdo, $data);
        break;
    case 'delete_wish':
        handleDeleteWish($pdo, $data);
        break;
    case 'complete_wish':
        handleCompleteWish($pdo, $data);
        break;
    case 'add_checkin':
        handleAddCheckin($pdo, $data);
        break;
    case 'get_checkins':
        handleGetCheckins($pdo, $data);
        break;
    case 'set_monthly_focus':
        handleSetMonthlyFocus($pdo, $data);
        break;
    case 'add_growth_indicator':
        handleAddGrowthIndicator($pdo, $data);
        break;
    case 'get_badges':
        handleGetBadges($pdo, $data);
        break;
    case 'save_push_subscription':
        handleSavePushSubscription($pdo, $data);
        break;
    case 'send_daily_reminder':
        handleSendDailyReminder($pdo, $data);
        break;
    case 'send_all_daily_reminders':
        handleSendAllDailyReminders($pdo, $data);
        break;
    default:
        sendError('Invalid action', 400);
}

function handleRegister($pdo, $data) {
    rateLimit('register', 5, 60); // 5 attempts per 60 seconds
    $email = validateEmail($data['email'] ?? '');
    $password = $data['password'] ?? '';
    $inviteCode = strtoupper(trim($data['family_code'] ?? ($data['invite'] ?? '')));
    $consent = !empty($data['consent']); // 监护人同意（儿童类产品合规必需）

    if (!$email) sendError('Invalid email format', 400);
    if (!validatePassword($password)) sendError('Password must be 6-255 characters', 400);
    if ($inviteCode !== '' && !preg_match('/^[0-9A-Z]{6}$/', $inviteCode)) sendError('Invalid invite code (6 characters)', 400);
    if (!$consent) sendError('Parental consent required', 400);

    try {
        $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            sendError('Email already registered', 409);
        }

        $passwordHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
        $stmt = $pdo->prepare('INSERT INTO users (email, password_hash, consented_at) VALUES (?, ?, NOW())');
        $stmt->execute([$email, $passwordHash]);
        $userId = (int)$pdo->lastInsertId();

        // 邮箱验证：新注册默认未验证，签发一次性验证令牌并发验证邮件（软验证：仍可正常进入 App）
        $verifyToken = bin2hex(random_bytes(32));
        $verifyHash = hash('sha256', $verifyToken);
        $stmt = $pdo->prepare('UPDATE users SET verify_token_hash = ?, verify_expires = DATE_ADD(NOW(), INTERVAL 48 HOUR) WHERE id = ?');
        $stmt->execute([$verifyHash, $userId]);
        sendVerificationEmail($email, $verifyToken);

        $pdo->beginTransaction();
        $local = explode('@', $email)[0];
        if ($inviteCode !== '') {
            // 注册即加入邀请的家庭（不创建 solo 家庭）
            $stmt = $pdo->prepare('SELECT id, invite_expires_at FROM families WHERE invite_code = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$inviteCode]);
            $family = $stmt->fetch();
            if (!$family) sendError('Invite code not found', 404);
            if ($family['invite_expires_at'] && strtotime($family['invite_expires_at']) < time()) sendError('Invite code expired', 410);
            $familyId = (int)$family['id'];
            $stmt = $pdo->prepare('SELECT COUNT(*) AS cnt FROM family_members WHERE family_id = ?');
            $stmt->execute([$familyId]);
            if ((int)$stmt->fetch()['cnt'] >= FAMILY_MAX_MEMBERS) sendError('Family is full (max ' . FAMILY_MAX_MEMBERS . ')', 403);
            $stmt = $pdo->prepare('INSERT INTO family_members (family_id, user_id, role, display_name) VALUES (?, ?, "member", ?)');
            $stmt->execute([$familyId, $userId, $local]);

            // 邀请激励：邀请人（家庭 owner）获「好友之星」徽章 +20 分（INSERT IGNORE 保证每用户首次）
            $stmt = $pdo->prepare('SELECT user_id FROM family_members WHERE family_id = ? AND role = \'owner\' LIMIT 1');
            $stmt->execute([$familyId]);
            $ownerRow = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($ownerRow && (int)$ownerRow['user_id'] !== $userId) {
                $ownerUserId = (int)$ownerRow['user_id'];
                $stmt = $pdo->prepare('SELECT id FROM profiles WHERE user_id = ? ORDER BY id ASC LIMIT 1');
                $stmt->execute([$ownerUserId]);
                $ownerProfile = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($ownerProfile) {
                    $ownerProfileId = (int)$ownerProfile['id'];
                    $stmt = $pdo->prepare('INSERT IGNORE INTO user_badges (family_id, profile_id, user_id, badge_code) VALUES (?, ?, ?, \'invite_friend\')');
                    $stmt->execute([$familyId, $ownerProfileId, $ownerUserId]);
                    if ($stmt->rowCount() > 0) {
                        $stmt = $pdo->prepare('UPDATE profiles SET current_points = current_points + 20, total_points = total_points + 20 WHERE id = ?');
                        $stmt->execute([$ownerProfileId]);
                    }
                }
            }
            // 邀请欢迎：被邀请人也拿「家庭新成员」徽章（荣誉，不加分，避免污染积分体系）
            // 标记新用户通过 invite 加入，home 页 hint 提示；徽章在 milestones 体现
            $stmt = $pdo->prepare('INSERT IGNORE INTO user_badges (family_id, profile_id, user_id, badge_code) VALUES (?, ?, ?, \'invite_member\')');
            // 上面 INSERT profile 还没执行，profile_id 我们用即将插入的 profile（id 未知）
            // 改为：把 invite_member 标记延后到 profile INSERT 之后 — 这里只 set 一个 sessionStorage/标记位：
            // 实际处理：见下方 profile INSERT 之后
            unset($stmt);
        } else {
            // create a solo family for the new user (owner) so every account belongs to a family
            $code = generateInviteCode($pdo);
            $stmt = $pdo->prepare('INSERT INTO families (name, invite_code, invite_expires_at) VALUES (?, ?, NULL)');
            $stmt->execute([$local . ' 的家庭', $code]);
            $familyId = (int)$pdo->lastInsertId();
            $stmt = $pdo->prepare('INSERT INTO family_members (family_id, user_id, role, display_name) VALUES (?, ?, "owner", ?)');
            $stmt->execute([$familyId, $userId, $local]);
        }

        $stmt = $pdo->prepare('INSERT INTO profiles (user_id, family_id, name, avatar, color, current_points, total_points) VALUES (?, ?, ?, ?, ?, 0, 0)');
        $stmt->execute([$userId, $familyId, '孩子', '⭐', '#FFB300']);
        $profileId = (int)$pdo->lastInsertId();
        $stmt = $pdo->prepare('INSERT INTO user_configs (user_id, selected_theme, selected_profile_id) VALUES (?, "classic", ?)');
        $stmt->execute([$userId, $profileId]);

        // 被邀请人：发「家庭新成员」荣誉徽章（无积分），响应里带 via_invite 让前端显示欢迎态
        $joinedViaInvite = ($inviteCode !== '');
        if ($joinedViaInvite) {
            $stmt = $pdo->prepare('INSERT IGNORE INTO user_badges (family_id, profile_id, user_id, badge_code) VALUES (?, ?, ?, \'invite_member\')');
            $stmt->execute([$familyId, $profileId, $userId]);
        }

        $pdo->commit();

        // 注册成功埋点（via_invite 供邀请漏斗使用）
        trackEvent($pdo, $userId, 'register', ['via_invite' => $joinedViaInvite ? 1 : 0]);

        $token = generateToken($userId, $email);
        sendJson([
            'token' => $token,
            'user_id' => $userId,
            'email' => $email,
            'email_verified' => false,
            'expires_in' => TOKEN_TTL,
            'family_id' => $familyId,
            'via_invite' => $joinedViaInvite,
            'profiles' => [
                ['id' => $profileId, 'name' => '孩子', 'avatar' => '⭐', 'color' => '#FFB300', 'current_points' => 0, 'total_points' => 0]
            ],
            'selected_profile_id' => $profileId
        ], 201);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        sendError('Registration failed', 500, $e->getMessage());
    }
}

function handleLogin($pdo, $data) {
    rateLimit('login', 10, 60); // 10 attempts per 60 seconds
    $email = validateEmail($data['email'] ?? '');
    $password = $data['password'] ?? '';

    if (!$email || empty($password)) {
        sendError('Email and password required', 400);
    }

    try {
        $stmt = $pdo->prepare('SELECT id, email, password_hash, email_verified FROM users WHERE email = ? LIMIT 1');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            sendError('Invalid email or password', 401);
        }

        // 「记住我」：家长一个月翻一次月报，别死在登录页（默认仍是 TOKEN_TTL）
        $remember = !empty($data['remember']) && (int)$data['remember'] === 1;
        $tokenTtl = $remember ? PARENT_TOKEN_TTL_LONG : null;
        $token = generateToken((int)$user['id'], $user['email'], $tokenTtl);
        $stmt = $pdo->prepare('SELECT id, name, avatar, color, current_points, total_points FROM profiles WHERE user_id = ? ORDER BY id ASC');
        $stmt->execute([(int)$user['id']]);
        $profiles = $stmt->fetchAll();
        $selected = getSelectedProfileId($pdo, (int)$user['id']);
        if (!$selected && $profiles) {
            $selected = (int)$profiles[0]['id'];
        }
        sendJson([
            'token' => $token,
            'user_id' => (int)$user['id'],
            'email' => $user['email'],
            'email_verified' => (bool)$user['email_verified'],
            'expires_in' => $tokenTtl ? PARENT_TOKEN_TTL_LONG : TOKEN_TTL,
            'profiles' => $profiles,
            'selected_profile_id' => $selected
        ]);
    } catch (Exception $e) {
        sendError('Login failed', 500, $e->getMessage());
    }
}

function handleLogout() {
    getUserId();
    sendJson(['success' => true, 'message' => 'Logged out']);
}

// ── 找回密码：签发一次性重置令牌并发邮件 ──
// 防枚举：无论邮箱是否存在都返回同样的成功响应，攻击者无法借此探测注册名单
function handleForgotPassword($pdo, $data) {
    rateLimit('forgot_password', 3, 600); // 每 IP 10 分钟最多 3 次
    $email = validateEmail($data['email'] ?? '');
    if (!$email) sendError('Invalid email format', 400);

    try {
        $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        if ($user) {
            $token = bin2hex(random_bytes(32));          // 64 位十六进制一次性令牌
            $hash = hash('sha256', $token);              // 库里只存哈希，拖库也无法直接用
            // 过期时间由 MySQL 生成（DATE_ADD(NOW())），与下方 NOW() 比较同一时钟，
            // 避免 PHP(Asia/Hong_Kong) 与 MySQL(UTC) 时区差导致令牌多有效 8 小时
            $stmt = $pdo->prepare('UPDATE users SET reset_token_hash = ?, reset_expires = DATE_ADD(NOW(), INTERVAL 30 MINUTE) WHERE id = ?');
            $stmt->execute([$hash, (int)$user['id']]);
            sendResetEmail($email, $token);
        }
        sendJson(['ok' => true, 'message' => 'If that email exists, a reset link has been sent.']);
    } catch (Exception $e) {
        sendError('Request failed', 500, $e->getMessage());
    }
}

function sendResetEmail($email, $token) {
    $link = SITE_BASE_URL . '/login.html?reset=' . $token;
    $subject = 'Star Rewards 密码重置 / Password Reset';
    $body = "你好 / Hello,\r\n\r\n"
        . "我们收到了你的密码重置请求。点击下面的链接设置新密码（30 分钟内有效）：\r\n"
        . "We received a request to reset your password. Open the link below to set a new one (valid for 30 minutes):\r\n\r\n"
        . $link . "\r\n\r\n"
        . "如果不是你本人操作，请忽略这封邮件，密码不会被更改。\r\n"
        . "If you didn't request this, just ignore this email — your password won't change.\r\n\r\n"
        . "— Star Rewards\r\n";
    $from = defined('MAIL_FROM') ? MAIL_FROM : 'noreply@gaocaihk.com';

    // 首选：SMTP 认证发信（走 Hostinger 邮件集群，SPF/DKIM 对齐，大幅降低进垃圾箱概率）
    if (defined('SMTP_PASSWORD') && SMTP_PASSWORD !== '') {
        try {
            require_once __DIR__ . '/phpmailer/Exception.php';
            require_once __DIR__ . '/phpmailer/PHPMailer.php';
            require_once __DIR__ . '/phpmailer/SMTP.php';
            $mailer = new PHPMailer\PHPMailer\PHPMailer(true);
            $mailer->isSMTP();
            $mailer->Host = SMTP_HOST;
            $mailer->Port = SMTP_PORT;
            $mailer->SMTPAuth = true;
            $mailer->Username = SMTP_USER;
            $mailer->Password = SMTP_PASSWORD;
            $mailer->SMTPSecure = (SMTP_PORT === 465) ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mailer->CharSet = 'UTF-8';
            $mailer->SMTPDebug = 0;
            $mailer->setFrom($from, 'Star Rewards');
            $mailer->addAddress($email);
            $mailer->Subject = $subject;
            $mailer->Body = $body;
            $mailer->send();
            return;
        } catch (Exception $e) {
            error_log('[StarRewards] SMTP send failed (' . $email . '): ' . $e->getMessage() . ' — falling back to mail()');
            // SMTP 失败不阻断，落到下方 mail() 兜底
        }
    }

    // 兜底：裸 mail()（共享主机直投，投递率一般）
    $headers = 'MIME-Version: 1.0' . "\r\n"
        . 'Content-Type: text/plain; charset=UTF-8' . "\r\n"
        . 'From: Star Rewards <' . $from . '>' . "\r\n";
    if (!@mail($email, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers)) {
        error_log('[StarRewards] reset email send failed: ' . $email);
    }
}

// ── 重置密码：凭一次性令牌设置新密码 ──
function handleResetPassword($pdo, $data) {
    rateLimit('reset_password', 10, 600);
    $token = trim((string)($data['token'] ?? ''));
    $password = (string)($data['password'] ?? '');
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) sendError('Invalid reset token', 400);
    if (!validatePassword($password)) sendError('Password must be 6-255 characters', 400);

    try {
        $hash = hash('sha256', $token);
        $stmt = $pdo->prepare('SELECT id FROM users WHERE reset_token_hash = ? AND reset_expires > NOW() LIMIT 1');
        $stmt->execute([$hash]);
        $user = $stmt->fetch();
        if (!$user) sendError('Reset link is invalid or expired', 400);

        $newHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
        $stmt = $pdo->prepare('UPDATE users SET password_hash = ?, reset_token_hash = NULL, reset_expires = NULL WHERE id = ?');
        $stmt->execute([$newHash, (int)$user['id']]);
        sendJson(['ok' => true, 'message' => 'Password updated. Please log in.']);
    } catch (Exception $e) {
        sendError('Reset failed', 500, $e->getMessage());
    }
}

// ── 邮箱验证：凭一次性令牌置 email_verified=1 ──
function handleVerifyEmail($pdo, $data) {
    $token = trim((string)($data['token'] ?? ''));
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) sendError('Invalid verification token', 400);
    try {
        $hash = hash('sha256', $token);
        $stmt = $pdo->prepare('SELECT id FROM users WHERE verify_token_hash = ? AND verify_expires > NOW() LIMIT 1');
        $stmt->execute([$hash]);
        $user = $stmt->fetch();
        if (!$user) sendError('Verification link is invalid or expired', 400);
        $stmt = $pdo->prepare('UPDATE users SET email_verified = 1, verify_token_hash = NULL, verify_expires = NULL WHERE id = ?');
        $stmt->execute([(int)$user['id']]);
        sendJson(['ok' => true, 'message' => 'Email verified.']);
    } catch (Exception $e) {
        sendError('Verification failed', 500, $e->getMessage());
    }
}

// ── 重发验证邮件：限频 + 防枚举（无论邮箱是否存在/是否已验证都返回成功）──
function handleResendVerification($pdo, $data) {
    rateLimit('resend_verification', 3, 600); // 每 IP 10 分钟最多 3 次
    $email = validateEmail($data['email'] ?? '');
    if (!$email) sendError('Invalid email format', 400);

    try {
        $stmt = $pdo->prepare('SELECT id, email_verified FROM users WHERE email = ? LIMIT 1');
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        if ($user && !(int)$user['email_verified']) {
            $token = bin2hex(random_bytes(32));
            $hash = hash('sha256', $token);
            $stmt = $pdo->prepare('UPDATE users SET verify_token_hash = ?, verify_expires = DATE_ADD(NOW(), INTERVAL 48 HOUR) WHERE id = ?');
            $stmt->execute([$hash, (int)$user['id']]);
            sendVerificationEmail($email, $token);
        }
        sendJson(['ok' => true, 'message' => 'If that email exists and is unverified, a verification link has been sent.']);
    } catch (Exception $e) {
        sendError('Request failed', 500, $e->getMessage());
    }
}

// ── 发送验证邮件（复用 SMTP，与重置邮件同款兜底）──
function sendVerificationEmail($email, $token) {
    $link = SITE_BASE_URL . '/login.html?verify=' . $token;
    $subject = 'Star Rewards 邮箱验证 / Verify your email';
    $body = "你好 / Hello,\r\n\r\n"
        . "感谢注册 Star Rewards！请点击下面的链接验证你的邮箱（48 小时内有效）。验证后，若日后忘记密码即可正常通过邮件找回账号：\r\n"
        . "Thanks for signing up for Star Rewards! Open the link below to verify your email (valid for 48 hours). Once verified, you'll be able to recover your account by email if you ever forget your password:\r\n\r\n"
        . $link . "\r\n\r\n"
        . "如果这不是你本人操作，请忽略此邮件。\r\n"
        . "If you didn't sign up for this, just ignore this email.\r\n\r\n"
        . "— Star Rewards\r\n";
    $from = defined('MAIL_FROM') ? MAIL_FROM : 'noreply@gaocaihk.com';

    if (defined('SMTP_PASSWORD') && SMTP_PASSWORD !== '') {
        try {
            require_once __DIR__ . '/phpmailer/Exception.php';
            require_once __DIR__ . '/phpmailer/PHPMailer.php';
            require_once __DIR__ . '/phpmailer/SMTP.php';
            $mailer = new PHPMailer\PHPMailer\PHPMailer(true);
            $mailer->isSMTP();
            $mailer->Host = SMTP_HOST;
            $mailer->Port = SMTP_PORT;
            $mailer->SMTPAuth = true;
            $mailer->Username = SMTP_USER;
            $mailer->Password = SMTP_PASSWORD;
            $mailer->SMTPSecure = (SMTP_PORT === 465) ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mailer->CharSet = 'UTF-8';
            $mailer->SMTPDebug = 0;
            $mailer->setFrom($from, 'Star Rewards');
            $mailer->addAddress($email);
            $mailer->Subject = $subject;
            $mailer->Body = $body;
            $mailer->send();
            return;
        } catch (Exception $e) {
            error_log('[StarRewards] SMTP verify send failed (' . $email . '): ' . $e->getMessage() . ' — falling back to mail()');
        }
    }

    $headers = 'MIME-Version: 1.0' . "\r\n"
        . 'Content-Type: text/plain; charset=UTF-8' . "\r\n"
        . 'From: Star Rewards <' . $from . '>' . "\r\n";
    if (!@mail($email, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers)) {
        error_log('[StarRewards] verify email send failed: ' . $email);
    }
}

// 账号删除（被遗忘权）：级联清理用户全部数据，并回收无成员的孤儿家庭
// 依赖外键级联：users → profiles/family_members/user_configs/behaviors/gifts/redeemed_gifts/wishes
//              profiles → checkins/milestones/growth_notes/child_voice/monthly_focus/growth_indicators/user_badges
// analytics_events 无外键，需显式删；push 订阅为文件存储，用 wp_subs_delete
function handleDeleteAccount($pdo, $data) {
    $userId = getUserId();
    $confirm = trim((string)($data['confirm'] ?? ''));
    if ($confirm !== 'DELETE') sendError('Confirmation required: send confirm=DELETE', 400);

    try {
        $pdo->beginTransaction();

        // 记下用户所在家庭（删除 users 后 family_members 会被级联清掉，要先查）
        $stmt = $pdo->prepare('SELECT family_id FROM family_members WHERE user_id = ?');
        $stmt->execute([$userId]);
        $familyIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        // 核心删除：其余表随外键级联
        $stmt = $pdo->prepare('DELETE FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        if ($stmt->rowCount() === 0) {
            $pdo->rollBack();
            sendError('Account not found', 404);
        }

        // analytics_events 无外键，显式清理（保留历史聚合口径无用户归属的行不受影响）
        $stmt = $pdo->prepare('DELETE FROM analytics_events WHERE user_id = ?');
        $stmt->execute([$userId]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        sendError('Failed to delete account', 500, $e->getMessage());
    }

    // push 订阅文件存储：删用户条目（失败不影响主流程）
    try { wp_subs_delete($userId); } catch (Throwable $e) {}

    // 孤儿家庭回收：没有任何成员的家庭删掉（families 删除会级联其下残余 profiles）
    try {
        foreach ($familyIds as $fid) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM family_members WHERE family_id = ?');
            $stmt->execute([$fid]);
            if ((int)$stmt->fetchColumn() === 0) {
                $stmt = $pdo->prepare('DELETE FROM families WHERE id = ?');
                $stmt->execute([$fid]);
            }
        }
    } catch (Throwable $e) { /* 回收失败不影响账号删除结果 */ }

    sendJson(['success' => true, 'message' => 'Account deleted']);
}

// ── 家庭删除（仅 owner）：级联清理 family_members→profiles→子表 ──
function handleDeleteFamily($pdo, $data) {
    $userId = getUserId();
    $confirm = trim((string)($data['confirm'] ?? ''));
    if ($confirm !== 'DELETE') sendError('Confirmation required: send confirm=DELETE', 400);

    // 当前用户所在且为 owner 的家庭（只能删自己拥有的家庭）
    $stmt = $pdo->prepare("SELECT family_id FROM family_members WHERE user_id = ? AND role = 'owner'");
    $stmt->execute([$userId]);
    $owned = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    if (empty($owned)) {
        sendError('No family owned by this account', 403);
    }
    // 默认删第一个拥有的家庭（多数用户只有一个家庭）；前端会传 family_id 精确指定
    $familyId = !empty($data['family_id']) ? (int)$data['family_id'] : $owned[0];
    if (!in_array($familyId, $owned, true)) {
        sendError('Not allowed to delete this family', 403);
    }

    // 保护其他成员：家庭里还有别人时不许删（否则会连带清空他人数据）
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM family_members WHERE family_id = ?');
    $stmt->execute([$familyId]);
    if ((int)$stmt->fetchColumn() > 1) {
        sendError('Family has other members; remove them first', 403);
    }

    try {
        $pdo->beginTransaction();
        // 先清无外键的 analytics_events（按该家庭成员归属），避免孤儿行
        $stmt = $pdo->prepare('DELETE ae FROM analytics_events ae JOIN family_members fm ON ae.user_id = fm.user_id WHERE fm.family_id = ?');
        $stmt->execute([$familyId]);
        // 删家庭：级联 family_members→profiles→behaviors/wishes/checkins/... 全部清掉
        $stmt = $pdo->prepare('DELETE FROM families WHERE id = ?');
        $stmt->execute([$familyId]);

        // 不变式：每个账号必须属于一个家庭。删掉后立刻建一个新的空 solo 家庭，
        // 否则该账号再次登录时 getProfile 会因 requireFamilyMember 403 而完全不可用。
        $stmt = $pdo->prepare('SELECT email FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $uRow = $stmt->fetch();
        $local = $uRow ? explode('@', $uRow['email'])[0] : '我';
        $code = generateInviteCode($pdo);
        $stmt = $pdo->prepare('INSERT INTO families (name, invite_code, invite_expires_at) VALUES (?, ?, NULL)');
        $stmt->execute([$local . ' 的家庭', $code]);
        $newFamilyId = (int)$pdo->lastInsertId();
        $stmt = $pdo->prepare('INSERT INTO family_members (family_id, user_id, role, display_name) VALUES (?, ?, "owner", ?)');
        $stmt->execute([$newFamilyId, $userId, $local]);
        $stmt = $pdo->prepare('INSERT INTO profiles (user_id, family_id, name, avatar, color, current_points, total_points) VALUES (?, ?, ?, ?, ?, 0, 0)');
        $stmt->execute([$userId, $newFamilyId, '孩子', '⭐', '#FFB300']);
        $newProfileId = (int)$pdo->lastInsertId();
        // user_configs 仍指向已被级联删除的旧 profile，改指新的
        $stmt = $pdo->prepare('UPDATE user_configs SET selected_profile_id = ? WHERE user_id = ?');
        $stmt->execute([$newProfileId, $userId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        sendError('Failed to delete family', 500, $e->getMessage());
    }

    sendJson(['success' => true, 'message' => 'Family deleted']);
}

function handleRefreshToken() {
    $headers = getallheaders();
    if (!$headers) $headers = [];
    $authHeader = '';
    foreach ($headers as $key => $value) {
        if (strcasecmp($key, 'Authorization') === 0) {
            $authHeader = $value;
            break;
        }
    }
    if (empty($authHeader) || strpos($authHeader, 'Bearer ') !== 0) {
        sendError('Unauthorized', 401);
    }
    $token = substr($authHeader, 7);
    $payload = verifyToken($token);
    if (!$payload) {
        sendError('Invalid or expired token', 401);
    }
    $newToken = generateToken((int)$payload['user_id'], $payload['email']);
    sendJson([
        'token' => $newToken,
        'expires_in' => TOKEN_TTL
    ]);
}

// ── 首屏聚合：一次请求返回首页需要的全部数据 ──
// 前端 initializeApp 原本并发打 6 个（loadDataFromCloud）+ 2 个（loadV2Data）
// + 1 个（canViewStats），每个都是独立 HTTP 请求 → 独立 PDO 连接。
// 这里在同一条连接内串起这些 handler，连接数降一个数量级。
// 失败语义：profile 拿不到即整体失败（前端回落逐个请求）；family / v2 / checkins
// 允许为 null（原本前端也是容错处理）。
function handleBootstrap($pdo, $data) {
    $userId = getUserId();
    requireFamilyMember($pdo, $userId);

    $req = is_array($data) ? $data : [];
    if (empty($req['profile_id'])) {
        $sel = getSelectedProfileId($pdo, $userId);
        if ($sel) $req['profile_id'] = $sel;
    }

    // 档案是其余数据的锚点：拿不到就没有继续的意义
    $profile = srCapture(function () use ($pdo) { handleGetProfile($pdo); });
    if (!is_array($profile) || !isset($profile['id'])) {
        sendError('Failed to load profile', 500);
    }
    // 前端未指定孩子时，以服务端 selected 为准（getProfile 已做过有效性回退）
    if (empty($req['profile_id'])) $req['profile_id'] = (int)$profile['id'];

    $profiles = srCapture(function () use ($pdo) { handleGetProfiles($pdo); });
    $behaviors = srCapture(function () use ($pdo, $req) { handleGetBehaviors($pdo, $req); });
    $gifts = srCapture(function () use ($pdo, $req) { handleGetGifts($pdo, $req); });
    $redeemed = srCapture(function () use ($pdo, $req) { handleGetRedeemedGifts($pdo, $req); });
    $family = srCapture(function () use ($pdo) { handleGetFamily($pdo); });
    $v2 = srCapture(function () use ($pdo, $req) { handleGetV2Overview($pdo, $req); });
    $checkins = srCapture(function () use ($pdo, $req) {
        $d = $req; $d['wish_id'] = 0;   // 0 = 拉全量打卡（成长日历口径）
        handleGetCheckins($pdo, $d);
    });
    $stats = srCapture(function () use ($pdo) { handleCanViewStats($pdo); });

    sendJson([
        'success' => true,
        'profile' => $profile,
        'profiles' => $profiles,
        'behaviors' => $behaviors,
        'gifts' => $gifts,
        'redeemed_gifts' => $redeemed,
        'family' => $family,
        'v2' => $v2,
        'checkins' => ($checkins && isset($checkins['checkins'])) ? $checkins['checkins'] : null,
        'can_view_stats' => ($stats && isset($stats['allowed'])) ? (bool)$stats['allowed'] : false,
    ]);
}

function handleGetProfile($pdo) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = getSelectedProfileId($pdo, $userId);
    if (!$profileId || !profileBelongsToFamily($pdo, $familyId, $profileId)) {
        $stmt = $pdo->prepare('SELECT id FROM profiles WHERE family_id = ? ORDER BY id ASC LIMIT 1');
        $stmt->execute([$familyId]);
        $row = $stmt->fetch();
        $profileId = $row ? (int)$row['id'] : null;
    }
    try {
        $stmt = $pdo->prepare('SELECT id, name, avatar, color, current_points, total_points FROM profiles WHERE id = ? AND family_id = ?');
        $stmt->execute([$profileId, $familyId]);
        $profile = $stmt->fetch();
        if (!$profile) {
            $profile = ['id' => $profileId, 'name' => '孩子', 'avatar' => '⭐', 'color' => '#FFB300', 'current_points' => 0, 'total_points' => 0, 'user_id' => $userId];
        }
        $profile['user_id'] = $userId;
        // 邮箱验证状态（软验证横幅依赖此字段，作为权威来源）
        $stmt = $pdo->prepare('SELECT email_verified FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $uvRow = $stmt->fetch();
        $profile['email_verified'] = $uvRow ? (bool)$uvRow['email_verified'] : false;
        sendJson($profile);
    } catch (Exception $e) {
        sendError('Failed to get profile', 500, $e->getMessage());
    }
}

function handleGetProfiles($pdo) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    try {
        $stmt = $pdo->prepare('SELECT id, name, avatar, color, current_points, total_points FROM profiles WHERE family_id = ? ORDER BY id ASC');
        $stmt->execute([$familyId]);
        sendJson($stmt->fetchAll());
    } catch (Exception $e) {
        sendError('Failed to get profiles', 500, $e->getMessage());
    }
}

function handleAddProfile($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $name = trim($data['name'] ?? '');
    if ($name === '') sendError('Child name required', 400);
    if (strlen($name) > 50) sendError('Name too long (max 50)', 400);
    $avatar = isset($data['avatar']) ? trim($data['avatar']) : '⭐';
    if ($avatar === '' || strlen($avatar) > 20) $avatar = '⭐';
    $color = isset($data['color']) ? trim($data['color']) : '#FFB300';
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) $color = '#FFB300';
    try {
        $stmt = $pdo->prepare('INSERT INTO profiles (user_id, family_id, name, avatar, color, current_points, total_points) VALUES (?, ?, ?, ?, ?, 0, 0)');
        $stmt->execute([$userId, $familyId, $name, $avatar, $color]);
        $id = (int)$pdo->lastInsertId();
        sendJson(['success' => true, 'id' => $id, 'name' => $name, 'avatar' => $avatar, 'color' => $color, 'current_points' => 0, 'total_points' => 0], 201);
    } catch (Exception $e) {
        sendError('Failed to add child', 500, $e->getMessage());
    }
}

function handleUpdateProfile($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = isset($data['profile_id']) ? (int)$data['profile_id'] : 0;
    if ($profileId <= 0) sendError('Invalid profile id', 400);
    if (!profileBelongsToFamily($pdo, $familyId, $profileId)) sendError('Profile not found', 404);

    $fields = [];
    $params = [];
    if (isset($data['name'])) {
        $n = trim($data['name']);
        if ($n === '' || strlen($n) > 50) sendError('Invalid name', 400);
        $fields[] = 'name = ?';
        $params[] = $n;
    }
    if (isset($data['avatar'])) {
        $a = trim($data['avatar']);
        if ($a === '' || strlen($a) > 20) $a = '⭐';
        $fields[] = 'avatar = ?';
        $params[] = $a;
    }
    if (isset($data['color'])) {
        $c = trim($data['color']);
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $c)) $c = '#FFB300';
        $fields[] = 'color = ?';
        $params[] = $c;
    }
    if (empty($fields)) sendError('Nothing to update', 400);
    $fields[] = 'updated_at = NOW()';
    $params[] = $profileId;
    $params[] = $familyId;

    try {
        $stmt = $pdo->prepare('UPDATE profiles SET ' . implode(', ', $fields) . ' WHERE id = ? AND family_id = ?');
        $stmt->execute($params);
        sendJson(['success' => true]);
    } catch (Exception $e) {
        sendError('Failed to update child', 500, $e->getMessage());
    }
}

function handleDeleteProfile($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = isset($data['profile_id']) ? (int)$data['profile_id'] : 0;
    if ($profileId <= 0) sendError('Invalid profile id', 400);
    if (!profileBelongsToFamily($pdo, $familyId, $profileId)) sendError('Profile not found', 404);

    $stmt = $pdo->prepare('SELECT COUNT(*) AS cnt FROM profiles WHERE family_id = ?');
    $stmt->execute([$familyId]);
    if ((int)$stmt->fetch()['cnt'] <= 1) {
        sendError('Cannot delete the only child profile', 400);
    }

    try {
        $pdo->beginTransaction();
        $sel = getSelectedProfileId($pdo, $userId);
        if ($sel == $profileId) {
            $stmt = $pdo->prepare('SELECT id FROM profiles WHERE family_id = ? AND id != ? ORDER BY id ASC LIMIT 1');
            $stmt->execute([$familyId, $profileId]);
            $next = $stmt->fetch();
            $nextId = $next ? (int)$next['id'] : null;
            $stmt = $pdo->prepare('UPDATE user_configs SET selected_profile_id = ? WHERE user_id = ?');
            $stmt->execute([$nextId, $userId]);
        }
        $stmt = $pdo->prepare('DELETE FROM profiles WHERE id = ? AND family_id = ?');
        $stmt->execute([$profileId, $familyId]);
        $pdo->commit();
        sendJson(['success' => true]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        sendError('Failed to delete child', 500, $e->getMessage());
    }
}

function handleSetSelectedProfile($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = isset($data['profile_id']) ? (int)$data['profile_id'] : 0;
    if ($profileId <= 0) sendError('Invalid profile id', 400);
    if (!profileBelongsToFamily($pdo, $familyId, $profileId)) sendError('Profile not found', 404);
    try {
        $stmt = $pdo->prepare('INSERT INTO user_configs (user_id, selected_profile_id, updated_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE selected_profile_id = VALUES(selected_profile_id), updated_at = VALUES(updated_at)');
        $stmt->execute([$userId, $profileId]);
        sendJson(['success' => true, 'selected_profile_id' => $profileId]);
    } catch (Exception $e) {
        sendError('Failed to set profile', 500, $e->getMessage());
    }
}

function handleGetBehaviors($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);
    try {
        $stmt = $pdo->prepare('SELECT b.id, b.profile_id, b.description, b.points, b.dimension, b.effort_type, b.related_categories, b.wish_id, b.timestamp, fm.display_name AS added_by_name
            FROM behaviors b LEFT JOIN family_members fm ON fm.user_id = b.user_id AND fm.family_id = b.family_id
            WHERE b.family_id = ? AND b.profile_id = ? ORDER BY b.timestamp DESC LIMIT 500');
        $stmt->execute([$familyId, $profileId]);
        sendJson($stmt->fetchAll());
    } catch (Exception $e) {
        sendError('Failed to get behaviors', 500, $e->getMessage());
    }
}

function handleAddBehavior($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);
    $description = trim($data['description'] ?? '');
    $points = isset($data['points']) ? (int)$data['points'] : 0;

    if ($description === '') sendError('Description required', 400);
    if (strlen($description) > 1000) sendError('Description too long (max 1000 chars)', 400);
    if ($points === 0) sendError('Points cannot be zero', 400);
    if ($points < -10000 || $points > 10000) sendError('Points out of range (-10000 to 10000)', 400);

    // V2: 行为可挂载到 8 大素养维度与愿望（dimension 字段已存在，正式激活）
    $dimension = isset($data['dimension']) ? trim($data['dimension']) : '';
    if ($dimension !== '' && !in_array($dimension, V2_CATEGORIES, true)) $dimension = '';
    $effortType = isset($data['effort_type']) ? trim($data['effort_type']) : '';
    if ($effortType !== '' && !in_array($effortType, ['experience', 'persistence', 'challenge'], true)) $effortType = '';
    $relatedCats = isset($data['related_categories']) ? trim($data['related_categories']) : '';
    if (strlen($relatedCats) > 255) $relatedCats = substr($relatedCats, 0, 255);
    $wishId = isset($data['wish_id']) ? (int)$data['wish_id'] : 0;

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('INSERT INTO behaviors (user_id, family_id, profile_id, description, points, dimension, effort_type, related_categories, wish_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$userId, $familyId, $profileId, $description, $points, $dimension !== '' ? $dimension : null, $effortType !== '' ? $effortType : null, $relatedCats !== '' ? $relatedCats : null, $wishId > 0 ? $wishId : null]);
        // 必须在 UPDATE 之前取值：该环境的 PDO 驱动在 UPDATE 后 lastInsertId() 会返回 0
        $behaviorId = (int)$pdo->lastInsertId();

        $currentDelta = $points;
        $totalDelta = max($points, 0);

        $stmt = $pdo->prepare('UPDATE profiles
            SET current_points = GREATEST(0, current_points + ?),
                total_points = total_points + ?,
                updated_at = NOW()
            WHERE id = ? AND family_id = ?');
        $stmt->execute([$currentDelta, $totalDelta, $profileId, $familyId]);

        // Fetch updated points
        $stmt = $pdo->prepare('SELECT current_points, total_points FROM profiles WHERE id = ? AND family_id = ?');
        $stmt->execute([$profileId, $familyId]);
        $profile = $stmt->fetch();

        $pdo->commit();
        sendJson([
            'success' => true,
            'id' => $behaviorId,
            'current_points' => (int)$profile['current_points'],
            'total_points' => (int)$profile['total_points']
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        sendError('Failed to add behavior', 500, $e->getMessage());
    }
}

function handleGetGifts($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);
    try {
        $stmt = $pdo->prepare('SELECT g.id, g.profile_id, g.name, g.points, g.description, g.image_url, g.original_url, g.created_at, fm.display_name AS added_by_name
            FROM gifts g LEFT JOIN family_members fm ON fm.user_id = g.user_id AND fm.family_id = g.family_id
            WHERE g.family_id = ? AND g.profile_id = ? ORDER BY g.created_at DESC');
        $stmt->execute([$familyId, $profileId]);
        sendJson($stmt->fetchAll());
    } catch (Exception $e) {
        sendError('Failed to get gifts', 500, $e->getMessage());
    }
}

function handleAddGift($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);
    $name = trim($data['name'] ?? '');
    $points = isset($data['points']) ? (int)$data['points'] : 0;
    $description = trim($data['description'] ?? '');
    $imageUrl = isset($data['image_url']) ? trim($data['image_url']) : '';
    $originalUrl = isset($data['original_url']) ? trim($data['original_url']) : '';

    if ($name === '') sendError('Gift name required', 400);
    if (strlen($name) > 255) sendError('Gift name too long (max 255 chars)', 400);
    if ($points <= 0) sendError('Points must be positive', 400);
    if ($points > 100000) sendError('Points too large (max 100000)', 400);
    if (strlen($description) > 2000) sendError('Description too long (max 2000 chars)', 400);
    if (strlen($imageUrl) > 2048) sendError('Image URL too long', 400);
    if (strlen($originalUrl) > 2048) sendError('Original URL too long', 400);

    try {
        $stmt = $pdo->prepare('INSERT INTO gifts (user_id, family_id, profile_id, name, points, description, image_url, original_url) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$userId, $familyId, $profileId, $name, $points, $description, $imageUrl, $originalUrl]);
        sendJson(['success' => true, 'id' => (int)$pdo->lastInsertId()], 201);
    } catch (Exception $e) {
        sendError('Failed to add gift', 500, $e->getMessage());
    }
}

// 兑换主体（家长端与孩子端共用）。孩子端直接复用这一条链路：
// 它本来就「没有家长确认」这一步，所以把入口抬到大花页即可，不需要新接口逻辑。
function redeemGiftFor($pdo, $userId, $familyId, $profileId, $giftId) {
    if ($giftId <= 0) sendError('Invalid gift id', 400);

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare('SELECT id, name, points, description, image_url, original_url FROM gifts WHERE id = ? AND family_id = ? AND profile_id = ? LIMIT 1 FOR UPDATE');
        $stmt->execute([$giftId, $familyId, $profileId]);
        $gift = $stmt->fetch();
        if (!$gift) sendError('Gift not found', 404);

        $stmt = $pdo->prepare('SELECT current_points FROM profiles WHERE id = ? AND family_id = ? LIMIT 1 FOR UPDATE');
        $stmt->execute([$profileId, $familyId]);
        $profile = $stmt->fetch();
        if (!$profile || (int)$profile['current_points'] < (int)$gift['points']) {
            sendError('Insufficient points', 400);
        }

        $stmt = $pdo->prepare('DELETE FROM gifts WHERE id = ?');
        $stmt->execute([$giftId]);

        $stmt = $pdo->prepare('INSERT INTO redeemed_gifts 
            (user_id, family_id, profile_id, gift_id, name, points, description, image_url, original_url, redeem_date) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())');
        $stmt->execute([
            $userId,
            $familyId,
            $profileId,
            $giftId,
            $gift['name'],
            $gift['points'],
            $gift['description'],
            $gift['image_url'] ?? '',
            $gift['original_url'] ?? ''
        ]);

        $stmt = $pdo->prepare('UPDATE profiles SET current_points = current_points - ?, updated_at = NOW() WHERE id = ? AND family_id = ?');
        $stmt->execute([(int)$gift['points'], $profileId, $familyId]);

        // Bridge: a redeemed wish becomes a longitudinal growth milestone (category='达成愿望').
        // Additive only — redeemed_gifts is untouched, gifts/redeemed remain the source of truth for points.
        $stmt = $pdo->prepare('INSERT INTO milestones (family_id, profile_id, user_id, category, title, detail, occurred_on) VALUES (?, ?, ?, ?, ?, ?, CURDATE())');
        $stmt->execute([
            $familyId,
            $profileId,
            $userId,
            '达成愿望',
            $gift['name'],
            $gift['description'] ?? ''
        ]);

        $stmt = $pdo->prepare('SELECT id, current_points FROM profiles WHERE id = ? AND family_id = ?');
        $stmt->execute([$profileId, $familyId]);
        $profile = $stmt->fetch();
        $stmt = $pdo->prepare('SELECT id FROM redeemed_gifts WHERE family_id = ? AND profile_id = ? AND gift_id = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$familyId, $profileId, $giftId]);
        $redeemedRow = $stmt->fetch();

        $pdo->commit();
        sendJson([
            'success' => true,
            'current_points' => (int)$profile['current_points'],
            'redeemed_id' => $redeemedRow ? (int)$redeemedRow['id'] : null,
            'redeemed_gift' => [
                'name' => $gift['name'],
                'points' => (int)$gift['points'],
                'image_url' => $gift['image_url'] ?? '',
                'original_url' => $gift['original_url'] ?? ''
            ]
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e->getCode() === 400 || $e->getCode() === 404) {
            sendError($e->getMessage(), $e->getCode());
        }
        sendError('Failed to redeem gift', 500, $e->getMessage());
    }
}

function handleRedeemGift($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);
    $giftId = isset($data['gift_id']) ? (int)$data['gift_id'] : 0;
    redeemGiftFor($pdo, $userId, $familyId, $profileId, $giftId);
}

function handleGetRedeemedGifts($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);
    try {
        $stmt = $pdo->prepare('SELECT r.id, r.profile_id, r.name, r.points, r.description, r.image_url, r.original_url, r.redeem_date, fm.display_name AS added_by_name
            FROM redeemed_gifts r LEFT JOIN family_members fm ON fm.user_id = r.user_id AND fm.family_id = r.family_id
            WHERE r.family_id = ? AND r.profile_id = ? ORDER BY r.redeem_date DESC LIMIT 500');
        $stmt->execute([$familyId, $profileId]);
        sendJson($stmt->fetchAll());
    } catch (Exception $e) {
        sendError('Failed to get redeemed gifts', 500, $e->getMessage());
    }
}

// ── Plan A: growth-record data layer (longitudinal asset) ──
function handleGetGrowthExtras($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);
    try {
        $out = [
            'milestones' => [],
            'growth_notes' => [],
            'child_voice' => [],
        ];
        if ($profileId) {
            $q = function($sql) use ($pdo, $familyId, $profileId) {
                $stmt = $pdo->prepare($sql);
                $stmt->execute([$familyId, $profileId]);
                return $stmt->fetchAll();
            };
            $out['milestones'] = $q('SELECT id, category, title, detail, occurred_on, photo_url, created_at FROM milestones WHERE family_id = ? AND profile_id = ? ORDER BY COALESCE(occurred_on, created_at) DESC LIMIT 500');
            $out['growth_notes'] = $q('SELECT id, title, body, mood, occurred_on, photo_urls, created_at FROM growth_notes WHERE family_id = ? AND profile_id = ? ORDER BY COALESCE(occurred_on, created_at) DESC LIMIT 500');
            $out['child_voice'] = $q('SELECT id, content, recorded_on, created_at FROM child_voice WHERE family_id = ? AND profile_id = ? ORDER BY COALESCE(recorded_on, created_at) DESC LIMIT 500');
        }
        sendJson($out);
    } catch (Exception $e) {
        sendError('Failed to get growth extras', 500, $e->getMessage());
    }
}

function handleAddMilestone($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);
    if (!$profileId) sendError('No profile selected', 400);
    $category = trim($data['category'] ?? '其他');
    $title = trim($data['title'] ?? '');
    $detail = isset($data['detail']) ? trim($data['detail']) : '';
    $occurredOn = isset($data['occurred_on']) ? trim($data['occurred_on']) : null;
    $photoUrl = isset($data['photo_url']) ? trim($data['photo_url']) : '';

    if ($title === '') sendError('Title required', 400);
    if (strlen($title) > 255) sendError('Title too long (max 255)', 400);
    if (strlen($detail) > 4000) sendError('Detail too long (max 4000)', 400);
    if (strlen($photoUrl) > 2048) sendError('Photo URL too long', 400);
    if (!in_array($category, ['首次', '成长', '获奖', '习惯', '学习', '达成愿望', '其他'], true)) {
        $category = '其他';
    }
    if ($occurredOn !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $occurredOn)) {
        $occurredOn = null;
    }
    try {
        $stmt = $pdo->prepare('INSERT INTO milestones (family_id, profile_id, user_id, category, title, detail, occurred_on, photo_url) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$familyId, $profileId, $userId, $category, $title, $detail, $occurredOn, $photoUrl]);
        sendJson(['success' => true, 'id' => (int)$pdo->lastInsertId()], 201);
    } catch (Exception $e) {
        sendError('Failed to add milestone', 500, $e->getMessage());
    }
}

function handleAddGrowthNote($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);
    if (!$profileId) sendError('No profile selected', 400);
    $title = trim($data['title'] ?? '');
    $body = isset($data['body']) ? trim($data['body']) : '';
    $mood = isset($data['mood']) ? trim($data['mood']) : 'happy';
    $occurredOn = isset($data['occurred_on']) ? trim($data['occurred_on']) : null;

    if ($title === '') sendError('Title required', 400);
    if (strlen($title) > 255) sendError('Title too long (max 255)', 400);
    if (strlen($body) > 8000) sendError('Body too long (max 8000)', 400);
    if (!in_array($mood, ['happy', 'proud', 'calm', 'thinking', 'sad'], true)) {
        $mood = 'happy';
    }
    if ($occurredOn !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $occurredOn)) {
        $occurredOn = null;
    }
    try {
        $stmt = $pdo->prepare('INSERT INTO growth_notes (family_id, profile_id, user_id, title, body, mood, occurred_on) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$familyId, $profileId, $userId, $title, $body, $mood, $occurredOn]);
        sendJson(['success' => true, 'id' => (int)$pdo->lastInsertId()], 201);
    } catch (Exception $e) {
        sendError('Failed to add growth note', 500, $e->getMessage());
    }
}

function handleAddChildVoice($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);
    if (!$profileId) sendError('No profile selected', 400);
    $content = isset($data['content']) ? trim($data['content']) : '';
    $recordedOn = isset($data['recorded_on']) ? trim($data['recorded_on']) : null;

    if ($content === '') sendError('Content required', 400);
    if (strlen($content) > 4000) sendError('Content too long (max 4000)', 400);
    if ($recordedOn !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $recordedOn)) {
        $recordedOn = null;
    }
    try {
        $stmt = $pdo->prepare('INSERT INTO child_voice (family_id, profile_id, user_id, content, recorded_on) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$familyId, $profileId, $userId, $content, $recordedOn]);
        sendJson(['success' => true, 'id' => (int)$pdo->lastInsertId()], 201);
    } catch (Exception $e) {
        sendError('Failed to add child voice', 500, $e->getMessage());
    }
}

function handleUpdateTheme($pdo, $data) {
    $userId = getUserId();
    $theme = isset($data['theme']) ? trim($data['theme']) : 'classic';
    $allowedThemes = ['classic', 'juanwa', 'juanziji'];
    if (!in_array($theme, $allowedThemes, true)) {
        sendError('Invalid theme', 400);
    }
    try {
        $stmt = $pdo->prepare('INSERT INTO user_configs (user_id, selected_theme, updated_at) VALUES (?, ?, NOW()) 
            ON DUPLICATE KEY UPDATE selected_theme = VALUES(selected_theme), updated_at = VALUES(updated_at)');
        $stmt->execute([$userId, $theme]);
        sendJson(['success' => true]);
    } catch (Exception $e) {
        sendError('Failed to update theme', 500, $e->getMessage());
    }
}

function handleGetUserConfig($pdo) {
    $userId = getUserId();
    try {
        $stmt = $pdo->prepare('SELECT selected_theme FROM user_configs WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $config = $stmt->fetch();
        if (!$config) $config = ['selected_theme' => 'classic'];
        $config['user_id'] = $userId;
        sendJson($config);
    } catch (Exception $e) {
        sendError('Failed to get user config', 500, $e->getMessage());
    }
}

// ── 运营看板权限：仅站长（白名单邮箱）可见，默认拒绝 ──
function statOwnerEmails() {
    $raw = defined('STATS_OWNER_EMAILS') ? STATS_OWNER_EMAILS : '';
    $parts = array_filter(array_map('trim', explode(',', (string)$raw)));
    return array_map('strtolower', $parts);
}

function isStatsOwner($pdo, $userId) {
    $owners = statOwnerEmails();
    if (empty($owners)) return false; // 未配置 => 谁都不能看
    $s = $pdo->prepare('SELECT email FROM users WHERE id = ? LIMIT 1');
    $s->execute([(int)$userId]);
    $email = strtolower(trim((string)$s->fetchColumn()));
    if ($email === '') return false;
    return in_array($email, $owners, true);
}

function requireStatsOwner($pdo, $userId) {
    if (!isStatsOwner($pdo, $userId)) {
        sendError('Forbidden: stats dashboard is owner-only', 403);
    }
}

// 轻量探测：前端用它决定要不要显示「数据看板」入口，不下发站长邮箱
function handleCanViewStats($pdo) {
    $userId = getUserId();
    try {
        sendJson(['allowed' => isStatsOwner($pdo, $userId)]);
    } catch (Exception $e) {
        sendError('Failed to check stats permission', 500, $e->getMessage());
    }
}

function handleGetStats($pdo) {
    $userId = getUserId();
    requireStatsOwner($pdo, $userId); // 非站长直接 403，拿不到任何全站数据
    try {
        $stats = [];
        $stats['registered_total'] = (int)statVal($pdo, 'SELECT COUNT(*) FROM users');
        $stats['families_total']   = (int)statVal($pdo, 'SELECT COUNT(*) FROM families');
        $stats['waf_7d'] = (int)statVal($pdo, "SELECT COUNT(DISTINCT family_id) FROM analytics_events WHERE created_at >= NOW() - INTERVAL 7 DAY");
        $stats['wau_7d'] = (int)statVal($pdo, "SELECT COUNT(DISTINCT user_id) FROM analytics_events WHERE created_at >= NOW() - INTERVAL 7 DAY");
        $stats['retention'] = [
            'd1'  => statRetention($pdo, 1),
            'd7'  => statRetention($pdo, 7),
            'd30' => statRetention($pdo, 30),
        ];
        $stats['funnel_invite'] = [
            'create_invite'        => statEvent($pdo, 'create_invite'),
            'register_total'       => statEvent($pdo, 'register'),
            'register_via_invite'  => statEventMeta($pdo, 'register', '"via_invite":1'),
            'first_session'        => statEvent($pdo, 'first_session'),
        ];
        $stats['funnel_share'] = [
            'share_poster'   => statEvent($pdo, 'share_poster'),
            'share_wechat'   => statEvent($pdo, 'share_wechat'),
            'share_whatsapp' => statEvent($pdo, 'share_whatsapp'),
            'share_pinterest'=> statEvent($pdo, 'share_pinterest'),
            'share_facebook' => statEvent($pdo, 'share_facebook'),
            'share_x'        => statEvent($pdo, 'share_x'),
            'share_email'    => statEvent($pdo, 'share_email'),
        ];
        $stats['trend_30d'] = statTrend($pdo, 30);
        $stats['recent_registrations'] = recentRegistrations($pdo, 10);
        $stats['generated_at'] = date('c');
        sendJson($stats);
    } catch (Exception $e) {
        sendError('Failed to get stats', 500, $e->getMessage());
    }
}
function statVal($pdo, $sql) {
    $s = $pdo->prepare($sql);
    $s->execute();
    return $s->fetchColumn();
}
function statEvent($pdo, $event) {
    $s = $pdo->prepare('SELECT COUNT(*) FROM analytics_events WHERE event = ?');
    $s->execute([$event]);
    return (int)$s->fetchColumn();
}
// 带 meta 条件的事件计数（如 register 且 via_invite=1）
function statEventMeta($pdo, $event, $metaNeedle) {
    $s = $pdo->prepare('SELECT COUNT(*) FROM analytics_events WHERE event = ? AND meta LIKE ?');
    $s->execute([$event, '%' . $metaNeedle . '%']);
    return (int)$s->fetchColumn();
}
// 留存：队列 = 至少 N+1 天前注册的用户；retained = 在注册后第 N 天有任意埋点事件
function statRetention($pdo, $n) {
    $s = $pdo->prepare('SELECT id, DATE(created_at) AS reg_day FROM users WHERE created_at <= NOW() - INTERVAL ? DAY');
    $s->execute([$n + 1]);
    $rows = $s->fetchAll(PDO::FETCH_ASSOC);
    $cohort = count($rows);
    if ($cohort === 0) return ['cohort' => 0, 'retained' => 0, 'rate' => 0];
    $retained = 0;
    foreach ($rows as $r) {
        $q = $pdo->prepare('SELECT 1 FROM analytics_events WHERE user_id = ? AND DATE(created_at) = DATE(?) + INTERVAL ? DAY LIMIT 1');
        $q->execute([(int)$r['id'], $r['reg_day'], $n]);
        if ($q->fetch()) $retained++;
    }
    return ['cohort' => $cohort, 'retained' => $retained, 'rate' => round($retained / $cohort, 4)];
}
function statTrend($pdo, $days) {
    $s = $pdo->prepare('SELECT DATE(created_at) AS d, COUNT(*) AS c FROM analytics_events WHERE created_at >= NOW() - INTERVAL ? DAY GROUP BY d ORDER BY d');
    $s->execute([$days]);
    return $s->fetchAll(PDO::FETCH_ASSOC);
}
// 最近新注册用户（仅站长可见，已在 requireStatsOwner 内）：用于运营看板识别新增账号
function recentRegistrations($pdo, $limit) {
    $s = $pdo->prepare('SELECT id, email, created_at FROM users ORDER BY created_at DESC LIMIT ?');
    $s->execute([(int)$limit]);
    return array_map(function($r) {
        return ['id' => (int)$r['id'], 'email' => $r['email'], 'created_at' => $r['created_at']];
    }, $s->fetchAll(PDO::FETCH_ASSOC));
}

function handleDeleteBehavior($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $behaviorId = isset($data['id']) ? (int)$data['id'] : 0;
    if ($behaviorId <= 0) sendError('Invalid behavior ID', 400);

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT points, profile_id FROM behaviors WHERE id = ? AND family_id = ? LIMIT 1 FOR UPDATE');
        $stmt->execute([$behaviorId, $familyId]);
        $row = $stmt->fetch();
        if (!$row) {
            $pdo->rollBack();
            sendError('Behavior not found', 404);
        }
        $stmt = $pdo->prepare('DELETE FROM behaviors WHERE id = ? AND family_id = ?');
        $stmt->execute([$behaviorId, $familyId]);
        // 积分回滚：删除一条行为记录时把当时产生的积分变动从 current_points 中扣除
        // （points 可正可负：+10 的记录删除后 current_points -10；-5 的记录删除后 current_points +5）
        $stmt = $pdo->prepare('UPDATE profiles SET current_points = GREATEST(current_points - ?, 0), updated_at = NOW() WHERE id = ? AND family_id = ?');
        $stmt->execute([(int)$row['points'], (int)$row['profile_id'], $familyId]);
        $pdo->commit();
        sendJson(['success' => true, 'points_rolled_back' => (int)$row['points']]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        sendError('Failed to delete behavior', 500, $e->getMessage());
    }
}

function handleDeleteGift($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $giftId = isset($data['id']) ? (int)$data['id'] : 0;
    if ($giftId <= 0) sendError('Invalid gift ID', 400);

    try {
        $stmt = $pdo->prepare('DELETE FROM gifts WHERE id = ? AND family_id = ?');
        $stmt->execute([$giftId, $familyId]);
        if ($stmt->rowCount() === 0) {
            sendError('Gift not found', 404);
        }
        sendJson(['success' => true]);
    } catch (Exception $e) {
        sendError('Failed to delete gift', 500, $e->getMessage());
    }
}

// 从电商/商品链接提取商品信息（标题/主图/价格），供愿望清单「从链接导入」
function handleFetchProductInfo($pdo, $data) {
    getUserId(); // 需要登录
    rateLimit('fetchProductInfo', 20, 60); // 防滥用：每 IP 每分钟 20 次

    $url = trim($data['url'] ?? '');
    if ($url === '') sendError('URL is required', 400);
    if (strlen($url) > 2048) sendError('URL too long', 400);
    if (!preg_match('#^https?://#i', $url)) {
        $url = 'https://' . $url;
    }

    // SSRF 防护
    $parts = parse_url($url);
    if (!$parts || empty($parts['host'])) sendError('Invalid URL', 400);
    $scheme = strtolower($parts['scheme'] ?? '');
    if (!in_array($scheme, ['http', 'https'], true)) sendError('Only http/https URLs are allowed', 400);

    $host = strtolower($parts['host']);
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        sendError('IP addresses are not allowed', 400);
    }
    if (preg_match('#^(localhost|0\.0\.0\.0)$#i', $host)
        || substr($host, -6) === '.local'
        || substr($host, -9) === '.internal') {
        sendError('This host is not allowed', 400);
    }
    $port = $parts['port'] ?? null;
    if ($port !== null && !in_array((int)$port, [80, 443], true)) {
        sendError('Only default ports are allowed', 400);
    }

    $html = fetchUrlContent($url);
    if ($html === null || $html === '') {
        sendError('Failed to fetch the page', 502);
    }

    $title = extractMetaTag($html, 'og:title')
        ?: extractMetaTag($html, 'twitter:title')
        ?: extractHtmlTitle($html);
    $image = extractMetaTag($html, 'og:image')
        ?: extractMetaTag($html, 'twitter:image')
        ?: extractFirstImageSrc($html);
    $price = extractMetaTag($html, 'product:price:amount')
        ?: extractMetaTag($html, 'og:price:amount');

    if ($image !== '') {
        $image = resolveRelativeUrl($image, $url);
    }

    if ($title === '' && $image === '' && $price === '') {
        sendError('Could not extract product info from this page', 422);
    }

    sendJson([
        'title' => mb_substr($title, 0, 255),
        'image_url' => mb_substr($image, 0, 2048),
        'price' => $price !== '' ? (string)$price : null
    ]);
}

// 抓取页面内容（带超时/大小上限）
function fetchUrlContent($url) {
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 8,
            'follow_location' => 1,
            'max_redirects' => 5,
            'ignore_errors' => true,
            'header' => "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36\r\n"
                . "Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8\r\n"
                . "Accept-Language: zh-CN,zh;q=0.9,en;q=0.8\r\n"
        ],
        // 部分共享主机 CA 证书路径异常，放宽校验以提升可用性（仅抓取公开商品页）
        'ssl' => ['verify_peer' => false, 'verify_peer_name' => false]
    ]);
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) return null;
    if (strlen($body) > 2000000) {
        $body = substr($body, 0, 2000000); // 2MB 上限
    }
    return $body;
}

// 提取 <meta property|name="X" content="...">（属性顺序两种都支持）
function extractMetaTag($html, $key) {
    $escaped = preg_quote($key, '#');
    if (preg_match('#<meta[^>]+(?:property|name)=["\']' . $escaped . '["\'][^>]*content=["\']([^"\']*)["\']#i', $html, $m)
        || preg_match('#<meta[^>]+content=["\']([^"\']*)["\'][^>]+(?:property|name)=["\']' . $escaped . '["\']#i', $html, $m)) {
        return html_entity_decode(trim($m[1]), ENT_QUOTES, 'UTF-8');
    }
    return '';
}

function extractHtmlTitle($html) {
    if (preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m)) {
        return html_entity_decode(trim(preg_replace('/\s+/', ' ', $m[1])), ENT_QUOTES, 'UTF-8');
    }
    return '';
}

function extractFirstImageSrc($html) {
    if (preg_match('#<img[^>]+src=["\']([^"\']+)["\']#i', $html, $m)) {
        return html_entity_decode(trim($m[1]), ENT_QUOTES, 'UTF-8');
    }
    return '';
}

// 把相对图片路径补全为绝对 URL
function resolveRelativeUrl($path, $baseUrl) {
    if (preg_match('#^https?://#i', $path)) return $path;
    if (strpos($path, '//') === 0) return 'https:' . $path;
    if ($path === '') return '';
    $parts = parse_url($baseUrl);
    $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');
    if (strpos($path, '/') === 0) return $origin . $path;
    $dir = isset($parts['path']) ? substr($parts['path'], 0, strrpos($parts['path'], '/') + 1) : '/';
    return $origin . $dir . $path;
}

// ── Family sharing actions ──
function handleGetFamily($pdo) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    try {
        $info = getFamilyInfo($pdo, $familyId, $userId);
        if (!$info) sendError('Family not found', 404);
        sendJson($info);
    } catch (Exception $e) {
        sendError('Failed to get family', 500, $e->getMessage());
    }
}

function handleInviteMember($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    rateLimit('inviteMember', 10, 3600);
    try {
        $stmt = $pdo->prepare('SELECT role FROM family_members WHERE family_id = ? AND user_id = ?');
        $stmt->execute([$familyId, $userId]);
        $m = $stmt->fetch();
        if (!$m || $m['role'] !== 'owner') sendError('Only the family owner can invite', 403);
        $code = generateInviteCode($pdo);
        $stmt = $pdo->prepare('UPDATE families SET invite_code = ?, invite_expires_at = NULL WHERE id = ?');
        $stmt->execute([$code, $familyId]);
        sendJson([
            'success' => true,
            'invite_code' => $code,
            'invite_link' => SITE_BASE_URL . '/?invite=' . $code
        ]);
    } catch (Exception $e) {
        sendError('Failed to create invite', 500, $e->getMessage());
    }
}

function handleJoinFamily($pdo, $data) {
    $userId = getUserId();
    $code = strtoupper(trim($data['code'] ?? ''));
    if (!preg_match('/^[0-9A-Z]{6}$/', $code)) sendError('Invalid invite code (6 characters)', 400);

    $displayName = isset($data['display_name']) ? trim($data['display_name']) : '';
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id, invite_expires_at FROM families WHERE invite_code = ? LIMIT 1 FOR UPDATE');
        $stmt->execute([$code]);
        $family = $stmt->fetch();
        if (!$family) sendError('Invite code not found', 404);
        if ($family['invite_expires_at'] && strtotime($family['invite_expires_at']) < time()) sendError('Invite code expired', 410);
        $familyId = (int)$family['id'];

        // 已在家庭中的处理：仅当现有家庭是「solo 家庭」（自己一人且为 owner）时允许转换加入；
        // 否则必须先退出当前家庭（owner 需先移除其他成员）。
        $currentFid = getFamilyIdOfUser($pdo, $userId);
        if ($currentFid === $familyId) sendError('You are already in this family', 409);
        if ($currentFid) {
            $stmt = $pdo->prepare('SELECT role FROM family_members WHERE family_id = ? AND user_id = ?');
            $stmt->execute([$currentFid, $userId]);
            $me = $stmt->fetch();
            $stmt = $pdo->prepare('SELECT COUNT(*) AS cnt FROM family_members WHERE family_id = ?');
            $stmt->execute([$currentFid]);
            $cnt = (int)$stmt->fetch()['cnt'];
            if (!($me && $me['role'] === 'owner' && $cnt === 1)) {
                sendError('You are already in a family. Leave it first.', 409);
            }
            // 先把数据迁移到新家庭，再解散旧的 solo 家庭（profiles.family_id 是 ON DELETE CASCADE，
            // 顺序必须是：迁移 → 删除旧家庭，否则档案会被级联删除）
            $stmt = $pdo->prepare('UPDATE profiles SET family_id = ? WHERE user_id = ?');
            $stmt->execute([$familyId, $userId]);
            $stmt = $pdo->prepare('UPDATE behaviors b JOIN profiles p ON b.profile_id = p.id SET b.family_id = ? WHERE p.user_id = ?');
            $stmt->execute([$familyId, $userId]);
            $stmt = $pdo->prepare('UPDATE gifts g JOIN profiles p ON g.profile_id = p.id SET g.family_id = ? WHERE p.user_id = ?');
            $stmt->execute([$familyId, $userId]);
            $stmt = $pdo->prepare('UPDATE redeemed_gifts r JOIN profiles p ON r.profile_id = p.id SET r.family_id = ? WHERE p.user_id = ?');
            $stmt->execute([$familyId, $userId]);
            $stmt = $pdo->prepare('UPDATE milestones SET family_id = ? WHERE family_id = ?');
            $stmt->execute([$familyId, $currentFid]);
            $stmt = $pdo->prepare('UPDATE analytics_events SET family_id = ? WHERE family_id = ?');
            $stmt->execute([$familyId, $currentFid]);
            $stmt = $pdo->prepare('DELETE FROM family_members WHERE family_id = ?');
            $stmt->execute([$currentFid]);
            $stmt = $pdo->prepare('DELETE FROM families WHERE id = ?');
            $stmt->execute([$currentFid]);
        }

        $stmt = $pdo->prepare('SELECT COUNT(*) AS cnt FROM family_members WHERE family_id = ?');
        $stmt->execute([$familyId]);
        if ((int)$stmt->fetch()['cnt'] >= FAMILY_MAX_MEMBERS) sendError('Family is full (max ' . FAMILY_MAX_MEMBERS . ')', 403);

        if ($displayName === '' || strlen($displayName) > 60) {
            $stmt = $pdo->prepare('SELECT email FROM users WHERE id = ?');
            $stmt->execute([$userId]);
            $u = $stmt->fetch();
            $displayName = $u ? explode('@', $u['email'])[0] : '成员';
        }

        $stmt = $pdo->prepare('INSERT INTO family_members (family_id, user_id, role, display_name) VALUES (?, ?, "member", ?)');
        $stmt->execute([$familyId, $userId, $displayName]);

        // move the joining user's existing profiles + their records into the new family (preserve data)
        // (solo 家庭转换时上方已迁移；此处兜底覆盖无家庭/普通加入场景)
        $stmt = $pdo->prepare('UPDATE profiles SET family_id = ? WHERE user_id = ? AND family_id <> ?');
        $stmt->execute([$familyId, $userId, $familyId]);
        $stmt = $pdo->prepare('UPDATE behaviors b JOIN profiles p ON b.profile_id = p.id SET b.family_id = ? WHERE p.user_id = ? AND b.family_id <> ?');
        $stmt->execute([$familyId, $userId, $familyId]);
        $stmt = $pdo->prepare('UPDATE gifts g JOIN profiles p ON g.profile_id = p.id SET g.family_id = ? WHERE p.user_id = ? AND g.family_id <> ?');
        $stmt->execute([$familyId, $userId, $familyId]);
        $stmt = $pdo->prepare('UPDATE redeemed_gifts r JOIN profiles p ON r.profile_id = p.id SET r.family_id = ? WHERE p.user_id = ? AND r.family_id <> ?');
        $stmt->execute([$familyId, $userId, $familyId]);

        $pdo->commit();
        sendJson(getFamilyInfo($pdo, $familyId, $userId));
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        sendError('Failed to join family', 500, $e->getMessage());
    }
}

function handleRemoveMember($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $targetId = isset($data['user_id']) ? (int)$data['user_id'] : 0;
    if ($targetId <= 0) sendError('Invalid member', 400);
    if ($targetId === (int)$userId) sendError('Use leave instead of removing yourself', 400);
    try {
        $stmt = $pdo->prepare('SELECT role FROM family_members WHERE family_id = ? AND user_id = ?');
        $stmt->execute([$familyId, $userId]);
        $m = $stmt->fetch();
        if (!$m || $m['role'] !== 'owner') sendError('Only the family owner can remove members', 403);
        $stmt = $pdo->prepare('DELETE FROM family_members WHERE family_id = ? AND user_id = ?');
        $stmt->execute([$familyId, $targetId]);
        if ($stmt->rowCount() === 0) sendError('Member not found', 404);
        // The removed member's profiles stay in the family (shared assets); they lose access.
        sendJson(['success' => true]);
    } catch (Exception $e) {
        sendError('Failed to remove member', 500, $e->getMessage());
    }
}

function handleLeaveFamily($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    try {
        $stmt = $pdo->prepare('SELECT role FROM family_members WHERE family_id = ? AND user_id = ?');
        $stmt->execute([$familyId, $userId]);
        $m = $stmt->fetch();
        if (!$m) sendError('You are not in this family', 404);
        if ($m['role'] === 'owner') sendError('Owner cannot leave. Remove other members or transfer ownership first.', 400);
        $stmt = $pdo->prepare('DELETE FROM family_members WHERE family_id = ? AND user_id = ?');
        $stmt->execute([$familyId, $userId]);
        // The member's profiles stay in the family (shared). They lose access.
        sendJson(['success' => true, 'left' => true]);
    } catch (Exception $e) {
        sendError('Failed to leave family', 500, $e->getMessage());
    }
}

function handleUpdateMemberName($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $name = trim($data['display_name'] ?? '');
    if ($name === '' || strlen($name) > 60) sendError('Invalid display name', 400);
    try {
        $stmt = $pdo->prepare('UPDATE family_members SET display_name = ? WHERE family_id = ? AND user_id = ?');
        $stmt->execute([$name, $familyId, $userId]);
        sendJson(['success' => true, 'display_name' => $name]);
    } catch (Exception $e) {
        sendError('Failed to update name', 500, $e->getMessage());
    }
}

// 埋点插入辅助（内部使用；失败静默，不打断主流程）
function trackEvent($pdo, $userId, $event, $meta = null) {
    if (!in_array($event, TRACK_ALLOWED_EVENTS, true)) return;
    try {
        if ($meta !== null && !is_array($meta)) $meta = null;
        if ($meta !== null) {
            $encoded = json_encode($meta, JSON_UNESCAPED_UNICODE);
            if ($encoded === false || strlen($encoded) > 2000) $meta = null;
        }
        // 首启埋点幂等：同一 user_id 只记一次（跨浏览器/设备去重），保证留存/漏斗基准准确
        if ($event === 'first_session') {
            $chk = $pdo->prepare('SELECT 1 FROM analytics_events WHERE user_id = ? AND event = ? LIMIT 1');
            $chk->execute([$userId, $event]);
            if ($chk->fetch()) return;
        }
        $familyId = getFamilyIdOfUser($pdo, $userId);
        $stmt = $pdo->prepare('INSERT INTO analytics_events (user_id, family_id, event, meta) VALUES (?, ?, ?, ?)');
        $stmt->execute([
            $userId,
            $familyId,
            $event,
            $meta === null ? null : json_encode($meta, JSON_UNESCAPED_UNICODE)
        ]);
    } catch (Throwable $e) {
        // analytics must never break core features
    }
}

function handleTrackEvent($pdo, $data) {
    try {
    $userId = getUserId();
    rateLimit('track', 120, 60); // generous: up to 120 events / minute / IP
    $event = trim($data['event'] ?? '');
    if ($event === '' || !in_array($event, TRACK_ALLOWED_EVENTS, true)) {
        sendError('Invalid event', 400);
    }
    trackEvent($pdo, $userId, $event, $data['meta'] ?? null);
    sendJson(['success' => true]);
    } catch (Throwable $e) {
        sendError('Failed to record event', 500, $e->getMessage());
    }
}

// ─────────────────────────────────────────────
// V2 全人版愿望清单体系 (2026-08-13)
// 三层模型：类别（8 大素养）/ 愿望 / 打卡；机制：努力定价、退出协议、角色徽章
// ─────────────────────────────────────────────

// 努力定价：体验型 1-2 星 / 坚持型 3-5 星 / 挑战型 5-10 星；星数 = 目标天数 × 难度系数
function v2StarsFor($type, $days, $coef) {
    $minMap = ['experience' => 1, 'persistence' => 3, 'challenge' => 5];
    $maxMap = ['experience' => 2, 'persistence' => 5, 'challenge' => 10];
    $min = $minMap[$type] ?? 1;
    $max = $maxMap[$type] ?? 10;
    $days = max(0, (int)$days);
    $coef = max(0.5, min(2.0, (float)$coef));
    if ($days <= 0) return $min;
    return max($min, min($max, (int)round($days * $coef)));
}

// 打卡连续天数（以今天或昨天为锚点）+ 阶段：建立 1-6 / 稳定 7-20 / 内化 ≥21
function v2WishStreakInfo($pdo, $wishId) {
    $stmt = $pdo->prepare('SELECT checkin_date FROM checkins WHERE wish_id = ? ORDER BY checkin_date DESC');
    $stmt->execute([$wishId]);
    $dates = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (!$dates) return ['streak' => 0, 'stage' => 'building'];

    $set = array_flip($dates);
    $anchor = date('Y-m-d');
    if (!isset($set[$anchor])) {
        $anchor = date('Y-m-d', strtotime('-1 day'));
        if (!isset($set[$anchor])) return ['streak' => 0, 'stage' => 'building'];
    }
    $streak = 0;
    $cursor = new DateTime($anchor);
    while (isset($set[$cursor->format('Y-m-d')])) {
        $streak++;
        $cursor->modify('-1 day');
    }
    $stage = $streak >= 21 ? 'internalizing' : ($streak >= 7 ? 'stable' : 'building');
    return ['streak' => $streak, 'stage' => $stage];
}

// 计算并持久化角色徽章；返回全部 9 枚徽章状态（rose_<cat> ×8 + rose_all_rounder + rose_persist_21）
function v2ComputeBadges($pdo, $familyId, $profileId, $userId) {
    $counts = array_fill_keys(V2_CATEGORIES, 0);
    $stmt = $pdo->prepare('SELECT dimension, COUNT(*) c FROM behaviors WHERE family_id = ? AND profile_id = ? AND dimension IS NOT NULL AND dimension <> \'\' GROUP BY dimension');
    $stmt->execute([$familyId, $profileId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (isset($counts[$row['dimension']])) $counts[$row['dimension']] = (int)$row['c'];
    }

    $achieved = array_fill_keys(V2_CATEGORIES, 0);
    $stmt = $pdo->prepare('SELECT category, COUNT(*) c FROM wishes WHERE family_id = ? AND profile_id = ? AND status = \'achieved\' GROUP BY category');
    $stmt->execute([$familyId, $profileId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (isset($achieved[$row['category']])) $achieved[$row['category']] = (int)$row['c'];
    }

    $stmt = $pdo->prepare('SELECT COUNT(DISTINCT wish_id) c FROM checkins WHERE family_id = ? AND profile_id = ? AND wish_id IS NOT NULL');
    $stmt->execute([$familyId, $profileId]);
    $distinctCheckinWishes = (int)$stmt->fetch(PDO::FETCH_COLUMN);

    // 21 天长期坚持徽章：任意一个愿望打过 ≥21 次卡
    $stmt = $pdo->prepare('SELECT wish_id, COUNT(*) c FROM checkins WHERE family_id = ? AND profile_id = ? AND wish_id IS NOT NULL GROUP BY wish_id HAVING c >= 21 LIMIT 1');
    $stmt->execute([$familyId, $profileId]);
    $persist21 = $stmt->fetch(PDO::FETCH_ASSOC) !== false;
    // 21 天坚持进度：取单个愿望的最高连续打卡次数（用于徽章墙展示"已坚持 X/21 天"）
    $stmt = $pdo->prepare('SELECT MAX(c) max_c FROM (SELECT COUNT(*) c FROM checkins WHERE family_id = ? AND profile_id = ? AND wish_id IS NOT NULL GROUP BY wish_id) t');
    $stmt->execute([$familyId, $profileId]);
    $persist21Max = (int)($stmt->fetchColumn() ?: 0);

    $covered = 0;
    $badges = [];
    foreach (V2_CATEGORIES as $cat) {
        // 素养称号 = 持续积累（行为记录 ×1 + 达成愿望 ×3，≥4 分 = 成长级），非一次性点亮
        $unlocked = $counts[$cat] + $achieved[$cat] * 3 >= 4;
        if ($unlocked) $covered++;
        $badges['rose_' . $cat] = ['unlocked' => $unlocked, 'unlocked_at' => null];
    }
    $allRounder = $covered >= 6;
    $badges['rose_all_rounder'] = ['unlocked' => $allRounder, 'unlocked_at' => null, 'progress' => $covered, 'target' => 6];
    $badges['rose_persist_21'] = ['unlocked' => $persist21, 'unlocked_at' => null, 'progress' => $persist21Max, 'target' => 21];

    // 好友之星徽章：邀请家人加入后由 handleRegister 发放，长期荣誉
    $stmt = $pdo->prepare('SELECT 1 FROM user_badges WHERE family_id = ? AND profile_id = ? AND badge_code = ? LIMIT 1');
    $stmt->execute([$familyId, $profileId, 'invite_friend']);
    $badges['invite_friend'] = ['unlocked' => (bool)$stmt->fetch(PDO::FETCH_COLUMN), 'unlocked_at' => null];
    // 家庭新成员徽章：被邀请人注册时自动获得（荣誉）
    $stmt->execute([$familyId, $profileId, 'invite_member']);
    $badges['invite_member'] = ['unlocked' => (bool)$stmt->fetch(PDO::FETCH_COLUMN), 'unlocked_at' => null];

    // 首启成长徽章：完成激活清单 4 步（命名/目标/打卡/兑换），实时检测
    // 命名：profile.name 非默认；目标：至少 1 个愿望；打卡：至少 1 次 checkin 或 wish.today_checked；兑换：至少 1 次 redeemed_gifts
    $stmt = $pdo->prepare('SELECT name FROM profiles WHERE id = ? LIMIT 1');
    $stmt->execute([$profileId]);
    $profileNameRow = $stmt->fetch(PDO::FETCH_ASSOC);
    $isNamed = $profileNameRow && !empty($profileNameRow['name']) && $profileNameRow['name'] !== '孩子';
    $hasWish = false;
    foreach ($counts as $cat => $c) { if ($c > 0 || (isset($achieved[$cat]) && $achieved[$cat] > 0)) { $hasWish = true; break; } }
    if (!$hasWish) {
        // 检查 wishes 表中是否有任何非空目标（counts/achieved 只统计有 dimension/category 的，可能漏掉纯未分类愿望）
        $stmt = $pdo->prepare('SELECT 1 FROM wishes WHERE family_id = ? AND profile_id = ? LIMIT 1');
        $stmt->execute([$familyId, $profileId]);
        $hasWish = (bool)$stmt->fetch(PDO::FETCH_COLUMN);
    }
    $hasCheckin = $distinctCheckinWishes > 0;
    $stmt = $pdo->prepare('SELECT 1 FROM redeemed_gifts WHERE family_id = ? AND profile_id = ? LIMIT 1');
    $stmt->execute([$familyId, $profileId]);
    $hasRedeem = (bool)$stmt->fetch(PDO::FETCH_COLUMN);
    $firstStepCount = (int)$isNamed + (int)$hasWish + (int)$hasCheckin + (int)$hasRedeem;
    $badges['first_step'] = ['unlocked' => $firstStepCount >= 4, 'unlocked_at' => null, 'progress' => $firstStepCount, 'target' => 4];

    // 持久化已解锁徽章
    $stmt = $pdo->prepare('INSERT IGNORE INTO user_badges (family_id, profile_id, user_id, badge_code) VALUES (?, ?, ?, ?)');
    $unlockedAt = date('Y-m-d H:i:s');
    $newBadges = 0;
    foreach ($badges as $code => $info) {
        if ($info['unlocked']) {
            $stmt->execute([$familyId, $profileId, $userId, $code]);
            if ($stmt->rowCount() > 0) $newBadges++;
            $badges[$code]['unlocked_at'] = $unlockedAt;
        }
    }
    // 新徽章解锁奖励：每枚 +20 分（INSERT IGNORE 保证只对首次解锁发放）
    if ($newBadges > 0) {
        $badgeBonus = $newBadges * 20;
        $stmt = $pdo->prepare('UPDATE profiles SET current_points = current_points + ?, total_points = total_points + ? WHERE id = ?');
        $stmt->execute([$badgeBonus, $badgeBonus, $profileId]);
    }
    return $badges;
}

// 计算愿望进度：体验型按积分（stars×20），坚持/挑战型按打卡进度
function v2WishProgress($pdo, $wish, $currentPoints) {
    $streakInfo = v2WishStreakInfo($pdo, $wish['id']);
    if ($wish['status'] === 'achieved') {
        $progress = 1.0;
    } elseif ($wish['wish_type'] === 'experience') {
        $target = (int)$wish['points_target'];
        $progress = $target > 0 ? min(1.0, $currentPoints / $target) : 0;
    } else {
        $target = max(1, (int)$wish['persistence_days']);
        $progress = min(1.0, $streakInfo['streak'] / $target);
    }
    return [
        'progress' => round($progress * 100),
        'streak' => $streakInfo['streak'],
        'stage' => $streakInfo['stage'],
        'points_target' => (int)$wish['points_target']
    ];
}

// 概览：一次拉取仪表盘全部数据（玫瑰覆盖 / 愿望 / 主打瓣 / 指标 / 徽章）
function handleGetV2Overview($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);

    $stmt = $pdo->prepare('SELECT id, name, avatar, color, current_points, total_points, budget_cap FROM profiles WHERE id = ? AND family_id = ?');
    $stmt->execute([$profileId, $familyId]);
    $profile = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$profile) sendError('Profile not found', 404);

    $stmt = $pdo->prepare('SELECT * FROM wishes WHERE family_id = ? AND profile_id = ? ORDER BY status ASC, created_at DESC');
    $stmt->execute([$familyId, $profileId]);
    $wishes = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // —— 批量取打卡数据（消除每愿望 3 条的 N+1）——
    $wishIds = array_map('intval', array_column($wishes, 'id'));
    $cntByWish = [];
    $datesByWish = [];
    if ($wishIds) {
        // ① 精确累计打卡次数（服务端聚合，不受时间窗限制）
        $ph = implode(',', array_fill(0, count($wishIds), '?'));
        $stmt = $pdo->prepare("SELECT wish_id, COUNT(*) c FROM checkins WHERE wish_id IN ($ph) GROUP BY wish_id");
        $stmt->execute($wishIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cntByWish[(int)$row['wish_id']] = (int)$row['c'];
        }
        // ② 连续天数只需最近一年内的日期集合（streak 从今天往回数，进度按 persistence_days 封顶）
        $stmt = $pdo->prepare("SELECT wish_id, checkin_date FROM checkins WHERE wish_id IN ($ph) AND checkin_date >= DATE_SUB(CURDATE(), INTERVAL 1 YEAR)");
        $stmt->execute($wishIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $datesByWish[(int)$row['wish_id']][$row['checkin_date']] = true;
        }
    }
    $today = date('Y-m-d');
    foreach ($wishes as &$w) {
        $wid = (int)$w['id'];
        $w['checkin_count'] = $cntByWish[$wid] ?? 0;
        $w['today_checked'] = isset($datesByWish[$wid][$today]);
        // 纯 PHP 算连续天数（替代逐愿望 v2WishStreakInfo 查询）
        $streak = 0;
        if (!empty($datesByWish[$wid])) {
            $anchor = isset($datesByWish[$wid][$today]) ? $today : date('Y-m-d', strtotime('-1 day'));
            if (isset($datesByWish[$wid][$anchor])) {
                $cursor = new DateTime($anchor);
                while (isset($datesByWish[$wid][$cursor->format('Y-m-d')])) {
                    $streak++;
                    $cursor->modify('-1 day');
                }
            }
        }
        $stage = $streak >= 21 ? 'internalizing' : ($streak >= 7 ? 'stable' : 'building');
        $w['streak'] = $streak;
        $w['stage'] = $stage;
        if ($w['status'] === 'achieved') {
            $progress = 1.0;
        } elseif ($w['wish_type'] === 'experience') {
            $target = (int)$w['points_target'];
            $progress = $target > 0 ? min(1.0, (int)$profile['current_points'] / $target) : 0;
        } else {
            $target = max(1, (int)$w['persistence_days']);
            $progress = min(1.0, $streak / $target);
        }
        $w['progress'] = round($progress * 100);
        $w['internalized'] = $w['wish_type'] !== 'experience' && $w['checkin_count'] >= max(1, (int)$w['persistence_days']);
    }
    unset($w);

    // —— 玫瑰覆盖：每类行为数 + 达成愿望数（8 类 × 2 条 → 2 条 GROUP BY）——
    $behByCat = array_fill_keys(V2_CATEGORIES, 0);
    $stmt = $pdo->prepare("SELECT dimension, COUNT(*) c FROM behaviors WHERE family_id = ? AND profile_id = ? AND dimension IS NOT NULL AND dimension <> '' GROUP BY dimension");
    $stmt->execute([$familyId, $profileId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (isset($behByCat[$row['dimension']])) $behByCat[$row['dimension']] = (int)$row['c'];
    }
    $achByCat = array_fill_keys(V2_CATEGORIES, 0);
    $stmt = $pdo->prepare("SELECT category, COUNT(*) c FROM wishes WHERE family_id = ? AND profile_id = ? AND status = 'achieved' GROUP BY category");
    $stmt->execute([$familyId, $profileId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (isset($achByCat[$row['category']])) $achByCat[$row['category']] = (int)$row['c'];
    }
    $coverage = [];
    foreach (V2_CATEGORIES as $cat) {
        $beh = $behByCat[$cat];
        $ach = $achByCat[$cat];
        $coverage[$cat] = ['behaviors' => $beh, 'wishes_achieved' => $ach, 'active' => $beh > 0 || $ach > 0];
    }

    $month = date('Y-m');
    $stmt = $pdo->prepare('SELECT category FROM monthly_focus WHERE profile_id = ? AND focus_month = ?');
    $stmt->execute([$profileId, $month]);
    $focus = $stmt->fetch(PDO::FETCH_COLUMN) ?: null;

    $weekStart = date('Y-m-d', strtotime('monday this week'));
    $stmt = $pdo->prepare('SELECT category, level, note FROM growth_indicators WHERE profile_id = ? AND week_start = ?');
    $stmt->execute([$profileId, $weekStart]);
    $indicators = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $badges = v2ComputeBadges($pdo, $familyId, $profileId, $userId);

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM checkins WHERE family_id = ? AND profile_id = ?');
    $stmt->execute([$familyId, $profileId]);
    $totalCheckins = (int)$stmt->fetch(PDO::FETCH_COLUMN);

    trackEvent($pdo, $userId, 'v2_view', ['profile_id' => $profileId]);
    sendJson([
        'success' => true,
        'profile' => $profile,
        'wishes' => $wishes,
        'coverage' => $coverage,
        'focus' => $focus,
        'month' => $month,
        'indicators' => $indicators,
        'week_start' => $weekStart,
        'badges' => $badges,
        'total_checkins' => $totalCheckins
    ]);
}

function handleAddWish($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);

    $title = trim($data['title'] ?? '');
    $category = $data['category'] ?? 'self_drive';
    $wishType = $data['wish_type'] ?? 'experience';
    if ($title === '') sendError('Title required', 400);
    if (strlen($title) > 255) sendError('Title too long', 400);
    if (!in_array($category, V2_CATEGORIES, true)) sendError('Invalid category', 400);
    if (!in_array($wishType, V2_EFFORT_TYPES, true)) sendError('Invalid wish_type', 400);

    $days = max(0, (int)($data['persistence_days'] ?? 0));
    if ($days > 365) sendError('Days out of range', 400);
    $coef = max(0.5, min(2.0, (float)($data['difficulty_coef'] ?? 1.0)));
    $stars = v2StarsFor($wishType, $days, $coef);
    $pointsTarget = $wishType === 'experience' ? $stars * 20 : 0;

    $related = $data['related_categories'] ?? '';
    if (is_array($related)) $related = implode(',', array_slice($related, 0, 2));
    if (!is_string($related)) $related = '';

    $stmt = $pdo->prepare('INSERT INTO wishes (family_id, profile_id, user_id, category, related_categories, title, description, wish_type, persistence_days, difficulty_coef, stars, effort_label, points_target, image_url, original_url) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute([
        $familyId, $profileId, $userId,
        $category,
        $related !== '' ? substr($related, 0, 255) : null,
        $title,
        isset($data['description']) ? trim((string)$data['description']) : '',
        $wishType, $days, $coef, $stars,
        $wishType, $pointsTarget,
        isset($data['image_url']) ? trim((string)$data['image_url']) : '',
        isset($data['original_url']) ? trim((string)$data['original_url']) : ''
    ]);
    $id = (int)$pdo->lastInsertId();

    trackEvent($pdo, $userId, 'add_wish', ['profile_id' => $profileId, 'wish_type' => $wishType, 'stars' => $stars]);
    sendJson(['success' => true, 'id' => $id, 'stars' => $stars, 'points_target' => $pointsTarget, 'effort_type' => $wishType]);
}

function handleUpdateWish($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) sendError('Wish id required', 400);

    $stmt = $pdo->prepare('SELECT * FROM wishes WHERE id = ? AND profile_id = ? AND family_id = ?');
    $stmt->execute([$id, $profileId, $familyId]);
    $wish = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$wish) sendError('Wish not found', 404);

    $title = isset($data['title']) ? trim((string)$data['title']) : $wish['title'];
    $category = isset($data['category']) ? $data['category'] : $wish['category'];
    $wishType = isset($data['wish_type']) ? $data['wish_type'] : $wish['wish_type'];
    if ($title === '') sendError('Title required', 400);
    if (!in_array($category, V2_CATEGORIES, true)) sendError('Invalid category', 400);
    if (!in_array($wishType, V2_EFFORT_TYPES, true)) sendError('Invalid wish_type', 400);

    $days = max(0, (int)($data['persistence_days'] ?? $wish['persistence_days']));
    $coef = max(0.5, min(2.0, (float)($data['difficulty_coef'] ?? $wish['difficulty_coef'])));
    $stars = v2StarsFor($wishType, $days, $coef);
    $pointsTarget = $wishType === 'experience' ? $stars * 20 : 0;

    $stmt = $pdo->prepare('UPDATE wishes SET title = ?, category = ?, description = ?, wish_type = ?, persistence_days = ?, difficulty_coef = ?, stars = ?, points_target = ?, related_categories = ? WHERE id = ? AND profile_id = ? AND family_id = ?');
    $stmt->execute([
        $title, $category,
        isset($data['description']) ? trim((string)$data['description']) : $wish['description'],
        $wishType, $days, $coef, $stars, $pointsTarget,
        isset($data['related_categories']) ? substr(trim((string)$data['related_categories']), 0, 255) : $wish['related_categories'],
        $id, $profileId, $familyId
    ]);
    sendJson(['success' => true, 'stars' => $stars, 'points_target' => $pointsTarget]);
}

function handleDeleteWish($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) sendError('Wish id required', 400);
    $stmt = $pdo->prepare('DELETE FROM wishes WHERE id = ? AND profile_id = ? AND family_id = ?');
    $stmt->execute([$id, $profileId, $familyId]);
    sendJson(['success' => true]);
}

// 达成愿望：退出协议（撤卡是荣耀）+ 里程碑记录 + 徽章解锁
function handleCompleteWish($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) sendError('Wish id required', 400);

    $stmt = $pdo->prepare('SELECT * FROM wishes WHERE id = ? AND profile_id = ? AND family_id = ?');
    $stmt->execute([$id, $profileId, $familyId]);
    $wish = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$wish) sendError('Wish not found', 404);
    if ($wish['status'] === 'achieved') sendError('Wish already achieved', 400);

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('UPDATE wishes SET status = \'achieved\', achieved_at = NOW() WHERE id = ?');
        $stmt->execute([$id]);
        // 达成奖励：愿望星数 × 20 分（一次性）
        $bonus = max(1, (int)$wish['stars']) * 20;
        $stmt = $pdo->prepare('UPDATE profiles SET current_points = current_points + ?, total_points = total_points + ? WHERE id = ?');
        $stmt->execute([$bonus, $bonus, $profileId]);
        // 写入里程碑（成长纪念册联动）
        $stmt = $pdo->prepare('INSERT INTO milestones (family_id, profile_id, user_id, category, title, detail, occurred_on) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([
            $familyId, $profileId, $userId,
            '成长',
            $wish['title'],
            '愿望达成：' . $wish['title'] . '（' . $wish['wish_type'] . ' / ' . $wish['stars'] . ' 星 / +' . $bonus . ' 分）',
            date('Y-m-d')
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        sendError('Failed to complete wish', 500, $e->getMessage());
    }

    $profileRow = v2FetchProfilePoints($pdo, $profileId);
    $badges = v2ComputeBadges($pdo, $familyId, $profileId, $userId);
    trackEvent($pdo, $userId, 'complete_wish', ['profile_id' => $profileId, 'wish_id' => $id, 'wish_type' => $wish['wish_type']]);
    sendJson(['success' => true, 'points_awarded' => $bonus, 'current_points' => $profileRow['current_points'], 'total_points' => $profileRow['total_points'], 'badges' => $badges]);
}

// 读取档案当前积分（积分引擎用）
function v2FetchProfilePoints($pdo, $profileId) {
    $stmt = $pdo->prepare('SELECT current_points, total_points FROM profiles WHERE id = ?');
    $stmt->execute([$profileId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? $row : ['current_points' => 0, 'total_points' => 0];
}

function handleAddCheckin($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);
    addCheckinFor($pdo, $userId, $familyId, $profileId, $data, 'add_checkin');
}

// 打卡主体（家长端与孩子端共用）。唯一键 uniq_wish_date 天然保证「一天一亮」。
// 孩子端走同一条链路，行为与家长端完全一致，不用另写一份容易跑偏的副本。
function addCheckinFor($pdo, $userId, $familyId, $profileId, $data, $event = 'add_checkin') {
    $wishId = (int)($data['wish_id'] ?? 0);
    if ($wishId <= 0) sendError('Wish id required', 400);

    $stmt = $pdo->prepare('SELECT * FROM wishes WHERE id = ? AND profile_id = ? AND family_id = ? AND status = \'active\'');
    $stmt->execute([$wishId, $profileId, $familyId]);
    $wish = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$wish) sendError('Wish not found or already achieved', 404);
    if ($wish['wish_type'] === 'experience') sendError('Experience wishes do not require check-ins', 400);

    $checkinDate = isset($data['date']) ? trim((string)$data['date']) : date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $checkinDate)) sendError('Invalid date', 400);

    // 补卡限制：不能补未来日期；最多补最近 7 天（含今天）
    $targetTs = strtotime($checkinDate);
    $todayTs = strtotime(date('Y-m-d'));
    if ($targetTs > $todayTs) sendError('Cannot check in for a future date', 400);
    if ($targetTs < strtotime('-6 days', $todayTs)) sendError('Check-in only allowed within the last 7 days', 400);

    try {
        $stmt = $pdo->prepare('INSERT INTO checkins (family_id, profile_id, user_id, wish_id, checkin_date, note) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([
            $familyId, $profileId, $userId, $wishId, $checkinDate,
            isset($data['note']) ? substr(trim((string)$data['note']), 0, 500) : null
        ]);
    } catch (PDOException $e) {
        // 仅唯一键冲突（uniq_wish_date，errno 1062）才算重复打卡；FK 冲突等其他 23000 继续抛出
        if (($e->errorInfo[1] ?? 0) == 1062) sendError('Already checked in today', 409);
        throw $e;
    }

    // 打卡奖励：每次 +5 分（每愿望每天限 1 次）
    $checkinPoints = 5;
    $stmt = $pdo->prepare('UPDATE profiles SET current_points = current_points + ?, total_points = total_points + ? WHERE id = ? AND family_id = ?');
    $stmt->execute([$checkinPoints, $checkinPoints, $profileId, $familyId]);

    $info = v2WishStreakInfo($pdo, $wishId);
    $internalized = $info['streak'] >= max(1, (int)$wish['persistence_days']);
    v2ComputeBadges($pdo, $familyId, $profileId, $userId);
    $profileRow = v2FetchProfilePoints($pdo, $profileId);

    trackEvent($pdo, $userId, $event, ['profile_id' => $profileId, 'wish_id' => $wishId, 'internalized' => $internalized]);
    sendJson([
        'success' => true, 'streak' => $info['streak'], 'stage' => $info['stage'], 'internalized' => $internalized,
        'points_awarded' => $checkinPoints, 'current_points' => $profileRow['current_points'], 'total_points' => $profileRow['total_points']
    ]);
}

function handleGetCheckins($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);
    $wishId = (int)($data['wish_id'] ?? 0);

    if ($wishId > 0) {
        $stmt = $pdo->prepare('SELECT c.wish_id, c.checkin_date, c.note, c.created_at FROM checkins c WHERE c.wish_id = ? AND c.profile_id = ? ORDER BY c.checkin_date DESC LIMIT 400');
        $stmt->execute([$wishId, $profileId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        // wish_id 供前端按目标判断「哪几天已打卡 / 哪几天漏了」（首页近 7 天点阵与补卡提示）
        $stmt = $pdo->prepare('SELECT c.wish_id, c.checkin_date, c.note, c.created_at, w.title AS wish_title FROM checkins c LEFT JOIN wishes w ON w.id = c.wish_id WHERE c.profile_id = ? AND c.family_id = ? ORDER BY c.checkin_date DESC LIMIT 200');
        $stmt->execute([$profileId, $familyId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    sendJson(['success' => true, 'checkins' => $rows]);
}

function handleSetMonthlyFocus($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);
    $category = $data['category'] ?? '';
    if (!in_array($category, V2_CATEGORIES, true)) sendError('Invalid category', 400);
    $month = isset($data['month']) ? trim((string)$data['month']) : date('Y-m');
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) sendError('Invalid month', 400);

    $stmt = $pdo->prepare('INSERT INTO monthly_focus (family_id, profile_id, user_id, category, focus_month) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE category = VALUES(category), updated_at = NOW()');
    $stmt->execute([$familyId, $profileId, $userId, $category, $month]);

    trackEvent($pdo, $userId, 'set_focus', ['profile_id' => $profileId, 'category' => $category]);
    sendJson(['success' => true, 'category' => $category, 'month' => $month]);
}

function handleAddGrowthIndicator($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);
    $category = $data['category'] ?? '';
    $level = $data['level'] ?? '';
    if (!in_array($category, V2_CATEGORIES, true)) sendError('Invalid category', 400);
    if (!in_array($level, ['sprout', 'growing', 'bloom'], true)) sendError('Invalid level', 400);
    $weekStart = isset($data['week_start']) ? trim((string)$data['week_start']) : date('Y-m-d', strtotime('monday this week'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $weekStart)) sendError('Invalid week_start', 400);

    $stmt = $pdo->prepare('INSERT INTO growth_indicators (family_id, profile_id, user_id, category, level, week_start, note) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE level = VALUES(level), note = VALUES(note), updated_at = NOW()');
    $stmt->execute([
        $familyId, $profileId, $userId, $category, $level, $weekStart,
        isset($data['note']) ? substr(trim((string)$data['note']), 0, 500) : null
    ]);

    trackEvent($pdo, $userId, 'growth_indicator_add', ['profile_id' => $profileId, 'category' => $category, 'level' => $level]);
    sendJson(['success' => true]);
}

function handleGetBadges($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);
    $badges = v2ComputeBadges($pdo, $familyId, $profileId, $userId);
    sendJson(['success' => true, 'badges' => $badges]);
}

// ── Web Push：保存/移除订阅 + 每日打卡提醒 ──
function handleSavePushSubscription($pdo, $data) {
    $userId = getUserId();
    requireFamilyMember($pdo, $userId);
    $enabled = !empty($data['enabled']);
    $sub = $data['subscription'] ?? null;
    $entry = wp_subs_get($userId);
    if (!$entry) $entry = ['enabled' => false, 'sub' => null, 'last_sent_date' => null];
    if ($enabled && is_array($sub) && !empty($sub['endpoint'])) {
        $endpoint = (string)$sub['endpoint'];
        if (strlen($endpoint) > 2048) sendError('Invalid subscription', 400);
        $keys = [
            'p256dh' => isset($sub['keys']['p256dh']) ? substr((string)$sub['keys']['p256dh'], 0, 256) : '',
            'auth' => isset($sub['keys']['auth']) ? substr((string)$sub['keys']['auth'], 0, 128) : ''
        ];
        if (empty($keys['p256dh']) || empty($keys['auth'])) sendError('Invalid subscription keys', 400);
        $entry['enabled'] = true;
        $entry['sub'] = ['endpoint' => $endpoint, 'keys' => $keys];
    } else {
        $entry['enabled'] = false;
        $entry['sub'] = null;
    }
    wp_subs_put($userId, $entry);
    trackEvent($pdo, $userId, 'push_subscription', ['enabled' => $enabled ? 1 : 0]);
    sendJson(['success' => true, 'enabled' => $enabled]);
}

function handleSendDailyReminder($pdo, $data) {
    $userId = getUserId();
    requireFamilyMember($pdo, $userId);
    $result = wp_tryRemind($pdo, $userId);
    sendJson(['success' => true, 'result' => $result]);
}

function handleSendAllDailyReminders($pdo, $data) {
    // cron 专用：需 PUSH_CRON_KEY 密钥（hPanel 定时任务每小时调一次）
    $key = $data['key'] ?? ($_GET['key'] ?? '');
    $expect = defined('PUSH_CRON_KEY') ? PUSH_CRON_KEY : '';
    if (!$expect || !hash_equals($expect, (string)$key)) {
        sendJson(['success' => false, 'error' => 'Unauthorized'], 401);
    }
    $sent = wp_remindAll($pdo);
    sendJson(['success' => true, 'sent' => $sent]);
}

// ══════════════════════════════════════════════════════════════════
//  孩子端（kid page）+ 家长月报  —— 见 discussion.md 11.9 / 11.10 / 11.11
//  设计底线：娃永远不输密码/不登录；家长零操作；留声绝不给星星。
// ══════════════════════════════════════════════════════════════════

// 一次性长链接：家长态，生成新票（同时作废旧票）
function handleSetupKidLink($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);
    if (!$profileId) sendError('请先创建一个孩子档案', 400);

    try {
        $pdo->beginTransaction();
        // 作废旧票：同一账号最多保留 1 张有效（重新生成 = 旧平板当场打不开）
        $stmt = $pdo->prepare("UPDATE kid_links SET status = 'revoked', consumed_at = NOW()
            WHERE family_id = ? AND status = 'active'");
        $stmt->execute([$familyId]);

        $raw = random_bytes(32);
        $code = bin2hex($raw); // 64 hex chars ≈ 256bit，穷举不可行
        $stmt = $pdo->prepare("INSERT INTO kid_links (family_id, profile_id, user_id, token_hash, status, created_at)
            VALUES (?, ?, ?, ?, 'active', NOW())");
        $stmt->execute([$familyId, $profileId, $userId, hash('sha256', $code)]);

        // 版本号 +1 → 历史 kid token 全部失效（共享平板丢了的唯一处理动作）
        $stmt = $pdo->prepare('UPDATE users SET kid_token_version = kid_token_version + 1 WHERE id = ?');
        $stmt->execute([$userId]);

        $pdo->commit();
        sendJson([
            'success' => true,
            'url' => rtrim(SITE_BASE_URL, '/') . '/kid.html?k=' . $code,
            'code' => $code,
            'profile_id' => (int)$profileId
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        sendError('Failed to create kid link', 500, $e->getMessage());
    }
}

// 免登录：长链接换孩子会话（一次性票，换完立刻作废）
function handleRedeemKidLink($pdo, $data) {
    $code = trim((string)($_GET['k'] ?? $data['k'] ?? ''));
    if ($code === '' || !preg_match('/^[a-f0-9]{64}$/', $code)) {
        sendError('This link is not valid. Ask a grown-up for a fresh one.', 403);
    }
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT id, family_id, profile_id FROM kid_links
            WHERE token_hash = ? AND status = 'active' LIMIT 1 FOR UPDATE");
        $stmt->execute([hash('sha256', $code)]);
        $link = $stmt->fetch();
        if (!$link) {
            $pdo->rollBack();
            sendError('This link is not valid. Ask a grown-up for a fresh one.', 403);
        }

        // 取该 profile 属主（家长）的 id 与 kid_token_version 一起签发
        $stmt = $pdo->prepare('SELECT u.id AS user_id, u.kid_token_version FROM profiles p
            JOIN users u ON u.id = p.user_id
            WHERE p.id = ? AND p.family_id = ? LIMIT 1');
        $stmt->execute([$link['profile_id'], $link['family_id']]);
        $userRow = $stmt->fetch();
        if (!$userRow) {
            $pdo->rollBack();
            sendError('This link is not valid.', 403);
        }

        // 一次性：消费掉（票只在换会话那一瞬间有效）
        $stmt = $pdo->prepare("UPDATE kid_links SET status = 'consumed', consumed_at = NOW() WHERE id = ?");
        $stmt->execute([$link['id']]);
        $pdo->commit();

        // 低权限、实质不过期（失效靠家长主动作废，见 11.7）
        $token = generateToken(
            (int)$userRow['user_id'],
            '',
            KID_TOKEN_TTL,
            ['kid' => 1, 'profile_id' => (int)$link['profile_id'], 'kid_token_version' => (int)$userRow['kid_token_version']]
        );
        sendJson(['success' => true, 'token' => $token]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        sendError('Failed to activate the kid page', 500, $e->getMessage());
    }
}

// 娃的"今天"：今日可打卡的花、已亮没亮、还差几颗、能换什么
function handleKidStatus($pdo, $data) {
    $kid = requireKid($pdo, $data);
    $today = date('Y-m-d');
    try {
        $stmt = $pdo->prepare('SELECT current_points, total_points, name FROM profiles WHERE id = ? LIMIT 1');
        $stmt->execute([$kid['profile_id']]);
        $profile = $stmt->fetch();

        $stmt = $pdo->prepare("SELECT id, title, wish_type, persistence_days, category, stars FROM wishes
            WHERE family_id = ? AND profile_id = ? AND status = 'active' ORDER BY id ASC");
        $stmt->execute([$kid['family_id'], $kid['profile_id']]);
        $wishes = $stmt->fetchAll();

        $stmt = $pdo->prepare('SELECT wish_id FROM checkins WHERE profile_id = ? AND checkin_date = ?');
        $stmt->execute([$kid['profile_id'], $today]);
        $doneWishIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        $flowers = [];
        foreach ($wishes as $w) {
            $flowers[] = [
                'wish_id' => (int)$w['id'],
                'title' => $w['title'],
                'wish_type' => $w['wish_type'],
                'done' => in_array((int)$w['id'], $doneWishIds, true),
                'streak' => v2WishStreakInfo($pdo, (int)$w['id'])['streak']
            ];
        }

        $stmt = $pdo->prepare('SELECT id, name, points, image_url FROM gifts
            WHERE family_id = ? AND profile_id = ? ORDER BY points ASC LIMIT 20');
        $stmt->execute([$kid['family_id'], $kid['profile_id']]);
        $gifts = $stmt->fetchAll();

        sendJson([
            'success' => true,
            'today' => $today,
            'child_name' => $profile['name'] ?? '',
            'current_points' => (int)($profile['current_points'] ?? 0),
            'total_points' => (int)($profile['total_points'] ?? 0),
            'streak' => kidOverallStreak($pdo, $kid['profile_id']),
            'flowers' => $flowers,
            'gifts' => $gifts
        ]);
    } catch (Exception $e) {
        sendError('Failed to load today', 500, $e->getMessage());
    }
}

// 整体连续打卡天数（不限单朵花）：该孩子有打卡记录的连续天数（今天/昨天为锚）
function kidOverallStreak($pdo, $profileId) {
    $stmt = $pdo->prepare('SELECT DISTINCT checkin_date FROM checkins WHERE profile_id = ? AND checkin_date <= CURDATE() ORDER BY checkin_date DESC');
    $stmt->execute([$profileId]);
    $dates = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (!$dates) return 0;
    $set = array_flip($dates);
    $anchor = date('Y-m-d');
    if (!isset($set[$anchor])) {
        $anchor = date('Y-m-d', strtotime('-1 day'));
        if (!isset($set[$anchor])) return 0;
    }
    $streak = 0;
    $cursor = new DateTime($anchor);
    while (isset($set[$cursor->format('Y-m-d')])) {
        $streak++;
        $cursor->modify('-1 day');
    }
    return $streak;
}

// 娃自己记一笔（今天额外做的好事）：默认 +3，1–20 可调，立即计分，无家长确认
function handleKidAdd($pdo, $data) {
    $kid = requireKid($pdo, $data);
    $description = isset($data['description']) ? trim($data['description']) : '';
    if ($description === '') sendError('写一句刚刚做了什么吧', 400);
    if (mb_strlen($description, 'UTF-8') > 200) $description = mb_substr($description, 0, 200, 'UTF-8');
    $points = isset($data['points']) ? (int)$data['points'] : 3;
    if ($points < 1) $points = 1;
    if ($points > 20) $points = 20;
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('INSERT INTO behaviors (user_id, family_id, profile_id, description, points, dimension, effort_type, related_categories, wish_id) VALUES (?, ?, ?, ?, ?, NULL, NULL, NULL, NULL)');
        $stmt->execute([$kid['user_id'], $kid['family_id'], $kid['profile_id'], $description, $points]);
        $stmt = $pdo->prepare('UPDATE profiles SET current_points = GREATEST(0, current_points + ?), total_points = total_points + ?, updated_at = NOW() WHERE id = ? AND family_id = ?');
        $stmt->execute([$points, $points, $kid['profile_id'], $kid['family_id']]);
        $stmt = $pdo->prepare('SELECT current_points, total_points FROM profiles WHERE id = ? AND family_id = ?');
        $stmt->execute([$kid['profile_id'], $kid['family_id']]);
        $profile = $stmt->fetch();
        $pdo->commit();
        sendJson(['success' => true, 'current_points' => (int)$profile['current_points'], 'total_points' => (int)$profile['total_points']]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        sendError('Failed to add', 500, $e->getMessage());
    }
}

// 娃按花打卡（+5 分与家长端同一条链路；uniq_wish_date 保证一天一亮）
function handleKidCheckin($pdo, $data) {
    $kid = requireKid($pdo, $data);
    addCheckinFor($pdo, $kid['user_id'], $kid['family_id'], $kid['profile_id'], $data, 'kid_checkin');
}

// 娃自己发起兑换（本来就无家长确认环节，抬入口即可）
function handleKidRedeem($pdo, $data) {
    $kid = requireKid($pdo, $data);
    $giftId = (int)($data['gift_id'] ?? 0);
    redeemGiftFor($pdo, $kid['user_id'], $kid['family_id'], $kid['profile_id'], $giftId);
}

// 「说一句」：只落文字，绝不给星星（给了就变回贿赂机，见 11.11 红线）
function handleKidSay($pdo, $data) {
    $kid = requireKid($pdo, $data);
    $content = trim((string)($data['content'] ?? ''));
    if ($content === '') sendError('说点什么吧', 400);
    if (mb_strlen($content) > 200) sendError('太长了，短一点', 400);
    try {
        $stmt = $pdo->prepare('INSERT INTO child_voice (family_id, profile_id, user_id, content, recorded_on) VALUES (?, ?, ?, ?, CURDATE())');
        $stmt->execute([$kid['family_id'], $kid['profile_id'], $kid['user_id'], $content]);
        sendJson(['success' => true, 'id' => (int)$pdo->lastInsertId()], 201);
    } catch (Exception $e) {
        sendError('Failed to save', 500, $e->getMessage());
    }
}

// 家长月报（v1 的桥）：用真实行为数据自动织，家长零记录
function handleMonthlyReport($pdo, $data) {
    $userId = getUserId();
    $familyId = requireFamilyMember($pdo, $userId);
    $profileId = resolveProfileId($pdo, $familyId, $userId, $data);

    $month = preg_match('/^\d{4}-\d{2}$/', (string)($data['month'] ?? '')) ? $data['month'] : date('Y-m');
    $from = $month . '-01';
    $to = date('Y-m-t', strtotime($from));

    try {
        $stmt = $pdo->prepare("SELECT c.checkin_date, c.wish_id, w.title AS wish_title, c.note
            FROM checkins c LEFT JOIN wishes w ON w.id = c.wish_id
            WHERE c.family_id = ? AND c.profile_id = ? AND c.checkin_date BETWEEN ? AND ? ORDER BY c.checkin_date ASC");
        $stmt->execute([$familyId, $profileId, $from, $to]);
        $checkins = $stmt->fetchAll();

        $stmt = $pdo->prepare('SELECT id, title, wish_type, persistence_days, status FROM wishes
            WHERE family_id = ? AND profile_id = ? ORDER BY id ASC');
        $stmt->execute([$familyId, $profileId]);
        $wishes = $stmt->fetchAll();
        foreach ($wishes as &$w) {
            $info = v2WishStreakInfo($pdo, (int)$w['id']);
            $w['streak_now'] = $info['streak'];
            $w['stage'] = $info['stage'];
            $w['internalized'] = $info['streak'] >= max(1, (int)$w['persistence_days']);
        }
        unset($w);

        $stmt = $pdo->prepare('SELECT id, name, points, redeem_date FROM redeemed_gifts
            WHERE family_id = ? AND profile_id = ? AND redeem_date BETWEEN ? AND ? ORDER BY redeem_date ASC');
        $stmt->execute([$familyId, $profileId, $from, $to]);
        $redeemed = $stmt->fetchAll();

        $stmt = $pdo->prepare('SELECT content, recorded_on FROM child_voice
            WHERE family_id = ? AND profile_id = ? AND recorded_on BETWEEN ? AND ? ORDER BY recorded_on DESC LIMIT 50');
        $stmt->execute([$familyId, $profileId, $from, $to]);
        $voice = $stmt->fetchAll();

        // 按天聚合（前端直接画日历格）
        $byDay = [];
        foreach ($checkins as $c) {
            $d = $c['checkin_date'];
            if (!isset($byDay[$d])) $byDay[$d] = ['date' => $d, 'count' => 0, 'titles' => []];
            $byDay[$d]['count']++;
            if ($c['wish_title']) $byDay[$d]['titles'][] = $c['wish_title'];
        }

        sendJson([
            'success' => true,
            'month' => $month,
            'profile_id' => (int)$profileId,
            'days' => array_values($byDay),
            'total_checkins' => count($checkins),
            'active_days' => count($byDay),
            'wishes' => $wishes,
            'redeemed' => $redeemed,
            'voice' => $voice
        ]);
    } catch (Exception $e) {
        sendError('Failed to build report', 500, $e->getMessage());
    }
}
