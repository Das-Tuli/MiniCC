# Online Compiler - C, C++ and Java

A full-stack online compiler built with **HTML / CSS / JavaScript**, **PHP** and **MySQL**, developed with **VS Code** and served locally by **XAMPP**.
Every submission goes through four front-end compiler phases written in PHP, and is then compiled and executed by the real
`gcc`, `g++` and `javac` toolchains.

| Phase | Module | What it produces |
|---|---|---|
| 1. Lexical analysis | `backend/Compiler/Lexer.php` | tokens (type, lexeme, line, column), symbol table, lexical errors |
| 2. Syntax analysis | `backend/Compiler/Parser.php` | abstract syntax tree, syntax errors (with error recovery) |
| 3. Semantic analysis | `backend/Compiler/SemanticAnalyzer.php`, `SymbolTable.php` | scoped symbol table, declaration / type / scope / function diagnostics |
| 4. Intermediate code | `backend/Compiler/IntermediateCodeGenerator.php` | three-address code and quadruples |
| 5. Compile and run | `backend/Compiler/Executor.php` | gcc / g++ / javac compilation, execution with stdin, limits, runtime errors |

Language differences (keywords, operators, literals, library names, grammar extensions such as `::`, templates, generics,
`import`, annotations) live in `LanguageProfile.php` and in the language switches of the parser.

## 1. Install (XAMPP)

1. Copy this folder to `C:\xampp\htdocs\online-compiler` (Linux/macOS: `/opt/lampp/htdocs/online-compiler`).
2. Start **Apache** and **MySQL** in the XAMPP control panel.
3. Open `http://localhost/phpmyadmin`, choose *Import*, select `database/schema.sql` and run it
   (or run `mysql -u root < database/schema.sql`). This creates the `online_compiler` database and three tables.
4. Install the compilers and make sure they are on the `PATH` (open a new terminal and check `gcc --version`, `g++ --version`, `javac -version`):
   - **Windows**: MinGW-w64 (for example via MSYS2: `pacman -S mingw-w64-ucrt-x86_64-gcc`, then add `C:\msys64\ucrt64\bin` to PATH) and a JDK 17+ (Temurin).
     Or set the full paths in `backend/config.php` (`gcc`, `gpp`, `javac`, `java`). Restart Apache after changing PATH.
   - **Linux**: `sudo apt install build-essential default-jdk`.
5. Browse to `http://localhost/online-compiler/`.

Database credentials default to XAMPP's (`root`, empty password). Change them in `backend/config.php` or with environment
variables (`OC_DB_HOST`, `OC_DB_NAME`, `OC_DB_USER`, `OC_DB_PASS`). **If MySQL is unreachable the compiler still works as a guest**; only accounts, saved programs and history are disabled.

PHP 7.4 or newer is required (XAMPP 8.x is fine). Needed extensions: `pdo_mysql`, `mbstring`, `json` (all enabled in XAMPP).

## 2. Using it

* Pick a language, write code (line numbers, syntax highlighting, auto-indent, **Ctrl+Enter** runs), type program input in **Input**, press **Compile & Run**.
* **Analyze only** runs phases 1-4 without executing anything.
* **Output console** shows program output; **Errors & warnings** lists front-end diagnostics (click one to jump to its line) and the raw gcc/javac output.
* **Lexical Analysis** tabs: *Source Code*, *Tokens* (Token No., Lexeme, Token Type, Line, Column), *Symbol Table*, *Lexical Errors*.
  Further tabs show the syntax tree, semantic checks with the scoped symbol table, and the three-address code with quadruples.
* Register / log in to save programs and keep a compilation history (last 200 runs are kept per user).
* The *Example* menu includes deliberate lexical, syntax and semantic error demos for each language.

### How the front-end and the real compiler relate

The real toolchain is the authority on whether a program is valid. Phases 1-4 are an educational re-implementation: they explain
*what* the compiler sees. When the real compiler accepts a program but the analyzer reports something, the error panel labels it as
**advisory**. Semantic analysis and intermediate code are skipped when lexical or syntax errors exist (the tree would be incomplete).

### The IDE layout

| Area | What it does |
|---|---|
| Title bar | Language switch (C / C++ / Java), **Compile & Run**, **Analyze**, **Clear**, sign in / out |
| Activity bar (far left) | Show / hide the Explorer, the Compiler analysis panel and the Input/Output panel (choices are remembered) |
| Explorer | Example programs and deliberate error demos, saved programs and history (signed in), shortcut cheat-sheet |
| Editor | File tab, line numbers, syntax highlighting, current-line and error-line highlight, **A- / A+** font size |
| Bottom panel | **Input** (stdin) beside **Output** and **Problems** tabs; build errors switch to *Problems* automatically |
| Compiler analysis | 1 Lexical, 2 Syntax, 3 Semantic, 4 Intermediate code; the maximize button gives it the full width |
| Status bar | Progress and result (blue = ready, purple = running, green = success, red = failed), cursor position, language, execution mode |

Drag the splitters between the editor, the bottom panel and the analysis panel to resize them (double-click to reset).
The **Input | Output** divider in the bottom panel is draggable too (double-click to reset).
Shortcuts: **Ctrl+Enter** run, **Ctrl+S** save, **Tab / Shift+Tab** indent, **Ctrl+/** toggle `//` comment on the selected lines, **Ctrl + / Ctrl -** (or Ctrl+mouse wheel) editor zoom.
The editor auto-closes `(` `[` `{` `"` `'` (typing the closer overtypes it, Backspace removes an empty pair); it stays out of the way next to words, inside `//` comments and on `#include` lines.
On phones, **Compile & Run** / **Analyze** scroll the matching result panel into view.
On phones the explorer becomes a slide-in menu and the panels stack vertically.

## 3. Security and isolation (read this before putting it on a network)

Running other people's code is inherently dangerous. What this project does:

* every run gets a private random directory that is deleted afterwards; commands are executed **without a shell** (argument arrays);
* wall-clock timeouts (compile 20 s, run 5 s), output caps (64 KB), source/input size caps, per-session throttling, a cap on concurrent jobs;
* on Linux, `prlimit` adds CPU-time, address-space, file-size and open-file limits (Java uses `-Xmx` instead of an address-space limit);
* a **token-based security scan** rejects programs that use process, network, file-system, reflection or inline-assembly APIs (strings and comments are ignored);
* API: sessions with `HttpOnly` / `SameSite` cookies, CSRF token on every POST, prepared statements only, `password_hash`, login throttling, all output rendered with `textContent`.

**Execution mode `local` (default, for XAMPP on your own machine) is not a sandbox.** The scan is defence in depth and can be evaded by a determined attacker; on Windows
there are also no memory limits. Never expose `local` mode to untrusted users.

For anything shared, set `OC_EXEC_MODE=docker` (or `exec.mode` in `backend/config.php`) with Docker installed. Each compile and each run then happens in a throw-away container
with no network, a read-only root, all capabilities dropped, no new privileges, a non-root user, and memory / CPU / process-count limits. The PHP user must be allowed to run `docker`.
*(The docker mode could not be exercised in the environment this project was built in; test it on your machine before relying on it.)*

## 4. Project layout

```
index.html                 single-page UI
assets/css/style.css       styling (light and dark)
assets/js/editor.js        dependency-free code editor (line numbers, highlighting)
assets/js/render.js        renders analysis tabs, console and error panel
assets/js/app.js           UI logic, examples, accounts, saved programs, history
api/                       JSON endpoints: auth, analyze, compile, programs, history (+ bootstrap.php)
backend/config.php         settings (DB, toolchain paths, limits, execution mode)
backend/Database.php       PDO connection
backend/Compiler/          LanguageProfile, Lexer, Parser, Node, SymbolTable, SemanticAnalyzer,
                           IntermediateCodeGenerator, Pipeline, SecurityScanner, Executor
database/schema.sql        users, programs, compilations
examples/  tests/          sample programs and the regression test suite
```

### API

| Endpoint | Method | Purpose |
|---|---|---|
| `api/auth.php?action=me` | GET | session info, CSRF token, limits |
| `api/auth.php?action=register / login / logout` | POST | accounts |
| `api/analyze.php` | POST `{language, code}` | phases 1-4 only |
| `api/compile.php` | POST `{language, code, input}` | phases 1-4 + compile + run; logs history for signed-in users |
| `api/programs.php` | GET / POST | list, open, save (`?action=save`), delete (`?action=delete`) |
| `api/history.php` | GET / POST | list, open, clear (`?action=clear`) |

## 5. Tests

```
php tests/run_tests.php            # 42 checks
php tests/run_tests.php --update   # regenerate tests/expected.json after an intentional change
```

Valid programs must produce zero front-end diagnostics and run correctly; each invalid program (lexical / syntax / semantic, in all three languages) must match the recorded diagnostics and be rejected by the real compiler.

## 6. Known limitations

* The parser covers the common teaching subset: not supported are C++ lambdas, operator-overload bodies beyond declarations, function-pointer declarators, preprocessor macro expansion, Java lambdas / records / switch expressions / text-block interior checks, and annotations' arguments are only tokenised. Such programs still compile and run (the real toolchain handles them) but the front-end tabs may show a syntax diagnostic.
* Semantic checks are intentionally conservative: library types (STL, `java.util`) are treated as "unknown" and not type-checked.
* The security scan blocks file I/O (`fopen`, `ifstream`, `java.io.File` ...) by design.
* Only one source file per run; Java uses the public class name (or the class containing `main`) as the file name.
