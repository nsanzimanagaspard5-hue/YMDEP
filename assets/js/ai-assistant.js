/* ============================================================
   YEI AI Assistant Floating Widget (Groq + YEI knowledge index)
   ============================================================ */
(function () {
  'use strict';

  const toggle = document.getElementById('aiToggle');
  const closeBtn = document.getElementById('aiClose');
  const widget = document.getElementById('aiChatWidget');
  const form = document.getElementById('aiForm');
  const input = document.getElementById('aiInput');
  const body = document.getElementById('aiChatBody');

  if (!toggle || !widget || !form || !input || !body) return;

  let conversationId = 0;

  const quickBtns = document.querySelectorAll('.ai-quick-btn');
  quickBtns.forEach((btn) => {
    btn.addEventListener('click', () => {
      input.value = btn.getAttribute('data-q') || '';
      form.dispatchEvent(new Event('submit'));
    });
  });

  function open() {
    widget.classList.add('open');
    widget.setAttribute('aria-hidden', 'false');
    toggle.setAttribute('aria-expanded', 'true');
    input.focus();
  }

  function close() {
    widget.classList.remove('open');
    widget.setAttribute('aria-hidden', 'true');
    toggle.setAttribute('aria-expanded', 'false');
  }

  toggle.addEventListener('click', () => {
    widget.classList.contains('open') ? close() : open();
  });
  if (closeBtn) closeBtn.addEventListener('click', close);

  function addMessage(text, who) {
    const row = document.createElement('div');
    row.className = 'ai-message ' + (who === 'user' ? 'user' : 'bot');
    const bubble = document.createElement('div');
    bubble.className = 'ai-bubble';
    bubble.style.whiteSpace = 'pre-wrap';
    bubble.textContent = text;
    row.appendChild(bubble);
    body.appendChild(row);
    body.scrollTop = body.scrollHeight;
  }

  function typing(show) {
    const existing = body.querySelector('.ai-typing');
    if (show && !existing) {
      const row = document.createElement('div');
      row.className = 'ai-message bot ai-typing';
      const bubble = document.createElement('div');
      bubble.className = 'ai-bubble';
      bubble.textContent = 'Thinking…';
      row.appendChild(bubble);
      body.appendChild(row);
      body.scrollTop = body.scrollHeight;
    } else if (!show && existing) {
      existing.remove();
    }
  }

  /* Show the YEI page or document supporting an answer, when provided. */
  function addSources(items) {
    if (!Array.isArray(items) || !items.length) return;
    const bots = body.querySelectorAll('.ai-message.bot');
    const last = bots[bots.length - 1];
    const bubble = last ? last.querySelector('.ai-bubble') : null;
    if (!bubble) return;

    const wrap = document.createElement('div');
    wrap.className = 'small mt-2 pt-2 border-top';
    wrap.style.whiteSpace = 'normal';

    const label = document.createElement('div');
    label.className = 'fw-semibold text-muted';
    label.textContent = 'Sources';
    wrap.appendChild(label);

    items.slice(0, 4).forEach(function (s) {
      const line = document.createElement('div');
      const safeUrl = typeof s.url === 'string' && /^(https?:\/\/|\/)/i.test(s.url) ? s.url : '';
      if (safeUrl) {
        const a = document.createElement('a');
        a.href = safeUrl;
        a.target = '_blank';
        a.rel = 'noopener noreferrer';
        a.textContent = s.name || safeUrl;
        a.title = s.name || safeUrl;
        line.appendChild(a);
      } else {
        line.textContent = s.name || '';
      }
      wrap.appendChild(line);
    });

    bubble.appendChild(wrap);
    body.scrollTop = body.scrollHeight;
  }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    const q = input.value.trim();
    if (!q) return;
    addMessage(q, 'user');
    input.value = '';
    typing(true);

    const payload = new URLSearchParams();
    payload.set('message', q);
    payload.set('conversation_id', String(conversationId));
    payload.set('csrf_token', window.CSRF || '');

    fetch((window.APP_URL || '') + '/api/ai/chat.php', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded',
        'X-Requested-With': 'XMLHttpRequest'
      },
      body: payload.toString()
    })
      .then((r) => r.json())
      .then((data) => {
        typing(false);
        if (data && data.conversation_id) {
          conversationId = Number(data.conversation_id) || conversationId;
        }
        addMessage((data && data.answer) ? data.answer : 'The YEI AI Assistant is temporarily unavailable. Please try again shortly.', 'bot');
        if (data && data.sources) addSources(data.sources);
      })
      .catch(() => {
        typing(false);
        addMessage('The YEI AI Assistant is temporarily unavailable right now. Please try again later.', 'bot');
      });
  });
})();
