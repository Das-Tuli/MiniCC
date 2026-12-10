<?php
require_once __DIR__ . '/Lexer.php';

/**
 * SecurityScanner - rejects submissions that call process-, network- or file-system APIs.
 *
 * It inspects *tokens* (never comments or string literals), so a program that merely prints
 * the word "system" is not flagged. This is defence in depth only: the real isolation comes
 * from the execution mode (docker) and the resource limits applied by the Executor.
 */
class SecurityScanner
{
    private const C_FUNCS = ['system', 'popen', 'pclose', 'execl', 'execlp', 'execle', 'execv', 'execvp', 'execve', 'execvpe', 'fexecve', 'fork', 'vfork', 'clone',
        'posix_spawn', 'posix_spawnp', 'dlopen', 'dlsym', 'ptrace', 'socket', 'connect', 'bind', 'listen', 'accept', 'syscall', 'fopen', 'freopen', 'fdopen',
        'opendir', 'readdir', 'unlink', 'rmdir', 'mkdir', 'chmod', 'chown', 'chdir', 'chroot', 'tmpfile', 'tmpnam', 'mkstemp', 'symlink', 'link', 'mount',
        'setuid', 'setgid', 'kill', 'raise', 'signal', 'sigaction', 'WinExec', 'ShellExecute', 'CreateProcess', 'LoadLibrary'];
    private const CPP_TYPES = ['ifstream', 'ofstream', 'fstream', 'filesystem', 'thread', 'jthread', 'async'];
    private const C_HEADERS = '/#\s*include\s*[<"](?:sys\/socket|sys\/un|netinet\/|arpa\/|netdb|dlfcn|sys\/ptrace|sys\/mman|sys\/wait|sys\/syscall|windows|winsock|pty|spawn|linux\/)[^>"]*[>"]/i';
    private const C_ASM = ['asm', '__asm__', '__asm'];
    private const JAVA_IDS = ['ProcessBuilder', 'Process', 'File', 'FileReader', 'FileWriter', 'FileInputStream', 'FileOutputStream', 'RandomAccessFile', 'Files', 'Paths', 'Path',
        'Socket', 'ServerSocket', 'DatagramSocket', 'URL', 'URLConnection', 'HttpClient', 'HttpURLConnection', 'ClassLoader', 'URLClassLoader', 'Unsafe', 'Instrumentation',
        'ScriptEngineManager', 'SecurityManager', 'Desktop', 'MethodHandles', 'VarHandle', 'JarFile', 'ZipFile', 'FileChannel', 'WatchService', 'ServiceLoader'];

    /** @return string|null reason for rejection, or null when the program looks acceptable */
    public static function scan(string $language, string $source): ?string
    {
        $tokens = (new Lexer($language))->tokenize($source)['tokens'];
        $tokens = array_values(array_filter($tokens, fn($t) => $t['type'] !== 'COMMENT'));
        $n = count($tokens);
        $own = $language === 'java' ? [] : self::ownFunctions($tokens);
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if ($t['type'] === 'PREPROCESSOR' && preg_match(self::C_HEADERS, $t['lexeme'])) {
                return "Line {$t['line']}: this header gives access to sockets, processes or the system and is disabled: {$t['lexeme']}";
            }
            if ($t['type'] === 'KEYWORD' && in_array($t['lexeme'], self::C_ASM, true) && $language !== 'java') {
                return "Line {$t['line']}: inline assembly is disabled in this online compiler";
            }
            if ($t['type'] !== 'IDENTIFIER' && !($language !== 'java' && $t['type'] === 'KEYWORD')) continue;
            $name = $t['lexeme'];
            $next = $tokens[$i + 1]['lexeme'] ?? '';
            $prev = $tokens[$i - 1]['lexeme'] ?? '';

            if ($language === 'java') {
                if (in_array($name, self::JAVA_IDS, true)) return "Line {$t['line']}: '$name' (file / process / network access) is disabled in this online compiler";
                if ($name === 'Runtime' && ($tokens[$i + 2]['lexeme'] ?? '') === 'getRuntime') return "Line {$t['line']}: Runtime.getRuntime() is disabled in this online compiler";
                if (in_array($name, ['forName', 'getDeclaredMethod', 'setAccessible', 'newInstance'], true) && $prev === '.') return "Line {$t['line']}: reflection ('$name') is disabled in this online compiler";
                if ($name === 'System' && in_array($tokens[$i + 2]['lexeme'] ?? '', ['setSecurityManager', 'load', 'loadLibrary', 'setProperty', 'getenv', 'setIn', 'setOut', 'setErr'], true)) {
                    return "Line {$t['line']}: System." . $tokens[$i + 2]['lexeme'] . '() is disabled in this online compiler';
                }
                continue;
            }
            if ($prev === '.' || $prev === '->') continue; // member of a user object (e.g. list.remove / obj.link)
            if (isset($own[$name])) continue; // the program defines its own function with this name (graph connect(), list link() ...)
            if (in_array($name, self::C_FUNCS, true) && $next === '(') return "Line {$t['line']}: call to '$name()' (process / file / network access) is disabled in this online compiler";
            if ($language === 'cpp' && in_array($name, self::CPP_TYPES, true)) return "Line {$t['line']}: '$name' (file / thread access) is disabled in this online compiler";
        }
        return null;
    }

    /** Names the program itself defines *with a body*: "type name ( ... ) {". A bare prototype does not count. */
    private static function ownFunctions(array $tokens): array
    {
        $own = [];
        $n = count($tokens);
        for ($i = 1; $i < $n - 1; $i++) {
            if ($tokens[$i]['type'] !== 'IDENTIFIER' || $tokens[$i + 1]['lexeme'] !== '(') continue;
            $p = $tokens[$i - 1];
            $isTypeBefore = ($p['type'] === 'KEYWORD' && !in_array($p['lexeme'], ['return', 'else', 'case', 'sizeof', 'new', 'delete', 'throw', 'goto'], true))
                || $p['type'] === 'IDENTIFIER' || in_array($p['lexeme'], ['*', '&'], true);
            if (!$isTypeBefore) continue;
            $depth = 0; $j = $i + 1;
            for (; $j < $n; $j++) {
                if ($tokens[$j]['lexeme'] === '(') $depth++;
                elseif ($tokens[$j]['lexeme'] === ')') { $depth--; if ($depth === 0) break; }
            }
            $after = $tokens[$j + 1]['lexeme'] ?? '';
            if ($after === '{' || $after === 'const') $own[$tokens[$i]['lexeme']] = true;
        }
        return $own;
    }
}
