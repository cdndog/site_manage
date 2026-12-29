<?php

declare(strict_types=1);

define('SOPS_TESTING', true);

error_reporting(E_ALL);
ini_set('display_errors', '1');
ob_start();

$root = dirname(__DIR__);
require $root . '/app/bootstrap.php';
$tmpDir = __DIR__ . '/tmp';
$testDb = $tmpDir . '/test.sqlite';
$dataDir = $tmpDir . '/data';

if (is_dir($tmpDir)) {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
}
mkdir($dataDir, 0755, true);

putenv('APP_DB_FILE=' . $testDb);
putenv('APP_DATA_DIR=' . $dataDir);
putenv('APP_CSRF_SECRET=testcsrfsecret');
putenv('APP_API_CSRF_TOKENS=');
$testPgDsn = getenv('SOPS_TEST_DB_DSN');
if ($testPgDsn !== false && trim((string)$testPgDsn) !== '') {
    putenv('APP_DB_DSN=' . trim((string)$testPgDsn));
} else {
    putenv('APP_DB_DSN=');
}
if (getenv('APP_DB_DSN') !== false && getenv('APP_DB_DSN') !== '') {
    // PG 模式：由 Database::connection() 负责建表，此处仅确保目录
    $db = null;
} else {
    $db = new SQLite3($testDb);
    $db->enableExceptions(true);
    $db->exec('CREATE TABLE "siteops" (
    "id" INTEGER NOT NULL UNIQUE,
    "ctx_id" VARCHAR NOT NULL UNIQUE,
    "git_name" VARCHAR NOT NULL UNIQUE,
    "domain" VARCHAR NOT NULL UNIQUE,
    "site_title" VARCHAR, "site_subtitle" VARCHAR, "site_logo" VARCHAR,
    "languages" VARCHAR, "sns_id" VARCHAR, "topnav_menus" VARCHAR,
    "keyword" VARCHAR, "theme_name" VARCHAR, "theme_type" VARCHAR,
    "sitedir" VARCHAR, "deploy" VARCHAR, "hostip" VARCHAR,
    "local_deploy" VARCHAR, "local_hostip" VARCHAR, "status" VARCHAR,
    "json" VARCHAR, "time" DATETIME, "git_account" VARCHAR,
    PRIMARY KEY("id" AUTOINCREMENT))');
$db->exec('CREATE TABLE "serverlist" (
    "id" INTEGER NOT NULL,
    "ctx_id" VARCHAR NOT NULL UNIQUE,
    "git_name" TEXT UNIQUE,
    "domain" VARCHAR, "site_title" VARCHAR, "site_subtitle" VARCHAR,
    "site_logo" VARCHAR, "languages" VARCHAR, "sns_id" VARCHAR,
    "topnav_menus" VARCHAR, "keyword" VARCHAR, "theme_name" VARCHAR,
    "theme_type" VARCHAR, "sitedir" VARCHAR, "deploy" VARCHAR,
    "hostip" VARCHAR, "local_deploy" VARCHAR, "local_hostip" VARCHAR,
    "status" VARCHAR, "json" VARCHAR, "time" DATETIME,
    PRIMARY KEY("id" AUTOINCREMENT))');
$db->close();
}

$GLOBALS['pass'] = 0;
$GLOBALS['fail'] = 0;

function test($name, $cond, $detail = '')
{
    if ($cond) {
        $GLOBALS['pass']++;
        echo "PASS  {$name}\n";
    } else {
        $GLOBALS['fail']++;
        echo "FAIL  {$name}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
    }
}

function resetRequest()
{
    $_GET = [];
    $_POST = [];
    $_COOKIE = [];
    $_FILES = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['PHP_SELF'] = '/siteops.php';
    unset($_SERVER['HTTP_X_CSRF_TOKEN']);
    App\Config::reset();
    App\Database::reset();
    App\Support\Security::reset();
}

function runRequest(array $get = [], array $post = [], $method = 'GET', array $cookie = [], $entry = '/siteops.php', array $files = [], $xCsrfToken = '')
{
    resetRequest();
    $_GET = $get;
    $_POST = $post;
    $_COOKIE = $cookie;
    $_FILES = $files;
    $_SERVER['REQUEST_METHOD'] = $method;
    if ($xCsrfToken !== '') {
        $_SERVER['HTTP_X_CSRF_TOKEN'] = $xCsrfToken;
    }
    ob_start();
    include dirname(__DIR__) . $entry;
    return ob_get_clean();
}

function dbMarkKeywordLasttaskToday($setColumn = false, $where = '')
{
    $today = date('Ymd');
    if (getenv('APP_DB_DSN') !== false && getenv('APP_DB_DSN') !== '') {
        $sql = 'UPDATE keywordmonitorlist SET '
            . ($setColumn ? "lasttask = '{$today}', " : '')
            . "json = jsonb_set(CASE WHEN jsonb_typeof(json) = 'object' THEN json ELSE '{}'::jsonb END, '{lasttask}', to_jsonb('{$today}'::text), true)";
    } else {
        $sql = 'UPDATE keywordmonitorlist SET '
            . ($setColumn ? "lasttask = '{$today}', " : '')
            . "json = json_set(CASE WHEN json_valid(json) THEN json ELSE '{}' END, '$.lasttask', '{$today}')";
    }
    if ($where !== '') {
        $sql .= ' WHERE ' . $where;
    }
    return db($sql);
}

function db($sql)
{
    if (getenv('APP_DB_DSN') !== false && getenv('APP_DB_DSN') !== '') {
        if (preg_match('/^\s*(INSERT|UPDATE|DELETE|CREATE|DROP|ALTER)/i', $sql)) {
            \App\Database::execute($sql);
            return [];
        }
        return \App\Database::fetchAll($sql);
    }
    $db = new SQLite3($GLOBALS['testDb']);
    if (preg_match('/^\s*(INSERT|UPDATE|DELETE|CREATE|DROP|ALTER)/i', $sql)) {
        $db->exec($sql);
        $db->close();
        return [];
    }
    $result = $db->query($sql);
    $rows = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $rows[] = $row;
    }
    $db->close();
    return $rows;
}

function exportLines()
{
    $file = $GLOBALS['dataDir'] . '/siteops_setting.txt';
    if (!file_exists($file)) {
        return [];
    }
    return array_values(array_filter(file($file, FILE_IGNORE_NEW_LINES), function ($line) {
        return trim($line) !== '';
    }));
}

function validPost(array $overrides = [])
{
    $base = [
        'post_uuid' => 'TESTUUID001',
        'post_gitname' => 'testpoker',
        'post_gitaccount' => 'felangel79',
        'post_domain' => 'testpoker.com',
        'post_sitetitle' => 'Test Poker Site',
        'post_description' => 'Test site description',
        'post_sitelogo' => 'https://img.example.com/logo.png',
        'post_sitedeploy' => 'cloudflare',
        'post_sitehostip' => '',
        'post_sns_id' => 'testpoker',
        'post_topnavmenus' => 'poker,texas',
        'post_keyword' => 'poker,texas holdem',
        'post_lang' => 'en',
        'post_sitetype' => 'cta',
        'post_themename' => 'testpoker',
        'post_themetype' => 'poker',
        'post_status' => 'done',
        'post_json' => '{"content":{"oldhtml":"keep-me"},"extra":"kept"}',
        'setupNum' => 'ckeditorFormated',
    ];
    foreach ($overrides as $key => $value) {
        if ($value === null) {
            unset($base[$key]);
        } else {
            $base[$key] = $value;
        }
    }
    return $base;
}

echo "== GET: default form ==\n";
$html = runRequest();
test('GET renders form container', strpos($html, '<form action="/siteops.php" method="post" id="wechatpost"') !== false);
test('GET default themetype=poker selected', preg_match('/id="post_themetype"[^>]*>.*?<option data-subtext="poker"[^>]*>\s*poker/s', $html) === 1);
test('GET default sitetype=cta selected', strpos($html, strtolower('cta') . ' ? \'selected\'') !== false || preg_match('/<option data-subtext="cta"\s+selected\s*>\s*cta/', $html) === 1);
test('GET default deploy=cloudflare selected', strpos($html, 'value="cloudflare" selected') !== false);
preg_match('/id="post_uuid"[^>]*value="([^"]+)"/', $html, $m1);
test('GET default uuid generated', isset($m1[1]) && strlen($m1[1]) > 10, $m1[1] ?? 'no uuid');
preg_match('/id="post_uuid"[^>]*value="([^"]+)"/', runRequest(), $m2);
test('GET uuid differs between requests', $m1[1] !== $m2[1], ($m1[1] ?? '') . ' vs ' . ($m2[1] ?? ''));
test('GET with empty serverlist works', strpos($html, 'select deploy server ip') !== false);

echo "== header/footer modules ==\n";
$mods = App\Config::headerModules();
$flattenModules = function ($list) use (&$flattenModules) {
    $out = [];
    foreach ($list as $m) {
        $out[] = $m;
        if (isset($m['children']) && is_array($m['children'])) {
            $out = array_merge($out, $flattenModules($m['children']));
        }
    }
    return $out;
};
$flatMods = $flattenModules($mods);
$flatUrls = array_map(function ($m) { return isset($m['url']) ? $m['url'] : ''; }, $flatMods);
test('headerModules grouped by 8 domains', is_array($mods) && count($mods) === 8 && $mods[0]['title'] === '数据看板' && $mods[0]['url'] === 'dash.php' && $mods[0]['perm'] === 'report.view' && $mods[1]['title'] === '站点管理' && $mods[2]['title'] === '关键词管理' && $mods[3]['title'] === '话题管理' && $mods[4]['title'] === '改写管理' && $mods[4]['url'] === 'rewriteops.php' && $mods[5]['title'] === '文章管理' && $mods[6]['title'] === '发布管理' && $mods[7]['title'] === '系统管理');
test('headerModules contains all entries', in_array('dash.php', $flatUrls, true) && in_array('siteops.php', $flatUrls, true) && in_array('seo_report.php?reporttype=sitelist', $flatUrls, true) && in_array('keywordops.php', $flatUrls, true) && in_array('seo_report.php?reporttype=wordlist', $flatUrls, true) && in_array('seo_report.php?reporttype=relateword', $flatUrls, true) && in_array('keywordcheck.php', $flatUrls, true) && in_array('topicops.php', $flatUrls, true) && in_array('topiclist.php', $flatUrls, true) && in_array('topictable.php', $flatUrls, true) && in_array('topiccheck.php', $flatUrls, true) && in_array('rewriteops.php', $flatUrls, true) && in_array('rewritelist.php', $flatUrls, true) && in_array('article_new.php', $flatUrls, true) && in_array('article_list.php', $flatUrls, true) && in_array('publish_list.php', $flatUrls, true));
$html = runRequest();
test('header module nav renders', strpos($html, 'sops-sidebar-link') !== false);
foreach ($flatUrls as $url) {
    if ($url === 'publish_edit.php') continue; // hidden breadcrumb only
    test('header lists module entry: ' . $url, strpos($html, 'href="' . $url . '"') !== false);
}
test('header active state on current page', preg_match('/active" href="siteops\.php"/', $html) === 1, 'no active class');
test('header escapes module title', strpos($html, e($mods[0]['title'])) !== false);
test('footer module renders', strpos($html, '<footer class="footer footer-sops') !== false);
test('form wrapped in card module', strpos($html, 'class="card card-sops"') !== false && strpos($html, '站点录入') !== false);
test('icons font asset present', file_exists($root . '/css/fonts/bootstrap-icons.woff2') && file_exists($root . '/css/fonts/bootstrap-icons.woff') && strpos((string)file_get_contents($root . '/css/bootstrap-icons.css'), 'url("./fonts/bootstrap-icons.woff2') !== false);
test('GET form container still after header', strpos($html, '<form action="/siteops.php" method="post" id="wechatpost"') !== false);

echo "== POST: insert ==\n";
$html = runRequest([], validPost(), 'POST');
test('POST renders confirm page', strpos($html, '录入网站文章标题') !== false && strpos($html, 'id="post_domain"') !== false);
$rows = db("SELECT * FROM siteops WHERE ctx_id = 'TESTUUID001'");
test('POST inserts row', count($rows) === 1);
if (count($rows) === 1) {
    $row = $rows[0];
    test('inserted git_name', $row['git_name'] === 'testpoker', $row['git_name']);
    test('inserted domain', $row['domain'] === 'testpoker.com', $row['domain']);
    test('inserted theme_name = git_name', $row['theme_name'] === 'testpoker', $row['theme_name']);
    test('inserted status done', $row['status'] === 'done', $row['status']);
    test('inserted time set', preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\+\d{2}(:\d{2})?)?$/', (string)$row['time']) === 1, $row['time']);
    $json = json_decode($row['json'], true);
    test('json round-trip', is_array($json));
    if (is_array($json)) {
        test('json keeps unknown keys', ($json['extra'] ?? '') === 'kept' && isset($json['content']['oldhtml']));
        test('json theme_name', ($json['theme_name'] ?? '') === 'testpoker');
        test('json site_type', ($json['site_type'] ?? '') === 'cta');
    }
}
$backupFile = $dataDir . '/sitebulkops/TESTUUID001.json';
test('backup file written', file_exists($backupFile));
$exported = exportLines();
test('export file has 1 line', count($exported) === 1);
if (count($exported) === 1) {
    $parts = explode('|', $exported[0]);
    test('export 12 columns', count($parts) === 12, (string)count($parts));
    test('export col ctx_id', $parts[0] === 'TESTUUID001', $parts[0]);
    test('export col git_account idx2', $parts[2] === 'felangel79', $parts[2]);
    test('export col status idx3', $parts[3] === 'done', $parts[3]);
    test('export col theme_type idx4', $parts[4] === 'poker', $parts[4]);
    test('export col languages idx5', $parts[5] === 'en', $parts[5]);
    test('export col domain idx6', $parts[6] === 'testpoker.com', $parts[6]);
    test('export col json idx12 valid', json_decode($parts[11], true) !== null);
}
test('json column equals backup file', file_exists($backupFile) && json_decode((string)file_get_contents($backupFile), true) == json_decode((string)($rows[0]['json'] ?? ''), true));
test('json column shown in confirm textarea', strpos($html, 'testpoker.com') !== false && strpos($html, 'TESTUUID001') !== false);

echo "== POST: pipe cleaning + html strip ==\n";
$html = runRequest([], validPost([
    'post_uuid' => 'TESTUUID002',
    'post_gitname' => 'pipe|name',
    'post_domain' => 'pipe.com',
    'post_sitetitle' => "<b>Bold|Title</b>&more",
    'post_lang' => null,
    'local_deploy' => null,
    'local_hostip' => null,
]), 'POST');
$row = db("SELECT * FROM siteops WHERE domain = 'pipe.com'");
test('insert with pipe-stripped git_name', count($row) === 1 && $row[0]['git_name'] === 'pipename', $row[0]['git_name'] ?? '');
if (count($row) === 1) {
    test('html stripped+escaped title', $row[0]['site_title'] === 'BoldTitle&amp;more', $row[0]['site_title']);
    $json = json_decode($row[0]['json'], true);
    test('json title stripped+escaped too', ($json['site_title'] ?? '') === 'BoldTitle&amp;more');
    test('missing lang and local_deploy become empty string', $row[0]['languages'] === '' && $row[0]['local_deploy'] === '' && $row[0]['local_hostip'] === '');
}
test('confirm page title decoded for display', strpos($html, 'value="BoldTitle&amp;more"') !== false);

echo "== POST: no trim for json title, trim for column ==\n";
$html = runRequest([], validPost([
    'post_uuid' => 'TESTUUID003',
    'post_gitname' => 'spacetitle',
    'post_domain' => 'space.com',
    'post_sitetitle' => '  Spaced Title  ',
]), 'POST');
$row = db("SELECT site_title, json FROM siteops WHERE domain = 'space.com'");
if (count($row) === 1) {
    $json = json_decode($row[0]['json'], true);
    test('column title trimmed', $row[0]['site_title'] === 'Spaced Title', $row[0]['site_title']);
    test('json title untrimmed (legacy quirk)', ($json['site_title'] ?? '') === '  Spaced Title  ', $json['site_title'] ?? '');
}

echo "== POST: upsert by domain ==\n";
$row0 = db("SELECT * FROM siteops WHERE domain = 'testpoker.com'");
$beforeCount = count(db("SELECT * FROM siteops"));
runRequest([], validPost([
    'post_gitname' => 'testpoker',
    'post_domain' => 'testpoker.com',
    'post_uuid' => 'NEWUUID002',
    'post_sitetitle' => 'Updated Title',
    'post_status' => 'draft',
]), 'POST');
$after = db("SELECT * FROM siteops");
test('same domain updates, no new row', count($after) === $beforeCount);
$row1 = db("SELECT * FROM siteops WHERE domain = 'testpoker.com'");
test('update keeps original ctx_id', $row1[0]['ctx_id'] === 'TESTUUID001', $row1[0]['ctx_id']);
test('update refreshes title/status', $row1[0]['site_title'] === 'Updated Title' && $row1[0]['status'] === 'draft');
test('backup written under new post_uuid', file_exists($dataDir . '/sitebulkops/NEWUUID002.json'));
$json = json_decode($row1[0]['json'], true);
test('updated json keeps extra keys', ($json['extra'] ?? '') === 'kept');

echo "== GET: eid backfill ==\n";
$html = runRequest(['eid' => 'TESTUUID001']);
test('GET eid backfills git_name', strpos($html, 'value="testpoker"') !== false);
test('GET eid backfills domain', strpos($html, 'value="testpoker.com"') !== false);
test('GET eid backfills title', strpos($html, 'value="Updated Title"') !== false);
test('GET eid keeps uuid', strpos($html, 'value="TESTUUID001"') !== false);
test('GET eid sitetype from json', strpos($html, strtolower('cta')) !== false);

echo "== GET: eid injection payload ==\n";
$html = runRequest(['eid' => "1' OR '1'='1"]);
test('injection payload no crash and no data leak', strpos($html, 'value="testpoker"') === false);
test('injection payload uuid is payload (escaped)', strpos($html, "value=\"1&#039; OR &#039;1&#039;=&#039;1\"") !== false);

echo "== POST: domain empty -> no db write, export still runs ==\n";
$html = runRequest([], validPost([
    'post_uuid' => 'TESTUUID004',
    'post_gitname' => 'nodomain',
    'post_domain' => '',
]), 'POST');
test('empty domain skips db write', count(db("SELECT * FROM siteops WHERE git_name = 'nodomain'")) === 0);
test('empty domain still renders confirm', strpos($html, 'nodomain') !== false);
$beforeCount = count(exportLines());
runRequest([], validPost([
    'post_uuid' => 'TESTUUID005',
    'post_gitname' => 'nodomain2',
    'post_domain' => '',
]), 'POST');
test('export still regenerated', count(exportLines()) === $beforeCount + 0);

echo "== POST: invalid setupNum ==\n";
$html = runRequest([], validPost(['setupNum' => 'nope']), 'POST');
test('invalid POST renders no form', strpos($html, 'id="wechatpost"') === false);
test('invalid POST renders no confirm json', strpos($html, 'Json:</label>') === false);
test('invalid POST still renders chrome', strpos($html, '<title>站点录入 · HUGO 站点管理</title>') !== false);

echo "== POST: text2database_merge.sh contract ==\n";
$html = runRequest([], [
    'post_uuid' => 'SHUUID003',
    'post_gitname' => 'shpoker',
    'post_gitaccount' => 'andarile',
    'post_domain' => 'shpoker.jp',
    'post_sitedeploy' => 'cloudflare',
    'post_sitehostip' => '47.88.54.48',
    'post_lang' => 'ja',
    'post_sitetype' => 'cta',
    'post_themename' => 'shpoker',
    'post_themetype' => 'poker',
    'post_status' => 'done',
    'post_sitetitle' => 'sh site title',
    'post_description' => 'sh site desc',
    'post_sitelogo' => 'https://img.example.com/sh.png',
    'post_keyword' => 'ポーカー',
    'post_sns_id' => 'shpoker',
    'post_topnavmenus' => 'poker,game',
    'local_deploy' => 'linux',
    'local_hostip' => '1.2.3.4',
    'post_json' => '{"site_type":"traffic","mainword":"shpoker"}',
    'setupNum' => 'ckeditorFormated',
], 'POST');
$row = db("SELECT * FROM siteops WHERE ctx_id = 'SHUUID003'");
test('merge script row inserted', count($row) === 1);
if (count($row) === 1) {
    test('merge script local_deploy stored', $row[0]['local_deploy'] === 'linux', $row[0]['local_deploy']);
    test('merge script local_hostip stored', $row[0]['local_hostip'] === '1.2.3.4', $row[0]['local_hostip']);
    $json = json_decode($row[0]['json'], true);
    test('merge script json keeps mainword', ($json['mainword'] ?? '') === 'shpoker');
    test('merge script json site_type cta override', ($json['site_type'] ?? '') === 'cta');
    test('merge script json lang ja', ($json['languages'] ?? '') === 'ja');
    test('merge script title no l10n issue', strpos($row[0]['site_title'], '|') === false);
}

$exported = exportLines();
test('export count matches db rows', count($exported) === count(db('SELECT * FROM siteops')));
$parts = explode('|', $exported[0]);
test('export every row has 12 columns', count($parts) === 12);

echo "== CSRF ==\n";
$html = runRequest([], [], 'GET', ['siteops_uid' => 'client1']);
preg_match('/name="csrf_token"[^>]*value="([^"]+)"/', $html, $m);
$expect = substr(hash_hmac('sha256', 'csrf|client1', 'testcsrfsecret'), 0, 32);
test('csrf token deterministic and present', isset($m[1]) && $m[1] === $expect, $m[1] ?? 'missing');
$html = runRequest([], validPost([
    'post_uuid' => 'CSRFUUID1',
    'post_gitname' => 'csrfok',
    'post_domain' => 'csrfok.com',
    'csrf_token' => $m[1] ?? '',
]), 'POST', ['siteops_uid' => 'client1']);
test('csrf valid token accepted', count(db("SELECT * FROM siteops WHERE domain = 'csrfok.com'")) === 1);
$html = runRequest([], validPost([
    'post_uuid' => 'CSRFUUID2',
    'post_gitname' => 'csrfbad',
    'post_domain' => 'csrfbad.com',
]), 'POST', ['siteops_uid' => 'client1']);
test('csrf missing token rejected', strpos($html, 'CSRF token invalid') !== false);
test('csrf rejection writes nothing', count(db("SELECT * FROM siteops WHERE domain = 'csrfbad.com'")) === 0);
$html = runRequest([], validPost([
    'post_uuid' => 'CSRFUUID3',
    'post_gitname' => 'csrfwrong',
    'post_domain' => 'csrfwrong.com',
    'csrf_token' => 'deadbeefdeadbeefdeadbeefdeadbeef',
]), 'POST', ['siteops_uid' => 'client1']);
test('csrf wrong token rejected', strpos($html, 'CSRF token invalid') !== false);
$html = runRequest([], validPost([
    'post_uuid' => 'CSRFUUID4',
    'post_gitname' => 'csrfapi',
    'post_domain' => 'csrfapi.com',
]), 'POST');
test('cookie-less POST still allowed (merge script contract)', count(db("SELECT * FROM siteops WHERE domain = 'csrfapi.com'")) === 1);

echo "== API csrf tokens ==\n";
putenv('APP_API_CSRF_TOKENS=apitoken-1,apitoken-2');
App\Config::reset();
$html = runRequest([], validPost([
    'post_uuid' => 'APICS RFUUID1',
    'post_gitname' => 'apitok',
    'post_domain' => 'apitok.com',
    'csrf_token' => 'apitoken-1',
]), 'POST', ['siteops_uid' => 'client1']);
test('api csrf token accepted via POST field', count(db("SELECT * FROM siteops WHERE domain = 'apitok.com'")) === 1, substr($html, 0, 120));
$html = runRequest([], validPost([
    'post_uuid' => 'APICS RFUUID2',
    'post_gitname' => 'apihdr',
    'post_domain' => 'apihdr.com',
]), 'POST', ['siteops_uid' => 'client1'], '/siteops.php', [], 'apitoken-2');
test('api csrf token accepted via X-CSRF-Token header', count(db("SELECT * FROM siteops WHERE domain = 'apihdr.com'")) === 1, substr($html, 0, 120));
$html = runRequest([], validPost([
    'post_uuid' => 'APICS RFUUID3',
    'post_gitname' => 'apibad',
    'post_domain' => 'apibad.com',
    'csrf_token' => 'apitoken-wrong',
]), 'POST', ['siteops_uid' => 'client1']);
test('api csrf wrong token still rejected', strpos($html, 'CSRF token invalid') !== false && count(db("SELECT * FROM siteops WHERE domain = 'apibad.com'")) === 0, substr($html, 0, 120));
$html = runRequest([], [], 'GET');
test('api token required on page entry without session', strpos($html, 'forbidden: missing or invalid API token') !== false, substr($html, 0, 120));
$html = runRequest([], [], 'GET', [], '/siteops.php', [], 'apitoken-1');
test('api token allows page entry via header', strpos($html, 'id="wechatpost"') !== false, substr($html, 0, 120));
$html = runRequest([], [], 'GET', ['siteops_uid' => 'client1'], '/siteops.php');
test('cookie-only session still allowed when auth disabled', strpos($html, 'id="wechatpost"') !== false, substr($html, 0, 120));
$html = runRequest([], [], 'GET', [], '/api/topic_task.php');
test('api token required on task script without session', strpos($html, 'forbidden: missing or invalid API token') !== false, substr($html, 0, 120));
echo "DEBUG after apitoken task\n";
db("CREATE TABLE IF NOT EXISTS \"sitetopic\" (
    \"id\" INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
    \"ctx_id\" VARCHAR UNIQUE NOT NULL,
    \"git_name\" VARCHAR, \"domain\" VARCHAR, \"keyword\" VARCHAR,
    \"pubdir\" VARCHAR, \"status\" VARCHAR, \"lang\" VARCHAR, \"geo\" VARCHAR,
    \"lasttask\" VARCHAR, \"json\" VARCHAR, \"time\" DATETIME)");
echo "DEBUG after create sitetopic\n";
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, json, time) VALUES ('APITOK1', 'apitok', 'apitok.com', 'poker api token', 'article', 'enable', 'en', 'US', '{}', '2026-08-01 09:30:00')");
echo "DEBUG after insert APITOK1\n";
$html = runRequest(['t' => 'poker api token'], [], 'GET', [], '/api/topic_task.php', [], 'apitoken-2');
echo "DEBUG after apitoken2 request, html len: " . strlen($html) . " contains poker: " . (strpos($html, 'poker')!==false ? "YES" : "NO") . " html: " . substr($html,0,100) . "\n";
test('api token allows task script via header', strpos($html, 'poker') !== false, substr($html, 0, 120));
echo "DEBUG before delete APITOK1\n";
db("DELETE FROM sitetopic WHERE ctx_id = 'APITOK1'");
echo "DEBUG after delete APITOK1\n";
$html = runRequest([], [], 'GET', [], '/config_list.php');
test('api token required on config page without session', strpos($html, 'forbidden: missing or invalid API token') !== false, substr($html, 0, 120));
$html = runRequest([], [], 'GET', [], '/config_list.php', [], 'apitoken-1');
test('api token allows config page via header', strpos($html, 'name="login_action"') !== false || strpos($html, '配置') !== false, substr($html, 0, 120));
$html = runRequest([], [], 'GET', [], '/keywordquery.php');
test('api token required on keyword query without session', strpos($html, 'forbidden: missing or invalid API token') !== false, substr($html, 0, 120));
db("CREATE TABLE IF NOT EXISTS \"keywordmonitorlist\" (
    \"id\" INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
    \"ctx_id\" VARCHAR UNIQUE NOT NULL,
    \"git_name\" VARCHAR, \"keyword\" VARCHAR, \"pubdir\" VARCHAR,
    \"status\" VARCHAR, \"lang\" VARCHAR, \"geo\" VARCHAR,
    \"lasttask\" VARCHAR, \"json\" VARCHAR, \"time\" DATETIME)");
db("INSERT INTO keywordmonitorlist (ctx_id, keyword, status, lang, geo, json, time) VALUES ('APITOKK1', 'kw api token', 'enable', 'en', 'US', '{\"keyword\":\"kw api token\"}', '2026-08-01 09:30:00')");
$html = runRequest(['t' => 'kw api token'], [], 'GET', [], '/keywordquery.php', [], 'apitoken-1');
test('api token allows keyword query via header', strpos($html, 'APITOKK1') !== false, substr($html, 0, 120));
db("DELETE FROM keywordmonitorlist WHERE ctx_id = 'APITOKK1'");
putenv('APP_API_CSRF_TOKENS=');
App\Config::reset();
test('api csrf tokens absent by default', App\Config::apiCsrfTokens() === [], App\Config::csrfSecret());

echo "== Auth (optional) ==\n";
putenv('APP_AUTH_USER=admin');
putenv('APP_AUTH_PASSWORD=secretpw');
putenv('APP_AUTH_SECRET=authsecret123');
$html = runRequest();
test('auth enabled: cookie-less request allowed (API mode)', strpos($html, 'id="wechatpost"') !== false);
$html = runRequest([], [], 'GET', ['siteops_uid' => 'client1']);
test('auth enabled: browser without auth cookie sees login', strpos($html, 'name="login_action"') !== false);
putenv('APP_API_CSRF_TOKENS=authapikey1');
App\Config::reset();
$html = runRequest();
test('auth+token: session-less browser sees login page', strpos($html, 'name="login_action"') !== false, substr($html, 0, 120));
$html = runRequest([], [], 'GET', [], '/siteops.php', [], 'authapikey1');
test('auth+token: api token renders data page', strpos($html, 'id="wechatpost"') !== false, substr($html, 0, 120));
$html = runRequest([], [], 'GET', [], '/api/topic_task.php');
test('auth+token: task script still 403 for session-less request', strpos($html, 'forbidden: missing or invalid API token') !== false, substr($html, 0, 120));
$html = runRequest([], [], 'GET', ['siteops_uid' => 'client1']);
test('auth+token: uid cookie without auth cookie sees login', strpos($html, 'name="login_action"') !== false, substr($html, 0, 120));
putenv('APP_API_CSRF_TOKENS=');
App\Config::reset();
$html = runRequest([], validPost([
    'post_uuid' => 'AUTHUUID1',
    'post_gitname' => 'authok',
    'post_domain' => 'authok.com',
]), 'POST');
test('auth enabled: cookie-less API POST still allowed', count(db("SELECT * FROM siteops WHERE domain = 'authok.com'")) === 1);
$html = runRequest([], ['login_action' => 'login', 'auth_user' => 'admin', 'auth_password' => 'wrong'], 'POST', ['siteops_uid' => 'client1']);
test('login wrong password rejected', strpos($html, 'invalid credentials') !== false);
$html = runRequest([], ['login_action' => 'login', 'auth_user' => 'admin', 'auth_password' => 'secretpw'], 'POST', ['siteops_uid' => 'client1']);
test('login success yields empty body redirect', $html === '');
$expiry = time() + 3600;
$mac = substr(hash_hmac('sha256', 'auth|admin|' . $expiry, 'authsecret123'), 0, 32);
$authCookie = 'admin|' . $expiry . '|' . $mac;
$html = runRequest([], [], 'GET', ['siteops_uid' => 'client1', 'siteops_auth' => $authCookie]);
test('valid auth cookie grants form', strpos($html, 'id="wechatpost"') !== false);
$html = runRequest([], [], 'GET', ['siteops_uid' => 'client1', 'siteops_auth' => 'admin|' . ($expiry + 10) . '|' . $mac]);
test('tampered auth cookie rejected', strpos($html, 'id="wechatpost"') === false);
$c = App\Support\Security::buildAuthCookie('admin', time() + 3600);
test('Security::buildAuthCookie/verifyAuthCookie roundtrip', App\Support\Security::verifyAuthCookie($c) === true);
test('Security rejects garbage auth cookie', App\Support\Security::verifyAuthCookie('garbage') === false);
test('Security plain password verify', App\Support\Security::verifyPassword('secretpw') === true);
test('Security wrong password verify', App\Support\Security::verifyPassword('nope') === false);
putenv('APP_AUTH_USER');
putenv('APP_AUTH_PASSWORD');
putenv('APP_AUTH_SECRET');
$seedAdmin = App\Repositories\UserRepository::findByUsername('admin');
if ($seedAdmin !== null) {
    App\Repositories\UserRepository::delete((int)$seedAdmin['id']);
}
App\Support\Security::reset();

echo "== 登录态失效 → 统一跳转登录页 ==\n";
putenv('APP_AUTH_USER=admin');
putenv('APP_AUTH_PASSWORD=secretpw');
putenv('APP_AUTH_SECRET=authsecret123');
putenv('APP_API_CSRF_TOKENS=');
App\Config::reset();
App\Support\Security::reset();
$expiredAuth = time() - 60;
$expiredAuthMac = substr(hash_hmac('sha256', 'auth|admin|' . $expiredAuth, 'authsecret123'), 0, 32);
$expiredSession = ['siteops_uid' => 'expireuser', 'siteops_auth' => 'admin|' . $expiredAuth . '|' . $expiredAuthMac];
$expiredEntries = [
    '/publish_list.php', '/publish_edit.php', '/article_list.php', '/article_new.php',
    '/topiclist.php', '/topictable.php', '/topiccheck.php', '/topicops.php', '/siteops.php', '/keywordops.php', '/keywordcheck.php',
    '/users.php', '/user_edit.php', '/roles.php', '/role_edit.php', '/config_list.php',
    '/config_edit.php', '/cache_manage.php', '/seo_report.php', '/wechat_cookie.php',
];
foreach ($expiredEntries as $expiredEntry) {
    $html = runRequest([], [], 'GET', $expiredSession, $expiredEntry);
    test(
        'expired session renders login page: ' . $expiredEntry,
        strpos($html, 'name="login_action"') !== false
            && strpos($html, 'forbidden') === false
            && strpos($html, 'Internal Server Error') === false,
        substr($html, 0, 150)
    );
}
$html = runRequest([], [], 'GET', $expiredSession, '/publish_list.php');
test('expired session login page shows notice', strpos($html, '登录状态已失效，请登录后再操作') !== false, substr($html, 0, 200));
$_SERVER['REQUEST_URI'] = '/publish_list.php?search=poker';
$html = runRequest([], [], 'GET', $expiredSession, '/publish_list.php');
test('login form posts back to original url', strpos($html, 'action="/publish_list.php?search=poker"') !== false, substr($html, 0, 200));
$html = runRequest([], ['login_action' => 'login', 'auth_user' => 'admin', 'auth_password' => 'wrong'], 'POST', $expiredSession, '/publish_list.php');
test('expired session login failure keeps notice', strpos($html, 'invalid credentials') !== false && strpos($html, '登录状态已失效，请登录后再操作') !== false, substr($html, 0, 200));
$html = runRequest([], ['login_action' => 'login', 'auth_user' => 'admin', 'auth_password' => 'secretpw'], 'POST', ['siteops_uid' => 'expireuser'], '/publish_list.php');
test('expired session login success redirects to original url', $html === '', var_export($html, true));
unset($_SERVER['REQUEST_URI']);
$authExpiry = time() + 3600;
$authMac = substr(hash_hmac('sha256', 'auth|admin|' . $authExpiry, 'authsecret123'), 0, 32);
$validSession = ['siteops_uid' => 'expireuser', 'siteops_auth' => 'admin|' . $authExpiry . '|' . $authMac];
$html = runRequest([], [], 'GET', $validSession, '/publish_list.php');
test('relogin session grants publish list again', strpos($html, '发布列表') !== false && strpos($html, 'name="login_action"') === false, substr($html, 0, 150));
$html = runRequest(['format' => 'json'], [], 'GET', $expiredSession, '/publish_list.php');
$payload = json_decode($html, true);
test('expired session json endpoint returns 401 payload', is_array($payload) && (int)($payload['code'] ?? 0) === 401 && strpos((string)($payload['message'] ?? ''), '登录') !== false, substr($html, 0, 150));
$html = runRequest(['format' => 'json'], [], 'GET', $expiredSession, '/topiclist.php');
$payload = json_decode($html, true);
test('expired session topic json endpoint returns 401 payload', is_array($payload) && (int)($payload['code'] ?? 0) === 401, substr($html, 0, 150));
resetRequest();
$_POST = ['action' => 'delete', 'ctx_id' => 'CTX-EXPIRED'];
$_COOKIE = $expiredSession;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['PHP_SELF'] = '/publish_list.php';
$_SERVER['HTTP_ORIGIN'] = 'http://localhost/publish_list.php';
$_SERVER['HTTP_ACCEPT'] = '*/*';
ob_start();
include dirname(__DIR__) . '/publish_list.php';
$html = ob_get_clean();
unset($_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_ACCEPT']);
$payload = json_decode($html, true);
test('expired session xhr action returns 401 payload', is_array($payload) && (int)($payload['code'] ?? 0) === 401 && count(db("SELECT * FROM aigc_status WHERE ctx_id = 'CTX-EXPIRED'")) === 0, substr($html, 0, 150));
putenv('APP_API_CSRF_TOKENS=sessiontoken');
App\Config::reset();
App\Support\Security::reset();
$html = runRequest([], [], 'GET', $expiredSession, '/publish_list.php', [], 'sessiontoken');
test('api token + stale session cookie keeps 403 contract', strpos($html, 'forbidden') !== false && strpos($html, 'name="login_action"') === false, substr($html, 0, 150));
putenv('APP_API_CSRF_TOKENS=');
App\Config::reset();
App\Support\Security::reset();
$html = runRequest([], [], 'GET', $validSession, '/publish_list.php');
test('footer shows logout button after login', strpos($html, 'logout.php?csrf_token=') !== false && strpos($html, '登出') !== false, substr($html, (int)strpos($html, 'sops-topbar-actions'), 300));
test('footer shows current username', strpos($html, 'bi-person-circle') !== false && strpos($html, '>admin</span>') !== false, substr($html, (int)strpos($html, 'sops-topbar-actions'), 300));
$topbarAt = (int)strpos($html, '<div class="sops-topbar-actions">');
$footerSeg = '';
$fPos = strpos($html, '<footer');
if ($fPos !== false) {
    $footerSeg = substr($html, $fPos, strpos($html, '</footer>') - $fPos);
}
test('user and logout moved into topbar right side', $topbarAt > 0 && $topbarAt < strpos($html, '<footer') && substr_count($html, 'sops-topbar-actions') === 1, 'topbarAt=' . $topbarAt);
test('footer keeps only copyright no user or logout', strpos($footerSeg, 'logout.php') === false && strpos($footerSeg, 'bi-person-circle') === false && strpos($footerSeg, '&copy;') !== false, substr($footerSeg, 0, 200));
$html = runRequest([], [], 'GET', [], '/siteops.php');
test('footer hides logout when not logged in', strpos($html, 'logout.php') === false, substr($html, -400));
$logoutCsrf = substr(hash_hmac('sha256', 'csrf|expireuser', 'testcsrfsecret'), 0, 32);
$html = runRequest(['csrf_token' => $logoutCsrf], [], 'GET', $validSession, '/logout.php');
test('logout redirects with empty body', $html === '', var_export($html, true));
$html = runRequest(['csrf_token' => 'badtokenbadtokenbadtokenbadtoken'], [], 'GET', $validSession, '/logout.php');
test('logout bad csrf rejected', strpos($html, 'CSRF token invalid') !== false, substr($html, 0, 150));
$themeCss = (string)file_get_contents($root . '/css/theme.css');
test('sidebar foot and footer share height token', strpos($themeCss, '--sops-foot-h') !== false && substr_count($themeCss, 'var(--sops-foot-h)') >= 2, 'count=' . substr_count($themeCss, 'var(--sops-foot-h)'));
test('active pagination page matches outline-primary hover', strpos($themeCss, '.bootstrap-table .pagination .page-item.active .page-link { background: var(--sops-indigo); border-color: var(--sops-indigo); color: #fff; }') !== false && strpos($themeCss, '.btn-outline-primary:hover { background-color: var(--sops-indigo); border-color: var(--sops-indigo); color: #fff;') !== false, substr($themeCss, (int)strpos($themeCss, '.page-item.active'), 160));
putenv('APP_AUTH_USER');
putenv('APP_AUTH_PASSWORD');
putenv('APP_AUTH_SECRET');
$sessionAdmin = App\Repositories\UserRepository::findByUsername('admin');
if ($sessionAdmin !== null) {
    App\Repositories\UserRepository::delete((int)$sessionAdmin['id']);
}
App\Config::reset();
App\Support\Security::reset();

echo "== imgbb proxy ==\n";
$html = runRequest([], [], 'GET', [], '/imgbb_proxy.php');
test('imgbb GET rejected 405', strpos($html, 'method not allowed') !== false);
$html = runRequest([], [], 'POST', [], '/imgbb_proxy.php');
test('imgbb no file rejected', strpos($html, 'upload failed') !== false);
$fakeFile = ['name' => 'x.png', 'type' => 'image/png', 'tmp_name' => '/nonexistent', 'error' => UPLOAD_ERR_OK, 'size' => 100];
$html = runRequest([], [], 'POST', [], '/imgbb_proxy.php', ['image' => $fakeFile]);
test('imgbb invalid file rejected', strpos($html, 'not an image') !== false);
$html = runRequest([], [], 'POST', ['siteops_uid' => 'client1'], '/imgbb_proxy.php');
test('imgbb CSRF protected for browser', strpos($html, 'csrf token invalid') !== false);
$validToken = substr(hash_hmac('sha256', 'csrf|client1', 'testcsrfsecret'), 0, 32);
$html = runRequest([], [], 'POST', ['siteops_uid' => 'client1'], '/imgbb_proxy.php', ['image' => $fakeFile], $validToken);
test('imgbb CSRF ok continues to validation', strpos($html, 'not an image') !== false);

echo "== imgbb error paths (upload_max_filesize=2M sandbox) ==\n";
$iniFile = ['name' => 'big.png', 'type' => 'image/png', 'tmp_name' => '/x', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 99999999];
$html = runRequest([], [], 'POST', [], '/imgbb_proxy.php', ['image' => $iniFile]);
test('imgbb INI_SIZE gets explicit limit message', strpos($html, 'upload limit') !== false && strpos($html, ini_get('upload_max_filesize')) !== false);
$_SERVER['CONTENT_LENGTH'] = '5242880';
$html = runRequest([], [], 'POST', [], '/imgbb_proxy.php');
unset($_SERVER['CONTENT_LENGTH']);
test('imgbb oversized post gets post_max_size hint', strpos($html, 'post_max_size') !== false);
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
$tinyPng = $dataDir . '/tiny.png';
file_put_contents($tinyPng, $png);
$okFile = ['name' => 'tiny.png', 'type' => 'image/png', 'tmp_name' => $tinyPng, 'error' => UPLOAD_ERR_OK, 'size' => strlen($png)];
putenv('IMGBB_API_URL=http://127.0.0.1:65534/');
putenv('NO_PROXY=127.0.0.1');
putenv('no_proxy=127.0.0.1');
$html = runRequest([], [], 'POST', [], '/imgbb_proxy.php', ['image' => $okFile]);
putenv('IMGBB_API_URL');
putenv('NO_PROXY');
putenv('no_proxy');
$parsed = json_decode($html, true);
test('imgbb curl network failure returns JSON error', is_array($parsed) && $parsed['success'] === false && strpos($parsed['error']['message'] ?? '', 'imgbb request failed') === 0);
set_error_handler(function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});
$fakeMissing = ['name' => 'x.png', 'type' => 'image/png', 'tmp_name' => '/nonexistent', 'error' => UPLOAD_ERR_OK, 'size' => 100];
resetRequest();
$_FILES = ['image' => $fakeMissing];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_COOKIE = ['siteops_uid' => 'client1'];
$_SERVER['HTTP_X_CSRF_TOKEN'] = $validToken;
ob_start();
include dirname(__DIR__) . '/imgbb_proxy.php';
$html = ob_get_clean();
restore_error_handler();
$parsed = json_decode($html, true);
test('imgbb uncaught exception returns JSON 500', is_array($parsed) && $parsed['success'] === false && strpos($parsed['error']['message'] ?? '', 'server error: ') === 0, substr($html, 0, 400));
$sub = <<<'PHP'
require 'APPROOT/app/bootstrap.php';
putenv('APP_CSRF_SECRET=testcsrfsecret');
putenv('IMGBB_API_URL=http://127.0.0.1:65534/');
putenv('NO_PROXY=127.0.0.1');
putenv('no_proxy=127.0.0.1');
$ok = App\Services\ImgBBService::upload(['name' => 'tiny.png', 'type' => 'image/png', 'tmp_name' => 'TINY', 'error' => UPLOAD_ERR_OK, 'size' => SIZ]);
echo json_encode($ok);
PHP;
$subCode = str_replace(
    ['APPROOT', 'TINY', 'SIZ'],
    [dirname(__DIR__), $tinyPng, strlen($png)],
    $sub
);
$out = shell_exec('php -d display_errors=0 -d disable_classes=finfo -r ' . escapeshellarg($subCode) . ' 2>&1');
$parsed = json_decode((string)$out, true);
test('imgbb works without fileinfo (getimagesize fallback)', is_array($parsed) && strpos($parsed['error']['message'] ?? '', 'imgbb request failed') === 0, (string)$out);
$garbage = $dataDir . '/garbage.bin';
file_put_contents($garbage, 'not an image at all');
$subCode = str_replace(
    ['APPROOT', 'TINY', 'SIZ'],
    [dirname(__DIR__), $garbage, 19],
    $sub
);
$out = shell_exec('php -d display_errors=0 -d disable_classes=finfo -r ' . escapeshellarg($subCode) . ' 2>&1');
$parsed = json_decode((string)$out, true);
test('imgbb without fileinfo rejects non-image', is_array($parsed) && ($parsed['error']['message'] ?? '') === 'not an image', (string)$out);
unlink($garbage);
unlink($tinyPng);

echo "== imgbb multi-key rotation ==\n";
putenv('APP_VAR_DIR=' . $dataDir . '/var');
$keys = App\Config::imgbbKeys();
test('imgbb keys from config array', count($keys) === 6 && $keys[0] === '9fc1b0414d6169d761763120e0b33038', implode(',', $keys));
test('imgbb rotation initial order matches config', App\Config::imgbbRotationKeys() === $keys);
putenv('IMGBB_API_KEY=k1,k2,k3');
@unlink($dataDir . '/var/imgbb_key_index');
$seq = [];
for ($i = 0; $i < 4; $i++) {
    $seq[] = implode(',', App\Config::imgbbRotationKeys());
}
test('imgbb keys rotate round-robin', $seq[0] === 'k1,k2,k3' && $seq[1] === 'k2,k3,k1' && $seq[2] === 'k3,k1,k2' && $seq[3] === 'k1,k2,k3', implode(' ; ', $seq));
test('imgbb rotation persists on disk', file_exists($dataDir . '/var/imgbb_key_index'));
putenv('IMGBB_API_KEY');
putenv('APP_VAR_DIR');

echo "== keywordops: form ==\n";
$html = runRequest([], [], 'GET', [], '/keywordops.php');
test('keyword GET renders card form', strpos($html, 'id="formtable"') !== false && strpos($html, 'class="card card-sops"') !== false);
test('keyword GET has csrf hidden', strpos($html, 'name="csrf_token"') !== false);
test('keyword GET lists site gitnames', strpos($html, '>testpoker</option>') !== false && strpos($html, '>shpoker</option>') !== false);
test('keyword GET unified header/footer', strpos($html, 'sops-sidebar') !== false && strpos($html, 'footer-sops') !== false);

echo "== keywordops: POST single ==\n";
$html = runRequest([], [
    'post_keyword' => 'texas holdem',
    'post_gitname' => 'testpoker',
    'post_lang' => 'en',
    'post_geo' => 'US',
    'post_pubdir' => 'article',
    'post_status' => 'enable',
    'setupNum' => 'ckeditorFormated',
], 'POST', [], '/keywordops.php');
$krows = db("SELECT * FROM keywordmonitorlist WHERE git_name = 'testpoker'");
test('keyword POST inserts row', count($krows) === 1);
if (count($krows) === 1) {
    test('keyword row fields', $krows[0]['keyword'] === 'texas holdem' && $krows[0]['lang'] === 'en' && $krows[0]['geo'] === 'US' && $krows[0]['status'] === 'enable' && $krows[0]['pubdir'] === 'article');
    test('keyword row json valid', json_decode($krows[0]['json'], true) !== null);
    test('keyword row ctx_id set', strlen($krows[0]['ctx_id']) > 5);
}
test('keyword confirm rendered', strpos($html, '关键词提交确认') !== false);
test('keyword backup file written', file_exists($dataDir . '/keywordmonitor/' . $krows[0]['ctx_id'] . '.json'));
$kExport = (string)file_get_contents($dataDir . '/keyword_monitor_list.txt');
test('keyword export file written', strpos($kExport, 'texas holdem') !== false);
$kParts = explode('|', explode("\n", trim($kExport))[0]);
test('keyword export 7 columns', count($kParts) === 7, (string)count($kParts));

echo "== keywordops: POST bulk ==\n";
$html = runRequest([], [
    'post_keyword' => 'poker tips,  poker rules,',
    'post_bulkkeyword' => 'enable',
    'post_gitname' => 'shpoker',
    'post_lang' => 'ja',
    'post_geo' => 'JP',
    'post_pubdir' => 'news',
    'post_status' => 'draft',
    'setupNum' => 'ckeditorFormated',
], 'POST', [], '/keywordops.php');
$krows = db("SELECT * FROM keywordmonitorlist WHERE git_name = 'shpoker'");
test('keyword bulk inserts 2 rows', count($krows) === 2, (string)count($krows));
test('keyword bulk trims keywords', count(array_filter(array_column($krows, 'keyword'), function ($k) { return $k !== ''; })) === 2);

echo "== keywordops: upsert by keyword ==\n";
runRequest([], [
    'post_keyword' => 'texas holdem',
    'post_gitname' => 'testpoker',
    'post_lang' => 'en',
    'post_geo' => 'US',
    'post_pubdir' => 'home',
    'post_status' => 'disable',
    'setupNum' => 'ckeditorFormated',
], 'POST', [], '/keywordops.php');
$krows = db("SELECT * FROM keywordmonitorlist WHERE keyword = 'texas holdem'");
test('keyword upsert no duplicate', count($krows) === 1);
if (count($krows) === 1) {
    test('keyword upsert updates fields', $krows[0]['pubdir'] === 'home' && $krows[0]['status'] === 'disable');
    test('keyword upsert keeps ctx_id', strlen($krows[0]['ctx_id']) > 5);
    $kCtxId = $krows[0]['ctx_id'];
} else {
    $kCtxId = '';
}

echo "== keywordops: edit via eid ==\n";
$html = runRequest(['eid' => $kCtxId], [], 'GET', [], '/keywordops.php');
test('keyword GET eid prefills form', $kCtxId !== '' && strpos($html, 'name="post_keyword"') !== false && strpos($html, 'value="texas holdem"') !== false);
test('keyword GET eid shows edit title', strpos($html, '关键词编辑') !== false);
test('keyword GET eid keeps ctx id hidden', strpos($html, 'name="post_ctxid" value="' . $kCtxId . '"') !== false);
runRequest([], [
    'post_ctxid' => $kCtxId,
    'post_keyword' => 'texas holdem guide',
    'post_gitname' => 'testpoker',
    'post_lang' => 'en',
    'post_geo' => 'US',
    'post_pubdir' => 'home',
    'post_status' => 'enable',
    'setupNum' => 'ckeditorFormated',
], 'POST', [], '/keywordops.php');
$krows = db("SELECT * FROM keywordmonitorlist WHERE keyword = 'texas holdem guide'");
test('keyword edit renames row', count($krows) === 1, (string)count($krows));
if (count($krows) === 1) {
    test('keyword edit keeps ctx_id', $krows[0]['ctx_id'] === $kCtxId, ($krows[0]['ctx_id'] ?? '') . ' vs ' . $kCtxId);
    test('keyword edit keeps no duplicate old keyword', count(db("SELECT * FROM keywordmonitorlist WHERE keyword = 'texas holdem'")) === 0);
}
test('keyword edit unknown eid falls back to new form', strpos(runRequest([], [], 'GET', ['eid' => 'nope-missing'], '/keywordops.php'), '关键词配置') !== false);

echo "== keywordops: CSRF ==\n";
$html = runRequest([], [
    'post_keyword' => 'csrfkw',
    'post_gitname' => 'testpoker',
    'post_lang' => 'en',
    'post_geo' => 'US',
    'post_pubdir' => 'article',
    'post_status' => 'enable',
    'csrf_token' => 'deadbeefdeadbeefdeadbeefdeadbeef',
    'setupNum' => 'ckeditorFormated',
], 'POST', ['siteops_uid' => 'client1'], '/keywordops.php');
test('keyword CSRF bad token rejected', strpos($html, 'CSRF token invalid') !== false);
test('keyword CSRF rejection writes nothing', count(db("SELECT * FROM keywordmonitorlist WHERE keyword = 'csrfkw'")) === 0);
$html = runRequest([], [
    'post_keyword' => 'csrfok',
    'post_gitname' => 'testpoker',
    'post_lang' => 'en',
    'post_geo' => 'US',
    'post_pubdir' => 'article',
    'post_status' => 'enable',
    'setupNum' => 'ckeditorFormated',
], 'POST', [], '/keywordops.php');
test('keyword cookie-less POST allowed (API contract)', count(db("SELECT * FROM keywordmonitorlist WHERE keyword = 'csrfok'")) === 1);

echo "== topicops: form ==\n";
$html = runRequest([], [], 'GET', [], '/topicops.php');
test('topic GET renders card form', strpos($html, 'id="formtable"') !== false && strpos($html, 'class="card card-sops"') !== false);
test('topic GET csrf hidden', strpos($html, 'name="csrf_token"') !== false);
test('topic GET lists site gitnames/domains', strpos($html, '>testpoker</option>') !== false && strpos($html, '>testpoker.com</option>') !== false);
test('topic GET unified header/footer', strpos($html, 'sops-sidebar') !== false && strpos($html, 'footer-sops') !== false);
test('topic GET default bulk checked', strpos($html, 'id="post_bulkkeyword" name="post_bulkkeyword" checked') !== false);
test('topic GET emits site menu script', strpos($html, 'js/sops-site-menus.js') !== false && strpos($html, 'sopsAttachSiteMenus({') !== false && strpos($html, "triggerId: 'post_domain'") !== false && strpos($html, "targetId: 'post_pubdir'") !== false, substr($html, -800));
test('topic GET pubdir/domain carry data-id', strpos($html, 'data-id="post_pubdir"') !== false && strpos($html, 'data-id="post_domain"') !== false, '');
$json = runRequest([], ['action' => 'site_list', 'csrf_token' => 'x'], 'POST', [], '/topicops.php');
$siteRows = json_decode($json, true);
test('topicops site_list returns topnav_menus', is_array($siteRows) && isset($siteRows['rows'][0]) && array_key_exists('topnav_menus', $siteRows['rows'][0]), substr((string)$json, 0, 200));
$nodeCheck = trim((string)shell_exec('command -v node >/dev/null 2>&1 && node --check ' . escapeshellarg(dirname(__DIR__) . '/js/sops-site-menus.js') . ' 2>&1'));
test('sops-site-menus.js syntax valid', $nodeCheck === '' || strpos($nodeCheck, 'Error') === false, $nodeCheck);

echo "== topicops: POST single ==\n";
$html = runRequest([], [
    'post_uuid' => 'TOPICCTX001',
    'post_keyword' => 'poker strategy',
    'post_gitname' => 'testpoker',
    'post_domain' => 'testpoker.com',
    'post_lang' => 'en',
    'post_geo' => 'US',
    'post_pubdir' => 'article',
    'post_status' => 'enable',
    'setupNum' => 'ckeditorFormated',
], 'POST', [], '/topicops.php');
$trows = db("SELECT * FROM sitetopic WHERE git_name = 'testpoker'");
test('topic POST inserts row', count($trows) === 1, (string)count($trows));
if (count($trows) === 1) {
    test('topic row fields', $trows[0]['keyword'] === 'poker strategy' && $trows[0]['domain'] === 'testpoker.com' && $trows[0]['lang'] === 'en' && $trows[0]['geo'] === 'US' && $trows[0]['status'] === 'enable' && $trows[0]['pubdir'] === 'article');
    test('topic row json valid', json_decode($trows[0]['json'], true) !== null);
}
test('topic confirm rendered', strpos($html, '话题提交确认') !== false);
test('topic backup file written', file_exists($dataDir . '/topicmonitor/TOPICCTX001.json'));
$tExport = (string)file_get_contents($dataDir . '/topic_monitor_list.txt');
test('topic export file written', strpos($tExport, 'poker strategy') !== false);
$tParts = explode('|', explode("\n", trim($tExport))[0]);
test('topic export 8 columns', count($tParts) === 8, (string)count($tParts));

echo "== topicops: POST bulk ==\n";
$html = runRequest([], [
    'post_uuid' => 'BULKCTX001',
    'post_keyword' => 'texas holdem,  omaha hi,',
    'post_bulkkeyword' => 'enable',
    'post_gitname' => 'shpoker',
    'post_domain' => 'shpoker.com',
    'post_lang' => 'ja',
    'post_geo' => 'JP',
    'post_pubdir' => 'news',
    'post_status' => 'draft',
    'setupNum' => 'ckeditorFormated',
], 'POST', [], '/topicops.php');
$trows = db("SELECT * FROM sitetopic WHERE git_name = 'shpoker'");
test('topic bulk inserts 2 rows', count($trows) === 2, (string)count($trows));
test('topic bulk trims keywords', count(array_filter(array_column($trows, 'keyword'), function ($k) { return $k !== ''; })) === 2);

echo "== topicops: upsert by keyword+git_name ==\n";
runRequest([], [
    'post_uuid' => 'BULKCTX001',
    'post_keyword' => 'texas holdem',
    'post_bulkkeyword' => 'enable',
    'post_gitname' => 'shpoker',
    'post_domain' => 'shpoker.com',
    'post_lang' => 'ja',
    'post_geo' => 'JP',
    'post_pubdir' => 'faqs',
    'post_status' => 'disable',
    'setupNum' => 'ckeditorFormated',
], 'POST', [], '/topicops.php');
$trows = db("SELECT * FROM sitetopic WHERE git_name = 'shpoker'");
test('topic upsert no duplicate', count($trows) === 2, (string)count($trows));
$tHoldem = array_values(array_filter($trows, function ($r) { return $r['keyword'] === 'texas holdem'; }));
test('topic upsert updates fields', isset($tHoldem[0]) && $tHoldem[0]['pubdir'] === 'faqs' && $tHoldem[0]['status'] === 'disable');

echo "== topicops: edit via eid ==\n";
$tRows = db("SELECT * FROM sitetopic WHERE keyword = 'poker strategy'");
$tCtxId = count($tRows) === 1 ? $tRows[0]['ctx_id'] : '';
$html = runRequest(['eid' => $tCtxId], [], 'GET', [], '/topicops.php');
test('topic GET eid prefills form', $tCtxId !== '' && strpos($html, 'name="post_keyword"') !== false && strpos($html, 'value="poker strategy"') !== false);
test('topic GET eid shows edit title', strpos($html, '话题编辑') !== false);
runRequest([], [
    'post_uuid' => $tCtxId,
    'post_keyword' => 'poker strategy guide',
    'post_gitname' => 'testpoker',
    'post_domain' => 'testpoker.com',
    'post_lang' => 'en',
    'post_geo' => 'US',
    'post_pubdir' => 'article',
    'post_status' => 'enable',
    'setupNum' => 'ckeditorFormated',
], 'POST', [], '/topicops.php');
$trows = db("SELECT * FROM sitetopic WHERE keyword = 'poker strategy guide'");
test('topic edit renames row', count($trows) === 1, (string)count($trows));
if (count($trows) === 1) {
    test('topic edit keeps ctx_id', $trows[0]['ctx_id'] === $tCtxId, ($trows[0]['ctx_id'] ?? '') . ' vs ' . $tCtxId);
}
test('topic edit unknown eid falls back to new form', strpos(runRequest([], [], 'GET', ['eid' => 'nope-missing'], '/topicops.php'), '话题录入') !== false);

db("UPDATE sitetopic SET pubdir = 'custom-dir-not-in-config' WHERE ctx_id = '" . $tCtxId . "'");
$html = runRequest(['eid' => $tCtxId], [], 'GET', [], '/topicops.php');
test('topic GET keeps pubdir config value as option', strpos($html, '<option data-subtext="配置值" value="custom-dir-not-in-config" selected>') !== false, 'pubdir fallback missing');
test('topic GET pubdir still lists config options', strpos($html, '<option value="article">article</option>') !== false, substr($html, 0, 200));

echo "== topicops: CSRF ==\n";
$html = runRequest([], [
    'post_uuid' => 'TOPICCSRF1',
    'post_keyword' => 'csrfkw',
    'post_gitname' => 'testpoker',
    'post_domain' => 'testpoker.com',
    'post_lang' => 'en',
    'post_geo' => 'US',
    'post_pubdir' => 'article',
    'post_status' => 'enable',
    'csrf_token' => 'deadbeefdeadbeefdeadbeefdeadbeef',
    'setupNum' => 'ckeditorFormated',
], 'POST', ['siteops_uid' => 'client1'], '/topicops.php');
test('topic CSRF bad token rejected', strpos($html, 'CSRF token invalid') !== false);
test('topic CSRF rejection writes nothing', count(db("SELECT * FROM sitetopic WHERE keyword = 'csrfkw'")) === 0);

echo "== articleops: form ==\n";
$html = runRequest([], [], 'GET', [], '/article_new.php');
test('article GET renders card form', strpos($html, 'id="wechatpost"') !== false && strpos($html, 'class="card card-sops"') !== false);
test('article GET csrf hidden', strpos($html, 'name="csrf_token"') !== false);
test('article GET setupNum marker hidden', strpos($html, 'id="setupNum"') !== false && strpos($html, 'value="ckeditorFormated"') !== false);
test('article GET uuid generated', preg_match('/id="post_uuid"[^>]*value="([^"]+)"/', $html, $am) === 1 && strlen($am[1]) > 10, $am[1] ?? 'no uuid');
test('article GET ckeditor assets', strpos($html, 'js/ckeditor5/ckeditor5.js') !== false && strpos($html, 'ckeditor5.css') !== false && strpos($html, 'js/slug.js') !== false);
test('article GET word count and tools', strpos($html, 'id="word-count"') !== false && strpos($html, 'id="list2number"') !== false && strpos($html, 'id="removeBlankLines"') !== false);
test('article GET pubdomain global + site options', strpos($html, '>global</option>') !== false && strpos($html, '>testpoker.com</option>') !== false);
test('article GET language/translateto options removed', strpos($html, '>en</option>') !== false && strpos($html, 'name="post_translate_to_langs[]"') === false && strpos($html, 'id="autotranslate"') === false, substr($html, 0, 200));
test('article GET unified header/footer', strpos($html, 'sops-sidebar') !== false && strpos($html, 'footer-sops') !== false);
test('article GET image upload flow', strpos($html, 'id="imagesource"') !== false && strpos($html, 'imgbb_proxy.php') !== false && strpos($html, 'X-CSRF-Token') !== false);
test('article GET preview button', strpos($html, 'id="previewImageTrigger"') !== false && strpos($html, 'btn-outline-primary') !== false && strpos($html, 'bi bi-eye') !== false && strpos($html, 'imagePreviewModal') !== false);
test('article POST site_list queries siteops db', (function () {
    \App\Repositories\SiteRepository::upsertByDomain([
        'git_name' => 'testlist.com',
        'domain' => 'testlist.com',
        'site_title' => 'Test List Site',
        'languages' => 'zh,en',
        'status' => 'draft',
        'theme_type' => 'poker',
    ]);
    $resp = runRequest([], ['action' => 'site_list', 'csrf_token' => \App\Support\Security::csrfToken()], 'POST', [], '/article_new.php');
    $data = json_decode($resp, true);
    $found = false;
    if (is_array($data) && isset($data['total']) && is_array($data['rows'])) {
        foreach ($data['rows'] as $row) {
            if (isset($row['domain']) && $row['domain'] === 'testlist.com' && strpos((string)$row['languages'], 'zh') !== false) {
                $found = true;
                break;
            }
        }
    }
    return is_array($data) && isset($data['total']) && $found;
})());

echo "== wechatops: form ==\n";
$html = runRequest([], [], 'GET', [], '/wechat_import.php');
test('wechat GET renders import form', strpos($html, 'id="wechatpost"') !== false && strpos($html, 'id="wx_url_input"') !== false && strpos($html, 'id="wx_extract_btn"') !== false);
test('wechat GET cover sync + batch badges', strpos($html, 'id="imgbbSyncThumb"') !== false && strpos($html, 'id="uploadImgbbButton"') !== false && strpos($html, 'imgbb_sync') !== false && strpos($html, 'imgbb_batch_sync') !== false);
test('wechat GET prefill fields', strpos($html, 'id="post_static_thumbnail"') !== false && strpos($html, 'id="post_title"') !== false && strpos($html, 'name="post_ckeditor_contents"') !== false);
$htmlBad = runRequest(['wx_url' => 'https://example.com/not-weixin'], [], 'GET', [], '/wechat_import.php');
test('wechat GET invalid wx_url notice', strpos($htmlBad, '仅支持 mp.weixin.qq.com') !== false);
$htmlMenu = runRequest([], [], 'GET', [], '/siteops.php');
test('wechat menu child added', strpos($htmlMenu, 'wechat_import.php') !== false && strpos($htmlMenu, 'bi-wechat') !== false);
test('wechat slugify ascii', App\Services\WeChatService::slugify('Hello World Test') === 'hello-world-test', App\Services\WeChatService::slugify('Hello World Test'));
test('wechat extract rejects empty url', (function () {
    $r = App\Services\WeChatService::extract('');
    return isset($r['error']) && $r['error'] !== '';
})());
test('wechat isWeixinArticleUrl', App\Services\WeChatService::isWeixinArticleUrl('https://mp.weixin.qq.com/s/abc') === true && App\Services\WeChatService::isWeixinArticleUrl('https://mp.weixin.qq.com/s') === true && App\Services\WeChatService::isWeixinArticleUrl('https://example.com/x') === false);
$r = runRequest([], ['action' => 'imgbb_sync', 'url' => 'https://example.com/x.jpg', 'csrf_token' => 'deadbeefdeadbeefdeadbeefdeadbeef'], 'POST', ['siteops_uid' => 'wxclient1'], '/wechat_import.php');
$d = json_decode($r, true);
test('wechat imgbb_sync bad csrf rejected', is_array($d) && isset($d['ok']) && $d['ok'] === false && isset($d['error']) && strpos($d['error'], 'CSRF') !== false, $r);
$r = runRequest([], ['action' => 'imgbb_batch_sync', 'urls' => json_encode(['https://example.com/a.jpg']), 'csrf_token' => 'deadbeefdeadbeefdeadbeefdeadbeef'], 'POST', ['siteops_uid' => 'wxclient1'], '/wechat_import.php');
$d = json_decode($r, true);
test('wechat imgbb_batch_sync bad csrf rejected', is_array($d) && isset($d['ok']) && $d['ok'] === false && isset($d['error']) && strpos($d['error'], 'CSRF') !== false, $r);
$r = runRequest([], ['action' => 'site_list', 'csrf_token' => \App\Support\Security::csrfToken()], 'POST', [], '/wechat_import.php');
$d = json_decode($r, true);
test('wechat POST site_list queries siteops db', (function () use ($d) {
    if (!is_array($d) || !isset($d['total']) || !is_array($d['rows'])) {
        return false;
    }
    foreach ($d['rows'] as $row) {
        if (isset($row['domain']) && $row['domain'] === 'testlist.com') {
            return true;
        }
    }
    return false;
})());

echo "== wechatops: cookie config file ==\n";
$cookieTpl = $dataDir . '/wechat.cookie.php';
file_put_contents($cookieTpl, "<?php return ['cookie' => 'wxlogin=abc123', 'http_headers' => []];");
putenv('APP_WECHAT_COOKIE_FILE=' . $cookieTpl);
\App\Config::reset();
$wc = \App\Config::wechatConfig();
test('wechat config defaults merged', count($wc['http_headers']) >= 10 && $wc['timeout'] === 30 && $wc['max_retries'] === 2);
test('wechat cookie file cookie wins', $wc['cookie'] === 'wxlogin=abc123', $wc['cookie']);
test('wechat empty headers keep defaults', count($wc['http_headers']) >= 10, '');
file_put_contents($cookieTpl, "<?php return ['cookie' => 'wxlogin=xyz789', 'http_headers' => ['User-Agent: CustomAgent']];");
\App\Config::reset();
$wc = \App\Config::wechatConfig();
test('wechat cookie file headers replace', $wc['http_headers'] === ['User-Agent: CustomAgent'] && $wc['cookie'] === 'wxlogin=xyz789');
unlink($cookieTpl);
putenv('APP_WECHAT_COOKIE_FILE=' . $cookieTpl);
\App\Config::reset();
$wc = \App\Config::wechatConfig();
test('wechat missing cookie file falls back', $wc['cookie'] === '' && count($wc['http_headers']) >= 10);
putenv('APP_WECHAT_COOKIE_FILE');
\App\Config::reset();
test('wechat_cookie_php exists in app root', is_file(\App\Config::wechatConfigFile()));

echo "== wechatops: cookie config manage page ==\n";
$wcManageFile = $dataDir . '/wechat_cookie_manage.php';
@unlink($wcManageFile);
putenv('APP_WECHAT_COOKIE_FILE=' . $wcManageFile);
\App\Config::reset();
$html = runRequest([], [], 'GET', [], '/wechat_cookie.php');
test('cookie manage GET renders form', strpos($html, '微信cookie配置') !== false && strpos($html, 'name="cookie"') !== false && strpos($html, 'name="http_headers"') !== false && strpos($html, 'name="max_retries"') !== false, substr($html, 0, 200));
test('cookie manage GET no empty alert', preg_match('/<div class="alert alert-success py-2 small">\s*<\/div>/', $html) === 0, substr($html, 0, 200));
test('cookie manage GET shows effective defaults', strpos($html, 'name="timeout"') !== false && strpos($html, 'value="30"') !== false, substr($html, 0, 200));
test('cookie manage menu child added', strpos($html, 'wechat_cookie.php') !== false && strpos($html, 'bi-cookie') !== false);
$html = runRequest([], ['csrf_token' => 'x', 'cookie' => 'wxlogin=newcookie', 'http_headers' => '["User-Agent: CookiePageAgent"]', 'wechat_forwarded_for' => '1.2.3.4', 'proxy' => 'http://127.0.0.1:8080', 'connect_timeout' => '5', 'timeout' => '12', 'max_retries' => '3'], 'POST', [], '/wechat_cookie.php');
test('cookie manage POST saves with message', strpos($html, '已保存') !== false, substr($html, 0, 200));
\App\Config::reset();
$wcSaved = \App\Config::wechatConfig();
test('cookie manage POST persists config', $wcSaved['cookie'] === 'wxlogin=newcookie' && $wcSaved['http_headers'] === ['User-Agent: CookiePageAgent'] && $wcSaved['wechat_forwarded_for'] === '1.2.3.4' && $wcSaved['proxy'] === 'http://127.0.0.1:8080' && $wcSaved['connect_timeout'] === 5 && $wcSaved['timeout'] === 12 && $wcSaved['max_retries'] === 3, json_encode($wcSaved, JSON_UNESCAPED_UNICODE));
test('cookie manage writes php file', is_file($wcManageFile) && strpos((string)file_get_contents($wcManageFile), "wxlogin=newcookie") !== false);
$html = runRequest([], ['csrf_token' => 'x', 'cookie' => 'k', 'http_headers' => 'not-json', 'connect_timeout' => '5', 'timeout' => '12', 'max_retries' => '1'], 'POST', [], '/wechat_cookie.php');
test('cookie manage rejects bad headers json', strpos($html, '保存失败') !== false && strpos($html, 'http_headers') !== false, substr($html, 0, 200));
\App\Config::reset();
test('cookie manage bad headers not saved', \App\Config::wechatConfig()['cookie'] === 'wxlogin=newcookie');
$html = runRequest([], ['csrf_token' => 'x', 'cookie' => 'k', 'http_headers' => '[]', 'connect_timeout' => 'abc', 'timeout' => '12', 'max_retries' => '1'], 'POST', [], '/wechat_cookie.php');
test('cookie manage rejects bad timeout', strpos($html, '保存失败') !== false, substr($html, 0, 200));
$html = runRequest([], ['csrf_token' => 'bad', 'cookie' => 'k', 'http_headers' => '[]', 'connect_timeout' => '5', 'timeout' => '12', 'max_retries' => '1'], 'POST', ['siteops_uid' => 'csrfuser'], '/wechat_cookie.php');
test('cookie manage bad csrf rejected', strpos($html, 'CSRF') !== false, substr($html, 0, 200));
@unlink($wcManageFile);
putenv('APP_WECHAT_COOKIE_FILE');
\App\Config::reset();

echo "== cache manage page ==\n";
$cacheCfgFile = APP_PATH . '/cache.config.php';
@unlink($cacheCfgFile);
\App\Support\Cache::reset();
$html = runRequest([], [], 'GET', [], '/cache_manage.php');
test('cache manage GET renders page', strpos($html, '缓存管理') !== false && strpos($html, 'name="redis_host"') !== false && strpos($html, 'name="redis_port"') !== false, substr($html, 0, 200));
test('cache manage GET no empty alert', preg_match('/<div class="alert alert-success py-2 small">\s*<\/div>/', $html) === 0, substr($html, 0, 200));
test('cache manage GET shows file backend', strpos($html, '文件') !== false && strpos($html, '缓存后端') !== false, substr($html, 0, 200));
test('cache manage menu child added', strpos($html, 'cache_manage.php') !== false && strpos($html, 'bi-lightning-charge') !== false);

$html = runRequest([], ['action' => 'save_config', 'csrf_token' => 'x', 'redis_host' => '127.0.0.1', 'redis_port' => '6390', 'redis_auth' => 'secret123', 'redis_db' => '2', 'redis_timeout' => '1.0'], 'POST', [], '/cache_manage.php');
test('cache manage POST saves config', strpos($html, '已保存') !== false, substr($html, 0, 200));
test('cache manage writes config file', is_file($cacheCfgFile) && strpos((string)file_get_contents($cacheCfgFile), "'host' => '127.0.0.1'") !== false && strpos((string)file_get_contents($cacheCfgFile), "'port' => 6390") !== false && strpos((string)file_get_contents($cacheCfgFile), "'auth' => 'secret123'") !== false && strpos((string)file_get_contents($cacheCfgFile), "'db' => 2") !== false);
\App\Support\Cache::reset();
$cfgLoaded = is_file($cacheCfgFile) ? (include $cacheCfgFile) : [];
test('cache manage config file returns array', is_array($cfgLoaded) && $cfgLoaded['host'] === '127.0.0.1' && $cfgLoaded['port'] === 6390 && $cfgLoaded['auth'] === 'secret123' && $cfgLoaded['db'] === 2 && (float)$cfgLoaded['timeout'] === 1.0, json_encode($cfgLoaded, JSON_UNESCAPED_UNICODE));

$html = runRequest([], ['action' => 'save_config', 'csrf_token' => 'x', 'redis_host' => '127.0.0.1', 'redis_port' => 'abc', 'redis_auth' => '', 'redis_db' => '0', 'redis_timeout' => '0.5'], 'POST', [], '/cache_manage.php');
test('cache manage rejects bad port', strpos($html, '端口') !== false, substr($html, 0, 200));

$html = runRequest([], ['action' => 'save_config', 'csrf_token' => 'x', 'redis_host' => '127.0.0.1', 'redis_port' => '6379', 'redis_auth' => '', 'redis_db' => '99', 'redis_timeout' => '0.5'], 'POST', [], '/cache_manage.php');
test('cache manage rejects bad db', strpos($html, 'DB') !== false, substr($html, 0, 200));

$html = runRequest([], ['action' => 'save_config', 'csrf_token' => 'bad', 'redis_host' => '', 'redis_port' => '6379', 'redis_auth' => '', 'redis_db' => '0', 'redis_timeout' => '0.5'], 'POST', ['siteops_uid' => 'csrfuser'], '/cache_manage.php');
test('cache manage bad csrf rejected', strpos($html, 'CSRF') !== false, substr($html, 0, 200));

$html = runRequest([], ['action' => 'save_config', 'csrf_token' => 'x', 'redis_host' => '', 'redis_port' => '6379', 'redis_auth' => '', 'redis_db' => '0', 'redis_timeout' => '0.5'], 'POST', [], '/cache_manage.php');
test('cache manage empty host clears config', strpos($html, '回退到文件缓存') !== false, substr($html, 0, 200));

\App\Support\Cache::set('test:flush', 'value1', 60);
test('cache flushAll pre-check', \App\Support\Cache::get('test:flush') === 'value1');
$html = runRequest([], ['action' => 'flush', 'csrf_token' => 'x'], 'POST', [], '/cache_manage.php');
test('cache flush POST shows message', strpos($html, '缓存已清空') !== false, substr($html, 0, 200));
test('cache flushAll cleared entry', \App\Support\Cache::get('test:flush') === null);

$html = runRequest([], ['action' => 'flush', 'csrf_token' => 'bad'], 'POST', ['siteops_uid' => 'csrfuser'], '/cache_manage.php');
test('cache flush bad csrf rejected', strpos($html, 'CSRF') !== false, substr($html, 0, 200));

@unlink($cacheCfgFile);
\App\Support\Cache::reset();

echo "== cache layer unit ==\n";
\App\Support\Cache::forget('unit:test');
test('cache get miss returns null', \App\Support\Cache::get('unit:test') === null);
\App\Support\Cache::set('unit:test', ['data' => 42], 60);
test('cache set+get roundtrip', \App\Support\Cache::get('unit:test')['data'] === 42);
$calls = 0;
$v1 = \App\Support\Cache::remember('unit:remember', 60, function () use (&$calls) { $calls++; return 'computed'; });
$v2 = \App\Support\Cache::remember('unit:remember', 60, function () use (&$calls) { $calls++; return 'computed'; });
test('cache remember computes once', $v1 === 'computed' && $v2 === 'computed' && $calls === 1, "calls=$calls");
\App\Support\Cache::forget('unit:remember');
\App\Support\Cache::forget('unit:test');
$ts10 = substr((string)time(), 0, 10);
$wxCtx = $ts10 . '99wximport0';
$html = runRequest([], [
    'post_uuid' => $wxCtx,
    'post_url' => 'https://mp.weixin.qq.com/s/wxorigin',
    'post_title' => 'WeChat Imported Article',
    'post_static_thumbnail' => 'https://img.example.com/wxcover.jpg',
    'post_tag' => 'wechat, import',
    'post_keyword' => 'wechat import',
    'post_description' => 'Imported from WeChat.',
    'post_ckeditor_contents' => '<p>WeChat content here.</p>',
    'post_lang' => 'zh',
    'post_series' => 'news',
    'post_pubdir' => 'article',
    'post_savename' => 'wechat-imported-article',
    'post_pubdomain' => ['testpoker.com'],
    'post_globalpublish' => 'no',
    'csrf_token' => 'x',
    'setupNum' => 'ckeditorFormated',
], 'POST', [], '/wechat_import.php');
$wrows = db("SELECT * FROM article WHERE ctx_id = '$wxCtx'");
test('wechat POST inserts row', count($wrows) === 1, (string)count($wrows));
if (count($wrows) === 1) {
    test('wechat row fields', $wrows[0]['title'] === 'WeChat Imported Article' && $wrows[0]['url'] === 'https://mp.weixin.qq.com/s/wxorigin' && $wrows[0]['lang'] === 'zh' && $wrows[0]['savename'] === 'wechat-imported-article', $wrows[0]['title']);
    test('wechat row pubdomain', $wrows[0]['pubdomain'] === 'testpoker.com', $wrows[0]['pubdomain']);
    test('wechat row json content', strpos((string)$wrows[0]['json'], '<p>WeChat content here.</p>') !== false);
}
$ctxId = $ts10 . '12345abcde';
$html = runRequest([], [
    'post_uuid' => $ctxId,
    'post_url' => 'https://example.com/original.html',
    'post_title' => 'Poker Strategy Guide',
    'post_static_thumbnail' => 'https://img.example.com/cover.jpg',
    'post_iframesrc' => 'https://img.example.com/gif1.gif',
    'post_tag' => 'poker, strategy, guide',
    'post_keyword' => 'poker strategy, texas holdem',
    'post_description' => 'A complete guide to poker strategy.',
    'post_ckeditor_contents' => '<h2>Intro</h2><p>Poker is fun.</p>',
    'post_lang' => 'en',
    'post_series' => 'news',
    'post_pubdir' => 'article',
    'post_savename' => 'poker-strategy-guide',
    'post_pubdomain' => ['testpoker.com', 'shpoker.com'],
    'post_globalpublish' => 'no',
    'post_translate_to_langs' => ['ja', 'es'],
    'csrf_token' => 'x',
    'setupNum' => 'ckeditorFormated',
], 'POST', [], '/article_new.php');
$arows = db("SELECT * FROM article WHERE ctx_id = '$ctxId'");
test('article POST inserts row', count($arows) === 1, (string)count($arows));
if (count($arows) === 1) {
    $arow = $arows[0];
    test('article row fields', $arow['title'] === 'Poker Strategy Guide' && $arow['keyword'] === 'poker strategy,texas holdem' && $arow['tags'] === 'poker,strategy,guide' && $arow['lang'] === 'en' && $arow['series'] === 'news' && $arow['pubdir'] === 'article' && $arow['globalpublish'] === 'no' && $arow['savename'] === 'poker-strategy-guide', $arow['title']);
    test('article row pubdomain joined', $arow['pubdomain'] === 'testpoker.com,shpoker.com', $arow['pubdomain']);
    test('article row translate langs joined', $arow['translate_to_langs'] === 'ja,es', $arow['translate_to_langs']);
    test('article row update_date Z format', preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}(?::?\d{2})?)$/', (string)$arow['update_date']) === 1, $arow['update_date']);
    $ajson = json_decode($arow['json'], true);
    test('article row json valid', is_array($ajson));
    if (is_array($ajson)) {
        test('article json createAt from uuid ts', isset($ajson['createAt']['text'][0]) && (int)$ajson['createAt']['text'][0] === (int)$ts10, var_export($ajson['createAt'] ?? null, true));
        test('article json title/tags/keywords split', $ajson['title']['text'][0] === 'Poker Strategy Guide' && $ajson['tags']['text'] === ['poker', 'strategy', 'guide'] && $ajson['keywords']['text'] === ['poker strategy', 'texas holdem'], '');
        test('article json content html', isset($ajson['content']['html'][0]) && strpos($ajson['content']['html'][0], '<p>Poker is fun.</p>') !== false, '');
        test('article json pubdomain + translate arrays', $ajson['pubdomain'] === ['testpoker.com', 'shpoker.com'] && $ajson['translate_to_langs'] === ['ja', 'es'], '');
        test('article json slug/savename/url', $ajson['slug']['text'][0] === 'poker-strategy-guide' && $ajson['savename']['text'][0] === 'poker-strategy-guide' && $ajson['url'] === 'https://example.com/original.html', '');
        test('article json upload_site default', ($ajson['upload_site'] ?? '') === 'https://wptg.wptdata.com', (string)($ajson['upload_site'] ?? ''));
        test('article json globalpublish no', ($ajson['globalpublish'] ?? '') === 'no', '');
    }
}
test('article json file written', file_exists($dataDir . '/json/' . $ctxId . '.json'));
if (file_exists($dataDir . '/json/' . $ctxId . '.json')) {
    $ajf = json_decode((string)file_get_contents($dataDir . '/json/' . $ctxId . '.json'), true);
    test('article json file matches row json', is_array($ajf) && $ajf['post_uuid'] === $ctxId && ($ajf['title']['text'][0] ?? '') === 'Poker Strategy Guide', '');
}
test('article confirm rendered', strpos($html, '文章已保存') !== false && strpos($html, 'json/') !== false && strpos($html, '再写一篇') !== false);
test('article confirm shows content html', strpos($html, '<p>Poker is fun.</p>') !== false);
test('article confirm shows pubdomain', strpos($html, 'testpoker.com,shpoker.com') !== false);
test('article no publish message without globalpublish', strpos($html, '发布任务已触发') === false);

echo "== article html extraction ==\n";
test('article html joins all fragments and skips empty', App\Services\ArticleService::htmlFirst(['html' => ['<p></p>', '<p>one</p>', '<p>two</p>']]) === "<p>one</p>\n<p>two</p>", '');
test('article html falls back to text list', App\Services\ArticleService::htmlFirst(['text' => ['<p>fallback</p>']]) === '<p>fallback</p>', '');

echo "== articleops: upsert by ctx_id ==\n";
$html = runRequest([], [
    'post_uuid' => $ctxId,
    'post_url' => 'https://example.com/original.html',
    'post_title' => 'Poker Strategy Guide v2',
    'post_static_thumbnail' => 'https://img.example.com/cover2.jpg',
    'post_tag' => 'poker',
    'post_keyword' => 'poker strategy',
    'post_description' => 'Updated description.',
    'post_ckeditor_contents' => '<p>Updated content.</p>',
    'post_lang' => 'en',
    'post_series' => 'news',
    'post_pubdir' => 'article',
    'post_savename' => 'poker-strategy-guide',
    'post_pubdomain' => ['testpoker.com'],
    'post_globalpublish' => 'no',
    'csrf_token' => 'x',
    'setupNum' => 'ckeditorFormated',
], 'POST', [], '/article_new.php');
$arows = db("SELECT * FROM article WHERE ctx_id = '$ctxId'");
test('article upsert keeps single row', count($arows) === 1, (string)count($arows));
test('article upsert updates content', count($arows) === 1 && strpos($arows[0]['content'], 'Updated content.') !== false && $arows[0]['title'] === 'Poker Strategy Guide v2', $arows[0]['title'] ?? '');
test('article upsert replaces pubdomain', count($arows) === 1 && $arows[0]['pubdomain'] === 'testpoker.com', $arows[0]['pubdomain'] ?? '');

echo "== articleops: edit via eid ==\n";
$html = runRequest(['eid' => $ctxId], [], 'GET', [], '/article_new.php');
test('article eid backfills title', strpos($html, 'value="Poker Strategy Guide v2"') !== false, '');
test('article eid backfills content', strpos($html, 'Updated content.') !== false, '');
test('article eid keeps same uuid', strpos($html, 'value="' . $ctxId . '"') !== false, '');
test('article eid backfills pubdomain selection', preg_match('/<option data-subtext="testpoker\.com\([^"]*\)" selected>testpoker\.com<\/option>/', $html) === 1, '');
test('article unknown eid falls back to new form', strpos(runRequest(['eid' => 'nope-missing'], [], 'GET', [], '/article_new.php'), '新建文章') !== false);

echo "== articleops: publish with globalpublish=yes ==\n";
$pubCtx = $ts10 . '99887pub01';
$html = runRequest([], [
    'post_uuid' => $pubCtx,
    'post_url' => '',
    'post_title' => 'Publishable Article',
    'post_static_thumbnail' => 'https://img.example.com/pub.jpg',
    'post_tag' => 'poker',
    'post_keyword' => 'publish',
    'post_description' => 'publish me',
    'post_ckeditor_contents' => '<p>publish content</p>',
    'post_lang' => 'en',
    'post_series' => 'news',
    'post_pubdir' => 'article',
    'post_savename' => 'publishable-article',
    'post_pubdomain' => ['testpoker.com'],
    'post_globalpublish' => 'yes',
    'post_translate_to_langs' => ['zh'],
    'csrf_token' => 'x',
    'setupNum' => 'ckeditorFormated',
], 'POST', [], '/article_new.php');
test('article publish confirm shows message', strpos($html, '发布任务已触发') !== false, substr($html, 0, 300));
$astatus = $dataDir . '/seodata/aigc_status.json';
test('article publish writes seodata/aigc_status.json', file_exists($astatus), '');
if (file_exists($astatus)) {
    $astatusJson = json_decode((string)file_get_contents($astatus), true);
    test('article aigc_status entry format', is_array($astatusJson) && isset($astatusJson[0]['ctx_id']) && $astatusJson[0]['ctx_id'] === $pubCtx && isset($astatusJson[0]['keyword']) && $astatusJson[0]['keyword'] === 'Publishable Article' && isset($astatusJson[0]['lang']) && $astatusJson[0]['lang'] === 'en' && isset($astatusJson[0]['pubdomain']) && $astatusJson[0]['pubdomain'] === 'testpoker.com' && isset($astatusJson[0]['createAt']) && isset($astatusJson[0]['publishAt']), substr((string)file_get_contents($astatus), 0, 200));
    unlink($astatus);
}
$seoJsonFile = $dataDir . '/seodata/json/' . $pubCtx . '.json';
test('article publish writes seodata/json/{uuid}.json', file_exists($seoJsonFile), $seoJsonFile);
if (file_exists($seoJsonFile)) {
    $seoJson = json_decode((string)file_get_contents($seoJsonFile), true);
    test('article seodata json is list of one record', is_array($seoJson) && count($seoJson) === 1 && isset($seoJson[0]['post_uuid']) && $seoJson[0]['post_uuid'] === $pubCtx && isset($seoJson[0]['title']['text'][0]) && $seoJson[0]['title']['text'][0] === 'Publishable Article', substr((string)file_get_contents($seoJsonFile), 0, 200));
    unlink($seoJsonFile);
}

echo "== articleops: CSRF ==\n";
$html = runRequest([], [
    'post_uuid' => $ts10 . '66666csrf01',
    'post_title' => 'CSRF Attack Article',
    'post_static_thumbnail' => 'https://img.example.com/x.jpg',
    'post_tag' => 'x',
    'post_keyword' => 'x',
    'post_description' => 'x',
    'post_ckeditor_contents' => '<p>x</p>',
    'post_lang' => 'en',
    'post_series' => 'news',
    'post_pubdir' => 'article',
    'post_savename' => 'x',
    'csrf_token' => 'deadbeefdeadbeefdeadbeefdeadbeef',
    'setupNum' => 'ckeditorFormated',
], 'POST', ['siteops_uid' => 'client1'], '/article_new.php');
test('article CSRF bad token rejected', strpos($html, 'CSRF token invalid') !== false, substr($html, 0, 120));
test('article CSRF rejection writes nothing', count(db("SELECT * FROM article WHERE ctx_id = '" . $ts10 . "66666csrf01'")) === 0);

echo "== articleops: list ==\n";
$html = runRequest([], [], 'GET', [], '/article_list.php');
test('article list renders table', strpos($html, '文章列表') !== false && strpos($html, 'articleTable') !== false);
test('article list edit link', strpos($html, 'article_new.php?eid=') !== false && strpos($html, 'articleDeleteConfirm') !== false && strpos($html, 'articleDeleteModal') !== false);
$importScriptPos = strpos($html, "var executeBtn = document.getElementById('articleImportExecuteBtn')");
$importModalPos = strpos($html, 'id="articleImportModal"');
test('article import script placed after modal markup', $importModalPos !== false && $importScriptPos !== false && $importModalPos < $importScriptPos);
test('article list unique ctx_id field (sort fix)', substr_count($html, "field: 'ctx_id'") === 1 && strpos($html, "field: '_op'") !== false);
$json = runRequest(['format' => 'json', 'offset' => 0, 'limit' => 20], [], 'GET', [], '/article_list.php');
$payload = json_decode($json, true);
test('article list json endpoint', is_array($payload) && isset($payload['total']) && (int)$payload['total'] >= 2 && is_array($payload['rows']) && isset($payload['rows'][0]['ctx_id']), substr($json, 0, 120));
$json = runRequest(['format' => 'json', 'search' => 'Poker Strategy Guide v2'], [], 'GET', [], '/article_list.php');
$payload = json_decode($json, true);
test('article list json search', is_array($payload) && (int)$payload['total'] === 1 && $payload['rows'][0]['ctx_id'] === $ctxId, substr($json, 0, 120));
$json = runRequest(['format' => 'json', 'sort' => 'id', 'order' => 'asc'], [], 'GET', [], '/article_list.php');
$payload = json_decode($json, true);
test('article list json sort asc', is_array($payload) && isset($payload['rows'][0]['ctx_id']), substr($json, 0, 120));

echo "== article list delete ==\n";
$json = runRequest([], ['action' => 'delete-article', 'ctx_id' => $ctxId, 'csrf_token' => 'x'], 'POST', [], '/article_list.php');
$payload = json_decode($json, true);
test('article list delete removes row', is_array($payload) && isset($payload['rows'][0]['ok']) && $payload['rows'][0]['ok'] === true && App\Repositories\ArticleRepository::byCtxId($ctxId) === null, substr($json, 0, 120));
$json = runRequest([], ['action' => 'delete-article', 'ctx_id' => 'NOPE-MISSING', 'csrf_token' => 'x'], 'POST', [], '/article_list.php');
$payload = json_decode($json, true);
test('article list delete unknown ctx rejected', is_array($payload) && isset($payload['rows'][0]['ok']) && $payload['rows'][0]['ok'] === false, substr($json, 0, 120));
$json = runRequest([], ['action' => 'delete-article', 'ctx_id' => $pubCtx, 'csrf_token' => 'x'], 'POST', [], '/article_list.php');
$payload = json_decode($json, true);
test('article delete removes published row', is_array($payload) && $payload['rows'][0]['ok'] === true, substr($json, 0, 120));

echo "== article list import log ==\n";
$json = runRequest([], ['action' => 'import-log', 'csrf_token' => 'x'], 'POST', [], '/article_list.php');
$payload = json_decode($json, true);
$firstRow = is_array($payload) && isset($payload['rows'][0]) ? $payload['rows'][0] : null;
test('article import-log returns summary', is_array($payload) && isset($firstRow['ok']) && $firstRow['ok'] === true && strpos((string)$firstRow['message'], '导入完成') !== false, substr($json, 0, 200));
$sumMsg = is_array($firstRow) ? (string)$firstRow['message'] : '';
$sumImported = preg_match('/新增 (\d+) 条/', $sumMsg, $m) ? (int)$m[1] : -1;
$sumSkipped = preg_match('/跳过 (\d+) 条/', $sumMsg, $m) ? (int)$m[1] : -1;
$sumMissing = preg_match('/缺失跳过 (\d+) 条/', $sumMsg, $m) ? (int)$m[1] : -1;
$sumFailed = preg_match('/失败 (\d+) 条/', $sumMsg, $m) ? (int)$m[1] : -1;
test('article import-log counts sum to 39 lines', $sumImported + $sumSkipped + $sumMissing + $sumFailed === 39 && $sumImported >= 30, $sumMsg);
$importedFirst = is_array($payload) && isset($payload['rows'][1]) ? $payload['rows'][1] : null;
$importedCtx = is_array($importedFirst) && !empty($importedFirst['ctx_id']) ? $importedFirst['ctx_id'] : '172620874766e3daeb9ae0f483394068';
$importedRow = App\Repositories\ArticleRepository::byCtxId($importedCtx);
test('article import-log row inserted with title', is_array($importedRow) && !empty($importedRow['title']), json_encode($importedRow, JSON_UNESCAPED_UNICODE));
$wxRow = App\Repositories\ArticleRepository::byCtxId('17868883506a81c09ebdc58113462089');
test('article import-log okx wechat row url from second column', is_array($wxRow) && (string)$wxRow['url'] === 'https://mp.weixin.qq.com/s/JvS8-gBEc-epBamg3knzSg', json_encode($wxRow, JSON_UNESCAPED_UNICODE));
test('article import-log writes seodata/json for imported row', file_exists($dataDir . '/seodata/json/' . $importedCtx . '.json'));
$seoJson = file_exists($dataDir . '/seodata/json/' . $importedCtx . '.json') ? json_decode((string)file_get_contents($dataDir . '/seodata/json/' . $importedCtx . '.json'), true) : null;
test('article import-log seodata/json is list of one record', is_array($seoJson) && count($seoJson) === 1 && isset($seoJson[0]['post_uuid']) && $seoJson[0]['post_uuid'] === $importedCtx, json_encode($seoJson, JSON_UNESCAPED_UNICODE));
test('article import-log updates aigc_status.json', file_exists($dataDir . '/seodata/aigc_status.json'));
$aigc = file_exists($dataDir . '/seodata/aigc_status.json') ? json_decode((string)file_get_contents($dataDir . '/seodata/aigc_status.json'), true) : null;
$aigcCtxs = is_array($aigc) ? array_column($aigc, 'ctx_id') : [];
test('article import-log aigc_status contains wechat row', is_array($aigcCtxs) && in_array('17868883506a81c09ebdc58113462089', $aigcCtxs, true), json_encode($aigc, JSON_UNESCAPED_UNICODE));
test('article import-log json file written', file_exists($dataDir . '/json/' . $importedCtx . '.json'));
$json = runRequest([], ['action' => 'import-log', 'csrf_token' => 'x'], 'POST', [], '/article_list.php');
$payload = json_decode($json, true);
$secondMsg = is_array($payload) && isset($payload['rows'][0]) ? (string)$payload['rows'][0]['message'] : '';
test('article import-log second run all skipped', preg_match('/新增 (\d+) 条/', $secondMsg, $m) === 1 && (int)$m[1] === 0, $secondMsg);

$tmpLog = $tmpDir . '/import_test.txt';
file_put_contents($tmpLog, $importedCtx . '|' . $importedCtx . '|{"title":{"text":["SKIPME"]},"post_uuid":"' . $importedCtx . '"}' . "\n" . "BADLINE|NOPE|{not-json" . "\n" . "NEWIMPORT001|NEWIMPORT001|{\"post_uuid\":\"NEWIMPORT001\",\"title\":{\"text\":[\"Imported New\"]},\"content\":{\"html\":[\"<p>hello</p>\"]},\"lang\":\"zh\"}" . "\n");
$svcResult = App\Services\ArticleService::importFromLogFile($tmpLog);
test('article import-log service counts', is_array($svcResult) && $svcResult['imported'] === 1 && $svcResult['skipped'] === 1 && $svcResult['failed'] === 1, json_encode($svcResult, JSON_UNESCAPED_UNICODE));
$svcRow = App\Repositories\ArticleRepository::byCtxId('NEWIMPORT001');
test('article import-log service row inserted', is_array($svcRow) && $svcRow['title'] === 'Imported New', json_encode($svcRow, JSON_UNESCAPED_UNICODE));
test('article import-log service json file written', file_exists($dataDir . '/json/NEWIMPORT001.json'));
$dupLog = $tmpDir . '/import_dup_test.txt';
file_put_contents($dupLog, "DUPCTX001|https://example.com/a|{\"post_uuid\":\"DUPCTX001\",\"title\":{\"text\":[\"First\"]}}\nDUPCTX001|https://example.com/b|{\"post_uuid\":\"DUPCTX001\",\"title\":{\"text\":[\"Second\"]}}\nNOJSONCTX01|https://example.com/c|/www/wwwroot/server/pokerjson/NOJSONCTX01.json\n");
$dupResult = App\Services\ArticleService::importFromLogFile($dupLog);
test('article import-log duplicate ctx skipped not failed', is_array($dupResult) && $dupResult['imported'] === 1 && $dupResult['skipped'] === 1 && $dupResult['missing'] === 1 && $dupResult['failed'] === 0, json_encode($dupResult, JSON_UNESCAPED_UNICODE));
$dupMissingRow = null;
foreach ((is_array($dupResult) ? $dupResult['rows'] : []) as $dupRow) {
    if (!empty($dupRow['missing'])) {
        $dupMissingRow = $dupRow;
        break;
    }
}
test('article import-log missing json reports raw path', is_array($dupMissingRow) && strpos((string)$dupMissingRow['message'], '/www/wwwroot/server/pokerjson/NOJSONCTX01.json') !== false, json_encode($dupMissingRow));
test('article import-log resolves absolute log path', App\Services\ArticleService::resolveLogPath('/abs/dir/log.txt') === '/abs/dir/log.txt' && App\Services\ArticleService::resolveLogPath('C:\\logs\\a.txt') === 'C:\\logs\\a.txt' && App\Services\ArticleService::resolveLogPath('editor_poker_allpost_list.txt') === APP_PATH . '/editor_poker_allpost_list.txt', App\Services\ArticleService::resolveLogPath('editor_poker_allpost_list.txt'));
$json = runRequest([], ['action' => 'import-log', 'csrf_token' => 'x'], 'POST', [], '/article_list.php');
$payload = json_decode($json, true);
$msgAfterSvc = is_array($payload) && isset($payload['rows'][0]) ? (string)$payload['rows'][0]['message'] : '';
test('article import-log service row skipped by http run', preg_match('/新增 (\d+) 条/', $msgAfterSvc, $m) === 1 && (int)$m[1] === 0, $msgAfterSvc);

$okxJson = '{"post_uuid":"OKXNEW01","title":{"text":["Okx Imported"]},"content":{"html":["<p>hi</p>"]},"lang":"zh","url":"https://mp.weixin.qq.com/s/OKXNEW01"}';
file_put_contents($tmpDir . '/okx_ref.json', $okxJson);
file_put_contents($tmpLog, "OKXNEW01|https://mp.weixin.qq.com/s/OKXNEW01|" . $tmpDir . "/okx_ref.json" . "\n" . "OKXMISS01|https://mp.weixin.qq.com/s/OKXMISS01|/www/wwwroot/wpk.cpanice.com/wpk/pokerjson/OKXMISS01.json" . "\n");
$svcResult = App\Services\ArticleService::importFromLogFile($tmpLog);
test('article import-log path format imports', is_array($svcResult) && $svcResult['imported'] === 1 && $svcResult['missing'] === 1 && $svcResult['failed'] === 0, json_encode($svcResult, JSON_UNESCAPED_UNICODE));
$okxRow = App\Repositories\ArticleRepository::byCtxId('OKXNEW01');
test('article import-log path format row inserted', is_array($okxRow) && $okxRow['title'] === 'Okx Imported' && $okxRow['url'] === 'https://mp.weixin.qq.com/s/OKXNEW01', json_encode($okxRow, JSON_UNESCAPED_UNICODE));
test('article import-log path format missing json skipped', App\Repositories\ArticleRepository::byCtxId('OKXMISS01') === null);
$okxLocal = $root . '/pokerjson/17868925356a81d0f739601057407153.json';
file_put_contents($tmpLog, "OKXREL01|OKXREL01|/www/wwwroot/wpk.cpanice.com/wpk/pokerjson/17868925356a81d0f739601057407153.json\n");
$svcResult = App\Services\ArticleService::importFromLogFile($tmpLog);
$okxRelRow = App\Repositories\ArticleRepository::byCtxId('OKXREL01');
test('article import-log path format basename fallback', is_array($svcResult) && $svcResult['imported'] === 1 && is_array($okxRelRow) && !empty($okxRelRow['title']) && (string)$okxRelRow['ctx_id'] === 'OKXREL01', json_encode($svcResult, JSON_UNESCAPED_UNICODE));

echo "== seo_report ==\n";
$html = runRequest([], [], 'GET', [], '/seo_report.php');
test('report default wordlist renders', strpos($html, '全部关键词') !== false && strpos($html, 'bootstrapTable') !== false);
test('report wordlist edit column present', strpos($html, 'keywordEditer') !== false);
$html = runRequest(['reporttype' => 'wordlist'], [], 'GET', [], '/seo_report.php');
test('report wordlist edit link to keywordops', strpos($html, 'keywordops.php?eid=') !== false);
$json = runRequest(['format' => 'json', 'reporttype' => 'wordlist'], [], 'GET', [], '/seo_report.php');
$payload = json_decode($json, true);
test('report wordlist json returns total+rows', is_array($payload) && isset($payload['total']) && $payload['total'] >= 1 && isset($payload['rows'][0]['keyword']), substr($json, 0, 120));
test('report wordlist json contains exported keyword', strpos($json, 'texas holdem') !== false);
$json = runRequest(['format' => 'json', 'reporttype' => 'wordlist', 'search' => 'texas'], [], 'GET', [], '/seo_report.php');
$payload = json_decode($json, true);
test('report wordlist json search filters', is_array($payload) && $payload['total'] >= 1 && strpos($json, 'texas holdem') !== false, substr($json, 0, 120));
$json = runRequest(['format' => 'json', 'reporttype' => 'wordlist', 'offset' => 0, 'limit' => 1], [], 'GET', [], '/seo_report.php');
$payload = json_decode($json, true);
$firstKw = is_array($payload) && isset($payload['rows'][0]) ? $payload['rows'][0]['id'] : null;
$json = runRequest(['format' => 'json', 'reporttype' => 'wordlist', 'offset' => 1, 'limit' => 1], [], 'GET', [], '/seo_report.php');
$payload = json_decode($json, true);
$secondKw = is_array($payload) && isset($payload['rows'][0]) ? $payload['rows'][0]['id'] : null;
test('report wordlist json offset paging differs', $secondKw !== null && $secondKw !== $firstKw, 'first=' . var_export($firstKw, true) . ' second=' . var_export($secondKw, true));
$html = runRequest(['reporttype' => 'topiclist'], [], 'GET', [], '/seo_report.php');
test('report topiclist renders rows', strpos($html, '话题列表') !== false && strpos($html, 'topicEditer') !== false);
test('report topiclist edit link to topicops', strpos($html, 'topicops.php?eid=') !== false);
$json = runRequest(['format' => 'json', 'reporttype' => 'topiclist'], [], 'GET', [], '/seo_report.php');
test('report topiclist json contains exported topic', strpos($json, 'poker strategy guide') !== false, substr($json, 0, 120));
$html = runRequest(['reporttype' => 'sitelist'], [], 'GET', [], '/seo_report.php');
test('report sitelist renders rows', strpos($html, '站点数据') !== false);
test('report sitelist edit link to siteops', strpos($html, 'siteops.php?eid=') !== false);
test('report sitelist action column name', strpos($html, '"title":"操作"') !== false, strpos($html, '"title":"操作"') !== false ? '' : 'column title not 操作');
test('report sitelist delete button rendered', strpos($html, 'siteDeleteConfirm') !== false && strpos($html, 'siteDeleteModal') !== false);
$json = runRequest(['format' => 'json', 'reporttype' => 'sitelist'], [], 'GET', [], '/seo_report.php');
test('report sitelist json contains test site', strpos($json, 'testpoker.com') !== false, substr($json, 0, 120));
$json = runRequest(['format' => 'json', 'reporttype' => 'sitelist', 'search' => 'testpoker.com'], [], 'GET', [], '/seo_report.php');
$payload = json_decode($json, true);
test('report sitelist json search filters', is_array($payload) && $payload['total'] >= 1 && isset($payload['rows'][0]['domain']) && $payload['rows'][0]['domain'] === 'testpoker.com', substr($json, 0, 120));

// --- siteops_setting.txt 导入：兼容 12 列现行布局与 11 列旧版布局 ---
echo "== siteops_setting import ==\n";
$impToken = substr(hash_hmac('sha256', 'csrf|impuid1', 'testcsrfsecret'), 0, 32);
$settingFile = $GLOBALS['dataDir'] . '/siteops_setting.txt';
$legacyJson = json_encode([
    'git_name' => 'legacysite.com', 'post_uuid' => null, 'git_account' => 'legacyacct',
    'domain' => 'legacysite.com', 'site_title' => 'Legacy Site', 'site_logo' => 'https://img.example.com/l.png',
    'languages' => 'vi', 'sns_id' => '@Legacy', 'topnav_menus' => 'A,B', 'keyword' => 'kw1,kw2',
    'theme_name' => 'legacysite.com', 'theme_type' => 'sport', 'sitedir' => '/root/hugo/legacysite.com',
    'deploy' => 'cloudflare', 'hostip' => '10.0.0.9', 'local_deploy' => 'cloudflare', 'local_hostip' => '10.0.0.9',
    'site_subtitle' => 'Legacy subtitle', 'status' => 'done',
], JSON_UNESCAPED_UNICODE);
// 旧版 = EXPORT_COLUMNS 去掉 git_account，共 11 列
$legacyLine = implode('|', [
    'LEGACYCTX001', 'legacysite.com', 'done', 'sport', 'vi',
    'legacysite.com', '@Legacy', 'A,B', 'Legacy Site', 'Legacy subtitle', $legacyJson,
]);
file_put_contents($settingFile, $legacyLine . "\n");
$parsedLegacy = App\Services\SiteService::parseSettingLine($legacyLine);
test('parseSettingLine accepts legacy 11 columns', is_array($parsedLegacy) && $parsedLegacy['legacy'] === true, var_export($parsedLegacy === null, true));
test('parseSettingLine recovers git_account from json', is_array($parsedLegacy) && $parsedLegacy['git_account'] === 'legacyacct', json_encode($parsedLegacy['git_account'] ?? null));
test('parseSettingLine maps legacy status not theme_type', is_array($parsedLegacy) && $parsedLegacy['status'] === 'done' && $parsedLegacy['theme_type'] === 'sport' && $parsedLegacy['languages'] === 'vi', json_encode([$parsedLegacy['status'] ?? null, $parsedLegacy['theme_type'] ?? null, $parsedLegacy['languages'] ?? null]));
test('parseSettingLine maps legacy sns_id from index 6', is_array($parsedLegacy) && $parsedLegacy['sns_id'] === '@Legacy' && $parsedLegacy['domain'] === 'legacysite.com', json_encode([$parsedLegacy['sns_id'] ?? null, $parsedLegacy['domain'] ?? null]));
$currentLine = implode('|', [
    'CURRENTCTX01', 'cursite.com', 'curacct', 'draft', 'poker', 'en',
    'cursite.com', 'cursns', 'C,D', 'Cur Site', 'Cur subtitle', $legacyJson,
]);
$parsedCurrent = App\Services\SiteService::parseSettingLine($currentLine);
test('parseSettingLine accepts current 12 columns', is_array($parsedCurrent) && $parsedCurrent['legacy'] === false && $parsedCurrent['git_account'] === 'curacct', json_encode($parsedCurrent['git_account'] ?? null));
test('parseSettingLine rejects wrong column count', App\Services\SiteService::parseSettingLine('a|b|c') === null, 'should be null');
test('parseSettingLine rejects invalid json tail', App\Services\SiteService::parseSettingLine(implode('|', array_fill(0, 11, 'x'))) === null, 'should be null');

$html = runRequest([], ['action' => 'import-site', 'csrf_token' => $impToken], 'POST', ['siteops_uid' => 'impuid1'], '/seo_report.php');
$payload = json_decode($html, true);
test('import-site imports legacy 11-column row', is_array($payload) && $payload['ok'] === true && strpos($payload['message'], '新增 1 条') !== false, substr($html, 0, 200));
test('import-site reports legacy row count', is_array($payload) && strpos($payload['message'], '旧版 11 列格式') !== false, substr($html, 0, 200));
$legacyRow = db("SELECT * FROM siteops WHERE ctx_id = 'LEGACYCTX001'");
test('import-site persisted legacy row', count($legacyRow) === 1 && $legacyRow[0]['domain'] === 'legacysite.com', json_encode($legacyRow));
test('import-site recovered git_account into column', count($legacyRow) === 1 && $legacyRow[0]['git_account'] === 'legacyacct', json_encode($legacyRow[0]['git_account'] ?? null));
test('import-site kept status from index 2 not index 3', count($legacyRow) === 1 && $legacyRow[0]['status'] === 'done' && $legacyRow[0]['theme_type'] === 'sport', json_encode($legacyRow));
$exportedLegacy = exportLines();
$legacyWidth = count($exportedLegacy) ? count(explode('|', $exportedLegacy[0])) : 0;
test('export after legacy import writes 12 columns', $legacyWidth === 12, 'width=' . $legacyWidth);

file_put_contents($settingFile, $currentLine . "\n");
$html = runRequest([], ['action' => 'import-site', 'csrf_token' => $impToken], 'POST', ['siteops_uid' => 'impuid1'], '/seo_report.php');
$payload = json_decode($html, true);
test('import-site imports current 12-column row', is_array($payload) && $payload['ok'] === true && strpos($payload['message'], '新增 1 条') !== false, substr($html, 0, 200));
$currentRow = db("SELECT * FROM siteops WHERE ctx_id = 'CURRENTCTX01'");
test('import-site persisted current row', count($currentRow) === 1 && $currentRow[0]['git_account'] === 'curacct' && $currentRow[0]['status'] === 'draft', json_encode($currentRow));

// 全量失败时必须跳过导出，否则会用库状态覆盖用户源文件
$doomed = implode('|', ['TOOBADCTX01', 'x', 'y']);
file_put_contents($settingFile, $doomed . "\n" . implode('|', ['TOOBADCTX02', 'p', 'q']) . "\n");
$html = runRequest([], ['action' => 'import-site', 'csrf_token' => $impToken], 'POST', ['siteops_uid' => 'impuid1'], '/seo_report.php');
$payload = json_decode($html, true);
test('import-site rejects all-bad file', is_array($payload) && $payload['ok'] === false && strpos($payload['message'], '全部无法解析') !== false, substr($html, 0, 200));
$after = trim((string)@file_get_contents($settingFile));
test('import-site does not overwrite source file on total failure', $after === $doomed . "\n" . implode('|', ['TOOBADCTX02', 'p', 'q']), 'source=' . $after);

// ReportService::sitelist 同样需接受旧版 11 列
file_put_contents($settingFile, $legacyLine . "\n");
$sitelistRows = App\Services\ReportService::sitelist();
test('ReportService sitelist reads legacy 11 columns', count($sitelistRows) === 1 && $sitelistRows[0]['git_account'] === 'legacyacct', json_encode($sitelistRows));
test('ReportService sitelist legacy row has all 12 keys', count($sitelistRows) === 1 && count(array_diff(App\Services\ReportService::SITELIST_COLUMNS, array_keys($sitelistRows[0]))) === 0, json_encode(array_keys($sitelistRows[0] ?? [])));

// --- topic_monitor_list.txt 导入：兼容 8 列现行布局与 9 列旧版布局 ---
echo "== topic_monitor_list import ==\n";
$impTokenT = substr(hash_hmac('sha256', 'csrf|imptuid1', 'testcsrfsecret'), 0, 32);
$topicFile = $dataDir . '/topic_monitor_list.txt';
$topicJson = json_encode([
    'git_name' => 'legacy-topic.com', 'domain' => 'legacy-topic.com', 'keyword' => 'legacy kw',
    'pubdir' => 'article', 'status' => 'enable', 'lang' => 'vi', 'geo' => 'JP', 'lasttask' => '20260101',
], JSON_UNESCAPED_UNICODE);
// 旧版 9 列 = topic_bulk_update_via_import.php 的列序，geo 为独立列
$topicLegacyLine = implode('|', [
    'LEGACYTOPIC1', 'legacy-topic.com', 'legacy-topic.com', 'legacy kw', 'article', 'enable', 'vi', 'JP', $topicJson,
]);
$parsedTopicLegacy = App\Services\TopicService::parseMonitorLine($topicLegacyLine);
test('parseMonitorLine accepts legacy 9 columns', is_array($parsedTopicLegacy) && $parsedTopicLegacy['legacy'] === true, var_export($parsedTopicLegacy === null, true));
test('parseMonitorLine legacy geo from column not json', is_array($parsedTopicLegacy) && $parsedTopicLegacy['geo'] === 'JP', json_encode($parsedTopicLegacy['geo'] ?? null));
test('parseMonitorLine legacy maps git_name/domain/keyword', is_array($parsedTopicLegacy) && $parsedTopicLegacy['git_name'] === 'legacy-topic.com' && $parsedTopicLegacy['domain'] === 'legacy-topic.com' && $parsedTopicLegacy['keyword'] === 'legacy kw', json_encode([$parsedTopicLegacy['git_name'] ?? null, $parsedTopicLegacy['keyword'] ?? null]));
test('parseMonitorLine legacy reads lasttask from json', is_array($parsedTopicLegacy) && $parsedTopicLegacy['lasttask'] === '20260101', json_encode($parsedTopicLegacy['lasttask'] ?? null));
$topicCurrentLine = implode('|', [
    'CURRENTTOPIC1', 'current kw', 'enable', 'cur-topic.com', 'cur-topic.com', 'article', 'en', $topicJson,
]);
$parsedTopicCurrent = App\Services\TopicService::parseMonitorLine($topicCurrentLine);
test('parseMonitorLine accepts current 8 columns', is_array($parsedTopicCurrent) && $parsedTopicCurrent['legacy'] === false, json_encode($parsedTopicCurrent['legacy'] ?? null));
test('parseMonitorLine current geo from json fallback', is_array($parsedTopicCurrent) && $parsedTopicCurrent['geo'] === 'JP', json_encode($parsedTopicCurrent['geo'] ?? null));
test('parseMonitorLine rejects wrong column count', App\Services\TopicService::parseMonitorLine('a|b|c') === null, 'should be null');
test('parseMonitorLine rejects invalid json tail', App\Services\TopicService::parseMonitorLine(implode('|', array_fill(0, 8, 'x'))) === null, 'should be null');

file_put_contents($topicFile, $topicLegacyLine . "\n");
$html = runRequest([], ['action' => 'import-topic', 'csrf_token' => $impTokenT], 'POST', ['siteops_uid' => 'imptuid1'], '/topiclist.php');
$payload = json_decode($html, true);
$impMsg = $payload['rows'][0]['message'] ?? '';
test('import-topic imports legacy 9-column row', is_array($payload) && ($payload['rows'][0]['ok'] ?? false) === true && strpos($impMsg, '新增 1 条') !== false, substr($html, 0, 200));
test('import-topic reports legacy row count', strpos($impMsg, '旧版 9 列格式') !== false, substr($html, 0, 200));
$legacyTopicRow = db("SELECT * FROM sitetopic WHERE ctx_id = 'LEGACYTOPIC1'");
test('import-topic persisted legacy row', count($legacyTopicRow) === 1 && $legacyTopicRow[0]['keyword'] === 'legacy kw' && $legacyTopicRow[0]['domain'] === 'legacy-topic.com', json_encode($legacyTopicRow));
test('import-topic persisted legacy geo', count($legacyTopicRow) === 1 && $legacyTopicRow[0]['geo'] === 'JP', json_encode($legacyTopicRow[0]['geo'] ?? null));
test('import-topic persisted legacy status not pubdir', count($legacyTopicRow) === 1 && $legacyTopicRow[0]['status'] === 'enable' && $legacyTopicRow[0]['pubdir'] === 'article', json_encode($legacyTopicRow));
$topicExportLines = array_values(array_filter(file($topicFile, FILE_IGNORE_NEW_LINES), function ($l) { return trim($l) !== ''; }));
$topicWidth = count($topicExportLines) ? count(explode('|', $topicExportLines[0])) : 0;
test('export after legacy topic import writes 8 columns', $topicWidth === 8, 'width=' . $topicWidth);

file_put_contents($topicFile, $topicCurrentLine . "\n");
$html = runRequest([], ['action' => 'import-topic', 'csrf_token' => $impTokenT], 'POST', ['siteops_uid' => 'imptuid1'], '/topiclist.php');
$payload = json_decode($html, true);
test('import-topic imports current 8-column row', ($payload['rows'][0]['ok'] ?? false) === true && strpos($payload['rows'][0]['message'] ?? '', '新增 1 条') !== false, substr($html, 0, 200));
$currentTopicRow = db("SELECT * FROM sitetopic WHERE ctx_id = 'CURRENTTOPIC1'");
test('import-topic persisted current row', count($currentTopicRow) === 1 && $currentTopicRow[0]['keyword'] === 'current kw' && $currentTopicRow[0]['geo'] === 'JP', json_encode($currentTopicRow));

// 全量失败时必须跳过导出，否则会用库状态覆盖用户源文件
$badTopic1 = implode('|', ['BADTOPIC001', 'x', 'y']);
$badTopic2 = implode('|', ['BADTOPIC002', 'p', 'q']);
file_put_contents($topicFile, $badTopic1 . "\n" . $badTopic2 . "\n");
$html = runRequest([], ['action' => 'import-topic', 'csrf_token' => $impTokenT], 'POST', ['siteops_uid' => 'imptuid1'], '/topiclist.php');
$payload = json_decode($html, true);
test('import-topic rejects all-bad file', ($payload['rows'][0]['ok'] ?? true) === false && strpos($payload['rows'][0]['message'] ?? '', '全部无法解析') !== false, substr($html, 0, 200));
$topicAfter = trim((string)@file_get_contents($topicFile));
test('import-topic does not overwrite source file on total failure', $topicAfter === $badTopic1 . "\n" . $badTopic2, 'source=' . $topicAfter);

// ReportService::topiclist 同样需接受旧版 9 列
file_put_contents($topicFile, $topicLegacyLine . "\n");
$topicRows = App\Services\ReportService::parseColumns(
    [$topicLegacyLine],
    App\Services\ReportService::TOPICLIST_COLUMNS,
    '',
    App\Services\TopicService::LEGACY_EXPORT_COLUMNS
);
test('ReportService topiclist reads legacy 9 columns', count($topicRows) === 1 && $topicRows[0]['keyword'] === 'legacy kw', json_encode($topicRows));
test('ReportService topiclist legacy row has all 8 keys', count($topicRows) === 1 && count(array_diff(App\Services\ReportService::TOPICLIST_COLUMNS, array_keys($topicRows[0]))) === 0, json_encode(array_keys($topicRows[0] ?? [])));

// --- keyword_monitor_list.txt 导入：与 site/topic 收敛为同一套严格解析 ---
echo "== keyword_monitor_list import ==\n";
$impTokenK = substr(hash_hmac('sha256', 'csrf|impkuid1', 'testcsrfsecret'), 0, 32);
$kwFile = $dataDir . '/keyword_monitor_list.txt';
$kwJson = json_encode([
    'git_name' => 'legacy-kw.com', 'domain' => 'legacy-kw.com', 'keyword' => 'legacy kw',
    'pubdir' => 'article', 'status' => 'enable', 'lang' => 'vi', 'geo' => 'JP', 'lasttask' => '20260202',
], JSON_UNESCAPED_UNICODE);
$kwLine = implode('|', ['LEGACYKW00001', 'legacy kw', 'enable', 'legacy-kw.com', 'article', 'vi', $kwJson]);
$parsedKw = App\Services\KeywordService::parseMonitorLine($kwLine);
test('parseMonitorLine keyword accepts 7 columns', is_array($parsedKw) && $parsedKw['legacy'] === false, var_export($parsedKw === null, true));
test('parseMonitorLine keyword reads geo from json', is_array($parsedKw) && $parsedKw['geo'] === 'JP', json_encode($parsedKw['geo'] ?? null));
test('parseMonitorLine keyword reads lasttask from json', is_array($parsedKw) && $parsedKw['lasttask'] === '20260202', json_encode($parsedKw['lasttask'] ?? null));
test('parseMonitorLine keyword maps all 6 columns', is_array($parsedKw) && $parsedKw['keyword'] === 'legacy kw' && $parsedKw['status'] === 'enable' && $parsedKw['git_name'] === 'legacy-kw.com' && $parsedKw['pubdir'] === 'article' && $parsedKw['lang'] === 'vi', json_encode($parsedKw));
test('parseMonitorLine keyword rejects 8 columns (wrong width)', App\Services\KeywordService::parseMonitorLine($kwLine . '|extra') === null, 'should be null');
test('parseMonitorLine keyword rejects 6 columns (wrong width)', App\Services\KeywordService::parseMonitorLine(implode('|', array_slice(explode('|', $kwLine), 0, 6))) === null, 'should be null');
test('parseMonitorLine keyword rejects invalid json tail', App\Services\KeywordService::parseMonitorLine(implode('|', array_fill(0, 7, 'x'))) === null, 'should be null');
test('parseMonitorLine keyword rejects empty ctx_id', App\Services\KeywordService::parseMonitorLine(implode('|', ['', 'kw', 'enable', 'g.com', 'article', 'en', $kwJson])) === null, 'should be null');

file_put_contents($kwFile, $kwLine . "\n");
$html = runRequest([], ['action' => 'import-keyword', 'csrf_token' => $impTokenK], 'POST', ['siteops_uid' => 'impkuid1'], '/seo_report.php');
$payload = json_decode($html, true);
test('import-keyword imports 7-column row', is_array($payload) && $payload['ok'] === true && strpos($payload['message'], '新增 1 条') !== false, substr($html, 0, 200));
$legacyKwRow = db("SELECT * FROM keywordmonitorlist WHERE ctx_id = 'LEGACYKW00001'");
test('import-keyword persisted row', count($legacyKwRow) === 1 && $legacyKwRow[0]['keyword'] === 'legacy kw' && $legacyKwRow[0]['git_name'] === 'legacy-kw.com', json_encode($legacyKwRow));
test('import-keyword persisted geo from json', count($legacyKwRow) === 1 && $legacyKwRow[0]['geo'] === 'JP', json_encode($legacyKwRow[0]['geo'] ?? null));
test('import-keyword persisted lasttask from json', count($legacyKwRow) === 1 && $legacyKwRow[0]['lasttask'] === '20260202', json_encode($legacyKwRow[0]['lasttask'] ?? null));
$kwExportLines = array_values(array_filter(file($kwFile, FILE_IGNORE_NEW_LINES), function ($l) { return trim($l) !== ''; }));
$kwWidth = count($kwExportLines) ? count(explode('|', $kwExportLines[0])) : 0;
test('export after keyword import writes 7 columns', $kwWidth === 7, 'width=' . $kwWidth);

// 全量失败时必须跳过导出，否则会用库状态覆盖用户源文件
$badKw1 = implode('|', ['BADKW000001', 'x', 'y']);
$badKw2 = implode('|', ['BADKW000002', 'p', 'q']);
file_put_contents($kwFile, $badKw1 . "\n" . $badKw2 . "\n");
$html = runRequest([], ['action' => 'import-keyword', 'csrf_token' => $impTokenK], 'POST', ['siteops_uid' => 'impkuid1'], '/seo_report.php');
$payload = json_decode($html, true);
test('import-keyword rejects all-bad file', is_array($payload) && $payload['ok'] === false && strpos($payload['message'], '全部无法解析') !== false, substr($html, 0, 200));
$kwAfter = trim((string)@file_get_contents($kwFile));
test('import-keyword does not overwrite source file on total failure', $kwAfter === $badKw1 . "\n" . $badKw2, 'source=' . $kwAfter);

// 混入坏行时：好行仍应导入，且坏行计数正确
file_put_contents($kwFile, $kwLine . "\n" . $badKw1 . "\n" . $badKw2 . "\n");
$html = runRequest([], ['action' => 'import-keyword', 'csrf_token' => $impTokenK], 'POST', ['siteops_uid' => 'impkuid1'], '/seo_report.php');
$payload = json_decode($html, true);
test('import-keyword partial file imports valid rows only', is_array($payload) && $payload['ok'] === true && strpos($payload['message'], '失败 2 条') !== false, substr($html, 0, 200));

// --- 报表 DB 回退：文件缺失或不可解析时不应空白 ---
echo "== report DB fallback ==\n";
@unlink($settingFile);
$rows = App\Services\ReportService::sitelist();
test('ReportService sitelist falls back to DB when file missing', count($rows) >= 1, 'rows=' . count($rows));
$sitelisted = [];
foreach ($rows as $r) { if (($r['domain'] ?? '') === 'testpoker.com') { $sitelisted = $r; break; } }
test('ReportService sitelist fallback carries git_account', $sitelisted !== [] && array_key_exists('git_account', $sitelisted) && ($sitelisted['git_account'] ?? '') === 'felangel79', json_encode($sitelisted['git_account'] ?? null));
test('ReportService sitelist fallback has all 12 columns', $sitelisted !== [] && count(array_diff(App\Services\ReportService::SITELIST_COLUMNS, array_keys($sitelisted))) === 0, json_encode(array_keys($sitelisted)));
// 不可解析（列数错乱）时同样回退
file_put_contents($settingFile, "bad|row|here\n");
$rows = App\Services\ReportService::sitelist();
test('ReportService sitelist falls back on unparseable file', count($rows) >= 1, 'rows=' . count($rows));

@unlink($kwFile);
$rows = App\Services\ReportService::wordlist();
test('ReportService wordlist falls back to DB when file missing', count($rows) >= 1, 'rows=' . count($rows));
// 用只存在于测试库的 canary 证明数据确实来自 DB，而非恰好读到别的库/文件
$kwCanary = [];
foreach ($rows as $r) { if (($r['ctx_id'] ?? '') === 'LEGACYKW00001') { $kwCanary = $r; break; } }
test('ReportService wordlist fallback serves test-DB canary row', $kwCanary !== [] && $kwCanary['keyword'] === 'legacy kw', json_encode($kwCanary));
// 不依赖具体 keyword（前面的编辑用例会改写它），直接校验任一行的键完整性
$kwAny = $kwCanary !== [] ? $kwCanary : (count($rows) ? $rows[0] : []);
test('ReportService wordlist fallback carries geo and lasttask', $kwAny !== [] && array_key_exists('geo', $kwAny) && array_key_exists('lasttask', $kwAny), json_encode(array_keys($kwAny)));
test('ReportService wordlist fallback has all 7 columns', $kwAny !== [] && count(array_diff(App\Services\ReportService::WORDLIST_COLUMNS, array_keys($kwAny))) === 0, json_encode(array_keys($kwAny)));
file_put_contents($kwFile, "bad|row|here\n");
$rows = App\Services\ReportService::wordlist();
test('ReportService wordlist falls back on unparseable file', count($rows) >= 1, 'rows=' . count($rows));

// 三个视图在文件缺失时都不应返回空
$json = runRequest(['format' => 'json', 'reporttype' => 'wordlist'], [], 'GET', [], '/seo_report.php');
$payload = json_decode($json, true);
test('report wordlist json not blank when file missing', is_array($payload) && $payload['total'] >= 1, substr($json, 0, 120));
$json = runRequest(['format' => 'json', 'reporttype' => 'sitelist'], [], 'GET', [], '/seo_report.php');
$payload = json_decode($json, true);
test('report sitelist json not blank when file missing', is_array($payload) && $payload['total'] >= 1, substr($json, 0, 120));
// 恢复导出文件，避免影响后续用例
\App\Services\ExportService::export();
\App\Services\KeywordService::export();
\App\Services\TopicService::export();
$json = runRequest(['format' => 'json', 'reporttype' => 'relateword'], [], 'GET', [], '/seo_report.php');
$payload = json_decode($json, true);
test('report relateword missing file empty state', is_array($payload) && $payload['total'] === 0, substr($json, 0, 120));
file_put_contents($dataDir . '/table_relatedword.txt', "createtime|subword|status|domain|pubdir|lang|mainword\n20260801|holdem tips|enable|testpoker.com|article|en|texas holdem\n");
$json = runRequest(['format' => 'json', 'reporttype' => 'relateword'], [], 'GET', [], '/seo_report.php');
$payload = json_decode($json, true);
test('report relateword parses fixture', is_array($payload) && $payload['total'] === 1 && strpos($json, 'holdem tips') !== false, substr($json, 0, 120));
unlink($dataDir . '/table_relatedword.txt');
$html = runRequest([], [], 'GET', [], '/seo_report.php');
test('report unified header/footer', strpos($html, 'sops-sidebar') !== false && strpos($html, 'footer-sops') !== false);
$html = runRequest(['reporttype' => 'sitelist'], [], 'GET', [], '/seo_report.php');
preg_match('/var csrf = \'([^\']+)\'/', $html, $mc);
test('report sitelist page carries csrf token', isset($mc[1]) && strlen($mc[1]) === 32, isset($mc[1]) ? $mc[1] : 'no token');
$html = runRequest(['reporttype' => 'topiclist'], [], 'GET', [], '/seo_report.php');
preg_match('/var csrf = \'([^\']+)\'/', $html, $mc2);
test('report topiclist page carries csrf token', isset($mc2[1]) && strlen($mc2[1]) === 32, isset($mc2[1]) ? $mc2[1] : 'no token');
$runId = 'DELREP' . substr(md5(uniqid('', true)), 0, 8);
$html = runRequest([], validPost([
    'post_uuid' => $runId,
    'post_gitname' => 'delrep-site',
    'post_domain' => 'delrep.com',
    'post_keyword' => 'delete regression',
    'post_sitetitle' => 'DelRep',
    'post_json' => '{"content":{}}',
]), 'POST');
$delToken = substr(hash_hmac('sha256', 'csrf|delrepuid1', 'testcsrfsecret'), 0, 32);
$html = runRequest([], ['action' => 'delete-site', 'ctx_id' => $runId, 'csrf_token' => 'wrong'], 'POST', ['siteops_uid' => 'delrepuid1'], '/seo_report.php');
test('report site delete requires csrf', strpos($html, 'CSRF token invalid') !== false && count(db("SELECT * FROM siteops WHERE ctx_id = '$runId'")) === 1, substr($html, 0, 120));
$html = runRequest([], ['action' => 'delete-site', 'ctx_id' => $runId, 'csrf_token' => $delToken], 'POST', ['siteops_uid' => 'delrepuid1'], '/seo_report.php');
test('report site delete works with csrf', strpos($html, '"ok":true') !== false && count(db("SELECT * FROM siteops WHERE ctx_id = '$runId'")) === 0, substr($html, 0, 120));

echo "== topic pages ==\n";
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('TOPICDATEREPORT1', 'testpoker', 'testpoker.com', 'date report topic', 'article', 'enable', 'en', 'US', '20260801093000', '{}', '2026-08-01 09:30:00')");
$html = runRequest([], [], 'GET', [], '/topiclist.php');
test('topic list page renders header/footer', strpos($html, 'sops-sidebar') !== false && strpos($html, 'footer-sops') !== false);
test('topic list page uses server-side table', strpos($html, "url: 'topiclist.php'") !== false && strpos($html, 'sidePagination: \'server\'') !== false);
test('topic list unique ctx_id field (sort fix)', substr_count($html, "field: 'ctx_id'") === 1 && strpos($html, "field: '_op'") !== false);
$json = runRequest(['format' => 'json'], [], 'GET', [], '/topiclist.php');
$payload = json_decode($json, true);
test('topic list json returns total+rows', is_array($payload) && isset($payload['total']) && $payload['total'] >= 1 && isset($payload['rows'][0]['ctx_id']), substr($json, 0, 120));
test('topic list json contains exported topic', strpos($json, 'poker strategy guide') !== false);
test('topic list json rows carry ctx_id for edit', strpos($json, 'topicops.php?eid=') !== false || (is_array($payload) && isset($payload['rows'][0]['ctx_id']) && $payload['rows'][0]['ctx_id'] !== ''));
$json = runRequest(['format' => 'json', 'search' => 'poker strategy guide'], [], 'GET', [], '/topiclist.php');
$payload = json_decode($json, true);
test('topic list json search filters rows', is_array($payload) && $payload['total'] >= 1 && strpos($json, 'poker strategy guide') !== false, substr($json, 0, 120));
$json = runRequest(['format' => 'json', 'offset' => 0, 'limit' => 1], [], 'GET', [], '/topiclist.php');
$payload = json_decode($json, true);
$firstId = is_array($payload) && isset($payload['rows'][0]) ? $payload['rows'][0]['id'] : null;
test('topic list json offset/limit page 1', $firstId !== null, substr($json, 0, 120));
$json = runRequest(['format' => 'json', 'offset' => 1, 'limit' => 1], [], 'GET', [], '/topiclist.php');
$payload = json_decode($json, true);
$secondId = is_array($payload) && isset($payload['rows'][0]) ? $payload['rows'][0]['id'] : null;
test('topic list json offset/limit page 2 differs', $secondId !== null && $secondId !== $firstId, 'first=' . var_export($firstId, true) . ' second=' . var_export($secondId, true));
$json = runRequest(['format' => 'json', 'sort' => 'id', 'order' => 'asc'], [], 'GET', [], '/topiclist.php');
$payload = json_decode($json, true);
test('topic list json sort asc honored', is_array($payload) && isset($payload['rows'][0]['id']) && $payload['rows'][0]['id'] === (int)min(array_column($payload['rows'], 'id')), var_export($payload['rows'][0]['id'] ?? null, true));
$json = runRequest(['format' => 'json', 'sort' => 'id;DROP TABLE sitetopic', 'order' => 'desc'], [], 'GET', [], '/topiclist.php');
test('topic list json sort whitelist rejects injection', is_array(json_decode($json, true)) && count(db("SELECT * FROM sitetopic")) > 0);
$topicListTxt = $dataDir . '/topic_monitor_list.txt';
if (file_exists($topicListTxt)) {
    unlink($topicListTxt);
}
$html = runRequest([], [], 'GET', [], '/topictable.php');
test('topic report page renders summary cards', strpos($html, '话题总数') !== false && strpos($html, '按发布日期') !== false);
test('topic report page uses tabs', strpos($html, 'nav-tabs') !== false && strpos($html, 'href="#tab-date"') !== false && strpos($html, 'href="#tab-domain"') !== false && strpos($html, 'href="#tab-detail"') !== false);
test('topic report page uses server-side table', strpos($html, "url: 'topictable.php'") !== false);
$json = runRequest(['format' => 'json'], [], 'GET', [], '/topictable.php');
$payload = json_decode($json, true);
test('topic report json returns total+rows', is_array($payload) && isset($payload['total']) && $payload['total'] >= 1 && isset($payload['rows'][0]['id']), substr($json, 0, 120));
test('topic report json contains exported topic row', strpos($json, 'poker strategy guide') !== false);
test('topic report json rows carry ctx_id', is_array($payload) && isset($payload['rows'][0]['ctx_id']) && $payload['rows'][0]['ctx_id'] !== '');
$json = runRequest(['format' => 'json', 'view' => 'date'], [], 'GET', [], '/topictable.php');
$payload = json_decode($json, true);
test('topic report date view json', is_array($payload) && isset($payload['total']) && $payload['total'] >= 1 && isset($payload['rows'][0]['date']) && isset($payload['rows'][0]['total']), substr($json, 0, 120));
test('topic report date view has rate', is_array($payload) && isset($payload['rows'][0]['rate']) && $payload['rows'][0]['rate'] >= 0 && $payload['rows'][0]['rate'] <= 100, substr($json, 0, 120));
$json = runRequest(['format' => 'json', 'view' => 'date', 'sort' => 'rate', 'order' => 'desc'], [], 'GET', [], '/topictable.php');
$payload = json_decode($json, true);
test('topic report date view sort by rate', is_array($payload) && isset($payload['rows'][0]['rate']) && $payload['rows'][0]['rate'] === (int)max(array_column($payload['rows'], 'rate')), var_export($payload['rows'][0]['rate'] ?? null, true));
$json = runRequest(['format' => 'json', 'view' => 'date', 'search' => '20260801'], [], 'GET', [], '/topictable.php');
$payload = json_decode($json, true);
test('topic report date view search filters', is_array($payload) && isset($payload['rows'][0]['date']) && $payload['rows'][0]['date'] === '20260801', substr($json, 0, 120));
$json = runRequest(['format' => 'json', 'view' => 'date', 'sort' => 'total', 'order' => 'asc'], [], 'GET', [], '/topictable.php');
$payload = json_decode($json, true);
test('topic report date view sort honored', is_array($payload) && isset($payload['rows'][0]['total']) && $payload['rows'][0]['total'] === (int)min(array_column($payload['rows'], 'total')), var_export($payload['rows'][0]['total'] ?? null, true));
$json = runRequest(['format' => 'json', 'view' => 'domain'], [], 'GET', [], '/topictable.php');
$payload = json_decode($json, true);
test('topic report domain view json', is_array($payload) && isset($payload['total']) && $payload['total'] >= 1 && isset($payload['rows'][0]['domain']), substr($json, 0, 120));
test('topic report domain view has rate', is_array($payload) && isset($payload['rows'][0]['rate']) && $payload['rows'][0]['rate'] >= 0 && $payload['rows'][0]['rate'] <= 100, substr($json, 0, 120));
$html = runRequest([], [], 'GET', [], '/topictable.php');
test('topic report page has rate progress formatter', strpos($html, 'topicRateFormatter') !== false && strpos($html, "field: 'rate'") !== false);
$json = runRequest(['format' => 'json', 'view' => 'domain', 'search' => 'testpoker.com'], [], 'GET', [], '/topictable.php');
$payload = json_decode($json, true);
test('topic report domain view search filters', is_array($payload) && isset($payload['rows'][0]['domain']) && $payload['rows'][0]['domain'] === 'testpoker.com', substr($json, 0, 120));
$json = runRequest(['format' => 'json', 'view' => 'domain', 'sort' => 'total', 'order' => 'asc'], [], 'GET', [], '/topictable.php');
$payload = json_decode($json, true);
test('topic report domain view sort honored', is_array($payload) && isset($payload['rows'][0]['total']) && $payload['rows'][0]['total'] === (int)min(array_column($payload['rows'], 'total')), var_export($payload['rows'][0]['total'] ?? null, true));

echo "== topic data check ==\n";
db("DELETE FROM sitetopic WHERE ctx_id IN ('TOPICCHECKMISS1','TOPICCHECKMISS2','TOPICCHECKGIT1','TOPICCHECKDOM1','TOPICCHECKTRIM1')");
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('TOPICCHECKMISS1', 'testpoker', 'z-missing-topiccheck.example', 'TOPICCHECKMISS1 missing data', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-02 10:00:00')");
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('TOPICCHECKMISS2', 'testpoker', 'a-missing-topiccheck.example', 'TOPICCHECKMISS2 missing data', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-02 10:01:00')");
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('TOPICCHECKGIT1', 'testpoker', 'testpoker', 'TOPICCHECKGIT1 matched by git name', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-02 10:02:00')");
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('TOPICCHECKDOM1', 'testpoker', 'testpoker.com', 'TOPICCHECKDOM1 matched by domain', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-02 10:03:00')");
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('TOPICCHECKTRIM1', 'testpoker', ' TESTPOKER.COM ', 'TOPICCHECKTRIM1 matched after trim', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-02 10:04:00')");
$html = runRequest([], [], 'GET', [], '/topiccheck.php');
test('topic check page renders title', strpos($html, '数据排查') !== false);
test('topic check page uses server-side table', strpos($html, "url: 'topiccheck.php'") !== false && strpos($html, "sidePagination: 'server'") !== false && strpos($html, 'pageSize: 20') !== false && strpos($html, 'pageList: [10, 20, 50, 100, 200, 500, 1000]') !== false);
test('topic check delete uses modal instead of native dialogs', strpos($html, 'id="topicCheckDeleteModal"') !== false && strpos($html, 'topicCheckDeleteExecute') !== false && strpos($html, 'window.alert') === false && strpos($html, 'window.confirm') === false);
$json = runRequest(['format' => 'json', 'search' => 'TOPICCHECKMISS'], [], 'GET', [], '/topiccheck.php');
$payload = json_decode($json, true);
test('topic check json returns unmatched domain rows', is_array($payload) && $payload['total'] === 2 && count($payload['rows']) === 2 && in_array('TOPICCHECKMISS1', array_column($payload['rows'], 'ctx_id'), true), substr($json, 0, 160));
$json = runRequest(['format' => 'json', 'search' => 'TOPICCHECKMISS', 'sort' => 'domain', 'order' => 'asc'], [], 'GET', [], '/topiccheck.php');
$payload = json_decode($json, true);
test('topic check json sorts rows', is_array($payload) && isset($payload['rows'][0]['domain']) && $payload['rows'][0]['domain'] === 'a-missing-topiccheck.example', substr($json, 0, 160));
$json = runRequest(['format' => 'json', 'search' => 'TOPICCHECKMISS', 'sort' => 'domain', 'order' => 'asc', 'offset' => 1, 'limit' => 1], [], 'GET', [], '/topiccheck.php');
$payload = json_decode($json, true);
test('topic check json paginates rows', is_array($payload) && $payload['total'] === 2 && count($payload['rows']) === 1 && $payload['rows'][0]['ctx_id'] === 'TOPICCHECKMISS1', substr($json, 0, 160));
foreach (['TOPICCHECKGIT1', 'TOPICCHECKDOM1', 'TOPICCHECKTRIM1'] as $matchedKeyword) {
    $json = runRequest(['format' => 'json', 'search' => $matchedKeyword], [], 'GET', [], '/topiccheck.php');
    $payload = json_decode($json, true);
    test('topic check json excludes site match: ' . $matchedKeyword, is_array($payload) && $payload['total'] === 0, substr($json, 0, 160));
}
db("DELETE FROM sitetopic WHERE ctx_id IN ('TOPICCHECKMISS1','TOPICCHECKMISS2','TOPICCHECKGIT1','TOPICCHECKDOM1','TOPICCHECKTRIM1')");

echo "== topic data check delete ==\n";
db("DELETE FROM sitetopic WHERE ctx_id IN ('TOPICDELCHECK1','TOPICDELCHECK2','TOPICDELCHECK3','TOPICDELCHECK4','TOPICDELCHECKMATCH')");
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('TOPICDELCHECK1', 'delgit-one', 'del-one.example', 'TOPICDELCHECK1', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-03 10:00:00')");
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('TOPICDELCHECK2', 'delgit-one', 'del-two.example', 'TOPICDELCHECK2', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-03 10:01:00')");
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('TOPICDELCHECK3', 'delgit-two', 'del-one.example', 'TOPICDELCHECK3', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-03 10:02:00')");
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('TOPICDELCHECK4', 'delgit-keep', 'del-keep.example', 'TOPICDELCHECK4', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-03 10:03:00')");
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('TOPICDELCHECKMATCH', 'delgit-match', 'testpoker.com', 'TOPICDELCHECKMATCH', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-03 10:04:00')");
$json = runRequest(['format' => 'json', 'search' => 'TOPICDELCHECK', 'domain' => ' DEL-ONE '], [], 'GET', [], '/topiccheck.php');
$payload = json_decode($json, true);
test('topic check domain filter fuzzy ignores case and trim', is_array($payload) && $payload['total'] === 2 && array_column($payload['rows'], 'ctx_id') === ['TOPICDELCHECK3', 'TOPICDELCHECK1'], substr($json, 0, 160));
$json = runRequest(['format' => 'json', 'search' => 'TOPICDELCHECK', 'git_name' => 'delgit-one'], [], 'GET', [], '/topiccheck.php');
$payload = json_decode($json, true);
test('topic check git filter returns matched rows', is_array($payload) && $payload['total'] === 2, substr($json, 0, 160));
$html = runRequest(['domain' => 'del-one.example', 'git_name' => 'delgit-two'], [], 'GET', [], '/topiccheck.php');
test('topic check page prefills domain and git filters', strpos($html, 'value="del-one.example"') !== false && strpos($html, 'value="delgit-two"') !== false);
$checkUid = 'checkuid';
$checkToken = substr(hash_hmac('sha256', 'csrf|' . $checkUid, 'testcsrfsecret'), 0, 32);
$json = runRequest([], ['action' => 'delete-missing-topics', 'domain' => ' DEL-ONE ', 'git_name' => '', 'csrf_token' => 'bad'], 'POST', ['siteops_uid' => 'checkcsrfuid'], '/topiccheck.php');
$payload = json_decode($json, true);
test('topic check delete rejects invalid csrf', is_array($payload) && $payload['rows'][0]['ok'] === false && count(db("SELECT * FROM sitetopic WHERE ctx_id LIKE 'TOPICDELCHECK%'")) === 5, substr($json, 0, 160));
$json = runRequest([], ['action' => 'delete-missing-topics', 'domain' => ' DEL-ONE ', 'git_name' => '', 'csrf_token' => $checkToken], 'POST', ['siteops_uid' => $checkUid], '/topiccheck.php');
$payload = json_decode($json, true);
$remaining = array_column(db("SELECT ctx_id FROM sitetopic WHERE ctx_id LIKE 'TOPICDELCHECK%' ORDER BY ctx_id"), 'ctx_id');
test('topic check delete by domain removes abnormal rows', is_array($payload) && $payload['rows'][0]['ok'] === true && $payload['rows'][0]['deleted'] === 2 && $remaining === ['TOPICDELCHECK2', 'TOPICDELCHECK4', 'TOPICDELCHECKMATCH'], json_encode($remaining));
$json = runRequest([], ['action' => 'delete-missing-topics', 'domain' => 'testpoker.com', 'git_name' => '', 'csrf_token' => 'x'], 'POST', [], '/topiccheck.php');
$payload = json_decode($json, true);
test('topic check delete does not remove matched site rows', is_array($payload) && $payload['rows'][0]['ok'] === false && $payload['rows'][0]['deleted'] === 0 && strpos($payload['rows'][0]['message'], '未删除任何数据') !== false && count(db("SELECT * FROM sitetopic WHERE ctx_id = 'TOPICDELCHECKMATCH'")) === 1, substr($json, 0, 160));
$json = runRequest([], ['action' => 'delete-missing-topics', 'domain' => '', 'git_name' => 'DELGIT-ONE', 'csrf_token' => 'x'], 'POST', [], '/topiccheck.php');
$payload = json_decode($json, true);
$remaining = array_column(db("SELECT ctx_id FROM sitetopic WHERE ctx_id LIKE 'TOPICDELCHECK%' ORDER BY ctx_id"), 'ctx_id');
test('topic check delete by git name removes abnormal rows', is_array($payload) && $payload['rows'][0]['deleted'] === 1 && $remaining === ['TOPICDELCHECK4', 'TOPICDELCHECKMATCH'], json_encode($remaining));
db("DELETE FROM sitetopic WHERE ctx_id IN ('TOPICDELCHECK1','TOPICDELCHECK2','TOPICDELCHECK3','TOPICDELCHECK4','TOPICDELCHECKMATCH')");

echo "== keyword data check ==\n";
db("DELETE FROM keywordmonitorlist WHERE ctx_id IN ('KWCHECKMISS1','KWCHECKMISS2','KWCHECKVALID1','KWCHECKVALID2','KWCHECKTRIM1','KWCHECKEMPTY1')");
db("INSERT INTO keywordmonitorlist (ctx_id, git_name, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('KWCHECKMISS1', 'kwcheck-missing.example', 'KWCHECK alpha', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-04 10:00:00')");
db("INSERT INTO keywordmonitorlist (ctx_id, git_name, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('KWCHECKMISS2', 'kwcheck-git.example', 'KWCHECK beta', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-04 10:01:00')");
db("INSERT INTO keywordmonitorlist (ctx_id, git_name, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('KWCHECKVALID1', 'testpoker', 'KWCHECK valid git', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-04 10:02:00')");
db("INSERT INTO keywordmonitorlist (ctx_id, git_name, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('KWCHECKVALID2', 'testpoker.com', 'KWCHECK valid domain', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-04 10:03:00')");
db("INSERT INTO keywordmonitorlist (ctx_id, git_name, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('KWCHECKTRIM1', ' TESTPOKER.COM ', 'KWCHECK trim match', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-04 10:04:00')");
db("INSERT INTO keywordmonitorlist (ctx_id, git_name, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('KWCHECKEMPTY1', '', 'KWCHECK empty git', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-04 10:05:00')");
$html = runRequest([], [], 'GET', [], '/keywordcheck.php');
test('keyword check page renders title', strpos($html, '关键词排查') !== false && strpos($html, 'id="keywordCheckFilterForm"') !== false);
test('keyword check page uses server-side table', strpos($html, "url: 'keywordcheck.php'") !== false && strpos($html, "sidePagination: 'server'") !== false && strpos($html, 'pageSize: 20') !== false && strpos($html, 'pageList: [10, 20, 50, 100, 200, 500, 1000]') !== false);
test('keyword check delete uses modal instead of native dialogs', strpos($html, 'id="keywordCheckDeleteModal"') !== false && strpos($html, 'keywordCheckDeleteExecute') !== false && strpos($html, 'window.alert') === false && strpos($html, 'window.confirm') === false);
$json = runRequest(['format' => 'json', 'search' => 'KWCHECK'], [], 'GET', [], '/keywordcheck.php');
$payload = json_decode($json, true);
test('keyword check json returns unmatched git rows', is_array($payload) && $payload['total'] === 3 && count($payload['rows']) === 3 && in_array('KWCHECKMISS1', array_column($payload['rows'], 'ctx_id'), true), substr($json, 0, 160));
$json = runRequest(['format' => 'json', 'search' => 'KWCHECK', 'sort' => 'git_name', 'order' => 'asc', 'offset' => 1, 'limit' => 1], [], 'GET', [], '/keywordcheck.php');
$payload = json_decode($json, true);
test('keyword check json sorts and paginates rows', is_array($payload) && $payload['total'] === 3 && count($payload['rows']) === 1 && $payload['rows'][0]['ctx_id'] === 'KWCHECKMISS2', substr($json, 0, 160));
$json = runRequest(['format' => 'json', 'search' => 'KWCHECK', 'keyword' => ' ALPHA '], [], 'GET', [], '/keywordcheck.php');
$payload = json_decode($json, true);
test('keyword check keyword filter fuzzy ignores case and trim', is_array($payload) && $payload['total'] === 1 && $payload['rows'][0]['ctx_id'] === 'KWCHECKMISS1', substr($json, 0, 160));
$json = runRequest(['format' => 'json', 'search' => 'KWCHECK', 'git_name' => ' MISSING '], [], 'GET', [], '/keywordcheck.php');
$payload = json_decode($json, true);
test('keyword check git filter fuzzy ignores case and trim', is_array($payload) && $payload['total'] === 1 && $payload['rows'][0]['ctx_id'] === 'KWCHECKMISS1', substr($json, 0, 160));
$html = runRequest(['keyword' => 'alpha', 'git_name' => 'missing'], [], 'GET', [], '/keywordcheck.php');
test('keyword check page prefills keyword and git filters', strpos($html, 'id="keywordCheckGit" name="git_name" value="missing"') !== false && strpos($html, 'id="keywordCheckKeyword" name="keyword" value="alpha"') !== false);
foreach (['KWCHECKVALID1', 'KWCHECKVALID2', 'KWCHECKTRIM1'] as $matchedKeyword) {
    $json = runRequest(['format' => 'json', 'search' => $matchedKeyword], [], 'GET', [], '/keywordcheck.php');
    $payload = json_decode($json, true);
    test('keyword check json excludes site match: ' . $matchedKeyword, is_array($payload) && $payload['total'] === 0, substr($json, 0, 160));
}
$json = runRequest(['format' => 'json', 'search' => 'KWCHECKEMPTY'], [], 'GET', [], '/keywordcheck.php');
$payload = json_decode($json, true);
test('keyword check empty git is abnormal', is_array($payload) && $payload['total'] === 1 && $payload['rows'][0]['ctx_id'] === 'KWCHECKEMPTY1', substr($json, 0, 160));
db("DELETE FROM keywordmonitorlist WHERE ctx_id IN ('KWCHECKMISS1','KWCHECKMISS2','KWCHECKVALID1','KWCHECKVALID2','KWCHECKTRIM1','KWCHECKEMPTY1')");

echo "== keyword data check delete ==\n";
db("DELETE FROM keywordmonitorlist WHERE ctx_id IN ('KWDELCHECK1','KWDELCHECK2','KWDELCHECK3','KWDELCHECK4','KWDELCHECKEMPTY','KWDELCHECKMATCH','KWDELCHECKMATCH2')");
db("INSERT INTO keywordmonitorlist (ctx_id, git_name, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('KWDELCHECK1', 'kwdel-one.example', 'KWDELCHECK1', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-05 10:00:00')");
db("INSERT INTO keywordmonitorlist (ctx_id, git_name, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('KWDELCHECK2', 'kwdel-one.example', 'KWDELCHECK2', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-05 10:01:00')");
db("INSERT INTO keywordmonitorlist (ctx_id, git_name, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('KWDELCHECK3', 'kwdel-two.example', 'KWDELCHECK3', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-05 10:02:00')");
db("INSERT INTO keywordmonitorlist (ctx_id, git_name, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('KWDELCHECK4', 'kwdel-keep.example', 'KWDELCHECK4', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-05 10:03:00')");
db("INSERT INTO keywordmonitorlist (ctx_id, git_name, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('KWDELCHECKEMPTY', '', 'KWDELCHECKEMPTY', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-05 10:04:00')");
db("INSERT INTO keywordmonitorlist (ctx_id, git_name, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('KWDELCHECKMATCH', 'testpoker', 'KWDELCHECKMATCH', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-05 10:05:00')");
db("INSERT INTO keywordmonitorlist (ctx_id, git_name, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('KWDELCHECKMATCH2', 'testpoker.com', 'KWDELCHECKMATCH2', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-05 10:06:00')");
$json = runRequest(['format' => 'json', 'search' => 'KWDELCHECK', 'git_name' => ' KWDEL-ONE '], [], 'GET', [], '/keywordcheck.php');
$payload = json_decode($json, true);
test('keyword check git filter returns matched abnormal rows', is_array($payload) && $payload['total'] === 2, substr($json, 0, 160));
$json = runRequest(['format' => 'json', 'search' => 'KWDELCHECK', 'keyword' => ' kwdelcheck1 '], [], 'GET', [], '/keywordcheck.php');
$payload = json_decode($json, true);
test('keyword check keyword filter returns matched abnormal row', is_array($payload) && $payload['total'] === 1 && $payload['rows'][0]['ctx_id'] === 'KWDELCHECK1', substr($json, 0, 160));
$kwCheckUid = 'kwcheckuid';
$kwCheckToken = substr(hash_hmac('sha256', 'csrf|' . $kwCheckUid, 'testcsrfsecret'), 0, 32);
$json = runRequest([], ['action' => 'delete-missing-keywords', 'keyword' => '', 'git_name' => ' KWDEL-ONE ', 'csrf_token' => 'bad'], 'POST', ['siteops_uid' => 'kwcheckcsrfuid'], '/keywordcheck.php');
$payload = json_decode($json, true);
test('keyword check delete rejects invalid csrf', is_array($payload) && $payload['rows'][0]['ok'] === false && count(db("SELECT * FROM keywordmonitorlist WHERE ctx_id LIKE 'KWDELCHECK%'")) === 7, substr($json, 0, 160));
$json = runRequest([], ['action' => 'delete-missing-keywords', 'keyword' => '', 'git_name' => ' KWDEL-ONE ', 'csrf_token' => $kwCheckToken], 'POST', ['siteops_uid' => $kwCheckUid], '/keywordcheck.php');
$payload = json_decode($json, true);
$remaining = array_column(db("SELECT ctx_id FROM keywordmonitorlist WHERE ctx_id LIKE 'KWDELCHECK%' ORDER BY ctx_id"), 'ctx_id');
test('keyword check delete by git removes abnormal rows', is_array($payload) && $payload['rows'][0]['ok'] === true && $payload['rows'][0]['deleted'] === 2 && $remaining === ['KWDELCHECK3', 'KWDELCHECK4', 'KWDELCHECKEMPTY', 'KWDELCHECKMATCH', 'KWDELCHECKMATCH2'], json_encode($remaining));
$kwExport = (string)@file_get_contents($dataDir . '/keyword_monitor_list.txt');
test('keyword check delete refreshes export', strpos($kwExport, 'KWDELCHECK1') === false && strpos($kwExport, 'KWDELCHECK2') === false);
$json = runRequest([], ['action' => 'delete-missing-keywords', 'keyword' => '', 'git_name' => 'testpoker.com', 'csrf_token' => 'x'], 'POST', [], '/keywordcheck.php');
$payload = json_decode($json, true);
test('keyword check delete does not remove matched site rows', is_array($payload) && $payload['rows'][0]['ok'] === false && $payload['rows'][0]['deleted'] === 0 && strpos($payload['rows'][0]['message'], '未删除任何数据') !== false && count(db("SELECT * FROM keywordmonitorlist WHERE ctx_id IN ('KWDELCHECKMATCH','KWDELCHECKMATCH2')")) === 2, substr($json, 0, 160));
$json = runRequest([], ['action' => 'delete-missing-keywords', 'keyword' => 'KWDELCHECKEMPTY', 'git_name' => '', 'csrf_token' => 'x'], 'POST', [], '/keywordcheck.php');
$payload = json_decode($json, true);
$remaining = array_column(db("SELECT ctx_id FROM keywordmonitorlist WHERE ctx_id LIKE 'KWDELCHECK%' ORDER BY ctx_id"), 'ctx_id');
test('keyword check delete empty git row by keyword', is_array($payload) && $payload['rows'][0]['deleted'] === 1 && $remaining === ['KWDELCHECK3', 'KWDELCHECK4', 'KWDELCHECKMATCH', 'KWDELCHECKMATCH2'], json_encode($remaining));
db("DELETE FROM keywordmonitorlist WHERE ctx_id IN ('KWDELCHECK1','KWDELCHECK2','KWDELCHECK3','KWDELCHECK4','KWDELCHECKEMPTY','KWDELCHECKMATCH','KWDELCHECKMATCH2')");

echo "== audit log ==\n";test('audit log written', file_exists($dataDir . '/siteops_submit.log') && strpos((string)file_get_contents($dataDir . '/siteops_submit.log'), 'authok.com') !== false);

echo "== error page ==\n";
$html = runRequest([], validPost([
    'post_uuid' => 'ERRORUUID1',
    'post_gitname' => 'errdup1',
    'post_domain' => 'errdup1.com',
]), 'POST');
$html = runRequest([], validPost([
    'post_uuid' => 'ERRORUUID1',
    'post_gitname' => 'errdup2',
    'post_domain' => 'errdup2.com',
]), 'POST');
test('db failure renders error page', strpos($html, 'Internal Server Error') !== false);

echo "== RBAC ==\n";
putenv('APP_AUTH_SECRET=rbacsecret');
// Database::migrate seeds rbac tables on first connection
App\Database::reset();
if (getenv('APP_DB_DSN') !== false && getenv('APP_DB_DSN') !== '') {
    $rbacTables = db("SELECT tablename AS name FROM pg_tables WHERE schemaname = 'public' AND tablename IN ('users','roles','permissions','user_roles','role_permissions') ORDER BY tablename");
} else {
    $rbacTables = db("SELECT name FROM sqlite_master WHERE type='table' AND name IN ('users','roles','permissions','user_roles','role_permissions') ORDER BY name");
}
test('rbac tables exist', count($rbacTables) === 5, implode(',', array_column($rbacTables, 'name')));
$seedRoles = db("SELECT name FROM roles ORDER BY id");
test('rbac seed roles', array_column($seedRoles, 'name') === ['admin', 'editor', 'viewer'], implode(',', array_column($seedRoles, 'name')));
$seedPerms = db("SELECT code FROM permissions ORDER BY id");
test('rbac seed permissions', count($seedPerms) === 13 && in_array('rewrite.view', array_column($seedPerms, 'code'), true) && in_array('rewrite.manage', array_column($seedPerms, 'code'), true) && in_array('config.manage', array_column($seedPerms, 'code'), true), implode(',', array_column($seedPerms, 'code')));
$adminRole = db("SELECT id FROM roles WHERE name='admin'");
$adminRoleId = (int)$adminRole[0]['id'];
$adminPermCount = db("SELECT COUNT(*) AS c FROM role_permissions WHERE role_id=$adminRoleId");
test('rbac admin role has all permissions', (int)$adminPermCount[0]['c'] === 13, 'c=' . $adminPermCount[0]['c']);

// user CRUD via repository
$uid = App\Repositories\UserRepository::create([
    'username' => 'rbacted',
    'password_hash' => password_hash('pass1234', PASSWORD_DEFAULT),
    'display_name' => 'RBAC Editor',
    'status' => 'active',
]);
$editorRole = db("SELECT id FROM roles WHERE name='editor'");
$editorRoleId = (int)$editorRole[0]['id'];
App\Repositories\UserRepository::setRoles($uid, [$editorRoleId]);
$stored = App\Repositories\UserRepository::findByUsername('rbacted');
test('rbac user created with roles', $stored !== null && $stored['display_name'] === 'RBAC Editor' && App\Repositories\UserRepository::roleNames($uid) === ['editor'], var_export(App\Repositories\UserRepository::roleNames($uid), true));
$perms = App\Repositories\UserRepository::permissionsOf($uid);
test('rbac user permissions from role', in_array('site.manage', $perms, true) && !in_array('user.manage', $perms, true), implode(',', $perms));

// login as db user
$html = runRequest([], ['login_action' => 'login', 'auth_user' => 'rbacted', 'auth_password' => 'pass1234'], 'POST', ['siteops_uid' => 'rbac1']);
test('rbac login success redirects', $html === '');
$html = runRequest([], ['login_action' => 'login', 'auth_user' => 'rbacted', 'auth_password' => 'wrong'], 'POST', ['siteops_uid' => 'rbac1']);
test('rbac wrong password rejected', strpos($html, 'invalid credentials') !== false);

$expiry = time() + 3600;
$mac = substr(hash_hmac('sha256', 'auth|rbacted|' . $expiry, 'rbacsecret'), 0, 32);
$rbacCookie = 'rbacted|' . $expiry . '|' . $mac;
$html = runRequest([], [], 'GET', ['siteops_uid' => 'rbac1', 'siteops_auth' => $rbacCookie], '/users.php');
test('rbac editor blocked from user manage', strpos($html, 'forbidden: insufficient permission') !== false);
$html = runRequest([], [], 'GET', ['siteops_uid' => 'rbac1', 'siteops_auth' => $rbacCookie], '/topiclist.php');
test('rbac editor allowed topic view', strpos($html, '话题列表') !== false);
$rbacParams = runRequest(['format' => 'json'], [], 'GET', ['siteops_uid' => 'rbac1', 'siteops_auth' => $rbacCookie], '/topiclist.php');
$rbacPayload = json_decode($rbacParams, true);
test('rbac editor json endpoint allowed', is_array($rbacPayload) && isset($rbacPayload['total']), substr($rbacParams, 0, 80));
$html = runRequest([], [], 'GET', ['siteops_uid' => 'rbac1', 'siteops_auth' => $rbacCookie], '/article_new.php');
test('rbac editor allowed article manage', strpos($html, 'id="wechatpost"') !== false && strpos($html, '文章') !== false, substr($html, 0, 120));
$html = runRequest([], [], 'GET', ['siteops_uid' => 'rbac1', 'siteops_auth' => $rbacCookie], '/article_list.php');
test('rbac editor allowed article list', strpos($html, '文章列表') !== false, substr($html, 0, 120));

// menu filtering
$viewer = App\Repositories\UserRepository::findByUsername('rbacted');
$viewerPerms = App\Repositories\UserRepository::permissionsOf($uid);
$filtered = App\Config::headerModulesFor($viewerPerms);
$flat = [];
foreach ($filtered as $mod) {
    $flat[] = $mod['title'];
    foreach (isset($mod['children']) ? $mod['children'] : [] as $child) {
        $flat[] = $child['title'];
    }
}
test('rbac menu hides admin domain for editor', !in_array('系统管理', $flat, true) && in_array('站点管理', $flat, true), implode(',', $flat));

// viewer role: view-only
$vuid = App\Repositories\UserRepository::create([
    'username' => 'rbacviewer',
    'password_hash' => password_hash('pass1234', PASSWORD_DEFAULT),
    'display_name' => 'Viewer',
    'status' => 'active',
]);
$viewerRole = db("SELECT id FROM roles WHERE name='viewer'");
App\Repositories\UserRepository::setRoles($vuid, [(int)$viewerRole[0]['id']]);
$vw = App\Repositories\UserRepository::permissionsOf($vuid);
test('rbac viewer has view-only perms', in_array('site.view', $vw, true) && !in_array('site.manage', $vw, true), implode(',', $vw));
$vExpiry = time() + 3600;
$vMac = substr(hash_hmac('sha256', 'auth|rbacviewer|' . $vExpiry, 'rbacsecret'), 0, 32);
$vCookie = 'rbacviewer|' . $vExpiry . '|' . $vMac;
$html = runRequest([], [], 'GET', ['siteops_uid' => 'rbacv1', 'siteops_auth' => $vCookie], '/article_new.php');
test('rbac viewer blocked from article manage', strpos($html, 'forbidden: insufficient permission') !== false, substr($html, 0, 120));
$html = runRequest([], [], 'GET', ['siteops_uid' => 'rbacv1', 'siteops_auth' => $vCookie], '/article_list.php');
test('rbac viewer allowed article list', strpos($html, '文章列表') !== false, substr($html, 0, 120));
$html = runRequest([], [], 'GET', ['siteops_uid' => 'rbacv1', 'siteops_auth' => $vCookie], '/topiccheck.php');
test('rbac viewer topic check hides delete button', strpos($html, '数据排查') !== false && strpos($html, 'id="checkDeleteBtn"') === false, substr($html, 0, 120));
$html = runRequest([], [], 'GET', ['siteops_uid' => 'rbacv1', 'siteops_auth' => $vCookie], '/keywordcheck.php');
test('rbac viewer keyword check hides delete button', strpos($html, '关键词排查') !== false && strpos($html, 'id="keywordCheckDeleteBtn"') === false, substr($html, 0, 120));

// user_edit page renders form
$legacyAdminExpiry = time() + 3600;
$legacyMac = substr(hash_hmac('sha256', 'auth|admin|' . $legacyAdminExpiry, 'rbacsecret'), 0, 32);
$legacyAdminCookie = 'admin|' . $legacyAdminExpiry . '|' . $legacyMac;
$html = runRequest([], [], 'GET', ['siteops_uid' => 'opencode-admin', 'siteops_auth' => $legacyAdminCookie], '/user_edit.php');
test('rbac user form renders for legacy admin', strpos($html, '新建用户') !== false && strpos($html, 'name="username"') !== false);
$html = runRequest([], [], 'GET', ['siteops_uid' => 'rbac1', 'siteops_auth' => $rbacCookie], '/user_edit.php');
test('rbac editor blocked from user form', strpos($html, 'forbidden: insufficient permission') !== false);
putenv('APP_AUTH_SECRET');

echo "== RBAC initial admin seeding ==\n";
foreach (App\Repositories\UserRepository::all('', 1, 100)['rows'] as $userRow) {
    App\Repositories\UserRepository::delete((int)$userRow['id']);
}
putenv('APP_AUTH_USER=seedadmin');
putenv('APP_AUTH_PASSWORD=seedpw');
putenv('APP_AUTH_SECRET=rbacsecret');
App\Database::reset();
$confirmCount = App\Repositories\UserRepository::count();
$initialAdmin = App\Repositories\UserRepository::findByUsername('seedadmin');
test('rbac env auth seeds initial admin user', $initialAdmin !== null, var_export($initialAdmin, true));
test('rbac seeded admin has admin role', $initialAdmin !== null && App\Repositories\UserRepository::roleNames((int)$initialAdmin['id']) === ['admin'], var_export(App\Repositories\UserRepository::roleNames((int)$initialAdmin['id']), true));
App\Database::reset();
$countAgain = App\Repositories\UserRepository::count();
test('rbac initial admin seed idempotent', $countAgain === 1, 'count=' . $countAgain);

$exp = time() + 3600;
$seedMac = substr(hash_hmac('sha256', 'auth|seedadmin|' . $exp, 'rbacsecret'), 0, 32);
$seedCookie = 'seedadmin|' . $exp . '|' . $seedMac;
$deleteCsrf = substr(hash_hmac('sha256', 'csrf|rbac2', 'testcsrfsecret'), 0, 32);
$html = runRequest([], ['action' => 'delete', 'id' => (int)$initialAdmin['id'], 'csrf_token' => $deleteCsrf], 'POST', ['siteops_uid' => 'rbac2', 'siteops_auth' => $seedCookie], '/user_edit.php');
test('rbac cannot delete current logged-in user', strpos($html, 'cannot delete the current logged-in user') !== false);

$admin2Id = App\Repositories\UserRepository::create([
    'username' => 'admin2',
    'password_hash' => password_hash('pw123', PASSWORD_DEFAULT),
    'display_name' => 'Admin Two',
    'status' => 'active',
]);
$adminRole = db("SELECT id FROM roles WHERE name='admin'");
App\Repositories\UserRepository::setRoles($admin2Id, [(int)$adminRole[0]['id']]);
$html = runRequest([], ['action' => 'delete', 'id' => $admin2Id, 'csrf_token' => $deleteCsrf], 'POST', ['siteops_uid' => 'rbac2', 'siteops_auth' => $seedCookie], '/user_edit.php');
test('rbac second admin deletable', App\Repositories\UserRepository::findById($admin2Id) === null, substr($html, 0, 80));
$legacyDelExpiry = time() + 3600;
$legacyDelMac = substr(hash_hmac('sha256', 'auth|admin|' . $legacyDelExpiry, 'rbacsecret'), 0, 32);
$html = runRequest([], ['action' => 'delete', 'id' => (int)$initialAdmin['id'], 'csrf_token' => $deleteCsrf], 'POST', ['siteops_uid' => 'rbac2', 'siteops_auth' => 'admin|' . $legacyDelExpiry . '|' . $legacyDelMac], '/user_edit.php');
test('rbac cannot delete last admin user', strpos($html, 'cannot delete the last admin user') !== false);

$delId = App\Repositories\UserRepository::create([
    'username' => 'delme',
    'password_hash' => password_hash('pw123', PASSWORD_DEFAULT),
    'display_name' => 'Doomed',
    'status' => 'active',
]);
$html = runRequest([], ['action' => 'delete', 'id' => $delId, 'csrf_token' => $deleteCsrf], 'POST', ['siteops_uid' => 'rbac2', 'siteops_auth' => $seedCookie], '/user_edit.php');
test('rbac non-admin user deletable', App\Repositories\UserRepository::findById($delId) === null, substr($html, 0, 80));
$html = runRequest([], ['action' => 'delete', 'id' => 999999, 'csrf_token' => $deleteCsrf], 'POST', ['siteops_uid' => 'rbac2', 'siteops_auth' => $seedCookie], '/user_edit.php');
test('rbac delete unknown user msg', strpos($html, 'user not found') !== false);
putenv('APP_AUTH_USER');
putenv('APP_AUTH_PASSWORD');
putenv('APP_AUTH_SECRET');
App\Support\Security::reset();

echo "== RBAC role CRUD ==\n";
putenv('APP_AUTH_SECRET=rbacsecret');
App\Support\Security::reset();
$roleCsrf = $deleteCsrf;
$newRoleId = App\Repositories\RoleRepository::create(['name' => 'auditor', 'description' => 'Auditor role']);
test('rbac role created', $newRoleId > 0 && App\Repositories\RoleRepository::findById($newRoleId) !== null, 'id=' . $newRoleId);
App\Repositories\RoleRepository::update($newRoleId, ['name' => 'auditor2', 'description' => 'Renamed']);
test('rbac role updated', App\Repositories\RoleRepository::findById($newRoleId)['name'] === 'auditor2', var_export(App\Repositories\RoleRepository::findById($newRoleId), true));
$html = runRequest([], ['action' => 'delete', 'id' => $newRoleId, 'csrf_token' => $roleCsrf], 'POST', ['siteops_uid' => 'rbac2', 'siteops_auth' => $seedCookie], '/role_edit.php');
test('rbac role deletable via ui', App\Repositories\RoleRepository::findById($newRoleId) === null, substr($html, 0, 80));
$html = runRequest([], ['action' => 'delete', 'id' => $adminRole[0]['id'], 'csrf_token' => $roleCsrf], 'POST', ['siteops_uid' => 'rbac2', 'siteops_auth' => $seedCookie], '/role_edit.php');
test('rbac built-in role undeletable', strpos($html, 'cannot delete built-in role') !== false);
$tempRoleId = App\Repositories\RoleRepository::create(['name' => 'usedrole', 'description' => '']);
$tempUserId = App\Repositories\UserRepository::create([
    'username' => 'roleholder',
    'password_hash' => password_hash('pw123', PASSWORD_DEFAULT),
    'display_name' => 'Holder',
    'status' => 'active',
]);
App\Repositories\UserRepository::setRoles($tempUserId, [$tempRoleId]);
$html = runRequest([], ['action' => 'delete', 'id' => $tempRoleId, 'csrf_token' => $roleCsrf], 'POST', ['siteops_uid' => 'rbac2', 'siteops_auth' => $seedCookie], '/role_edit.php');
test('rbac assigned role undeletable', strpos($html, 'cannot delete role assigned to users') !== false && App\Repositories\RoleRepository::findById($tempRoleId) !== null);
App\Repositories\UserRepository::delete($tempUserId);
$html = runRequest([], ['action' => 'delete', 'id' => $tempRoleId, 'csrf_token' => $roleCsrf], 'POST', ['siteops_uid' => 'rbac2', 'siteops_auth' => $seedCookie], '/role_edit.php');
test('rbac role deletable after unassign', App\Repositories\RoleRepository::findById($tempRoleId) === null, substr($html, 0, 80));

echo "== RBAC user list shows all ==\n";
App\Repositories\UserRepository::create([
    'username' => 'userone',
    'password_hash' => password_hash('pw123', PASSWORD_DEFAULT),
    'display_name' => 'User One',
    'status' => 'active',
]);
App\Repositories\UserRepository::create([
    'username' => 'usertwo',
    'password_hash' => password_hash('pw123', PASSWORD_DEFAULT),
    'display_name' => 'User Two',
    'status' => 'active',
]);
$html = runRequest([], [], 'GET', ['siteops_uid' => 'rbac2', 'siteops_auth' => $seedCookie], '/users.php');
test('rbac user list shows all users server-rendered', strpos($html, 'userone') !== false && strpos($html, 'usertwo') !== false && strpos($html, 'seedadmin') !== false, 'userone=' . (strpos($html, 'userone') !== false ? 'y' : 'n') . ' usertwo=' . (strpos($html, 'usertwo') !== false ? 'y' : 'n'));
$html = runRequest(['format' => 'json'], [], 'GET', ['siteops_uid' => 'rbac2', 'siteops_auth' => $seedCookie], '/users.php');
$usersPayload = json_decode($html, true);
test('rbac user json lists all users', is_array($usersPayload) && isset($usersPayload['total']) && $usersPayload['total'] >= 3 && count($usersPayload['rows']) >= 3, substr($html, 0, 120));
$html = runRequest([], [], 'GET', ['siteops_uid' => 'rbac2', 'siteops_auth' => $seedCookie], '/roles.php');
test('rbac role list renders delete guard', strpos($html, 'cannot') !== false || strpos($html, 'roleDelete') !== false, substr($html, 0, 120));
putenv('APP_AUTH_SECRET');
App\Support\Security::reset();

echo "== report site delete ==\n";
db("INSERT INTO siteops (ctx_id, git_name, domain, status) VALUES ('DELETECONTEXT1', 'delsite', 'delsite.com', 'enable')");
$json = runRequest([], ['action' => 'delete-site', 'ctx_id' => 'DELETECONTEXT1', 'csrf_token' => 'x'], 'POST', [], '/seo_report.php');
$payload = json_decode($json, true);
test('report site delete removes row', is_array($payload) && $payload['ok'] === true && App\Repositories\SiteRepository::findByCtxId('DELETECONTEXT1') === null, substr($json, 0, 120));
$json = runRequest([], ['action' => 'delete-site', 'ctx_id' => 'NOPE-MISSING', 'csrf_token' => 'x'], 'POST', [], '/seo_report.php');
$payload = json_decode($json, true);
test('report site delete unknown ctx rejected', is_array($payload) && $payload['ok'] === false, substr($json, 0, 120));

echo "== report word delete ==\n";
db("INSERT INTO keywordmonitorlist (ctx_id, keyword, status, git_name, pubdir, lang) VALUES ('DELETEWORD1', 'delete word test', 'enable', 'delword', 'article', 'en')");
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('DELETETOPIC1', 'deltopic', 'deltopic.com', 'delete topic test', 'article', 'enable', 'en', 'US', '20260801093000', '{}', '2026-08-01 09:30:00')");
$html = runRequest(['reporttype' => 'wordlist'], [], 'GET', [], '/seo_report.php');
test('report wordlist action column name', strpos($html, '"title":"操作"') !== false, strpos($html, '"title":"操作"') !== false ? '' : 'column title not 操作');
test('report wordlist delete button rendered', strpos($html, 'keywordDeleteConfirm') !== false && strpos($html, 'siteDeleteModal') !== false, substr($html, 0, 200));
$json = runRequest([], ['action' => 'delete-keyword', 'ctx_id' => 'DELETEWORD1', 'csrf_token' => 'x'], 'POST', [], '/seo_report.php');
$payload = json_decode($json, true);
test('report word delete removes row', is_array($payload) && $payload['ok'] === true && App\Repositories\KeywordRepository::byCtxId('DELETEWORD1') === null, substr($json, 0, 120));
$json = runRequest([], ['action' => 'delete-keyword', 'ctx_id' => 'NOPE-MISSING', 'csrf_token' => 'x'], 'POST', [], '/seo_report.php');
$payload = json_decode($json, true);
test('report word delete unknown ctx rejected', is_array($payload) && $payload['ok'] === false, substr($json, 0, 120));

echo "== topic list delete ==\n";
$html = runRequest([], [], 'GET', [], '/topiclist.php');
test('topic list delete button rendered', strpos($html, 'topicDeleteConfirm') !== false && strpos($html, 'topicDeleteModal') !== false, substr($html, 0, 200));
$json = runRequest([], ['action' => 'delete-topic', 'ctx_id' => 'DELETETOPIC1', 'csrf_token' => 'x'], 'POST', [], '/topiclist.php');
$payload = json_decode($json, true);
test('topic list delete removes row', is_array($payload) && isset($payload['rows'][0]['ok']) && $payload['rows'][0]['ok'] === true && App\Repositories\TopicRepository::byCtxId('DELETETOPIC1') === null, substr($json, 0, 120));
$json = runRequest([], ['action' => 'delete-topic', 'ctx_id' => 'NOPE-MISSING', 'csrf_token' => 'x'], 'POST', [], '/topiclist.php');
$payload = json_decode($json, true);
test('topic list delete unknown ctx rejected', is_array($payload) && isset($payload['rows'][0]['ok']) && $payload['rows'][0]['ok'] === false, substr($json, 0, 120));

echo "== topic list batch select / batch delete / batch edit ==\n";
$html = runRequest([], [], 'GET', [], '/topiclist.php');
test('topic list batch buttons and modals rendered', strpos($html, 'topicBatchDelBtn') !== false && strpos($html, 'topicBatchEditBtn') !== false && strpos($html, 'topicBatchDeleteModal') !== false && strpos($html, 'topicBatchEditModal') !== false, substr($html, 0, 200));
test('topic list checkbox select column rendered', strpos($html, 'checkbox: true') !== false, '');
test('topic list batch edit form offers fields', strpos($html, 'topicBatchEditForm') !== false && strpos($html, 'name="status"') !== false && strpos($html, 'name="keyword"') !== false && strpos($html, 'name="geo"') !== false && strpos($html, '— 不修改 —') !== false, '');
test('topic list batch selection wiring present', strpos($html, 'topicBatchUpdateBar') !== false && strpos($html, 'onCheckAll: topicBatchUpdateBar') !== false && strpos($html, 'action=delete-topics') !== false && strpos($html, 'action=update-topics') !== false, '');

db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('BATCHTOPIC1', 'batchrepo', 'batch1.com', 'batch topic one', 'article', 'enable', 'en', 'US', '20260801093000', '{}', '2026-08-01 09:30:00')");
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('BATCHTOPIC2', 'batchrepo', 'batch2.com', 'batch topic two', 'article', 'enable', 'ja', 'JP', '20260802093000', '{}', '2026-08-02 09:30:00')");
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('BATCHTOPIC3', 'batchrepo', 'batch3.com', 'batch topic three', 'article', 'enable', 'en', 'US', '20260803093000', '{}', '2026-08-03 09:30:00')");

$json = runRequest([], ['action' => 'update-topics', 'ctx_ids' => 'BATCHTOPIC1,BATCHTOPIC2', 'status' => 'aidone', 'lang' => 'zh', 'csrf_token' => 'x'], 'POST', [], '/topiclist.php');
$payload = json_decode($json, true);
test('topic batch update ok with updated count', is_array($payload) && $payload['rows'][0]['ok'] === true && $payload['rows'][0]['updated'] === 2, $json);
$batchRow1 = App\Repositories\TopicRepository::byCtxId('BATCHTOPIC1');
$batchRow2 = App\Repositories\TopicRepository::byCtxId('BATCHTOPIC2');
test('topic batch update persisted to all selected', $batchRow1 !== null && $batchRow1['status'] === 'aidone' && $batchRow1['lang'] === 'zh' && $batchRow2 !== null && $batchRow2['status'] === 'aidone' && $batchRow2['lang'] === 'zh', json_encode([$batchRow1['status'] ?? null, $batchRow2['status'] ?? null]));
$batchJson = json_decode((string)$batchRow1['json'], true);
test('topic batch update recomputes json column', is_array($batchJson) && ($batchJson['status'] ?? '') === 'aidone' && ($batchJson['lang'] ?? '') === 'zh', substr((string)$batchRow1['json'], 0, 160));

$json = runRequest([], ['action' => 'update-topics', 'ctx_ids' => 'BATCHTOPIC3', 'keyword' => 'bad|pipe', 'csrf_token' => 'x'], 'POST', [], '/topiclist.php');
$batchRow3 = App\Repositories\TopicRepository::byCtxId('BATCHTOPIC3');
test('topic batch update strips pipe from values', $batchRow3 !== null && $batchRow3['keyword'] === 'badpipe', json_encode($batchRow3['keyword'] ?? null));

$json = runRequest([], ['action' => 'update-topics', 'ctx_ids' => 'BATCHTOPIC1', 'csrf_token' => 'x'], 'POST', [], '/topiclist.php');
$payload = json_decode($json, true);
test('topic batch update rejects all-empty fields', is_array($payload) && $payload['rows'][0]['ok'] === false && strpos($payload['rows'][0]['message'], '没有可修改的字段') !== false, $json);

$json = runRequest([], ['action' => 'update-topics', 'ctx_ids' => '', 'status' => 'enable', 'csrf_token' => 'x'], 'POST', [], '/topiclist.php');
$payload = json_decode($json, true);
test('topic batch update rejects empty selection', is_array($payload) && $payload['rows'][0]['ok'] === false && $payload['rows'][0]['message'] === '未选择话题', $json);

$json = runRequest([], ['action' => 'update-topics', 'ctx_ids' => 'GHOST-TOPIC-1', 'status' => 'enable', 'csrf_token' => 'x'], 'POST', [], '/topiclist.php');
$payload = json_decode($json, true);
test('topic batch update counts missing ctx', is_array($payload) && $payload['rows'][0]['missing'] === 1 && $payload['rows'][0]['updated'] === 0 && strpos($payload['rows'][0]['message'], '不存在') !== false, $json);

$json = runRequest([], ['action' => 'delete-topics', 'ctx_ids' => 'BATCHTOPIC1,BATCHTOPIC2,GHOST-TOPIC-2', 'csrf_token' => 'x'], 'POST', [], '/topiclist.php');
$payload = json_decode($json, true);
test('topic batch delete ok with deleted and missing counts', is_array($payload) && $payload['rows'][0]['ok'] === true && $payload['rows'][0]['deleted'] === 2 && $payload['rows'][0]['missing'] === 1, $json);
test('topic batch delete removed selected rows', App\Repositories\TopicRepository::byCtxId('BATCHTOPIC1') === null && App\Repositories\TopicRepository::byCtxId('BATCHTOPIC2') === null && App\Repositories\TopicRepository::byCtxId('BATCHTOPIC3') !== null, '');

$json = runRequest([], ['action' => 'delete-topics', 'ctx_ids' => '', 'csrf_token' => 'x'], 'POST', [], '/topiclist.php');
$payload = json_decode($json, true);
test('topic batch delete rejects empty selection', is_array($payload) && $payload['rows'][0]['ok'] === false && $payload['rows'][0]['message'] === '未选择话题', $json);

$json = runRequest([], ['action' => 'delete-topics', 'ctx_ids' => 'GHOST-TOPIC-3,GHOST-TOPIC-4', 'csrf_token' => 'x'], 'POST', [], '/topiclist.php');
$payload = json_decode($json, true);
test('topic batch delete all-missing still ok with zero deleted', is_array($payload) && $payload['rows'][0]['ok'] === true && $payload['rows'][0]['deleted'] === 0 && strpos($payload['rows'][0]['message'], '已删除 0 条') !== false, $json);

$json = runRequest([], ['action' => 'update-topics', 'ctx_ids' => array('BATCHTOPIC3'), 'status' => 'enable', 'csrf_token' => 'x'], 'POST', [], '/topiclist.php');
$payload = json_decode($json, true);
test('topic batch update accepts ctx_ids array form', is_array($payload) && $payload['rows'][0]['ok'] === true && $payload['rows'][0]['updated'] === 1, $json);

db("DELETE FROM sitetopic WHERE ctx_id = 'BATCHTOPIC3'");

echo "== config management ==\n";
$cfgRows = db("SELECT config_key FROM app_configs ORDER BY config_key");
$cfgKeys = array_column($cfgRows, 'config_key');
test('app_configs seeded from file', count($cfgRows) === 8 && in_array('languages', $cfgKeys, true) && in_array('sitetype', $cfgKeys, true), implode(',', $cfgKeys));
$fileCfg = include APP_PATH . '/global_config.php';
test('config file dictionary untouched', is_array($fileCfg['languages']) && count($fileCfg['languages']) === 22, 'count=' . count($fileCfg['languages']));
App\Config::reset();
$merged = App\Config::all();
test('config dict merged from db equals file initially', is_array($merged['languages']) && $merged['languages'] === $fileCfg['languages'], '');
$html = runRequest([], [], 'GET', [], '/config_list.php');
test('config list page renders', strpos($html, '配置管理') !== false && strpos($html, 'config_edit.php?key=languages') !== false, substr($html, 0, 200));
$html = runRequest(['key' => 'languages'], [], 'GET', [], '/config_edit.php');
test('config edit page renders json', strpos($html, 'en-US') !== false && strpos($html, 'config_value') !== false, substr($html, 0, 200));
$html = runRequest(['key' => 'nope'], [], 'GET', [], '/config_edit.php');
test('config edit unknown key rejected', strpos($html, 'unknown config key') !== false, substr($html, 0, 200));
$newLanguages = $fileCfg['languages'];
$newLanguages['en-GB'] = 'en';
$html = runRequest([], ['key' => 'languages', 'config_value' => json_encode($newLanguages, JSON_UNESCAPED_UNICODE), 'csrf_token' => 'x'], 'POST', [], '/config_edit.php');
test('config save persists', strpos($html, 'saved') !== false && strpos($html, 'config_edit.php?key=languages') !== false, substr($html, 0, 200));
$saved = db("SELECT config_value FROM app_configs WHERE config_key='languages'");
$savedJson = json_decode($saved[0]['config_value'], true);
test('config save stores new entry', is_array($savedJson) && isset($savedJson['en-GB']) && count($savedJson) === 23, substr($saved[0]['config_value'], 0, 80));
App\Config::reset();
$merged = App\Config::all();
test('config db overrides file', is_array($merged['languages']) && isset($merged['languages']['en-GB']) && count($merged['languages']) === 23, 'count=' . (is_array($merged['languages']) ? count($merged['languages']) : 'n/a'));
$html = runRequest([], ['key' => 'languages', 'config_value' => 'not json', 'csrf_token' => 'x'], 'POST', [], '/config_edit.php');
test('config save invalid json rejected', strpos($html, 'invalid JSON') !== false, substr($html, 0, 200));
$html = runRequest([], ['key' => 'gitaccount', 'config_value' => '{}', 'csrf_token' => 'x'], 'POST', [], '/config_edit.php');
test('config save non-dictionary key rejected', strpos($html, 'unknown config key') !== false, substr($html, 0, 200));
$html = runRequest(['key' => 'languages'], [], 'GET', [], '/config_edit.php');
test('config edit shows updated_by', strpos($html, 'by ') !== false, '');

echo "== display timezone (system settings dropdown) ==\n";
$html = runRequest([], [], 'GET', [], '/config_list.php');
test('config list renders timezone dropdown default beijing', strpos($html, 'id="displayTimezone"') !== false && strpos($html, 'save-display-tz') !== false && preg_match('/value="Asia\/Shanghai"\s+selected/', $html) === 1, substr($html, 0, 300));
test('default display timezone is Asia/Shanghai', App\Config::displayTimezone() === 'Asia/Shanghai', App\Config::displayTimezone());
test('layout_head injects sopsTimeZone default', strpos($html, 'window.sopsTimeZone = "Asia/Shanghai"') !== false, substr($html, strpos($html, 'sopsTimeZone') ?: 0, 80));
$cfgTzHeader = (string)file_get_contents($root . '/views/header.php');
test('sidebar clock renders configured timezone', strpos($cfgTzHeader, 'Config::displayTimezone()') !== false && strpos($cfgTzHeader, 'DateTimeZone') !== false, '');
$cfgTzJs = (string)file_get_contents($root . '/js/sops-time.js');
test('sops-time js honors configured timezone with fallback', strpos($cfgTzJs, 'timeZone: tz') !== false && strpos($cfgTzJs, 'window.sopsSetTimeZone') !== false && strpos($cfgTzJs, 'sopsIsValidTimeZone') !== false, '');

$html = runRequest([], ['action' => 'save-display-tz', 'display_timezone' => 'America/New_York', 'csrf_token' => 'x'], 'POST', [], '/config_list.php');
test('timezone save applies immediately', App\Config::displayTimezone() === 'America/New_York' && preg_match('/value="America\/New_York"\s+selected/', $html) === 1, App\Config::displayTimezone());
test('timezone save reflected in page injection', strpos($html, 'window.sopsTimeZone = "America/New_York"') !== false && strpos($html, '显示时区已保存') !== false, '');

$html = runRequest([], ['action' => 'save-display-tz', 'display_timezone' => 'Mars/Olympus', 'csrf_token' => 'x'], 'POST', [], '/config_list.php');
test('invalid timezone rejected keeps current', App\Config::displayTimezone() === 'America/New_York' && strpos($html, '无效的时区') !== false, App\Config::displayTimezone());

runRequest([], ['action' => 'save-display-tz', 'display_timezone' => 'Asia/Shanghai', 'csrf_token' => 'x'], 'POST', [], '/config_list.php');
test('timezone restored to default for later tests', App\Config::displayTimezone() === 'Asia/Shanghai', App\Config::displayTimezone());
test('scalar display_timezone merged into config dict', App\Config::get('display_timezone') === 'Asia/Shanghai', '');
test('timezone card shows current time preview', preg_match('/当前\s*\d{4}-\d{2}-\d{2} \d{2}:\d{2}/u', (string)runRequest([], [], 'GET', [], '/config_list.php')) === 1, '');

echo "== config import from file ==\n";
$cfgAuthExpiry = time() + 3600;
$cfgAuthMac = substr(hash_hmac('sha256', 'auth|admin|' . $cfgAuthExpiry, App\Config::authSecret()), 0, 32);
$cfgAuthCookie = 'admin|' . $cfgAuthExpiry . '|' . $cfgAuthMac;
$html = runRequest([], [], 'GET', ['siteops_uid' => 'cfgimport', 'siteops_auth' => $cfgAuthCookie], '/config_list.php');
test('config list renders import button', strpos($html, 'config_import_form') !== false && strpos($html, 'global_config.php') !== false, substr($html, 0, 200));
$html = runRequest([], ['csrf_token' => ''], 'POST', ['siteops_uid' => 'cfgimport', 'siteops_auth' => $cfgAuthCookie], '/config_list.php');
test('config import without csrf rejected', strpos($html, 'CSRF token invalid') !== false, substr($html, 0, 200));
$_COOKIE['siteops_uid'] = 'cfgimport';
$importCsrf = App\Support\Security::csrfToken();
$html = runRequest([], ['csrf_token' => $importCsrf], 'POST', ['siteops_uid' => 'cfgimport', 'siteops_auth' => $cfgAuthCookie], '/config_list.php');
test('config import from file succeeds', strpos($html, 'imported 8 items') !== false, substr($html, 0, 200));
$imported = db("SELECT config_key, config_value FROM app_configs");
$importedMap = [];
foreach ($imported as $row) {
    $importedMap[$row['config_key']] = json_decode($row['config_value'], true);
}
$fileCfg = include APP_PATH . '/global_config.php';
test('config import restores file languages', isset($importedMap['languages']) && $importedMap['languages'] === $fileCfg['languages'] && !isset($importedMap['languages']['en-GB']), json_encode($importedMap['languages'] ?? null));
test('config import syncs all dictionary keys', count($importedMap) === 9 && isset($importedMap['sitetype']) && $importedMap['sitetype'] === $fileCfg['sitetype'] && $importedMap['display_timezone'] === 'Asia/Shanghai', implode(',', array_keys($importedMap)));
App\Config::reset();
$merged = App\Config::all();
test('config import takes effect in runtime config', is_array($merged['languages']) && $merged['languages'] === $fileCfg['languages'], '');

echo "== git server ip whitelist ==\n";
$_SERVER['REMOTE_ADDR'] = '8.222.246.123';
$html = runRequest([], [], 'GET', ['siteops_uid' => 'whitelisttest'], '/siteops.php');
test('whitelist ip bypasses login on site page', strpos($html, '站点录入') !== false && strpos($html, 'forbidden') === false, substr($html, 0, 150));
$html = runRequest([], [], 'GET', ['siteops_uid' => 'whitelisttest'], '/seo_report.php');
test('whitelist ip bypasses login on report page', strpos($html, 'SEO 报告') !== false && strpos($html, 'forbidden') === false, substr($html, 0, 150));
$html = runRequest([], [], 'GET', ['siteops_uid' => 'whitelisttest'], '/topiclist.php');
test('whitelist ip bypasses login on topic list page', strpos($html, '话题列表') !== false && strpos($html, 'forbidden') === false, substr($html, 0, 150));
$html = runRequest([], [], 'GET', ['siteops_uid' => 'whitelisttest'], '/keywordops.php');
test('whitelist ip bypasses login on keyword page', strpos($html, '关键词') !== false && strpos($html, 'forbidden') === false, substr($html, 0, 150));
$html = runRequest([], [], 'GET', ['siteops_uid' => 'whitelisttest'], '/users.php');
test('whitelist ip cannot access user management', strpos($html, 'forbidden') !== false, substr($html, 0, 150));
$html = runRequest([], [], 'GET', ['siteops_uid' => 'whitelisttest'], '/roles.php');
test('whitelist ip cannot access roles management', strpos($html, 'forbidden') !== false, substr($html, 0, 150));
$html = runRequest([], [], 'GET', ['siteops_uid' => 'whitelisttest'], '/config_list.php');
test('whitelist ip cannot access config management', strpos($html, 'forbidden') !== false, substr($html, 0, 150));
$whitelistCsrf = substr(hash_hmac('sha256', 'csrf|whitelisttest', App\Config::csrfSecret()), 0, 32);
$html = runRequest([], ['action' => 'delete-site', 'ctx_id' => 'NOPE-MISSING', 'csrf_token' => $whitelistCsrf], 'POST', ['siteops_uid' => 'whitelisttest'], '/seo_report.php');
$payload = json_decode($html, true);
test('whitelist ip can post business actions', is_array($payload) && isset($payload['ok']), substr($html, 0, 120));
unset($_SERVER['REMOTE_ADDR']);
$html = runRequest([], [], 'GET', ['siteops_uid' => 'whitelisttest'], '/siteops.php');
test('non-whitelist ip requires auth on site page', strpos($html, '登录') !== false, substr($html, 0, 150));

echo "== topic query/task from database ==\n";
$json = runRequest(['t' => 'all'], [], 'GET', [], '/api/topic_query.php');
$payload = json_decode($json, true);
test('topicquery all returns rows with id+json', is_array($payload) && count($payload) >= 1 && isset($payload[0]['id']) && isset($payload[0]['keyword']), substr($json, 0, 150));
$found = false;
foreach ($payload as $item) {
    if (isset($item['keyword']) && $item['keyword'] === 'poker strategy guide') {
        $found = true;
    }
}
test('topicquery all contains fixture keyword', $found, substr($json, 0, 150));
$json = runRequest(['t' => 'poker strategy guide'], [], 'GET', [], '/api/topic_query.php');
$payload = json_decode($json, true);
test('topicquery keyword filters rows', is_array($payload) && count($payload) === 1 && $payload[0]['keyword'] === 'poker strategy guide', substr($json, 0, 150));
$out = runRequest(['t' => 'no-such-keyword-xyz'], [], 'GET', [], '/api/topic_query.php');
test('topicquery unknown keyword returns empty array', trim($out) === '[]', var_export($out, true));
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('TASKDONE1', 'done-site', 'done.com', 'done topic', 'article', 'enable', 'en', 'US', '" . date('Ymd') . "', '{\"git_name\":\"done-site\",\"keyword\":\"done topic\",\"status\":\"enable\",\"lasttask\":\"" . date('Ymd') . "\"}', '2026-08-01 09:30:00')");
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('WRITEBACK1', 'wb-site', 'wb.com', 'writeback only', 'article', 'enable', 'en', 'US', '', '{\"git_name\":\"wb-site\",\"keyword\":\"writeback only\",\"status\":\"enable\",\"lang\":\"en\",\"geo\":\"US\",\"pubdir\":\"article\",\"domain\":\"wb.com\"}', '2026-08-01 09:30:00')");
$out = runRequest(['t' => 'writeback only'], [], 'GET', [], '/api/topic_task.php');
$line = trim($out);
$wparts = explode('|', $line);
test('topictask writeback outputs row', count($wparts) === 8 && $wparts[1] === 'writeback only', $line);
$wbrow = db("SELECT * FROM sitetopic WHERE ctx_id='WRITEBACK1'");
$wbjson = is_array($wbrow) && isset($wbrow[0]['json']) ? json_decode($wbrow[0]['json'], true) : null;
test('topictask writeback sets json lasttask today', is_array($wbjson) && isset($wbjson['lasttask']) && $wbjson['lasttask'] === date('Ymd'), json_encode($wbjson));
test('topictask writeback sets json status enable', is_array($wbjson) && $wbjson['status'] === 'enable', json_encode($wbjson));
test('topictask writeback updates status column', is_array($wbrow) && isset($wbrow[0]['status']) && $wbrow[0]['status'] === 'enable', json_encode($wbrow));
test('topictask writeback updates lasttask column', is_array($wbrow) && isset($wbrow[0]['lasttask']) && $wbrow[0]['lasttask'] === date('Ymd'), json_encode($wbrow));
$out = runRequest(['t' => 'done topic'], [], 'GET', [], '/api/topic_task.php');
test('topictask skips lasttask today rows', trim($out) === '', var_export($out, true));
$out = runRequest(['t' => 'all'], [], 'GET', [], '/api/topic_task.php');
$line = trim($out);
$parts = explode('|', $line);
$jsondata = json_decode(end($parts), true);
test('topictask all outputs single file-format line', is_array($jsondata) && count($parts) === 8 && !empty($parts[0]), $line);
test('topictask selected row is enable', count($parts) === 8 && $parts[2] === 'enable', $line);
$dbrow = db("SELECT * FROM sitetopic WHERE ctx_id='" . $parts[0] . "'");
test('topictask row exists in database', count($dbrow) === 1, 'ctx=' . $parts[0]);
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('JSONTASK1', 'json-task', 'json-task.com', 'json task kw', 'article', 'enable', 'en', 'US', '', '{\"keyword\":\"json task kw\",\"git_name\":\"json-task\",\"domain\":\"json-task.com\",\"lang\":\"en\",\"geo\":\"US\",\"status\":\"enable\",\"pubdir\":\"article\"}', '2026-08-01 09:30:00')");
$jsonTaskOut = runRequest(['t' => 'json task kw', 'format' => 'json'], [], 'GET', [], '/api/topic_task.php');
$jsonTask = json_decode($jsonTaskOut, true);
test('topictask format json returns task object', is_array($jsonTask) && ($jsonTask['ctx_id'] ?? '') === 'JSONTASK1' && ($jsonTask['keyword'] ?? '') === 'json task kw' && ($jsonTask['status'] ?? '') === 'enable' && is_array($jsonTask['json'] ?? null) && ($jsonTask['json']['keyword'] ?? '') === 'json task kw', $jsonTaskOut);
$jsonTaskRow = db("SELECT * FROM sitetopic WHERE ctx_id='JSONTASK1'");
test('topictask format json marks lasttask', is_array($jsonTaskRow) && count($jsonTaskRow) === 1 && $jsonTaskRow[0]['lasttask'] === date('Ymd'), json_encode($jsonTaskRow));
$jsonEmptyOut = runRequest(['t' => 'no-such-json-task', 'format' => 'json'], [], 'GET', [], '/api/topic_task.php');
test('topictask format json returns empty object when no task', trim($jsonEmptyOut) === '{}', $jsonEmptyOut);
$badFormatOut = runRequest(['t' => 'json task kw', 'format' => 'xml'], [], 'GET', [], '/api/topic_task.php');
test('topictask rejects invalid format', strpos($badFormatOut, 'FAIL: invalid format') !== false, $badFormatOut);
db("DELETE FROM sitetopic WHERE ctx_id='JSONTASK1'");
db("UPDATE sitetopic SET json = '{\"git_name\":\"testpoker\",\"domain\":\"testpoker.com\",\"keyword\":\"poker strategy guide\",\"pubdir\":\"article\",\"status\":\"enable\",\"lang\":\"en\",\"geo\":\"US\"}' WHERE ctx_id = 'TOPICCTX001'");
$out = runRequest(['t' => 'poker strategy guide'], [], 'GET', [], '/api/topic_task.php');
$line = trim($out);
$parts = explode('|', $line);
test('topictask keyword returns matching row', count($parts) === 8 && $parts[1] === 'poker strategy guide', $line);
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, json, time) VALUES ('BUGST1', 'bg', 'bg.com', 'bugstatus1', 'article', 'enable', 'en', 'US', '{\"keyword\":\"bugstatus1\",\"git_name\":\"bg\",\"lang\":\"en\",\"geo\":\"US\"}', '2026-08-01 09:30:00')");
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, json, time) VALUES ('BUGPU1', 'bp', 'bp.com', 'bugpostuuid', 'article', 'enable', 'en', 'US', '{\"keyword\":\"bugpostuuid\",\"git_name\":\"bp\",\"lang\":\"en\",\"geo\":\"US\",\"post_uuid\":\"OTHER1\"}', '2026-08-01 09:30:00')");
$out = runRequest(['t' => 'bugstatus1'], [], 'GET', [], '/api/topic_task.php');
$brow = db("SELECT * FROM sitetopic WHERE ctx_id='BUGST1'");
test('topictask writeback keeps status column when json lacks it', is_array($brow) && count($brow) === 1 && $brow[0]['status'] === 'enable', json_encode($brow));
$out = runRequest(['t' => 'bugpostuuid'], [], 'GET', [], '/api/topic_task.php');
$brow = db("SELECT * FROM sitetopic WHERE ctx_id='BUGPU1'");
test('topictask writeback updates row by ctx_id not json post_uuid', is_array($brow) && count($brow) === 1 && $brow[0]['lasttask'] === date('Ymd'), json_encode($brow));

echo "== keyword query/task from database ==\n";
db("INSERT INTO keywordmonitorlist (ctx_id, git_name, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('KWQUERY1', 'kwq-site', 'kw query fixture', 'article', 'enable', 'en', 'US', '', '{\"git_name\":\"kwq-site\",\"keyword\":\"kw query fixture\",\"status\":\"enable\",\"lang\":\"en\",\"geo\":\"US\",\"pubdir\":\"article\"}', '2026-08-01 09:30:00')");
db("INSERT INTO keywordmonitorlist (ctx_id, git_name, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('KWWRITEBACK1', 'kwwb-site', 'kw writeback only', 'article', 'enable', 'en', 'US', '', '{\"git_name\":\"kwwb-site\",\"keyword\":\"kw writeback only\",\"status\":\"enable\",\"lang\":\"en\",\"geo\":\"US\",\"pubdir\":\"article\"}', '2026-08-01 09:30:00')");
$json = runRequest(['t' => 'all'], [], 'GET', [], '/keywordquery.php');
$payload = json_decode($json, true);
test('keywordquery all returns rows with id+json', is_array($payload) && count($payload) >= 1 && isset($payload[0]['id']) && isset($payload[0]['keyword']), substr($json, 0, 150));
$kfound = false;
foreach ($payload as $item) {
    if (isset($item['keyword']) && $item['keyword'] === 'kw query fixture') {
        $kfound = true;
    }
}
test('keywordquery all contains fixture keyword', $kfound, substr($json, 0, 150));
$json = runRequest(['t' => 'kw query fixture'], [], 'GET', [], '/keywordquery.php');
$payload = json_decode($json, true);
test('keywordquery keyword filters rows', is_array($payload) && count($payload) === 1 && $payload[0]['keyword'] === 'kw query fixture', substr($json, 0, 150));
$out = runRequest(['t' => 'no-such-keyword-xyz'], [], 'GET', [], '/keywordquery.php');
test('keywordquery unknown keyword returns empty array', trim($out) === '[]', var_export($out, true));
dbMarkKeywordLasttaskToday(false, "ctx_id != 'KWWRITEBACK1'");
$out = runRequest(['t' => 'all'], [], 'GET', [], '/keywordtask.php');
$line = trim($out);
$kparts = explode('|', $line);
test('keywordtask all outputs single file-format line', count($kparts) === 7 && $kparts[0] === 'KWWRITEBACK1', $line);
$kwrow = db("SELECT * FROM keywordmonitorlist WHERE ctx_id='KWWRITEBACK1'");
$kwjson = is_array($kwrow) && isset($kwrow[0]['json']) ? json_decode($kwrow[0]['json'], true) : null;
test('keywordtask writeback marks json lasttask today', is_array($kwjson) && isset($kwjson['lasttask']) && $kwjson['lasttask'] === date('Ymd'), json_encode($kwjson));
test('keywordtask writeback keeps json status enable', is_array($kwjson) && $kwjson['status'] === 'enable', json_encode($kwjson));
test('keywordtask writeback updates lasttask column', is_array($kwrow) && isset($kwrow[0]['lasttask']) && $kwrow[0]['lasttask'] === date('Ymd'), json_encode($kwrow));
$out = runRequest(['t' => 'all'], [], 'GET', [], '/keywordtask.php');
test('keywordtask skips lasttask today rows', trim($out) === '', var_export($out, true));
db("INSERT INTO keywordmonitorlist (ctx_id, git_name, keyword, pubdir, status, lang, geo, json, time) VALUES ('KWBUGST1', 'kbg', 'kwbugstatus1', 'article', 'disable', 'en', 'US', '{\"keyword\":\"kwbugstatus1\",\"git_name\":\"kbg\",\"lang\":\"en\",\"geo\":\"US\"}', '2026-08-01 09:30:00')");
$out = runRequest(['t' => 'all'], [], 'GET', [], '/keywordtask.php');
$kparts = explode('|', trim($out));
test('keywordtask picks dirty row deterministically', $kparts[0] === 'KWBUGST1', trim($out));
$kbrow = db("SELECT * FROM keywordmonitorlist WHERE ctx_id='KWBUGST1'");
test('keywordtask writeback keeps status column when json lacks it', is_array($kbrow) && count($kbrow) === 1 && $kbrow[0]['status'] === 'disable', json_encode($kbrow));
// 回归：keywordtask 此前只有 "all" 分支，t=<keyword> 时 $rows 未定义导致恒空输出
db("INSERT INTO keywordmonitorlist (ctx_id, git_name, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('KWBRANCH1', 'kwb', 'kwbranch fixture', 'article', 'enable', 'en', 'US', '', '{\"git_name\":\"kwb\",\"keyword\":\"kwbranch fixture\",\"status\":\"enable\",\"lang\":\"en\",\"geo\":\"US\",\"pubdir\":\"article\"}', '2026-08-01 09:30:00')");
$out = runRequest(['t' => 'kwbranch fixture'], [], 'GET', [], '/keywordtask.php');
$kparts = explode('|', trim($out));
test('keywordtask keyword branch returns matching row', count($kparts) === 7 && $kparts[0] === 'KWBRANCH1', trim($out));
$out = runRequest(['t' => 'no-such-keyword-branch'], [], 'GET', [], '/keywordtask.php');
test('keywordtask unknown keyword empty output', trim($out) === '', var_export($out, true));
$out = runRequest([], [], 'GET', [], '/keywordtask.php');
test('keywordtask missing t returns 400', strpos($out, 'FAIL') !== false, var_export($out, true));

echo "== API endpoints for UiVision ==\n";
putenv('APP_API_CSRF_TOKENS=uivision-key-1');
App\Config::reset();
App\Database::reset();

function runApiEndpoint(string $file): string
{
    ob_start();
    include $file;
    $out = ob_get_clean();
    return $out;
}

// --- api/topic_update.php ---
resetRequest();
$_POST = ['post_keyword' => '', 'post_gitname' => '', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ORIGIN'] = 'https://uivision.example.com';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_update.php');
test('topic_update missing keyword returns 400', strpos($out, 'FAIL') !== false && strpos($out, 'forbidden') === false, $out);

resetRequest();
$_POST = [
    'post_keyword' => 'api topic kw',
    'post_gitname' => 'apitopic',
    'post_domain' => 'apitopic.com',
    'post_lang' => 'en',
    'post_geo' => 'US',
    'post_pubdir' => 'article',
    'post_status' => 'aidone',
    'post_lasttask' => date('Ymd'),
    'post_bulkkeyword' => 'disable',
    'csrf_token' => 'uivision-key-1',
];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ORIGIN'] = 'https://uivision.example.com';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_update.php');
test('topic_update inserts via API', strpos($out, 'OK:') !== false, $out);
$rows = db("SELECT * FROM sitetopic WHERE keyword = 'api topic kw' AND git_name = 'apitopic'");
test('topic_update wrote row to sitetopic', count($rows) === 1, json_encode($rows));

resetRequest();
$_POST = [
    'post_keyword' => 'api topic kw',
    'post_gitname' => 'apitopic',
    'post_domain' => 'apitopic.com',
    'post_lang' => 'ja',
    'post_geo' => 'JP',
    'post_pubdir' => 'article',
    'post_status' => 'done',
    'post_lasttask' => date('Ymd'),
    'post_bulkkeyword' => 'disable',
    'csrf_token' => 'uivision-key-1',
];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ORIGIN'] = 'https://uivision.example.com';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_update.php');
test('topic_update updates existing via API', strpos($out, 'OK:') !== false, $out);
$rows = db("SELECT * FROM sitetopic WHERE keyword = 'api topic kw' AND git_name = 'apitopic'");
test('topic_update updated lang to ja', count($rows) === 1 && $rows[0]['lang'] === 'ja', json_encode($rows));

resetRequest();
$_GET = ['csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_update.php');
test('topic_update rejects GET', strpos($out, 'FAIL') !== false, $out);

resetRequest();
$_POST = [
    'post_keyword' => 'api topic kw2',
    'post_gitname' => 'apitopic',
    'post_domain' => 'apitopic.com',
    'post_bulkkeyword' => 'disable',
    'csrf_token' => 'wrong-token',
];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ORIGIN'] = 'https://uivision.example.com';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_update.php');
test('topic_update rejects bad API token', strpos($out, 'forbidden') !== false, $out);

// --- api/keyword_update.php ---
resetRequest();
$_POST = ['post_keyword' => '', 'post_gitname' => '', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ORIGIN'] = 'https://uivision.example.com';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keyword_update.php');
test('keyword_update missing keyword returns 400', strpos($out, 'FAIL') !== false && strpos($out, 'forbidden') === false, $out);

resetRequest();
$_POST = [
    'post_keyword' => 'api kw test',
    'post_gitname' => 'apikw',
    'post_lang' => 'en',
    'post_geo' => 'US',
    'post_pubdir' => 'article',
    'post_status' => 'enable',
    'post_bulkkeyword' => 'disable',
    'csrf_token' => 'uivision-key-1',
];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ORIGIN'] = 'https://uivision.example.com';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keyword_update.php');
test('keyword_update inserts via API', strpos($out, 'OK:') !== false, $out);
$rows = db("SELECT * FROM keywordmonitorlist WHERE keyword = 'api kw test' AND git_name = 'apikw'");
test('keyword_update wrote row to keywordmonitorlist', count($rows) === 1, json_encode($rows));

resetRequest();
$_POST = [
    'post_keyword' => 'api kw test',
    'post_gitname' => 'apikw',
    'post_lang' => 'ja',
    'post_geo' => 'JP',
    'post_pubdir' => 'article',
    'post_status' => 'disable',
    'post_bulkkeyword' => 'disable',
    'csrf_token' => 'uivision-key-1',
];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ORIGIN'] = 'https://uivision.example.com';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keyword_update.php');
test('keyword_update updates existing via API', strpos($out, 'OK:') !== false, $out);
$rows = db("SELECT * FROM keywordmonitorlist WHERE keyword = 'api kw test' AND git_name = 'apikw'");
test('keyword_update updated status to disable', count($rows) === 1 && $rows[0]['status'] === 'disable', json_encode($rows));

resetRequest();
$_GET = ['csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keyword_update.php');
test('keyword_update rejects GET', strpos($out, 'FAIL') !== false, $out);

resetRequest();
$_POST = [
    'post_keyword' => 'api kw bad',
    'post_gitname' => 'apikw',
    'csrf_token' => 'wrong-token',
];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ORIGIN'] = 'https://uivision.example.com';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keyword_update.php');
test('keyword_update rejects bad API token', strpos($out, 'forbidden') !== false, $out);

// --- api/site_update.php ---
resetRequest();
$_POST = ['post_domain' => '', 'post_gitname' => '', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ORIGIN'] = 'https://uivision.example.com';
$out = runApiEndpoint(dirname(__DIR__) . '/api/site_update.php');
test('site_update missing domain returns 400', strpos($out, 'FAIL') !== false && strpos($out, 'forbidden') === false, $out);

resetRequest();
$_POST = [
    'post_uuid' => 'APISITEUUID1',
    'post_gitname' => 'apitest',
    'post_domain' => 'apitest.com',
    'post_sitetitle' => 'API Test Site',
    'post_description' => 'desc',
    'post_sitelogo' => '',
    'post_sitedeploy' => 'cloudflare',
    'post_sitehostip' => '',
    'post_sns_id' => 'apitest',
    'post_topnavmenus' => 'home,about',
    'post_keyword' => 'test',
    'post_lang' => 'en',
    'post_sitetype' => 'cta',
    'post_themetype' => 'poker',
    'post_status' => 'done',
    'csrf_token' => 'uivision-key-1',
];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ORIGIN'] = 'https://uivision.example.com';
$out = runApiEndpoint(dirname(__DIR__) . '/api/site_update.php');
test('site_update inserts via API', strpos($out, 'OK:') !== false, $out);
$rows = db("SELECT * FROM siteops WHERE domain = 'apitest.com'");
test('site_update wrote row to siteops', count($rows) === 1, json_encode($rows));

resetRequest();
$_POST = [
    'post_uuid' => 'APISITEUUID1',
    'post_gitname' => 'apitest',
    'post_domain' => 'apitest.com',
    'post_sitetitle' => 'Updated Title',
    'post_description' => 'updated desc',
    'post_sitelogo' => '',
    'post_sitedeploy' => 'cloudflare',
    'post_sitehostip' => '',
    'post_sns_id' => 'apitest',
    'post_topnavmenus' => 'home,about,contact',
    'post_keyword' => 'test,update',
    'post_lang' => 'ja',
    'post_sitetype' => 'cta',
    'post_themetype' => 'poker',
    'post_status' => 'redo',
    'csrf_token' => 'uivision-key-1',
];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ORIGIN'] = 'https://uivision.example.com';
$out = runApiEndpoint(dirname(__DIR__) . '/api/site_update.php');
test('site_update updates existing via API', strpos($out, 'OK:') !== false, $out);
$rows = db("SELECT * FROM siteops WHERE domain = 'apitest.com'");
test('site_update updated title', count($rows) === 1 && $rows[0]['site_title'] === 'Updated Title', json_encode($rows));

resetRequest();
$_GET = ['csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/site_update.php');
test('site_update rejects GET', strpos($out, 'FAIL') !== false, $out);

resetRequest();
$_POST = [
    'post_gitname' => 'apibadsite',
    'post_domain' => 'apibad.com',
    'csrf_token' => 'wrong-token',
];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ORIGIN'] = 'https://uivision.example.com';
$out = runApiEndpoint(dirname(__DIR__) . '/api/site_update.php');
test('site_update rejects bad API token', strpos($out, 'forbidden') !== false, $out);

// --- api/topic_update.php bulk keyword ---
resetRequest();
$_POST = [
    'post_keyword' => 'bulk1,bulk2',
    'post_gitname' => 'bulksite',
    'post_domain' => 'bulk.com',
    'post_lang' => 'en',
    'post_geo' => 'US',
    'post_pubdir' => 'article',
    'post_status' => 'enable',
    'post_bulkkeyword' => 'enable',
    'csrf_token' => 'uivision-key-1',
];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ORIGIN'] = 'https://uivision.example.com';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_update.php');
test('topic_update bulk inserts 2 records', strpos($out, 'OK: 2') !== false, $out);
$rows = db("SELECT * FROM sitetopic WHERE git_name = 'bulksite'");
test('topic_update bulk wrote 2 rows', count($rows) === 2, json_encode($rows));

echo "== API query/task endpoints for UiVision ==\n";
putenv('APP_API_CSRF_TOKENS=uivision-key-1');
App\Config::reset();
App\Database::reset();

// Ensure sitetopic table exists for query/task tests
db("CREATE TABLE IF NOT EXISTS \"sitetopic\" (
    \"id\" INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
    \"ctx_id\" VARCHAR UNIQUE NOT NULL,
    \"git_name\" VARCHAR, \"domain\" VARCHAR, \"keyword\" VARCHAR,
    \"pubdir\" VARCHAR, \"status\" VARCHAR, \"lang\" VARCHAR, \"geo\" VARCHAR,
    \"lasttask\" VARCHAR, \"json\" VARCHAR, \"time\" DATETIME)");
db("CREATE TABLE IF NOT EXISTS \"keywordmonitorlist\" (
    \"id\" INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
    \"ctx_id\" VARCHAR UNIQUE NOT NULL,
    \"git_name\" VARCHAR, \"keyword\" VARCHAR, \"pubdir\" VARCHAR,
    \"status\" VARCHAR, \"lang\" VARCHAR, \"geo\" VARCHAR,
    \"lasttask\" VARCHAR, \"json\" VARCHAR, \"time\" DATETIME)");

// --- api/topic_ops.php ---
resetRequest();
$_POST = ['post_keyword' => '', 'post_gitname' => '', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_ops.php');
$json = json_decode($out, true);
test('topic_ops missing keyword returns 400', is_array($json) && isset($json['ok']) && $json['ok'] === false && strpos($out, 'forbidden') === false, $out);

resetRequest();
$_POST = ['keyword' => '', 'git_name' => 'opsalias', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_ops.php');
$json = json_decode($out, true);
test('topic_ops missing keyword alias returns 400', is_array($json) && $json['ok'] === false, $out);

resetRequest();
$_POST = ['post_keyword' => 'ops api kw', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_ops.php');
$json = json_decode($out, true);
test('topic_ops missing git_name returns 400', is_array($json) && $json['ok'] === false && strpos($json['error'], 'post_keyword and post_gitname') !== false, $out);

resetRequest();
$_POST = [
    'post_keyword' => 'ops api kw',
    'post_gitname' => 'opstopic',
    'post_domain' => 'opstopic.com',
    'post_lang' => 'en',
    'post_geo' => 'US',
    'csrf_token' => 'uivision-key-1',
];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_ops.php');
$json = json_decode($out, true);
test('topic_ops inserts via API', is_array($json) && $json['ok'] === true && $json['created'] === 1 && $json['updated'] === 0, $out);
test('topic_ops reports row action created', is_array($json) && isset($json['rows'][0]['action']) && $json['rows'][0]['action'] === 'created', $out);
test('topic_ops applies default pubdir', is_array($json) && $json['rows'][0]['pubdir'] === 'article', $out);
test('topic_ops applies default status', is_array($json) && $json['rows'][0]['status'] === 'enable', $out);
test('topic_ops returns ctx_id', is_array($json) && $json['rows'][0]['ctx_id'] !== '', $out);
$rows = db("SELECT * FROM sitetopic WHERE keyword = 'ops api kw' AND git_name = 'opstopic'");
test('topic_ops wrote row to sitetopic', count($rows) === 1, json_encode($rows));

resetRequest();
$_POST = [
    'post_keyword' => 'ops api kw',
    'post_gitname' => 'opstopic',
    'post_domain' => 'opstopic.com',
    'post_lang' => 'ja',
    'csrf_token' => 'uivision-key-1',
];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_ops.php');
$json = json_decode($out, true);
test('topic_ops upsert reports updated', is_array($json) && $json['ok'] === true && $json['created'] === 0 && $json['updated'] === 1, $out);
test('topic_ops upsert row action updated', is_array($json) && $json['rows'][0]['action'] === 'updated', $out);
$rows = db("SELECT * FROM sitetopic WHERE keyword = 'ops api kw' AND git_name = 'opstopic'");
test('topic_ops did not duplicate row on upsert', count($rows) === 1, json_encode($rows));
test('topic_ops upsert applied lang ja', count($rows) === 1 && $rows[0]['lang'] === 'ja', json_encode($rows));

// 部分更新：仅传 lang，其余列必须保留原值
resetRequest();
$_POST = ['post_keyword' => 'ops api kw', 'post_gitname' => 'opstopic', 'post_lang' => 'ko', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_ops.php');
$json = json_decode($out, true);
$rows = db("SELECT * FROM sitetopic WHERE keyword = 'ops api kw' AND git_name = 'opstopic'");
test('topic_ops partial update applied lang', count($rows) === 1 && $rows[0]['lang'] === 'ko', json_encode($rows));
test('topic_ops partial update kept domain', count($rows) === 1 && $rows[0]['domain'] === 'opstopic.com', json_encode($rows));
test('topic_ops partial update kept geo', count($rows) === 1 && $rows[0]['geo'] === 'US', json_encode($rows));
test('topic_ops partial update kept status default', count($rows) === 1 && $rows[0]['status'] === 'enable', json_encode($rows));
test('topic_ops partial update kept pubdir', count($rows) === 1 && $rows[0]['pubdir'] === 'article', json_encode($rows));
$decodedJson = json_decode(isset($rows[0]['json']) ? (string)$rows[0]['json'] : '{}', true);
test('topic_ops partial update json mirrors merged lang', is_array($decodedJson) && $decodedJson['lang'] === 'ko', json_encode($decodedJson));
test('topic_ops partial update json mirrors preserved geo', is_array($decodedJson) && $decodedJson['geo'] === 'US', json_encode($decodedJson));

// 部分更新：显式传空串仍应清空该列（区分"未传"与"传空"）
resetRequest();
$_POST = ['post_keyword' => 'ops api kw', 'post_gitname' => 'opstopic', 'post_geo' => '', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_ops.php');
$rows = db("SELECT * FROM sitetopic WHERE keyword = 'ops api kw' AND git_name = 'opstopic'");
test('topic_ops explicit empty clears only that column', count($rows) === 1 && $rows[0]['geo'] === '' && $rows[0]['lang'] === 'ko', json_encode($rows));

// 部分更新不应依赖默认状态值覆盖原值：新建时用 aidone，再只传 lang 更新
resetRequest();
$_POST = ['post_keyword' => 'ops keep status', 'post_gitname' => 'opskeep', 'post_status' => 'aidone', 'post_lang' => 'en', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_ops.php');
resetRequest();
$_POST = ['post_keyword' => 'ops keep status', 'post_gitname' => 'opskeep', 'post_lang' => 'fr', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_ops.php');
$rows = db("SELECT * FROM sitetopic WHERE keyword = 'ops keep status' AND git_name = 'opskeep'");
test('topic_ops partial update did not clobber status with default', count($rows) === 1 && $rows[0]['status'] === 'aidone', json_encode($rows));
test('topic_ops partial update applied lang over existing', count($rows) === 1 && $rows[0]['lang'] === 'fr', json_encode($rows));

resetRequest();
$_POST = ['keyword' => 'ops bulk a,ops bulk b,ops bulk c', 'git_name' => 'opsbulk', 'bulk' => 'true', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_ops.php');
$json = json_decode($out, true);
test('topic_ops bulk creates 3 records', is_array($json) && $json['ok'] === true && $json['total'] === 3 && $json['created'] === 3, $out);
$rows = db("SELECT * FROM sitetopic WHERE git_name = 'opsbulk'");
test('topic_ops bulk wrote 3 rows', count($rows) === 3, json_encode($rows));

resetRequest();
$_POST = ['keyword' => ' , , ', 'git_name' => 'opsbulk', 'bulk' => 'true', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_ops.php');
$json = json_decode($out, true);
test('topic_ops rejects all-empty bulk', is_array($json) && $json['ok'] === false && strpos($json['error'], 'no valid records') !== false, $out);

resetRequest();
$_POST = ['post_keyword' => 'ops nested', 'post_gitname' => 'opsnested', 'extra' => 'x', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_ops.php');
$json = json_decode($out, true);
test('topic_ops rejects GET', is_array($json) && $json['ok'] === false && strpos($json['error'], 'method not allowed') !== false, $out);

resetRequest();
$_POST = ['post_keyword' => 'ops tok', 'post_gitname' => 'opstok', 'csrf_token' => 'bad-key'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_ops.php');
$json = json_decode($out, true);
test('topic_ops rejects bad API token', is_array($json) && $json['ok'] === false && strpos($json['error'], 'forbidden') !== false, $out);

resetRequest();
$_SERVER['REQUEST_METHOD'] = 'OPTIONS';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_ops.php');
test('topic_ops OPTIONS returns empty 204', $out === '', $out);

echo "== rewrite task creation API ==\n";
$rwApiId = '17920894836ad11d8b5e9009911467aa';
$rwApiArticle = [
    'post_uuid' => $rwApiId,
    'url' => 'https://rewrite-api.example/post/1',
    'title' => ['text' => ['API rewrite title']],
    'content' => ['html' => ['<p>API rewrite body</p>']],
    'lang' => 'en',
    'pubdir' => 'article',
];
resetRequest();
$_POST = [
    'post_uuid' => $rwApiId,
    'post_keyword' => 'API rewrite title',
    'post_gitname' => 'rw-api',
    'post_domain' => 'rewrite-api.example',
    'post_status' => 'rewrite',
    'post_lang' => 'en',
    'post_geo' => 'US',
    'json' => $rwApiArticle,
    'csrf_token' => 'uivision-key-1',
];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_ops.php');
$rwApiJson = json_decode($out, true);
test('topic_ops rewrite creates task', is_array($rwApiJson) && $rwApiJson['ok'] === true && ($rwApiJson['created'] ?? 0) === 1 && ($rwApiJson['rows'][0]['status'] ?? '') === 'rewrite', $out);
test('topic_ops rewrite returns seo file path', is_array($rwApiJson) && ($rwApiJson['rows'][0]['seo_file'] ?? '') === 'seodata/json/' . $rwApiId . '.json', $out);
$rwApiRow = App\Repositories\TopicRepository::byCtxId($rwApiId);
$rwApiRowJson = is_array($rwApiRow) ? json_decode((string)$rwApiRow['json'], true) : null;
test('topic_ops rewrite stores content html', is_array($rwApiRowJson) && ($rwApiRowJson['content']['html'] ?? null) === ['<p>API rewrite body</p>'], json_encode($rwApiRowJson, JSON_UNESCAPED_UNICODE));
$rwApiFile = $dataDir . '/seodata/json/' . $rwApiId . '.json';
$rwApiDisk = is_file($rwApiFile) ? json_decode((string)file_get_contents($rwApiFile), true) : null;
test('topic_ops rewrite writes seodata json file', is_array($rwApiDisk) && isset($rwApiDisk[0]) && is_array($rwApiDisk[0]) && ($rwApiDisk[0]['post_uuid'] ?? '') === $rwApiId && ($rwApiDisk[0]['content']['html'] ?? null) === ['<p>API rewrite body</p>'], is_file($rwApiFile) ? (string)file_get_contents($rwApiFile) : 'missing');

$rwOpsId = '17920894836ad11d8b5e9009911467bb';
$rwOpsArticle = $rwApiArticle;
$rwOpsArticle['post_uuid'] = $rwOpsId;
$rwOpsArticle['title'] = ['text' => ['Rewrite ops title']];
resetRequest();
$_POST = [
    'post_uuid' => $rwOpsId,
    'post_keyword' => 'Rewrite ops title',
    'post_gitname' => 'rw-api-2',
    'post_status' => 'enable',
    'json' => $rwOpsArticle,
    'csrf_token' => 'uivision-key-1',
];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/rewrite_ops.php');
$rwOpsJson = json_decode($out, true);
$rwOpsRow = App\Repositories\TopicRepository::byCtxId($rwOpsId);
test('rewrite_ops creates rewrite task and forces status', is_array($rwOpsJson) && $rwOpsJson['ok'] === true && ($rwOpsJson['created'] ?? 0) === 1 && is_array($rwOpsRow) && ($rwOpsRow['status'] ?? '') === 'rewrite', $out);
$rwOpsFile = $dataDir . '/seodata/json/' . $rwOpsId . '.json';
test('rewrite_ops writes seodata json file', is_file($rwOpsFile), $rwOpsFile);

App\Services\RewriteService::deleteByCtxId($rwApiId);
App\Services\RewriteService::deleteByCtxId($rwOpsId);
@unlink($rwApiFile);
@unlink($rwOpsFile);

// --- api/topicops.php（topic_ops.php 别名）---
resetRequest();
$_POST = ['post_keyword' => 'ops alias kw', 'post_gitname' => 'opsalias', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topicops.php');
$json = json_decode($out, true);
test('topicops alias inserts via API', is_array($json) && $json['ok'] === true && $json['created'] === 1, $out);
$rows = db("SELECT * FROM sitetopic WHERE keyword = 'ops alias kw' AND git_name = 'opsalias'");
test('topicops alias wrote row to sitetopic', count($rows) === 1, json_encode($rows));

resetRequest();
$_POST = ['post_keyword' => 'ops alias kw', 'post_gitname' => 'opsalias', 'post_lang' => 'de', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topicops.php');
$json = json_decode($out, true);
test('topicops alias supports partial update', is_array($json) && $json['ok'] === true && $json['updated'] === 1, $out);
$rows = db("SELECT * FROM sitetopic WHERE keyword = 'ops alias kw' AND git_name = 'opsalias'");
test('topicops alias partial update kept pubdir', count($rows) === 1 && $rows[0]['pubdir'] === 'article', json_encode($rows));

resetRequest();
$_POST = ['csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topicops.php');
$json = json_decode($out, true);
test('topicops alias rejects GET', is_array($json) && $json['ok'] === false && strpos($json['error'], 'method not allowed') !== false, $out);

// --- api/keyword_ops.php ---
resetRequest();
$_POST = ['post_keyword' => '', 'post_gitname' => '', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keyword_ops.php');
$json = json_decode($out, true);
test('keyword_ops missing keyword returns 400', is_array($json) && $json['ok'] === false && strpos($json['error'], 'post_keyword and post_gitname') !== false && strpos($out, 'forbidden') === false, $out);

resetRequest();
$_POST = ['keyword' => '', 'git_name' => 'opsalias', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keyword_ops.php');
$json = json_decode($out, true);
test('keyword_ops missing keyword alias returns 400', is_array($json) && $json['ok'] === false, $out);

resetRequest();
$_POST = ['post_gitname' => 'opskw', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keyword_ops.php');
$json = json_decode($out, true);
test('keyword_ops missing git_name returns 400', is_array($json) && $json['ok'] === false, $out);

resetRequest();
$_POST = [
    'keyword' => 'ops kw one',
    'git_name' => 'opskw',
    'pubdir' => 'opsdir',
    'lang' => 'en',
    'geo' => 'US',
    'status' => 'aidone',
    'csrf_token' => 'uivision-key-1',
];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keyword_ops.php');
$json = json_decode($out, true);
test('keyword_ops inserts via API', is_array($json) && $json['ok'] === true && $json['created'] === 1 && $json['updated'] === 0, $out);
test('keyword_ops reports row action created', is_array($json) && $json['rows'][0]['action'] === 'created', $out);
test('keyword_ops alias mapped pubdir', is_array($json) && $json['rows'][0]['pubdir'] === 'opsdir', $out);
test('keyword_ops alias mapped geo', is_array($json) && $json['rows'][0]['geo'] === 'US', $out);
test('keyword_ops returns ctx_id', is_array($json) && $json['rows'][0]['ctx_id'] !== '', $out);
$rows = db("SELECT * FROM keywordmonitorlist WHERE keyword = 'ops kw one'");
test('keyword_ops wrote row to keywordmonitorlist', count($rows) === 1, json_encode($rows));

// 部分更新：仅传 lang，其余列必须保留原值
resetRequest();
$_POST = ['post_keyword' => 'ops kw one', 'post_gitname' => 'opskw', 'post_lang' => 'ja', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keyword_ops.php');
$json = json_decode($out, true);
test('keyword_ops upsert reports updated', is_array($json) && $json['ok'] === true && $json['created'] === 0 && $json['updated'] === 1, $out);
$rows = db("SELECT * FROM keywordmonitorlist WHERE keyword = 'ops kw one'");
test('keyword_ops did not duplicate row on upsert', count($rows) === 1, json_encode($rows));
test('keyword_ops partial update applied lang', count($rows) === 1 && $rows[0]['lang'] === 'ja', json_encode($rows));
test('keyword_ops partial update kept pubdir', count($rows) === 1 && $rows[0]['pubdir'] === 'opsdir', json_encode($rows));
test('keyword_ops partial update kept geo', count($rows) === 1 && $rows[0]['geo'] === 'US', json_encode($rows));
test('keyword_ops partial update kept status', count($rows) === 1 && $rows[0]['status'] === 'aidone', json_encode($rows));
$decodedJson = json_decode(isset($rows[0]['json']) ? (string)$rows[0]['json'] : '{}', true);
test('keyword_ops partial update json mirrors merged lang', is_array($decodedJson) && $decodedJson['lang'] === 'ja', json_encode($decodedJson));
test('keyword_ops partial update json mirrors preserved geo', is_array($decodedJson) && $decodedJson['geo'] === 'US', json_encode($decodedJson));

// 显式传空串仍应清空该列
resetRequest();
$_POST = ['post_keyword' => 'ops kw one', 'post_gitname' => 'opskw', 'post_geo' => '', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keyword_ops.php');
$rows = db("SELECT * FROM keywordmonitorlist WHERE keyword = 'ops kw one'");
test('keyword_ops explicit empty clears only that column', count($rows) === 1 && $rows[0]['geo'] === '' && $rows[0]['lang'] === 'ja', json_encode($rows));

resetRequest();
$_POST = ['keyword' => 'ops bulk a,ops bulk b,ops bulk c', 'git_name' => 'opskwbulk', 'bulk' => 'true', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keyword_ops.php');
$json = json_decode($out, true);
test('keyword_ops bulk creates 3 records', is_array($json) && $json['ok'] === true && $json['total'] === 3 && $json['created'] === 3, $out);
$rows = db("SELECT * FROM keywordmonitorlist WHERE git_name = 'opskwbulk'");
test('keyword_ops bulk wrote 3 rows', count($rows) === 3, json_encode($rows));

resetRequest();
$_POST = ['keyword' => ' , , ', 'git_name' => 'opskwbulk', 'bulk' => 'true', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keyword_ops.php');
$json = json_decode($out, true);
test('keyword_ops rejects all-empty bulk', is_array($json) && $json['ok'] === false && strpos($json['error'], 'no valid records') !== false, $out);

resetRequest();
$_POST = ['csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keyword_ops.php');
$json = json_decode($out, true);
test('keyword_ops rejects GET', is_array($json) && $json['ok'] === false && strpos($json['error'], 'method not allowed') !== false, $out);

resetRequest();
$_POST = ['post_keyword' => 'ops tok', 'post_gitname' => 'opstok', 'csrf_token' => 'bad-key'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keyword_ops.php');
$json = json_decode($out, true);
test('keyword_ops rejects bad API token', is_array($json) && $json['ok'] === false && strpos($json['error'], 'forbidden') !== false, $out);

resetRequest();
$_SERVER['REQUEST_METHOD'] = 'OPTIONS';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keyword_ops.php');
test('keyword_ops OPTIONS returns empty 204', $out === '', $out);

// --- api/keywordops.php（keyword_ops.php 别名）---
resetRequest();
$_POST = ['keyword' => 'kwalias kw', 'git_name' => 'kwalias', 'geo' => 'CN', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keywordops.php');
$json = json_decode($out, true);
test('keywordops alias inserts via API', is_array($json) && $json['ok'] === true && $json['created'] === 1, $out);
$rows = db("SELECT * FROM keywordmonitorlist WHERE keyword = 'kwalias kw'");
test('keywordops alias wrote row', count($rows) === 1, json_encode($rows));

resetRequest();
$_POST = ['keyword' => 'kwalias kw', 'git_name' => 'kwalias', 'lang' => 'ja', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keywordops.php');
$json = json_decode($out, true);
test('keywordops alias supports partial update', is_array($json) && $json['ok'] === true && $json['updated'] === 1, $out);
$rows = db("SELECT * FROM keywordmonitorlist WHERE keyword = 'kwalias kw'");
test('keywordops alias partial update kept geo', count($rows) === 1 && $rows[0]['geo'] === 'CN', json_encode($rows));

resetRequest();
$_POST = ['csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keywordops.php');
$json = json_decode($out, true);
test('keywordops alias rejects GET', is_array($json) && $json['ok'] === false && strpos($json['error'], 'method not allowed') !== false, $out);

// --- api/siteops.php（site_ops.php 别名）---
resetRequest();
$_POST = ['domain' => 'siteops-alias.com', 'git_name' => 'siteopsalias', 'languages' => 'zh', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/siteops.php');
$json = json_decode($out, true);
test('siteops alias inserts via API', is_array($json) && $json['ok'] === true && $json['created'] === 1, $out);
$rows = db("SELECT * FROM siteops WHERE domain = 'siteops-alias.com'");
test('siteops alias wrote row', count($rows) === 1, json_encode($rows));

resetRequest();
$_POST = ['domain' => 'siteops-alias.com', 'git_name' => 'siteopsalias', 'languages' => 'ja', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/siteops.php');
$json = json_decode($out, true);
test('siteops alias supports partial update', is_array($json) && $json['ok'] === true && $json['updated'] === 1, $out);

resetRequest();
$_POST = ['csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/siteops.php');
$json = json_decode($out, true);
test('siteops alias rejects GET', is_array($json) && $json['ok'] === false && strpos($json['error'], 'method not allowed') !== false, $out);

// --- api/site_ops.php ---
resetRequest();
$_POST = ['post_domain' => '', 'post_gitname' => '', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/site_ops.php');
$json = json_decode($out, true);
test('site_ops missing domain returns 400', is_array($json) && $json['ok'] === false && strpos($json['error'], 'post_domain and post_gitname') !== false && strpos($out, 'forbidden') === false, $out);

resetRequest();
$_POST = ['domain' => '', 'git_name' => 'opsalias', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/site_ops.php');
$json = json_decode($out, true);
test('site_ops missing domain alias returns 400', is_array($json) && $json['ok'] === false, $out);

resetRequest();
$_POST = ['post_gitname' => 'opssite', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/site_ops.php');
$json = json_decode($out, true);
test('site_ops missing git_name returns 400', is_array($json) && $json['ok'] === false, $out);

resetRequest();
$_POST = [
    'domain' => 'opssite1.com',
    'git_name' => 'opssite',
    'site_title' => 'Ops Site One',
    'site_logo' => 'logo1.png',
    'languages' => 'en',
    'status' => 'aidone',
    'sns_id' => 'sns-1',
    'csrf_token' => 'uivision-key-1',
];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/site_ops.php');
$json = json_decode($out, true);
test('site_ops inserts via API', is_array($json) && $json['ok'] === true && $json['created'] === 1 && $json['updated'] === 0, $out);
test('site_ops reports row action created', is_array($json) && $json['rows'][0]['action'] === 'created', $out);
test('site_ops alias mapped site_title', is_array($json) && $json['rows'][0]['site_title'] === 'Ops Site One', $out);
test('site_ops alias mapped languages', is_array($json) && $json['rows'][0]['languages'] === 'en', $out);
test('site_ops returns ctx_id', is_array($json) && $json['rows'][0]['ctx_id'] !== '', $out);
$rows = db("SELECT * FROM siteops WHERE domain = 'opssite1.com'");
test('site_ops wrote row to siteops', count($rows) === 1, json_encode($rows));

// 部分更新：仅传 languages，其余列必须保留原值
resetRequest();
$_POST = ['post_domain' => 'opssite1.com', 'post_gitname' => 'opssite', 'post_lang' => 'ja', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/site_ops.php');
$json = json_decode($out, true);
test('site_ops upsert reports updated', is_array($json) && $json['ok'] === true && $json['created'] === 0 && $json['updated'] === 1, $out);
$rows = db("SELECT * FROM siteops WHERE domain = 'opssite1.com'");
test('site_ops did not duplicate row on upsert', count($rows) === 1, json_encode($rows));
test('site_ops partial update applied lang', count($rows) === 1 && $rows[0]['languages'] === 'ja', json_encode($rows));
test('site_ops partial update kept site_title', count($rows) === 1 && $rows[0]['site_title'] === 'Ops Site One', json_encode($rows));
test('site_ops partial update kept site_logo', count($rows) === 1 && $rows[0]['site_logo'] === 'logo1.png', json_encode($rows));
test('site_ops partial update kept status', count($rows) === 1 && $rows[0]['status'] === 'aidone', json_encode($rows));
test('site_ops partial update kept sns_id', count($rows) === 1 && $rows[0]['sns_id'] === 'sns-1', json_encode($rows));
$decodedJson = json_decode(isset($rows[0]['json']) ? (string)$rows[0]['json'] : '{}', true);
test('site_ops partial update json mirrors merged lang', is_array($decodedJson) && $decodedJson['languages'] === 'ja', json_encode($decodedJson));
test('site_ops partial update json mirrors preserved title', is_array($decodedJson) && $decodedJson['site_title'] === 'Ops Site One', json_encode($decodedJson));
test('site_ops partial update json mirrors preserved status', is_array($decodedJson) && $decodedJson['status'] === 'aidone', json_encode($decodedJson));

// 显式传空串仍应清空该列
resetRequest();
$_POST = ['post_domain' => 'opssite1.com', 'post_gitname' => 'opssite', 'post_sns_id' => '', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/site_ops.php');
$rows = db("SELECT * FROM siteops WHERE domain = 'opssite1.com'");
test('site_ops explicit empty clears only that column', count($rows) === 1 && $rows[0]['sns_id'] === '' && $rows[0]['languages'] === 'ja', json_encode($rows));

resetRequest();
$_POST = ['csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/site_ops.php');
$json = json_decode($out, true);
test('site_ops rejects GET', is_array($json) && $json['ok'] === false && strpos($json['error'], 'method not allowed') !== false, $out);

resetRequest();
$_POST = ['post_domain' => 'x.com', 'post_gitname' => 'x', 'csrf_token' => 'bad-key'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/site_ops.php');
$json = json_decode($out, true);
test('site_ops rejects bad API token', is_array($json) && $json['ok'] === false && strpos($json['error'], 'forbidden') !== false, $out);

resetRequest();
$_SERVER['REQUEST_METHOD'] = 'OPTIONS';
$out = runApiEndpoint(dirname(__DIR__) . '/api/site_ops.php');
test('site_ops OPTIONS returns empty 204', $out === '', $out);

// --- Database::each 游标（大表流式导出基础，topic_query/keywordquery/sitequery 等依赖） ---
$rowsA = \App\Database::fetchAll('SELECT "ctx_id", "json" FROM "sitetopic" ORDER BY "id"');
$rowsB = [];
foreach (\App\Database::each('SELECT "ctx_id", "json" FROM "sitetopic" ORDER BY "id"') as $rEach) {
    $rowsB[] = $rEach;
}
test('Database::each matches fetchAll rows', count($rowsA) > 0 && count($rowsA) === count($rowsB) && json_encode($rowsA) === json_encode($rowsB), count($rowsA) . ' vs ' . count($rowsB));

$nEach = 0;
foreach (\App\Database::each('SELECT "ctx_id" FROM "sitetopic" WHERE "ctx_id" = :c', [':c' => 'no-such-each-xyz']) as $rEach) {
    $nEach++;
}
test('Database::each yields nothing on empty result', $nEach === 0, (string)$nEach);

// --- api/topic_query.php ---
resetRequest();
$_GET = ['t' => 'all', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_query.php');
$json = json_decode($out, true);
test('topic_query all returns JSON array', is_array($json), $out);
$dbTopicCount = (int)\App\Database::fetchOne('SELECT COUNT(*) AS "n" FROM "sitetopic"')['n'];
test('topic_query all streams full table count', is_array($json) && count($json) === $dbTopicCount, (is_array($json) ? count($json) : 'null') . ' vs ' . $dbTopicCount);
test('topic_query all rows carry id', is_array($json) && count($json) > 0 && isset($json[0]['id']) && $json[0]['id'] !== '', substr($out, 0, 120));

resetRequest();
$_GET = ['t' => 'no-such-kw-xyz', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_query.php');
test('topic_query unknown keyword returns empty array', trim($out) === '[]', $out);

// aigc_status.php scope=all 同为全表导出：流式输出后总数须与 DB 一致
resetRequest();
$_GET = ['scope' => 'all', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/aigc_status.php');
$items = json_decode($out, true);
$dbAigcCount = (int)\App\Database::fetchOne('SELECT COUNT(*) AS "n" FROM "aigc_status"')['n'];
test('aigc_status all streams full table count', is_array($items) && count($items) === $dbAigcCount, (is_array($items) ? count($items) : 'null') . ' vs ' . $dbAigcCount);

resetRequest();
$_GET = ['csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_query.php');
test('topic_query missing t returns 400', strpos($out, 'error') !== false, $out);

resetRequest();
$_GET = ['csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_query.php');
test('topic_query rejects POST', strpos($out, 'error') !== false, $out);

// --- api/topic_task.php ---
db("INSERT OR IGNORE INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, json, time) VALUES ('APITASK1', 'task-site', 'task.com', 'task kw1', 'article', 'enable', 'en', 'US', '{\"keyword\":\"task kw1\",\"git_name\":\"task-site\",\"domain\":\"task.com\",\"lang\":\"en\",\"geo\":\"US\",\"status\":\"enable\",\"pubdir\":\"article\"}', '2026-08-01 09:00:00')");
resetRequest();
$_GET = ['t' => 'task kw1', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_task.php');
test('topic_task returns pipe-delimited line', strpos($out, 'APITASK1') !== false && strpos($out, '|') !== false, $out);
$rows = db("SELECT * FROM sitetopic WHERE ctx_id = 'APITASK1'");
test('topic_task updates lasttask', count($rows) === 1 && $rows[0]['lasttask'] === date('Ymd'), json_encode($rows));

resetRequest();
$_GET = ['t' => 'all', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_task.php');
test('topic_task all returns a line', trim($out) !== '', $out);

resetRequest();
$_GET = ['csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_task.php');
test('topic_task missing t returns 400', strpos($out, 'FAIL') !== false, $out);

db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('TOPICPRIOEN', 'prio-en', 'prio-en.example', 'priority enable only kw', 'article', 'enable', 'en', 'US', 'enable', '{\"keyword\":\"priority enable only kw\",\"git_name\":\"prio-en\",\"domain\":\"prio-en.example\",\"lang\":\"en\",\"geo\":\"US\",\"status\":\"enable\",\"pubdir\":\"article\"}', '2026-08-02 09:00:00')");
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('TOPICPRIOEMPTY', 'prio-en', 'prio-empty.example', 'priority enable only kw', 'article', 'enable', 'en', 'US', '', '{\"keyword\":\"priority enable only kw\",\"git_name\":\"prio-en\",\"domain\":\"prio-empty.example\",\"lang\":\"en\",\"geo\":\"US\",\"status\":\"enable\",\"pubdir\":\"article\"}', '2026-08-01 09:00:00')");
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('TOPICPRIOOTHER', 'prio-en', 'prio-other.example', 'priority enable only kw', 'article', 'enable', 'en', 'US', '20260101', '{\"keyword\":\"priority enable only kw\",\"git_name\":\"prio-en\",\"domain\":\"prio-other.example\",\"lang\":\"en\",\"geo\":\"US\",\"status\":\"enable\",\"pubdir\":\"article\"}', '2026-08-03 09:00:00')");
resetRequest();
$_GET = ['t' => 'priority enable only kw', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_task.php');
$prioParts = explode('|', trim($out));
test('topic_task prioritizes only lasttask enable', ($prioParts[0] ?? '') === 'TOPICPRIOEN', $out);
db("DELETE FROM sitetopic WHERE ctx_id IN ('TOPICPRIOEN', 'TOPICPRIOEMPTY', 'TOPICPRIOOTHER')");

db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('TOPICPRIOEMPTY1', 'prio-empty', 'prio-empty1.example', 'priority empty second kw', 'article', 'enable', 'en', 'US', '', '{\"keyword\":\"priority empty second kw\",\"git_name\":\"prio-empty\",\"domain\":\"prio-empty1.example\",\"lang\":\"en\",\"geo\":\"US\",\"status\":\"enable\",\"pubdir\":\"article\"}', '2026-08-03 09:00:00')");
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('TOPICPRIOEMPTY2', 'prio-empty', 'prio-empty2.example', 'priority empty second kw', 'article', 'enable', 'en', 'US', '', '{\"keyword\":\"priority empty second kw\",\"git_name\":\"prio-empty\",\"domain\":\"prio-empty2.example\",\"lang\":\"en\",\"geo\":\"US\",\"status\":\"enable\",\"pubdir\":\"article\"}', '2026-08-01 09:00:00')");
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('TOPICPRIOOTHER9', 'prio-empty', 'prio-other9.example', 'priority empty second kw', 'article', 'enable', 'en', 'US', '20260101', '{\"keyword\":\"priority empty second kw\",\"git_name\":\"prio-empty\",\"domain\":\"prio-other9.example\",\"lang\":\"en\",\"geo\":\"US\",\"status\":\"enable\",\"pubdir\":\"article\"}', '2099-12-31 23:59:59')");
resetRequest();
$_GET = ['t' => 'priority empty second kw', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_task.php');
$prioParts = explode('|', trim($out));
test('topic_task empty lasttask is second priority', in_array(($prioParts[0] ?? ''), ['TOPICPRIOEMPTY1', 'TOPICPRIOEMPTY2'], true), $out);
db("DELETE FROM sitetopic WHERE ctx_id IN ('TOPICPRIOEMPTY1', 'TOPICPRIOEMPTY2', 'TOPICPRIOOTHER9')");

for ($i = 0; $i < 30; $i++) {
    $ctxId = 'TOPICPRIOLATEST' . sprintf('%02d', $i);
    db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('" . $ctxId . "', 'prio-latest', 'prio-latest" . $i . ".example', 'priority latest ten kw', 'article', 'enable', 'en', 'US', 'enable', '{\"keyword\":\"priority latest ten kw\",\"git_name\":\"prio-latest\",\"domain\":\"prio-latest" . $i . ".example\",\"lang\":\"en\",\"geo\":\"US\",\"status\":\"enable\",\"pubdir\":\"article\"}', '2026-08-01 09:00:00')");
}
$latestSeen = [];
for ($run = 0; $run < 5; $run++) {
    db("UPDATE sitetopic SET lasttask = 'enable', json = '{\"keyword\":\"priority latest ten kw\",\"status\":\"enable\"}' WHERE ctx_id LIKE 'TOPICPRIOLATEST%'");
    resetRequest();
    $_GET = ['t' => 'priority latest ten kw', 'csrf_token' => 'uivision-key-1'];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $out = runApiEndpoint(dirname(__DIR__) . '/api/topic_task.php');
    $latestParts = explode('|', trim($out));
    $latestSeen[] = $latestParts[0] ?? '';
}
$latestOk = count($latestSeen) === 5;
foreach ($latestSeen as $latestCtxId) {
    if (!preg_match('/^TOPICPRIOLATEST2[0-9]$/', $latestCtxId)) {
        $latestOk = false;
    }
}
test('topic_task randomizes within latest 10 enable rows', $latestOk, implode(',', $latestSeen));
db("DELETE FROM sitetopic WHERE ctx_id LIKE 'TOPICPRIOLATEST%'");

db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('TOPICPRIOFB', 'prio-fb', 'prio-fb.example', 'priority fallback kw', 'article', 'enable', 'en', 'US', '20260101', '{\"keyword\":\"priority fallback kw\",\"git_name\":\"prio-fb\",\"domain\":\"prio-fb.example\",\"lang\":\"en\",\"geo\":\"US\",\"status\":\"enable\",\"pubdir\":\"article\"}', '2026-08-03 09:00:00')");
resetRequest();
$_GET = ['t' => 'priority fallback kw', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/topic_task.php');
$prioParts = explode('|', trim($out));
test('topic_task falls back when no lasttask enable row exists', ($prioParts[0] ?? '') === 'TOPICPRIOFB', $out);
db("DELETE FROM sitetopic WHERE ctx_id = 'TOPICPRIOFB'");

// --- api/keyword_query (keywordtask) ---
// 清理其他 keyword 行的 lasttask，确保只有 APIKWTASK1 满足 task 查询条件（避免 RANDOM 导致的不确定性）
dbMarkKeywordLasttaskToday(true);
db("INSERT OR IGNORE INTO keywordmonitorlist (ctx_id, git_name, keyword, pubdir, status, lang, geo, json, time) VALUES ('APIKWTASK1', 'kwtask-site', 'kwtask kw1', 'article', 'enable', 'en', 'US', '{\"keyword\":\"kwtask kw1\",\"git_name\":\"kwtask-site\",\"lang\":\"en\",\"geo\":\"US\",\"status\":\"enable\",\"pubdir\":\"article\"}', '2026-08-01 09:00:00')");
resetRequest();
$_GET = ['t' => 'all', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keyword_task.php');
test('keyword_task returns pipe-delimited line', strpos($out, 'APIKWTASK1') !== false && strpos($out, '|') !== false, $out);
$rows = db("SELECT * FROM keywordmonitorlist WHERE ctx_id = 'APIKWTASK1'");
test('keyword_task updates lasttask', count($rows) === 1 && $rows[0]['lasttask'] === date('Ymd'), json_encode($rows));

resetRequest();
$_GET = ['csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/keyword_task.php');
test('keyword_task missing t returns 400', strpos($out, 'FAIL') !== false, $out);

// --- api/site_query.php ---
resetRequest();
$_GET = ['t' => 'all', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/site_query.php');
$json = json_decode($out, true);
test('site_query all returns JSON array', is_array($json), $out);

resetRequest();
$_GET = ['t' => 'no-such-domain-xyz', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/site_query.php');
test('site_query unknown search empty output', trim($out) === '' || $out === '[]', $out);

resetRequest();
$_GET = ['csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/site_query.php');
test('site_query missing t returns 400', strpos($out, 'FAIL') !== false || strpos($out, 'error') !== false, $out);

resetRequest();
$_GET = ['csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/site_query.php');
test('site_query rejects POST', strpos($out, 'FAIL') !== false || strpos($out, 'error') !== false, $out);

// --- 根端点 sitequery.php（此前零覆盖；验证重构后仍走 Database 层/Config 解析）---
echo "== root sitequery.php endpoint ==\n";
db("INSERT INTO siteops (ctx_id, git_name, domain, status, json, time) VALUES ('SQROOT1', 'sqroot1', 'sqroot1.com', 'enable', '{\"status\":\"done\",\"site_title\":\"SQ Root Done\"}', '2026-08-01 09:30:00')");
db("INSERT INTO siteops (ctx_id, git_name, domain, status, json, time) VALUES ('SQROOT2', 'sqroot2', 'sqroot2.com', 'enable', '{\"status\":\"pending\",\"site_title\":\"SQ Root Pending\"}', '2026-08-01 09:30:00')");
db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('SQT1', 'sqt', 'sqroot1.com', 'sq topic', 'article', 'enable', 'en', 'US', '', '{}', '2026-08-01 09:30:00')");

// 数据源断言：Config::dbFile() 必须解析到测试库（重构前硬编码 sitedata.sqlite 会读到生产库）
$expectedDb = getenv('APP_DB_DSN') !== false && getenv('APP_DB_DSN') !== '' ? getenv('APP_DB_DSN') : $testDb;
test('sitequery resolves db file via Config', \App\Config::dbFile() === $expectedDb, \App\Config::dbFile());

$out = runRequest(['t' => 'all', 'csrf_token' => 'uivision-key-1'], [], 'GET', [], '/sitequery.php');
$json = json_decode($out, true);
test('sitequery root all returns JSON array', is_array($json), substr($out, 0, 150));
test('sitequery root all includes done fixture', is_array($json) && in_array('SQROOT1', array_column($json, 'id'), true), substr($out, 0, 200));
test('sitequery root all excludes non-done fixture', is_array($json) && !in_array('SQROOT2', array_column($json, 'id'), true), substr($out, 0, 200));

$out = runRequest(['t' => 'sqroot1.com', 'csrf_token' => 'uivision-key-1'], [], 'GET', [], '/sitequery.php');
$json = json_decode($out, true);
test('sitequery root domain filters to done rows', is_array($json) && count($json) === 1 && $json[0]['id'] === 'SQROOT1', substr($out, 0, 200));

$out = runRequest(['t' => 'no-such-site-xyz', 'csrf_token' => 'uivision-key-1'], [], 'GET', [], '/sitequery.php');
test('sitequery root unknown search returns empty array', trim($out) === '[]', var_export($out, true));

$out = runRequest(['csrf_token' => 'uivision-key-1'], [], 'GET', [], '/sitequery.php');
test('sitequery root missing t returns 400', strpos($out, 'error') !== false, var_export($out, true));

// limited 分支：LEFT JOIN sitetopic 域名计数 + ORDER BY RANDOM()
$out = runRequest(['t' => 'all', 'limit' => '1', 'csrf_token' => 'uivision-key-1'], [], 'GET', [], '/sitequery.php');
$json = json_decode($out, true);
test('sitequery root limit branch returns at most limit rows', is_array($json) && count($json) <= 1, substr($out, 0, 200));

echo "== uivision_upload seodata sync ==\n";
function runUivUpload(string $fileContent, string $savename, string $endpoint = '/api/uivision_upload.php'): string {
    resetRequest();
    $tmp = tempnam(sys_get_temp_dir(), 'uivtest');
    file_put_contents($tmp, $fileContent);
    $_FILES = ['uploadedFile' => ['name' => $savename, 'type' => 'text/plain', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)]];
    $_POST = ['savename' => $savename, 'csrf_token' => 'uivision-key-1'];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $out = runApiEndpoint(dirname(__DIR__) . $endpoint);
    // temp file may have been moved, cleanup if still exists
    if (file_exists($tmp)) @unlink($tmp);
    return $out;
}
$validJson = json_encode(["post_uuid"=>"UIVTEST001","title"=>["text"=>["UIV Test"]],"pubdomain"=>["example.com"],"lang"=>"en","topic"=>"kw","content"=>["html"=>["<p>hi</p>"]]]);
$out = runUivUpload("https://example.com|Test Topic|".$validJson, "UIVTEST001.txt");
test('uivision_upload valid JSON saves', strpos($out, 'File successfully uploaded') !== false, $out);
test('uivision_upload seodata json exists', file_exists($GLOBALS['dataDir'] . '/seodata/json/UIVTEST001.json'), $GLOBALS['dataDir'] . '/seodata/json/UIVTEST001.json');
test('uivision_upload aigc_status exists', file_exists($GLOBALS['dataDir'] . '/seodata/aigc_status.json'), '');
if (file_exists($GLOBALS['dataDir'] . '/seodata/aigc_status.json')) {
    $aigc = json_decode((string)file_get_contents($GLOBALS['dataDir'] . '/seodata/aigc_status.json'), true);
    $found = false; foreach ((array)$aigc as $row) if (($row['ctx_id'] ?? '') === 'UIVTEST001') $found = true;
    test('uivision_upload aigc_status contains ctx_id', $found, json_encode($aigc));
}
$out = runUivUpload("https://example.com|Topic|workflowerror", "UIVTEST002.txt");
test('uivision_upload workflowerror still uploads file', strpos($out, 'File successfully uploaded') !== false, $out);
test('uivision_upload workflowerror no seodata', !file_exists($GLOBALS['dataDir'] . '/seodata/json/UIVTEST002.json'), '');

$out = runUivUpload("https://example.com|Topic|{invalid json", "UIVTEST003.txt");
test('uivision_upload invalid JSON still uploads', strpos($out, 'File successfully uploaded') !== false, $out);
test('uivision_upload invalid JSON no seodata', !file_exists($GLOBALS['dataDir'] . '/seodata/json/UIVTEST003.json'), '');

$out = runUivUpload("https://example.com|Topic|".json_encode(["title"=>["text"=>["No UUID"]]]), "UIVTEST004.txt");
test('uivision_upload missing post_uuid no seodata', !file_exists($GLOBALS['dataDir'] . '/seodata/json/UIVTEST004.json'), $out);

$wrapped = json_encode([["post_uuid"=>"UIVTEST005","title"=>["text"=>["Wrapped"]],"pubdomain"=>["example.com"],"lang"=>"en"]]);
$out = runUivUpload("https://example.com|Topic|".$wrapped, "UIVTEST005.txt");
test('uivision_upload wrapped array saves', file_exists($GLOBALS['dataDir'] . '/seodata/json/UIVTEST005.json'), $out);

$out = runUivUpload($validJson, "UIVTEST006.txt");
test('uivision_upload pure JSON saves', file_exists($GLOBALS['dataDir'] . '/seodata/json/UIVTEST001.json'), $out);

// cleanup uploaded files
@unlink($GLOBALS['dataDir'] . '/seodata/json/UIVTEST001.json');
@unlink($GLOBALS['dataDir'] . '/seodata/json/UIVTEST005.json');
@unlink($GLOBALS['dataDir'] . '/seodata/json/UIVTEST006.json');
@unlink($GLOBALS['dataDir'] . '/uiaigcdatas/UIVTEST001.txt');
@unlink($GLOBALS['dataDir'] . '/uiaigcdatas/UIVTEST002.txt');
@unlink($GLOBALS['dataDir'] . '/uiaigcdatas/UIVTEST003.txt');
@unlink($GLOBALS['dataDir'] . '/uiaigcdatas/UIVTEST004.txt');
@unlink($GLOBALS['dataDir'] . '/uiaigcdatas/UIVTEST005.txt');
@unlink($GLOBALS['dataDir'] . '/uiaigcdatas/UIVTEST006.txt');

echo "== image_search (Google/Bing 图片关键词搜索) ==\n";
putenv('APP_API_CSRF_TOKENS=');
App\Config::reset();
App\Support\Security::reset();

$iszUrl = App\Services\ImageSearchService::buildUrl('cat & dog');
test('image_search buildUrl targets google images', strpos($iszUrl, 'https://www.google.com/search?') === 0 && strpos($iszUrl, '&tbm=isch') !== false, $iszUrl);
test('image_search buildUrl encodes keyword', strpos($iszUrl, 'q=cat+%26+dog') !== false, $iszUrl);
test('image_search buildUrl keeps filter params', strpos($iszUrl, 'tbs=isz:lt,islt:xga,iar:w,itp:,ift:,sur:,qdr:,ic:') !== false && strpos($iszUrl, '&safe=active') !== false && strpos($iszUrl, '&nfpr=1') !== false && strpos($iszUrl, '&filter=0') !== false, $iszUrl);

// 贴近真实的 Google 图片内联结果片段：https 条目 + http 条目(不捕获) + gstatic 缩略图(排除)
$iszFixture = '<html><body><script>AF_initDataCallback({key:"ds:1",data:[["https://images.cats.com/a.jpg",640,480],["http://cdn.dogs.org/b.png",300,200],["https://encrypted-tbn0.gstatic.com/images?q=tbn:x",100,100],["https://pics.animals.io/c.webp",800,600],["https://more.zoo.net/d.gif",50,50]]});</script></body></html>';
$iszParsed = App\Services\ImageSearchService::parseImageUrls($iszFixture, 20);
test('image_search parses per-entry https urls', count($iszParsed) === 3, json_encode($iszParsed));
test('image_search rewrites to i1 proxy', $iszParsed[0] === 'https://i1.wp.com/images.cats.com/a.jpg', $iszParsed[0] ?? '');
test('image_search drops http-only entries', implode(' ', $iszParsed) === 'https://i1.wp.com/images.cats.com/a.jpg https://i1.wp.com/pics.animals.io/c.webp https://i1.wp.com/more.zoo.net/d.gif', implode(' ', $iszParsed));
test('image_search excludes gstatic thumbnails', strpos(implode(' ', $iszParsed), 'gstatic') === false, implode(' ', $iszParsed));
test('image_search does not span entry boundaries', strpos($iszParsed[0], '","') === false && strpos($iszParsed[0], '",') === false, $iszParsed[0] ?? '');

// 真实 Google 内联数据会把 URL 做 JSON 转义（\/、\u0026、\u003d），必须先还原再改写代理，
// 否则返回的是带反斜杠的畸形地址，浏览器无法加载。
$iszEscapedFixture = '<script>data:[["https:\/\/images.cats.com\/e.jpg?w=640\u0026h=480\u003d1",640,480],["https:\/\/pics.animals.io\/f.png",100,100]]</script>';
$iszEscaped = App\Services\ImageSearchService::parseImageUrls($iszEscapedFixture, 20);
test('image_search decodes json-escaped google urls', $iszEscaped === ['https://i1.wp.com/images.cats.com/e.jpg?w=640&h=480=1', 'https://i1.wp.com/pics.animals.io/f.png'], json_encode($iszEscaped));

// 端到端：转义 fixture 经接口返回的也必须是可用的（无反斜杠）地址
$GLOBALS['__imageSearchFixtureHtml'] = $iszEscapedFixture;
resetRequest();
$_GET = ['q' => 'cat', 'limit' => 20, 'validate' => '0'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/image_search.php');
$iszEscJson = json_decode($out, true);
test('image_search endpoint returns decoded escaped urls', ($iszEscJson['images'][0] ?? '') === 'https://i1.wp.com/images.cats.com/e.jpg?w=640&h=480=1', $out);
unset($GLOBALS['__imageSearchFixtureHtml']);

$iszMany = '<script>data:[' . implode(',', array_map(function ($i) {
    return '["https://host' . $i . '.example.com/img' . $i . '.jpg",' . (100 + $i) . ',' . (200 + $i) . ']';
}, range(1, 25))) . ']</script>';
test('image_search respects default 20 limit', count(App\Services\ImageSearchService::parseImageUrls($iszMany)) === 20, '');
test('image_search respects custom limit', count(App\Services\ImageSearchService::parseImageUrls($iszMany, 5)) === 5, '');
test('image_search empty html returns empty', App\Services\ImageSearchService::parseImageUrls('', 20) === [], '');

// 端到端：fixture 注入后走 api/image_search.php
$GLOBALS['__imageSearchFixtureHtml'] = $iszFixture;
resetRequest();
$_GET = ['q' => 'cat', 'limit' => 20];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/image_search.php');
$iszJson = json_decode($out, true);
test('image_search endpoint returns ok json', is_array($iszJson) && ($iszJson['ok'] ?? false) === true, $out);
test('image_search endpoint uses google engine', ($iszJson['engine'] ?? '') === 'google', $out);
test('image_search endpoint echoes keyword', ($iszJson['keyword'] ?? '') === 'cat', $out);
test('image_search endpoint count matches images', (int)($iszJson['count'] ?? 0) === 3 && count($iszJson['images'] ?? []) === 3, $out);
test('image_search endpoint images are proxied urls', ($iszJson['images'][0] ?? '') === 'https://i1.wp.com/images.cats.com/a.jpg', $out);
test('image_search endpoint exposes source url', strpos($iszJson['source'] ?? '', 'tbm=isch') !== false && strpos($iszJson['source'] ?? '', 'q=cat') !== false, $out);

resetRequest();
$_GET = ['keyword' => 'dog', 'csrf_token' => ''];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/image_search.php');
$iszJson = json_decode($out, true);
test('image_search accepts keyword alias', ($iszJson['ok'] ?? false) === true && ($iszJson['keyword'] ?? '') === 'dog', $out);

resetRequest();
$_GET = [];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/image_search.php');
test('image_search missing q returns error', strpos($out, 'error') !== false || strpos($out, 'q (or keyword) parameter required') !== false, $out);

// 数组形态参数不能让 PHP 警告混进 JSON 响应体
resetRequest();
$_GET = ['q' => ['cat']];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/image_search.php');
$iszArrJson = json_decode($out, true);
test('image_search array q stays valid json', is_array($iszArrJson) && ($iszArrJson['ok'] ?? true) === false && strpos($out, 'Array to string') === false, $out);

// 非法 UTF-8 关键词不能让 json_encode 失败并输出空响应体
$GLOBALS['__imageSearchFixtureHtml'] = $iszFixture;
resetRequest();
$_GET = ['q' => "\xFF", 'limit' => 5];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/image_search.php');
$iszUtfJson = json_decode($out, true);
test('image_search invalid utf8 keyword returns json', is_array($iszUtfJson) && ($iszUtfJson['ok'] ?? false) === true && $out !== '', $out);
unset($GLOBALS['__imageSearchFixtureHtml']);

resetRequest();
$_GET = ['q' => 'cat'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$out = runApiEndpoint(dirname(__DIR__) . '/api/image_search.php');
test('image_search rejects non GET', strpos($out, 'method not allowed') !== false, $out);

// --- Bing 兜底引擎：真实图片地址解析 ---
$bingUrl = App\Services\ImageSearchService::buildBingUrl('cat & dog');
test('image_search buildBingUrl targets bing images', strpos($bingUrl, 'https://www.bing.com/images/search?q=cat+%26+dog') === 0, $bingUrl);

// 贴近真实的 Bing 结果片段：iusc 锚点 m="{...murl...}"（HTML 实体编码 JSON）
$bingFixture = '<html><body>'
    . '<a class="iusc" m="{&quot;purl&quot;:&quot;https://a.example/&quot;,&quot;murl&quot;:&quot;https://img.example.com/cat1.jpg&quot;,&quot;turl&quot;:&quot;https://t.example.com/t1.jpg&quot;}"></a>'
    . '<a class="iusc" m="{&quot;murl&quot;:&quot;https://img.example.com/cat2.png&quot;}"></a>'
    . '<a class="iusc" m="{&quot;murl&quot;:&quot;https://img.example.com/cat3.webp&quot;}"></a>'
    . '<a class="iusc" m="{&quot;murl&quot;:&quot;https://img.example.com/cat2.png&quot;}"></a>'
    . '</body></html>';
$bingParsed = App\Services\ImageSearchService::parseBingImageUrls($bingFixture, 20);
test('image_search bing extracts murl urls', count($bingParsed) === 3, json_encode($bingParsed));
test('image_search bing keeps real image urls', $bingParsed[0] === 'https://img.example.com/cat1.jpg', $bingParsed[0] ?? '');
test('image_search bing dedupes urls', count(array_unique($bingParsed)) === 3, json_encode($bingParsed));
test('image_search bing respects limit', count(App\Services\ImageSearchService::parseBingImageUrls($bingFixture, 2)) === 2, '');
// 回退：无 iusc 锚点时用 entity 正则
$bingEntityOnly = '<div data-x="{&quot;murl&quot;:&quot;https://only.example.com/x.jpg&quot;}"></div>';
test('image_search bing entity fallback', App\Services\ImageSearchService::parseBingImageUrls($bingEntityOnly, 20) === ['https://only.example.com/x.jpg'], json_encode(App\Services\ImageSearchService::parseBingImageUrls($bingEntityOnly, 20)));
// 回退路径不能把带查询串的 murl 在 & 处截断（旧正则 [^&]+ 的 bug）
$bingEntityAmp = '<div data-x="{&quot;murl&quot;:&quot;https://only.example.com/x.jpg?a=1&amp;b=2&quot;}"></div>';
test('image_search bing entity fallback keeps query string', App\Services\ImageSearchService::parseBingImageUrls($bingEntityAmp, 20) === ['https://only.example.com/x.jpg?a=1&b=2'], json_encode(App\Services\ImageSearchService::parseBingImageUrls($bingEntityAmp, 20)));
test('image_search bing empty html returns empty', App\Services\ImageSearchService::parseBingImageUrls('', 20) === [], '');

// 端到端兜底：Google fixture 为 Bing 页 → Google 解析 0 条 → 自动回退 Bing 拿到真实图片
$GLOBALS['__imageSearchFixtureHtml'] = $bingFixture;
resetRequest();
$_GET = ['q' => 'cat', 'limit' => 20];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/image_search.php');
$iszJson = json_decode($out, true);
test('image_search falls back to bing when google empty', ($iszJson['ok'] ?? false) === true && ($iszJson['engine'] ?? '') === 'bing', $out);
test('image_search bing fallback returns real images', (int)($iszJson['count'] ?? 0) === 3 && ($iszJson['images'][0] ?? '') === 'https://img.example.com/cat1.jpg', $out);
test('image_search bing source url exposed', strpos($iszJson['source'] ?? '', 'bing.com/images/search') !== false, $out);
unset($GLOBALS['__imageSearchFixtureHtml']);

// --- 仅 Google / Bing：其他来源（如百度/360 JSON）必须视为无图 ---
test('image_search buildSourceUrl maps bing/google', App\Services\ImageSearchService::buildSourceUrl('bing', 'cat') === App\Services\ImageSearchService::buildBingUrl('cat')
    && App\Services\ImageSearchService::buildSourceUrl('none', 'cat') === App\Services\ImageSearchService::buildUrl('cat'), '');

$baiduJson = '{"data":[{"middleURL":"https:\/\/img2.baidu.com\/it\/u=1&fm=253"},{"thumbURL":"https:\/\/img2.baidu.com\/it\/u=2"},{"hoverURL":"https:\/\/img2.baidu.com\/it\/u=3"}]}';
$GLOBALS['__imageSearchFixtureHtml'] = $baiduJson;
resetRequest();
$_GET = ['q' => '钱包', 'limit' => 20, 'validate' => '0'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/image_search.php');
$iszNoneJson = json_decode($out, true);
test('image_search ignores non google/bing sources', ($iszNoneJson['engine'] ?? '') === 'none' && (int)($iszNoneJson['count'] ?? -1) === 0 && ($iszNoneJson['images'] ?? null) === [], $out);
test('image_search empty result exposes google source', strpos($iszNoneJson['source'] ?? '', 'google.com/search') !== false, $out);
unset($GLOBALS['__imageSearchFixtureHtml']);

// --- 代理优先 + 直连兜底：响应 via 字段标明实际网络路线 ---
App\Services\ImageSearchService::setProxy('127.0.0.1:7890');
$GLOBALS['__imageSearchFixtureHtml'] = $bingFixture;
resetRequest();
$_GET = ['q' => 'cat', 'limit' => 5, 'validate' => '0'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/image_search.php');
$iszViaProxy = json_decode($out, true);
test('image_search uses proxy route when configured', ($iszViaProxy['via'] ?? '') === 'proxy' && ($iszViaProxy['engine'] ?? '') === 'bing', $out);

App\Services\ImageSearchService::setProxy('');
resetRequest();
$_GET = ['q' => 'cat', 'limit' => 5, 'validate' => '0'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/image_search.php');
$iszViaDirect = json_decode($out, true);
test('image_search uses direct route when proxy disabled', ($iszViaDirect['via'] ?? '') === 'direct' && ($iszViaDirect['engine'] ?? '') === 'bing', $out);
unset($GLOBALS['__imageSearchFixtureHtml']);
App\Services\ImageSearchService::setProxy(null);

putenv('APP_API_CSRF_TOKENS=iszkey-1');
App\Config::reset();
App\Support\Security::reset();
resetRequest();
$_GET = ['q' => 'cat'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/image_search.php');
test('image_search forbidden without api token', strpos($out, 'forbidden') !== false, $out);
putenv('APP_API_CSRF_TOKENS=');
App\Config::reset();
App\Support\Security::reset();

// --- 代理支持（自动检测本机环境变量，与 archive.php 一致） ---
$proxyEnvNames = ['APP_IMAGE_SEARCH_PROXY', 'WAYBACK_PROXY', 'APP_WAYBACK_PROXY', 'HTTPS_PROXY', 'https_proxy', 'HTTP_PROXY', 'http_proxy', 'ALL_PROXY', 'all_proxy'];
$proxyEnvBackup = [];
foreach ($proxyEnvNames as $name) {
    $proxyEnvBackup[$name] = getenv($name);
    putenv($name);
}
App\Services\ImageSearchService::setProxy(null);

App\Services\ImageSearchService::setProxy('127.0.0.1:7890');
test('image_search setProxy overrides', App\Services\ImageSearchService::proxy() === '127.0.0.1:7890', App\Services\ImageSearchService::proxy());
App\Services\ImageSearchService::setProxy(null);
test('image_search proxy empty when no env', App\Services\ImageSearchService::proxy() === '', App\Services\ImageSearchService::proxy());

putenv('APP_IMAGE_SEARCH_PROXY=10.0.0.2:8080');
test('image_search proxy reads dedicated env', App\Services\ImageSearchService::proxy() === '10.0.0.2:8080', App\Services\ImageSearchService::proxy());
putenv('APP_IMAGE_SEARCH_PROXY');

putenv('HTTPS_PROXY=http://127.0.0.1:7890');
test('image_search proxy reads archive-style env', App\Services\ImageSearchService::proxy() === 'http://127.0.0.1:7890', App\Services\ImageSearchService::proxy());
putenv('HTTPS_PROXY');

putenv('WAYBACK_PROXY=socks5h://127.0.0.1:7890');
putenv('HTTPS_PROXY=http://127.0.0.1:7891');
test('image_search archive env priority', App\Services\ImageSearchService::proxy() === 'socks5h://127.0.0.1:7890', App\Services\ImageSearchService::proxy());
putenv('WAYBACK_PROXY');
putenv('HTTPS_PROXY');

App\Services\ImageSearchService::setProxy('');
test('image_search empty setProxy disables auto detection', App\Services\ImageSearchService::proxy() === '', App\Services\ImageSearchService::proxy());
App\Services\ImageSearchService::setProxy(null);

// 恢复本机环境变量，避免影响后续实网用例
foreach ($proxyEnvBackup as $name => $value) {
    if ($value !== false && $value !== '') {
        putenv($name . '=' . $value);
    }
}

// --- 可访问性 / 图片类型 / 版权过滤 ---
test('image_search flags shutterstock as copyright restricted', App\Services\ImageSearchService::isCopyrightRestricted('https://www.shutterstock.com/image-photo/cat-123.jpg') === true, '');
test('image_search flags gettyimages subdomain restricted', App\Services\ImageSearchService::isCopyrightRestricted('https://media.gettyimages.com/id/1/photo.jpg') === true, '');
test('image_search allows normal cdn host', App\Services\ImageSearchService::isCopyrightRestricted('https://dinoanimals.com/wp-content/uploads/cat.jpg') === false, '');
test('image_search isImageType accepts image content type', App\Services\ImageSearchService::isImageType('image/jpeg', 'https://x.com/a') === true, '');
test('image_search isImageType rejects html content type', App\Services\ImageSearchService::isImageType('text/html', 'https://x.com/a.jpg') === false, '');
test('image_search isImageType falls back to extension when no type', App\Services\ImageSearchService::isImageType('', 'https://x.com/a.webp') === true && App\Services\ImageSearchService::isImageType('', 'https://x.com/a.txt') === false, '');

$iszValidateStub = [
    'https://good.example.com/a.jpg' => ['ok' => true, 'type' => 'image/jpeg'],
    'https://www.shutterstock.com/image-photo/x.jpg' => ['ok' => true, 'type' => 'image/jpeg'],
    'https://bad.example.com/page.html' => ['ok' => true, 'type' => 'text/html'],
    'https://down.example.com/b.png' => ['ok' => false, 'type' => ''],
    'https://good2.example.com/c.webp' => ['ok' => true, 'type' => 'image/webp'],
];
$iszValidateUrls = array_keys($iszValidateStub);
$GLOBALS['__imageSearchValidateStub'] = $iszValidateStub;
$iszVal = App\Services\ImageSearchService::validate($iszValidateUrls, 20);
test('image_search validate checks all candidates', $iszVal['checked'] === 5, json_encode($iszVal));
test('image_search validate keeps accessible images only', $iszVal['images'] === ['https://good.example.com/a.jpg', 'https://good2.example.com/c.webp'], json_encode($iszVal['images']));
test('image_search validate drops copyright restricted', !in_array('https://www.shutterstock.com/image-photo/x.jpg', $iszVal['images'], true), '');
test('image_search validate drops non-image content type', !in_array('https://bad.example.com/page.html', $iszVal['images'], true), '');
test('image_search validate drops inaccessible', !in_array('https://down.example.com/b.png', $iszVal['images'], true), '');
test('image_search validate respects limit', count(App\Services\ImageSearchService::validate($iszValidateUrls, 1)['images']) === 1, '');

// 端到端：注入 Google fixture + 校验 stub，返回经版权/类型过滤后的地址
// 注意：Google 解析会把地址改写为 i1.wp.com 代理，stub 需按改写后的地址键入
$GLOBALS['__imageSearchFixtureHtml'] = '<script>data:[["https://good.example.com/a.jpg",640,480],["https://www.shutterstock.com/s/x.jpg",300,200],["https://page.example.com/p.html",800,600]]</script>';
$GLOBALS['__imageSearchValidateStub'] = [
    'https://i1.wp.com/good.example.com/a.jpg' => ['ok' => true, 'type' => 'image/jpeg'],
    'https://i1.wp.com/www.shutterstock.com/s/x.jpg' => ['ok' => true, 'type' => 'image/jpeg'],
    'https://i1.wp.com/page.example.com/p.html' => ['ok' => true, 'type' => 'text/html'],
];
resetRequest();
$_GET = ['q' => 'cat', 'limit' => 20];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/image_search.php');
$iszValJson = json_decode($out, true);
test('image_search endpoint validates and filters', ($iszValJson['validated'] ?? false) === true && (int)($iszValJson['checked'] ?? 0) === 3 && ($iszValJson['images'] ?? []) === ['https://i1.wp.com/good.example.com/a.jpg'], $out);
unset($GLOBALS['__imageSearchFixtureHtml']);
unset($GLOBALS['__imageSearchValidateStub']);

// validate=0 跳过校验：返回解析到的原始地址（含非图片/版权受限），validated=false
$GLOBALS['__imageSearchFixtureHtml'] = '<script>data:[["https://good.example.com/a.jpg",640,480],["https://www.shutterstock.com/s/x.jpg",300,200]]</script>';
resetRequest();
$_GET = ['q' => 'cat', 'limit' => 20, 'validate' => '0'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$out = runApiEndpoint(dirname(__DIR__) . '/api/image_search.php');
$iszNoVal = json_decode($out, true);
test('image_search validate=0 skips validation', ($iszNoVal['validated'] ?? true) === false && (int)($iszNoVal['count'] ?? 0) === 2, $out);
unset($GLOBALS['__imageSearchFixtureHtml']);

// --- 实网验证：经代理 127.0.0.1:7890 搜索，必须返回真实图片地址 ---
$liveProxy = getenv('APP_IMAGE_SEARCH_PROXY') ?: '127.0.0.1:7890';
App\Services\ImageSearchService::setProxy($liveProxy);
resetRequest();
$liveMeta = App\Services\ImageSearchService::searchWithMeta('cat', 20);
$liveImages = $liveMeta['images'];
if (count($liveImages) > 0) {
    test('image_search live returns real images via proxy', count($liveImages) > 0 && preg_match('#^https?://#', $liveImages[0]) === 1, json_encode(array_slice($liveImages, 0, 3)));
    test('image_search live engine is google or bing', in_array($liveMeta['engine'], ['google', 'bing'], true), $liveMeta['engine']);
    // 端到端实网（走接口）
    resetRequest();
    $_GET = ['q' => 'cat', 'limit' => 10];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $out = runApiEndpoint(dirname(__DIR__) . '/api/image_search.php');
    $liveJson = json_decode($out, true);
    test('image_search live endpoint returns images', ($liveJson['ok'] ?? false) === true && (int)($liveJson['count'] ?? 0) > 0 && in_array($liveJson['engine'] ?? '', ['google', 'bing'], true), substr($out, 0, 300));
    // 实网可访问性校验：HEAD/Range GET 探测，须返回可外链的图片地址
    $liveVal = App\Services\ImageSearchService::validate($liveImages, 10);
    test('image_search live validate finds accessible images', $liveVal['checked'] > 0 && count($liveVal['images']) > 0 && preg_match('#^https?://#', $liveVal['images'][0]) === 1, json_encode($liveVal));
    // 实网端到端默认开启校验：返回地址须为已校验的图片
    resetRequest();
    $_GET = ['q' => 'cat', 'limit' => 10];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $out = runApiEndpoint(dirname(__DIR__) . '/api/image_search.php');
    $liveValJson = json_decode($out, true);
    test('image_search live endpoint validates by default', ($liveValJson['validated'] ?? false) === true && (int)($liveValJson['count'] ?? 0) > 0 && (int)($liveValJson['checked'] ?? 0) >= (int)($liveValJson['count'] ?? -1), substr($out, 0, 300));
} else {
    echo "SKIP: 实网经代理 {$liveProxy} 未取到结果（代理/网络不可用），解析与兜底逻辑已由 fixture 测试覆盖\n";
}
App\Services\ImageSearchService::setProxy(null);

echo "== publish_edit JSON merge (only form fields) ==\n";
putenv('APP_API_CSRF_TOKENS=');
putenv('APP_AUTH_USER');
putenv('APP_AUTH_PASSWORD');
putenv('APP_AUTH_SECRET');
App\Config::reset();
App\Support\Security::reset();

$mergeId = '1700000000MERGE01';
$mergeDir = $dataDir . '/seodata/json';
if (!is_dir($mergeDir)) {
    @mkdir($mergeDir, 0755, true);
}
$mergeFile = $mergeDir . '/' . $mergeId . '.json';
file_put_contents($mergeFile, json_encode([[
    'post_uuid' => $mergeId,
    'url' => 'https://example.com/original.html',
    'title' => ['text' => ['Old Title'], 'extra' => 'keep-title-extra'],
    'topic' => 'Old Topic',
    'savename' => ['text' => ['old-slug']],
    'slug' => ['text' => ['old-slug']],
    'content' => ['html' => ['<p>old</p>'], 'oldhtml' => 'keep-me'],
    'description' => ['text' => ['old description']],
    'keywords' => ['text' => ['k1']],
    'tags' => ['text' => ['t1']],
    'createAt' => ['text' => [1600000000]],
    'lang' => 'en',
    'pubdir' => 'article',
    'series' => 'news',
    'globalpublish' => 'no',
    'pubdomain' => ['oldpoker.com'],
    'translate_to_langs' => ['fr'],
    'upload_site' => 'https://custom.example.com',
    'custom_key' => ['nested' => 'untouched'],
    'aigc' => ['score' => 99],
]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

$html = runRequest(['eid' => $mergeId], [], 'GET', [], '/publish_edit.php');
preg_match('/id="post_slug"[^>]*value="([^"]*)"/', $html, $sm);
test('publish_edit form prefills slug field', isset($sm[1]) && $sm[1] === 'old-slug', isset($sm[1]) ? $sm[1] : 'no match');
test('publish_edit form prefills title from json', strpos($html, 'value="Old Title"') !== false, substr($html, 0, 200));

$mergePost = [
    'post_uuid' => $mergeId,
    'post_url' => 'https://example.com/changed.html',
    'post_title' => 'New Title',
    'post_static_thumbnail' => 'https://img.example.com/new.jpg',
    'post_iframesrc' => 'https://img.example.com/new.gif',
    'post_tag' => 'poker,new',
    'post_keyword' => 'new keyword',
    'post_description' => 'New description',
    'post_ckeditor_contents' => '<p>new body</p>',
    'post_lang' => 'zh',
    'post_series' => 'news',
    'post_pubdir' => 'article',
    'post_slug' => 'new-slug',
    'post_pubdomain' => ['newpoker.com'],
    'post_globalpublish' => 'yes',
    'post_translate_to_langs' => ['de'],
    'csrf_token' => 'x',
    'setupNum' => 'ckeditorFormated',
];
$html = runRequest(['eid' => $mergeId], $mergePost, 'POST', [], '/publish_edit.php');
test('publish_edit update renders confirm', strpos($html, 'seodata 已同步') !== false, substr($html, 0, 200));
$raw = json_decode((string)file_get_contents($mergeFile), true);
$merged = is_array($raw) && isset($raw[0]) && is_array($raw[0]) ? $raw[0] : $raw;
test('publish_edit keeps wrapped array format', is_array($raw) && isset($raw[0]) && ($merged['post_uuid'] ?? '') === $mergeId, substr((string)file_get_contents($mergeFile), 0, 120));
test('publish_edit keeps custom keys untouched', ($merged['custom_key']['nested'] ?? '') === 'untouched' && ($merged['aigc']['score'] ?? null) === 99, json_encode($merged['custom_key'] ?? null));
test('publish_edit keeps content sibling keys', ($merged['content']['oldhtml'] ?? '') === 'keep-me', json_encode($merged['content'] ?? null));
test('publish_edit keeps title sibling keys', ($merged['title']['extra'] ?? '') === 'keep-title-extra', json_encode($merged['title'] ?? null));
test('publish_edit keeps createAt original', (int)($merged['createAt']['text'][0] ?? 0) === 1600000000, json_encode($merged['createAt'] ?? null));
test('publish_edit keeps upload_site original', ($merged['upload_site'] ?? '') === 'https://custom.example.com', (string)($merged['upload_site'] ?? ''));
test('publish_edit replaces title text without append', ($merged['title']['text'] ?? null) === ['New Title'], json_encode($merged['title']['text'] ?? null));
test('publish_edit replaces content html without append', ($merged['content']['html'] ?? null) === ['<p>new body</p>'], json_encode($merged['content']['html'] ?? null));
test('publish_edit writes slug only leaves savename untouched', ($merged['slug']['text'][0] ?? '') === 'new-slug' && ($merged['savename']['text'][0] ?? '') === 'old-slug', json_encode($merged['slug'] ?? null));
test('publish_edit writes adjusted lang + pubdomain', ($merged['lang'] ?? '') === 'zh' && ($merged['pubdomain'] ?? null) === ['newpoker.com'] && ($merged['globalpublish'] ?? '') === 'yes', json_encode($merged['pubdomain'] ?? null));
test('publish_edit bumps update_date', !empty($merged['update_date']), (string)($merged['update_date'] ?? ''));

// slug 与 savename 不一致且字段未改动时，slug 保持原值
$mergeId2 = '1700000000MERGE02';
$mergeFile2 = $mergeDir . '/' . $mergeId2 . '.json';
file_put_contents($mergeFile2, json_encode([[
    'post_uuid' => $mergeId2,
    'url' => 'https://example.com/two.html',
    'title' => ['text' => ['Two']],
    'savename' => ['text' => ['other-name']],
    'slug' => ['text' => ['keep-slug']],
    'createAt' => ['text' => [1700000001]],
]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
$html = runRequest(['eid' => $mergeId2], [], 'GET', [], '/publish_edit.php');
preg_match('/id="post_slug"[^>]*value="([^"]*)"/', $html, $sm2);
test('publish_edit shows diverged slug value', isset($sm2[1]) && $sm2[1] === 'keep-slug', isset($sm2[1]) ? $sm2[1] : 'no match');
$post2 = $mergePost;
$post2['post_uuid'] = $mergeId2;
$post2['post_title'] = 'Two Edited';
$post2['post_slug'] = 'keep-slug';
$post2['post_url'] = 'https://example.com/two.html';
$post2['post_lang'] = 'en';
$post2['post_globalpublish'] = 'no';
$post2['post_pubdomain'] = ['oldpoker.com'];
$post2['post_translate_to_langs'] = ['fr'];
$post2['post_static_thumbnail'] = '';
$post2['post_iframesrc'] = '';
$post2['post_description'] = 'Two description';
$post2['post_ckeditor_contents'] = '<p>two</p>';
$post2['post_tag'] = 't1';
$post2['post_keyword'] = 'k1';
$post2['post_series'] = 'news';
$post2['post_pubdir'] = 'article';
runRequest(['eid' => $mergeId2], $post2, 'POST', [], '/publish_edit.php');
$raw2 = json_decode((string)file_get_contents($mergeFile2), true);
$merged2 = is_array($raw2) && isset($raw2[0]) && is_array($raw2[0]) ? $raw2[0] : $raw2;
test('publish_edit keeps untouched slug value', ($merged2['slug']['text'][0] ?? '') === 'keep-slug', json_encode($merged2['slug'] ?? null));
test('publish_edit keeps untouched savename value', ($merged2['savename']['text'][0] ?? '') === 'other-name', json_encode($merged2['savename'] ?? null));
test('publish_edit edits title while slug untouched', ($merged2['title']['text'][0] ?? '') === 'Two Edited' && ($merged2['createAt']['text'][0] ?? 0) == 1700000001, json_encode($merged2['title'] ?? null));

// 改动链接名称时仅 slug 更新，savename 保持不动
$post3 = $post2;
$post3['post_slug'] = 'renamed-slug';
runRequest(['eid' => $mergeId2], $post3, 'POST', [], '/publish_edit.php');
$raw2 = json_decode((string)file_get_contents($mergeFile2), true);
$merged2 = is_array($raw2) && isset($raw2[0]) && is_array($raw2[0]) ? $raw2[0] : $raw2;
test('publish_edit updates slug only keeps savename untouched', ($merged2['slug']['text'][0] ?? '') === 'renamed-slug' && ($merged2['savename']['text'][0] ?? '') === 'other-name', json_encode($merged2['slug'] ?? null));
// 仅剩 savename 没有 slug 的 JSON，回填 slug
$mergeId3 = '1700000000MERGE03';
$mergeFile3 = $mergeDir . '/' . $mergeId3 . '.json';
file_put_contents($mergeFile3, json_encode([['post_uuid' => $mergeId3, 'url' => 'https://example.com/three.html', 'title' => ['text' => ['Three']], 'slug' => ['text' => ['three-slug']]]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
$html = runRequest(['eid' => $mergeId3], [], 'GET', [], '/publish_edit.php');
preg_match('/id="post_slug"[^>]*value="([^"]*)"/', $html, $sm3);
test('publish_edit binds slug field directly', isset($sm3[1]) && $sm3[1] === 'three-slug', isset($sm3[1]) ? $sm3[1] : 'no match');
$post4 = $post2;
$post4['post_uuid'] = $mergeId3;
$post4['post_title'] = 'Three';
$post4['post_slug'] = 'three-slug';
$post4['post_url'] = 'https://example.com/three.html';
runRequest(['eid' => $mergeId3], $post4, 'POST', [], '/publish_edit.php');
$raw3 = json_decode((string)file_get_contents($mergeFile3), true);
$merged3 = is_array($raw3) && isset($raw3[0]) && is_array($raw3[0]) ? $raw3[0] : $raw3;
test('publish_edit leaves savename absent slug preserved', ($merged3['savename'] ?? null) === null && ($merged3['slug']['text'][0] ?? '') === 'three-slug', json_encode($merged3['savename'] ?? null));

@unlink($mergeFile);
@unlink($mergeFile2);
@unlink($mergeFile3);

echo "== publish_edit 字符串格式 text（value 不得只剩首字符 / 保存保格式） ==\n";
$strId = '1700000000STRFMT1';
$strFile = $mergeDir . '/' . $strId . '.json';
file_put_contents($strFile, json_encode([[
    'post_uuid' => $strId,
    'url' => 'https://example.com/strfmt.html',
    'title' => ['text' => 'Casino Guide Title'],
    'topic' => 'Casino Topic',
    'savename' => ['text' => 'casino-guide'],
    'slug' => ['text' => 'casino-guide'],
    'description' => ['text' => 'Full description text'],
    'static_thumbnail' => ['text' => 'https://img.example.com/a.jpg'],
    'content' => ['html' => '<p>string body</p>', 'oldhtml' => 'keep-str'],
    'keywords' => ['text' => 'kw1,kw2'],
    'tags' => ['text' => 't1'],
    'iframesrc' => ['text' => 'https://i.example.com/a.gif'],
    'createAt' => ['text' => [1600000099]],
    'lang' => 'en',
    'pubdir' => 'article',
    'series' => 'news',
    'globalpublish' => 'no',
    'pubdomain' => ['strfmt.example.com'],
    'translate_to_langs' => ['fr'],
]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
$html = runRequest(['eid' => $strId], [], 'GET', [], '/publish_edit.php');
preg_match('/id="post_slug"[^>]*value="([^"]*)"/', $html, $sm4);
test('string text slug prefills full value not first char', isset($sm4[1]) && $sm4[1] === 'casino-guide', isset($sm4[1]) ? $sm4[1] : 'no match');
test('string text title prefills full value', strpos($html, 'value="Casino Guide Title"') !== false, '');
test('string text description prefills full value', strpos($html, 'value="Full description text"') !== false, '');
test('string text keywords prefills full list', strpos($html, 'value="kw1,kw2"') !== false, '');
test('string text thumbnail prefills full value', strpos($html, 'value="https://img.example.com/a.jpg"') !== false, '');
test('string text content prefills full html', strpos($html, '&lt;p&gt;string body&lt;/p&gt;') !== false, '');

$strPost = [
    'post_uuid' => $strId,
    'post_url' => 'https://example.com/strfmt.html',
    'post_title' => 'Casino Guide Title',
    'post_static_thumbnail' => 'https://img.example.com/a.jpg',
    'post_iframesrc' => 'https://i.example.com/a.gif',
    'post_tag' => 't1',
    'post_keyword' => 'kw1,kw2',
    'post_description' => 'Full description text',
    'post_ckeditor_contents' => '<p>string body</p>',
    'post_lang' => 'en',
    'post_series' => 'news',
    'post_pubdir' => 'article',
    'post_slug' => 'casino-guide',
    'post_pubdomain' => ['strfmt.example.com'],
    'post_globalpublish' => 'no',
    'post_translate_to_langs' => ['fr'],
    'csrf_token' => 'x',
    'setupNum' => 'ckeditorFormated',
];
runRequest(['eid' => $strId], $strPost, 'POST', [], '/publish_edit.php');
$rawS = json_decode((string)file_get_contents($strFile), true);
$mS = is_array($rawS) && isset($rawS[0]) && is_array($rawS[0]) ? $rawS[0] : $rawS;
test('save keeps savename text string format', ($mS['savename']['text'] ?? null) === 'casino-guide', json_encode($mS['savename'] ?? null));
test('save keeps slug text string format', ($mS['slug']['text'] ?? null) === 'casino-guide', json_encode($mS['slug'] ?? null));
test('save keeps title text string format', ($mS['title']['text'] ?? null) === 'Casino Guide Title', json_encode($mS['title']['text'] ?? null));
test('save keeps description text string format', ($mS['description']['text'] ?? null) === 'Full description text', json_encode($mS['description']['text'] ?? null));
test('save keeps keywords text string format', ($mS['keywords']['text'] ?? null) === 'kw1,kw2', json_encode($mS['keywords']['text'] ?? null));
test('save keeps content html string format with siblings', ($mS['content']['html'] ?? null) === '<p>string body</p>' && ($mS['content']['oldhtml'] ?? '') === 'keep-str', json_encode($mS['content'] ?? null));
$strRow = db("SELECT title, savename, keyword, tags, content FROM article WHERE ctx_id = '$strId'");
test('article row keeps full string values', count($strRow) === 1 && $strRow[0]['title'] === 'Casino Guide Title' && $strRow[0]['savename'] === 'casino-guide' && $strRow[0]['keyword'] === 'kw1,kw2' && $strRow[0]['tags'] === 't1' && $strRow[0]['content'] === '<p>string body</p>', json_encode($strRow[0] ?? null));
$strAigc = db("SELECT keyword FROM aigc_status WHERE ctx_id = '$strId'");
test('aigc index keyword keeps full topic', count($strAigc) === 1 && $strAigc[0]['keyword'] === 'Casino Topic', json_encode($strAigc[0] ?? null));

// 改名后 slug 保持字符串格式，savename 不动（不得变成 ["value"] 数组）
$strPost2 = $strPost;
$strPost2['post_slug'] = 'renamed-guide';
runRequest(['eid' => $strId], $strPost2, 'POST', [], '/publish_edit.php');
$rawS = json_decode((string)file_get_contents($strFile), true);
$mS = is_array($rawS) && isset($rawS[0]) && is_array($rawS[0]) ? $rawS[0] : $rawS;
test('rename keeps slug string format savename untouched', ($mS['savename']['text'] ?? null) === 'casino-guide' && ($mS['slug']['text'] ?? null) === 'renamed-guide', json_encode([$mS['savename'] ?? null, $mS['slug'] ?? null]));

// savename 缺失、slug.text 为字符串时回填完整 slug（而非首字符）
$strId2 = '1700000000STRFMT2';
$strFile2 = $mergeDir . '/' . $strId2 . '.json';
file_put_contents($strFile2, json_encode([[
    'post_uuid' => $strId2,
    'url' => 'https://example.com/strfmt2.html',
    'title' => ['text' => ['Str Two']],
    'slug' => ['text' => 'slug-string-name'],
    'createAt' => ['text' => [1600000098]],
]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
$html = runRequest(['eid' => $strId2], [], 'GET', [], '/publish_edit.php');
preg_match('/id="post_slug"[^>]*value="([^"]*)"/', $html, $sm5);
test('string text slug prefills full value directly', isset($sm5[1]) && $sm5[1] === 'slug-string-name', isset($sm5[1]) ? $sm5[1] : 'no match');

@unlink($strFile);
@unlink($strFile2);

echo "== publish_edit json_edit form ==\n";
putenv('APP_API_CSRF_TOKENS=');
App\Config::reset();
App\Support\Security::reset();

$formId = '1700000000FORM001';
if (!is_dir($mergeDir)) {
    @mkdir($mergeDir, 0755, true);
}
$formFile = $mergeDir . '/' . $formId . '.json';
file_put_contents($formFile, json_encode([[
    'post_uuid' => $formId,
    'url' => 'https://example.com/form.html',
    'title' => ['text' => ['Form Test']],
    'pubdir' => 'custom-dir-not-in-config',
    'savename' => ['text' => ['form-test']],
    'slug' => ['text' => ['form-test']],
    'pubdomain' => ['ghost.example.com'],
    'globalpublish' => 'yes',
    'translate_to_langs' => ['ja'],
    'createAt' => ['text' => [1700000002]],
]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

$html = runRequest(['eid' => $formId], [], 'GET', [], '/publish_edit.php');
test('publish_edit uses post_slug field with link-name label', strpos($html, 'id="post_slug"') !== false && strpos($html, 'name="post_slug"') !== false && strpos($html, '链接名称：') !== false && strpos($html, 'id="post_savename"') === false && strpos($html, '保存名称：') === false, substr($html, (int)strpos($html, 'post_slug') - 120, 240));
test('publish_edit hides globalpublish switch', strpos($html, 'id="post_globalpublish"') === false && strpos($html, 'id="autopublish"') === false, substr($html, 0, 200));
test('publish_edit hides autotranslate block', strpos($html, 'id="autotranslate"') === false && strpos($html, 'name="post_translate_to_langs[]"') === false, substr($html, 0, 200));
test('publish_edit keeps pubdir config value as option', strpos($html, '<option data-subtext="配置值" value="custom-dir-not-in-config" selected>') !== false, 'pubdir fallback missing');
test('publish_edit keeps unknown pubdomain as option', strpos($html, '<option data-subtext="原配置值" selected>ghost.example.com</option>') !== false, 'pubdomain fallback missing');
test('publish_edit emits site menu script', strpos($html, 'js/sops-site-menus.js') !== false && strpos($html, 'sopsAttachSiteMenus({') !== false && strpos($html, "triggerId: 'post_pubdomain'") !== false, substr($html, -600));
test('publish_edit select carries data-id', strpos($html, 'data-id="post_pubdir"') !== false && strpos($html, 'data-id="post_pubdomain"') !== false, '');
$htmlArticle = runRequest([], [], 'GET', [], '/article_new.php');
test('article_new keeps post_savename field with save-name label', strpos($htmlArticle, 'id="post_savename"') !== false && strpos($htmlArticle, 'name="post_savename"') !== false && strpos($htmlArticle, '保存名称：') !== false && strpos($htmlArticle, 'id="post_slug"') === false && strpos($htmlArticle, '链接名称：') === false, substr($htmlArticle, (int)strpos($htmlArticle, 'post_savename') - 120, 240));
test('article_new hides publish/autotranslate switch', strpos($htmlArticle, 'id="post_globalpublish"') === false && strpos($htmlArticle, 'id="autopublish"') === false && strpos($htmlArticle, 'id="autotranslate"') === false && strpos($htmlArticle, 'name="post_translate_to_langs[]"') === false, substr($htmlArticle, 0, 200));
test('article_new emits site menu script', strpos($htmlArticle, 'js/sops-site-menus.js') !== false && strpos($htmlArticle, 'sopsAttachSiteMenus({') !== false && strpos($htmlArticle, "triggerId: 'post_pubdomain'") !== false && strpos($htmlArticle, "targetId: 'post_pubdir'") !== false && strpos($htmlArticle, 'data-id="post_pubdir"') !== false, '');
preg_match('/id="post_pubdir".*?<\/select>/s', $htmlArticle, $mPubdir);
$pubdirHtml = isset($mPubdir[0]) ? $mPubdir[0] : '';
test('article_new pubdir keeps config options only', $pubdirHtml !== '' && strpos($pubdirHtml, 'data-subtext="未设置"') === false && strpos($pubdirHtml, 'data-subtext="home"') !== false, substr($pubdirHtml, 0, 200));

$json = runRequest([], ['action' => 'site_list', 'csrf_token' => 'x'], 'POST', [], '/publish_edit.php');
$siteRows = json_decode($json, true);
test('publish_edit site_list returns topnav_menus', is_array($siteRows) && isset($siteRows['rows'][0]) && array_key_exists('topnav_menus', $siteRows['rows'][0]), substr($json, 0, 200));
$json = runRequest([], ['action' => 'site_list', 'csrf_token' => 'x'], 'POST', [], '/article_new.php');
$siteRows = json_decode($json, true);
test('article_new site_list returns topnav_menus', is_array($siteRows) && isset($siteRows['rows'][0]) && array_key_exists('topnav_menus', $siteRows['rows'][0]), substr($json, 0, 200));

// 缺省提交（表单已移除发布/翻译开关）时保留原 JSON 的 globalpublish / translate_to_langs
$formPost = [
    'post_uuid' => $formId,
    'post_url' => 'https://example.com/form.html',
    'post_title' => 'Form Test Edited',
    'post_static_thumbnail' => '',
    'post_iframesrc' => '',
    'post_tag' => 't',
    'post_keyword' => 'k',
    'post_description' => 'd',
    'post_ckeditor_contents' => '<p>d</p>',
    'post_lang' => 'en',
    'post_series' => 'news',
    'post_pubdir' => 'custom-dir-not-in-config',
    'post_slug' => 'form-test',
    'post_pubdomain' => ['ghost.example.com'],
    'csrf_token' => 'x',
    'setupNum' => 'ckeditorFormated',
];
runRequest(['eid' => $formId], $formPost, 'POST', [], '/publish_edit.php');
$rawForm = json_decode((string)file_get_contents($formFile), true);
$mergedForm = is_array($rawForm) && isset($rawForm[0]) && is_array($rawForm[0]) ? $rawForm[0] : $rawForm;
test('publish_edit keeps globalpublish when field removed', ($mergedForm['globalpublish'] ?? '') === 'yes', (string)($mergedForm['globalpublish'] ?? ''));
test('publish_edit keeps translate_to_langs when field removed', ($mergedForm['translate_to_langs'] ?? null) === ['ja'], json_encode($mergedForm['translate_to_langs'] ?? null));
test('publish_edit keeps custom pubdir value', ($mergedForm['pubdir'] ?? '') === 'custom-dir-not-in-config', (string)($mergedForm['pubdir'] ?? ''));
test('publish_edit keeps unknown pubdomain value', ($mergedForm['pubdomain'] ?? null) === ['ghost.example.com'], json_encode($mergedForm['pubdomain'] ?? null));

// 提交了这两个字段时仍然覆盖
$formPost2 = $formPost;
$formPost2['post_globalpublish'] = 'no';
$formPost2['post_translate_to_langs'] = ['de'];
runRequest(['eid' => $formId], $formPost2, 'POST', [], '/publish_edit.php');
$rawForm = json_decode((string)file_get_contents($formFile), true);
$mergedForm = is_array($rawForm) && isset($rawForm[0]) && is_array($rawForm[0]) ? $rawForm[0] : $rawForm;
test('publish_edit overwrites when fields submitted', ($mergedForm['globalpublish'] ?? '') === 'no' && ($mergedForm['translate_to_langs'] ?? null) === ['de'], json_encode([$mergedForm['globalpublish'] ?? null, $mergedForm['translate_to_langs'] ?? null]));

// pubdir 为空时补「未设置」项，避免被首个配置项覆盖
$emptyId = '1700000000FORM002';
$emptyFile = $mergeDir . '/' . $emptyId . '.json';
file_put_contents($emptyFile, json_encode([['post_uuid' => $emptyId, 'url' => 'https://example.com/e.html', 'title' => ['text' => ['E']], 'pubdir' => '', 'createAt' => ['text' => [1700000003]]]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
$html = runRequest(['eid' => $emptyId], [], 'GET', [], '/publish_edit.php');
test('publish_edit empty pubdir keeps blank option', strpos($html, '<option data-subtext="未设置" value="" selected>（未设置）</option>') !== false, substr($html, 0, 300));

@unlink($formFile);
@unlink($emptyFile);

echo "== dash: 数据看板 ==\n";
$html = runRequest([], [], 'GET', [], '/dash.php');
test('dash renders page', strpos($html, '>数据看板</h1>') !== false && strpos($html, 'id="dashApp"') !== false, substr($html, 0, 200));
test('dash loads apexcharts locally', strpos($html, 'js/apexcharts.min.js') !== false && file_exists(dirname(__DIR__) . '/js/apexcharts.min.js'), '');
test('dash embeds stats json', preg_match('/<script type="application\/json" id="dash-stats">(.*?)<\/script>/s', $html, $dashMatch) === 1 && $dashMatch[1] !== '', 'stats json missing');
$dashStats = isset($dashMatch[1]) ? json_decode($dashMatch[1], true) : null;
test('dash stats json valid', is_array($dashStats) && isset($dashStats['summary']) && isset($dashStats['generated_at']), isset($dashMatch[1]) ? substr($dashMatch[1], 0, 160) : '');
// 「数据更新于」必须按显示时区（默认北京时间）渲染：bootstrap 固定 UTC，直接 date() 会比本地时钟慢 8 小时
$genAt = (string)($dashStats['generated_at'] ?? '');
$genDt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $genAt, new DateTimeZone('Asia/Shanghai'));
$genNowSh = new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai'));
test('dash generated_at matches beijing display clock', $genDt instanceof DateTimeImmutable && abs($genDt->getTimestamp() - $genNowSh->getTimestamp()) <= 120, $genAt . ' vs now=' . $genNowSh->format('Y-m-d H:i:s'));
$dashSvcSrc = (string)file_get_contents($root . '/app/Services/DashboardService.php');
test('dash generated_at source uses display timezone', strpos($dashSvcSrc, 'Config::displayTimezone()') !== false && strpos($dashSvcSrc, "'generated_at' => date(") === false, substr($dashSvcSrc, (int)strpos($dashSvcSrc, 'generated_at'), 160));
test('dash kpi cards rendered', strpos($html, 'data-kpi-value="sites"') !== false && strpos($html, 'data-kpi-value="topics"') !== false && strpos($html, 'data-kpi-value="keywords"') !== false && strpos($html, 'data-kpi-value="articles"') !== false && strpos($html, 'data-kpi-value="new_sites_today"') !== false && strpos($html, 'data-kpi-value="new_topics_week"') !== false && strpos($html, 'data-kpi-value="new_keywords_month"') !== false && strpos($html, 'data-kpi-value="new_articles_month"') !== false && strpos($html, 'data-kpi-value="new_today"') === false && strpos($html, 'data-kpi-value="published"') === false && strpos($html, 'data-kpi-value="rate"') === false && strpos($html, 'data-kpi-sub="rate"') === false && substr_count($html, 'col-6 col-lg-3 mb-3') === 4 && substr_count($html, '<a class="card dash-kpi') === 4, 'kpi: 4 cards each with total row + newcomer row expected');
test('dash kpi icon before label with unified color', preg_match('/<i class="bi [^"]*dash-kpi-icon" aria-hidden="true"><\/i>\s*<span class="dash-kpi-label/', $html) === 1 && strpos($html, '.dash-page .bi { color: var(--sops-sidebar-icon);') !== false && strpos($html, 'color: var(--sops-indigo);') !== false && strpos($html, 'dash-kpi-icon text-') === false, substr($html, strpos($html, 'dash-kpi-icon') - 120, 320));
test('dash icons covered by unified color rule', strpos($html, 'container app-page dash-page') !== false && strpos($html, '<div class="card-header"><i class="bi bi-pie-chart mr-1"') !== false, '');
test('dash btn icon hover matches btn text color', strpos($html, '.dash-page .btn:hover .bi { color: #fff; }') !== false && strpos($html, '.dash-page a:hover .bi,') !== false && strpos($html, '.dash-page .btn:hover .bi { color: var(--sops-indigo); }') === false, substr($html, (int)strpos($html, '.dash-page .btn:hover .bi'), 80));
test('dash charts use single-hue lightness palette', strpos($html, '--sops-chart-base: #6f6af8') !== false && strpos($html, 'function rampColors') !== false && strpos($html, 'var top = 94') !== false && strpos($html, 'base.l + (span * i)') !== false && strpos($html, 'labelColorOf') !== false && strpos($html, 'colors: ramp,') !== false && strpos($html, 'colors: barRamp,') !== false && strpos($html, 'colors: rampColors(2)') !== false && strpos($html, 'style: { colors: labelColorsOf(barRamp) }') !== false && strpos($html, '#4e79a7') === false && strpos($html, 'var palette') === false && strpos($html, 'background: var(--sops-chart-base)') !== false, substr($html, 0, 200));
test('dash donut metrics moved outside slices', substr_count($html, 'dataLabels: { enabled: false }') >= 2 && strpos($html, "label: '合计'") !== false && strpos($html, "value: { show: true, color: chartText()") !== false && strpos($html, "return label + ' · ' + value + '（' + pct + '%）';") !== false && strpos($html, "show: true,\n                name: { show: true") !== false && strpos($html, 'function (label, opts)') !== false, 'donut labels still on slices');
test('dash chart text themed to page tokens', strpos($html, 'function themeColor') !== false && substr_count($html, 'foreColor: chartText()') >= 3 && strpos($html, 'style: { colors: muted, fontSize') !== false && strpos($html, 'style: { colors: chartMuted(), fontSize') !== false && strpos($html, 'grid: { borderColor: chartBorder() }') !== false && strpos($html, "tooltip: { theme: 'light'") !== false && strpos($html, '#2b2f42') === false && strpos($html, '#6c757d') === false && strpos($html, '#adb5bd') === false && strpos($html, 'font-variant-numeric: tabular-nums') !== false, 'hardcoded chart text colors remain');
$dashCharts = ['chartSiteStatus', 'chartSiteLang', 'chartTopicStatus', 'chartTopicDomain', 'chartKeywordGeo', 'chartKeywordLang', 'chartArticlePublish', 'chartTrend'];
$dashMissing = [];
foreach ($dashCharts as $chartId) {
    if (strpos($html, 'id="' . $chartId . '"') === false) {
        $dashMissing[] = $chartId;
    }
}
test('dash all chart containers rendered', count($dashMissing) === 0, implode(',', $dashMissing));
test('dash summary tables rendered', strpos($html, 'id="dashTopSites"') !== false && strpos($html, 'id="dashRecentPublish"') !== false, '');
test('dash kpi value uses text color deltas keep chart palette', strpos($html, '.dash-kpi .dash-kpi-value { font-size: 1.9rem; font-weight: 600; line-height: 1.1; font-variant-numeric: tabular-nums; color: var(--sops-text); }') !== false && strpos($html, '.dash-kpi .dash-kpi-delta-value { font-size: 1.35rem; font-weight: 600; line-height: 1.05; font-variant-numeric: tabular-nums; color: var(--sops-chart-base); }') !== false && strpos($html, 'class="dash-kpi-value ') === false && !preg_match('/class="dash-kpi-value"[^>]*text-(primary|success|info|warning|danger|secondary)/', $html), 'kpi value color or delta palette wrong');
test('dash article pubdir chart removed', strpos($html, 'chartArticlePubdir') === false && strpos($html, '文章按发布目录') === false && strpos($html, "drawBar('chartArticlePubdir'") === false, 'pubdir chart still present');
test('dash publish domain chart removed', strpos($html, 'chartPublishDomain') === false && strpos($html, '发布域名分布') === false && strpos($html, "drawDonut('chartPublishDomain'") === false && !isset($dashStats['publish']['by_domain']), 'publish domain chart/stats still present');

// 移动端适配：表格表内横向滚动 + 小屏字号/高度 + 断点重绘
test('dash tables scroll inside card not page', substr_count($html, 'table-responsive dash-table-wrap') === 2 && strpos($html, 'dash-table-wrap') !== false && strpos($html, 'style="max-width:160px;"') === false && strpos($html, 'style="max-width:150px;"') === false, 'inline max-width cells or missing wrapper');
test('dash mobile media query shrinks kpi and charts', strpos($html, '@media (max-width: 576px)') !== false && strpos($html, '.dash-kpi .dash-kpi-value { font-size: 1.35rem; }') !== false && strpos($html, '.dash-chart { min-height: 220px; }') !== false && strpos($html, '.dash-cell-site, .dash-cell-domain, .dash-cell-keyword { max-width: 104px; }') !== false, '');
test('dash charts adapt mobile breakpoint', strpos($html, "matchMedia('(max-width: 576px)')") !== false && strpos($html, 'function axisFont()') !== false && strpos($html, 'maxWidth: isMobile() ? 96 : 160') !== false && strpos($html, "isMobile() && pairs.length > 6 ? 360 : 300") !== false, '');
test('dash redraws on viewport resize across breakpoint', strpos($html, "window.addEventListener('resize'") !== false && strpos($html, 'renderAll(readStats()); }, 300)') !== false, '');
test('dash table cells use classes not inline width', strpos($html, "style: 'max-width:") === false && strpos($html, "align: 'text-truncate dash-cell-keyword'") !== false && strpos($html, "align: 'text-truncate dash-cell-site'") !== false && strpos($html, 'dash-cell-time') !== false, '');

$dashCount = function ($sql) {
    try {
        return count(db($sql));
    } catch (\Throwable $e) {
        return -1;
    }
};
$dashNewTables = ['sites' => 'siteops', 'topics' => 'sitetopic', 'keywords' => 'keywordmonitorlist', 'articles' => 'article'];
$dashNewCount = function ($table, $window) {
    // 边界按【显示时区】计算（与 DashboardService::newcomerWindows 一致），再按 UTC 格式化比较存储的 UTC time 串
    $dashTz = new DateTimeZone(App\Config::displayTimezone());
    $dashNow = new DateTimeImmutable('now', $dashTz);
    if ($window === 'week') {
        $fromTs = time() - 7 * 86400;
    } elseif ($window === 'month') {
        $fromTs = $dashNow->modify('first day of this month')->setTime(0, 0, 0)->getTimestamp();
    } else {
        $fromTs = $dashNow->setTime(0, 0, 0)->getTimestamp();
    }
    $from = gmdate('Y-m-d H:i:s', $fromTs);
    try {
        return count(db("SELECT \"time\" FROM \"" . $table . "\" WHERE \"time\" >= '" . $from . "'"));
    } catch (\Throwable $e) {
        return -1;
    }
};
if (is_array($dashStats)) {
    test(
        'dash summary matches db counts',
        (int)($dashStats['summary']['sites'] ?? -1) === $dashCount('SELECT "domain" FROM "siteops"')
            && (int)($dashStats['summary']['topics'] ?? -1) === $dashCount('SELECT "keyword" FROM "sitetopic"')
            && (int)($dashStats['summary']['keywords'] ?? -1) === $dashCount('SELECT "keyword" FROM "keywordmonitorlist"')
            && (int)($dashStats['summary']['articles'] ?? -1) === $dashCount('SELECT "ctx_id" FROM "article"'),
        json_encode($dashStats['summary'] ?? [])
    );
    test(
        'dash dimensions well formed',
        isset($dashStats['sites']['by_status'], $dashStats['sites']['by_language'], $dashStats['topics']['by_status'], $dashStats['topics']['by_domain'], $dashStats['keywords']['by_geo'], $dashStats['keywords']['by_lang'], $dashStats['articles']['by_pubdir'], $dashStats['articles']['by_pubdomain'], $dashStats['top_sites']),
        implode(',', array_keys($dashStats))
    );
    $dashNewOk = !isset($dashStats['newcomers']['today']) && substr_count($html, '<a class="card dash-kpi') === 4 && substr_count($html, 'class="dash-kpi-deltas"') === 4;
    $dashNewDetail = [];
    foreach ($dashNewTables as $dashName => $dashTable) {
        $dashBox = isset($dashStats['newcomers'][$dashName]) && is_array($dashStats['newcomers'][$dashName]) ? $dashStats['newcomers'][$dashName] : null;
        foreach (['today', 'week', 'month'] as $dashWin) {
            $dashExpect = $dashNewCount($dashTable, $dashWin);
            $dashActual = is_array($dashBox) && isset($dashBox[$dashWin]) ? $dashBox[$dashWin] : null;
            if (!is_int($dashActual) || $dashActual !== $dashExpect) {
                $dashNewOk = false;
                $dashNewDetail[] = $dashName . '.' . $dashWin . '=' . json_encode($dashActual) . ' != ' . $dashExpect;
            }
        }
        if (is_array($dashBox) && (int)($dashBox['today'] ?? -1) > (int)($dashBox['week'] ?? -1)) {
            $dashNewOk = false;
            $dashNewDetail[] = $dashName . ' today > week';
        }
    }
    test(
        'dash newcomers stats split per item',
        $dashNewOk,
        implode('; ', $dashNewDetail) ?: json_encode($dashStats['newcomers'] ?? null)
    );
    // 当日/本月新增按【显示时区】切日：如上海时区以上海 0 点为一天起点（= UTC 前一日 16:00），而非 UTC 0 点
    $dashTzSrc = (string)file_get_contents($root . '/app/Services/DashboardService.php');
    test(
        'dash newcomers windows use display timezone not utc',
        strpos($dashTzSrc, 'newcomerWindows') !== false
            && strpos($dashTzSrc, 'Config::displayTimezone()') !== false
            && strpos($dashTzSrc, "strtotime(date('Y-m-d 00:00:00'))") === false
            && strpos($dashTzSrc, "strtotime(date('Y-m-01 00:00:00'))") === false,
        'newcomers still derives day/month boundaries from UTC date()'
    );
    $dashWinRef = new ReflectionMethod('App\Services\DashboardService', 'newcomerWindows');
    $dashWinRef->setAccessible(true);
    $dashWin = $dashWinRef->invoke(null);
    $dashShMid = (new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai')))->setTime(0, 0, 0);
    test(
        'dash today window equals shanghai midnight',
        ($dashWin['today'] ?? 0) === $dashShMid->getTimestamp() && ($dashWin['month'] ?? 0) === $dashShMid->modify('first day of this month')->setTime(0, 0, 0)->getTimestamp(),
        json_encode(['today' => $dashWin['today'] ?? 0, 'sh' => $dashShMid->getTimestamp(), 'month' => $dashWin['month'] ?? 0])
    );
    test(
        'dash today window is 16:00 utc for shanghai 0点',
        gmdate('H:i:s', $dashWin['today'] ?? 0) === '16:00:00',
        gmdate('Y-m-d H:i:s', $dashWin['today'] ?? 0)
    );
    test(
        'dash trend months aligned',
        is_array($dashStats['trend'] ?? null)
            && count($dashStats['trend']['months'] ?? []) === count($dashStats['trend']['created'] ?? [])
            && count($dashStats['trend']['months'] ?? []) === count($dashStats['trend']['published'] ?? []),
        json_encode($dashStats['trend'] ?? null)
    );
}

$dashNav = null;
foreach (App\Config::headerModules() as $navModule) {
    if (isset($navModule['url']) && $navModule['url'] === 'dash.php') {
        $dashNav = $navModule;
        break;
    }
}
test('dash registered in header nav', is_array($dashNav) && ($dashNav['title'] ?? '') === '数据看板' && ($dashNav['perm'] ?? '') === 'report.view', json_encode($dashNav));

// 带真实会话的场景：新建只读用户（report.view）与无权限用户
$dashViewerRole = db("SELECT id FROM roles WHERE name='viewer'");
$dashViewerId = App\Repositories\UserRepository::create([
    'username' => 'dashviewer',
    'password_hash' => password_hash('pass1234', PASSWORD_DEFAULT),
    'display_name' => 'Dash Viewer',
    'status' => 'active',
]);
App\Repositories\UserRepository::setRoles((int)$dashViewerId, [(int)$dashViewerRole[0]['id']]);
$dashAuth = App\Support\Security::buildAuthCookie('dashviewer', time() + 3600);
$dashCookie = ['siteops_uid' => 'dashv1', 'siteops_auth' => $dashAuth];
$htmlViewer = runRequest([], [], 'GET', $dashCookie, '/dash.php');
test('dash allowed for viewer role', strpos($htmlViewer, 'id="dashApp"') !== false, substr($htmlViewer, 0, 160));

db("INSERT INTO roles (name, description) VALUES ('dashnone', 'no permission')");
$dashNoneRole = db("SELECT id FROM roles WHERE name='dashnone'");
$dashNoneId = App\Repositories\UserRepository::create([
    'username' => 'dashnone',
    'password_hash' => password_hash('pass1234', PASSWORD_DEFAULT),
    'display_name' => 'Dash None',
    'status' => 'active',
]);
App\Repositories\UserRepository::setRoles((int)$dashNoneId, [(int)$dashNoneRole[0]['id']]);
$dashNoneAuth = App\Support\Security::buildAuthCookie('dashnone', time() + 3600);
$htmlNoPerm = runRequest([], [], 'GET', ['siteops_uid' => 'dashn1', 'siteops_auth' => $dashNoneAuth], '/dash.php');
test('dash blocked without report.view', strpos($htmlNoPerm, 'forbidden: insufficient permission') !== false, substr($htmlNoPerm, 0, 160));

$dashResp = runRequest([], ['action' => 'stats', 'csrf_token' => 'x'], 'POST', [], '/dash.php');
$dashPayload = json_decode($dashResp, true);
test('dash stats action returns fresh stats', is_array($dashPayload) && ($dashPayload['ok'] ?? false) === true && isset($dashPayload['stats']['summary']), substr($dashResp, 0, 200));
$dashRespBad = runRequest([], ['action' => 'stats', 'csrf_token' => 'deadbeefdeadbeefdeadbeefdeadbeef'], 'POST', $dashCookie, '/dash.php');
$dashPayloadBad = json_decode($dashRespBad, true);
test('dash stats action rejects bad csrf', is_array($dashPayloadBad) && ($dashPayloadBad['ok'] ?? true) === false, substr($dashRespBad, 0, 160));

echo "\n== 时间显示口径：存储 UTC / 显示浏览器时区 ==\n";
$sopsTimeJsSrc = (string)file_get_contents($root . '/js/sops-time.js');
$siteopsJsSrc = (string)file_get_contents($root . '/js/siteops.js');
$layoutHeadSrc = (string)file_get_contents($root . '/views/layout_head.php');
$pubListSrc = (string)file_get_contents($root . '/views/publish_list.php');
$topicListSrc = (string)file_get_contents($root . '/views/topic_list.php');
$articleListSrc = (string)file_get_contents($root . '/views/article_list.php');
$dashSrc = (string)file_get_contents($root . '/views/dashboard.php');
$bootstrapSrc = (string)file_get_contents($root . '/app/bootstrap.php');
test('bootstrap pins storage timezone to utc', strpos($bootstrapSrc, "date_default_timezone_set('UTC')") !== false && date_default_timezone_get() === 'UTC', substr($bootstrapSrc, 0, 200));
test('shared time helper converts storage utc to browser tz', strpos($sopsTimeJsSrc, 'window.sopsFormatTime') !== false && strpos($sopsTimeJsSrc, "replace(' ', 'T') + 'Z'") !== false && strpos($sopsTimeJsSrc, 'toLocaleString(undefined, opts)') !== false && strpos($sopsTimeJsSrc, 'timeZone: tz') !== false && strpos($sopsTimeJsSrc, '/^\\d{4}-\\d{2}-\\d{2}$/') !== false, substr($sopsTimeJsSrc, 0, 200));
test('time helper loaded in head before page scripts', strpos($layoutHeadSrc, '<script src="js/sops-time.js">') !== false, substr($layoutHeadSrc, 0, 200));
test('time helper degrades if script missing (head shim)', strpos($layoutHeadSrc, "typeof window.sopsFormatTime !== 'function'") !== false, '');
test('time helper degrades in table formatters', substr_count($topicListSrc, "typeof window.sopsFormatTime === 'function'") >= 1 && substr_count($pubListSrc, "typeof window.sopsFormatTime === 'function'") >= 1 && substr_count($articleListSrc, "typeof window.sopsFormatTime === 'function'") >= 1 && substr_count($dashSrc, "typeof window.sopsFormatTime === 'function'") >= 1, '');
test('siteops.js no longer sole definition of time helper', strpos($siteopsJsSrc, 'window.sopsFormatTime =') === false, '');
test('publish list no longer strips Z as local time', strpos($pubListSrc, 'sopsFormatTime(value)') !== false && strpos($pubListSrc, "replace('T',' ')") === false && strpos($pubListSrc, "replace('Z','')") === false, '');
test('topic list uses shared time helper', strpos($topicListSrc, 'sopsFormatTime(value)') !== false, '');
test('article list uses shared time helper', strpos($articleListSrc, 'sopsFormatTime(value)') !== false, '');
test('dashboard recent publish time uses shared helper', strpos($dashSrc, 'sopsFormatTime(row.publishAt') !== false, '');

echo "\n== 移动端侧边栏抽屉（汉堡导航） ==\n";
$html = runRequest([], [], 'GET', [], '/siteops.php');
test('header renders mobile nav backdrop', strpos($html, 'id="sopsNavBackdrop"') !== false && strpos($html, 'class="sops-nav-backdrop"') !== false, substr($html, (int)strpos($html, 'sops-nav-backdrop'), 160));
test('topbar toggle present for mobile hamburger', strpos($html, 'id="sidebarToggle"') !== false && strpos($html, 'sops-topbar') !== false, '');
$themeCssSrc = (string)file_get_contents($root . '/css/theme.css');
test('sidebar becomes off-canvas drawer on mobile', strpos($themeCssSrc, '@media (max-width: 991.98px)') !== false && strpos($themeCssSrc, 'body[data-mobile-nav="open"] .sops-sidebar') !== false && strpos($themeCssSrc, 'transform: translateX(-100%);') !== false && strpos($themeCssSrc, 'body[data-mobile-nav="open"] .sops-nav-backdrop { display: block; }') !== false && strpos($themeCssSrc, 'body[data-mobile-nav="open"] { overflow: hidden; }') !== false, '');
test('old horizontal strip menu rules removed', strpos($themeCssSrc, '.sops-sidebar-menu { flex-direction: row; }') === false && strpos($themeCssSrc, '.sops-sidebar-toggle { display: none; }') === false && strpos($themeCssSrc, '.sops-sidebar-brand .sops-sidebar-title { display: none; }') === false, 'legacy mobile strip rules remain');
test('mobile hamburger button visible not hidden', preg_match('/@media \(max-width: 991\.98px\).*?\.sops-sidebar-toggle \{ display: inline-flex; \}/s', $themeCssSrc) === 1, 'inline-flex toggle inside 991.98 block expected');
$siteopsJsSrc = (string)file_get_contents($root . '/js/siteops.js');
test('siteops toggles mobile drawer via body attr', strpos($siteopsJsSrc, "matchMedia('(max-width: 991.98px)')") !== false && strpos($siteopsJsSrc, 'setMobileNav') !== false && strpos($siteopsJsSrc, "document.body.setAttribute('data-mobile-nav'") !== false && strpos($siteopsJsSrc, "document.body.removeAttribute('data-mobile-nav')") !== false, '');
test('mobile parent link only expands submenu no jump', strpos($siteopsJsSrc, "closest('a.sops-sidebar-link-parent')") !== false && strpos($siteopsJsSrc, 'e.preventDefault();') !== false, '');
test('drawer closes via backdrop esc and nav link', strpos($siteopsJsSrc, 'backdrop.addEventListener') !== false && strpos($siteopsJsSrc, "e.key === 'Escape'") !== false && strpos($siteopsJsSrc, "closest('.sops-sidebar-nav a')") !== false && strpos($siteopsJsSrc, 'setMobileNav(false)') !== false, '');
test('drawer scrolls active item and resets on breakpoint', strpos($siteopsJsSrc, 'scrollIntoView') !== false && strpos($siteopsJsSrc, "mobileNavQuery.addEventListener('change'") !== false && strpos($siteopsJsSrc, "'打开导航菜单'") !== false, '');

echo "\n== ctx_id 时区安全：epoch 前缀、不走 date() ==\n";
$topicSvcSrc = (string)file_get_contents($root . '/app/Services/TopicService.php');
$ctxDefault = \App\Services\TopicService::defaultForm();
$ctxId = (string)$ctxDefault['ctx_id'];
$ctxEpoch = (int)substr($ctxId, 0, 10);
test('ctx id generated from epoch prefix', ctype_digit(substr($ctxId, 0, 10)) && abs($ctxEpoch - time()) <= 1, $ctxId);
test('ctx id format uniqid entropy', preg_match('/^[0-9a-f]{21,}$/', substr($ctxId, 10)) === 1 && strlen($ctxId) >= 31, $ctxId);
test('ctx id generation independent of date.timezone', strpos($topicSvcSrc, "date('") === false && substr_count($topicSvcSrc, 'uniqid(time(), true)') === 3, 'date_count=' . substr_count($topicSvcSrc, "date('") . ' uniqid=' . substr_count($topicSvcSrc, 'uniqid(time(), true)'));
$ctxFiles = glob($root . '/app/{Services,Repositories,Support}/*.php', GLOB_BRACE);
$ctxBad = [];
foreach ($ctxFiles as $ctxFile) {
    foreach (file($ctxFile, FILE_IGNORE_NEW_LINES) as $ctxLineNo => $ctxLine) {
        if (strpos($ctxLine, 'ctx_id') !== false && preg_match("/date\\(/", $ctxLine) === 1) {
            $ctxBad[] = basename($ctxFile) . ':' . ($ctxLineNo + 1);
        }
    }
}
test('no ctx_id built with date() anywhere', $ctxBad === [], implode(',', $ctxBad));

echo "== 网站历史档（Wayback CDX） ==\n";

// 导航注册：挂在「站点管理」下，viewer/editor 均可见
$archMods = App\Config::headerModules();
$archSiteMod = null;
foreach ($archMods as $archMod) {
    if (($archMod['title'] ?? '') === '站点管理') {
        $archSiteMod = $archMod;
        break;
    }
}
$archChild = null;
foreach ((isset($archSiteMod['children']) && is_array($archSiteMod['children']) ? $archSiteMod['children'] : []) as $archC) {
    if (($archC['title'] ?? '') === '网站历史档') {
        $archChild = $archC;
        break;
    }
}
test('archive nav child registered under 站点管理', $archChild !== null && $archChild['url'] === 'archive.php' && $archChild['perm'] === 'site.view' && $archChild['icon'] === 'bi-clock-history', var_export($archChild, true));
test('archive nav parent perm is viewable', (string)($archSiteMod['perm'] ?? '') === 'site.view', var_export(isset($archSiteMod['perm']) ? $archSiteMod['perm'] : null, true));
$archHasChild = function ($perms) {
    foreach (App\Config::headerModulesFor($perms) as $m) {
        foreach ((isset($m['children']) && is_array($m['children']) ? $m['children'] : []) as $c) {
            if (($c['title'] ?? '') === '网站历史档') {
                return true;
            }
        }
    }
    return false;
};
test('archive menu visible to viewer', $archHasChild(['site.view']) === true);
test('archive menu visible to editor', $archHasChild(['site.view', 'site.manage']) === true);
test('archive menu hidden without site.view', $archHasChild(['keyword.view']) === false);

// CDX 响应解析
$cdxFixture = json_encode([
    ['urlkey', 'timestamp', 'original', 'mimetype', 'statuscode', 'digest', 'length'],
    ['com,example)/', '20210102030405', 'http://example.com/', 'text/html', '200', 'ABC', '12345'],
    ['com,example)/about', '20220506070809', 'https://example.com/about', 'text/html', '301', 'DEF', '999'],
]);
$cdxParsed = App\Services\WaybackService::parseCdx($cdxFixture);
test('cdx parse maps columns to rows', count($cdxParsed) === 2 && $cdxParsed[0]['timestamp'] === '20210102030405' && $cdxParsed[0]['statuscode'] === '200' && $cdxParsed[0]['length'] === '12345' && $cdxParsed[1]['original'] === 'https://example.com/about', var_export($cdxParsed, true));
test('cdx parse empty body', App\Services\WaybackService::parseCdx('') === []);
test('cdx parse invalid json', App\Services\WaybackService::parseCdx('not json') === []);
test('cdx parse header-only body', App\Services\WaybackService::parseCdx('[["a","b"]]') === []);

test('wayback snapshot url uses id_ replay form', App\Services\WaybackService::snapshotUrl('20210102030405', 'http://example.com/') === 'https://web.archive.org/web/20210102030405id_/http://example.com/');
test('wayback snapshot url empty guards', App\Services\WaybackService::snapshotUrl('', 'x') === '' && App\Services\WaybackService::snapshotUrl('2021', '') === '');
test('wayback timestamp renders in display timezone', App\Services\WaybackService::formatTimestamp('20210102120000') === '2021-01-02 20:00:00', App\Services\WaybackService::formatTimestamp('20210102120000'));
test('wayback timestamp passthrough non-14-digit', App\Services\WaybackService::formatTimestamp('2021') === '2021');
test('wayback length humanize', App\Services\WaybackService::formatLength(0) === '-' && App\Services\WaybackService::formatLength(1536) === '1.5 KB' && App\Services\WaybackService::formatLength(2097152) === '2 MB', App\Services\WaybackService::formatLength(2097152));

// 离线 stub 注入下的查询链路（不走网络）
$GLOBALS['__waybackHttpStub'] = [
    'https://web.archive.org/cdx/search/cdx?url=example.com&matchType=domain&fl=' => $cdxFixture,
    'https://web.archive.org/cdx/search/cdx?url=example.com&matchType=domain&showNumPages' => "3\n",
];
$archQ = App\Services\WaybackService::cdxQuery('example.com', 50);
test('cdxQuery stub returns parsed rows', $archQ['ok'] === true && count($archQ['rows']) === 2 && $archQ['error'] === '', var_export($archQ, true));
$archQEmpty = App\Services\WaybackService::cdxQuery('   ');
test('cdxQuery rejects empty domain', $archQEmpty['ok'] === false && $archQEmpty['rows'] === [], var_export($archQEmpty, true));
$archPages = App\Services\WaybackService::numPages('example.com');
test('numPages stub returns page count', $archPages['ok'] === true && $archPages['pages'] === 3, var_export($archPages, true));
unset($GLOBALS['__waybackHttpStub']);

// 页面渲染（viewer 会话）
putenv('APP_AUTH_SECRET=rbacsecret');
App\Support\Security::reset();
$archUser = App\Repositories\UserRepository::create([
    'username' => 'archviewer',
    'password_hash' => password_hash('pass1234', PASSWORD_DEFAULT),
    'display_name' => 'Archive Viewer',
    'status' => 'active',
]);
$archViewerRole = db("SELECT id FROM roles WHERE name='viewer'");
App\Repositories\UserRepository::setRoles($archUser, [(int)$archViewerRole[0]['id']]);
$archExp = time() + 3600;
$archMac = substr(hash_hmac('sha256', 'auth|archviewer|' . $archExp, 'rbacsecret'), 0, 32);
$archCookie = 'archviewer|' . $archExp . '|' . $archMac;
$archEntryCookie = ['siteops_uid' => 'archv1', 'siteops_auth' => $archCookie];

unset($_SERVER['HTTP_ORIGIN']);
$html = runRequest([], [], 'GET', ['siteops_uid' => 'archv1'], '/archive.php');
test('archive page requires login', strpos($html, '网站历史档') === false && (strpos($html, 'name="login_action"') !== false || strpos($html, '"code":401') !== false), substr($html, 0, 120));

// 导航：历史档配置仅 site.manage 可见
$cfgHasChild = function ($perms) {
    foreach (App\Config::headerModulesFor($perms) as $m) {
        foreach ((isset($m['children']) && is_array($m['children']) ? $m['children'] : []) as $c) {
            if (($c['title'] ?? '') === '历史档配置') {
                return true;
            }
        }
    }
    return false;
};
test('archive config nav hidden for viewer', $cfgHasChild(['site.view']) === false);
test('archive config nav visible for editor', $cfgHasChild(['site.view', 'site.manage']) === true);

// GET 页面骨架：四步表单 + 结果容器（查询结果经 AJAX，GET 不联网）
// 代理 combobox：预设下拉（支持搜索、地址打码）+ 手工录入 + 空值自动；带凭据预设的明文密码不得落 DOM
App\Services\ArchiveConfigService::saveProxies([
    ['id' => 'clash-local', 'name' => 'Clash 本地（HTTP）', 'url' => 'http://127.0.0.1:7890'],
    ['id' => 'cred-proxy', 'name' => '凭据代理', 'url' => 'socks5h://cu:supersecret@10.0.0.8:1080'],
]);
$html = runRequest([], [], 'GET', $archEntryCookie, '/archive.php');
test('archive page renders for viewer', strpos($html, '网站历史档') !== false && strpos($html, 'name="login_action"') === false, substr($html, 0, 160));

// 域名输入框双模式：手工录入 + 站点下拉（取 siteops 表 domain，回填至 #domain）
db("INSERT INTO siteops (ctx_id, git_name, domain, site_title, git_account, status) VALUES ('ARCHDOM1', 'archdom', 'www.archdom.com', 'Arch 一号站', 'wpkcdn', 'enable')");
db("INSERT INTO siteops (ctx_id, git_name, domain, git_account, status) VALUES ('ARCHDOM2', 'archdom2', 'www.archdom2.com', 'okxonly', 'enable')");
$archDomHtml = runRequest([], [], 'GET', $archEntryCookie, '/archive.php');
$archDomOpts = App\Repositories\SiteRepository::domainOptions();
test('archive site domain options from db', in_array('www.archdom.com', array_column($archDomOpts, 'domain'), true) && in_array('www.archdom2.com', array_column($archDomOpts, 'domain'), true), json_encode($archDomOpts, JSON_UNESCAPED_UNICODE));
test('archive domain options carry git_account', in_array('wpkcdn', array_column($archDomOpts, 'git_account'), true) && in_array('okxonly', array_column($archDomOpts, 'git_account'), true), json_encode($archDomOpts, JSON_UNESCAPED_UNICODE));
test('archive page site combobox shows git_account after domain', strpos($archDomHtml, 'String(s.domain || \'\') + \' - \' + acct') !== false && strpos($archDomHtml, 's.git_account') !== false, substr($archDomHtml, (int)strpos($archDomHtml, 'siteAcRender'), 300));
test('archive page has searchable site combobox', strpos($archDomHtml, 'id="site_ac_menu"') !== false && strpos($archDomHtml, '"domain":"www.archdom.com"') !== false && strpos($archDomHtml, 'Arch 一号站') !== false
    && strpos($archDomHtml, 'siteAcRender') !== false && strpos($archDomHtml, 'siteAcPick') !== false && strpos($archDomHtml, 'siteAcKey') !== false
    && strpos($archDomHtml, 'aria-autocomplete="list"') !== false, substr($archDomHtml, (int)strpos($archDomHtml, 'id="site_ac_menu"'), 300));
test('archive page keeps manual domain input', strpos($archDomHtml, 'id="domain" name="domain"') !== false && strpos($archDomHtml, 'placeholder="www.example.com"') !== false
    && strpos($archDomHtml, 'id="site_pick"') === false && strpos($archDomHtml, 'onkeydown="siteAcKey(event)"') !== false, substr($archDomHtml, (int)strpos($archDomHtml, 'id="domain"'), 360));
test('archive page shows step skeleton', strpos($html, '查询 Archive 历史名称') !== false && strpos($html, '归档基线') !== false && strpos($html, '创建 GitHub 私有仓库') !== false && strpos($html, 'id="archiveResults"') !== false, substr($html, (int)strpos($html, 'step-num'), 200));
test('archive page query form wired for ajax', strpos($html, 'id="form-check"') !== false && strpos($html, 'id="domain"') !== false && strpos($html, 'name="action" value="check"') !== false, substr($html, (int)strpos($html, 'id="form-check"'), 300));
test('archive page proxy combobox from file config', strpos($html, 'id="px_ac_menu"') !== false && strpos($html, '"id":"clash-local"') !== false && strpos($html, '自动（直连 \/ 环境代理回退）') !== false
    && strpos($html, 'name="proxy_preset" id="proxy_preset" value="clash-local"') !== false
    && strpos($html, 'id="proxy_addr" name="proxy_addr"') !== false && strpos($html, 'value="Clash 本地（HTTP）"') !== false
    && strpos($html, 'data-picked="Clash 本地（HTTP）"') !== false
    && strpos($html, 'pxAcRender') !== false && strpos($html, 'pxAcPick') !== false && strpos($html, 'pxAcKey') !== false && strpos($html, 'pxAcInput') !== false
    && strpos($html, 'onProxyPreset') === false && strpos($html, '>手工录入…<') === false
    && strpos($html, 'cu:***@10.0.0.8:1080') !== false && strpos($html, 'supersecret') === false, substr($html, (int)strpos($html, 'id="px_ac_menu"'), 300));
test('archive page baseline empty before selection', strpos($html, 'id="baselineContent"') !== false && strpos($html, 'display:none') !== false && strpos($html, 'id="baselineHint"') !== false, substr($html, (int)strpos($html, 'id="baselineContent"'), 200));

// 步骤1：AJAX 查询（CDX 三元组 + 并发标题），结果表以 JSON 返回
$checkFixture = json_encode([
    ['timestamp', 'original', 'statuscode'],
    ['20210102030405', 'http://example.com/', '200'],
    ['20220304050607', 'http://example.com/', '200'],
    ['20220506070809', 'https://example.com/about', '200'],
]);
$titlePage = '<html><head><meta charset="utf-8"><title>Example Site</title></head><body>' . str_repeat('<p>archive snapshot body</p>', 8) . '</body></html>';
$GLOBALS['__waybackHttpStub'] = [
    'https://web.archive.org/cdx/search/cdx?url=example.com&matchType=domain&limit=150000' => $checkFixture,
    'https://web.archive.org/web/' => $titlePage,
];
$archCheckJson = runRequest([], ['action' => 'check', 'domain' => 'example.com', 'csrf_token' => 'x', 'proxy_preset' => '', 'homepage_only' => '1'], 'POST', [], '/archive.php');
$archCheck = json_decode($archCheckJson, true);
$archCheckHtml = is_array($archCheck) && isset($archCheck['html']) ? (string)$archCheck['html'] : '';
test('archive check returns result table json', is_array($archCheck) && !empty($archCheck['ok']) && (int)($archCheck['count'] ?? 0) === 2 && strpos($archCheckHtml, 'archive-baseline-radio') !== false, substr($archCheckJson, 0, 300));
$archExpTime = App\Services\WaybackService::formatTimestamp('20210102030405');
test('archive check rows show formatted time and title', strpos($archCheckHtml, $archExpTime) !== false && strpos($archCheckHtml, 'Example Site') !== false, substr($archCheckHtml, 0, 300));
test('archive check replay link keeps wayback toolbar', strpos($archCheckHtml, 'https://web.archive.org/web/20210102030405/http://example.com/') !== false && strpos($archCheckHtml, 'id_/http://example.com/') === false, substr($archCheckHtml, 0, 300));
test('archive check skips non-homepage paths', strpos($archCheckHtml, '/about') === false, $archCheckHtml);
test('archive check offers baseline selection', strpos($archCheckHtml, '选择为基线') !== false && strpos($archCheckHtml, 'data-url=') !== false);
test('archive check carries baseline hidden payload', strpos($archCheckHtml, 'data-title="Example Site"') !== false && strpos($archCheckHtml, 'data-domain="example.com"') !== false, substr($archCheckHtml, 0, 300));

// 步骤1 空态 / 错误态 / 输入净化
$GLOBALS['__waybackHttpStub'] = ['https://web.archive.org/cdx/search/cdx?url=empty.com' => '[["timestamp","original","statuscode"]]'];
$archEmpty = json_decode(runRequest([], ['action' => 'check', 'domain' => 'empty.com', 'csrf_token' => 'x'], 'POST', [], '/archive.php'), true);
test('archive check empty state', is_array($archEmpty) && !empty($archEmpty['ok']) && (int)($archEmpty['count'] ?? -1) === 0 && strpos((string)($archEmpty['html'] ?? ''), '未找到') !== false, json_encode($archEmpty, JSON_UNESCAPED_UNICODE));

$GLOBALS['__waybackHttpStub'] = [];
$archErr = json_decode(runRequest([], ['action' => 'check', 'domain' => 'none.com', 'csrf_token' => 'x'], 'POST', [], '/archive.php'), true);
test('archive check error state', is_array($archErr) && empty($archErr['ok']) && strpos((string)($archErr['error'] ?? ''), 'stub 未覆盖') !== false, json_encode($archErr, JSON_UNESCAPED_UNICODE));

$archDirty = json_decode(runRequest([], ['action' => 'check', 'domain' => 'exa<script>mple', 'csrf_token' => 'x'], 'POST', [], '/archive.php'), true);
test('archive check sanitizes domain input', is_array($archDirty) && strpos((string)($archDirty['error'] ?? ''), 'url=exascriptmple') !== false && strpos((string)($archDirty['error'] ?? ''), '<script>') === false, json_encode($archDirty, JSON_UNESCAPED_UNICODE));

// CSRF：viewer 会话下无效 token 被拒、有效 token 放行
$GLOBALS['__waybackHttpStub'] = [
    'https://web.archive.org/cdx/search/cdx?url=example.com&matchType=domain&limit=150000' => $checkFixture,
    'https://web.archive.org/web/' => $titlePage,
];
$archCsrf = substr(hash_hmac('sha256', 'csrf|archv1', App\Config::csrfSecret()), 0, 32);
$archBadCsrf = json_decode(runRequest([], ['action' => 'check', 'domain' => 'example.com', 'csrf_token' => 'x'], 'POST', $archEntryCookie, '/archive.php'), true);
test('archive check rejects invalid csrf', is_array($archBadCsrf) && empty($archBadCsrf['ok']) && strpos((string)($archBadCsrf['error'] ?? ''), 'CSRF') !== false, json_encode($archBadCsrf, JSON_UNESCAPED_UNICODE));
$archGoodCsrf = json_decode(runRequest([], ['action' => 'check', 'domain' => 'example.com', 'csrf_token' => $archCsrf, 'proxy_preset' => '', 'homepage_only' => '1'], 'POST', $archEntryCookie, '/archive.php'), true);
test('archive check accepts valid csrf', is_array($archGoodCsrf) && !empty($archGoodCsrf['ok']) && (int)($archGoodCsrf['count'] ?? 0) === 2, json_encode($archGoodCsrf, JSON_UNESCAPED_UNICODE));
unset($GLOBALS['__waybackHttpStub']);

// 步骤1 测试代理（整页）：探测外网连通性（generate_204）
$GLOBALS['__waybackHttpStub'] = ['https://www.google.com/generate_204' => ''];
$archProxyHtml = runRequest([], ['action' => 'proxy_test', 'proxy_preset' => '__manual__', 'proxy_addr' => 'http://127.0.0.1:7890', 'csrf_token' => 'x'], 'POST', [], '/archive.php');
test('archive proxy test reports success', strpos($archProxyHtml, '可用') !== false && strpos($archProxyHtml, '耗时') !== false && strpos($archProxyHtml, '127.0.0.1:7890') !== false, substr($archProxyHtml, (int)strpos($archProxyHtml, 'alert-success'), 260));
test('archive proxy test page restores manual mode', strpos($archProxyHtml, 'name="proxy_preset" id="proxy_preset" value="__manual__"') !== false && strpos($archProxyHtml, 'value="http://127.0.0.1:7890"') !== false && strpos($archProxyHtml, 'data-picked=') === false, substr($archProxyHtml, (int)strpos($archProxyHtml, 'id="proxy_addr"'), 200));
$archProxyEmpty = runRequest([], ['action' => 'proxy_test', 'proxy_preset' => '', 'csrf_token' => 'x'], 'POST', [], '/archive.php');
test('archive proxy test auto mode (no addr) tests connectivity', strpos($archProxyEmpty, '可用') !== false && strpos($archProxyEmpty, '自动') !== false, substr($archProxyEmpty, (int)strpos($archProxyEmpty, 'alert-success'), 260));
// 真实预设 id 提交：视图内 ArchiveConfigService::proxyById 需可用（use 导入缺失会导致 Class not found）
$archProxyPreset = runRequest([], ['action' => 'proxy_test', 'proxy_preset' => 'clash-local', 'csrf_token' => 'x'], 'POST', [], '/archive.php');
test('archive proxy test with real preset id renders', strpos($archProxyPreset, '可用') !== false && strpos($archProxyPreset, 'Internal Server Error') === false && strpos($archProxyPreset, 'Class &quot;ArchiveConfigService&quot;') === false, substr($archProxyPreset, (int)strpos($archProxyPreset, 'alert-success'), 260));
unset($GLOBALS['__waybackHttpStub']);

// 步骤3 预览（AJAX）：占位符替换 + GitHub 地址
$archPv = json_decode(runRequest([], [
    'action' => 'preview', 'repo_name' => 'example-restore', 'username' => 'octo',
    'archive_ts' => '20210102030405', 'archive_url' => 'http://example.com/',
    'archive_domain' => 'example.com', 'site_name' => '示例站点', 'template_id' => '', 'csrf_token' => 'x',
], 'POST', [], '/archive.php'), true);
test('archive preview substitutes placeholders', is_array($archPv) && !empty($archPv['ok'])
    && strpos((string)($archPv['github_url'] ?? ''), 'https://github.com/octo/example-restore') !== false
    && strpos((string)($archPv['readme'] ?? ''), '示例站点') !== false
    && strpos((string)($archPv['readme'] ?? ''), '20210102030405') !== false
    && strpos((string)($archPv['readme'] ?? ''), '{{') === false, json_encode($archPv, JSON_UNESCAPED_UNICODE));
$archPvNoBase = json_decode(runRequest([], [
    'action' => 'preview', 'repo_name' => 'x', 'archive_ts' => '', 'archive_url' => '', 'csrf_token' => 'x',
], 'POST', [], '/archive.php'), true);
test('archive preview requires baseline', is_array($archPvNoBase) && empty($archPvNoBase['ok']) && strpos((string)($archPvNoBase['error'] ?? ''), '归档基线') !== false, json_encode($archPvNoBase, JSON_UNESCAPED_UNICODE));

// 超时兜底：控制器放开 PHP 执行时间上限（避免 archive.org 缓慢时 30s fatal），curl 超时有界
$archCtrlSrc = (string)file_get_contents($root . '/app/Controllers/ArchiveController.php');
test('archive controller lifts php time limit', strpos($archCtrlSrc, 'set_time_limit(0)') !== false && strpos($archCtrlSrc, "ini_set('max_execution_time'") !== false);
$archSvcSrc = (string)file_get_contents($root . '/app/Services/WaybackService.php');
test('wayback service uses bounded curl timeouts', strpos($archSvcSrc, 'const TIMEOUT = 15') !== false && strpos($archSvcSrc, 'const PAGES_TIMEOUT = 10') !== false && strpos($archSvcSrc, 'CURLOPT_CONNECTTIMEOUT => min(10') !== false && strpos($archSvcSrc, 'const SNAPSHOTS_TIMEOUT = 45') !== false);

// Wayback 代理：环境变量链（DB 配置已迁移到文件化的「历史档配置」代理预设）
// 注意：测试 shell 可能预设 http_proxy/https_proxy，先清空全部代理 env 再断言默认为空
$archProxyEnv = ['WAYBACK_PROXY', 'APP_WAYBACK_PROXY', 'HTTPS_PROXY', 'https_proxy', 'HTTP_PROXY', 'http_proxy'];
foreach ($archProxyEnv as $archProxyVar) {
    putenv($archProxyVar);
}
test('wayback proxy empty with no env', App\Services\WaybackService::proxy() === '', App\Services\WaybackService::proxy());
putenv('WAYBACK_PROXY=http://127.0.0.1:9999');
App\Config::reset();
test('wayback proxy falls back to env', App\Services\WaybackService::proxy() === 'http://127.0.0.1:9999', App\Services\WaybackService::proxy());
putenv('WAYBACK_PROXY');

// 【步骤3】创建 GitHub 私有仓库（GitHub API 离线 stub）：创建私有仓库 + 写入 README + 记录落盘
// 默认上传目录指向项目根 upload/（真实文件），测试前显式置空避免误传项目文件
App\Services\ArchiveConfigService::saveUploads(['base' => '', 'upload_dirs' => []]);
$GLOBALS['__githubApiStub'] = [
    'POST https://api.github.com/user/repos' => ['code' => 201, 'body' => ['owner' => ['login' => 'octo'], 'name' => 'example-restore', 'html_url' => 'https://github.com/octo/example-restore']],
    'PUT https://api.github.com/repos/octo/example-restore/contents/README.md' => ['code' => 200, 'body' => ['content' => ['html_url' => 'https://github.com/octo/example-restore/blob/main/README.md']]],
];
$archCreatePost = [
    'action' => 'create', 'username' => 'octo', 'token' => 'ghp_' . str_repeat('a', 20),
    'repo_name' => 'example-restore', 'site_name' => '示例站点',
    'archive_ts' => '20210102030405', 'archive_url' => 'http://example.com/',
    'archive_domain' => 'example.com', 'template_id' => '', 'csrf_token' => 'x',
];
$archCreateHtml = runRequest([], $archCreatePost, 'POST', [], '/archive.php');
test('archive create makes private repo and readme', strpos($archCreateHtml, '仓库创建成功') !== false && strpos($archCreateHtml, 'https://github.com/octo/example-restore') !== false && strpos($archCreateHtml, 'README 已写入') !== false, substr($archCreateHtml, (int)strpos($archCreateHtml, 'alert-success'), 400));
$archRepos = App\Services\ArchiveConfigService::repos();
test('archive create records repo in file config', count($archRepos) === 1 && (string)($archRepos[0]['repo'] ?? '') === 'example-restore' && (string)($archRepos[0]['archive_ts'] ?? '') === '20210102030405' && is_file(App\Services\ArchiveConfigService::dir() . '/created_repos.json'), json_encode($archRepos, JSON_UNESCAPED_UNICODE));

// 创建后 GET：步骤4 已创建仓库列表
$html = runRequest([], [], 'GET', $archEntryCookie, '/archive.php');
test('archive page lists created repo step4', strpos($html, '已创建仓库') !== false && strpos($html, 'https://github.com/octo/example-restore') !== false, substr($html, (int)strpos($html, '已创建仓库'), 300));

// 创建校验分支：Token 格式 / 归档基线缺失（均不发起 GitHub 请求）
$archBadTok = runRequest([], ['action' => 'create', 'username' => 'octo', 'token' => 'not-a-token', 'repo_name' => 'x', 'archive_ts' => '20210102030405', 'archive_url' => 'http://example.com/', 'archive_domain' => 'example.com', 'csrf_token' => 'x'], 'POST', [], '/archive.php');
test('archive create validates token format', strpos($archBadTok, 'GitHub Token 格式不正确') !== false, substr($archBadTok, (int)strpos($archBadTok, 'alert-danger'), 260));
$archNoBase = runRequest([], ['action' => 'create', 'username' => 'octo', 'token' => 'ghp_' . str_repeat('b', 20), 'repo_name' => 'x', 'archive_ts' => '', 'archive_url' => '', 'csrf_token' => 'x'], 'POST', [], '/archive.php');
test('archive create requires baseline', strpos($archNoBase, '请先选择归档基线') !== false, substr($archNoBase, (int)strpos($archNoBase, 'alert-danger'), 260));
$archViewerCreate = runRequest([], $archCreatePost, 'POST', $archEntryCookie, '/archive.php');
test('archive create denied for viewer', strpos($archViewerCreate, 'forbidden: insufficient permission') !== false, substr($archViewerCreate, 0, 200));
unset($GLOBALS['__githubApiStub']);

// 文件化配置 ArchiveConfigService：默认值 / CRUD / 防路径穿越（不入数据库）
$archCfgDir = App\Services\ArchiveConfigService::dir();
$archDefProxies = App\Services\ArchiveConfigService::proxies();
test('archive config proxy defaults when file missing', count($archDefProxies) >= 1 && (string)($archDefProxies[0]['id'] ?? '') === 'clash-local' && App\Services\ArchiveConfigService::proxyById('clash-local') === 'http://127.0.0.1:7890', json_encode($archDefProxies, JSON_UNESCAPED_UNICODE));
test('archive config unknown ids resolve empty', App\Services\ArchiveConfigService::proxyById('nope') === '' && App\Services\ArchiveConfigService::accountById('nope') === null && App\Services\ArchiveConfigService::templateById('nope') === null);

// 默认结构对齐 wbm/config：accounts（wpkcdn/cdndog 空 token）、templates（2 个、lite-restore 默认）、uploads（base=upload + scripts/static）
$archDefAcc = App\Services\ArchiveConfigService::defaults('accounts');
$archDefTpl = App\Services\ArchiveConfigService::defaults('templates');
$archDefUp = App\Services\ArchiveConfigService::defaults('uploads');
test('archive config defaults match wbm config', count($archDefAcc) === 2 && (string)($archDefAcc[0]['id'] ?? '') === 'wpkcdn' && (string)($archDefAcc[1]['id'] ?? '') === 'cdndog' && (string)($archDefAcc[0]['token'] ?? '') === ''
    && count($archDefTpl) === 2 && (string)($archDefTpl[1]['id'] ?? '') === 'waybackmachine-lite-restore' && !empty($archDefTpl[1]['default'])
    && (string)($archDefUp['base'] ?? '') === 'upload' && count((array)($archDefUp['upload_dirs'] ?? [])) === 2, json_encode($archDefUp, JSON_UNESCAPED_UNICODE));

// 文件布局对齐 wbm：JSON 在 config/，模板在项目根 templates/*.md（随项目提交的真实模板），上传根项目根 upload/
test('archive config file layout mirrors wbm', basename(App\Services\ArchiveConfigService::dir()) === 'config'
    && basename(App\Services\ArchiveConfigService::templatesDir()) === 'templates'
    && basename(App\Services\ArchiveConfigService::uploadsBaseDir()) === 'upload'
    && is_file(App\Services\ArchiveConfigService::templatesDir() . '/waybackmachine-lite-restore.md')
    && is_file(App\Services\ArchiveConfigService::templatesDir() . '/waybackmachine-site.md')
    && strpos(App\Services\ArchiveConfigService::templateContent('waybackmachine-lite-restore.md'), '{{SITE_NAME}}') !== false, App\Services\ArchiveConfigService::dir());

// 原始 JSON 编辑器数据源（缺文件时按默认结构补齐，缺 kind 返回空）
test('archive config raw json mirrors structure', strpos(App\Services\ArchiveConfigService::rawJson('proxy'), '"proxies"') !== false
    && strpos(App\Services\ArchiveConfigService::rawJson('accounts'), '"accounts"') !== false
    && strpos(App\Services\ArchiveConfigService::rawJson('templates'), '"waybackmachine-lite-restore"') !== false
    && strpos(App\Services\ArchiveConfigService::rawJson('uploads'), '"upload_dirs"') !== false
    && App\Services\ArchiveConfigService::rawJson('unknown') === '', App\Services\ArchiveConfigService::rawJson('proxy'));

App\Services\ArchiveConfigService::saveProxies([['id' => 'test-proxy', 'name' => 'Test Proxy', 'url' => 'socks5h://127.0.0.1:1080']]);
test('archive config proxies roundtrip', count(App\Services\ArchiveConfigService::proxies()) === 1 && App\Services\ArchiveConfigService::proxyById('test-proxy') === 'socks5h://127.0.0.1:1080' && is_file($archCfgDir . '/proxy.json'), (string)@file_get_contents($archCfgDir . '/proxy.json'));

App\Services\ArchiveConfigService::saveAccounts([['id' => 'acc1', 'name' => 'Main', 'username' => 'octo', 'token' => 'ghp_' . str_repeat('c', 20)]]);
$archAcc = App\Services\ArchiveConfigService::accountById('acc1');
test('archive config accounts roundtrip', is_array($archAcc) && (string)($archAcc['username'] ?? '') === 'octo' && is_file($archCfgDir . '/accounts.json'), json_encode($archAcc, JSON_UNESCAPED_UNICODE));

App\Services\ArchiveConfigService::saveTemplates([['id' => 'my-template', 'name' => 'My Template', 'file' => 'my-template.md', 'default' => true]]);
App\Services\ArchiveConfigService::saveTemplateContent('my-template.md', "# {{SITE_NAME}} restored\n");
test('archive config template body roundtrip', strpos(App\Services\ArchiveConfigService::templateContent('my-template.md'), '{{SITE_NAME}}') !== false && strpos(App\Services\ArchiveConfigService::templateContent('missing.md'), '{{ARCHIVE_DOMAIN}}') !== false, App\Services\ArchiveConfigService::templateContent('my-template.md'));
test('archive config safe file name blocks traversal', App\Services\ArchiveConfigService::safeFileName('../../etc/passwd') === 'passwd' && App\Services\ArchiveConfigService::safeFileName('..') === '' && App\Services\ArchiveConfigService::safeFileName('my template?.md') === 'mytemplate.md', App\Services\ArchiveConfigService::safeFileName('..'));

@mkdir($GLOBALS['dataDir'] . '/archive_up_test/scripts', 0777, true);
file_put_contents($GLOBALS['dataDir'] . '/archive_up_test/scripts/run.js', "console.log('up');\n");
App\Services\ArchiveConfigService::saveUploads(['base' => '', 'upload_dirs' => [['id' => 'scripts', 'label' => 'Scripts', 'path' => 'archive_up_test/scripts', 'repo_prefix' => 'scripts']]]);
$archUpDirs = App\Services\GitHubService::repoUploadDirs();
test('archive config uploads roundtrip and resolve', isset($archUpDirs['Scripts']) && (string)$archUpDirs['Scripts']['prefix'] === 'scripts' && is_dir((string)$archUpDirs['Scripts']['abs']), json_encode($archUpDirs, JSON_UNESCAPED_UNICODE));

// 【历史档配置】页：viewer 被拒 / editor 渲染 / 保存与删除写入文件
$cfgViewerHtml = runRequest([], [], 'GET', $archEntryCookie, '/archive_config.php');
test('archive config page denied for viewer', strpos($cfgViewerHtml, 'forbidden: insufficient permission') !== false, substr($cfgViewerHtml, 0, 200));

$archEditorRole = db("SELECT id FROM roles WHERE name='editor'");
$archEditor = App\Repositories\UserRepository::create([
    'username' => 'archeditor',
    'password_hash' => password_hash('pass1234', PASSWORD_DEFAULT),
    'display_name' => 'Archive Editor',
    'status' => 'active',
]);
App\Repositories\UserRepository::setRoles($archEditor, [(int)$archEditorRole[0]['id']]);
$archEditorMac = substr(hash_hmac('sha256', 'auth|archeditor|' . $archExp, 'rbacsecret'), 0, 32);
$archEditorCookie = ['siteops_uid' => 'arche1', 'siteops_auth' => 'archeditor|' . $archExp . '|' . $archEditorMac];
$archCfgCsrf = substr(hash_hmac('sha256', 'csrf|arche1', App\Config::csrfSecret()), 0, 32);

$cfgEditorHtml = runRequest([], [], 'GET', $archEditorCookie, '/archive_config.php');
test('archive config page renders for editor', strpos($cfgEditorHtml, '历史档配置') !== false && strpos($cfgEditorHtml, 'section-proxies') !== false && strpos($cfgEditorHtml, 'section-accounts') !== false && strpos($cfgEditorHtml, 'section-templates') !== false && strpos($cfgEditorHtml, 'section-uploads') !== false && strpos($cfgEditorHtml, 'section-raw') !== false, substr($cfgEditorHtml, 0, 200));

$cfgSave = runRequest([], ['action' => 'save-item', 'section' => 'proxies', 'item_id' => '', 'name' => 'Test Proxy 2', 'url' => 'http://127.0.0.1:9999', 'csrf_token' => $archCfgCsrf], 'POST', $archEditorCookie, '/archive_config.php');
test('archive config saves proxy to file', strpos($cfgSave, '代理已新增：Test Proxy 2') !== false && strpos((string)@file_get_contents($archCfgDir . '/proxy.json'), '127.0.0.1:9999') !== false, substr($cfgSave, (int)strpos($cfgSave, 'alert-success'), 300));

$cfgBadUrl = runRequest([], ['action' => 'save-item', 'section' => 'proxies', 'name' => 'Bad', 'url' => 'ftp://bad', 'csrf_token' => $archCfgCsrf], 'POST', $archEditorCookie, '/archive_config.php');
test('archive config rejects bad proxy url', strpos($cfgBadUrl, '代理地址需形如') !== false && strpos((string)@file_get_contents($archCfgDir . '/proxy.json'), 'ftp://bad') === false, substr($cfgBadUrl, (int)strpos($cfgBadUrl, 'alert-danger'), 300));

$cfgDel = runRequest([], ['action' => 'delete-item', 'section' => 'proxies', 'item_id' => 'test-proxy-2', 'csrf_token' => $archCfgCsrf], 'POST', $archEditorCookie, '/archive_config.php');
test('archive config deletes proxy from file', strpos($cfgDel, '已删除配置项：test-proxy-2') !== false && strpos((string)@file_get_contents($archCfgDir . '/proxy.json'), 'test-proxy-2') === false, substr($cfgDel, (int)strpos($cfgDel, 'alert-success'), 300));

$cfgAcc = runRequest([], ['action' => 'save-item', 'section' => 'accounts', 'item_id' => '', 'name' => 'Main', 'username' => 'octo', 'token' => 'ghp_' . str_repeat('c', 20), 'csrf_token' => $archCfgCsrf], 'POST', $archEditorCookie, '/archive_config.php');
test('archive config saves account to file', strpos($cfgAcc, '账号已新增：Main') !== false && (string)(App\Services\ArchiveConfigService::accountById('main')['username'] ?? '') === 'octo', substr($cfgAcc, (int)strpos($cfgAcc, 'alert-success'), 300));

$cfgContent = runRequest([], ['action' => 'save-content', 'item_id' => 'my-template', 'content' => "# 归档 {{ARCHIVE_DATE}}\n", 'csrf_token' => $archCfgCsrf], 'POST', $archEditorCookie, '/archive_config.php');
test('archive config saves template body to md', strpos($cfgContent, '模板正文已保存') !== false && strpos((string)@file_get_contents(App\Services\ArchiveConfigService::templatesDir() . '/my-template.md'), '归档 {{ARCHIVE_DATE}}') !== false, substr($cfgContent, (int)strpos($cfgContent, 'alert-success'), 300));

$cfgBase = runRequest([], ['action' => 'save-base', 'base' => 'archive_up_test', 'csrf_token' => $archCfgCsrf], 'POST', $archEditorCookie, '/archive_config.php');
test('archive config saves upload base', strpos($cfgBase, '上传根目录已保存') !== false && (string)(App\Services\ArchiveConfigService::uploads()['base'] ?? '') === 'archive_up_test', substr($cfgBase, (int)strpos($cfgBase, 'alert-success'), 300));

// 原始 JSON 编辑（?raw=<kind> 展示 + action=save-json 整文件覆盖写入，结构不符/非法 JSON 拒绝）
$cfgRawPage = runRequest(['raw' => 'accounts'], [], 'GET', $archEditorCookie, '/archive_config.php');
test('archive config raw json page', strpos($cfgRawPage, 'section-raw') !== false && strpos($cfgRawPage, 'name="kind" value="accounts"') !== false && strpos($cfgRawPage, '&quot;accounts&quot;') !== false, substr($cfgRawPage, (int)strpos($cfgRawPage, 'section-raw'), 300));

$cfgJsonOk = runRequest([], ['action' => 'save-json', 'kind' => 'proxy', 'csrf_token' => $archCfgCsrf,
    'json' => '{"proxies":[{"id":"paste-proxy","name":"Paste","url":"socks5h://127.0.0.1:1081"}],"api_token":"tok-keep","extra_key":1}'], 'POST', $archEditorCookie, '/archive_config.php');
$cfgProxyRawFile = $archCfgDir . '/proxy.json';
$cfgProxyRaw = (string)@file_get_contents($cfgProxyRawFile);
test('archive config saves raw json', strpos($cfgJsonOk, '已保存原始 JSON：proxy.json') !== false && strpos($cfgProxyRaw, 'paste-proxy') !== false && strpos($cfgProxyRaw, 'tok-keep') !== false && strpos($cfgProxyRaw, 'extra_key') !== false, substr($cfgJsonOk, (int)strpos($cfgJsonOk, 'alert-'), 300));
test('archive config raw json roundtrip via service', (string)(App\Services\ArchiveConfigService::loadJson('proxy.json')['api_token'] ?? '') === 'tok-keep' && App\Services\ArchiveConfigService::proxyById('paste-proxy') === 'socks5h://127.0.0.1:1081', $cfgProxyRaw);

$cfgJsonBad = runRequest([], ['action' => 'save-json', 'kind' => 'proxy', 'csrf_token' => $archCfgCsrf, 'json' => '{oops'], 'POST', $archEditorCookie, '/archive_config.php');
test('archive config rejects invalid raw json', strpos($cfgJsonBad, 'JSON 格式错误') !== false && strpos((string)@file_get_contents($cfgProxyRawFile), 'paste-proxy') !== false, substr($cfgJsonBad, (int)strpos($cfgJsonBad, 'alert-danger'), 300));

$cfgJsonKey = runRequest([], ['action' => 'save-json', 'kind' => 'proxy', 'csrf_token' => $archCfgCsrf, 'json' => '{"other":[]}'], 'POST', $archEditorCookie, '/archive_config.php');
test('archive config rejects raw json missing key', strpos($cfgJsonKey, '顶层需包含数组键 &quot;proxies&quot;') !== false && strpos((string)@file_get_contents($cfgProxyRawFile), 'paste-proxy') !== false, substr($cfgJsonKey, (int)strpos($cfgJsonKey, 'alert-danger'), 300));

$cfgJsonKind = runRequest([], ['action' => 'save-json', 'kind' => 'evil', 'csrf_token' => $archCfgCsrf, 'json' => '{"a":[]}'], 'POST', $archEditorCookie, '/archive_config.php');
test('archive config rejects unknown json kind', strpos($cfgJsonKind, '未知配置文件：evil') !== false && !is_file($archCfgDir . '/evil.json'), substr($cfgJsonKind, (int)strpos($cfgJsonKind, 'alert-danger'), 200));

$cfgJsonTrav = runRequest([], ['action' => 'save-json', 'kind' => 'uploads', 'csrf_token' => $archCfgCsrf,
    'json' => '{"base":"upload","upload_dirs":[{"id":"x","label":"X","path":"../../etc","repo_prefix":"x"}]}'], 'POST', $archEditorCookie, '/archive_config.php');
test('archive config rejects raw json upload traversal', strpos($cfgJsonTrav, '不得包含 ..') !== false, substr($cfgJsonTrav, (int)strpos($cfgJsonTrav, 'alert-danger'), 260));

// 历史档页下拉读取文件化账号（选择后自动填入用户名与 Token）
$archPageAccounts = runRequest([], [], 'GET', $archEntryCookie, '/archive.php');
test('archive page lists file-based accounts', strpos($archPageAccounts, 'data-username="octo"') !== false, substr($archPageAccounts, (int)strpos($archPageAccounts, 'id="account_id"'), 400));

// 创建仓库时递归上传本地目录（GitHub API stub 覆盖 README 与文件 PUT）
$GLOBALS['__githubApiStub'] = [
    'POST https://api.github.com/user/repos' => ['code' => 201, 'body' => ['owner' => ['login' => 'octo'], 'name' => 'upload-repo', 'html_url' => 'https://github.com/octo/upload-repo']],
    'PUT https://api.github.com/repos/octo/upload-repo/contents/README.md' => ['code' => 200, 'body' => ['content' => ['html_url' => 'https://github.com/octo/upload-repo/blob/main/README.md']]],
    'PUT https://api.github.com/repos/octo/upload-repo/contents/scripts/' => ['code' => 200, 'body' => ['content' => ['html_url' => 'https://github.com/octo/upload-repo/blob/main/scripts/run.js']]],
];
$upHtml = runRequest([], [
    'action' => 'create', 'username' => 'octo', 'token' => 'ghp_' . str_repeat('d', 20),
    'repo_name' => 'upload-repo', 'site_name' => '示例站点',
    'archive_ts' => '20210102030405', 'archive_url' => 'http://example.com/',
    'archive_domain' => 'example.com', 'csrf_token' => $archCfgCsrf,
], 'POST', $archEditorCookie, '/archive.php');
test('archive create uploads local dirs to repo', strpos($upHtml, '仓库创建成功') !== false && strpos($upHtml, '全部上传成功') !== false && strpos($upHtml, 'scripts/') !== false, substr($upHtml, (int)strpos($upHtml, 'alert-success'), 500));
$repos2 = App\Services\ArchiveConfigService::repos();
test('archive create second repo recorded with editor', count($repos2) === 2 && (string)($repos2[0]['repo'] ?? '') === 'upload-repo' && (string)($repos2[0]['created_by'] ?? '') === 'archeditor', json_encode($repos2, JSON_UNESCAPED_UNICODE));
unset($GLOBALS['__githubApiStub']);

// 配置管理页不再有 DB 版 Wayback 代理（已迁移到文件化「历史档配置」）
$cfgListHtml = (string)runRequest([], [], 'GET', [], '/config_list.php');
test('config list has no wayback proxy card', strpos($cfgListHtml, 'waybackProxyCard') === false && strpos($cfgListHtml, '历史档配置') !== false, substr($cfgListHtml, (int)strpos($cfgListHtml, '历史档配置'), 200));
$cfgCtrlSrc = (string)file_get_contents($root . '/app/Controllers/ConfigController.php');
test('wayback proxy db handler removed', strpos($cfgCtrlSrc, 'save-wayback-proxy') === false && strpos($cfgCtrlSrc, 'handleWaybackProxySave') === false, $cfgCtrlSrc === '' ? 'empty' : 'present');
test('wayback proxy reads env only', strpos($archSvcSrc, "get('wayback_proxy'") === false && strpos($archSvcSrc, 'wayback_proxy') === false, 'found wayback_proxy in WaybackService');

// 【api/proxy.php】脚本向 config/proxy.json 追加代理（迁移自 wbm/proxy.php：X-API-Token 鉴权 + 幂等 upsert + 打码响应）
$pxCfgPath = App\Services\ArchiveConfigService::dir() . '/proxy.json';
$pxTok = 'pxtok' . substr(hash('sha256', 'proxy-api'), 0, 12);
$pxRun = function (array $post) use ($pxTok) {
    return runRequest([], $post, 'POST', [], '/api/proxy.php');
};

@unlink($pxCfgPath);
$pxNoFile = json_decode($pxRun(['token' => $pxTok, 'proxy' => 'user:pass@1.1.1.1:1080']), true);
test('api proxy fails without config file', is_array($pxNoFile) && empty($pxNoFile['ok']) && strpos((string)($pxNoFile['error'] ?? ''), '无法解析或不存在') !== false, json_encode($pxNoFile, JSON_UNESCAPED_UNICODE));

App\Services\ArchiveConfigService::saveJson('proxy.json', ['proxies' => []]);
$pxNoCfgTok = $pxRun(['token' => $pxTok, 'proxy' => 'user:pass@1.1.1.1:1080']);
test('api proxy rejects when api_token not configured', strpos($pxNoCfgTok, '未配置或 token 不匹配') !== false, $pxNoCfgTok);

App\Services\ArchiveConfigService::saveJson('proxy.json', [
    'proxies' => [['id' => 'clash-local', 'name' => 'Clash 本地（HTTP）', 'url' => 'http://127.0.0.1:7890']],
    'api_token' => $pxTok,
]);
$pxNoTok = $pxRun(['proxy' => 'user:pass@1.1.1.1:1080']);
test('api proxy requires token', strpos($pxNoTok, '缺少 API Token') !== false, $pxNoTok);
$pxBadTok = $pxRun(['token' => 'wrong-token', 'proxy' => 'user:pass@1.1.1.1:1080']);
test('api proxy rejects wrong token', strpos($pxBadTok, 'token 不匹配') !== false, $pxBadTok);

// 组合写法新增：无协议前缀默认 socks5h，id = p-<sha256 前12>，响应打码不含密码
$pxAdd = json_decode($pxRun(['token' => $pxTok, 'proxy' => 'user:secret@1.2.3.4:1080']), true);
$pxId = (string)($pxAdd['id'] ?? '');
test('api proxy adds combined proxy masked', is_array($pxAdd) && !empty($pxAdd['ok']) && (bool)($pxAdd['updated'] ?? true) === false
    && strpos($pxId, 'p-') === 0 && strlen($pxId) === 14
    && (string)($pxAdd['url'] ?? '') === 'socks5h://user:***@1.2.3.4:1080'
    && (string)($pxAdd['name'] ?? '') === '代理 1.2.3.4:1080'
    && strpos(json_encode($pxAdd, JSON_UNESCAPED_UNICODE), 'secret') === false, json_encode($pxAdd, JSON_UNESCAPED_UNICODE));
$pxFile = json_decode((string)@file_get_contents($pxCfgPath), true);
test('api proxy persists entry and keeps top keys', count((array)($pxFile['proxies'] ?? [])) === 2
    && (string)($pxFile['api_token'] ?? '') === $pxTok
    && (string)($pxFile['proxies'][1]['url'] ?? '') === 'socks5h://user:secret@1.2.3.4:1080'
    && (string)($pxFile['proxies'][0]['id'] ?? '') === 'clash-local', (string)@file_get_contents($pxCfgPath));

// 幂等：同 url 重复提交 → updated=false，不重复追加
$pxAgain = json_decode($pxRun(['token' => $pxTok, 'proxy' => 'user:secret@1.2.3.4:1080']), true);
$pxFile2 = json_decode((string)@file_get_contents($pxCfgPath), true);
test('api proxy idempotent same url', is_array($pxAgain) && (bool)($pxAgain['updated'] ?? true) === false && (string)($pxAgain['id'] ?? '') === $pxId && count((array)($pxFile2['proxies'] ?? [])) === 2, json_encode($pxAgain, JSON_UNESCAPED_UNICODE));

// 凭据轮换：同键不同密码 → updated=true、id 不变、文件更新 url
$pxRotate = json_decode($pxRun(['token' => $pxTok, 'proxy' => 'user:newpass@1.2.3.4:1080']), true);
$pxFile3 = json_decode((string)@file_get_contents($pxCfgPath), true);
test('api proxy rotates credentials without new id', is_array($pxRotate) && (bool)($pxRotate['updated'] ?? true) === true && (string)($pxRotate['id'] ?? '') === $pxId
    && count((array)($pxFile3['proxies'] ?? [])) === 2
    && (string)($pxFile3['proxies'][1]['url'] ?? '') === 'socks5h://user:newpass@1.2.3.4:1080'
    && (string)($pxRotate['url'] ?? '') === 'socks5h://user:***@1.2.3.4:1080', json_encode($pxRotate, JSON_UNESCAPED_UNICODE));

// 分开字段写法 + socks4a + 自定义名称
$pxFields = json_decode($pxRun(['token' => $pxTok, 'user' => 'su', 'pass' => 'sp', 'host' => '5.6.7.8', 'port' => '1081', 'scheme' => 'socks4a', 'name' => '海外 SOCKS4A']), true);
test('api proxy adds via separate fields', is_array($pxFields) && !empty($pxFields['ok']) && (string)($pxFields['name'] ?? '') === '海外 SOCKS4A' && (string)($pxFields['url'] ?? '') === 'socks4a://su:***@5.6.7.8:1081', json_encode($pxFields, JSON_UNESCAPED_UNICODE));

// 校验分支
$pxBadScheme = $pxRun(['token' => $pxTok, 'proxy' => 'ftp://1.2.3.4:21']);
test('api proxy rejects bad scheme', strpos($pxBadScheme, '不支持的协议 scheme：ftp') !== false, $pxBadScheme);
$pxBadPort = $pxRun(['token' => $pxTok, 'proxy' => 'socks5://1.2.3.4:0']);
test('api proxy rejects bad port', strpos($pxBadPort, '端口非法') !== false, $pxBadPort);
$pxHugePort = $pxRun(['token' => $pxTok, 'proxy' => 'socks5://1.2.3.4:99999']);
test('api proxy rejects unparseable port', strpos($pxHugePort, '无法解析代理地址') !== false, $pxHugePort);
$pxNoFields = $pxRun(['token' => $pxTok]);
test('api proxy requires host and port', strpos($pxNoFields, '缺少 host/port') !== false, $pxNoFields);
$pxAtHost = $pxRun(['token' => $pxTok, 'proxy' => 'socks5://a@b@c:1080']);
test('api proxy rejects host with at', strpos($pxAtHost, '格式非法') !== false || strpos($pxAtHost, '无法解析') !== false || strpos($pxAtHost, '用户名非法') !== false, $pxAtHost);

// JSON body 为空（Content-Type: application/json）→ 400；X-API-Token 头与 GET token 亦可传递
$_SERVER['CONTENT_TYPE'] = 'application/json';
$pxJsonEmpty = $pxRun(['token' => $pxTok]);
unset($_SERVER['CONTENT_TYPE']);
test('api proxy rejects empty json body', strpos($pxJsonEmpty, 'JSON body 解析失败') !== false, $pxJsonEmpty);

$_SERVER['HTTP_X_API_TOKEN'] = $pxTok;
$pxHeadTok = runRequest([], ['proxy' => 'user:hp@9.9.9.9:1080'], 'POST', [], '/api/proxy.php');
unset($_SERVER['HTTP_X_API_TOKEN']);
$pxHeadJ = json_decode($pxHeadTok, true);
test('api proxy accepts x-api-token header', is_array($pxHeadJ) && (string)($pxHeadJ['url'] ?? '') === 'socks5h://user:***@9.9.9.9:1080', $pxHeadTok);

$pxGetTok = runRequest(['token' => $pxTok], [], 'GET', [], '/api/proxy.php');
test('api proxy accepts token via get', strpos($pxGetTok, '缺少 host/port') !== false, $pxGetTok);

// 测试产生的项目根模板文件清理（templates/ 随项目提交，测试不得残留）
@unlink(App\Services\ArchiveConfigService::templatesDir() . '/my-template.md');
test('project templates dir keeps only shipped templates', !is_file(App\Services\ArchiveConfigService::templatesDir() . '/my-template.md') && is_file(App\Services\ArchiveConfigService::templatesDir() . '/waybackmachine-site.md'), App\Services\ArchiveConfigService::templatesDir());

echo "== rewrite management ==\n";
App\Repositories\TopicRepository::ensureTable();
db("DELETE FROM sitetopic WHERE status = 'rewrite'");
$rwLegacyDir = App\Services\RewriteService::jsonDir();
@mkdir($rwLegacyDir, 0755, true);
@unlink(App\Services\RewriteService::dataDir() . '/.migrated-to-sitetopic');
$rwLegacyId = '17920894836ad11d8b5e900991146720';
$rwLegacyRecord = [
    'ctx_id' => $rwLegacyId,
    'git_name' => 'rw-legacy',
    'domain' => 'rw-legacy.com',
    'keyword' => 'legacy rewrite kw',
    'pubdir' => 'article',
    'status' => 'enable',
    'lang' => 'en',
    'geo' => 'US',
    'lasttask' => '20260101',
];
file_put_contents($rwLegacyDir . '/' . $rwLegacyId . '.json', App\Services\TopicService::buildJson($rwLegacyRecord));
$rwLegacyAll = App\Services\RewriteService::all();
$rwLegacy = App\Services\RewriteService::byCtxId($rwLegacyId);
test('rewrite legacy files migrate into sitetopic as rewrite', is_array($rwLegacy) && $rwLegacy['status'] === 'rewrite' && is_file(App\Services\RewriteService::dataDir() . '/.migrated-to-sitetopic'), json_encode($rwLegacy, JSON_UNESCAPED_UNICODE));
test('rewrite legacy migration excludes migrated rows from topic list', App\Repositories\TopicRepository::search($rwLegacyId, 1, 20)['total'] === 0, json_encode($rwLegacyAll, JSON_UNESCAPED_UNICODE));
App\Services\RewriteService::deleteByCtxId($rwLegacyId);

$rwId = '17920894836ad11d8b5e900991146727';
$rwRecord = [
    'ctx_id' => $rwId,
    'git_name' => 'rw-site',
    'domain' => 'rw.com',
    'keyword' => 'rewrite kw',
    'pubdir' => 'article',
    'status' => 'enable',
    'lang' => 'en',
    'geo' => 'US',
    'lasttask' => '',
    'content' => '<p>rewrite kw body</p>',
];
$rwSaved = App\Services\RewriteService::saveRecord($rwRecord);
$rwRow = App\Repositories\TopicRepository::byCtxId($rwId);
test('rewrite save inserts sitetopic row with status rewrite', is_array($rwRow) && $rwRow['status'] === 'rewrite' && $rwSaved['status'] === 'rewrite', json_encode($rwRow, JSON_UNESCAPED_UNICODE));
$rwExpected = array_merge($rwRecord, ['status' => 'rewrite']);
$rwExpectedJson = json_decode(App\Services\TopicService::buildJson($rwExpected), true);
$rwExpectedJson['content'] = ['html' => ['<p>rewrite kw body</p>']];
$rwDecoded = is_array($rwRow) ? json_decode((string)$rwRow['json'], true) : null;
test('rewrite json matches topic json plus content', is_array($rwDecoded) && $rwDecoded == $rwExpectedJson, is_array($rwRow) ? (string)$rwRow['json'] : '');
$rwKeys = is_array($rwDecoded) ? array_keys($rwDecoded) : [];
$rwExpectedKeys = array_merge(App\Services\RewriteService::FIELDS, ['content']);
sort($rwKeys);
sort($rwExpectedKeys);
test('rewrite json keys equal topic json fields plus content', is_array($rwDecoded) && $rwKeys === $rwExpectedKeys, implode(',', is_array($rwDecoded) ? array_keys($rwDecoded) : []));

$rwPostId = '17920894836ad11d8b5e900991146728';
$rwHtml = runRequest([], [
    'post_uuid' => $rwPostId,
    'post_keyword' => 'rewrite ui kw',
    'post_gitname' => 'rw-ui',
    'post_domain' => 'rw-ui.com',
    'post_lang' => 'ja',
    'post_geo' => 'JP',
    'post_pubdir' => 'article',
    'post_status' => 'enable',
    'post_lasttask' => '',
    'post_ckeditor_contents' => '<p>Rewrite UI body</p>',
    'setupNum' => 'ckeditorFormated',
    'csrf_token' => 'uivision-key-1',
], 'POST', [], '/rewriteops.php');
$rwPostRow = App\Repositories\TopicRepository::byCtxId($rwPostId);
$rwPostJson = is_array($rwPostRow) ? json_decode((string)$rwPostRow['json'], true) : null;
test('rewriteops POST saves sitetopic rewrite and renders confirm', is_array($rwPostRow) && $rwPostRow['status'] === 'rewrite' && strpos($rwHtml, $rwPostId) !== false && strpos($rwHtml, 'rewrite ui kw') !== false, substr($rwHtml, 0, 200));
test('rewriteops POST stores content html', is_array($rwPostJson) && ($rwPostJson['content']['html'] ?? null) === ['<p>Rewrite UI body</p>'], json_encode($rwPostJson, JSON_UNESCAPED_UNICODE));
$rwEditHtml = runRequest(['eid' => $rwPostId], [], 'GET', [], '/rewriteops.php');
test('rewriteops edit preloads content html', strpos($rwEditHtml, 'id="post_ckeditor_contents"') !== false && strpos($rwEditHtml, 'Rewrite UI body') !== false && strpos($rwEditHtml, 'js/ckeditor5/ckeditor5.css') !== false, substr($rwEditHtml, 0, 200));
test('rewrite editor matches article_new ckeditor config and ui', strpos($rwEditHtml, 'findAndReplace') !== false && strpos($rwEditHtml, 'imageUpload') !== false && strpos($rwEditHtml, 'ImgBBUploadAdapterPlugin') !== false && strpos($rwEditHtml, 'balloonToolbar') !== false && strpos($rwEditHtml, 'word-count') !== false && strpos($rwEditHtml, 'list2number') !== false, substr($rwEditHtml, 0, 200));
$rwFallbackId = '17920894836ad11d8b5e900991146734';
$rwFallbackFile = $dataDir . '/rewrite_source_fallback.txt';
$rwFallbackJson = json_encode([
    'url' => 'https://fallback.example/post/1',
    'title' => ['text' => ['Fallback Source Title']],
    'content' => ['text' => ['<p>Source fallback body</p>']],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
file_put_contents($rwFallbackFile, $rwFallbackId . '|https://fallback.example/post/1|' . $rwFallbackJson . "\n");
App\Services\RewriteService::saveRecord([
    'ctx_id' => $rwFallbackId,
    'git_name' => 'rw-fallback',
    'domain' => 'fallback.example',
    'keyword' => 'Fallback rewrite',
    'pubdir' => 'article',
    'status' => 'enable',
    'lang' => 'en',
    'geo' => 'US',
    'lasttask' => '',
    'content' => '',
]);
$rwFallback = App\Services\RewriteService::byCtxId($rwFallbackId, [$rwFallbackFile]);
test('rewrite edit backfills missing content from source list', is_array($rwFallback) && ($rwFallback['content'] ?? '') === '<p>Source fallback body</p>', json_encode($rwFallback, JSON_UNESCAPED_UNICODE));
App\Services\RewriteService::deleteByCtxId($rwFallbackId);
@unlink($rwFallbackFile);
test('rewrite confirm no longer exposes json file path', strpos($rwHtml, 'rewritedatas/json/') === false && strpos($rwHtml, 'sitetopic (status=rewrite)') !== false, substr($rwHtml, 0, 200));
App\Services\RewriteService::deleteByCtxId($rwPostId);

db("INSERT INTO sitetopic (ctx_id, git_name, domain, keyword, pubdir, status, lang, geo, lasttask, json, time) VALUES ('RWNORMAL001', 'rw-normal', 'rw-normal.com', 'normal hidden kw', 'article', 'enable', 'en', 'US', '', '{}', '2026-01-01 00:00:00')");
$rwAll = App\Services\RewriteService::all();
$rwAllIds = array_column($rwAll, 'ctx_id');
test('rewrite all only returns status rewrite', in_array($rwId, $rwAllIds, true) && !in_array('RWNORMAL001', $rwAllIds, true), json_encode($rwAllIds));

resetRequest();
$_GET = ['t' => 'all', 'csrf_token' => 'uivision-key-1'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$rwOut = runRequest(['t' => 'all', 'csrf_token' => 'uivision-key-1'], [], 'GET', [], '/api/rewritetask.php');
$rwParts = explode('|', trim($rwOut));
test('rewritetask t=all returns pipe-delimited topic-shaped rewrite line', count($rwParts) === 8 && $rwParts[0] === $rwId && strpos($rwOut, 'rewrite kw') !== false, $rwOut);
test('rewritetask output includes content html', strpos($rwOut, 'rewrite kw body') !== false, $rwOut);
$rwAfter = App\Services\RewriteService::byCtxId($rwId);
test('rewritetask marks lasttask=today in sitetopic', is_array($rwAfter) && ($rwAfter['lasttask'] ?? '') === date('Ymd'), json_encode($rwAfter));
test('rewritetask preserves rewrite content html', is_array($rwAfter) && ($rwAfter['content'] ?? '') === '<p>rewrite kw body</p>', json_encode($rwAfter));
$rwAllAgain = runRequest(['t' => 'all', 'csrf_token' => 'uivision-key-1'], [], 'GET', [], '/api/rewritetask.php');
$rwAllAgainParts = explode('|', trim($rwAllAgain));
test('rewritetask t=all returns handled-today record as lowest priority', count($rwAllAgainParts) === 8 && $rwAllAgainParts[0] === $rwId, $rwAllAgain);
$rwSpecific = runRequest(['t' => $rwId, 'csrf_token' => 'uivision-key-1'], [], 'GET', [], '/api/rewritetask.php');
$rwSpecificParts = explode('|', trim($rwSpecific));
test('rewritetask specific t returns handled-today record as lowest priority', count($rwSpecificParts) === 8 && $rwSpecificParts[0] === $rwId, $rwSpecific);
$rwContentOut = runRequest(['t' => 'rewrite kw body', 'csrf_token' => 'uivision-key-1'], [], 'GET', [], '/api/rewritetask.php');
$rwContentParts = explode('|', trim($rwContentOut));
test('rewritetask matches json content', count($rwContentParts) === 8 && $rwContentParts[0] === $rwId, $rwContentOut);
$rwNormalTask = runRequest(['t' => 'RWNORMAL001', 'csrf_token' => 'uivision-key-1'], [], 'GET', [], '/api/rewritetask.php');
test('rewritetask does not expose enable topics', trim($rwNormalTask) === '', $rwNormalTask);

$rwLimitIds = [];
for ($i = 0; $i < 25; $i++) {
    $limitCtxId = sprintf('RWLIMIT%03d', $i);
    $rwLimitIds[] = $limitCtxId;
    App\Services\RewriteService::saveRecord([
        'ctx_id' => $limitCtxId,
        'git_name' => 'rw-limit',
        'domain' => 'rw-limit.example',
        'keyword' => 'rewrite limit twenty kw',
        'pubdir' => 'article',
        'status' => 'rewrite',
        'lang' => 'en',
        'geo' => 'US',
        'lasttask' => '',
        'content' => '<p>limit twenty body</p>',
    ]);
}
$rwLimitOld = [];
for ($i = 0; $i < 5; $i++) {
    $rwLimitOld[sprintf('RWLIMIT%03d', $i)] = true;
}
$rwLimitOkay = true;
$rwLimitLast = '';
for ($run = 0; $run < 30; $run++) {
    $limitRecord = App\Services\RewriteService::nextTask('rewrite limit twenty kw');
    $rwLimitLast = is_array($limitRecord) ? (string)($limitRecord['ctx_id'] ?? '') : 'null';
    if (!is_array($limitRecord) || isset($rwLimitOld[$rwLimitLast])) {
        $rwLimitOkay = false;
        break;
    }
}
test('rewritetask nextTask limits candidates to latest 20', $rwLimitOkay, $rwLimitLast);
foreach ($rwLimitIds as $limitCtxId) {
    App\Services\RewriteService::deleteByCtxId($limitCtxId);
}

$rwPriorityHandledId = '17920894836ad11d8b5e900991146735';
$rwPriorityPendingId = '17920894836ad11d8b5e900991146736';
App\Services\RewriteService::saveRecord([
    'ctx_id' => $rwPriorityHandledId,
    'git_name' => 'rw-priority-handled',
    'domain' => 'rw-priority.com',
    'keyword' => 'handled today kw',
    'pubdir' => 'article',
    'status' => 'rewrite',
    'lang' => 'en',
    'geo' => 'US',
    'lasttask' => date('Ymd'),
    'content' => '<p>handled today</p>',
]);
App\Services\RewriteService::saveRecord([
    'ctx_id' => $rwPriorityPendingId,
    'git_name' => 'rw-priority-pending',
    'domain' => 'rw-priority.com',
    'keyword' => 'pending kw',
    'pubdir' => 'article',
    'status' => 'rewrite',
    'lang' => 'en',
    'geo' => 'US',
    'lasttask' => date('Ymd', strtotime('-1 day')),
    'content' => '<p>pending body</p>',
]);
$rwPriorityOut = runRequest(['t' => 'all', 'csrf_token' => 'uivision-key-1'], [], 'GET', [], '/api/rewritetask.php');
$rwPriorityParts = explode('|', trim($rwPriorityOut));
test('rewritetask prefers pending over handled-today records', count($rwPriorityParts) === 8 && $rwPriorityParts[0] === $rwPriorityPendingId, $rwPriorityOut);
App\Services\RewriteService::deleteByCtxId($rwPriorityHandledId);
App\Services\RewriteService::deleteByCtxId($rwPriorityPendingId);

$rwSetLasttask = function (string $lasttask) use ($rwId): void {
    $record = App\Services\RewriteService::byCtxId($rwId);
    if (is_array($record)) {
        App\Services\RewriteService::saveRecord(array_merge($record, ['lasttask' => $lasttask]));
    }
};
$rwSetLasttask('20200101');
$rwTopicStatus = runRequest(['t' => 'all', 'status' => 'rewrite', 'csrf_token' => 'uivision-key-1'], [], 'GET', [], '/api/topic_task.php');
$rwTopicParts = explode('|', trim($rwTopicStatus));
test('topic_task supports pending rewrite when lasttask is not today', count($rwTopicParts) === 8 && $rwTopicParts[0] === $rwId && $rwTopicParts[2] === 'rewrite' && strpos($rwTopicStatus, 'rewrite kw body') !== false, $rwTopicStatus);
$rwSetLasttask('20200101');
$rwTopicAlias = runRequest(['t' => 'all', 'status' => 'rewrite', 'csrf_token' => 'uivision-key-1'], [], 'GET', [], '/api/topictask.php');
test('topictask alias supports pending rewrite', trim($rwTopicAlias) === trim($rwTopicStatus), $rwTopicAlias);
$rwTopicAliasAgain = runRequest(['t' => 'all', 'status' => 'rewrite', 'csrf_token' => 'uivision-key-1'], [], 'GET', [], '/api/topictask.php');
$rwTopicAliasAgainParts = explode('|', trim($rwTopicAliasAgain));
test('topictask alias returns handled-today rewrite as lowest priority', count($rwTopicAliasAgainParts) === 8 && $rwTopicAliasAgainParts[0] === $rwId, $rwTopicAliasAgain);
$rwSetLasttask('20200101');
$rwTopicJsonOut = runRequest(['t' => 'all', 'status' => 'rewrite', 'format' => 'json', 'csrf_token' => 'uivision-key-1'], [], 'GET', [], '/api/topic_task.php');
$rwTopicJson = json_decode($rwTopicJsonOut, true);
test('topic_task rewrite format json returns content', is_array($rwTopicJson) && ($rwTopicJson['ctx_id'] ?? '') === $rwId && ($rwTopicJson['status'] ?? '') === 'rewrite' && is_array($rwTopicJson['json'] ?? null) && ($rwTopicJson['json']['content']['html'][0] ?? '') === '<p>rewrite kw body</p>', $rwTopicJsonOut);
$rwSetLasttask('20200101');
$rwAliasJsonOut = runRequest(['t' => 'all', 'format' => 'json', 'csrf_token' => 'uivision-key-1'], [], 'GET', [], '/api/rewritetask.php');
$rwAliasJson = json_decode($rwAliasJsonOut, true);
test('rewritetask alias supports format json', is_array($rwAliasJson) && ($rwAliasJson['ctx_id'] ?? '') === $rwId && ($rwAliasJson['status'] ?? '') === 'rewrite', $rwAliasJsonOut);
$rwBadStatus = runRequest(['t' => 'all', 'status' => 'running', 'csrf_token' => 'uivision-key-1'], [], 'GET', [], '/api/topic_task.php');
test('topic_task rejects unsupported status', strpos($rwBadStatus, 'FAIL: invalid status') !== false, $rwBadStatus);

$rwMissing = runRequest([], [], 'GET', [], '/api/rewritetask.php');
test('rewritetask missing t returns 400', strpos($rwMissing, 'FAIL: t parameter required') !== false, $rwMissing);

$rwList = json_decode(runRequest(['format' => 'json'], [], 'GET', [], '/rewritelist.php'), true);
test('rewritelist json returns rewrite records', is_array($rwList) && ($rwList['total'] ?? 0) === 1 && ($rwList['rows'][0]['ctx_id'] ?? '') === $rwId, json_encode($rwList, JSON_UNESCAPED_UNICODE));
$rwListSearch = json_decode(runRequest(['format' => 'json', 'search' => 'rw.com'], [], 'GET', [], '/rewritelist.php'), true);
test('rewritelist search filters records', is_array($rwListSearch) && ($rwListSearch['total'] ?? 0) === 1, json_encode($rwListSearch, JSON_UNESCAPED_UNICODE));
$rwListEmpty = json_decode(runRequest(['format' => 'json', 'search' => 'no-such-rewrite'], [], 'GET', [], '/rewritelist.php'), true);
test('rewritelist search returns empty', is_array($rwListEmpty) && ($rwListEmpty['total'] ?? -1) === 0, json_encode($rwListEmpty, JSON_UNESCAPED_UNICODE));
$rwListHtml = runRequest([], [], 'GET', [], '/rewritelist.php');
test('rewritelist page renders table', strpos($rwListHtml, '改写列表') !== false && strpos($rwListHtml, 'rewritelist.php') !== false && strpos($rwListHtml, 'id="table"') !== false, substr($rwListHtml, 0, 200));
$rwAdminName = App\Repositories\UserRepository::findByUsername('seedadmin') !== null ? 'seedadmin' : 'admin';
$rwAdminCookie = ['siteops_uid' => 'rwadmin1', 'siteops_auth' => App\Support\Security::buildAuthCookie($rwAdminName, time() + 3600)];
$rwListEditorHtml = runRequest([], [], 'GET', $rwAdminCookie, '/rewritelist.php');
test('rewritelist batch delete controls rendered', strpos($rwListEditorHtml, 'rewriteBatchDelBtn') !== false && strpos($rwListEditorHtml, 'rewriteBatchDeleteModal') !== false && strpos($rwListEditorHtml, 'checkbox: true') !== false && strpos($rwListEditorHtml, 'action=delete-rewrites') !== false && strpos($rwListEditorHtml, 'onCheckAll: rewriteBatchUpdateBar') !== false, substr($rwListEditorHtml, 0, 200));
$rwFilesConfig = App\Config::baseKey('rewrite_files', []);
$rwFirstFile = is_array($rwFilesConfig) && count($rwFilesConfig) > 0 ? (string)reset($rwFilesConfig) : '';
test('rewritelist import exposes configured rewrite_files', $rwFirstFile !== '' && strpos($rwListEditorHtml, '<select class="form-control" id="rewriteImportPath"') !== false && strpos($rwListEditorHtml, $rwFirstFile) !== false, $rwFirstFile . ' / ' . substr($rwListEditorHtml, 0, 80));
test('rewritelist import exposes siteops publish domain picker', strpos($rwListEditorHtml, 'id="rewriteImportDomain"') !== false && strpos($rwListEditorHtml, '发布到域名') !== false, substr($rwListEditorHtml, 0, 80));
test('rewritelist import exposes language and region selectors', strpos($rwListEditorHtml, 'id="rewriteImportLang"') !== false && strpos($rwListEditorHtml, 'id="rewriteImportGeo"') !== false, substr($rwListEditorHtml, 0, 80));
test('rewritelist import domain options carry site locale defaults', strpos($rwListEditorHtml, 'data-lang=') !== false && strpos($rwListEditorHtml, 'data-geo=') !== false && strpos($rwListEditorHtml, 'syncImportLocale') !== false, substr($rwListEditorHtml, 0, 80));
$rwSiteLocale = App\Services\RewriteService::siteLanguageGeo(['languages' => 'zh,en', 'json' => '{}']);
test('rewrite site locale defaults use first configured language', $rwSiteLocale === ['zh', 'CN'], json_encode($rwSiteLocale));

$rwImportId = '17920894836ad11d8b5e900991146731';
$rwImportUrl = 'https://www.example-rewrite.com/post/1';
$rwImportFile = $dataDir . '/rewrite_article_list.txt';
$rwImportJson = json_encode([
    'pubdir' => 'article',
    'url' => $rwImportUrl,
    'lang' => 'ja',
    'title' => ['text' => ['Imported Article Title']],
    'content' => ['html' => ['<p>Imported body</p>']],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
file_put_contents($rwImportFile, $rwImportId . '|' . $rwImportUrl . '|' . $rwImportJson . "\n");
$rwImport = json_decode(runRequest([], ['action' => 'import-articles', 'import_path' => $rwImportFile, 'csrf_token' => 'uivision-key-1'], 'POST', [], '/rewritelist.php'), true);
$rwImported = App\Services\RewriteService::byCtxId($rwImportId);
test('rewritelist imports article list file', is_array($rwImport) && !empty($rwImport['rows'][0]['ok']) && ($rwImport['rows'][0]['imported'] ?? 0) === 1 && is_array($rwImported), json_encode($rwImport, JSON_UNESCAPED_UNICODE));
test('rewrite import maps article fields and status rewrite', is_array($rwImported) && $rwImported['keyword'] === 'Imported Article Title' && $rwImported['domain'] === 'www.example-rewrite.com' && $rwImported['lang'] === 'ja' && $rwImported['geo'] === 'JP' && $rwImported['pubdir'] === 'article' && $rwImported['status'] === 'rewrite' && $rwImported['content'] === '<p>Imported body</p>', json_encode($rwImported, JSON_UNESCAPED_UNICODE));
$rwImportUpdateJson = json_encode([
    'pubdir' => 'article',
    'url' => $rwImportUrl,
    'lang' => 'en',
    'geo' => 'US',
    'title' => ['text' => ['Updated Imported Article Title']],
    'content' => ['html' => ['<p>Updated body</p>']],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
file_put_contents($rwImportFile, $rwImportId . '|' . $rwImportUrl . '|' . $rwImportUpdateJson . "\n");
$rwImportAgain = json_decode(runRequest([], ['action' => 'import-articles', 'import_path' => $rwImportFile, 'csrf_token' => 'uivision-key-1'], 'POST', [], '/rewritelist.php'), true);
$rwImportedAgain = App\Services\RewriteService::byCtxId($rwImportId);
test('rewrite import updates existing ctx_id', is_array($rwImportAgain) && !empty($rwImportAgain['rows'][0]['ok']) && ($rwImportAgain['rows'][0]['imported'] ?? -1) === 0 && ($rwImportAgain['rows'][0]['updated'] ?? 0) === 1, json_encode($rwImportAgain, JSON_UNESCAPED_UNICODE));
test('rewrite import overwrites existing lang geo and keyword', is_array($rwImportedAgain) && $rwImportedAgain['lang'] === 'en' && $rwImportedAgain['geo'] === 'US' && $rwImportedAgain['keyword'] === 'Updated Imported Article Title' && $rwImportedAgain['content'] === '<p>Updated body</p>', json_encode($rwImportedAgain, JSON_UNESCAPED_UNICODE));
$rwNormalImportFile = $dataDir . '/rewrite_article_normal_list.txt';
$rwNormalImportJson = json_encode([
    'pubdir' => 'article',
    'url' => 'https://rw-normal.com/post/1',
    'lang' => 'ja',
    'geo' => 'JP',
    'title' => ['text' => ['should not overwrite']],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
file_put_contents($rwNormalImportFile, 'RWNORMAL001|https://rw-normal.com/post/1|' . $rwNormalImportJson . "\n");
$rwNormalImport = json_decode(runRequest([], ['action' => 'import-articles', 'import_path' => $rwNormalImportFile, 'csrf_token' => 'uivision-key-1'], 'POST', [], '/rewritelist.php'), true);
$rwNormalAfter = App\Repositories\TopicRepository::byCtxId('RWNORMAL001');
test('rewrite import does not overwrite non-rewrite topic', is_array($rwNormalImport) && ($rwNormalImport['rows'][0]['updated'] ?? -1) === 0 && ($rwNormalImport['rows'][0]['skipped'] ?? 0) === 1 && is_array($rwNormalAfter) && $rwNormalAfter['keyword'] === 'normal hidden kw' && $rwNormalAfter['lang'] === 'en' && $rwNormalAfter['geo'] === 'US', json_encode($rwNormalImport, JSON_UNESCAPED_UNICODE));
App\Services\RewriteService::deleteByCtxId($rwImportId);
@unlink($rwNormalImportFile);

App\Repositories\SiteRepository::upsertByDomain([
    'ctx_id' => 'RWPUBSITE1',
    'git_name' => 'rw-publish',
    'domain' => 'publish-rewrite.com',
    'site_title' => 'Rewrite Publish',
    'languages' => 'ja',
    'status' => 'enable',
]);
$rwTargetId = '17920894836ad11d8b5e900991146732';
$rwTargetUrl = 'https://source-article.example/post/2';
$rwTargetFile = $dataDir . '/rewrite_article_target_list.txt';
$rwTargetJson = json_encode([
    'pubdir' => 'article',
    'url' => $rwTargetUrl,
    'title' => ['text' => ['Targeted Rewrite Title']],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$rwTargetKeepId = '17920894836ad11d8b5e900991146733';
$rwTargetKeepJson = json_encode([
    'pubdir' => 'article',
    'url' => 'https://source-article.example/post/3',
    'lang' => 'en',
    'geo' => 'US',
    'title' => ['text' => ['Keep Source Language Title']],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
file_put_contents($rwTargetFile, $rwTargetId . '|' . $rwTargetUrl . '|' . $rwTargetJson . "\n" . $rwTargetKeepId . '|https://source-article.example/post/3|' . $rwTargetKeepJson . "\n");
$rwTargetImport = json_decode(runRequest([], ['action' => 'import-articles', 'import_path' => $rwTargetFile, 'publish_domain' => 'publish-rewrite.com', 'csrf_token' => 'uivision-key-1'], 'POST', [], '/rewritelist.php'), true);
$rwTargetRow = App\Services\RewriteService::byCtxId($rwTargetId);
$rwTargetKeepRow = App\Services\RewriteService::byCtxId($rwTargetKeepId);
test('rewrite import applies selected siteops git_name', is_array($rwTargetRow) && $rwTargetRow['git_name'] === 'rw-publish', json_encode($rwTargetRow, JSON_UNESCAPED_UNICODE));
test('rewrite import applies selected siteops domain', is_array($rwTargetRow) && $rwTargetRow['domain'] === 'publish-rewrite.com' && $rwTargetRow['keyword'] === 'Targeted Rewrite Title' && $rwTargetRow['status'] === 'rewrite', json_encode($rwTargetRow, JSON_UNESCAPED_UNICODE));
test('rewrite import defaults missing lang to site language', is_array($rwTargetRow) && $rwTargetRow['lang'] === 'ja', json_encode($rwTargetRow, JSON_UNESCAPED_UNICODE));
test('rewrite import defaults missing geo to site region', is_array($rwTargetRow) && $rwTargetRow['geo'] === 'JP', json_encode($rwTargetRow, JSON_UNESCAPED_UNICODE));
test('rewrite import keeps explicitly set lang and geo', is_array($rwTargetKeepRow) && $rwTargetKeepRow['lang'] === 'en' && $rwTargetKeepRow['geo'] === 'US', json_encode($rwTargetKeepRow, JSON_UNESCAPED_UNICODE));
test('rewrite import reports selected publish target', is_array($rwTargetImport) && strpos((string)($rwTargetImport['rows'][0]['message'] ?? ''), 'publish-rewrite.com(rw-publish)') !== false, json_encode($rwTargetImport, JSON_UNESCAPED_UNICODE));
$rwTargetOverride = json_decode(runRequest([], ['action' => 'import-articles', 'import_path' => $rwTargetFile, 'publish_domain' => 'publish-rewrite.com', 'import_lang' => 'ko', 'import_geo' => 'KR', 'csrf_token' => 'uivision-key-1'], 'POST', [], '/rewritelist.php'), true);
$rwTargetOverrideRow = App\Services\RewriteService::byCtxId($rwTargetId);
$rwTargetKeepOverrideRow = App\Services\RewriteService::byCtxId($rwTargetKeepId);
test('rewrite import applies selected language and region override', is_array($rwTargetOverrideRow) && $rwTargetOverrideRow['lang'] === 'ko' && $rwTargetOverrideRow['geo'] === 'KR' && is_array($rwTargetKeepOverrideRow) && $rwTargetKeepOverrideRow['lang'] === 'ko' && $rwTargetKeepOverrideRow['geo'] === 'KR', json_encode([$rwTargetOverrideRow, $rwTargetKeepOverrideRow], JSON_UNESCAPED_UNICODE));
test('rewrite import reports selected optimization locale', is_array($rwTargetOverride) && strpos((string)($rwTargetOverride['rows'][0]['message'] ?? ''), '优化语言 ko') !== false && strpos((string)($rwTargetOverride['rows'][0]['message'] ?? ''), '地区 KR') !== false, json_encode($rwTargetOverride, JSON_UNESCAPED_UNICODE));
$rwTargetInvalid = json_decode(runRequest([], ['action' => 'import-articles', 'import_path' => $rwTargetFile, 'publish_domain' => 'missing-rewrite-site.com', 'csrf_token' => 'uivision-key-1'], 'POST', [], '/rewritelist.php'), true);
test('rewrite import rejects unknown publish domain', is_array($rwTargetInvalid) && ($rwTargetInvalid['rows'][0]['ok'] ?? true) === false && strpos((string)($rwTargetInvalid['rows'][0]['message'] ?? ''), 'siteops') !== false, json_encode($rwTargetInvalid, JSON_UNESCAPED_UNICODE));
App\Services\RewriteService::deleteByCtxId($rwTargetId);
App\Services\RewriteService::deleteByCtxId($rwTargetKeepId);
$rwPubSiteRow = App\Repositories\SiteRepository::byDomain('publish-rewrite.com');
if (is_array($rwPubSiteRow)) {
    App\Repositories\SiteRepository::deleteByCtxId($rwPubSiteRow['ctx_id']);
}

$rwDelId = '17920894836ad11d8b5e900991146730';
App\Services\RewriteService::saveRecord(array_merge($rwRecord, ['ctx_id' => $rwDelId, 'keyword' => 'delete me', 'lasttask' => '']));
$rwDel = json_decode(runRequest([], ['action' => 'delete-rewrite', 'ctx_id' => $rwDelId, 'csrf_token' => 'uivision-key-1'], 'POST', [], '/rewritelist.php'), true);
test('rewritelist delete removes rewrite row', is_array($rwDel) && !empty($rwDel['rows'][0]['ok']) && App\Repositories\TopicRepository::byCtxId($rwDelId) === null, json_encode($rwDel, JSON_UNESCAPED_UNICODE));
test('rewrite service refuses to delete non-rewrite topic', !App\Services\RewriteService::deleteByCtxId('RWNORMAL001') && App\Repositories\TopicRepository::byCtxId('RWNORMAL001') !== null, 'RWNORMAL001');

$rwBatchDel1 = '17920894836ad11d8b5e900991146731';
$rwBatchDel2 = '17920894836ad11d8b5e900991146732';
App\Services\RewriteService::saveRecord(array_merge($rwRecord, ['ctx_id' => $rwBatchDel1, 'keyword' => 'batch delete one', 'lasttask' => '']));
App\Services\RewriteService::saveRecord(array_merge($rwRecord, ['ctx_id' => $rwBatchDel2, 'keyword' => 'batch delete two', 'lasttask' => '']));
$rwBatchDel = json_decode(runRequest([], ['action' => 'delete-rewrites', 'ctx_ids' => $rwBatchDel1 . ',' . $rwBatchDel2 . ',MISSING-RW-BATCH,RWNORMAL001', 'csrf_token' => 'uivision-key-1'], 'POST', [], '/rewritelist.php'), true);
$rwBatchDelRow = is_array($rwBatchDel) ? ($rwBatchDel['rows'][0] ?? []) : [];
test('rewritelist batch delete removes selected rewrite rows', is_array($rwBatchDel) && !empty($rwBatchDelRow['ok']) && ($rwBatchDelRow['deleted'] ?? -1) === 2 && ($rwBatchDelRow['missing'] ?? -1) === 2 && App\Repositories\TopicRepository::byCtxId($rwBatchDel1) === null && App\Repositories\TopicRepository::byCtxId($rwBatchDel2) === null, json_encode($rwBatchDel, JSON_UNESCAPED_UNICODE));
test('rewritelist batch delete keeps non-rewrite topic', App\Repositories\TopicRepository::byCtxId('RWNORMAL001') !== null, 'RWNORMAL001');
$rwBatchDelEmpty = json_decode(runRequest([], ['action' => 'delete-rewrites', 'ctx_ids' => '', 'csrf_token' => 'uivision-key-1'], 'POST', [], '/rewritelist.php'), true);
test('rewritelist batch delete rejects empty selection', is_array($rwBatchDelEmpty) && ($rwBatchDelEmpty['rows'][0]['ok'] ?? true) === false, json_encode($rwBatchDelEmpty, JSON_UNESCAPED_UNICODE));

App\Repositories\TopicRepository::export();
$rwExport = (string)@file_get_contents($dataDir . '/topic_monitor_list.txt');
test('topic export excludes rewrite rows', strpos($rwExport, 'rewrite kw') === false, substr($rwExport, 0, 200));

resetRequest();
$_POST = [
    'post_uuid' => $rwId,
    'post_keyword' => 'rewrite kw',
    'post_gitname' => 'rw-site',
    'post_status' => 'enable',
    'csrf_token' => 'uivision-key-1',
];
$_SERVER['REQUEST_METHOD'] = 'POST';
$rwTransitionOut = runApiEndpoint(dirname(__DIR__) . '/api/topic_ops.php');
$rwTransition = json_decode($rwTransitionOut, true);
test('topic_ops transitions rewrite row to enable', is_array($rwTransition) && $rwTransition['ok'] === true && ($rwTransition['updated'] ?? 0) === 1 && ($rwTransition['rows'][0]['ctx_id'] ?? '') === $rwId && ($rwTransition['rows'][0]['status'] ?? '') === 'enable', $rwTransitionOut);
test('rewrite row becomes normal topic after status enable', App\Services\RewriteService::byCtxId($rwId) === null && App\Repositories\TopicRepository::search('rewrite kw', 1, 20)['total'] === 1, json_encode(App\Repositories\TopicRepository::search('rewrite kw', 1, 20), JSON_UNESCAPED_UNICODE));
test('rewrite service refuses to delete row after status enable', !App\Services\RewriteService::deleteByCtxId($rwId), '');
App\Repositories\TopicRepository::export();
$rwExportEnabled = (string)@file_get_contents($dataDir . '/topic_monitor_list.txt');
test('topic export includes row after status enable', strpos($rwExportEnabled, 'rewrite kw') !== false, substr($rwExportEnabled, 0, 200));
db("DELETE FROM sitetopic WHERE ctx_id IN ('{$rwId}', 'RWNORMAL001')");

echo "== publish list search by pubdomain ==\n";
App\Repositories\AigcStatusRepository::ensureTable();
db("DELETE FROM aigc_status WHERE ctx_id IN ('PUBSEARCH-DOMAIN1','PUBSEARCH-DOMAIN2','PUBSEARCH-NULLCOL')");
db("INSERT INTO aigc_status (\"ctx_id\",\"keyword\",\"lang\",\"pubdomain\",\"createAt\",\"publishAt\",\"search_text\") VALUES ('PUBSEARCH-DOMAIN1','Alpha Topic','en','alpha-poker.example','2026-01-01T00:00:00Z','2026-01-02T00:00:00Z','stale-index.example')");
db("INSERT INTO aigc_status (\"ctx_id\",\"keyword\",\"lang\",\"pubdomain\",\"createAt\",\"publishAt\") VALUES ('PUBSEARCH-DOMAIN2','Beta Topic','zh','beta-poker.example','2026-01-01T00:00:00Z','2026-01-02T00:00:00Z')");
db("INSERT INTO aigc_status (\"ctx_id\",\"keyword\",\"lang\",\"pubdomain\",\"createAt\",\"publishAt\") VALUES ('PUBSEARCH-NULLCOL','Null Column Row',NULL,'nullcol-poker.example','2026-01-01T00:00:00Z','2026-01-02T00:00:00Z')");

$pubDomainSearch = App\Repositories\AigcStatusRepository::search('alpha-poker.example', 1, 20);
test('publish search matches pubdomain despite stale search_text', $pubDomainSearch['total'] === 1 && ($pubDomainSearch['rows'][0]['ctx_id'] ?? '') === 'PUBSEARCH-DOMAIN1', json_encode($pubDomainSearch, JSON_UNESCAPED_UNICODE));
$pubDomainCaseSearch = App\Repositories\AigcStatusRepository::search('ALPHA-POKER.EXAMPLE', 1, 20);
test('publish search matches pubdomain case-insensitively', $pubDomainCaseSearch['total'] === 1 && ($pubDomainCaseSearch['rows'][0]['ctx_id'] ?? '') === 'PUBSEARCH-DOMAIN1', json_encode($pubDomainCaseSearch, JSON_UNESCAPED_UNICODE));
$pubDomainNullSearch = App\Repositories\AigcStatusRepository::search('nullcol-poker.example', 1, 20);
test('publish search matches pubdomain when other columns are null', $pubDomainNullSearch['total'] === 1 && ($pubDomainNullSearch['rows'][0]['ctx_id'] ?? '') === 'PUBSEARCH-NULLCOL', json_encode($pubDomainNullSearch, JSON_UNESCAPED_UNICODE));
$pubKeywordSearch = App\Repositories\AigcStatusRepository::search('Beta Topic', 1, 20);
test('publish search still matches keyword and lang', $pubKeywordSearch['total'] === 1 && ($pubKeywordSearch['rows'][0]['ctx_id'] ?? '') === 'PUBSEARCH-DOMAIN2', json_encode($pubKeywordSearch, JSON_UNESCAPED_UNICODE));

$pubJson = runRequest(['format' => 'json', 'search' => 'beta-poker.example', 'offset' => 0, 'limit' => 20], [], 'GET', [], '/publish_list.php');
$pubPayload = json_decode($pubJson, true);
test('publish list json filters by pubdomain', is_array($pubPayload) && (int)($pubPayload['total'] ?? -1) === 1 && ($pubPayload['rows'][0]['ctx_id'] ?? '') === 'PUBSEARCH-DOMAIN2', substr($pubJson, 0, 200));
db("DELETE FROM aigc_status WHERE ctx_id IN ('PUBSEARCH-DOMAIN1','PUBSEARCH-DOMAIN2','PUBSEARCH-NULLCOL')");

echo "\n========================================\n";
echo "PASS: {$GLOBALS['pass']}  FAIL: {$GLOBALS['fail']}\n";
exit($GLOBALS['fail'] > 0 ? 1 : 0);
