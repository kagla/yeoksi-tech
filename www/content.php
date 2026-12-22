<?php
/**
 * private/menu-news.xlsx 에 적은 메뉴와 소식을 읽어 준다. 파일이 바뀌면 바로 다시 읽는다.
 * private/sheet.php 에 구글 시트 주소를 적은 탭은 구글 시트에서 읽는다.
 * content.php            읽어 둔 내용을 바로 준다.
 * content.php?refresh=1  1분이 지났으면 구글 시트를 다시 읽고 준다. 못 읽으면 마지막으로 읽은 내용을 준다.
 * content.php?check=1    주인이 보는 확인 화면. 바로 다시 읽는다.
 */
declare(strict_types=1);

ini_set('display_errors', '0');
ignore_user_abort(true);
set_time_limit(40);
date_default_timezone_set('Asia/Seoul');

const PRIVATE_DIR = __DIR__ . '/../private';
const BOOK = PRIVATE_DIR . '/menu-news.xlsx';
const GOOGLE = 'https://docs.google.com';
const MAX_BYTES = 500000;
const MAX_ROWS = 200;
const TABS = ['menu' => ['메뉴', '조명', '시공 사례', '꽃다발', '진료 비용'], 'news' => ['소식']];   // 엑셀 파일에서 찾는 탭 이름

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');

/** 주소창의 주소에서 시트와 탭 번호만 뽑아 읽을 주소를 만든다. */
function address(mixed $url): string
{
    if (!is_string($url) || preg_match('~^https://docs\.google\.com/spreadsheets/(?:u/\d+/)?d/([A-Za-z0-9_-]{20,})~', trim($url), $id) !== 1) return '';
    $gid = preg_match('/[#&?]gid=(\d+)/', $url, $m) === 1 ? $m[1] : '0';
    return GOOGLE . "/spreadsheets/d/{$id[1]}/export?format=csv&gid={$gid}";
}

/** @return array{0:string,1:string} 읽은 내용과 못 읽은 까닭 */
function download(string $url): array
{
    if (!function_exists('curl_init')) return ['', '호스팅에 PHP curl 확장이 없습니다. 호스팅 업체에 문의하세요.'];
    $body = '';
    $big = false;
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 4,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_WRITEFUNCTION => static function ($c, string $part) use (&$body, &$big): int {
            if (strlen($body) + strlen($part) > MAX_BYTES) { $big = true; return 0; }
            $body .= $part;
            return strlen($part);
        },
    ]);
    $done = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $type = strtolower((string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE));
    if ($big) return ['', '시트에 적힌 내용이 너무 많습니다.'];
    if ($done === false || $status === 0) return ['', '구글에 접속하지 못했습니다. 잠시 뒤 다시 확인하세요.'];
    if ($status === 401 || $status === 403 || ($status === 200 && !str_contains($type, 'text/csv'))) {
        return ['', '시트가 열려 있지 않습니다. 구글 시트의 공유에서 "링크가 있는 모든 사용자", "뷰어"로 바꾸세요.'];
    }
    if ($status === 400 || $status === 404 || $status === 410) return ['', '시트나 탭을 찾지 못했습니다. private/sheet.php 의 주소를 확인하세요.'];
    if ($status !== 200) return ['', "구글이 내용을 주지 않았습니다({$status}). 잠시 뒤 다시 확인하세요."];
    return [$body, ''];
}

/** 구글이 준 글을 줄과 칸으로 나눈다. */
function csv_lines(string $csv): array
{
    $csv = str_starts_with($csv, "\xEF\xBB\xBF") ? substr($csv, 3) : $csv;
    $in = fopen('php://temp', 'r+');
    fwrite($in, $csv);
    rewind($in);
    $lines = [];
    while (count($lines) <= MAX_ROWS && ($line = fgetcsv($in, null, ',', '"', '')) !== false) $lines[] = $line;
    return $lines;
}

/** xlsx는 zip으로 묶은 XML이다. PHP zip 확장이 없는 호스팅이 있어 직접 푼다. @return array<string,string>|null */
function unzip(string $raw): ?array
{
    $end = strrpos($raw, "PK\x05\x06");
    if ($end === false || strlen($raw) < $end + 22) return null;
    ['n' => $count, 'at' => $at] = unpack('vn/Vsize/Vat', $raw, $end + 10);
    $files = [];
    for ($i = 0; $i < $count && $i < 500; $i++) {
        if (substr($raw, $at, 4) !== "PK\x01\x02" || strlen($raw) < $at + 46) return null;
        $e = unpack('vmethod/Vtime/Vcrc/Vpacked/Vsize/vname/vextra/vnote/x8/Vstart', $raw, $at + 10);
        $name = substr($raw, $at + 46, $e['name']);
        $at += 46 + $e['name'] + $e['extra'] + $e['note'];
        if (preg_match('~^xl/.*\.(?:xml|rels)$~D', $name) !== 1 || $e['size'] > 5000000) continue;
        if (substr($raw, $e['start'], 4) !== "PK\x03\x04") return null;
        $head = unpack('vname/vextra', $raw, $e['start'] + 26);
        $data = substr($raw, $e['start'] + 30 + $head['name'] + $head['extra'], $e['packed']);
        if ($e['method'] === 8) $data = @gzinflate($data, 5000000);
        if (!is_string($data) || crc32($data) !== $e['crc']) return null;   // 올리다 끊긴 파일
        $files[$name] = $data;
    }
    return $files;
}

/** 엑셀 파일의 XML 한 조각. 이름 공간은 프로그램마다 달라서 떼고 읽는다. */
function part(array $zip, string $name): ?SimpleXMLElement
{
    if (!isset($zip[$name])) return null;
    $xml = preg_replace(['/\sxmlns(?::\w+)?="[^"]*"/', '~(</?)\w+:~', '/\s\w+:(\w+=")/'], ['', '$1', ' $1'], $zip[$name]);
    $xml = is_string($xml) ? @simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET) : false;
    return $xml === false ? null : $xml;
}

/** 글자 일부만 굵게 하면 조각으로 나뉘어 저장된다. 이어 붙인다. */
function words(?SimpleXMLElement $node): string
{
    if ($node === null) return '';
    $text = (string) $node->t;
    foreach ($node->r as $run) $text .= $run->t;
    return $text;
}

/** @return array{0:array,1:string} 엑셀 파일에서 탭 하나를 줄과 칸으로 나눈 것과 못 읽은 까닭 */
function book_lines(array $names): array
{
    if (!function_exists('gzinflate') || !function_exists('simplexml_load_string')) return [[], '호스팅에 PHP zlib 이나 simplexml 확장이 없습니다. 호스팅 업체에 문의하세요.'];
    $broken = 'menu-news.xlsx 파일을 열지 못했습니다. 끝까지 올라갔는지, 엑셀에서 xlsx로 저장했는지 확인하고 다시 올리세요.';
    if (filesize(BOOK) > 5000000) return [[], 'menu-news.xlsx 파일이 너무 큽니다. 사진을 넣었다면 지우세요.'];
    $zip = unzip((string) file_get_contents(BOOK));
    if ($zip === null) return [[], $broken];
    $book = part($zip, 'xl/workbook.xml');
    $links = part($zip, 'xl/_rels/workbook.xml.rels');
    if ($book === null || $links === null) return [[], $broken];
    $id = '';
    foreach ($book->sheets->sheet as $one) if ($id === '' && in_array(trim((string) $one['name']), $names, true)) $id = (string) $one['id'];
    if ($id === '') return [[], "menu-news.xlsx 에 \"" . implode('" 또는 "', $names) . "\" 탭이 없습니다. 탭 이름을 확인하세요."];
    $path = '';
    foreach ($links->Relationship as $link) if ((string) $link['Id'] === $id) $path = (string) $link['Target'];
    $sheet = part($zip, str_starts_with($path, '/') ? ltrim($path, '/') : 'xl/' . $path);
    if ($sheet === null) return [[], $broken];
    $shared = [];
    foreach (part($zip, 'xl/sharedStrings.xml')?->si ?? [] as $si) $shared[] = words($si);
    $from1904 = in_array((string) ($book->workbookPr['date1904'] ?? ''), ['1', 'true'], true);
    $lines = [];
    foreach ($sheet->sheetData->row as $row) {
        $line = [];
        $next = 0;
        foreach ($row->c as $c) {
            $at = $next;
            if (preg_match('/^([A-Z]{1,3})\d+$/', (string) $c['r'], $m) === 1) {
                $at = 0;
                foreach (str_split($m[1]) as $letter) $at = $at * 26 + ord($letter) - 64;
                $at--;
            }
            $next = $at + 1;
            if ($at > 50) break;
            $type = (string) $c['t'];
            $value = (string) $c->v;
            if ($type === 's') $value = $shared[(int) $value] ?? '';
            elseif ($type === 'inlineStr') $value = words($c->is);
            elseif ($type === 'e') $value = '';
            elseif ($type === '' || $type === 'n') $value = is_numeric($value) ? number($value, preg_replace('/\s+/u', '', (string) ($lines[0][$at] ?? '')), $from1904) : '';
            $line[$at] = $value;
        }
        if (implode('', $line) === '') continue;
        $lines[] = $line === [] ? [] : array_replace(array_fill(0, max(array_keys($line)) + 1, ''), $line);
        if (count($lines) > MAX_ROWS) break;
    }
    return [$lines, ''];
}

/** 엑셀은 날짜와 시각도 숫자로 저장한다. 어느 칸인지 보고 되돌린다. */
function number(string $value, string $head, bool $from1904): string
{
    $n = (float) $value;
    if (($head === '날짜' || $head === '내리는날') && $n >= 1 && $n < 200000) {
        return gmdate('Y-m-d', ((int) $n - 25569 + ($from1904 ? 1462 : 0)) * 86400);
    }
    if ($head === '시간' && $n > 0 && $n < 1) {
        $minutes = (int) round($n * 1440);
        $hour = intdiv($minutes, 60);
        return ($hour < 12 ? '오전 ' : '오후 ') . (($hour + 11) % 12 + 1) . '시' . ($minutes % 60 ? ' ' . $minutes % 60 . '분' : '');
    }
    return (string) round($n, 2);
}

/** 첫 줄의 제목을 이름으로 삼아 줄마다 묶는다. 칸 순서를 바꿔도 된다. */
function table(array $lines): array
{
    $head = array_map(static fn ($v) => preg_replace('/\s+/u', '', (string) $v), array_shift($lines) ?? []);
    $rows = [];
    foreach ($lines as $line) {
        $row = [];
        foreach ($head as $i => $key) {
            $value = trim(str_replace(["\r\n", "\r"], "\n", (string) ($line[$i] ?? '')));
            if ($key !== '' && !isset($row[$key])) $row[$key] = mb_substr($value, 0, 2000);
        }
        if (implode('', $row) !== '') $rows[] = $row;
    }
    return [$head, $rows];
}

/** 2026-12-25, 2026. 12. 25 처럼 적은 날짜. 읽지 못하면 빈 문자열. */
function day(string $text): string
{
    if (preg_match('/^(\d{4})\D+(\d{1,2})\D+(\d{1,2})\D*$/u', $text, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return '';
    return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
}

/** @return array{0:array,1:string,2:string[]} 내용, 못 쓰는 까닭, 주인이 볼 주의할 점 */
function menu(array $lines): array
{
    [$head, $rows] = table($lines);
    $priced = in_array('가격', $head, true);
    if (!in_array('이름', $head, true) || (!$priced && !in_array('사진', $head, true))) return [[], '목록 탭 첫 줄에 "이름"과 "가격" 칸이 없습니다. 첫 줄을 확인하세요.', []];
    $items = $warn = [];
    $group = '';
    foreach ($rows as $row) {
        if (($row['분류'] ?? '') !== '') $group = $row['분류'];   // 비워 두면 윗줄과 같은 분류로 본다.
        if ($row['이름'] === '' || ($row['상태'] ?? '') === '숨김') continue;
        if ($priced && $row['가격'] === '') $warn[] = "{$row['이름']}에 가격이 없습니다.";
        $items[] = [
            'group' => $group, 'time' => $row['시간'] ?? '', 'name' => $row['이름'], 'text' => $row['설명'] ?? '', 'price' => $row['가격'] ?? '',
            'photo' => preg_match('/^\d{1,2}$/D', $row['사진'] ?? '') === 1 ? (int) $row['사진'] : 0, 'soldout' => ($row['상태'] ?? '') === '품절',
        ];
    }
    return $items === [] ? [[], '목록 탭에 보여줄 줄이 없습니다.', []] : [$items, '', $warn];
}

function news(array $lines): array
{
    [$head, $rows] = table($lines);
    if (!in_array('제목', $head, true)) return [[], '소식 탭 첫 줄에 "제목" 칸이 없습니다. 첫 줄을 확인하세요.', []];
    $items = $warn = [];
    foreach ($rows as $row) {
        if ($row['제목'] === '' || ($row['상태'] ?? '') === '숨김') continue;
        $until = $row['내리는날'] ?? '';
        if ($until !== '' && day($until) === '') $warn[] = "\"{$row['제목']}\"의 내리는 날을 읽지 못해 계속 보여줍니다. 2026-12-25처럼 적으세요.";
        $date = $row['날짜'] ?? '';
        if ($date !== '' && day($date) === '') $warn[] = "\"{$row['제목']}\"의 날짜를 읽지 못해 맨 아래에 보여줍니다. 2026-12-25처럼 적으세요.";
        $items[] = ['day' => day($date), 'date' => $date, 'title' => $row['제목'], 'text' => $row['내용'] ?? '', 'top' => ($row['상태'] ?? '') === '맨 위' || ($row['상태'] ?? '') === '맨위', 'until' => day($until)];
    }
    usort($items, static fn ($a, $b) => strcmp($b['day'], $a['day']));   // 새 소식이 위로 온다.
    return [$items, '', $warn];
}

/** 내리는 날이 지난 소식을 빼고 열 개까지 준다. */
function current_news(array $items): array
{
    $today = date('Y-m-d');
    $items = array_filter($items, static fn ($n) => $n['until'] === '' || $n['until'] >= $today);
    return array_map(static function (array $n): array {
        $date = $n['date'];
        if ($n['day'] !== '') {
            [$y, $m, $d] = array_map('intval', explode('-', $n['day']));
            $date = ($y === (int) date('Y') ? '' : "{$y}년 ") . "{$m}월 {$d}일";
        }
        return ['date' => $date, 'title' => $n['title'], 'text' => $n['text'], 'top' => $n['top']];
    }, array_slice(array_values($items), 0, 10));
}

$file = PRIVATE_DIR . '/data/sheet.json';
/** 저장해 둔 내용. 읽는 곳을 바꿨으면 예전 내용은 버린다. */
$load = static function () use ($file, &$urls, &$tabs_in_book): array {
    $saved = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    $tried = is_array($saved) ? (int) ($saved['tried'] ?? 0) : 0;
    $tabs = [];
    foreach ($urls + array_fill_keys($tabs_in_book, 'xlsx') as $name => $url) {
        $tab = $saved['tabs'][$name] ?? null;
        $same = is_array($tab) && ($tab['source'] ?? '') === hash('sha256', $url);
        if (!$same && isset($urls[$name])) $tried = 0;
        $tabs[$name] = $same ? $tab : ['source' => hash('sha256', $url), 'stamp' => '', 'items' => null, 'at' => 0, 'error' => '', 'warn' => []];
    }
    return ['tried' => $tried, 'tabs' => $tabs];
};

$broken = '';
$urls = $tabs_in_book = [];
$labels = ['menu' => '목록', 'news' => '소식'];
try {
    $config = is_file(PRIVATE_DIR . '/sheet.php') ? require PRIVATE_DIR . '/sheet.php' : [];
    foreach (['menu', 'news'] as $name) {
        $given = is_array($config) ? ($config[$name] ?? '') : '';
        if ($given === '') continue;
        $url = address($given);
        if ($url === '') $broken = 'private/sheet.php 의 주소가 구글 시트 주소가 아닙니다. 주소창의 주소를 그대로 붙여 넣으세요.';
        else $urls[$name] = $url;
    }
} catch (Throwable) {
    $broken = 'private/sheet.php 를 읽지 못했습니다. 주소 앞뒤의 따옴표와 쉼표를 확인하세요.';
}

// 구글 시트 주소를 적지 않은 탭은 엑셀 파일에서 읽는다.
if (is_file(BOOK)) {
    foreach (array_keys($labels) as $name) if (($broken !== '' || !is_array($config ?? null) || ($config[$name] ?? '') === '') && !isset($urls[$name])) $tabs_in_book[] = $name;
}

/** 읽은 결과를 넣는다. 못 읽었으면 마지막으로 읽은 내용을 남긴다. */
$put = static function (array &$tab, string $name, array $lines, string $error): void {
    $items = $warn = [];
    if ($error === '') [$items, $error, $warn] = $name === 'menu' ? menu($lines) : news($lines);
    $tab['error'] = $error;
    if ($error === '') { $tab['items'] = $items; $tab['at'] = time(); $tab['warn'] = $warn; }
};
/** 도중에 꺼져도 파일이 반쯤 쓰인 채 남지 않게 새로 쓰고 바꿔 끼운다. */
$save = static function (array $state) use ($file): bool {
    $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    return $json !== false && @file_put_contents($file . '.new', $json) === strlen($json) && @rename($file . '.new', $file);
};

$check = isset($_GET['check']);
$state = $load();
$lock = null;
$unsaved = false;
$due = static fn (array $s): bool => $s['tried'] > time() || time() - $s['tried'] >= ($check ? 5 : 60);
if ($urls !== [] && ($check || isset($_GET['refresh'])) && $due($state)) {
    // 여러 손님이 한꺼번에 들어와도 한 번만 읽는다. 나머지는 저장해 둔 내용을 본다.
    $lock = @fopen(PRIVATE_DIR . '/data/sheet.lock', 'c');
    if ($lock === false || flock($lock, LOCK_EX | LOCK_NB)) {
        $state = $load();
        if ($due($state)) {
            foreach ($urls as $name => $url) {
                [$csv, $error] = download($url);
                $put($state['tabs'][$name], $name, $error === '' ? csv_lines($csv) : [], $error);
            }
            $state['tried'] = time();
            $unsaved = $lock === false || !$save($state);
        }
    }
}

// 엑셀 파일은 바뀌었을 때만 다시 읽는다. 파일이 깨졌으면 마지막으로 읽은 내용을 쓴다.
$stamp = $tabs_in_book === [] ? '' : implode('-', [filesize(BOOK), filemtime(BOOK), filectime(BOOK)]);
$read = array_filter($tabs_in_book, static fn (string $name): bool => $check || $state['tabs'][$name]['stamp'] !== $stamp);
if ($read !== []) {
    $lock ??= @fopen(PRIVATE_DIR . '/data/sheet.lock', 'c');
    $mine = $lock !== false && flock($lock, LOCK_EX | LOCK_NB);
    foreach ($read as $name) {
        try {
            [$lines, $error] = book_lines(TABS[$name]);
        } catch (Throwable) {
            [$lines, $error] = [[], 'menu-news.xlsx 파일을 읽지 못했습니다. 엑셀에서 xlsx로 다시 저장해 올리세요.'];
        }
        $put($state['tabs'][$name], $name, $lines, $error);
        $state['tabs'][$name]['stamp'] = $stamp;
    }
    if ($mine || $lock === false) $unsaved = !$save($state) || $unsaved;
}

if ($check) {
    header('Content-Type: text/html; charset=utf-8');
    $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">',
        '<title>메뉴와 소식 확인</title><link rel="stylesheet" href="style.css"><main class="w s sheet"><h1>메뉴와 소식 확인</h1>';
    if ($broken !== '') echo '<p><b>', $h($broken), '</b></p>';
    if ($unsaved) echo '<p><b>읽은 내용을 저장하지 못했습니다. private/data 폴더에 쓰기 권한을 주세요.</b></p>';
    foreach ($labels as $name => $label) {
        echo '<h2>', $label, '</h2>';
        $tab = $state['tabs'][$name] ?? null;
        if ($tab === null) { echo '<p>엑셀 파일도 시트 주소도 없어 홈페이지에 원래 적힌 내용을 보여줍니다.</p>'; continue; }
        if ($tab['error'] !== '') echo '<p><b>', $h($tab['error']), '</b></p>';
        if ($tab['items'] === null) { echo '<p>아직 읽은 내용이 없어 홈페이지에 원래 적힌 내용을 보여줍니다.</p>'; continue; }
        $shown = $name === 'news' ? current_news($tab['items']) : $tab['items'];
        echo '<p>', date('n월 j일 H:i:s', $tab['at']), '에 ', isset($urls[$name]) ? '구글 시트' : '엑셀 파일', '에서 읽은 ', count($shown), '개를 보여주고 있습니다.</p><ul>';
        foreach ($shown as $item) {
            echo '<li>', $h($name === 'menu' ? "{$item['name']} {$item['price']}" . ($item['soldout'] ? ' (품절)' : '') : "{$item['date']} {$item['title']}" . ($item['top'] ? ' (맨 위)' : '')), '</li>';
        }
        echo '</ul>';
        foreach ($tab['warn'] as $warn) echo '<p>', $h($warn), '</p>';
    }
    echo '<p><a class="b" href="content.php?check=1">다시 읽기</a> <a class="b" href="./">홈페이지 보기</a></p></main></html>';
    exit;
}

header('Content-Type: application/json; charset=utf-8');
$news = $state['tabs']['news']['items'] ?? null;
echo json_encode([
    'menu' => $state['tabs']['menu']['items'] ?? null,
    'news' => $news === null ? null : current_news($news),
    'more' => $urls !== [] && !isset($_GET['refresh']) && $due($state),   // true 면 화면이 refresh 를 한 번 더 부른다.
], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
