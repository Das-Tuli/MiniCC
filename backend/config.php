<?php
/**
 * Central configuration. Every value can be overridden with an environment variable
 * (set them in Apache's httpd.conf with SetEnv, or in the OS) so no secrets live in code.
 *
 * XAMPP defaults: MySQL user "root" with an empty password. Change this for anything but local use.
 */
$env = static function (string $key, $default) {
    $v = getenv($key);
    return $v === false || $v === '' ? $default : $v;
};

$isWindows = PHP_OS_FAMILY === 'Windows';
$defaultWorkdir = ($isWindows && is_dir('D:\\xampp_new\\tmp'))
    ? 'D:\\xampp_new\\tmp\\online_compiler'
    : rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'online_compiler';

return [
    'db' => [
        'host'    => $env('OC_DB_HOST', '127.0.0.1'),
        'port'    => (int)$env('OC_DB_PORT', 3306),
        'name'    => $env('OC_DB_NAME', 'online_compiler'),
        'user'    => $env('OC_DB_USER', 'root'),
        'pass'    => $env('OC_DB_PASS', ''),
        'charset' => 'utf8mb4',
    ],
    'exec' => [
        // 'local'  : run compilers directly on this machine (XAMPP development). NOT a hard sandbox.
        // 'docker' : run every compile/run in a throw-away container with no network (recommended for sharing).
        'mode'            => $env('OC_EXEC_MODE', 'local'),
        // Paths of the toolchains. On Windows point these at MinGW / the JDK, e.g. C:\\msys64\\ucrt64\\bin\\gcc.exe
        'gcc'             => $env('OC_GCC', 'gcc'),
        'gpp'             => $env('OC_GPP', 'g++'),
        'javac'           => $env('OC_JAVAC', 'javac'),
        'java'            => $env('OC_JAVA', 'java'),
        'docker'          => $env('OC_DOCKER', 'docker'),
        'docker_images'   => ['c' => 'gcc:13', 'cpp' => 'gcc:13', 'java' => 'eclipse-temurin:21-jdk'],
        'compile_timeout' => (int)$env('OC_COMPILE_TIMEOUT', 30),   // seconds
        'run_timeout'     => (int)$env('OC_RUN_TIMEOUT', 15),        // seconds of wall-clock time
        'memory_mb'       => (int)$env('OC_MEMORY_MB', 256),
        'max_concurrent'  => (int)$env('OC_MAX_CONCURRENT', 4),     // simultaneous compile/run jobs
        'max_output'      => 65536,                                  // bytes of stdout / stderr kept
        'max_code'        => 100000,                                 // bytes of source accepted
        'max_input'       => 10000,                                  // bytes of stdin accepted
        'workdir'         => rtrim($env('OC_WORKDIR', $defaultWorkdir), '/\\'),
        // Static scan that rejects programs using process / network / file APIs (defence in depth for 'local' mode).
        'block_dangerous' => true,
    ],
    'security' => [
        'min_compile_interval_ms' => 800,   // per-session throttle between compile requests
        'session_name'            => 'OCSESSID',
    ],
];
