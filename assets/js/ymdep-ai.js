/* ============================================================
   YMDEP AI — dedicated assistant front-end (Programs + Dashboards)
   Backed by Groq and the YEI public knowledge index.
   Separate system; does NOT touch the existing AI/WhatsApp widgets.
   ============================================================ */
(function () {
  'use strict';

  function init(host) {
    const root = host || document.querySelector('.ymdep-ai');
    if (!root || root.dataset.aiBound === '1') return;
    root.dataset.aiBound = '1';

    const cfg = window.YMDEP_AI || {};
    const apiUrl = (cfg.appUrl || window.APP_URL || '') + '/api/ai/chat.php';
    const csrf = cfg.csrf || window.CSRF || '';
    const logo = cfg.logo || (cfg.appUrl || '') + '/uploads/logo/yei-logo.jpg';
    let conversationId = 0;

    const body = root.querySelector('[data-ai-body]');
    const form = root.querySelector('[data-ai-form]');
    const input = root.querySelector('[data-ai-input]');
    const sendBtn = root.querySelector('[data-ai-send]');
    if (!body || !form || !input) return;

    // Context passed from the embedding page (e.g. current program).
    const context = cfg.context || { type: 'general', id: '', label: '' };

    function escapeHtml(s) {
      return String(s || '').replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
      });
    }

    /* Lightweight markdown-ish formatter (bold, bullets, numbered, links). */
    function format(text) {
      const lines = String(text || '').split('\n');
      const out = [];
      lines.forEach(function (line) {
        line = line.replace(/^\s*[•]\s?/, '• ');
        const num = line.match(/^(\d+)\.\s+(.*)$/);
        const dash = line.match(/^-\s+(.*)$/);
        let html;
        if (num) html = '<div><span style="font-weight:700;">' + escapeHtml(num[1]) + '.</span> ' + escapeHtml(num[2]) + '</div>';
        else if (dash) html = '<div>• ' + escapeHtml(dash[1]) + '</div>';
        else {
          html = escapeHtml(line);
          html = '<div>' + html + '</div>';
        }
        html = html.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
        out.push(html);
      });
      return out.join('');
    }

    // Auto-link plain http(s) URLs (safe: after escaping HTML).
    function linkify(html) {
      return html.replace(/(https?:\/\/[^\s<"']+)/g, '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>');
    }

    function addMessage(text, who) {
      const row = document.createElement('div');
      row.className = 'ymdep-ai__msg ' + (who === 'user' ? 'ymdep-ai__msg--user' : 'ymdep-ai__msg--bot');
      if (who === 'bot') {
        const av = document.createElement('img');
        av.className = 'ymdep-ai__avatar';
        av.src = logo;
        av.alt = 'YEI AI';
        row.appendChild(av);
      }
      const bubble = document.createElement('div');
      bubble.className = 'ymdep-ai__bubble';
      bubble.innerHTML = linkify(format(text));
      row.appendChild(bubble);
      body.appendChild(row);
      body.scrollTop = body.scrollHeight;
      return bubble;
    }

    function addSources(items) {
      if (!Array.isArray(items) || !items.length) return;
      const wrap = document.createElement('div');
      wrap.className = 'ymdep-ai__sources';
      items.slice(0, 5).forEach(function (s) {
        const tag = s.type === 'web' ? 'External research' : 'YEI';
        const cls = s.type === 'web' ? 'ymdep-ai__source-tag--web' : 'ymdep-ai__source-tag--ymdep';
        const div = document.createElement('div');
        const label = document.createElement('span');
        label.className = 'ymdep-ai__source-tag ' + cls;
        label.textContent = tag + ' · ';
        div.appendChild(label);
        if (s.url) {
          const a = document.createElement('a');
          a.href = s.url; a.target = '_blank'; a.rel = 'noopener noreferrer';
          a.textContent = s.name || s.url; a.title = s.url;
          div.appendChild(a);
        } else {
          div.appendChild(document.createTextNode(s.name || ''));
        }
        wrap.appendChild(div);
      });
      let last = Array.prototype.slice.call(body.querySelectorAll('.ymdep-ai__msg--bot'));
      last = last[last.length - 1];
      const bubble = last ? last.querySelector('.ymdep-ai__bubble') : null;
      if (bubble) bubble.appendChild(wrap);
      body.scrollTop = body.scrollHeight;
    }

    function typing(show) {
      const existing = body.querySelector('[data-typing]');
      if (show && !existing) {
        const row = document.createElement('div');
        row.className = 'ymdep-ai__msg ymdep-ai__msg--bot';
        row.setAttribute('data-typing', '1');
        row.innerHTML = '<div class="ymdep-ai__bubble ymdep-ai__typing">Thinking…</div>';
        body.appendChild(row);
        body.scrollTop = body.scrollHeight;
      } else if (!show && existing) {
        existing.remove();
      }
    }

    function send(q) {
      q = (q || '').trim();
      if (!q) return;
      addMessage(q, 'user');
      input.value = '';
      typing(true);
      if (sendBtn) sendBtn.disabled = true;

      const bodyData = new URLSearchParams();
      bodyData.set('message', q);
      bodyData.set('conversation_id', String(conversationId));
      bodyData.set('csrf_token', csrf);
      bodyData.set('context_type', context.type || 'general');
      bodyData.set('context_id', context.id || '');
      bodyData.set('context_label', context.label || '');

      fetch(apiUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
        body: bodyData.toString()
      })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          typing(false);
          if (data && data.conversation_id) {
            conversationId = Number(data.conversation_id) || conversationId;
          }
          addMessage((data && data.answer) ? data.answer : 'The YEI AI Assistant is temporarily unavailable. Please try again shortly.', 'bot');
          if (data && data.sources) addSources(data.sources);
        })
        .catch(function () {
          typing(false);
          addMessage('YEI AI is temporarily unavailable. Please try again shortly.', 'bot');
        })
        .finally(function () { if (sendBtn) sendBtn.disabled = false; if (input) input.focus(); });
    }

    form.addEventListener('submit', function (e) { e.preventDefault(); send(input.value); });

    // Quick-action buttons (functional, not decorative).
    root.querySelectorAll('[data-ai-quick]').forEach(function (btn) {
      btn.addEventListener('click', function () { send(btn.getAttribute('data-ai-quick')); });
    });

    // Optional program context banner text.
    const ctxEl = root.querySelector('[data-ai-ctx-text]');
    if (ctxEl && context.label) ctxEl.textContent = 'Assistant context: ' + context.label;
  }

  document.addEventListener('DOMContentLoaded', function () {
    init();
    // Support a launch button that reveals a hidden YMDEP AI panel.
    const launcher = document.querySelector('[data-ai-launch]');
    const panel = document.querySelector('[data-ai-panel]');
    if (launcher && panel) {
      launcher.addEventListener('click', function () {
        const hidden = panel.style.display === 'none';
        panel.style.display = hidden ? 'flex' : 'none';
        if (hidden) init(panel);
      });
    }
  });
})();
