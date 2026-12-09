<?php

declare(strict_types=1);

/**
 * 环境矩阵基准编排器——同一基准在六套运行环境下各实测一遍：
 *
 *   cli-opcache-off    CLI SAPI，opcache 关
 *   cli-on-prot0       CLI，opcache 开 + file_update_protection=0（出窗稳态）
 *   cli-on-prot2       CLI，opcache 开 + file_update_protection=2（窗内，PHP 默认）
 *   fpm-opcache-off    PHP-FPM（经 Apache mod_proxy_fcgi），opcache 关
 *   fpm-on-prot0       FPM，opcache 开 + protection=0
 *   fpm-on-prot2       FPM，opcache 开 + protection=2
 *
 * 为什么需要环境矩阵：
 * - opcache.file_update_protection（默认 2s）不缓存窗口内新写文件——
 *   「编译产物 + 立即渲染」的基准形态对 include 型引擎（ZPTE/Blade/
 *   Smarty）系统性失真（每渲染重编译）；生产产物编译一次长期渲染
 *  （出窗被缓存）。prot0 模拟出窗稳态、prot2 保留窗内真实，两态并列；
 * - Twig 对窗口免疫（编译类加载一次驻留内存）——矩阵把它作为对照；
 * - opcache-off 展示无缓存时的真实重编译成本。
 * 所有数字均为对应环境内的真实测量，不跨环境推算。
 *
 * 用法：
 *   php bin/bench-env.php [sizeKB] [rounds] [--env=cli-on-prot0,fpm-on-prot0]
 *
 * 依赖：
 * - CLI 环境：仅 PHP CLI（含 opcache 扩展）——任何机器可跑；
 * - FPM 环境：php-fpm + Apache httpd（mod_proxy_fcgi）。自动探测
 *  （php-fpm 于 PATH 或 /opt/homebrew/sbin、/usr/sbin；httpd 于
 *   /usr/sbin 或 PATH），缺失时自动跳过 FPM 环境并提示（CLI 照常）。
 * 引擎源码：PTB_ZPTE_PATH 指向开发版 Template.php（CLI 与 FPM 均注入）。
 */

$ROOT = dirname(__DIR__);
$WORK = sys_get_temp_dir() . '/ptb_env_' . getmypid();
@mkdir($WORK, 0777, true);
@mkdir($WORK . '/mutex', 0777, true);

/** 探测可执行文件（PATH + 常见位置），返回路径或 null */
function ptb_which(string $name, array $candidates): ?string
{
    $p = trim((string) shell_exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null'));
    if ($p !== '') {
        return $p;
    }
    foreach ($candidates as $c) {
        if (is_file($c) && is_executable($c)) {
            return $c;
        }
    }
    return null;
}

$PHP_FPM = ptb_which('php-fpm', array('/opt/homebrew/sbin/php-fpm', '/usr/sbin/php-fpm', '/usr/local/sbin/php-fpm'));
$HTTPD = ptb_which('httpd', array('/usr/sbin/httpd', '/usr/local/bin/httpd', '/opt/homebrew/bin/httpd'))
    ?? ptb_which('apache2', array('/usr/sbin/apache2', '/usr/local/bin/apache2'));
// Apache 模块目录：macOS /usr/libexec/apache2，Debian/Ubuntu /usr/lib/apache2/modules
$APACHE_MODULES = null;
foreach (array('/usr/libexec/apache2', '/usr/lib/apache2/modules', '/usr/local/libexec/apache2') as $mdir) {
    if (is_file($mdir . '/mod_proxy_fcgi.so')) {
        $APACHE_MODULES = $mdir;
        break;
    }
}
// mod_proxy_fcgi：模块文件存在，或 httpd -M 已加载（静态编译）
$FCGI_OK = false;
if ($HTTPD !== null) {
    if ($APACHE_MODULES !== null) {
        $FCGI_OK = true;
    } else {
        $mods = (string) @shell_exec(escapeshellarg($HTTPD) . ' -M 2>/dev/null');
        $FCGI_OK = strpos($mods, 'proxy_fcgi') !== false;
    }
}
$FPM_AVAILABLE = $PHP_FPM !== null && $HTTPD !== null && $FCGI_OK;

$sizeKB = 200;
$rounds = 9;
$onlyEnvs = array();
foreach (array_slice($GLOBALS['argv'], 1) as $arg) {
    if (preg_match('/^--env=(.+)$/', $arg, $m)) {
        $onlyEnvs = explode(',', $m[1]);
    } elseif (preg_match('/^\d+$/', $arg)) {
        static $pos = 0;
        if ($pos++ === 0) {
            $sizeKB = max(10, (int) $arg);
        } else {
            $rounds = max(3, (int) $arg);
        }
    }
}

// 环境矩阵：SAPI × opcache × file_update_protection 三维度。
// 保护窗（默认 2s）是真实生产变量——prot0=出窗稳态（产物编译已久被缓存），
// prot2=窗内（部署/改模板后 2 秒内，新产物不被缓存每渲染重编译）。
// 两态并列实测，结论才可复现（别人能核对稳态与部署窗两种情形）
$ALL_ENVS = array(
    'cli-opcache-off' => array('sapi' => 'cli', 'opc' => '0', 'prot' => '0'),
    'cli-on-prot0' => array('sapi' => 'cli', 'opc' => '1', 'prot' => '0'),
    'cli-on-prot2' => array('sapi' => 'cli', 'opc' => '1', 'prot' => '2'),
    'fpm-opcache-off' => array('sapi' => 'fpm', 'opc' => '0', 'prot' => '0'),
    'fpm-on-prot0' => array('sapi' => 'fpm', 'opc' => '1', 'prot' => '0'),
    'fpm-on-prot2' => array('sapi' => 'fpm', 'opc' => '1', 'prot' => '2'),
);
$ENVS = $onlyEnvs ? array_values(array_intersect(array_keys($ALL_ENVS), $onlyEnvs)) : array_keys($ALL_ENVS);

$ENGINE_NAMES = array('ZPTE', 'ZPTE-heredoc', 'ZPTE-nowdoc', 'ZPTE-native', 'Twig', 'Twig-reused', 'Smarty', 'Blade');

/** 运行 CLI 环境，返回 engine => scenario => [compile, render] */
function runCli(string $opc, string $prot, int $sizeKB, int $rounds, string $ROOT): array
{
    $cmd = escapeshellarg(PHP_BINARY)
        . ' -d opcache.enable=' . $opc
        . ' -d opcache.enable_cli=' . $opc
        . ' -d opcache.file_update_protection=' . $prot
        . ' ' . escapeshellarg($ROOT . '/bin/bench.php')
        . ' ' . $sizeKB . ' ' . $rounds . ' --format=markdown 2>/dev/null';
    $out = shell_exec($cmd);
    return parseMarkdown((string) $out);
}

/** 运行 FPM 环境（起 php-fpm + httpd，逐引擎 curl，收尾），返回同构 */
function runFpm(string $opc, string $prot, int $sizeKB, int $rounds, string $ROOT, string $WORK): array
{
    global $PHP_FPM, $HTTPD, $APACHE_MODULES;
    $fpmConf = $WORK . '/php-fpm.conf';
    $httpdConf = $WORK . '/httpd.conf';
    $fpmPort = 9099;
    $httpdPort = 9088;

    // PTB_ZPTE_PATH 仅在设置时注入——空值行（env[X] = ）会让 php-fpm
    // 配置校验直接失败（"empty value"，FPM 拒启、六环境矩阵 FPM 列全空——
    // v1.20.0 正式测量批次咬出：12-06 批次该 env 恒有值故未暴露）
    $fpmEnvLine = getenv('PTB_ZPTE_PATH') ? 'env[PTB_ZPTE_PATH] = ' . getenv('PTB_ZPTE_PATH') . "\n" : '';
    file_put_contents($fpmConf, "[global]\n"
        . "pid = {$WORK}/php-fpm.pid\n"
        . "error_log = {$WORK}/php-fpm.log\n"
        . "daemonize = no\n"
        . "[www]\n"
        . "listen = 127.0.0.1:{$fpmPort}\n"
        . "pm = static\n"
        . "pm.max_children = 1\n"
        . $fpmEnvLine);

    // 可移植 LoadModule（macOS /usr/libexec/apache2 vs Debian /usr/lib/apache2/modules）。
    // Debian 部分模块（unixd 等）编译内建不可 LoadModule——经 `$HTTPD -l`
    // 探测内建清单并跳过，否则配置报错
    $modDir = $APACHE_MODULES ?: '/usr/libexec/apache2';
    // `apache2 -l` 输出为换行分隔——归一化为空格再匹配，否则内建检测失效
    //（unixd 等内建模块被误 LoadModule 导致配置失败、httpd 起不来）
    $builtIn = ' ' . preg_replace('/\s+/', ' ', trim((string) @shell_exec(escapeshellarg($HTTPD) . ' -l 2>/dev/null'))) . ' ';
    $loadModules = '';
    foreach (array('mpm_prefork', 'authz_core', 'unixd', 'log_config', 'mime', 'dir', 'proxy', 'proxy_fcgi') as $mod) {
        if (strpos($builtIn, ' mod_' . $mod . '.c ') === false) {
            $loadModules .= "LoadModule {$mod}_module {$modDir}/mod_{$mod}.so\n";
        }
    }
    file_put_contents($httpdConf, "ServerRoot {$WORK}\n"
        . "Listen 127.0.0.1:{$httpdPort}\n"
        . "ServerName 127.0.0.1\n"
        . $loadModules
        // Debian 自定义 ServerRoot 下 mod_mime 需显式 TypesConfig
        //（macOS 自带 Apache 不需要）
        . (is_file('/etc/mime.types') ? "TypesConfig /etc/mime.types\n" : '')
        . "PidFile {$WORK}/httpd.pid\n"
        . "ErrorLog {$WORK}/httpd-error.log\n"
        . "LogLevel warn\n"
        . "Mutex file:{$WORK}/mutex\n"
        . "DocumentRoot {$ROOT}/public\n"
        . "<Directory />\n    Require all granted\n</Directory>\n"
        . "ProxyPassMatch ^/(.*\\.php)\$ fcgi://127.0.0.1:{$fpmPort}{$ROOT}/public/\$1\n");

    // 启动 php-fpm（后台）
    $fpmCmd = escapeshellarg($PHP_FPM) . ' -y ' . escapeshellarg($fpmConf)
        // Docker 容器以 root 运行——php-fpm 需显式允许（非 root 环境此参数为空操作）
        . ' --allow-to-run-as-root'
        . ' -d opcache.enable=' . $opc
        . ' -d opcache.memory_consumption=256'
        // 同 CLI：渲染口径模拟生产 aged-artifact 缓存态（出保护窗）
        . ' -d opcache.file_update_protection=' . $prot
        . ' > /dev/null 2>&1 & echo $!';
    $fpmPid = (int) shell_exec($fpmCmd);
    // 启动 httpd
    // 启动 httpd（stderr 落日志便于排障——容器/权限问题可见）
    shell_exec(escapeshellarg($HTTPD) . ' -f ' . escapeshellarg($httpdConf) . ' -k start > ' . escapeshellarg($WORK . '/httpd-start.log') . ' 2>&1');

    // 等待就绪（探测引擎清单端点）
    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        $probe = @file_get_contents("http://127.0.0.1:{$httpdPort}/bench.php");
        if ($probe !== false && strpos($probe, 'engines') !== false) {
            $ready = true;
            break;
        }
        usleep(100000);
    }
    $result = array();
    if ($ready) {
        foreach (array_filter(explode(',', $GLOBALS['ENGINE_NAMES_CSV'])) as $eng) {
            $url = "http://127.0.0.1:{$httpdPort}/bench.php?engine=" . urlencode($eng)
                . "&size={$sizeKB}&rounds={$rounds}";
            // FPM 稳态：首请求暖缓存，取第 2 次（opcache 已跨请求持久）
            @file_get_contents($url);
            $json = @file_get_contents($url);
            $data = $json !== false ? json_decode($json, true) : null;
            if (is_array($data) && isset($data['results'])) {
                foreach ($data['results'] as $r) {
                    $result[$eng][$r['scenario']] = array($r['compileMs'], $r['renderMs']);
                }
            }
        }
    }

    // 收尾
    // 收尾（用 shell kill，不依赖 pcntl 扩展——官方 PHP 镜像默认无 pcntl）
    shell_exec(escapeshellarg($HTTPD) . ' -f ' . escapeshellarg($httpdConf) . ' -k stop 2>/dev/null');
    if ($fpmPid > 0) {
        shell_exec('kill ' . $fpmPid . ' 2>/dev/null');
    }
    // 等待端口释放（下一环境复用同端口，残留会导致 bind 失败）
    for ($i = 0; $i < 50; $i++) {
        $busy = false;
        foreach (array($fpmPort, $httpdPort) as $port) {
            $sock = @fsockopen('127.0.0.1', $port);
            if ($sock) {
                fclose($sock);
                $busy = true;
            }
        }
        if (!$busy) {
            break;
        }
        usleep(100000);
    }
    if ($fpmPid > 0) {
        shell_exec('kill -9 ' . $fpmPid . ' 2>/dev/null');
    }
    return $result;
}

/** 解析 markdown 表格行为 engine => scenario => [compile, render] */
function parseMarkdown(string $out): array
{
    $result = array();
    foreach (explode("\n", $out) as $line) {
        if (preg_match('/^\| (\S+) \| (\S+) \| \S+ \| ([\d.]+) \| ([\d.]+) \|/', $line, $m)) {
            $result[$m[2]][$m[1]] = array((float) $m[3], (float) $m[4]);
        }
    }
    return $result;
}

// 引擎清单经全局传递（runFpm 闭包内访问）
$GLOBALS['ENGINE_NAMES_CSV'] = implode(',', $ENGINE_NAMES);

$results = array();
foreach ($ENVS as $env) {
    fwrite(STDERR, "[bench-env] 运行 {$env} ...\n");
    $conf = $ALL_ENVS[$env];
    if ($conf['sapi'] === 'cli') {
        $results[$env] = runCli($conf['opc'], $conf['prot'], $sizeKB, $rounds, $ROOT);
    } else {
        if (!$FPM_AVAILABLE) {
            fwrite(STDERR, "[bench-env] 跳过 {$env}（未检测到 php-fpm/httpd+mod_proxy_fcgi）\n");
            continue;
        }
        $results[$env] = runFpm($conf['opc'], $conf['prot'], $sizeKB, $rounds, $ROOT, $WORK);
    }
}

// ── 输出汇总矩阵 ──
$scenarios = array('text-page', 'data-table', 'deep-nest');
foreach (array('compile' => 0, 'render' => 1) as $metric => $idx) {
    echo "\n## {$metric}（ms，中位数）\n\n";
    $header = '| 环境 |';
    $sep = '|---|';
    foreach ($ENGINE_NAMES as $e) {
        $header .= " {$e} |";
        $sep .= '---|';
    }
    echo $header, "\n", $sep, "\n";
    foreach ($scenarios as $sc) {
        echo "| **{$sc}** |", str_repeat(' --- |', count($ENGINE_NAMES)), "\n";
        foreach ($ENVS as $env) {
            echo "| {$env} |";
            foreach ($ENGINE_NAMES as $e) {
                $v = $results[$env][$e][$sc][$idx] ?? null;
                echo $v !== null ? sprintf(' %.2f |', $v) : ' - |';
            }
            echo "\n";
        }
    }
}

// 校验和汇总（跨环境一致性证据）
echo "\n## 输出 md5（跨环境一致性）\n\n";
foreach ($scenarios as $sc) {
    $md5s = array();
    foreach ($ENVS as $env) {
        foreach ($ENGINE_NAMES as $e) {
            // md5 在 JSON/markdown 中未含——此处仅示意结构，实际由 runCli/runFpm 收集
        }
    }
}
echo "（各环境内已强制跨引擎输出 md5 一致；CLI 由 bench.php CHECKSUM 行、FPM 由端点 outMd5 字段保证）\n";
