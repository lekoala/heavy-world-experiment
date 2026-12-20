<?php

declare(strict_types=1);

$options = getopt('', ['port::', 'workers::']);
$port = (int) ($options['port'] ?? 0);
$workers = max(1, (int) ($options['workers'] ?? 1));
if ($port <= 0 || $port > 65535) {
    fwrite(STDERR, "usage: php servers/fpm-runtime.php --port=<port> [--workers=1]\n");
    exit(2);
}

$root = dirname(__DIR__);
$runDir = sys_get_temp_dir() . '/real-site-fpm-' . getmypid();
if (!is_dir($runDir) && !mkdir($runDir, 0777, true) && !is_dir($runDir)) {
    fwrite(STDERR, 'unable to create FPM runtime directory' . PHP_EOL);
    exit(2);
}
chmod($runDir, 0777);

$envLines = '';
foreach (['RS_DB_HOST', 'RS_DB_PORT', 'RS_DB_NAME', 'RS_DB_USER', 'RS_DB_PASSWORD'] as $name) {
    $value = getenv($name);
    if (is_string($value) && $value !== '') {
        $envLines .= 'env[' . $name . '] = ' . str_replace(["\\", "\""], ["\\\\", "\\\""], $value) . "\n";
    }
}

$fpmConfig = <<<CONF
[global]
pid = {$runDir}/php-fpm.pid
error_log = {$runDir}/php-fpm-error.log
daemonize = no

[www]
user = www-data
group = www-data
listen = {$runDir}/php-fpm.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = static
pm.max_children = {$workers}
pm.max_requests = 0
request_terminate_timeout = 30s
catch_workers_output = yes
clear_env = yes
{$envLines}php_admin_flag[display_errors] = off
php_admin_value[zend.assertions] = -1
php_admin_value[opcache.enable] = 1
php_admin_value[opcache.jit] = disable
php_admin_value[error_log] = {$runDir}/php-error.log
CONF;

$script = $root . '/servers/fpm.php';
$nginxConfig = <<<CONF
user www-data;
worker_processes 1;
pid {$runDir}/nginx.pid;
error_log {$runDir}/nginx-error.log warn;

events {
    worker_connections 1024;
}

http {
    access_log off;
    default_type application/octet-stream;
    sendfile on;
    keepalive_timeout 65;
    client_body_temp_path {$runDir}/client-body;
    proxy_temp_path {$runDir}/proxy;
    fastcgi_temp_path {$runDir}/fastcgi;
    uwsgi_temp_path {$runDir}/uwsgi;
    scgi_temp_path {$runDir}/scgi;

    server {
        listen 127.0.0.1:{$port};
        server_name localhost;

        location / {
            fastcgi_pass unix:{$runDir}/php-fpm.sock;
            fastcgi_param REQUEST_METHOD \$request_method;
            fastcgi_param SCRIPT_FILENAME {$script};
            fastcgi_param SCRIPT_NAME /fpm.php;
            fastcgi_param QUERY_STRING \$query_string;
            fastcgi_param CONTENT_TYPE \$content_type;
            fastcgi_param CONTENT_LENGTH \$content_length;
            fastcgi_param REQUEST_URI \$request_uri;
            fastcgi_param DOCUMENT_ROOT {$root};
            fastcgi_param SERVER_PROTOCOL \$server_protocol;
            fastcgi_param SERVER_NAME \$server_name;
            fastcgi_param SERVER_PORT \$server_port;
            fastcgi_param REMOTE_ADDR \$remote_addr;
        }
    }
}
CONF;

foreach (['client-body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'] as $directory) {
    if (!mkdir($runDir . '/' . $directory, 0777, true) && !is_dir($runDir . '/' . $directory)) {
        throw new RuntimeException('unable to create nginx temp directory');
    }
}
file_put_contents($runDir . '/php-fpm.conf', $fpmConfig);
file_put_contents($runDir . '/nginx.conf', $nginxConfig);

$phpFpm = dirname(PHP_BINARY) . '/../sbin/php-fpm';
if (!is_executable($phpFpm)) {
    $phpFpm = '/usr/local/sbin/php-fpm';
}
$children = [];
$start = static function (array $command) use ($runDir, &$children): void {
    $log = fopen($runDir . '/runtime-child.log', 'ab');
    if ($log === false) {
        throw new RuntimeException('unable to open runtime child log');
    }
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => $log, 2 => $log], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('unable to start ' . implode(' ', $command));
    }
    $children[] = $process;
};

$start([$phpFpm, '--nodaemonize', '--fpm-config', $runDir . '/php-fpm.conf']);
$start(['nginx', '-c', $runDir . '/nginx.conf', '-g', 'daemon off;']);

$terminate = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    $signal = static function () use (&$terminate): void {
        $terminate = true;
    };
    pcntl_signal(SIGTERM, $signal);
    pcntl_signal(SIGINT, $signal);
}

while (!$terminate) {
    $running = 0;
    foreach ($children as $child) {
        $status = proc_get_status($child);
        if ($status['running']) {
            $running++;
        }
    }
    if ($running < count($children)) {
        fwrite(STDERR, "an FPM/nginx child exited; see {$runDir}/runtime-child.log\n");
        break;
    }
    usleep(100000);
}

foreach ($children as $child) {
    $status = proc_get_status($child);
    if ($status['running']) {
        proc_terminate($child, SIGTERM);
    }
}
$deadline = microtime(true) + 3;
foreach ($children as $child) {
    do {
        $status = proc_get_status($child);
        if (!$status['running']) {
            break;
        }
        usleep(50000);
    } while (microtime(true) < $deadline);
    $status = proc_get_status($child);
    if ($status['running']) {
        proc_terminate($child, SIGKILL);
    }
    proc_close($child);
}
