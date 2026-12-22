<?php
/**
 * 문의를 메일함 두 곳으로 보낸다.
 * 이름, 메일, 전화번호, 내용은 서버에 저장하지 않는다. 번호, 시각, 성공 여부만 남긴다.
 */
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

ini_set('display_errors', '0');
ignore_user_abort(true);   // 보내는 도중 손님이 창을 닫아도 끝까지 보낸다.
set_time_limit(90);
date_default_timezone_set('Asia/Seoul');

const PRIVATE_DIR = __DIR__ . '/../private';
const LIMIT_PER_VISITOR = 5;    // 한 사람이 10분 동안 보낼 수 있는 수
const LIMIT_TOTAL = 60;         // 전체 1시간 동안 보낼 수 있는 수

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function respond(int $status, bool $ok, string $message, ?string $number = null): never
{
    http_response_code($status);
    if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $ok, 'message' => $message, 'number' => $number], JSON_UNESCAPED_UNICODE);
        exit;
    }
    // 자바스크립트가 꺼진 브라우저. 실패했다면 쓴 내용을 돌려준다.
    header('Content-Type: text/html; charset=utf-8');
    $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">',
        '<title>문의</title><link rel="stylesheet" href="style.css"><main class="w s"><h1>', $ok ? '문의가 접수됐습니다' : '문의를 보내지 못했습니다',
        '</h1><p>', $h($message), '</p>';
    if (!$ok && is_string($_POST['message'] ?? null) && $_POST['message'] !== '') {
        echo '<p>쓰신 내용입니다. 복사해 두세요.</p><textarea rows="10" readonly>', $h($_POST['message']), '</textarea>';
    }
    echo '<p><a class="b" href="./#contact">돌아가기</a></p></main></html>';
    exit;
}

/** 줄바꿈과 제어 문자를 없애 메일 제목 등에 다른 내용을 끼워 넣지 못하게 한다. */
function line(string $key, int $max): string
{
    $value = $_POST[$key] ?? '';
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) return '';
    return mb_substr(trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $value)), 0, $max);
}

/** 실패 까닭. 메일 서버의 답에는 주소가 섞일 수 있어 원문은 남기지 않는다. */
function reason(string $error): string
{
    $error = strtolower($error);
    return match (true) {
        str_contains($error, 'authenticat') => '로그인 실패',
        str_contains($error, 'connect') => '접속 실패',
        str_contains($error, 'from') => '보내는 주소 거부',
        str_contains($error, 'recipient') => '받는 주소 거부',
        default => '메일 서버 거부',
    };
}

/** @return string 성공하면 빈 문자열, 실패하면 까닭 */
function deliver(array $box, string $shop, string $subject, string $body, string $email, string $name): string
{
    try {
        foreach (['host', 'user', 'password', 'from', 'to'] as $key) {
            if (($box[$key] ?? '') === '') return '설정 빠짐';
        }
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $box['host'];
        $mail->Port = (int) $box['port'];
        $mail->SMTPAuth = true;
        $mail->Username = $box['user'];
        $mail->Password = $box['password'];
        $mail->SMTPSecure = $box['security'] === 'tls' ? PHPMailer::ENCRYPTION_STARTTLS : PHPMailer::ENCRYPTION_SMTPS;
        $mail->Timeout = 10;
        $mail->getSMTPInstance()->Timelimit = 15;
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->Encoding = PHPMailer::ENCODING_BASE64;
        $mail->setFrom($box['from'], $shop . ' 홈페이지');
        $mail->addAddress($box['to']);
        if ($email !== '') $mail->addReplyTo($email, $name);   // 손님이 메일을 적었으면 답장이 손님에게 간다.
        $mail->Subject = $subject;
        $mail->Body = $body;
        $mail->send();   // 메일 서버가 받았다고 답해야 예외 없이 끝난다.
        return '';
    } catch (Throwable $e) {
        return reason($e->getMessage());
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: ./#contact', true, 303);
    exit;
}

// 다른 사이트에서 몰래 보내는 요청을 막는다.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    $from = parse_url($origin);
    $given = ($from['host'] ?? '') . (isset($from['port']) ? ':' . $from['port'] : '');
    if (strcasecmp($given, $_SERVER['HTTP_HOST'] ?? '') !== 0) {
        respond(403, false, '이 홈페이지에서 보낸 요청이 아닙니다.');
    }
}
if (line('website', 100) !== '') {   // 사람 눈에 안 보이는 칸. 자동 프로그램이 채운다.
    respond(422, false, '자동 입력으로 보여 보내지 않았습니다. 전화로 알려주세요.');
}

$name = line('name', 40);
$email = line('email', 100);
$phone = line('phone', 20);
$kind = line('kind', 20);
$text = $_POST['message'] ?? '';
if (!is_string($text) || !mb_check_encoding($text, 'UTF-8')) $text = '';
$text = trim((string) preg_replace('/[^\P{C}\n\t]/u', '', str_replace(["\r\n", "\r"], "\n", $text)));
if ($name === '') respond(422, false, '이름을 써주세요.');
if (preg_match('/^[0-9+\-() .]{8,20}$/D', $phone) !== 1 || preg_match_all('/[0-9]/', $phone) < 8) respond(422, false, '답을 받을 전화번호를 정확히 써주세요.');
if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) respond(422, false, '메일 주소를 확인해 주세요. 메일로 답을 받지 않으시면 비워두셔도 됩니다.');
if ($text === '') respond(422, false, '문의 내용을 써주세요.');
if (mb_strlen($text) > 3000) respond(422, false, '내용은 3,000자까지 쓸 수 있습니다.');
if (($_POST['agree'] ?? '') !== '1') respond(422, false, '개인정보 수집에 동의해 주세요.');
$token = line('token', 64);
$token = hash('sha256', preg_match('/^[a-f0-9]{32}$/D', $token) === 1 ? $token : random_bytes(16));

$config = is_file(PRIVATE_DIR . '/config.php') ? require PRIVATE_DIR . '/config.php' : null;
if (!is_array($config) || empty($config['mailboxes'])) {
    respond(503, false, '문의 메일이 아직 준비되지 않았습니다. 전화로 알려주세요.');
}
foreach (['Exception', 'PHPMailer', 'SMTP'] as $class) require PRIVATE_DIR . '/phpmailer/' . $class . '.php';

// 번호는 한 번에 하나씩 붙인다. 앞사람 것이 끝날 때까지 기다린다.
$dir = PRIVATE_DIR . '/data';
$lock = @fopen($dir . '/lock', 'c');
if ($lock !== false) {
    $until = microtime(true) + 40;
    while (!flock($lock, LOCK_EX | LOCK_NB)) {
        if (microtime(true) > $until) respond(503, false, '문의가 몰려 보내지 못했습니다. 잠시 뒤 다시 보내주세요.');
        usleep(200000);
    }
}
$file = $dir . '/state.json';
$raw = is_file($file) ? file_get_contents($file) : null;
$state = is_string($raw) ? json_decode($raw, true) : null;
$usable = $lock !== false && is_writable($dir) && ($raw === null || is_array($state));
$state = is_array($state) ? $state : ['last' => 0, 'salt' => bin2hex(random_bytes(16)), 'items' => []];

/** 도중에 꺼져도 파일이 반쯤 쓰인 채 남지 않게 새로 쓰고 바꿔 끼운다. */
$save = static function (array $state) use ($file): bool {
    $json = json_encode($state, JSON_UNESCAPED_UNICODE);
    return $json !== false && @file_put_contents($file . '.new', $json) === strlen($json) && @rename($file . '.new', $file);
};

$now = time();
$visitor = substr(hash_hmac('sha256', date('Ymd') . ($_SERVER['REMOTE_ADDR'] ?? ''), $state['salt']), 0, 16);
$index = array_search($token, array_column($state['items'], 'token'), true);
if ($index !== false) {
    $item = $state['items'][$index];
    if ($item['ok']) respond(200, true, '문의가 접수됐습니다.', (string) $item['no']);   // 이미 보냈다. 두 번 보내지 않는다.
}
$mine = $total = 0;
foreach ($state['items'] as $old) {
    if ($old['at'] > $now - 3600) $total += $old['tries'];
    if ($old['at'] > $now - 600 && $old['who'] === $visitor) $mine += $old['tries'];
}
if ($mine >= LIMIT_PER_VISITOR || $total >= LIMIT_TOTAL) {
    respond(429, false, '짧은 시간에 너무 많이 보냈습니다. 10분 뒤 다시 보내거나 전화로 알려주세요.');
}
if ($index === false) {
    $state['items'][] = ['no' => ++$state['last'], 'at' => $now, 'token' => $token, 'who' => $visitor, 'tries' => 0, 'ok' => false, 'failed' => []];
    $index = array_key_last($state['items']);
}
$item = &$state['items'][$index];
$item['tries']++;
$usable = $usable && $save($state);   // 보내기 전에 번호부터 적는다. 도중에 멈춰도 빠진 번호로 드러난다.
$number = $usable ? (string) $item['no'] : date('md-His') . '-' . bin2hex(random_bytes(2));

// 주인이 빠진 문의를 알아볼 수 있게 지난 결과를 메일 끝에 붙인다.
$notes = [];
if (!$usable) {
    $notes[] = '번호를 기록하지 못했습니다. private/data 폴더의 쓰기 권한과 state.json 파일을 확인하세요.';
} else {
    for ($i = $index - 1; $i >= 0; $i--) {
        $old = $state['items'][$i];
        if ($old['ok']) {
            foreach ($old['failed'] as $box => $why) $notes[] = "{$old['no']}번은 {$box} 메일함에 못 보냈습니다({$why}).";
            break;
        }
        $notes[] = "{$old['no']}번은 메일을 보내지 못했습니다(" . date('n월 j일 H:i', $old['at']) . '). 손님에게는 실패했다고 알렸습니다.';
    }
}
$shop = (string) ($config['shop'] ?? '홈페이지');
$subject = "[{$shop} 문의 {$number}" . ($usable ? '번' : '') . "] {$kind} - {$name}";
$body = "문의 번호: {$number}\n받은 시각: " . date('Y-m-d H:i:s', $now) . "\n종류: {$kind}\n이름: {$name}\n전화번호: {$phone}\n메일: " . ($email === '' ? '적지 않음 (전화로 답해 주세요)' : $email) . "\n\n{$text}\n";

$failed = [];
$sent = 0;
foreach ($config['mailboxes'] as $i => $box) {
    $label = (string) ($box['name'] ?? $i + 1);
    $extra = $notes;
    foreach ($failed as $other => $why) $extra[] = "이 문의는 {$other} 메일함에 못 보냈습니다({$why}).";
    $why = deliver($box, $shop, $subject, $body . ($extra === [] ? '' : "\n----\n확인하세요\n- " . implode("\n- ", $extra) . "\n"), $email, $name);
    if ($why === '') $sent++;
    else $failed[$label] = $why;
}

if ($usable) {
    $item['ok'] = $sent > 0;
    $item['failed'] = $failed;
    unset($item);
    $state['items'] = array_slice($state['items'], -300);
    $save($state);
    $result = $failed === [] ? '모두 보냄' : ($sent > 0 ? '일부 실패: ' : '모두 실패: ') . implode(', ', array_map(static fn ($k, $v) => "$k $v", array_keys($failed), $failed));
    @file_put_contents($dir . '/log.txt', date('Y-m-d H:i:s') . "  {$number}번  {$result}\n", FILE_APPEND);
}
if ($sent === 0) {
    respond(502, false, '메일 서버에 문제가 있어 보내지 못했습니다. 잠시 뒤 다시 보내거나 전화로 알려주세요.');
}
respond(200, true, '문의가 접수됐습니다.', $number);
