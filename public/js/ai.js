/*
 * PHARVIO — AI Assistant (Phase 15).
 *
 * Renders the server-side assistant chat. Only plain-text questions leave
 * the browser; the OpenAI API key is never present in JavaScript.
 */

'use strict';

(function () {
    document.addEventListener('DOMContentLoaded', function () {
        const chat = document.getElementById('aiChat');
        const form = document.getElementById('aiForm');
        const input = document.getElementById('aiInput');
        const sendBtn = document.getElementById('aiSendBtn');
        const quickPrompts = document.getElementById('aiQuickPrompts');

        if (chat === null || form === null || input === null) return;

        // When the assistant is unconfigured the composer is hidden; disable
        // the quick-prompt chips too so no request is attempted.
        if (form.classList.contains('d-none') && quickPrompts) {
            quickPrompts.querySelectorAll('button').forEach(function (button) {
                button.disabled = true;
            });
        }

        function appendMessage(role, text) {
            const bubbleClass = role === 'user' ? 'ai-bubble-user' : 'ai-bubble';
            const icon = role === 'user' ? 'bi-person' : 'bi-stars';
            const row = document.createElement('div');
            row.className = 'ai-message ' + (role === 'user' ? 'ai-user' : 'ai-assistant');
            row.innerHTML =
                '<div class="ai-avatar"><i class="bi ' + icon + '"></i></div>' +
                '<div class="' + bubbleClass + '">' + escapeText(text) + '</div>';
            chat.appendChild(row);
            chat.scrollTop = chat.scrollHeight;
            return row;
        }

        function escapeText(value) {
            const div = document.createElement('div');
            div.textContent = value == null ? '' : String(value);
            return div.innerHTML;
        }

        function showTyping() {
            const row = document.createElement('div');
            row.className = 'ai-message ai-assistant';
            row.id = 'aiTyping';
            row.innerHTML =
                '<div class="ai-avatar"><i class="bi bi-stars"></i></div>' +
                '<div class="ai-bubble"><span class="ai-typing"><i></i><i></i><i></i></span></div>';
            chat.appendChild(row);
            chat.scrollTop = chat.scrollHeight;
        }

        function removeTyping() {
            const el = document.getElementById('aiTyping');
            if (el) el.remove();
        }

        function setBusy(busy) {
            sendBtn.disabled = busy;
            input.disabled = busy;
            sendBtn.innerHTML = busy
                ? '<span class="spinner-border spinner-border-sm me-1"></span>Sending…'
                : '<i class="bi bi-send-fill me-1"></i>Send';
        }

        function send(message) {
            message = String(message || '').trim();
            if (message === '') return;

            if (input.value !== message) {
                input.value = message;
            }
            input.value = '';
            autoResize();

            appendMessage('user', message);
            setBusy(true);
            showTyping();

            Pharvio.fetch(Pharvio.baseUrl + '/api/ai/assist', {
                method: 'POST',
                body: { message: message }
            }).then(function (data) {
                removeTyping();
                setBusy(false);
                if (data && data.success && data.reply) {
                    appendMessage('assistant', data.reply);
                } else {
                    appendMessage('assistant', (data && data.message) ? data.message : 'The assistant could not answer right now.');
                }
            }).catch(function () {
                removeTyping();
                setBusy(false);
                appendMessage('assistant', 'A connection problem prevented the assistant from replying. Please try again.');
            });
        }

        function autoResize() {
            input.style.height = 'auto';
            input.style.height = Math.min(input.scrollHeight, 140) + 'px';
        }

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            send(input.value);
        });

        input.addEventListener('input', autoResize);
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                send(input.value);
            }
        });

        if (quickPrompts) {
            quickPrompts.addEventListener('click', function (e) {
                const button = e.target.closest('[data-ai-prompt]');
                if (!button) return;
                input.value = button.getAttribute('data-ai-prompt');
                send(input.value);
            });
        }

        input.focus();
    });
})();