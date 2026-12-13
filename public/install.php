<?php
/**
 * V免签 首次安装向导（独立运行，不依赖 ThinkPHP 数据库）
 * 兼容旧版本数据库：表结构不变，IF NOT EXISTS 建表，已存在的数据不覆盖。
 */

error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);

$configDir = __DIR__ . '/../config';
$lockFile  = $configDir . '/install.lock';
$dbFile    = $configDir . '/database.php';

/** 是否已安装 */
function installed()
{
    global $lockFile;
    return file_exists($lockFile);
}

/** 目录是否可写 */
function writable($dir)
{
    return is_dir($dir) && is_writable($dir);
}

/** 环境检测结果 */
function envCheck()
{
    $extRequired = ['pdo_mysql', 'mysqli', 'gd', 'curl', 'mbstring', 'bcmath', 'intl', 'zip', 'xml'];
    $rows = [];

    $phpOk = version_compare(PHP_VERSION, '8.0.0', '>=');
    $rows[] = ['PHP 版本', PHP_VERSION, $phpOk ? 'ok' : 'no', '需要 PHP 8.0+（推荐 8.5）'];

    foreach ($extRequired as $ext) {
        $has = extension_loaded($ext);
        $rows[] = ['扩展 ' . $ext, $has ? '已安装' : '缺失', $has ? 'ok' : 'no', $has ? '' : '请在宝塔 PHP 设置中开启'];
    }

    global $configDir;
    $rows[] = ['config 目录可写', writable($configDir) ? '可写' : '不可写', writable($configDir) ? 'ok' : 'no', '需要写入 database.php 与 install.lock'];

    $runtime = __DIR__ . '/../runtime';
    if (!is_dir($runtime)) { @mkdir($runtime, 0777, true); }
    $rows[] = ['runtime 目录可写', writable($runtime) ? '可写' : '不可写', writable($runtime) ? 'ok' : 'no', '日志/缓存目录'];

    return $rows;
}

/** 写 database.php 配置 */
function writeDatabaseConfig($cfg)
{
    global $dbFile;
    $tpl = <<<PHP
<?php
// 数据库配置（由安装向导生成）
return [
    'type'            => 'mysql',
    'hostname'        => '%HOST%',
    'database'        => '%NAME%',
    'username'        => '%USER%',
    'password'        => '%PASS%',
    'hostport'        => '%PORT%',
    'dsn'             => '',
    'params'          => [],
    'charset'         => 'utf8',
    'prefix'          => '',
    'debug'           => false,
    'deploy'          => 0,
    'rw_separate'     => false,
    'master_num'      => 1,
    'slave_no'        => '',
    'read_master'     => false,
    'fields_strict'   => true,
    'resultset_type'  => 'array',
    'auto_timestamp'  => false,
    'datetime_format' => 'Y-m-d H:i:s',
    'sql_explain'     => false,
    'builder'         => '',
    'query'           => '\\\\think\\\\db\\\\Query',
    'break_reconnect' => false,
    'break_match_str' => [],
];
PHP;

    $map = [
        '%HOST%' => addslashes($cfg['hostname']),
        '%NAME%' => addslashes($cfg['database']),
        '%USER%' => addslashes($cfg['username']),
        '%PASS%' => addslashes($cfg['password']),
        '%PORT%' => addslashes($cfg['hostport']),
    ];
    $content = strtr($tpl, $map);
    return @file_put_contents($dbFile, $content) !== false;
}

/** 建表（IF NOT EXISTS，不影响旧表结构与数据） */
function createTables(PDO $pdo)
{
    $sqls = [
        "CREATE TABLE IF NOT EXISTS `pay_order` (
            `id` bigint(20) NOT NULL AUTO_INCREMENT,
            `close_date` bigint(20) NOT NULL DEFAULT 0,
            `create_date` bigint(20) NOT NULL DEFAULT 0,
            `is_auto` int(11) NOT NULL DEFAULT 0,
            `notify_url` varchar(255) DEFAULT NULL,
            `order_id` varchar(255) DEFAULT NULL,
            `param` varchar(255) DEFAULT NULL,
            `pay_date` bigint(20) NOT NULL DEFAULT 0,
            `pay_id` varchar(255) DEFAULT NULL,
            `pay_url` varchar(255) DEFAULT NULL,
            `price` double NOT NULL DEFAULT 0,
            `really_price` double NOT NULL DEFAULT 0,
            `return_url` varchar(255) DEFAULT NULL,
            `state` int(11) NOT NULL DEFAULT 0,
            `type` int(11) NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8",
        "CREATE TABLE IF NOT EXISTS `pay_qrcode` (
            `id` bigint(20) NOT NULL AUTO_INCREMENT,
            `pay_url` varchar(255) DEFAULT NULL,
            `price` double NOT NULL DEFAULT 0,
            `type` int(11) NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8",
        "CREATE TABLE IF NOT EXISTS `setting` (
            `vkey` varchar(255) NOT NULL,
            `vvalue` varchar(255) DEFAULT NULL,
            PRIMARY KEY (`vkey`)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8",
        "CREATE TABLE IF NOT EXISTS `tmp_price` (
            `price` varchar(255) NOT NULL,
            `oid` varchar(255) NOT NULL,
            PRIMARY KEY (`price`)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8",
    ];
    foreach ($sqls as $sql) {
        $pdo->exec($sql);
    }
}

/** 读取 setting 已有键 */
function existingSettingKeys(PDO $pdo)
{
    $keys = [];
    try {
        $stmt = $pdo->query("SELECT vkey FROM `setting`");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $keys[] = $row['vkey'];
        }
    } catch (Throwable $e) {
    }
    return $keys;
}

/**
 * 兼容写入 setting：旧库已有键一律保留，只补缺键。
 * 全新安装才写入管理员账号 / 随机密钥 / 默认业务参数。
 */
function seedSetting(PDO $pdo, array $input, bool $fresh)
{
    $exist = existingSettingKeys($pdo);
    $existMap = array_flip($exist);

    $defaults = [
        'notifyUrl' => trim($input['notifyUrl'] ?? ''),
        'returnUrl' => trim($input['returnUrl'] ?? ''),
        'close'     => (string)($input['close'] ?? '5'),
        'payQf'     => (string)($input['payQf'] ?? '1'),
        'wxpay'     => '',
        'zfbpay'    => '',
        'lastheart' => '0',
        'lastpay'   => '0',
        'jkstate'   => '-1',
    ];

    if ($fresh) {
        $defaults['user'] = trim($input['user'] ?: 'admin');
        $defaults['pass'] = trim($input['pass'] ?: 'admin');
        $defaults['key']  = trim($input['key'] ?: md5(uniqid((string)time(), true)));
    }

    $stmt = $pdo->prepare("INSERT IGNORE INTO `setting` (`vkey`,`vvalue`) VALUES (?,?)");
    foreach ($defaults as $k => $v) {
        // 旧库已有该键 → 保留原值，不覆盖
        if (isset($existMap[$k])) {
            continue;
        }
        $stmt->execute([$k, $v]);
    }
}

/** 连接数据库（先连服务器，再建库选库） */
function connectDb(array $cfg, bool $createDb = true)
{
    $dsn = "mysql:host={$cfg['hostname']};port={$cfg['hostport']};charset=utf8mb4";
    $pdo = new PDO($dsn, $cfg['username'], $cfg['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    if ($createDb) {
        $name = $cfg['database'];
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$name}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
        $pdo->exec("USE `{$name}`");
    }
    return $pdo;
}

$action = $_POST['action'] ?? 'form';
$error  = '';
$done   = false;

// 已安装：不再重复向导
if (installed() && $action !== 'reset') {
    header('Location: index.php');
    exit;
}

if ($action === 'install') {
    $cfg = [
        'hostname' => trim($_POST['hostname'] ?? '127.0.0.1'),
        'hostport' => trim($_POST['hostport'] ?? '3306'),
        'database' => trim($_POST['database'] ?? 'vmq'),
        'username' => trim($_POST['username'] ?? 'root'),
        'password' => $_POST['password'] ?? '',
    ];
    $fresh = ($_POST['mode'] ?? 'fresh') === 'fresh';

    try {
        if ($cfg['hostname'] === '' || $cfg['database'] === '' || $cfg['username'] === '') {
            throw new Exception('数据库地址、库名、用户名不能为空');
        }

        $pdo = connectDb($cfg, true);

        if ($fresh) {
            createTables($pdo);
            seedSetting($pdo, $_POST, true);
        } else {
            // 迁移旧库：只校验连接，不建表、不覆盖任何已有数据
            $keys = existingSettingKeys($pdo);
            if (empty($keys)) {
                throw new Exception('未检测到 setting 表或配置数据，确认这是旧版本 V免签 数据库后再选「迁移旧库」');
            }
            seedSetting($pdo, $_POST, false);
        }

        if (!writeDatabaseConfig($cfg)) {
            throw new Exception('写入 config/database.php 失败，请检查 config 目录权限');
        }

        @file_put_contents($lockFile, 'installed at ' . date('Y-m-d H:i:s') . "\n");
        $done = true;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$envRows = envCheck();
$envOk = true;
foreach ($envRows as $r) {
    if ($r[2] === 'no') { $envOk = false; }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>V免签 安装向导</title>
<style>
  * { box-sizing: border-box; }
  body { margin:0; font-family: -apple-system,"Microsoft YaHei",Arial,sans-serif; background:#f2f4f7; color:#333; }
  .wrap { max-width:720px; margin:30px auto; background:#fff; border-radius:10px; box-shadow:0 2px 12px rgba(0,0,0,.08); overflow:hidden; }
  .head { background:#2f6fed; color:#fff; padding:22px 28px; }
  .head h1 { margin:0 0 6px; font-size:20px; }
  .head p { margin:0; opacity:.9; font-size:13px; }
  .body { padding:24px 28px; }
  table.env { width:100%; border-collapse:collapse; margin-bottom:20px; font-size:14px; }
  table.env td { padding:8px 10px; border-bottom:1px solid #eee; }
  .ok { color:#1a9f4a; font-weight:600; }
  .no { color:#e64545; font-weight:600; }
  .field { margin-bottom:16px; }
  .field label { display:block; font-size:13px; margin-bottom:6px; color:#555; }
  .field input, .field select { width:100%; padding:9px 12px; border:1px solid #d5dbe5; border-radius:6px; font-size:14px; }
  .row { display:flex; gap:14px; }
  .row .field { flex:1; }
  .tip { font-size:12px; color:#888; margin-top:4px; }
  .err { background:#fdecec; color:#e64545; border:1px solid #f5c2c2; padding:10px 14px; border-radius:6px; margin-bottom:16px; font-size:13px; }
  .btns { margin-top:22px; }
  button { background:#2f6fed; color:#fff; border:0; border-radius:6px; padding:11px 22px; font-size:15px; cursor:pointer; }
  button:hover { background:#245cd6; }
  .success { text-align:center; padding:30px 10px; }
  .success .big { font-size:18px; color:#1a9f4a; margin-bottom:10px; }
  .mode-card { border:1px solid #d5dbe5; border-radius:8px; padding:14px; margin-bottom:16px; }
  .mode-card label { display:flex; gap:8px; align-items:flex-start; cursor:pointer; }
  .hidden { display:none; }
  a.link { color:#2f6fed; }
</style>
</head>
<body>
<div class="wrap">
  <div class="head">
    <h1>V免签 安装向导</h1>
    <p>填写数据库与基础参数，向导自动建表 / 兼容旧库，完成后即可进入后台</p>
  </div>
  <div class="body">

  <?php if ($done): ?>
    <div class="success">
      <div class="big">✔ 安装完成</div>
      <p>数据库配置已写入，安装锁定文件已生成。</p>
      <p>默认后台账号：<b><?= htmlspecialchars($_POST['user'] ?? 'admin') ?></b>（旧库迁移则沿用旧库账号）</p>
      <div class="btns">
        <button onclick="location.href='index.php'">进入系统</button>
      </div>
      <p class="tip" style="margin-top:16px">收款码、回调地址等可登录后台「系统设置」中再完善。</p>
      <p class="tip" style="margin-top:8px;color:#e64545">为安全起见，确认无误后可删除站点目录下的 <b>public/install.php</b>（重新安装时需先删除 config/install.lock 再放回）。</p>
    </div>

  <?php else: ?>

    <?php if ($error): ?><div class="err">✖ <?= htmlspecialchars($error) ?></div><?php endif; ?>

    <h3 style="margin:0 0 12px">① 环境检测</h3>
    <table class="env">
      <?php foreach ($envRows as $r): ?>
      <tr>
        <td style="width:38%"><?= htmlspecialchars($r[0]) ?></td>
        <td style="width:22%"><?= htmlspecialchars($r[1]) ?></td>
        <td class="<?= $r[2] === 'ok' ? 'ok' : 'no' ?>"><?= $r[2] === 'ok' ? '通过' : '不通过' ?></td>
        <td style="color:#888;font-size:12px"><?= htmlspecialchars($r[3]) ?></td>
      </tr>
      <?php endforeach; ?>
    </table>

    <?php if (!$envOk): ?>
      <div class="err">存在未通过的环境项，请先在宝塔 PHP/站点设置中处理后再刷新本页。</div>
    <?php else: ?>

    <form method="post" action="install.php">
      <input type="hidden" name="action" value="install">

      <h3 style="margin:18px 0 12px">② 安装方式</h3>
      <div class="mode-card">
        <label>
          <input type="radio" name="mode" value="fresh" checked onchange="toggleMode()">
          <span><b>全新安装</b>：自动创建 4 张表并写入初始配置、管理员账号与随机密钥</span>
        </label>
      </div>
      <div class="mode-card">
        <label>
          <input type="radio" name="mode" value="migrate" onchange="toggleMode()">
          <span><b>迁移旧版本数据库</b>：仅连接校验，不建表、不覆盖旧库任何数据（旧库直接导入后选此项）</span>
        </label>
      </div>

      <h3 style="margin:18px 0 12px">③ 数据库</h3>
      <div class="row">
        <div class="field">
          <label>数据库地址</label>
          <input name="hostname" value="127.0.0.1">
        </div>
        <div class="field" style="max-width:130px">
          <label>端口</label>
          <input name="hostport" value="3306">
        </div>
      </div>
      <div class="row">
        <div class="field">
          <label>数据库名</label>
          <input name="database" value="vmq">
        </div>
        <div class="field">
          <label>用户名</label>
          <input name="username" value="root">
        </div>
      </div>
      <div class="field">
        <label>密码</label>
        <input name="password" type="password" value="">
      </div>

      <div id="freshBox">
        <h3 style="margin:18px 0 12px">④ 管理员与基础参数（全新安装）</h3>
        <div class="row">
          <div class="field">
            <label>后台账号</label>
            <input name="user" value="admin">
          </div>
          <div class="field">
            <label>后台密码</label>
            <input name="pass" value="admin">
          </div>
        </div>
        <div class="row">
          <div class="field">
            <label>异步通知地址 notifyUrl（可留空，后台再填）</label>
            <input name="notifyUrl" placeholder="http://域名/notify">
          </div>
          <div class="field">
            <label>同步跳转地址 returnUrl（可留空）</label>
            <input name="returnUrl" placeholder="http://域名/return">
          </div>
        </div>
        <div class="row">
          <div class="field">
            <label>订单超时关闭（分钟）</label>
            <input name="close" value="5">
          </div>
          <div class="field">
            <label>金额偏移策略 payQf</label>
            <select name="payQf">
              <option value="1">1 = 金额上浮匹配</option>
              <option value="2">2 = 金额下浮匹配</option>
            </select>
          </div>
        </div>
        <div class="tip">密钥 key 留空将自动生成 32 位随机串；收款二维码进后台后上传。</div>
      </div>

      <div class="btns">
        <button type="submit">开始安装</button>
      </div>
    </form>
    <?php endif; ?>
  <?php endif; ?>
  </div>
</div>
<script>
function toggleMode() {
  var mode = document.querySelector('input[name=mode]:checked').value;
  document.getElementById('freshBox').style.display = (mode === 'fresh') ? '' : 'none';
}
toggleMode();
</script>
</body>
</html>
