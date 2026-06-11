<?php

function send_to_wecom($text, $wecom_cid, $agent_id, $secret, $touser = '@all')
{
    $tokenUrl = "https://qyapi.weixin.qq.com/cgi-bin/gettoken?corpid="
        . urlencode($wecom_cid)
        . "&corpsecret="
        . urlencode($secret);

    $info = json_decode(file_get_contents($tokenUrl), true);

    if (empty($info['access_token'])) {
        var_dump($info);
        return false;
    }

    $url = 'https://qyapi.weixin.qq.com/cgi-bin/message/send?access_token='
        . urlencode($info['access_token']);

    $data = [
        'touser' => $touser,
        'agentid' => $agent_id,
        'msgtype' => 'text',
        'text' => ['content' => $text],
    ];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($data, JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT => 5,
    ]);

    $res = curl_exec($ch);
    curl_close($ch);

    return $res;
}

// ===== 测试 =====
$result = send_to_wecom(
    'Ubuntu 26.04 服务器测试 ' . date('H:i:s'),
    '你的企业ID',
    '你的应用ID',
    '你的Secret'
);

var_dump($result);