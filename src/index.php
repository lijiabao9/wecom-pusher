<?php
// ==========================
// 配置（支持环境变量，多应用与多机器人）
// ==========================
define('KEY', getenv('KEY') ?: 'set_a_key');
define('TIMEZONE', getenv('TIMEZONE') ?: 'Asia/Shanghai');

// 企业微信【全局企业ID】
define('WECOM_CID', getenv('WECOM_CID') ?: '');

// 企业微信【多应用】配置：'[{"id": 1000002, "secret": "sec111"}, {"id": 1000003, "secret": "sec222"}]'
$apps_json = getenv('WECOM_APPS') ?: '[]';
define('WECOM_APPS', json_decode($apps_json, true) ?: []);

// 企业微信【多机器人】配置："key1,key2"
$robots_str = getenv('WECOM_ROBOTS') ?: '';
define('WECOM_ROBOTS', $robots_str ? explode(',', $robots_str) : []);

// 应用消息重复检查，接口参数透传
define('APP_ENABLE_DUPLICATE_CHECK', (int)(getenv('APP_ENABLE_DUPLICATE_CHECK') ?: 0));
define('APP_DUPLICATE_CHECK_INTERVAL', (int)(getenv('APP_DUPLICATE_CHECK_INTERVAL') ?: 1800));

// 全局默认消息接收人（留空则为 null，统一用逗号分隔字符串存储）
$default_touser_env = getenv('WECOM_TOUSER_DEFAULT');
define('WECOM_TOUSER_DEFAULT', ($default_touser_env !== false && trim($default_touser_env) !== '') ? trim($default_touser_env) : null);

// Redis 配置
define('REDIS_ON', getenv('REDIS_ON') === '1' || getenv('REDIS_ON') === 'true');
define('REDIS_HOST', getenv('REDIS_HOST') ?: 'redis');
define('REDIS_PORT', (int)(getenv('REDIS_PORT') ?: 6379));
define('REDIS_EXPIRED', (int)(getenv('REDIS_EXPIRED') ?: 7000));
define('REDIS_KEY_PREFIX', getenv('REDIS_KEY_PREFIX') ?: 'wecom_access_token:');

// ==========================
// 路由与入口
// ==========================
date_default_timezone_set(TIMEZONE);
header('Content-Type: application/json; charset=UTF-8');

// 解析路由路径
$request_uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$path = rtrim($request_uri, '/');

// 健康检查
if ($path === '/health') {
    http_response_code(200);
    echo json_encode([
        'status' => 'UP',
        'time'   => date('Y-m-d H:i:s')
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// 请求方法校验：只允许 GET 和 POST
$method = $_SERVER['REQUEST_METHOD'];
if (!in_array($method, ['GET', 'POST'], true)) {
    respond(405, 'method_not_allowed', "The requested method {$method} is not allowed.");
}

// 获取请求参数
if ($method === 'POST') {
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true);
    $params = is_array($json) ? $json : $_POST;
} else {
    $params = $_GET;
}

// 鉴权
if (empty($params['key']) || $params['key'] !== KEY) {
    respond(401, 'unauthorized', 'invalid or missing key');
}

// 路由分发
switch ($path) {
    case '/app':
        handle_app_push($params);
        break;
    case '/robot':
        handle_robot_push($params);
        break;
    default:
        respond(404, 'not_found', 'route not found');
}

// ==========================
// 核心业务逻辑处理器
// ==========================

/**
 * 处理应用消息推送
 */
function handle_app_push($params)
{
    if (empty(WECOM_CID)) {
        respond(500, 'server_error', 'global WECOM_CID is not configured');
    }
    if (empty(WECOM_APPS)) {
        respond(500, 'server_error', 'no apps configured in environment');
    }

    $index = isset($params['index']) ? (int)$params['index'] : 0;
    if (!isset(WECOM_APPS[$index])) {
        respond(400, 'bad_request', "app index [{$index}] not found");
    }

    $app = WECOM_APPS[$index];
    $msg = $params['msg'] ?? $params['message'] ?? '';

    if (!is_string($msg) || trim($msg) === '') {
        respond(400, 'bad_request', 'empty message');
    }

    $finalMessage = build_text_template('🔔', $params);

    // 1. 先从请求参数获取逗号分隔的字符串进行解析
    $user_array = parse_touser_csv($params['touser'] ?? null);

    if (empty($user_array)) {
        // 2. 为空就解析全局环境变量
        $user_array = parse_touser_csv(WECOM_TOUSER_DEFAULT);
    }

    // 3. 还是为空，那就设置为 null。但应用消息底层不传 touser 会报错，故安全回落到官方识别的 '@all'
    $touser_string = empty($user_array) ? '@all' : implode('|', $user_array);

    $res = send_app($app['id'], $app['secret'], $touser_string, $finalMessage);

    http_response_code(200);
    echo $res;
    exit;
}

/**
 * 处理机器人消息推送
 */
function handle_robot_push($params)
{
    if (empty(WECOM_ROBOTS)) {
        respond(500, 'server_error', 'no robots configured in environment');
    }

    $index = isset($params['index']) ? (int)$params['index'] : 0;
    if (!isset(WECOM_ROBOTS[$index])) {
        respond(400, 'bad_request', "robot index [{$index}] not found");
    }

    $robot_key = WECOM_ROBOTS[$index];
    $msg = $params['msg'] ?? $params['message'] ?? '';

    if (!is_string($msg) || trim($msg) === '') {
        respond(400, 'bad_request', 'empty message');
    }

    $finalMessage = build_text_template('🤖', $params);

    // 1. 先从请求参数获取逗号分隔的字符串进行解析
    $mentioned_list = parse_touser_csv($params['touser'] ?? null);

    if (empty($mentioned_list)) {
        // 2. 为空就解析全局环境变量
        $mentioned_list = parse_touser_csv(WECOM_TOUSER_DEFAULT);
    }

    // 3. 还是为空，设置为 null。调机器人接口时不传 mentioned_list 参数，即群内全员可见但不单独强提醒艾特
    if (empty($mentioned_list)) {
        $mentioned_list = null;
    }

    $res = send_robot($robot_key, $finalMessage, $mentioned_list);

    http_response_code(200);
    echo $res;
    exit;
}

// ==========================
// 企微 API 通信函数
// ==========================

function send_app($agent_id, $secret, $touser_string, $text, $retry = true)
{
    $redis_key = REDIS_KEY_PREFIX . $agent_id;
    $access_token = REDIS_ON ? redis()->get($redis_key) : false;

    if (!$access_token) {
        $url = "https://qyapi.weixin.qq.com/cgi-bin/gettoken?corpid=" . urlencode(WECOM_CID) . "&corpsecret=" . urlencode($secret);
        $info = @json_decode(file_get_contents($url), true);

        if (empty($info['access_token'])) {
            return json_encode(['error' => 'get token failed', 'info' => $info], JSON_UNESCAPED_UNICODE);
        }

        $access_token = $info['access_token'];
        if (REDIS_ON) {
            redis()->setex($redis_key, REDIS_EXPIRED, $access_token);
        }
    }

    $send_url = "https://qyapi.weixin.qq.com/cgi-bin/message/send?access_token=" . urlencode($access_token);
    $data = [
        'touser' => $touser_string,
        'agentid' => (int)$agent_id,
        'msgtype' => 'text',
        'text' => ['content' => $text],
        'duplicate_check_interval' => APP_DUPLICATE_CHECK_INTERVAL,
        'enable_duplicate_check' => APP_ENABLE_DUPLICATE_CHECK
    ];

    $res = curl_post_json($send_url, $data);
    $res_arr = json_decode($res, true);

    if (!empty($res_arr['errcode']) && in_array($res_arr['errcode'], [42001, 40014]) && $retry) {
        if (REDIS_ON) {
            redis()->del($redis_key);
        }
        return send_app($agent_id, $secret, $touser_string, $text, false);
    }

    return $res;
}

function send_robot($robot_key, $text, $mentioned_list = null)
{
    $url = "https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=" . urlencode($robot_key);
    $data = [
        'msgtype' => 'text',
        'text' => [
            'content' => $text
        ]
    ];

    // 如果判断为 null，完全不传 mentioned_list 参数
    if ($mentioned_list !== null) {
        $data['text']['mentioned_list'] = $mentioned_list;
    }

    return curl_post_json($url, $data);
}

// ==========================
// 辅助工具函数
// ==========================

/**
 * 严格按照逗号分隔的格式解析 touser 字符串为干净的数组
 */
function parse_touser_csv($raw_touser): array
{
    if (empty($raw_touser) || !is_string($raw_touser)) {
        return [];
    }

    $array = explode(',', $raw_touser);

    return array_filter(array_map('trim', $array), function ($value) {
        return $value !== '';
    });
}

function build_text_template($icon, $params): string
{
    $title = trim($params['title'] ?? '消息提醒');
    $msg = trim($params['msg'] ?? $params['message'] ?? '');
    $from = trim($params['from'] ?? 'WeCom Pusher');
    $time = date('Y-m-d H:i:s');

    return "{$icon} {$title}"
        . "\n——————————\n\n"
        . "{$msg}"
        . "\n\n────────────\n"
        . "🕒 At {$time}\n"
        . "📦 By {$from}";
}

function redis()
{
    static $r = null;
    if ($r === null) {
        $r = new Redis();
        $r->connect(REDIS_HOST, REDIS_PORT, 1.5);
    }
    return $r;
}

function curl_post_json($url, $data)
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($data, JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT => 5
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    return $res ?: json_encode(['error' => 'curl failed']);
}

/**
 * 错误拦截返回
 */
function respond($code, $error, $msg)
{
    http_response_code($code);
    echo json_encode([
        'error' => $error,
        'msg'   => $msg,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}