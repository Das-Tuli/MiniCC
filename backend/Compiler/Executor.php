<?php
require_once __DIR__ . '/SecurityScanner.php';

/**
 * Executor - Phase 5: compilation and execution with the real toolchains.
 *
 *   C    : gcc  -> ./prog
 *   C++  : g++  -> ./prog
 *   Java : javac -> java -cp out Class
 *
 * Isolation model
 *   - every request gets a private random directory that is deleted afterwards
 *   - no shell is ever used (commands are passed as argument arrays to proc_open)
 *   - wall-clock timeouts and output caps are enforced by PHP; on Linux CPU / memory / file-size
 *     limits are added with `prlimit`
 *   - mode "docker" runs each step in a throw-away container: no network, read-only root,
 *     dropped capabilities, memory / CPU / pid limits, non-root user
 *   - mode "local" (XAMPP development) is NOT a hard sandbox: use docker for anything public
 */
class Executor
{
    private array $cfg;

    public function __construct(array $execConfig)
    {
        $this->cfg = $execConfig;
    }

    public function run(string $language, string $code, string $stdin): array
    {
        $cfg = $this->cfg;
        if (strlen($code) > $cfg['max_code']) return $this->fail('rejected', 'Source code is too large (limit ' . $cfg['max_code'] . ' bytes).');
        if (strlen($stdin) > $cfg['max_input']) return $this->fail('rejected', 'Input is too large (limit ' . $cfg['max_input'] . ' bytes).');
        if (strpos($stdin, "\0") !== false) return $this->fail('rejected', 'Input must not contain NUL bytes.');
        if (trim($code) === '') return $this->fail('rejected', 'There is no source code to compile.');

        if ($cfg['block_dangerous'] && ($reason = SecurityScanner::scan($language, $code)) !== null) {
            return $this->fail('blocked', 'Program rejected by the security scan. ' . $reason);
        }

        $dir = $this->makeWorkDir();
        if ($dir === null) return $this->fail('internal_error', 'Could not create a working directory (check OC_WORKDIR permissions).');
        try {
            return $this->execute($language, $code, $stdin, $dir);
        } catch (Throwable $e) {
            return $this->fail('internal_error', 'Internal error: ' . $e->getMessage());
        } finally {
            $this->removeDir($dir);
        }
    }

    // ------------------------------------------------------------------ main flow
    private function execute(string $lang, string $code, string $stdin, string $dir): array
    {
        $cfg = $this->cfg;
        $docker = $cfg['mode'] === 'docker';
        $exe = PHP_OS_FAMILY === 'Windows' ? 'prog.exe' : 'prog';

        // ---- source file + toolchain commands
        if ($lang === 'c') {
            $file = 'main.c';
            $compile = [$docker ? 'gcc' : $cfg['gcc'], '-O1', '-Wall', '-fdiagnostics-color=never', '-fmax-errors=25', $file, '-o', $exe, '-lm'];
            $runCmd = $docker ? ['./' . $exe] : [$dir . DIRECTORY_SEPARATOR . $exe];
        } elseif ($lang === 'cpp') {
            $file = 'main.cpp';
            $compile = [$docker ? 'g++' : $cfg['gpp'], '-std=c++17', '-O1', '-Wall', '-fdiagnostics-color=never', '-fmax-errors=25', $file, '-o', $exe];
            $runCmd = $docker ? ['./' . $exe] : [$dir . DIRECTORY_SEPARATOR . $exe];
        } elseif ($lang === 'java') {
            [$publicName, $mainClass] = $this->javaClassNames($code);
            $file = $publicName . '.java';
            $compile = [$docker ? 'javac' : $cfg['javac'], '-encoding', 'UTF-8', '-Xlint:-options', '-d', 'out', $file];
            @mkdir($dir . DIRECTORY_SEPARATOR . 'out', 0777);
            $jvm = ['-Xmx' . $cfg['memory_mb'] . 'm', '-Xss1m', '-XX:+UseSerialGC', '-XX:TieredStopAtLevel=1', '-Xshare:auto',
                '-Dfile.encoding=UTF-8', '-Dstdin.encoding=UTF-8', '-Dstdout.encoding=UTF-8', '-Dstderr.encoding=UTF-8', '-cp', 'out'];
            $runCmd = array_merge([$docker ? 'java' : $cfg['java']], $jvm, [$mainClass]);
        } else {
            return $this->fail('rejected', 'Unsupported language.');
        }
        if (file_put_contents($dir . DIRECTORY_SEPARATOR . $file, $code) === false) return $this->fail('internal_error', 'Could not write the source file.');
        // Normalize client line endings so C/C++/Java stdin readers (fgets, getchar, getline, Scanner) never see stray CR bytes.
        $normalizedStdin = str_replace(["\r\n", "\r"], "\n", $stdin);
        if (file_put_contents($dir . DIRECTORY_SEPARATOR . 'input.txt', $normalizedStdin) === false) {
            return $this->fail('internal_error', 'Could not write the program input file.');
        }

        // ---- compile
        $t0 = microtime(true);
        $c = $this->exec($this->wrap($compile, $dir, $lang, 'compile', 'oc_c_' . basename($dir)), $dir, null, $cfg['compile_timeout'], $cfg['max_output'] * 2, $docker, 'oc_c_' . basename($dir));
        $compileMs = (int)round((microtime(true) - $t0) * 1000);
        $compileText = $this->clean(trim($c['stdout'] . "\n" . $c['stderr']), $dir);

        $result = [
            'status' => 'success',
            'compile' => ['ok' => false, 'output' => $compileText, 'timeMs' => $compileMs, 'command' => $this->displayCommand($lang)],
            'run' => null,
            'diagnostics' => $this->parseDiagnostics($lang, $compileText),
        ];
        if ($c['error'] !== null) {
            $result['status'] = $c['timedOut'] ? 'timeout' : 'internal_error';
            $result['compile']['output'] = $c['timedOut'] ? "Compilation timed out after {$cfg['compile_timeout']} seconds." : $c['error'];
            return $result;
        }
        if ($c['exitCode'] !== 0) {
            $result['status'] = 'compile_error';
            return $result;
        }
        $result['compile']['ok'] = true;

        // ---- run
        $name = 'oc_r_' . basename($dir);
        $t1 = microtime(true);
        $r = $this->exec($this->wrap($runCmd, $dir, $lang, 'run', $name), $dir, $dir . DIRECTORY_SEPARATOR . 'input.txt', $cfg['run_timeout'], $cfg['max_output'], $docker, $name);
        $runMs = (int)round((microtime(true) - $t1) * 1000);
        $stderr = $this->clean($r['stderr'], $dir);
        $stdinBytes = strlen($normalizedStdin);
        $stdinLines = $normalizedStdin === '' ? 0 : (substr_count($normalizedStdin, "\n") + 1);
        $result['run'] = [
            'stdout' => $r['stdout'], 'stderr' => $stderr, 'exitCode' => $r['exitCode'], 'timeMs' => $runMs,
            'truncated' => $r['truncated'], 'signal' => $r['signal'], 'timedOut' => $r['timedOut'],
            'stdinBytes' => $stdinBytes, 'stdinLines' => $stdinLines,
        ];
        if ($r['error'] !== null) {
            $result['status'] = 'internal_error';
            $result['run']['stderr'] = $r['error'];
        } elseif ($r['timedOut']) {
            $result['status'] = 'timeout';
            $result['run']['stderr'] = trim($stderr . "\nExecution stopped: time limit of {$cfg['run_timeout']} seconds exceeded (infinite loop or waiting for more input?).");
        } elseif ($r['truncated']) {
            $result['status'] = 'runtime_error';
            $result['run']['stderr'] = trim($stderr . "\nExecution stopped: output limit of {$cfg['max_output']} bytes exceeded.");
        } elseif ($r['signal'] !== null) {
            $result['status'] = 'runtime_error';
            $result['run']['stderr'] = trim($stderr . "\n" . $this->describeSignal($r['signal']));
        } elseif ($r['exitCode'] !== 0) {
            $result['status'] = 'runtime_error';
            $win = [3221225477 => 'access violation (invalid memory access)', 3221225725 => 'stack overflow', 3221225620 => 'integer division by zero', 3221226505 => 'abnormal termination (assertion failed or heap corruption)'];
            if (PHP_OS_FAMILY === 'Windows' && isset($win[$r['exitCode'] & 0xFFFFFFFF])) {
                $result['run']['stderr'] = trim($stderr . "\nProgram crashed: " . $win[$r['exitCode'] & 0xFFFFFFFF]);
            }
        }
        return $result;
    }

    // ------------------------------------------------------------ command wrapping
    /** Add resource limits (Linux prlimit) or docker isolation around a command. */
    private function wrap(array $cmd, string $dir, string $lang, string $step, string $name): array
    {
        $cfg = $this->cfg;
        $mem = (int)$cfg['memory_mb'];
        if ($cfg['mode'] === 'docker') {
            $image = $cfg['docker_images'][$lang];
            $args = [$cfg['docker'], 'run', '--rm', '--name', $name, '--network', 'none', '--memory', $mem . 'm', '--memory-swap', $mem . 'm',
                '--cpus', '1', '--pids-limit', '64', '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', '--user', '65534:65534',
                '--ulimit', 'fsize=10000000', '--ulimit', 'nofile=64', '-w', '/work', '-i'];
            if ($step === 'run') { $args[] = '--read-only'; $args[] = '-v'; $args[] = $dir . ':/work:ro'; $args[] = '--tmpfs'; $args[] = '/tmp:rw,size=32m'; }
            else { $args[] = '-v'; $args[] = $dir . ':/work:rw'; $args[] = '--tmpfs'; $args[] = '/tmp:rw,size=128m,exec'; }
            $args[] = $image;
            return array_merge($args, $cmd);
        }
        if (PHP_OS_FAMILY === 'Linux' && $this->hasPrlimit()) {
            $limits = $step === 'run'
                ? ['--cpu=' . ($cfg['run_timeout'] + 2), '--fsize=10000000', '--nofile=64', '--core=0']
                : ['--cpu=' . ($cfg['compile_timeout'] + 5), '--fsize=100000000', '--core=0'];
            // The JVM reserves a large virtual address space, so --as is only applied to native programs.
            if ($step === 'run' && $lang !== 'java') $limits[] = '--as=' . ($mem * 1024 * 1024);
            return array_merge(['prlimit'], $limits, ['--'], $cmd);
        }
        return $cmd;
    }

    private function hasPrlimit(): bool
    {
        static $has = null;
        if ($has === null) {
            $has = false;
            foreach (explode(PATH_SEPARATOR, (string)getenv('PATH')) as $p) if ($p !== '' && is_executable($p . '/prlimit')) { $has = true; break; }
        }
        return $has;
    }

    private function displayCommand(string $lang): string
    {
        return ['c' => 'gcc -O1 -Wall main.c -o prog -lm', 'cpp' => 'g++ -std=c++17 -O1 -Wall main.cpp -o prog', 'java' => 'javac Main.java'][$lang];
    }

    // --------------------------------------------------------------- process runner
    /**
     * Run a command with timeout and output caps. No shell involved.
     * stdout / stderr are captured through temporary files (not pipes) because stream_select()
     * does not work on proc_open pipes under Windows; the same code path is used on every OS.
     * @return array{stdout:string,stderr:string,exitCode:int,timedOut:bool,truncated:bool,signal:?int,error:?string}
     */
    private function exec(array $cmd, string $cwd, ?string $stdinFile, int $timeout, int $maxOut, bool $docker, string $containerName): array
    {
        $out = ['stdout' => '', 'stderr' => '', 'exitCode' => -1, 'timedOut' => false, 'truncated' => false, 'signal' => null, 'error' => null];
        $outFile = $cwd . '_stdout.txt';
        $errFile = $cwd . '_stderr.txt';
        $spec = [
            0 => $stdinFile !== null ? ['file', $stdinFile, 'r'] : ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
            1 => ['file', $outFile, 'w'],
            2 => ['file', $errFile, 'w'],
        ];
        // Keep compiler temporary files inside this request's working directory on D:.
        // Do not inherit the old Windows TEMP/TMP values from the Apache process.
        $env = [
            'PATH' => (string)getenv('PATH'),
            'HOME' => $cwd,
            'TMPDIR' => $cwd,
            'TEMP' => $cwd,
            'TMP' => $cwd,
            'LANG' => 'C.UTF-8',
            'LC_ALL' => 'C.UTF-8',
        ];

        foreach (['SystemRoot', 'SYSTEMROOT', 'windir', 'SystemDrive', 'ProgramFiles', 'ProgramFiles(x86)', 'ProgramData', 'OS', 'ComSpec', 'JAVA_HOME', 'LD_LIBRARY_PATH', 'DOCKER_HOST'] as $k) {
            $v = getenv($k);
            if ($v !== false && $v !== '') {
                $env[$k] = $v;
            }
        }

        try {
            $proc = @proc_open($cmd, $spec, $pipes, $docker ? null : $cwd, $env, ['bypass_shell' => true]);
            if (!is_resource($proc)) {
                $out['error'] = 'Could not start the toolchain "' . $cmd[0] . '". Is it installed and on the PATH? (see backend/config.php)';
                return $out;
            }
            $start = microtime(true);
            $exit = null; $sig = null;
            while (true) {
                $status = proc_get_status($proc);
                if (!$status['running']) {            // the exit code is only reliable on the first call that sees the process finished
                    $exit = $status['exitcode'];
                    if (!empty($status['signaled'])) $sig = $status['termsig'];
                    break;
                }
                clearstatcache(true, $outFile); clearstatcache(true, $errFile);
                if ((@filesize($outFile) ?: 0) > $maxOut || (@filesize($errFile) ?: 0) > $maxOut) { $out['truncated'] = true; }
                if ($out['truncated']) { $this->kill($proc, $docker, $containerName); break; }
                if ((microtime(true) - $start) > $timeout) { $out['timedOut'] = true; $this->kill($proc, $docker, $containerName); break; }
                usleep(10000);
            }
            if (!$out['timedOut'] && !$out['truncated']) {
                clearstatcache(true, $outFile); clearstatcache(true, $errFile);
                if ((@filesize($outFile) ?: 0) > $maxOut || (@filesize($errFile) ?: 0) > $maxOut) $out['truncated'] = true;
            }
            proc_close($proc);

            $rawOut = (string)@file_get_contents($outFile, false, null, 0, $maxOut);
            $rawErr = (string)@file_get_contents($errFile, false, null, 0, $maxOut);
            $out['stdout'] = $this->normalizeOutput($rawOut);
            $out['stderr'] = $this->normalizeOutput($rawErr);
            $out['exitCode'] = ($out['timedOut'] || $out['truncated']) ? -1 : ($exit ?? -1);
            if ($sig === null && $exit !== null && $exit > 128 && $exit < 160 && PHP_OS_FAMILY !== 'Windows' && !$out['timedOut']) $sig = $exit - 128; // docker / prlimit report signals as 128+n
            $out['signal'] = $sig;
            return $out;
        } finally {
            @unlink($outFile); @unlink($errFile);
        }
    }

    private function kill($proc, bool $docker, string $containerName): void
    {
        @proc_terminate($proc, 9);
        if ($docker) {
            $d = @proc_open([$this->cfg['docker'], 'kill', $containerName], [1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $p);
            if (is_resource($d)) proc_close($d);
        }
    }

    private function describeSignal(int $sig): string
    {
        $names = [4 => 'illegal instruction', 6 => 'abort (assertion failed / abnormal termination)', 7 => 'bus error', 8 => 'arithmetic exception (e.g. division by zero)',
            9 => 'killed (time or memory limit exceeded)', 11 => 'segmentation fault (invalid memory access)', 24 => 'CPU time limit exceeded', 25 => 'file size limit exceeded'];
        return 'Program terminated by signal ' . $sig . ': ' . ($names[$sig] ?? 'unknown');
    }

    // ------------------------------------------------------------ output handling
    private function normalizeOutput(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if (!mb_check_encoding($text, 'UTF-8')) $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        return $text;
    }

    private function clean(string $text, string $dir): string
    {
        $text = str_replace([$dir . DIRECTORY_SEPARATOR, $dir, '/work/'], '', $text);
        $text = preg_replace('/\x1b\[[0-9;]*[A-Za-z]/', '', $text);
        if (!mb_check_encoding($text, 'UTF-8')) $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        return $text;
    }

    /** Extract [line, col, severity, message] from gcc / javac output for the error panel. */
    private function parseDiagnostics(string $lang, string $text): array
    {
        $d = [];
        if ($lang === 'java') {
            if (preg_match_all('/^[^\s:]+\.java:(\d+):\s*(error|warning):\s*(.*)$/m', $text, $m, PREG_SET_ORDER)) {
                foreach ($m as $x) $d[] = ['line' => (int)$x[1], 'col' => null, 'severity' => $x[2], 'message' => trim($x[3])];
            }
        } elseif (preg_match_all('/^[^\s:]+:(\d+):(?:(\d+):)?\s*(fatal error|error|warning):\s*(.*)$/m', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) $d[] = ['line' => (int)$x[1], 'col' => $x[2] !== '' ? (int)$x[2] : null, 'severity' => $x[3] === 'warning' ? 'warning' : 'error', 'message' => trim($x[4])];
        }
        return array_slice($d, 0, 50);
    }

    /** @return array{0:string,1:string} [file/public class name, class that contains main] */
    private function javaClassNames(string $code): array
    {
        $tokens = array_values(array_filter((new Lexer('java'))->tokenize($code)['tokens'], fn($t) => $t['type'] !== 'COMMENT'));
        $public = null; $main = null; $first = null; $pkg = '';
        $depth = 0; $pending = null; $stack = []; // stack of [className, bodyDepth]
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $lx = $tokens[$i]['lexeme'];
            $type = $tokens[$i]['type'];
            if ($depth === 0 && $pkg === '' && $type === 'KEYWORD' && $lx === 'package') {
                $parts = [];
                for ($j = $i + 1; $j < $n && $tokens[$j]['lexeme'] !== ';'; $j++) {
                    $parts[] = $tokens[$j]['lexeme'];
                }
                $pkg = implode('', $parts);
                continue;
            }
            if ($type === 'KEYWORD' && in_array($lx, ['class', 'interface', 'enum'], true) && ($tokens[$i + 1]['type'] ?? '') === 'IDENTIFIER' && ($tokens[$i - 1]['lexeme'] ?? '') !== '.') {
                $pending = $tokens[$i + 1]['lexeme'];
                $first = $first ?? $pending;
                if ($depth === 0 && $public === null) {
                    for ($k = $i - 1; $k >= 0 && $k >= $i - 4; $k--) {
                        if ($tokens[$k]['lexeme'] === 'public') { $public = $pending; break; }
                        if (in_array($tokens[$k]['lexeme'], [';', '{', '}'], true)) break;
                    }
                }
            } elseif ($lx === '{' && $type === 'DELIMITER') {
                $depth++;
                if ($pending !== null) { $stack[] = [$pending, $depth]; $pending = null; }
            } elseif ($lx === '}' && $type === 'DELIMITER') {
                if ($stack && end($stack)[1] === $depth) array_pop($stack);
                $depth--;
            } elseif ($lx === 'main' && $type === 'IDENTIFIER' && ($tokens[$i - 1]['lexeme'] ?? '') === 'void' && ($tokens[$i + 1]['lexeme'] ?? '') === '(' && $stack && $main === null) {
                $main = end($stack)[0];
            }
        }
        $mainClass = $main ?? $public ?? $first ?? 'Main';
        $fqMain = $pkg !== '' ? ($pkg . '.' . $mainClass) : $mainClass;
        return [$public ?? $mainClass, $fqMain];
    }

    // ---------------------------------------------------------------- filesystem
    private function makeWorkDir(): ?string
    {
        $root = $this->cfg['workdir'];
        if (!is_dir($root) && !@mkdir($root, 0711, true) && !is_dir($root)) return null;
        $this->sweep($root);
        for ($i = 0; $i < 5; $i++) {
            $dir = $root . DIRECTORY_SEPARATOR . bin2hex(random_bytes(8));
            if (@mkdir($dir, $this->cfg['mode'] === 'docker' ? 0777 : 0700)) {
                if ($this->cfg['mode'] === 'docker') @chmod($dir, 0777);
                return $dir;
            }
        }
        return null;
    }

    /** Remove stale work directories left behind by crashed requests (older than 10 minutes). */
    private function sweep(string $root): void
    {
        if (mt_rand(1, 20) !== 1) return;
        foreach (@scandir($root) ?: [] as $e) {
            if ($e === '.' || $e === '..') continue;
            $p = $root . DIRECTORY_SEPARATOR . $e;
            if (is_dir($p) && preg_match('/^[0-9a-f]{16}$/', $e) && filemtime($p) < time() - 600) $this->removeDir($p);
        }
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) return;
        foreach (@scandir($dir) ?: [] as $e) {
            if ($e === '.' || $e === '..') continue;
            $p = $dir . DIRECTORY_SEPARATOR . $e;
            if (is_dir($p) && !is_link($p)) $this->removeDir($p); else @unlink($p);
        }
        @rmdir($dir);
    }

    private function fail(string $status, string $message): array
    {
        return ['status' => $status, 'compile' => ['ok' => false, 'output' => $message, 'timeMs' => 0, 'command' => ''], 'run' => null, 'diagnostics' => []];
    }
}
