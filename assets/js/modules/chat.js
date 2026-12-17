// Khung chat hỗ trợ khách hàng với trợ lý SportZone.
import { state, $ } from './api.js';

export function chatWidget() {
  return `<section class="sz-chat" aria-label="Trợ lý SportZone"><button class="sz-chat-launch" type="button" aria-label="Mở trợ lý SportZone" aria-expanded="false"><span class="sz-chat-launch-icon" aria-hidden="true">✦</span><span class="sz-chat-launch-label">Hỏi SportZone</span></button><div class="sz-chat-panel" hidden><div class="sz-chat-head"><span class="sz-chat-avatar" aria-hidden="true">S</span><div><strong>Trợ lý SportZone</strong><small>Hỗ trợ sản phẩm & chính sách</small></div><button type="button" class="sz-chat-close" aria-label="Đóng chat">×</button></div><div class="sz-chat-messages" role="log" aria-live="polite"><div class="sz-chat-bubble bot">Xin chào! Mình có thể giúp bạn tìm sản phẩm, xem size, giá và chính sách của SportZone.</div></div><form class="sz-chat-form"><label class="hidden" for="sz-chat-input">Nhập câu hỏi cho SportZone</label><input id="sz-chat-input" name="message" maxlength="1200" placeholder="Hỏi về sản phẩm, giao hàng…" autocomplete="off" required><button type="submit" aria-label="Gửi câu hỏi">➤</button></form><small class="sz-chat-note">Trợ lý chỉ hỗ trợ nội dung SportZone.</small></div></section>`;
}

export function initChat() {
  const root = $('.sz-chat');
  if (!root) return;
  const launch = root.querySelector('.sz-chat-launch');
  const panel = root.querySelector('.sz-chat-panel');
  const close = root.querySelector('.sz-chat-close');
  const form = root.querySelector('.sz-chat-form');
  const input = root.querySelector('input');
  const messages = root.querySelector('.sz-chat-messages');

  const submit = form.querySelector('button');
  const greeting = messages.firstElementChild;
  let historyLoaded = false, historyLoading = false, waitingHistory = null;

  // Lịch sử có thể chứa cả tin vừa gửi; đợi ID từ POST để loại trùng trước khi chèn.
  function prependHistory() {
    if (submit.disabled || !waitingHistory) return;
    const seen = new Set([...messages.querySelectorAll('[data-message-id]')].map(b => b.dataset.messageId));
    const fragment = document.createDocumentFragment();
    for (const m of waitingHistory) {
      const id = String(m.id ?? '');
      if (id && seen.has(id)) continue;
      const b = document.createElement('div');
      b.className = 'sz-chat-bubble ' + (m.sender === 'USER' ? 'user' : 'bot');
      b.textContent = m.message;
      if (id) { b.dataset.messageId = id; seen.add(id); }
      fragment.append(b);
    }
    greeting.after(fragment);
    waitingHistory = null;
    historyLoaded = true;
    messages.scrollTop = messages.scrollHeight;
  }

  async function loadHistory() {
    if (historyLoaded || historyLoading || waitingHistory) return;
    historyLoading = true;
    try {
      const r = await fetch('../api/chat.php?history=1', { credentials: 'same-origin', cache: 'no-store' });
      const j = await r.json();
      if (!r.ok || !j.ok || !Array.isArray(j.data?.messages)) return;
      waitingHistory = j.data.messages;
      prependHistory();
    } catch { /* Mở lại khung chat sẽ thử lại. */ }
    finally { historyLoading = false; }
  }

  const toggle = open => {
    panel.hidden = !open;
    launch.setAttribute('aria-expanded', String(open));
    if (open) { loadHistory(); input.focus(); }
  };

  launch.addEventListener('click', () => toggle(panel.hidden));
  close.addEventListener('click', () => toggle(false));
  form.addEventListener('submit', async e => {
    e.preventDefault();
    const message = input.value.trim();
    if (!message || submit.disabled) return;
    input.value = '';
    const userBubble = document.createElement('div');
    userBubble.className = 'sz-chat-bubble user';
    userBubble.textContent = message;
    messages.append(userBubble);
    const pending = document.createElement('div');
    pending.className = 'sz-chat-bubble bot pending';
    pending.textContent = 'Đang tìm thông tin…';
    messages.append(pending);
    messages.scrollTop = messages.scrollHeight;
    submit.disabled = true;
    try {
      const response = await fetch('../api/chat.php', {
        method: 'POST', credentials: 'same-origin', cache: 'no-store',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': state.csrf },
        body: JSON.stringify({ message }),
      });
      const result = await response.json();
      if (!response.ok || !result.ok) throw Error(result.error || 'Chưa thể trả lời lúc này.');
      if (result.data.userMessageId) userBubble.dataset.messageId = result.data.userMessageId;
      if (result.data.replyMessageId) pending.dataset.messageId = result.data.replyMessageId;
      pending.textContent = result.data.reply;
      pending.classList.remove('pending');
    } catch (err) {
      pending.textContent = err.message;
      pending.classList.remove('pending');
    } finally {
      submit.disabled = false;
      prependHistory();
      messages.scrollTop = messages.scrollHeight;
      input.focus();
    }
  });
}
