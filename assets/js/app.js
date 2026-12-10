/**
 * app.js - wires the UI to the PHP API.
 */
(function () {
  'use strict';
  const $ = (id) => document.getElementById(id);
  const { h, clear } = window.Render;

  const state = { csrf: '', user: null, dbAvailable: false, programId: null, busy: false, limits: {} };

  // ------------------------------------------------------------------ examples
  const EXAMPLES = {
    c: {
      'Hello, World': '#include <stdio.h>\n\nint main(void) {\n    printf("Hello, World!\\n");\n    return 0;\n}\n',
      'Add two numbers (uses input)': '#include <stdio.h>\n\nint main(void) {\n    int a, b;\n    printf("Enter first number: ");\n    scanf("%d", &a);\n    printf("Enter second number: ");\n    scanf("%d", &b);\n    printf("Sum = %d\\n", a + b);\n    return 0;\n}\n',
      'Greet by name (string input)': '#include <stdio.h>\n\nint main(void) {\n    char name[100];\n    printf("Enter your name: ");\n    scanf(" %99[^\\n]", name);\n    printf("Hello, %s!\\n", name);\n    return 0;\n}\n',
      'Lexical error demo': '#include <stdio.h>\n\nint main(void) {\n    int 9lives = 3;\n    char c = \'ab\';\n    printf("unterminated);\n    int x = 12abc @ 4;\n    return 0;\n}\n',
      'Syntax error demo': '#include <stdio.h>\n\nint main(void) {\n    int x = 5\n    int y = ;\n    if (x > 3 {\n        printf("big\\n");\n    }\n    return 0;\n}\n',
      'Semantic error demo': '#include <stdio.h>\n\nint add(int a, int b) { return a + b; }\n\nint main(void) {\n    int x = 5;\n    int x = 6;\n    y = 10;\n    int r = add(1);\n    {\n        int inner = 3;\n    }\n    printf("%d", inner);\n    const int k = 1;\n    k = 2;\n    return 0;\n}\n',
    },
    cpp: {
      'Hello, World': '#include <iostream>\nusing namespace std;\n\nint main() {\n    cout << "Hello, World!" << endl;\n    return 0;\n}\n',
      'Add two numbers (uses input)': '#include <iostream>\nusing namespace std;\n\nint main() {\n    int a, b;\n    cout << "Enter first number: ";\n    cin >> a;\n    cout << "Enter second number: ";\n    cin >> b;\n    cout << "Sum = " << (a + b) << endl;\n    return 0;\n}\n',
      'Greet by name (string input)': '#include <iostream>\n#include <string>\nusing namespace std;\n\nint main() {\n    string name;\n    cout << "Enter your name: ";\n    getline(cin, name);\n    cout << "Hello, " << name << "!" << endl;\n    return 0;\n}\n',
      'Lexical error demo': '#include <iostream>\n\nint main() {\n    int 9lives = 3;\n    std::cout << "unterminated << std::endl;\n    int x = 1.2.3 ` 4;\n    return 0;\n}\n',
      'Syntax error demo': '#include <iostream>\nusing namespace std;\n\nint main() {\n    int x = 5\n    cout << x << endl\n    if (x > 3 {\n        cout << "big";\n    }\n    return 0;\n}\n',
      'Semantic error demo': '#include <iostream>\n#include <string>\nusing namespace std;\n\nclass A { public: int v; void f(int x) {} };\n\nint main() {\n    A a;\n    a.g();\n    a.f();\n    string s = 5;\n    int n = "text";\n    int z = undefinedVar + 1;\n    return 0;\n}\n',
    },
    java: {
      'Hello, World': 'public class Main {\n    public static void main(String[] args) {\n        System.out.println("Hello, World!");\n    }\n}\n',
      'Add two numbers (uses input)': 'import java.util.Scanner;\n\npublic class Main {\n    public static void main(String[] args) {\n        Scanner sc = new Scanner(System.in);\n        System.out.print("Enter first number: ");\n        int a = sc.nextInt();\n        System.out.print("Enter second number: ");\n        int b = sc.nextInt();\n        System.out.println("Sum = " + (a + b));\n    }\n}\n',
      'Greet by name (string input)': 'import java.util.Scanner;\n\npublic class Main {\n    public static void main(String[] args) {\n        Scanner sc = new Scanner(System.in);\n        System.out.print("Enter your name: ");\n        String name = sc.nextLine();\n        System.out.println("Hello, " + name + "!");\n    }\n}\n',
      'Lexical error demo': 'public class Main {\n    public static void main(String[] args) {\n        int 9lives = 3;\n        char c = \'ab\';\n        String s = "unterminated;\n        int x = 12abc # 4;\n    }\n}\n',
      'Syntax error demo': 'public class Main {\n    public static void main(String[] args) {\n        int x = 10;\n        System.out.println("x = " + x)\n        while (x > 0 {\n            x--;\n        }\n    }\n}\n',
      'Semantic error demo': 'public class Main {\n    static int twice(int v) { return v * 2; }\n\n    public static void main(String[] args) {\n        int a = 3.5;\n        boolean b = 5;\n        String s = 10;\n        int a = 4;\n        if (a) { }\n        undefinedVar++;\n        int r = twice(1, 2);\n        final int c = 1;\n        c = 2;\n        for (int i = 0; i < 3; i++) { }\n        System.out.println(i);\n    }\n}\n',
    },
  };

  // ------------------------------------------------------------------ storage
  const store = {
    get(k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
    set(k, v) { try { localStorage.setItem(k, v); } catch (e) { /* storage disabled */ } },
  };

  // ------------------------------------------------------------------- editor
  let draftTimer = null;
  const editor = new window.CodeEditor($('editor'), {
    onRun: () => compile(true),
    onCursor: (l, c) => { $('cursorPos').textContent = 'Ln ' + l + ', Col ' + c; },
    onChange: (v) => {
      clearTimeout(draftTimer);
      const lang = $('language').value;
      draftTimer = setTimeout(() => store.set('oc.code.' + lang, v), 150);
    },
  });

  function updateStdinMeta() {
    const val = $('stdin').value;
    const el = $('stdinMeta');
    if (!el) return;
    if (!val) { el.textContent = 'Empty'; return; }
    const lines = val.split('\n').length;
    const bytes = new Blob([val]).size;
    el.textContent = lines + ' line' + (lines === 1 ? '' : 's') + ' \u00b7 ' + bytes + ' B';
  }

  function firstExample(lang) { return EXAMPLES[lang][Object.keys(EXAMPLES[lang])[0]]; }

  const FILE_NAMES = { c: 'main.c', cpp: 'main.cpp', java: 'Main.java' };
  const LANG_NAMES = { c: 'C', cpp: 'C++', java: 'Java' };

  function setLanguage(lang, loadDraft) {
    $('language').value = lang;
    store.set('oc.lang', lang);
    editor.setLanguage(lang);
    document.querySelectorAll('#langSeg button').forEach((b) => b.setAttribute('aria-checked', String(b.dataset.lang === lang)));
    $('fileName').textContent = FILE_NAMES[lang];
    $('fileDot').className = 'lang-dot dot-' + lang;
    $('sbLang').textContent = LANG_NAMES[lang];
    renderExamples(lang);
    if (loadDraft) editor.value = store.get('oc.code.' + lang) || firstExample(lang);
    editor.setLanguage(lang);
  }

  /** Explorer sidebar: example programs, grouped into working programs and deliberate error demos. */
  function renderExamples(lang) {
    const ul = clear($('exampleList'));
    const names = Object.keys(EXAMPLES[lang]);
    const group = (title, isDemo) => {
      const items = names.filter((n) => /demo$/i.test(n) === isDemo);
      if (!items.length) return;
      ul.append(h('li', { class: 'tree-group', text: title }));
      items.forEach((name) => ul.append(h('li', null,
        h('button', { class: 'tree-item', title: 'Load: ' + name, onclick: () => loadExample(name) },
          h('span', { class: 'mk ' + (isDemo ? 'bug' : 'ok'), text: isDemo ? '!' : '\u25B8' }), name))));
    };
    group('Programs', false);
    group('Error demos', true);
  }

  function loadExample(name) {
    editor.value = EXAMPLES[$('language').value][name];
    $('stdin').value = '';
    store.set('oc.input', '');
    updateStdinMeta();
    state.programId = null;
    window.Render.resetPanels();
    setStatus('Loaded example: ' + name);
    closeDrawer();
    editor.focus();
  }

  // --------------------------------------------------------------------- API
  async function api(path, opts) {
    opts = opts || {};
    const init = { method: opts.body ? 'POST' : 'GET', credentials: 'same-origin', headers: {} };
    if (opts.body) { init.headers['Content-Type'] = 'application/json'; init.headers['X-CSRF-Token'] = state.csrf; init.body = JSON.stringify(opts.body); }
    let res;
    try { res = await fetch(path, init); } catch (e) { throw new Error('Could not reach the server. Is Apache running?'); }
    let data = null;
    try { data = await res.json(); } catch (e) { /* not JSON */ }
    if (res.status === 403 && !opts.retried) { await loadSession(); return api(path, Object.assign({}, opts, { retried: true })); }
    if (!data) throw new Error('The server returned an unexpected response (HTTP ' + res.status + '). Check the PHP error log.');
    if (!res.ok || data.ok === false) { const err = new Error(data.error || 'Request failed (HTTP ' + res.status + ').'); err.status = res.status; throw err; }
    return data;
  }

  async function loadSession() {
    const d = await api('api/auth.php?action=me');
    state.csrf = d.csrf; state.user = d.user; state.dbAvailable = d.dbAvailable; state.limits = d.limits || {};
    renderAccount();
  }

  function renderAccount() {
    const u = state.user;
    $('userLabel').textContent = u ? u.username : (state.dbAvailable ? '' : 'Guest mode (database offline)');
    $('userAvatar').hidden = !u;
    $('userAvatar').textContent = u ? u.username.charAt(0) : '';
    $('workspaceNote').hidden = !!u;
    $('btnLogin').hidden = !!u; $('btnLogout').hidden = !u;
    $('btnPrograms').hidden = !u; $('btnHistory').hidden = !u;
    $('btnSave').hidden = !u; $('programTitle').hidden = !u;
    $('btnLogin').disabled = !state.dbAvailable;
    $('btnLogin').title = state.dbAvailable ? '' : 'The database is not available - accounts are disabled';
  }

  // ------------------------------------------------------------------ actions
  function setStatus(text, cls) {
    $('statusLine').textContent = text || 'Ready';
    $('statusbar').className = 'statusbar ' + (cls || '');   // '', ok, bad, busy -> colours the status bar
  }
  function setBusy(b, withRun) {
    state.busy = b;
    ['btnCompile', 'btnAnalyze'].forEach((id) => { $(id).disabled = b; $(id).setAttribute('aria-busy', String(b)); });
    const cBtn = $('btnCompile');
    const lbl = cBtn.querySelector('.lbl');
    const icoRun = cBtn.querySelector('.ico-run');
    const icoSpin = cBtn.querySelector('.ico-spin');
    if (icoRun) icoRun.hidden = b && withRun;
    if (icoSpin) icoSpin.hidden = !(b && withRun);
    if (lbl) lbl.textContent = b && withRun ? 'Running\u2026' : 'Compile & Run';
    const aLbl = $('btnAnalyze').querySelector('.lbl');
    if (aLbl) aLbl.textContent = b && !withRun ? 'Analyzing\u2026' : 'Analyze';
  }

  function showResult(d, source) {
    window.Render.analysis(d.analysis, source);
    const all = (d.diagnostics || []).slice();
    const exec = d.execution || null;
    const marks = all.map((x) => ({ line: x.line, severity: x.severity, message: x.message }));
    if (exec) exec.diagnostics.forEach((x) => marks.push({ line: x.line, severity: x.severity, message: x.message }));
    editor.setMarks(marks);
    window.Render.errors(all, exec, (line, col) => editor.goTo(line, col));
    if (exec) window.Render.output(exec, source);
    // show what matters: build problems -> PROBLEMS, otherwise the program's OUTPUT
    const buildFailed = exec && ['compile_error', 'blocked', 'rejected'].includes(exec.status);
    if (buildFailed || (!exec && all.length)) showIo('problems'); else if (exec) showIo('output');
  }

  /** Check if source code outside comments/strings reads from stdin. */
  function codeReadsStdin(source, lang) {
    const cleaned = String(source || '')
      .replace(/\/\*[\s\S]*?\*\//g, ' ')
      .replace(/\/\/[^\n]*/g, ' ')
      .replace(/"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'/g, ' ');
    if (lang === 'java') return /\b(Scanner|BufferedReader|System\.in)\b/.test(cleaned);
    if (lang === 'cpp') return /\b(cin|getline|scanf|getchar|fgets|gets)\b/.test(cleaned);
    return /\b(scanf|getchar|fgets|gets)\b/.test(cleaned);
  }

  /** Extract output-prompt -> input-field steps from source code so the modal can show the user's own prompt text. */
  function extractInputPrompts(source, lang) {
    const noComments = String(source || '')
      .replace(/\/\*[\s\S]*?\*\//g, '')
      .replace(/\/\/[^\n]*/g, '');
    const lines = noComments.split('\n');
    const items = [];
    let pendingPrompt = '';
    let lastWasTokenInput = false;

    const cleanPrompt = (raw) => raw
      .replace(/\\n/g, ' ')
      .replace(/\\t/g, ' ')
      .replace(/\\"/g, '"')
      .replace(/\s+/g, ' ')
      .trim();

    for (let i = 0; i < lines.length; i++) {
      const line = lines[i].trim();
      if (!line) continue;

      // Capture string literals from printf / puts / cout / System.out.print*
      if (lang === 'c' || lang === 'cpp') {
        const pm = line.match(/\b(?:printf|puts)\s*\(\s*"((?:\\.|[^"\\])*)"/);
        if (pm) {
          const p = cleanPrompt(pm[1]);
          if (p && !/%[sdfclux]/.test(p)) pendingPrompt = p;
        }
        const cm = line.match(/\b(?:std::)?cout\s*<<\s*"((?:\\.|[^"\\])*)"/);
        if (cm) {
          const p = cleanPrompt(cm[1]);
          if (p) pendingPrompt = p;
        }
      } else if (lang === 'java') {
        const jm = line.match(/\bSystem\.out\.print(?:ln|f)?\s*\(\s*"((?:\\.|[^"\\])*)"/);
        if (jm) {
          const p = cleanPrompt(jm[1]);
          if (p) pendingPrompt = p;
        }
      }

      // Detect input statements
      if (lang === 'c' || lang === 'cpp') {
        const sm = line.match(/\bscanf\s*\(\s*"((?:\\.|[^"\\])*)"/);
        if (sm) {
          const specs = (sm[1].match(/%(?:\d+)?(?:\[[^\]]+\]|[a-zA-Z]+)/g) || []).length || 1;
          if (specs === 1) {
            items.push({ label: pendingPrompt || ('Input ' + (items.length + 1)), placeholder: 'Enter text, number, or value\u2026' });
          } else {
            items.push({ label: pendingPrompt || ('Input ' + (items.length + 1) + ' (' + specs + ' values)'), placeholder: 'Enter ' + specs + ' values separated by spaces\u2026' });
          }
          pendingPrompt = '';
          lastWasTokenInput = true;
          continue;
        }
        if (/\b(?:fgets|gets)\s*\(/.test(line)) {
          items.push({ label: pendingPrompt || ('Input line ' + (items.length + 1)), placeholder: 'Enter a string or line of text\u2026' });
          pendingPrompt = '';
          lastWasTokenInput = false;
          continue;
        }
        if (/\bgetchar\s*\(/.test(line)) {
          // Ignore bare newline-consuming `getchar();` immediately after scanf/cin
          const isFlush = lastWasTokenInput && !pendingPrompt && !/=/.test(line);
          if (!isFlush) {
            items.push({ label: pendingPrompt || ('Character input ' + (items.length + 1)), placeholder: 'Enter a character or text\u2026' });
            pendingPrompt = '';
          }
          lastWasTokenInput = false;
          continue;
        }
        if (lang === 'cpp') {
          if (/\b(?:std::)?getline\s*\(/.test(line)) {
            items.push({ label: pendingPrompt || ('Input line ' + (items.length + 1)), placeholder: 'Enter a string or line of text\u2026' });
            pendingPrompt = '';
            lastWasTokenInput = false;
            continue;
          }
          const cinMatch = line.match(/\b(?:std::)?cin\s*(>>[\s\S]+)/);
          if (cinMatch) {
            const chain = (cinMatch[1].match(/>>/g) || []).length || 1;
            if (chain === 1) {
              items.push({ label: pendingPrompt || ('Input ' + (items.length + 1)), placeholder: 'Enter text, number, or value\u2026' });
            } else {
              items.push({ label: pendingPrompt || ('Input ' + (items.length + 1) + ' (' + chain + ' values)'), placeholder: 'Enter ' + chain + ' values separated by spaces\u2026' });
            }
            pendingPrompt = '';
            lastWasTokenInput = true;
            continue;
          }
        }
      } else if (lang === 'java') {
        if (/\.\s*nextLine\s*\(\s*\)/.test(line)) {
          const isFlush = lastWasTokenInput && !pendingPrompt && !/=/.test(line) && !/\breturn\b/.test(line);
          if (!isFlush) {
            items.push({ label: pendingPrompt || ('Input line ' + (items.length + 1)), placeholder: 'Enter a string or line of text\u2026' });
            pendingPrompt = '';
          }
          lastWasTokenInput = false;
          continue;
        }
        if (/\.\s*next(?:Int|Long|Double|Float|Short|Byte|Boolean)?\s*\(\s*\)|\.\s*readLine\s*\(\s*\)/.test(line)) {
          items.push({ label: pendingPrompt || ('Input ' + (items.length + 1)), placeholder: 'Enter text, number, or value\u2026' });
          pendingPrompt = '';
          lastWasTokenInput = !/\.\s*readLine\s*\(\s*\)/.test(line);
          continue;
        }
      }
    }
    return items;
  }

  let promptMode = 'guided';
  let promptItems = [];

  function setPromptMode(mode) {
    promptMode = mode;
    document.querySelectorAll('#promptModeTabs button').forEach((b) => b.classList.toggle('active', b.dataset.pmode === mode));
    $('promptGuidedBox').hidden = mode !== 'guided';
    $('promptStdin').hidden = mode !== 'raw';
    if (mode === 'guided' && promptItems.length) {
      const existing = $('promptStdin').value.split('\n');
      const fields = $('promptGuidedBox').querySelectorAll('input.prompt-field');
      fields.forEach((f, idx) => { f.value = existing[idx] !== undefined ? existing[idx] : f.value; });
      if (fields[0]) fields[0].focus();
    } else {
      syncGuidedToRaw();
      $('promptStdin').focus();
    }
  }

  function syncGuidedToRaw() {
    if (promptMode !== 'guided' || !promptItems.length) return;
    const vals = [...$('promptGuidedBox').querySelectorAll('input.prompt-field')].map((f) => f.value);
    while (vals.length && vals[vals.length - 1] === '') vals.pop();
    $('promptStdin').value = vals.join('\n');
  }

  function openInputPrompt() {
    if (!$('inputPromptDialog')) { compile(true, true); return; }
    promptItems = extractInputPrompts(editor.value, $('language').value);
    const box = clear($('promptGuidedBox'));
    const existingLines = $('stdin').value ? $('stdin').value.split('\n') : [];
    $('promptStdin').value = $('stdin').value;

    if (promptItems.length) {
      promptItems.forEach((item, idx) => {
        const inputEl = h('input', {
          type: 'text',
          class: 'prompt-field',
          value: existingLines[idx] !== undefined ? existingLines[idx] : '',
          placeholder: item.placeholder,
        });
        inputEl.addEventListener('input', syncGuidedToRaw);
        inputEl.addEventListener('keydown', (e) => {
          if (e.key === 'Enter') {
            const fields = [...box.querySelectorAll('input.prompt-field')];
            const next = fields[idx + 1];
            if (next) {
              e.preventDefault();
              next.focus();
            }
          }
        });
        box.append(h('label', { class: 'prompt-item' },
          h('span', { class: 'prompt-label' }, h('span', { class: 'prompt-idx', text: '#' + (idx + 1) }), item.label),
          inputEl));
      });
      $('promptModeTabs').hidden = false;
      setPromptMode('guided');
    } else {
      $('promptModeTabs').hidden = true;
      setPromptMode('raw');
    }

    $('inputPromptDialog').showModal();
    if (promptItems.length) {
      const first = box.querySelector('input.prompt-field');
      if (first) first.focus();
    } else {
      $('promptStdin').focus();
    }
  }

  async function compile(withRun, allowEmptyStdin) {
    if (state.busy) return;
    const source = editor.value;
    const lang = $('language').value;
    const inputText = $('stdin').value;
    if (withRun && !allowEmptyStdin && inputText === '' && codeReadsStdin(source, lang)) {
      openInputPrompt();
      return;
    }
    store.set('oc.code.' + lang, source);
    store.set('oc.input', inputText);
    setBusy(true, withRun);
    setStatus(withRun ? 'Compiling and running\u2026' : 'Analyzing\u2026', 'busy');
    if (withRun) {
      clear($('output')).append(h('span', { class: 'muted', text: 'Compiling and executing program\u2026' }));
      $('outBadge').textContent = 'running';
      $('outBadge').className = 'badge';
      showIo('output');
    }
    try {
      const d = await api(withRun ? 'api/compile.php' : 'api/analyze.php', {
        body: { language: lang, code: source, input: inputText, programId: state.programId },
      });
      showResult(d, source);
      revealResults(withRun);
      if (withRun) {
        const s = d.execution.status;
        const msg = { success: 'Finished successfully', compile_error: 'Compilation failed', runtime_error: 'Runtime error', timeout: 'Time limit exceeded', blocked: 'Program rejected by the security scan', rejected: 'Request rejected', internal_error: 'Server error' }[s] || s;
        setStatus(msg + (d.loggedIn ? '' : ''), s === 'success' ? 'ok' : 'bad');
      } else {
        const n = (d.diagnostics || []).filter((x) => x.severity === 'error').length;
        setStatus(n ? n + ' error(s) found by the analysis' : 'Analysis finished: no errors', n ? 'bad' : 'ok');
      }
    } catch (e) {
      setStatus(e.message, 'bad');
      if (withRun) { const o = clear($('output')); o.append(h('span', { class: 'stderr', text: e.message })); showIo('output'); }
    } finally {
      setBusy(false);
    }
  }

  /** On phones the results are stacked below the editor: bring them into view after a run (no-op on desktop). */
  function revealResults(withRun) {
    if (!narrow.matches) return;
    const el = withRun ? $('bottomPanel') : $('analysisPanel');
    if (el.getBoundingClientRect().top > window.innerHeight * 0.45) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  function clearAll() {
    // Clear is destructive (the draft is also wiped from local storage): confirm when there is real code to lose
    if (editor.value.trim().length > 40 && !confirm('Clear the editor, input and results? This cannot be undone.')) return;
    editor.value = '';
    $('stdin').value = '';
    store.set('oc.input', '');
    updateStdinMeta();
    state.programId = null;
    $('programTitle').value = '';
    window.Render.resetPanels();
    setStatus('');
    editor.focus();
  }

  // -------------------------------------------------------------- auth dialog
  let authMode = 'login';
  function setAuthMode(m) {
    authMode = m;
    document.querySelectorAll('#authForm [data-mode]').forEach((b) => b.classList.toggle('active', b.dataset.mode === m));
    $('auEmailRow').hidden = m !== 'register';
    $('auEmail').required = m === 'register';
    $('auSubmit').textContent = m === 'login' ? 'Log in' : 'Create account';
    $('auPass').autocomplete = m === 'login' ? 'current-password' : 'new-password';
    $('auError').textContent = '';
  }

  async function submitAuth(e) {
    e.preventDefault();
    $('auError').textContent = '';
    $('auSubmit').disabled = true;
    try {
      const body = { username: $('auUser').value.trim(), password: $('auPass').value };
      if (authMode === 'register') body.email = $('auEmail').value.trim();
      const d = await api('api/auth.php?action=' + authMode, { body });
      state.user = d.user; state.csrf = d.csrf || state.csrf;
      $('auPass').value = '';
      $('authDialog').close();
      renderAccount();
      setStatus('Welcome, ' + d.user.username + '!', 'ok');
    } catch (err) {
      $('auError').textContent = err.message;
    } finally {
      $('auSubmit').disabled = false;
    }
  }

  async function logout() {
    try { await api('api/auth.php?action=logout', { body: {} }); await loadSession(); } catch (e) { setStatus(e.message, 'bad'); }
    state.programId = null;
    setStatus('Signed out.');
  }

  // ------------------------------------------------------- programs / history
  async function saveProgram() {
    const title = $('programTitle').value.trim();
    if (!title) { setStatus('Enter a program title first.', 'bad'); $('programTitle').focus(); return; }
    try {
      const d = await api('api/programs.php?action=save', { body: { id: state.programId, title, language: $('language').value, code: editor.value, input: $('stdin').value } });
      state.programId = d.id;
      setStatus('Saved "' + d.title + '".', 'ok');
    } catch (e) { setStatus(e.message, 'bad'); }
  }

  function fmtDate(s) { return s ? s.replace(' ', ' ').slice(0, 16) : ''; }

  async function showPrograms() {
    $('listTitle').textContent = 'My saved programs';
    $('listClear').hidden = true;
    const body = clear($('listBody'));
    body.append(h('p', { class: 'muted', text: 'Loading\u2026' }));
    $('listDialog').showModal();
    try {
      const d = await api('api/programs.php');
      clear(body);
      if (!d.programs.length) { body.append(h('p', { class: 'muted', text: 'You have not saved any programs yet. Write some code, enter a title and press Save.' })); return; }
      d.programs.forEach((p) => body.append(h('div', { class: 'list-row' },
        h('div', { class: 'grow' }, h('div', { text: p.title, style: 'font-weight:600' }), h('div', { class: 'muted', text: p.language.toUpperCase() + ' \u00b7 ' + fmtDate(p.updated_at) })),
        h('button', { class: 'btn small', onclick: () => openProgram(p.id) }, 'Open'),
        h('button', { class: 'btn small', onclick: async () => { if (!confirm('Delete "' + p.title + '"?')) return; await api('api/programs.php?action=delete', { body: { id: p.id } }); showPrograms(); } }, 'Delete'))));
    } catch (e) { clear(body).append(h('p', { class: 'form-error', text: e.message })); }
  }

  async function openProgram(id) {
    try {
      const d = (await api('api/programs.php?id=' + id)).program;
      setLanguage(d.language, false);
      editor.value = d.code; $('stdin').value = d.input || '';
      store.set('oc.input', $('stdin').value);
      updateStdinMeta();
      state.programId = d.id; $('programTitle').value = d.title;
      window.Render.resetPanels();
      $('listDialog').close();
      setStatus('Opened "' + d.title + '".');
    } catch (e) { setStatus(e.message, 'bad'); }
  }

  async function showHistory() {
    $('listTitle').textContent = 'Compilation history (latest 50)';
    $('listClear').hidden = false;
    const body = clear($('listBody'));
    body.append(h('p', { class: 'muted', text: 'Loading\u2026' }));
    $('listDialog').showModal();
    try {
      const d = await api('api/history.php');
      clear(body);
      if (!d.history.length) { body.append(h('p', { class: 'muted', text: 'Nothing here yet. Your compilations are recorded when you are signed in.' })); return; }
      d.history.forEach((x) => body.append(h('div', { class: 'list-row' },
        h('span', { class: 'tag ' + (x.status === 'success' ? 'semantic' : 'error'), text: x.status.replace('_', ' ') }),
        h('div', { class: 'grow' }, h('div', { class: 'mono', text: x.snippet.replace(/\s+/g, ' ') }), h('div', { class: 'muted', text: x.language.toUpperCase() + ' \u00b7 ' + fmtDate(x.created_at) + (x.exec_time_ms != null ? ' \u00b7 ' + x.exec_time_ms + ' ms' : '') })),
        h('button', { class: 'btn small', onclick: () => openHistory(x.id) }, 'Restore'))));
    } catch (e) { clear(body).append(h('p', { class: 'form-error', text: e.message })); }
  }

  async function openHistory(id) {
    try {
      const d = (await api('api/history.php?id=' + id)).entry;
      setLanguage(d.language, false);
      editor.value = d.code; $('stdin').value = d.input || '';
      store.set('oc.input', $('stdin').value);
      updateStdinMeta();
      state.programId = null;
      window.Render.resetPanels();
      $('listDialog').close();
      setStatus('Restored the code from ' + fmtDate(d.created_at) + '.');
    } catch (e) { setStatus(e.message, 'bad'); }
  }

  // -------------------------------------------------------------------- tabs
  function wireTabs() {
    $('phaseTabs').addEventListener('click', (e) => {
      const b = e.target.closest('button[data-tab]'); if (!b) return;
      document.querySelectorAll('#phaseTabs button').forEach((x) => { x.classList.toggle('active', x === b); x.setAttribute('aria-selected', String(x === b)); });
      document.querySelectorAll('.tabpane').forEach((p) => p.classList.toggle('active', p.id === 'pane-' + b.dataset.tab));
    });
    $('lexTabs').addEventListener('click', (e) => {
      const b = e.target.closest('button[data-sub]'); if (!b) return;
      document.querySelectorAll('#lexTabs button').forEach((x) => x.classList.toggle('active', x === b));
      document.querySelectorAll('.subpane').forEach((p) => p.classList.toggle('active', p.id === 'sub-' + b.dataset.sub));
    });
  }


  // ===================================================================== IDE shell
  const narrow = window.matchMedia('(max-width: 900px)');

  function closeDrawer() { document.body.classList.remove('drawer-open'); $('backdrop').hidden = true; }
  function openDrawer() { document.body.classList.add('drawer-open'); $('backdrop').hidden = false; }

  /** Switch between the OUTPUT and PROBLEMS tabs of the bottom panel. */
  function showIo(name) {
    document.querySelectorAll('#ioTabs button').forEach((b) => { const on = b.dataset.io === name; b.classList.toggle('active', on); b.setAttribute('aria-selected', String(on)); });
    $('output').hidden = name !== 'output';
    $('errors').hidden = name !== 'problems';
    if (document.body.classList.contains('no-panel')) setView('no-panel', 'actPanel', true);
  }

  /** Show / hide a major area (sidebar, analysis panel, bottom panel) and remember the choice. */
  function setView(cls, btnId, visible) {
    document.body.classList.toggle(cls, !visible);
    $(btnId).classList.toggle('active', visible);
    $(btnId).setAttribute('aria-pressed', String(visible));
    store.set('oc.ui.' + cls, visible ? '0' : '1');
  }
  function toggleView(cls, btnId) { setView(cls, btnId, document.body.classList.contains(cls)); }

  /** Draggable splitter that writes a CSS variable on <html>. axis 'x'|'y'; invert when dragging up/left grows the target. */
  function splitter(id, o) {
    const el = $(id), root = document.documentElement;
    const apply = (px) => { px = Math.max(o.min, Math.min(o.max(), px)); root.style.setProperty(o.cssVar, px + 'px'); return px; };
    const saved = parseFloat(store.get('oc.ui.' + o.cssVar));
    if (saved) apply(saved);
    el.addEventListener('pointerdown', (e) => {
      e.preventDefault();
      el.setPointerCapture(e.pointerId);
      el.classList.add('drag'); document.body.classList.add('dragging');
      const start = o.axis === 'y' ? e.clientY : e.clientX, base = o.current();
      const move = (ev) => { const d = (o.axis === 'y' ? ev.clientY : ev.clientX) - start; apply(base + (o.invert ? -d : d)); };
      const up = () => {
        el.classList.remove('drag'); document.body.classList.remove('dragging');
        el.removeEventListener('pointermove', move); el.removeEventListener('pointerup', up); el.removeEventListener('pointercancel', up);
        store.set('oc.ui.' + o.cssVar, String(Math.round(o.current())));
      };
      el.addEventListener('pointermove', move); el.addEventListener('pointerup', up); el.addEventListener('pointercancel', up);
    });
    el.addEventListener('dblclick', () => { root.style.removeProperty(o.cssVar); store.set('oc.ui.' + o.cssVar, ''); });
    el.addEventListener('keydown', (e) => {
      const keys = o.axis === 'y' ? { ArrowUp: 1, ArrowDown: -1 } : { ArrowLeft: 1, ArrowRight: -1 };
      if (!(e.key in keys)) return;
      e.preventDefault();
      store.set('oc.ui.' + o.cssVar, String(Math.round(apply(o.current() + keys[e.key] * 24))));
    });
  }

  function zoom(delta) {
    const px = editor.setFontSize((editor.fontSize || 14) + delta);
    store.set('oc.fontSize', String(px));
    if ($('fontSizeLabel')) $('fontSizeLabel').textContent = px + 'px';
    setStatus('Editor font size: ' + px + 'px');
  }

  function wireIde() {
    // language segmented control drives the (hidden) <select>, which owns the language state
    document.querySelectorAll('#langSeg button').forEach((b) => b.addEventListener('click', () => {
      if ($('language').value === b.dataset.lang) return;
      $('language').value = b.dataset.lang;
      $('language').dispatchEvent(new Event('change'));
    }));
    $('langSeg').addEventListener('keydown', (e) => {
      if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
      const order = ['c', 'cpp', 'java'], i = order.indexOf($('language').value);
      const next = order[(i + (e.key === 'ArrowRight' ? 1 : 2)) % 3];
      document.querySelector('#langSeg [data-lang="' + next + '"]').focus();
      document.querySelector('#langSeg [data-lang="' + next + '"]').click();
    });

    // activity bar + mobile drawer
    ['no-sidebar:actExplorer', 'no-analysis:actAnalysis', 'no-panel:actPanel'].forEach((pair) => {
      const [cls, id] = pair.split(':');
      const saved = store.get('oc.ui.' + cls);
      // mid-size screens start with the explorer collapsed so the editor and output keep enough room
      if (saved === '1' || (saved === null && cls === 'no-sidebar' && window.innerWidth < 1280 && window.innerWidth > 900)) setView(cls, id, false);
      $(id).addEventListener('click', () => toggleView(cls, id));
    });
    $('btnMenu').addEventListener('click', openDrawer);
    $('btnCloseDrawer').addEventListener('click', closeDrawer);
    $('backdrop').addEventListener('click', closeDrawer);
    narrow.addEventListener('change', closeDrawer);
    $('actAccount').addEventListener('click', () => {
      if (!state.user) { $('btnLogin').click(); return; }
      if (document.body.classList.contains('no-sidebar')) setView('no-sidebar', 'actExplorer', true);
      setStatus('Signed in as ' + state.user.username);
    });

    // splitters
    splitter('splitPanel', { axis: 'y', invert: true, cssVar: '--panel-h', min: 140, max: () => window.innerHeight * 0.7, current: () => $('bottomPanel').getBoundingClientRect().height });
    splitter('splitAnalysis', { axis: 'x', invert: true, cssVar: '--analysis-w', min: 320, max: () => $('main').getBoundingClientRect().width * 0.8, current: () => $('analysisPanel').getBoundingClientRect().width });
    splitter('splitIo', { axis: 'x', cssVar: '--io-in-w', min: 200, max: () => $('bottomPanel').getBoundingClientRect().width - 280, current: () => document.querySelector('#bottomPanel .io-in').getBoundingClientRect().width });
    $('btnMaxAnalysis').addEventListener('click', () => {
      const on = document.body.classList.toggle('analysis-max');
      if (on && document.body.classList.contains('no-analysis')) setView('no-analysis', 'actAnalysis', true);
      $('btnMaxAnalysis').setAttribute('aria-pressed', String(on));
    });
    if ($('btnCloseAnalysis')) {
      $('btnCloseAnalysis').addEventListener('click', () => {
        document.body.classList.remove('analysis-max');
        setView('no-analysis', 'actAnalysis', false);
      });
    }

    // bottom panel
    $('ioTabs').addEventListener('click', (e) => { const b = e.target.closest('button[data-io]'); if (b) showIo(b.dataset.io); });
    document.addEventListener('oc:reset', () => showIo('output'));
    if ($('btnPromptIn')) {
      $('btnPromptIn').addEventListener('click', openInputPrompt);
    }
    if ($('btnClearIn')) {
      $('btnClearIn').addEventListener('click', () => {
        $('stdin').value = '';
        store.set('oc.input', '');
        updateStdinMeta();
        $('stdin').focus();
        setStatus('Input cleared');
      });
    }
    $('btnClearOut').addEventListener('click', () => {
      clear($('output')).append(h('span', { class: 'muted', text: 'Output cleared.' }));
      $('outBadge').textContent = ''; $('outBadge').className = 'badge';
      showIo('output');
    });
    $('btnCopyOut').addEventListener('click', async () => {
      const text = $('errors').hidden ? $('output').innerText : $('errors').innerText;
      try { await navigator.clipboard.writeText(text); setStatus('Copied to the clipboard', 'ok'); }
      catch (e) { const r = document.createRange(); r.selectNodeContents($('errors').hidden ? $('output') : $('errors')); const sel = getSelection(); sel.removeAllRanges(); sel.addRange(r); setStatus('Press Ctrl+C to copy the selection'); }
    });

    // editor zoom, format + keyboard bindings
    const initFs = parseInt(store.get('oc.fontSize'), 10) || 14;
    editor.setFontSize(initFs);
    if ($('fontSizeLabel')) $('fontSizeLabel').textContent = (editor.fontSize || initFs) + 'px';
    if ($('btnFormat')) {
      $('btnFormat').addEventListener('click', () => {
        const changed = editor.format();
        setStatus(changed ? 'Formatted code indentation' : 'Code formatting is already clean', 'ok');
      });
    }
    $('btnZoomIn').addEventListener('click', () => zoom(1));
    $('btnZoomOut').addEventListener('click', () => zoom(-1));
    $('editor').addEventListener('wheel', (e) => { if (e.ctrlKey) { e.preventDefault(); zoom(e.deltaY < 0 ? 1 : -1); } }, { passive: false });
    document.addEventListener('keydown', (e) => {
      const mod = e.ctrlKey || e.metaKey;
      if (!mod) { if (e.key === 'Escape') closeDrawer(); return; }
      if (e.key === 's' || e.key === 'S') {
        e.preventDefault();
        if (state.user) saveProgram();
        else { setStatus('Sign in to save programs.', 'bad'); }
      } else if ($('editor').contains(e.target) && (e.key === '=' || e.key === '+')) { e.preventDefault(); zoom(1); }
      else if ($('editor').contains(e.target) && (e.key === '-' || e.key === '_')) { e.preventDefault(); zoom(-1); }
      else if ($('editor').contains(e.target) && e.key === '0') { e.preventDefault(); zoom(14 - editor.fontSize); }
    });
  }

  // -------------------------------------------------------------------- init
  async function init() {
    wireTabs();
    const lang = store.get('oc.lang');
    setLanguage(['c', 'cpp', 'java'].includes(lang) ? lang : 'c', true);
    $('stdin').value = store.get('oc.input') || '';
    updateStdinMeta();
    $('stdin').addEventListener('input', () => {
      store.set('oc.input', $('stdin').value);
      updateStdinMeta();
    });

    $('language').addEventListener('change', () => {
      state.programId = null;
      $('stdin').value = '';
      store.set('oc.input', '');
      updateStdinMeta();
      setLanguage($('language').value, true);
      window.Render.resetPanels();
      setStatus('');
    });
    $('btnCompile').addEventListener('click', () => compile(true));
    $('btnAnalyze').addEventListener('click', () => compile(false));
    $('btnClear').addEventListener('click', clearAll);
    $('btnSave').addEventListener('click', saveProgram);
    $('btnLogin').addEventListener('click', () => { setAuthMode('login'); $('authDialog').showModal(); $('auUser').focus(); });
    $('btnLogout').addEventListener('click', logout);
    $('btnPrograms').addEventListener('click', () => { closeDrawer(); showPrograms(); });
    $('btnHistory').addEventListener('click', () => { closeDrawer(); showHistory(); });
    $('authForm').addEventListener('submit', submitAuth);
    $('auCancel').addEventListener('click', () => $('authDialog').close());
    document.querySelectorAll('#authForm [data-mode]').forEach((b) => b.addEventListener('click', () => setAuthMode(b.dataset.mode)));
    $('listClose').addEventListener('click', () => $('listDialog').close());
    $('listClear').addEventListener('click', async () => {
      if (!confirm('Delete your entire compilation history?')) return;
      try { await api('api/history.php?action=clear', { body: {} }); showHistory(); } catch (e) { setStatus(e.message, 'bad'); }
    });
    document.addEventListener('oc:prompt-input', openInputPrompt);
    if ($('inputPromptForm')) {
      document.querySelectorAll('#promptModeTabs button').forEach((b) => {
        b.addEventListener('click', () => setPromptMode(b.dataset.pmode));
      });
      $('inputPromptForm').addEventListener('submit', (e) => {
        e.preventDefault();
        syncGuidedToRaw();
        $('stdin').value = $('promptStdin').value;
        store.set('oc.input', $('stdin').value);
        updateStdinMeta();
        $('inputPromptDialog').close();
        compile(true, true);
      });
      $('promptStdin').addEventListener('keydown', (e) => {
        if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
          e.preventDefault();
          $('inputPromptForm').requestSubmit();
        }
      });
      $('promptCancel').addEventListener('click', () => $('inputPromptDialog').close());
    }

    wireIde();
    try { await loadSession(); } catch (e) { setStatus(e.message, 'bad'); }
    $('sbMode').textContent = state.limits.mode ? 'Mode: ' + state.limits.mode : '';
    setStatus('');
  }

  init();
})();
