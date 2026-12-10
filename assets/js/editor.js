/**
 * CodeEditor - dependency-free code editor: a transparent <textarea> on top of a highlighted <pre>,
 * with a line-number gutter. Works offline (no CDN), which suits local XAMPP development.
 */
(function () {
  'use strict';

  const WORDS = {
    c: {
      kw: 'auto break case const continue default do else enum extern for goto if inline register restrict return sizeof static struct switch typedef union volatile while',
      ty: 'int char float double void long short signed unsigned _Bool bool size_t FILE',
    },
    cpp: {
      kw: 'alignas asm break case catch class const constexpr const_cast continue decltype default delete do dynamic_cast else enum explicit export extern final for friend goto if inline mutable namespace new noexcept nullptr operator override private protected public register reinterpret_cast return sizeof static static_assert static_cast struct switch template this thread_local throw try typedef typeid typename union using virtual volatile while true false',
      ty: 'int char float double void long short signed unsigned bool auto wchar_t string vector map set list pair size_t unordered_map unordered_set deque stack queue array',
    },
    java: {
      kw: 'abstract assert break case catch class const continue default do else enum extends final finally for goto if implements import instanceof interface native new package private protected public return static strictfp super switch synchronized this throw throws transient try volatile while true false null',
      ty: 'int char float double void long short byte boolean String Integer Double Long Boolean Character Object List ArrayList Map HashMap Set HashSet Scanner Math System StringBuilder',
    },
  };
  const SETS = {};
  for (const l in WORDS) SETS[l] = { kw: new Set(WORDS[l].kw.split(' ')), ty: new Set(WORDS[l].ty.split(' ')) };

  const TOKEN_RE = /(\/\/[^\n]*|\/\*[\s\S]*?(?:\*\/|$))|(^[ \t]*#[^\n]*)|("""[\s\S]*?(?:"""|$)|"(?:\\.|[^"\\\n])*"?|'(?:\\.|[^'\\\n])*'?)|(\b0[xX][0-9a-fA-F]+[uUlL]*\b|\b0[bB][01]+\b|(?:\b\d[\d_]*\.?[\d_]*|\.\d[\d_]*)(?:[eE][+-]?\d+)?[fFlLuUdD]*\b)|(@[A-Za-z_][\w.]*)|([A-Za-z_$][\w$]*)(\s*\()?/gm;

  function esc(s) {
    return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  }

  function highlight(src, lang) {
    const sets = SETS[lang] || SETS.c;
    let out = '', last = 0, m;
    TOKEN_RE.lastIndex = 0;
    while ((m = TOKEN_RE.exec(src)) !== null) {
      if (m[0] === '') { TOKEN_RE.lastIndex++; continue; }
      out += esc(src.slice(last, m.index));
      last = m.index + m[0].length;
      let cls = null, text = m[0];
      if (m[1] !== undefined) cls = 'cmt';
      else if (m[2] !== undefined) { cls = lang === 'java' ? null : 'pre'; }
      else if (m[3] !== undefined) cls = 'str';
      else if (m[4] !== undefined) cls = 'num';
      else if (m[5] !== undefined) cls = 'ann';
      else if (m[6] !== undefined) {
        if (sets.kw.has(m[6])) cls = 'kw';
        else if (sets.ty.has(m[6])) cls = 'ty';
        else if (m[7] !== undefined) {
          // identifier directly followed by "(" is a function name; keep the "(" outside the span
          out += '<span class="tk-fn">' + esc(m[6]) + '</span>' + esc(m[7]);
          continue;
        }
      }
      out += cls ? '<span class="tk-' + cls + '">' + esc(text) + '</span>' : esc(text);
    }
    return out + esc(src.slice(last));
  }

  class CodeEditor {
    constructor(root, opts) {
      this.root = root;
      this.opts = opts || {};
      this.lang = 'c';
      this.marks = new Map();
      this.root.innerHTML =
        '<div class="gutter"><div class="gutter-inner"></div></div>' +
        '<div class="code-wrap"><div class="bars" aria-hidden="true"><div class="bars-inner"></div></div><pre aria-hidden="true"><code></code></pre>' +
        '<textarea spellcheck="false" autocapitalize="off" autocomplete="off" autocorrect="off" wrap="off" aria-label="Source code editor"></textarea></div>';
      this.gutter = root.querySelector('.gutter');
      this.gutterInner = root.querySelector('.gutter-inner');
      this.codeEl = root.querySelector('code');
      this.ta = root.querySelector('textarea');
      this.barsInner = root.querySelector('.bars-inner');
      this.lineCount = 0;
      this.curLine = 1;
      this.ta.addEventListener('input', () => this.refresh());
      this.ta.addEventListener('scroll', () => this.syncScroll());
      this.ta.addEventListener('keydown', (e) => this.onKey(e));
      ['keyup', 'click', 'focus', 'select'].forEach((ev) => this.ta.addEventListener(ev, () => this.updateCursor()));
      new ResizeObserver(() => this.syncScroll()).observe(root);
      this.refresh();
    }

    get value() { return this.ta.value; }
    set value(v) { this.ta.value = v; this.marks.clear(); this.refresh(); this.ta.scrollTop = 0; this.ta.scrollLeft = 0; this.syncScroll(); }
    focus() { this.ta.focus(); }
    setLanguage(lang) { this.lang = lang; this.refresh(); }

    refresh() {
      const v = this.ta.value;
      this.codeEl.innerHTML = highlight(v, this.lang) + '\n';
      const n = v.split('\n').length;
      if (n !== this.lineCount) { this.lineCount = n; this.renderGutter(); }
      this.gutter.style.width = 'calc(' + Math.max(2, String(n).length) + 'ch + 34px)'; // scales with the editor font size
      this.syncScroll();
      this.updateCursor();
      if (this.opts.onChange) this.opts.onChange(v);
    }

    renderGutter() {
      const rows = new Array(this.lineCount);
      for (let i = 0; i < this.lineCount; i++) rows[i] = '<div>' + (i + 1) + '</div>';
      this.gutterInner.innerHTML = rows.join('');
      this.applyMarks();
    }

    applyMarks() {
      const rows = this.gutterInner.children;
      for (let i = 0; i < rows.length; i++) {
        const mk = this.marks.get(i + 1);
        rows[i].classList.toggle('err', !!mk && mk.sev === 'error');
        rows[i].classList.toggle('warn', !!mk && mk.sev !== 'error');
        rows[i].classList.toggle('cur', i + 1 === this.curLine);
        if (mk) rows[i].title = mk.msg; else rows[i].removeAttribute('title');
      }
      this.renderBars();
    }

    lineHeight() { return parseFloat(getComputedStyle(this.ta).lineHeight) || 22; }

    /** Full-width highlight bars behind the text: current line, plus error / warning lines. */
    renderBars() {
      const lh = this.lineHeight();
      let html = '<div class="bar cur" style="top:' + (this.curLine - 1) * lh + 'px"></div>';
      this.marks.forEach((mk, line) => {
        html += '<div class="bar ' + (mk.sev === 'error' ? 'err' : 'warn') + '" style="top:' + (line - 1) * lh + 'px"></div>';
      });
      this.barsInner.innerHTML = html;
    }

    /** Change the editor font size (px); line height follows. Returns the size actually applied. */
    setFontSize(px) {
      px = Math.max(11, Math.min(22, Math.round(px)));
      this.fontSize = px;
      this.root.style.setProperty('--ed-fs', px + 'px');
      this.root.style.setProperty('--ed-lh', Math.round(px * 1.6) + 'px');
      this.refresh();
      return px;
    }

    /** marks: array of {line, severity, message} */
    setMarks(list) {
      this.marks.clear();
      for (const d of list || []) {
        const old = this.marks.get(d.line);
        if (!old || (old.sev !== 'error' && d.severity === 'error')) this.marks.set(d.line, { sev: d.severity, msg: d.message });
        else if (old) old.msg += '\n' + d.message;
      }
      this.applyMarks();
    }

    syncScroll() {
      const x = this.ta.scrollLeft, y = this.ta.scrollTop;
      this.codeEl.style.transform = 'translate(' + (-x) + 'px,' + (-y) + 'px)';
      this.gutterInner.style.transform = 'translateY(' + (-y) + 'px)';
      this.barsInner.style.transform = 'translateY(' + (-y) + 'px)';
    }

    updateCursor() {
      const pos = this.ta.selectionStart;
      const before = this.ta.value.slice(0, pos);
      const line = before.split('\n').length;
      const col = pos - before.lastIndexOf('\n');
      if (line !== this.curLine) { this.curLine = line; this.applyMarks(); }
      if (this.opts.onCursor) this.opts.onCursor(line, col);
    }

    goTo(line, col) {
      const lines = this.ta.value.split('\n');
      line = Math.min(Math.max(1, line), lines.length);
      let pos = 0;
      for (let i = 0; i < line - 1; i++) pos += lines[i].length + 1;
      pos += Math.min(Math.max(0, (col || 1) - 1), lines[line - 1].length);
      this.ta.focus();
      this.ta.setSelectionRange(pos, pos);
      const lh = this.lineHeight();
      const top = (line - 1) * lh;
      if (top < this.ta.scrollTop || top > this.ta.scrollTop + this.ta.clientHeight - 3 * lh) this.ta.scrollTop = Math.max(0, top - this.ta.clientHeight / 3);
      this.syncScroll();
      this.updateCursor();
    }

    insert(text) {
      this.ta.focus();
      // execCommand keeps the browser's undo history; fall back to setRangeText if unsupported
      if (!document.execCommand || !document.execCommand('insertText', false, text)) {
        const s = this.ta.selectionStart, e = this.ta.selectionEnd;
        this.ta.setRangeText(text, s, e, 'end');
        this.refresh();
      }
    }

    /** Format indentation cleanly for C, C++, and Java while respecting strings and comments. */
    format() {
      const ta = this.ta;
      const src = ta.value.replace(/\r\n?/g, '\n');
      const lines = src.split('\n');
      const out = [];
      let depth = 0;
      let inBlockComment = false;
      let blankRun = 0;

      for (let i = 0; i < lines.length; i++) {
        const raw = lines[i];
        const trimmed = raw.trim();
        if (trimmed === '') {
          if (out.length > 0 && blankRun === 0) { out.push(''); blankRun++; }
          continue;
        }
        blankRun = 0;

        if (inBlockComment) {
          out.push('    '.repeat(depth) + (trimmed.startsWith('*') ? ' ' + trimmed : trimmed));
          if (trimmed.includes('*/')) inBlockComment = false;
          continue;
        }

        if (this.lang !== 'java' && trimmed.startsWith('#')) {
          out.push(trimmed);
          continue;
        }

        // Count leading closing braces on this line to outdent before printing
        let leadingClose = 0;
        for (let k = 0; k < trimmed.length; k++) {
          if (trimmed[k] === '}') leadingClose++;
          else if (trimmed[k] !== ' ' && trimmed[k] !== '\t') break;
        }
        let lineDepth = Math.max(0, depth - leadingClose);
        if (/^(case\b.*:|default\s*:)/.test(trimmed) && lineDepth > 0) {
          lineDepth = Math.max(0, lineDepth - 1);
        }

        out.push('    '.repeat(lineDepth) + trimmed);

        // Scan line outside strings/comments to compute brace delta for subsequent lines
        let inStr = null;
        for (let k = 0; k < trimmed.length; k++) {
          const ch = trimmed[k], next = trimmed[k + 1] || '';
          if (inStr) {
            if (ch === '\\') { k++; continue; }
            if (ch === inStr) inStr = null;
            continue;
          }
          if (ch === '/' && next === '/') break;
          if (ch === '/' && next === '*') { inBlockComment = true; k++; continue; }
          if (ch === '"' || ch === "'") { inStr = ch; continue; }
          if (ch === '{') depth++;
          else if (ch === '}') depth = Math.max(0, depth - 1);
        }
      }

      const formatted = out.join('\n').replace(/\n+$/, '\n');
      if (formatted === src) return false;
      ta.focus();
      ta.setSelectionRange(0, ta.value.length);
      this.insert(formatted);
      ta.setSelectionRange(0, 0);
      ta.scrollTop = 0;
      this.syncScroll();
      this.updateCursor();
      return true;
    }

    /** Ctrl+/ : comment or uncomment every selected line with '//' (all three languages share it). */
    toggleComment() {
      const ta = this.ta, v = ta.value, s = ta.selectionStart;
      let en = ta.selectionEnd;
      if (en > s && v[en - 1] === '\n') en--;                  // a selection ending at a line start does not include that line
      const ls = v.lastIndexOf('\n', s - 1) + 1;
      let le = v.indexOf('\n', en); if (le === -1) le = v.length;
      const lines = v.slice(ls, le).split('\n');
      const body = lines.filter((l) => l.trim() !== '');
      const uncomment = body.length > 0 && body.every((l) => /^\s*\/\//.test(l));
      const pad = Math.min.apply(null, (body.length ? body : lines).map((l) => l.match(/^[ \t]*/)[0].length));
      const changed = lines.map((l) => {
        if (uncomment) return l.replace(/^(\s*)\/\/ ?/, '$1');
        return l.trim() === '' ? l : l.slice(0, pad) + '// ' + l.slice(pad);
      }).join('\n');
      ta.setSelectionRange(ls, le);
      this.insert(changed);
      ta.setSelectionRange(ls, ls + changed.length);
    }

    /**
     * Auto-close ( [ { " ' , type over an existing closer, and delete both halves of an empty pair with Backspace.
     * Returns true when the key was handled. Conservative on purpose: never fires with a selection, next to a
     * word character, or inside a // comment, so ordinary typing is not disturbed.
     */
    autoPair(e) {
      const ta = this.ta, s = ta.selectionStart;
      if (s !== ta.selectionEnd) return false;
      const v = ta.value, prev = v[s - 1] || '', next = v[s] || '';
      const PAIRS = { '(': ')', '[': ']', '{': '}', '"': '"', "'": "'" };
      const CLOSERS = ')]}"\'';
      if (e.key === 'Backspace') {
        if (prev && PAIRS[prev] === next) {
          e.preventDefault();
          ta.setSelectionRange(s - 1, s + 1);
          if (!document.execCommand || !document.execCommand('delete')) { ta.setRangeText('', s - 1, s + 1, 'end'); this.refresh(); }
          return true;
        }
        return false;
      }
      if (CLOSERS.includes(e.key) && next === e.key) {              // type over the closer that is already there
        e.preventDefault();
        ta.setSelectionRange(s + 1, s + 1);
        this.updateCursor();
        return true;
      }
      if (!(e.key in PAIRS)) return false;
      const isQuote = e.key === '"' || e.key === "'";
      if (next && !/[\s)\]};,]/.test(next)) return false;           // only before whitespace / a closer / end of file
      if (isQuote) {
        const lineBefore = v.slice(v.lastIndexOf('\n', s - 1) + 1, s);
        if (/\w/.test(prev) || prev === e.key || /\/\//.test(lineBefore)) return false;   // don't, isn't, "" -> third quote, comments
        if (this.lang !== 'java' && /^\s*#\s*include\b/.test(lineBefore)) return false;
      }
      e.preventDefault();
      this.insert(e.key + PAIRS[e.key]);
      ta.setSelectionRange(s + 1, s + 1);
      this.updateCursor();
      return true;
    }

    onKey(e) {
      const ta = this.ta;
      if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); if (this.opts.onRun) this.opts.onRun(); return; }
      if ((e.ctrlKey || e.metaKey) && !e.altKey && e.key === '/') { e.preventDefault(); this.toggleComment(); return; }
      if (!e.isComposing && !e.ctrlKey && !e.metaKey && !e.altKey && this.autoPair(e)) return;
      if (e.key === 'Tab') {
        e.preventDefault();
        const s = ta.selectionStart, en = ta.selectionEnd, v = ta.value;
        if (s === en && !e.shiftKey) { this.insert('    '); return; }
        // indent / outdent the selected lines
        const ls = v.lastIndexOf('\n', s - 1) + 1;
        let le = v.indexOf('\n', en); if (le === -1) le = v.length;
        const block = v.slice(ls, le).split('\n');
        const changed = block.map((l) => (e.shiftKey ? l.replace(/^( {1,4}|\t)/, '') : '    ' + l)).join('\n');
        ta.setSelectionRange(ls, le);
        this.insert(changed);
        ta.setSelectionRange(ls, ls + changed.length);
        return;
      }
      if (e.key === 'Enter' && !e.shiftKey && !e.altKey) {
        const s = ta.selectionStart, v = ta.value;
        const ls = v.lastIndexOf('\n', s - 1) + 1;
        const lineBefore = v.slice(ls, s);
        const indent = (lineBefore.match(/^[ \t]*/) || [''])[0];
        const prev = v[s - 1], next = v[s];
        if (prev === '{' && next === '}') {
          e.preventDefault();
          const mid = '\n' + indent + '    ';
          this.insert(mid + '\n' + indent);
          const p = s + mid.length;
          ta.setSelectionRange(p, p);
          return;
        }
        e.preventDefault();
        this.insert('\n' + indent + (/[{(\[:]\s*$/.test(lineBefore) ? '    ' : ''));
        return;
      }
      if (e.key === '}' && !e.ctrlKey && !e.metaKey) {
        // outdent a closing brace that is alone on its line
        const s = ta.selectionStart, v = ta.value;
        const ls = v.lastIndexOf('\n', s - 1) + 1;
        const before = v.slice(ls, s);
        if (/^ +$/.test(before) && s === ta.selectionEnd) {
          e.preventDefault();
          const cut = Math.min(4, before.length);
          ta.setSelectionRange(s - cut, s);
          this.insert('}');
        }
      }
    }
  }

  window.CodeEditor = CodeEditor;
})();
