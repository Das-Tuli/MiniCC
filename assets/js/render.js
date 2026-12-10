/**
 * Render - turns the JSON returned by the API into DOM. All text goes through textContent,
 * never innerHTML, so source code or compiler messages can never inject markup.
 */
(function () {
  'use strict';

  function h(tag, props, ...kids) {
    const e = document.createElement(tag);
    for (const k in props || {}) {
      const v = props[k];
      if (v === false || v == null) continue;
      if (k === 'class') e.className = v;
      else if (k === 'text') e.textContent = v;
      else if (k.startsWith('on')) e.addEventListener(k.slice(2), v);
      else e.setAttribute(k, v === true ? '' : v);
    }
    for (const c of kids.flat()) if (c != null && c !== false) e.append(c.nodeType ? c : document.createTextNode(String(c)));
    return e;
  }
  const clear = (el) => { while (el.firstChild) el.removeChild(el.firstChild); return el; };
  const note = (cls, text) => h('div', { class: 'note ' + cls, text });
  const short = (s, n) => (s.length > n ? s.slice(0, n - 1) + '\u2026' : s);

  function table(headers, rows, opts) {
    opts = opts || {};
    const t = h('table', null,
      h('thead', null, h('tr', null, headers.map((x) => h('th', { text: x })))),
      h('tbody', null, rows));
    return h('div', { class: 'table-wrap' }, t);
  }

  function setBadge(id, count, kind) {
    const b = document.getElementById(id);
    if (!b) return;
    b.className = 'badge' + (kind ? ' ' + kind : '');
    b.textContent = count === '' || count == null ? '' : String(count);
  }

  // ------------------------------------------------------------------ lexical
  const TOKEN_TYPES_ORDER = ['KEYWORD', 'IDENTIFIER', 'INTEGER_CONSTANT', 'FLOAT_CONSTANT', 'BOOLEAN_CONSTANT', 'NULL_CONSTANT', 'STRING', 'CHARACTER', 'OPERATOR', 'DELIMITER', 'COMMENT', 'PREPROCESSOR', 'ANNOTATION'];

  function renderSource(el, source, errors) {
    clear(el);
    const byLine = {};
    for (const e of errors) (byLine[e.line] = byLine[e.line] || []).push(e);
    const lines = source.replace(/\r\n?/g, '\n').split('\n');
    const view = h('div', { class: 'src-view' });
    lines.forEach((text, i) => {
      const errs = byLine[i + 1] || [];
      const row = h('div', { class: 'src-line' + (errs.some((e) => e.severity === 'error') ? ' err' : '') },
        h('span', { class: 'n', text: i + 1 }), h('span', { class: 't', text: text === '' ? ' ' : text }));
      for (const e of errs) row.append(h('span', { class: 'msg', text: '\u2190 col ' + e.col + ': ' + e.message }));
      view.append(row);
    });
    el.append(view);
  }

  function renderTokens(el, lex) {
    clear(el);
    const tokens = lex.tokens;
    if (!tokens.length) { el.append(note('skip', 'No tokens: the program is empty.')); return; }
    let filter = null, limit = 1500;
    const chips = h('div', { class: 'chips' });
    const holder = h('div');
    const draw = () => {
      const list = filter ? tokens.filter((t) => t.type === filter) : tokens;
      const shown = list.slice(0, limit);
      const rows = shown.map((t) => h('tr', null,
        h('td', { text: t.no }), h('td', { class: 'mono', text: short(t.lexeme.replace(/\n/g, '\u21b5'), 60) }),
        h('td', null, h('span', { class: 'tok tok-' + t.type, text: t.type })),
        h('td', { text: t.line }), h('td', { text: t.col })));
      clear(holder).append(table(['Token No.', 'Lexeme', 'Token Type', 'Line', 'Column'], rows));
      if (list.length > shown.length) {
        holder.append(h('p', { class: 'muted' }, 'Showing ' + shown.length + ' of ' + list.length + ' tokens. ',
          h('button', { class: 'btn small', onclick: () => { limit = Infinity; draw(); } }, 'Show all')));
      }
      [...chips.children].forEach((c) => c.classList.toggle('on', (c.dataset.type || null) === filter));
    };
    const mkChip = (label, type, count) => {
      const c = h('span', { class: 'chip', text: label + (count != null ? ' ' + count : ''), onclick: () => { filter = type; draw(); }, role: 'button', tabindex: '0' });
      if (type) c.dataset.type = type;
      return c;
    };
    chips.append(mkChip('All', null, tokens.length));
    for (const t of TOKEN_TYPES_ORDER) if (lex.stats[t]) chips.append(mkChip(t, t, lex.stats[t]));
    el.append(h('div', { class: 'toolbar-line' }, h('strong', { text: tokens.length + ' tokens' }), chips), holder);
    draw();
  }

  function renderLexSymbols(el, lex) {
    clear(el);
    if (!lex.symbols.length) { el.append(note('skip', 'The program contains no identifiers.')); return; }
    const rows = lex.symbols.map((s) => h('tr', null,
      h('td', { class: 'mono', text: s.name }), h('td', { text: s.category }), h('td', { class: 'mono', text: s.type }),
      h('td', { text: s.line + ':' + s.col }), h('td', { text: s.count }), h('td', { class: 'wrap', text: s.lines.slice(0, 12).join(', ') + (s.lines.length > 12 ? ', \u2026' : '') })));
    el.append(h('p', { class: 'muted', text: 'Identifiers found by the lexer. The type is inferred from the tokens before each name; the scoped symbol table is built in the semantic phase.' }),
      table(['Name', 'Category', 'Data type', 'First seen (line:col)', 'Occurrences', 'Lines'], rows));
  }

  function renderLexErrors(el, lex) {
    clear(el);
    if (!lex.errors.length) { el.append(note('ok', '\u2714 No lexical errors: every character sequence forms a valid token.')); return; }
    const rows = lex.errors.map((e) => h('tr', null,
      h('td', { text: e.line }), h('td', { text: e.col }), h('td', null, h('span', { class: 'tag ' + e.severity, text: e.severity })),
      h('td', { class: 'mono', text: short(e.lexeme || '', 30) }), h('td', { class: 'wrap', text: e.message })));
    el.append(table(['Line', 'Column', 'Severity', 'Lexeme', 'Message'], rows));
  }

  // ------------------------------------------------------------------- syntax
  function buildTree(n, depth) {
    const label = h('span', { class: 't-' + n.type }, n.label, h('span', { class: 'ln', text: 'line ' + n.line }));
    if (!n.children.length) return h('div', { class: 'leaf t-' + n.type }, n.label, h('span', { class: 'ln', text: 'line ' + n.line }));
    const d = h('details', depth < 3 ? { open: true } : null, h('summary', null, label));
    n.children.forEach((c) => d.append(buildTree(c, depth + 1)));
    return d;
  }

  function renderSyntax(el, syn) {
    clear(el);
    if (syn.errors.length) {
      el.append(note('bad', syn.errors.length + ' syntax error' + (syn.errors.length > 1 ? 's' : '') + ' found. The parser recovered after each error and kept going, so several can be reported at once.'));
      const rows = syn.errors.map((e) => h('tr', null, h('td', { text: e.line }), h('td', { text: e.col }), h('td', { class: 'wrap', text: e.message })));
      el.append(table(['Line', 'Column', 'Message'], rows));
      if (syn.partialTree) el.append(h('p', { class: 'muted', style: 'margin-top:10px', text: 'Partial syntax tree (only the parts that parsed correctly):' }), h('div', { class: 'tree' }, buildTree(syn.partialTree, 0)));
      return;
    }
    el.append(note('ok', '\u2714 The program is grammatically correct. The abstract syntax tree has ' + syn.nodes + ' nodes.'));
    const treeView = h('div', { class: 'tree' }, buildTree(syn.tree, 0));
    const textView = h('pre', { class: 'code-block', text: syn.text, hidden: true, style: 'padding:8px 12px' });
    const setAll = (open) => treeView.querySelectorAll('details').forEach((d) => { d.open = open; });
    const bar = h('div', { class: 'toolbar-line' },
      h('button', { class: 'btn small', onclick: () => { treeView.hidden = false; textView.hidden = true; } }, 'Tree view'),
      h('button', { class: 'btn small', onclick: () => { treeView.hidden = true; textView.hidden = false; } }, 'Indented text'),
      h('button', { class: 'btn small', onclick: () => setAll(true) }, 'Expand all'),
      h('button', { class: 'btn small', onclick: () => setAll(false) }, 'Collapse all'));
    el.append(bar, treeView, textView);
  }

  // ----------------------------------------------------------------- semantic
  function renderSemantic(el, sem) {
    clear(el);
    if (sem.status === 'skipped') { el.append(note('skip', sem.reason)); return; }
    const d = sem.diagnostics;
    const errs = d.filter((x) => x.severity === 'error').length;
    el.append(errs ? note('bad', errs + ' semantic error' + (errs > 1 ? 's' : '') + ' and ' + (d.length - errs) + ' warning(s).')
      : d.length ? note('ok', '\u2714 No semantic errors. ' + d.length + ' warning(s).') : note('ok', '\u2714 No semantic errors: declarations, scopes, types and function calls are consistent.'));
    if (d.length) {
      el.append(table(['Severity', 'Category', 'Line', 'Message'], d.map((x) => h('tr', null,
        h('td', null, h('span', { class: 'tag ' + x.severity, text: x.severity })), h('td', { text: x.category }), h('td', { text: x.line }), h('td', { class: 'wrap', text: x.message })))));
    }
    el.append(h('h3', { style: 'margin:14px 0 6px;font-size:14px', text: 'Symbol table (scoped)' }));
    if (!sem.symbols.length) { el.append(h('p', { class: 'muted', text: 'No symbols declared.' })); return; }
    el.append(table(['Name', 'Type', 'Kind', 'Scope', 'Line declared'], sem.symbols.map((s) => h('tr', null,
      h('td', { class: 'mono', text: s.name }), h('td', { class: 'mono', text: s.type }), h('td', { text: s.kind }), h('td', { class: 'mono', text: s.scope }), h('td', { text: s.line })))));
  }

  // ---------------------------------------------------------------------- IR
  function renderIR(el, ir) {
    clear(el);
    if (ir.status === 'skipped') { el.append(note('skip', ir.reason)); return; }
    if (!ir.instructions.length) { el.append(note('skip', 'No executable code was found to translate.')); return; }
    if (ir.note) el.append(note('skip', ir.note));
    el.append(note('ok', ir.stats.instructions + ' instructions, ' + ir.stats.temporaries + ' temporaries, ' + ir.stats.labels + ' labels.'));
    const listing = h('div', { class: 'code-block' });
    let n = 0;
    for (const i of ir.instructions) {
      const structural = i.op === 'label' || i.op === 'func' || i.op === 'endfunc' || i.op === 'class';
      const cls = i.op === 'func' || i.op === 'class' ? 'fn' : i.op === 'label' ? 'lab' : '';
      listing.append(h('div', { class: 'l ' + cls }, h('span', { class: 'n', text: structural ? '' : ++n }), h('span', { class: 'c', text: (structural ? '' : '    ') + i.text })));
    }
    const quads = ir.instructions.filter((i) => !['label', 'func', 'endfunc', 'class', 'try', 'finally'].includes(i.op));
    const qrows = quads.slice(0, 1500).map((i, k) => h('tr', null, h('td', { text: k + 1 }), h('td', { class: 'mono', text: i.op }),
      h('td', { class: 'mono', text: i.a1 }), h('td', { class: 'mono', text: i.a2 }), h('td', { class: 'mono', text: i.res })));
    el.append(h('div', { class: 'split' },
      h('div', null, h('h3', { text: 'Three-address code' }), listing),
      h('div', null, h('h3', { text: 'Quadruples (operator, arg1, arg2, result)' }), table(['#', 'Op', 'Arg 1', 'Arg 2', 'Result'], qrows))));
  }

  // -------------------------------------------------------------- all phases
  function analysis(a, source) {
    const lex = a.lexical;
    const lexErrs = lex.errors.filter((e) => e.severity === 'error').length;
    renderSource(document.getElementById('sub-source'), source, lex.errors);
    renderTokens(document.getElementById('sub-tokens'), lex);
    renderLexSymbols(document.getElementById('sub-symbols'), lex);
    renderLexErrors(document.getElementById('sub-lexerrors'), lex);
    renderSyntax(document.getElementById('pane-syntax'), a.syntax);
    renderSemantic(document.getElementById('pane-semantic'), a.semantic);
    renderIR(document.getElementById('pane-ir'), a.intermediate);

    setBadge('bTokens', lex.tokens.length);
    setBadge('bSymbols', lex.symbols.length);
    setBadge('bLexErr', lex.errors.length || '\u2713', lex.errors.length ? (lexErrs ? 'err' : 'warn') : 'ok');
    setBadge('bLexical', lex.errors.length || '\u2713', lex.errors.length ? (lexErrs ? 'err' : 'warn') : 'ok');
    setBadge('bSyntax', a.syntax.errors.length || '\u2713', a.syntax.errors.length ? 'err' : 'ok');
    const sem = a.semantic;
    if (sem.status === 'skipped') setBadge('bSemantic', '\u2013');
    else {
      const e = sem.diagnostics.filter((x) => x.severity === 'error').length;
      setBadge('bSemantic', e || sem.diagnostics.length || '\u2713', e ? 'err' : sem.diagnostics.length ? 'warn' : 'ok');
    }
  }

  // ----------------------------------------------------------- console / errors
  function output(exec, source) {
    const out = document.getElementById('output');
    clear(out);
    const badge = document.getElementById('outBadge');
    const names = { success: 'success', compile_error: 'compile error', runtime_error: 'runtime error', timeout: 'time limit', blocked: 'blocked', rejected: 'rejected', internal_error: 'server error' };
    badge.className = 'badge' + (exec.status === 'success' ? ' ok' : ' err');
    badge.textContent = names[exec.status] || exec.status;
    if (!exec.compile.ok && !exec.run) {
      out.append(h('span', { class: 'stderr', text: exec.status === 'compile_error' ? 'Compilation failed — see the PROBLEMS tab for details.' : exec.compile.output }));
      return;
    }
    const r = exec.run || {};
    if (r.stdout) out.append(h('span', { class: 'stdout-text', text: r.stdout }));
    else if (exec.status === 'success') out.append(h('span', { class: 'muted', text: '(program finished with no output)' }));
    if (r.stderr) out.append(h('span', { class: 'stderr', text: r.stderr }));

    if (exec.status === 'success' && r.stdinBytes === 0 && typeof source === 'string' && /\b(scanf|getchar|fgets|gets|cin|getline|Scanner|BufferedReader)\b/.test(source)) {
      out.append(h('div', { class: 'io-notice' },
        h('span', { text: 'Program ran with an empty INPUT panel. Enter all required inputs in INPUT before running, or click ' }),
        h('button', { class: 'btn small secondary', style: 'margin-left:6px', onclick: () => document.dispatchEvent(new CustomEvent('oc:prompt-input')) }, 'Enter Input & Re-run')));
    }

    const stdinText = typeof r.stdinBytes === 'number'
      ? (r.stdinBytes === 0 ? 'stdin: empty' : 'stdin: ' + r.stdinLines + ' line' + (r.stdinLines === 1 ? '' : 's') + ' (' + r.stdinBytes + ' B)')
      : '';
    out.append(h('div', { class: 'exec-meta' },
      h('span', { class: 'exec-pill ' + (exec.status === 'success' ? 'ok' : 'err'), text: names[exec.status] || exec.status }),
      h('span', { text: 'Exit code: ' + (r.exitCode >= 0 ? r.exitCode : 'n/a') }),
      h('span', { text: 'Compile: ' + exec.compile.timeMs + ' ms' }),
      h('span', { text: 'Run: ' + (r.timeMs || 0) + ' ms' }),
      stdinText ? h('span', { text: stdinText }) : null
    ));
  }

  function errors(diags, exec, onJump) {
    const box = clear(document.getElementById('errors'));
    const badge = document.getElementById('errBadge');
    let errCount = 0, warnCount = 0;
    const toolchain = exec ? exec.diagnostics || [] : [];
    toolchain.forEach((d) => (d.severity === 'error' ? errCount++ : warnCount++));
    diags.forEach((d) => (d.severity === 'error' ? errCount++ : warnCount++));
    let any = false;

    if (exec && !exec.compile.ok && exec.compile.output) {
      any = true;
      const title = exec.status === 'blocked' || exec.status === 'rejected' ? 'Submission rejected' : exec.status === 'timeout' ? 'Compilation timed out' : 'Compiler output (' + (exec.compile.command ? exec.compile.command.split(' ')[0] : 'toolchain') + ')';
      box.append(h('div', { class: 'group-title', text: title }), h('pre', { text: exec.compile.output }));
    } else if (exec && exec.compile.ok && exec.compile.output.trim()) {
      any = true;
      box.append(h('div', { class: 'group-title', text: 'Compiler warnings' }), h('pre', { text: exec.compile.output }));
    }
    if (exec && exec.run && exec.run.stderr && ['runtime_error', 'timeout', 'internal_error'].includes(exec.status)) {
      any = true;
      box.append(h('div', { class: 'group-title', text: 'Runtime error' }), h('pre', { text: exec.run.stderr }));
    }
    if (diags.length) {
      any = true;
      const advisory = exec && exec.compile.ok;
      box.append(h('div', { class: 'group-title', text: 'Front-end analysis' + (advisory ? ' (advisory - the real compiler accepted this program)' : '') }));
      diags.forEach((d) => box.append(h('div', { class: 'diag', title: 'Jump to line', onclick: () => onJump(d.line, d.col || 1) },
        h('span', null, h('span', { class: 'tag ' + d.phase, text: d.phase }), ' ', h('span', { class: 'tag ' + d.severity, text: d.severity })),
        h('span', { class: 'loc', text: d.line + (d.col ? ':' + d.col : '') }), h('span', { text: d.message }))));
    }
    if (!any) box.append(h('p', { class: 'muted', text: '\u2714 No errors or warnings.' }));
    badge.className = 'badge ' + (errCount ? 'err' : warnCount ? 'warn' : 'ok');
    badge.textContent = errCount ? errCount + ' error' + (errCount > 1 ? 's' : '') : warnCount ? warnCount + ' warning' + (warnCount > 1 ? 's' : '') : '\u2713';
  }

  function resetPanels() {
    clear(document.getElementById('output')).append(h('span', { class: 'muted', text: 'Click "Compile & Run" to execute your program and view output here.' }));
    clear(document.getElementById('errors')).append(h('p', { class: 'muted', text: 'No errors or warnings.' }));
    ['outBadge', 'errBadge', 'bLexical', 'bSyntax', 'bSemantic', 'bTokens', 'bSymbols', 'bLexErr'].forEach((id) => setBadge(id, ''));
    const empty = { 'sub-source': 'Run the analysis to see results.', 'sub-tokens': '', 'sub-symbols': '', 'sub-lexerrors': '', 'pane-syntax': 'Run the analysis to see the abstract syntax tree.',
      'pane-semantic': 'Run the analysis to see semantic checks and the scoped symbol table.', 'pane-ir': 'Run the analysis to see the three-address code.' };
    for (const id in empty) { const el = clear(document.getElementById(id)); if (empty[id]) el.append(h('p', { class: 'muted', text: empty[id] })); }
    document.dispatchEvent(new CustomEvent('oc:reset')); // lets the layout switch back to the OUTPUT tab
  }

  window.Render = { h, clear, analysis, output, errors, resetPanels };
})();
